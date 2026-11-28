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

class RainGuardService
{
    use ResolvesFieldCoordinates;

    public const STATUS_PROCEED = 'proceed';
    public const STATUS_DELAY = 'delay';
    public const STATUS_MANUAL_CHECK = 'manual_check';

    private const MAX_FORECAST_HOURS = 72;
    private const MIN_DRY_WINDOW_HOURS = 6;
    private const DRY_PRECIP_THRESHOLD_MM = 0.2;
    private const CIRCUIT_BREAKER_KEY = 'weather:rainguard:down';

    /**
     * Assess 72-hour rainfall risk via Open-Meteo and return a Rain Guard advisory.
     * Caches successful parsed advisories only; fails safe to manual_check on errors.
     */
    public function assess(?SoilSample $sample = null, ?float $latitude = null, ?float $longitude = null): array
    {
        $spec = $this->prepareForecastRequest($sample, $latitude, $longitude);
        if ($spec['hit']) {
            return $spec['advisory'];
        }

        $timeoutSeconds = (int) $spec['timeout_seconds'];

        try {
            $response = Http::acceptJson()
                ->connectTimeout(min(2, $timeoutSeconds))
                ->timeout($timeoutSeconds)
                ->get($spec['url'], $spec['query']);

            return $this->finalizeForecastResponse($response, $spec, $sample);
        } catch (ConnectionException $e) {
            return $this->finalizeForecastResponse(null, $spec, $sample, $e);
        } catch (\Throwable $e) {
            return $this->finalizeForecastResponse(null, $spec, $sample, $e);
        }
    }

    /**
     * Check cache and circuit breaker, and prepare HTTP request parameters for Http::pool() or assess().
     *
     * @return array<string, mixed>
     */
    public function prepareForecastRequest(
        ?SoilSample $sample = null,
        ?float $latitude = null,
        ?float $longitude = null
    ): array {
        $config = (array) config('fertilizer.rain_guard', []);
        $rainThresholdMm = (float) ($config['rain_threshold_mm'] ?? 10.0);
        $probThreshold = (int) ($config['rain_probability_threshold'] ?? 60);
        $ttlSeconds = max(0, (int) ($config['cache_ttl_seconds'] ?? 3600));
        $timeoutSeconds = max(1, (int) ($config['timeout_seconds'] ?? 5));
        $cooldownSeconds = max(0, (int) ($config['failure_cooldown_seconds'] ?? 60));
        $openMeteoUrl = (string) ($config['open_meteo_url'] ?? 'https://api.open-meteo.com/v1/forecast');

        [$resolvedLat, $resolvedLon, $coordSource, $locationLabel] = $this->resolveCoordinates(
            $sample,
            $latitude,
            $longitude,
            $config
        );

        $cacheKey = $this->buildCacheKey($resolvedLat, $resolvedLon);

        $cached = Cache::get($cacheKey);
        if (is_array($cached) && isset($cached['status'])) {
            $cached['cached'] = true;
            $cached['coordinate_source'] = $coordSource;
            $cached['latitude'] = $resolvedLat;
            $cached['longitude'] = $resolvedLon;
            $cached['location_label'] = $locationLabel;

            return [
                'hit' => true,
                'advisory' => $cached,
            ];
        }

        if ($cooldownSeconds > 0 && Cache::get(self::CIRCUIT_BREAKER_KEY)) {
            return [
                'hit' => true,
                'advisory' => $this->buildManualCheckAdvisory(
                    $resolvedLat,
                    $resolvedLon,
                    $coordSource,
                    $locationLabel,
                    $rainThresholdMm,
                    $probThreshold,
                    'Weather forecast service is temporarily cooling down after a prior failure. Perform a manual local weather check before applying fertilizer.'
                ),
            ];
        }

        return [
            'hit' => false,
            'url' => $openMeteoUrl,
            'timeout_seconds' => $timeoutSeconds,
            'query' => [
                'latitude' => $resolvedLat,
                'longitude' => $resolvedLon,
                'hourly' => 'precipitation,precipitation_probability',
                'forecast_hours' => self::MAX_FORECAST_HOURS,
                'timezone' => 'auto',
            ],
            'meta' => [
                'cache_key' => $cacheKey,
                'ttl_seconds' => $ttlSeconds,
                'cooldown_seconds' => $cooldownSeconds,
                'rain_threshold_mm' => $rainThresholdMm,
                'prob_threshold' => $probThreshold,
                'resolved_lat' => $resolvedLat,
                'resolved_lon' => $resolvedLon,
                'coord_source' => $coordSource,
                'location_label' => $locationLabel,
                'url' => $openMeteoUrl,
            ],
        ];
    }

