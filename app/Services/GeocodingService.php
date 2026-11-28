<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

class GeocodingService
{
    private const DEFAULT_OPEN_METEO_URL = 'https://geocoding-api.open-meteo.com/v1/search';
    private const DEFAULT_NOMINATIM_URL = 'https://nominatim.openstreetmap.org/reverse';
    private const DEFAULT_USER_AGENT = 'SoilSense-IoT-Research/1.0 (contact@example.edu.ph)';
    private const CONNECT_TIMEOUT_SECONDS = 2;
    private const REQUEST_TIMEOUT_SECONDS = 4;
    private const SEARCH_CACHE_TTL_SECONDS = 3600;
    private const REVERSE_CACHE_TTL_SECONDS = 86400;
    private const DEFAULT_COOLDOWN_SECONDS = 60;
    private const OPEN_METEO_DOWN_KEY = 'geocoding:openmeteo:down';
    private const NOMINATIM_DOWN_KEY = 'geocoding:nominatim:down';

    /**
     * Search places via Open-Meteo Geocoding API with 1-hour caching for successful responses.
     * Returns an empty array cleanly on any timeout, network, or HTTP error.
     *
     * @return list<array{
     *     name: string,
     *     admin1: ?string,
     *     country: ?string,
     *     country_code: ?string,
     *     label: string,
     *     latitude: float,
     *     longitude: float
     * }>
     */
    public function searchPlaces(string $query, int $limit = 6): array
    {
        return $this->searchPlacesWithStatus($query, $limit)['results'];
    }

    /**
     * Search places via Open-Meteo Geocoding API and explicitly report degraded upstream status
     * so controllers/UI can distinguish empty results from service outages.
     *
     * @return array{
     *     results: list<array{
     *         name: string,
     *         admin1: ?string,
     *         country: ?string,
     *         country_code: ?string,
     *         label: string,
     *         latitude: float,
     *         longitude: float
     *     }>,
     *     degraded: bool,
     *     error: ?string
     * }
     */
    public function searchPlacesWithStatus(string $query, int $limit = 6): array
    {
        $normalizedQuery = trim($query);
        if ($normalizedQuery === '') {
            return [
                'results' => [],
                'degraded' => false,
                'error' => null,
            ];
        }

        $limit = max(1, min(20, $limit));
        $cacheKey = 'geocoding:search:' . sha1(mb_strtolower($normalizedQuery, 'UTF-8') . '|' . $limit);

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return [
                'results' => $cached,
                'degraded' => false,
                'error' => null,
            ];
        }

        $config = (array) config('services.geocoding', []);
        $cooldownSeconds = max(0, (int) ($config['failure_cooldown_seconds'] ?? self::DEFAULT_COOLDOWN_SECONDS));
        $timeoutSeconds = max(1, (int) ($config['timeout_seconds'] ?? self::REQUEST_TIMEOUT_SECONDS));

        if ($cooldownSeconds > 0 && Cache::get(self::OPEN_METEO_DOWN_KEY)) {
            return [
                'results' => [],
                'degraded' => true,
                'error' => 'Location search service is temporarily unavailable. Please enter coordinates or try again shortly.',
            ];
        }

        $url = trim((string) ($config['open_meteo_url'] ?? self::DEFAULT_OPEN_METEO_URL));
        if ($url === '') {
            $url = self::DEFAULT_OPEN_METEO_URL;
        }

