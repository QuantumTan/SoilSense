<?php

namespace App\Services\Concerns;

use App\Models\SoilSample;

trait ResolvesFieldCoordinates
{
    /**
     * Resolve latitude, longitude, coordinate source, and location label cleanly.
     *
     * @return array{0: float, 1: float, 2: string, 3: string}
     */
    protected function resolveCoordinates(
        ?SoilSample $sample,
        ?float $latitude,
        ?float $longitude,
        array $config
    ): array {
        if ($this->areValidCoordinates($latitude, $longitude)) {
            $locationLabel = trim((string) ($sample?->location ?? ''));

            return [
                (float) $latitude,
                (float) $longitude,
                'sample',
                $locationLabel !== '' ? $locationLabel : sprintf('%.4f, %.4f', $latitude, $longitude),
            ];
        }

        if ($sample !== null && $this->areValidCoordinates($sample->latitude, $sample->longitude)) {
            $locationLabel = trim((string) ($sample->location ?? ''));

            return [
                (float) $sample->latitude,
                (float) $sample->longitude,
                'sample',
                $locationLabel !== '' ? $locationLabel : sprintf('%.4f, %.4f', $sample->latitude, $sample->longitude),
            ];
        }

        $defaultLat = (float) ($config['default_latitude'] ?? 14.1699);
        $defaultLon = (float) ($config['default_longitude'] ?? 121.2441);
        $defaultLabel = (string) ($config['default_location_label'] ?? 'Laguna, PH (Default)');

        return [$defaultLat, $defaultLon, 'default', $defaultLabel];
    }

    protected function areValidCoordinates(?float $lat, ?float $lon): bool
    {
        return $lat !== null
            && $lon !== null
            && $lat >= -90.0 && $lat <= 90.0
            && $lon >= -180.0 && $lon <= 180.0;
    }

    protected function formatRoundedCoordinateKey(string $prefix, float $latitude, float $longitude, string $suffix = ''): string
    {
        $base = sprintf(
            '%s:%s:%s',
            $prefix,
            number_format($latitude, 2, '.', ''),
            number_format($longitude, 2, '.', '')
        );

        return $suffix !== '' ? "{$base}:{$suffix}" : $base;
    }
}
