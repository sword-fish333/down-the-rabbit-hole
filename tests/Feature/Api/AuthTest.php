<?php

namespace Tests\Feature\Api;

use App\Jobs\SendEmailVerificationEmail;
use App\Models\Admin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Support\CallsApi;
use Tests\TestCase;

/**
 * Sanctum's mobile flow: credentials for a device token, the token revoked on
 * sign-out, and nothing but an enabled learner ever behind one.
 */
class AuthTest extends TestCase
{
    use CallsApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpApi();
    }

    public function test_registering_returns_the_learner_and_a_token_for_the_device(): void
    {
        Queue::fake();

        $response = $this->postJson(route('api.register'), [
            'first_name' => 'Cy',
            'last_name' => 'Bergman',
            'email' => 'cy@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'device_name' => 'Cy’s phone',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.email', 'cy@example.com')
            ->assertJsonPath('data.name', 'Cy Bergman')
            ->assertJsonPath('data.email_verified', false)
            ->assertJsonPath('data.xp', 0)
            ->assertJsonStructure(['data' => ['id', 'avatar_url', 'initials', 'preferred_approach', 'has_password'], 'token']);

        $user = User::where('email', 'cy@example.com')->firstOrFail();
        $this->assertSame(['Cy’s phone'], $user->tokens()->pluck('name')->all());
        Queue::assertPushed(SendEmailVerificationEmail::class);

        // The token it handed back is the one that opens the account.
        $this->nextRequest()->withToken($response->json('token'))
            ->getJson(route('api.profile.show'))
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id);
    }

    public function test_registration_keeps_the_websites_rules(): void
    {
        $this->postJson(route('api.register'), [
            'first_name' => 'Cy',
            'email' => 'cy@example.com',
            'password' => 'passwordonly',
            'password_confirmation' => 'passwordonly',
        ])->assertUnprocessable()->assertJsonValidationErrors(['password', 'device_name']);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_signing_in_exchanges_credentials_for_a_token(): void
    {
        $user = User::factory()->create(['email' => 'mia@example.com']);

        $this->postJson(route('api.login'), ['email' => 'mia@example.com', 'password' => 'password', 'device_name' => 'Pixel'])
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonStructure(['token']);

        $this->assertSame(['Pixel'], $user->tokens()->pluck('name')->all());
    }

    public function test_wrong_credentials_are_an_error_on_the_email_field(): void
    {
        User::factory()->create(['email' => 'mia@example.com']);

        $this->postJson(route('api.login'), ['email' => 'mia@example.com', 'password' => 'wrong-password', 'device_name' => 'Pixel'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email' => __('frontend.auth.invalid-credentials')]);

        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_a_blocked_account_gets_no_token(): void
    {
        User::factory()->create(['email' => 'x@example.com', 'enabled' => false]);

        $this->postJson(route('api.login'), ['email' => 'x@example.com', 'password' => 'password', 'device_name' => 'Pixel'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email' => __('frontend.auth.account-blocked')]);

        $this->assertSame(0, PersonalAccessToken::count());
    }

    /** The same per-account limiter as the web form: five tries a minute, wherever they come from. */
    public function test_signing_in_is_rate_limited(): void
    {
        $attempt = fn () => $this->postJson(route('api.login'), [
            'email' => 'spam@example.com',
            'password' => 'wrong-password',
            'device_name' => 'Pixel',
        ]);

        for ($i = 0; $i < 5; $i++) {
            $attempt()->assertUnprocessable();
        }

        $attempt()->assertTooManyRequests();
    }

    public function test_signing_out_revokes_this_device_only(): void
    {
        [$user, $phone] = $this->learner();
        $laptop = $user->createToken('laptop')->plainTextToken;

        $this->withToken($phone)->postJson(route('api.logout'))->assertNoContent();

        $this->nextRequest()->withToken($phone)->getJson(route('api.profile.show'))->assertUnauthorized();
        $this->nextRequest()->withToken($laptop)->getJson(route('api.profile.show'))->assertOk();
    }

    /** No revoke step to forget: the token is checked against the account on every request. */
    public function test_a_blocked_learner_is_signed_out_on_their_next_request(): void
    {
        [$user, $token] = $this->learner();
        $this->withToken($token)->getJson(route('api.profile.show'))->assertOk();

        $user->update(['enabled' => false]);

        $this->nextRequest()->withToken($token)->getJson(route('api.profile.show'))->assertUnauthorized();
    }

    /** Learners are the API's only audience — a token minted for anything else opens nothing. */
    public function test_a_token_that_does_not_belong_to_a_learner_is_refused(): void
    {
        $admin = Admin::factory()->create();
        $secret = Str::random(40);

        $token = PersonalAccessToken::forceCreate([
            'tokenable_type' => Admin::class,
            'tokenable_id' => $admin->id,
            'name' => 'forged',
            'token' => hash('sha256', $secret),
            'abilities' => ['*'],
        ]);

        $this->withToken($token->id.'|'.$secret)->getJson(route('api.profile.show'))->assertUnauthorized();
    }

    public function test_a_deleted_learner_leaves_no_token_behind(): void
    {
        [$user] = $this->learner();

        $user->delete();

        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_the_confirmation_email_can_be_sent_again(): void
    {
        Queue::fake();
        [, $token] = $this->learner(['email_verified_at' => null]);

        $this->withToken($token)->postJson(route('api.verification.send'))->assertAccepted();

        Queue::assertPushed(SendEmailVerificationEmail::class);
    }

    public function test_a_confirmed_address_is_not_sent_another_email(): void
    {
        Queue::fake();
        [, $token] = $this->learner();

        $this->withToken($token)->postJson(route('api.verification.send'))->assertNoContent();

        Queue::assertNothingPushed();
    }
}
