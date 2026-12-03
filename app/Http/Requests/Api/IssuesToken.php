<?php

namespace App\Http\Requests\Api;

/**
 * A sign-in that ends in a Sanctum token. Following Sanctum's mobile flow, the
 * token is named after the device that asked for it, so a learner's sessions
 * can be told apart.
 */
trait IssuesToken
{
    /**
     * @return array<string, array<int, string>>
     */
    protected function deviceRules(): array
    {
        return ['device_name' => ['required', 'string', 'max:255']];
    }
}
