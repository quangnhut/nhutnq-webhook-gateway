# Webhook Gateway

A multi-tenant webhook gateway. It receives webhooks from providers (Stripe, GitHub, anything that
POSTs), stores each one byte-exact, delivers it to your customers' endpoints with signed requests and
retries, and lets users replay any event, one at a time or in bulk.

Built with Laravel 13, Livewire 4 + Flux, PostgreSQL, Redis (Horizon), Reverb, Sanctum and MongoDB.

- Full plan, phase by phase: [docs/ROADMAP.md](docs/ROADMAP.md)
- Rules for working on the code: [CLAUDE.md](CLAUDE.md)
- Operations (backups, recovery, monitoring): [docs/operations.md](docs/operations.md)
- Load-test method and results: [docs/load-test.md](docs/load-test.md)
- Public API spec: [docs/openapi.yaml](docs/openapi.yaml)

---

## How it works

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

1. **Ingest** (`POST|PUT|PATCH /in/{token}`): finds the source, checks the body size, verifies the
   signature, works out the idempotency key, stores the event and answers `202 {"id": "..."}`.
   It makes no outbound calls.
2. **Route** (`RouteEvent` job, `ingest-routing` queue): checks every active connection's filter and
   creates one `pending` delivery per matching destination, all in one insert.
3. **Deliver** (`DeliverWebhook` job, `deliveries` queue): locks the delivery, sends the original body
   with Standard Webhooks signing headers, records the attempt, then marks it succeeded, schedules a
   retry, or marks it failed.
4. **Replay** (`replays` queue): makes a **new** delivery for the same event; the original is never
   changed.

### Glossary

| Term | Meaning |
|---|---|
| Source | Where webhooks come from (e.g. "Stripe production"). Has a secret ingest URL. |
| Destination | Where webhooks go: a customer's HTTP(S) endpoint. |
| Connection | A route from one source to one destination, with an optional filter. |
| Event | One received webhook, stored exactly as it arrived. |
| Delivery | One event going to one destination. Has a status. |
| Attempt | One HTTP request made for a delivery. |

### Delivery states

```
pending ──▶ in_flight ──▶ succeeded
               │
               ├──▶ retry_scheduled ──▶ in_flight (again)
               └──▶ failed (dead letter, after max_attempts or a non-retryable error)
any non-final state ──▶ cancelled (by user)
```

---

## Features

### Teams and tenancy
- Sign up, teams, invitations and team switching (starter kit).
- Every team-owned model uses the `BelongsToTeam` trait: queries are scoped to the current team and
  `team_id` is filled in on create. Every controller and Livewire action is authorized by a policy.

### Sources (incoming)
- Each source has a secret ingest URL `https://<app>/in/{ingest_token}`, shown on the source page,
  with a **rotate token** action.
- Signature verifiers (`app/Verifiers`):
  - `none`
  - `hmac_sha256`: header `X-Signature`, hex HMAC of the raw body
  - `stripe`: `Stripe-Signature` (`t=...,v1=...`), rejected if older than 5 minutes
  - `github`: `X-Hub-Signature-256` = `sha256=` + hex HMAC
- Idempotency: the value of the source's `idempotency_header`, or `sha256(body)`. A repeat returns
  `200` with the existing event id and stores nothing.
- Limits: body over `max_body_bytes` (1 MB) → `413`; over the per-source rate limit (50/s by default)
  → `429`; unknown or inactive token → `404`; bad signature → `401`, nothing stored.
- `Authorization`, `Cookie` and `Proxy-Authorization` are removed before the headers are stored.
- **Send test event** button posts a sample payload through the real ingest path.

### Destinations (outgoing)
- URL checked by the `SafeUrl` guard on save and before every request: http/https only, no private,
  loopback, link-local or metadata IPs after DNS resolution. Redirects are not followed.
- Signing secret (`whsec_...`) generated on create and shown once. **Rotate secret** keeps the old one
  as `previous_signing_secret`, and both signatures are sent during rotation.
- Every request carries Standard Webhooks headers: `webhook-id` (the event id, the same on retries),
  `webhook-timestamp`, and `webhook-signature` = `v1,` + base64 HMAC-SHA256 of `{id}.{timestamp}.{body}`.
