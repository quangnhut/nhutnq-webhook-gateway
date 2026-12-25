<?php

namespace App\Actions\Deliveries;

use App\Enums\DeliveryStatus;
use App\Jobs\DeliverWebhook;
use App\Models\Delivery;
use Illuminate\Support\Facades\DB;

/**
 * Save an attempt and move its delivery on: succeeded, retry scheduled, or failed.
 */
class FinishAttempt
{
    /**
     * Longest wait a Retry-After header can ask for.
     */
    private const MAX_RETRY_AFTER_SECONDS = 86_400;

    /**
     * @param  array{request_headers: array<string, string>, response_status: ?int, response_headers: ?array<string, array<int, string>>, response_body_snippet: ?string, duration_ms: ?int, error: ?string}  $attempt
     */
    public function handle(Delivery $delivery, array $attempt, bool $succeeded, bool $retryable, ?int $retryAfterSeconds = null): void
    {
        DB::transaction(function () use ($delivery, $attempt, $succeeded, $retryable, $retryAfterSeconds) {
            $attemptNumber = $delivery->attempt_count + 1;

            $delivery->attempts()->create([
                ...$attempt,
                'attempt_number' => $attemptNumber,
                'attempted_at' => now(),
            ]);

            $nextAttemptAt = ! $succeeded && $retryable && $attemptNumber < $delivery->destination->max_attempts
                ? now()->addSeconds($this->retryDelay($attemptNumber, $retryAfterSeconds))
                : null;

            $delivery->update([
                'status' => match (true) {
                    $succeeded => DeliveryStatus::Succeeded,
                    $nextAttemptAt !== null => DeliveryStatus::RetryScheduled,
                    default => DeliveryStatus::Failed,
                },
                'attempt_count' => $attemptNumber,
                'next_attempt_at' => $nextAttemptAt,
                'last_status_code' => $attempt['response_status'],
                'last_error' => $attempt['error'],
                'delivered_at' => $succeeded ? now() : null,
            ]);

            if ($nextAttemptAt !== null) {
                DeliverWebhook::dispatch($delivery->id)->delay($nextAttemptAt)->afterCommit();
            }
        });
    }

    /**
     * The scheduled delay after this attempt, moved by the jitter, or the destination's
     * Retry-After when that is longer.
     */
    private function retryDelay(int $attemptNumber, ?int $retryAfterSeconds): int
    {
        /** @var array<int, int> $schedule */
        $schedule = config('gateway.retry_schedule');
        $scheduled = $schedule[min($attemptNumber, count($schedule)) - 1];
        $jitter = config('gateway.retry_jitter') * random_int(-1000, 1000) / 1000;
        $delay = (int) round($scheduled * (1 + $jitter));

        return max($delay, min($retryAfterSeconds ?? 0, self::MAX_RETRY_AFTER_SECONDS));
    }
}
