<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Destinations\CreateDestination;
use App\Http\Resources\V1\DestinationResource;
use App\Models\Destination;
use App\Rules\CustomHeaders;
use App\Rules\DestinationRules;
use App\Support\CurrentTeam;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class DestinationController extends ApiController
{
    public function index(Request $request, CurrentTeam $currentTeam): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', [Destination::class, $currentTeam->get()]);

        return DestinationResource::collection(
            Destination::query()->orderBy('created_at')->orderBy('id')->cursorPaginate($this->perPage($request)),
        );
    }

    /**
     * Create a destination. The response is the only one that includes its signing secret.
     */
    public function store(Request $request, CurrentTeam $currentTeam, CreateDestination $createDestination): JsonResponse
    {
        Gate::authorize('create', [Destination::class, $currentTeam->get()]);

        $validated = $request->validate([
            ...DestinationRules::fields(),
            'http_method' => ['sometimes', ...DestinationRules::fields()['http_method']],
            'timeout_seconds' => ['sometimes', ...DestinationRules::fields()['timeout_seconds']],
            'max_attempts' => ['sometimes', ...DestinationRules::fields()['max_attempts']],
            'custom_headers' => ['nullable', new CustomHeaders],
        ]);

        $destination = $createDestination->handle($currentTeam->get(), $this->normalize($validated));

        return (new DestinationResource($destination->refresh()))
            ->additional(['signing_secret' => $destination->signing_secret])
            ->response()
            ->setStatusCode(201);
    }

    public function show(Destination $destination): DestinationResource
    {
        Gate::authorize('view', $destination);

        return new DestinationResource($destination);
    }

    /**
     * Change a destination. custom_headers, when sent, replaces all of its custom headers.
     */
    public function update(Request $request, Destination $destination): DestinationResource
    {
        Gate::authorize('update', $destination);

        $validated = $request->validate([
            ...$this->sometimes(DestinationRules::fields()),
            'custom_headers' => ['sometimes', 'nullable', new CustomHeaders],
        ]);

        $destination->update($this->normalize($validated));

        return new DestinationResource($destination);
    }

    public function destroy(Destination $destination): Response|JsonResponse
    {
        Gate::authorize('delete', $destination);

        if ($destination->deliveries()->exists()) {
            return response()->json(['message' => 'This destination has deliveries and cannot be deleted.'], 409);
        }

        $destination->delete();

        return response()->noContent();
    }

    /**
     * No custom headers are stored as null.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function normalize(array $attributes): array
    {
        if (array_key_exists('custom_headers', $attributes) && $attributes['custom_headers'] === []) {
            $attributes['custom_headers'] = null;
        }

        return $attributes;
    }
}
