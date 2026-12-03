<?php

namespace App\Http\Controllers\FrontEnd;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Models\User;
use App\Services\FrontEnd\AuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Laravel\Socialite\Facades\Socialite;

/**
 * Web-guard (learner) auth: register, login, logout. Thin — AuthService decides
 * who the learner is; this controller turns that into a session. Mirrors the
 * admin AuthController shape.
 */
class AuthController extends Controller
{
    public function __construct(private readonly AuthService $authService) {}

    public function showRegister(): View|RedirectResponse
    {
        if (Auth::guard('web')->check()) {
            return redirect()->route('home');
        }

        return view('frontend.auth.register');
    }

    public function register(RegisterRequest $request): RedirectResponse
    {
        $registered = $this->authService->register($request->validated(), $this->guestSubjectIds($request));

        $this->startSession($request, $registered->getValidatedItem('user'));

        return redirect()->intended(route('subjects.index'))->with('success', __('frontend.auth.welcome'));
    }

    public function showLogin(): View|RedirectResponse
    {
        if (Auth::guard('web')->check()) {
            return redirect()->route('home');
        }

        return view('frontend.auth.login');
    }

    public function login(LoginRequest $request): RedirectResponse
    {
        $result = $this->authService->attemptLogin(
            $request->validated('email'),
            $request->validated('password'),
            $this->guestSubjectIds($request),
        );

        // On the field, not in a flash: the text-field component ties it to the
        // (autofocused) email input with aria-invalid and aria-describedby, so it
        // is heard where the learner already is and seen next to the form.
        if (! $result->isSuccessfulCheck()) {
            return back()->withErrors(['email' => $result->getFirstError()])->withInput($request->except('password'));
        }

        $this->startSession($request, $result->getValidatedItem('user'), $request->boolean('remember'));

        return redirect()->intended(route('subjects.index'))->with('success', __('frontend.auth.welcome-back'));
    }

    public function oauthRedirect(Request $request): RedirectResponse
    {
        $request->validate(['driver' => 'required|in:google']);

        return Socialite::driver($request->input('driver'))
            ->redirectUrl(route('google.callback'))
            ->redirect();
    }

    public function googleCallback(Request $request): RedirectResponse
    {
        try {
            $googleUser = Socialite::driver('google')
                ->redirectUrl(route('google.callback'))
                ->user();
        } catch (\Throwable $e) {
            fullLog(__('frontend.auth.google-error', ['error' => $e->getMessage()]));

            return redirect()->route('login')->with('error', __('frontend.auth.google-failed'));
        }

        $result = $this->authService->handleGoogleLogin($googleUser, $this->guestSubjectIds($request));

        if (! $result->isSuccessfulCheck()) {
            return redirect()->route('login')->with('error', $result->getFirstError());
        }

        $this->startSession($request, $result->getValidatedItem('user'));

        return redirect()->intended(route('subjects.index'))->with('success', __('frontend.auth.welcome'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home')->with('success', __('frontend.auth.signed-out'));
    }

    /**
     * Sign the learner into this browser. Their guest subjects were claimed by
     * the service, so the session stops tracking them, and the session id is
     * renewed so one issued before sign-in cannot be replayed after it.
     */
    private function startSession(Request $request, User $user, bool $remember = false): void
    {
        Auth::guard('web')->login($user, $remember);

        $request->session()->forget(ChatController::GUEST_KEY);
        $request->session()->regenerate();
    }

    /**
     * @return array<int, int>
     */
    private function guestSubjectIds(Request $request): array
    {
        return $request->session()->get(ChatController::GUEST_KEY, []);
    }
}
