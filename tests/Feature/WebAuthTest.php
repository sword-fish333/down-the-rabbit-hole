<?php

namespace Tests\Feature;

use App\Jobs\SendEmailVerificationEmail;
use App\Models\Conversation;
use App\Models\User;
use App\Services\FrontEnd\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Mockery;
use Tests\TestCase;

class WebAuthTest extends TestCase
{
    use RefreshDatabase;

    private function guestHole(): Conversation
    {
        return Conversation::create([
            'subject' => 'Test subject',
            'current_depth' => 0,
            'status' => Conversation::STATUS_EXPLORING,
        ]);
    }

    public function test_registering_claims_only_the_visitors_guest_holes(): void
    {
        $mine = $this->guestHole();
        $notMine = $this->guestHole();

        app(AuthService::class)->register(
            ['name' => 'Bo', 'email' => 'bo@example.com', 'password' => 'password123'],
            [$mine->id],
        );

        $user = User::where('email', 'bo@example.com')->firstOrFail();
        $this->assertSame($user->id, $mine->fresh()->user_id);
        $this->assertNull($notMine->fresh()->user_id);

        // Deciding who someone is never signs them in — a session (web) or a
        // token (API) is the caller's to issue.
        $this->assertFalse(Auth::guard('web')->check());
    }

    public function test_login_claims_guest_holes(): void
    {
        $user = User::create(['name' => 'Mia', 'email' => 'mia@example.com', 'password' => 'password123']);
        $hole = $this->guestHole();

        $result = app(AuthService::class)->attemptLogin('mia@example.com', 'password123', [$hole->id]);

        $this->assertTrue($result->isSuccessfulCheck());
        $this->assertSame($user->id, $hole->fresh()->user_id);
    }

    public function test_login_rejects_bad_credentials(): void
    {
        User::create(['name' => 'Mia', 'email' => 'mia@example.com', 'password' => 'password123']);

        $result = app(AuthService::class)->attemptLogin('mia@example.com', 'wrong-password');

        $this->assertFalse($result->isSuccessfulCheck());
        $this->assertFalse(Auth::guard('web')->check());
    }

    /**
     * A failed sign-in is an error on the email field, never a flash. The field
     * is autofocused, so its aria-describedby is what a screen reader reads out,
     * and the message sits next to the form — once, not also in a toast.
     */
    public function test_a_failed_sign_in_is_reported_on_the_email_field(): void
    {
        User::create(['name' => 'Mia', 'email' => 'mia@example.com', 'password' => 'password123']);
        $message = __('frontend.auth.invalid-credentials');

        // One flow through the redirect. A session assertion in between would
        // start the store, and with JSON session serialization the next request
        // then re-marshals the error bag it already holds — into an empty one.
        $page = $this->followingRedirects()
            ->from(route('login'))
            ->post(route('login.submit'), ['email' => 'mia@example.com', 'password' => 'wrong-password'])
            ->assertOk()
            ->assertSee('aria-invalid="true"', false)
            ->assertSee('aria-describedby="email-error"', false)
            ->assertDontSee('data-flash', false);

        $this->assertSame(1, substr_count($page->getContent(), e($message)));
    }

    public function test_a_disabled_account_cannot_log_in(): void
    {
        $user = User::create(['name' => 'X', 'email' => 'x@example.com', 'password' => 'password123']);
        $user->enabled = false;
        $user->save();

        $result = app(AuthService::class)->attemptLogin('x@example.com', 'password123');

        $this->assertFalse($result->isSuccessfulCheck());
        $this->assertSame(__('frontend.auth.account-blocked'), $result->getFirstError());
        $this->assertFalse(Auth::guard('web')->check());
    }

    /**
     * Whether an account is blocked is told only to someone who has just proven
     * it is theirs — a wrong password gets the same answer as for anyone else.
     */
    public function test_a_disabled_account_is_not_revealed_without_its_password(): void
    {
        $user = User::create(['name' => 'X', 'email' => 'x@example.com', 'password' => 'password123']);
        $user->enabled = false;
        $user->save();

        $result = app(AuthService::class)->attemptLogin('x@example.com', 'wrong-password');

        $this->assertSame(__('frontend.auth.invalid-credentials'), $result->getFirstError());
    }

