<?php

namespace App\Http\Requests;

use App\Models\Conversation;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * What the composer sends to open a subject: a subject to learn or a link to
 * study (DescentService::open() tells them apart), and optionally how to teach it.
 */
class DescendRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'prompt' => 'required|string|min:2|max:500',
            'learning_mode_id' => ['nullable', Rule::exists('learning_modes', 'id')->where('enabled', true)],
            'approach' => ['nullable', Rule::in(Conversation::APPROACHES)],
        ];
    }
}
