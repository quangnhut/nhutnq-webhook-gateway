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

## The fix: one insert per event for routing

Routing used to insert each delivery in its own transaction, so it paid one commit per matching
connection. [RouteEventAction](../app/Actions/Events/RouteEventAction.php) now inserts all of an event's
deliveries in one statement, `insert … on conflict do nothing`, which costs one commit. Conflicts still
skip destinations that an earlier run of the job already routed. It then queues a job only for the rows it
created, and only for active destinations.

## Run 2: after the fix

Same settings as run 1.

| Measure | Run 1 | Run 2 |
| --- | --- | --- |
| Requests accepted | 44,079 (145/s) | 40,738 (134/s) |
| Ingest errors | 0.00% | 0.00% |
| Ingest p95 | 3.61 s | 3.70 s |
| Events lost | 0 | 0 |
| Routing drain rate, after k6 stopped | ~22 events/s | **~43 events/s** |
| Fast deliveries made in the 10 minutes | 11,744 | **21,524** |
| Fast receiver, p50 / p95 time to delivered | 303 s / 511 s | 292 s / 443 s |

Routing throughput doubled. It is still below the arrival rate, so delivery times are still minutes, and
ingest did not change.

## Diagnosis: where an ingest request spends its time

Each step of an ingest was timed inside the app container: first idle, then while k6 sent 200
requests a second.

| Step | Idle, median | Under load, median (max) |
| --- | --- | --- |
| Source lookup | 1.5 ms | 3.2 ms (22 ms) |
| Event insert and commit | **52 ms** | **75 ms (214 ms)** |
| MongoDB payload write | 1.5 ms | 2.3 ms (10 ms) |
| Redis queue push | 0.3 ms | 1.3 ms (47 ms) |
| `GET /up` (no database write) | 12 ms | **2.6 s** |

Under load, `pg_stat_activity` showed 31 sessions waiting on the `WALWrite` lock behind a single
`WalSync`.

So an ingest request holds a PHP thread for one commit, 50 to 200 ms. FrankenPHP has 24 threads, and
24 threads at that pace serve about 130 to 150 requests a second. Beyond that, requests queue for a
thread, which is why even `/up` took seconds. The app container used about 3 of its 12 CPUs, so CPU was
not the limit.

**Run 3, diagnostic only:** 2 minutes with `synchronous_commit = off`, set back on afterwards.
- Routing drained at about 200 events a second.
- Ingest latency did not improve: 130/s, p95 3.87 s.

So without the flush, routing keeps up. Ingest still queues on WAL writes to the same slow volume, and
on CPU that now goes to faster routing and broadcasting.

## Conclusions

| Target | Result on this machine |
| --- | --- |
| Ingest p95 < 100 ms at 200 req/s | **Not met.** p95 about 3.7 s at about 140 req/s. Ingest is bound by WAL flushes on the Docker Desktop volume. |
| No lost events | **Met** in every run: each accepted request has its event stored. |
| Fast deliveries within 5 s | **Not met.** Routing could not keep up, so deliveries waited minutes for their routing job. Once created, a delivery went out almost at once. |

The test needs to run again on hardware like production's before the targets can be judged:
- a Linux host with a local SSD or NVMe disk, or a managed Postgres;
- the load generator on another machine.

On such a disk a commit takes well under a millisecond, so the same code should be far from these
limits. If it still falls short there, the next steps, in order, are:

1. **More routing workers.** Routing commits group well, so throughput grows with concurrency. Raise the
   `routing` supervisor's `maxProcesses` (3 in production) until it keeps up.
2. **A separate queue for broadcasts.** About five Reverb broadcasts per event share the routing
   workers on the `default` queue. Under sustained load they grow without bound (about 62,000 after
   run 2) and delay the team emails behind them. A low-priority `broadcasts` queue with its own worker
   would isolate them.
3. **FrankenPHP worker mode or more threads**, once commits are fast.

Note on `/up`: during and after these runs the queue backlog passed `health_max_queue_backlog` (10,000),
so `/up` would have answered 503. That is intended, because it tells the uptime monitor that deliveries
are falling behind.
