<?php

namespace App\Http\Resources;

use App\Models\Conversation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One subject, in the shape every list and workspace shares. Columns, counts
 * and relations appear only when the query fetched them, so a light listing —
 * the folder tree selects a handful of columns — stays light and never
 * triggers a lazy load.
 *
 * @mixin Conversation
 */
class SubjectResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            // The title only: the raw prompt can run to 500 characters of the
            // learner's own words, and the owner reads it as the first turn of
            // the transcript anyway.
            'title' => $this->displayTitle(),
            'status' => $this->status,
            'depth' => $this->current_depth,
            'layers_cleared' => $this->layersCleared(),
            'max_depth' => (int) config('platform.chat.max_depth'),
            'approach' => $this->whenHas('approach'),
            'locale' => $this->whenHas('locale'),
            'shared' => $this->whenHas('share_token', fn (?string $token) => $token !== null),
            'share_url' => $this->whenHas('share_token', fn (?string $token) => $token ? route('subject.shared', $token) : null),
            'mastered_count' => $this->whenCounted('mastered'),
            // The closure form answers null for a relation that loaded empty — a
            // mode an admin deleted, a subject filed nowhere — where wrapping the
            // null in a resource would fail.
            'learning_mode' => $this->whenLoaded('learningMode', fn ($mode) => LearningModeResource::make($mode)),
            'folder' => $this->whenLoaded('folder', fn ($folder) => $folder->only(['id', 'name'])),
            'sources' => SourceResource::collection($this->whenLoaded('sources')),
            // A shared page names who descended — and nothing that identifies
            // or reaches their account.
            'shared_by' => $this->whenLoaded('user', fn ($user) => $user->fullName()),
            'created_at' => $this->whenHas('created_at'),
            'updated_at' => $this->updated_at,
            'surfaced_at' => $this->whenHas('surfaced_at'),
        ];
    }
}
