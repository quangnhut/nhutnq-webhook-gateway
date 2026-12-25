<?php

namespace App\Actions\Deliveries;

use App\Enums\DeliveryStatus;
use App\Enums\DestinationStatus;
use App\Events\DeliveryStatusChanged;
use App\Jobs\DeliverWebhook;
use App\Models\Delivery;
use App\Models\Destination;
use App\Models\Event;
use App\Payloads\EventPayloads;
use App\Support\BlockedAddressException;
use App\Support\OnlyPublicHosts;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Send one HTTP request for a delivery and record the outcome.
 */
class AttemptDelivery
{
    public function __construct(
        private OnlyPublicHosts $onlyPublicHosts,
        private FinishAttempt $finishAttempt,
        private EventPayloads $payloads,
    ) {}

    /**
     * @param  bool  $probe  Send even though the destination's circuit is open, to test whether it has recovered.
     */
    public function handle(string $deliveryId, bool $probe = false): void
    {
        if ($this->overRateLimit($deliveryId)) {
            return;
        }

        $delivery = $this->claim($deliveryId, $probe);

        if ($delivery === null) {
            return;
        }

        Context::add('event_id', $delivery->event_id);

        $event = $delivery->event;
        $body = $this->payloads->body($event);

        if ($body === null) {
            $this->failWithoutPayload($delivery);

            return;
        }

        $destination = $delivery->destination;
        $contentType = $event->content_type ?? 'application/octet-stream';
        $headers = $this->requestHeaders($event, $body, $destination);

        $response = null;
        $error = null;
        $retryable = false;
        $startedAt = hrtime(true);

        try {
            $response = Http::withoutRedirecting()
                ->timeout($destination->timeout_seconds)
                ->withMiddleware($this->onlyPublicHosts)
                ->withHeaders($headers)
                ->withBody($body, $contentType)
                ->send($destination->http_method->value, $destination->url);
        } catch (ConnectionException $exception) {
            // Refused connections, DNS failures and timeouts.
            $error = $exception->getMessage();
            $retryable = true;
        } catch (BlockedAddressException $exception) {
            $error = $exception->getMessage();
        }

        $durationMs = intdiv(hrtime(true) - $startedAt, 1_000_000);
        $status = $response?->status();
        $succeeded = $response?->successful() ?? false;

        if ($response !== null && ! $succeeded) {
            $error = "The destination responded with HTTP {$status}.";
            $retryable = $status === 408 || $status === 429 || $response->serverError();
        }

        $this->finishAttempt->handle($delivery, [
            'request_headers' => $this->withoutSecrets(['Content-Type' => $contentType] + $headers, $destination),
            'response_status' => $status,
            'response_headers' => $response === null ? null : $this->scrubHeaders($response->headers()),
            'response_body_snippet' => $response === null ? null : $this->snippet($response->body()),
            'duration_ms' => $durationMs,
            'error' => $error,
        ], $succeeded, $retryable, $response === null ? null : $this->retryAfterSeconds($response));
    }

    /**
     * The event's payload has expired, so there is nothing to send. This is not an attempt and is not the
     * destination's fault, so its failure count is left alone.
     */
    private function failWithoutPayload(Delivery $delivery): void
    {
        $delivery->update([
            'status' => DeliveryStatus::Failed,
            'next_attempt_at' => null,
            'last_error' => __('The event\'s payload has expired, so it cannot be sent.'),
        ]);

        DeliveryStatusChanged::dispatch($delivery->team_id, $delivery->id, DeliveryStatus::Failed);

        Log::warning('Delivery failed: the event\'s payload has expired.', ['destination_id' => $delivery->destination_id]);
    }

