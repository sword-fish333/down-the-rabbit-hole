<?php

namespace App\Http\Requests;

use App\Services\Gamification\RankingService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Which board and which window. Both default when absent. */
class RankingRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'board' => ['nullable', Rule::in(RankingService::BOARDS)],
            'period' => ['nullable', Rule::in(RankingService::PERIODS)],
        ];
    }
}
