<?php

namespace App\Models;

use App\Services\CropSuitabilityService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SoilAssessment extends Model
{
    use HasFactory;

    protected $table = 'soil_assessments';

    protected $fillable = [
        'soil_sample_id',
        'assessed_at',
        'assessment_method',
        'status',
        'usable_parameters_count',
        'total_parameters_count',
        'summary',
        'missing_information',
        'limitations',
        'recommended_next_steps',
    ];

    protected $casts = [
        'assessed_at' => 'datetime',
        'missing_information' => 'array',
        'usable_parameters_count' => 'integer',
        'total_parameters_count' => 'integer',
    ];

    public function soilSample(): BelongsTo
    {
        return $this->belongsTo(SoilSample::class, 'soil_sample_id');
    }

    public function cropEvaluations(): HasMany
    {
        return $this->hasMany(AssessmentCropEvaluation::class, 'soil_assessment_id')
            ->orderByRaw("CASE suitability_tier
                WHEN 'Strong Match' THEN 1
                WHEN 'Potential Match' THEN 2
                WHEN 'Limited Match' THEN 3
                WHEN 'Insufficient Data' THEN 4
                ELSE 5 END")
            ->orderByDesc('match_score')
            ->orderBy('id');
    }

    public function cropRecommendations(): HasMany
    {
        return $this->hasMany(CropRecommendation::class, 'soil_assessment_id');
    }

    /**
     * Return crop evaluations ordered consistently by suitability tier, match score descending, then ID.
     *
     * @return Collection<int, AssessmentCropEvaluation>
     */
    public function getOrderedCropEvaluations(): Collection
    {
        $evaluations = $this->relationLoaded('cropEvaluations')
            ? $this->cropEvaluations
            : $this->cropEvaluations()->with('crop.requirements')->get();

        $tierPriority = [
            CropSuitabilityService::TIER_STRONG_MATCH => 1,
            CropSuitabilityService::TIER_POTENTIAL_MATCH => 2,
            CropSuitabilityService::TIER_LIMITED_MATCH => 3,
            CropSuitabilityService::TIER_INSUFFICIENT_DATA => 4,
        ];

        return $evaluations->sort(function ($a, $b) use ($tierPriority) {
            $rankA = $tierPriority[$a->suitability_tier] ?? 99;
            $rankB = $tierPriority[$b->suitability_tier] ?? 99;
            if ($rankA !== $rankB) {
                return $rankA <=> $rankB;
            }

            $scoreCmp = ($b->match_score ?? -1.0) <=> ($a->match_score ?? -1.0);
            if ($scoreCmp !== 0) {
                return $scoreCmp;
            }

            return ($a->id ?? 0) <=> ($b->id ?? 0);
        })->values();
    }
}
