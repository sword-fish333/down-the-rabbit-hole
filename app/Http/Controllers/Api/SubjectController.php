<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\DestroySubjectsRequest;
use App\Http\Requests\FileSubjectRequest;
use App\Http\Requests\SubjectLibraryRequest;
use App\Http\Resources\ConceptResource;
use App\Http\Resources\MessageResource;
use App\Http\Resources\SubjectResource;
use App\Models\Conversation;
use App\Services\Chat\MasteryService;
use App\Services\Chat\SubjectFolderService;
use App\Services\Chat\SubjectLibraryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The library over the API: every subject a learner has opened, the two things
 * they can do to one from outside a descent — file it, or publish it — and the
 * public read-only page a published one becomes.
 */
class SubjectController extends Controller
{
    public function __construct(
        private readonly SubjectLibraryService $library,
        private readonly SubjectFolderService $folders,
    ) {}

    /**
     * One cursor page, newest first. `links.next` keeps the search and the
     * filter, so following it pages through the same view.
     */
    public function index(SubjectLibraryRequest $request): AnonymousResourceCollection
    {
        $subjects = $this->library->page(
            $request->user()->id,
            $request->validated('q'),
            $request->validated('filter'),
            $request->validated('cursor'),
        );

        return SubjectResource::collection($subjects->appends($request->safe()->only(['q', 'filter'])));
    }

    /** Delete a selection. Ids that are not the learner's are skipped, never touched. */
    public function destroy(DestroySubjectsRequest $request): JsonResponse
    {
        return response()->json(['data' => [
            'deleted' => $this->library->delete($request->user(), $request->validated('ids')),
        ]]);
    }

    /** Publish the subject read-only. Sharing again keeps the link already sent. */
    public function share(Conversation $conversation): SubjectResource
    {
        $conversation->share();

        return SubjectResource::make($conversation);
    }

    /** Unpublish it — the link dies with its token. */
    public function unshare(Conversation $conversation): SubjectResource
    {
        $conversation->unshare();

        return SubjectResource::make($conversation);
    }

    /** File the subject into one of the learner's folders, or, with null, out of every folder. */
    public function file(FileSubjectRequest $request, Conversation $conversation): SubjectResource
    {
        $this->folders->fileSubject($conversation, $request->validated('folder_id'))->orAbort();

        return SubjectResource::make($conversation->load('folder:id,name'));
    }

    /**
     * A published subject, read by anyone holding the link — the app's token is
     * all it needs. The transcript and the map; nothing that could advance
     * someone else's descent.
     */
    public function shared(string $token, MasteryService $mastery): JsonResponse
    {
        $conversation = $this->library->shared($token);

        return response()->json(['data' => [
            'subject' => SubjectResource::make($conversation),
            'messages' => MessageResource::collection($conversation->messages()->orderBy('id')->get()),
            'concepts' => ConceptResource::collection(
                $conversation->concepts()->orderBy('first_seen_depth')->orderBy('name')->get(),
            ),
            'mastery' => $mastery->tally($conversation),
        ]]);
    }
}
