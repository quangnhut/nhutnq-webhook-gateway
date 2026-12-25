<?php

namespace App\Actions\Replays;

use App\Actions\Audit\RecordAudit;
use App\Jobs\ReplayDeliveriesChunk;
use App\Models\BulkReplay;
use App\Models\Delivery;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Send again every delivery of a team that matches the filters, 500 per job on the replays queue.
 */
class StartBulkReplay
{
    private const CHUNK_SIZE = 500;

    public function __construct(private RecordAudit $recordAudit) {}

    /**
     * The deliveries a bulk replay with these filters would send again. Deliveries that
     * were already replayed are left out, so only the latest of each one is sent.
     *
     * @param  array{source_id?: string|null, destination_id?: string|null, status?: string|null, from?: string|null, to?: string|null}  $filters
     * @return Builder<Delivery>
     */
    public function query(Team $team, array $filters): Builder
    {
        return Delivery::query()
            ->where('team_id', $team->id)
            ->matching($filters)
            ->whereDoesntHave('replays');
    }

    /**
     * @param  array{source_id?: string|null, destination_id?: string|null, status?: string|null, from?: string|null, to?: string|null}  $filters
     *
     * @throws BulkReplayRejected
     */
    public function handle(Team $team, User $user, array $filters): BulkReplay
    {
        $max = (int) config('gateway.bulk_replay_max_deliveries');

        // The deliveries are chosen now, so later changes do not change what is replayed.
        $ids = $this->query($team, $filters)->orderBy('created_at')->orderBy('id')->limit($max + 1)->pluck('id')->all();

        if ($ids === []) {
            throw new BulkReplayRejected(__('No deliveries match these filters.'));
        }

        if (count($ids) > $max) {
            throw new BulkReplayRejected(__('More than :max deliveries match these filters. Narrow them and try again.', ['max' => number_format($max)]));
        }

        $bulkReplay = $this->create($team, $user, $filters, count($ids));

        try {
            $jobs = array_map(
                fn (array $chunk) => new ReplayDeliveriesChunk($team->id, $user->id, $chunk),
                array_chunk($ids, self::CHUNK_SIZE),
            );
            $bulkReplayId = $bulkReplay->id;

            $batch = Bus::batch($jobs)
                ->name("bulk-replay:{$bulkReplayId}")
                ->onQueue('replays')
                ->allowFailures()
                ->finally(fn () => BulkReplay::query()->withoutGlobalScopes()->whereKey($bulkReplayId)->whereNull('finished_at')->update(['finished_at' => now()]))
                ->dispatch();
        } catch (Throwable $exception) {
            $bulkReplay->update(['finished_at' => now()]);

            throw $exception;
        }

        $bulkReplay->update(['batch_id' => $batch->id]);

        return $bulkReplay;
    }

    /**
     * @param  array{source_id?: string|null, destination_id?: string|null, status?: string|null, from?: string|null, to?: string|null}  $filters
     */
    private function create(Team $team, User $user, array $filters, int $total): BulkReplay
    {
        try {
            return DB::transaction(function () use ($team, $user, $filters, $total) {
                $bulkReplay = new BulkReplay(['user_id' => $user->id, 'filters' => $filters, 'total' => $total]);
                $bulkReplay->team_id = $team->id;
                $bulkReplay->save();

                $this->recordAudit->handle($user, $team->id, 'bulk_replay.started', $bulkReplay, ['total' => $total, 'filters' => $filters]);

                return $bulkReplay;
            });
        } catch (UniqueConstraintViolationException) {
            throw new BulkReplayRejected(__('A bulk replay is already running for this team. Wait for it to finish or cancel it.'));
        }
    }
}
