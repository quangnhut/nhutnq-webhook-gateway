<?php

namespace App\Actions\Replays;

use App\Actions\Audit\RecordAudit;
use App\Models\BulkReplay;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Stop a bulk replay: the chunks that have not run create no replays. Replays already
 * created are sent as usual and can be cancelled from the deliveries page.
 */
class CancelBulkReplay
{
    public function __construct(private RecordAudit $recordAudit) {}

    public function handle(BulkReplay $bulkReplay, User $user): void
    {
        if ($bulkReplay->finished_at !== null) {
            return;
        }

        $bulkReplay->batch()?->cancel();

        DB::transaction(function () use ($bulkReplay, $user) {
            $bulkReplay->update(['cancelled_at' => now(), 'finished_at' => now()]);

            $this->recordAudit->handle($user, $bulkReplay->team_id, 'bulk_replay.cancelled', $bulkReplay);
        });
    }
}
