<?php

namespace App\Http\Requests;

use App\Models\Conversation;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * One page of the library: a search, a state filter and a cursor. `fragment`
 * is the web's own — it asks for the rows partial instead of the page.
 */
class SubjectLibraryRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'q' => 'nullable|string|max:120',
            'filter' => ['nullable', Rule::in(Conversation::FILTERS)],
            'cursor' => 'nullable|string|max:255',
            'fragment' => 'nullable|boolean',
        ];
    }
}
