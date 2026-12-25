<?php

namespace App\Verifiers;

use Illuminate\Http\Request;

/**
 * Accepts every request: the secret ingest URL is the only protection.
 */
class NoneVerifier implements WebhookVerifier
{
    public function verify(Request $request, string $body, ?string $secret): bool
    {
        return true;
    }

    public function sign(string $body, ?string $secret): array
    {
        return [];
    }
}
