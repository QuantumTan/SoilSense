<?php

namespace App\Services;

use App\Models\AssessmentCropEvaluation;
use App\Models\CropProfile;
use App\Models\CropRecommendation;
use App\Models\FertilizerRecommendation;
use App\Models\SensorReading;
use App\Models\SoilSample;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class PostFertilizerCropSimulator
{
    private const CACHE_TTL_SECONDS = 3600;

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
     * recommended fertilizer, then re-evaluate crop suitability and optional cached/live ML climate predictions
     * without altering stored sensor telemetry or claiming unmeasured N-P-K levels.
     *
     * @param Collection<int, CropProfile>|null $allCrops
     * @param Collection<int, AssessmentCropEvaluation>|null $beforeEvaluationModels
     */
    public function simulate(
        SoilSample $sample,
        ?SensorReading $reading,
        ?FertilizerRecommendation $fertilizer,
        ?CropRecommendation $cropRecommendation = null,
        ?Collection $allCrops = null,
        ?Collection $beforeEvaluationModels = null,
        bool $allowLiveMlCall = false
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

        $canUseSimulationCache = $reading->id !== null && $fertilizer->id !== null;
        $simCacheKey = $canUseSimulationCache
            ? $this->buildSimulationCacheKey($reading, $fertilizer, $cropRecommendation, $allCrops->count())
            : null;

        if ($simCacheKey !== null) {
            $cached = Cache::get($simCacheKey);
            if (is_array($cached) && (!$allowLiveMlCall || !($cached['projected_ml_stale'] ?? false))) {
                return $cached;
            }
        }

        $product = (string) $fertilizer->predicted_fertilizer;
        $dose = max(0.0, (float) ($fertilizer->dose_kg_ha ?? 0.0));
        $splitSchedule = is_array($fertilizer->split_schedule) ? $fertilizer->split_schedule : [];
        $firstAppDose = isset($splitSchedule[0]['dose_kg_ha'])
            ? max(0.0, (float) $splitSchedule[0]['dose_kg_ha'])
            : $dose;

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

        $beforeEvaluations = $this->resolveBeforeEvaluations($sample, $reading, $allCrops, $beforeEvaluationModels);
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

        $projectedMl = null;
        $projectedMlStale = false;
        $climateContext = is_array($cropRecommendation?->climate_context) ? $cropRecommendation->climate_context : null;

        if ($climateContext !== null && $projectedPh !== null && $this->cropSuitabilityService->isMoistureCalibrated($projectedReading)) {
            $mlCacheKey = $this->buildProjectedMlCacheKey($projectedPh, $climateContext);
            $cachedMl = Cache::get($mlCacheKey);

            if (is_array($cachedMl)) {
                $projectedMl = $cachedMl;
            } elseif ($allowLiveMlCall) {
                try {
                    $assessment = $sample->relationLoaded('latestAssessment') ? $sample->latestAssessment : null;
                    $projectedMl = $this->cropPredictionService->predict($projectedReading, $climateContext, $sample, $assessment);
                    Cache::put($mlCacheKey, $projectedMl, self::CACHE_TTL_SECONDS);
                } catch (\Throwable $e) {
                    Log::warning('Post-fertilizer projected ML crop inference failed', [
                        'sample_id' => $sample->id,
                        'reading_id' => $reading->id,
                        'exception' => $e::class,
                        'message' => $e->getMessage(),
                    ]);
                    $projectedMl = null;
                }
            } else {
                // Skip synchronous live /predict-crop HTTP call during GET report reads
                $projectedMlStale = true;
            }
        }

        $result = [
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
            'projected_ml_stale' => $projectedMlStale,
        ];

        if ($simCacheKey !== null) {
            Cache::put($simCacheKey, $result, self::CACHE_TTL_SECONDS);
        }

        return $result;
    }

    /**
     * Reuse already-persisted assessment evaluations when provided or eager-loaded on the sample
     * to avoid re-evaluating all 40 crops twice on report reads.
     *
     * @param Collection<int, CropProfile> $allCrops
     * @param Collection<int, AssessmentCropEvaluation>|null $beforeEvaluationModels
     * @return Collection<int, array<string, mixed>>
     */
    protected function resolveBeforeEvaluations(
        SoilSample $sample,
        SensorReading $reading,
        Collection $allCrops,
        ?Collection $beforeEvaluationModels
    ): Collection {
        $models = $beforeEvaluationModels;
        if (($models === null || $models->isEmpty()) && $sample->relationLoaded('latestAssessment')) {
            $assessment = $sample->latestAssessment;
            if ($assessment !== null && $assessment->relationLoaded('cropEvaluations')) {
                $models = $assessment->cropEvaluations;
            }
        }

        if ($models !== null && $models->isNotEmpty() && $models->count() >= $allCrops->count()) {
            return $models->mapWithKeys(fn ($eval) => [
                $eval->crop_profile_id => [
                    'crop_id' => $eval->crop_profile_id,
                    'suitability_tier' => $eval->suitability_tier,
                    'match_score' => $eval->match_score,
                    'ec_status' => $eval->ec_status,
                ],
            ]);
        }

        return collect($this->cropSuitabilityService->evaluateAllCrops($allCrops, $reading))
            ->keyBy('crop_id');
    }

    protected function buildSimulationCacheKey(
        SensorReading $reading,
        FertilizerRecommendation $fertilizer,
        ?CropRecommendation $cropRecommendation,
        int $cropCount
    ): string {
        return sprintf(
            'sim:post_fert:r%d:u%d:f%d:c%d:n%d',
            $reading->id,
            $reading->updated_at?->getTimestamp() ?? 0,
            $fertilizer->id,
            $cropRecommendation?->id ?? 0,
            $cropCount
        );
    }

    /**
     * @param array<string, mixed> $climateContext
     */
    protected function buildProjectedMlCacheKey(float $projectedPh, array $climateContext): string
    {
        return 'sim:projected_ml:' . sha1((string) json_encode([
            round($projectedPh, 2),
            round((float) ($climateContext['mean_air_temp_c'] ?? 27.0), 2),
            round((float) ($climateContext['mean_humidity_pct'] ?? 80.0), 2),
            round((float) ($climateContext['seasonal_rainfall_mm'] ?? 120.0), 2),
        ]));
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
        if ($firstAppDoseKgHa <= 0.0) {
            return [
                0.0,
                0.0,
                "Zero initial {$product} application dose; no short-term soil pH or root-zone EC shift is projected.",
            ];
        }

        $bufferScale = match (strtolower((string) $soilType)) {
            'sandy' => 1.2,
            'clay' => 0.8,
            default => 1.0,
        };
        $doseRatio = min(1.5, max(0.25, $firstAppDoseKgHa / 120.0));

        if ($product === 'Compost') {
            $phShift = match (true) {
                $ph === null => 0.0,
                $ph < 6.0 => round(min(0.8, 0.55 * $bufferScale), 2),
                $ph < 6.8 => round(min(0.15, 6.8 - $ph), 2),
                default => 0.0,
            };
            $ecShift = $ec !== null ? round(0.08 * $doseRatio, 2) : 0.0;
            return [
                $phShift,
                $ecShift,
                'Organic matter incorporation buffers acidic root zones toward near-neutral pH with minimal salt buildup.',
            ];
        }

        if ($product === 'Zinc Sulphate') {
            $phShift = match (true) {
                $ph === null => 0.0,
                $ph > 7.3 => round(-0.45 * $bufferScale, 2),
                default => -0.15,
            };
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
