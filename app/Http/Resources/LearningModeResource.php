<?php

namespace App\Http\Resources;

use App\Models\LearningMode;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A way of teaching the learner can pick in the composer, in their language.
 * The directive it adds to the prompt is the guide's business, not the client's.
 *
 * @mixin LearningMode
 */
class LearningModeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->label('name'),
            'tagline' => $this->label('tagline'),
            'icon' => $this->icon,
            'accent' => $this->accent,
            'is_default' => (bool) $this->is_default,
        ];
    }
}
