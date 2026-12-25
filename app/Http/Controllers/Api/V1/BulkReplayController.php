<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Replays\BulkReplayRejected;
use App\Actions\Replays\CancelBulkReplay;
use App\Actions\Replays\StartBulkReplay;
use App\Enums\DeliveryStatus;
use App\Http\Resources\V1\BulkReplayResource;
use App\Models\BulkReplay;
use App\Models\Delivery;
use App\Support\CurrentTeam;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class BulkReplayController extends ApiController
{
    /**
     * Replay every delivery that matches the filters and was not replayed before. One bulk replay runs per team.
     */
    public function store(Request $request, CurrentTeam $currentTeam, StartBulkReplay $startBulkReplay): JsonResponse
    {
        Gate::authorize('manage', [Delivery::class, $currentTeam->get()]);

        /** @var array{source_id?: string, destination_id?: string, status?: string, from?: string, to?: string} $filters */
        $filters = $request->validate([
            'source_id' => ['sometimes', 'string', 'max:26'],
            'destination_id' => ['sometimes', 'string', 'max:26'],
            'status' => ['sometimes', Rule::enum(DeliveryStatus::class)],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
        ]);

        try {
            $bulkReplay = $startBulkReplay->handle($currentTeam->get(), $request->user(), $filters);
        } catch (BulkReplayRejected $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return (new BulkReplayResource($bulkReplay->refresh()))->response()->setStatusCode(202);
    }

    public function show(BulkReplay $bulkReplay, CurrentTeam $currentTeam): BulkReplayResource
    {
        Gate::authorize('viewAny', [Delivery::class, $currentTeam->get()]);

        return new BulkReplayResource($bulkReplay);
    }

    /**
     * Stop a running bulk replay. Replays already created are still delivered.
     */
    public function cancel(Request $request, BulkReplay $bulkReplay, CurrentTeam $currentTeam, CancelBulkReplay $cancelBulkReplay): BulkReplayResource|JsonResponse
    {
        Gate::authorize('manage', [Delivery::class, $currentTeam->get()]);

        if ($bulkReplay->finished_at !== null) {
            return response()->json(['message' => 'This bulk replay has already finished.'], 409);
        }

        $cancelBulkReplay->handle($bulkReplay, $request->user());

        return new BulkReplayResource($bulkReplay->refresh());
    }
}
