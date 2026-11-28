<?php

namespace Tests\Unit;

use App\Models\FertilizerRecommendation;
use App\Models\SensorReading;
use App\Models\SoilSample;
use App\Services\FertilizerRecommendationService;
use App\Services\SoilAssessmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class FertilizerRecommendationServiceTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        Config::set('fertilizer.ml_service', [
            'url' => 'http://ml.soilsense.test',
            'api_key' => 'test-ml-api-key',
            'timeout_seconds' => 4,
            'retry_times' => 0,
            'low_confidence_threshold' => 0.55,
            'circuit_breaker_seconds' => 60,
        ]);
        Config::set('fertilizer.rain_guard.open_meteo_url', 'https://api.open-meteo.test/v1/forecast');
    }

    public function test_throws_when_reading_or_telemetry_is_missing(): void
    {
        $service = app(FertilizerRecommendationService::class);
        $sample = SoilSample::create([
            'sample_code' => 'SS-FERT-UNIT-EMPTY',
            'name' => 'Blank Sample',
            'collected_at' => now(),
            'testing_method' => 'manual_entry',
            'source_type' => 'manual',
            'assessment_status' => 'incomplete',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $service->recommend($sample);
    }

    public function test_persists_recommendation_with_ordered_top_crop_fallback_reason_and_prefetched_rain(): void
    {
        Http::fake([
            'http://ml.soilsense.test/predict' => Http::response(['detail' => 'Service down'], 503),
        ]);

        $sample = SoilSample::where('sample_code', 'SS-2025-016')->firstOrFail();
        $reading = $sample->latestReading()->firstOrFail();
        $assessment = app(SoilAssessmentService::class)->evaluateSample($sample, $reading);
        $expectedTopCrop = $assessment->getOrderedCropEvaluations()->first()->crop->name;

        $prefetchedRain = [
            'status' => 'proceed',
            'api_failed' => false,
            'precipitation_sum_mm' => 0.5,
            'max_precipitation_probability' => 15,
            'location_label' => 'Greenhouse 2',
            'message' => 'Prefetched favorable outlook.',
        ];

        $rec = app(FertilizerRecommendationService::class)->recommend(
            $sample,
            $reading,
            $assessment,
            null,
            $prefetchedRain
        );

        $this->assertInstanceOf(FertilizerRecommendation::class, $rec);
        $this->assertSame($expectedTopCrop, $rec->crop);
        $this->assertTrue($rec->fallback_used);
        $this->assertStringContainsString('HTTP 503', (string) $rec->fallback_reason);
        $this->assertSame('proceed', $rec->rain_advisory['status']);
        $this->assertDatabaseHas('fertilizer_recommendations', [
            'id' => $rec->id,
            'crop' => $expectedTopCrop,
            'fallback_used' => 1,
        ]);

        // Only ML /predict was called; Rain Guard used prefetched advisory
        Http::assertSentCount(1);
    }

    public function test_recommend_top_crops_generates_distinct_recommendations_for_top_n_crops(): void
    {
        Http::fake([
            'http://ml.soilsense.test/predict' => Http::response([
                'predicted_fertilizer' => 'NPK',
                'confidence' => 0.87,
                'low_confidence' => false,
                'top_predictions' => [
                    ['fertilizer' => 'NPK', 'probability' => 0.87],
                    ['fertilizer' => 'Urea', 'probability' => 0.09],
                    ['fertilizer' => 'DAP', 'probability' => 0.04],
                ],
                'model_version' => 'rf-4sensor-v1.0',
            ], 200),
            'https://api.open-meteo.test/*' => Http::response([
                'hourly' => [
                    'time' => [now()->startOfHour()->format('Y-m-d\TH:i')],
                    'precipitation' => [0.0],
                    'precipitation_probability' => [10],
                ],
            ], 200),
        ]);

        $sample = SoilSample::where('sample_code', 'SS-2025-016')->firstOrFail();
        $reading = $sample->latestReading()->firstOrFail();

        $results = app(FertilizerRecommendationService::class)->recommendTopCrops(
            $sample,
            $reading,
            $sample->latestAssessment,
            3
        );

        $this->assertCount(3, $results);
        $this->assertCount(3, $results->pluck('crop')->unique());
        $this->assertFalse($results->first()->fallback_used);
        $this->assertNull($results->first()->fallback_reason);
    }
}
