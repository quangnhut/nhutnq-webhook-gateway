# Webhook Gateway

> Bản tiếng Việt của [README.md](README.md). Các lệnh, tên file, tên cấu hình và thuật ngữ kỹ thuật
> (source, destination, event, delivery...) được giữ nguyên tiếng Anh để khớp với code.

Webhook Gateway là một cổng nhận và chuyển tiếp webhook cho nhiều team (multi-tenant). Hệ thống nhận
webhook từ các nhà cung cấp (Stripe, GitHub, hoặc bất kỳ dịch vụ nào gửi POST), lưu nguyên vẹn từng
byte, chuyển tiếp đến endpoint của khách hàng bằng request có chữ ký và tự động thử lại khi lỗi, đồng
thời cho phép người dùng gửi lại (replay) bất kỳ event nào, từng cái một hoặc hàng loạt.

Công nghệ: Laravel 13, Livewire 4 + Flux, PostgreSQL, Redis (Horizon), Reverb, Sanctum và MongoDB.

- Kế hoạch đầy đủ theo từng phase: [docs/ROADMAP.md](docs/ROADMAP.md)
- Quy tắc khi làm việc với code: [CLAUDE.md](CLAUDE.md)
- Vận hành (sao lưu, khôi phục, giám sát): [docs/operations.md](docs/operations.md)
- Cách chạy load test và kết quả: [docs/load-test.md](docs/load-test.md)
- Đặc tả API công khai: [docs/openapi.yaml](docs/openapi.yaml)

---

## Cách hệ thống hoạt động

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

1. **Ingest – nhận webhook** (`POST|PUT|PATCH /in/{token}`): tìm source theo token, kiểm tra kích
   thước body, xác thực chữ ký, xác định khóa idempotency, lưu event và trả về `202 {"id": "..."}`.
   Bước này không gọi ra bất kỳ dịch vụ bên ngoài nào.
2. **Route – định tuyến** (job `RouteEvent`, queue `ingest-routing`): kiểm tra filter của từng
   connection đang bật và tạo một delivery `pending` cho mỗi destination khớp, tất cả trong một lần
   insert.
3. **Deliver – gửi đi** (job `DeliverWebhook`, queue `deliveries`): khóa bản ghi delivery, gửi body gốc
   kèm các header ký theo chuẩn Standard Webhooks, lưu lại lần gửi (attempt), rồi đánh dấu thành công,
   lên lịch thử lại, hoặc đánh dấu thất bại.
4. **Replay – gửi lại** (queue `replays`): tạo một delivery **mới** cho cùng event; delivery gốc không
   bao giờ bị thay đổi.

### Thuật ngữ

| Thuật ngữ | Ý nghĩa |
|---|---|
| Source | Nơi webhook đến từ đó (ví dụ "Stripe production"). Có một URL nhận webhook bí mật. |
| Destination | Nơi webhook được gửi tới: endpoint HTTP(S) của khách hàng. |
| Connection | Tuyến từ một source tới một destination, có thể kèm filter. |
| Event | Một webhook đã nhận, được lưu đúng như lúc đến. |
| Delivery | Việc gửi một event tới một destination. Có trạng thái riêng. |
| Attempt | Một request HTTP thực hiện cho một delivery. |

### Các trạng thái của delivery

```
pending ──▶ in_flight ──▶ succeeded
               │
               ├──▶ retry_scheduled ──▶ in_flight (again)
               └──▶ failed (dead letter, after max_attempts or a non-retryable error)
any non-final state ──▶ cancelled (by user)
```

- `pending`: đang chờ gửi
- `in_flight`: đang gửi
- `succeeded`: gửi thành công
- `retry_scheduled`: đã lên lịch gửi lại
- `failed`: thất bại hẳn (dead letter), sau khi hết `max_attempts` hoặc gặp lỗi không thể thử lại
- `cancelled`: người dùng hủy (từ bất kỳ trạng thái chưa kết thúc nào)

