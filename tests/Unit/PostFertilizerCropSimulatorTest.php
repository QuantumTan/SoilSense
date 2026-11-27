<?php

namespace Tests\Unit;

use App\Models\CropProfile;
use App\Models\FertilizerRecommendation;
use App\Models\SensorReading;
use App\Models\SoilSample;
use App\Services\PostFertilizerCropSimulator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PostFertilizerCropSimulatorTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    public function test_compost_buffers_acid_soil_and_improves_suitability(): void
    {
        $simulator = app(PostFertilizerCropSimulator::class);

        $sample = new SoilSample([
            'sample_code' => 'TEST-ACID',
            'soil_type' => 'Loamy',
        ]);
        $reading = new SensorReading([
            'ph' => 5.1,
            'ec' => 0.45,
            'moisture' => 55.0,
            'moisture_unit' => '%',
            'temperature' => 27.0,
        ]);
        $fertilizer = new FertilizerRecommendation([
            'predicted_fertilizer' => 'Compost',
            'dose_kg_ha' => 200.0,
            'split_schedule' => [
                ['application_number' => 1, 'day_offset' => 0, 'dose_kg_ha' => 120.0],
            ],
        ]);

        $crops = CropProfile::with('requirements')->get();
        $result = $simulator->simulate($sample, $reading, $fertilizer, null, $crops);

        $this->assertNotNull($result);
        $this->assertSame('Compost', $result['fertilizer']);
        $this->assertGreaterThan(0.0, $result['ph_delta']);
        $this->assertGreaterThan(5.1, $result['after_ph']);
        $this->assertNotEmpty($result['unlocked_crops']);
        $this->assertNotEmpty($result['top_post_treatment_crops']);
    }

    public function test_zinc_sulphate_reduces_alkaline_soil_ph(): void
    {
        $simulator = app(PostFertilizerCropSimulator::class);

        $sample = new SoilSample(['soil_type' => 'Sandy']);
        $reading = new SensorReading([
            'ph' => 7.8,
            'ec' => 0.50,
            'moisture' => 50.0,
            'moisture_unit' => '%',
            'temperature' => 28.0,
        ]);
        $fertilizer = new FertilizerRecommendation([
            'predicted_fertilizer' => 'Zinc Sulphate',
            'dose_kg_ha' => 120.0,
            'split_schedule' => [
                ['application_number' => 1, 'day_offset' => 0, 'dose_kg_ha' => 120.0],
            ],
        ]);

        $result = $simulator->simulate($sample, $reading, $fertilizer);

        $this->assertNotNull($result);
        $this->assertLessThan(0.0, $result['ph_delta']);
        $this->assertLessThan(7.8, $result['after_ph']);
        $this->assertStringContainsString('alkaline', strtolower($result['mechanism_note']));
    }

    public function test_granular_mop_raises_ec_and_warns_salt_sensitive_crops(): void
    {
        $simulator = app(PostFertilizerCropSimulator::class);

        $sample = new SoilSample(['soil_type' => 'Loamy']);
        // Starting near 1.35 mS/cm EC so MOP pushes projected root-zone EC over low max_ec (e.g. Ginger/Onion/Taro 1.5)
        $reading = new SensorReading([
            'ph' => 6.4,
            'ec' => 1.35,
            'moisture' => 58.0,
            'moisture_unit' => '%',
            'temperature' => 27.5,
        ]);
        $fertilizer = new FertilizerRecommendation([
            'predicted_fertilizer' => 'MOP',
            'dose_kg_ha' => 150.0,
            'split_schedule' => [
                ['application_number' => 1, 'day_offset' => 0, 'dose_kg_ha' => 150.0],
            ],
        ]);

        $result = $simulator->simulate($sample, $reading, $fertilizer);

        $this->assertNotNull($result);
        $this->assertGreaterThan(0.0, $result['ec_delta']);
        $this->assertGreaterThan(1.5, $result['after_ec']);
        $this->assertNotEmpty($result['salinity_warnings']);
    }

    public function test_returns_null_when_ph_and_ec_are_missing(): void
    {
        $simulator = app(PostFertilizerCropSimulator::class);

        $sample = new SoilSample(['soil_type' => 'Loamy']);
        $reading = new SensorReading([
            'ph' => null,
            'ec' => null,
            'moisture' => 55.0,
            'moisture_unit' => '%',
            'temperature' => 27.0,
        ]);
        $fertilizer = new FertilizerRecommendation([
            'predicted_fertilizer' => 'Compost',
            'dose_kg_ha' => 100.0,
        ]);

        $this->assertNull($simulator->simulate($sample, $reading, $fertilizer));
    }
}
