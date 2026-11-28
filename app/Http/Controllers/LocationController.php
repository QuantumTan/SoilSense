<?php

namespace App\Http\Controllers;

use App\Services\CropRecommendationService;
use App\Services\FertilizerRecommendationService;
use App\Services\GeocodingService;
use App\Models\SoilSample;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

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
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $validated = $validator->validated();
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : 6;

        $outcome = $this->geocodingService->searchPlacesWithStatus((string) $validated['q'], $limit);

        if (!empty($outcome['degraded'])) {
            return response()->json([
                'results' => [],
                'degraded' => true,
                'message' => $outcome['error'] ?? 'Location search unavailable. Enter coordinates manually or retry shortly.',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return response()->json([
            'results' => $outcome['results'] ?? [],
            'degraded' => false,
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
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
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
     * Update coordinates/location on an owned SoilSample from /crops and refresh both 30-day climate and 72h Rain Guard.
     */
    public function updateLatestLocation(
        Request $request,
        CropRecommendationService $cropRecommendationService,
        FertilizerRecommendationService $fertilizerRecommendationService
    ): RedirectResponse {
        $user = $request->user();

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
        $baseQuery = SoilSample::with($relations)->where('user_id', $user->id);

        $sample = $sampleCode !== ''
            ? (clone $baseQuery)->where('sample_code', $sampleCode)->first()
            : (clone $baseQuery)->latest('collected_at')->first();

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
        $locationLabel = $sample->location ?: sprintf('%.4f, %.4f', $sample->latitude, $sample->longitude);

        $reading = $sample->latestReading;
        $hasUsableTelemetry = $reading && (
            $reading->ph !== null
            || $reading->moisture !== null
            || $reading->temperature !== null
            || $reading->ec !== null
        );

        if (!$hasUsableTelemetry) {
            return redirect()
                ->route('crops')
                ->with(
                    'status',
                    sprintf(
                        'Farm location updated to %s (%.4f, %.4f) for %s. Add soil sensor telemetry to sync climate and Rain Guard recommendations.',
                        $locationLabel,
                        $sample->latitude,
                        $sample->longitude,
                        $sample->sample_code
                    )
                );
        }

        $existingCrop = $reading->latestFertilizerRecommendation?->crop;
        $enrichment = SoilSenseController::enrichSampleWithRecommendations(
            $sample,
            $reading,
            $sample->latestAssessment,
            $fertilizerRecommendationService,
            $cropRecommendationService,
            runFertilizer: true,
            runCrop: true,
            cropOverride: $existingCrop
        );

        $cropRec = $enrichment['crop'];
        $fertRec = $enrichment['fertilizer'];
        $cropFailed = $enrichment['crop_error'] !== null;
        $fertFailed = $enrichment['fertilizer_error'] !== null;

        if ($cropFailed && $fertFailed) {
            return redirect()
                ->route('crops')
                ->with(
                    'error',
                    sprintf(
                        'Farm location saved to %s (%.4f, %.4f) for %s, but climate and Rain Guard weather sync failed. Please retry shortly.',
                        $locationLabel,
                        $sample->latitude,
                        $sample->longitude,
                        $sample->sample_code
                    )
                );
        }

        $usedFallback = $cropFailed
            || $fertFailed
            || (bool) ($cropRec?->climate_context['api_failed'] ?? false)
            || (bool) ($fertRec?->rain_advisory['api_failed'] ?? false);

        if ($usedFallback) {
            return redirect()
                ->route('crops')
                ->with(
                    'status',
                    sprintf(
                        'Farm location updated to %s (%.4f, %.4f) for %s using fallback weather/climate estimates (live upstream unavailable).',
                        $locationLabel,
                        $sample->latitude,
                        $sample->longitude,
                        $sample->sample_code
                    )
                );
        }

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
