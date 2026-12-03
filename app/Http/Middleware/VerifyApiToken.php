<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The gate in front of the whole API: every /api request carries the app's
 * shared secret in the `Dth-Token` header.
 *
 * It proves the call comes from one of our own clients, not who the learner
 * is — that is the Sanctum bearer token's job, checked after this one. It is
 * prepended to the `api` group (bootstrap/app.php), so it runs before rate
 * limiting and route-model binding: a caller without the secret spends nobody's
 * quota and learns nothing about which records exist.
 *
 * Fails closed. An unset secret switches the API off (503) rather than opening
 * it to anyone who finds the URL.
 */
class VerifyApiToken
{
    public const string HEADER = 'Dth-Token';

    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) config('platform.api.token');

        abort_if($token === '', Response::HTTP_SERVICE_UNAVAILABLE, __('frontend.api.unavailable'));

        // hash_equals, not ===: a length- or prefix-dependent comparison leaks the
        // secret a byte at a time, and this one ships inside the app binaries.
        abort_unless(
            hash_equals($token, (string) $request->header(self::HEADER)),
            Response::HTTP_UNAUTHORIZED,
            __('frontend.api.invalid-token'),
        );

        return $next($request);
    }
}
