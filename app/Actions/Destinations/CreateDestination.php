<?php

namespace App\Actions\Destinations;

use App\Models\Destination;
use App\Models\Team;

class CreateDestination
{
    /**
     * Create a destination with a new signing secret.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function handle(Team $team, array $attributes): Destination
    {
        $destination = new Destination($attributes);
        $destination->signing_secret = Destination::newSigningSecret();

        $team->destinations()->save($destination);

        return $destination;
    }
}
