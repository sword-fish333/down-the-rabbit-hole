<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\LearningModeResource;
use App\Models\LearningMode;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** The ways of teaching a learner can pick in the composer, in the order the admin set. */
class LearningModeController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return LearningModeResource::collection(LearningMode::query()->enabled()->ordered()->get());
    }
}