---

## Tính năng

### Team và phân tách dữ liệu (tenancy)
- Đăng ký, team, lời mời và chuyển đổi team (từ starter kit).
- Mọi model thuộc về team đều dùng trait `BelongsToTeam`: truy vấn tự giới hạn trong team hiện tại và
  `team_id` được điền tự động khi tạo. Mọi action trong controller và Livewire đều được kiểm tra quyền
  bằng policy.

### Source (chiều nhận vào)
- Mỗi source có một URL nhận webhook bí mật `https://<app>/in/{ingest_token}`, hiển thị trên trang
  source, kèm nút **rotate token** để đổi token.
- Các bộ xác thực chữ ký (`app/Verifiers`):
  - `none`: không xác thực
  - `hmac_sha256`: header `X-Signature`, HMAC dạng hex của body gốc
  - `stripe`: `Stripe-Signature` (`t=...,v1=...`), từ chối nếu cũ hơn 5 phút
  - `github`: `X-Hub-Signature-256` = `sha256=` + HMAC dạng hex
- Idempotency (chống trùng lặp): dùng giá trị của header `idempotency_header` cấu hình trên source,
  nếu không có thì dùng `sha256(body)`. Gửi trùng sẽ nhận `200` kèm id của event cũ và không lưu gì thêm.
- Giới hạn: body lớn hơn `max_body_bytes` (1 MB) → `413`; vượt giới hạn tốc độ của source (mặc định
  50 request/giây) → `429`; token không tồn tại hoặc source đang tắt → `404`; sai chữ ký → `401`, không
  lưu gì.
- Các header `Authorization`, `Cookie` và `Proxy-Authorization` bị xóa trước khi lưu.
- Nút **Send test event** gửi một payload mẫu qua đúng luồng ingest thật.

### Destination (chiều gửi đi)
- URL được kiểm tra bằng `SafeUrl` khi lưu và trước mỗi request: chỉ cho phép http/https, không cho
  phép IP nội bộ, loopback, link-local hay IP metadata (kiểm tra sau khi phân giải DNS). Không tự động
  đi theo redirect.
- Signing secret (`whsec_...`) được tạo khi tạo destination và chỉ hiển thị một lần. **Rotate secret**
  giữ secret cũ trong `previous_signing_secret`, và trong thời gian đổi secret sẽ gửi cả hai chữ ký.
- Mỗi request đều có header theo chuẩn Standard Webhooks: `webhook-id` (id của event, giữ nguyên khi
  thử lại), `webhook-timestamp`, và `webhook-signature` = `v1,` + base64 HMAC-SHA256 của
  `{id}.{timestamp}.{body}`.
- Có thể cấu hình header tùy chỉnh, timeout, số lần thử tối đa và giới hạn tốc độ riêng cho từng
  destination.
- Secret và header tùy chỉnh được lưu bằng cast `encrypted` (mã hóa) và không bao giờ trả về qua API.

### Connection và filter
- Mỗi cặp source/destination có một connection, kèm filter JSON tùy chọn trên body và header:
  ```json
  {"all": [{"path": "body.type", "op": "eq", "value": "invoice.paid"},
           {"path": "headers.x-env", "op": "in", "value": ["prod"]}]}
  ```
  Các toán tử: `eq`, `neq`, `in`, `exists`, `starts_with`, nhóm bằng `all` (tất cả đều đúng) / `any`
  (chỉ cần một điều kiện đúng). Body không phải JSON chỉ khớp được với các điều kiện trên header.

### Thử lại và bảo vệ destination
- Được thử lại: lỗi kết nối, timeout, 408, 429 và 5xx. Các lỗi 4xx khác thất bại ngay.
- Thời gian chờ giữa các lần thử theo `retry_schedule` (30 giây, 2 phút, 10 phút, 1 giờ, 6 giờ, 24 giờ),
  cộng/trừ ngẫu nhiên 20 %. Nếu response 429/503 có `Retry-After` dài hơn thì dùng giá trị đó, tối đa
  24 giờ.
