<?php

namespace Tests\Feature;

use App\Models\IotDevice;
use App\Models\SensorReading;
use App\Models\SoilSample;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SensorReadingApiTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;
    protected string $validToken;
    protected string $secondDeviceToken;
    protected string $deviceUid = 'ESP32-01';
    protected string $sampleCode = 'SS-2025-018';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $this->validToken = (string) env('DEMO_ESP32_01_TOKEN', 'phpunit-esp32-device-token-01');
        $this->secondDeviceToken = (string) env('DEMO_ESP32_02_TOKEN', 'phpunit-esp32-device-token-02');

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

    public function test_valid_authenticated_payload_is_stored_successfully(): void
    {
        $payload = [
            'sample_id' => $this->sampleCode,
            'device_id' => $this->deviceUid,
            'ph' => 6.35,
            'moisture_percent' => 52.0,
            'temperature_c' => 26.5,
            'ec_ms_cm' => 1.45,
            'recorded_at' => Carbon::now()->toIso8601String(),
        ];

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->validToken,
            'Accept' => 'application/json',
        ])->postJson('/api/v1/readings', $payload);

        $response->assertStatus(201)
            ->assertJson([
                'success' => true,
                'data' => [
                    'sample_id' => $this->sampleCode,
                    'device_id' => $this->deviceUid,
                    'device_status' => 'online',
                    'measurements' => [
                        'ph' => ['value' => 6.35, 'valid' => true],
                        'moisture' => ['value' => 52.0, 'unit' => '% VWC', 'calibrated' => true],
                        'temperature' => ['value' => 26.5, 'unit' => '°C', 'valid' => true],
                        'ec' => ['value' => 1.45, 'unit' => 'mS/cm', 'valid' => true],
                    ],
                    'data_quality' => [
                        'usable_parameters_count' => 4,
                        'total_parameters' => 4,
                    ],
                    'assessment' => [
                        'triggered' => true,
                    ],
                ],
            ]);

        $this->assertDatabaseHas('sensor_readings', [
            'ph' => 6.35,
            'moisture' => 52.00,
            'temperature' => 26.50,
            'ec' => 1.45,
        ]);

        $device = IotDevice::where('device_uid', $this->deviceUid)->firstOrFail();
        $this->assertNotNull($device->last_seen_at);
        $this->assertEquals('online', $device->status);
    }

    public function test_missing_optional_measurements_are_preserved_without_fake_zeros(): void
    {
        $payload = [
            'sample_id' => $this->sampleCode,
            'device_id' => $this->deviceUid,
            'ph' => 6.2,
            'moisture_percent' => null,
            'temperature_c' => 27.0,
            'ec_ms_cm' => null,
        ];

        $response = $this->withHeaders([
            'X-Device-Token' => $this->validToken,
            'Accept' => 'application/json',
        ])->postJson('/api/v1/readings', $payload);

        $response->assertStatus(201);

        $reading = SensorReading::latest('id')->firstOrFail();
        $this->assertNull($reading->moisture);
        $this->assertNull($reading->ec);
        $this->assertNotSame(0, $reading->moisture);
        $this->assertNotSame(0.0, $reading->moisture);
        $this->assertNotSame(0, $reading->ec);
        $this->assertNotSame(0.0, $reading->ec);
    }

    public function test_invalid_types_and_ranges_are_rejected(): void
    {
        $responsePh = $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->validToken,
            'Accept' => 'application/json',
        ])->postJson('/api/v1/readings', [
            'sample_id' => $this->sampleCode,
            'device_id' => $this->deviceUid,
            'ph' => 15.5,
        ]);

        $responsePh->assertStatus(422)
            ->assertJson([
                'success' => false,
                'code' => 'VALIDATION_FAILED',
            ])
            ->assertJsonValidationErrors(['ph']);

        $responseTemp = $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->validToken,
            'Accept' => 'application/json',
        ])->postJson('/api/v1/readings', [
            'sample_id' => $this->sampleCode,
            'device_id' => $this->deviceUid,
            'temperature_c' => 'not-a-number',
        ]);

        $responseTemp->assertStatus(422)
            ->assertJsonValidationErrors(['temperature_c']);
    }

    public function test_unauthorized_devices_are_rejected(): void
    {
        $this->postJson('/api/v1/readings', [
            'sample_id' => $this->sampleCode,
            'device_id' => $this->deviceUid,
        ])->assertStatus(401)
            ->assertJson([
                'success' => false,
                'code' => 'AUTH_TOKEN_MISSING',
            ]);

        $this->withHeaders([
            'Authorization' => 'Bearer invalid-hacker-token',
        ])->postJson('/api/v1/readings', [
            'sample_id' => $this->sampleCode,
            'device_id' => $this->deviceUid,
        ])->assertStatus(401)
            ->assertJson([
                'success' => false,
                'code' => 'AUTH_TOKEN_INVALID',
            ]);
    }

    public function test_unknown_sample_id_returns_404(): void
    {
        $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->validToken,
        ])->postJson('/api/v1/readings', [
            'sample_id' => 'NON-EXISTENT-SAMPLE-999',
            'device_id' => $this->deviceUid,
            'ph' => 6.5,
        ])->assertStatus(404)
            ->assertJson([
                'success' => false,
                'code' => 'SAMPLE_NOT_FOUND',
            ]);
    }

    public function test_device_id_mismatch_and_unowned_sample_submission_return_403_forbidden(): void
    {
        // 1. Token belongs to ESP32-01, payload specifies ESP32-02 -> 403 DEVICE_IDENTITY_MISMATCH
        $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->validToken,
        ])->postJson('/api/v1/readings', [
            'sample_id' => $this->sampleCode,
            'device_id' => 'ESP32-02',
            'ph' => 6.5,
        ])->assertStatus(403)
            ->assertJson([
                'success' => false,
                'code' => 'DEVICE_IDENTITY_MISMATCH',
            ]);

        // 2. Device B authenticated with its own valid token attempts to write to Device A's sample -> 403 DEVICE_SAMPLE_FORBIDDEN
        $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->secondDeviceToken,
        ])->postJson('/api/v1/readings', [
            'sample_id' => $this->sampleCode, // Owned by ESP32-01
            'device_id' => 'ESP32-02',
            'ph' => 6.5,
            'temperature_c' => 26.0,
        ])->assertStatus(403)
            ->assertJson([
                'success' => false,
                'code' => 'DEVICE_SAMPLE_FORBIDDEN',
            ]);
    }

    public function test_repeated_submissions_are_protected_by_frozen_time_idempotency_check(): void
    {
        $frozenNow = Carbon::parse('2026-11-28 12:00:00');
        Carbon::setTestNow($frozenNow);

        $payload = [
            'sample_id' => $this->sampleCode,
            'device_id' => $this->deviceUid,
            'ph' => 6.4,
            'moisture_percent' => 50.0,
            'temperature_c' => 25.0,
            'ec_ms_cm' => 1.2,
        ];

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->validToken,
        ])->postJson('/api/v1/readings', $payload)
            ->assertStatus(201);

        // Immediate duplicate within 10s -> 409 Conflict
        $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->validToken,
        ])->postJson('/api/v1/readings', $payload)
            ->assertStatus(409)
            ->assertJson([
                'success' => false,
                'code' => 'DUPLICATE_SUBMISSION',
            ]);

        // 11 seconds later -> allowed again (201)
        Carbon::setTestNow($frozenNow->copy()->addSeconds(11));

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->validToken,
        ])->postJson('/api/v1/readings', $payload)
            ->assertStatus(201);
    }

    public function test_assessment_is_triggered_when_usable_parameters_are_sufficient(): void
    {
        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->validToken,
        ])->postJson('/api/v1/readings', [
            'sample_id' => $this->sampleCode,
            'device_id' => $this->deviceUid,
            'ph' => 6.5,
            'moisture_percent' => 55.0,
            'temperature_c' => 24.0,
            'ec_ms_cm' => 1.3,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.assessment.triggered', true);
        $this->assertNotNull($response->json('data.assessment.summary'));

        $sample = SoilSample::where('sample_code', $this->sampleCode)->firstOrFail();
        $this->assertNotNull($sample->latestAssessment);
        $this->assertEquals(4, $sample->latestAssessment->usable_parameters_count);
    }

    public function test_assessment_is_not_triggered_with_insufficient_parameters(): void
    {
        $device = IotDevice::where('device_uid', $this->deviceUid)->firstOrFail();

        SoilSample::create([
            'sample_code' => 'SS-TEST-999',
            'name' => 'Sparse test plot',
            'collected_at' => Carbon::now(),
            'testing_method' => 'prototype_sensor',
            'source_type' => 'demo',
            'assessment_status' => 'incomplete',
            'device_id' => $device->id,
            'user_id' => $device->user_id,
        ]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->validToken,
        ])->postJson('/api/v1/readings', [
            'sample_id' => 'SS-TEST-999',
            'device_id' => $this->deviceUid,
            'ph' => 6.2,
            'moisture_percent' => null,
            'temperature_c' => null,
            'ec_ms_cm' => null,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.assessment.triggered', false)
            ->assertJsonPath('data.assessment.status', 'pending_sufficient_telemetry');
    }

    public function test_device_credentials_are_never_exposed_in_api_responses(): void
    {
        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->validToken,
        ])->postJson('/api/v1/readings', [
            'sample_id' => $this->sampleCode,
            'device_id' => $this->deviceUid,
            'ph' => 6.5,
            'temperature_c' => 25.0,
        ]);

        $response->assertStatus(201);
        $content = $response->getContent();

        $this->assertStringNotContainsString($this->validToken, $content);
        $this->assertStringNotContainsString('api_token_hash', $content);
        $this->assertStringNotContainsString(IotDevice::hashToken($this->validToken), $content);
        $this->assertStringNotContainsString('client_ip', $content);
        $this->assertStringNotContainsString('user_agent', $content);
    }

    public function test_web_device_simulate_proxy_works_without_exposed_bearer_tokens_and_enforces_ownership(): void
    {
        // Guest cannot simulate
        $this->postJson('/device/simulate', [
            'sample_id' => $this->sampleCode,
            'ph' => 6.4,
        ])->assertStatus(401);

        $owner = User::where('email', 'juan@example.edu.ph')->firstOrFail();
        $otherUser = User::factory()->create();

        // Unowned user cannot simulate User A's device/sample
        $this->actingAs($otherUser)->postJson('/device/simulate', [
            'sample_id' => $this->sampleCode,
            'device_uid' => $this->deviceUid,
            'ph' => 6.4,
            'moisture' => 50.0,
        ])->assertStatus(404)
            ->assertJsonPath('code', 'DEVICE_NOT_FOUND');

        // Empty telemetry -> 422 TELEMETRY_REQUIRED
        $this->actingAs($owner)->postJson('/device/simulate', [
            'sample_id' => $this->sampleCode,
            'device_uid' => $this->deviceUid,
        ])->assertStatus(422)
            ->assertJsonPath('code', 'TELEMETRY_REQUIRED');

        // Out-of-bounds moisture -> 422 validation error
        $this->actingAs($owner)->postJson('/device/simulate', [
            'sample_id' => $this->sampleCode,
            'device_uid' => $this->deviceUid,
            'moisture' => 140.0,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['moisture']);

        // Valid simulation succeeds cleanly via session auth without client Bearer token
        $simResp = $this->actingAs($owner)->postJson('/device/simulate', [
            'sample_id' => $this->sampleCode,
            'device_uid' => $this->deviceUid,
            'ph' => 6.5,
            'moisture' => 56.0,
            'temperature_c' => 26.0,
            'ec' => 1.3,
        ]);

        $simResp->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.sample_id', $this->sampleCode)
            ->assertJsonPath('data.device_id', $this->deviceUid)
            ->assertJsonPath('data.assessment.triggered', true);
    }
}
