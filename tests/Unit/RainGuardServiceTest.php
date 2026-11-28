<?php

namespace Tests\Unit;

use App\Models\SoilSample;
use App\Services\RainGuardService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RainGuardServiceTest extends TestCase
{
    protected RainGuardService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-11-28 00:00:00'));

        Config::set('fertilizer.rain_guard', [
            'open_meteo_url' => 'https://api.open-meteo.test/v1/forecast',
            'timeout_seconds' => 5,
            'cache_ttl_seconds' => 3600,
            'failure_cooldown_seconds' => 60,
            'rain_threshold_mm' => 10.0,
            'rain_probability_threshold' => 60,
            'default_latitude' => 14.1699,
            'default_longitude' => 121.2441,
            'default_location_label' => 'Laguna, PH (Default)',
        ]);

        $this->service = new RainGuardService();
    }

    private function buildHourlyPayload(array $precipValues, array $probValues, ?Carbon $start = null): array
    {
        $times = [];
        $base = ($start ?? Carbon::now()->startOfHour())->copy();
        foreach ($precipValues as $idx => $_) {
            $times[] = $base->copy()->addHours($idx)->format('Y-m-d\TH:i');
        }

        return [
            'hourly' => [
                'time' => $times,
                'precipitation' => $precipValues,
                'precipitation_probability' => $probValues,
            ],
        ];
    }

    public function test_returns_proceed_and_caches_without_cross_sample_location_poisoning(): void
    {
        $precip = array_fill(0, 72, 0.1); // sum = 7.2 mm <= 10.0 mm
        $probs = array_fill(0, 72, 30);   // max = 30% <= 60%

        Http::fake([
            'https://api.open-meteo.test/*' => Http::response($this->buildHourlyPayload($precip, $probs), 200),
        ]);

        $sample1 = new SoilSample([
            'location' => 'Plot A',
            'latitude' => 14.1234,
            'longitude' => 121.5612,
        ]);

        $first = $this->service->assess($sample1);

        Http::assertSent(function (Request $request) {
            $data = $request->data();

            return str_starts_with($request->url(), 'https://api.open-meteo.test/v1/forecast')
                && (float) $data['latitude'] === 14.1234
                && (float) $data['longitude'] === 121.5612
                && $data['hourly'] === 'precipitation,precipitation_probability'
                && (int) $data['forecast_hours'] === 72
                && $data['timezone'] === 'auto';
        });

        $this->assertSame(RainGuardService::STATUS_PROCEED, $first['status']);
        $this->assertFalse($first['api_failed']);
        $this->assertFalse($first['cached']);
        $this->assertSame('sample', $first['coordinate_source']);
        $this->assertSame('Plot A', $first['location_label']);
        $this->assertEqualsWithDelta(7.2, $first['precipitation_sum_mm'], 0.01);
        $this->assertSame(30, $first['max_precipitation_probability']);

        // Second call in same 2-dp bucket (14.12, 121.56) hits cache but keeps sample2's own metadata (AUD-13)
        $sample2 = new SoilSample([
            'location' => 'Plot B',
            'latitude' => 14.1249,
            'longitude' => 121.5649,
        ]);
        $second = $this->service->assess($sample2);

        $this->assertTrue($second['cached']);
        $this->assertSame(RainGuardService::STATUS_PROCEED, $second['status']);
        $this->assertSame('Plot B', $second['location_label']);
        $this->assertEqualsWithDelta(14.1249, $second['latitude'], 0.0001);
        $this->assertEqualsWithDelta(121.5649, $second['longitude'], 0.0001);
        Http::assertSentCount(1);
    }

    public function test_uses_default_coordinates_when_sample_coordinates_are_missing(): void
    {
        $precip = array_fill(0, 24, 0.0);
        $probs = array_fill(0, 24, 15);

        Http::fake([
            'https://api.open-meteo.test/*' => Http::response($this->buildHourlyPayload($precip, $probs), 200),
        ]);

        $sample = new SoilSample([
            'location' => 'Demo Plot',
            'latitude' => null,
            'longitude' => null,
        ]);

        $result = $this->service->assess($sample);

        $this->assertSame('default', $result['coordinate_source']);
        $this->assertEqualsWithDelta(14.1699, $result['latitude'], 0.0001);
        $this->assertEqualsWithDelta(121.2441, $result['longitude'], 0.0001);
        $this->assertSame('Laguna, PH (Default)', $result['location_label']);
        $this->assertSame(RainGuardService::STATUS_PROCEED, $result['status']);
    }

    public function test_returns_delay_with_suggested_dry_window_and_ignores_past_slots(): void
    {
        // Include 6 past hours (should be skipped) + 12h heavy rain + 24h dry + 36h light rain
        $startPast = Carbon::now()->subHours(6);
        $precip = array_merge(array_fill(0, 6, 99.0), array_fill(0, 12, 1.5), array_fill(0, 24, 0.0), array_fill(0, 36, 0.1));
        $probs = array_merge(array_fill(0, 6, 100), array_fill(0, 12, 85), array_fill(0, 24, 15), array_fill(0, 36, 40));

        Http::fake([
            'https://api.open-meteo.test/*' => Http::response($this->buildHourlyPayload($precip, $probs, $startPast), 200),
        ]);

        $result = $this->service->assess(new SoilSample(['latitude' => 14.5, 'longitude' => 121.0]));

        $this->assertSame(RainGuardService::STATUS_DELAY, $result['status']);
        $this->assertFalse($result['api_failed']);
        // Past 6 * 99mm = 594mm must be excluded
        $this->assertLessThan(30.0, $result['precipitation_sum_mm']);
        $this->assertGreaterThan(10.0, $result['precipitation_sum_mm']);
        $this->assertSame(85, $result['max_precipitation_probability']);
        $this->assertIsArray($result['suggested_dry_window']);
        $this->assertGreaterThanOrEqual(24, $result['suggested_dry_window']['hours']);
        $this->assertStringContainsString('dry window', $result['suggested_dry_window']['label']);
    }

    public function test_returns_delay_when_only_probability_exceeds_threshold_and_splits_gapped_dry_windows(): void
    {
        // 4h dry, then null gap, then 4h dry (must NOT fuse into an 8h dry window; requires >= 6h contiguous)
        $precip = array_merge([2.0, 2.0], [0.0, 0.0, 0.0, 0.0], [null], [0.0, 0.0, 0.0, 0.0]);
        $probs = array_merge([75, 70], [20, 20, 20, 20], [null], [20, 20, 20, 20]);

        Http::fake([
            'https://api.open-meteo.test/*' => Http::response($this->buildHourlyPayload($precip, $probs), 200),
        ]);

        $result = $this->service->assess();

        $this->assertSame(RainGuardService::STATUS_DELAY, $result['status']);
        $this->assertSame(75, $result['max_precipitation_probability']);
        $this->assertNull($result['suggested_dry_window']);
        $this->assertStringContainsString('6-hour dry window', $result['message']);
    }

    public function test_fails_safe_to_manual_check_and_does_not_cache_failures_or_malformed_payloads(): void
    {
        Http::fakeSequence('https://api.open-meteo.test/*')
            ->push(['error' => 'upstream_unavailable'], 503)
            ->push(['unexpected' => 'payload'], 200)
            ->push($this->buildHourlyPayload(array_fill(0, 24, 0.0), array_fill(0, 24, 10)), 200);

        $sample = new SoilSample(['latitude' => 14.20, 'longitude' => 121.20]);

        // 1. HTTP 503 failure -> manual_check, trips circuit breaker
        $first = $this->service->assess($sample);
        $this->assertSame(RainGuardService::STATUS_MANUAL_CHECK, $first['status']);
        $this->assertTrue($first['api_failed']);
        $this->assertFalse($first['cached']);
        $this->assertTrue(Cache::has('weather:rainguard:down'));

        // Circuit breaker prevents immediate duplicate outbound call
        $cooldownCheck = $this->service->assess($sample);
        $this->assertSame(RainGuardService::STATUS_MANUAL_CHECK, $cooldownCheck['status']);
        Http::assertSentCount(1);

        // 2. Clear cooldown -> Malformed JSON -> manual_check, NOT cached
        Cache::forget('weather:rainguard:down');
        $second = $this->service->assess($sample);
        $this->assertSame(RainGuardService::STATUS_MANUAL_CHECK, $second['status']);
        $this->assertTrue($second['api_failed']);
        $this->assertFalse($second['cached']);

        // 3. Clear cooldown -> Recovery -> proceeds and caches
        Cache::forget('weather:rainguard:down');
        $third = $this->service->assess($sample);
        $this->assertSame(RainGuardService::STATUS_PROCEED, $third['status']);
        $this->assertFalse($third['api_failed']);
        $this->assertFalse($third['cached']);
        Http::assertSentCount(3);

        // 4. Network ConnectionException on fresh coords -> manual_check, NOT cached
        Cache::flush();
        $this->resetHttpFake();
        Http::fake([
            'https://api.open-meteo.test/*' => function () {
                throw new ConnectionException('Network unreachable');
            },
        ]);

        $offline = $this->service->assess(new SoilSample(['latitude' => 15.0, 'longitude' => 120.0]));
        $this->assertSame(RainGuardService::STATUS_MANUAL_CHECK, $offline['status']);
        $this->assertTrue($offline['api_failed']);
        $this->assertStringContainsString('manual', strtolower($offline['message']));
    }
}
