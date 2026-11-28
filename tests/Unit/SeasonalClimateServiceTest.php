<?php

namespace Tests\Unit;

use App\Models\SoilSample;
use App\Services\SeasonalClimateService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SeasonalClimateServiceTest extends TestCase
{
    protected SeasonalClimateService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        Config::set('crop_ml.climate', [
            'open_meteo_archive_url' => 'https://archive-api.open-meteo.test/v1/archive',
            'timeout_seconds' => 4,
            'window_days' => 30,
            'cache_ttl_seconds' => 86400,
            'failure_cooldown_seconds' => 60,
            'default_latitude' => 14.1699,
            'default_longitude' => 121.2441,
            'default_location_label' => 'Laguna, PH (Default)',
            'fallback_climatology' => [
                11 => ['temp' => 26.7, 'humidity' => 83.0, 'rainfall' => 165.0],
            ],
        ]);

        $this->service = new SeasonalClimateService();
    }

    public function test_fetches_prior_year_30day_archive_climate_and_caches_by_rounded_coords(): void
    {
        Http::fake([
            'https://archive-api.open-meteo.test/*' => Http::response([
                'daily' => [
                    'temperature_2m_mean' => [27.0, 28.0, 29.0],
                    'relative_humidity_2m_mean' => [80.0, 82.0, 84.0],
                    'precipitation_sum' => [12.0, 18.0, 20.0],
                ],
            ], 200),
        ]);

        $sample = new SoilSample([
            'location' => 'Los Banos Plot A',
            'latitude' => 14.1651,
            'longitude' => 121.2411,
        ]);

        $refDate = Carbon::create(2026, 11, 27);
        $first = $this->service->fetchSeasonalContext($sample, null, null, $refDate);

        $this->assertSame('open_meteo_archive', $first['climate_source']);
        $this->assertFalse($first['api_failed']);
        $this->assertFalse($first['cached']);
        $this->assertEqualsWithDelta(28.0, $first['mean_air_temp_c'], 0.01);
        $this->assertEqualsWithDelta(82.0, $first['mean_humidity_pct'], 0.01);
        $this->assertEqualsWithDelta(50.0, $first['seasonal_rainfall_mm'], 0.01);
        $this->assertSame('sample', $first['coordinate_source']);

        Http::assertSent(function (Request $request) {
            return str_contains($request->url(), '2025-11-27')
                && str_contains($request->url(), '2025-12-26');
        });

        // Second call within rounded 2-dp bucket hits cache (zero extra HTTP call) while preserving caller metadata (AUD-13)
        $nearbySample = new SoilSample([
            'location' => 'Nearby Plot B',
            'latitude' => 14.1699,
            'longitude' => 121.2449,
        ]);
        $second = $this->service->fetchSeasonalContext($nearbySample, null, null, $refDate);
        $this->assertTrue($second['cached']);
        $this->assertSame('Nearby Plot B', $second['location_label']);
        $this->assertEqualsWithDelta(14.1699, $second['latitude'], 0.0001);
        $this->assertEqualsWithDelta(121.2449, $second['longitude'], 0.0001);
        Http::assertSentCount(1);
    }

    public function test_uses_laguna_default_coordinates_when_sample_has_no_gps(): void
    {
        Http::fake([
            'https://archive-api.open-meteo.test/*' => Http::response([
                'daily' => [
                    'temperature_2m_mean' => [26.5],
                    'relative_humidity_2m_mean' => [81.0],
                    'precipitation_sum' => [95.0],
                ],
            ], 200),
        ]);

        $context = $this->service->fetchSeasonalContext(null, null, null, Carbon::create(2026, 11, 27));

        $this->assertSame('default', $context['coordinate_source']);
        $this->assertSame('Laguna, PH (Default)', $context['location_label']);
        $this->assertEqualsWithDelta(14.1699, $context['latitude'], 0.0001);
        $this->assertEqualsWithDelta(121.2441, $context['longitude'], 0.0001);
    }

    public function test_circuit_breaker_caches_failures_short_term_and_returns_climatology_fallback(): void
    {
        $attempts = 0;
        Http::fake([
            'https://archive-api.open-meteo.test/*' => function () use (&$attempts) {
                $attempts++;
                throw new ConnectionException('cURL error 28: Timeout');
            },
        ]);

        $refDate = Carbon::create(2026, 11, 27);
        $first = $this->service->fetchSeasonalContext(null, null, null, $refDate);
        $this->assertSame('fallback_climatology', $first['climate_source']);
        $this->assertTrue($first['api_failed']);
        $this->assertEqualsWithDelta(26.7, $first['mean_air_temp_c'], 0.01);
        $this->assertEqualsWithDelta(165.0, $first['seasonal_rainfall_mm'], 0.01);

        // Second immediate call respects 60s circuit breaker without hitting Http again
        $second = $this->service->fetchSeasonalContext(null, null, null, $refDate);
        $this->assertSame('fallback_climatology', $second['climate_source']);
        $this->assertSame(1, $attempts);
    }
}