- **Circuit breaker (cầu dao):** sau 20 lần lỗi liên tiếp, destination chuyển sang `circuit_open`; các
  delivery mới nằm chờ ở `pending`. Cứ 5 phút gửi một request thăm dò (probe); nếu thành công thì đóng
  cầu dao và thả dần các delivery đang chờ. Team nhận một email khi cầu dao mở và một email khi đóng.
- **Sweeper** (`deliveries:sweep`, chạy mỗi phút) gửi lại các lần thử bị quá hạn và đặt lại các
  delivery kẹt ở `in_flight`, để việc thử lại vẫn tiếp tục kể cả khi Redis mất job.

### Gửi lại (replay) và hủy
- Gửi lại một delivery, hoặc gửi một event tới một destination khác của cùng team.
- Gửi lại hàng loạt theo source, destination, trạng thái và khoảng thời gian: hiển thị số lượng và yêu
  cầu xác nhận, chạy bằng `Bus::batch()` theo từng lô 500, có thanh tiến độ và có thể hủy. Mỗi team chỉ
  chạy một đợt gửi lại hàng loạt cùng lúc, tối đa 10.000 delivery mỗi đợt.
- Hủy các delivery đang ở `pending` / `retry_scheduled`.
- Các thao tác gửi lại, hủy và đổi secret được ghi vào `audit_logs`.

### Dashboard và xem trực tiếp
- Danh sách event có bộ lọc (source, trạng thái, khoảng thời gian), tìm theo id event hoặc khóa
  idempotency, phân trang bằng cursor.
- Chi tiết event: header, body (dạng đẹp và dạng gốc), mọi delivery và mọi attempt kèm request/response.
- Chi tiết destination: tỉ lệ thành công và độ trễ p95 trong 24 giờ / 7 ngày, trạng thái cầu dao, các
  lỗi gần đây.
- Xem trực tiếp (live tail) qua Reverb trên kênh riêng của team; số liệu trang chủ được cache 30 giây.

### API công khai (`/api/v1`)
- Token Sanctum theo team, với các quyền `read`, `write`, `replay`, giới hạn tốc độ theo từng token.
- CRUD cho source, destination, connection; xem danh sách/chi tiết event và delivery; gửi lại và hủy
  delivery; tạo, xem và hủy đợt gửi lại hàng loạt. Phân trang bằng cursor và một định dạng lỗi thống
  nhất.
- Đặc tả trong [docs/openapi.yaml](docs/openapi.yaml), được bộ test đối chiếu với các route.

### Nơi lưu payload và thời gian lưu giữ
- Interface `PayloadStore` với hai cách lưu `PostgresPayloadStore` và `MongoPayloadStore`, chọn bằng
  `GATEWAY_PAYLOAD_STORE` (`postgres` hoặc `mongo`). Document trong Mongo tự hết hạn nhờ TTL index.
- `payloads:migrate-to-mongo` chuyển body cũ sang Mongo theo từng lô, có thể dừng giữa chừng rồi chạy
  tiếp, và kiểm tra sha256 của từng body sau khi chép.
- `retention:prune` (chạy hằng ngày) xóa các attempt và delivery đã kết thúc cũ hơn `retention_days`
  (30 ngày).
- Gửi lại một event có payload đã hết hạn sẽ hiện thông báo lỗi rõ ràng, không bị crash.

### Tính năng cho production
- Kiểm tra sức khỏe `/up`: database, Redis, số job tồn trong queue (≤ 10.000) và MongoDB; trả `503`
  nếu có mục nào lỗi.
- Laravel Pulse (`/pulse`) và Horizon (`/horizon`), chỉ mở cho các email trong `GATEWAY_ADMIN_EMAILS`.
- Log dạng JSON có `event_id` và `delivery_id` trong context.
- Image production nhiều giai đoạn (FrankenPHP, chạy bằng user không phải root, bật OPcache) và file
  `docker-compose.prod.yml`.

