<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

#[Fillable([
    'first_name',
    'last_name',
    'name',
    'email',
    'password',
    'phone',
    'locale',
    'preferred_approach',
    'ranked',
    // Blocking a learner is an admin action performed through update(), so it
    // has to be assignable — without it the console silently changed nothing.
    'enabled',
    'salutation',
    'login_method',
    'profile_image',
])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    const array LOGIN_METHODS = ['auth', 'sanctum', 'google', 'facebook'];

    public const string AUTH_LOGIN_METHOD = 'auth';

    public const string GOOGLE_LOGIN_METHOD = 'google';

    public const string IMAGES_DIRECTORY = 'users';

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function xpEvents(): HasMany
    {
        return $this->hasMany(XpEvent::class);
    }

    public function streak(): HasOne
    {
        return $this->hasOne(Streak::class);
    }

    /**
     * Display name assembled from the parts. Kept in sync on save so the rest of
     * the app (avatars, greetings, mail) can keep reading a single `name`.
     */
    public function fullName(): string
    {
        $assembled = trim(implode(' ', array_filter([$this->first_name, $this->last_name])));

        return $assembled ?: (string) ($this->name ?: Str::before((string) $this->email, '@'));
    }

    /**
     * Resolved avatar URL, or null when the learner has no picture (caller renders initials).
     * External (http) avatars — e.g. from Google — are passed through untouched.
     */
    public function profileImageUrl(): ?string
    {
        if (! $this->profile_image) {
            return null;
        }

        return str_starts_with($this->profile_image, 'http')
            ? $this->profile_image
            : Storage::disk('public')->url(self::IMAGES_DIRECTORY.'/'.$this->profile_image);
    }

    /**
     * Up to two uppercase initials for the avatar fallback.
     */
    public function initials(): string
    {
        return Str::of($this->fullName())
            ->trim()
            ->explode(' ')
            ->take(2)
            ->map(fn (string $part) => Str::upper(Str::substr($part, 0, 1)))
            ->implode('');
    }

    public function isEnabled(): bool
    {
        return (bool) $this->enabled;
    }

    /**
     * Standing on the boards is opt-in, and it is the same yes that makes this
     * learner's record readable by other learners — one switch, one promise.
     */
    public function isRanked(): bool
    {
        return (bool) $this->ranked && $this->isEnabled();
    }

    /**
     * How this learner's next subject should open. Null until they have chosen
     * once, which is what lets the product default stay the product default.
     */
    public function preferredApproach(): string
    {
        return in_array($this->preferred_approach, Conversation::APPROACHES, true)
            ? $this->preferred_approach
            : Conversation::APPROACH_GUIDED;
    }

    protected static function booted(): void
    {
        // `name` is a projection of first/last — never let the two drift apart.
        static::saving(function (self $user) {
            if ($user->first_name || $user->last_name) {
                $user->name = trim(implode(' ', array_filter([$user->first_name, $user->last_name])));
            }
        });

        // Everything else a learner owns leaves with them through a foreign key;
        // API tokens are polymorphic and have none.
        static::deleting(fn (self $user) => $user->tokens()->delete());
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'enabled' => 'boolean',
            'ranked' => 'boolean',
            'xp' => 'integer',
        ];
    }
}
