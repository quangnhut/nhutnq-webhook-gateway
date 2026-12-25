<?php

namespace App\Actions\Health;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use MongoDB\Laravel\Connection;
use Throwable;

/**
 * Check what the gateway needs to take in and deliver webhooks: PostgreSQL, Redis, MongoDB when it holds the
 * payloads, and a queue backlog small enough that deliveries are not falling behind.
 */
class CheckHealth
{
    /**
     * The queues Horizon works, as in config/horizon.php.
     */
    private const QUEUES = ['ingest-routing', 'default', 'deliveries', 'replays'];

    /**
     * @return array<string, bool> Each check's name and whether it passed.
     */
    public function handle(): array
    {
        $checks = [
            'database' => fn () => DB::connection()->select('select 1') !== [],
            'redis' => fn () => (bool) Redis::connection()->ping(),
            'queue' => fn () => $this->backlog() <= config('gateway.health_max_queue_backlog'),
        ];

        if (config('gateway.payload_store') === 'mongo') {
            $checks['mongodb'] = function () {
                /** @var Connection $connection */
                $connection = DB::connection('mongodb');

                return $connection->getDatabase()->command(['ping' => 1])->toArray()[0]['ok'] == 1;
            };
        }

        return array_map($this->passes(...), $checks);
    }

    /**
     * Jobs ready to run that no worker has picked up yet. Delayed retries are not counted.
     */
    private function backlog(): int
    {
        return array_sum(array_map(fn (string $queue) => Queue::pendingSize($queue), self::QUEUES));
    }

    /**
     * Run a check. A check that throws has failed; the exception is reported, so the reason is in the logs.
     *
     * @param  callable(): bool  $check
     */
    private function passes(callable $check): bool
    {
        try {
            return $check();
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }
}
