<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\RankingRequest;
use App\Http\Resources\LearnerResource;
use App\Services\Gamification\RankingService;
use Illuminate\Http\JsonResponse;

/**
 * The boards over the API: six measures, three windows, ranked from the ledger.
 * Every row names a learner who chose to stand on them, and only by name.
 */
class RankingController extends Controller
{
    public function __construct(private readonly RankingService $rankings) {}

    public function index(RankingRequest $request): JsonResponse
    {
        $board = $request->validated('board') ?? RankingService::BOARD_XP;
        $period = $request->validated('period') ?? RankingService::PERIOD_ALL;

        return response()->json(['data' => [
            'board' => $board,
            'period' => $period,
            'rows' => $this->rankings->board($board, $period)->map(fn (array $row) => [
                'rank' => $row['rank'],
                'value' => $row['value'],
                'learner' => LearnerResource::make($row['user']),
            ]),
            // Their own line, always — on the board or nowhere near it.
            'standing' => $this->rankings->standing($request->user(), $board, $period),
            'participants' => $this->rankings->participants(),
        ]]);
    }
}
