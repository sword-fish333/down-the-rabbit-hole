<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The user's "White Rabbit" daily streak — one row per user. Advanced once a day
 * when a layer is completed; see App\Services\Gamification\StreakService.
 */
#[Fillable(['user_id', 'current_count', 'longest_count', 'last_activity_date', 'freezes'])]
class Streak extends Model
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Days in the descent that is still running, or 0 once it has broken. A
     * broken descent keeps its count in the table until the next cleared layer
     * resets it, so anything shown to a person reads this rather than the
     * column — never a "12-day descent" a week after it ended.
     */
    public function currentDays(): int
    {
        $running = $this->last_activity_date?->greaterThanOrEqualTo(today()->subDay()) ?? false;

        return $running ? $this->current_count : 0;
    }

    protected function casts(): array
    {
        return [
            'last_activity_date' => 'date',
            'current_count' => 'integer',
            'longest_count' => 'integer',
            'freezes' => 'integer',
        ];
    }
}