    /**
     * Parse an Open-Meteo Response (or failure) produced by assess() or Http::pool().
     *
     * @param array<string, mixed> $spec
     */
    public function finalizeForecastResponse(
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
        $rainThresholdMm = (float) $meta['rain_threshold_mm'];
        $probThreshold = (int) $meta['prob_threshold'];
        $ttlSeconds = (int) $meta['ttl_seconds'];
        $cooldownSeconds = (int) $meta['cooldown_seconds'];
        $url = (string) $meta['url'];

        if ($exception !== null) {
            if ($exception instanceof ConnectionException) {
                Log::warning('RainGuard weather request connection failed', [
                    'sample_id' => $sample?->id,
                    'endpoint' => $url,
                    'exception' => $exception::class,
                    'message' => $exception->getMessage(),
                ]);
            } else {
                Log::error('RainGuard weather request threw unexpected exception', [
                    'sample_id' => $sample?->id,
                    'endpoint' => $url,
                    'exception' => $exception::class,
                    'message' => $exception->getMessage(),
                ]);
            }

            if ($cooldownSeconds > 0) {
                Cache::put(self::CIRCUIT_BREAKER_KEY, true, $cooldownSeconds);
            }

            return $this->buildManualCheckAdvisory(
                $resolvedLat,
                $resolvedLon,
                $coordSource,
                $locationLabel,
                $rainThresholdMm,
                $probThreshold,
                'Unable to reach Open-Meteo weather service. Perform a manual local weather check before applying fertilizer.'
            );
        }

        if ($response === null || !$response->successful()) {
            $status = $response?->status() ?? 0;
            Log::warning('RainGuard weather service returned unsuccessful HTTP status', [
                'sample_id' => $sample?->id,
                'endpoint' => $url,
                'status' => $status,
            ]);

            if ($cooldownSeconds > 0 && ($status >= 500 || $status === 429 || $status === 0)) {
                Cache::put(self::CIRCUIT_BREAKER_KEY, true, $cooldownSeconds);
            }

            return $this->buildManualCheckAdvisory(
                $resolvedLat,
                $resolvedLon,
                $coordSource,
                $locationLabel,
                $rainThresholdMm,
                $probThreshold,
                sprintf(
                    'Weather service returned HTTP %d. Perform a manual local weather check before applying fertilizer.',
                    $status
                )
            );
        }

        $payload = $response->json();
        $parsed = $this->parseHourlySeries($payload);

        if ($parsed === null) {
            Log::warning('RainGuard weather payload was malformed or lacked valid future hourly entries', [
                'sample_id' => $sample?->id,
                'endpoint' => $url,
            ]);

            if ($cooldownSeconds > 0) {
                Cache::put(self::CIRCUIT_BREAKER_KEY, true, $cooldownSeconds);
            }

            return $this->buildManualCheckAdvisory(
                $resolvedLat,
                $resolvedLon,
                $coordSource,
                $locationLabel,
                $rainThresholdMm,
                $probThreshold,
                'Weather forecast response was malformed or incomplete. Perform a manual local weather check before applying fertilizer.'
            );
        }

        $validPrecips = array_values(array_filter($parsed['precipitation'], fn ($v) => $v !== null));
        $validProbs = array_values(array_filter($parsed['probability'], fn ($v) => $v !== null));

        $precipSum = round(array_sum($validPrecips), 2);
        $maxProb = (int) round(max($validProbs));
        $shouldDelay = $precipSum > $rainThresholdMm || $maxProb > $probThreshold;

        $dryWindow = $shouldDelay
            ? $this->findDryWindow(
                $parsed['time'],
                $parsed['slot_times'],
                $parsed['precipitation'],
                $parsed['probability'],
                $probThreshold
            )
            : null;

        if ($shouldDelay) {
            $status = self::STATUS_DELAY;
            $windowNote = $dryWindow !== null
                ? " Suggested dry window: {$dryWindow['label']}."
                : sprintf(' No clear %d-hour dry window was found within the next 72 hours.', self::MIN_DRY_WINDOW_HOURS);
            $message = sprintf(
                'Heavy rain risk detected over the next 72h (%.1f mm total, %d%% max probability). Delay fertilizer application to reduce nutrient runoff.%s',
                $precipSum,
                $maxProb,
                $windowNote
            );
        } else {
            $status = self::STATUS_PROCEED;
            $message = sprintf(
                '72-hour rainfall outlook is favorable (%.1f mm total, %d%% max probability). Safe to proceed with scheduled application.',
                $precipSum,
                $maxProb
            );
        }

        $advisory = [
            'status' => $status,
            'api_failed' => false,
            'cached' => false,
            'coordinate_source' => $coordSource,
            'latitude' => $resolvedLat,
            'longitude' => $resolvedLon,
            'location_label' => $locationLabel,
            'precipitation_sum_mm' => $precipSum,
            'max_precipitation_probability' => $maxProb,
            'rain_threshold_mm' => $rainThresholdMm,
            'rain_probability_threshold' => $probThreshold,
            'suggested_dry_window' => $dryWindow,
            'message' => $message,
            'evaluated_at' => Carbon::now()->toIso8601String(),
        ];

        if ($ttlSeconds > 0) {
            // Store location-neutral weather values in cache; caller identity is always overlaid on cache hit
            $cacheable = $advisory;
            unset($cacheable['coordinate_source'], $cacheable['latitude'], $cacheable['longitude'], $cacheable['location_label']);
            Cache::put((string) $meta['cache_key'], $cacheable, $ttlSeconds);
        }

        return $advisory;
    }

