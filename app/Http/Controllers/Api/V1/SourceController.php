<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\V1\SourceResource;
use App\Models\Source;
use App\Support\CurrentTeam;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class SourceController extends ApiController
{
    public function index(Request $request, CurrentTeam $currentTeam): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', [Source::class, $currentTeam->get()]);

        return SourceResource::collection(
            Source::query()->orderBy('created_at')->orderBy('id')->cursorPaginate($this->perPage($request)),
        );
    }

    public function show(Source $source): SourceResource
    {
        Gate::authorize('view', $source);

        return new SourceResource($source);
    }
}
