<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\V1\ConnectionResource;
use App\Models\Connection;
use App\Rules\EventFilterRule;
use App\Support\CurrentTeam;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ConnectionController extends ApiController
{
    public function index(Request $request, CurrentTeam $currentTeam): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', [Connection::class, $currentTeam->get()]);

        return ConnectionResource::collection(
            Connection::query()->orderBy('id')->cursorPaginate($this->perPage($request)),
        );
    }

    public function store(Request $request, CurrentTeam $currentTeam): JsonResponse
    {
        $team = $currentTeam->get();

        Gate::authorize('create', [Connection::class, $team]);

        $validated = $request->validate([
            'source_id' => ['required', 'string', Rule::exists('sources', 'id')->where('team_id', $team->id)],
            'destination_id' => [
                'required', 'string',
                Rule::exists('destinations', 'id')->where('team_id', $team->id),
                Rule::unique('connections')->where('source_id', $request->input('source_id')),
            ],
            'filter' => ['nullable', new EventFilterRule],
            'is_active' => ['boolean'],
        ], [
            'destination_id.unique' => __('This source is already connected to this destination.'),
        ]);

        $connection = $team->connections()->create($validated);

        return (new ConnectionResource($connection->refresh()))->response()->setStatusCode(201);
    }

    public function show(Connection $connection): ConnectionResource
    {
        Gate::authorize('view', $connection);

        return new ConnectionResource($connection);
    }

    /**
     * Change a connection's filter or whether it is active. Its source and destination do not change.
     */
    public function update(Request $request, Connection $connection): ConnectionResource
    {
        Gate::authorize('update', $connection);

        $connection->update($request->validate([
            'filter' => ['sometimes', 'nullable', new EventFilterRule],
            'is_active' => ['sometimes', 'boolean'],
        ]));

        return new ConnectionResource($connection);
    }

    public function destroy(Connection $connection): Response
    {
        Gate::authorize('delete', $connection);

        $connection->delete();

        return response()->noContent();
    }
}
