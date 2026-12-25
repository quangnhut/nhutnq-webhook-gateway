<?php

namespace App\Console\Commands;

use App\Actions\Deliveries\SweepDeliveries;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('deliveries:sweep')]
#[Description('Queue overdue deliveries again and finish attempts whose worker stopped')]
class SweepDeliveriesCommand extends Command
{
    public function handle(SweepDeliveries $sweep): int
    {
        $result = $sweep->handle();

        $this->info("Queued {$result['requeued']} overdue deliveries, finished {$result['unstuck']} stuck attempts.");

        return self::SUCCESS;
    }
}