    /**
     * When the destination has had its requests for this second, queue the delivery again
     * shortly. This is not an attempt.
     */
    private function overRateLimit(string $deliveryId): bool
    {
        $delivery = Delivery::query()->with('destination')->find($deliveryId);
        $limit = $delivery?->destination->rate_limit_per_second;

        if ($delivery === null || $limit === null || ! $this->isSendable($delivery)) {
            return false;
        }

        $key = "destination-rate:{$delivery->destination_id}";

        if (RateLimiter::attempt($key, $limit, fn () => true, decaySeconds: 1)) {
            return false;
        }

        DeliverWebhook::forDelivery($delivery)->delay(now()->addSeconds(max(1, RateLimiter::availableIn($key))));

        return true;
    }

    private function isSendable(Delivery $delivery): bool
    {
        return in_array($delivery->status, [DeliveryStatus::Pending, DeliveryStatus::RetryScheduled], true);
    }

    /**
     * Mark the delivery in flight, unless another worker already has it or it is finished.
     * While the destination is not active, the delivery waits as pending instead.
     */
    private function claim(string $deliveryId, bool $probe): ?Delivery
    {
        return DB::transaction(function () use ($deliveryId, $probe) {
            $delivery = Delivery::query()->lockForUpdate()->find($deliveryId);

            if ($delivery === null || ! $this->isSendable($delivery)) {
                return null;
            }

            $destinationStatus = $delivery->destination->status;

            if ($destinationStatus !== DestinationStatus::Active && ! ($probe && $destinationStatus === DestinationStatus::CircuitOpen)) {
                $delivery->update(['status' => DeliveryStatus::Pending, 'next_attempt_at' => null]);

                return null;
            }

            $delivery->update(['status' => DeliveryStatus::InFlight]);
            DeliveryStatusChanged::dispatch($delivery->team_id, $delivery->id, DeliveryStatus::InFlight);

            return $delivery;
        });
    }

    /**
     * The custom headers, then the signing headers, which custom headers cannot replace.
     *
     * @return array<string, string>
     */
    private function requestHeaders(Event $event, string $body, Destination $destination): array
    {
        $timestamp = now()->getTimestamp();
        $secrets = array_filter([$destination->signing_secret, $destination->previous_signing_secret]);

        return array_merge($destination->custom_headers ?? [], [
            'webhook-id' => $event->id,
            'webhook-timestamp' => (string) $timestamp,
            'webhook-signature' => implode(' ', array_map(
                fn (string $secret) => $this->sign($secret, "{$event->id}.{$timestamp}.{$body}"),
                $secrets,
            )),
        ]);
    }

    /**
     * A Standard Webhooks signature: the key is the base64 part of the "whsec_" secret.
     */
    private function sign(string $secret, string $content): string
    {
        $key = base64_decode(Str::after($secret, 'whsec_'));

        return 'v1,'.base64_encode(hash_hmac('sha256', $content, $key, true));
    }

    /**
     * The wait a 429 or 503 response asks for, in seconds or as an HTTP date.
     */
    private function retryAfterSeconds(Response $response): ?int
    {
        $retryAfter = trim($response->header('Retry-After'));

        if (! in_array($response->status(), [429, 503], true) || $retryAfter === '') {
            return null;
        }

        if (ctype_digit($retryAfter)) {
            return (int) $retryAfter;
        }

        $date = strtotime($retryAfter);

        return $date === false ? null : max(0, $date - now()->getTimestamp());
    }

    /**
     * Replace the values of the destination's custom headers, which may hold credentials.
     *
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private function withoutSecrets(array $headers, Destination $destination): array
    {
        foreach (array_keys($destination->custom_headers ?? []) as $name) {
            $headers[$name] = '[redacted]';
        }

        return $headers;
    }

    /**
     * @param  array<string, array<int, string>>  $headers
     * @return array<string, array<int, string>>
     */
    private function scrubHeaders(array $headers): array
    {
        return array_map(fn (array $values) => array_map($this->toText(...), $values), $headers);
    }

    private function snippet(string $body): string
    {
        return $this->toText(substr($body, 0, config('gateway.response_snippet_bytes')));
    }

    /**
     * Make bytes storable in a text or JSON column: valid UTF-8 without null bytes.
     */
    private function toText(string $value): string
    {
        return str_replace("\0", '', mb_scrub($value, 'UTF-8'));
    }
}
