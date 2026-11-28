<?php

namespace Tests\Feature;

use App\Models\IotDevice;
use App\Models\SensorReading;
use App\Models\SoilAssessment;
use App\Models\SoilSample;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ScenarioAuditAndEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        Config::set('fertilizer.ml_service.url', 'http://ml.soilsense.test');
        Config::set('fertilizer.ml_service.api_key', 'test-ml-key');
        Config::set('fertilizer.rain_guard.open_meteo_url', 'https://api.open-meteo.test/v1/forecast');
        Config::set('crop_ml.ml_service.url', 'http://ml.soilsense.test');
        Config::set('crop_ml.ml_service.api_key', 'test-ml-key');
        Config::set('crop_ml.climate.open_meteo_archive_url', 'https://archive-api.open-meteo.test/v1/archive');

        Http::fake([
            'http://ml.soilsense.test/predict' => Http::response([
                'predicted_fertilizer' => 'NPK',
                'confidence' => 0.85,
                'low_confidence' => false,
                'top_predictions' => [
                    ['fertilizer' => 'NPK', 'probability' => 0.85],
                    ['fertilizer' => 'Compost', 'probability' => 0.10],
                    ['fertilizer' => 'Urea', 'probability' => 0.05],
                ],
                'model_version' => 'rf-4sensor-v1.0',
            ], 200),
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
            'https://api.open-meteo.test/*' => Http::response([
                'hourly' => [
                    'time' => [now()->startOfHour()->format('Y-m-d\TH:i')],
                    'precipitation' => [0.0],
                    'precipitation_probability' => [10],
                ],
            ], 200),
            'https://archive-api.open-meteo.test/*' => Http::response([
                'daily' => [
                    'temperature_2m_mean' => [27.0],
                    'relative_humidity_2m_mean' => [82.0],
                    'precipitation_sum' => [120.0],
                ],
            ], 200),
        ]);
    }

    /**
     * Scenario 1: Dashboard loads with an empty database without throwing 500 errors.
     */
    public function test_dashboard_loads_gracefully_with_empty_database(): void
    {
        SoilAssessment::query()->delete();
        SensorReading::query()->delete();
        SoilSample::query()->delete();
        IotDevice::query()->delete();

        $user = User::factory()->create();

        $this->assertDatabaseCount('soil_samples', 0);
        $this->assertDatabaseCount('iot_devices', 0);
        $this->assertDatabaseCount('sensor_readings', 0);

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertStatus(200)
            ->assertSee('Soil Overview')
            ->assertSee('No samples recorded')
            ->assertSee('Pending');
    }

    /**
     * Scenario 2 & 3: A user creates and saves a soil sample, then opens and reviews it later.
     */
    public function test_user_can_create_soil_sample_and_review_it_later(): void
    {
        $user = User::factory()->create();
        $device = IotDevice::create([
            'user_id' => $user->id,
            'device_uid' => 'ESP32-PLOT-01',
            'name' => 'Laguna Test Plot',
            'status' => 'online',
        ]);

        $createResponse = $this->actingAs($user)->post('/analysis', [
            'name' => 'Organic Garden Bed 01',
            'location' => 'Laguna Sector 4',
            'collected_at' => '2026-10-18',
            'testing_method' => 'manual_entry',
            'device_id' => $device->id,
            'ph' => 6.4,
            'moisture' => 50.0,
            'moisture_unit' => '% VWC',
            'temperature' => 25.0,
            'ec' => 1.2,
            'ec_unit' => 'mS/cm',
        ]);

        $createResponse->assertStatus(302);

        $sample = SoilSample::where('name', 'Organic Garden Bed 01')->firstOrFail();

        $reviewResponse = $this->actingAs($user)->get('/report/' . $sample->sample_code);
        $reviewResponse->assertStatus(200)
            ->assertSee($sample->sample_code)
            ->assertSee('Organic Garden Bed 01')
            ->assertSee('6.4');
    }

    /**
     * Scenario 4: Missing EC is displayed as unavailable without displaying zero.
     */
    public function test_missing_ec_is_displayed_as_unavailable_without_zero(): void
    {
        $user = User::factory()->create();

        $sample = SoilSample::create([
            'user_id' => $user->id,
            'sample_code' => 'SS-TEST-NO-EC',
            'name' => 'Plot Without EC',
            'collected_at' => Carbon::now(),
            'testing_method' => 'prototype_sensor',
            'source_type' => 'demo',
            'assessment_status' => 'preliminary',
        ]);

        SensorReading::create([
            'soil_sample_id' => $sample->id,
            'ph' => 6.2,
            'temperature' => 26.0,
            'moisture' => 45.0,
            'moisture_unit' => '% VWC',
            'ec' => null,
            'recorded_at' => Carbon::now(),
            'is_valid' => true,
        ]);

        $response = $this->actingAs($user)->get('/report/' . $sample->sample_code);

        $response->assertStatus(200)
            ->assertSee('Pending')
            ->assertSee('Salinity-related limitations cannot be evaluated');
    }

    /**
     * Scenario 6: Uncalibrated measurements are not presented as validated percentages.
     */
    public function test_uncalibrated_measurements_are_not_presented_as_validated_results(): void
    {
        $user = User::factory()->create();

        $sample = SoilSample::create([
            'user_id' => $user->id,
            'sample_code' => 'SS-UNCALIB-MOIST',
            'name' => 'Plot With Uncalibrated Probe',
            'collected_at' => Carbon::now(),
            'testing_method' => 'prototype_sensor',
            'source_type' => 'demo',
            'assessment_status' => 'preliminary',
        ]);

        SensorReading::create([
            'soil_sample_id' => $sample->id,
            'ph' => 6.5,
            'temperature' => 26.0,
            'moisture' => 420.0,
            'moisture_unit' => 'raw index',
            'ec' => 1.1,
            'ec_unit' => 'mS/cm',
            'recorded_at' => Carbon::now(),
            'is_valid' => true,
            'calibration_metadata' => ['calibrated' => false],
        ]);

        $response = $this->actingAs($user)->get('/report/' . $sample->sample_code);

        $response->assertStatus(200)
            ->assertSee('Uncalibrated')
            ->assertSee('Sensor is not % calibrated')
            ->assertSee('Calibration against known water content is required');
    }

    /**
     * Scenario 11: Stale data and device disconnection status are clearly displayed.
     */
    public function test_device_disconnection_and_stale_data_are_clearly_indicated(): void
    {
        $user = User::factory()->create();

        IotDevice::create([
            'user_id' => $user->id,
            'device_uid' => 'ESP32-STALE-01',
            'name' => 'Disconnected Outpost',
            'status' => 'offline',
            'last_seen_at' => Carbon::now()->subDays(5),
            'is_demo' => false,
        ]);

        $response = $this->actingAs($user)->get('/device');

        $response->assertStatus(200)
            ->assertSee('ESP32-STALE-01')
            ->assertSee('Disconnected Outpost')
            ->assertSee('Offline')
            ->assertSee('5 days ago');
    }
}
