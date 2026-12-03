<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SetLocale;
use App\Http\Requests\UpdateAvatarRequest;
use App\Http\Requests\UpdatePasswordRequest;
use App\Http\Requests\UpdateProfileRequest;
use App\Http\Resources\StreakResource;
use App\Http\Resources\SubjectResource;
use App\Http\Resources\UserResource;
use App\Services\FrontEnd\ProfileService;
use App\Services\Gamification\LearningRecordService;
use App\Services\Gamification\RankingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * The learner's own account over the API — the profile page's data and the
 * same four changes it allows, plus the language the web switches with a link.
 */
class ProfileController extends Controller
{
    public function __construct(
        private readonly ProfileService $profiles,
        private readonly LearningRecordService $records,
        private readonly RankingService $rankings,
    ) {}

    /** The account, and the learning record that makes a profile worth opening. */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => [
            'user' => UserResource::make($user),
            'streak' => $user->streak?->toResource(StreakResource::class),
            'record' => $this->records->for($user),
            'deepest_dive' => $this->records->deepestDive($user)?->toResource(SubjectResource::class),
            // Where they stand whether or not they have joined the boards — for
            // someone who has not, this is the invitation.
            'standings' => $this->rankings->standings($user),
            'participants' => $this->rankings->participants(),
        ]]);
    }

    public function update(UpdateProfileRequest $request): UserResource
    {
        $this->profiles->updateDetails($request->user(), $request->validated());

        return UserResource::make($request->user());
    }

    /** Every other device is signed out; this one keeps its token. */
    public function updatePassword(UpdatePasswordRequest $request): Response
    {
        $this->profiles->changePassword($request->user(), $request->validated('password'));

        return response()->noContent();
    }

    public function updateAvatar(UpdateAvatarRequest $request): UserResource
    {
        abort_unless(
            $this->profiles->replaceAvatar($request->user(), $request->file('profile_img')),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            __('frontend.profile.error'),
        );

        return UserResource::make($request->user());
    }

    /** Join or leave the boards — the same switch publishes the learning record. */
    public function updateRanking(Request $request): UserResource
    {
        $request->validate(['ranked' => 'required|boolean']);

        $this->profiles->setRanked($request->user(), $request->boolean('ranked'));

        return UserResource::make($request->user());
    }

    /**
     * The account's language, which the web changes from its switcher. It is
     * the language of its answers, and of each subject opened from now on.
     */
    public function updateLocale(Request $request): UserResource
    {
        $request->user()->update($request->validate([
            'locale' => ['required', Rule::in(SetLocale::codes())],
        ]));

        return UserResource::make($request->user());
    }
}