- Custom headers, timeout, max attempts and an optional per-destination rate limit.
- Secrets and custom headers are stored with the `encrypted` cast and never returned by the API.

### Connections and filters
- One connection per source/destination pair, with an optional JSON filter on the body and headers:
  ```json
  {"all": [{"path": "body.type", "op": "eq", "value": "invoice.paid"},
           {"path": "headers.x-env", "op": "in", "value": ["prod"]}]}
  ```
  Operators: `eq`, `neq`, `in`, `exists`, `starts_with`, grouped with `all` / `any`. Non-JSON bodies
  only match header rules.

### Retries and protecting destinations
- Retried: connection errors, timeouts, 408, 429 and 5xx. Other 4xx fail at once.
- Backoff from `retry_schedule` (30 s, 2 min, 10 min, 1 h, 6 h, 24 h) with ±20 % jitter. A longer
  `Retry-After` on a 429/503 is honoured, capped at 24 h.
- **Circuit breaker:** after 20 consecutive failures the destination is `circuit_open`; new deliveries
  wait as `pending`. Every 5 minutes one probe is sent; a success closes the circuit and releases the
  waiting deliveries gradually. The team gets one email when it opens and one when it closes.
- **Sweeper** (`deliveries:sweep`, every minute) re-dispatches overdue retries and resets stuck
  `in_flight` deliveries, so retries survive lost Redis jobs.

### Replay and cancel
- Replay one delivery, or replay an event to another destination of the same team.
- Bulk replay by source, destination, status and date range: shows the count and asks for
  confirmation, runs as a `Bus::batch()` in chunks of 500 with progress, and can be cancelled.
  One running bulk replay per team, at most 10,000 deliveries each.
- Cancel `pending` / `retry_scheduled` deliveries.
- Replays, cancels and secret rotations are written to `audit_logs`.

### Dashboard and live view
- Event list with filters (source, status, date range), search by event id or idempotency key, and
  cursor pagination.
- Event detail: headers, pretty and raw body, every delivery and every attempt with request/response.
- Destination detail: success rate and p95 latency over 24 h / 7 d, circuit status, recent failures.
- Live tail with Reverb on a private team channel; home-page stats cached for 30 seconds.

### Public API (`/api/v1`)
- Sanctum tokens per team, with abilities `read`, `write`, `replay`, rate limited per token.
- CRUD for sources, destinations, connections; list/show events and deliveries; replay and cancel
  deliveries; create, show and cancel bulk replays. Cursor pagination and one error format.
- Spec in [docs/openapi.yaml](docs/openapi.yaml), checked against the routes by the test suite.

### Payload store and retention
- `PayloadStore` interface with `PostgresPayloadStore` and `MongoPayloadStore`, chosen with
  `GATEWAY_PAYLOAD_STORE` (`postgres` or `mongo`). Mongo documents expire through a TTL index.
- `payloads:migrate-to-mongo` moves existing bodies in chunks, can be stopped and resumed, and checks
  the sha256 of each body after copying.
- `retention:prune` (daily) deletes attempts and finished deliveries older than `retention_days` (30).
- Replaying an event whose payload has expired shows a clear error.

### Production features
- `/up` health check: database, Redis, queue backlog (≤ 10,000 jobs) and MongoDB; `503` if any fails.
- Laravel Pulse (`/pulse`) and Horizon (`/horizon`), open only to `GATEWAY_ADMIN_EMAILS`.
- JSON logs with `event_id` and `delivery_id` in the context.
- Multi-stage production image (FrankenPHP, non-root user, OPcache) and `docker-compose.prod.yml`.

---

## Local development

### Requirements
- Docker (Docker Desktop on Windows/macOS)
- Node.js 22 and npm on the host

### Services (`compose.yaml`)

| Service | Purpose | Host port |
|---|---|---|
| `laravel.test` | PHP 8.6 app (Sail) | `80` (`APP_PORT`), Vite `5173`, Reverb `8080` |
| `pgsql` | PostgreSQL | `5432` |
| `redis` | Queues, cache, locks, rate limits | `6379` |
| `mongodb` | Payload store (`mongo:8`, replica set) | — |
| `mailpit` | Catches outgoing mail | SMTP `1025`, UI http://localhost:8025 |

