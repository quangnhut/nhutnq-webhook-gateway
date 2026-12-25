<?php

namespace App\Console\Commands;

use App\Actions\Payloads\MovePayloadToMongo;
use App\Actions\Payloads\PayloadMismatch;
use App\Models\Event;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

#[Signature('payloads:migrate-to-mongo {--chunk=500 : Events to look up at a time}')]
#[Description('Move event bodies from PostgreSQL to MongoDB, checking each copy. Safe to stop and run again.')]
class MigratePayloadsToMongoCommand extends Command
{
    public function handle(MovePayloadToMongo $move): int
    {
        $cutoff = now()->subDays(config('gateway.retention_days'));
        $moved = 0;
        $mismatched = [];

        $this->inPostgres()->where('received_at', '>=', $cutoff)->select('id')->chunkById(
            max(1, (int) $this->option('chunk')),
            function (Collection $events) use ($move, &$moved, &$mismatched) {
                foreach ($events as $event) {
                    try {
                        $moved += (int) $move->handle($event->id);
                    } catch (PayloadMismatch $exception) {
                        $mismatched[] = $event->id;
                        $this->error($exception->getMessage());
                    }
                }

                $this->line("Moved {$moved} bodies so far.");
            },
        );

        $old = $this->inPostgres()->where('received_at', '<', $cutoff)->count();

        $this->info("Moved {$moved} bodies to MongoDB.");

        if ($old > 0) {
            $this->line("Left {$old} bodies older than the retention period in PostgreSQL: in MongoDB they would expire at once.");
        }

        if ($mismatched !== []) {
            $this->error(count($mismatched).' bodies did not match after copying and were left in PostgreSQL. Run the command again to retry them.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Events whose body is still in the events table.
     *
     * @return Builder<Event>
     */
    private function inPostgres(): Builder
    {
        return Event::query()->whereNull('payload_ref')->whereNotNull('body');
    }
}
