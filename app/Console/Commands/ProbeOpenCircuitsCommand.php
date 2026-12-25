<?php

namespace App\Console\Commands;

use App\Actions\Destinations\ProbeOpenCircuits;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('destinations:probe')]
#[Description('Send one waiting delivery to each destination whose circuit is open')]
class ProbeOpenCircuitsCommand extends Command
{
    public function handle(ProbeOpenCircuits $probe): int
    {
        $this->info("Probed {$probe->handle()} destinations.");

        return self::SUCCESS;
    }
}
