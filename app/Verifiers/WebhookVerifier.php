<?php

namespace App\Verifiers;

use Illuminate\Http\Request;

interface WebhookVerifier
{
    /**
     * Determine whether the request was signed by the provider holding the secret.
     */
    public function verify(Request $request, string $body, ?string $secret): bool;

    /**
     * The headers a provider holding the secret would send with the body. Empty without a secret.
     *
     * @return array<string, string>
     */
    public function sign(string $body, ?string $secret): array;
}