> **Windows note:** the `./vendor/bin/sail` script does not run on this setup. Every command below uses
> `docker compose exec -T -u sail laravel.test ...` instead. In Git Bash, run
> `export MSYS_NO_PATHCONV=1` first so container paths are not rewritten.
> On Linux/macOS you can replace that prefix with `./vendor/bin/sail`.

To keep commands short, define an alias (Git Bash):

```sh
export MSYS_NO_PATHCONV=1
alias sail='docker compose exec -T -u sail laravel.test'
```

### First-time setup

```sh
cp .env.example .env              # then set APP_URL to match APP_PORT (default port 80)
docker compose up -d              # start app, Postgres, Redis, MongoDB, Mailpit
sail composer install
sail php artisan key:generate
sail php artisan migrate
npm install
npm run build                     # or: npm run dev   (Vite with hot reload)
```

Open http://localhost and register an account.

### Run the background processes

Routing, deliveries, live updates and the scheduler each need a process. Start them in separate
terminals:

```sh
sail php artisan horizon          # queue workers: ingest-routing, deliveries, replays, default
sail php artisan reverb:start     # WebSocket server for the live tail
sail php artisan schedule:work    # deliveries:sweep, destinations:probe, retention:prune
npm run dev                       # Vite, if you are editing the front end
```

### Try it by hand

1. Create a **source** (verifier `none` is easiest) and copy its ingest URL.
2. Create a **destination** pointing at the dev echo route, which answers with any status code after an
   optional delay (local only):
   `http://laravel.test/dev/echo/200` or `http://laravel.test/dev/echo/500?sleep=2`.
   `laravel.test` is allowed through `GATEWAY_LOCAL_ALLOWED_HOSTS` outside production.
3. Create a **connection** from the source to the destination.
4. Send a webhook:
   ```sh
   curl -i -X POST http://localhost/in/<ingest_token> \
     -H 'Content-Type: application/json' \
     -d '{"type":"invoice.paid","id":"evt_1"}'
   ```
   You get `202 {"id":"..."}`. Send the same body again and you get `200` with the same id.
5. Watch the event and its delivery appear on the dashboard and in **Events**. Point the destination
   at `/dev/echo/500` to see retries, and at `/dev/echo/400` to see an immediate failure.
6. Replay a delivery from the event page, or bulk-replay failed deliveries from **Deliveries**.
7. Create an API token under **API tokens** and call the API:
   ```sh
   curl -H "Authorization: Bearer <token>" -H 'Accept: application/json' \
     http://localhost/api/v1/events
   ```
8. Team emails (circuit open/closed) land in Mailpit: http://localhost:8025.

### Useful commands

```sh
sail php artisan route:list --except-vendor
sail php artisan deliveries:sweep              # re-dispatch lost retries / reset stuck in_flight
sail php artisan destinations:probe            # probe open circuits now
sail php artisan retention:prune               # delete old attempts and finished deliveries
sail php artisan payloads:migrate-to-mongo     # move bodies to MongoDB (safe to re-run, resumable)
sail php artisan horizon:terminate             # restart workers after code changes
docker compose logs -f laravel.test
docker compose down                            # stop (add -v to delete the data volumes)
```

---

## Testing and code quality

All three must pass before every commit, and CI ([.github/workflows/ci.yml](.github/workflows/ci.yml))
runs the same on every push:

```sh
sail composer test                 # Pest: the full suite
sail composer pint -- --test       # Pint: check formatting
sail composer phpstan              # Larastan, level 7
```

Narrower runs while working:

```sh
sail php artisan test --compact tests/Feature/Ingest
sail php artisan test --compact --filter="replay"
sail vendor/bin/pint --dirty       # fix the formatting of changed files
```

Test rules:
- Tests use `Http::fake()`; `Http::preventStrayRequests()` is on for every test, so no test can reach
  the real network.
- Every new resource needs a test proving team A cannot read, change or replay team B's data.
- Never delete or skip a failing test to make it pass.

---

## Production

### Stack (`docker-compose.prod.yml`)

Every app service runs the same image, `webhook-gateway:latest`:

| Service | Runs |
|---|---|
| `migrate` | `php artisan migrate --force` once, before the others start |
| `app` | FrankenPHP web server on port `8000` (`APP_PORT`), health-checked on `/up` |
| `horizon` | Queue workers |
| `scheduler` | `schedule:work` |
| `reverb` | WebSocket server |
| `pulse-worker`, `pulse-check` | Pulse ingestion and server checks |
| `pgsql`, `redis`, `mongo` | Data stores, with named volumes |