    protected function buildCacheKey(float $latitude, float $longitude): string
    {
        return $this->formatRoundedCoordinateKey('rain_guard:forecast', $latitude, $longitude);
    }

    /**
     * Validate and extract up to 72 current/future hourly forecast entries from Open-Meteo payload,
     * preserving timeline alignment for missing/null slots so gaps never merge into false dry windows.
     *
     * @return array{
     *     time: list<string>,
     *     slot_times: list<?Carbon>,
     *     precipitation: list<?float>,
     *     probability: list<?float>
     * }|null
     */
    protected function parseHourlySeries(mixed $payload): ?array
    {
        if (!is_array($payload) || !isset($payload['hourly']) || !is_array($payload['hourly'])) {
            return null;
        }

        $hourly = $payload['hourly'];
        $precipRaw = $hourly['precipitation'] ?? null;
        $probRaw = $hourly['precipitation_probability'] ?? null;
        $timeRaw = $hourly['time'] ?? [];

        if (!is_array($precipRaw) || !is_array($probRaw) || $precipRaw === [] || $probRaw === []) {
            return null;
        }

        $timezone = is_string($payload['timezone'] ?? null) && trim($payload['timezone']) !== ''
            ? trim($payload['timezone'])
            : (string) config('app.timezone', 'UTC');

        try {
            $nowHour = Carbon::now($timezone)->startOfHour();
        } catch (\Throwable) {
            $timezone = 'UTC';
            $nowHour = Carbon::now('UTC')->startOfHour();
        }

        $rawCount = min(count($precipRaw), count($probRaw));
        $times = [];
        $slotTimes = [];
        $precips = [];
        $probs = [];
        $validCount = 0;

        for ($i = 0; $i < $rawCount; $i++) {
            $rawTime = isset($timeRaw[$i]) && is_string($timeRaw[$i]) && trim($timeRaw[$i]) !== ''
                ? trim($timeRaw[$i])
                : null;

            $slotTime = null;
            if ($rawTime !== null) {
                try {
                    $slotTime = Carbon::parse($rawTime, $timezone);
                } catch (\Throwable) {
                    $slotTime = null;
                }
            }

            if ($slotTime !== null && $slotTime->lt($nowHour)) {
                continue;
            }

            if (count($times) >= self::MAX_FORECAST_HOURS) {
                break;
            }

            $times[] = $rawTime ?? sprintf('hour_%02d', count($times));
            $slotTimes[] = $slotTime;

            if (!is_numeric($precipRaw[$i]) || !is_numeric($probRaw[$i])) {
                // Preserve slot alignment as null so non-contiguous gaps break dry-window runs
                $precips[] = null;
                $probs[] = null;
                continue;
            }

            $precips[] = max(0.0, (float) $precipRaw[$i]);
            $probs[] = max(0.0, min(100.0, (float) $probRaw[$i]));
            $validCount++;
        }

        if ($validCount === 0) {
            return null;
        }

        return [
            'time' => $times,
            'slot_times' => $slotTimes,
            'precipitation' => $precips,
            'probability' => $probs,
        ];
    }

