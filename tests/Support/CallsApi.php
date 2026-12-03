<?php

namespace Tests\Support;

use App\Http\Middleware\VerifyApiToken;
use App\Models\User;

/**
 * Speaks to the API the way one of our apps does: the app's token on every
 * request, and a real Sanctum bearer token whenever a learner is calling.
 */
trait CallsApi
{
    protected const string APP_TOKEN = 'test-app-token';

    protected function setUpApi(): void
    {
        config(['platform.api.token' => self::APP_TOKEN]);

        $this->withHeader(VerifyApiToken::HEADER, self::APP_TOKEN);
    }

    /**
     * A learner, signed in from one device.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{0: User, 1: string}
     */
    protected function learner(array $attributes = []): array
    {
        $user = User::factory()->create($attributes);

        return [$user, $user->createToken('test-device')->plainTextToken];
    }

    /**
     * Forget whoever the guards resolved on the previous request. The test
     * client reuses one application, and a guard keeps its user between
     * requests — without this, a revoked token would still look signed in.
     */
    protected function nextRequest(): static
    {
        $this->app['auth']->forgetGuards();

        return $this;
    }
}
