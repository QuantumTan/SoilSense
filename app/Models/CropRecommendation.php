<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CropRecommendation extends Model
{
    use HasFactory;

    protected $table = 'crop_recommendations';

    protected $fillable = [
        'reading_id',
        'soil_assessment_id',
        'predicted_crop',
        'confidence',
        'low_confidence',
        'top_predictions',
        'climate_context',
        'model_version',
        'fallback_used',
        'fallback_reason',
    ];

    protected $casts = [
        'confidence' => 'float',
        'low_confidence' => 'boolean',
        'top_predictions' => 'array',
        'climate_context' => 'array',
        'fallback_used' => 'boolean',
    ];

    public function reading(): BelongsTo
    {
        return $this->belongsTo(SensorReading::class, 'reading_id');
    }

    public function soilAssessment(): BelongsTo
    {
        return $this->belongsTo(SoilAssessment::class, 'soil_assessment_id');
    }
}
