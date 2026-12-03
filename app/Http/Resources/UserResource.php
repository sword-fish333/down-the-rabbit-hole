<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The signed-in learner as they see themselves — the only representation of an
 * account that carries contact details. Everyone else gets a LearnerResource.
 *
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->fullName(),
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'email' => $this->email,
            'email_verified' => $this->hasVerifiedEmail(),
            'phone' => $this->phone,
            'avatar_url' => $this->profileImageUrl(),
            'initials' => $this->initials(),
            'locale' => $this->locale,
            'preferred_approach' => $this->preferredApproach(),
            'ranked' => (bool) $this->ranked,
            'xp' => (int) $this->xp,
            // An account opened with Google sets its first password without
            // confirming a current one.
            'has_password' => $this->password !== null,
        ];
    }
}
