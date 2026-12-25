-- Figures for docs/load-test.md, from the load test team's rows. Run after the queues are empty:
--   docker compose ... exec -T pgsql psql -U gateway -d gateway -f - < tests/load/report.sql

\echo 'Events stored (compare with webhooks_accepted from k6)'
select count(*) as events from events e join sources s on s.id = e.source_id where s.name = 'Load test';

\echo 'Deliveries by destination and status'
select d.name as destination, dl.status, count(*)
from deliveries dl join destinations d on d.id = dl.destination_id
where d.name in ('Fast receiver', 'Broken receiver')
group by 1, 2 order by 1, 2;

\echo 'Fast receiver: seconds from receiving the event to the delivery being created (routing lag) and delivered'
select
    round(percentile_cont(0.50) within group (order by extract(epoch from dl.created_at - e.received_at))::numeric, 3) as routing_p50,
    round(percentile_cont(0.95) within group (order by extract(epoch from dl.created_at - e.received_at))::numeric, 3) as routing_p95,
    round(percentile_cont(0.50) within group (order by extract(epoch from dl.delivered_at - e.received_at))::numeric, 3) as delivered_p50,
    round(percentile_cont(0.95) within group (order by extract(epoch from dl.delivered_at - e.received_at))::numeric, 3) as delivered_p95,
    round(max(extract(epoch from dl.delivered_at - e.received_at))::numeric, 3) as delivered_max,
    round(avg((extract(epoch from dl.delivered_at - e.received_at) <= 5)::int)::numeric * 100, 2) as pct_within_5s
from deliveries dl
join events e on e.id = dl.event_id
join destinations d on d.id = dl.destination_id
where d.name = 'Fast receiver' and dl.status = 'succeeded';

\echo 'Broken receiver circuit'
select name, status, consecutive_failures, circuit_opened_at from destinations where name = 'Broken receiver';
