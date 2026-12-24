# Webhook Gateway — Roadmap

Each phase is sized for one Claude Code session. Finish a phase, review it yourself,
then start the next one. Every phase ends with a **checkpoint**: the agent stops and
reports back.

## Overview

```
Provider ──POST /in/{token}──▶ Ingest ──▶ events (stored raw)
                                  │
                                  ▼
                         Router (connections + filters)
                                  │ creates one delivery per destination
                                  ▼
                  Redis queue ──▶ Delivery worker ──▶ Customer endpoint
                                  │        ▲
                    failure ──────┘        │
                    retry schedule ────────┘   (backoff, rate limit, circuit breaker)
                                  │
                       dead letter ──▶ Replay (single / bulk)
```

## Glossary
- **Source:** where webhooks come from (e.g. "Stripe production"). Has a secret ingest URL.
- **Destination:** where webhooks go (a customer's HTTPS endpoint).
- **Connection:** a route from one source to one destination, with an optional filter.
- **Event:** one received webhook, stored exactly as it arrived.
- **Delivery:** one event going to one destination. Has a status.
- **Attempt:** one HTTP request made for a delivery.

## Data model (PostgreSQL)

| Table | Columns |
|---|---|
| `teams`, `team_user` | reuse the uptime project's design |
| `sources` | id (ulid), team_id, name, ingest_token (unique, 32+ random chars), verifier (enum: none, hmac_sha256, stripe, github), verifier_secret (encrypted), idempotency_header (nullable), is_active, timestamps |
| `destinations` | id (ulid), team_id, name, url, http_method, custom_headers (encrypted json), signing_secret (encrypted), previous_signing_secret (encrypted, nullable), timeout_seconds, max_attempts, rate_limit_per_second (nullable), status (enum: active, paused, circuit_open), consecutive_failures, circuit_opened_at, timestamps |
| `connections` | id, team_id, source_id, destination_id, filter (json, nullable), is_active, timestamps; unique (source_id, destination_id) |
| `events` | id (ulid), team_id, source_id, idempotency_key, method, headers (json), body (text), content_type, size_bytes, source_ip, payload_ref (nullable, Phase 8), received_at; unique (source_id, idempotency_key); index (team_id, received_at) |
| `deliveries` | id (ulid), team_id, event_id, destination_id, status (enum: pending, in_flight, succeeded, retry_scheduled, failed, cancelled), attempt_count, next_attempt_at, last_status_code, last_error, delivered_at, replay_of_id (nullable), replayed_by_user_id (nullable), timestamps; index (status, next_attempt_at); index (destination_id, created_at) |
| `delivery_attempts` | id, delivery_id, attempt_number, request_headers (json, secrets removed), response_status, response_headers (json), response_body_snippet (first 4 KB), duration_ms, error, attempted_at |

### Delivery states

```
pending ──▶ in_flight ──▶ succeeded
               │
               ├──▶ retry_scheduled ──▶ in_flight (again)
               └──▶ failed (dead letter, after max_attempts or a non-retryable error)
any non-final state ──▶ cancelled (by user)
```

---

## Phase 0 — Project setup
**Goal:** an empty app with tooling, CI and the agent rules in place.

- [x] `laravel new webhook-gateway`, install Sail with `pgsql,redis,mailpit`
- [x] Install Horizon, Pest, Larastan, Pint, Laravel Boost (`boost:install` for Claude Code)
- [x] Add composer scripts: `test`, `pint`, `phpstan`
- [x] `config/gateway.php` with: `max_body_bytes` (1 MB), `retry_schedule` (`[30, 120, 600, 3600, 21600, 86400]` seconds), `retry_jitter` (0.2), `response_snippet_bytes` (4096), `retention_days` (30), `circuit_breaker_threshold` (20)
- [x] GitHub Actions: Postgres + Redis services, runs Pint, Larastan, Pest
- [x] Copy `SafeUrl` guard and its tests from the uptime project into `app/Support/SafeUrl.php`
- [x] Teams, auth (starter kit), team switching

**Done when:** CI is green and `sail test` passes.
**Checkpoint:** stop and report.

---

## Phase 1 — Domain model and tenancy
**Goal:** sources, destinations and connections can be managed safely per team.

- [ ] Migrations, models, factories and enums for `sources`, `destinations`, `connections`, `events`, `deliveries`, `delivery_attempts`
- [ ] A `BelongsToTeam` trait with a global scope and automatic `team_id` on create
- [ ] Policies for Source, Destination, Connection, Event, Delivery
- [ ] Web UI (CRUD) for sources, destinations and connections
- [ ] Show the ingest URL `https://<app>/in/{ingest_token}` on the source page, with a "rotate token" action
- [ ] Destination signing secret: generated on create (`whsec_` + 32 random bytes, base64), shown once, with a "rotate secret" action that moves the old one to `previous_signing_secret`
- [ ] Destination URL validated with `SafeUrl` on save

**Tests**
- Team A cannot view, update or delete team B's sources, destinations and connections (one test per resource)
- A destination with `http://127.0.0.1`, `http://169.254.169.254` or `file://` is rejected
- Secrets are encrypted in the database (read the raw column and check it is not the plain value)

**Checkpoint:** stop and report.

---

## Phase 2 — Ingestion
**Goal:** `POST /in/{token}` accepts webhooks quickly and safely.

- [ ] Route outside the `web` middleware group: no session, no CSRF. Accept POST, PUT, PATCH.
- [ ] `IngestWebhook` action:
  1. Find the active source by token. Unknown or inactive → 404 (same response for both).
  2. Reject bodies over `max_body_bytes` → 413. Check `Content-Length` first, then the real size.
  3. Verify the signature with the source's verifier (see below). Failure → 401, nothing stored.
  4. Work out the idempotency key: the value of `idempotency_header` if set and present, otherwise `sha256(body)`.
  5. Insert the event. If the unique key already exists, return 200 with the existing event id and do nothing else.
  6. Dispatch `RouteEvent` with `afterCommit()`.
  7. Respond `202 {"id": "<event ulid>"}`.
- [ ] Verifiers in `app/Verifiers`, one class each, behind a `WebhookVerifier` interface:
  - `none`
  - `hmac_sha256`: header `X-Signature`, hex HMAC of the raw body, compared with `hash_equals`
  - `stripe`: `Stripe-Signature` (`t=...,v1=...`), signed payload `"{t}.{body}"`, reject if `t` is older than 5 minutes
  - `github`: `X-Hub-Signature-256` = `sha256=` + hex HMAC
- [ ] Rate limit ingest per source with Redis (e.g. 50 requests/second, configurable) → 429
- [ ] Remove sensitive headers before storing: `Authorization`, `Cookie`, `Proxy-Authorization`

**Tests**
- Valid request → 202, event stored with the exact body bytes (test with a body containing unicode and odd spacing)
- Same idempotency key twice → one event, second response 200
- Bad signature → 401, no event; expired Stripe timestamp → 401
- Oversized body → 413
- Unknown token → 404
- `RouteEvent` is dispatched once (`Queue::fake()`)
- No outbound HTTP happens during ingest (`Http::preventStrayRequests()`)

**Checkpoint:** stop and report, including the response time of a local ingest request.

---

## Phase 3 — Routing and delivery
**Goal:** each event reaches every matching destination once.

- [ ] `RouteEvent` job → `RouteEventAction`: for each active connection of the source, check the filter, then create one `pending` delivery and dispatch `DeliverWebhook`
- [ ] Filters: a small JSON rule format evaluated against the decoded JSON body and headers, e.g.
  ```json
  {"all": [{"path": "body.type", "op": "eq", "value": "invoice.paid"},
           {"path": "headers.x-env", "op": "in", "value": ["prod"]}]}
  ```
  Operators: `eq`, `neq`, `in`, `exists`, `starts_with`. Support `all` and `any`. Non-JSON bodies only match header rules.
- [ ] `DeliverWebhook` job → `AttemptDelivery` action:
  1. Lock the delivery row (`lockForUpdate`). Continue only if status is `pending` or `retry_scheduled`. Set `in_flight`.
  2. Build the request: original body, original `Content-Type`, the destination's custom headers, and signing headers following the Standard Webhooks spec:
     - `webhook-id`: the delivery's event id (stays the same on retries, so receivers can dedupe)
     - `webhook-timestamp`: unix seconds
     - `webhook-signature`: `v1,` + base64(HMAC-SHA256(secret, "{id}.{timestamp}.{body}"))
     - during secret rotation, send both signatures separated by a space
  3. Send with the destination timeout, no automatic redirects.
  4. Save a `delivery_attempts` row (body snippet capped at 4 KB, secrets removed from headers).
  5. 2xx → `succeeded`. Otherwise go to the retry logic (Phase 4; for now mark `failed`).
- [ ] Add a dev-only route `/dev/echo/{status}` that returns the given status code after an optional `?sleep=` delay, for manual testing

**Tests**
- One event + two matching connections → two deliveries
- Filter that does not match → no delivery
- Signature header verifies with an independent implementation written in the test
- Running the same job twice concurrently sends only one request (simulate by setting status to `in_flight` first)
- Response body larger than 4 KB is truncated

**Checkpoint:** stop and report.

---

## Phase 4 — Retries, dead letters and protecting destinations
**Goal:** failures are retried sensibly and one broken endpoint cannot hurt the system.

- [ ] Retry rules:
  - Retry: connection errors, timeouts, 408, 429, 5xx
  - Do not retry: other 4xx → `failed` immediately
  - 429 or 503 with `Retry-After` → use that delay if it is longer than the scheduled one (cap at 24 h)
- [ ] Backoff from `config('gateway.retry_schedule')` with ±20 % jitter; stop after the destination's `max_attempts` → `failed`
- [ ] Set `next_attempt_at` and status `retry_scheduled`, and dispatch the job with a delay
- [ ] Safety-net command `deliveries:sweep` scheduled every minute: dispatch deliveries that are `retry_scheduled` and overdue by more than 2 minutes, and reset `in_flight` deliveries stuck longer than timeout + 5 minutes. This keeps retries alive if Redis loses jobs.
- [ ] Per-destination rate limit with `RateLimiter` / Redis: if over the limit, release the job with a short delay (does not count as an attempt)
- [ ] Circuit breaker: after `circuit_breaker_threshold` consecutive failures, set the destination to `circuit_open`. New deliveries stay `pending`. Every 5 minutes, send one probe delivery; a success closes the circuit and releases the waiting deliveries gradually.
- [ ] Separate Horizon queues: `ingest-routing` (high priority), `deliveries`, `replays` (low priority)
- [ ] Email the team when a destination's circuit opens and when it closes (one email each, not one per failure)

**Tests** (use `$this->travel()` for time)
- 500, 500, 200 → three attempts, `succeeded`
- 400 → one attempt, `failed`
- 429 with `Retry-After: 120` → next attempt in about 120 s
- Hitting `max_attempts` → `failed`
- Delays grow and stay within ±20 % of the schedule
- Circuit opens at the threshold and closes after a successful probe
- Sweep picks up a lost retry and a stuck `in_flight` delivery

**Checkpoint:** stop and report.

---

## Phase 5 — Replay
**Goal:** users can send old events again, one at a time or in bulk.

- [ ] Replay a single delivery: create a **new** delivery (`replay_of_id`, `replayed_by_user_id`) for the same event and destination. The original record is never changed.
- [ ] Replay an event to a different destination of the same team
- [ ] Bulk replay by filter: source, destination, status (e.g. all `failed`), date range. Use `Bus::batch()` on the `replays` queue in chunks of 500, show progress, allow cancelling.
- [ ] Require confirmation in the UI showing the number of deliveries before a bulk replay starts
- [ ] Limit: one running bulk replay per team; max 10,000 deliveries per bulk replay (configurable)
- [ ] Cancel: set selected `pending` / `retry_scheduled` deliveries to `cancelled`
- [ ] Audit log table `audit_logs` (team_id, user_id, action, subject, meta, created_at) for replays, cancels, secret rotations

**Tests**
- Replay creates a new delivery and leaves the original untouched
- Replay keeps the same `webhook-id` header (same event), so receivers can dedupe
- User from team B cannot replay team A's delivery (403)
- Bulk replay of 1,200 failed deliveries creates 1,200 new deliveries in 3 batches
- A second bulk replay while one is running is rejected

**Checkpoint:** stop and report.

---

## Phase 6 — Dashboard and live view
**Goal:** users can see what is happening and find any event.

- [ ] Event list: filter by source, status, date range; search by event id and idempotency key; cursor pagination
- [ ] Event detail: headers, pretty-printed body (with raw view), all deliveries, every attempt with request/response
- [ ] Destination detail: success rate and p95 latency for 24 h / 7 d, circuit status, recent failures
- [ ] Live tail with Reverb: new events and delivery status changes appear without refresh, on a private team channel
- [ ] Home page stats cached in Redis for 30 seconds: events today, success rate, failing destinations
- [ ] "Send test event" button on a source page, which posts a sample payload through the real ingest path

**Tests**
- Broadcast channel authorization: team members only
- Filters and search return the correct rows, and never another team's rows
- Event detail page does not show any secret

**Checkpoint:** stop and report, with screenshots if possible.

---

## Phase 7 — Public API and AI access
**Goal:** everything in the UI can be done from code.

- [ ] Sanctum API tokens per team with abilities: `read`, `write`, `replay`
- [ ] REST API under `/api/v1`: sources, destinations, connections (CRUD); events (list, show); deliveries (list, show, replay, cancel); bulk replay (create, show progress)
- [ ] API resources that never include secrets; consistent error format; cursor pagination
- [ ] Rate limit the API per token
- [ ] OpenAPI spec in `docs/openapi.yaml`, checked in CI against the routes
- [ ] Optional: an MCP server with `laravel/mcp` exposing read-only tools (`list_failed_deliveries`, `show_event`) plus `replay_delivery`, so an AI assistant can investigate failures. Ask me before adding this package.

**Tests**
- A token with only `read` cannot replay (403)
- A token from team A gets 404 for team B's resources
- Feature test for every endpoint

**Checkpoint:** stop and report.

---

## Phase 8 — MongoDB payload store and retention
**Goal:** move large payloads out of PostgreSQL and clean up old data.

- [ ] Add MongoDB to Sail and `mongodb/laravel-mongodb`
- [ ] A `PayloadStore` interface with `PostgresPayloadStore` (current behaviour) and `MongoPayloadStore`; choose with `config('gateway.payload_store')`
- [ ] Mongo collection `payloads`: `_id` (event ulid), `team_id`, `headers`, `body`, `received_at`; TTL index on `received_at` using `retention_days`
- [ ] `events.payload_ref` points to the Mongo document; `events.body` becomes nullable
- [ ] Command `payloads:migrate-to-mongo` that moves existing bodies in chunks, can be stopped and resumed, and verifies the sha256 of each body after copying
- [ ] Retention command for PostgreSQL rows: delete `delivery_attempts` and finished `deliveries` older than `retention_days`, in chunks, scheduled daily
- [ ] Replay of an event whose payload has expired → clear error message, not a crash

**Tests**
- Both payload stores pass the same contract test suite
- Body bytes are identical after storing and reading back from Mongo
- Migration command is safe to run twice

**Checkpoint:** stop and report.

---

## Phase 9 — Production hardening
**Goal:** ready to run for real users.

- [ ] Security review against `CLAUDE.md` rules; list any violation found and fix it
- [ ] Production Docker image (multi-stage, non-root user, PHP OPcache), plus `docker-compose.prod.yml` with app, Horizon, scheduler, Reverb, Postgres, Redis, Mongo
- [ ] Health endpoint `/up` that checks DB, Redis and the queue backlog
- [ ] Laravel Pulse for slow requests, slow jobs, queue sizes
- [ ] Structured JSON logs with `event_id` and `delivery_id` in the log context
- [ ] k6 load test script in `tests/load/ingest.js`: 200 requests/second for 5 minutes against ingest, 2 destinations (one fast, one returning 500). Record p95 ingest latency, queue lag and error rate in `docs/load-test.md`.
- [ ] Fix the biggest bottleneck the load test finds, and re-run it
- [ ] Backup plan for Postgres and Mongo documented in `docs/operations.md`
- [ ] Point your uptime monitor at `/up`

**Targets:** ingest p95 under 100 ms at 200 req/s; zero lost events; deliveries to the fast destination within 5 seconds.

**Checkpoint:** stop and report the load test results.

---

## Phase 10 (optional) — Go ingest edge
**Goal:** your one microservice, and a first real Go project.

- [ ] A small Go service that handles `POST /in/{token}`: validates size, writes the raw request to a Redis Stream, returns 202
- [ ] A Laravel command `ingest:consume-stream` (run as a long-lived worker) that reads the stream, runs verification and idempotency, and stores events with the existing `IngestWebhook` logic
- [ ] Source lookup cache in Redis so the Go service can reject unknown tokens without calling Laravel
- [ ] Compare k6 results with Phase 9 and write up the trade-offs in `docs/go-edge.md`: speed gained vs. extra moving parts

**Checkpoint:** stop and report.

---

## Prompts to give Claude Code

Start each phase in a new session:

```
Read CLAUDE.md and docs/ROADMAP.md. Implement Phase N only.
Start in plan mode: list the files you will create or change and any questions.
Wait for my approval, then build it task by task, committing after each one.
```

Review between phases:

```
Review the code from Phase N as a strict senior reviewer. Look for tenant leaks,
race conditions, missing tests, secrets in logs or API output, and SSRF gaps.
List problems by severity. Do not change code yet.
```