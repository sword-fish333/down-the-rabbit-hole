<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A learner as other learners see them — on a board, a public record or a
 * shared subject. A name and a picture, never a way to reach them.
 *
 * @mixin User
 */
class LearnerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->fullName(),
            'avatar_url' => $this->profileImageUrl(),
            'initials' => $this->initials(),
        ];
    }
}
