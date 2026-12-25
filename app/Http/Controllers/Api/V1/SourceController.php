<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Sources\CreateSource;
use App\Enums\SourceVerifier;
use App\Http\Resources\V1\SourceResource;
use App\Models\Source;
use App\Rules\SourceRules;
use App\Support\CurrentTeam;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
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

    public function store(Request $request, CurrentTeam $currentTeam, CreateSource $createSource): JsonResponse
    {
        Gate::authorize('create', [Source::class, $currentTeam->get()]);

        $rules = SourceRules::fields();
        $rules['verifier_secret'][] = 'required_unless:verifier,'.SourceVerifier::None->value;

        $source = $createSource->handle($currentTeam->get(), $this->normalize($request->validate($rules)));

        return (new SourceResource($source->refresh()))->response()->setStatusCode(201);
    }

    public function show(Source $source): SourceResource
    {
        Gate::authorize('view', $source);

        return new SourceResource($source);
    }

    public function update(Request $request, Source $source): SourceResource
    {
        Gate::authorize('update', $source);

        $verifier = (string) $request->input('verifier', $source->verifier->value);
        $hasStoredSecret = $source->verifier->value === $verifier && $source->verifier_secret !== null;

        $rules = $this->sometimes(SourceRules::fields());

        // A verifier without a stored secret needs one in this request, even when the field is left out.
        if ($verifier !== SourceVerifier::None->value && ! $hasStoredSecret) {
            $rules['verifier_secret'] = ['required', ...SourceRules::fields()['verifier_secret']];
        }

        $source->update($this->normalize($request->validate($rules)));

        return new SourceResource($source);
    }

    public function destroy(Source $source): Response|JsonResponse
    {
        Gate::authorize('delete', $source);

        if ($source->events()->exists()) {
            return response()->json(['message' => 'This source has received events. Deactivate it instead.'], 409);
        }

        $source->delete();

        return response()->noContent();
    }

    /**
     * A "none" verifier has no secret, and a blank idempotency header means none.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function normalize(array $attributes): array
    {
        if (($attributes['verifier'] ?? null) === SourceVerifier::None->value) {
            $attributes['verifier_secret'] = null;
        }

        if (array_key_exists('idempotency_header', $attributes) && blank($attributes['idempotency_header'])) {
            $attributes['idempotency_header'] = null;
        }

        return $attributes;
    }
}
