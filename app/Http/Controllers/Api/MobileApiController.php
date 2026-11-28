<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\SoilSenseController;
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
use App\Services\SoilAssessmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class MobileApiController extends Controller
{
    public function __construct(
        protected SoilAssessmentService $soilAssessmentService,
        protected CropSuitabilityService $cropSuitabilityService,
        protected FertilizerRecommendationService $fertilizerRecommendationService,
        protected CropRecommendationService $cropRecommendationService,
        protected PostFertilizerCropSimulator $postFertilizerCropSimulator
    ) {}

    /**
     * Mobile Dashboard Overview scoped to the authenticated user.
     */
    public function dashboard(Request $request): JsonResponse
    {
        $user = $request->user();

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

        $measurements = SoilSenseController::formatMobileMeasurements($reading, $this->soilAssessmentService);

        $crops = [];
        if ($assessment && $assessment->cropEvaluations->isNotEmpty()) {
            $sortedEvals = SoilSenseController::sortEvaluations($assessment->cropEvaluations)->take(6);
            foreach ($sortedEvals as $eval) {
                $crop = $eval->crop;
                if (!$crop) {
                    continue;
                }
                $req = $crop->requirements;
                $crops[] = [
                    'id' => $crop->id,
                    'name' => $crop->name,
                    'scientific_name' => $crop->scientific_name,
                    'ph_range' => $req ? "pH {$req->min_ph}–{$req->max_ph}" : 'Pending',
                    'suitability_tier' => $eval->suitability_tier,
                    'tone' => $eval->tone,
                    'supporting_factors' => $eval->supporting_factors,
                    'limiting_factors' => $eval->limiting_factors,
                    'image_url' => $crop->image_url,
                ];
            }
        } else {
            $crops = CropProfile::with('requirements')->take(6)->get()->map(function ($crop) {
                $req = $crop->requirements;

                return [
                    'id' => $crop->id,
                    'name' => $crop->name,
                    'scientific_name' => $crop->scientific_name,
                    'ph_range' => $req ? "pH {$req->min_ph}–{$req->max_ph}" : 'Pending',
                    'suitability_tier' => CropSuitabilityService::TIER_INSUFFICIENT_DATA,
                    'tone' => CropSuitabilityService::TONE_GRAY,
                    'supporting_factors' => 'Baseline agronomic profile',
                    'limiting_factors' => 'Awaiting active sample evaluation',
                    'image_url' => $crop->image_url,
                ];
            })->toArray();
        }

        $device = IotDevice::where('user_id', $user->id)
            ->whereNotNull('last_seen_at')
            ->latest('last_seen_at')
            ->first()
            ?? IotDevice::where('user_id', $user->id)->latest('id')->first();

        $deviceData = $device ? [
            'id' => $device->id,
            'uid' => $device->device_uid,
            'name' => $device->name,
            'status' => $device->status,
            'location' => $device->location,
            'is_demo' => (bool) $device->is_demo,
            'last_seen' => $device->last_seen_at?->diffForHumans(),
            'last_seen_at' => $device->last_seen_at?->toIso8601String(),
        ] : null;

        $recentSamples = SoilSample::with(['latestReading'])
            ->where('user_id', $user->id)
            ->latest('collected_at')
            ->take(4)
            ->get()
            ->map(function ($s) {
                $r = $s->latestReading;

                return [
                    'id' => $s->id,
                    'sample_code' => $s->sample_code,
                    'name' => $s->name,
                    'location' => $s->location ?? 'Unspecified',
                    'collected_at' => $s->collected_at->format('M d, Y g:i A'),
                    'ph' => $r && $r->ph !== null ? number_format($r->ph, 1) : null,
                    'moisture' => $r && $r->moisture !== null ? (float) $r->moisture : null,
                    'status' => ucfirst($s->assessment_status),
                ];
            });

        return response()->json([
            'success' => true,
            'data' => [
                'latest_sample' => $latestSample ? [
                    'id' => $latestSample->id,
                    'sample_code' => $latestSample->sample_code,
                    'name' => $latestSample->name,
                    'location' => $latestSample->location,
                    'collected_at' => $latestSample->collected_at->toIso8601String(),
                    'assessment_status' => $latestSample->assessment_status,
                ] : null,
                'measurements' => $measurements,
                'device' => $deviceData,
                'crops' => $crops,
                'recent_samples' => $recentSamples,
            ],
        ]);
    }

    /**
     * Return the latest raw sensor reading owned by the authenticated user.
     */
    public function latestTelemetry(Request $request): JsonResponse
    {
        $user = $request->user();

        $reading = SensorReading::with(['device', 'soilSample'])
            ->where(function ($q) use ($user) {
                $q->whereHas('soilSample', fn ($sq) => $sq->where('user_id', $user->id))
                    ->orWhereHas('device', fn ($dq) => $dq->where('user_id', $user->id));
            })
            ->latest('recorded_at')
            ->first();

        if (!$reading) {
            return response()->json([
                'success' => false,
                'message' => 'No sensor readings available yet.',
            ], Response::HTTP_NOT_FOUND);
        }

        $isDemo = in_array(strtolower((string) $reading->data_source), ['demo', 'demonstration', 'simulated'], true);

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $reading->id,
                'sample_code' => $reading->soilSample?->sample_code,
                'device_uid' => $reading->device?->device_uid,
                'ph' => $reading->ph !== null ? (float) $reading->ph : null,
                'moisture' => $reading->moisture !== null ? (float) $reading->moisture : null,
                'moisture_unit' => $reading->moisture_unit,
                'temperature' => $reading->temperature !== null ? (float) $reading->temperature : null,
                'ec' => $reading->ec !== null ? (float) $reading->ec : null,
                'ec_unit' => $reading->ec_unit,
                'is_demo' => $isDemo,
                'data_source' => $reading->data_source,
                'recorded_at' => $reading->recorded_at->toIso8601String(),
                'recorded_ago' => $reading->recorded_at->diffForHumans(),
            ],
        ]);
    }

    /**
     * Return telemetry history for charts (fl_chart in Flutter), scoped to the authenticated user.
     */
    public function telemetryHistory(Request $request): JsonResponse
    {
        $user = $request->user();
        $limit = max(1, min((int) ($request->query('limit', 20)), 100));

        $readings = SensorReading::where(function ($q) use ($user) {
            $q->whereHas('soilSample', fn ($sq) => $sq->where('user_id', $user->id))
                ->orWhereHas('device', fn ($dq) => $dq->where('user_id', $user->id));
        })
            ->latest('recorded_at')
            ->take($limit)
            ->get()
            ->reverse()
            ->values()
            ->map(function ($r) {
                return [
                    'id' => $r->id,
                    'timestamp' => $r->recorded_at->toIso8601String(),
                    'time_label' => $r->recorded_at->format('H:i'),
                    'ph' => $r->ph !== null ? (float) $r->ph : null,
                    'moisture' => $r->moisture !== null ? (float) $r->moisture : null,
                    'temperature' => $r->temperature !== null ? (float) $r->temperature : null,
                    'ec' => $r->ec !== null ? (float) $r->ec : null,
                ];
            });

        return response()->json([
            'success' => true,
            'count' => $readings->count(),
            'data' => $readings,
        ]);
    }

    /**
     * Crop Catalog with Requirements (preserving nullable floats and correct temperature columns).
     */
    public function crops(Request $request): JsonResponse
    {
        $query = CropProfile::with('requirements');

        if ($search = $request->query('search')) {
            $escaped = SoilSenseController::escapeLike((string) $search);
            $query->where(function ($q) use ($escaped) {
                $q->where('name', 'like', "%{$escaped}%")
                    ->orWhere('scientific_name', 'like', "%{$escaped}%");
            });
        }

        $crops = $query->get()->map(function ($crop) {
            $req = $crop->requirements;

            return [
                'id' => $crop->id,
                'name' => $crop->name,
                'scientific_name' => $crop->scientific_name,
                'category' => $crop->category ?? 'Grain',
                'description' => $crop->description,
                'image_url' => $crop->image_url,
                'requirements' => $req ? [
                    'min_ph' => $req->min_ph !== null ? (float) $req->min_ph : null,
                    'max_ph' => $req->max_ph !== null ? (float) $req->max_ph : null,
                    'optimal_ph_min' => $req->optimal_ph_min !== null ? (float) $req->optimal_ph_min : null,
                    'optimal_ph_max' => $req->optimal_ph_max !== null ? (float) $req->optimal_ph_max : null,
                    'min_moisture' => $req->min_moisture !== null ? (float) $req->min_moisture : null,
                    'max_moisture' => $req->max_moisture !== null ? (float) $req->max_moisture : null,
                    'min_temp' => $req->min_temperature !== null ? (float) $req->min_temperature : null,
                    'max_temp' => $req->max_temperature !== null ? (float) $req->max_temperature : null,
                    'max_ec' => $req->max_ec !== null ? (float) $req->max_ec : null,
                ] : null,
            ];
        });

        return response()->json([
            'success' => true,
            'count' => $crops->count(),
            'data' => $crops,
        ]);
    }

    /**
     * Crop Detail supporting hyphenated slugs and exact case-insensitive names without unescaped LIKE wildcards.
     */
    public function cropDetail(string $name): JsonResponse
    {
        $cleanName = trim(str_replace('-', ' ', $name));
        $slug = strtolower(trim($name));

        $crop = CropProfile::with('requirements')
            ->where(function ($q) use ($name, $cleanName, $slug) {
                $q->whereRaw('LOWER(name) = ?', [strtolower(trim($name))])
                    ->orWhereRaw('LOWER(name) = ?', [strtolower($cleanName)])
                    ->orWhereRaw("LOWER(REPLACE(name, ' ', '-')) = ?", [$slug]);
                if (is_numeric($name)) {
                    $q->orWhere('id', (int) $name);
                }
            })
            ->first();

        if (!$crop) {
            return response()->json([
                'success' => false,
                'message' => "Crop '{$name}' not found.",
            ], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $crop->id,
                'name' => $crop->name,
                'scientific_name' => $crop->scientific_name,
                'category' => $crop->category,
                'description' => $crop->description,
                'image_url' => $crop->image_url,
                'requirements' => $crop->requirements,
            ],
        ]);
    }

    /**
     * Historical Soil Samples List scoped to the authenticated user.
     */
    public function samples(Request $request): JsonResponse
    {
        $samples = SoilSample::with(['latestReading', 'latestAssessment', 'device'])
            ->where('user_id', $request->user()->id)
            ->latest('collected_at')
            ->paginate(15);

        return response()->json([
            'success' => true,
            'data' => $samples,
        ]);
    }

    /**
     * Submit a New Soil Sample & Run Assessment from Mobile App without holding DB locks over external HTTP.
     */
    public function storeSample(StoreSoilSampleRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $user = $request->user();

        ['sample' => $sample, 'reading' => $reading, 'assessment' => $assessment] = DB::transaction(function () use ($validated, $user): array {
            $sourceType = ($validated['is_demo'] ?? true) ? 'demo' : 'live';
            $deviceId = $validated['device_id'] ?? IotDevice::where('user_id', $user->id)->first()?->id;

            $sample = SoilSample::create([
                'sample_code' => 'SS-TMP-' . Str::ulid(),
                'name' => $validated['name'],
                'location' => $validated['location'] ?? 'Mobile Field Sample',
                'latitude' => $validated['latitude'] ?? null,
                'longitude' => $validated['longitude'] ?? null,
                'soil_type' => $validated['soil_type'] ?? null,
                'collected_at' => Carbon::parse($validated['collected_at']),
                'testing_method' => $validated['testing_method'],
                'source_type' => $sourceType,
                'assessment_status' => 'preliminary',
                'notes' => $validated['notes'] ?? null,
                'operator_name' => $user->name,
                'user_id' => $user->id,
                'device_id' => $deviceId,
            ]);

            $sample->update([
                'sample_code' => SoilSenseController::generateUniqueSampleCode($sample),
            ]);

            $reading = null;
            if (
                isset($validated['ph'])
                || isset($validated['moisture'])
                || isset($validated['temperature'])
                || isset($validated['ec'])
            ) {
                $moistureUnit = $validated['moisture_unit'] ?? null;
                if ($moistureUnit === null || trim((string) $moistureUnit) === '') {
                    $moistureUnit = (isset($validated['moisture']) && (float) $validated['moisture'] > 100.0)
                        ? 'raw index'
                        : '%';
                }

                $reading = SensorReading::create([
                    'soil_sample_id' => $sample->id,
                    'device_id' => $sample->device_id,
                    'recorded_at' => Carbon::parse($validated['collected_at']),
                    'ph' => $validated['ph'] ?? null,
                    'moisture' => $validated['moisture'] ?? null,
                    'moisture_unit' => $moistureUnit,
                    'temperature' => $validated['temperature'] ?? null,
                    'ec' => $validated['ec'] ?? null,
                    'ec_unit' => $validated['ec_unit'] ?? 'mS/cm',
                    'is_valid' => true,
                    'data_source' => $sourceType,
                ]);
            }

            $assessment = $this->soilAssessmentService->evaluateSample($sample, $reading);

            return [
                'sample' => $sample,
                'reading' => $reading,
                'assessment' => $assessment,
            ];
        });

        if ($reading) {
            SoilSenseController::enrichSampleWithRecommendations(
                $sample,
                $reading,
                $assessment,
                $this->fertilizerRecommendationService,
                $this->cropRecommendationService,
                runFertilizer: true,
                runCrop: true
            );
        }

        $freshSample = $sample->fresh([
            'latestReading.latestFertilizerRecommendation',
            'latestReading.latestCropRecommendation',
            'latestAssessment.cropEvaluations.crop',
        ]);
        $sampleData = $freshSample->toArray();
        $sortedEvaluations = $freshSample->latestAssessment
            ? SoilSenseController::sortEvaluations($freshSample->latestAssessment->cropEvaluations)
            : collect();

        $sampleData['crop_evaluations'] = $sortedEvaluations->map(function ($eval) {
            $evalArr = $eval->toArray();
            $evalArr['crop_name'] = $eval->crop?->name;

            return $evalArr;
        })->values()->all();

        $fertRec = $freshSample->latestReading?->latestFertilizerRecommendation;
        $cropMlRec = $freshSample->latestReading?->latestCropRecommendation;
        $sampleData['fertilizer_recommendation'] = $fertRec
            ? (new FertilizerRecommendationResource($fertRec))->resolve($request)
            : null;
        $sampleData['crop_ml_recommendation'] = $cropMlRec
            ? (new CropRecommendationResource($cropMlRec))->resolve($request)
            : null;

        return response()->json([
            'success' => true,
            'message' => 'Soil sample recorded and assessed successfully.',
            'data' => $sampleData,
        ], Response::HTTP_CREATED);
    }

    /**
     * Get Soil Assessment and Crop Suitability Evaluations scoped to the authenticated user.
     */
    public function showAssessment(Request $request, int|string $id): JsonResponse
    {
        $user = $request->user();

        $assessment = SoilAssessment::with([
            'soilSample.latestReading.latestFertilizerRecommendation',
            'soilSample.latestReading.latestCropRecommendation',
            'cropEvaluations.crop',
        ])
            ->whereHas('soilSample', fn ($q) => $q->where('user_id', $user->id))
            ->find($id);

        if (!$assessment) {
            return response()->json([
                'success' => false,
                'message' => 'Soil assessment not found.',
            ], Response::HTTP_NOT_FOUND);
        }

        $sample = $assessment->soilSample;
        $reading = $sample?->latestReading;
        $fertilizerRecommendation = $reading?->latestFertilizerRecommendation;
        $cropRecommendation = $reading?->latestCropRecommendation;

        $evaluations = SoilSenseController::sortEvaluations($assessment->cropEvaluations)->map(function ($eval) {
            $data = $eval->toArray();
            $data['crop_name'] = $eval->crop?->name;

            return $data;
        })->values();

        $data = $assessment->toArray();
        $data['sample'] = $sample;
        $data['crop_evaluations'] = $evaluations;
        $data['fertilizer_recommendation'] = $fertilizerRecommendation
            ? (new FertilizerRecommendationResource($fertilizerRecommendation))->resolve($request)
            : null;
        $data['crop_ml_recommendation'] = $cropRecommendation
            ? (new CropRecommendationResource($cropRecommendation))->resolve($request)
            : null;

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    /**
     * Historical Assessment Reports List scoped to the authenticated user.
     */
    public function reports(Request $request): JsonResponse
    {
        $reports = SoilSample::with(['latestReading', 'latestAssessment', 'device'])
            ->where('user_id', $request->user()->id)
            ->latest('collected_at')
            ->paginate(15);

        return response()->json([
            'success' => true,
            'data' => $reports,
        ]);
    }

    /**
     * Report Detail for a specific owned sample (read-only on GET; does not auto-generate/persist recommendations).
     */
    public function showReport(Request $request, string $id): JsonResponse
    {
        $user = $request->user();

        $sample = $this->findOwnedSample($user->id, $id, [
            'latestReading.latestFertilizerRecommendation',
            'latestReading.latestCropRecommendation',
            'latestAssessment.cropEvaluations.crop.requirements',
            'device',
        ]);

        if (!$sample) {
            return response()->json([
                'success' => false,
                'message' => "Report for sample '{$id}' not found.",
            ], Response::HTTP_NOT_FOUND);
        }

        $reading = $sample->latestReading;
        $assessment = $sample->latestAssessment;
        $fertilizerRecommendation = $reading?->latestFertilizerRecommendation;
        $cropRecommendation = $reading?->latestCropRecommendation;

        $measurements = SoilSenseController::formatMobileMeasurements($reading, $this->soilAssessmentService);

        $cropEvaluations = $assessment
            ? SoilSenseController::sortEvaluations($assessment->cropEvaluations)->map(function ($eval) {
                $crop = $eval->crop;
                $data = $eval->toArray();
                $data['crop_name'] = $crop?->name;
                $data['scientific_name'] = $crop?->scientific_name;
                $data['image_url'] = $crop?->image_url;

                return $data;
            })->values()->all()
            : [];

        $allCrops = CropProfile::with('requirements')->orderBy('name')->get();
        $postFertilizerProjection = null;
        try {
            $postFertilizerProjection = $this->postFertilizerCropSimulator->simulate(
                $sample,
                $reading,
                $fertilizerRecommendation,
                $cropRecommendation,
                $allCrops,
                $assessment?->cropEvaluations,
                allowLiveMlCall: false
            );
        } catch (\Throwable $e) {
            Log::warning('Post-fertilizer projection failed in mobile report.', [
                'sample_id' => $sample->id,
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
            $postFertilizerProjection = null;
        }

        return response()->json([
            'success' => true,
            'data' => [
                'sample' => $sample,
                'reading' => $reading,
                'assessment' => $assessment,
                'crop_evaluations' => $cropEvaluations,
                'recommendations' => [
                    'summary' => $assessment?->summary,
                    'recommended_next_steps' => $assessment?->recommended_next_steps,
                    'limitations' => $assessment?->limitations,
                    'missing_information' => $assessment?->missing_information,
                ],
                'measurements' => $measurements,
                'fertilizer_recommendation' => $fertilizerRecommendation
                    ? (new FertilizerRecommendationResource($fertilizerRecommendation))->resolve($request)
                    : null,
                'crop_ml_recommendation' => $cropRecommendation
                    ? (new CropRecommendationResource($cropRecommendation))->resolve($request)
                    : null,
                'post_fertilizer_projection' => $postFertilizerProjection,
            ],
        ]);
    }

    /**
     * Get or generate (lock-guarded) the FertilizerRecommendation for an owned sample.
     */
    public function sampleFertilizer(Request $request, string $id): JsonResponse
    {
        $user = $request->user();

        $sample = $this->findOwnedSample($user->id, $id, [
            'latestReading.latestFertilizerRecommendation',
            'latestAssessment.cropEvaluations.crop',
        ]);

        if (!$sample) {
            return response()->json([
                'success' => false,
                'message' => "Soil sample '{$id}' not found.",
                'code' => 'SAMPLE_NOT_FOUND',
            ], Response::HTTP_NOT_FOUND);
        }

        $reading = $sample->latestReading;
        $recommendation = $reading?->latestFertilizerRecommendation;

        if (!$recommendation) {
            if (
                !$reading
                || ($reading->ph === null && $reading->moisture === null && $reading->temperature === null && $reading->ec === null)
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'At least one soil sensor measurement (pH, moisture, temperature, or EC) is required before generating a fertilizer recommendation.',
                    'code' => 'TELEMETRY_REQUIRED',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            try {
                Cache::lock("mobile:fert:reading:{$reading->id}", 15)->block(5, function () use ($request, $sample, $reading, &$recommendation): void {
                    $recommendation = $reading->latestFertilizerRecommendation()->first();
                    if (!$recommendation) {
                        $recommendation = $this->fertilizerRecommendationService->recommend(
                            $sample,
                            $reading,
                            $sample->latestAssessment,
                            $request->query('crop') ? (string) $request->query('crop') : null
                        );
                    }
                });
            } catch (\InvalidArgumentException|\DomainException $e) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                    'code' => 'RECOMMENDATION_UNPROCESSABLE',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        $recommendation->setRelation('reading', $reading);

        return response()->json([
            'success' => true,
            'data' => (new FertilizerRecommendationResource($recommendation))->resolve($request),
        ]);
    }

    /**
     * Compute or refresh a FertilizerRecommendation for an owned sample outside DB transactions.
     */
    public function storeSampleFertilizer(Request $request, string $id): JsonResponse
    {
        $user = $request->user();

        $sample = $this->findOwnedSample($user->id, $id, [
            'latestReading.latestCropRecommendation',
            'latestAssessment.cropEvaluations.crop',
        ]);

        if (!$sample) {
            return response()->json([
                'success' => false,
                'message' => "Soil sample '{$id}' not found.",
                'code' => 'SAMPLE_NOT_FOUND',
            ], Response::HTTP_NOT_FOUND);
        }

        $validated = $request->validate([
            'crop' => ['nullable', 'string', 'max:100'],
            'soil_type' => ['nullable', 'string', 'in:Sandy,Silt,Loamy,Clay'],
            'location' => ['nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $reading = $sample->latestReading;
        if (
            !$reading
            || ($reading->ph === null && $reading->moisture === null && $reading->temperature === null && $reading->ec === null)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'At least one soil sensor measurement (pH, moisture, temperature, or EC) is required to generate a fertilizer recommendation.',
                'code' => 'TELEMETRY_REQUIRED',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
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
            $recommendation = $this->fertilizerRecommendationService->recommend(
                $sample,
                $reading,
                $sample->latestAssessment,
                $validated['crop'] ?? null
            );
            $recommendation->setRelation('reading', $reading);
        } catch (\InvalidArgumentException|\DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'code' => 'RECOMMENDATION_UNPROCESSABLE',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($locationChanged && $reading->latestCropRecommendation !== null) {
            try {
                $this->cropRecommendationService->recommend($sample, $reading, $sample->latestAssessment);
            } catch (\Throwable $e) {
                Log::warning('Mobile cross-sync crop recommendation refresh failed.', [
                    'sample_id' => $sample->id,
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'data' => (new FertilizerRecommendationResource($recommendation))->resolve($request),
        ], Response::HTTP_CREATED);
    }

    /**
     * Get or generate (lock-guarded) the ML + Climate CropRecommendation for an owned sample.
     */
    public function sampleCropRecommendation(Request $request, string $id): JsonResponse
    {
        $user = $request->user();

        $sample = $this->findOwnedSample($user->id, $id, [
            'latestReading.latestCropRecommendation',
            'latestAssessment.cropEvaluations.crop',
        ]);

        if (!$sample) {
            return response()->json([
                'success' => false,
                'message' => "Soil sample '{$id}' not found.",
                'code' => 'SAMPLE_NOT_FOUND',
            ], Response::HTTP_NOT_FOUND);
        }

        $reading = $sample->latestReading;
        $recommendation = $reading?->latestCropRecommendation;

        if (!$recommendation) {
            if (
                !$reading
                || ($reading->ph === null && $reading->moisture === null && $reading->temperature === null && $reading->ec === null)
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'At least one soil sensor measurement (pH, moisture, temperature, or EC) is required before generating a crop ML recommendation.',
                    'code' => 'TELEMETRY_REQUIRED',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            try {
                Cache::lock("mobile:crop:reading:{$reading->id}", 15)->block(5, function () use ($sample, $reading, &$recommendation): void {
                    $recommendation = $reading->latestCropRecommendation()->first();
                    if (!$recommendation) {
                        $recommendation = $this->cropRecommendationService->recommend(
                            $sample,
                            $reading,
                            $sample->latestAssessment
                        );
                    }
                });
            } catch (\InvalidArgumentException|\DomainException $e) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                    'code' => 'RECOMMENDATION_UNPROCESSABLE',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        return response()->json([
            'success' => true,
            'data' => (new CropRecommendationResource($recommendation))->resolve($request),
        ]);
    }

    /**
     * Recalculate the ML + Climate CropRecommendation for an owned sample outside DB transactions.
     */
    public function storeSampleCropRecommendation(Request $request, string $id): JsonResponse
    {
        $user = $request->user();

        $sample = $this->findOwnedSample($user->id, $id, [
            'latestReading.latestFertilizerRecommendation',
            'latestAssessment.cropEvaluations.crop',
        ]);

        if (!$sample) {
            return response()->json([
                'success' => false,
                'message' => "Soil sample '{$id}' not found.",
                'code' => 'SAMPLE_NOT_FOUND',
            ], Response::HTTP_NOT_FOUND);
        }

        $validated = $request->validate([
            'location' => ['nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $reading = $sample->latestReading;
        if (
            !$reading
            || ($reading->ph === null && $reading->moisture === null && $reading->temperature === null && $reading->ec === null)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'At least one soil sensor measurement (pH, moisture, temperature, or EC) is required to generate a crop ML recommendation.',
                'code' => 'TELEMETRY_REQUIRED',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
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
        $locationChanged = $sampleUpdates !== [];
        if ($locationChanged) {
            $sample->update($sampleUpdates);
        }

        try {
            $recommendation = $this->cropRecommendationService->recommend(
                $sample,
                $reading,
                $sample->latestAssessment
            );
        } catch (\InvalidArgumentException|\DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'code' => 'RECOMMENDATION_UNPROCESSABLE',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $existingFertilizer = $reading->latestFertilizerRecommendation;
        if ($locationChanged && $existingFertilizer !== null) {
            try {
                $this->fertilizerRecommendationService->recommend(
                    $sample,
                    $reading,
                    $sample->latestAssessment,
                    $existingFertilizer->crop
                );
            } catch (\Throwable $e) {
                Log::warning('Mobile cross-sync fertilizer refresh failed.', [
                    'sample_id' => $sample->id,
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'data' => (new CropRecommendationResource($recommendation))->resolve($request),
        ], Response::HTTP_CREATED);
    }

    /**
     * List of registered IoT devices owned by the authenticated user.
     */
    public function devices(Request $request): JsonResponse
    {
        $devices = IotDevice::with('latestReading')
            ->where('user_id', $request->user()->id)
            ->get()
            ->map(function ($device) {
                return [
                    'id' => $device->id,
                    'device_uid' => $device->device_uid,
                    'name' => $device->name,
                    'status' => $device->status,
                    'location' => $device->location,
                    'is_demo' => (bool) $device->is_demo,
                    'last_seen_at' => $device->last_seen_at?->toIso8601String(),
                    'last_seen_ago' => $device->last_seen_at?->diffForHumans(),
                    'created_at' => $device->created_at?->toIso8601String(),
                    'updated_at' => $device->updated_at?->toIso8601String(),
                    'latest_reading' => $device->latestReading,
                ];
            });

        return response()->json([
            'success' => true,
            'count' => $devices->count(),
            'data' => $devices,
        ]);
    }

    /**
     * Single IoT device detail owned by the authenticated user.
     */
    public function showDevice(Request $request, string $id): JsonResponse
    {
        $device = IotDevice::with('latestReading')
            ->where('user_id', $request->user()->id)
            ->where(function ($q) use ($id) {
                $q->where('device_uid', $id);
                if (is_numeric($id)) {
                    $q->orWhere('id', (int) $id);
                }
            })
            ->first();

        if (!$device) {
            return response()->json([
                'success' => false,
                'message' => "Device '{$id}' not found.",
            ], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $device->id,
                'device_uid' => $device->device_uid,
                'name' => $device->name,
                'status' => $device->status,
                'location' => $device->location,
                'is_demo' => (bool) $device->is_demo,
                'last_seen_at' => $device->last_seen_at?->toIso8601String(),
                'last_seen_ago' => $device->last_seen_at?->diffForHumans(),
                'created_at' => $device->created_at?->toIso8601String(),
                'updated_at' => $device->updated_at?->toIso8601String(),
                'latest_reading' => $device->latestReading,
            ],
        ]);
    }

    /**
     * Find an owned SoilSample by sample_code or numeric ID.
     *
     * @param list<string> $relations
     */
    protected function findOwnedSample(int $userId, string $id, array $relations = []): ?SoilSample
    {
        return SoilSample::with($relations)
            ->where('user_id', $userId)
            ->where(function ($q) use ($id) {
                $q->where('sample_code', $id);
                if (is_numeric($id)) {
                    $q->orWhere('id', (int) $id);
                }
            })
            ->first();
    }
}
