<?php

namespace Tests\Feature;

use App\Models\CropProfile;
use App\Models\CropRequirement;
use App\Models\IotDevice;
use App\Models\SensorReading;
use App\Models\SoilAssessment;
use App\Models\SoilSample;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MobileApiTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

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
    }

    private function fakeExternalMlAndWeather(): void
    {
        Http::fake([
            'http://ml.soilsense.test/predict' => Http::response([
                'predicted_fertilizer' => 'NPK',
                'confidence' => 0.86,
                'low_confidence' => false,
                'top_predictions' => [
                    ['fertilizer' => 'NPK', 'probability' => 0.86],
                    ['fertilizer' => 'Compost', 'probability' => 0.10],
                    ['fertilizer' => 'Urea', 'probability' => 0.04],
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

    private function seededOperator(): User
    {
        return User::where('email', 'juan@example.edu.ph')->firstOrFail();
    }

    public function test_unauthenticated_requests_to_protected_mobile_endpoints_return_401(): void
    {
        $assessment = SoilAssessment::firstOrFail();
        $device = IotDevice::firstOrFail();

        $getRoutes = [
            '/api/v1/mobile/auth/me',
            '/api/v1/mobile/dashboard',
            '/api/v1/mobile/telemetry/latest',
            '/api/v1/mobile/telemetry/history',
            '/api/v1/mobile/crops',
            '/api/v1/mobile/crops/tomato',
            '/api/v1/mobile/samples',
            '/api/v1/mobile/assessments/' . $assessment->id,
            '/api/v1/mobile/reports',
            '/api/v1/mobile/reports/SS-2025-016',
            '/api/v1/mobile/devices',
            '/api/v1/mobile/devices/' . $device->id,
            '/api/v1/mobile/samples/SS-2025-016/fertilizer',
            '/api/v1/mobile/samples/SS-2025-016/crop-recommendation',
        ];

        foreach ($getRoutes as $uri) {
            $this->getJson($uri)->assertStatus(401);
        }

        $postRoutes = [
            '/api/v1/mobile/auth/logout',
            '/api/v1/mobile/samples',
            '/api/v1/mobile/samples/SS-2025-016/fertilizer',
            '/api/v1/mobile/samples/SS-2025-016/crop-recommendation',
        ];

        foreach ($postRoutes as $uri) {
            $this->postJson($uri)->assertStatus(401);
        }
    }

    public function test_mobile_sanctum_auth_register_login_me_logout_and_throttle(): void
    {
        $regResp = $this->postJson('/api/v1/mobile/auth/register', [
            'name' => 'Mobile Tester',
            'email' => 'mobile.tester@example.edu.ph',
            'password' => 'MobilePass2026!',
            'password_confirmation' => 'MobilePass2026!',
            'device_name' => 'Pixel 8 Field',
        ]);

        $regResp->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.user.email', 'mobile.tester@example.edu.ph');
        $this->assertNotEmpty($regResp->json('data.token'));

        // Bad password -> 401 INVALID_CREDENTIALS
        $this->postJson('/api/v1/mobile/auth/login', [
            'email' => 'mobile.tester@example.edu.ph',
            'password' => 'WrongPass!',
        ])->assertStatus(401)
            ->assertJsonPath('code', 'INVALID_CREDENTIALS');

        // Valid login -> 200 Bearer token
        $loginResp = $this->postJson('/api/v1/mobile/auth/login', [
            'email' => 'mobile.tester@example.edu.ph',
            'password' => 'MobilePass2026!',
            'device_name' => 'Flutter App',
        ]);

        $loginResp->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.token_type', 'Bearer');
        $token = $loginResp->json('data.token');

        // GET /auth/me with Bearer token -> 200
        $this->withToken($token)
            ->getJson('/api/v1/mobile/auth/me')
            ->assertStatus(200)
            ->assertJsonPath('data.email', 'mobile.tester@example.edu.ph');

        // POST /auth/logout -> 200 and revokes token
        $this->withToken($token)
            ->postJson('/api/v1/mobile/auth/logout')
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->getJson('/api/v1/mobile/auth/me')
            ->assertStatus(401);

        // Rate limit (throttle:10,1): 1 valid login above already counted on mobile-auth-login (or shared if not prefixed), so test remaining attempts until 429
        $got429 = false;
        for ($i = 0; $i < 10; $i++) {
            $attempt = $this->postJson('/api/v1/mobile/auth/login', [
                'email' => 'mobile.tester@example.edu.ph',
                'password' => 'WrongPass!',
            ]);
            if ($attempt->status() === 429) {
                $got429 = true;
                break;
            }
            $attempt->assertStatus(401);
        }

        $this->assertTrue($got429, 'Expected mobile auth login rate limiter to return HTTP 429.');
    }

    public function test_mobile_dashboard_returns_structured_json(): void
    {
        Sanctum::actingAs($this->seededOperator());

        $response = $this->getJson('/api/v1/mobile/dashboard');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'data' => [
                    'measurements' => [
                        'ph' => ['name', 'value', 'unit', 'badge', 'tone'],
                        'moisture' => ['name', 'value', 'unit', 'badge', 'tone'],
                        'temperature' => ['name', 'value', 'unit', 'badge', 'tone'],
                        'ec' => ['name', 'value', 'unit', 'badge', 'tone'],
                    ],
                    'device',
                    'crops',
                    'recent_samples',
                ],
            ]);

        $this->assertTrue($response->json('success'));
    }

    public function test_mobile_telemetry_latest_and_history_omit_calibration_metadata(): void
    {
        $user = $this->seededOperator();
        $sample = SoilSample::where('user_id', $user->id)->firstOrFail();
        $reading = $sample->latestReading()->firstOrFail();
        $reading->update([
            'calibration_metadata' => [
                'calibrated' => true,
                'client_ip' => '192.168.1.99',
                'user_agent' => 'SecretESP32/1.0',
            ],
        ]);

        Sanctum::actingAs($user);

        $latest = $this->getJson('/api/v1/mobile/telemetry/latest');
        $latest->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'data' => ['id', 'ph', 'moisture', 'temperature', 'ec', 'recorded_at'],
            ]);
        $this->assertStringNotContainsString('client_ip', $latest->getContent());
        $this->assertStringNotContainsString('user_agent', $latest->getContent());

        $history = $this->getJson('/api/v1/mobile/telemetry/history?limit=10');
        $history->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'count',
                'data' => [
                    '*' => ['id', 'timestamp', 'time_label', 'ph', 'moisture', 'temperature', 'ec'],
                ],
            ]);
    }

    public function test_mobile_crops_catalog_maps_exact_temperatures_and_preserves_nulls(): void
    {
        Sanctum::actingAs($this->seededOperator());

        $tomato = CropProfile::with('requirements')->where('name', 'Tomato')->firstOrFail();

        $nullableCrop = CropProfile::create([
            'name' => 'Null Temp Crop',
            'scientific_name' => 'Testus nullus',
            'category' => 'Herbs',
            'image_url' => '/images/crops/fallback.svg',
        ]);
        CropRequirement::create([
            'crop_profile_id' => $nullableCrop->id,
            'min_ph' => 5.8,
            'max_ph' => 7.0,
            'min_temperature' => null,
            'max_temperature' => null,
            'max_ec' => null,
            'source_citation' => 'Test citation',
        ]);

        $response = $this->getJson('/api/v1/mobile/crops');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'count',
                'data' => [
                    '*' => [
                        'id',
                        'name',
                        'scientific_name',
                        'requirements' => ['min_ph', 'max_ph', 'min_temp', 'max_temp', 'max_ec'],
                    ],
                ],
            ]);

        $items = collect($response->json('data'));
        $tomatoPayload = $items->firstWhere('name', 'Tomato');
        $this->assertEquals((float) $tomato->requirements->min_temperature, $tomatoPayload['requirements']['min_temp']);
        $this->assertEquals((float) $tomato->requirements->max_temperature, $tomatoPayload['requirements']['max_temp']);

        $nullPayload = $items->firstWhere('name', 'Null Temp Crop');
        $this->assertNull($nullPayload['requirements']['min_temp']);
        $this->assertNull($nullPayload['requirements']['max_temp']);
        $this->assertNull($nullPayload['requirements']['max_ec']);
    }

    public function test_mobile_crop_detail_handles_slugs_and_escapes_like_wildcards(): void
    {
        Sanctum::actingAs($this->seededOperator());

        $this->getJson('/api/v1/mobile/crops/sweet-corn')
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Sweet Corn');

        $this->getJson('/api/v1/mobile/crops/%')
            ->assertStatus(404)
            ->assertJsonPath('success', false);
    }

    public function test_mobile_samples_and_store_sample_with_and_without_sensors_and_422_boundaries(): void
    {
        $this->fakeExternalMlAndWeather();
        $user = $this->seededOperator();
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/mobile/samples')
            ->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'data' => [
                    'data' => [
                        '*' => ['id', 'sample_code', 'name'],
                    ],
                ],
            ]);

        $device = IotDevice::where('user_id', $user->id)->firstOrFail();

        $payload = [
            'name' => 'Mobile Field Test Alpha',
            'location' => 'Zone 4 Field, Laguna',
            'collected_at' => now()->toIso8601String(),
            'testing_method' => 'live_sensor',
            'device_id' => $device->id,
            'ph' => 6.5,
            'moisture' => 45.0,
            'moisture_unit' => '%',
            'temperature' => 28.5,
            'ec' => 1.2,
            'ec_unit' => 'mS/cm',
            'is_demo' => false,
            'notes' => 'Collected via Flutter mobile app',
        ];

        $response = $this->postJson('/api/v1/mobile/samples', $payload);

        $response->assertStatus(201)
            ->assertJson(['success' => true])
            ->assertJsonPath('data.name', 'Mobile Field Test Alpha');

        $sample = SoilSample::where('name', 'Mobile Field Test Alpha')->firstOrFail();
        $this->assertSame($user->id, $sample->user_id);
        $this->assertNotEmpty($response->json('data.crop_evaluations'));
        $this->assertNotNull($response->json('data.fertilizer_recommendation'));
        $this->assertNotNull($response->json('data.crop_ml_recommendation'));

        // Without sensor fields -> incomplete, no sensor reading
        $noSensorResp = $this->postJson('/api/v1/mobile/samples', [
            'name' => 'Mobile Core Sample Beta',
            'location' => 'Field Plot D',
            'collected_at' => now()->toIso8601String(),
            'testing_method' => 'manual_entry',
            'notes' => 'Physical core sample awaiting laboratory chemistry',
            'is_demo' => false,
        ]);

        $noSensorResp->assertStatus(201)
            ->assertJsonPath('data.name', 'Mobile Core Sample Beta');

        $beta = SoilSample::where('name', 'Mobile Core Sample Beta')->firstOrFail();
        $this->assertDatabaseMissing('sensor_readings', ['soil_sample_id' => $beta->id]);

        // 422 Boundaries: calibrated moisture > 100 and EC > 30
        $this->postJson('/api/v1/mobile/samples', [
            'name' => 'Invalid Moisture Sample',
            'collected_at' => now()->toIso8601String(),
            'testing_method' => 'manual_entry',
            'moisture' => 140.0,
            'moisture_unit' => '% VWC',
            'ec' => 35.0,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['moisture', 'ec']);
    }

    public function test_mobile_assessments_reports_and_devices_endpoints_work_and_remain_read_only_on_get(): void
    {
        $user = $this->seededOperator();
        Sanctum::actingAs($user);

        $assessment = SoilAssessment::whereHas('soilSample', fn ($q) => $q->where('user_id', $user->id))->firstOrFail();
        $this->getJson('/api/v1/mobile/assessments/' . $assessment->id)
            ->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'data' => [
                    'id',
                    'soil_sample_id',
                    'status',
                    'usable_parameters_count',
                    'sample' => ['id', 'sample_code'],
                    'crop_evaluations' => [
                        '*' => ['crop_name', 'suitability_tier', 'match_score', 'limiting_factors'],
                    ],
                ],
            ]);

        $this->getJson('/api/v1/mobile/assessments/999999')
            ->assertStatus(404)
            ->assertJson(['success' => false]);

        $this->getJson('/api/v1/mobile/reports')
            ->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'data' => ['data' => ['*' => ['id', 'sample_code', 'name']]],
            ]);

        // GET /reports/{id} must NOT auto-generate or persist recommendations (AUD-01 / AUD-04)
        $sample17 = SoilSample::where('sample_code', 'SS-2025-017')->firstOrFail();
        $reportResp = $this->getJson('/api/v1/mobile/reports/' . $sample17->sample_code);
        $reportResp->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'data' => [
                    'sample' => ['id', 'sample_code', 'name'],
                    'reading',
                    'assessment',
                    'crop_evaluations',
                    'recommendations' => ['summary'],
                    'measurements',
                ],
            ]);
        $this->assertDatabaseCount('fertilizer_recommendations', 0);
        $this->assertDatabaseCount('crop_recommendations', 0);

        $this->getJson('/api/v1/mobile/reports/NONEXISTENT-REPORT')
            ->assertStatus(404)
            ->assertJson(['success' => false]);

        $devicesResp = $this->getJson('/api/v1/mobile/devices');
        $devicesResp->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'count',
                'data' => [
                    '*' => ['id', 'device_uid', 'name', 'status', 'location', 'is_demo', 'last_seen_at', 'latest_reading'],
                ],
            ]);
        $this->assertArrayNotHasKey('battery_level', $devicesResp->json('data.0'));
        $this->assertStringNotContainsString('api_token_hash', $devicesResp->getContent());

        $device = IotDevice::where('user_id', $user->id)->firstOrFail();
        $this->getJson('/api/v1/mobile/devices/' . $device->id)
            ->assertStatus(200)
            ->assertJsonPath('data.id', $device->id);

        $this->getJson('/api/v1/mobile/devices/999999')
            ->assertStatus(404)
            ->assertJson(['success' => false]);
    }

    public function test_mobile_idor_isolation_prevents_accessing_other_users_samples_reports_and_devices(): void
    {
        $owner = $this->seededOperator();
        $otherUser = User::factory()->create();

        $ownerSample = SoilSample::where('user_id', $owner->id)->where('sample_code', 'SS-2025-016')->firstOrFail();
        $ownerAssessment = $ownerSample->latestAssessment()->firstOrFail();
        $ownerDevice = IotDevice::where('user_id', $owner->id)->firstOrFail();

        Sanctum::actingAs($otherUser);

        $dash = $this->getJson('/api/v1/mobile/dashboard')->assertStatus(200);
        $this->assertNull($dash->json('data.latest_sample'));
        $this->assertNull($dash->json('data.device'));
        $this->assertSame([], $dash->json('data.recent_samples'));

        $this->getJson('/api/v1/mobile/telemetry/latest')->assertStatus(404);
        $this->assertSame(0, $this->getJson('/api/v1/mobile/telemetry/history')->assertStatus(200)->json('count'));
        $this->assertEmpty($this->getJson('/api/v1/mobile/samples')->assertStatus(200)->json('data.data'));
        $this->assertEmpty($this->getJson('/api/v1/mobile/reports')->assertStatus(200)->json('data.data'));
        $this->assertSame(0, $this->getJson('/api/v1/mobile/devices')->assertStatus(200)->json('count'));

        // Direct IDOR probes against User A's records -> 404
        $this->getJson('/api/v1/mobile/assessments/' . $ownerAssessment->id)->assertStatus(404);
        $this->getJson('/api/v1/mobile/reports/' . $ownerSample->sample_code)->assertStatus(404);
        $this->getJson('/api/v1/mobile/devices/' . $ownerDevice->id)->assertStatus(404);
        $this->getJson('/api/v1/mobile/samples/' . $ownerSample->sample_code . '/fertilizer')->assertStatus(404);
        $this->postJson('/api/v1/mobile/samples/' . $ownerSample->sample_code . '/fertilizer', ['crop' => 'Tomato'])->assertStatus(404);
        $this->getJson('/api/v1/mobile/samples/' . $ownerSample->sample_code . '/crop-recommendation')->assertStatus(404);
        $this->postJson('/api/v1/mobile/samples/' . $ownerSample->sample_code . '/crop-recommendation')->assertStatus(404);

        // User B cannot attach User A's device_id when creating a sample
        $this->postJson('/api/v1/mobile/samples', [
            'name' => 'Cross User Device Attempt',
            'collected_at' => now()->toIso8601String(),
            'testing_method' => 'manual_entry',
            'device_id' => $ownerDevice->id,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['device_id']);
    }

    public function test_mobile_dashboard_has_no_hardcoded_device_when_devices_table_is_empty(): void
    {
        $user = $this->seededOperator();
        Sanctum::actingAs($user);

        SensorReading::query()->update(['device_id' => null]);
        SoilSample::query()->update(['device_id' => null]);
        IotDevice::query()->delete();

        $response = $this->getJson('/api/v1/mobile/dashboard');

        $response->assertStatus(200);
        $this->assertNull($response->json('data.device'));
    }
}
