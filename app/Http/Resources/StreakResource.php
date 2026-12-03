<?php

namespace App\Http\Resources;

use App\Models\Streak;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The descent — days in a row with a cleared layer. `days` is 0 once it has
 * broken, never the stale count the table keeps until the next cleared layer.
 *
 * @mixin Streak
 */
class StreakResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'days' => $this->currentDays(),
            'longest' => (int) $this->longest_count,
        ];
    }
}
