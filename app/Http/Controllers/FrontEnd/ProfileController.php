<?php

namespace App\Http\Controllers\FrontEnd;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateAvatarRequest;
use App\Http\Requests\UpdatePasswordRequest;
use App\Http\Requests\UpdateProfileRequest;
use App\Services\FrontEnd\ProfileService;
use App\Services\Gamification\LearningRecordService;
use App\Services\Gamification\RankingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The learner's own account: details, password, avatar — plus the learning
 * record that makes the page worth visiting (mastery, descent, subjects).
 *
 * Each form reopens its own tab after a redirect: on success through the flash
 * below, on a validation error because the page opens the tab holding it.
 */
class ProfileController extends Controller
{
    public function __construct(
        private readonly LearningRecordService $records,
        private readonly RankingService $rankings,
        private readonly ProfileService $profiles,
    ) {}

    public function index(): View
    {
        $user = auth()->user();

        return view('frontend.profile.index', [
            'user' => $user,
            'streak' => $user->streak,
            'record' => $this->records->for($user),
            // The one stat worth quoting out loud: "7 layers deep on Stoicism".
            'deepestDive' => $this->records->deepestDive($user),
            // Where they stand, whether or not they have joined the boards —
            // for someone who has not, this is the invitation.
            'standings' => $this->rankings->standings($user),
            'participants' => $this->rankings->participants(),
        ]);
    }

    /**
     * Join or leave the boards. The same switch publishes the learning record,
     * so there is one decision to make and one promise attached to it.
     */
    public function updateRanking(Request $request): RedirectResponse
    {
        session()->flash('active_profile_tab', 'record');

        $ranked = $request->boolean('ranked');

        $this->profiles->setRanked($request->user(), $ranked);

        return back()->with('success', __('frontend.rankings.'.($ranked ? 'joined' : 'left')));
    }

    public function updateProfile(UpdateProfileRequest $request): RedirectResponse
    {
        session()->flash('active_profile_tab', 'profile');

        $this->profiles->updateDetails($request->user(), $request->validated());

        return back()->with('success', __('frontend.profile.updated'));
    }

    public function updatePassword(UpdatePasswordRequest $request): RedirectResponse
    {
        session()->flash('active_profile_tab', 'password');

        $this->profiles->changePassword($request->user(), $request->validated('password'));

        return back()->with('success', __('frontend.profile.password-updated'));
    }

    public function updateAvatar(UpdateAvatarRequest $request): RedirectResponse
    {
        session()->flash('active_profile_tab', 'profile');

        return $this->profiles->replaceAvatar($request->user(), $request->file('profile_img'))
            ? back()->with('success', __('frontend.profile.avatar-updated'))
            : back()->with('error', __('frontend.profile.error'));
    }
}
