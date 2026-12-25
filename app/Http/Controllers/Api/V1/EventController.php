<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\DeliveryStatus;
use App\Http\Resources\V1\EventResource;
use App\Models\Event;
use App\Support\CurrentTeam;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class EventController extends ApiController
{
    /**
     * List events, newest first. "status" keeps events with a delivery in that status; "none" keeps events
     * without deliveries. "search" matches an exact event id or idempotency key.
     */
    public function index(Request $request, CurrentTeam $currentTeam): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', [Event::class, $currentTeam->get()]);

        /** @var array{source_id?: string, status?: string, from?: string, to?: string, search?: string} $filters */
        $filters = $request->validate([
            'source_id' => ['sometimes', 'string', 'max:26'],
            'status' => ['sometimes', Rule::in([...array_column(DeliveryStatus::cases(), 'value'), 'none'])],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'search' => ['sometimes', 'string', 'max:255'],
        ]);

        return EventResource::collection(
            Event::query()
                ->select(['id', 'team_id', 'source_id', 'idempotency_key', 'method', 'headers', 'content_type', 'size_bytes', 'source_ip', 'received_at'])
                ->matching($filters)
                ->orderByDesc('received_at')
                ->orderByDesc('id')
                ->cursorPaginate($this->perPage($request)),
        );
    }

    public function show(Event $event): EventResource
    {
        Gate::authorize('view', $event);

        return new EventResource($event->load(['deliveries' => fn ($query) => $query->oldest()->orderBy('id')]));
    }
}