### Deploy

```sh
cp .env.production.example .env.production     # never committed
# Fill in: APP_KEY, APP_URL, DB_PASSWORD, GATEWAY_ADMIN_EMAILS, MAIL_*, REVERB_*
# Generate a key with: docker run --rm webhook-gateway:latest php artisan key:generate --show
#   (or locally: sail php artisan key:generate --show)

docker compose -f docker-compose.prod.yml --env-file .env.production up -d --build
curl -fsS http://localhost:8000/up             # expect 200
```

Then:
- Put TLS in front of `app` (port 8000) and `reverb`, matching `APP_URL` and `REVERB_HOST`.
- Sign in with an address listed in `GATEWAY_ADMIN_EMAILS` to open `/horizon` and `/pulse`.
- Point your uptime monitor at `/up`. It answers `503` when the database, Redis or MongoDB is down,
  or when the queue backlog passes 10,000 jobs.

### Update to a new version

```sh
git pull
docker compose -f docker-compose.prod.yml --env-file .env.production up -d --build
```

The `migrate` service runs pending migrations before the app, Horizon and the other services restart.

### Day-to-day operations

```sh
P="docker compose -f docker-compose.prod.yml --env-file .env.production"
$P ps
$P logs -f app horizon                         # JSON logs; filter by event_id / delivery_id
$P exec app php artisan horizon:status
$P exec app php artisan deliveries:sweep
$P exec app php artisan payloads:migrate-to-mongo
```

Backups, restore drills and recovery after losing Redis are described in
[docs/operations.md](docs/operations.md).

### Load test

A k6 script sends 200 requests/second for 5 minutes to one source with two destinations (one answers
200, one answers 500). See [docs/load-test.md](docs/load-test.md) for how to run it and for the
results. In short:

```sh
docker build -t webhook-gateway:latest .
L="docker compose -p gwload -f docker-compose.prod.yml -f docker-compose.loadtest.yml --env-file .env.production"
$L up -d
$L exec app php artisan db:seed --class=LoadTestSeeder --force   # prints the ingest token
$L run --rm -e INGEST_TOKEN=<token> k6
$L exec -T pgsql psql -U gateway -d gateway -f - < tests/load/report.sql
$L down -v
```

The results recorded so far come from a Windows Docker Desktop workstation and are indicative only:
no events were lost, but the ingest latency and delivery-time targets were not met because of slow
disk commits. Re-run it on production-like hardware before relying on the numbers.

---

## Configuration

Main settings live in [config/gateway.php](config/gateway.php):

| Setting | Default | Env variable |
|---|---|---|
| `max_body_bytes` | 1 MB | — |
| `retry_schedule` | `[30, 120, 600, 3600, 21600, 86400]` s | — |
| `retry_jitter` | 0.2 | — |
| `response_snippet_bytes` | 4096 | — |
| `retention_days` | 30 | — |
| `circuit_breaker_threshold` | 20 | — |
| `ingest_rate_limit_per_second` | 50 | `GATEWAY_INGEST_RATE_LIMIT_PER_SECOND` |
| `payload_store` | `postgres` | `GATEWAY_PAYLOAD_STORE` (`postgres` or `mongo`) |
| `admin_emails` | none | `GATEWAY_ADMIN_EMAILS` (comma-separated) |
| `local_allowed_hosts` | none | `GATEWAY_LOCAL_ALLOWED_HOSTS` (ignored in production) |

---

## Project layout

```
app/Actions/        business logic (IngestWebhook, RouteEventAction, AttemptDelivery, replays, ...)
app/Jobs/           thin jobs: load the record, call an action
app/Verifiers/      one class per signature verifier
app/Support/        SafeUrl guard
app/Payloads/       PayloadStore interface, Postgres and Mongo stores
app/Enums/          backed enums for every status column
app/Console/        deliveries:sweep, destinations:probe, retention:prune, payloads:migrate-to-mongo
routes/ingest.php   POST /in/{token} (no session, no CSRF)
routes/api.php      /api/v1
routes/dev.php      /dev/echo/{status} (local only)
tests/load/         k6 script and report query
docs/               roadmap, OpenAPI spec, operations, load test
```
