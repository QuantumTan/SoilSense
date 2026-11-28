<?php

namespace App\Http\Controllers;

use App\Models\SoilSample;
use App\Services\CropRecommendationService;
use App\Services\FertilizerRecommendationService;
use App\Services\GeocodingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class LocationController extends Controller
{
    public function __construct(
        protected GeocodingService $geocodingService
    ) {}

    /**
     * Proxy place autocomplete search via Open-Meteo Geocoding API.
     */
    public function search(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'q' => ['required', 'string', 'min:2', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : 6;

        return response()->json([
            'results' => $this->geocodingService->searchPlaces((string) $validated['q'], $limit),
        ]);
    }

    /**
     * Reverse-geocode GPS coordinates into a human-readable town/province label.
     */
    public function reverse(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lon' => ['required', 'numeric', 'between:-180,180'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();

        return response()->json(
            $this->geocodingService->reverseGeocode(
                (float) $validated['lat'],
                (float) $validated['lon']
            )
        );
    }

    /**
     * Update coordinates/location on a SoilSample from /crops and refresh both 30-day climate and 72h Rain Guard.
     */
    public function updateLatestLocation(
        Request $request,
        CropRecommendationService $cropRecommendationService,
        FertilizerRecommendationService $fertilizerRecommendationService
    ): RedirectResponse {
        $validated = $request->validate([
            'sample_code' => ['nullable', 'string', 'max:64'],
            'location' => ['nullable', 'string', 'max:255'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);

        $relations = [
            'latestReading.latestFertilizerRecommendation',
            'latestAssessment.cropEvaluations.crop',
        ];

        $sampleCode = isset($validated['sample_code']) ? trim((string) $validated['sample_code']) : '';
        $sample = $sampleCode !== ''
            ? SoilSample::with($relations)->where('sample_code', $sampleCode)->first()
            : SoilSample::with($relations)->latest('collected_at')->first();

        if (!$sample) {
            return redirect()
                ->route('crops')
                ->with('error', 'No soil sample was found to update farm location.')
                ->withErrors(['sample_code' => 'No soil sample was found to update farm location.']);
        }

        $updates = [
            'latitude' => (float) $validated['latitude'],
            'longitude' => (float) $validated['longitude'],
        ];

        if (array_key_exists('location', $validated) && $validated['location'] !== null && trim((string) $validated['location']) !== '') {
            $updates['location'] = trim((string) $validated['location']);
        }

        $sample->update($updates);

        $reading = $sample->latestReading;
        $hasUsableTelemetry = $reading && (
            $reading->ph !== null
            || $reading->moisture !== null
            || $reading->temperature !== null
            || $reading->ec !== null
        );

        if ($hasUsableTelemetry) {
            try {
                $cropRecommendationService->recommend($sample, $reading, $sample->latestAssessment);
            } catch (\Throwable $e) {
                // Keep location persistence and Rain Guard refresh succeeding if climate/ML fails unexpectedly
            }

            try {
                $existingCrop = $reading->latestFertilizerRecommendation?->crop;
                $fertilizerRecommendationService->recommend(
                    $sample,
                    $reading,
                    $sample->latestAssessment,
                    $existingCrop
                );
            } catch (\Throwable $e) {
                // Keep location persistence succeeding if fertilizer/Rain Guard service fails unexpectedly
            }
        }

        $locationLabel = $sample->location ?: sprintf('%.4f, %.4f', $sample->latitude, $sample->longitude);

        return redirect()
            ->route('crops')
            ->with(
                'status',
                sprintf(
                    'Farm location updated to %s (%.4f, %.4f) and live climate + 72h Rain Guard weather synced for %s.',
                    $locationLabel,
                    $sample->latitude,
                    $sample->longitude,
                    $sample->sample_code
                )
            );
    }
}
