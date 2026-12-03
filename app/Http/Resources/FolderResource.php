<?php

namespace App\Http\Resources;

use App\Models\SubjectFolder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A folder, and — inside the tree — the folders and subjects filed in it,
 * recursively, from relations SubjectFolderService already wired in memory.
 *
 * @mixin SubjectFolder
 */
class FolderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'parent_id' => $this->parent_id,
            'folders' => self::collection($this->whenLoaded('children')),
            'subjects' => SubjectResource::collection($this->whenLoaded('conversations')),
        ];
    }
}
