<?php

namespace App\Verifiers;

use Illuminate\Http\Request;

interface WebhookVerifier
{
    /**
     * Determine whether the request was signed by the provider holding the secret.
     */
    public function verify(Request $request, string $body, ?string $secret): bool;
}
