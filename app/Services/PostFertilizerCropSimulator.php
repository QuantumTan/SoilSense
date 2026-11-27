<?php

namespace App\Services;

use App\Models\CropProfile;
use App\Models\CropRecommendation;
use App\Models\FertilizerRecommendation;
use App\Models\SensorReading;
use App\Models\SoilSample;
use Illuminate\Support\Collection;

class PostFertilizerCropSimulator
{
    private const TIER_RANK = [
        CropSuitabilityService::TIER_STRONG_MATCH => 3,
        CropSuitabilityService::TIER_POTENTIAL_MATCH => 2,
        CropSuitabilityService::TIER_LIMITED_MATCH => 1,
        CropSuitabilityService::TIER_INSUFFICIENT_DATA => 0,
    ];

    public function __construct(
        protected CropSuitabilityService $cropSuitabilityService,
        protected CropPredictionService $cropPredictionService
    ) {}

    /**
     * Estimate post-treatment soil pH and root-zone salinity EC shifts after applying the
     * recommended fertilizer, then re-evaluate crop suitability and ML climate predictions
     * without altering stored sensor telemetry or claiming unmeasured N-P-K levels.
     *
     * @param Collection<int, CropProfile>|null $allCrops
     */
    public function simulate(
        SoilSample $sample,
        ?SensorReading $reading,
        ?FertilizerRecommendation $fertilizer,
        ?CropRecommendation $cropRecommendation = null,
        ?Collection $allCrops = null
    ): ?array {
        if ($reading === null || $fertilizer === null) {
            return null;
        }

        if ($reading->ph === null && $reading->ec === null) {
            return null;
        }

        $allCrops ??= CropProfile::with('requirements')->get();
        if ($allCrops->isEmpty()) {
            return null;
        }

        $product = (string) $fertilizer->predicted_fertilizer;
        $dose = max(0.0, (float) ($fertilizer->dose_kg_ha ?? 0.0));
        $splitSchedule = is_array($fertilizer->split_schedule) ? $fertilizer->split_schedule : [];
        $firstAppDose = isset($splitSchedule[0]['dose_kg_ha']) ? (float) $splitSchedule[0]['dose_kg_ha'] : $dose;

        [$phDelta, $ecDelta, $mechanismNote] = $this->estimateChemistryShift(
            $product,
            $reading->ph !== null ? (float) $reading->ph : null,
            $reading->ec !== null ? (float) $reading->ec : null,
            $firstAppDose,
            $sample->soil_type
        );

        $projectedReading = clone $reading;
        $projectedPh = $reading->ph !== null
            ? round(max(0.0, min(14.0, ((float) $reading->ph) + $phDelta)), 2)
            : null;
        $projectedEc = $reading->ec !== null
            ? round(max(0.0, min(30.0, ((float) $reading->ec) + $ecDelta)), 2)
            : null;

        $projectedReading->ph = $projectedPh;
        $projectedReading->ec = $projectedEc;

        $beforeEvaluations = collect($this->cropSuitabilityService->evaluateAllCrops($allCrops, $reading))
            ->keyBy('crop_id');
        $afterEvaluations = collect($this->cropSuitabilityService->evaluateAllCrops($allCrops, $projectedReading));
        $cropsById = $allCrops->keyBy('id');

        $unlocked = [];
        $salinityWarnings = [];
        $topPostTreatment = [];

        foreach ($afterEvaluations as $after) {
            $cropId = $after['crop_id'] ?? null;
            if ($cropId === null) {
                continue;
            }
            $before = $beforeEvaluations->get($cropId);
            $cropModel = $cropsById->get($cropId);
            if (!$cropModel) {
                continue;
            }

            $beforeTier = $before['suitability_tier'] ?? CropSuitabilityService::TIER_INSUFFICIENT_DATA;
            $afterTier = $after['suitability_tier'];
            $beforeScore = (float) ($before['match_score'] ?? 0.0);
            $afterScore = (float) ($after['match_score'] ?? 0.0);

            $rankImproved = (self::TIER_RANK[$afterTier] ?? 0) > (self::TIER_RANK[$beforeTier] ?? 0);
            $scoreImproved = ($afterScore - $beforeScore) >= 4.0;

            if ($rankImproved || $scoreImproved) {
                $unlocked[] = [
                    'name' => $cropModel->name,
                    'image' => $cropModel->image_url,
                    'before_tier' => $beforeTier,
                    'after_tier' => $afterTier,
                    'before_score' => round($beforeScore, 1),
                    'after_score' => round($afterScore, 1),
                    'score_gain' => round($afterScore - $beforeScore, 1),
                ];
            }

            $maxEc = $cropModel->requirements?->max_ec !== null ? (float) $cropModel->requirements->max_ec : null;
            if ($projectedEc !== null && $maxEc !== null && $projectedEc > $maxEc && ($before['ec_status'] ?? '') !== 'limiting') {
                $salinityWarnings[] = [
                    'name' => $cropModel->name,
                    'max_ec' => $maxEc,
                    'projected_ec' => $projectedEc,
                ];
            }

            if (in_array($afterTier, [CropSuitabilityService::TIER_STRONG_MATCH, CropSuitabilityService::TIER_POTENTIAL_MATCH], true)) {
                $topPostTreatment[] = [
                    'name' => $cropModel->name,
                    'scientific' => $cropModel->scientific_name,
                    'category' => $cropModel->category,
                    'image' => $cropModel->image_url,
                    'tier' => $afterTier,
                    'tone' => $after['tone'],
                    'score' => round($afterScore, 1),
                    'tier_changed' => $rankImproved,
                    'before_tier' => $beforeTier,
                ];
            }
        }

        usort($unlocked, fn ($a, $b) => $b['score_gain'] <=> $a['score_gain']);

        // Optionally inspect shifted ML crop ranking using persisted climate context (no external HTTP wait when fallback)
        $projectedMl = null;
        $climateContext = is_array($cropRecommendation?->climate_context) ? $cropRecommendation->climate_context : null;
        if ($climateContext !== null && $projectedPh !== null && $this->cropSuitabilityService->isMoistureCalibrated($projectedReading)) {
            try {
                $projectedMl = $this->cropPredictionService->predict($projectedReading, $climateContext, $sample);
            } catch (\Throwable $e) {
                $projectedMl = null;
            }
        }

        return [
            'fertilizer' => $product,
            'dose_kg_ha' => $dose,
            'first_application_kg_ha' => round($firstAppDose, 1),
            'before_ph' => $reading->ph !== null ? round((float) $reading->ph, 2) : null,
            'after_ph' => $projectedPh,
            'ph_delta' => round($phDelta, 2),
            'before_ec' => $reading->ec !== null ? round((float) $reading->ec, 2) : null,
            'after_ec' => $projectedEc,
            'ec_delta' => round($ecDelta, 2),
            'mechanism_note' => $mechanismNote,
            'unlocked_crops' => array_slice($unlocked, 0, 4),
            'top_post_treatment_crops' => array_slice($topPostTreatment, 0, 4),
            'salinity_warnings' => array_slice($salinityWarnings, 0, 4),
            'projected_ml' => $projectedMl,
        ];
    }

