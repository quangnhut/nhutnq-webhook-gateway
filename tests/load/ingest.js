// k6 load test for the ingest endpoint: a constant 200 requests per second for 5 minutes.
// Run it inside the load test stack (docker-compose.loadtest.yml, see docs/load-test.md):
//   docker compose ... run --rm -e INGEST_TOKEN=<token> k6
// RATE and DURATION override the defaults, e.g. -e RATE=50 -e DURATION=30s for a short trial.

import http from 'k6/http';
import { check } from 'k6';
import { Counter } from 'k6/metrics';

const accepted = new Counter('webhooks_accepted');

export const options = {
    scenarios: {
        ingest: {
            executor: 'constant-arrival-rate',
            rate: Number(__ENV.RATE || 200),
            timeUnit: '1s',
            duration: __ENV.DURATION || '5m',
            preAllocatedVUs: 100,
            maxVUs: 400,
        },
    },
    thresholds: {
        // The roadmap's target.
        'http_req_duration{name:ingest}': ['p(95)<100'],
        http_req_failed: ['rate<0.001'],
    },
    summaryTrendStats: ['avg', 'min', 'med', 'p(90)', 'p(95)', 'p(99)', 'max'],
};

const url = `${__ENV.BASE_URL}/in/${__ENV.INGEST_TOKEN}`;

export default function () {
    // A unique id per request, so the body (and so the idempotency key) is never repeated.
    const body = JSON.stringify({
        id: `evt_${__VU}_${__ITER}_${Date.now()}`,
        type: 'invoice.paid',
        data: { amount: 1500, currency: 'eur', customer: 'cus_load_test' },
    });

    const response = http.post(url, body, {
        headers: { 'Content-Type': 'application/json' },
        tags: { name: 'ingest' },
    });

    if (check(response, { 'accepted (202)': (r) => r.status === 202 })) {
        accepted.add(1);
    }
}
