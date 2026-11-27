<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crop_recommendations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reading_id')->constrained('sensor_readings')->cascadeOnDelete();
            $table->foreignId('soil_assessment_id')->nullable()->constrained('soil_assessments')->nullOnDelete();
            $table->string('predicted_crop', 80);
            $table->decimal('confidence', 6, 4);
            $table->boolean('low_confidence')->default(false);
            $table->json('top_predictions');
            $table->json('climate_context')->nullable();
            $table->string('model_version', 64);
            $table->boolean('fallback_used')->default(false);
            $table->text('fallback_reason')->nullable();
            $table->timestamps();

            $table->index('reading_id');
            $table->index('predicted_crop');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crop_recommendations');
    }
};
