<?php

namespace App\Http\Controllers\FrontEnd;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreFolderRequest;
use App\Http\Requests\UpdateFolderRequest;
use App\Models\SubjectFolder;
use App\Services\Chat\SubjectFolderService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Organisation: the folder tree a learner files their subjects into.
 *
 * Every action here is a plain form post with a redirect back, so the whole page
 * works without JavaScript — drag-and-drop is an enhancement layered over the
 * same endpoints, not a second implementation of them.
 */
class SubjectFolderController extends Controller
{
    public function __construct(private readonly SubjectFolderService $folders) {}

    public function index(): View
    {
        return view('frontend.subjects.organization', $this->folders->tree(auth()->id()));
    }

    public function store(StoreFolderRequest $request): RedirectResponse
    {
        $result = $this->folders->create($request->user(), $request->validated('name'), $request->validated('parent_id'));

        return $result->isSuccessfulCheck()
            ? back()->with('success', __('frontend.subjects.folder-created'))
            : back()->with('error', $result->getFirstError());
    }

    /** Rename, reparent, or both — a drop and a rename are the same mutation. */
    public function update(UpdateFolderRequest $request, SubjectFolder $folder): RedirectResponse
    {
        Gate::authorize('update', $folder);

        $result = $this->folders->update($folder, $request->validated());

        return $result->isSuccessfulCheck()
            ? back()->with('success', __('frontend.subjects.folder-saved'))
            : back()->with('error', $result->getFirstError());
    }

    /**
     * Deleting a folder deletes the folders inside it and keeps every subject —
     * they fall back to unfiled. Losing a descent to a tidying action would be
     * unforgivable, so the schema makes it impossible (`nullOnDelete`).
     */
    public function destroy(SubjectFolder $folder): RedirectResponse
    {
        Gate::authorize('delete', $folder);

        $folder->delete();

        return back()->with('success', __('frontend.subjects.folder-deleted'));
    }
}
