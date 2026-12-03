<?php

namespace Tests\Feature\Api;

use App\Models\LearningMode;
use App\Models\MethodNote;
use App\Models\User;
use App\Models\XpEvent;
use Database\Seeders\LearningModeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CallsApi;
use Tests\TestCase;

/**
 * What the API answers without an account — the composer's modes and the
 * reference desk — and what other learners can see of one another.
 */
class PublicTest extends TestCase
{
    use CallsApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpApi();
    }

    public function test_the_composer_offers_the_enabled_modes_in_order(): void
    {
        $this->seed(LearningModeSeeder::class);
        $hidden = LearningMode::query()->ordered()->firstOrFail();
        $hidden->update(['enabled' => false]);

        $modes = $this->getJson(route('api.learning-modes.index'))->assertOk()->json('data');

        $expected = LearningMode::query()->enabled()->ordered()->pluck('slug')->all();
        $this->assertSame($expected, array_column($modes, 'slug'));
        $this->assertNotContains($hidden->slug, array_column($modes, 'slug'));
        $this->assertArrayNotHasKey('prompt_directive', $modes[0]);
    }

    /** The device's language is honoured without an account: a Romanian phone reads Romanian. */
    public function test_a_romanian_device_reads_romanian_modes(): void
    {
        $this->seed(LearningModeSeeder::class);
        $mode = LearningMode::query()->enabled()->ordered()->firstOrFail();

        $this->getJson(route('api.learning-modes.index'), ['Accept-Language' => 'ro-RO,ro;q=0.9'])
            ->assertJsonPath('data.0.tagline', __("frontend.modes.{$mode->slug}.tagline", [], 'ro'));
    }

    public function test_the_reference_desk_lists_every_method(): void
    {
        $this->getJson(route('api.methods.index'))
            ->assertOk()
            ->assertJsonCount(count(config('platform.methods')), 'data')
            ->assertJsonPath('data.0.name', __('frontend.methods.items.sq3r.name'))
            ->assertJsonMissingPath('data.0.references');
    }

    /** The prose is the guide's, the reading list is hand-written — both on the entry. */
    public function test_an_entry_carries_its_prose_and_its_reading_list(): void
    {
        MethodNote::create(['slug' => 'sq3r', 'locale' => 'en', 'body' => '## What it is', 'model' => 'test']);

        $this->getJson(route('api.methods.show', 'sq3r'))
            ->assertOk()
            ->assertJsonPath('data.entry', '## What it is')
            ->assertJsonPath('data.references', config('platform.methods.sq3r.references'));
    }

    public function test_an_unknown_method_is_not_found(): void
    {
        $this->getJson(route('api.methods.show', 'astrology'))->assertNotFound();
    }

    public function test_the_boards_name_only_learners_who_joined_and_never_their_address(): void
    {
        $ranked = User::factory()->create(['ranked' => true]);
        $unranked = User::factory()->create();
        foreach ([$ranked, $unranked] as $user) {
            $user->xpEvents()->create(['type' => XpEvent::TYPE_LAYER_COMPLETED, 'amount' => 50, 'depth' => 0]);
        }
        [, $token] = $this->learner();

        $response = $this->withToken($token)->getJson(route('api.rankings.index', ['board' => 'layers', 'period' => 'week']))
            ->assertOk()
            ->assertJsonPath('data.board', 'layers')
            ->assertJsonPath('data.period', 'week')
            ->assertJsonCount(1, 'data.rows')
            ->assertJsonPath('data.rows.0.learner.id', $ranked->id)
            ->assertJsonPath('data.rows.0.rank', 1);

        $this->assertStringNotContainsString($ranked->email, $response->getContent());
    }

    public function test_the_boards_refuse_a_board_that_does_not_exist(): void
    {
        [, $token] = $this->learner();

        $this->withToken($token)->getJson(route('api.rankings.index', ['board' => 'height']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('board');
    }

    /** Readable once its owner joined the boards, or by its owner — otherwise it does not exist. */
    public function test_a_record_is_readable_only_once_its_owner_has_joined(): void
    {
        [$self, $token] = $this->learner();
        $stranger = User::factory()->create();
        $ranked = User::factory()->create(['ranked' => true]);

        $this->withToken($token)->getJson(route('api.learners.show', $stranger))->assertNotFound();

        $this->getJson(route('api.learners.show', $self))
            ->assertOk()
            ->assertJsonPath('data.is_self', true);

        $record = $this->getJson(route('api.learners.show', $ranked))
            ->assertOk()
            ->assertJsonPath('data.is_self', false)
            ->assertJsonStructure(['data' => ['learner' => ['id', 'name', 'avatar_url', 'initials'], 'record', 'standings', 'published']]);

        $this->assertStringNotContainsString($ranked->email, $record->getContent());
    }

    /** An app sends its token everywhere; where it is not required, it still says whose language to answer in. */
    public function test_the_account_language_answers_on_public_routes_too(): void
    {
        [, $token] = $this->learner(['locale' => 'ro']);

        $this->withToken($token)->getJson(route('api.methods.index'), ['Accept-Language' => 'en'])
            ->assertJsonPath('data.0.summary', __('frontend.methods.items.sq3r.summary', [], 'ro'));
    }
}
