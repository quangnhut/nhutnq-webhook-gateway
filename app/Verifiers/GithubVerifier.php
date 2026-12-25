<?php

namespace App\Verifiers;

use Illuminate\Http\Request;

/**
 * X-Hub-Signature-256: "sha256=" followed by the hex HMAC-SHA256 of the raw body.
 */
class GithubVerifier implements WebhookVerifier
{
    public function verify(Request $request, string $body, ?string $secret): bool
    {
        $signature = $request->header('X-Hub-Signature-256');

        if ($secret === null || ! is_string($signature)) {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $body, $secret), trim($signature));
    }

    public function sign(string $body, ?string $secret): array
    {
        return $secret === null ? [] : ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, $secret)];
    }
}
