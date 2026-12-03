<?php

namespace Tests\Feature\Api;

use App\Models\Conversation;
use App\Models\SubjectFolder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CallsApi;
use Tests\TestCase;

/**
 * The library and the folder tree over the API — the organiser's rules, and a
 * published subject's public page.
 */
class LibraryTest extends TestCase
{
    use CallsApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpApi();
    }

    public function test_the_library_lists_only_the_learners_own_subjects(): void
    {
        [$user, $token] = $this->learner();
        $mine = $this->subject($user, 'Stoicism');
        $this->subject(User::factory()->create(), 'Not mine');

        $this->withToken($token)->getJson(route('api.subjects.index'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mine->id)
            ->assertJsonPath('data.0.shared', false)
            ->assertJsonStructure(['data', 'links' => ['next'], 'meta' => ['next_cursor', 'per_page']]);
    }

    /** Following `links.next` keeps paging through the same search, not the whole library. */
    public function test_the_next_page_keeps_the_search_and_the_filter(): void
    {
        config(['platform.subjects.per_page' => 2]);
        [$user, $token] = $this->learner();
        foreach (range(1, 3) as $n) {
            $this->subject($user, "Stoicism {$n}");
        }
        $this->subject($user, 'Chess');

        $first = $this->withToken($token)->getJson(route('api.subjects.index', ['q' => 'Stoic', 'filter' => 'active']));
        $next = $first->json('links.next');

        $this->assertStringContainsString('q=Stoic', $next);
        $this->assertStringContainsString('filter=active', $next);

        $titles = collect($this->getJson($next)->assertOk()->json('data'))->pluck('title');
        $this->assertSame(['Stoicism 1'], $titles->all());
    }

    public function test_bulk_delete_removes_only_the_learners_own_subjects(): void
    {
        [$user, $token] = $this->learner();
        $mine = $this->subject($user, 'Mine');
        $theirs = $this->subject(User::factory()->create(), 'Theirs');

        $this->withToken($token)->deleteJson(route('api.subjects.destroy'), ['ids' => [$mine->id, $theirs->id]])
            ->assertOk()
            ->assertJsonPath('data.deleted', 1);

        $this->assertModelMissing($mine);
        $this->assertModelExists($theirs);
    }

    public function test_sharing_publishes_a_page_anyone_with_the_link_can_read(): void
    {
        [$user, $token] = $this->learner(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
        $subject = $this->subject($user, 'Stoicism');

        $shared = $this->withToken($token)->putJson(route('api.subjects.share', $subject))
            ->assertOk()
            ->assertJsonPath('data.shared', true);

        $token = $subject->fresh()->share_token;
        $this->assertSame(route('subject.shared', $token), $shared->json('data.share_url'));

        // The page needs the app's token and no account — and names the owner, nothing more.
        $page = $this->nextRequest()->withoutToken()->getJson(route('api.subjects.shared', $token))
            ->assertOk()
            ->assertJsonPath('data.subject.shared_by', 'Ada Lovelace')
            ->assertJsonStructure(['data' => ['subject', 'messages', 'concepts', 'mastery']]);

        $this->assertStringNotContainsString($user->email, $page->getContent());
    }

    public function test_unsharing_kills_the_link(): void
    {
        [$user, $token] = $this->learner();
        $subject = $this->subject($user, 'Stoicism');
        $link = $subject->share();

        $this->withToken($token)->deleteJson(route('api.subjects.unshare', $subject))
            ->assertOk()
            ->assertJsonPath('data.shared', false)
            ->assertJsonPath('data.share_url', null);

        $this->nextRequest()->withoutToken()->getJson(route('api.subjects.shared', $link))->assertNotFound();
    }

    public function test_a_subject_files_only_into_the_learners_own_folders(): void
    {
        [$user, $token] = $this->learner();
        $subject = $this->subject($user, 'Stoicism');
        $folder = SubjectFolder::create(['user_id' => $user->id, 'name' => 'Philosophy']);
        $foreign = SubjectFolder::create(['user_id' => User::factory()->create()->id, 'name' => 'Theirs']);

        $this->withToken($token)->patchJson(route('api.subjects.file', $subject), ['folder_id' => $folder->id])
            ->assertOk()
            ->assertJsonPath('data.folder.name', 'Philosophy');

        $this->patchJson(route('api.subjects.file', $subject), ['folder_id' => $foreign->id])
            ->assertNotFound()
            ->assertJsonPath('message', __('frontend.subjects.folder-missing'));

        $this->assertSame($folder->id, $subject->fresh()->folder_id);
    }

    public function test_the_tree_nests_folders_and_lists_unfiled_subjects_apart(): void
    {
        [$user, $token] = $this->learner();
        $root = SubjectFolder::create(['user_id' => $user->id, 'name' => 'Science']);
        $child = SubjectFolder::create(['user_id' => $user->id, 'parent_id' => $root->id, 'name' => 'Physics']);
        $this->subject($user, 'Optics')->update(['folder_id' => $child->id]);
        $this->subject($user, 'Loose');

        $this->withToken($token)->getJson(route('api.folders.index'))
            ->assertOk()
            ->assertJsonPath('data.folders.0.name', 'Science')
            ->assertJsonPath('data.folders.0.folders.0.name', 'Physics')
            ->assertJsonPath('data.folders.0.folders.0.subjects.0.title', 'Optics')
            ->assertJsonPath('data.unfiled.0.title', 'Loose');
    }

    public function test_folders_keep_the_organisers_invariants(): void
    {
        config(['platform.subjects.max_folder_depth' => 2]);
        [, $token] = $this->learner();

        $root = $this->withToken($token)->postJson(route('api.folders.store'), ['name' => 'Science'])
            ->assertCreated()
            ->json('data');
        $child = $this->postJson(route('api.folders.store'), ['name' => 'Physics', 'parent_id' => $root['id']])
            ->assertCreated()
            ->json('data');

        // Past the depth cap.
        $this->postJson(route('api.folders.store'), ['name' => 'Optics', 'parent_id' => $child['id']])
            ->assertUnprocessable()
            ->assertJsonPath('message', __('frontend.subjects.folder-too-deep'));

        // Inside its own subtree.
        $this->patchJson(route('api.folders.update', $root['id']), ['parent_id' => $child['id']])
            ->assertUnprocessable()
            ->assertJsonPath('message', __('frontend.subjects.folder-cycle'));

        // A refused move renames nothing.
        $this->patchJson(route('api.folders.update', $root['id']), ['name' => 'Renamed', 'parent_id' => $child['id']])
            ->assertUnprocessable();
        $this->assertSame('Science', SubjectFolder::find($root['id'])->name);

        $this->patchJson(route('api.folders.update', $root['id']), ['name' => 'Sciences'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Sciences');
    }

    public function test_deleting_a_folder_keeps_every_subject(): void
    {
        [$user, $token] = $this->learner();
        $folder = SubjectFolder::create(['user_id' => $user->id, 'name' => 'Science']);
        $subject = $this->subject($user, 'Optics');
        $subject->update(['folder_id' => $folder->id]);

        $this->withToken($token)->deleteJson(route('api.folders.destroy', $folder))->assertNoContent();

        $this->assertModelMissing($folder);
        $this->assertNull($subject->fresh()->folder_id);
    }

    public function test_another_learners_folder_is_not_found(): void
    {
        [, $token] = $this->learner();
        $foreign = SubjectFolder::create(['user_id' => User::factory()->create()->id, 'name' => 'Theirs']);

        $this->withToken($token)->patchJson(route('api.folders.update', $foreign), ['name' => 'Mine now'])->assertNotFound();
        $this->deleteJson(route('api.folders.destroy', $foreign))->assertNotFound();

        $this->assertSame('Theirs', $foreign->fresh()->name);
    }

    private function subject(User $user, string $title): Conversation
    {
        return Conversation::create([
            'user_id' => $user->id,
            'subject' => $title,
            'title' => $title,
            'current_depth' => 0,
            'status' => Conversation::STATUS_EXPLORING,
        ]);
    }

    /** A request that forgot `folder_id` unfiles nothing; only an explicit null does. */
    public function test_filing_requires_the_folder_to_be_named(): void
    {
        [$user, $token] = $this->learner();
        $folder = SubjectFolder::create(['user_id' => $user->id, 'name' => 'Science']);
        $subject = $this->subject($user, 'Optics');
        $subject->update(['folder_id' => $folder->id]);

        $this->withToken($token)->patchJson(route('api.subjects.file', $subject), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('folder_id');
        $this->assertSame($folder->id, $subject->fresh()->folder_id);

        $this->patchJson(route('api.subjects.file', $subject), ['folder_id' => null])->assertOk();
        $this->assertNull($subject->fresh()->folder_id);
    }
}
