<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\SoilSenseController;
use App\Http\Requests\Api\StoreSensorReadingApiRequest;
use App\Http\Resources\CropRecommendationResource;
use App\Http\Resources\FertilizerRecommendationResource;
use App\Models\IotDevice;
use App\Models\SensorReading;
use App\Models\SoilSample;
use App\Services\CropRecommendationService;
use App\Services\FertilizerRecommendationService;
use App\Services\SoilAssessmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class SensorReadingApiController extends Controller
{
    public function __construct(
        protected SoilAssessmentService $soilAssessmentService,
        protected FertilizerRecommendationService $fertilizerRecommendationService,
        protected CropRecommendationService $cropRecommendationService
    ) {}

    /**
     * Ingest telemetry reading from an authenticated ESP32 device.
     */
    public function store(StoreSensorReadingApiRequest $request): JsonResponse
    {
        $validated = $request->validated();

        /** @var IotDevice $authenticatedDevice */
        $authenticatedDevice = $request->attributes->get('authenticated_device');

        if ($authenticatedDevice->device_uid !== $validated['device_id']) {
            return response()->json([
                'success' => false,
                'error' => "Device identity mismatch: Token belongs to '{$authenticatedDevice->device_uid}', but payload specified '{$validated['device_id']}'.",
                'code' => 'DEVICE_IDENTITY_MISMATCH',
            ], Response::HTTP_FORBIDDEN);
        }

        $sample = SoilSample::where('sample_code', $validated['sample_id'])->first();

        if (!$sample) {
            return response()->json([
                'success' => false,
                'error' => "Unknown soil sample: Sample with identifier '{$validated['sample_id']}' was not found.",
                'code' => 'SAMPLE_NOT_FOUND',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($sample->device_id === null || (int) $sample->device_id !== (int) $authenticatedDevice->id) {
            return response()->json([
                'success' => false,
                'error' => "Device sample access denied: Sample '{$sample->sample_code}' is not assigned to device '{$authenticatedDevice->device_uid}'.",
                'code' => 'DEVICE_SAMPLE_FORBIDDEN',
            ], Response::HTTP_FORBIDDEN);
        }

        $ph = $validated['ph'] ?? null;
        $moisturePercent = $validated['moisture_percent'] ?? null;
        $temperatureC = $validated['temperature_c'] ?? null;
        $ecMsCm = $validated['ec_ms_cm'] ?? null;

        // Idempotency / Duplicate protection: reject identical telemetry within 10 seconds
        $recentDuplicate = SensorReading::where('soil_sample_id', $sample->id)
            ->where('device_id', $authenticatedDevice->id)
            ->where('created_at', '>=', Carbon::now()->subSeconds(10))
            ->where('ph', $ph)
            ->where('moisture', $moisturePercent)
            ->where('temperature', $temperatureC)
            ->where('ec', $ecMsCm)
            ->first();

        if ($recentDuplicate) {
            return response()->json([
                'success' => false,
                'error' => 'Duplicate submission detected: Identical sensor telemetry was received within the last 10 seconds.',
                'code' => 'DUPLICATE_SUBMISSION',
                'reading_id' => $recentDuplicate->id,
            ], Response::HTTP_CONFLICT);
        }

        $hasMoisture = $moisturePercent !== null;
        $moistureUnit = $hasMoisture ? '% VWC' : 'raw index';
        $calibrationMetadata = [
            'moisture_calibrated' => $hasMoisture,
            'moisture_unit' => $moistureUnit,
            'ec_unit' => 'mS/cm',
        ];

        $recordedAt = isset($validated['recorded_at'])
            ? Carbon::parse($validated['recorded_at'])
            : Carbon::now();

        // Keep SQLite write transaction strictly limited to local database writes
        $persisted = DB::transaction(function () use (
            $sample,
            $authenticatedDevice,
            $ph,
            $moisturePercent,
            $temperatureC,
            $ecMsCm,
            $moistureUnit,
            $calibrationMetadata,
            $recordedAt
        ): array {
            $authenticatedDevice->update([
                'last_seen_at' => Carbon::now(),
                'status' => 'online',
            ]);

            $reading = SensorReading::create([
                'soil_sample_id' => $sample->id,
                'device_id' => $authenticatedDevice->id,
                'ph' => $ph,
                'moisture' => $moisturePercent,
                'moisture_unit' => $moistureUnit,
                'temperature' => $temperatureC,
                'ec' => $ecMsCm,
                'ec_unit' => 'mS/cm',
                'is_valid' => true,
                'validity_notes' => 'Ingested via authenticated ESP32 REST API',
                'calibration_metadata' => $calibrationMetadata,
                'recorded_at' => $recordedAt,
                'data_source' => $authenticatedDevice->is_demo ? 'demo' : 'live',
            ]);

            $audit = $this->soilAssessmentService->auditReading($reading);
            $assessmentTriggered = false;
            $assessment = null;

            if ($audit['usable_count'] >= 2) {
                $assessment = $this->soilAssessmentService->evaluateSample($sample, $reading);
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

        // Run external ML / Open-Meteo enrichment AFTER the transaction commits (concurrent Open-Meteo pool)
        $fertilizerRecommendation = null;
        $cropRecommendation = null;
        if ($assessmentTriggered) {
            $enrichment = SoilSenseController::enrichSampleWithRecommendations(
                $sample,
                $reading,
                $assessment,
                $this->fertilizerRecommendationService,
                $this->cropRecommendationService,
                runFertilizer: true,
                runCrop: true
            );
            $fertilizerRecommendation = $enrichment['fertilizer'];
            $cropRecommendation = $enrichment['crop'];
        }

        return response()->json([
            'success' => true,
            'message' => 'Sensor reading ingested and registered successfully.',
            'data' => [
                'reading_id' => $reading->id,
                'sample_id' => $sample->sample_code,
                'device_id' => $authenticatedDevice->device_uid,
                'device_status' => $authenticatedDevice->status,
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
}
