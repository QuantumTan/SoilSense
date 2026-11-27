<?php

namespace Tests\Feature;

use App\Models\IotDevice;
use App\Models\SoilSample;
use App\Services\SoilAssessmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CropRecommendationIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;
    protected string $validToken = 'demo-esp32-token-2025';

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
        Config::set('fertilizer.ml_service.url', 'http://ml.soilsense.test');
        Config::set('fertilizer.ml_service.api_key', 'secret-crop-key');
        Config::set('fertilizer.rain_guard.open_meteo_url', 'https://api.open-meteo.test/v1/forecast');
    }

    private function fakeAllExternalApis(): void
    {
        Http::fake([
            'https://archive-api.open-meteo.test/*' => Http::response([
                'daily' => [
                    'temperature_2m_mean' => [27.0, 27.5],
                    'relative_humidity_2m_mean' => [82.0, 84.0],
                    'precipitation_sum' => [110.0, 120.0],
                ],
            ], 200),
            'https://api.open-meteo.test/*' => Http::response([
                'hourly' => [
                    'time' => ['2026-11-27T00:00', '2026-11-27T01:00'],
                    'precipitation' => [0.0, 0.0],
                    'precipitation_probability' => [10, 10],
                ],
            ], 200),
            'http://ml.soilsense.test/predict-crop' => Http::response([
                'predicted_crop' => 'rice',
                'predicted_crop_display' => 'Rice',
                'confidence' => 0.89,
                'low_confidence' => false,
                'top_predictions' => [
                    ['crop' => 'rice', 'display_name' => 'Rice', 'probability' => 0.89],
                    ['crop' => 'coconut', 'display_name' => 'Coconut', 'probability' => 0.08],
                    ['crop' => 'banana', 'display_name' => 'Banana', 'probability' => 0.03],
                ],
                'model_version' => '1.0.0',
                'warnings' => [],
            ], 200),
            'http://ml.soilsense.test/predict' => Http::response([
                'predicted_fertilizer' => 'Urea',
                'confidence' => 0.72,
                'low_confidence' => false,
                'top_predictions' => [
                    ['fertilizer' => 'Urea', 'probability' => 0.72],
                    ['fertilizer' => 'DAP', 'probability' => 0.18],
                    ['fertilizer' => 'NPK', 'probability' => 0.10],
                ],
                'model_version' => '2.0.0',
                'warnings' => [],
            ], 200),
        ]);
    }

    public function test_esp32_ingestion_creates_crop_recommendation_with_zero_npk(): void
    {
        $this->fakeAllExternalApis();

        $device = IotDevice::where('device_uid', 'ESP32-01')->firstOrFail();
        $sample = SoilSample::create([
            'sample_code' => 'SS-CROP-ESP32',
            'name' => 'ESP32 Rice Paddy Plot',
            'location' => 'Bay, Laguna',
            'latitude' => 14.1700,
            'longitude' => 121.2800,
            'collected_at' => now(),
            'testing_method' => 'ESP32 probe',
            'source_type' => 'live',
            'assessment_status' => 'preliminary',
            'device_id' => $device->id,
        ]);

        $response = $this->withHeaders([
            'X-Device-Token' => $this->validToken,
        ])->postJson('/api/v1/readings', [
            'device_id' => $device->device_uid,
            'sample_id' => $sample->sample_code,
            'ph' => 6.3,
            'moisture_percent' => 68.0,
            'temperature_c' => 27.5,
            'ec_ms_cm' => 1.1,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.crop_ml_recommendation.predicted_crop', 'Rice')
            ->assertJsonPath('data.crop_ml_recommendation.fallback_used', false)
            ->assertJsonPath('data.crop_ml_recommendation.guardrail_status', 'aligned');

        $this->assertDatabaseHas('crop_recommendations', [
            'predicted_crop' => 'Rice',
            'fallback_used' => false,
        ]);
    }

    public function test_web_report_crops_banner_refresh_and_csv_export(): void
    {
        $this->fakeAllExternalApis();

        $sample = SoilSample::latest('collected_at')->firstOrFail();
        $code = $sample->sample_code;
        $sample->update(['latitude' => 14.1699, 'longitude' => 121.2441]);
        $reading = $sample->latestReading;
        $reading->update([
            'ph' => 6.4,
            'ec' => 1.0,
            'moisture' => 62.0,
            'moisture_unit' => '% VWC',
            'temperature' => 27.0,
        ]);
        app(SoilAssessmentService::class)->evaluateSample($sample, $reading);

        // 1. Report view triggers lazy generation once and displays ML Soil & Climate Crop card
        $reportResponse = $this->get("/report/{$code}");
        $reportResponse->assertStatus(200)
            ->assertSee('ML Soil &amp; Climate Crop Prediction', false)
            ->assertSee('Rice')
            ->assertSee('FAO Aligned');

        // 2. GET /crops displays persisted banner for latest sample with zero external HTTP calls
        Http::fake();
        $cropsResponse = $this->get('/crops');
        $cropsResponse->assertStatus(200)
            ->assertSee('id="cropsMlBanner"', false)
            ->assertSee('Top Match: Rice');
        Http::assertNothingSent();

        // 3. Recalculate endpoint updates coordinates
        $this->fakeAllExternalApis();
        $refreshResp = $this->post("/report/{$code}/crop", [
            'latitude' => 14.2100,
            'longitude' => 121.1500,
        ]);
        $refreshResp->assertRedirect(route('report', ['id' => $code]));

        // 4. CSV Export appends trailing ML Crop & Climate columns cleanly
        $csvResp = $this->get('/settings/export/samples');
        $csvResp->assertStatus(200);
        $csv = $csvResp->streamedContent();
        $this->assertStringContainsString('ML Top Crop', $csv);
        $this->assertStringContainsString('Climate Mean Temp (C)', $csv);
        $this->assertStringContainsString('Rice', $csv);
    }

    public function test_mobile_api_crop_recommendation_endpoints_require_auth_and_return_resource(): void
    {
        $this->fakeAllExternalApis();

        $this->getJson('/api/v1/mobile/samples/SS-2025-016/crop-recommendation')
            ->assertStatus(401);

        $getResp = $this->withHeaders([
            'X-Device-Token' => $this->validToken,
        ])->getJson('/api/v1/mobile/samples/SS-2025-016/crop-recommendation');

        $getResp->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'data' => [
                    'id',
                    'reading_id',
                    'predicted_crop',
                    'confidence',
                    'low_confidence',
                    'guardrail_status',
                    'top_predictions',
                    'climate_context',
                    'model_version',
                    'fallback_used',
                ],
            ]);

        $postResp = $this->withHeaders([
            'X-Device-Token' => $this->validToken,
        ])->postJson('/api/v1/mobile/samples/SS-2025-016/crop-recommendation', [
            'latitude' => 14.1800,
            'longitude' => 121.2500,
        ]);

        $postResp->assertStatus(201)
            ->assertJsonPath('success', true);
    }

    public function test_sea_crop_catalog_is_seeded_to_40_crops_with_best_suitable_filters(): void
    {
        $this->assertSame(40, \App\Models\CropProfile::count());

        $resp = $this->get('/crops');
        $resp->assertStatus(200)
            ->assertSee('40 crops')
            ->assertSee('Best &amp; Suitable Only', false)
            ->assertSee('ML + Climate Picks', false)
            ->assertSee('Southeast Asian Crops', false)
            ->assertSee('Tropical &amp; tree fruits', false)
            ->assertSee('Beverage &amp; spice crops', false)
            ->assertSee('/images/crops/rice.jpg', false)
            ->assertSee('/images/crops/mango.jpg', false)
            ->assertSee('/images/crops/cacao.jpg', false);
    }

    public function test_report_renders_ml_thumbnails_and_post_fertilizer_projection(): void
    {
        $this->fakeAllExternalApis();

        $reportResp = $this->get('/report/SS-2025-016');
        $reportResp->assertStatus(200)
            ->assertSee('id="postFertilizerCropSection"', false)
            ->assertSee('class="crop-ml-thumb"', false)
            ->assertSee('Projected Crop Suitability After', false);

        $apiResp = $this->getJson('/api/v1/mobile/reports/SS-2025-016');

        $apiResp->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'data' => [
                    'post_fertilizer_projection' => [
                        'fertilizer',
                        'before_ph',
                        'after_ph',
                        'before_ec',
                        'after_ec',
                        'unlocked_crops',
                        'top_post_treatment_crops',
                        'salinity_warnings',
                    ],
                ],
            ]);
    }
}
