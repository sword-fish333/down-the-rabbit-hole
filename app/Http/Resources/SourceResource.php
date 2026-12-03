<?php

namespace App\Http\Resources;

use App\Models\Source;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The page a subject is grounded in. Its extracted text is prompt input and
 * stays server-side.
 *
 * @mixin Source
 */
class SourceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'url' => $this->url,
            'title' => $this->displayTitle(),
            'site' => $this->site,
            'words' => $this->words,
        ];
    }
}
