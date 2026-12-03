<?php

namespace App\Http\Resources;

use App\Models\Concept;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One node of the mastery map. A misunderstood concept first met above the
 * subject's current depth is the one the guide is resurfacing.
 *
 * @mixin Concept
 */
class ConceptResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'name' => $this->name,
            'state' => $this->state,
            'first_seen_depth' => $this->first_seen_depth,
            'last_seen_depth' => $this->last_seen_depth,
        ];
    }
}
