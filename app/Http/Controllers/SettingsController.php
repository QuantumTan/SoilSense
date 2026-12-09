<?php

namespace App\Http\Controllers;

use App\Models\CropProfile;
use App\Models\IotDevice;
use App\Models\SoilSample;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SettingsController extends Controller
{
    private const ALLOWED_TABS = ['profile', 'units', 'metadata', 'crops', 'exports', 'device', 'about'];

    protected function resolveWorkspaceUser(): User
    {
        return User::first() ?? User::create([
            'name' => 'Juan Dela Cruz',
            'email' => 'juan@example.edu.ph',
            'role' => 'Agricultural Researcher',
            'organization' => 'University Research Farm',
            'region' => 'CALABARZON',
            'phone' => '+63 917 123 4567',
            'password' => Hash::make(Str::random(20)),
            'preferences' => User::DEFAULT_PREFERENCES,
        ]);
    }

    /**
     * Display the settings dashboard with active tab and user preferences.
     */
    public function index(Request $request): View
    {
        $user = $this->resolveWorkspaceUser();
        $request->attributes->set('soilsense.current_user', $user);

        $device = IotDevice::where('device_uid', 'ESP32-01')->first()
            ?? IotDevice::latest('last_seen_at')->first();
        $request->attributes->set('soilsense.sidebar_device', $device);

        $requestedTab = (string) $request->query('tab', 'profile');
        $tab = in_array($requestedTab, self::ALLOWED_TABS, true) ? $requestedTab : 'profile';

        return view('settings', [
            'title' => 'Settings',
            'user' => $user,
            'device' => $device,
            'activeTab' => $tab,
        ]);
    }

    /**
     * Update workspace user profile information and avatar.
     */
    public function updateProfile(Request $request): RedirectResponse
    {
        $user = $this->resolveWorkspaceUser();

        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'email' => 'required|email|max:150|unique:users,email,' . $user->id,
            'role' => 'required|string|max:80',
            'organization' => 'nullable|string|max:120',
            'region' => 'required|string|max:80',
            'phone' => 'nullable|string|max:30',
            'avatar_url' => [
                'nullable',
                'string',
                'max:500',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (!is_string($value) || trim($value) === '') {
                        return;
                    }
                    $trimmed = trim($value);
                    $isLocalAvatar = str_starts_with($trimmed, '/storage/avatars/')
                        && !str_contains($trimmed, '..')
                        && preg_match('#^/storage/avatars/[a-zA-Z0-9/_\.\-]+$#', $trimmed) === 1;
                    $isHttpUrl = filter_var($trimmed, FILTER_VALIDATE_URL) !== false
                        && preg_match('#^https?://#i', $trimmed) === 1;

                    if (!$isLocalAvatar && !$isHttpUrl) {
                        $fail('The avatar URL must be a valid HTTP(S) URL or an uploaded local avatar path.');
                    }
                },
            ],
            'avatar' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        if ($request->hasFile('avatar')) {
            $path = $request->file('avatar')->store('avatars', 'public');
            $oldUrlPath = $user->avatar_url ? parse_url($user->avatar_url, PHP_URL_PATH) : null;

            if (is_string($oldUrlPath) && str_starts_with($oldUrlPath, '/storage/avatars/')) {
                $relativeOld = ltrim(substr($oldUrlPath, strlen('/storage/')), '/');
                if ($relativeOld !== '' && $relativeOld !== $path) {
                    Storage::disk('public')->delete($relativeOld);
                }
            }

            $validated['avatar_url'] = Storage::disk('public')->url($path);
        }

        unset($validated['avatar']);

        $user->update($validated);

        return redirect()->route('settings', ['tab' => 'profile'])
            ->with('success', 'User profile preferences updated successfully.');
    }

    /**
     * Update account password and security credentials.
     */
    public function updateSecurity(Request $request): RedirectResponse
    {
        $user = $this->resolveWorkspaceUser();

        $request->validate([
            'current_password' => [
                'required',
                function ($attribute, $value, $fail) use ($user): void {
                    if (!Hash::check($value, $user->password)) {
                        $fail('The current password provided is incorrect.');
                    }
                },
            ],
            'new_password' => 'required|string|min:8|confirmed',
        ]);

        $user->update([
            'password' => Hash::make($request->new_password),
        ]);

        return redirect()->route('settings', ['tab' => 'profile'])
            ->with('success', 'Account password updated successfully.');
    }

    /**
     * Update application preferences (units, sample metadata, crop rules, device sync).
     */
    public function updatePreferences(Request $request): RedirectResponse
    {
        $user = $this->resolveWorkspaceUser();

        $requestedTab = (string) $request->input('tab', 'units');
        $tab = in_array($requestedTab, self::ALLOWED_TABS, true) ? $requestedTab : 'units';

        $validated = $request->validate([
            'temp_unit' => 'nullable|in:C,F',
            'moisture_unit' => 'nullable|in:% VWC,raw index',
            'ec_unit' => 'nullable|in:mS/cm,uS/cm',
            'ph_precision' => 'nullable|in:1,2',
            'default_location' => 'nullable|string|max:120',
            'default_testing_method' => 'nullable|string|max:80',
            'sample_prefix' => 'nullable|string|max:10',
            'auto_timestamp' => 'nullable|boolean',
            'recommendation_tier' => 'nullable|in:balanced,strict,permissive',
            'missing_data_policy' => 'nullable|in:flag_uncalibrated,require_all,allow_partial',
            'sync_interval_seconds' => 'nullable|integer|min:5|max:3600',
        ]);

        $preferences = $user->preferences ?? [];

        foreach ($validated as $key => $value) {
            if ($value !== null) {
                $preferences[$key] = $value;
            }
        }

        if ($request->has('sample_metadata_submitted')) {
            $preferences['auto_timestamp'] = $request->boolean('auto_timestamp');
        }

        $user->preferences = $preferences;
        $user->save();

        return redirect()->route('settings', ['tab' => $tab])
            ->with('success', 'Configuration preferences saved successfully.');
    }

    /**
     * Stream Soil Samples and recorded telemetry as a sanitized CSV file.
     */
    public function exportSamples(Request $request): StreamedResponse
    {
        $fileName = 'soilsense_samples_' . now()->format('Y-m-d_His') . '.csv';

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        return response()->stream(function (): void {
            $handle = fopen('php://output', 'w');
            fprintf($handle, chr(0xEF) . chr(0xBB) . chr(0xBF)); // UTF-8 BOM

            fputcsv($handle, [
                'Sample Code',
                'Sample Name',
                'Location',
                'Collection Date',
                'Testing Method',
                'Data Source',
                'Device ID',
                'pH',
                'Moisture',
                'Moisture Unit',
                'Temperature (C)',
                'EC',
                'EC Unit',
                'Assessment Status',
                'Operator Name',
                'Notes',
                'Recommended Fertilizer',
                'Fertilizer Dose (kg/ha)',
                'Rain Advisory',
                'ML Top Crop',
                'ML Top 3 Crops',
                'ML Crop Confidence',
                'Crop Guardrail Status',
                'Crop Fallback Used',
                'Climate Mean Temp (C)',
                'Climate Mean Humidity (%)',
                'Climate Rainfall (mm)',
            ]);

            SoilSample::with([
                'latestReading.latestFertilizerRecommendation',
                'latestReading.latestCropRecommendation',
                'device',
            ])
                ->chunkByIdDesc(200, function ($samples) use ($handle): void {
                    foreach ($samples as $sample) {
                        $r = $sample->latestReading;
                        $fert = $r?->latestFertilizerRecommendation;
                        $cropMl = $r?->latestCropRecommendation;
                        $rainStatus = is_array($fert?->rain_advisory) ? ($fert->rain_advisory['status'] ?? '') : '';
                        $topCropsList = is_array($cropMl?->top_predictions)
                            ? implode('; ', array_map(
                                fn ($p) => ($p['display_name'] ?? $p['crop'] ?? '') . ' (' . round(((float) ($p['probability'] ?? 0)) * 100) . '%)',
                                array_slice($cropMl->top_predictions, 0, 3)
                            ))
                            : '';
                        $guardrailStatus = is_array($cropMl?->top_predictions) ? ($cropMl->top_predictions[0]['guardrail_status'] ?? '') : '';
                        $climate = is_array($cropMl?->climate_context) ? $cropMl->climate_context : [];

                        $row = [
                            $sample->sample_code,
                            $sample->name,
                            $sample->location ?? '',
                            $sample->collected_at ? $sample->collected_at->format('Y-m-d H:i:s') : '',
                            $sample->testing_method,
                            $sample->source_type,
                            $sample->device?->device_uid ?? 'N/A',
                            $r && $r->ph !== null ? $r->ph : '',
                            $r && $r->moisture !== null ? $r->moisture : '',
                            $r?->moisture_unit ?? '',
                            $r && $r->temperature !== null ? $r->temperature : '',
                            $r && $r->ec !== null ? $r->ec : '',
                            $r?->ec_unit ?? '',
                            $sample->assessment_status,
                            $sample->operator_name ?? '',
                            $sample->notes ?? '',
                            $fert?->predicted_fertilizer ?? '',
                            $fert && $fert->dose_kg_ha !== null ? $fert->dose_kg_ha : '',
                            $rainStatus,
                            $cropMl?->predicted_crop ?? '',
                            $topCropsList,
                            $cropMl && $cropMl->confidence !== null ? $cropMl->confidence : '',
                            $guardrailStatus,
                            $cropMl ? ($cropMl->fallback_used ? 'Yes' : 'No') : '',
                            $climate['mean_air_temp_c'] ?? '',
                            $climate['mean_humidity_pct'] ?? '',
                            $climate['seasonal_rainfall_mm'] ?? '',
                        ];

                        fputcsv($handle, array_map([self::class, 'sanitizeCsvCell'], $row));
                    }
                });

            fclose($handle);
        }, 200, $headers);
    }

    /**
     * Stream Crop Profiles and documented agronomic thresholds as a sanitized CSV file.
     */
    public function exportCrops(): StreamedResponse
    {
        $fileName = 'soilsense_crops_' . now()->format('Y-m-d_His') . '.csv';

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        return response()->stream(function (): void {
            $handle = fopen('php://output', 'w');
            fprintf($handle, chr(0xEF) . chr(0xBB) . chr(0xBF)); // UTF-8 BOM

            fputcsv($handle, [
                'Crop Name',
                'Scientific Name',
                'Category',
                'Min pH',
                'Max pH',
                'Optimal pH Min',
                'Optimal pH Max',
                'Min Moisture (%)',
                'Max Moisture (%)',
                'Min Temp (C)',
                'Max Temp (C)',
                'Max EC (mS/cm)',
                'Reference Citation',
                'Reference URL',
                'Applicability Notes',
                'Limitations Notes',
            ]);

            CropProfile::with('requirements')
                ->orderBy('name')
                ->chunk(200, function ($crops) use ($handle): void {
                    foreach ($crops as $crop) {
                        $req = $crop->requirements;
                        $row = [
                            $crop->name,
                            $crop->scientific_name ?? '',
                            $crop->category ?? '',
                            $req?->min_ph ?? '',
                            $req?->max_ph ?? '',
                            $req?->optimal_ph_min ?? '',
                            $req?->optimal_ph_max ?? '',
                            $req?->min_moisture ?? '',
                            $req?->max_moisture ?? '',
                            $req?->min_temperature ?? '',
                            $req?->max_temperature ?? '',
                            $req?->max_ec ?? '',
                            $req?->source_citation ?? '',
                            $req?->source_url ?? '',
                            $req?->applicability_notes ?? '',
                            $req?->limitations_notes ?? '',
                        ];

                        fputcsv($handle, array_map([self::class, 'sanitizeCsvCell'], $row));
                    }
                });

            fclose($handle);
        }, 200, $headers);
    }

    /**
     * Neutralize spreadsheet formula triggers in string CSV cells while preserving numeric types.
     */
    public static function sanitizeCsvCell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        $str = (string) $value;
        if ($str === '') {
            return '';
        }

        if (preg_match('/^[=+\-@\t\r]/', $str) === 1) {
            return "'" . $str;
        }

        return $str;
    }
}
