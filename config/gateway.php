<?php

return [

    // Largest webhook body the ingest endpoint accepts (1 MB).
    'max_body_bytes' => 1_048_576,

    // Ingest requests each source (ingest token) may send per second before getting 429.
    'ingest_rate_limit_per_second' => (int) env('GATEWAY_INGEST_RATE_LIMIT_PER_SECOND', 50),

    // Seconds to wait before each retry of a failed delivery.
    'retry_schedule' => [30, 120, 600, 3600, 21600, 86400],

    // Each retry delay is moved up or down by up to this fraction (±20 %).
    'retry_jitter' => 0.2,

    // How much of a destination's response body each attempt keeps.
    'response_snippet_bytes' => 4096,

    // Days to keep events, deliveries and attempts. MongoDB payloads expire through a TTL index made by the
    // create_payloads_collection migration: after changing this value, update that index (see the migration).
    'retention_days' => 30,

    // Where new event bodies are stored: "postgres" (the events table) or "mongo" (the payloads collection).
    'payload_store' => env('GATEWAY_PAYLOAD_STORE', 'postgres'),

    // Consecutive failures that open a destination's circuit breaker.
    'circuit_breaker_threshold' => 20,

    // Waiting deliveries sent per second after a circuit closes, for destinations without a rate limit.
    'circuit_release_per_second' => 5,

    // Most deliveries one bulk replay may send again.
    'bulk_replay_max_deliveries' => 10_000,

    // API requests each token may make per minute.
    'api_rate_limit_per_minute' => 120,

    // Jobs that may wait, ready to run, in the queues before /up reports the queue as failing.
    'health_max_queue_backlog' => 10_000,

    // People who may open Horizon and Pulse outside local, by email, e.g. "ops@example.com,dev@example.com".
    'admin_emails' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('GATEWAY_ADMIN_EMAILS', ''))))),

    // Internal hosts that destinations may use outside production, e.g. "laravel.test" in Sail or the
    // receivers of the load test. Ignored when APP_ENV=production.
    'local_allowed_hosts' => array_values(array_filter(explode(',', (string) env('GATEWAY_LOCAL_ALLOWED_HOSTS', '')))),

];
