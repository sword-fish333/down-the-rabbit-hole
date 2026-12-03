<?php

namespace App\Services\FrontEnd;

use App\Services\ValidationService;
use DomainException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Laravel\Socialite\Two\User as GoogleUser;
use UnexpectedValueException;

/**
 * Verifies the ID token a native Google sign-in hands an app, so the API can
 * sign a learner in without the browser redirect the web flow uses.
 *
 * An ID token, never an access token: an access token does not say which app it
 * was issued to, so one minted for any other app could sign a learner in here.
 * An ID token is signed by Google and names its audience, and it is accepted
 * only when that audience is this project's own client ID.
 *
 * Checked locally against Google's published keys — cached for as long as Google
 * says they hold — rather than through the tokeninfo endpoint, which Google
 * documents as unfit for production traffic.
 */
class GoogleIdTokenVerifier
{
    private const string KEYS_URL = 'https://www.googleapis.com/oauth2/v3/certs';

    private const string KEYS_CACHE = 'dth:google:id-token-keys';

    /** @var array<int, string> */
    private const array ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    /** Seconds of clock drift tolerated between Google and this server. */
    private const int LEEWAY = 60;

    /**
     * @return ValidationService `user` — the Google account, as a Socialite user — on success;
     *                           422 for a token not to be trusted, 503 while Google is out of reach.
     */
    public function verify(string $idToken): ValidationService
    {
        $validation = new ValidationService;
        $clientId = (string) config('services.google.client_id');

        try {
            $keys = $this->keys();
        } catch (ConnectionException|RequestException $e) {
            // Google's keys out of reach is an outage, not a bad token.
            report($e);

            return $validation->errorEncountered(__('frontend.api.unavailable'), 503);
        }

        try {
            JWT::$leeway = self::LEEWAY;
            $claims = JWT::decode($idToken, JWK::parseKeySet($keys));
        } catch (UnexpectedValueException|DomainException|InvalidArgumentException) {
            // Malformed, forged, expired or signed by an unknown key: all the
            // same refusal, and none of them worth a log line per attempt.
            return $validation->errorEncountered(__('frontend.auth.google-failed'), 422);
        }

        // The signature only proves Google wrote it. These prove it was written
        // for this app, by Google's sign-in, about an address Google confirmed.
        // An empty client ID matches no token, so an unconfigured app refuses all.
        $trusted = $clientId !== ''
            && ($claims->aud ?? null) === $clientId
            && in_array($claims->iss ?? null, self::ISSUERS, true)
            && isset($claims->exp, $claims->sub)
            && filled($claims->email ?? null)
            && ($claims->email_verified ?? false) === true;

        if (! $trusted) {
            return $validation->errorEncountered(__('frontend.auth.google-failed'), 422);
        }

        return $validation->addValidatedItems(['user' => (new GoogleUser)->setRaw((array) $claims)->map([
            'id' => $claims->sub,
            'name' => $claims->name ?? null,
            'email' => $claims->email,
            'avatar' => $claims->picture ?? null,
        ])]);
    }

    /**
     * Google's current signing keys. Google rotates them and says in
     * `Cache-Control` how long each set is good for, so they are cached for
     * exactly that long rather than fetched on every sign-in.
     *
     * @return array<string, mixed>
     */
    private function keys(): array
    {
        $cached = Cache::get(self::KEYS_CACHE);

        if (is_array($cached)) {
            return $cached;
        }

        $response = Http::timeout(10)->get(self::KEYS_URL)->throw();
        $keys = (array) $response->json();

        // Only a usable set is kept: caching a bad one would refuse every Google
        // sign-in for as long as the header said.
        if (! empty($keys['keys'])) {
            preg_match('/max-age=(\d+)/', (string) $response->header('Cache-Control'), $maxAge);
            Cache::put(self::KEYS_CACHE, $keys, (int) ($maxAge[1] ?? 3600));
        }

        return $keys;
    }
}
