<?php

namespace Tests\Feature;

use App\Models\FertilizerRecommendation;
use App\Models\SoilSample;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class LocationLocatorFeatureTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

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

    private function seededOperator(): User
    {
        return User::where('email', 'juan@example.edu.ph')->firstOrFail();
    }

    private function fakeExternalWeatherAndMlApis(bool $heavyRain = true): void
    {
        $baseHour = now()->startOfHour();
        $precip = $heavyRain ? [4.0, 5.0, 6.0] : [0.0, 0.1, 0.0];
        $probs = $heavyRain ? [85, 90, 80] : [10, 15, 10];

        Http::fake([
            'https://geocoding-api.open-meteo.test/*' => Http::response([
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
            ], 200),
            'https://nominatim.openstreetmap.test/*' => Http::response([
                'address' => [
                    'town' => 'Los Banos',
                    'state' => 'Laguna',
                    'country' => 'Philippines',
                ],
            ], 200),
            'https://archive-api.open-meteo.test/*' => Http::response([
                'daily' => [
                    'temperature_2m_mean' => [24.2, 24.8],
                    'relative_humidity_2m_mean' => [80.0, 82.0],
                    'precipitation_sum' => [95.0, 105.0],
                ],
            ], 200),
            'https://api.open-meteo.test/*' => Http::response([
                'hourly' => [
                    'time' => [
                        $baseHour->copy()->format('Y-m-d\TH:i'),
                        $baseHour->copy()->addHour()->format('Y-m-d\TH:i'),
                        $baseHour->copy()->addHours(2)->format('Y-m-d\TH:i'),
                    ],
                    'precipitation' => $precip,
                    'precipitation_probability' => $probs,
                ],
            ], 200),
            'http://ml.soilsense.test/predict-crop' => Http::response([
                'predicted_crop' => 'rice',
                'predicted_crop_display' => 'Rice',
                'confidence' => 0.87,
                'low_confidence' => false,
                'top_predictions' => [
                    ['crop' => 'rice', 'display_name' => 'Rice', 'probability' => 0.87],
                    ['crop' => 'maize', 'display_name' => 'Maize', 'probability' => 0.09],
                    ['crop' => 'banana', 'display_name' => 'Banana', 'probability' => 0.04],
                ],
                'model_version' => '1.0.0',
                'warnings' => [],
            ], 200),
            'http://ml.soilsense.test/predict' => Http::response([
                'predicted_fertilizer' => 'Compost',
                'confidence' => 0.84,
                'low_confidence' => false,
                'top_predictions' => [
                    ['fertilizer' => 'Compost', 'probability' => 0.84],
                    ['fertilizer' => 'NPK', 'probability' => 0.12],
                    ['fertilizer' => 'Zinc Sulphate', 'probability' => 0.04],
                ],
                'model_version' => '2.0.0',
                'warnings' => [],
            ], 200),
        ]);
    }

    public function test_locations_search_validates_input_returns_normalized_json_and_reports_503_when_degraded(): void
    {
        $this->fakeExternalWeatherAndMlApis();
        $owner = $this->seededOperator();

        $this->actingAs($owner)->getJson('/locations/search')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['q']);

        $this->actingAs($owner)->getJson('/locations/search?q=a')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['q']);

        $response = $this->actingAs($owner)->getJson('/locations/search?q=Malaybalay');
        $response->assertStatus(200)
            ->assertJsonPath('degraded', false)
            ->assertJsonStructure([
                'degraded',
                'results' => [
                    [
                        'name',
                        'admin1',
                        'country',
                        'country_code',
                        'label',
                        'latitude',
                        'longitude',
                    ],
                ],
            ])
            ->assertJsonPath('results.0.name', 'Malaybalay')
            ->assertJsonPath('results.0.admin1', 'Northern Mindanao')
            ->assertJsonPath('results.0.country_code', 'PH')
            ->assertJsonPath('results.0.label', 'Malaybalay, Northern Mindanao, Philippines')
            ->assertJsonPath('results.0.latitude', 8.1574)
            ->assertJsonPath('results.0.longitude', 125.1278);

        // Upstream outage returns explicit HTTP 503 + degraded=true
        Cache::flush();
        $this->resetHttpFake();
        Http::fake([
            'https://geocoding-api.open-meteo.test/*' => Http::response(['error' => 'down'], 503),
        ]);

        $this->actingAs($owner)->getJson('/locations/search?q=Davao')
            ->assertStatus(503)
            ->assertJsonPath('degraded', true)
            ->assertJsonPath('results', []);
    }

    public function test_locations_reverse_validates_coordinates_and_returns_expected_json_schema(): void
    {
        $this->fakeExternalWeatherAndMlApis();
        $owner = $this->seededOperator();

        $this->actingAs($owner)->getJson('/locations/reverse')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['lat', 'lon']);

        $this->actingAs($owner)->getJson('/locations/reverse?lat=95&lon=200')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['lat', 'lon']);

        $response = $this->actingAs($owner)->getJson('/locations/reverse?lat=14.16994&lon=121.24414');
        $response->assertStatus(200)
            ->assertJsonStructure([
                'label',
                'name',
                'admin1',
                'country',
                'latitude',
                'longitude',
                'source',
            ])
            ->assertJsonPath('label', 'Los Banos, Laguna, Philippines')
            ->assertJsonPath('name', 'Los Banos')
            ->assertJsonPath('admin1', 'Laguna')
            ->assertJsonPath('country', 'Philippines')
            ->assertJsonPath('latitude', 14.1699)
            ->assertJsonPath('longitude', 121.2441)
            ->assertJsonPath('source', 'nominatim');

        // Offline Nominatim still responds 200 with coordinate fallback (no shadowed fake stack)
        Cache::flush();
        RateLimiter::clear('nominatim-reverse');
        $this->resetHttpFake();
        Http::fake([
            'https://nominatim.openstreetmap.test/*' => function () {
                throw new ConnectionException('Offline');
            },
        ]);

        $offline = $this->actingAs($owner)->getJson('/locations/reverse?lat=8.1574&lon=125.1278');
        $offline->assertStatus(200)
            ->assertJsonPath('label', 'Field (8.1574, 125.1278)')
            ->assertJsonPath('source', 'coordinates');
    }

    public function test_post_crops_location_updates_owned_sample_enforces_idor_and_refreshes_weather(): void
    {
        $this->fakeExternalWeatherAndMlApis(heavyRain: true);
        $owner = $this->seededOperator();

        $latestSample = SoilSample::where('user_id', $owner->id)->latest('collected_at')->firstOrFail();

        $response = $this->actingAs($owner)->post('/crops/location', [
            'sample_code' => $latestSample->sample_code,
            'location' => 'Malaybalay, Bukidnon, Philippines',
            'latitude' => 8.1574,
            'longitude' => 125.1278,
        ]);

        $response->assertRedirect(route('crops'))
            ->assertSessionHas('status');

        $latestSample->refresh();
        $this->assertSame('Malaybalay, Bukidnon, Philippines', $latestSample->location);
        $this->assertEqualsWithDelta(8.1574, $latestSample->latitude, 0.0001);
        $this->assertEqualsWithDelta(125.1278, $latestSample->longitude, 0.0001);

        $reading = $latestSample->latestReading()->firstOrFail();
        $cropRec = $reading->latestCropRecommendation()->first();
        $fertRec = $reading->latestFertilizerRecommendation()->first();

        $this->assertNotNull($cropRec);
        $this->assertEqualsWithDelta(8.1574, (float) $cropRec->climate_context['latitude'], 0.0001);
        $this->assertEqualsWithDelta(125.1278, (float) $cropRec->climate_context['longitude'], 0.0001);
        $this->assertSame('Malaybalay, Bukidnon, Philippines', $cropRec->climate_context['location_label']);

        $this->assertNotNull($fertRec);
        $this->assertSame('delay', $fertRec->rain_advisory['status']);
        $this->assertEqualsWithDelta(8.1574, (float) $fertRec->rain_advisory['latitude'], 0.0001);
        $this->assertSame('Malaybalay, Bukidnon, Philippines', $fertRec->rain_advisory['location_label']);

        // Missing or unowned sample redirects back to /crops with error flash (IDOR protection)
        $missing = $this->actingAs($owner)->post('/crops/location', [
            'sample_code' => 'SS-MISSING-999',
            'latitude' => 8.1574,
            'longitude' => 125.1278,
        ]);
        $missing->assertRedirect(route('crops'))
            ->assertSessionHas('error');

        $otherUser = User::factory()->create();
        $this->actingAs($otherUser)->post('/crops/location', [
            'sample_code' => $latestSample->sample_code,
            'location' => 'Hijacked Plot',
            'latitude' => 7.0,
            'longitude' => 125.0,
        ])->assertRedirect(route('crops'))
            ->assertSessionHas('error');

        // Offline weather/ML APIs still persist coordinates and fallback recommendations cleanly
        Cache::flush();
        $this->resetHttpFake();
        Http::fake([
            '*' => function () {
                throw new ConnectionException('Offline');
            },
        ]);

        $offlineResp = $this->actingAs($owner)->post('/crops/location', [
            'location' => 'Tagum, Davao del Norte, Philippines',
            'latitude' => 7.4478,
            'longitude' => 125.8078,
        ]);
        $offlineResp->assertRedirect(route('crops'))
            ->assertSessionHas('status');

        $latestSample->refresh();
        $this->assertSame('Tagum, Davao del Norte, Philippines', $latestSample->location);
        $this->assertEqualsWithDelta(7.4478, $latestSample->latitude, 0.0001);
        $this->assertSame(
            'manual_check',
            $latestSample->latestReading->latestFertilizerRecommendation->rain_advisory['status']
        );
    }

    public function test_post_report_crop_persists_location_and_syncs_existing_rain_guard_and_fertilizer_refresh_persists_location(): void
    {
        $owner = $this->seededOperator();
        $sample = SoilSample::where('sample_code', 'SS-2025-016')->firstOrFail();
        $reading = $sample->latestReading()->firstOrFail();

        FertilizerRecommendation::create([
            'reading_id' => $reading->id,
            'crop' => 'Tomato',
            'predicted_fertilizer' => 'NPK',
            'confidence' => 0.80,
            'top_predictions' => [['fertilizer' => 'NPK', 'probability' => 0.80]],
            'dose_kg_ha' => 500.0,
            'split_schedule' => [['application_number' => 1, 'day_offset' => 0, 'stage' => 'Basal / At Planting', 'dose_kg_ha' => 500.0]],
            'rain_advisory' => [
                'status' => 'proceed',
                'latitude' => 14.1699,
                'longitude' => 121.2441,
                'location_label' => 'Laguna, PH (Default)',
                'message' => 'Old Laguna forecast',
            ],
            'model_version' => '2.0.0',
            'fallback_used' => false,
        ]);

        $this->fakeExternalWeatherAndMlApis(heavyRain: true);

        $cropRefresh = $this->actingAs($owner)->post('/report/SS-2025-016/crop', [
            'location' => 'Davao City, Davao Region, Philippines',
            'latitude' => 7.1907,
            'longitude' => 125.4553,
        ]);

        $cropRefresh->assertRedirect(route('report', ['id' => 'SS-2025-016']))
            ->assertSessionHas('success');

        $sample->refresh();
        $this->assertSame('Davao City, Davao Region, Philippines', $sample->location);
        $this->assertEqualsWithDelta(7.1907, $sample->latitude, 0.0001);
        $this->assertEqualsWithDelta(125.4553, $sample->longitude, 0.0001);

        $latestCrop = $reading->latestCropRecommendation()->firstOrFail();
        $this->assertEqualsWithDelta(7.1907, (float) $latestCrop->climate_context['latitude'], 0.0001);
        $this->assertSame('Davao City, Davao Region, Philippines', $latestCrop->climate_context['location_label']);

        $latestFert = $reading->latestFertilizerRecommendation()->firstOrFail();
        $this->assertSame('Tomato', $latestFert->crop);
        $this->assertSame('delay', $latestFert->rain_advisory['status']);
        $this->assertEqualsWithDelta(7.1907, (float) $latestFert->rain_advisory['latitude'], 0.0001);
        $this->assertSame('Davao City, Davao Region, Philippines', $latestFert->rain_advisory['location_label']);

        $fertRefresh = $this->actingAs($owner)->post('/report/SS-2025-016/fertilizer', [
            'crop' => 'Tomato',
            'soil_type' => 'Loamy',
            'location' => 'Tagaytay, Cavite, Philippines',
            'latitude' => 14.1153,
            'longitude' => 120.9621,
        ]);

        $fertRefresh->assertRedirect(route('report', ['id' => 'SS-2025-016']))
            ->assertSessionHas('success');

        $sample->refresh();
        $this->assertSame('Tagaytay, Cavite, Philippines', $sample->location);
        $this->assertEqualsWithDelta(14.1153, $sample->latitude, 0.0001);
        $this->assertEqualsWithDelta(120.9621, $sample->longitude, 0.0001);
    }

    public function test_get_crops_makes_zero_external_http_calls_and_exposes_latest_rain_advisory(): void
    {
        $owner = $this->seededOperator();
        $latestSample = SoilSample::where('user_id', $owner->id)->latest('collected_at')->firstOrFail();
        $reading = $latestSample->latestReading()->firstOrFail();

        FertilizerRecommendation::create([
            'reading_id' => $reading->id,
            'crop' => 'Rice',
            'predicted_fertilizer' => 'Compost',
            'confidence' => 0.85,
            'top_predictions' => [['fertilizer' => 'Compost', 'probability' => 0.85]],
            'dose_kg_ha' => 1000.0,
            'split_schedule' => [['application_number' => 1, 'day_offset' => 0, 'stage' => 'Basal / At Planting', 'dose_kg_ha' => 1000.0]],
            'rain_advisory' => [
                'status' => 'delay',
                'api_failed' => false,
                'precipitation_sum_mm' => 18.4,
                'max_precipitation_probability' => 85,
                'location_label' => 'Malaybalay, Bukidnon, Philippines',
                'coordinate_source' => 'sample',
                'message' => 'Heavy rain risk detected over the next 72h.',
            ],
            'model_version' => '2.0.0',
            'fallback_used' => false,
        ]);

        Http::fake();

        $response = $this->actingAs($owner)->get('/crops');

        $response->assertStatus(200)
            ->assertViewHas('latestRainAdvisory', function ($advisory): bool {
                return is_array($advisory)
                    && ($advisory['status'] ?? null) === 'delay'
                    && ($advisory['location_label'] ?? null) === 'Malaybalay, Bukidnon, Philippines'
                    && (float) ($advisory['precipitation_sum_mm'] ?? 0) === 18.4;
            });

        Http::assertNothingSent();
    }
}
