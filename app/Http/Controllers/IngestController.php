<?php

namespace App\Http\Controllers;

use App\Actions\Ingest\IngestWebhook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IngestController extends Controller
{
    private const MESSAGES = [
        400 => 'Idempotency key too long.',
        401 => 'Invalid signature.',
        404 => 'Not found.',
        413 => 'Payload too large.',
    ];

    /**
     * Receive a webhook for the source with the given ingest token.
     */
    public function __invoke(string $token, Request $request, IngestWebhook $ingestWebhook): JsonResponse
    {
        $result = $ingestWebhook->handle($token, $request);

        if ($result->eventId !== null) {
            return response()->json(['id' => $result->eventId], $result->status);
        }

        return response()->json(['message' => self::MESSAGES[$result->status]], $result->status);
    }
}
