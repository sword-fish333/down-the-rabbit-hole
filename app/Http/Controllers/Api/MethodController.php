<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\MethodResource;
use App\Services\Learning\MethodLibrary;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The reference desk over the API. Public like the web page — "why should I
 * trust how this teaches" is asked before signing up — so it needs the app's
 * token and no account. The registry decides which slugs exist.
 */
class MethodController extends Controller
{
    public function __construct(private readonly MethodLibrary $methods) {}

    public function index(): AnonymousResourceCollection
    {
        return MethodResource::collection(collect($this->methods->all())
            ->map(fn (array $method, string $slug) => ['slug' => $slug, 'method' => $method])
            ->values());
    }

    public function show(string $slug): MethodResource
    {
        $method = $this->methods->find($slug);

        abort_if($method === null, 404, __('frontend.general.not-found'));

        return MethodResource::make([
            'slug' => $slug,
            'method' => $method,
            'entry' => $this->methods->entry($slug, app()->getLocale()),
        ]);
    }
}
