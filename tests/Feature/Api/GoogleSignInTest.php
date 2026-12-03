<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CallsApi;
use Tests\TestCase;

/**
 * A native Google sign-in hands the app an ID token. It is accepted only when
 * Google signed it, for this project's client ID, about an address Google has
 * confirmed — anything less, and a token minted for another app would sign a
 * learner in here.
 *
 * Signed locally with a throwaway key whose public half stands in for Google's
 * published set, so no test reaches Google.
 */
class GoogleSignInTest extends TestCase
{
    use CallsApi, RefreshDatabase;

    private const string CLIENT_ID = 'our-web-client.apps.googleusercontent.com';

    private const string KEYS_URL = 'https://www.googleapis.com/oauth2/v3/certs';

    private const string KID = 'test-key';

    private OpenSSLAsymmetricKey $key;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpApi();
        config(['services.google.client_id' => self::CLIENT_ID]);

        $this->key = $this->rsaKey();
        $public = openssl_pkey_get_details($this->key)['rsa'];

        Http::preventStrayRequests();
        Http::fake([self::KEYS_URL => Http::response(['keys' => [[
            'kty' => 'RSA',
            'alg' => 'RS256',
            'use' => 'sig',
            'kid' => self::KID,
            'n' => JWT::urlsafeB64Encode($public['n']),
            'e' => JWT::urlsafeB64Encode($public['e']),
        ]]], 200, ['Cache-Control' => 'public, max-age=3600'])]);
    }

    public function test_a_valid_id_token_signs_the_learner_up_and_in(): void
    {
        $this->postJson(route('api.google'), ['id_token' => $this->idToken(), 'device_name' => 'Pixel'])
            ->assertOk()
            ->assertJsonPath('data.email', 'gee@example.com')
            ->assertJsonPath('data.email_verified', true)
            ->assertJsonPath('data.has_password', false)
            ->assertJsonStructure(['token']);

        $user = User::where('email', 'gee@example.com')->firstOrFail();
        $this->assertSame(User::GOOGLE_LOGIN_METHOD, $user->login_method);
        $this->assertSame('https://avatars.example/gee.png', $user->profile_image);
        $this->assertSame(['Pixel'], $user->tokens()->pluck('name')->all());
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function untrustedClaims(): array
    {
        return [
            'issued to another app' => [['aud' => 'someone-else.apps.googleusercontent.com']],
            'not issued by Google' => [['iss' => 'https://evil.example']],
            'address not confirmed' => [['email_verified' => false]],
            'expired' => [['iat' => time() - 7200, 'exp' => time() - 3600]],
            'no expiry at all' => [['exp' => null]],
        ];
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    #[DataProvider('untrustedClaims')]
    public function test_a_token_google_did_not_vouch_for_here_is_refused(array $claims): void
    {
        $this->postJson(route('api.google'), ['id_token' => $this->idToken($claims), 'device_name' => 'Pixel'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['id_token' => __('frontend.auth.google-failed')]);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_a_token_signed_by_any_other_key_is_refused(): void
    {
        $this->postJson(route('api.google'), ['id_token' => $this->idToken(key: $this->rsaKey()), 'device_name' => 'Pixel'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('id_token');

        $this->assertDatabaseCount('users', 0);
    }

    public function test_an_unconfigured_client_id_refuses_every_token(): void
    {
        config(['services.google.client_id' => null]);

        $this->postJson(route('api.google'), ['id_token' => $this->idToken(), 'device_name' => 'Pixel'])
            ->assertUnprocessable();
    }

    public function test_a_blocked_account_gets_no_token(): void
    {
        User::factory()->create(['email' => 'gee@example.com', 'enabled' => false]);

        $this->postJson(route('api.google'), ['id_token' => $this->idToken(), 'device_name' => 'Pixel'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['id_token' => __('frontend.auth.account-blocked')]);
    }

    /** Google says how long its keys hold; they are fetched once in that window, not per sign-in. */
    public function test_googles_keys_are_fetched_once_and_cached(): void
    {
        $this->postJson(route('api.google'), ['id_token' => $this->idToken(), 'device_name' => 'Pixel'])->assertOk();
        $this->postJson(route('api.google'), ['id_token' => $this->idToken(), 'device_name' => 'Laptop'])->assertOk();

        Http::assertSentCount(1);
    }

    /**
     * @param  array<string, mixed>  $claims  A null value drops the claim.
     */
    private function idToken(array $claims = [], ?OpenSSLAsymmetricKey $key = null): string
    {
        $payload = array_filter([
            'iss' => 'https://accounts.google.com',
            'aud' => self::CLIENT_ID,
            'sub' => '1234567890',
            'email' => 'gee@example.com',
            'email_verified' => true,
            'name' => 'Gee Whiz',
            'picture' => 'https://avatars.example/gee.png',
            'iat' => time(),
            'exp' => time() + 3600,
            ...$claims,
        ], fn (mixed $value) => $value !== null);

        return JWT::encode($payload, $key ?? $this->key, 'RS256', self::KID);
    }

    private function rsaKey(): OpenSSLAsymmetricKey
    {
        return openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    }

    /** Google out of reach is an outage the app should retry, not a token it should give up on. */
    public function test_googles_keys_out_of_reach_is_an_outage_not_a_refusal(): void
    {
        // A fresh client: Http::fake keeps the first stub registered for a URL.
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([self::KEYS_URL => Http::response('down', 500)]);

        $this->postJson(route('api.google'), ['id_token' => $this->idToken(), 'device_name' => 'Pixel'])
            ->assertServiceUnavailable();

        $this->assertDatabaseCount('users', 0);
    }

    /**
     * Anyone can register an address they do not own and wait. Once Google
     * proves who owns it, the squatter's password and tokens open nothing.
     */
    public function test_an_unconfirmed_account_stops_opening_for_whoever_registered_it(): void
    {
        $squatter = User::factory()->unverified()->create(['email' => 'gee@example.com']);
        $squatterToken = $squatter->createToken('squatter')->plainTextToken;

        $this->postJson(route('api.google'), ['id_token' => $this->idToken(), 'device_name' => 'Pixel'])->assertOk();

        $owner = $squatter->fresh();
        $this->assertNull($owner->password);
        $this->assertTrue($owner->hasVerifiedEmail());
        $this->assertSame(['Pixel'], $owner->tokens()->pluck('name')->all());

        $this->nextRequest()->withToken($squatterToken)->getJson(route('api.profile.show'))->assertUnauthorized();
        $this->nextRequest()->withoutToken()
            ->postJson(route('api.login'), ['email' => 'gee@example.com', 'password' => 'password', 'device_name' => 'x'])
            ->assertUnprocessable();
    }

    /** A confirmed address was already proven by its owner: their password stays. */
    public function test_a_confirmed_account_keeps_its_password(): void
    {
        $user = User::factory()->create(['email' => 'gee@example.com']);

        $this->postJson(route('api.google'), ['id_token' => $this->idToken(), 'device_name' => 'Pixel'])->assertOk();

        $this->assertNotNull($user->fresh()->password);
    }
}