        try {
            $response = Http::acceptJson()
                ->connectTimeout(min(self::CONNECT_TIMEOUT_SECONDS, $timeoutSeconds))
                ->timeout($timeoutSeconds)
                ->get($url, [
                    'name' => $normalizedQuery,
                    'count' => $limit,
                    'language' => 'en',
                    'format' => 'json',
                ]);
        } catch (ConnectionException $e) {
            Log::warning('Open-Meteo geocoding connection failed', [
                'endpoint' => $url,
                'query_length' => mb_strlen($normalizedQuery, 'UTF-8'),
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            if ($cooldownSeconds > 0) {
                Cache::put(self::OPEN_METEO_DOWN_KEY, true, $cooldownSeconds);
            }

            return [
                'results' => [],
                'degraded' => true,
                'error' => 'Unable to reach location search service. Please try again shortly.',
            ];
        } catch (\Throwable $e) {
            Log::error('Unexpected error during Open-Meteo geocoding search', [
                'endpoint' => $url,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            if ($cooldownSeconds > 0) {
                Cache::put(self::OPEN_METEO_DOWN_KEY, true, $cooldownSeconds);
            }

            return [
                'results' => [],
                'degraded' => true,
                'error' => 'Location search service encountered an unexpected error.',
            ];
        }

        if (!$response->successful()) {
            $status = $response->status();
            Log::warning('Open-Meteo geocoding returned unsuccessful HTTP status', [
                'endpoint' => $url,
                'status' => $status,
            ]);

            if ($cooldownSeconds > 0 && ($response->serverError() || $status === 429)) {
                Cache::put(self::OPEN_METEO_DOWN_KEY, true, $cooldownSeconds);
            }

            return [
                'results' => [],
                'degraded' => true,
                'error' => 'Location search service is temporarily unavailable.',
            ];
        }

        $payload = $response->json();
        if (!is_array($payload) || !empty($payload['error'])) {
            Log::warning('Open-Meteo geocoding returned error or malformed JSON payload', [
                'endpoint' => $url,
                'has_error_flag' => is_array($payload) ? (bool) ($payload['error'] ?? false) : true,
            ]);

            return [
                'results' => [],
                'degraded' => true,
                'error' => 'Location search returned an invalid response.',
            ];
        }

        $rawResults = $payload['results'] ?? [];
        if (!is_array($rawResults)) {
            return [
                'results' => [],
                'degraded' => false,
                'error' => null,
            ];
        }

        $results = [];
        foreach ($rawResults as $item) {
            if (!is_array($item)) {
                continue;
            }

            $name = $this->cleanString($item['name'] ?? null);
            $lat = $item['latitude'] ?? null;
            $lon = $item['longitude'] ?? null;

            if ($name === null || !is_numeric($lat) || !is_numeric($lon)) {
                continue;
            }

            $latFloat = (float) $lat;
            $lonFloat = (float) $lon;
            if ($latFloat < -90.0 || $latFloat > 90.0 || $lonFloat < -180.0 || $lonFloat > 180.0) {
                continue;
            }

            $admin1 = $this->cleanString($item['admin1'] ?? null);
            $country = $this->cleanString($item['country'] ?? null);
            $countryCode = $this->cleanString($item['country_code'] ?? null);
            if ($countryCode !== null) {
                $countryCode = strtoupper($countryCode);
            }

            $label = $this->buildPlaceLabel([$name, $admin1, $country]);
            if ($label === '') {
                $label = $name;
            }

            $results[] = [
                'name' => $name,
                'admin1' => $admin1,
                'country' => $country,
                'country_code' => $countryCode,
                'label' => $label,
                'latitude' => $latFloat,
                'longitude' => $lonFloat,
            ];

            if (count($results) >= $limit) {
                break;
            }
        }

        Cache::put($cacheKey, $results, self::SEARCH_CACHE_TTL_SECONDS);

        return [
            'results' => $results,
            'degraded' => false,
            'error' => null,
        ];
    }

    /**
     * Reverse-geocode coordinates via OpenStreetMap Nominatim with 24-hour rounded-coordinate caching,
     * <= 1 req/s rate limiting, and circuit breaker protection.
     * Falls back cleanly to formatted coordinates when upstream is unreachable or malformed.
     *
     * @return array{
     *     label: string,
     *     name: ?string,
     *     admin1: ?string,
     *     country: ?string,
     *     latitude: float,
     *     longitude: float,
     *     source: string
     * }
     */
    public function reverseGeocode(float $latitude, float $longitude): array
    {
        if ($latitude < -90.0 || $latitude > 90.0 || $longitude < -180.0 || $longitude > 180.0) {
            return $this->buildCoordinateFallback($latitude, $longitude);
        }

        $roundedLat = round($latitude, 4);
        $roundedLon = round($longitude, 4);
        $cacheKey = $this->buildReverseCacheKey($latitude, $longitude);

        $cached = Cache::get($cacheKey);
        if (is_array($cached) && ($cached['source'] ?? null) === 'nominatim' && !empty($cached['label'])) {
            return [
                'label' => (string) $cached['label'],
                'name' => $this->cleanString($cached['name'] ?? null),
                'admin1' => $this->cleanString($cached['admin1'] ?? null),
                'country' => $this->cleanString($cached['country'] ?? null),
                'latitude' => $roundedLat,
                'longitude' => $roundedLon,
                'source' => 'nominatim',
            ];
        }

        $config = (array) config('services.geocoding', []);
        $cooldownSeconds = max(0, (int) ($config['failure_cooldown_seconds'] ?? self::DEFAULT_COOLDOWN_SECONDS));
        $timeoutSeconds = max(1, (int) ($config['timeout_seconds'] ?? self::REQUEST_TIMEOUT_SECONDS));

        if ($cooldownSeconds > 0 && Cache::get(self::NOMINATIM_DOWN_KEY)) {
            return $this->buildCoordinateFallback($latitude, $longitude);
        }

        $perSecondLimit = max(1, (int) ($config['nominatim_per_second'] ?? 1));
        $allowed = RateLimiter::attempt('nominatim-reverse', $perSecondLimit, static fn () => true, 1);
        if (!$allowed) {
            Log::warning('Nominatim reverse geocoding rate limit throttled; using coordinate fallback', [
                'latitude' => $roundedLat,
                'longitude' => $roundedLon,
            ]);

            return $this->buildCoordinateFallback($latitude, $longitude);
        }

        $url = trim((string) ($config['nominatim_url'] ?? self::DEFAULT_NOMINATIM_URL));
        if ($url === '') {
            $url = self::DEFAULT_NOMINATIM_URL;
        }

        $userAgent = trim((string) ($config['user_agent'] ?? self::DEFAULT_USER_AGENT));
        if ($userAgent === '') {
            $userAgent = self::DEFAULT_USER_AGENT;
        }

        try {
            $response = Http::acceptJson()
                ->withHeaders([
                    'User-Agent' => $userAgent,
                ])
                ->connectTimeout(min(self::CONNECT_TIMEOUT_SECONDS, $timeoutSeconds))
                ->timeout($timeoutSeconds)
                ->get($url, [
                    'format' => 'jsonv2',
                    'lat' => $latitude,
                    'lon' => $longitude,
                    'zoom' => 12,
                ]);
        } catch (ConnectionException $e) {
            Log::warning('Nominatim reverse geocoding connection failed', [
                'endpoint' => $url,
                'latitude' => $roundedLat,
                'longitude' => $roundedLon,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            if ($cooldownSeconds > 0) {
                Cache::put(self::NOMINATIM_DOWN_KEY, true, $cooldownSeconds);
            }

            return $this->buildCoordinateFallback($latitude, $longitude);
        } catch (\Throwable $e) {
            Log::error('Unexpected error during Nominatim reverse geocoding', [
                'endpoint' => $url,
                'latitude' => $roundedLat,
                'longitude' => $roundedLon,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            if ($cooldownSeconds > 0) {
                Cache::put(self::NOMINATIM_DOWN_KEY, true, $cooldownSeconds);
            }

            return $this->buildCoordinateFallback($latitude, $longitude);
        }

        if (!$response->successful()) {
            $status = $response->status();
            Log::warning('Nominatim reverse geocoding returned unsuccessful HTTP status', [
                'endpoint' => $url,
                'status' => $status,
                'latitude' => $roundedLat,
                'longitude' => $roundedLon,
            ]);

            if ($cooldownSeconds > 0 && ($response->serverError() || in_array($status, [403, 429], true))) {
                Cache::put(self::NOMINATIM_DOWN_KEY, true, $cooldownSeconds);
            }

            return $this->buildCoordinateFallback($latitude, $longitude);
        }

        $payload = $response->json();
        if (!is_array($payload) || !empty($payload['error'])) {
            Log::warning('Nominatim reverse geocoding returned error or malformed JSON payload', [
                'endpoint' => $url,
                'latitude' => $roundedLat,
                'longitude' => $roundedLon,
            ]);

            return $this->buildCoordinateFallback($latitude, $longitude);
        }

        $address = isset($payload['address']) && is_array($payload['address']) ? $payload['address'] : [];

        $name = $this->firstNonEmpty([
            $address['village'] ?? null,
            $address['town'] ?? null,
            $address['city'] ?? null,
            $address['municipality'] ?? null,
            $address['suburb'] ?? null,
            $address['hamlet'] ?? null,
            $payload['name'] ?? null,
        ]);

        $admin1 = $this->firstNonEmptyDistinct([
            $address['county'] ?? null,
            $address['state'] ?? null,
            $address['province'] ?? null,
            $address['region'] ?? null,
        ], $name);

        $country = $this->cleanString($address['country'] ?? null);
        $label = $this->buildPlaceLabel([$name, $admin1, $country]);

        if ($label === '' && is_string($payload['display_name'] ?? null)) {
            $displayParts = array_slice(
                array_values(array_filter(array_map('trim', explode(',', $payload['display_name'])))),
                0,
                3
            );
            $label = $this->buildPlaceLabel($displayParts);
        }

        if ($label === '') {
            return $this->buildCoordinateFallback($latitude, $longitude);
        }

        $result = [
            'label' => $label,
            'name' => $name,
            'admin1' => $admin1,
            'country' => $country,
            'latitude' => $roundedLat,
            'longitude' => $roundedLon,
            'source' => 'nominatim',
        ];

        Cache::put($cacheKey, $result, self::REVERSE_CACHE_TTL_SECONDS);

        return $result;
    }

    protected function buildReverseCacheKey(float $latitude, float $longitude): string
    {
        $latBucket = round($latitude, 2) + 0.0;
        $lonBucket = round($longitude, 2) + 0.0;

        return sprintf(
            'geocoding:reverse:%s:%s',
            number_format($latBucket, 2, '.', ''),
            number_format($lonBucket, 2, '.', '')
        );
    }

    /**
     * @return array{
     *     label: string,
     *     name: null,
     *     admin1: null,
     *     country: null,
     *     latitude: float,
     *     longitude: float,
     *     source: string
     * }
     */
    protected function buildCoordinateFallback(float $latitude, float $longitude): array
    {
        return [
            'label' => sprintf('Field (%.4f, %.4f)', $latitude, $longitude),
            'name' => null,
            'admin1' => null,
            'country' => null,
            'latitude' => round($latitude, 4),
            'longitude' => round($longitude, 4),
            'source' => 'coordinates',
        ];
    }

    /**
     * Join non-empty location components while deduplicating identical parts case-insensitively.
     *
     * @param list<?string> $parts
     */
    protected function buildPlaceLabel(array $parts): string
    {
        $unique = [];
        $seen = [];

        foreach ($parts as $part) {
            $cleaned = $this->cleanString($part);
            if ($cleaned === null) {
                continue;
            }

            $key = mb_strtolower($cleaned, 'UTF-8');
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $unique[] = $cleaned;
        }

        return implode(', ', $unique);
    }

    protected function cleanString(mixed $value): ?string
    {
        if (!is_string($value) && !is_numeric($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param list<mixed> $candidates
     */
    protected function firstNonEmpty(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            $cleaned = $this->cleanString($candidate);
            if ($cleaned !== null) {
                return $cleaned;
            }
        }

        return null;
    }

    /**
     * Pick the first non-empty candidate that differs from $exclude (falling back to any non-empty candidate).
     *
     * @param list<mixed> $candidates
     */
    protected function firstNonEmptyDistinct(array $candidates, ?string $exclude): ?string
    {
        $fallback = null;
        $excludeKey = $exclude !== null ? mb_strtolower($exclude, 'UTF-8') : null;

        foreach ($candidates as $candidate) {
            $cleaned = $this->cleanString($candidate);
            if ($cleaned === null) {
                continue;
            }

            if ($fallback === null) {
                $fallback = $cleaned;
            }

            if ($excludeKey === null || mb_strtolower($cleaned, 'UTF-8') !== $excludeKey) {
                return $cleaned;
            }
        }

        return $fallback;
    }
}
