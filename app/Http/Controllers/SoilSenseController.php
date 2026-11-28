<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreFertilizerRefreshRequest;
use App\Http\Requests\StoreSoilSampleRequest;
use App\Http\Resources\CropRecommendationResource;
use App\Http\Resources\FertilizerRecommendationResource;
use App\Models\CropProfile;
use App\Models\IotDevice;
use App\Models\SensorReading;
use App\Models\SoilAssessment;
use App\Models\SoilSample;
use App\Services\CropRecommendationService;
use App\Services\CropSuitabilityService;
use App\Services\FertilizerRecommendationService;
use App\Services\PostFertilizerCropSimulator;
use App\Services\RainGuardService;
use App\Services\SeasonalClimateService;
use App\Services\SoilAssessmentService;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response as HttpClientResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class SoilSenseController extends Controller
{
    public const TIER_PRIORITY = [
        CropSuitabilityService::TIER_STRONG_MATCH => 1,
        CropSuitabilityService::TIER_POTENTIAL_MATCH => 2,
        CropSuitabilityService::TIER_LIMITED_MATCH => 3,
        CropSuitabilityService::TIER_INSUFFICIENT_DATA => 4,
    ];

    /**
     * Public Landing Page
     */
    public function landing(): View
    {
        $crops = CropProfile::with('requirements')->take(3)->get()->map(function ($crop) {
            $req = $crop->requirements;

            return [
                'name' => $crop->name,
                'scientific' => $crop->scientific_name,
                'range' => $req ? "pH {$req->min_ph}–{$req->max_ph}" : 'pH range pending',
                'min_ph' => $req?->min_ph,
                'max_ph' => $req?->max_ph,
                'measured_ph' => null,
                'status' => 'Potential Match',
                'tone' => 'green',
                'support' => 'pH and temperature align',
                'limit' => 'EC, texture, nutrients missing',
                'image' => $crop->image_url,
            ];
        });

        $cropCount = CropProfile::count();

        return view('landing', compact('crops', 'cropCount'));
    }

    /**
     * Main Overview Dashboard scoped to the authenticated operator.
     */
    public function dashboard(Request $request, SoilAssessmentService $assessmentService): View
    {
        $user = $request->user();
        $request->attributes->set('soilsense.current_user', $user);

        $latestSample = SoilSample::with([
            'latestReading',
            'latestAssessment.cropEvaluations.crop.requirements',
            'device',
        ])
            ->where('user_id', $user->id)
            ->latest('collected_at')
            ->first();

        $reading = $latestSample?->latestReading;
        $assessment = $latestSample?->latestAssessment;

        $measurements = self::formatWebMeasurements($reading, $assessmentService, relativeTime: true);

        $crops = [];
        if ($assessment && $assessment->cropEvaluations->isNotEmpty()) {
            $sortedEvals = self::sortEvaluations($assessment->cropEvaluations);
            foreach ($sortedEvals as $eval) {
                $crop = $eval->crop;
                if (!$crop) {
                    continue;
                }
                $req = $crop->requirements;
                $crops[] = [
                    'name' => $crop->name,
                    'scientific' => $crop->scientific_name,
                    'range' => $req ? "pH {$req->min_ph}–{$req->max_ph}" : 'Pending',
                    'min_ph' => $req?->min_ph,
                    'max_ph' => $req?->max_ph,
                    'measured_ph' => $reading?->ph,
                    'status' => $eval->suitability_tier,
                    'tone' => $eval->tone,
                    'support' => $eval->supporting_factors,
                    'limit' => $eval->limiting_factors,
                    'image' => $crop->image_url,
                ];
            }
        } else {
            $crops = CropProfile::with('requirements')->take(6)->get()->map(function ($crop) use ($reading) {
                $req = $crop->requirements;

                return [
                    'name' => $crop->name,
                    'scientific' => $crop->scientific_name,
                    'range' => $req ? "pH {$req->min_ph}–{$req->max_ph}" : 'Pending',
                    'min_ph' => $req?->min_ph,
                    'max_ph' => $req?->max_ph,
                    'measured_ph' => $reading?->ph,
                    'status' => CropSuitabilityService::TIER_INSUFFICIENT_DATA,
                    'tone' => CropSuitabilityService::TONE_GRAY,
                    'support' => 'Awaiting active soil sample evaluation',
                    'limit' => 'Record at least 2 valid sensor measurements to evaluate suitability',
                    'image' => $crop->image_url,
                ];
            })->toArray();
        }

        $samples = SoilSample::with(['latestReading', 'device'])
            ->where('user_id', $user->id)
            ->latest('collected_at')
            ->take(4)
            ->get()
            ->map(function ($s) {
                $r = $s->latestReading;

                return [
                    'id' => $s->sample_code,
                    'name' => $s->name,
                    'date' => $s->collected_at->format('M d, g:i A'),
                    'location' => $s->location ?? 'Unspecified',
                    'ph' => $r && $r->ph !== null ? number_format($r->ph, 1) : '—',
                    'moisture' => $r && $r->moisture !== null ? "{$r->moisture} {$r->moisture_unit}" : '—',
                    'temperature' => $r && $r->temperature !== null ? "{$r->temperature}°C" : '—',
                    'ec' => $r && $r->ec !== null ? "{$r->ec} {$r->ec_unit}" : 'Pending',
                    'assessment' => ucfirst($s->assessment_status),
                ];
            })->toArray();

        $totalSamplesCount = SoilSample::where('user_id', $user->id)->count();

        $cutoff30 = Carbon::now()->subDays(30);
        $cutoff14 = Carbon::now()->subDays(14);
        $phSamples = SoilSample::with('latestReading')
            ->where('user_id', $user->id)
            ->orderBy('collected_at', 'desc')
            ->take(60)
            ->get(['id', 'collected_at'])
            ->filter(fn ($s) => $s->latestReading && $s->latestReading->ph !== null)
            ->values();

        $buildPhSeries = function (int $days, Carbon $cutoff) use ($phSamples): array {
            $rows = $phSamples
                ->filter(fn ($s) => $s->collected_at >= $cutoff)
                ->reverse()
                ->values();

            if ($rows->count() < 2) {
                $rows = $phSamples
                    ->take($days)
                    ->reverse()
                    ->values();
            }

            $labels = $rows->map(fn ($s) => $s->collected_at->format('M d'))->all();
            $values = $rows->map(fn ($s) => round((float) $s->latestReading->ph, 2))->all();

            $deltaText = 'Single recorded pH reading';
            if (count($values) >= 2) {
                $diff = round($values[count($values) - 1] - $values[count($values) - 2], 2);
                $sign = $diff > 0 ? '+' : '';
                $deltaText = "{$sign}{$diff} vs previous sample";
            } elseif (count($values) === 0) {
                $deltaText = 'No pH readings recorded yet';
            }

            return [
                'labels' => $labels,
                'values' => $values,
                'delta_text' => $deltaText,
            ];
        };

        $phTrendSeries = [
            '14' => $buildPhSeries(14, $cutoff14),
            '30' => $buildPhSeries(30, $cutoff30),
        ];

        $device = ($latestSample?->device && (int) $latestSample->device->user_id === (int) $user->id && $latestSample->device->device_uid === 'ESP32-01')
            ? $latestSample->device
            : (IotDevice::where('user_id', $user->id)->where('device_uid', 'ESP32-01')->first()
                ?? IotDevice::where('user_id', $user->id)->latest('last_seen_at')->first());
        $request->attributes->set('soilsense.sidebar_device', $device);

        return view('dashboard', [
            'title' => 'Overview',
            'latestSample' => $latestSample,
            'reading' => $reading,
            'assessment' => $assessment,
            'device' => $device,
            'crops' => $crops,
            'measurements' => $measurements,
            'samples' => $samples,
            'totalSamplesCount' => $totalSamplesCount,
            'phTrendSeries' => $phTrendSeries,
        ]);
    }

    /**
     * Soil Analysis page & New Test form
     */
    public function analysis(Request $request): View
    {
        $user = $request->user();
        $request->attributes->set('soilsense.current_user', $user);

        $devices = IotDevice::where('user_id', $user->id)->get();

        return view('analysis', [
            'title' => 'Soil Analysis',
            'devices' => $devices,
        ]);
    }

    /**
     * Store new soil sample, record reading, and perform assessment transaction,
     * then invoke external ML/weather enrichments outside any SQLite write transaction.
     */
    public function storeSample(
        StoreSoilSampleRequest $request,
        SoilAssessmentService $assessmentService,
        FertilizerRecommendationService $fertilizerService,
        CropRecommendationService $cropRecommendationService
    ): RedirectResponse {
        $validated = $request->validated();
        $user = $request->user();

        ['sample' => $sample, 'reading' => $reading, 'assessment' => $assessment] = DB::transaction(function () use ($validated, $user, $assessmentService): array {
            $sourceType = ($validated['is_demo'] ?? true) ? 'demo' : 'live';
            $deviceId = $validated['device_id'] ?? IotDevice::where('user_id', $user->id)->first()?->id;

            $sample = SoilSample::create([
                'sample_code' => 'SS-TMP-' . Str::ulid(),
                'name' => $validated['name'],
                'location' => $validated['location'] ?? 'Demo Farm, Laguna',
                'latitude' => $validated['latitude'] ?? null,
                'longitude' => $validated['longitude'] ?? null,
                'soil_type' => $validated['soil_type'] ?? null,
                'collected_at' => Carbon::parse($validated['collected_at']),
                'testing_method' => $validated['testing_method'],
                'source_type' => $sourceType,
                'assessment_status' => 'preliminary',
                'notes' => $validated['notes'] ?? null,
                'operator_name' => $user->name,
                'device_id' => $deviceId,
                'user_id' => $user->id,
            ]);

            $sample->update([
                'sample_code' => self::generateUniqueSampleCode($sample),
            ]);

            $reading = SensorReading::create([
                'soil_sample_id' => $sample->id,
                'device_id' => $sample->device_id,
                'ph' => $validated['ph'] ?? null,
                'moisture' => $validated['moisture'] ?? null,
                'moisture_unit' => $validated['moisture_unit'] ?? 'raw index',
                'temperature' => $validated['temperature'] ?? null,
                'ec' => $validated['ec'] ?? null,
                'ec_unit' => $validated['ec_unit'] ?? 'mS/cm',
                'is_valid' => true,
                'recorded_at' => Carbon::now(),
                'data_source' => $sample->source_type,
            ]);

            $assessment = $assessmentService->evaluateSample($sample, $reading);

            return [
                'sample' => $sample,
                'reading' => $reading,
                'assessment' => $assessment,
            ];
        });

        if (
            $reading->ph !== null
            || $reading->moisture !== null
            || $reading->temperature !== null
            || $reading->ec !== null
        ) {
            self::enrichSampleWithRecommendations(
                $sample,
                $reading,
                $assessment,
                $fertilizerService,
                $cropRecommendationService,
                runFertilizer: true,
                runCrop: true
            );
        }

        return redirect()->route('report', ['id' => $sample->sample_code])
            ->with('success', "Soil sample {$sample->sample_code} registered and assessed successfully!");
    }

    /**
     * Recalculate fertilizer recommendation for an owned sample using 4-sensor telemetry + crop/soil type.
     */
    public function refreshFertilizer(
        StoreFertilizerRefreshRequest $request,
        string $id,
        FertilizerRecommendationService $fertilizerService,
        CropRecommendationService $cropRecommendationService
    ): RedirectResponse {
        $validated = $request->validated();
        $user = $request->user();

        $sample = $this->findOwnedSampleOrFail($user->id, $id, [
            'latestReading.latestCropRecommendation',
            'latestAssessment.cropEvaluations.crop',
        ]);

        $reading = $sample->latestReading;
        if (
            !$reading
            || ($reading->ph === null && $reading->moisture === null && $reading->temperature === null && $reading->ec === null)
        ) {
            return redirect()->route('report', ['id' => $sample->sample_code])
                ->withErrors(['telemetry' => 'At least one soil sensor measurement (pH, moisture, temperature, or EC) is required to recalculate a fertilizer recommendation.']);
        }

        $sampleUpdates = [];
        foreach (['soil_type', 'latitude', 'longitude'] as $field) {
            if (array_key_exists($field, $validated) && $validated[$field] !== null) {
                $sampleUpdates[$field] = $validated[$field];
            }
        }
        if (array_key_exists('location', $validated) && $validated['location'] !== null && trim((string) $validated['location']) !== '') {
            $sampleUpdates['location'] = trim((string) $validated['location']);
        }

        $locationChanged = array_key_exists('latitude', $sampleUpdates)
            || array_key_exists('longitude', $sampleUpdates)
            || array_key_exists('location', $sampleUpdates);

        if ($sampleUpdates !== []) {
            $sample->update($sampleUpdates);
        }

        try {
            $fertilizerService->recommend(
                $sample,
                $reading,
                $sample->latestAssessment,
                $validated['crop'] ?? null
            );
        } catch (\InvalidArgumentException|\DomainException $e) {
            return redirect()->route('report', ['id' => $sample->sample_code])
                ->withErrors(['telemetry' => $e->getMessage()]);
        } catch (\Throwable $e) {
            Log::warning('Fertilizer recommendation refresh failed.', [
                'sample_id' => $sample->id,
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()->route('report', ['id' => $sample->sample_code])
                ->withErrors(['telemetry' => 'Unable to recalculate fertilizer recommendation right now. Please try again.']);
        }

        if ($locationChanged && $reading->latestCropRecommendation !== null) {
            try {
                $cropRecommendationService->recommend($sample, $reading, $sample->latestAssessment);
            } catch (\Throwable $e) {
                Log::warning('Cross-sync crop recommendation refresh failed after fertilizer location update.', [
                    'sample_id' => $sample->id,
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return redirect()->route('report', ['id' => $sample->sample_code])
            ->with('success', "Fertilizer recommendation recalculated for {$sample->sample_code}.");
    }

    /**
     * Recalculate N-P-K-free ML + Open-Meteo Climate crop recommendation for an owned sample.
     */
    public function refreshCropRecommendation(
        Request $request,
        string $id,
        CropRecommendationService $cropRecommendationService,
        FertilizerRecommendationService $fertilizerService
    ): RedirectResponse {
        $user = $request->user();

        $validated = $request->validate([
            'location' => ['nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $sample = $this->findOwnedSampleOrFail($user->id, $id, [
            'latestReading.latestFertilizerRecommendation',
            'latestAssessment.cropEvaluations.crop',
        ]);

        $reading = $sample->latestReading;
        if (
            !$reading
            || ($reading->ph === null && $reading->moisture === null && $reading->temperature === null && $reading->ec === null)
        ) {
            return redirect()->route('report', ['id' => $sample->sample_code])
                ->withErrors(['crop_telemetry' => 'At least one soil sensor measurement (pH, moisture, temperature, or EC) is required to recalculate a crop ML recommendation.']);
        }

        $sampleUpdates = [];
        foreach (['latitude', 'longitude'] as $field) {
            if (array_key_exists($field, $validated) && $validated[$field] !== null) {
                $sampleUpdates[$field] = $validated[$field];
            }
        }
        if (array_key_exists('location', $validated) && $validated['location'] !== null && trim((string) $validated['location']) !== '') {
            $sampleUpdates['location'] = trim((string) $validated['location']);
        }
        if ($sampleUpdates !== []) {
            $sample->update($sampleUpdates);
        }

        try {
            $cropRecommendationService->recommend($sample, $reading, $sample->latestAssessment);
        } catch (\InvalidArgumentException|\DomainException $e) {
            return redirect()->route('report', ['id' => $sample->sample_code])
                ->withErrors(['crop_telemetry' => $e->getMessage()]);
        } catch (\Throwable $e) {
            Log::warning('Crop ML recommendation refresh failed.', [
                'sample_id' => $sample->id,
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()->route('report', ['id' => $sample->sample_code])
                ->withErrors(['crop_telemetry' => 'Unable to recalculate crop ML recommendation right now. Please try again.']);
        }

        $existingFertilizer = $reading->latestFertilizerRecommendation;
        if ($existingFertilizer !== null) {
            try {
                $fertilizerService->recommend(
                    $sample,
                    $reading,
                    $sample->latestAssessment,
                    $existingFertilizer->crop
                );
            } catch (\Throwable $e) {
                Log::warning('Cross-sync fertilizer refresh failed after crop location update.', [
                    'sample_id' => $sample->id,
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return redirect()->route('report', ['id' => $sample->sample_code])
            ->with('success', "ML crop & climate recommendation recalculated for {$sample->sample_code}.");
    }

    /**
     * Crop Recommendations catalog scoped to the authenticated user's latest sample.
     */
    public function crops(Request $request): View
    {
        $user = $request->user();
        $request->attributes->set('soilsense.current_user', $user);

        $latestSample = SoilSample::with([
            'latestReading.latestCropRecommendation',
            'latestReading.latestFertilizerRecommendation',
            'latestAssessment.cropEvaluations',
        ])
            ->where('user_id', $user->id)
            ->latest('collected_at')
            ->first();

        $latestReading = $latestSample?->latestReading;
        $latestAssessment = $latestSample?->latestAssessment;
        $latestCropRecommendation = $latestReading?->latestCropRecommendation;
        $latestRainAdvisory = $latestReading?->latestFertilizerRecommendation?->rain_advisory;
        $query = CropProfile::with('requirements');

        if ($request->filled('category') && $request->category !== 'All') {
            $query->where('category', $request->category);
        }

        if ($request->filled('search')) {
            $escapedSearch = self::escapeLike((string) $request->search);
            $query->where(function ($q) use ($escapedSearch) {
                $q->where('name', 'like', "%{$escapedSearch}%")
                    ->orWhere('scientific_name', 'like', "%{$escapedSearch}%");
            });
        }

        $mlScoreByCrop = [];
        if ($latestCropRecommendation && is_array($latestCropRecommendation->top_predictions)) {
            foreach ($latestCropRecommendation->top_predictions as $pred) {
                $candidateName = $pred['catalog_crop_name'] ?? ($pred['display_name'] ?? ($pred['crop'] ?? null));
                if (!$candidateName) {
                    continue;
                }
                $key = strtolower(trim((string) $candidateName));
                $mlScoreByCrop[$key] = [
                    'probability' => round(((float) ($pred['probability'] ?? 0)) * 100, 1),
                    'guardrail_status' => $pred['guardrail_status'] ?? 'caution',
                ];
            }
        }

        $seaFocusCrops = [
            'Rice', 'Coconut', 'Banana', 'Mango', 'Papaya', 'Pineapple', 'Mungbean',
            'Cassava', 'Sweet Potato', 'Taro', 'Peanut', 'Soybean', 'Water Spinach',
            'Coffee', 'Cacao', 'Sugarcane', 'Ginger', 'Onion', 'Garlic', 'Moringa',
            'Guava', 'Jackfruit', 'Calamansi', 'Watermelon', 'Pechay', 'String Beans', 'Okra',
            'Eggplant', 'Bitter Gourd',
        ];

        $crops = $query->get()->map(function ($crop) use ($latestAssessment, $latestReading, $mlScoreByCrop, $seaFocusCrops) {
            $req = $crop->requirements;
            $eval = $latestAssessment?->cropEvaluations->firstWhere('crop_profile_id', $crop->id);
            $mlMatch = $mlScoreByCrop[strtolower($crop->name)] ?? null;
            $baseScore = (float) ($eval?->match_score ?? 0);
            $mlBoost = $mlMatch ? ($mlMatch['probability'] * 0.25) : 0.0;

            return [
                'name' => $crop->name,
                'scientific' => $crop->scientific_name,
                'category' => $crop->category,
                'range' => $req ? "pH {$req->min_ph}–{$req->max_ph}" : 'Pending',
                'min_ph' => $req?->min_ph,
                'max_ph' => $req?->max_ph,
                'measured_ph' => $latestReading?->ph,
                'min_temp' => $req?->min_temperature,
                'max_temp' => $req?->max_temperature,
                'min_moisture' => $req?->min_moisture,
                'max_moisture' => $req?->max_moisture,
                'max_ec' => $req?->max_ec,
                'status' => $eval?->suitability_tier ?? CropSuitabilityService::TIER_INSUFFICIENT_DATA,
                'tone' => $eval?->tone ?? CropSuitabilityService::TONE_GRAY,
                'support' => $eval?->supporting_factors ?? 'Awaiting active soil sample evaluation',
                'limit' => $eval?->limiting_factors ?? 'Record at least 2 valid sensor measurements to score crop suitability',
                'image' => $crop->image_url,
                'score' => $eval?->match_score,
                'is_ml_match' => $mlMatch !== null,
                'ml_probability' => $mlMatch['probability'] ?? 0,
                'ml_guardrail' => $mlMatch['guardrail_status'] ?? null,
                'combined_score' => round($baseScore + $mlBoost, 1),
                'is_sea_focus' => in_array($crop->name, $seaFocusCrops, true),
            ];
        })->sort(function ($a, $b) {
            $rankA = self::TIER_PRIORITY[$a['status']] ?? 99;
            $rankB = self::TIER_PRIORITY[$b['status']] ?? 99;
            if ($rankA !== $rankB) {
                return $rankA <=> $rankB;
            }

            $scoreCmp = ($b['score'] ?? -1) <=> ($a['score'] ?? -1);
            if ($scoreCmp !== 0) {
                return $scoreCmp;
            }

            return strcmp($a['name'], $b['name']);
        })->values()->toArray();

        $usableParams = (int) ($latestAssessment?->usable_parameters_count ?? 0);
        $totalParams = (int) ($latestAssessment?->total_parameters_count ?? 4);
        $categories = CropProfile::distinct()->orderBy('category')->pluck('category')->filter()->values()->all();
        $bestSuitableCount = collect($crops)->whereIn('status', [
            CropSuitabilityService::TIER_STRONG_MATCH,
            CropSuitabilityService::TIER_POTENTIAL_MATCH,
        ])->count();

        return view('crops', [
            'title' => 'Crop Recommendations',
            'crops' => $crops,
            'categories' => $categories,
            'bestSuitableCount' => $bestSuitableCount,
            'latestSample' => $latestSample,
            'latestCropRecommendation' => $latestCropRecommendation,
            'latestRainAdvisory' => $latestRainAdvisory,
            'usableParams' => $usableParams,
            'incompleteParams' => max(0, $totalParams - $usableParams),
        ]);
    }

    /**
     * Individual Crop Profile Details scoped to the authenticated user's latest sample.
     */
    public function cropDetail(Request $request, string $name = 'tomato'): View
    {
        $user = $request->user();
        $request->attributes->set('soilsense.current_user', $user);

        $cleanName = trim(str_replace('-', ' ', $name));
        $slug = strtolower(trim($name));
        $crop = CropProfile::where(function ($q) use ($name, $cleanName, $slug) {
            $q->where('name', $name)
                ->orWhere('name', $cleanName)
                ->orWhere('name', ucwords(strtolower($cleanName)))
                ->orWhere('name', ucfirst(strtolower($name)))
                ->orWhereRaw("LOWER(REPLACE(name, ' ', '-')) = ?", [$slug]);
            if (is_numeric($name)) {
                $q->orWhere('id', (int) $name);
            }
        })
            ->with('requirements')
            ->firstOrFail();

        $latestSample = SoilSample::with(['latestReading', 'latestAssessment.cropEvaluations'])
            ->where('user_id', $user->id)
            ->latest('collected_at')
            ->first();
        $reading = $latestSample?->latestReading;
        $eval = $latestSample?->latestAssessment?->cropEvaluations->firstWhere('crop_profile_id', $crop->id);

        $cropData = [
            'name' => $crop->name,
            'scientific' => $crop->scientific_name,
            'range' => $crop->requirements ? "pH {$crop->requirements->min_ph}–{$crop->requirements->max_ph}" : 'Pending',
            'status' => $eval?->suitability_tier ?? CropSuitabilityService::TIER_INSUFFICIENT_DATA,
            'tone' => $eval?->tone ?? CropSuitabilityService::TONE_GRAY,
            'support' => $eval?->supporting_factors ?? 'Awaiting active soil sample evaluation',
            'limit' => $eval?->limiting_factors ?? 'Record at least 2 valid sensor measurements to evaluate this crop',
            'image' => $crop->image_url,
            'description' => $crop->description,
            'requirements' => $crop->requirements,
            'reading' => $reading,
            'score' => $eval?->match_score,
            'confidence' => $eval?->confidence_label ?? 'Insufficient Evidence (0/4 factors)',
            'missing_measurements' => $eval?->missing_measurements ?? [],
            'next_steps' => !empty($eval?->recommended_follow_up_tests) ? implode(' ', $eval->recommended_follow_up_tests) : null,
            'eval' => $eval,
        ];

        return view('crop-detail', [
            'title' => 'Crop Details',
            'crop' => $cropData,
        ]);
    }

    /**
     * Soil Assessment Report page scoped strictly to the authenticated user.
     */
    public function report(Request $request, ?string $id = null, ?SoilAssessmentService $assessmentService = null): View|RedirectResponse
    {
        $user = $request->user();
        $request->attributes->set('soilsense.current_user', $user);
        $assessmentService ??= app(SoilAssessmentService::class);

        $relations = [
            'latestReading.latestFertilizerRecommendation',
            'latestReading.latestCropRecommendation',
            'latestAssessment.cropEvaluations.crop.requirements',
            'device',
        ];

        if ($id !== null && $id !== '') {
            $sample = $this->findOwnedSampleOrFail($user->id, $id, $relations);
        } else {
            $sample = SoilSample::with($relations)
                ->where('user_id', $user->id)
                ->latest('collected_at')
                ->first();

            if (!$sample) {
                return redirect()->route('analysis')
                    ->with('status', 'Record a soil sample first to generate an assessment report.');
            }
        }

        $reading = $sample->latestReading;
        $assessment = $sample->latestAssessment;
        $fertilizerRecommendation = $reading?->latestFertilizerRecommendation;
        $cropRecommendation = $reading?->latestCropRecommendation;

        $hasUsableTelemetry = $reading && (
            $reading->ph !== null
            || $reading->moisture !== null
            || $reading->temperature !== null
            || $reading->ec !== null
        );

        if ($hasUsableTelemetry && (!$fertilizerRecommendation || !$cropRecommendation)) {
            $lockKey = "report:enrich:reading:{$reading->id}";
            try {
                Cache::lock($lockKey, 15)->block(5, function () use (
                    $sample,
                    $reading,
                    $assessment,
                    $user,
                    &$fertilizerRecommendation,
                    &$cropRecommendation
                ): void {
                    $reading->refresh();
                    $fertilizerRecommendation = $reading->latestFertilizerRecommendation()->first();
                    $cropRecommendation = $reading->latestCropRecommendation()->first();

                    $needFert = !$fertilizerRecommendation;
                    $needCrop = !$cropRecommendation;

                    if ($needFert || $needCrop) {
                        $enrichment = self::enrichSampleWithRecommendations(
                            $sample,
                            $reading,
                            $assessment,
                            app(FertilizerRecommendationService::class),
                            app(CropRecommendationService::class),
                            runFertilizer: $needFert,
                            runCrop: $needCrop
                        );

                        if ($needFert) {
                            $fertilizerRecommendation = $enrichment['fertilizer'];
                            if ($fertilizerRecommendation) {
                                $reading->setRelation('latestFertilizerRecommendation', $fertilizerRecommendation);
                            }
                        }

                        if ($needCrop) {
                            $cropRecommendation = $enrichment['crop'];
                            if ($cropRecommendation) {
                                $reading->setRelation('latestCropRecommendation', $cropRecommendation);
                            }
                        }
                    }
                });
            } catch (\Throwable $e) {
                Log::warning('Failed to acquire report enrichment lock.', [
                    'sample_id' => $sample->id,
                    'reading_id' => $reading->id,
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $measurements = self::formatWebMeasurements($reading, $assessmentService, relativeTime: false);

        $crops = [];
        if ($assessment && $assessment->cropEvaluations->isNotEmpty()) {
            $sortedEvals = self::sortEvaluations($assessment->cropEvaluations);
            foreach ($sortedEvals as $eval) {
                $crop = $eval->crop;
                if (!$crop) {
                    continue;
                }
                $req = $crop->requirements;
                $crops[] = [
                    'name' => $crop->name,
                    'scientific' => $crop->scientific_name,
                    'range' => $req ? "pH {$req->min_ph}–{$req->max_ph}" : 'Pending',
                    'status' => $eval->suitability_tier,
                    'tone' => $eval->tone,
                    'support' => $eval->supporting_factors,
                    'limit' => $eval->limiting_factors,
                    'image' => $crop->image_url,
                ];
            }
        }

        $allCrops = CropProfile::with('requirements')->orderBy('name')->get();
        $cropOptions = $allCrops->pluck('name')->all();

        $cropImages = [];
        foreach ($allCrops as $cropItem) {
            $cropImages[strtolower($cropItem->name)] = $cropItem->image_url;
        }
        foreach (config('crop_ml.guardrails', []) as $mlKey => $rule) {
            $alias = strtolower((string) ($rule['catalog_alias'] ?? $mlKey));
            if (isset($cropImages[$alias])) {
                $cropImages[strtolower((string) $mlKey)] = $cropImages[$alias];
            }
        }

        $postFertilizerSimulation = null;
        try {
            $postFertilizerSimulation = app(PostFertilizerCropSimulator::class)->simulate(
                $sample,
                $reading,
                $fertilizerRecommendation,
                $cropRecommendation,
                $allCrops,
                $assessment?->cropEvaluations,
                allowLiveMlCall: false
            );
        } catch (\Throwable $e) {
            Log::warning('Post-fertilizer simulation failed on report view.', [
                'sample_id' => $sample->id,
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
            $postFertilizerSimulation = null;
        }

        return view('report', [
            'title' => 'Assessment Report',
            'sampleId' => $sample->sample_code,
            'sample' => $sample,
            'reading' => $reading,
            'assessment' => $assessment,
            'fertilizerRecommendation' => $fertilizerRecommendation,
            'cropRecommendation' => $cropRecommendation,
            'lowConfidenceThreshold' => (float) config('fertilizer.ml_service.low_confidence_threshold', 0.55),
            'cropOptions' => $cropOptions,
            'cropImages' => $cropImages,
            'postFertilizerSimulation' => $postFertilizerSimulation,
            'crops' => $crops,
            'measurements' => $measurements,
        ]);
    }

    /**
     * Filterable and Paginable Sample History scoped to the authenticated user.
     */
    public function history(Request $request, SoilAssessmentService $assessmentService): View
    {
        $user = $request->user();
        $request->attributes->set('soilsense.current_user', $user);

        $filterQuery = SoilSample::query()->where('user_id', $user->id);

        if ($request->filled('search')) {
            $escaped = self::escapeLike((string) $request->search);
            $filterQuery->where(function ($q) use ($escaped) {
                $q->where('sample_code', 'like', "%{$escaped}%")
                    ->orWhere('name', 'like', "%{$escaped}%")
                    ->orWhere('location', 'like', "%{$escaped}%");
            });
        }

        if ($request->filled('status') && $request->status !== 'All') {
            $filterQuery->where('assessment_status', strtolower((string) $request->status));
        }

        if ($request->filled('date')) {
            try {
                $day = Carbon::parse((string) $request->date);
                $filterQuery->whereBetween('collected_at', [
                    $day->copy()->startOfDay(),
                    $day->copy()->endOfDay(),
                ]);
            } catch (\Throwable $e) {
                // Ignore invalid date filter string cleanly
            }
        }

        // Cap trend series to the latest 60 matching samples in chronological order
        $trendSamples = (clone $filterQuery)
            ->with('latestReading')
            ->orderBy('collected_at', 'desc')
            ->take(60)
            ->get(['id', 'sample_code', 'collected_at'])
            ->reverse()
            ->values();

        $trendLabels = [];
        $trendPh = [];
        $trendEc = [];
        $trendMoisture = [];
        $trendTemperature = [];
        $hasSensorData = false;

        foreach ($trendSamples as $trendSample) {
            $r = $trendSample->latestReading;
            $audit = $assessmentService->auditReading($r);
            $ph = $r && $r->ph !== null && $audit['is_ph_valid'] ? round((float) $r->ph, 2) : null;
            $ec = $r && $r->ec !== null && $audit['is_ec_valid'] ? round((float) $r->ec, 2) : null;
            $moisture = $r && $r->moisture !== null && $audit['is_moisture_calibrated']
                ? round((float) $r->moisture, 1)
                : null;
            $temperature = $r && $r->temperature !== null && $audit['is_temp_valid']
                ? round((float) $r->temperature, 1)
                : null;

            if ($ph !== null || $ec !== null || $moisture !== null || $temperature !== null) {
                $hasSensorData = true;
                $trendLabels[] = $trendSample->sample_code . ' (' . $trendSample->collected_at->format('M d') . ')';
                $trendPh[] = $ph;
                $trendEc[] = $ec;
                $trendMoisture[] = $moisture;
                $trendTemperature[] = $temperature;
            }
        }

        $sensorTrend = [
            'labels' => $trendLabels,
            'ph' => $trendPh,
            'ec' => $trendEc,
            'moisture' => $trendMoisture,
            'temperature' => $trendTemperature,
            'has_data' => $hasSensorData,
        ];

        $paginated = $filterQuery
            ->with([
                'latestReading.latestFertilizerRecommendation',
                'device',
                'latestAssessment.cropEvaluations' => fn ($q) => $q
                    ->select(['id', 'soil_assessment_id', 'crop_profile_id', 'suitability_tier', 'match_score'])
                    ->whereIn('suitability_tier', [
                        CropSuitabilityService::TIER_STRONG_MATCH,
                        CropSuitabilityService::TIER_POTENTIAL_MATCH,
                    ])
                    ->with('crop:id,name'),
            ])
            ->latest('collected_at')
            ->paginate(10)
            ->withQueryString();

        $samples = $paginated->map(function ($s) use ($assessmentService) {
            $r = $s->latestReading;
            $assessment = $s->latestAssessment;
            $fert = $r?->latestFertilizerRecommendation;

            $validCount = $assessment !== null
                ? (int) $assessment->usable_parameters_count
                : (int) ($assessmentService->auditReading($r)['usable_count'] ?? 0);

            $topCrops = 'Pending evaluation';
            if ($assessment && $assessment->cropEvaluations->isNotEmpty()) {
                $matched = self::sortEvaluations($assessment->cropEvaluations)
                    ->whereIn('suitability_tier', [
                        CropSuitabilityService::TIER_STRONG_MATCH,
                        CropSuitabilityService::TIER_POTENTIAL_MATCH,
                    ])
                    ->take(3)
                    ->map(fn ($e) => $e->crop?->name)
                    ->filter()
                    ->implode(', ');
                $topCrops = $matched ?: 'Limited compatibility';
            }

            return [
                'id' => $s->sample_code,
                'name' => $s->name,
                'date' => $s->collected_at->format('M d, g:i A'),
                'location' => $s->location ?? 'Unspecified',
                'ph' => $r && $r->ph !== null ? number_format($r->ph, 1) : '—',
                'moisture' => $r && $r->moisture !== null ? "{$r->moisture} {$r->moisture_unit}" : '—',
                'temperature' => $r && $r->temperature !== null ? "{$r->temperature}°C" : '—',
                'ec' => $r && $r->ec !== null ? "{$r->ec} {$r->ec_unit}" : 'Pending',
                'fertilizer' => $fert?->predicted_fertilizer,
                'assessment' => ucfirst($s->assessment_status),
                'device' => $s->device?->name ?? 'Unassigned',
                'valid_count' => "{$validCount} of 4",
                'crops' => $topCrops,
            ];
        })->toArray();

        return view('history', [
            'title' => 'Sample History',
            'samples' => $samples,
            'paginator' => $paginated,
            'sensorTrend' => $sensorTrend,
        ]);
    }

    /**
     * Reports and Exports view scoped to the authenticated user.
     */
    public function reports(Request $request): View
    {
        $user = $request->user();
        $request->attributes->set('soilsense.current_user', $user);

        $days = (int) $request->input('days', 0);
        $query = SoilSample::where('user_id', $user->id)
            ->latest('collected_at');

        if ($days > 0) {
            $query->where('collected_at', '>=', Carbon::now()->subDays($days));
        }

        $samples = $query->take(20)->get();

        return view('reports', [
            'title' => 'Reports',
            'samples' => $samples,
            'selectedDays' => $days,
        ]);
    }

    /**
     * Device Monitoring view scoped to the authenticated user's IoT devices.
     */
    public function device(Request $request): View
    {
        $user = $request->user();
        $request->attributes->set('soilsense.current_user', $user);

        $device = IotDevice::where('user_id', $user->id)->where('device_uid', 'ESP32-01')->first()
            ?? IotDevice::where('user_id', $user->id)->latest('last_seen_at')->first();
        $request->attributes->set('soilsense.sidebar_device', $device);

        $recentReadings = SensorReading::with('soilSample')
            ->where(function ($q) use ($user) {
                $q->whereHas('soilSample', fn ($sq) => $sq->where('user_id', $user->id))
                    ->orWhereHas('device', fn ($dq) => $dq->where('user_id', $user->id));
            })
            ->latest('recorded_at')
            ->take(5)
            ->get();

        return view('device', [
            'title' => 'Device Monitoring',
            'device' => $device,
            'recentReadings' => $recentReadings,
        ]);
    }

    /**
     * Server-side authenticated device telemetry simulator proxy (replaces hardcoded JS Bearer token).
     */
    public function simulateDevice(
        Request $request,
        SoilAssessmentService $assessmentService,
        FertilizerRecommendationService $fertilizerService,
        CropRecommendationService $cropRecommendationService
    ): JsonResponse {
        $user = $request->user();

        $validated = $request->validate([
            'sample_id' => ['required', 'string', 'max:50'],
            'device_uid' => ['nullable', 'string', 'max:50'],
            'device_id' => ['nullable', 'string', 'max:50'],
            'ph' => ['nullable', 'numeric', 'between:0.0,14.0'],
            'moisture' => ['nullable', 'numeric', 'between:0.0,100.0'],
            'moisture_percent' => ['nullable', 'numeric', 'between:0.0,100.0'],
            'temperature_c' => ['nullable', 'numeric', 'between:-10.0,60.0'],
            'temperature' => ['nullable', 'numeric', 'between:-10.0,60.0'],
            'ec' => ['nullable', 'numeric', 'between:0.0,30.0'],
            'ec_ms_cm' => ['nullable', 'numeric', 'between:0.0,30.0'],
        ]);

        $requestedUid = $validated['device_uid'] ?? $validated['device_id'] ?? null;
        $deviceQuery = IotDevice::where('user_id', $user->id);

        $device = $requestedUid
            ? (clone $deviceQuery)->where('device_uid', $requestedUid)->first()
            : ((clone $deviceQuery)->where('is_demo', true)->first() ?? (clone $deviceQuery)->latest('last_seen_at')->first());

        if (!$device) {
            return response()->json([
                'success' => false,
                'error' => 'No registered IoT device was found for your account.',
                'code' => 'DEVICE_NOT_FOUND',
            ], Response::HTTP_NOT_FOUND);
        }

        if (!(app()->environment(['local', 'testing']) || $device->is_demo)) {
            return response()->json([
                'success' => false,
                'error' => 'The web telemetry simulator is restricted to demo devices or local/testing environments.',
                'code' => 'SIMULATOR_FORBIDDEN',
            ], Response::HTTP_FORBIDDEN);
        }

        $sample = SoilSample::where('user_id', $user->id)
            ->where('sample_code', $validated['sample_id'])
            ->first();

        if (!$sample) {
            return response()->json([
                'success' => false,
                'error' => "Unknown soil sample: Sample '{$validated['sample_id']}' was not found for your account.",
                'code' => 'SAMPLE_NOT_FOUND',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($sample->device_id !== null && (int) $sample->device_id !== (int) $device->id) {
            return response()->json([
                'success' => false,
                'error' => "Sample '{$sample->sample_code}' is assigned to a different IoT device.",
                'code' => 'DEVICE_SAMPLE_FORBIDDEN',
            ], Response::HTTP_FORBIDDEN);
        }

        $ph = $validated['ph'] ?? null;
        $moisture = $validated['moisture'] ?? $validated['moisture_percent'] ?? null;
        $temperature = $validated['temperature_c'] ?? $validated['temperature'] ?? null;
        $ec = $validated['ec'] ?? $validated['ec_ms_cm'] ?? null;

        if ($ph === null && $moisture === null && $temperature === null && $ec === null) {
            return response()->json([
                'success' => false,
                'error' => 'At least one simulated sensor measurement is required.',
                'code' => 'TELEMETRY_REQUIRED',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $hasMoisture = $moisture !== null;
        $moistureUnit = $hasMoisture ? '% VWC' : 'raw index';
        $calibrationMetadata = [
            'moisture_calibrated' => $hasMoisture,
            'moisture_unit' => $moistureUnit,
            'ec_unit' => 'mS/cm',
            'simulated' => true,
        ];

        $persisted = DB::transaction(function () use (
            $sample,
            $device,
            $ph,
            $moisture,
            $temperature,
            $ec,
            $moistureUnit,
            $calibrationMetadata,
            $assessmentService
        ): array {
            $device->update([
                'last_seen_at' => Carbon::now(),
                'status' => 'online',
            ]);

            $reading = SensorReading::create([
                'soil_sample_id' => $sample->id,
                'device_id' => $device->id,
                'ph' => $ph,
                'moisture' => $moisture,
                'moisture_unit' => $moistureUnit,
                'temperature' => $temperature,
                'ec' => $ec,
                'ec_unit' => 'mS/cm',
                'is_valid' => true,
                'validity_notes' => 'Ingested via authenticated web device simulator',
                'calibration_metadata' => $calibrationMetadata,
                'recorded_at' => Carbon::now(),
                'data_source' => $device->is_demo ? 'demo' : 'live',
            ]);

            $audit = $assessmentService->auditReading($reading);
            $assessmentTriggered = false;
            $assessment = null;

            if ($audit['usable_count'] >= 2) {
                $assessment = $assessmentService->evaluateSample($sample, $reading);
                $assessmentTriggered = true;
            }

            return [
                'reading' => $reading,
                'audit' => $audit,
                'assessment_triggered' => $assessmentTriggered,
                'assessment' => $assessment,
            ];
        });

        /** @var SensorReading $reading */
        $reading = $persisted['reading'];
        $audit = $persisted['audit'];
        $assessmentTriggered = $persisted['assessment_triggered'];
        $assessment = $persisted['assessment'];

        $fertilizerRecommendation = null;
        $cropRecommendation = null;
        if ($assessmentTriggered) {
            $enrichment = self::enrichSampleWithRecommendations(
                $sample,
                $reading,
                $assessment,
                $fertilizerService,
                $cropRecommendationService,
                runFertilizer: true,
                runCrop: true
            );
            $fertilizerRecommendation = $enrichment['fertilizer'];
            $cropRecommendation = $enrichment['crop'];
        }

        return response()->json([
            'success' => true,
            'message' => 'Simulated sensor reading ingested and registered successfully.',
            'data' => [
                'reading_id' => $reading->id,
                'sample_id' => $sample->sample_code,
                'device_id' => $device->device_uid,
                'device_status' => $device->status,
                'recorded_at' => $reading->recorded_at->toIso8601String(),
                'measurements' => [
                    'ph' => [
                        'value' => $reading->ph,
                        'unit' => null,
                        'valid' => $audit['is_ph_valid'],
                    ],
                    'moisture' => [
                        'value' => $reading->moisture,
                        'unit' => $reading->moisture_unit,
                        'calibrated' => $audit['is_moisture_calibrated'],
                    ],
                    'temperature' => [
                        'value' => $reading->temperature,
                        'unit' => '°C',
                        'valid' => $audit['is_temp_valid'],
                    ],
                    'ec' => [
                        'value' => $reading->ec,
                        'unit' => $reading->ec_unit,
                        'valid' => $audit['is_ec_valid'],
                    ],
                ],
                'data_quality' => [
                    'usable_parameters_count' => $audit['usable_count'],
                    'total_parameters' => $audit['total_count'],
                    'missing_parameters' => $audit['missing_parameters'],
                    'quality_notes' => $audit['quality_notes'],
                ],
                'assessment' => [
                    'triggered' => $assessmentTriggered,
                    'status' => $assessment?->status ?? 'pending_sufficient_telemetry',
                    'summary' => $assessment?->summary,
                ],
                'fertilizer_recommendation' => $fertilizerRecommendation
                    ? (new FertilizerRecommendationResource($fertilizerRecommendation))->resolve($request)
                    : null,
                'crop_ml_recommendation' => $cropRecommendation
                    ? (new CropRecommendationResource($cropRecommendation))->resolve($request)
                    : null,
            ],
        ], Response::HTTP_CREATED);
    }

    /**
     * Lookup an owned SoilSample by sample_code or numeric ID, aborting 404 if missing or unowned.
     *
     * @param list<string> $relations
     */
    protected function findOwnedSampleOrFail(int $userId, string $id, array $relations = []): SoilSample
    {
        return SoilSample::with($relations)
            ->where('user_id', $userId)
            ->where(function ($q) use ($id) {
                $q->where('sample_code', $id);
                if (is_numeric($id)) {
                    $q->orWhere('id', (int) $id);
                }
            })
            ->firstOrFail();
    }

    /**
     * Generate a collision-free sample_code derived atomically after insert.
     */
    public static function generateUniqueSampleCode(SoilSample $sample): string
    {
        $prefix = 'SS-' . date('Y') . '-';
        $candidate = $prefix . str_pad((string) $sample->id, 3, '0', STR_PAD_LEFT);

        if (!SoilSample::where('sample_code', $candidate)->where('id', '!=', $sample->id)->exists()) {
            return $candidate;
        }

        return $prefix . str_pad((string) $sample->id, 3, '0', STR_PAD_LEFT) . '-' . strtoupper(Str::random(4));
    }

    /**
     * Sort crop evaluations deterministically by suitability tier precedence then match score descending.
     */
    public static function sortEvaluations(Collection $evaluations): Collection
    {
        return $evaluations->sort(function ($a, $b) {
            $rankA = self::TIER_PRIORITY[$a->suitability_tier] ?? 99;
            $rankB = self::TIER_PRIORITY[$b->suitability_tier] ?? 99;
            if ($rankA !== $rankB) {
                return $rankA <=> $rankB;
            }

            $scoreCmp = ($b->match_score ?? -1.0) <=> ($a->match_score ?? -1.0);
            if ($scoreCmp !== 0) {
                return $scoreCmp;
            }

            return ($a->crop_profile_id ?? 0) <=> ($b->crop_profile_id ?? 0);
        })->values();
    }

    public static function escapeLike(string $value): string
    {
        return addcslashes($value, '%_\\');
    }

    /**
     * Evaluate all 4 sensor channels against physical and agronomic bounds using SoilAssessmentService::auditReading().
     *
     * @return array<string, array<string, mixed>>
     */
    public static function buildMeasurementSpecs(
        ?SensorReading $reading,
        SoilAssessmentService $assessmentService,
        bool $mobile = false
    ): array {
        $audit = $assessmentService->auditReading($reading);

        // 1. Soil pH
        $ph = $reading?->ph;
        if ($ph === null) {
            $phBadge = 'Not measured';
            $phTone = 'gray';
            $phMeta = 'No sensor data';
        } elseif (!$audit['is_ph_valid']) {
            $phBadge = 'Out of bounds';
            $phTone = 'red';
            $phMeta = 'Outside physical probe bounds (0–14)';
        } elseif ($ph < 4.5 || $ph > 8.5) {
            $phBadge = 'Extreme pH';
            $phTone = 'red';
            $phMeta = 'Outside typical crop tolerance (4.5–8.5)';
        } elseif ($ph < 5.5 || $ph > 7.5) {
            $phBadge = $ph < 5.5 ? 'Acidic' : 'Alkaline';
            $phTone = 'amber';
            $phMeta = 'Outside typical 5.5–7.5 crop range';
        } else {
            $phBadge = 'In range';
            $phTone = 'green';
            $phMeta = $mobile ? 'Calibrated reading' : 'Within sample crop ranges';
        }

        // 2. Soil Moisture
        $moisture = $reading?->moisture;
        $isUnitCalibrated = $reading !== null && app(CropSuitabilityService::class)->isMoistureCalibrated($reading);
        if ($moisture === null) {
            $moistureBadge = 'Missing';
            $moistureTone = 'gray';
            $moistureMeta = 'No sensor data';
        } elseif ($isUnitCalibrated && ($moisture < 0.0 || $moisture > 100.0)) {
            $moistureBadge = 'Out of bounds';
            $moistureTone = 'red';
            $moistureMeta = 'Outside calibrated 0–100% VWC range';
        } elseif (!$audit['is_moisture_calibrated']) {
            $moistureBadge = 'Uncalibrated';
            $moistureTone = 'amber';
            $moistureMeta = $mobile ? 'Raw analog sensor index' : 'Sensor is not % calibrated';
        } elseif ($moisture < 20.0 || $moisture > 85.0) {
            $moistureBadge = $moisture < 20.0 ? 'Dry' : 'Saturated';
            $moistureTone = 'amber';
            $moistureMeta = 'Outside typical root-zone moisture band';
        } else {
            $moistureBadge = $mobile ? 'Optimal' : 'In range';
            $moistureTone = 'green';
            $moistureMeta = $mobile ? 'Calibrated volumetric moisture' : 'Calibrated reading';
        }

        // 3. Soil Temperature
        $temp = $reading?->temperature;
        if ($temp === null) {
            $tempBadge = 'Missing';
            $tempTone = 'gray';
            $tempMeta = 'No sensor data';
        } elseif (!$audit['is_temp_valid']) {
            $tempBadge = 'Out of bounds';
            $tempTone = 'red';
            $tempMeta = 'Outside physical range (-10°C to 60°C)';
        } elseif ($temp < 10.0 || $temp > 40.0) {
            $tempBadge = 'Thermal stress';
            $tempTone = 'amber';
            $tempMeta = 'Outside typical tropical crop range (10–40°C)';
        } else {
            $tempBadge = 'Available';
            $tempTone = 'green';
            $tempMeta = $mobile ? 'Thermal sensor valid' : 'Valid sensor reading';
        }

        // 4. Electrical Conductivity (EC)
        $ec = $reading?->ec;
        if ($ec === null) {
            $ecBadge = 'Not measured';
            $ecTone = 'gray';
            $ecMeta = $mobile ? 'Awaiting sensor reading' : 'No valid reading received';
        } elseif (!$audit['is_ec_valid']) {
            $ecBadge = 'Out of bounds';
            $ecTone = 'red';
            $ecMeta = 'Outside physical bounds (0–30 mS/cm)';
        } elseif ($ec > 4.0) {
            $ecBadge = 'High Salinity';
            $ecTone = 'red';
            $ecMeta = 'Severe root-zone salinity hazard (> 4.0 mS/cm)';
        } elseif ($ec > 2.0) {
            $ecBadge = 'Elevated Salinity';
            $ecTone = 'amber';
            $ecMeta = 'Moderate salinity risk (> 2.0 mS/cm)';
        } else {
            $ecBadge = $mobile ? 'Normal Salinity' : 'In range';
            $ecTone = 'green';
            $ecMeta = $mobile ? 'EC measurement valid' : 'Valid sensor reading';
        }

        return [
            'ph' => [
                'name' => 'Soil pH',
                'value' => $ph !== null ? round((float) $ph, 2) : null,
                'display_value' => $ph !== null ? number_format((float) $ph, 1) : 'Pending',
                'unit' => $mobile ? 'pH' : null,
                'meta' => $phMeta,
                'icon' => 'flask',
                'badge' => $phBadge,
                'tone' => $phTone,
            ],
            'moisture' => [
                'name' => $mobile ? 'Soil Moisture' : 'Soil moisture',
                'value' => $moisture !== null ? (float) round((float) $moisture) : null,
                'display_value' => $moisture !== null ? (string) round((float) $moisture) : 'Pending',
                'unit' => $reading?->moisture_unit ?? ($mobile ? '%' : 'raw index'),
                'meta' => $moistureMeta,
                'icon' => 'droplet',
                'badge' => $moistureBadge,
                'tone' => $moistureTone,
            ],
            'temperature' => [
                'name' => $mobile ? 'Soil Temperature' : 'Soil temperature',
                'value' => $temp !== null ? round((float) $temp, 1) : null,
                'display_value' => $temp !== null ? (string) round((float) $temp) : 'Pending',
                'unit' => '°C',
                'meta' => $tempMeta,
                'icon' => 'temp',
                'badge' => $tempBadge,
                'tone' => $tempTone,
            ],
            'ec' => [
                'name' => $mobile ? 'Electrical Conductivity' : 'Electrical conductivity',
                'value' => $ec !== null ? round((float) $ec, 2) : null,
                'display_value' => $ec !== null ? number_format((float) $ec, 2) : 'Pending',
                'unit' => $reading?->ec_unit ?? 'mS/cm',
                'meta' => $ecMeta,
                'icon' => 'bolt',
                'badge' => $ecBadge,
                'tone' => $ecTone,
            ],
        ];
    }

    /**
     * Concurrently fetch Open-Meteo Rain Guard and Seasonal Climate contexts via Http::pool()
     * outside any SQLite DB transaction, then generate and persist Fertilizer/Crop recommendations.
     *
     * @return array{
     *     fertilizer: ?\App\Models\FertilizerRecommendation,
     *     crop: ?\App\Models\CropRecommendation,
     *     fertilizer_error: ?\Throwable,
     *     crop_error: ?\Throwable
     * }
     */
    public static function enrichSampleWithRecommendations(
        SoilSample $sample,
        SensorReading $reading,
        ?SoilAssessment $assessment,
        FertilizerRecommendationService $fertilizerService,
        CropRecommendationService $cropRecommendationService,
        bool $runFertilizer = true,
        bool $runCrop = true,
        ?string $cropOverride = null
    ): array {
        $rainGuard = app(RainGuardService::class);
        $seasonalClimate = app(SeasonalClimateService::class);

        $rainSpec = $runFertilizer ? $rainGuard->prepareForecastRequest($sample) : null;
        $climateSpec = $runCrop ? $seasonalClimate->prepareClimateRequest($sample) : null;

        $needRainHttp = $rainSpec !== null && empty($rainSpec['hit']);
        $needClimateHttp = $climateSpec !== null && empty($climateSpec['hit']);

        $poolResponses = [];
        if ($needRainHttp || $needClimateHttp) {
            $poolResponses = Http::pool(function (Pool $pool) use ($needRainHttp, $needClimateHttp, $rainSpec, $climateSpec): array {
                $requests = [];
                if ($needRainHttp) {
                    $timeout = (int) ($rainSpec['timeout_seconds'] ?? 5);
                    $requests[] = $pool->as('rain')
                        ->acceptJson()
                        ->connectTimeout(min(2, $timeout))
                        ->timeout($timeout)
                        ->get($rainSpec['url'], $rainSpec['query']);
                }
                if ($needClimateHttp) {
                    $timeout = (int) ($climateSpec['timeout_seconds'] ?? 4);
                    $requests[] = $pool->as('climate')
                        ->acceptJson()
                        ->connectTimeout(min(2, $timeout))
                        ->timeout($timeout)
                        ->get($climateSpec['url'], $climateSpec['query']);
                }

                return $requests;
            });
        }

        $rainAdvisory = null;
        if ($rainSpec !== null) {
            if (!empty($rainSpec['hit'])) {
                $rainAdvisory = $rainSpec['advisory'];
            } else {
                $rainResp = $poolResponses['rain'] ?? null;
                $rainAdvisory = $rainGuard->finalizeForecastResponse(
                    $rainResp instanceof HttpClientResponse ? $rainResp : null,
                    $rainSpec,
                    $sample,
                    $rainResp instanceof \Throwable ? $rainResp : null
                );
            }
        }

        $climateContext = null;
        if ($climateSpec !== null) {
            if (!empty($climateSpec['hit'])) {
                $climateContext = $climateSpec['context'];
            } else {
                $climateResp = $poolResponses['climate'] ?? null;
                $climateContext = $seasonalClimate->finalizeClimateResponse(
                    $climateResp instanceof HttpClientResponse ? $climateResp : null,
                    $climateSpec,
                    $sample,
                    $climateResp instanceof \Throwable ? $climateResp : null
                );
            }
        }

        $fertRec = null;
        $fertError = null;
        if ($runFertilizer) {
            try {
                $fertRec = $fertilizerService->recommend(
                    $sample,
                    $reading,
                    $assessment,
                    $cropOverride,
                    $rainAdvisory
                );
                $fertRec->setRelation('reading', $reading);
            } catch (\Throwable $e) {
                $fertError = $e;
                Log::warning('Enrichment fertilizer recommendation failed.', [
                    'sample_id' => $sample->id,
                    'reading_id' => $reading->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $cropRec = null;
        $cropError = null;
        if ($runCrop) {
            try {
                $cropRec = $cropRecommendationService->recommend(
                    $sample,
                    $reading,
                    $assessment,
                    $climateContext
                );
            } catch (\Throwable $e) {
                $cropError = $e;
                Log::warning('Enrichment crop ML recommendation failed.', [
                    'sample_id' => $sample->id,
                    'reading_id' => $reading->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [
            'fertilizer' => $fertRec,
            'crop' => $cropRec,
            'fertilizer_error' => $fertError,
            'crop_error' => $cropError,
        ];
    }

    /**
     * Format measurements for Blade dashboard & report cards.
     *
     * @return list<array<string, mixed>>
     */
    public static function formatWebMeasurements(
        ?SensorReading $reading,
        SoilAssessmentService $assessmentService,
        bool $relativeTime = true
    ): array {
        $specs = self::buildMeasurementSpecs($reading, $assessmentService, mobile: false);

        $defaultNote = $relativeTime ? 'Awaiting sensor' : 'No timestamp';
        $timestampNote = $reading?->recorded_at
            ? ($relativeTime
                ? 'Updated ' . $reading->recorded_at->diffForHumans()
                : 'Recorded ' . $reading->recorded_at->format('M d, g:i A'))
            : $defaultNote;

        $cards = [];
        foreach (['ph', 'moisture', 'temperature', 'ec'] as $channel) {
            $spec = $specs[$channel];
            $hasValue = $spec['value'] !== null;
            $cards[] = [
                'name' => $spec['name'],
                'value' => $spec['display_value'],
                'unit' => $spec['unit'],
                'meta' => $spec['meta'],
                'icon' => $spec['icon'],
                'badge' => $spec['badge'],
                'tone' => $spec['tone'],
                'note' => $hasValue ? $timestampNote : ($channel === 'ec' ? 'Awaiting sensor' : $defaultNote),
            ];
        }

        return $cards;
    }

    /**
     * Format measurements for Mobile API JSON responses.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function formatMobileMeasurements(
        ?SensorReading $reading,
        SoilAssessmentService $assessmentService
    ): array {
        $specs = self::buildMeasurementSpecs($reading, $assessmentService, mobile: true);
        $lastUpdated = $reading?->recorded_at?->diffForHumans();

        $result = [];
        foreach (['ph', 'moisture', 'temperature', 'ec'] as $channel) {
            $spec = $specs[$channel];
            $result[$channel] = [
                'name' => $spec['name'],
                'value' => $spec['value'],
                'display_value' => $spec['display_value'],
                'unit' => $spec['unit'],
                'badge' => $spec['badge'],
                'tone' => $spec['tone'],
                'meta' => $spec['meta'],
                'last_updated' => $lastUpdated,
            ];
        }

        return $result;
    }
}
