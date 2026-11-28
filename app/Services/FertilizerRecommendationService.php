<?php

namespace App\Services;

use App\Models\CropProfile;
use App\Models\FertilizerRecommendation;
use App\Models\SensorReading;
use App\Models\SoilAssessment;
use App\Models\SoilSample;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

class FertilizerRecommendationService
{
    public function __construct(
        protected CropSuitabilityService $cropSuitabilityService,
        protected FertilizerPredictionService $predictionService,
        protected FertilizerDosageCalculator $dosageCalculator,
        protected RainGuardService $rainGuardService
    ) {}

    /**
     * Generate and persist a fertilizer recommendation for the top suitable crop (or explicit crop override)
     * directly from SoilSense's 4-sensor telemetry and Open-Meteo 72h Rain Guard.
     */
    public function recommend(
        SoilSample $sample,
        ?SensorReading $reading = null,
        ?SoilAssessment $assessment = null,
        ?string $crop = null,
        ?array $rainAdvisory = null
    ): FertilizerRecommendation {
        return $this->recommendTopCrops($sample, $reading, $assessment, 1, $crop, $rainAdvisory)->first();
    }

    /**
     * Generate and persist fertilizer recommendations for up to $topN ranked crops (or a single specified crop).
     * External weather/ML HTTP calls run completely outside DB transactions to prevent SQLite write-lock contention.
     *
     * @return Collection<int, FertilizerRecommendation>
     */
    public function recommendTopCrops(
        SoilSample $sample,
        ?SensorReading $reading = null,
        ?SoilAssessment $assessment = null,
        int $topN = 1,
        ?string $crop = null,
        ?array $rainAdvisory = null
    ): Collection {
        $reading ??= $sample->latestReading;
        if ($reading === null) {
            throw new InvalidArgumentException('A sensor reading is required to generate a fertilizer recommendation.');
        }

        if (
            $reading->ph === null
            && $reading->ec === null
            && $reading->moisture === null
            && $reading->temperature === null
        ) {
            throw new InvalidArgumentException(
                'At least one soil sensor measurement (pH, moisture, temperature, or EC) is required to generate a fertilizer recommendation.'
            );
        }

        $targetCrops = $this->resolveTargetCrops($sample, $reading, $assessment, max(1, $topN), $crop);
        $rainAdvisory ??= $this->rainGuardService->assess($sample);

        $preparedRows = [];
        $hasFallbackReasonCol = Schema::hasColumn('fertilizer_recommendations', 'fallback_reason');

        foreach ($targetCrops as $targetCrop) {
            $prediction = $this->predictionService->predict($reading, $targetCrop, $sample);

            $dosage = $this->dosageCalculator->calculate(
                $prediction['predicted_fertilizer'],
                $targetCrop,
                $reading
            );

            $row = [
                'reading_id' => $reading->id,
                'crop' => $targetCrop,
                'predicted_fertilizer' => $prediction['predicted_fertilizer'],
                'confidence' => $prediction['confidence'],
                'top_predictions' => $prediction['top_predictions'],
                'dose_kg_ha' => $dosage['dose_kg_ha'],
                'split_schedule' => $dosage['split_schedule'],
                'rain_advisory' => $rainAdvisory,
                'model_version' => $prediction['model_version'],
                'fallback_used' => $prediction['fallback_used'],
            ];

            if ($hasFallbackReasonCol) {
                $row['fallback_reason'] = $prediction['fallback_reason'] ?? null;
            }

            $preparedRows[] = $row;
        }

        return DB::transaction(function () use ($preparedRows): Collection {
            $recommendations = collect();

            foreach ($preparedRows as $row) {
                $recommendations->push(FertilizerRecommendation::create($row));
            }

            return $recommendations;
        });
    }

    /**
     * Determine target crops from explicit override, existing SoilAssessment evaluations, or CropSuitabilityService.
     *
     * @return list<string>
     */
    protected function resolveTargetCrops(
        SoilSample $sample,
        SensorReading $reading,
        ?SoilAssessment $assessment,
        int $topN,
        ?string $cropOverride
    ): array {
        if ($cropOverride !== null && trim($cropOverride) !== '') {
            return [trim($cropOverride)];
        }

        $assessment ??= $sample->latestAssessment;

        if ($assessment !== null) {
            $evaluations = $assessment->getOrderedCropEvaluations();

            if ($evaluations->isNotEmpty()) {
                $names = $evaluations
                    ->filter(fn ($eval) => $eval->crop !== null && trim((string) $eval->crop->name) !== '')
                    ->map(fn ($eval) => (string) $eval->crop->name)
                    ->unique()
                    ->take($topN)
                    ->values()
                    ->all();

                if ($names !== []) {
                    return $names;
                }
            }
        }

        $crops = CropProfile::with('requirements')->get();
        if ($crops->isEmpty()) {
            throw new RuntimeException('No crop profiles are available to determine a target crop.');
        }

        $evaluated = $this->cropSuitabilityService->evaluateAllCrops($crops, $reading);
        $names = collect($evaluated)
            ->pluck('crop_name')
            ->filter(fn ($name) => is_string($name) && trim($name) !== '')
            ->unique()
            ->take($topN)
            ->values()
            ->all();

        if ($names === []) {
            throw new RuntimeException('Unable to determine a target crop from available crop evaluations.');
        }

        return $names;
    }
}
