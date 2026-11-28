<?php

namespace App\Services;

use App\Models\SoilSample;
use App\Services\Concerns\ResolvesFieldCoordinates;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SeasonalClimateService
{
    use ResolvesFieldCoordinates;

    /**
     * Fetch 30-day seasonal analog climate (mean air temperature, mean relative humidity,
     * and cumulative rainfall) from Open-Meteo Archive using the prior-year matching calendar window.
     * Caches valid payloads for 24h and uses a short circuit breaker + Laguna climatology fallback offline.
     */
    public function fetchSeasonalContext(
        ?SoilSample $sample = null,
        ?float $latitude = null,
        ?float $longitude = null,
        ?Carbon $referenceDate = null
    ): array {
        $spec = $this->prepareClimateRequest($sample, $latitude, $longitude, $referenceDate);
        if ($spec['hit']) {
            return $spec['context'];
        }

        $timeoutSeconds = (int) $spec['timeout_seconds'];

        try {
            $response = Http::acceptJson()
                ->connectTimeout(min(2, $timeoutSeconds))
                ->timeout($timeoutSeconds)
                ->get($spec['url'], $spec['query']);

            return $this->finalizeClimateResponse($response, $spec, $sample);
        } catch (ConnectionException $e) {
            return $this->finalizeClimateResponse(null, $spec, $sample, $e);
        } catch (\Throwable $e) {
            return $this->finalizeClimateResponse(null, $spec, $sample, $e);
        }
    }

    /**
     * Check cache and circuit breaker, and prepare Open-Meteo Archive request parameters for Http::pool().
     *
     * @return array<string, mixed>
     */
    public function prepareClimateRequest(
        ?SoilSample $sample = null,
        ?float $latitude = null,
        ?float $longitude = null,
        ?Carbon $referenceDate = null
    ): array {
        $config = (array) config('crop_ml.climate', []);
        $archiveUrl = (string) ($config['open_meteo_archive_url'] ?? 'https://archive-api.open-meteo.com/v1/archive');
        $timeoutSeconds = max(1, (int) ($config['timeout_seconds'] ?? 4));
        $windowDays = max(7, min(90, (int) ($config['window_days'] ?? 30)));
        $ttlSeconds = max(0, (int) ($config['cache_ttl_seconds'] ?? 86400));
        $cooldownSeconds = max(0, (int) ($config['failure_cooldown_seconds'] ?? 60));

        [$resolvedLat, $resolvedLon, $coordSource, $locationLabel] = $this->resolveCoordinates(
            $sample,
            $latitude,
            $longitude,
            $config
        );

        $now = $referenceDate ? $referenceDate->copy() : Carbon::now();
        $month = (int) $now->month;
        $startDate = $now->copy()->subYear();
        $endDate = $startDate->copy()->addDays($windowDays - 1);
        $windowLabel = sprintf('%s to %s (%d-day analog)', $startDate->format('M d, Y'), $endDate->format('M d, Y'), $windowDays);

        $cacheKey = $this->formatRoundedCoordinateKey('climate:seasonal', $resolvedLat, $resolvedLon, sprintf('m%02d:d%d', $month, $windowDays));
        $downKey = $this->formatRoundedCoordinateKey('climate:seasonal:down', $resolvedLat, $resolvedLon, sprintf('m%02d', $month));

        $cached = Cache::get($cacheKey);
        if (is_array($cached) && isset($cached['mean_air_temp_c'])) {
            $cached['cached'] = true;
            $cached['coordinate_source'] = $coordSource;
            $cached['latitude'] = $resolvedLat;
            $cached['longitude'] = $resolvedLon;
            $cached['location_label'] = $locationLabel;
            $cached['window_days'] = $windowDays;
            $cached['window_label'] = $windowLabel;

            return [
                'hit' => true,
                'context' => $cached,
            ];
        }

        if ($cooldownSeconds > 0 && Cache::get($downKey)) {
            return [
                'hit' => true,
                'context' => $this->buildFallbackClimatology(
                    $resolvedLat,
                    $resolvedLon,
                    $coordSource,
                    $locationLabel,
                    $month,
                    $windowLabel,
                    $config,
                    'Open-Meteo seasonal climate service is temporarily cooling down after a prior failure; using Philippine regional monthly climatology.'
                ),
            ];
        }

        return [
            'hit' => false,
            'url' => $archiveUrl,
            'timeout_seconds' => $timeoutSeconds,
            'query' => [
                'latitude' => $resolvedLat,
                'longitude' => $resolvedLon,
                'start_date' => $startDate->format('Y-m-d'),
                'end_date' => $endDate->format('Y-m-d'),
                'daily' => 'temperature_2m_mean,relative_humidity_2m_mean,precipitation_sum',
                'timezone' => 'auto',
            ],
            'meta' => [
                'cache_key' => $cacheKey,
                'down_key' => $downKey,
                'ttl_seconds' => $ttlSeconds,
                'cooldown_seconds' => $cooldownSeconds,
                'window_days' => $windowDays,
                'window_label' => $windowLabel,
                'month' => $month,
                'resolved_lat' => $resolvedLat,
                'resolved_lon' => $resolvedLon,
                'coord_source' => $coordSource,
                'location_label' => $locationLabel,
                'config' => $config,
                'url' => $archiveUrl,
            ],
        ];
    }

    /**
     * Finalize Open-Meteo Archive Response (or failure) produced by fetchSeasonalContext() or Http::pool().
     *
     * @param array<string, mixed> $spec
     */
    public function finalizeClimateResponse(
        ?Response $response,
        array $spec,
        ?SoilSample $sample = null,
        ?\Throwable $exception = null
    ): array {
        $meta = $spec['meta'];
        $resolvedLat = (float) $meta['resolved_lat'];
        $resolvedLon = (float) $meta['resolved_lon'];
        $coordSource = (string) $meta['coord_source'];
        $locationLabel = (string) $meta['location_label'];
        $month = (int) $meta['month'];
        $windowDays = (int) $meta['window_days'];
        $windowLabel = (string) $meta['window_label'];
        $ttlSeconds = (int) $meta['ttl_seconds'];
        $cooldownSeconds = (int) $meta['cooldown_seconds'];
        $downKey = (string) $meta['down_key'];
        $config = (array) $meta['config'];
        $url = (string) $meta['url'];

        if ($exception !== null) {
            if ($exception instanceof ConnectionException) {
                Log::warning('Seasonal climate archive connection failed', [
                    'sample_id' => $sample?->id,
                    'endpoint' => $url,
                    'exception' => $exception::class,
                    'message' => $exception->getMessage(),
                ]);
            } else {
                Log::error('Seasonal climate archive request threw unexpected exception', [
                    'sample_id' => $sample?->id,
                    'endpoint' => $url,
                    'exception' => $exception::class,
                    'message' => $exception->getMessage(),
                ]);
            }

            if ($cooldownSeconds > 0) {
                Cache::put($downKey, true, $cooldownSeconds);
            }

            return $this->buildFallbackClimatology(
                $resolvedLat,
                $resolvedLon,
                $coordSource,
                $locationLabel,
                $month,
                $windowLabel,
                $config,
                'Unable to reach Open-Meteo Archive service; using regional monthly climatology fallback.'
            );
        }

        if ($response === null || !$response->successful()) {
            $status = $response?->status() ?? 0;
            Log::warning('Seasonal climate archive returned unsuccessful HTTP status', [
                'sample_id' => $sample?->id,
                'endpoint' => $url,
                'status' => $status,
            ]);

            if ($cooldownSeconds > 0 && ($status >= 500 || $status === 429 || $status === 0)) {
                Cache::put($downKey, true, $cooldownSeconds);
            }

            return $this->buildFallbackClimatology(
                $resolvedLat,
                $resolvedLon,
                $coordSource,
                $locationLabel,
                $month,
                $windowLabel,
                $config,
                sprintf('Open-Meteo Archive returned HTTP %d; using regional monthly climatology fallback.', $status)
            );
        }

        $parsed = $this->parseDailySeries($response->json());
        if ($parsed === null) {
            Log::warning('Seasonal climate archive payload was incomplete or malformed', [
                'sample_id' => $sample?->id,
                'endpoint' => $url,
            ]);

            if ($cooldownSeconds > 0) {
                Cache::put($downKey, true, $cooldownSeconds);
            }

            return $this->buildFallbackClimatology(
                $resolvedLat,
                $resolvedLon,
                $coordSource,
                $locationLabel,
                $month,
                $windowLabel,
                $config,
                'Open-Meteo Archive payload was incomplete; using regional monthly climatology fallback.'
            );
        }

        $context = [
            'climate_source' => 'open_meteo_archive',
            'api_failed' => false,
            'cached' => false,
            'coordinate_source' => $coordSource,
            'latitude' => $resolvedLat,
            'longitude' => $resolvedLon,
            'location_label' => $locationLabel,
            'mean_air_temp_c' => round(array_sum($parsed['temps']) / count($parsed['temps']), 2),
            'mean_humidity_pct' => round(array_sum($parsed['humidities']) / count($parsed['humidities']), 2),
            'seasonal_rainfall_mm' => round(array_sum($parsed['precips']), 2),
            'window_days' => $windowDays,
            'window_label' => $windowLabel,
            'message' => null,
            'evaluated_at' => Carbon::now()->toIso8601String(),
        ];

        if ($ttlSeconds > 0) {
            $cacheable = $context;
            unset(
                $cacheable['coordinate_source'],
                $cacheable['latitude'],
                $cacheable['longitude'],
                $cacheable['location_label'],
                $cacheable['window_label']
            );
            Cache::put((string) $meta['cache_key'], $cacheable, $ttlSeconds);
        }

        return $context;
    }

    /**
     * @return array{temps: list<float>, humidities: list<float>, precips: list<float>}|null
     */
    protected function parseDailySeries(mixed $payload): ?array
    {
        if (!is_array($payload) || !isset($payload['daily']) || !is_array($payload['daily'])) {
            return null;
        }

        $daily = $payload['daily'];
        $tempRaw = $daily['temperature_2m_mean'] ?? null;
        $humRaw = $daily['relative_humidity_2m_mean'] ?? null;
        $precipRaw = $daily['precipitation_sum'] ?? null;

        if (!is_array($tempRaw) || !is_array($humRaw) || !is_array($precipRaw)) {
            return null;
        }

        $temps = array_values(array_map('floatval', array_filter($tempRaw, 'is_numeric')));
        $humidities = array_values(array_map('floatval', array_filter($humRaw, 'is_numeric')));
        $precips = array_values(array_map('floatval', array_filter($precipRaw, 'is_numeric')));

        if ($temps === [] || $humidities === [] || $precips === []) {
            return null;
        }

        return [
            'temps' => $temps,
            'humidities' => $humidities,
            'precips' => $precips,
        ];
    }

    protected function buildFallbackClimatology(
        float $latitude,
        float $longitude,
        string $coordSource,
        string $locationLabel,
        int $month,
        string $windowLabel,
        array $config,
        string $message
    ): array {
        $table = (array) ($config['fallback_climatology'] ?? []);
        $entry = $table[$month] ?? ['temp' => 27.2, 'humidity' => 80.0, 'rainfall' => 120.0];

        return [
            'climate_source' => 'fallback_climatology',
            'api_failed' => true,
            'cached' => false,
            'coordinate_source' => $coordSource,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'location_label' => $locationLabel,
            'mean_air_temp_c' => (float) $entry['temp'],
            'mean_humidity_pct' => (float) $entry['humidity'],
            'seasonal_rainfall_mm' => (float) $entry['rainfall'],
            'window_days' => (int) ($config['window_days'] ?? 30),
            'window_label' => $windowLabel . ' (Offline Climatology)',
            'message' => $message,
            'evaluated_at' => Carbon::now()->toIso8601String(),
        ];
    }
}
