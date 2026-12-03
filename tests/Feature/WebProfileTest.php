<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * The profile page's rules — shared with the API, so these pin the web half:
 * which tab a form comes back to, what a password change asks for, and what it
 * signs out.
 */
class WebProfileTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A form that fails validation never reaches its controller, so it cannot
     * flash its tab — the page opens the tab whose fields hold the errors.
     */
    public function test_a_wrong_current_password_is_reported_on_its_field_in_its_tab(): void
    {
        $user = User::factory()->create();

        $page = $this->actingAs($user)
            ->followingRedirects()
            ->from(route('profile.index'))
            ->post(route('profile.update-password'), [
                'current_password' => 'not-it',
                'password' => 'new-password1',
                'password_confirmation' => 'new-password1',
            ])
            ->assertOk()
            ->assertSee(__('validation.current_password'));

        $this->assertMatchesRegularExpression('/id="tab-password"[^>]*aria-selected="true"/', $page->getContent());
        $this->assertTrue(password_verify('password', $user->fresh()->password));
    }

    /** An account opened with Google has no password yet — the form does not ask for one. */
    public function test_a_google_account_sets_its_first_password_without_a_current_one(): void
    {
        $user = User::factory()->create(['password' => null]);

        $this->actingAs($user)->get(route('profile.index'))
            ->assertOk()
            ->assertDontSee('name="current_password"', false);

        $this->post(route('profile.update-password'), [
            'password' => 'new-password1',
            'password_confirmation' => 'new-password1',
        ])->assertSessionHasNoErrors()->assertSessionHas('active_profile_tab', 'password');

        $this->assertTrue(password_verify('new-password1', $user->fresh()->password));
    }

    /** Tokens never expire on their own, so a new password is how a lost phone gets signed out. */
    public function test_a_new_password_signs_the_apps_out(): void
    {
        $user = User::factory()->create();
        $user->createToken('phone');

        $this->actingAs($user)->post(route('profile.update-password'), [
            'current_password' => 'password',
            'password' => 'new-password1',
            'password_confirmation' => 'new-password1',
        ])->assertSessionHasNoErrors();

        $this->assertSame(0, PersonalAccessToken::count());
    }

    /** The descent count shows only while it is alive — never a stale count a week after it broke. */
    public function test_a_broken_descent_is_not_shown_as_running(): void
    {
        $user = User::factory()->create();
        $streak = $user->streak()->create(['current_count' => 12, 'longest_count' => 12, 'last_activity_date' => today()->subDays(3)]);
        $running = trans_choice('frontend.navbar.descent-days', 12, ['count' => 12]);

        $this->actingAs($user)->get(route('profile.index'))->assertOk()->assertDontSee($running);

        $streak->update(['last_activity_date' => today()->subDay()]);

        $this->actingAs($user->fresh())->get(route('profile.index'))->assertOk()->assertSee($running);
    }
}
