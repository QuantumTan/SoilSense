<?php

namespace App\Services;

use App\Models\CropProfile;
use App\Models\CropRecommendation;
use App\Models\CropRequirement;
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
     * External HTTP calls run strictly outside DB transactions.
     */
    public function recommend(
        SoilSample $sample,
        ?SensorReading $reading = null,
        ?SoilAssessment $assessment = null,
        ?array $climateContext = null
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
        $climateContext ??= $this->seasonalClimateService->fetchSeasonalContext($sample);
        $prediction = $this->cropPredictionService->predict($reading, $climateContext, $sample, $assessment);

        $guardrails = (array) config('crop_ml.guardrails', []);
        $isMoistureCalibrated = $this->cropSuitabilityService->isMoistureCalibrated($reading);

        // Preload catalog profiles + requirements once (single source of truth for aliased & fallback crops)
        $catalogByLowerName = CropProfile::with('requirements')
            ->get()
            ->keyBy(fn (CropProfile $crop) => strtolower(trim((string) $crop->name)));

        $annotatedTop = [];
        foreach ((array) ($prediction['top_predictions'] ?? []) as $entry) {
            $cropKey = strtolower(trim((string) ($entry['crop'] ?? '')));
            $spec = $guardrails[$cropKey] ?? null;

            $candidateAlias = $spec['catalog_alias']
                ?? ($entry['catalog_crop_name'] ?? null)
                ?? ($entry['display_name'] ?? null);

            $catalogCrop = is_string($candidateAlias) && trim($candidateAlias) !== ''
                ? $catalogByLowerName->get(strtolower(trim($candidateAlias)))
                : null;
            if ($catalogCrop === null && $cropKey !== '') {
                $catalogCrop = $catalogByLowerName->get(str_replace('_', ' ', $cropKey));
            }

            $catalogCropName = $catalogCrop?->name;
            $displayName = (string) ($entry['display_name'] ?? $spec['display_name'] ?? $catalogCropName ?? ucfirst($cropKey));

            $effectiveSpec = $this->resolveEffectiveGuardrailSpec(
                $displayName,
                $spec,
                $catalogCrop?->requirements
            );

            [$guardrailStatus, $conflictReasons] = $this->evaluateGuardrails(
                $reading,
                $isMoistureCalibrated,
                $effectiveSpec,
                (bool) ($prediction['fallback_used'] ?? false)
            );

            $annotatedTop[] = [
                'crop' => $cropKey,
                'display_name' => $displayName,
                'probability' => round((float) ($entry['probability'] ?? 0.0), 4),
                'guardrail_status' => $guardrailStatus,
                'conflict_reasons' => $conflictReasons,
                'catalog_crop_name' => $catalogCropName,
                'citation' => $effectiveSpec['citation'] ?? 'FAO / DA-BAR',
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
     * Build effective guardrail bounds preferring DB CropRequirement for catalog-linked crops
     * (single source of truth matching CropSeeder), falling back to config/crop_ml.php for non-catalog ML classes.
     *
     * @param array<string, mixed>|null $configSpec
     * @return array<string, mixed>|null
     */
    protected function resolveEffectiveGuardrailSpec(
        string $displayName,
        ?array $configSpec,
        ?CropRequirement $requirement
    ): ?array {
        if ($requirement === null && $configSpec === null) {
            return null;
        }

        if ($requirement === null) {
            return $configSpec;
        }

        return [
            'display_name' => $displayName,
            'min_ph' => $requirement->min_ph ?? ($configSpec['min_ph'] ?? null),
            'max_ph' => $requirement->max_ph ?? ($configSpec['max_ph'] ?? null),
            'max_ec' => $requirement->max_ec ?? ($configSpec['max_ec'] ?? null),
            'min_moisture' => $requirement->min_moisture ?? ($configSpec['min_moisture'] ?? null),
            'max_moisture' => $requirement->max_moisture ?? ($configSpec['max_moisture'] ?? null),
            'min_temp' => $requirement->min_temperature ?? ($configSpec['min_temp'] ?? null),
            'max_temp' => $requirement->max_temperature ?? ($configSpec['max_temp'] ?? null),
            'citation' => $requirement->source_citation ?: ($configSpec['citation'] ?? 'FAO / DA-BAR'),
        ];
    }

    /**
     * Evaluate deterministic FAO/EcoCrop bounds against actual ESP32 soil measurements.
     *
     * @param array<string, mixed>|null $spec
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

        $cropLabel = (string) ($spec['display_name'] ?? 'Crop');
        $conflicts = [];
        $cautions = [];

        if ($reading->ph !== null && isset($spec['min_ph'], $spec['max_ph'])) {
            $ph = (float) $reading->ph;
            if ($ph < (float) $spec['min_ph'] || $ph > (float) $spec['max_ph']) {
                $conflicts[] = sprintf(
                    'Soil pH %.1f is outside %s limit (%.1f–%.1f).',
                    $ph,
                    $cropLabel,
                    (float) $spec['min_ph'],
                    (float) $spec['max_ph']
                );
            }
        } elseif ($reading->ph === null) {
            $cautions[] = 'Soil pH was not measured.';
        }

        if ($reading->ec !== null && isset($spec['max_ec'])) {
            $ec = (float) $reading->ec;
            if ($ec > (float) $spec['max_ec']) {
                $conflicts[] = sprintf(
                    'Measured salinity EC %.2f mS/cm exceeds %s max tolerance (%.1f mS/cm).',
                    $ec,
                    $cropLabel,
                    (float) $spec['max_ec']
                );
            }
        } elseif ($reading->ec === null) {
            $cautions[] = 'Salinity (EC) is not measured.';
        }

        if ($isMoistureCalibrated && $reading->moisture !== null) {
            $moisture = (float) $reading->moisture;
            if ($moisture < 0.0 || $moisture > 100.0) {
                $conflicts[] = sprintf(
                    'Soil moisture %.1f%% is outside physical sensor bounds (0–100%%).',
                    $moisture
                );
            } elseif (isset($spec['min_moisture'], $spec['max_moisture'])) {
                $minM = (float) $spec['min_moisture'];
                $maxM = (float) $spec['max_moisture'];
                if ($moisture < $minM || $moisture > $maxM) {
                    $conflicts[] = sprintf(
                        'Soil moisture %.0f%% is outside %s target band (%.0f–%.0f%%).',
                        $moisture,
                        $cropLabel,
                        $minM,
                        $maxM
                    );
                }
            }
        } else {
            $cautions[] = 'Soil moisture is uncalibrated (' . ($reading->moisture_unit ?: 'missing') . ').';
        }

        if ($reading->temperature !== null && isset($spec['min_temp'], $spec['max_temp'])) {
            $temp = (float) $reading->temperature;
            if ($temp < (float) $spec['min_temp'] || $temp > (float) $spec['max_temp']) {
                $conflicts[] = sprintf(
                    'Soil temperature %.1f°C is outside %s tolerance (%.0f–%.0f°C).',
                    $temp,
                    $cropLabel,
                    (float) $spec['min_temp'],
                    (float) $spec['max_temp']
                );
            }
        } elseif ($reading->temperature === null) {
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
