<?php

namespace App\Actions\Deliveries;

use App\Enums\DeliveryStatus;
use App\Enums\DestinationStatus;
use App\Enums\TeamPermission;
use App\Enums\TeamRole;
use App\Events\DeliveryStatusChanged;
use App\Jobs\DeliverWebhook;
use App\Jobs\ReleaseWaitingDeliveries;
use App\Models\Delivery;
use App\Models\Destination;
use App\Notifications\Destinations\CircuitClosed;
use App\Notifications\Destinations\CircuitOpened;
use Closure;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification as NotificationFacade;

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

            DeliveryStatusChanged::dispatch($delivery->team_id, $delivery->id, $delivery->status);
            $this->logAttempt($delivery, $attempt);

            if ($nextAttemptAt !== null) {
                DeliverWebhook::forDelivery($delivery)->delay($nextAttemptAt)->afterCommit();
            }

            $succeeded ? $this->recordSuccess($delivery->destination_id) : $this->recordFailure($delivery->destination_id);
        });
    }

    /**
     * One log line per attempt, with what was learned about the destination. Never bodies, headers or secrets.
     *
     * @param  array{response_status: ?int, duration_ms: ?int, error: ?string}  $attempt
     */
    private function logAttempt(Delivery $delivery, array $attempt): void
    {
        $context = [
            'destination_id' => $delivery->destination_id,
            'attempt' => $delivery->attempt_count,
            'status_code' => $attempt['response_status'],
            'duration_ms' => $attempt['duration_ms'],
        ];

        match ($delivery->status) {
            DeliveryStatus::Succeeded => Log::info('Delivery succeeded.', $context),
            DeliveryStatus::RetryScheduled => Log::warning('Delivery attempt failed, retry scheduled.', $context + [
                'error' => $attempt['error'],
                'next_attempt_at' => $delivery->next_attempt_at?->toIso8601String(),
            ]),
            default => Log::warning('Delivery failed for good.', $context + ['error' => $attempt['error']]),
        };
    }

    /**
     * Reset the failure count, and close the circuit if it was open: this was its probe.
     */
    private function recordSuccess(string $destinationId): void
    {
        Destination::query()->whereKey($destinationId)->where('consecutive_failures', '>', 0)->update(['consecutive_failures' => 0]);

        $closed = Destination::query()
            ->whereKey($destinationId)
            ->where('status', DestinationStatus::CircuitOpen)
            ->update(['status' => DestinationStatus::Active, 'circuit_opened_at' => null]);

        if ($closed === 1) {
            Log::info('Circuit closed: the probe delivery succeeded.', ['destination_id' => $destinationId]);
            ReleaseWaitingDeliveries::dispatch($destinationId)->afterCommit();
            $this->notifyManagers($destinationId, fn (Destination $destination) => new CircuitClosed($destination));
        }
    }

    /**
     * Count the failure, and open the circuit when the destination reaches the threshold.
     */
    private function recordFailure(string $destinationId): void
    {
        Destination::query()->whereKey($destinationId)->increment('consecutive_failures');

        $opened = Destination::query()
            ->whereKey($destinationId)
            ->where('status', DestinationStatus::Active)
            ->where('consecutive_failures', '>=', config('gateway.circuit_breaker_threshold'))
            ->update(['status' => DestinationStatus::CircuitOpen, 'circuit_opened_at' => now()]);

        if ($opened === 1) {
            Log::warning('Circuit opened: the destination failed too many times in a row.', ['destination_id' => $destinationId]);
            $this->notifyManagers($destinationId, fn (Destination $destination) => new CircuitOpened($destination));
        }
    }

    /**
     * Email the team members who can manage the destination, once the change is committed.
     *
     * @param  Closure(Destination): Notification  $notification
     */
    private function notifyManagers(string $destinationId, Closure $notification): void
    {
        DB::afterCommit(function () use ($destinationId, $notification) {
            $destination = Destination::query()->with('team')->findOrFail($destinationId);
            $roles = array_filter(TeamRole::cases(), fn (TeamRole $role) => $role->hasPermission(TeamPermission::ManageWebhooks));

            $managers = $destination->team->members()
                ->wherePivotIn('role', array_map(fn (TeamRole $role) => $role->value, $roles))
                ->get();

            NotificationFacade::send($managers, $notification($destination));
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
