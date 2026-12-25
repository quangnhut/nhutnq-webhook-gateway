# Operations

## Where the data lives

| Store | Holds | If it is lost |
| --- | --- | --- |
| PostgreSQL | Users, teams, sources, destinations, events (headers, metadata), deliveries, attempts, audit log. With `GATEWAY_PAYLOAD_STORE=postgres`, the payload bodies too. | Everything. This is the store to protect. |
| MongoDB | Payload bodies, when `GATEWAY_PAYLOAD_STORE=mongo`. Each expires `retention_days` (30) after it was received. | Events can no longer be delivered, replayed or shown with their bodies. |
| Redis | Queued jobs, cache, sessions, locks, rate limits, Pulse's ingest stream. | Jobs and sessions. See [After losing Redis](#after-losing-redis). |

## Backups

### PostgreSQL

The production stack runs Postgres in a container, with its data on the `pgsql` volume. Use two layers:

1. **A nightly logical dump**, kept for 30 days off the host, for example in object storage with
   versioning on:

   ```sh
   docker compose -f docker-compose.prod.yml exec -T pgsql \
     pg_dump -U gateway -d gateway --format=custom > gateway-$(date +%F).dump
   ```

   A dump is consistent on its own, and it restores into any Postgres of the same or a later major
   version.

2. **Continuous WAL archiving, for point-in-time recovery.** A nightly dump alone can lose up to a day
   of events. Webhooks cannot be asked for again from most providers, so archive WAL as well:
   - set `archive_mode = on` with an `archive_command`, or use a tool such as pgBackRest or WAL-G that
     ships WAL to object storage;
   - take a weekly base backup with `pg_basebackup`.

   Recovery can then reach any moment in the last 7 days.

   A managed Postgres service (RDS, Cloud SQL, Laravel Cloud) does both for you. Turn on point-in-time
   recovery and set its retention to at least 7 days.

`synchronous_commit` must stay `on`. The gateway answers 202 only after the event is committed, and that
promise depends on the commit reaching the disk.

### MongoDB

Only payload bodies live here, and each one expires 30 days after it was received. Take a nightly
`mongodump` of the `gateway` database, and keep it for 30 days, as long as a payload can live:

```sh
docker compose -f docker-compose.prod.yml exec -T mongo \
  mongodump --db=gateway --archive --gzip > payloads-$(date +%F).archive.gz
```

Postgres and MongoDB are backed up separately, so a restore of both can leave some events whose body is
in neither store, or bodies with no event:

- An event without its body is shown as expired, and the gateway already handles that: a delivery fails
  with "payload expired" instead of crashing.
- A body without an event is never read, and its TTL removes it.

### Redis

Redis is not backed up. The production stack keeps an append-only file (`--appendonly yes`), so a restart
loses at most about one second of writes. Losing it completely costs the queued jobs and everyone's
session (users sign in again).

## After losing Redis

Each kind of job recovers differently:

- **Deliveries recover on their own.** Every minute, `deliveries:sweep` queues again any delivery that is
  pending or due for retry and more than two minutes late. It also finishes attempts whose worker died
  mid-send.
- **Routing does not.** An event that was stored, but whose `RouteEvent` job was lost, has no deliveries
  yet, and nothing sweeps for it. After a Redis loss, route the events received since the last good moment
  again. Routing is idempotent, because a destination never gets a second delivery for the same event, so
  this is safe to run over any window:

  ```sh
  docker compose -f docker-compose.prod.yml exec app php artisan tinker --execute '
    App\Models\Event::query()
        ->where("received_at", ">=", now()->subHour())
        ->whereDoesntHave("deliveries")
        ->each(fn ($event) => App\Jobs\RouteEvent::dispatch($event->id));
  '
  ```

  Change `subHour()` to cover the outage. The query also picks up events that matched no connection,
  and routing those again does nothing.
- **Bulk replays** that were running stop. Start them again from the events page.

## Restore drills

Run a drill every quarter, and after any change to the backup set-up. An untested backup is not a backup.

1. Start a scratch copy of the stack with empty volumes:

   ```sh
   docker compose -p gwrestore -f docker-compose.prod.yml --env-file .env.production up -d pgsql mongo redis
   ```

   Use the production `APP_KEY`, or the encrypted secrets cannot be read.
2. Restore the latest dumps:

   ```sh
   docker compose -p gwrestore -f docker-compose.prod.yml exec -T pgsql \
     pg_restore -U gateway -d gateway --clean --if-exists < gateway-YYYY-MM-DD.dump
   docker compose -p gwrestore -f docker-compose.prod.yml exec -T mongo \
     mongorestore --archive --gzip --drop < payloads-YYYY-MM-DD.archive.gz
   ```

   For point-in-time recovery, restore the base backup and replay WAL to a target time instead.
3. Start the rest of the stack (`up -d`), and check that:
   - `/up` answers 200;
   - you can sign in;
   - the newest event in the event log has its body;
   - replaying it to a test destination succeeds.
4. Write down how long the restore took and how much data it lost against the time of the backup. Then
   remove the copy with `down -v`.

## Monitoring

- **Uptime:** point an uptime monitor at `GET /up`. It answers 200 only when:
  - Postgres and Redis answer;
  - MongoDB answers, when it is the payload store;
  - the queues hold fewer than `health_max_queue_backlog` (10,000) jobs.

  Otherwise it answers 503 and names the failing check.
- **Queues and jobs:** Horizon at `/horizon`.
- **Slow requests, jobs and queries:** Pulse at `/pulse`.

  Both are open to the addresses in `GATEWAY_ADMIN_EMAILS`.
- **Logs:** JSON on stderr. Each line for an event or delivery carries `event_id` and `delivery_id` in its
  context, so one event's whole story can be filtered out of the log store.
