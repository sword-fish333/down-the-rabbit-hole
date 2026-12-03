<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreFolderRequest;
use App\Http\Requests\UpdateFolderRequest;
use App\Http\Resources\FolderResource;
use App\Http\Resources\SubjectResource;
use App\Models\SubjectFolder;
use App\Services\Chat\SubjectFolderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The folder tree over the API. SubjectFolderService guards its two invariants
 * — no folder inside its own subtree, and the depth cap — exactly as it does for
 * the organiser page.
 */
class SubjectFolderController extends Controller
{
    public function __construct(private readonly SubjectFolderService $folders) {}

    /** The whole tree in one answer: folders inside folders, and the subjects filed nowhere. */
    public function index(Request $request): JsonResponse
    {
        $tree = $this->folders->tree($request->user()->id);

        return response()->json(['data' => [
            'folders' => FolderResource::collection($tree['folders']),
            'unfiled' => SubjectResource::collection($tree['unfiled']),
        ]]);
    }

    public function store(StoreFolderRequest $request): FolderResource
    {
        $folder = $this->folders
            ->create($request->user(), $request->validated('name'), $request->validated('parent_id'))
            ->orAbort()
            ->getValidatedItem('folder');

        return FolderResource::make($folder);
    }

    /** Rename, move, or both. A `parent_id` of null moves the folder to the top. */
    public function update(UpdateFolderRequest $request, SubjectFolder $folder): FolderResource
    {
        $this->folders->update($folder, $request->validated())->orAbort();

        return FolderResource::make($folder);
    }

    /** The folders inside it go too; every subject is kept, back among the unfiled. */
    public function destroy(SubjectFolder $folder): Response
    {
        $folder->delete();

        return response()->noContent();
    }
}
