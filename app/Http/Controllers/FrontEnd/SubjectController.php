<?php

namespace App\Http\Controllers\FrontEnd;

use App\Http\Controllers\Controller;
use App\Http\Requests\DestroySubjectsRequest;
use App\Http\Requests\FileSubjectRequest;
use App\Http\Requests\SubjectLibraryRequest;
use App\Models\Conversation;
use App\Services\Chat\MasteryService;
use App\Services\Chat\SubjectFolderService;
use App\Services\Chat\SubjectLibraryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * The learner's library: every subject they've opened, what they proved in it,
 * and the two things they can do to one from outside a descent — file it, or
 * publish it read-only.
 *
 * `index` serves both the page and its own lazy-load: asked for a fragment it
 * returns only the next page of rows. One route, one query builder, and the row
 * markup exists exactly once — in Blade, not duplicated in JavaScript.
 */
class SubjectController extends Controller
{
    public function __construct(
        private readonly SubjectLibraryService $library,
        private readonly SubjectFolderService $folders,
    ) {}

    public function index(SubjectLibraryRequest $request): View
    {
        $subjects = $this->library->page(
            auth()->id(),
            $request->validated('q'),
            $request->validated('filter'),
            $request->validated('cursor'),
        );

        // The no-JavaScript "next page" link must keep the search and the filter,
        // or it pages through a list the cursor was never computed for.
        $subjects->appends($request->safe()->only(['q', 'filter']));

        $data = [
            'subjects' => $subjects,
            'search' => $request->validated('q') ?? '',
            'filter' => $request->validated('filter') ?? Conversation::FILTER_ALL,
        ];

        // The infinite-scroll and live-search paths both want rows, not chrome.
        return $request->boolean('fragment')
            ? view('frontend.subjects.partials.rows', $data)
            : view('frontend.subjects.index', $data);
    }

    /** Remove a selection. Ownership is enforced inside the delete itself. */
    public function destroy(DestroySubjectsRequest $request): RedirectResponse
    {
        $deleted = $this->library->delete($request->user(), $request->validated('ids'));

        return back()->with('success', trans_choice('frontend.subjects.deleted', $deleted, ['count' => $deleted]));
    }

    /** Publish or unpublish a subject as a read-only page. */
    public function share(Conversation $conversation): RedirectResponse
    {
        Gate::authorize('update', $conversation);

        if ($conversation->isShared()) {
            $conversation->unshare();

            return back()->with('success', __('frontend.subjects.unshared'));
        }

        $conversation->share();

        return back()->with('success', __('frontend.subjects.shared-notice', [
            'url' => route('subject.shared', $conversation->share_token),
        ]));
    }

    /** Drag-and-drop target: file this subject into a folder, or out of one. */
    public function file(FileSubjectRequest $request, Conversation $conversation): RedirectResponse
    {
        Gate::authorize('update', $conversation);

        $result = $this->folders->fileSubject($conversation, $request->validated('folder_id'));

        return $result->isSuccessfulCheck()
            ? back()->with('success', __('frontend.subjects.filed'))
            : back()->with('error', $result->getFirstError());
    }

    /**
     * A shared subject, read by anyone holding the link. The transcript only —
     * no composer, no checkpoint, and nothing that could advance someone else's
     * descent.
     */
    public function shared(string $token, MasteryService $mastery): View
    {
        $conversation = $this->library->shared($token);

        return view('frontend.subjects.shared', [
            'conversation' => $conversation,
            'messages' => $conversation->messages()->orderBy('id')->get(),
            'concepts' => $conversation->concepts()->orderBy('first_seen_depth')->orderBy('name')->get(),
            'mastery' => $mastery->tally($conversation),
        ]);
    }
}
