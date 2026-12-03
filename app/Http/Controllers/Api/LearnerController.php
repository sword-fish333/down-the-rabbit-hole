<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\LearnerResource;
use App\Http\Resources\StreakResource;
use App\Http\Resources\SubjectResource;
use App\Models\User;
use App\Services\Gamification\LearningRecordService;
use App\Services\Gamification\RankingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * One learner's record as other learners see it. Readable only once they have
 * joined the boards — the same yes, with no second setting to get wrong — or by
 * themselves, which is how they see what joining would publish.
 */
class LearnerController extends Controller
{
    public function __construct(
        private readonly LearningRecordService $records,
        private readonly RankingService $rankings,
    ) {}

    public function show(Request $request, User $user): JsonResponse
    {
        $isSelf = $user->is($request->user());

        // 404 rather than 403: whether an account exists is not public either.
        abort_unless($user->isRanked() || $isSelf, 404, __('frontend.general.not-found'));

        return response()->json(['data' => [
            'learner' => LearnerResource::make($user),
            'is_self' => $isSelf,
            'streak' => $user->streak?->toResource(StreakResource::class),
            'record' => $this->records->for($user),
            'deepest_dive' => $this->records->deepestDive($user)?->toResource(SubjectResource::class),
            'standings' => $this->rankings->standings($user),
            'published' => SubjectResource::collection($this->records->published($user)),
        ]]);
    }
}
