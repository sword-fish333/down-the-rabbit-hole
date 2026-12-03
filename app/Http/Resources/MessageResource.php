<?php

namespace App\Http\Resources;

use App\Models\Message;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One turn of a transcript, as Markdown. The `**Checkpoint:**` marker is part
 * of the content on purpose — it is never translated, so a client can find it.
 * Which model wrote it and what it cost stay server-side.
 *
 * @mixin Message
 */
class MessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'role' => $this->role,
            'phase' => $this->phase,
            'depth' => $this->depth,
            'content' => $this->content,
            // Null on every turn that is not a graded answer.
            'attempt' => $this->whenLoaded('checkpointAttempt', fn ($attempt) => CheckpointAttemptResource::make($attempt)),
            'created_at' => $this->created_at,
        ];
    }
}
