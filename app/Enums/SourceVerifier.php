<?php

namespace App\Enums;

use App\Verifiers\GithubVerifier;
use App\Verifiers\HmacSha256Verifier;
use App\Verifiers\NoneVerifier;
use App\Verifiers\StripeVerifier;
use App\Verifiers\WebhookVerifier;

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

    /**
     * Get the class that checks this verifier's signatures.
     */
    public function verifier(): WebhookVerifier
    {
        return app(match ($this) {
            self::None => NoneVerifier::class,
            self::HmacSha256 => HmacSha256Verifier::class,
            self::Stripe => StripeVerifier::class,
            self::Github => GithubVerifier::class,
        });
    }
}
