<?php

namespace App\Enums;

enum SourceVerifier: string
{
    case None = 'none';
    case HmacSha256 = 'hmac_sha256';
    case Stripe = 'stripe';
    case Github = 'github';

    /**
     * Get the display label for the verifier.
     */
    public function label(): string
    {
        return match ($this) {
            self::None => 'None',
            self::HmacSha256 => 'HMAC SHA-256',
            self::Stripe => 'Stripe',
            self::Github => 'GitHub',
        };
    }
}
