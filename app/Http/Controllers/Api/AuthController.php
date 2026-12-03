<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GoogleLoginRequest;
use App\Http\Requests\Api\LoginRequest;
use App\Http\Requests\Api\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\FrontEnd\AuthService;
use App\Services\FrontEnd\GoogleIdTokenVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Learner auth for the apps — Sanctum's mobile flow. Credentials, or a Google ID
 * token, are exchanged for a bearer token named after the device; signing out
 * revokes that one token, so the learner's other devices stay signed in.
 *
 * The rules are the web's: AuthService decides who the learner is, and this
 * turns the answer into a token where the web would start a session.
 */
class AuthController extends Controller
{
    public function __construct(private readonly AuthService $auth) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        $user = $this->auth->register($request->validated())->getValidatedItem('user');

        return $this->issueToken($user, $request->validated('device_name'), Response::HTTP_CREATED);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $result = $this->auth->attemptLogin($request->validated('email'), $request->validated('password'));

        // A refusal is an error on the field, as on the web and in Sanctum's
        // documented mobile flow.
        if (! $result->isSuccessfulCheck()) {
            throw ValidationException::withMessages(['email' => $result->getFirstError()]);
        }

        return $this->issueToken($result->getValidatedItem('user'), $request->validated('device_name'));
    }

    /** Sign in — or up, the first time — with the ID token of a native Google sign-in. */
    public function google(GoogleLoginRequest $request, GoogleIdTokenVerifier $verifier): JsonResponse
    {
        $verified = $verifier->verify($request->validated('id_token'));

        $result = $verified->isSuccessfulCheck()
            ? $this->auth->handleGoogleLogin($verified->getValidatedItem('user'))
            : $verified;

        if (! $result->isSuccessfulCheck()) {
            // An outage keeps its own status; a refusal is an error on the field.
            if ($result->status() >= Response::HTTP_INTERNAL_SERVER_ERROR) {
                $result->orAbort();
            }

            throw ValidationException::withMessages(['id_token' => $result->getFirstError()]);
        }

        return $this->issueToken($result->getValidatedItem('user'), $request->validated('device_name'));
    }

    /** Revoke the token this request came with — this device signs out, the others stay in. */
    public function logout(Request $request): Response
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }

    /** Send the confirmation email again: 202 when queued, 204 when already confirmed. */
    public function resendVerification(Request $request): Response
    {
        return $this->auth->resendVerification($request->user())
            ? response()->noContent(Response::HTTP_ACCEPTED)
            : response()->noContent();
    }

    /**
     * A new token for this device, with the learner it belongs to. The plain
     * text is in this response only — Sanctum stores nothing but its hash.
     */
    private function issueToken(User $user, string $device, int $status = Response::HTTP_OK): JsonResponse
    {
        return UserResource::make($user)
            ->additional(['token' => $user->createToken($device)->plainTextToken])
            ->response()
            ->setStatusCode($status);
    }
}
