<?php

namespace App\Console\Commands;

use App\Actions\Retention\PruneOldRecords;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('retention:prune')]
#[Description('Delete attempts, finished deliveries and events older than the retention period')]
class PruneOldRecordsCommand extends Command
{
    public function handle(PruneOldRecords $prune): int
    {
        $result = $prune->handle();

        $this->info("Deleted {$result['attempts']} attempts, {$result['deliveries']} deliveries and {$result['events']} events.");

        return self::SUCCESS;
    }
}
