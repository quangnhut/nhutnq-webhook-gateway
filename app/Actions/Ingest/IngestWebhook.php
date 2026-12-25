<?php

namespace App\Actions\Ingest;

use App\Jobs\RouteEvent;
use App\Models\Event;
use App\Models\Source;
use App\Payloads\PayloadStore;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;

class IngestWebhook
{
    /**
     * Headers that carry credentials of the sender, which are never stored.
     */
    private const REMOVED_HEADERS = ['authorization', 'cookie', 'proxy-authorization'];

    /**
     * Longest idempotency header value that is accepted (the column holds 255 characters).
     */
    private const MAX_IDEMPOTENCY_KEY_LENGTH = 255;

    public function __construct(private PayloadStore $payloads) {}

    /**
     * Verify, store and queue one received webhook. Makes no outbound HTTP calls.
     */
    public function handle(string $token, Request $request): IngestResult
    {
        $source = Source::query()->where('ingest_token', $token)->where('is_active', true)->first();

        if ($source === null) {
            return new IngestResult(404);
        }

        $maxBytes = config('gateway.max_body_bytes');

        if ((int) $request->header('Content-Length', '0') > $maxBytes) {
            return new IngestResult(413);
        }

        $body = $request->getContent();

        if (strlen($body) > $maxBytes) {
            return new IngestResult(413);
        }

        if (! $source->verifier->verifier()->verify($request, $body, $source->verifier_secret)) {
            return new IngestResult(401);
        }

        $idempotencyKey = $this->idempotencyKey($source, $request, $body);

        if (strlen($idempotencyKey) > self::MAX_IDEMPOTENCY_KEY_LENGTH) {
            return new IngestResult(400);
        }

        try {
            $event = DB::transaction(function () use ($source, $request, $body, $idempotencyKey): Event {
                $event = new Event([
                    'source_id' => $source->id,
                    'idempotency_key' => $idempotencyKey,
                    'method' => $request->getMethod(),
                    'headers' => $this->storedHeaders($request),
                    'content_type' => $request->header('Content-Type'),
                    'size_bytes' => strlen($body),
                    'source_ip' => $request->ip(),
                    'received_at' => now(),
                ]);
                $event->team_id = $source->team_id;
                $this->payloads->put($event, $body);

                // Logs from here on, and from the jobs this request queues, carry the event id.
                Context::add('event_id', $event->id);

                RouteEvent::dispatch($event->id)->afterCommit();

                return $event;
            });
        } catch (UniqueConstraintViolationException) {
            $existingId = Event::query()
                ->where('source_id', $source->id)
                ->where('idempotency_key', $idempotencyKey)
                ->value('id');

            return new IngestResult(200, $existingId);
        }

        return new IngestResult(202, $event->id);
    }

    /**
     * The configured idempotency header's value when present, otherwise the body's sha256.
     */
    private function idempotencyKey(Source $source, Request $request, string $body): string
    {
        $headerValue = $source->idempotency_header === null ? null : $request->header($source->idempotency_header);

        return filled($headerValue) ? $headerValue : hash('sha256', $body);
    }

    /**
     * The request headers without credentials. Values that are not valid UTF-8 are scrubbed so they can be stored as JSON.
     *
     * @return array<string, list<string>>
     */
    private function storedHeaders(Request $request): array
    {
        $headers = [];

        foreach ($request->headers->all() as $name => $values) {
            if (in_array($name, self::REMOVED_HEADERS, true)) {
                continue;
            }

            $headers[$name] = array_map(fn (?string $value) => mb_scrub((string) $value, 'UTF-8'), $values);
        }

        return $headers;
    }
}
