<?php

namespace App\Actions\Ingest;

/**
 * The HTTP status for an ingest request, and the event id when one was stored or found.
 */
final readonly class IngestResult
{
    public function __construct(
        public int $status,
        public ?string $eventId = null,
    ) {}
}
