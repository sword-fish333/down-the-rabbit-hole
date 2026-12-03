<?php

namespace App\Http\Requests\Api;

use App\Http\Requests\LoginRequest as WebLoginRequest;
use Illuminate\Contracts\Validation\ValidationRule;

/** The web's sign-in rules, plus the device the token is for. */
class LoginRequest extends WebLoginRequest
{
    use IssuesToken;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return parent::rules() + $this->deviceRules();
    }
}
