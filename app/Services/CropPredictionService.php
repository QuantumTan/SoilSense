<?php

namespace App\Services;

use App\Models\CropProfile;
use App\Models\SensorReading;
use App\Models\SoilAssessment;
use App\Models\SoilSample;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class CropPredictionService
{
    public const FALLBACK_MODEL_VERSION = 'fao-fallback-v1';
    public const CIRCUIT_BREAKER_KEY = 'ml:service:down';

    public function __construct(
        protected ?CropSuitabilityService $cropSuitabilityService = null
    ) {
        $this->cropSuitabilityService ??= new CropSuitabilityService();
    }

    /**
     * Predict Top-3 candidate crops from soil pH and Open-Meteo seasonal climate (NO N-P-K inputs)
     * via FastAPI `/predict-crop`, falling back deterministically to FAO suitability ranking when
     * 4-sensor telemetry is incomplete/uncalibrated or when the ML service is unreachable/low-confidence.
     *
     * @throws InvalidArgumentException When sensor values violate physical bounds.
     */
    public function predict(
        SensorReading $reading,
        array $climateContext,
        ?SoilSample $sample = null,
        ?SoilAssessment $assessment = null
    ): array {
        $this->validatePhysicalBounds($reading);

        // Missing any of the 4 ESP32 sensors -> deterministic FAO fallback (no ML HTTP call)
        if ($reading->ph === null || $reading->ec === null || $reading->moisture === null || $reading->temperature === null) {
            return $this->buildFallbackPrediction(
                $reading,
                $assessment,
                'Incomplete 4-sensor telemetry (pH, EC, calibrated moisture, and soil temperature are required for ML crop prediction); using deterministic FAO suitability fallback.'
            );
        }

        // Uncalibrated raw index moisture -> deterministic FAO fallback (no ML HTTP call)
        if (!$this->cropSuitabilityService->isMoistureCalibrated($reading)) {
            $unit = $reading->moisture_unit ?: 'unspecified';
            return $this->buildFallbackPrediction(
                $reading,
                $assessment,
                "Uncalibrated soil moisture ({$unit}) cannot be verified for ML crop inference; using deterministic FAO suitability fallback."
            );
        }

        if ((float) $reading->moisture > 100.0) {
            throw new InvalidArgumentException('Calibrated soil moisture must be within physical bounds (0–100%).');
        }

        $mlConfig = (array) config('crop_ml.ml_service', []);
        $apiKey = trim((string) ($mlConfig['api_key'] ?? ''));
        if ($apiKey === '') {
            return $this->buildFallbackPrediction(
                $reading,
                $assessment,
                'ML service API key is not configured.'
            );
        }

        $baseUrl = rtrim((string) ($mlConfig['url'] ?? 'http://127.0.0.1:8001'), '/');
        $timeoutSeconds = max(1, (int) ($mlConfig['timeout_seconds'] ?? 5));
        $retryTimes = max(0, (int) ($mlConfig['retry_times'] ?? 1));
        $threshold = (float) ($mlConfig['low_confidence_threshold'] ?? 0.55);
        $cooldownSeconds = max(0, (int) ($mlConfig['circuit_breaker_seconds'] ?? 60));

        if ($cooldownSeconds > 0 && Cache::has(self::CIRCUIT_BREAKER_KEY)) {
            return $this->buildFallbackPrediction(
                $reading,
                $assessment,
                'ML service is temporarily cooling down after a prior failure; using deterministic FAO suitability fallback.'
            );
        }

        $payload = [
            'ph' => (float) $reading->ph,
            'climate_temperature' => (float) ($climateContext['mean_air_temp_c'] ?? 27.0),
            'climate_humidity' => (float) ($climateContext['mean_humidity_pct'] ?? 80.0),
            'climate_rainfall' => (float) ($climateContext['seasonal_rainfall_mm'] ?? 120.0),
        ];

        $endpoint = "{$baseUrl}/predict-crop";

        try {
            $connectTimeout = min(2, $timeoutSeconds);
            $request = Http::acceptJson()
                ->withHeaders(['X-API-KEY' => $apiKey])
                ->connectTimeout($connectTimeout)
                ->timeout($timeoutSeconds);

            if ($retryTimes > 0) {
                $request = $request->retry(
                    1 + $retryTimes,
                    10,
                    fn (\Exception $e) => $e instanceof ConnectionException
                        || ($e instanceof RequestException && ($e->response->serverError() || $e->response->status() === 429)),
                    throw: false
                );
            }

            $response = $request->post($endpoint, $payload);
        } catch (ConnectionException $e) {
            Log::warning('ML crop prediction service connection failed', [
                'sample_id' => $sample?->id,
                'reading_id' => $reading->id,
                'endpoint' => $endpoint,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            if ($cooldownSeconds > 0) {
                Cache::put(self::CIRCUIT_BREAKER_KEY, true, $cooldownSeconds);
            }

            return $this->buildFallbackPrediction(
                $reading,
                $assessment,
                'ML crop prediction service connection timed out or could not be reached; using deterministic FAO suitability fallback.'
            );
        } catch (\Throwable $e) {
            Log::error('Unexpected error calling ML crop prediction service', [
                'sample_id' => $sample?->id,
                'reading_id' => $reading->id,
                'endpoint' => $endpoint,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            if ($cooldownSeconds > 0) {
                Cache::put(self::CIRCUIT_BREAKER_KEY, true, $cooldownSeconds);
            }

            return $this->buildFallbackPrediction(
                $reading,
                $assessment,
                'ML crop prediction service encountered an unexpected error; using deterministic FAO suitability fallback.'
            );
        }

        if (!$response->successful()) {
            $status = $response->status();
            $logLevel = in_array($status, [401, 403], true) ? 'error' : 'warning';
            Log::{$logLevel}('ML crop prediction service returned unsuccessful HTTP status', [
                'sample_id' => $sample?->id,
                'reading_id' => $reading->id,
                'endpoint' => $endpoint,
                'status' => $status,
            ]);

            if ($cooldownSeconds > 0 && ($response->serverError() || $status === 429)) {
                Cache::put(self::CIRCUIT_BREAKER_KEY, true, $cooldownSeconds);
            }

            return $this->buildFallbackPrediction(
                $reading,
                $assessment,
                sprintf('ML crop service returned HTTP %d.', $status)
            );
        }

        $data = $response->json();
        if (
            !is_array($data)
            || empty($data['predicted_crop'])
            || !isset($data['confidence'])
            || !is_numeric($data['confidence'])
            || !isset($data['top_predictions'])
            || !is_array($data['top_predictions'])
            || count($data['top_predictions']) === 0
        ) {
            Log::warning('ML crop prediction service returned malformed JSON payload', [
                'sample_id' => $sample?->id,
                'reading_id' => $reading->id,
                'endpoint' => $endpoint,
            ]);

            return $this->buildFallbackPrediction(
                $reading,
                $assessment,
                'ML crop service returned a malformed prediction payload.'
            );
        }

        $confidence = (float) $data['confidence'];
        $isLowConfidence = (bool) ($data['low_confidence'] ?? false) || $confidence < $threshold;

        $topPredictions = [];
        foreach ($data['top_predictions'] as $entry) {
            if (!is_array($entry) || empty($entry['crop']) || !isset($entry['probability'])) {
                continue;
            }
            $cropKey = strtolower(trim((string) $entry['crop']));
            $topPredictions[] = [
                'crop' => $cropKey,
                'display_name' => (string) ($entry['display_name'] ?? config("crop_ml.guardrails.{$cropKey}.display_name") ?? ucfirst($cropKey)),
                'probability' => round((float) $entry['probability'], 6),
            ];
        }

        if ($topPredictions === []) {
            return $this->buildFallbackPrediction(
                $reading,
                $assessment,
                'ML crop service returned empty top predictions.'
            );
        }

        if ($isLowConfidence) {
            return $this->buildFallbackPrediction(
                $reading,
                $assessment,
                sprintf('ML crop prediction confidence (%.2f) is below threshold (%.2f).', $confidence, $threshold),
                $topPredictions
            );
        }

        return [
            'predicted_crop' => $topPredictions[0]['crop'],
            'predicted_crop_display' => $topPredictions[0]['display_name'],
            'confidence' => round($confidence, 6),
            'low_confidence' => false,
            'top_predictions' => array_slice($topPredictions, 0, 3),
            'model_version' => (string) ($data['model_version'] ?? 'unknown'),
            'warnings' => array_values(array_map('strval', (array) ($data['warnings'] ?? []))),
            'fallback_used' => false,
            'fallback_reason' => null,
        ];
    }

    protected function validatePhysicalBounds(SensorReading $reading): void
    {
        if ($reading->ph !== null && ((float) $reading->ph < 0.0 || (float) $reading->ph > 14.0)) {
            throw new InvalidArgumentException('Soil pH must be within physical bounds (0–14).');
        }
        if ($reading->ec !== null && ((float) $reading->ec < 0.0 || (float) $reading->ec > 30.0)) {
            throw new InvalidArgumentException('Electrical conductivity must be within physical bounds (0–30 mS/cm).');
        }
        if ($reading->moisture !== null && (float) $reading->moisture < 0.0) {
            throw new InvalidArgumentException('Soil moisture cannot be negative.');
        }
        if ($reading->temperature !== null && ((float) $reading->temperature < -10.0 || (float) $reading->temperature > 60.0)) {
            throw new InvalidArgumentException('Soil temperature must be within physical bounds (-10°C to 60°C).');
        }
    }

    protected function buildFallbackPrediction(
        SensorReading $reading,
        ?SoilAssessment $assessment,
        string $reason,
        ?array $lowConfidenceMlTop = null
    ): array {
        $reverseAliasMap = $this->buildReverseCatalogMap();
        $topCrops = [];

        if ($assessment !== null) {
            $evaluations = $assessment->getOrderedCropEvaluations();

            foreach ($evaluations->take(3) as $eval) {
                $name = (string) ($eval->crop?->name ?? '');
                if ($name === '') {
                    continue;
                }
                $prob = $eval->match_score !== null ? round(min(0.95, max(0.25, ((float) $eval->match_score) / 100.0)), 4) : 0.40;
                $topCrops[] = [
                    'crop' => $reverseAliasMap[strtolower(trim($name))] ?? strtolower(str_replace(' ', '_', $name)),
                    'display_name' => $name,
                    'catalog_crop_name' => $name,
                    'probability' => $prob,
                ];
            }
        }

        if ($topCrops === []) {
            try {
                $crops = CropProfile::with('requirements')->get();
                if ($crops->isNotEmpty()) {
                    $evaluated = $this->cropSuitabilityService->evaluateAllCrops($crops, $reading);
                    foreach (array_slice($evaluated, 0, 3) as $row) {
                        $name = (string) ($row['crop_name'] ?? 'Tomato');
                        $score = isset($row['match_score']) && is_numeric($row['match_score'])
                            ? round(min(0.95, max(0.25, ((float) $row['match_score']) / 100.0)), 4)
                            : 0.40;
                        $topCrops[] = [
                            'crop' => $reverseAliasMap[strtolower(trim($name))] ?? strtolower(str_replace(' ', '_', $name)),
                            'display_name' => $name,
                            'catalog_crop_name' => $name,
                            'probability' => $score,
                        ];
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('Unable to query CropProfile table for FAO fallback; using static baseline crops', [
                    'reading_id' => $reading->id,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        if ($topCrops === []) {
            $topCrops = $lowConfidenceMlTop ?? [
                ['crop' => 'tomato', 'display_name' => 'Tomato', 'catalog_crop_name' => 'Tomato', 'probability' => 0.40],
                ['crop' => 'maize', 'display_name' => 'Sweet Corn', 'catalog_crop_name' => 'Sweet Corn', 'probability' => 0.35],
                ['crop' => 'eggplant', 'display_name' => 'Eggplant', 'catalog_crop_name' => 'Eggplant', 'probability' => 0.25],
            ];
        }

        return [
            'predicted_crop' => $topCrops[0]['crop'],
            'predicted_crop_display' => $topCrops[0]['display_name'],
            'confidence' => (float) $topCrops[0]['probability'],
            'low_confidence' => true,
            'top_predictions' => array_slice($topCrops, 0, 3),
            'model_version' => self::FALLBACK_MODEL_VERSION,
            'warnings' => [$reason],
            'fallback_used' => true,
            'fallback_reason' => $reason,
        ];
    }

    /**
     * Map lowercase catalog crop names back to Kaggle guardrail keys where aliased.
     *
     * @return array<string, string>
     */
    protected function buildReverseCatalogMap(): array
    {
        $map = [];
        foreach ((array) config('crop_ml.guardrails', []) as $mlKey => $rule) {
            $alias = $rule['catalog_alias'] ?? null;
            if (is_string($alias) && trim($alias) !== '') {
                $map[strtolower(trim($alias))] = strtolower((string) $mlKey);
            }
        }

        return $map;
    }
}
