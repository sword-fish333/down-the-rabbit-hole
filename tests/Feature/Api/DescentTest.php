<?php

namespace Tests\Feature\Api;

use App\Contracts\LlmClient;
use App\Models\CheckpointAttempt;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Chat\DescentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CallsApi;
use Tests\Support\FakeLlmClient;
use Tests\TestCase;

/**
 * The descent over the API: the workspace's turns on the workspace's two
 * transports, for the learner who owns the subject and nobody else.
 */
class DescentTest extends TestCase
{
    use CallsApi, RefreshDatabase;

    private FakeLlmClient $llm;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpApi();
        $this->llm = new FakeLlmClient;
        $this->app->instance(LlmClient::class, $this->llm);
    }

    public function test_a_guest_cannot_descend_through_the_api(): void
    {
        $this->postJson(route('api.subjects.store'), ['prompt' => 'Stoicism'])->assertUnauthorized();

        $this->assertDatabaseCount('conversations', 0);
    }

    public function test_opening_a_subject_returns_it_and_remembers_the_approach(): void
    {
        [$user, $token] = $this->learner();

        $this->withToken($token)
            ->postJson(route('api.subjects.store'), ['prompt' => 'Stoicism', 'approach' => Conversation::APPROACH_QUESTION])
            ->assertCreated()
            ->assertJsonPath('data.title', 'Stoicism')
            ->assertJsonPath('data.approach', Conversation::APPROACH_QUESTION)
            ->assertJsonPath('data.depth', 0)
            ->assertJsonPath('data.status', Conversation::STATUS_EXPLORING);

        $this->assertSame($user->id, Conversation::firstOrFail()->user_id);
        $this->assertSame(Conversation::APPROACH_QUESTION, $user->fresh()->preferred_approach);
    }

    public function test_a_teaching_turn_streams_over_sse_and_opens_the_checkpoint(): void
    {
        [$user, $token] = $this->learner();
        $subject = app(DescentService::class)->start($user, 'Chess');

        $response = $this->withToken($token)->get(route('api.subjects.stream', $subject));

        $response->assertOk();
        $this->assertStringStartsWith('text/event-stream', $response->headers->get('Content-Type'));

        $frames = $response->streamedContent();
        $this->assertStringContainsString('event: stage', $frames);
        $this->assertStringContainsString('event: token', $frames);
        $this->assertStringContainsString('event: done', $frames);
        $this->assertTrue($subject->fresh()->isCheckpointPending());
    }

    /** Refused while no byte has been sent, so the refusal keeps its status. */
    public function test_the_daily_limit_answers_before_the_stream_opens(): void
    {
        config(['platform.chat.user_daily_limit' => 0]);
        [$user, $token] = $this->learner();
        $subject = app(DescentService::class)->start($user, 'Chess');

        $this->withToken($token)->getJson(route('api.subjects.stream', $subject))
            ->assertTooManyRequests()
            ->assertJsonPath('message', __('frontend.chat.daily-limit'));

        $this->assertSame(0, $this->llm->teachCalls);
    }

    public function test_a_surfaced_subject_takes_no_more_turns(): void
    {
        [$user, $token] = $this->learner();
        $subject = app(DescentService::class)->start($user, 'Chess');
        $subject->update(['status' => Conversation::STATUS_SURFACED]);

        $this->withToken($token)->getJson(route('api.subjects.stream', $subject))->assertConflict();
    }

    public function test_an_unknown_reframe_is_refused(): void
    {
        [$user, $token] = $this->learner();
        $subject = $this->subjectAwaitingProof($user);

        $this->withToken($token)
            ->getJson(route('api.subjects.stream', ['conversation' => $subject, 'reframe' => 'louder']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reframe');
    }

    public function test_a_proof_is_graded_into_a_verdict_and_a_new_state(): void
    {
        [$user, $token] = $this->learner();
        $subject = $this->subjectAwaitingProof($user);

        $this->withToken($token)
            ->postJson(route('api.subjects.checkpoint', $subject), [
                'message' => 'Same input, same output, and it touches nothing outside itself.',
                'self_rating' => 60,
            ])
            ->assertOk()
            ->assertJsonPath('data.attempt.verdict', CheckpointAttempt::VERDICT_PASS)
            ->assertJsonPath('data.attempt.score', 86)
            ->assertJsonPath('data.attempt.calibration_gap', 60 - 86)
            ->assertJsonPath('data.state.passed', true)
            ->assertJsonPath('data.state.depth', 1);
    }

    public function test_a_proof_needs_an_open_checkpoint(): void
    {
        [$user, $token] = $this->learner();
        $subject = app(DescentService::class)->start($user, 'Chess');

        $this->withToken($token)
            ->postJson(route('api.subjects.checkpoint', $subject), ['message' => 'an answer'])
            ->assertConflict()
            ->assertJsonPath('message', __('frontend.chat.no-checkpoint'));
    }

    public function test_the_workspace_carries_the_state_the_transcript_and_the_map(): void
    {
        [$user, $token] = $this->learner();
        $subject = $this->subjectAwaitingProof($user);
        $answer = 'Same input, same output.';
        app(DescentService::class)->gradeCheckpoint($subject, $answer);

        $response = $this->withToken($token)->getJson(route('api.subjects.show', $subject));

        $response->assertOk()
            ->assertJsonPath('data.subject.id', $subject->id)
            ->assertJsonPath('data.state.depth', 1)
            ->assertJsonPath('data.state.awaits_teaching', false)
            ->assertJsonPath('data.concepts.0.name', 'Pure functions')
            ->assertJsonStructure(['data' => [
                'state' => ['status', 'depth', 'max_depth', 'surfaced', 'awaits_teaching', 'awaits_survey', 'mastery'],
                'messages' => [['id', 'role', 'phase', 'depth', 'content', 'attempt', 'created_at']],
            ]]);

        // Each verdict rides on the answer it graded; every other turn carries none.
        $messages = collect($response->json('data.messages'));
        $graded = $messages->firstWhere('content', $answer);
        $this->assertSame(CheckpointAttempt::VERDICT_PASS, $graded['attempt']['verdict']);
        $this->assertSame(1, $messages->whereNotNull('attempt')->count());
    }

    public function test_switching_the_approach_is_remembered_for_the_next_subject(): void
    {
        [$user, $token] = $this->learner();
        $subject = app(DescentService::class)->start($user, 'Chess');

        $this->withToken($token)
            ->patchJson(route('api.subjects.approach', $subject), ['approach' => Conversation::APPROACH_QUESTION])
            ->assertOk()
            ->assertJsonPath('data.approach', Conversation::APPROACH_QUESTION);

        $this->assertSame(Conversation::APPROACH_QUESTION, $user->fresh()->preferred_approach);
    }

    /** Another learner's subject does not exist for you — the same 404 a missing one gets. */
    public function test_another_learners_subject_is_not_found(): void
    {
        [$owner] = $this->learner();
        [, $intruder] = $this->learner();
        $subject = $this->subjectAwaitingProof($owner);

        $calls = [
            fn () => $this->getJson(route('api.subjects.show', $subject)),
            fn () => $this->getJson(route('api.subjects.stream', $subject)),
            fn () => $this->postJson(route('api.subjects.checkpoint', $subject), ['message' => 'an answer']),
            fn () => $this->patchJson(route('api.subjects.approach', $subject), ['approach' => Conversation::APPROACH_QUESTION]),
            fn () => $this->putJson(route('api.subjects.share', $subject)),
            fn () => $this->patchJson(route('api.subjects.file', $subject), ['folder_id' => null]),
        ];

        foreach ($calls as $call) {
            $this->nextRequest()->withToken($intruder);
            $call()->assertNotFound()->assertJsonPath('message', __('frontend.general.not-found'));
        }

        $this->assertSame(0, $subject->checkpointAttempts()->count());
        $this->assertFalse($subject->fresh()->isShared());
    }

    /** A missing record answers plainly — never with the model class Laravel would name. */
    public function test_a_missing_subject_is_a_plain_not_found(): void
    {
        [, $token] = $this->learner();

        $this->withToken($token)->getJson(route('api.subjects.show', 999999))
            ->assertNotFound()
            ->assertExactJson(['message' => __('frontend.general.not-found')]);
    }

    /** A subject sitting on an open checkpoint, ready to be answered. */
    private function subjectAwaitingProof(User $user): Conversation
    {
        $descent = app(DescentService::class);
        $subject = $descent->start($user, 'Pure functions');

        $stream = $this->llm->streamTeachingTurn($descent->teachingRequest($subject));
        foreach ($stream as $chunk) {
            // drained: the turn is persisted from the assembled text
        }
        $descent->applyTeachingTurn($subject, $stream);

        return $subject->refresh();
    }

    /**
     * "Not yours" and "does not exist" must be indistinguishable — in every
     * language, or the language of the answer would tell them apart.
     */
    public function test_a_foreign_subject_and_a_missing_one_answer_identically(): void
    {
        // As in production: debug mode adds a stack trace to one of the two.
        config(['app.debug' => false]);
        [$owner] = $this->learner();
        [, $intruder] = $this->learner(['locale' => 'ro']);
        $foreign = app(DescentService::class)->start($owner, 'Chess');

        $missing = $this->withToken($intruder)->getJson(route('api.subjects.show', 999999))->assertNotFound();
        $theirs = $this->getJson(route('api.subjects.show', $foreign))->assertNotFound();

        $this->assertSame($missing->json(), $theirs->json());
        $this->assertSame(__('frontend.general.not-found', [], 'ro'), $theirs->json('message'));
    }

    /** A link the guide cannot read is an error on what was typed — and opens nothing. */
    public function test_a_link_that_cannot_be_read_is_refused_on_the_prompt(): void
    {
        [, $token] = $this->learner();

        $this->withToken($token)->postJson(route('api.subjects.store'), ['prompt' => 'http://127.0.0.1/admin'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('prompt');

        $this->assertDatabaseCount('conversations', 0);
    }
}
