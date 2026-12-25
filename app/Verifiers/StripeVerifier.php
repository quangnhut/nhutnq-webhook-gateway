<?php

namespace App\Verifiers;

use Illuminate\Http\Request;

/**
 * Stripe-Signature: "t=<unix time>,v1=<hex HMAC-SHA256 of "{t}.{body}">", possibly with several v1 values.
 */
class StripeVerifier implements WebhookVerifier
{
    /**
     * Oldest signature timestamp that is accepted, in seconds, to stop replays.
     */
    private const TOLERANCE_SECONDS = 300;

    public function verify(Request $request, string $body, ?string $secret): bool
    {
        $header = $request->header('Stripe-Signature');

        if ($secret === null || ! is_string($header)) {
            return false;
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($key === 't' && $timestamp === null && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || $signatures === [] || $timestamp < now()->getTimestamp() - self::TOLERANCE_SECONDS) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$body, $secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    public function sign(string $body, ?string $secret): array
    {
        if ($secret === null) {
            return [];
        }

        $timestamp = now()->getTimestamp();

        return ['Stripe-Signature' => 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret)];
    }
}
