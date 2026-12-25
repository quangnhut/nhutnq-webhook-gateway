<?php

namespace App\Actions\Destinations;

use App\Actions\Audit\RecordAudit;
use App\Models\Destination;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class RotateSigningSecret
{
    public function __construct(private RecordAudit $recordAudit) {}

    /**
     * Replace the signing secret and keep the old one as the previous secret,
     * so receivers can accept both while they switch over. Returns the new secret.
     */
    public function handle(Destination $destination, User $user): string
    {
        $secret = Destination::newSigningSecret();

        DB::transaction(function () use ($destination, $user, $secret) {
            $destination->forceFill([
                'previous_signing_secret' => $destination->signing_secret,
                'signing_secret' => $secret,
            ])->save();

            $this->recordAudit->handle($user, $destination->team_id, 'destination.signing_secret_rotated', $destination);
        });

        return $secret;
    }
}
