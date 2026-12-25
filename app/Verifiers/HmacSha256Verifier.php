<?php

namespace App\Verifiers;

use Illuminate\Http\Request;

/**
 * X-Signature: the hex HMAC-SHA256 of the raw body.
 */
class HmacSha256Verifier implements WebhookVerifier
{
    public function verify(Request $request, string $body, ?string $secret): bool
    {
        $signature = $request->header('X-Signature');

        if ($secret === null || ! is_string($signature)) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $body, $secret), strtolower(trim($signature)));
    }

    public function sign(string $body, ?string $secret): array
    {
        return $secret === null ? [] : ['X-Signature' => hash_hmac('sha256', $body, $secret)];
    }
}
