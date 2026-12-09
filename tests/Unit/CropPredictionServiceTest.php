<?php

namespace Tests\Unit;

use App\Models\SensorReading;
use App\Services\CropPredictionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class CropPredictionServiceTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;
    protected CropPredictionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        Config::set('crop_ml.ml_service', [
            'url' => 'http://ml.soilsense.test',
            'api_key' => 'secret-crop-key',
            'timeout_seconds' => 4,
            'retry_times' => 1,
            'low_confidence_threshold' => 0.55,
            'circuit_breaker_seconds' => 60,
        ]);

        $this->service = new CropPredictionService();
    }

    private function makeValidReading(array $overrides = []): SensorReading
    {
        return new SensorReading(array_merge([
            'ph' => 6.4,
            'ec' => 1.1,
            'moisture' => 58.0,
            'moisture_unit' => '% VWC',
            'temperature' => 26.5,
            'is_valid' => true,
        ], $overrides));
    }

    private function makeClimate(): array
    {
        return [
            'mean_air_temp_c' => 24.0,
            'mean_humidity_pct' => 82.0,
            'seasonal_rainfall_mm' => 225.0,
        ];
    }

    public function test_calls_fastapi_predict_crop_with_zero_npk_fields(): void
    {
        Http::fake([
            'http://ml.soilsense.test/predict-crop' => Http::response([
                'predicted_crop' => 'rice',
                'predicted_crop_display' => 'Rice',
                'confidence' => 0.91,
                'low_confidence' => false,
                'top_predictions' => [
                    ['crop' => 'rice', 'display_name' => 'Rice', 'probability' => 0.91],
                    ['crop' => 'jute', 'display_name' => 'Jute', 'probability' => 0.06],
                    ['crop' => 'coconut', 'display_name' => 'Coconut', 'probability' => 0.03],
                ],
                'model_version' => '1.0.0',
                'warnings' => [],
            ], 200),
        ]);

        $result = $this->service->predict($this->makeValidReading(), $this->makeClimate());

        $this->assertFalse($result['fallback_used']);
        $this->assertSame('rice', $result['predicted_crop']);
        $this->assertSame('Rice', $result['predicted_crop_display']);
        $this->assertCount(3, $result['top_predictions']);

        Http::assertSent(function (Request $request) {
            $body = $request->data();

            return $request->hasHeader('X-API-KEY', 'secret-crop-key')
                && isset($body['ph'], $body['climate_temperature'], $body['climate_humidity'], $body['climate_rainfall'])
                && !array_key_exists('n', $body)
                && !array_key_exists('p', $body)
                && !array_key_exists('k', $body);
        });
    }

    public function test_uncalibrated_or_missing_sensors_skip_ml_and_use_fao_fallback(): void
    {
        Http::fake();

        $uncalibrated = $this->makeValidReading(['moisture_unit' => 'raw index']);
        $res1 = $this->service->predict($uncalibrated, $this->makeClimate());
        $this->assertTrue($res1['fallback_used']);
        $this->assertSame(CropPredictionService::FALLBACK_MODEL_VERSION, $res1['model_version']);
        $this->assertNotEmpty($res1['top_predictions'][0]['catalog_crop_name']);

        $missingTemp = $this->makeValidReading(['temperature' => null]);
        $res2 = $this->service->predict($missingTemp, $this->makeClimate());
        $this->assertTrue($res2['fallback_used']);
        $this->assertNotEmpty($res2['top_predictions']);

        Http::assertNothingSent();
    }

    public function test_timeout_falls_back_to_fao_baseline_and_trips_circuit_breaker(): void
    {
        Http::fake([
            'http://ml.soilsense.test/predict-crop' => Http::failedConnection('Connection timed out'),
        ]);

        $timeoutRes = $this->service->predict($this->makeValidReading(), $this->makeClimate());
        $this->assertTrue($timeoutRes['fallback_used']);
        $this->assertStringContainsString('timed out', (string) $timeoutRes['fallback_reason']);
        $this->assertTrue(Cache::has(CropPredictionService::CIRCUIT_BREAKER_KEY));
        Http::assertSentCount(2); // 1 initial attempt + 1 retry on ConnectionException

        // Subsequent call while breaker is active skips HTTP entirely
        $this->resetHttpFake();
        Http::fake();
        $cooldownRes = $this->service->predict($this->makeValidReading(), $this->makeClimate());
        $this->assertTrue($cooldownRes['fallback_used']);
        $this->assertStringContainsString('cooling down', (string) $cooldownRes['fallback_reason']);
        Http::assertNothingSent();
    }

    public function test_client_errors_401_and_422_do_not_retry_or_trip_circuit_breaker(): void
    {
        Http::fake([
            'http://ml.soilsense.test/predict-crop' => Http::response(['detail' => 'Unauthorized'], 401),
        ]);

        $res401 = $this->service->predict($this->makeValidReading(), $this->makeClimate());
        $this->assertTrue($res401['fallback_used']);
        $this->assertStringContainsString('HTTP 401', (string) $res401['fallback_reason']);
        $this->assertFalse(Cache::has(CropPredictionService::CIRCUIT_BREAKER_KEY));
        Http::assertSentCount(1);

        $this->resetHttpFake();
        Http::fake([
            'http://ml.soilsense.test/predict-crop' => Http::response(['detail' => 'Validation error'], 422),
        ]);

        $res422 = $this->service->predict($this->makeValidReading(), $this->makeClimate());
        $this->assertTrue($res422['fallback_used']);
        $this->assertStringContainsString('HTTP 422', (string) $res422['fallback_reason']);
        $this->assertFalse(Cache::has(CropPredictionService::CIRCUIT_BREAKER_KEY));
        Http::assertSentCount(1);
    }

    public function test_low_confidence_falls_back_to_fao_baseline(): void
    {
        Http::fake([
            'http://ml.soilsense.test/predict-crop' => Http::response([
                'predicted_crop' => 'maize',
                'predicted_crop_display' => 'Sweet Corn (Maize)',
                'confidence' => 0.35,
                'low_confidence' => true,
                'top_predictions' => [
                    ['crop' => 'maize', 'display_name' => 'Sweet Corn (Maize)', 'probability' => 0.35],
                    ['crop' => 'cotton', 'display_name' => 'Cotton', 'probability' => 0.30],
                    ['crop' => 'banana', 'display_name' => 'Banana', 'probability' => 0.20],
                ],
                'model_version' => '1.0.0',
            ], 200),
        ]);

        $lowRes = $this->service->predict($this->makeValidReading(), $this->makeClimate());
        $this->assertTrue($lowRes['fallback_used']);
        $this->assertStringContainsString('below threshold', (string) $lowRes['fallback_reason']);
    }

    public function test_rejects_out_of_bounds_sensor_reading(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->predict($this->makeValidReading(['ph' => 15.0]), $this->makeClimate());
    }
}
