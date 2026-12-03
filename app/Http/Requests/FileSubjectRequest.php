<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The folder to file a subject into; null takes it out of every folder. The key
 * must be there either way, so a request that forgot it unfiles nothing.
 */
class FileSubjectRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'folder_id' => 'present|nullable|integer',
        ];
    }
}
