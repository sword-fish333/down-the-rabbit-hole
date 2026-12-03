<?php

namespace App\Http\Requests\Api;

use App\Http\Requests\RegisterRequest as WebRegisterRequest;
use Illuminate\Contracts\Validation\ValidationRule;

/** The web's registration rules, plus the device the first token is for. */
class RegisterRequest extends WebRegisterRequest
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
