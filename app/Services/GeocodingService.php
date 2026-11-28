<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class GeocodingService
{
    private const DEFAULT_OPEN_METEO_URL = 'https://geocoding-api.open-meteo.com/v1/search';
    private const DEFAULT_NOMINATIM_URL = 'https://nominatim.openstreetmap.org/reverse';
    private const USER_AGENT = 'SoilSense-IoT-Research/1.0';
    private const CONNECT_TIMEOUT_SECONDS = 5;
    private const REQUEST_TIMEOUT_SECONDS = 8;
    private const SEARCH_CACHE_TTL_SECONDS = 3600;
    private const REVERSE_CACHE_TTL_SECONDS = 86400;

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
        $normalizedQuery = trim($query);
        if ($normalizedQuery === '') {
            return [];
        }

        $limit = max(1, min(20, $limit));
        $cacheKey = 'geocoding:search:' . sha1(mb_strtolower($normalizedQuery, 'UTF-8') . '|' . $limit);

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $url = trim((string) config('services.geocoding.open_meteo_url', self::DEFAULT_OPEN_METEO_URL));
        if ($url === '') {
            $url = self::DEFAULT_OPEN_METEO_URL;
        }

        try {
            $response = Http::acceptJson()
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::REQUEST_TIMEOUT_SECONDS)
                ->get($url, [
                    'name' => $normalizedQuery,
                    'count' => $limit,
                    'language' => 'en',
                    'format' => 'json',
                ]);
        } catch (\Throwable $e) {
            return [];
        }

        if (!$response->successful()) {
            return [];
        }

        $payload = $response->json();
        if (!is_array($payload) || !empty($payload['error'])) {
            return [];
        }

        $rawResults = $payload['results'] ?? [];
        if (!is_array($rawResults)) {
            return [];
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

        return $results;
    }

    /**
     * Reverse-geocode coordinates via OpenStreetMap Nominatim with 24-hour rounded-coordinate caching.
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

        $url = trim((string) config('services.geocoding.nominatim_url', self::DEFAULT_NOMINATIM_URL));
        if ($url === '') {
            $url = self::DEFAULT_NOMINATIM_URL;
        }

        try {
            $response = Http::acceptJson()
                ->withHeaders([
                    'User-Agent' => self::USER_AGENT,
                ])
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::REQUEST_TIMEOUT_SECONDS)
                ->get($url, [
                    'format' => 'jsonv2',
                    'lat' => $latitude,
                    'lon' => $longitude,
                    'zoom' => 12,
                ]);
        } catch (\Throwable $e) {
            return $this->buildCoordinateFallback($latitude, $longitude);
        }

        if (!$response->successful()) {
            return $this->buildCoordinateFallback($latitude, $longitude);
        }

        $payload = $response->json();
        if (!is_array($payload) || !empty($payload['error'])) {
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
