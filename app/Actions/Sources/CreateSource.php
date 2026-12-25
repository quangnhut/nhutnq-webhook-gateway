<?php

namespace App\Actions\Sources;

use App\Models\Source;
use App\Models\Team;

class CreateSource
{
    /**
     * Create a source with a new ingest token.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function handle(Team $team, array $attributes): Source
    {
        $source = new Source($attributes);
        $source->ingest_token = Source::newIngestToken();

        $team->sources()->save($source);

        return $source;
    }
}
