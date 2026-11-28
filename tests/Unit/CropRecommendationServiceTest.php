<?php

namespace Tests\Unit;

use App\Models\CropRecommendation;
use App\Models\SensorReading;
use App\Models\SoilSample;
use App\Services\CropRecommendationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CropRecommendationServiceTest extends TestCase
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

        Config::set('crop_ml.climate.open_meteo_archive_url', 'https://archive-api.open-meteo.test/v1/archive');
    }

    public function test_applies_fao_ec_and_ph_guardrails_and_maps_maize_to_sweet_corn_catalog(): void
    {
        Http::fake([
            'https://archive-api.open-meteo.test/*' => Http::response([
                'daily' => [
                    'temperature_2m_mean' => [23.5, 24.0],
                    'relative_humidity_2m_mean' => [65.0, 67.0],
                    'precipitation_sum' => [42.0, 46.0],
                ],
            ], 200),
            'http://ml.soilsense.test/predict-crop' => Http::response([
                'predicted_crop' => 'maize',
                'predicted_crop_display' => 'Sweet Corn (Maize)',
                'confidence' => 0.84,
                'low_confidence' => false,
                'top_predictions' => [
                    ['crop' => 'maize', 'display_name' => 'Sweet Corn (Maize)', 'probability' => 0.84],
                    ['crop' => 'kidneybeans', 'display_name' => 'Kidney Beans', 'probability' => 0.11],
                    ['crop' => 'cotton', 'display_name' => 'Cotton', 'probability' => 0.05],
                ],
                'model_version' => '1.0.0',
                'warnings' => [],
            ], 200),
        ]);

        $sample = SoilSample::create([
            'sample_code' => 'SS-CROP-UNIT-01',
            'name' => 'Saline Maize Test',
            'location' => 'Tarlac',
            'collected_at' => now(),
            'testing_method' => 'In-situ probe',
            'source_type' => 'live',
            'assessment_status' => 'reviewed',
        ]);

        // High EC (2.6 mS/cm) exceeds Sweet Corn max_ec (2.5) & kidneybeans max_ec (1.0), while Cotton (7.7) aligns
        $reading = SensorReading::create([
            'soil_sample_id' => $sample->id,
            'ph' => 6.4,
            'ec' => 2.6,
            'ec_unit' => 'mS/cm',
            'moisture' => 52.0,
            'moisture_unit' => '% VWC',
            'temperature' => 25.0,
            'is_valid' => true,
            'recorded_at' => now(),
            'data_source' => 'live',
        ]);

        $rec = app(CropRecommendationService::class)->recommend($sample, $reading);

        $this->assertInstanceOf(CropRecommendation::class, $rec);
        $this->assertDatabaseCount('crop_recommendations', 1);
        $this->assertFalse($rec->fallback_used);
        $this->assertSame('Sweet Corn (Maize)', $rec->predicted_crop);
        $this->assertSame('Sweet Corn', $rec->top_predictions[0]['catalog_crop_name']);
        $this->assertSame('conflict', $rec->top_predictions[0]['guardrail_status']);
        $this->assertStringContainsString('EC 2.60 mS/cm', $rec->top_predictions[0]['conflict_reasons'][0]);
        // AUD-35: kidneybeans is no longer mis-aliased to String Beans
        $this->assertNull($rec->top_predictions[1]['catalog_crop_name']);
        $this->assertSame('conflict', $rec->top_predictions[1]['guardrail_status']);
        $this->assertSame('aligned', $rec->top_predictions[2]['guardrail_status']);
    }

    public function test_fallback_candidates_still_enforce_catalog_fao_guardrails(): void
    {
        Config::set('crop_ml.ml_service.api_key', '');
        Http::fake([
            'https://archive-api.open-meteo.test/*' => Http::response([
                'daily' => [
                    'temperature_2m_mean' => [27.0],
                    'relative_humidity_2m_mean' => [80.0],
                    'precipitation_sum' => [90.0],
                ],
            ], 200),
        ]);

        $sample = SoilSample::create([
            'sample_code' => 'SS-CROP-UNIT-02',
            'name' => 'Acid Saline Stress',
            'location' => 'Laguna',
            'collected_at' => now(),
            'testing_method' => 'In-situ probe',
            'source_type' => 'live',
            'assessment_status' => 'preliminary',
        ]);

        $reading = SensorReading::create([
            'soil_sample_id' => $sample->id,
            'ph' => 4.2,
            'ec' => 5.0,
            'ec_unit' => 'mS/cm',
            'moisture' => 55.0,
            'moisture_unit' => '% VWC',
            'temperature' => 26.0,
            'is_valid' => true,
            'recorded_at' => now(),
            'data_source' => 'live',
        ]);

        $rec = app(CropRecommendationService::class)->recommend($sample, $reading);

        $this->assertTrue($rec->fallback_used);
        $this->assertNotEmpty($rec->top_predictions);
        $this->assertSame('conflict', $rec->top_predictions[0]['guardrail_status']);
        $this->assertNotEmpty($rec->top_predictions[0]['conflict_reasons']);
    }
}
