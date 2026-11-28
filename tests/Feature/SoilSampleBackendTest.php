<?php

namespace Tests\Feature;

use App\Models\CropProfile;
use App\Models\CropRequirement;
use App\Models\IotDevice;
use App\Models\SoilSample;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SoilSampleBackendTest extends TestCase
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

    private function seededOperator(): User
    {
        return User::where('email', 'juan@example.edu.ph')->firstOrFail();
    }

    public function test_model_relationships_function_correctly(): void
    {
        $device = IotDevice::where('device_uid', 'ESP32-01')->firstOrFail();
        $sample = SoilSample::where('sample_code', 'SS-2025-018')->firstOrFail();
        $crop = CropProfile::where('name', 'Tomato')->firstOrFail();

        $this->assertTrue($device->soilSamples()->exists());
        $this->assertTrue($device->sensorReadings()->exists());

        $this->assertInstanceOf(IotDevice::class, $sample->device);
        $this->assertTrue($sample->sensorReadings()->exists());
        $this->assertNotNull($sample->latestReading);
        $this->assertNotNull($sample->latestAssessment);

        $this->assertInstanceOf(CropRequirement::class, $crop->requirements);
        $this->assertEquals(5.5, $crop->requirements->min_ph);
        $this->assertEquals(7.5, $crop->requirements->max_ph);

        $assessment = $sample->latestAssessment;
        $this->assertTrue($assessment->cropEvaluations()->exists());
    }

    public function test_store_soil_sample_validation_rejects_invalid_sensor_ranges_and_unowned_device(): void
    {
        $owner = $this->seededOperator();
        $otherUser = User::factory()->create();
        $otherDevice = IotDevice::create([
            'user_id' => $otherUser->id,
            'device_uid' => 'ESP32-OTHER-01',
            'name' => 'Other User Device',
            'status' => 'online',
        ]);

        $response = $this->actingAs($owner)->post('/analysis', [
            'name' => 'Invalid Test Bed',
            'collected_at' => now()->format('Y-m-d'),
            'testing_method' => 'manual_entry',
            'device_id' => $otherDevice->id,
            'ph' => 15.5,
            'moisture' => 140.0,
            'moisture_unit' => '% VWC',
            'ec' => 35.0,
        ]);

        $response->assertSessionHasErrors(['ph', 'moisture', 'ec', 'device_id']);
    }

    public function test_store_soil_sample_creates_sample_reading_and_assessment(): void
    {
        $owner = $this->seededOperator();
        $device = IotDevice::where('user_id', $owner->id)->firstOrFail();

        $payload = [
            'name' => 'Automated Backend Test Bed',
            'location' => 'Field Plot C',
            'collected_at' => now()->format('Y-m-d'),
            'device_id' => $device->id,
            'testing_method' => 'manual_entry',
            'notes' => 'Automated test execution notes',
            'ph' => 6.4,
            'moisture' => 55.0,
            'moisture_unit' => '% VWC',
            'temperature' => 24.5,
            'ec' => 1.2,
            'ec_unit' => 'mS/cm',
            'is_demo' => 1,
        ];

        $response = $this->actingAs($owner)->post('/analysis', $payload);

        $this->assertDatabaseHas('soil_samples', [
            'user_id' => $owner->id,
            'name' => 'Automated Backend Test Bed',
            'location' => 'Field Plot C',
            'source_type' => 'demo',
        ]);

        $sample = SoilSample::where('name', 'Automated Backend Test Bed')->firstOrFail();

        $this->assertDatabaseHas('sensor_readings', [
            'soil_sample_id' => $sample->id,
            'ph' => 6.40,
            'temperature' => 24.50,
            'ec' => 1.20,
        ]);

        $this->assertDatabaseHas('soil_assessments', [
            'soil_sample_id' => $sample->id,
            'usable_parameters_count' => 4,
        ]);

        $response->assertRedirect(route('report', ['id' => $sample->sample_code]));
    }

    public function test_history_filtering_and_web_idor_isolation(): void
    {
        $owner = $this->seededOperator();
        $otherUser = User::factory()->create();

        $response = $this->actingAs($owner)->get('/history?search=SS-2025-018');
        $response->assertStatus(200)
            ->assertSee('SS-2025-018')
            ->assertDontSee('SS-2025-017');

        $responseReviewed = $this->actingAs($owner)->get('/history?status=Reviewed');
        $responseReviewed->assertStatus(200)
            ->assertSee('SS-2025-016')
            ->assertDontSee('SS-2025-017');

        // User B cannot see User A's samples in /history or open User A's report
        $this->actingAs($otherUser)->get('/history')
            ->assertStatus(200)
            ->assertDontSee('SS-2025-018')
            ->assertDontSee('SS-2025-016');

        $this->actingAs($otherUser)->get('/report/SS-2025-016')->assertStatus(404);
        $this->actingAs($otherUser)->post('/report/SS-2025-016/fertilizer', ['crop' => 'Tomato'])->assertStatus(404);
        $this->actingAs($otherUser)->post('/report/SS-2025-016/crop')->assertStatus(404);
    }

    public function test_dashboard_renders_live_database_telemetry(): void
    {
        $response = $this->actingAs($this->seededOperator())->get('/dashboard');
        $response->assertStatus(200)
            ->assertSee('Soil Overview')
            ->assertSee('ESP32-01')
            ->assertSee('SS-2025-018')
            ->assertSee('6.2');
    }

    public function test_crop_detail_renders_documented_citation(): void
    {
        $response = $this->actingAs($this->seededOperator())->get('/crops/tomato');
        $response->assertStatus(200)
            ->assertSee('Tomato')
            ->assertSee('FAO Irrigation and Drainage Paper 29');
    }
}