    /**
     * Estimate conservative pH buffer and transient root-zone salinity EC shift from product chemistry.
     *
     * @return array{0: float, 1: float, 2: string}
     */
    protected function estimateChemistryShift(
        string $product,
        ?float $ph,
        ?float $ec,
        float $firstAppDoseKgHa,
        ?string $soilType
    ): array {
        $bufferScale = match (strtolower((string) $soilType)) {
            'sandy' => 1.2,
            'clay' => 0.8,
            default => 1.0,
        };
        $doseRatio = min(1.5, max(0.25, $firstAppDoseKgHa / 120.0));

        if ($product === 'Compost') {
            $phShift = ($ph !== null && $ph < 6.0) ? round(min(0.8, 0.55 * $bufferScale), 2) : 0.15;
            $ecShift = $ec !== null ? round(0.08 * $doseRatio, 2) : 0.0;
            return [
                $phShift,
                $ecShift,
                'Organic matter incorporation buffers acidic root zones toward near-neutral pH with minimal salt buildup.',
            ];
        }

        if ($product === 'Zinc Sulphate') {
            $phShift = ($ph !== null && $ph > 7.3) ? round(-0.45 * $bufferScale, 2) : -0.15;
            $ecShift = $ec !== null ? round(0.18 * $doseRatio, 2) : 0.0;
            return [
                $phShift,
                $ecShift,
                'Acid-forming sulfate lowers alkaline soil pH slightly while relieving micronutrient lockup.',
            ];
        }

        // Granular salt-index fertilizers (Urea, DAP, MOP, NPK, SSP)
        $saltFactor = match ($product) {
            'MOP' => 0.42,
            'Urea' => 0.30,
            'NPK' => 0.32,
            'DAP' => 0.24,
            default => 0.20,
        };
        $phDrift = ($ph !== null && $ph > 6.2) ? -0.12 : 0.0;
        $ecShift = $ec !== null ? round($saltFactor * $doseRatio, 2) : 0.0;

        return [
            $phDrift,
            $ecShift,
            "Applies {$product} to address primary crop nutrient demand; models transient root-zone EC increase from soluble salts while soil N-P-K remains unmeasured.",
        ];
    }
}
