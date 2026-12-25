<?php

namespace App\Actions\Sources;

use App\Models\Source;

class RotateIngestToken
{
    /**
     * Replace the source's ingest token. The old ingest URL stops working at once.
     */
    public function handle(Source $source): void
    {
        $source->forceFill(['ingest_token' => Source::newIngestToken()])->save();
    }
}
