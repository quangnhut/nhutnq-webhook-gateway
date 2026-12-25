<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Deliveries\CancelDeliveries;
use App\Actions\Replays\PayloadExpired;
use App\Actions\Replays\ReplayEvent;
use App\Enums\DeliveryStatus;
use App\Http\Resources\V1\DeliveryResource;
use App\Models\Delivery;
use App\Models\Destination;
use App\Support\CurrentTeam;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class DeliveryController extends ApiController
{
    /**
     * List deliveries, newest first.
     */
    public function index(Request $request, CurrentTeam $currentTeam): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', [Delivery::class, $currentTeam->get()]);

        /** @var array{source_id?: string, destination_id?: string, status?: string, from?: string, to?: string} $filters */
        $filters = $request->validate([
            'source_id' => ['sometimes', 'string', 'max:26'],
            'destination_id' => ['sometimes', 'string', 'max:26'],
            'status' => ['sometimes', Rule::enum(DeliveryStatus::class)],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
        ]);

        return DeliveryResource::collection(
            Delivery::query()
                ->matching($filters)
                ->latest()
                ->orderByDesc('id')
                ->cursorPaginate($this->perPage($request)),
        );
    }

    public function show(Delivery $delivery): DeliveryResource
    {
        Gate::authorize('view', $delivery);

        return new DeliveryResource($delivery->load(['attempts' => fn ($query) => $query->orderBy('attempt_number')]));
    }

    /**
     * Send the delivery's event again, as a new delivery, to the same destination or to another destination of
     * the team given as destination_id.
     */
    public function replay(Request $request, Delivery $delivery, CurrentTeam $currentTeam, ReplayEvent $replayEvent): JsonResponse
    {
        Gate::authorize('replay', $delivery);

        $validated = $request->validate([
            'destination_id' => ['sometimes', 'string', Rule::exists('destinations', 'id')->where('team_id', $currentTeam->id())],
        ]);

        $destinationId = $validated['destination_id'] ?? $delivery->destination_id;

        try {
            $replay = $destinationId === $delivery->destination_id
                ? $replayEvent->handle($delivery->event, $delivery->destination, $request->user(), replayOf: $delivery)
                : $replayEvent->handle($delivery->event, Destination::query()->whereKey($destinationId)->firstOrFail(), $request->user());
        } catch (PayloadExpired $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return (new DeliveryResource($replay->refresh()))->response()->setStatusCode(202);
    }

    /**
     * Cancel a delivery that is waiting to be sent: pending or retry_scheduled.
     */
    public function cancel(Request $request, Delivery $delivery, CurrentTeam $currentTeam, CancelDeliveries $cancelDeliveries): DeliveryResource|JsonResponse
    {
        Gate::authorize('manage', [Delivery::class, $currentTeam->get()]);

        if ($cancelDeliveries->handle($currentTeam->get(), $request->user(), [$delivery->id]) === 0) {
            return response()->json(['message' => 'Only a pending or retry_scheduled delivery can be cancelled.'], 409);
        }

        return new DeliveryResource($delivery->refresh());
    }
}