    public function test_register_endpoint_creates_account_and_signs_in(): void
    {
        Queue::fake();

        $response = $this->post(route('register.submit'), [
            'first_name' => 'Cy',
            'last_name' => 'Bergman',
            'email' => 'cy@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertRedirect(route('subjects.index'));
        $this->assertAuthenticated();

        // `name` is a projection of the two parts, kept in sync on save.
        $this->assertDatabaseHas('users', ['email' => 'cy@example.com', 'name' => 'Cy Bergman']);

        // Verification mail is queued, never sent inline — a slow SMTP host must
        // not stand between a new learner and their first layer.
        Queue::assertPushed(SendEmailVerificationEmail::class);
    }

    public function test_registration_rejects_a_password_without_a_number(): void
    {
        $this->post(route('register.submit'), [
            'first_name' => 'Cy',
            'email' => 'cy@example.com',
            'password' => 'passwordonly',
            'password_confirmation' => 'passwordonly',
        ])->assertSessionHasErrors('password');

        $this->assertGuest();
    }

    public function test_the_verification_link_confirms_the_address(): void
    {
        $user = User::factory()->unverified()->create();

        $url = URL::temporarySignedRoute('verification.verify', now()->addHour(), [
            'id' => $user->id,
            'hash' => sha1($user->getEmailForVerification()),
        ]);

        $this->actingAs($user)->get($url)->assertRedirect(route('subjects.index'));
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_a_link_issued_for_another_address_is_rejected(): void
    {
        $user = User::factory()->unverified()->create();

        $url = URL::temporarySignedRoute('verification.verify', now()->addHour(), [
            'id' => $user->id,
            'hash' => sha1('someone-else@example.com'),
        ]);

        $this->actingAs($user)->get($url)->assertRedirect(route('home'));
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_google_login_creates_the_user_and_claims_their_hole(): void
    {
        $hole = $this->guestHole();

        $googleUser = Mockery::mock(\Laravel\Socialite\Contracts\User::class);
        $googleUser->shouldReceive('getEmail')->andReturn('gee@example.com');
        $googleUser->shouldReceive('getName')->andReturn('Gee');
        $googleUser->shouldReceive('getAvatar')->andReturn('https://avatars.example/gee.png');

        $result = app(AuthService::class)->handleGoogleLogin($googleUser, [$hole->id]);

        $this->assertTrue($result->isSuccessfulCheck());

        $user = User::where('email', 'gee@example.com')->firstOrFail();
        $this->assertSame(User::GOOGLE_LOGIN_METHOD, $user->login_method);
        $this->assertSame('https://avatars.example/gee.png', $user->profile_image);
        $this->assertSame($user->id, $hole->fresh()->user_id);
        $this->assertFalse(Auth::guard('web')->check());
    }

    public function test_the_google_callback_signs_the_learner_in(): void
    {
        $googleUser = Mockery::mock(\Laravel\Socialite\Contracts\User::class);
        $googleUser->shouldReceive('getEmail')->andReturn('gee@example.com');
        $googleUser->shouldReceive('getName')->andReturn('Gee');
        $googleUser->shouldReceive('getAvatar')->andReturn(null);

        $provider = Mockery::mock(GoogleProvider::class);
        $provider->shouldReceive('redirectUrl')->andReturnSelf();
        $provider->shouldReceive('user')->andReturn($googleUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $this->get(route('google.callback'))->assertRedirect(route('subjects.index'));

        $this->assertAuthenticatedAs(User::where('email', 'gee@example.com')->firstOrFail());
    }

    public function test_login_is_rate_limited_after_repeated_attempts(): void
    {
        $attempt = fn () => $this->post(route('login.submit'), [
            'email' => 'spam@example.com',
            'password' => 'wrong-password',
        ]);

        for ($i = 0; $i < 5; $i++) {
            $attempt();
        }

        $attempt()->assertStatus(429);
    }

    /** With database sessions, a squatter's open browser sessions end when Google proves the owner. */
    public function test_proving_an_unconfirmed_address_ends_the_squatters_sessions(): void
    {
        config(['session.driver' => 'database']);
        $squatter = User::factory()->unverified()->create(['email' => 'gee@example.com']);
        DB::table('sessions')->insert(['id' => 'squatter-session', 'user_id' => $squatter->id, 'payload' => '', 'last_activity' => time()]);

        $googleUser = Mockery::mock(\Laravel\Socialite\Contracts\User::class);
        $googleUser->shouldReceive('getEmail')->andReturn('gee@example.com');
        $googleUser->shouldReceive('getName')->andReturn('Gee');
        $googleUser->shouldReceive('getAvatar')->andReturn(null);

        app(AuthService::class)->handleGoogleLogin($googleUser);

        $this->assertDatabaseMissing('sessions', ['id' => 'squatter-session']);
        $this->assertNull($squatter->fresh()->password);
    }
}
