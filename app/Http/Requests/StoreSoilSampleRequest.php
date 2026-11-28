<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreSoilSampleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $deviceRule = $this->user()
            ? Rule::exists('iot_devices', 'id')->where(fn ($query) => $query->where('user_id', $this->user()->id))
            : 'exists:iot_devices,id';

        return [
            'name' => ['required', 'string', 'max:255'],
            'location' => ['nullable', 'string', 'max:255'],
            'collected_at' => ['required', 'date'],
            'device_id' => ['nullable', 'integer', $deviceRule],
            'testing_method' => ['required', 'in:live_sensor,manual_entry,prototype_sensor'],
            'notes' => ['nullable', 'string', 'max:1000'],

            // Sensor Readings (nullable - do not convert missing values to 0)
            'ph' => ['nullable', 'numeric', 'between:0,14'],
            'moisture' => ['nullable', 'numeric', 'between:0,4095'],
            'moisture_unit' => ['nullable', 'string', 'max:30'],
            'temperature' => ['nullable', 'numeric', 'between:-10,60'],
            'ec' => ['nullable', 'numeric', 'between:0,30'],
            'ec_unit' => ['nullable', 'string', 'max:20'],
            'soil_type' => ['nullable', 'string', 'in:Sandy,Silt,Loamy,Clay'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'is_demo' => ['nullable', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $moisture = $this->input('moisture');
            if ($moisture === null || $moisture === '' || !is_numeric($moisture)) {
                return;
            }

            $unit = strtolower(trim((string) $this->input('moisture_unit', '')));
            $isCalibratedUnit = $unit !== '' && !in_array($unit, ['raw index', 'adc', 'raw'], true);

            if ($isCalibratedUnit && ((float) $moisture < 0.0 || (float) $moisture > 100.0)) {
                $validator->errors()->add(
                    'moisture',
                    'Calibrated soil moisture (% VWC) must be between 0% and 100%.'
                );
            }
        });
    }

    public function messages(): array
    {
        return [
            'name.required' => 'A descriptive sample name is required for sample provenance.',
            'ph.between' => 'Soil pH must be physically within the standard 0.00 to 14.00 range.',
            'moisture.between' => 'Soil moisture reading must be within valid physical/ADC sensor bounds.',
            'temperature.between' => 'Soil temperature must be between -10°C and 60°C.',
            'ec.between' => 'Electrical conductivity (EC) must be between 0.00 and 30.00 mS/cm.',
            'soil_type.in' => 'Soil type must be one of: Sandy, Silt, Loamy, Clay.',
            'latitude.between' => 'Latitude must be between -90 and 90 degrees.',
            'longitude.between' => 'Longitude must be between -180 and 180 degrees.',
        ];
    }
}
