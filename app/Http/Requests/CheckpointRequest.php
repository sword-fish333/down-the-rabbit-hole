<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/** A learner's proof for the open checkpoint, and how sure they were of it. */
class CheckpointRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'message' => 'required|string|min:2|max:4000',
            'self_rating' => 'nullable|integer|min:0|max:100',
        ];
    }
}
