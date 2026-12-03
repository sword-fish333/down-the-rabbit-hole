<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\XpEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Support\CallsApi;
use Tests\TestCase;

/**
 * The learner's own account over the API: the profile page's data and its
 * changes, under the profile page's rules.
 */
class ProfileTest extends TestCase
{
    use CallsApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpApi();
    }

    public function test_the_profile_carries_the_account_and_the_learning_record(): void
    {
        [$user, $token] = $this->learner();

        $this->withToken($token)->getJson(route('api.profile.show'))
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.email', $user->email)
            ->assertJsonPath('data.streak', null)
            ->assertJsonPath('data.deepest_dive', null)
            ->assertJsonStructure(['data' => ['record' => ['xp', 'subjects', 'layers', 'mastered', 'deepest'], 'standings', 'participants']]);
    }

    /** A broken descent reads 0, never the count the table keeps until the next cleared layer. */
    public function test_a_broken_descent_is_not_reported_as_running(): void
    {
        [$user, $token] = $this->learner();
        $user->streak()->create(['current_count' => 12, 'longest_count' => 12, 'last_activity_date' => today()->subDays(3)]);

        $this->withToken($token)->getJson(route('api.profile.show'))
            ->assertJsonPath('data.streak.days', 0)
            ->assertJsonPath('data.streak.longest', 12);

        $user->streak->update(['last_activity_date' => today()->subDay()]);

        $this->nextRequest()->withToken($token)->getJson(route('api.profile.show'))->assertJsonPath('data.streak.days', 12);
    }

    public function test_changing_the_address_unconfirms_it(): void
    {
        [$user, $token] = $this->learner();

        $this->withToken($token)->putJson(route('api.profile.update'), [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.com',
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Ada Lovelace')
            ->assertJsonPath('data.email_verified', false);

        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_an_address_already_taken_is_refused(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);
        [, $token] = $this->learner();

        $this->withToken($token)->putJson(route('api.profile.update'), ['first_name' => 'Ada', 'email' => 'taken@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_a_wrong_current_password_is_an_error_on_its_field(): void
    {
        [, $token] = $this->learner();

        $this->withToken($token)->putJson(route('api.profile.password'), [
            'current_password' => 'not-it',
            'password' => 'new-password1',
            'password_confirmation' => 'new-password1',
        ])->assertUnprocessable()->assertJsonValidationErrors('current_password');
    }

    /** A password change signs every other device out — the remedy for a lost phone. */
    public function test_a_new_password_revokes_every_other_device(): void
    {
        [$user, $phone] = $this->learner();
        $laptop = $user->createToken('laptop')->plainTextToken;

        $this->withToken($phone)->putJson(route('api.profile.password'), [
            'current_password' => 'password',
            'password' => 'new-password1',
            'password_confirmation' => 'new-password1',
        ])->assertNoContent();

        $this->assertSame(['test-device'], $user->tokens()->pluck('name')->all());
        $this->nextRequest()->withToken($phone)->getJson(route('api.profile.show'))->assertOk();
        $this->nextRequest()->withToken($laptop)->getJson(route('api.profile.show'))->assertUnauthorized();
    }

    /** An account opened with Google has no password to confirm, so it sets its first one. */
    public function test_a_google_account_sets_its_first_password_without_a_current_one(): void
    {
        [$user, $token] = $this->learner(['password' => null]);

        $this->withToken($token)->putJson(route('api.profile.password'), [
            'password' => 'new-password1',
            'password_confirmation' => 'new-password1',
        ])->assertNoContent();

        $this->assertNotNull($user->fresh()->password);
    }

    public function test_a_new_avatar_replaces_the_old_file(): void
    {
        Storage::fake('public');
        [$user, $token] = $this->learner(['profile_image' => 'old.png']);
        Storage::disk('public')->put(User::IMAGES_DIRECTORY.'/old.png', 'x');

        $response = $this->withToken($token)
            ->post(route('api.profile.avatar'), ['profile_img' => UploadedFile::fake()->image('me.jpg')], ['Accept' => 'application/json'])
            ->assertOk();

        $stored = $user->fresh()->profile_image;
        Storage::disk('public')->assertExists(User::IMAGES_DIRECTORY.'/'.$stored);
        Storage::disk('public')->assertMissing(User::IMAGES_DIRECTORY.'/old.png');
        $this->assertStringEndsWith($stored, $response->json('data.avatar_url'));
    }

    public function test_an_avatar_must_be_a_raster_image(): void
    {
        Storage::fake('public');
        [, $token] = $this->learner();

        $this->withToken($token)
            ->post(route('api.profile.avatar'), ['profile_img' => UploadedFile::fake()->create('me.svg', 4, 'image/svg+xml')], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('profile_img');
    }

    /** Joining shows up on the boards at once — they are cached, and joining flushes them. */
    public function test_joining_the_boards_is_one_switch_and_shows_at_once(): void
    {
        [$user, $token] = $this->learner();
        $user->xpEvents()->create(['type' => XpEvent::TYPE_LAYER_COMPLETED, 'amount' => 50, 'depth' => 0]);

        $this->withToken($token)->getJson(route('api.rankings.index'))->assertJsonCount(0, 'data.rows');

        $this->putJson(route('api.profile.ranking'), ['ranked' => true])
            ->assertOk()
            ->assertJsonPath('data.ranked', true);

        $this->nextRequest()->withToken($token)->getJson(route('api.rankings.index'))
            ->assertJsonCount(1, 'data.rows')
            ->assertJsonPath('data.rows.0.learner.id', $user->id);
    }

    public function test_the_account_language_is_the_language_of_the_answers(): void
    {
        [$user, $token] = $this->learner();

        $this->withToken($token)->putJson(route('api.profile.locale'), ['locale' => 'ro'])
            ->assertOk()
            ->assertJsonPath('data.locale', 'ro');

        // The account's language wins over the device's.
        $this->nextRequest()->withToken($token)
            ->putJson(route('api.profile.update'), [], ['Accept-Language' => 'en'])
            ->assertJsonPath('errors.first_name.0', __('validation.required', ['attribute' => 'prenume'], 'ro'));

        $this->withToken($token)->putJson(route('api.profile.locale'), ['locale' => 'klingon'])
            ->assertUnprocessable();
        $this->assertSame('ro', $user->fresh()->locale);
    }

    public function test_the_profile_is_for_signed_in_learners_only(): void
    {
        $this->getJson(route('api.profile.show'))->assertUnauthorized();
        $this->assertSame(0, PersonalAccessToken::count());
    }
}
