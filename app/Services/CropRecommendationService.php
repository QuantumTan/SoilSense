<?php

namespace App\Services;

use App\Models\CropProfile;
use App\Models\CropRecommendation;
use App\Models\SensorReading;
use App\Models\SoilAssessment;
use App\Models\SoilSample;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class CropRecommendationService
{
    public function __construct(
        protected SeasonalClimateService $seasonalClimateService,
        protected CropPredictionService $cropPredictionService,
        protected CropSuitabilityService $cropSuitabilityService
    ) {}

    /**
     * Generate and persist an N-P-K-free ML + Open-Meteo Seasonal Climate crop recommendation,
     * applying deterministic FAO/EcoCrop physical guardrails for pH, EC, moisture, and soil temperature.
     */
    public function recommend(
        SoilSample $sample,
        ?SensorReading $reading = null,
        ?SoilAssessment $assessment = null
    ): CropRecommendation {
        $reading ??= $sample->latestReading;
        if ($reading === null) {
            throw new InvalidArgumentException('A sensor reading is required to generate a crop ML recommendation.');
        }

        if (
            $reading->ph === null
            && $reading->ec === null
            && $reading->moisture === null
            && $reading->temperature === null
        ) {
            throw new InvalidArgumentException(
                'At least one soil sensor measurement (pH, moisture, temperature, or EC) is required to generate a crop recommendation.'
            );
        }

        $assessment ??= $sample->latestAssessment;
        $climateContext = $this->seasonalClimateService->fetchSeasonalContext($sample);
        $prediction = $this->cropPredictionService->predict($reading, $climateContext, $sample, $assessment);

        $guardrails = (array) config('crop_ml.guardrails', []);
        $isMoistureCalibrated = $this->cropSuitabilityService->isMoistureCalibrated($reading);

        // Preload catalog lookup once for alias resolution (no N+1 queries)
        $catalogProfiles = CropProfile::pluck('id', 'name')->all();

        $annotatedTop = [];
        foreach ((array) ($prediction['top_predictions'] ?? []) as $entry) {
            $cropKey = strtolower((string) ($entry['crop'] ?? ''));
            $spec = $guardrails[$cropKey] ?? null;
            $aliasName = $spec['catalog_alias'] ?? $entry['display_name'] ?? null;
            $catalogCropName = is_string($aliasName) && isset($catalogProfiles[$aliasName])
                ? $aliasName
                : null;

            [$guardrailStatus, $conflictReasons] = $this->evaluateGuardrails(
                $reading,
                $isMoistureCalibrated,
                $spec,
                (bool) ($prediction['fallback_used'] ?? false)
            );

            $annotatedTop[] = [
                'crop' => $cropKey,
                'display_name' => (string) ($entry['display_name'] ?? $spec['display_name'] ?? ucfirst($cropKey)),
                'probability' => round((float) ($entry['probability'] ?? 0.0), 4),
                'guardrail_status' => $guardrailStatus,
                'conflict_reasons' => $conflictReasons,
                'catalog_crop_name' => $catalogCropName,
                'citation' => $spec['citation'] ?? 'FAO / DA-BAR',
            ];
        }

        return DB::transaction(function () use ($reading, $assessment, $prediction, $annotatedTop, $climateContext): CropRecommendation {
            $topEntry = $annotatedTop[0] ?? null;

            return CropRecommendation::create([
                'reading_id' => $reading->id,
                'soil_assessment_id' => $assessment?->id,
                'predicted_crop' => $topEntry['display_name'] ?? $prediction['predicted_crop_display'] ?? $prediction['predicted_crop'],
                'confidence' => $prediction['confidence'],
                'low_confidence' => (bool) ($prediction['low_confidence'] ?? false),
                'top_predictions' => $annotatedTop,
                'climate_context' => $climateContext,
                'model_version' => $prediction['model_version'],
                'fallback_used' => (bool) ($prediction['fallback_used'] ?? false),
                'fallback_reason' => $prediction['fallback_reason'] ?? null,
            ]);
        });
    }

    /**
     * Evaluate deterministic FAO/EcoCrop bounds against actual ESP32 soil measurements.
     *
     * @return array{0: string, 1: list<string>}
     */
    protected function evaluateGuardrails(
        SensorReading $reading,
        bool $isMoistureCalibrated,
        ?array $spec,
        bool $fallbackUsed
    ): array {
        if ($spec === null) {
            return [$fallbackUsed ? 'caution' : 'aligned', []];
        }

        $conflicts = [];
        $cautions = [];

        if ($reading->ph !== null) {
            $ph = (float) $reading->ph;
            if ($ph < (float) $spec['min_ph'] || $ph > (float) $spec['max_ph']) {
                $conflicts[] = sprintf(
                    'Soil pH %.1f is outside %s limit (%.1f–%.1f).',
                    $ph,
                    $spec['display_name'],
                    (float) $spec['min_ph'],
                    (float) $spec['max_ph']
                );
            }
        } else {
            $cautions[] = 'Soil pH was not measured.';
        }

        if ($reading->ec !== null) {
            $ec = (float) $reading->ec;
            if ($ec > (float) $spec['max_ec']) {
                $conflicts[] = sprintf(
                    'Measured salinity EC %.2f mS/cm exceeds %s max tolerance (%.1f mS/cm).',
                    $ec,
                    $spec['display_name'],
                    (float) $spec['max_ec']
                );
            }
        } else {
            $cautions[] = 'Salinity (EC) is not measured.';
        }

        if ($isMoistureCalibrated && $reading->moisture !== null) {
            $moisture = (float) $reading->moisture;
            $minM = (float) $spec['min_moisture'];
            $maxM = (float) $spec['max_moisture'];
            if ($moisture < $minM || $moisture > $maxM) {
                $conflicts[] = sprintf(
                    'Soil moisture %.0f%% is outside %s target band (%.0f–%.0f%%).',
                    $moisture,
                    $spec['display_name'],
                    $minM,
                    $maxM
                );
            }
        } else {
            $cautions[] = 'Soil moisture is uncalibrated (' . ($reading->moisture_unit ?: 'missing') . ').';
        }

        if ($reading->temperature !== null) {
            $temp = (float) $reading->temperature;
            if ($temp < (float) $spec['min_temp'] || $temp > (float) $spec['max_temp']) {
                $conflicts[] = sprintf(
                    'Soil temperature %.1f°C is outside %s tolerance (%.0f–%.0f°C).',
                    $temp,
                    $spec['display_name'],
                    (float) $spec['min_temp'],
                    (float) $spec['max_temp']
                );
            }
        } else {
            $cautions[] = 'Soil temperature was not measured.';
        }

        if ($conflicts !== []) {
            return ['conflict', $conflicts];
        }

        if ($cautions !== [] || $fallbackUsed) {
            return ['caution', $cautions];
        }

        return ['aligned', []];
    }
}
