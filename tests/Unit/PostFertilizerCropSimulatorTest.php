<?php

namespace Tests\Unit;

use App\Models\CropProfile;
use App\Models\CropRecommendation;
use App\Models\FertilizerRecommendation;
use App\Models\SensorReading;
use App\Models\SoilSample;
use App\Services\PostFertilizerCropSimulator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PostFertilizerCropSimulatorTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        Config::set('crop_ml.ml_service', [
            'url' => 'http://ml.soilsense.test',
            'api_key' => 'secret-crop-key',
            'timeout_seconds' => 4,
            'retry_times' => 0,
            'low_confidence_threshold' => 0.55,
            'circuit_breaker_seconds' => 60,
        ]);
    }

    public function test_compost_buffers_acid_soil_and_improves_suitability(): void
    {
        $simulator = app(PostFertilizerCropSimulator::class);

        $sample = new SoilSample([
            'sample_code' => 'TEST-ACID',
            'soil_type' => 'Loamy',
        ]);
        $reading = new SensorReading([
            'ph' => 5.1,
            'ec' => 0.45,
            'moisture' => 55.0,
            'moisture_unit' => '%',
            'temperature' => 27.0,
        ]);
        $fertilizer = new FertilizerRecommendation([
            'predicted_fertilizer' => 'Compost',
            'dose_kg_ha' => 200.0,
            'split_schedule' => [
                ['application_number' => 1, 'day_offset' => 0, 'dose_kg_ha' => 120.0],
            ],
        ]);

        $crops = CropProfile::with('requirements')->get();
        $result = $simulator->simulate($sample, $reading, $fertilizer, null, $crops);

        $this->assertNotNull($result);
        $this->assertSame('Compost', $result['fertilizer']);
        $this->assertGreaterThan(0.0, $result['ph_delta']);
        $this->assertGreaterThan(5.1, $result['after_ph']);
        $this->assertNotEmpty($result['unlocked_crops']);
        $this->assertNotEmpty($result['top_post_treatment_crops']);
    }

    public function test_zinc_sulphate_reduces_alkaline_soil_ph(): void
    {
        $simulator = app(PostFertilizerCropSimulator::class);

        $sample = new SoilSample(['soil_type' => 'Sandy']);
        $reading = new SensorReading([
            'ph' => 7.8,
            'ec' => 0.50,
            'moisture' => 50.0,
            'moisture_unit' => '%',
            'temperature' => 28.0,
        ]);
        $fertilizer = new FertilizerRecommendation([
            'predicted_fertilizer' => 'Zinc Sulphate',
            'dose_kg_ha' => 120.0,
            'split_schedule' => [
                ['application_number' => 1, 'day_offset' => 0, 'dose_kg_ha' => 120.0],
            ],
        ]);

        $result = $simulator->simulate($sample, $reading, $fertilizer);

        $this->assertNotNull($result);
        $this->assertLessThan(0.0, $result['ph_delta']);
        $this->assertLessThan(7.8, $result['after_ph']);
        $this->assertStringContainsString('alkaline', strtolower($result['mechanism_note']));
    }

    public function test_granular_mop_raises_ec_and_warns_salt_sensitive_crops(): void
    {
        $simulator = app(PostFertilizerCropSimulator::class);

        $sample = new SoilSample(['soil_type' => 'Loamy']);
        $reading = new SensorReading([
            'ph' => 6.4,
            'ec' => 1.35,
            'moisture' => 58.0,
            'moisture_unit' => '%',
            'temperature' => 27.5,
        ]);
        $fertilizer = new FertilizerRecommendation([
            'predicted_fertilizer' => 'MOP',
            'dose_kg_ha' => 150.0,
            'split_schedule' => [
                ['application_number' => 1, 'day_offset' => 0, 'dose_kg_ha' => 150.0],
            ],
        ]);

        $result = $simulator->simulate($sample, $reading, $fertilizer);

        $this->assertNotNull($result);
        $this->assertGreaterThan(0.0, $result['ec_delta']);
        $this->assertGreaterThan(1.5, $result['after_ec']);
        $this->assertNotEmpty($result['salinity_warnings']);
    }

    public function test_returns_null_when_ph_and_ec_are_missing(): void
    {
        $simulator = app(PostFertilizerCropSimulator::class);

        $sample = new SoilSample(['soil_type' => 'Loamy']);
        $reading = new SensorReading([
            'ph' => null,
            'ec' => null,
            'moisture' => 55.0,
            'moisture_unit' => '%',
            'temperature' => 27.0,
        ]);
        $fertilizer = new FertilizerRecommendation([
            'predicted_fertilizer' => 'Compost',
            'dose_kg_ha' => 100.0,
        ]);

        $this->assertNull($simulator->simulate($sample, $reading, $fertilizer));
    }

    public function test_null_ph_with_valid_ec_keeps_ph_delta_zero_without_inventing_ph(): void
    {
        $simulator = app(PostFertilizerCropSimulator::class);

        $sample = new SoilSample(['soil_type' => 'Loamy']);
        $reading = new SensorReading([
            'ph' => null,
            'ec' => 0.9,
            'moisture' => 55.0,
            'moisture_unit' => '%',
            'temperature' => 27.0,
        ]);
        $fertilizer = new FertilizerRecommendation([
            'predicted_fertilizer' => 'Compost',
            'dose_kg_ha' => 150.0,
            'split_schedule' => [
                ['application_number' => 1, 'day_offset' => 0, 'dose_kg_ha' => 150.0],
            ],
        ]);

        $result = $simulator->simulate($sample, $reading, $fertilizer);

        $this->assertNotNull($result);
        $this->assertNull($result['before_ph']);
        $this->assertNull($result['after_ph']);
        $this->assertSame(0.0, $result['ph_delta']);
        $this->assertGreaterThan(0.0, $result['ec_delta']);
    }

    public function test_zero_dose_produces_zero_ph_and_ec_shifts(): void
    {
        $simulator = app(PostFertilizerCropSimulator::class);

        $sample = new SoilSample(['soil_type' => 'Loamy']);
        $reading = new SensorReading([
            'ph' => 6.2,
            'ec' => 1.1,
            'moisture' => 55.0,
            'moisture_unit' => '%',
            'temperature' => 26.0,
        ]);
        $fertilizer = new FertilizerRecommendation([
            'predicted_fertilizer' => 'Urea',
            'dose_kg_ha' => 0.0,
            'split_schedule' => [],
        ]);

        $result = $simulator->simulate($sample, $reading, $fertilizer);

        $this->assertNotNull($result);
        $this->assertSame(0.0, $result['ph_delta']);
        $this->assertSame(0.0, $result['ec_delta']);
        $this->assertEquals(6.2, $result['after_ph']);
        $this->assertEquals(1.1, $result['after_ec']);
        $this->assertStringContainsString('Zero initial', $result['mechanism_note']);
    }

    public function test_compost_does_not_raise_ph_on_already_alkaline_soil(): void
    {
        $simulator = app(PostFertilizerCropSimulator::class);

        $sample = new SoilSample(['soil_type' => 'Sandy']);
        $reading = new SensorReading([
            'ph' => 7.6,
            'ec' => 0.8,
            'moisture' => 50.0,
            'moisture_unit' => '%',
            'temperature' => 27.0,
        ]);
        $fertilizer = new FertilizerRecommendation([
            'predicted_fertilizer' => 'Compost',
            'dose_kg_ha' => 1000.0,
            'split_schedule' => [
                ['application_number' => 1, 'day_offset' => 0, 'dose_kg_ha' => 150.0],
            ],
        ]);

        $result = $simulator->simulate($sample, $reading, $fertilizer);

        $this->assertNotNull($result);
        $this->assertSame(0.0, $result['ph_delta']);
        $this->assertEquals(7.6, $result['after_ph']);
    }

    public function test_projected_ml_skips_live_http_on_get_and_runs_when_allowed(): void
    {
        Http::fake([
            'http://ml.soilsense.test/predict-crop' => Http::response([
                'predicted_crop' => 'rice',
                'predicted_crop_display' => 'Rice',
                'confidence' => 0.88,
                'low_confidence' => false,
                'top_predictions' => [
                    ['crop' => 'rice', 'display_name' => 'Rice', 'probability' => 0.88],
                    ['crop' => 'banana', 'display_name' => 'Banana', 'probability' => 0.08],
                    ['crop' => 'coconut', 'display_name' => 'Coconut', 'probability' => 0.04],
                ],
                'model_version' => '1.0.0',
            ], 200),
        ]);

        $simulator = app(PostFertilizerCropSimulator::class);
        $sample = SoilSample::where('sample_code', 'SS-2025-016')->firstOrFail();
        $reading = $sample->latestReading()->firstOrFail();

        $fertilizer = FertilizerRecommendation::create([
            'reading_id' => $reading->id,
            'crop' => 'Tomato',
            'predicted_fertilizer' => 'Compost',
            'confidence' => 0.85,
            'top_predictions' => [['fertilizer' => 'Compost', 'probability' => 0.85]],
            'dose_kg_ha' => 1000.0,
            'split_schedule' => [['application_number' => 1, 'day_offset' => 0, 'dose_kg_ha' => 142.86]],
            'rain_advisory' => ['status' => 'proceed'],
            'model_version' => 'rf-4sensor-v1.0',
            'fallback_used' => false,
        ]);

        $cropRec = CropRecommendation::create([
            'reading_id' => $reading->id,
            'soil_assessment_id' => $sample->latestAssessment?->id,
            'predicted_crop' => 'Rice',
            'confidence' => 0.85,
            'low_confidence' => false,
            'top_predictions' => [['crop' => 'rice', 'display_name' => 'Rice', 'probability' => 0.85, 'guardrail_status' => 'aligned']],
            'climate_context' => [
                'mean_air_temp_c' => 27.0,
                'mean_humidity_pct' => 82.0,
                'seasonal_rainfall_mm' => 180.0,
            ],
            'model_version' => '1.0.0',
            'fallback_used' => false,
        ]);

        $allCrops = CropProfile::with('requirements')->get();

        // 1. Default GET mode (allowLiveMlCall=false): zero external HTTP calls, projected_ml_stale=true
        $getResult = $simulator->simulate($sample, $reading, $fertilizer, $cropRec, $allCrops, null, false);
        $this->assertNotNull($getResult);
        $this->assertNull($getResult['projected_ml']);
        $this->assertTrue($getResult['projected_ml_stale']);
        Http::assertNothingSent();

        // 2. Explicit POST/refresh mode (allowLiveMlCall=true): calls /predict-crop & caches result
        $liveResult = $simulator->simulate($sample, $reading, $fertilizer, $cropRec, $allCrops, null, true);
        $this->assertNotNull($liveResult['projected_ml']);
        $this->assertFalse($liveResult['projected_ml_stale']);
        $this->assertSame('rice', $liveResult['projected_ml']['predicted_crop']);
        Http::assertSentCount(1);

        // 3. Subsequent GET call hits simulation cache and keeps projected_ml without calling HTTP
        $cachedGetResult = $simulator->simulate($sample, $reading, $fertilizer, $cropRec, $allCrops, null, false);
        $this->assertNotNull($cachedGetResult['projected_ml']);
        $this->assertFalse($cachedGetResult['projected_ml_stale']);
        Http::assertSentCount(1);
    }
}
