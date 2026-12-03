<?php

namespace App\Services\FrontEnd;

use App\Jobs\SendEmailVerificationEmail;
use App\Models\Conversation;
use App\Models\User;
use App\Services\ValidationService;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\User as SocialiteUser;

/**
 * Learner authentication. HTTP-free: it decides which learner a request belongs
 * to and leaves *how* they stay signed in to the caller — a session cookie on
 * the web, a Sanctum token on the API. The web passes in the guest-subject ids
 * its session holds; every caller maps the returned {@see ValidationService}.
 */
class AuthService
{
    /**
     * Register a learner, claim any subjects they started as a guest, and queue
     * the verification email.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, int>  $guestSubjectIds
     */
    public function register(array $data, array $guestSubjectIds = []): ValidationService
    {
        $validation = new ValidationService;

        $user = User::create([
            'first_name' => $data['first_name'] ?? null,
            'last_name' => $data['last_name'] ?? null,
            'name' => $data['name'] ?? null,
            'email' => $data['email'],
            'password' => $data['password'],
            // The language they signed up in is the language they want — carry it
            // onto the account so it survives a new browser.
            'locale' => app()->getLocale(),
            'login_method' => User::AUTH_LOGIN_METHOD,
        ]);

        $this->claimGuestSubjects($user, $guestSubjectIds);

        SendEmailVerificationEmail::dispatch($user->id, app()->getLocale());

        return $validation->addValidatedItems(['user' => $user]);
    }

    /**
     * The learner these credentials belong to, checked without signing anyone
     * in. The password is checked first, so whether an account is blocked is
     * only ever told to someone who has just proven it is theirs.
     *
     * @param  array<int, int>  $guestSubjectIds
     */
    public function attemptLogin(string $email, string $password, array $guestSubjectIds = []): ValidationService
    {
        $validation = new ValidationService;

        /** @var SessionGuard $guard */
        $guard = Auth::guard('web');

        // once(): validated for this request only — no session, no cookie — with
        // the same timing guard and password rehash a full sign-in gets.
        if (! $guard->once(compact('email', 'password'))) {
            return $validation->errorEncountered(__('frontend.auth.invalid-credentials'));
        }

        /** @var User $user */
        $user = $guard->user();

        if (! $user->isEnabled()) {
            $guard->forgetUser();

            return $validation->errorEncountered(__('frontend.auth.account-blocked'));
        }

        $user->update(['login_method' => User::AUTH_LOGIN_METHOD]);

        $this->claimGuestSubjects($user, $guestSubjectIds);

        return $validation->addValidatedItems(['user' => $user]);
    }

    /**
     * Sign in (or register, first time) a learner via Google, then claim their
     * guest subjects. Unlike the admin side, a Google account auto-creates a user —
     * and Google has already verified the address, so no verification mail.
     *
     * @param  array<int, int>  $guestSubjectIds
     */
    public function handleGoogleLogin(SocialiteUser $googleUser, array $guestSubjectIds = []): ValidationService
    {
        $validation = new ValidationService;

        $existing = User::where('email', $googleUser->getEmail())->first();

        if ($existing && ! $existing->enabled) {
            return $validation->errorEncountered(__('frontend.auth.account-blocked'));
        }

        if ($existing && ! $existing->hasVerifiedEmail()) {
            $this->revokeUnprovenAccess($existing);
        }

        [$firstName, $lastName] = $this->splitName($googleUser->getName() ?: '');

        $user = User::updateOrCreate(
            ['email' => $googleUser->getEmail()],
            [
                'first_name' => $existing?->first_name ?: $firstName,
                'last_name' => $existing?->last_name ?: $lastName,
                'name' => $existing?->name ?: ($googleUser->getName() ?: Str::before($googleUser->getEmail(), '@')),
                'login_method' => User::GOOGLE_LOGIN_METHOD,
                'locale' => $existing?->locale ?: app()->getLocale(),
                'profile_image' => $existing?->profile_image ?: $googleUser->getAvatar(),
            ],
        );

        if (! $user->hasVerifiedEmail()) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        $this->claimGuestSubjects($user, $guestSubjectIds);

        return $validation->addValidatedItems(['user' => $user]);
    }

    /**
     * Queue the confirmation email again, in the language the learner is
     * reading. False when there is nothing to confirm — the address already is.
     */
    public function resendVerification(User $user): bool
    {
        if ($user->hasVerifiedEmail()) {
            return false;
        }

        SendEmailVerificationEmail::dispatch($user->id, app()->getLocale());

        return true;
    }

    /**
     * An account whose address nobody ever confirmed was only someone's claim
     * to it — possibly not the owner's: anyone can register an address they do
     * not hold and wait. Google has just proven who owns it, so nothing that
     * claim set up keeps opening the account: not its password, not a remembered
     * browser, not an app token, not an open session.
     */
    private function revokeUnprovenAccess(User $user): void
    {
        $user->forceFill(['password' => null, 'remember_token' => Str::random(60)])->save();
        $user->tokens()->delete();

        // Only the database driver can find a learner's sessions; elsewhere they
        // run out with SESSION_LIFETIME.
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))
                ->table(config('session.table'))
                ->where('user_id', $user->id)
                ->delete();
        }
    }

    /**
     * Re-parent the visitor's anonymous subjects onto their account. Only unowned
     * subjects the visitor actually started this session are claimed.
     *
     * @param  array<int, int>  $guestSubjectIds
     */
    private function claimGuestSubjects(User $user, array $guestSubjectIds): void
    {
        if (! $guestSubjectIds) {
            return;
        }

        Conversation::whereIn('id', $guestSubjectIds)
            ->whereNull('user_id')
            ->update(['user_id' => $user->id]);
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name), 2) ?: [];

        return [$parts[0] ?? null, $parts[1] ?? null];
    }
}
