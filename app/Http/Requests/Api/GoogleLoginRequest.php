<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/** The ID token from the app's native Google sign-in. */
class GoogleLoginRequest extends FormRequest
{
    use IssuesToken;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return ['id_token' => ['required', 'string', 'max:4096']] + $this->deviceRules();
    }
}
