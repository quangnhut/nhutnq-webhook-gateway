# Load test

The roadmap's targets at 200 requests a second:

- ingest p95 under 100 ms
- no lost events
- deliveries to a fast destination within 5 seconds

## How to run it

The test runs the production image with `APP_ENV=staging`, which uses the production Horizon worker
counts but lets the gateway send to the two receiver containers by name.

```sh
docker build -t webhook-gateway:latest .
L="docker compose -p gwload -f docker-compose.prod.yml -f docker-compose.loadtest.yml --env-file .env.production"
$L up -d
$L exec app php artisan db:seed --class=LoadTestSeeder --force   # prints the source's ingest token
$L run --rm -e INGEST_TOKEN=<token> k6                            # RATE=200 DURATION=5m by default
$L exec -T pgsql psql -U gateway -d gateway -f - < tests/load/report.sql
$L down -v
```

The seeder creates one source with two connections:

- "Fast receiver", an nginx container that answers 200;
- "Broken receiver", an nginx container that answers 500.

The k6 script ([tests/load/ingest.js](../tests/load/ingest.js)) sends a small JSON event at a constant
rate and writes its summary to `tests/load/results/`. [tests/load/report.sql](../tests/load/report.sql)
reports:

- how many events were stored;
- the deliveries by destination and status;
- for the fast receiver, the time from receiving an event to creating and to delivering its delivery.

Queue lengths were sampled every 10 seconds with
`redis-cli llen webhook-gateway-database-queues:<queue>`.

`docker-compose.loadtest.yml` raises the per-source ingest limit to 1000 a second, using
`GATEWAY_INGEST_RATE_LIMIT_PER_SECOND`. All the traffic goes to one source, and the default limit is 50.

## Environment

The numbers are **indicative only**. Everything ran on one Windows 11 workstation under Docker Desktop
(WSL 2, 12 CPUs), including the load generator, the gateway, Postgres, Redis and MongoDB.

The deciding factor is the disk:

- Postgres's data volume on Docker Desktop manages about **19 fsyncs a second**
  (`pg_test_fsync`: open_datasync, 52 ms an operation).
- A single-row insert with `synchronous_commit = on` takes a median of 45 ms, at most 100 ms.
  With it off, the same insert takes 1.2 ms.
- Everything else measured in microseconds to a few milliseconds:
  - Redis ping: 0.4 ms
  - queue push: 5 ms
  - Postgres `select 1`: 0.8 ms
  - MongoDB ping: 1 ms
  - the SafeUrl check: 0.4 ms

So every commit costs tens of milliseconds, and throughput depends on how many commits Postgres can
group into one flush. Commits per event:

| Step | Commits |
| --- | --- |
| Ingest | 1 |
| Routing | 1 per matching connection |
| Each delivery attempt | 2 (claim, then the result) |

On a production server with a local NVMe disk or a managed database, a commit takes well under a
millisecond, and these numbers should not be read as the gateway's limits there.

We did not turn off `synchronous_commit` to pass the test. With it off, an event acknowledged with a 202
could be lost in a database crash, which breaks the "no lost events" promise.

## Run 0: per-source limit in the way (discarded)

The first 5-minute run kept the default per-source limit of 50 a second, so 75% of requests were refused
with 429. Of 59,899 requests, 15,218 were accepted, and all 15,218 events were stored. The run is not
counted, but it showed that rejected traffic costs little and that nothing accepted was lost.

## Run 1: baseline

200 requests a second for 5 minutes, per-source limit 1000.

| Measure | Result | Target |
| --- | --- | --- |
| Requests sent | 44,079 (145/s; k6 dropped 15,922 iterations at its 400-VU cap) | 60,000 |
| Ingest errors | 0.00% | < 0.1% |
| Ingest latency | median 2.62 s, **p95 3.61 s**, p99 4.03 s, max 4.78 s | p95 < 100 ms |
| Events stored | 44,079 of 44,079 accepted, **none lost** | none lost |
| Fast receiver: time to delivered | p50 303 s, p95 511 s, max 534 s; 0.19% within 5 s | within 5 s |
| Broken receiver | circuit opened after 23 failures; its 11,747 deliveries stay pending | |

Queue lengths:

| Time | ingest-routing | default |
| --- | --- | --- |
| 0:30 | 3,739 | 1,161 |
| 2:30 | 20,496 | 7,414 |
| 5:00 (end of the run) | 38,891 | 15,558 |
| 10:00 | 32,779 | 33,933 |

Deliveries never queued up. The `deliveries` queue stayed under 30, because a delivery is sent as soon
as routing creates it.

What this shows:

1. **Ingest** answers every request, but each one waits on a commit that shares the disk with the
   routing workers' commits. FrankenPHP's 24 threads (2 per CPU) then become the queue, and latency
   climbs into seconds.
2. **Routing is the bottleneck for delivery time.** Three routing workers drained only about 22 events a
   second against 145 arriving, so the fast receiver waited minutes for its delivery to be *created*.
   Once created, it was delivered almost at once. Each routing job took about 136 ms, mostly in the two
   delivery-insert transactions, one per connection, each with its own commit.
3. The `default` queue holds:
   - the Reverb broadcasts, about five per event (event received, delivery updates);
   - the team emails.

   It shares the routing workers and comes after `ingest-routing`, so it grows until routing catches
   up. That delays failure emails and the live view under load.