---

## Phát triển trên máy local

### Yêu cầu
- Docker (Docker Desktop trên Windows/macOS)
- Node.js 22 và npm cài trên máy

### Các service (`compose.yaml`)

| Service | Vai trò | Cổng trên máy |
|---|---|---|
| `laravel.test` | Ứng dụng PHP 8.6 (Sail) | `80` (`APP_PORT`), Vite `5173`, Reverb `8080` |
| `pgsql` | PostgreSQL | `5432` |
| `redis` | Queue, cache, lock, giới hạn tốc độ | `6379` |
| `mongodb` | Nơi lưu payload (`mongo:8`, replica set) | — |
| `mailpit` | Bắt email gửi đi | SMTP `1025`, giao diện http://localhost:8025 |

> **Lưu ý cho Windows:** script `./vendor/bin/sail` không chạy được trên máy này. Mọi lệnh bên dưới
> dùng `docker compose exec -T -u sail laravel.test ...` thay thế. Trong Git Bash, chạy
> `export MSYS_NO_PATHCONV=1` trước để đường dẫn trong container không bị đổi sai.
> Trên Linux/macOS có thể thay phần đầu lệnh đó bằng `./vendor/bin/sail`.

Để gõ lệnh ngắn hơn, tạo alias (Git Bash):

```sh
export MSYS_NO_PATHCONV=1
alias sail='docker compose exec -T -u sail laravel.test'
```

### Cài đặt lần đầu

```sh
cp .env.example .env              # nếu đặt APP_PORT, thêm cổng đó vào APP_URL
docker compose up -d              # khởi động app, Postgres, Redis, MongoDB, Mailpit
sail composer install
sail php artisan key:generate
sail php artisan migrate
npm install
npm run build                     # hoặc: npm run dev   (Vite, tự tải lại khi sửa)
```

Mở http://localhost và đăng ký tài khoản.

### Chạy các tiến trình nền

Định tuyến, gửi webhook, cập nhật trực tiếp và lịch chạy định kỳ đều cần một tiến trình riêng. Mở mỗi
lệnh trong một terminal:

```sh
sail php artisan horizon          # worker cho các queue: ingest-routing, deliveries, replays, default
sail php artisan reverb:start     # WebSocket server cho live tail
sail php artisan schedule:work    # deliveries:sweep, destinations:probe, retention:prune
npm run dev                       # Vite, nếu đang sửa giao diện
```

### Thử bằng tay

1. Tạo một **source** (verifier `none` là dễ nhất) và chép URL nhận webhook của nó.
2. Tạo một **destination** trỏ tới route echo dành cho dev, route này trả về mã trạng thái bất kỳ, có
   thể chờ trước khi trả (chỉ chạy ở local):
   `http://laravel.test/dev/echo/200` hoặc `http://laravel.test/dev/echo/500?sleep=2`.
   `laravel.test` được cho phép nhờ `GATEWAY_LOCAL_ALLOWED_HOSTS` ở mọi môi trường trừ production.
3. Tạo một **connection** từ source tới destination đó.
4. Gửi một webhook:
   ```sh
   curl -i -X POST http://localhost/in/<ingest_token> \
     -H 'Content-Type: application/json' \
     -d '{"type":"invoice.paid","id":"evt_1"}'
   ```
   Bạn nhận được `202 {"id":"..."}`. Gửi lại đúng body đó sẽ nhận `200` với cùng id.
5. Xem event và delivery hiện lên ở dashboard và trang **Events**. Đổi destination sang
   `/dev/echo/500` để xem cơ chế thử lại, và sang `/dev/echo/400` để xem thất bại ngay lập tức.
6. Gửi lại một delivery từ trang event, hoặc gửi lại hàng loạt các delivery thất bại từ trang
   **Deliveries**.
