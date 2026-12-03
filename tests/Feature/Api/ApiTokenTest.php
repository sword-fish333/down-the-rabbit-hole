<?php

namespace Tests\Feature\Api;

use App\Http\Middleware\VerifyApiToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every API request carries the app's shared secret. The comparison is
 * hash_equals, because a length- or prefix-dependent one leaks the secret a byte
 * at a time — and this secret ships inside the app binaries, so it is worth
 * exactly as much as the comparison protects.
 */
class ApiTokenTest extends TestCase
{
    use RefreshDatabase;

    private const string TOKEN = 'correct-horse-battery-staple';

    protected function setUp(): void
    {
        parent::setUp();

        config(['platform.api.token' => self::TOKEN]);
    }

    public function test_the_right_token_passes(): void
    {
        $this->getJson(route('api.learning-modes.index'), [VerifyApiToken::HEADER => self::TOKEN])->assertOk();
    }

    /**
     * @return array<string, array{0: string|null}>
     */
    public static function rejectedTokens(): array
    {
        return [
            'missing header' => [null],
            'empty header' => [''],
            'wrong token' => ['wrong-token'],
            'correct prefix' => ['correct-horse'],
            'correct plus extra' => [self::TOKEN.'x'],
            'case changed' => [strtoupper(self::TOKEN)],
        ];
    }

    #[DataProvider('rejectedTokens')]
    public function test_anything_else_is_refused(?string $token): void
    {
        $headers = $token === null ? [] : [VerifyApiToken::HEADER => $token];

        $this->getJson(route('api.learning-modes.index'), $headers)
            ->assertUnauthorized()
            ->assertJsonPath('message', __('frontend.api.invalid-token'));
    }

    /** Fails closed: a secret that was never configured switches the API off, not open. */
    public function test_an_unset_secret_switches_the_api_off(): void
    {
        config(['platform.api.token' => null]);

        $this->getJson(route('api.learning-modes.index'), [VerifyApiToken::HEADER => ''])
            ->assertServiceUnavailable()
            ->assertJsonPath('message', __('frontend.api.unavailable'));
    }

    /**
     * Checked before authentication and route-model binding: a subject that
     * does not exist answers the same 401 as one that does.
     */
    public function test_the_secret_is_checked_before_anything_a_caller_could_learn_from(): void
    {
        $this->getJson(route('api.subjects.show', 999999), [VerifyApiToken::HEADER => 'wrong-token'])
            ->assertUnauthorized()
            ->assertJsonPath('message', __('frontend.api.invalid-token'));
    }

    /** A caller without the secret spends nobody's rate limit. */
    public function test_a_refused_request_does_not_spend_the_rate_limit(): void
    {
        $attempt = ['email' => 'mia@example.com', 'password' => 'wrong-password', 'device_name' => 'Pixel'];

        for ($i = 0; $i < 6; $i++) {
            $this->postJson(route('api.login'), $attempt, [VerifyApiToken::HEADER => 'wrong-token'])->assertUnauthorized();
        }

        // Six refused calls in, the account's five-a-minute allowance is untouched.
        $this->postJson(route('api.login'), $attempt, [VerifyApiToken::HEADER => self::TOKEN])->assertUnprocessable();
    }

    public function test_the_website_never_asks_for_it(): void
    {
        $this->get('/')->assertOk();
    }
}
