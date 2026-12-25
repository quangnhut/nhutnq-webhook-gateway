<?php

namespace App\Actions\Sources;

use App\Actions\Ingest\IngestResult;
use App\Actions\Ingest\IngestWebhook;
use App\Models\Source;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Send a sample webhook to a source through the same ingest action as a real one: it is verified, stored and
 * routed to the source's connections. It is signed with the source's verifier secret, as a provider would sign it.
 */
class SendTestEvent
{
    public function __construct(private IngestWebhook $ingestWebhook) {}

    public function handle(Source $source): IngestResult
    {
        $id = 'evt_test_'.Str::lower((string) Str::ulid());

        $body = (string) json_encode([
            'id' => $id,
            'type' => 'gateway.test',
            'created_at' => now()->toIso8601String(),
            'data' => ['message' => 'Test event sent from the webhook gateway.'],
        ]);

        $request = Request::create($source->ingestUrl(), 'POST', content: $body);
        $request->headers->add([
            'Content-Type' => 'application/json',
            'User-Agent' => 'Webhook-Gateway-Test',
            ...$source->verifier->verifier()->sign($body, $source->verifier_secret),
        ]);

        if ($source->idempotency_header !== null) {
            $request->headers->set($source->idempotency_header, $id);
        }

        return $this->ingestWebhook->handle($source->ingest_token, $request);
    }
}
