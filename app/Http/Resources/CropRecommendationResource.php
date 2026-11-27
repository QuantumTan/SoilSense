<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CropRecommendationResource extends JsonResource
{
    /**
     * Transform the N-P-K-free ML + Climate crop recommendation into a structured array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $topPredictions = is_array($this->top_predictions) ? $this->top_predictions : [];
        $topGuardrailStatus = $topPredictions[0]['guardrail_status'] ?? 'aligned';

        return [
            'id' => $this->id,
            'reading_id' => $this->reading_id,
            'soil_assessment_id' => $this->soil_assessment_id,
            'predicted_crop' => $this->predicted_crop,
            'confidence' => $this->confidence !== null ? (float) $this->confidence : null,
            'low_confidence' => (bool) $this->low_confidence,
            'guardrail_status' => $topGuardrailStatus,
            'top_predictions' => $topPredictions,
            'climate_context' => $this->climate_context,
            'model_version' => $this->model_version,
            'fallback_used' => (bool) $this->fallback_used,
            'fallback_reason' => $this->fallback_reason,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
