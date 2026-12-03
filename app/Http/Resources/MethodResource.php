<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One entry of the reference desk, built from its registry definition
 * (config/platform.php). The prose and the reading list only appear on the
 * entry itself; the index carries the name and the one-line summary.
 *
 * Two authors, kept apart as on the page: the entry is the guide's, written
 * once per language, and the reading list is hand-written. Null `entry` means
 * the guide could not be reached — the reading list never depends on it.
 *
 * @property array{slug: string, method: array<string, mixed>, entry?: string|null} $resource
 */
class MethodResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $slug = $this->resource['slug'];
        $detailed = array_key_exists('entry', $this->resource);

        return [
            'slug' => $slug,
            'icon' => $this->resource['method']['icon'],
            'name' => __("frontend.methods.items.{$slug}.name"),
            'summary' => __("frontend.methods.items.{$slug}.summary"),
            'entry' => $this->when($detailed, fn () => $this->resource['entry']),
            'references' => $this->when($detailed, fn () => $this->resource['method']['references']),
        ];
    }
}
