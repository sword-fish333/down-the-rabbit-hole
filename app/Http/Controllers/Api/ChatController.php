<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ApproachRequest;
use App\Http\Requests\CheckpointRequest;
use App\Http\Requests\DescendRequest;
use App\Http\Resources\CheckpointAttemptResource;
use App\Http\Resources\ConceptResource;
use App\Http\Resources\MessageResource;
use App\Http\Resources\SubjectResource;
use App\Models\Conversation;
use App\Models\LearningMode;
use App\Services\Chat\ChatStreamingService;
use App\Services\Chat\DescentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The descent over the API, on the workspace's two transports: a teaching turn
 * streams over SSE (`stage` / `token` / `done` / `error`), a graded proof
 * answers as JSON.
 *
 * Learners only — a guest's subjects live in a browser session the API does not
 * have. Who may touch a subject is ConversationPolicy's call (the routes' `can`
 * middleware); every rule of the descent is DescentService's.
 */
class ChatController extends Controller
{
    public function __construct(
        private readonly DescentService $descent,
        private readonly ChatStreamingService $streaming,
    ) {}

    /**
     * Open a subject from what the learner typed — a subject or a link to study.
     * The client streams its first turn next.
     */
    public function store(DescendRequest $request): SubjectResource
    {
        $opened = $this->descent->open(
            $request->user(),
            $request->validated('prompt'),
            LearningMode::find($request->validated('learning_mode_id')),
            $request->validated('approach'),
        );

        // A link the guide cannot read is a problem with what was typed, so it
        // is answered on the field, as the composer shows it on the web.
        if (! $opened->isSuccessfulCheck()) {
            throw ValidationException::withMessages(['prompt' => $opened->getFirstError()]);
        }

        return SubjectResource::make($opened->getValidatedItem('conversation')->load(['learningMode', 'sources']));
    }

    /**
     * The workspace: the subject, where its descent stands, the transcript —
     * each verdict beside the answer it graded — and the mastery map.
     */
    public function show(Conversation $conversation): JsonResponse
    {
        $conversation->load(['learningMode', 'sources']);

        return response()->json(['data' => [
            'subject' => SubjectResource::make($conversation),
            'state' => $this->descent->state($conversation),
            'messages' => MessageResource::collection(
                $conversation->messages()->with('checkpointAttempt')->orderBy('id')->get(),
            ),
            'concepts' => ConceptResource::collection(
                $conversation->concepts()->orderBy('first_seen_depth')->orderBy('name')->get(),
            ),
        ]]);
    }

    /**
     * One turn for the layer the learner is on, streamed over SSE. Which kind of
     * turn is due is derived from state, never asked for; `reframe` re-teaches
     * the same layer from another angle.
     */
    public function stream(Request $request, Conversation $conversation): StreamedResponse
    {
        $request->validate([
            'reframe' => ['nullable', Rule::in(DescentService::REFRAMES)],
        ]);

        // Refusals answer with their HTTP status while no byte has been sent;
        // once the stream is open, an error can only travel as an `error` frame.
        $this->descent->turnAllowed($conversation, $request->user())->orAbort();
        $this->descent->recordTurn($request->user());

        return $this->streaming->stream($conversation, $request->input('reframe'));
    }

    /** Grade the proof for the open checkpoint: the verdict, and where the descent now stands. */
    public function checkpoint(CheckpointRequest $request, Conversation $conversation): JsonResponse
    {
        $this->descent->proofAllowed($conversation, $request->user())->orAbort();
        $this->descent->recordTurn($request->user());

        $graded = $this->descent->gradeCheckpoint(
            $conversation,
            $request->validated('message'),
            $request->filled('self_rating') ? $request->integer('self_rating') : null,
        );

        return response()->json(['data' => [
            'state' => $graded['state'],
            'attempt' => CheckpointAttemptResource::make($graded['attempt']),
        ]]);
    }

    /** How the next layer opens. The layers already behind the learner are untouched. */
    public function approach(ApproachRequest $request, Conversation $conversation): SubjectResource
    {
        $this->descent->switchApproach($conversation, $request->user(), $request->validated('approach'));

        return SubjectResource::make($conversation);
    }
}