    /**
     * Find the best contiguous dry window (>= 6h) within the forecast.
     *
     * @param list<string> $times
     * @param list<?Carbon> $slotTimes
     * @param list<?float> $precips
     * @param list<?float> $probs
     * @return array{start: string, end: string, hours: int, label: string}|null
     */
    protected function findDryWindow(
        array $times,
        array $slotTimes,
        array $precips,
        array $probs,
        int $probThreshold
    ): ?array {
        $count = count($precips);
        $bestRun = null;
        $currentStart = null;
        $currentLen = 0;

        for ($i = 0; $i < $count; $i++) {
            $isContiguous = true;
            if ($currentStart !== null && $i > 0) {
                $prevTime = $slotTimes[$i - 1] ?? null;
                $currTime = $slotTimes[$i] ?? null;
                if ($prevTime !== null && $currTime !== null && (int) $prevTime->diffInHours($currTime, false) !== 1) {
                    $isContiguous = false;
                }
            }

            $isDry = $precips[$i] !== null
                && $probs[$i] !== null
                && $precips[$i] <= self::DRY_PRECIP_THRESHOLD_MM
                && $probs[$i] <= $probThreshold;

            if ($isDry) {
                if ($currentStart === null || !$isContiguous) {
                    $currentStart = $i;
                    $currentLen = 1;
                } else {
                    $currentLen++;
                }

                if ($bestRun === null || $currentLen > $bestRun['hours']) {
                    $bestRun = [
                        'start_idx' => $currentStart,
                        'end_idx' => $i,
                        'hours' => $currentLen,
                    ];
                }
            } else {
                $currentStart = null;
                $currentLen = 0;
            }
        }

        if ($bestRun === null || $bestRun['hours'] < self::MIN_DRY_WINDOW_HOURS) {
            return null;
        }

        $start = $times[$bestRun['start_idx']];
        $endSlotTime = $slotTimes[$bestRun['end_idx']] ?? null;
        $end = $endSlotTime !== null
            ? $endSlotTime->copy()->addHour()->format('Y-m-d\TH:i')
            : sprintf('hour_%02d', $bestRun['end_idx'] + 1);

        return [
            'start' => $start,
            'end' => $end,
            'hours' => $bestRun['hours'],
            'label' => "{$start} to {$end} ({$bestRun['hours']}h dry window)",
        ];
    }

    protected function buildManualCheckAdvisory(
        float $latitude,
        float $longitude,
        string $coordSource,
        string $locationLabel,
        float $rainThresholdMm,
        int $probThreshold,
        string $message
    ): array {
        return [
            'status' => self::STATUS_MANUAL_CHECK,
            'api_failed' => true,
            'cached' => false,
            'coordinate_source' => $coordSource,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'location_label' => $locationLabel,
            'precipitation_sum_mm' => null,
            'max_precipitation_probability' => null,
            'rain_threshold_mm' => $rainThresholdMm,
            'rain_probability_threshold' => $probThreshold,
            'suggested_dry_window' => null,
            'message' => $message,
            'evaluated_at' => Carbon::now()->toIso8601String(),
        ];
    }
}
