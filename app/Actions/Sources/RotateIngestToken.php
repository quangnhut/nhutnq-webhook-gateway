<?php

namespace App\Actions\Sources;

use App\Actions\Audit\RecordAudit;
use App\Models\Source;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class RotateIngestToken
{
    public function __construct(private RecordAudit $recordAudit) {}

    /**
     * Replace the source's ingest token. The old ingest URL stops working at once.
     */
    public function handle(Source $source, User $user): void
    {
        DB::transaction(function () use ($source, $user) {
            $source->forceFill(['ingest_token' => Source::newIngestToken()])->save();

            $this->recordAudit->handle($user, $source->team_id, 'source.ingest_token_rotated', $source);
        });
    }
}
