<?php

namespace App\Http\Resources;

use App\Models\CheckpointAttempt;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A graded proof, criterion by criterion — what the workspace unpacks into its
 * verdict card. The browser's checkpoint endpoint and the API answer with this
 * same shape.
 *
 * @mixin CheckpointAttempt
 */
class CheckpointAttemptResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'verdict' => $this->verdict,
            'score' => $this->score,
            'feedback' => $this->feedback,
            'criteria' => $this->criteria ?? [],
            'demonstrated_concepts' => $this->demonstrated_concepts ?? [],
            'missing_concepts' => $this->missing_concepts ?? [],
            'misconceptions' => $this->misconceptions ?? [],
            'recommended_action' => $this->recommended_action,
            'calibration_gap' => $this->calibrationGap(),
        ];
    }
}
