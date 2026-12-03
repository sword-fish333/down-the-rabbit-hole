<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A single turn in a descent. Only real user/assistant turns are stored — the
 * frozen system prompt and the per-turn control directive are never persisted.
 */
#[Fillable([
    'conversation_id',
    'role',
    'content',
    'depth',
    'phase',
    'model',
    'input_tokens',
    'output_tokens',
    'cache_read_tokens',
])]
class Message extends Model
{
    public const string ROLE_USER = 'user';

    public const string ROLE_ASSISTANT = 'assistant';

    public const array ROLES = [self::ROLE_USER, self::ROLE_ASSISTANT];

    public const string PHASE_TEACH = 'teach';

    /** A layer posed as its checkpoint alone — asked before it is ever taught. */
    public const string PHASE_QUESTION = 'question';

    public const string PHASE_GRADE = 'grade';

    /**
     * The ground surveyed before the descent starts — SQ3R's Survey step, for a
     * subject grounded in a page. It teaches nothing and opens no layer, so it
     * is deliberately absent from OPENING_PHASES: no checkpoint is read from it,
     * and it costs no depth.
     */
    public const string PHASE_SURVEY = 'survey';

    /** The turns that open a layer, either of which leaves a checkpoint waiting. */
    public const array OPENING_PHASES = [self::PHASE_TEACH, self::PHASE_QUESTION];

    public const array PHASES = [self::PHASE_TEACH, self::PHASE_QUESTION, self::PHASE_SURVEY, self::PHASE_GRADE];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /** The verdict on this turn, when it is a learner's answer to a checkpoint. */
    public function checkpointAttempt(): HasOne
    {
        return $this->hasOne(CheckpointAttempt::class);
    }

    protected function casts(): array
    {
        return [
            'depth' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cache_read_tokens' => 'integer',
        ];
    }
}
