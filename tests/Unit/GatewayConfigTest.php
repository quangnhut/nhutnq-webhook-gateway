<?php

test('gateway config has the roadmap defaults', function () {
    expect(config('gateway'))->toBe([
        'max_body_bytes' => 1_048_576,
        'ingest_rate_limit_per_second' => 50,
        'retry_schedule' => [30, 120, 600, 3600, 21600, 86400],
        'retry_jitter' => 0.2,
        'response_snippet_bytes' => 4096,
        'retention_days' => 30,
        'payload_store' => 'postgres',
        'circuit_breaker_threshold' => 20,
        'circuit_release_per_second' => 5,
        'bulk_replay_max_deliveries' => 10_000,
        'api_rate_limit_per_minute' => 120,
        'health_max_queue_backlog' => 10_000,
        'admin_emails' => [],
        'local_allowed_hosts' => [],
    ]);
});