7. Tạo API token ở trang **API tokens** rồi gọi API:
   ```sh
   curl -H "Authorization: Bearer <token>" -H 'Accept: application/json' \
     http://localhost/api/v1/events
   ```
8. Email gửi cho team (cầu dao mở/đóng) xuất hiện trong Mailpit: http://localhost:8025.

### Các lệnh hay dùng

```sh
sail php artisan route:list --except-vendor
sail php artisan deliveries:sweep              # gửi lại các lần thử bị mất / đặt lại in_flight bị kẹt
sail php artisan destinations:probe            # thăm dò ngay các destination đang mở cầu dao
sail php artisan retention:prune               # xóa attempt cũ và delivery đã kết thúc
sail php artisan payloads:migrate-to-mongo     # chuyển body sang MongoDB (chạy lại an toàn, chạy tiếp được)
sail php artisan horizon:terminate             # khởi động lại worker sau khi sửa code
docker compose logs -f laravel.test
docker compose down                            # dừng (thêm -v để xóa luôn volume dữ liệu)
```

---

## Kiểm thử và chất lượng code

Cả ba lệnh phải chạy qua trước mỗi commit, và CI ([.github/workflows/ci.yml](.github/workflows/ci.yml))
chạy đúng ba lệnh này mỗi lần push:

```sh
sail composer test                 # Pest: toàn bộ test
sail composer pint -- --test       # Pint: kiểm tra định dạng code
sail composer phpstan              # Larastan, level 7
```

Chạy một phần khi đang làm:

```sh
sail php artisan test --compact tests/Feature/Ingest
sail php artisan test --compact --filter="replay"
sail vendor/bin/pint --dirty       # sửa định dạng các file đã thay đổi
```

Quy tắc viết test:
- Test dùng `Http::fake()`; `Http::preventStrayRequests()` được bật cho mọi test, nên không test nào
  gọi ra mạng thật được.
- Mỗi resource mới cần một test chứng minh team A không thể đọc, sửa hay gửi lại dữ liệu của team B.
- Không bao giờ xóa hoặc bỏ qua một test đang lỗi để nó "qua".

---

## Production

### Các service (`docker-compose.prod.yml`)

Mọi service của ứng dụng dùng chung một image, `webhook-gateway:latest`:

| Service | Chạy gì |
|---|---|
| `migrate` | `php artisan migrate --force` một lần, trước khi các service khác khởi động |
| `app` | Web server FrankenPHP ở cổng `8000` (`APP_PORT`), kiểm tra sức khỏe qua `/up` |
| `horizon` | Các queue worker |
| `scheduler` | `schedule:work` |
| `reverb` | WebSocket server |
| `pulse-worker`, `pulse-check` | Thu thập dữ liệu Pulse và kiểm tra server |
| `pgsql`, `redis`, `mongo` | Nơi lưu dữ liệu, dùng named volume |

### Triển khai

```sh
cp .env.production.example .env.production     # không bao giờ commit file này
# Điền: APP_KEY, APP_URL, DB_PASSWORD, GATEWAY_ADMIN_EMAILS, MAIL_*, REVERB_*
# Tạo key bằng: docker run --rm webhook-gateway:latest php artisan key:generate --show
#   (hoặc ở local: sail php artisan key:generate --show)

docker compose -f docker-compose.prod.yml --env-file .env.production up -d --build
curl -fsS http://localhost:8000/up             # mong đợi 200
```

Sau đó:
- Đặt TLS (HTTPS) phía trước `app` (cổng 8000) và `reverb`, khớp với `APP_URL` và `REVERB_HOST`.
- Đăng nhập bằng một email có trong `GATEWAY_ADMIN_EMAILS` để mở `/horizon` và `/pulse`.
- Cấu hình công cụ giám sát uptime trỏ tới `/up`. Endpoint này trả `503` khi database, Redis hoặc
  MongoDB bị sập, hoặc khi số job tồn trong queue vượt 10.000.

