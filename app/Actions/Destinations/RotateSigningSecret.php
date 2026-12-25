<?php

namespace App\Actions\Destinations;

use App\Models\Destination;

class RotateSigningSecret
{
    /**
     * Replace the signing secret and keep the old one as the previous secret,
     * so receivers can accept both while they switch over. Returns the new secret.
     */
    public function handle(Destination $destination): string
    {
        $secret = Destination::newSigningSecret();

        $destination->forceFill([
            'previous_signing_secret' => $destination->signing_secret,
            'signing_secret' => $secret,
        ])->save();

        return $secret;
    }
}
