<?php

namespace Tests\Unit;

use App\Services\GeocodingService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class GeocodingServiceTest extends TestCase
{
    protected GeocodingService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('nominatim-reverse');

        Config::set('services.geocoding', [
            'open_meteo_url' => 'https://geocoding-api.open-meteo.test/v1/search',
            'nominatim_url' => 'https://nominatim.openstreetmap.test/reverse',
            'user_agent' => 'SoilSense-IoT-Research/1.0 (contact@example.edu.ph)',
            'timeout_seconds' => 4,
            'failure_cooldown_seconds' => 60,
            'nominatim_per_second' => 1,
        ]);

        $this->service = new GeocodingService();
    }

    public function test_search_places_parses_open_meteo_results_deduplicates_labels_and_caches(): void
    {
        Http::fake([
            'https://geocoding-api.open-meteo.test/*' => Http::response([
                'results' => [
                    [
                        'name' => 'Los Banos',
                        'admin1' => 'Laguna',
                        'country' => 'Philippines',
                        'country_code' => 'ph',
                        'latitude' => 14.1699,
                        'longitude' => 121.2441,
                    ],
                    [
                        'name' => 'Singapore',
                        'admin1' => 'Singapore',
                        'country' => 'Singapore',
                        'country_code' => 'SG',
                        'latitude' => 1.3521,
                        'longitude' => 103.8198,
                    ],
                    [
                        'name' => 'Manila',
                        'admin1' => '',
                        'country' => 'Philippines',
                        'country_code' => 'PH',
                        'latitude' => 14.5995,
                        'longitude' => 120.9842,
                    ],
                ],
            ], 200),
        ]);

        $outcome = $this->service->searchPlacesWithStatus('Los Banos', 6);
        $this->assertFalse($outcome['degraded']);
        $this->assertNull($outcome['error']);
        $results = $outcome['results'];

        Http::assertSent(function (Request $request) {
            $data = $request->data();

            return str_starts_with($request->url(), 'https://geocoding-api.open-meteo.test/v1/search')
                && ($data['name'] ?? null) === 'Los Banos'
                && (int) ($data['count'] ?? 0) === 6
                && ($data['language'] ?? null) === 'en'
                && ($data['format'] ?? null) === 'json';
        });

        $this->assertCount(3, $results);

        $this->assertSame([
            'name' => 'Los Banos',
            'admin1' => 'Laguna',
            'country' => 'Philippines',
            'country_code' => 'PH',
            'label' => 'Los Banos, Laguna, Philippines',
            'latitude' => 14.1699,
            'longitude' => 121.2441,
        ], $results[0]);

        $this->assertSame('Singapore', $results[1]['label']);
        $this->assertSame('Manila, Philippines', $results[2]['label']);
        $this->assertNull($results[2]['admin1']);

        // Repeated case-insensitive query hits cache with no extra HTTP call
        $cached = $this->service->searchPlaces('  los banos ', 6);
        $this->assertSame($results, $cached);
        Http::assertSentCount(1);
    }

    public function test_search_places_handles_http_errors_circuit_breaker_and_timeouts_without_caching_failures(): void
    {
        Http::fakeSequence('https://geocoding-api.open-meteo.test/*')
            ->push(['error' => 'upstream_unavailable'], 500)
            ->push([
                'results' => [
                    [
                        'name' => 'Malaybalay',
                        'admin1' => 'Northern Mindanao',
                        'country' => 'Philippines',
                        'country_code' => 'PH',
                        'latitude' => 8.1574,
                        'longitude' => 125.1278,
                    ],
                ],
            ], 200);

        // 1. HTTP 500 -> returns degraded=true, [] and trips cooldown without caching results
        $failed = $this->service->searchPlacesWithStatus('Malaybalay');
        $this->assertSame([], $failed['results']);
        $this->assertTrue($failed['degraded']);
        $this->assertNotNull($failed['error']);

        // 2. While circuit breaker is active, second call returns degraded=true without hitting upstream
        $cooling = $this->service->searchPlacesWithStatus('Malaybalay');
        $this->assertTrue($cooling['degraded']);
        Http::assertSentCount(1);

        // 3. After cooldown clears, subsequent recovery succeeds
        Cache::forget('geocoding:openmeteo:down');
        $recovered = $this->service->searchPlacesWithStatus('Malaybalay');
        $this->assertFalse($recovered['degraded']);
        $this->assertCount(1, $recovered['results']);
        $this->assertSame('Malaybalay, Northern Mindanao, Philippines', $recovered['results'][0]['label']);
        Http::assertSentCount(2);

        // 4. Connection timeout on fresh query returns degraded=true without throwing (no shadowed fake stack)
        Cache::flush();
        $this->resetHttpFake();
        Http::fake([
            'https://geocoding-api.open-meteo.test/*' => function () {
                throw new ConnectionException('Operation timed out');
            },
        ]);

        $timedOut = $this->service->searchPlacesWithStatus('Cebu City');
        $this->assertSame([], $timedOut['results']);
        $this->assertTrue($timedOut['degraded']);
    }

    public function test_reverse_geocode_builds_readable_place_label_sends_user_agent_and_caches_by_rounded_coords(): void
    {
        Http::fake([
            'https://nominatim.openstreetmap.test/*' => Http::response([
                'display_name' => 'Los Banos, Laguna, Calabarzon, Philippines',
                'address' => [
                    'town' => 'Los Banos',
                    'state' => 'Laguna',
                    'country' => 'Philippines',
                ],
            ], 200),
        ]);

        $first = $this->service->reverseGeocode(14.16994, 121.24414);

        Http::assertSent(function (Request $request) {
            $data = $request->data();

            return str_starts_with($request->url(), 'https://nominatim.openstreetmap.test/reverse')
                && $request->hasHeader('User-Agent', 'SoilSense-IoT-Research/1.0 (contact@example.edu.ph)')
                && ($data['format'] ?? null) === 'jsonv2'
                && (int) ($data['zoom'] ?? 0) === 12
                && abs((float) ($data['lat'] ?? 0) - 14.16994) < 0.0001
                && abs((float) ($data['lon'] ?? 0) - 121.24414) < 0.0001;
        });

        $this->assertSame([
            'label' => 'Los Banos, Laguna, Philippines',
            'name' => 'Los Banos',
            'admin1' => 'Laguna',
            'country' => 'Philippines',
            'latitude' => 14.1699,
            'longitude' => 121.2441,
            'source' => 'nominatim',
        ], $first);

        // Nearby coordinates in the same 2-decimal bucket (14.17, 121.24) reuse cache without hitting RateLimiter or HTTP
        $second = $this->service->reverseGeocode(14.16812, 121.24126);
        $this->assertSame('Los Banos, Laguna, Philippines', $second['label']);
        $this->assertSame('nominatim', $second['source']);
        $this->assertSame(14.1681, $second['latitude']);
        $this->assertSame(121.2413, $second['longitude']);
        Http::assertSentCount(1);
    }

    public function test_reverse_geocode_falls_back_on_outage_rate_limit_malformed_payload_and_timeout(): void
    {
        Http::fakeSequence('https://nominatim.openstreetmap.test/*')
            ->push(['error' => 'service unavailable'], 503)
            ->push(['error' => 'Unable to geocode'], 200)
            ->push([
                'address' => [
                    'village' => 'San Isidro',
                    'county' => 'Bukidnon',
                    'country' => 'Philippines',
                ],
            ], 200);

        // 1. HTTP 503 -> coordinate fallback, trips circuit breaker
        $httpFail = $this->service->reverseGeocode(8.15742, 125.12781);
        $this->assertSame([
            'label' => 'Field (8.1574, 125.1278)',
            'name' => null,
            'admin1' => null,
            'country' => null,
            'latitude' => 8.1574,
            'longitude' => 125.1278,
            'source' => 'coordinates',
        ], $httpFail);
        $this->assertTrue(Cache::has('geocoding:nominatim:down'));

        // Clear breaker and test 1 req/s rate limiter enforcement on rapid uncached call
        Cache::forget('geocoding:nominatim:down');
        $throttled = $this->service->reverseGeocode(8.15742, 125.12781);
        $this->assertSame('coordinates', $throttled['source']);
        Http::assertSentCount(1);

        // 2. Malformed / error payload -> coordinate fallback, NOT cached
        RateLimiter::clear('nominatim-reverse');
        $malformed = $this->service->reverseGeocode(8.15742, 125.12781);
        $this->assertSame('coordinates', $malformed['source']);
        $this->assertSame('Field (8.1574, 125.1278)', $malformed['label']);

        // 3. Recovery -> nominatim label resolved and cached
        RateLimiter::clear('nominatim-reverse');
        $recovered = $this->service->reverseGeocode(8.15742, 125.12781);
        $this->assertSame('San Isidro, Bukidnon, Philippines', $recovered['label']);
        $this->assertSame('nominatim', $recovered['source']);
        Http::assertSentCount(3);

        // 4. Connection timeout on new coordinates -> coordinate fallback without throwing
        Cache::flush();
        RateLimiter::clear('nominatim-reverse');
        $this->resetHttpFake();
        Http::fake([
            'https://nominatim.openstreetmap.test/*' => function () {
                throw new ConnectionException('Network unreachable');
            },
        ]);

        $offline = $this->service->reverseGeocode(7.1907, 125.4553);
        $this->assertSame('Field (7.1907, 125.4553)', $offline['label']);
        $this->assertSame('coordinates', $offline['source']);
    }
}