### Cập nhật lên phiên bản mới

```sh
git pull
docker compose -f docker-compose.prod.yml --env-file .env.production up -d --build
```

Service `migrate` chạy các migration còn thiếu trước khi app, Horizon và các service khác khởi động lại.

### Vận hành hằng ngày

```sh
P="docker compose -f docker-compose.prod.yml --env-file .env.production"
$P ps
$P logs -f app horizon                         # log JSON; lọc theo event_id / delivery_id
$P exec app php artisan horizon:status
$P exec app php artisan deliveries:sweep
$P exec app php artisan payloads:migrate-to-mongo
```

Sao lưu, diễn tập khôi phục và cách khôi phục sau khi mất Redis được mô tả trong
[docs/operations.md](docs/operations.md).

### Load test (kiểm thử tải)

Một script k6 gửi 200 request/giây trong 5 phút tới một source có hai destination (một cái trả 200,
một cái trả 500). Xem [docs/load-test.md](docs/load-test.md) để biết cách chạy và kết quả. Tóm tắt:

```sh
docker build -t webhook-gateway:latest .
L="docker compose -p gwload -f docker-compose.prod.yml -f docker-compose.loadtest.yml --env-file .env.production"
$L up -d
$L exec app php artisan db:seed --class=LoadTestSeeder --force   # in ra ingest token
$L run --rm -e INGEST_TOKEN=<token> k6
$L exec -T pgsql psql -U gateway -d gateway -f - < tests/load/report.sql
$L down -v
```

Kết quả hiện có được đo trên một máy trạm Windows chạy Docker Desktop nên chỉ mang tính tham khảo:
không mất event nào, nhưng chưa đạt mục tiêu về độ trễ ingest và thời gian gửi tới destination, do ghi
đĩa (commit) chậm. Hãy chạy lại trên phần cứng giống production trước khi dựa vào các con số này.

---

## Cấu hình

Các thiết lập chính nằm trong [config/gateway.php](config/gateway.php):

| Thiết lập | Mặc định | Biến môi trường |
|---|---|---|
| `max_body_bytes` | 1 MB | — |
| `retry_schedule` | `[30, 120, 600, 3600, 21600, 86400]` giây | — |
| `retry_jitter` | 0.2 | — |
| `response_snippet_bytes` | 4096 | — |
| `retention_days` | 30 | — |
| `circuit_breaker_threshold` | 20 | — |
| `ingest_rate_limit_per_second` | 50 | `GATEWAY_INGEST_RATE_LIMIT_PER_SECOND` |
| `payload_store` | `postgres` | `GATEWAY_PAYLOAD_STORE` (`postgres` hoặc `mongo`) |
| `admin_emails` | không có | `GATEWAY_ADMIN_EMAILS` (cách nhau bằng dấu phẩy) |
| `local_allowed_hosts` | không có | `GATEWAY_LOCAL_ALLOWED_HOSTS` (bị bỏ qua ở production) |

---

## Cấu trúc thư mục

```
app/Actions/        logic nghiệp vụ (IngestWebhook, RouteEventAction, AttemptDelivery, replay, ...)
app/Jobs/           job mỏng: nạp bản ghi rồi gọi action
app/Verifiers/      mỗi bộ xác thực chữ ký một class
app/Support/        bộ kiểm tra SafeUrl
app/Payloads/       interface PayloadStore, cách lưu Postgres và Mongo
app/Enums/          enum cho mọi cột trạng thái
app/Console/        deliveries:sweep, destinations:probe, retention:prune, payloads:migrate-to-mongo
routes/ingest.php   POST /in/{token} (không session, không CSRF)
routes/api.php      /api/v1
routes/dev.php      /dev/echo/{status} (chỉ local)
tests/load/         script k6 và câu truy vấn báo cáo
docs/               roadmap, đặc tả OpenAPI, vận hành, load test
```
