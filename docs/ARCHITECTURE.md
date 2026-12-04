# Zenister — Seni Bina

Dokumen ni terangkan _macam mana_ Zenister dibina, **mengikut kod seperti yang ada sekarang** (bila kod dan dokumen ni berbeza, kod yang betul). Skema DB penuh ada dalam `DATA-MODEL.md`.

Dokumen asal ditulis sebelum kod. Di mana kod mengambil jalan lain, bahagian berkenaan kini menerangkan kod. Di mana sesuatu yang dirancang belum dibina, ia ditanda **belum dibina** dan rancangannya dikekalkan supaya tak hilang. Nombor bahagian dikekalkan kerana komen kod merujuknya (cth. "docs/ARCHITECTURE.md section 5.3").

Dua amaran yang terpakai pada seluruh dokumen:

- **Tiada satu pun connector, inbox, metrik, Stripe atau CHIP pernah dipanggil ke platform sebenar.** Semua diuji dengan `Http::fake`. Apa-apa di bawah tentang tingkah laku platform ialah apa yang kod _cuba_ buat, bukan apa yang telah disahkan.
- Kod masih berubah. Kawasan `app/Api`, `app/Mcp`, `app/Posts`, `app/Actions/Engine` dan `app/Actions/Media` sedang disunting semasa dokumen ni ditulis; butiran di situ sah setakat 25 Nov ~14:30.

Pembahagian kerja antara dokumen: model status ada dalam enum `App\Enums\PostStatus` / `PostTargetStatus` dan matriks peranan dalam `App\Enums\TeamPermission`; `API.md` ialah kontrak awam (endpoint, katalog kod ralat, event webhook, tool MCP); `DEPLOY.md` ialah cara pasang di Easypanel. Dokumen ni terangkan mekanisme di belakangnya dan merujuk ke sana, bukan mentakrif semula.

Tiga keputusan yang membentuk hampir semua bahagian lain (ketiga-tiganya benar dalam kod):

1. **Postgres ialah sumber kebenaran untuk semua yang "kena jadi nanti"** — post berjadual (`post_targets.due_at`), retry, poll status video, webhook keluar (`webhook_deliveries.next_attempt_at`), langkah flow yang tertunda (`flow_runs.resume_at`), tarikan inbox (`inbox_sync_states.next_sync_at`), baris batch yang menunggu. Queue cuma "hint" bahawa ada kerja. Job hilang = lambat seminit, bukan hilang.
2. **Satu Action per kes guna.** Controller Inertia, API awam dan MCP tool menterjemah input/output dan memanggil kelas yang sama dalam `app/Actions`. Kebenaran, had pelan, audit dan event berada dalam Action (atau kelas akses yang Action panggil).
3. **Connector isytihar, enjin laksana.** Connector cuma tahu API platform dan bagi manifest + langkah. Retry, checkpoint, kunci token, tahan (hold) dan status diurus enjin sekali untuk semua 14 platform.

---

## 1. Gambaran sistem & peranan runtime

```mermaid
flowchart LR
    subgraph Klien
        B[Browser<br/>Inertia + React]
        A[Klien API<br/>zen_live_… / zen_test_…]
        M[Klien MCP<br/>Claude dll.]
    end

    T[Traefik<br/>Easypanel]

    subgraph Imej["Satu imej Docker, 3 peranan"]
        W[web<br/>FrankenPHP mod klasik]
        H[worker<br/>queue:work]
        S[scheduler<br/>schedule:work]
    end

    PG[(PostgreSQL<br/>sumber kebenaran)]
    RD[(Redis / Valkey<br/>queue · cache · sesi)]
    R2[(Disk media<br/>tempatan, atau Cloudflare R2)]

    P[[14 platform sosial]]
    X[[Stripe · CHIP · Sendscape]]

    B --> T
    A --> T
    M --> T
    T --> W
    B -. upload berbahagian .-> R2

    W --> PG
    W --> RD
    S -->|tuntut yang due: FOR UPDATE SKIP LOCKED| PG
    S -->|tolak job| RD
    RD --> H
    H --> PG
    H --> R2
    H <-->|publish · poll · sync| P
    P -->|webhook Meta, Telegram| T
    H --> X
    X -->|webhook| T
```

### Peranan

| Peranan       | Arahan (ditetapkan `docker/entrypoint.sh`)                         | Buat apa                                                                                     | Scale                                    |
| ------------- | ------------------------------------------------------------------ | -------------------------------------------------------------------------------------------- | ---------------------------------------- |
| **web**       | `frankenphp run` (Caddy, **mod klasik**: setiap permintaan but framework) | Inertia, `api/v1`, MCP (`/mcp`), `/admin` (Filament), webhook masuk, callback OAuth. Juga jalankan `migrate --force` semasa mula (`RUN_MIGRATIONS=true`) | ×N di belakang Traefik                   |
| **worker**    | `php artisan queue:work --tries=3 --timeout=60 --sleep=3` (`WORKER_COMMAND`, `WORKER_ARGS`) | Jalankan job queue                                                                           | ×N                                       |
| **scheduler** | `php artisan schedule:work`                                        | Jam sistem: jadual dalam `routes/console.php` (lihat jadual di bawah)                        | 1 (dua pun selamat untuk terbit, §5.1)   |

Peranan dipilih dengan `CONTAINER_ROLE` (atau argumen pertama); apa-apa argumen lain dijalankan sebagai arahan (cth. `php artisan migrate --force`). Semua peranan kongsi **satu imej** (`docker/Dockerfile`, multi-stage, asas `dunglas/frankenphp`, `ffmpeg`/`ffprobe` statik untuk media). Versi kod tak boleh lari antara web dan worker.

**Belum dibina / belum dipasang** (dirancang dalam versi asal dokumen ni):

- **Octane mod worker** — web jalan FrankenPHP mod klasik. Middleware `ApplySystemSettings` dah ditulis supaya proses panjang selamat, tapi Octane sendiri tak dipasang.
- **Horizon** — worker ialah `queue:work` biasa; tiada supervisor per queue (§10.9).
- **Reverb / WebSocket** — tiada. Skrin Inbox dan status terbit guna polling HTTP.
- Peranan `migrate` berasingan dan arahan partition — migrasi dijalankan peranan `web` semasa mula; tiada jadual ber-partition (§10.4).
- `/health/ready` — hanya `/up` (bawaan Laravel) wujud.

### Jadual sebenar (`routes/console.php`)

| Arahan / tugas                   | Kekerapan                  | Buat apa                                                                                             |
| -------------------------------- | -------------------------- | ---------------------------------------------------------------------------------------------------- |
| `posts:dispatch`                 | setiap minit               | Jam enjin terbit: tuntut target yang due, tolak job (§5.1); juga sapu target tertahan (`TargetHolds::sweep`) |
| `inbox:sync`                     | setiap minit               | Tolak tarikan inbox yang due; tanda gagal balasan yang "sending" terlalu lama (§7.1)                |
| `webhooks:work`                  | setiap minit               | Tolak semula penghantaran webhook yang jobnya hilang, matikan endpoint yang lama gagal, padam penghantaran > 30 hari |
| `flows:run`                      | setiap minit               | Jam tindakan tertunda flow + jaring untuk run yang jobnya hilang; serah flow milik ahli yang dah keluar (§7.3) |
| `batches:resume`                 | setiap 2 minit             | Sambung larian jadual batch yang terhenti (§6.3)                                                     |
| `channels:refresh-tokens`        | setiap 5 minit             | Refresh token yang hampir tamat; tanda channel yang tokennya tamat dan tak boleh diperbaharui (§5.7) |
| `flows:poll-sources`             | setiap 5 minit             | Semak suapan RSS/Atom yang due                                                                       |
| `billing:run`                    | setiap 5 minit             | Perbaharui langganan CHIP, cuba semula bayaran gagal, tamatkan trial/pelan, tutup checkout terbiar (§9.5) |
| `series:materialise`             | setiap jam                 | Tulis kejadian siri berulang untuk minggu-minggu depan (§6.2)                                        |
| `channels:check-health`          | setiap jam                 | Setiap channel disemak dengan platformnya kira-kira sekali sehari                                    |
| `insights:sync`                  | setiap jam, minit ke-20    | Tolak sync harian metrik (§7.2)                                                                      |
| padam `api_idempotency_keys` luput | setiap jam               | `Idempotency-Key` diingat 24 jam (§8.2)                                                              |
| padam jemputan team luput        | harian                     |                                                                                                      |
| `passport:purge`                 | harian 03:10               | Token dan kod OAuth yang dibatal/luput                                                               |
| `media:prune`                    | harian 03:30               | Fail dipadam keluar dari storan selepas seminggu; upload tak selesai selepas sehari                  |
| `insights:prune`                 | harian 04:10               | Padam baris harian lebih lama daripada sejarah terpanjang mana-mana pelan                            |

Semua guna `withoutOverlapping()`. Tiada `onOneServer()` dan tiada kekerapan bawah seminit: "terbit sekarang" dan "retry" memanggil dispatcher terus untuk post itu supaya tak menunggu minit berikutnya.

### Deploy di Easypanel

Butiran penuh dalam `DEPLOY.md`. Ringkasnya:

- Tiga servis app (imej sama, `CONTAINER_ROLE` berbeza) + Postgres + Redis/Valkey. Dalam produksi `SESSION_DRIVER`, `CACHE_STORE` dan `QUEUE_CONNECTION` ialah `redis` (`docker-compose.yml` menjalankan susunan ni untuk self-host). `.env.example` (dev) guna `database` untuk ketiga-tiganya.
- Env hanya untuk rahsia but (`APP_KEY`, `APP_URL`, `DB_*`, `REDIS_*`). Kunci integrasi lain duduk dalam DB dan disunting dari `/admin` (§9.7).
- **`config:cache` sengaja dimatikan** dalam imej (`CACHE_CONFIG=false`): ia akan menyimpan rahsia dari `/admin` dalam teks biasa dan membekukan tetapan. `route:cache`, `view:cache`, `event:cache` dan `filament:optimize` dijalankan setiap container semasa mula.
- CI (`.github/workflows/ci.yml`): Pint, PHPStan, ujian, semakan jenis/lint/build JS, dan bina imej produksi sebagai semakan. **Belum dibina:** push imej ke registry, langkah deploy automatik, perbandingan OpenAPI dalam CI. `.github/workflows/tests.yml` (bawaan starter kit) masih wujud dan patut dipadam.
- Peraturan migrasi **expand → migrate → contract** kekal sebagai amalan yang dirancang; belum pernah diuji kerana belum ada deploy sebenar. **Staging Easypanel belum dibuat.**
- Worker dapat `SIGTERM` → habiskan job semasa. Kalau terbunuh juga, lease dalam Postgres yang selamatkan (§5.3).

---

## 2. Susun atur direktori

```
app/
  Actions/                 # SATU kelas = SATU kes guna (kaedah awam `handle()`).
    Posts/                 #   SavePost, SchedulePost, QueuePost, PublishPostNow, ReschedulePost, UnschedulePost,
                           #   RetryTarget, DuplicatePost, DeletePost
    Channels/              #   StartConnect, FinishConnect, ConnectSelectedAccounts, SaveConnectedAccount,
                           #   DisconnectChannel, SetChannelPaused, CheckChannelHealth, UpdateQueueSlots
    Media/                 #   StartUpload, CompleteUpload, ProcessMedia, ImportMediaFromUrl, DeleteMedia
    Series/                #   StartSeries, UpdateSeries, StopSeries, MaterialiseSeries
    Batch/                 #   CreateBatch, AddBatchRows, UpdateBatch(Rows), DeleteBatch(Rows), ScheduleBatch,
                           #   ProcessBatchRows, ResumeStalledBatches
    Inbox/  Insights/  Flows/  Webhooks/  Billing/  Teams/  Fortify/
    Admin/                 #   tindakan superadmin (SuspendUser, OverrideLimits, SaveConnectorApp, SaveIntegrationSettings…)
    Engine/                #   dipanggil job/scheduler: ClaimDueTargets, DispatchDueTargets, PublishTarget, SettlePost,
                           #   RefreshChannelToken, TargetHolds, ReturnTargetsToDraft, StartAfterPublish
  Api/                     # API awam v1: Middleware/ (AuthenticateApiKey, RequireScope, RequireFeature, ThrottleApi,
                           #   Idempotency, StartApiRequest), Problems/ (problem+json), Pagination/CursorPaginator,
                           #   Resources/ (bentuk JSON), Posts/ (PostInput, PostWriter, Preflight), Keys/, PublicId, Input,
                           #   Links/ (connect link), UploadLinks/ (pautan muat naik media), Members/ (jemputan melalui API)
  Audit/                   # Audit (penulis log audit), AuditActor
  Batch/                   # logik mod Batch: BatchCsv, RowChecker, RowData, ChannelMatcher, ChannelDefaults, BatchAccess…
  Billing/                 # Subscriptions (satu tempat langganan berubah), Gateways/ (StripeGateway, ChipGateway),
                           #   Contracts/Gateway, Proration, Invoicing, Coupons, Tax, GatewayEvents, RevenueReport, UpgradeUrl
  Connectors/
    Contracts/             # Connector, Publisher, AuthFlow, InboxSource, InboxWebhooks, MetricsSource,
                           #   RegistersInstanceApps, AlwaysChoosesAccounts
    Manifest/              # Manifest, PostType, OptionField, ConnectField, MetricsProfile, WeightedText
    Inbox/                 # InboxManifest, InboxKind, InboxItem, InboxPage, InboxTarget, InboxAction, InboxSent…
    Runtime/               # ConnectorRegistry, ChannelContext(s), PlatformHttp, Step, StepPlan, StepResult, Checkpoint,
                           #   PublishRequest, PublishMedia, MediaBytes, UploadWindow, TokenSet, ConnectorException, ErrorKind…
    Exceptions/            # AuthExpired, TransientError, PermanentError, RestartPlan…
    OAuth/                 # OAuth2Connector, GoogleOAuthConnector, MetaGraph, MetaWebhooks (asas dikongsi)
    ConnectorCatalog.php   # 14 platform: kaedah auth, medan kelayakan admin, skop
    ConnectorDefinition.php, ConnectorApps.php
    Facebook/ Instagram/ Threads/ TikTok/ X/ Bluesky/ Mastodon/ Telegram/
    Pinterest/ LinkedIn/ YouTube/ GoogleBusiness/ Tumblr/ WordPress/
                           #   setiap satu: …Connector.php, dan bila ada: …Inbox.php, …Metrics.php, …Comments.php
  Console/Commands/        # posts:dispatch, series:materialise, batches:resume, channels:refresh-tokens,
                           #   channels:check-health, inbox:sync, insights:sync, insights:prune, flows:run,
                           #   flows:poll-sources, webhooks:work, billing:run, media:prune,
                           #   zenister:make-superadmin, zenister:telegram-webhook
  Data/                    # hanya TeamPermissions, UserTeam (prop Inertia). Tiada lapisan Data umum (§3.1)
  Entitlements/            # Entitlements, TeamEntitlements, Limit, Feature, UsageMeter
  Enums/                   # status dan peranan (PostStatus, PostTargetStatus, HoldReason, TeamRole, TeamPermission…)
  Events/  Listeners/      # event domain (Posts/, Inbox/) → SendPostWebhooks, SendInboxWebhooks, TriggerFlows…
  Exceptions/              # EntitlementException, PlanLimitReached, FeatureNotInPlan, Posts/*, Batch/*, Webhooks/*
  Filament/                # panel /admin: Resources, Pages (Connectors, Integrations), Widgets
  Flows/                   # FlowEngine, FlowRunner, FlowRules, Conditions, Template, HourlyLimit, DryRun,
                           #   Steps/, Feeds/ (FeedReader, FeedParser), Contracts/ (InboxGateway, CommentsOnPosts)
  Http/
    Controllers/           # ikut kawasan: Posts/, Channels/, Inbox/, Insights/, Flows/, Media/, Billing/, Settings/,
                           #   Teams/, Onboarding/, Site/, Auth/ (SocialAuthController), Api/V1/, Api/Hosted/, Webhooks/
    Middleware/            # EnsureTeamMembership, ApplySystemSettings, AuthenticateAdmin, EnsureAccountIsActive,
                           #   EnsureSessionIsCurrent, HandleInertiaRequests, VerifySendscapeSignature…
    Requests/              # Form Request untuk Posts, Settings, Teams
  Inbox/                   # InboxSources, ThreadQueries, ThreadActions, InboxPresenter, InboxBadge, FlowsGateway
  Insights/                # InsightsReport, BestTimes, InsightsHistory, InsightsPolicy, MetricsSources, InsightsCsv
  Jobs/                    # nipis: PublishTargetJob, DeliverWebhookJob, RunFlowJob, RefreshChannelTokenJob,
                           #   CheckChannelHealthJob, Inbox/*, Insights/*, Media/*, Batch/*
  Mail/                    # WelcomeMail, Transport/SendscapeTransport
  Mcp/                     # ZenisterServer, Tools/ (39 tool), OAuth/ (izin, DCR, skop), Http/ (AuthenticateMcp,
                           #   EnsureMcpInPlan), Support/ (ChannelSelector, ToolError…)
  Media/                   # MediaStorage, ImageTools, VideoTools, MediaPresenter
  Models/                  # Eloquent. Tiada trait skop workspace (§9.2)
  Notifications/           # Posts/, Billing/, Flows/, Teams/, Webhooks/
  Observers/               # ChannelObserver (tahan / lepas / draf bila status channel berubah)
  Onboarding/  Site/       # aliran pengguna baru; laman awam (PublicPlans, Seo)
  Posts/                   # PostAccess, PostValidator, PostQuota, PostPresenter, PostQuery, SlotAllocator,
                           #   SeriesRule, SeriesTemplate, PublishingPolicy, TargetContentResolver, ScheduleTime…
  Providers/               # App, Fortify, Settings, Flows, Mcp, Media, Posts, Mail, Filament/AdminPanelProvider
  Settings/                # SystemSettings (baca/tulis tersulit), IntegrationCatalog, Integration, Field
  Support/                 # SafeHttp (SSRF guard), AdminTwoFactor
  Webhooks/                # webhook KELUAR: WebhookEvents, WebhookEventType, WebhookSender, WebhookSignature,
                           #   WebhookPayloads, DeliveryPolicy…
resources/js/
  app.tsx
  pages/                   # plan, inbox, insights, flows, channels (+ channels/choose), posts/{composer,batch},
                           #   settings/{profile,security,api-keys,webhooks,connected-apps,billing}, teams/*,
                           #   auth/*, oauth/authorize, site/{home,pricing,privacy,terms,security}
  layouts/                 # app/app-rail-layout (rail ikon), auth/, settings/, composer-layout, site-layout
  features/                # logik UI ikut kawasan: composer, plan, posts, batch, media, channels, inbox, insights,
                           #   flows, billing, api-keys, webhooks, onboarding, site
  components/zen/          # kit komponen Zenister (gelap bergradient, lihat DESIGN.md)
  lib/                     # motion (preset gerakan), utils, weighted-text (kiraan aksara X)
  types/                   # ditulis tangan: posts.ts, media.ts, batch.ts, channels.ts, entitlements.ts…
  routes/ actions/ wayfinder/   # DIJANA oleh Wayfinder — jangan sunting
routes/                    # web.php, settings.php, api.php, ai.php (MCP + OAuth), webhooks.php, media.php, console.php
config/                    # publishing, inbox, insights, flows, webhooks, api, mcp, media, billing, admin, site…
tests/
  Feature/{Admin,Api,Audit,Auth,Billing,Channels,Entitlements,Flows,Inbox,Insights,Mail,Mcp,Media,
           Onboarding,Posts,Settings,Site,Teams,Webhooks}/
  Unit/
```

Peraturan kecil yang dipegang kod:

- **Tiada route model binding untuk model tenant.** Controller terima ID sebagai string dan cari rekod di dalam workspace (`where('team_id', …)`). API awam terima ID awam (`post_…`) dan menyahkodnya dengan `App\Api\PublicId`.
- **Enum = lajur `string`/`text`** di-cast ke enum PHP (bukan `$table->enum()`).
- **Perbezaan ikut platform keluar dari manifest**, bukan `match` platform di luar `app/Connectors`. (Tiada ujian seni bina yang menguatkuasakannya; `tests/Feature/Channels/CatalogConsistencyTest` menyemak katalog, registry dan manifest sepadan.)
- **Nama dalam kod ialah `Team` / `team_id`**; UI dan API menyebutnya "workspace".

Yang dirancang tapi **belum dibina**: `app/Data` (spatie/laravel-data) sebagai sumber tunggal validasi/JSON/jenis TS; `app/Tenancy` (`WorkspaceContext`, `Actor`); `app/Outbox`; `lang/` (UI English sahaja); `tests/Arch`, `tests/Parity`, `tests/Resilience`, `tests/Browser`; enjin preflight TypeScript.

---

## 3. Corak Action + Data

### 3.1 Peraturan

| Lapisan                    | Dalam kod sekarang                                                                                                                                             |
| -------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Action** (`app/Actions`) | Kebenaran, entitlements, transaksi, model, audit, event (`DB::afterCommit(fn () => event(...))`). Satu kaedah awam `handle()`. Tak sentuh `Request`, Inertia atau MCP |
| **Controller web**         | Validasi (Form Request atau `$request->validate`), cari rekod dalam workspace, panggil Action, bentuk respons dengan kelas `…Presenter`                         |
| **Controller API v1**      | Baca input secara ketat (`App\Api\Input`: medan tak dikenali ditolak), panggil Action yang sama, jawab dengan `App\Api\Resources\*`                              |
| **MCP tool**               | `schema()` + `run()`; panggil Action yang sama sebagai ahli pemegang token; ralat jadi `ToolError`                                                             |
| **Job**                    | Nipis: panggil satu Action enjin. `tries = 1` untuk kerja yang ada keadaan sendiri dalam Postgres                                                              |

**Lapisan Data belum dibina.** Rancangan asal (spatie/laravel-data sebagai satu sumber untuk validasi, JSON API, OpenAPI, skema MCP dan jenis TypeScript) tak dilaksana. Sebagai ganti: bentuk input Action didokumen dalam docblock (`SavePost`), web guna Form Request, API guna `App\Api\Input`/`PostInput`, MCP guna skema tool sendiri, dan jenis TypeScript ditulis tangan dalam `resources/js/types/`. Akibatnya bentuk yang sama ditakrif di beberapa tempat; yang menyatukannya ialah Action di bawah.

Satu pengecualian kepada "satu Action per kes guna": peraturan ahli dan jemputan workspace hidup dalam controller dan Form Request bawaan starter kit (`Http\Controllers\Teams`, `Http\Requests\Teams`), bukan dalam Action, jadi API awam mengulanginya satu demi satu dalam `App\Api\Members\MemberAdmin`.

**Siapa yang bertindak.** Tiada kelas `Actor` tunggal. Setiap pintu menyelesaikan kepada seorang `User` + satu `Team`, dan Action menerima `User` itu:

| Pintu            | Siapa                                                                                                         | Semakan                                                                                                          |
| ---------------- | ------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------- |
| Web              | Pengguna yang login, workspace semasa (`/app/…`, `?workspace=` untuk menukar)                                                    | `EnsureTeamMembership`, kemudian `$user->hasTeamPermission($team, TeamPermission::X)` / `Gate::authorize('workspace', …)` / `PostAccess` |
| API v1           | `ApiContext`: key, workspace key itu, dan **ahli yang mencipta key**                                           | `RequireScope`: skop key **dan** peranan semasa pencipta key (kedua-duanya siling)                               |
| MCP              | `McpContext`: ahli pemegang token OAuth, dalam satu workspace (`ws:{id}`)                                      | Skop token ∩ peranan ahli, dibaca dari DB setiap panggilan                                                       |
| Flow             | `FlowActor`: ahli yang ditetapkan (`flows.acts_as`), kalau tak pembuat flow; kalau dia dah keluar atau hilang hak → pemilik workspace | Sama seperti ahli itu                                                                                            |
| Sistem           | Tiada pengguna (scheduler, enjin)                                                                             | Audit ditulis sebagai `system`                                                                                   |

**Ralat.** Action lempar exception domain (`App\Exceptions\*`: `PlanLimitReached`, `FeatureNotInPlan`, `Posts\InvalidPostState`, `Posts\PostValidationFailed`, …), `ValidationException` atau `AuthorizationException`. Setiap pintu menterjemah sendiri: web → ralat borang Inertia / JSON; API → `App\Api\Problems\ProblemFactory` (`application/problem+json`, dipasang dalam `bootstrap/app.php` untuk `api/v1/*`); MCP → `ToolError` (`isError: true` + objek masalah). Kod ralat mengikut katalog `API.md` §2.

### 3.2 Contoh hujung-ke-hujung: `SchedulePost`

Post disimpan dahulu sebagai draf (`SavePost`), kemudian diberi masa (`SchedulePost`). Tandatangan sebenar:

```php
// app/Actions/Posts/SchedulePost.php
public function handle(
    User $actor,
    Post $post,
    ?string $at = null,        // masa dinding dalam $timezone, atau detik tepat ("…Z"). null = sekarang
    ?string $timezone = null,  // lalai: zon masa workspace
    ?string $targetId = null,  // hanya target ini (masa sendiri bagi satu channel)
    bool $queue = false,       // setiap target ambil slot giliran kosong seterusnya (QueuePost)
): Post
```

Urutan di dalamnya:

1. `PostAccess::for($actor, $team)` — mesti boleh terbit dan memiliki akses ke post itu (Contributor: draf sahaja).
2. Dalam satu transaksi dengan post dikunci (`lockForUpdate`): tolak kalau mana-mana target sedang diterbit (`InvalidPostState`).
3. `PostValidator` semak post terhadap setiap channel (manifest + had akaun + larian kering `plan()` connector). Tak lulus → `PostValidationFailed` dengan laporan.
4. Mod `queue`: `SlotAllocator::claim()` di bawah kunci channel (§6.1).
5. Setiap target: tempah satu tempat dalam "post sebulan" untuk bulan masanya jatuh (`PostQuota`), tulis `status = scheduled`, `scheduled_at`, `due_at`. Channel yang perlu sambung semula / dijeda → target terus ditahan (`TargetHolds`).
6. `SettlePost` kira status post; `Audit::record('post.scheduled', …)`; event `PostScheduled` selepas commit.
7. Mod `now` sahaja: `DispatchDueTargets` dipanggil untuk post itu supaya tak tunggu minit berikutnya.

Action **tak dispatch job publish** untuk jadual masa depan. Ia cuma tulis `due_at`; dispatcher yang ambil (§5.1). "Terbit sekarang" (`PublishPostNow`) ialah laluan yang sama dengan masa = sekarang.

**Tiga pintu masuk**, satu Action:

| Pintu | Kod                                                                                                        | Beza                                                                                                                     |
| ----- | ---------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------ |
| Web   | `Http\Controllers\Posts\PostController::schedule` (`POST /app/posts/{post}/schedule`)              | Composer autosave dengan `SavePost`, kemudian butang Schedule                                                            |
| API   | `Api\V1\PostController` → `App\Api\Posts\PostWriter` (`POST /api/v1/posts`)                                | Satu permintaan buat kedua-dua langkah (`SavePost` lalu `SchedulePost`/`QueuePost`); post yang tak boleh dijadual **tak ditinggalkan sebagai draf**. Key ujian tak mengambil slot giliran sebenar |
| MCP   | `Mcp\Tools\CreatePost`, `SchedulePost`, `QueuePost`, `PublishPost`                                         | `ChannelSelector` terjemah pemilih channel dahulu (§8.6)                                                                 |

### 3.3 Dari Data ke frontend dan dokumen

Rancangan asal (kelas Data → OpenAPI → jenis TS → skema MCP, dijana dan dibanding dalam CI) **belum dibina**. Yang ada:

- **Wayfinder** jana `resources/js/routes`, `actions` dan `wayfinder` dari route (build Vite menjananya; secara manual `php artisan wayfinder:generate --with-form`).
- **Jenis TypeScript ditulis tangan** dan dicerminkan dari kelas Presenter (`resources/js/types/posts.ts` ↔ `App\Posts\PostPresenter`, `features/inbox/types.ts` ↔ `InboxPresenter`, dsb.).
- **`docs/openapi.yaml`** dihidang di `GET /api/v1/openapi.yaml`; ia dicantum dari fragmen yang ditulis tangan (bukan dari kelas Data), lihat §8.5. `tests/Feature/Api/OpenApiTest.php` gagal bila ada route yang tiada dalam fail itu.

### 3.4 Ujian seni bina yang menguatkuasakan

**Belum dibina.** Tiada `tests/Arch` dan tiada `tests/Parity`. Peraturan §3.1 dipegang melalui semakan kod dan PHPStan sahaja. Yang dirancang dan masih berbaloi dibuat:

- pintu masuk nipis (controller dan tool MCP tak sentuh connector terus);
- Action tak kenal pengangkutan (`Illuminate\Http`, Inertia, `Laravel\Mcp`);
- job hanya panggil enjin;
- setiap model tenant diskop workspace;
- pariti: senario sama melalui web, `api/v1` dan MCP memberi keadaan DB dan kod ralat yang sama.

Yang paling hampir hari ini: ujian feature per kawasan (web, `tests/Feature/Api`, `tests/Feature/Mcp`) yang menguji Action yang sama melalui setiap pintu secara berasingan.

---

## 4. Rangka connector

### 4.1 Antara muka

Connector wajib laksana `Connector`; yang lain pilihan. Kontrak sebenar (`app/Connectors/Contracts`):

```php
interface Connector
{
    public function manifest(): Manifest;      // statik, tiada IO
    public function auth(): AuthFlow;
    public function health(ChannelContext $ctx): ChannelProfile;   // profil hidup = semakan kesihatan
}

interface AuthFlow
{
    public function inputRules(): array;                                   // apa yang ditaip sebelum mula (server, handle…)
    public function start(ConnectAttempt $attempt): ConnectChallenge;      // tiada apa / redirect / kod sekali-guna
    public function finish(ConnectAttempt $attempt, array $callback): array;  // list<ConnectedAccount>
    public function refresh(ChannelContext $ctx): TokenSet;
    public function revoke(ChannelContext $ctx): void;                     // usaha terbaik
}

interface Publisher
{
    public function channelLimits(ChannelContext $ctx): array;   // had ikut akaun (text_max, media_max…), tiada IO
    public function plan(PublishRequest $request): StepPlan;     // tulen: tiada IO, kunci langkah stabil
    public function run(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): StepResult;
    public function reconcile(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): ?StepResult;
    public function delete(string $externalId, ChannelContext $ctx): void;
    public function resources(string $kind, ChannelContext $ctx, array $params = []): array;  // papan, kategori…
}

interface InboxSource
{
    public function inboxManifest(): InboxManifest;
    public function inboxPull(ChannelContext $ctx, InboxKind $kind, CarbonImmutable $since, array $cursor = []): InboxPage;
    public function inboxReply(ChannelContext $ctx, InboxTarget $to, string $text): InboxSent;
    public function inboxAct(ChannelContext $ctx, InboxTarget $item, InboxAction $action): array;   // like, hide, delete
}

interface InboxWebhooks        // InboxSource yang platformnya menolak item ke Zenister
{
    public function parseWebhook(array $payload): array;
    public function subscribeWebhook(ChannelContext $ctx): void;
}

interface MetricsSource
{
    public function metrics(): MetricsProfile;
    public function supportsChannel(Channel $channel): bool;
    public function channelMetrics(ChannelContext $ctx, CarbonImmutable $from, CarbonImmutable $to): ChannelMetrics;
    public function postMetrics(ChannelContext $ctx, array $externalIds): array;
}
```

Tambahan kecil: `RegistersInstanceApps` (Mastodon: app didaftar per server), `AlwaysChoosesAccounts` (paksa skrin pilih akaun), dan `App\Flows\Contracts\CommentsOnPosts` (komen pertama, dilaksana kelas `…Comments.php`).

- `StepResult` ada empat bentuk: `done` (simpan data ke checkpoint), `wait(saat)` (platform masih proses; jangan pegang worker), `published(externalId, url)`, dan `absent` (jawapan `reconcile()`: "pasti belum jadi").
- `reconcile()` pulang hasil langkah (dah jadi), `StepResult::absent()` (pasti belum, selamat dijalankan) atau `null` (tak boleh tahu).
- `ChannelContext` = channel + token (dinyahsulit) + kelayakan app + klien HTTP (`PlatformHttp`). Connector **tak pernah** baca DB, refresh token, atau tidur. Enjin yang buat, melalui `ChannelContexts`.
- Pengesahan tandatangan webhook dibuat controller (`MetaWebhookController`, `TelegramWebhookController`), bukan connector; connector hanya membaca payload yang dah disahkan.
- Sumber inbox dan metrik bukan kaedah pada kelas connector utama: ia kelas berasingan dalam folder platform (`FacebookInbox`, `FacebookMetrics`) yang didaftar dalam `App\Inbox\InboxSources` dan `App\Insights\MetricsSources`.

### 4.2 Manifest keupayaan

Manifest terbahagi dua dalam kod: separuh admin ialah `ConnectorDefinition` (dalam `ConnectorCatalog`), separuh produk ialah `Manifest` yang membungkusnya. Dihantar ke React sebagai JSON (`Manifest::toArray()`).

| Bahagian                                          | Isi                                                                                                                                          | Di mana                                  | Diguna oleh                         |
| ------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------- | ----------------------------------- |
| `platform`, `name`, `channel`, `appReview`        | Identiti; nama jenis channel; sama ada platform perlu semakan app                                                                            | `ConnectorDefinition`                    | Channels, admin                     |
| `auth`                                            | `oauth2`, `oauth2_pkce`, `credentials`, `instance_oauth`, `bot_code`                                                                         | `ConnectorDefinition`                    | Flow connect                        |
| `credentialFields[]`                              | Medan kelayakan app developer (`App\Settings\Field`)                                                                                         | `ConnectorDefinition`                    | **Borang admin dijana dari sini**   |
| `scopes`, `optionalScopes`, `capabilities`        | Skop per keupayaan (`publish`, `inbox`, `insights`); skop terbit yang channel boleh hidup tanpanya                                           | `ConnectorDefinition`                    | Connect, semakan skop               |
| `hasRedirectUrl`, `hasWebhook`, `consoleUrl`, `note` | URL untuk ditampal ke konsol developer platform                                                                                           | `ConnectorDefinition`                    | Panduan sebelah borang admin        |
| `connectFields[]`, `connectHelp`, `helpUrl`       | Apa yang pengguna taip untuk sambung (server Mastodon, URL WordPress, handle + app password)                                                 | `Manifest`                               | Dialog connect                      |
| `postTypes[]`                                     | Jenis post: `key`, `label`, `textMax`, `countBy` (`chars`/`graphemes`/`bytes`/`weighted`), `textRequired`, `mediaMin`, `mediaMax`            | `Manifest` → `PostType`                  | `PostValidator`, composer           |
| `options[]`                                       | Medan pilihan platform (`OptionField`): papan Pinterest, tajuk/privasi YouTube, privasi TikTok, tag Tumblr…                                  | `Manifest`                               | Langkah Channels composer, API, Batch |
| `features`                                        | `firstComment`, `thread`, `deletePost`, `nativeIdempotency`                                                                                  | `Manifest`                               | Composer, enjin, after-publish      |
| `ops`                                             | `refreshMarginSeconds` (lalai 900 s) dan seumpamanya                                                                                         | `Manifest`                               | Enjin                               |
| `inbox`                                           | `InboxManifest`: jenis → tindakan (`reply`/`like`/`hide`/`delete`), `webhook`, `polling`, `pollSeconds`, skop per jenis, tetingkap balas, panjang balasan, jenis channel yang ada inbox | kelas `…Inbox`                           | Inbox                               |
| `metrics`                                         | `MetricsProfile`: metrik channel dan post, `historyDays`, `maxRangeDays`, `correctionDays`, had kelompok, nota per metrik                     | kelas `…Metrics`                         | Insights                            |

Beza dari rancangan asal:

- **`PostType` hanya bawa had teks dan bilangan media.** Had mime, saiz, dimensi, nisbah aspek dan tempoh per jenis post **belum ada dalam manifest**; apa yang connector tak boleh terbit ditangkap oleh larian kering `plan()` dalam `PostValidator` dan oleh `channelLimits()`.
- **`options` ialah senarai `OptionField`**, bukan JSON Schema.
- **Override operasi dari admin belum dibina.** Lajur `connectors.overrides` wujud tapi tiada kod yang membacanya; had kadar per jam, had post harian, `prepareLeadSeconds` dan `maxProcessingWait` per connector tak wujud dalam manifest. Nombor enjin datang dari `config/publishing.php` untuk semua platform (§5.5).

### 4.3 Registry

`ConnectorRegistry` pegang 14 connector mengikut `platform`. Ia jawab:

| Kaedah                              | Jawapan                                                                                                                                  |
| ----------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------- |
| `platforms()`, `has()`, `get()`     | Senarai dan kelas connector                                                                                                              |
| `publisher($platform)`              | `Publisher`, atau `null` bila connector belum boleh terbit atau superadmin matikan `publish`. Enjin layan `null` sebagai `connector_disabled` dan **menahan** post |
| `manifests()`                       | Untuk frontend                                                                                                                           |
| `availability($team, $platform)`    | `AVAILABLE` / `UNAVAILABLE` (tak dikonfigurasi atau dimatikan) / `NOT_IN_PLAN` — untuk connect **baru**                                   |
| `enabledFor($team)`                 | Platform yang workspace boleh sambung sekarang (suis admin ∩ pelan)                                                                      |
| `inPlan($team, $platform)`          | Sama ada pelan (masih) menawarkan platform itu, untuk channel yang **dah disambung**: kalau tidak, post ditahan (`connector_not_in_plan`) dan sync Inbox/Insights melangkaunya. (Baru ditambah 25 Nov; sedang disunting semasa dokumen ditulis) |
| `scopes()`, `requiredScopes()`      | Skop untuk diminta (ikut keupayaan yang dihidupkan admin); skop yang tanpanya channel tak boleh terbit                                    |

Tambah platform ke-15 = satu entri katalog, satu folder connector, satu baris dalam registry (dan dalam `InboxSources`/`MetricsSources` kalau ada).

### 4.4 Kelayakan dari admin → runtime

```mermaid
sequenceDiagram
    participant Admin as Superadmin (/admin → Connectors)
    participant DB as connector_apps (tersulit)
    participant Apps as ConnectorApps
    participant Eng as Enjin / flow connect

    Admin->>DB: SaveConnectorApp (borang dari ConnectorDefinition)
    Note over DB: credentials = JSON tersulit (APP_KEY)<br/>credentials_hint = petunjuk sahaja
    Eng->>Apps: credentials('facebook') / allows('facebook','inbox')
    Apps->>DB: baca + nyahsulit (memo per permintaan/job, tak pernah masuk cache)
    Apps-->>Eng: kelayakan app
```

- Jadual `connectors` pegang suis per platform (`enabled`, `publish_enabled`, `inbox_enabled`, `insights_enabled`, status semakan app). `connector_apps` pegang kelayakan; `ConnectorApps::activeApp()` ambil baris `is_active` untuk platform itu.
- **Mastodon**: app didaftar automatik per server pada connect pertama (`InstanceApps`, `RegistersInstanceApps`) dan disimpan sebagai `connector_apps` dengan `instance_host`.
- **Webhook masuk** dialamatkan per app: `/webhooks/platform/{platform}/{app}` (hari ini: `facebook`, `instagram`, `telegram`) supaya rahsia yang betul dipakai.
- **Ralat kelayakan app ≠ ralat channel.** `ErrorKind::AppCredentials` → target ditahan dan dilihat semula selepas 15 minit; channel **tak** ditanda perlu sambung semula.
- Borang admin tak pernah menerima rahsia yang tersimpan: medan rahsia yang dibiar kosong mengekalkan nilai lama. Connector tak boleh dihidupkan sehingga semua kelayakan wajib diisi. Setiap simpan diaudit dengan nama medan yang berubah, bukan nilainya.

**Belum dibina:** UI untuk banyak app per platform (ujian/production) dengan penukaran app aktif; butang "Test" kelayakan (`last_test_at` wujud dalam skema, tiada kod yang mengisinya); makluman admin bila app tak sihat; tindakan "daftar semula app instance".

### 4.5 Flow connect

`StartConnect` (semak `availability`, pilih app developer, tanya connector apa seterusnya) → `AuthFlow::start()` → redirect ke platform / kod sekali-guna / terus → callback `GET /connect/{platform}/callback` → `FinishConnect` → `AuthFlow::finish()` pulangkan senarai `ConnectedAccount`:

| Hasil `finish()`      | Apa jadi                                                                                                                                                         |
| --------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Tepat satu akaun      | Terus jadi channel (`SaveConnectedAccount`)                                                                                                                      |
| Lebih daripada satu   | Disimpan di server 15 minit (tersulit, terikat pada pengguna, workspace dan cubaan ini; `AccountSelections`) dan pengguna pilih di skrin "Choose accounts to connect" (`/app/channels/choose/{id}`), dalam baki had channel pelan. Hanya nama dan gambar sampai ke browser, tak pernah token |
| Sambung semula        | Akaun yang `externalId`-nya sama dengan channel diambil dan skrin dilangkau; kalau tiada, pengguna diberitahu dia login akaun lain                               |
| Tiada                 | Ralat dengan ayat yang kata apa yang tiada                                                                                                                       |

- **Semakan skop:** bila platform beritahu skop yang diberi dan skop wajib terbit (`requiredScopes`) tak cukup, connect ditolak. Skop pilihan (`optionalScopes`) yang tiada tak menghalang.
- `Limit::Channels` disemak sebelum channel disimpan.
- Channel dari satu sign-in (beberapa Page LinkedIn, blog Tumblr, lokasi Google) masing-masing simpan salinan token dengan **`grant_key`** yang sama, supaya refresh boleh mengunci dan menulis semula semuanya sekali (§5.7).
- Kod bot Telegram: kod sekali-guna dibaca dari update bot di `TelegramWebhookController` (perlu `php artisan zenister:telegram-webhook`).

**Connect link** (`App\Api\Links\ConnectLinks`; baru ditambah 25 Nov, sedang disunting): alamat bertandatangan dan berjangka pendek yang memulakan connect satu platform (atau sambung semula satu channel) ke satu workspace, dibuat oleh `POST /api/v1/connect_links` dan tool MCP `create_connect_link`. Pautan itu **bukan kelayakan dan tak memberi apa-apa**: tiada apa disimpan (tandatangan dan tarikh luputnya ialah seluruh pautan), dan orang yang membukanya (`GET /connect-links/{platform}`) mesti login sebagai dirinya, menjadi ahli workspace itu dengan kebenaran menyambung channel, kemudian melalui `StartConnect` yang sama.

**Belum dibina:** pautan "connect untuk klien" seperti rancangan asal — pemegang pautan menyambung channel **tanpa akaun Zenister**. Connect link di atas sentiasa perlukan login ahli.

### 4.6 Suite pematuhan

**Belum dibina** sebagai satu suite. Tiada `tests/Connectors/ConformanceTest.php` yang menjalankan senario sama ke atas 14 connector. Yang ada, semuanya dengan `Http::fake`:

| Fail (`tests/Feature/Channels`, `tests/Feature/Posts`)                                   | Liputan                                                                                  |
| ---------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------- |
| `CatalogConsistencyTest`                                                                 | Katalog, registry dan manifest sepadan untuk 14 platform                                 |
| `…ConnectorTest` (Bluesky, Mastodon, Telegram, WordPress, YouTube, TikTok, GoogleBusiness), `SocialConnectorsTest`, `OAuthConnectTest`, `AccountSelectionTest` | Connect, token, profil                                                                   |
| `ConnectorPublishingTest`, `MetaPublishingTest`, `XPublishingTest`, `LinkedInPublishingTest`, `PinterestPublishingTest`, `TumblrPublishingTest` | Terbit per platform                                                                      |
| `EngineTest`, `StateMachineTest`, `HoldsTest`, `PlanRestartTest`, `ThreadsTest`          | Enjin: lease, checkpoint, `reconcile`, tahan, `RestartPlan`, thread                      |
| `ChannelTokensTest`, `SiblingCredentialsTest`                                            | Refresh berkunci, token dikongsi adik-beradik                                            |
| `FirstCommentConnectorsTest`, `AfterPublishTest`                                         | Komen pertama, post semula, padam kemudian                                               |
| `tests/Feature/Inbox/*`, `tests/Feature/Insights/*`                                      | Sumber inbox dan metrik per platform                                                     |

Semakan dari rancangan asal yang patut jadi suite bila ada masa (dan kelayakan sebenar): manifest sah; preflight per jenis post; `plan()` deterministik; worker mati selepas langkah tak boleh diulang → `reconcile()` dan sifar panggilan cipta kedua; media masih diproses → `wait`; 401 → refresh → cuba sekali; ralat sementara semasa refresh → channel kekal aktif; 429 dihormati; klasifikasi ralat per kod platform; upload besar distrim; tandatangan webhook; metrik tak disokong = `null`. Senarai apa yang perlu disahkan dengan akaun sebenar ada dalam docblock setiap connector.

---

## 5. Enjin publishing

### 5.1 Dispatcher berasaskan Postgres

Tiada delayed job. Setiap "nanti" ialah satu baris `post_targets` dengan `due_at`. `posts:dispatch` jalan **setiap minit** (`withoutOverlapping(5)`) dan memanggil `DispatchDueTargets`, yang memanggil `ClaimDueTargets` berulang kali sehingga tiada lagi baris (maks 50 pusingan × 500 baris):

```sql
WITH due AS (
    SELECT id FROM post_targets
    WHERE ((status IN ('scheduled','retrying','processing') AND due_at <= :now)
        OR (status IN ('queued','publishing')               AND lease_expires_at < :now))   -- lease mati = pulih
      AND (:post_id IS NULL OR post_id = :post_id)
    ORDER BY due_at NULLS FIRST
    LIMIT 500
    FOR UPDATE SKIP LOCKED
)
UPDATE post_targets AS t
SET status = 'queued',
    lease_token = gen_random_uuid(),
    lease_expires_at = :now + 120 saat,
    claimed_at = :now
FROM due WHERE t.id = due.id
RETURNING t.id, t.lease_token;
```

Setiap baris jadi job `PublishTargetJob(id, lease_token)`. "Terbit sekarang" dan "Retry" memanggil `DispatchDueTargets` dengan `post_id` post itu sebaik sahaja transaksi selesai, jadi pengguna tak tunggu minit berikutnya.

Di luar Postgres (sqlite dalam ujian) ada laluan mudah alih: setiap baris dituntut dengan `UPDATE` yang mengulang syarat "adakah ia due", jadi penuntut kedua tak mengubah apa-apa. Laluan `SKIP LOCKED` sendiri diuji oleh `tests/Postgres` (dua sesi serentak, lease tamat dituntut semula, target ditahan tak dituntut) pada pangkalan data `zenister_testing` sendiri — nama yang tak berakhir `_testing` ditolak (cara jalankan: `README.md` → Postgres tests; CI ada servis Postgres). `DispatchDueTargets` juga boleh dihadkan kepada satu channel (`channelId`, dipakai `DispatchChannelTargetsJob` untuk membangunkan target yang menunggu channel).

Kenapa ni betul walaupun benda rosak:

| Kegagalan                                    | Apa jadi                                                                                                 |
| -------------------------------------------- | -------------------------------------------------------------------------------------------------------- |
| Queue di-flush / job hilang                  | Target kekal `queued` dalam PG. Lease 2 minit tamat → dituntut semula                                    |
| Push ke queue gagal selepas commit           | Sama seperti atas                                                                                        |
| Dua scheduler jalan serentak                 | `SKIP LOCKED` + pertukaran status = setiap baris dituntut sekali                                         |
| Scheduler mati 10 minit                      | Bila hidup, semua yang `due_at <= now()` diambil ikut turutan. Tiada "terlepas"                          |
| Job lama (token lease lapuk) sampai lewat    | `PublishTarget` semak `lease_token` dan `status = queued` → tak padan → keluar senyap                    |

### 5.2 Lajur claim / lease

| Lajur              | Makna                                                                                                                                                                                                   |
| ------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `scheduled_at`     | Masa yang pengguna mahu. Enjin tak ubah                                                                                                                                                                 |
| `due_at`           | Bila tindakan seterusnya patut jadi (publish, cuba semula, poll). `null` bila target ditahan menunggu channel                                                                                           |
| `hold_reason`, `held_at` | Kenapa target `scheduled` ditahan (`App\Enums\HoldReason`): menunggu channel (`due_at` null): `channel_reconnect_required`, `channel_paused`, `channel_over_plan`, `connector_disabled`, `connector_not_in_plan`; menunggu pelan (`due_at` null): `plan_post_limit`; menunggu masa (`due_at`): `app_credentials`, `rate_limited`, `channel_busy` (singkat, tiada event), `channel_cap_reached` |
| `lease_token`      | UUID baru setiap tuntutan. Setiap tulisan worker menamakan token; job tanpa token semasa tak boleh buat apa-apa                                                                                         |
| `lease_expires_at` | Worker panjangkan (heartbeat) sebelum setiap langkah. Tamat = worker dianggap mati                                                                                                                       |
| `claimed_at`       | Bila kali terakhir dituntut                                                                                                                                                                             |
| `attempts`         | Bilangan cubaan yang guna bajet retry (ralat sementara dan ralat dalaman sahaja)                                                                                                                        |
| `processing_since` | Bila platform mula memproses (untuk had `max_processing_wait`)                                                                                                                                          |
| `error_class`, `error_code`, `error_message`, `error_detail` | Kelas awam, kod katalog, ayat untuk pengguna, butiran                                                                                                                 |
| `usage_period`     | Bulan yang target tempah dalam "post sebulan", supaya pulangan tak perlu meneka                                                                                                                         |
| `slot_at`          | Slot giliran yang diduduki (§6.1)                                                                                                                                                                       |

### 5.3 Mesin keadaan publish ber-checkpoint

```mermaid
sequenceDiagram
    participant D as Dispatcher (posts:dispatch)
    participant W as Worker (PublishTargetJob)
    participant PG as Postgres
    participant C as Connector
    participant P as Platform

    D->>PG: tuntut target (queued + lease)
    D->>W: PublishTargetJob(id, lease)
    W->>PG: semak lease; channel perlu ditahan? cooldown?
    W->>PG: status=publishing WHERE lease sepadan; buka publish_attempts
    W->>C: plan() → [upload, container, publish, …]
    loop setiap langkah belum 'succeeded'
        W->>PG: heartbeat lease; publish_steps = started (COMMIT dulu)
        W->>C: run(step)
        C->>P: panggilan API
        alt done / published
            W->>PG: langkah = succeeded + result
        else wait(n)
            W->>PG: status=processing, due_at=now()+n, lepas lease
        else ConnectorException / RestartPlan
            W->>PG: tutup attempt, kelaskan (§5.5)
        end
    end
    W->>PG: status=published, external_id, external_url
    W->>PG: SettlePost; event PostTargetPublished; StartAfterPublish
```

Peraturan yang buat post berganda mustahil (docblock `PublishTarget`):

1. **Setiap tulisan menamakan token lease.** Job yang leasenya dah diambil alih tak mengubah apa-apa (`LostLease`).
2. **Tulis `started` dan commit sebelum** panggil platform; tulis `succeeded` + hasil selepas.
3. Bila resume, langkah `succeeded` **dilangkau** dan hasilnya (ID media, ID container) dipakai semula melalui `Checkpoint`.
4. Langkah **tak boleh diulang** yang dijumpai `started` tanpa jawapan → **tak dijalankan semula secara buta**. `reconcile()` ditanya (payload langkah bawa `started_at`):
    - platform kata dah jadi → tulis `succeeded`, teruskan;
    - `absent` → selamat untuk jalankan;
    - `null` (tak boleh tahu) → target `failed` dengan kelas `retry`, kod `unknown_platform_error`, `error_detail.unknown_outcome = true`, **tiada retry automatik**. Pengguna nampak "We're not sure this post went out. Check {channel} before retrying." Menekan Retry bermaksud orang itu dah semak.
5. **`RestartPlan`**: connector boleh minta pelan dijalankan semula dari langkah awal bila sesuatu yang dibuat langkah terdahulu di platform dah hilang (sesi upload mati, container luput). Hanya langkah yang tak mungkin dah mencipta post awam hilang checkpointnya, dan paling banyak `max_plan_restarts` (2) kali berturut-turut, selepas `plan_restart_delay` (5 s). Bajet habis → `failed` dengan checkpoint bersih, supaya Retry mula upload semula.
6. Thread (X, Threads, Bluesky, Mastodon): setiap segmen ialah langkah sendiri; resume sambung dari segmen seterusnya.
7. Bila connector lempar ralat: langkah yang boleh diulang, atau yang platformnya memberi jawapan, ditanda `failed`; langkah tak boleh diulang yang tiada jawapan (timeout, rangkaian) kekal `started` supaya larian berikut `reconcile`.

**Upload besar.** Publisher yang hantar fail besar (video YouTube, TikTok) buka `UploadWindow`: hantar ketulan selama `upload.slice_seconds` (25 s), kemudian jawab `wait`; enjin jalankan langkah yang sama semula dan upload sambung dari offset yang platform laporkan. Worker tak pernah pegang target lebih lama daripada leasenya.

**Mod ujian.** Post dengan `livemode = false` (dicipta key `zen_test_…`) tak pernah sampai ke connector: target terus `published` dengan `external_id = test_{id}`.

**Belum dibina:** "sedia awal" (`prepareLeadSeconds`: upload sebelum masa, publish tepat masa). Semua langkah jalan bila `due_at` tiba.

### 5.4 Rajah keadaan

Nilai status dan peralihan yang dibenarkan ditakrif dan dikuatkuasakan oleh `PostTargetStatus::next()` / `PostStatus::next()`; rajah ni tunjuk siapa yang menggerakkannya.

**PostTarget** (satu per channel):

```mermaid
stateDiagram-v2
    [*] --> draft
    draft --> scheduled: jadual / queue / terbit sekarang (validasi lulus)
    scheduled --> draft: pindah ke draft / channel diputus / post dipadam
    scheduled --> scheduled: ubah masa / ditahan / dilepas
    scheduled --> queued: dispatcher tuntut (due_at tiba)
    queued --> publishing: worker ambil lease
    queued --> queued: job hilang, lease tamat → tuntut semula
    queued --> scheduled: ditahan sebelum mula (channel, cooldown)
    publishing --> queued: worker mati, lease tamat
    publishing --> scheduled: ditahan di tengah (perlu sambung semula, app_credentials, connector dimatikan)
    publishing --> processing: wait (platform proses media)
    processing --> queued: due_at tiba → poll
    publishing --> retrying: ralat sementara / had kadar / RestartPlan
    processing --> retrying: ralat sementara
    retrying --> queued: due_at tiba
    publishing --> published: langkah akhir jaya
    processing --> published: platform sahkan
    publishing --> failed: ralat kekal / cubaan habis / tak pasti
    processing --> failed: max_processing_wait dilepasi
    retrying --> failed: cubaan habis
    failed --> scheduled: Retry manual (sambung dari checkpoint)
    failed --> draft: sunting dalam composer
    published --> removed: dipadam dari platform melalui Zenister (padam kemudian)
    removed --> [*]
```

- `queued` dan `processing` ialah butiran enjin: pada mata pengguna dan dalam API awam, `queued` dipapar sebagai `scheduled` dan `processing` sebagai `publishing` (`PostTargetStatus::publicValue()`).
- **"Ditahan" bukan status.** Target yang ditahan kekal `scheduled` dan bawa `hold_reason`. Satu peralihan tambahan: `publishing → scheduled`, kerana keputusan owner #6 (channel perlu sambung semula menahan post, bukan menggagalkannya) boleh ditemui di tengah terbit.

**Post** (agregat; dikira oleh `SettlePost` sahaja, `PostStatus::derive()`):

| Keadaan target                                                     | Status post  |
| ------------------------------------------------------------------ | ------------ |
| Mana-mana `publishing` / `processing` / `retrying`                 | `publishing` |
| Tiada yang berjalan, ada `scheduled` / `queued`                    | `scheduled`  |
| Ada `published`/`removed` **dan** ada `failed`                     | `partial`    |
| Ada `published`/`removed`, tiada `failed`                          | `published`  |
| Hanya `failed` (dan draf)                                          | `failed`     |
| Semua draf                                                         | `draft`      |

`SettlePost` ialah **satu-satunya** tempat status Post ditulis. Ia kunci baris post, kira dari target, idempoten, dan hanya mengumumkan (audit + event `PostPublished` / `PostPartiallyPublished` / `PostFailed`) bila status benar-benar berubah — jadi notifikasi dan webhook tak dihantar dua kali. Peralihan yang tiada dalam `PostStatus::next()` tetap ditulis (status diterbitkan dari target) tapi dilaporkan sebagai `LogicException`.

Sunting dibenarkan selagi tiada target yang sedang dalam penerbangan (`isInFlight()`: `queued`, `publishing`, `processing`, `retrying`); kalau ada → `InvalidPostState` (409 `invalid_state` di API). Target yang dah terbit tak pernah diubah atau dibuang. Menyimpan post yang ada target `failed` membawa target itu balik ke draf.

### 5.5 Kelas ralat & polisi retry

Connector lempar `ConnectorException(ErrorKind, mesej, ?reason, ?httpStatus, ?retryAfter)`. Enjin (`PublishTarget::classify()`) tentukan nasib target — connector tak pernah putuskan retry.

Pengguna dan API hanya nampak **tiga kelas** (`PublishErrorClass`; `API.md` §3.5): `retry`, `reconnect_required`, `user_error`. Di dalam, enjin bezakan mengikut `ErrorKind`:

| `ErrorKind`                        | Contoh                                              | Tindakan enjin                                                                                                                                                                            | Kelas awam           |
| ---------------------------------- | --------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------- |
| `transient`                        | Rangkaian, 5xx, timeout                             | `retrying`, backoff 1m → 5m → 15m → 1j (± 10% jitter), sehingga **5 cubaan**. Habis → `failed` (`network_timeout` / `platform_unavailable`)                                               | `retry`              |
| `rate_limited`                     | 429, kod had kadar platform                         | `retrying` sampai masa yang platform minta (lalai 5 minit), set `channels.rate_limited_until`. Tak guna bajet cubaan; jumlah tunggu maks 24 jam, lepas tu `failed` (`platform_rate_limited`) | `retry`              |
| `auth`                             | 401, token tak sah                                  | Refresh berkunci → cuba langkah itu **sekali** lagi. Gagal lagi → channel `reconnect_required` dan target **DITAHAN** (bukan gagal); ia keluar sendiri bila channel disambung semula     | `reconnect_required` |
| `app_credentials`                  | Token bot kongsi ditolak, client secret salah       | Target ditahan (`app_credentials`), dilihat semula selepas 15 minit. **Channel tak disentuh**                                                                                             | —                    |
| `unsupported` (`connector_disabled`) | Terbit dimatikan superadmin                       | Target ditahan (`connector_disabled`)                                                                                                                                                     | —                    |
| `unsupported` (lain)               | Connector belum buat benda ni                       | `failed` (`feature_not_available`)                                                                                                                                                        | `user_error`         |
| `permanent`, `invalid_input`       | Terlalu panjang, format media, polisi, duplikat     | `failed` serta-merta dengan sebab bahasa biasa. Patutnya ditangkap `PostValidator`                                                                                                        | `user_error`         |
| (hasil tak diketahui)              | `reconcile()` pulang `null`                         | `failed`, retry manual sahaja (§5.3)                                                                                                                                                      | `retry` (tanpa auto) |
| (ralat kita / exception lain)      | Pepijat                                             | **2 cubaan**, kemudian `failed` (`internal_error`); `report()` dipanggil                                                                                                                   | `retry`              |
| `pending`                          | Hanya untuk flow connect (kod belum dilihat)        | Tak timbul semasa terbit                                                                                                                                                                  | —                    |

Semua nombor dalam `config/publishing.php`, dibaca melalui `App\Posts\PublishingPolicy`. `post_targets` simpan kelas awam + kod katalog; `publish_attempts` simpan satu baris per cubaan (`trigger`: `schedule` / `retry_auto` / `poll` / `recovery`; `outcome`: published / failed / retry / waiting / held / restarted / lost_lease; `error_kind`, status HTTP, mesej) — itulah "Details" di UI.

Pengarang post dimaklum sekali per post dan insiden bila target gagal muktamad (`PostFailedNotification`), dan sekali per channel dan insiden bila post ditahan kerana perlu sambung semula (`PostHeldNotification`).

### 5.6 Had kadar per channel & had harian

| Lapisan           | Status                                                                                                                                                                     |
| ----------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Cooldown platform | **Dibina.** 429 → `channels.rate_limited_until`. Worker semak sebelum mula; target ditahan (`rate_limited`) sampai masa itu, tanpa guna cubaan                             |
| Serentak          | **Dibina.** `ChannelPublishLock`: lease pada baris channel (`publish_lock_token`, `publish_lock_expires_at`, `channel_lock.seconds` 120 s), diambil dengan satu `UPDATE` bersyarat, dipanjangkan bersama heartbeat, dilepas dalam `finally`. Worker yang mati tak menyekat lebih lama daripada lease. Target yang dapati channel sibuk ditahan (`channel_busy`) **tanpa guna cubaan**; run yang selesai membangunkan target seterusnya (`DispatchChannelTargetsJob`), `retry_seconds` (60 s) ialah jaring. Kunci meliputi satu run, bukan hayat target: video yang sedang diproses melepaskannya |
| Jarak minimum     | **Dibina.** `min_gap` per platform (lalai 10 s; IG 20, TikTok 30, Bluesky/Mastodon 2, Telegram 3, Tumblr 5, WordPress 0) dari `channels.last_published_at`; ditahan `channel_busy` hingga jarak tamat |
| Halaju per jam / harian | **Dibina.** `caps` per platform, tetingkap bergolek dari apa yang benar-benar diterbit (+ yang sedang diproses). Melebihi = ditahan `channel_cap_reached` dengan `due_at` = bila ada ruang; **tak pernah gagal**. Lalai: IG 50/hari, Threads 250, TikTok 15, LinkedIn 100, Tumblr 250, Bluesky 1600/jam + 11600/hari; X, YouTube, Telegram tanpa had (bergantung tier app / kuota seluruh app). **Semua angka belum disahkan dengan akaun sebenar.** `PUBLISH_PACING=false` mematikan jarak + had (suite ujian) |
| Amaran masa jadual | **Belum dibina** (composer tak memberi amaran bila jadual melebihi had harian)                                                                                            |
| Kelompok app      | **Belum dibina** (kuota seluruh app X/YouTube tak dijejak)                                                                                                                 |

"Tahan" sentiasa bermaksud tulis keadaan baru dalam Postgres (`hold_reason`, `due_at`). Tiada `release($delay)` panjang ke queue.

Target yang ditahan menunggu channel (`TargetHolds`): `ChannelObserver` menahan semua target `scheduled` channel bila statusnya jadi `reconnect_required` atau `paused`, melepaskannya bila channel aktif semula (masa yang dah lepas = sekarang), dan menukarnya jadi draf bila channel diputus. `posts:dispatch` menyapu setiap minit sebagai jaring (`sweep()`) untuk sebab yang hilang tanpa event (cth. superadmin hidupkan semula platform).

### 5.7 Refresh token dengan kunci per channel

`Actions\Engine\RefreshChannelToken`:

```php
DB::transaction(function () use ($channel, $force) {
    $group = $this->contexts->lockGroup($channel->id);   // KUNCI BARIS: kelayakan channel ini + adik-beradiknya (grant_key)
    // …proses lain dah refresh semasa kita tunggu? → SKIPPED
    $tokens = $connector->auth()->refresh($ctx);          // HTTP
    $this->contexts->share($this->contexts->store($channel, $tokens, $manifest), $group);   // semua adik-beradik dapat token baru
});
```

- Kunci ialah **kunci baris Postgres** pada `channel_credentials`, bukan Redis. Dua worker tak boleh membelanjakan refresh token yang sama (token X sekali-guna).
- **`grant_key`**: channel yang datang dari satu sign-in memegang salinan token yang sama. Mereka dikunci bersama dan semua dapat token baru dalam transaksi yang sama, jadi refresh token yang berputar tak tertinggal dalam baris adik-beradik. Refresh yang ditolak selamanya juga benar untuk kesemuanya.
- Laluan terbit (`freshContext()` sebelum plan; refresh paksa sekali bila langkah kena 401) dan refresh proaktif (`channels:refresh-tokens`, setiap 5 minit, pilih `next_refresh_at` yang dah tiba) guna Action yang sama. Margin lalai 15 minit sebelum tamat (`refreshMarginSeconds`).
- Hasil: `REFRESHED` / `SKIPPED` / `RETRY_LATER` / `RECONNECT_REQUIRED`. **Hanya `AuthExpired` menukar channel jadi `reconnect_required`.** Timeout, 5xx atau had kadar membiarkan channel seperti sedia ada dan dicuba semula dengan jeda yang membesar (maks 1 jam).
- Token yang tamat dan tak boleh diperbaharui sendiri ditanda oleh arahan yang sama. `channels:check-health` (setiap jam; setiap channel kira-kira sekali sehari) memanggil `health()` dan menemui token yang dibatalkan di luar.
- `reconnect_required` → `ChannelObserver` menahan target masa depan channel itu (§5.6) dan event webhook `channel.reconnect_required` dihantar.

**Belum dibina:** email/notifikasi "sambung semula" 7 hari sebelum token yang tak boleh di-refresh tamat.

### 5.8 Pemulihan target tersangkut

Tiada reconciler berasingan:

1. **Lease tamat** → dispatcher tuntut semula (query yang sama, §5.1), resume dari checkpoint.
2. **`processing` terlalu lama** → setiap poll semak tempoh tunggu platform itu (`publishing.processing_wait`: TikTok 6 j, YouTube 2 j, Instagram/Facebook/LinkedIn/Pinterest/X 1 j; lain-lain `max_processing_wait` 1800 s; dikira dari `processing_since`; **anggaran, belum disahkan**); lepas tu `failed` (`media_processing_timeout`).
3. **Target tertahan yang sebabnya dah hilang** → `TargetHolds::sweep()` setiap minit.

**Belum dibina:** `zen:health:check` (ukur lag dispatcher dan lease tamat, amaran ke Sentry/email).

### 5.9 Media pipeline

```mermaid
flowchart LR
    U[Browser] -->|1 StartUpload<br/>semak jenis, saiz, storan| W[web]
    W -->|baris media + alamat bahagian| U
    U -->|2 PUT bahagian<br/>route bertandatangan, atau presigned R2| ST[(disk media)]
    U -->|3 CompleteUpload| W
    W --> P[ProcessMedia<br/>sync, atau job di queue media]
    P --> T[jenis sebenar dari bait · saiz · storan]
    T --> I[imej: dimensi, buang lokasi EXIF, thumbnail]
    T --> V[video: ffprobe, poster]
    I --> RDY[status = ready]
    V --> RDY
```

- **Storan** (`App\Media\MediaStorage`): satu disk `media` dengan dua bentuk. Tempatan (dev, ujian, dan produksi sehingga R2 disediakan): fail di `storage/app/media`, dimuat naik berbahagian melalui route bertandatangan app ini (`routes/media.php`, `/_media/parts/…`) dan dihidang melalui route bertandatangan lain. Cloudflare R2 (API S3): browser PUT bahagian terus ke R2 dengan alamat presigned. **R2 belum pernah dipanggil sebenar.**
- **Upload berbahagian** (`part_size` lalai 8 MB). `StartUpload` semak jenis dan saiz yang didakwa dan mengetepikan ruang dalam storan workspace. Upload tak selesai dalam 24 jam dibuang oleh `media:prune`.
- **`ProcessMedia`** baca jenis sebenar dari bait (dakwaan klien diabaikan), tolak apa yang tiada dalam senarai dibenarkan (`config/media.php`: imej JPEG/PNG/WebP ≤ 20 MB, GIF ≤ 20 MB, video MP4/MOV/WebM ≤ 1 GB, PDF ≤ 100 MB — **had lalai sementara, bukan dari dokumen platform**), semak saiz sebenar terhadap had dan storan pelan, buat thumbnail (`media_variants`), rekod checksum, tanda `ready`. Fail yang gagal dipadam dan baris ditanda `failed` dengan sebab. Lalai `MEDIA_PROCESSING=sync` (dalam permintaan `complete`); `queue` menghantarnya ke queue `media`.
- **Video**: `ffprobe` baca saiz, tempoh, codec, kadar bingkai, bitrate, audio; `ffmpeg` ambil satu bingkai sebagai poster. Kedua-dua binari hanya terima laluan yang app jana dan argumen tetap. Tanpa binari, video disimpan tanpa fakta ini.
- **Validasi per platform** dibuat di server sahaja (`PostValidator`): composer memanggil `POST /app/posts/{post}/validate` untuk petunjuk hidup, dan semakan yang sama jadi kata putus sebelum jadual.
- **Penghantaran ke platform**: connector terima `PublishMedia` (alamat untuk platform yang menarik sendiri, atau bait: strim penuh `MediaBytes`, atau ketulan dengan `UploadWindow`). Fail besar tak dimuat penuh ke memori.
- **Import dari URL** (`ImportMediaFromUrl`: API, MCP, Batch): melalui `SafeHttp`, distrim ke fail sementara, dipotong pada had saiz, kemudian dilayan tepat seperti upload.
- **Padam**: ruang dibebaskan serta-merta, bait dibuang dari storan `media.purge_after` hari kemudian oleh `media:prune`. Fail yang post berjadual masih perlukan ditolak.
- Thumbnail dan poster dikira ke storan workspace (`media.variants_bytes`; arahan `media:recount-storage` mengisi nombor untuk fail lama). Baru ditambah 25 Nov.
- **Pautan muat naik media** (`App\Api\UploadLinks\UploadLinks`, jadual `media_upload_links`; baru ditambah 25 Nov, sedang disunting): API (`POST /api/v1/media/upload_links`) atau ejen MCP membuat pautan ke halaman kecil (`/u/{link}?t=…`) di mana seseorang melepaskan fail **tanpa login**. Token dalam pautan ialah kebenarannya dan disimpan sebagai hash sahaja; ia hanya membenarkan menambah fail ke pustaka **satu** workspace, dalam had bilangan fail dan bait pautan itu, sehingga luput atau "Done". Fail dimuat naik sebagai ahli yang membuat pautan (ahli key API, atau pengguna MCP) dan itu disemak pada setiap fail: ahli masih dalam workspace dengan peranan yang boleh muat naik, key masih sah, pelan masih merangkumi API/MCP. Muat naik itu sendiri ialah aliran berbahagian pustaka yang sama (semakan jenis, saiz, storan pelan, pemprosesan).

**Belum dibina:** transcode / varian per platform (H.264 untuk reel, imej Bluesky < 1 MB, JPEG untuk GBP) — `media_variants` hari ini hanya pegang thumbnail/poster; tahan `awaiting_media`; enjin preflight TypeScript di browser dengan fixture dikongsi; peraturan kitar hayat R2.

---

## 6. Queue slot, siri berulang, import batch

### 6.1 Queue slot

Slot = (hari dalam minggu, masa tempatan) per channel dalam `queue_slots`, ditafsir dalam **timezone workspace** sebagai masa dinding: "09:00" kekal 09:00 merentas pertukaran DST (slot dalam jam yang hilang jalan sejurus selepasnya; slot dalam jam yang berulang jalan sekali, kali pertama).

`SlotAllocator` (dipanggil `SchedulePost` dengan `queue: true`, iaitu `QueuePost`):

1. Kunci baris channel — peruntukan slot per channel jadi bersiri.
2. Jana slot akan datang sehingga **90 hari** (`HORIZON_DAYS`), langkau yang dah diduduki. Slot diduduki selagi target yang dijadual, sedang diterbit atau dah terbit berada di dalamnya; draf, target gagal dan `removed` tak pegang slot.
3. Tulis `slot_at` + `scheduled_at` pada target. Indeks unik `(channel_id, slot_at)` ialah jaring keselamatan: kalau dua permintaan masih pilih slot yang sama, yang kedua ditolak indeks dan mencari semula.

Tiada slot kosong (atau channel tiada slot langsung) → `NoQueueSlots` (409 `no_queue_slots`).

Slot disunting melalui `UpdateQueueSlots` (web: `PUT /app/channels/{channel}/queue-slots`; API; tool MCP `set_queue_slots`). Insights → Best time boleh menukar "masa terbaik" jadi slot (`ApplyBestTimeSlots`). Key API ujian tak mengambil slot sebenar: postnya dijadual pada masa slot kosong seterusnya tanpa memegangnya.

**Belum dibina:** had harian dalam peruntukan slot; "susun semula" post sedia ada bila slot channel diubah (mengubah slot tak menggerakkan post yang dah dijadual).

### 6.2 Siri berulang (repeat)

`post_series` simpan peraturan (`SeriesRule`: setiap N hari, setiap N minggu pada hari tertentu, atau setiap N bulan pada hari bulan; masa dinding dalam satu timezone; tamat) dan **templat kandungan sebagai JSON** (`SeriesTemplate`: teks, media, bahagian thread, tindakan after-publish, dan setiap channel dengan teks, media, pilihan dan jenis postnya — dalam bentuk input `SavePost`). Tiada "post templat" berasingan. Kejadian ialah post biasa dengan `series_id` + `occurrence_at`.

- **`StartSeries`**: post yang sedang dijadual jadi kejadian pertama; kandungannya disalin ke siri sebagai templat.
- **Materialisasi bergolek**: `series:materialise` (setiap jam) tulis kejadian sehingga **30 hari** ke depan, maks **10 tertunggak** per siri. Siri ingat sejauh mana ia dah sampai (`materialized_until`) dan indeks unik `(series_id, occurrence_at)` menolak post kedua untuk kejadian yang sama. Kejadian yang dilangkau (dipadam) masih pegang tempatnya, jadi ia tak ditulis semula.
- Setiap kejadian ditulis dan dijadual melalui Action yang sama dengan pengguna (`SavePost` + `SchedulePost`), jadi validasi dan "post sebulan" terpakai. Kejadian yang tak muat channel atau tak muat pelan lagi **disimpan sebagai draf** untuk dilihat orang; siri tak berhenti.
- **Siri dengan slot giliran** (`uses_queue`): kejadian ialah satu per hari, bukan satu per detik. Postnya masuk slot kosong seterusnya setiap channel pada atau selepas hari itu, jadi dua siri (atau siri dan post manual) tak mendarat pada slot yang sama.
- **`UpdateSeries`** ("dari sekarang"): ubah peraturan, masa, `uses_queue`, ambil kandungan satu kejadian sebagai templat baru (`from_post_id`), atau `status` `active`/`paused`. Hanya yang belum berlaku berubah: kejadian masa depan yang tak pernah disunting, digerak atau dilangkau dengan tangan dibuang dan ditulis semula. Yang dah keluar, sedang keluar, atau disentuh tangan kekal.
- **`StopSeries`**: muktamad. Kejadian masa depan yang belum terbit dipadam (dan memulangkan tempat dalam had bulanan).

### 6.3 Import batch

**Baris batch bukan post draf** (beza dari rancangan asal "satu baris = satu post draf sebenar"). Baris hidup dalam `batch_rows` sehingga dijadual; hanya ketika itu ia jadi post.

```mermaid
flowchart LR
    I[CSV · tampal · grid kosong] --> CB[CreateBatch / AddBatchRows]
    CB --> RW[(batch_rows<br/>data + isu)]
    RW --> CK[RowChecker<br/>channel, masa, validasi, media dari URL]
    CK --> G[grid: sunting, set channel/pilihan pukal]
    G --> SB[ScheduleBatch<br/>semak semula · tahan kuota untuk seluruh batch<br/>baris sedia → queued]
    SB --> J[ScheduleBatchRowsJob → ProcessBatchRows<br/>ketulan; setiap baris satu transaksi]
    J --> P[SavePost + SchedulePost → post berjadual]
    RS[batches:resume, setiap 2 minit] --> J
```

- Sumber: `csv`, `paste`, `grid` (`batch_imports.source`). Struktur CSV disemak sebelum apa-apa ditulis. Baris tak sah **tak** menggagalkan batch: ia kekal dengan sebabnya.
- Baris yang tak menamakan channel pergi ke channel lalai batch; pilihan platform per channel (`ChannelDefaults`: papan Pinterest dsb.) ditetapkan pada batch dan dipakai semua barisnya.
- `ScheduleBatch`: kebenaran sama dengan jadual satu post; setiap baris terbuka disemak sekali lagi; had bulanan ditahan untuk **seluruh batch** (ditolak sebelum apa-apa dicipta kalau tak muat); baris sedia ditanda `queued`. Permintaan itu sendiri tak mencipta post, jadi ia cepat untuk 10 atau 5,000 baris.
- `ProcessBatchRows`: setiap baris ialah satu transaksi pendek — draf ditulis (`SavePost`), dijadual (`SchedulePost`), baris ditunjuk ke post, semua atau tiada. Baris dikunci dan dibaca semula dalam transaksi, jadi ia tak boleh jadi dua post. Baris yang tak boleh dijadual (masa dah lepas, kuota habis, pautan media mati) ditanda `failed` dengan sebab; larian teruskan.
- `batches:resume` menyambung larian yang jobnya hilang atau mati, beberapa kali sehari paling banyak; selepas itu butang "Carry on scheduling" di skrin Batch.
- Kebenaran (`BatchAccess`): Contributor mula batch dan bekerja atas miliknya; Editor ke atas bekerja atas mana-mana batch dan menjadual.
- Diukur dalam dev: 1,000 baris ~28 saat.

**Belum dibina:** lepas fail (satu fail = satu baris); `dry_run` sebagai mod berasingan (ganti: `create_batch` menyemak dan tak menjadual apa-apa sehingga `schedule_batch`); auto-agih baris ikut slot giliran; ujian 100k target.

---

## 7. Inbox, Insights, Flows

### 7.1 Pengambilan Inbox

```mermaid
flowchart TB
    PW[Webhook Meta / Telegram] --> C[MetaWebhookController · TelegramWebhookController<br/>sahkan tandatangan atas badan mentah]
    C -->|200 segera| PW
    C --> J[IngestInboxWebhookJob → HandleInboxWebhook]
    CL[inbox:sync, setiap minit<br/>QueueInboxSyncs: inbox_sync_states.next_sync_at] --> PJ[SyncInboxJob → SyncInbox<br/>InboxSource::inboxPull]
    J --> ING[IngestInboxItems]
    PJ --> ING
    ING -->|upsert| TH[(inbox_threads)]
    ING -->|unik: channel + external ID| MS[(inbox_messages)]
    ING -->|selepas commit| EV[event MessageReceived]
    EV --> WH[SendInboxWebhooks → thread.created · message.received]
    EV --> FL[TriggerFlows → FlowEngine]
```

- **Platform yang ada inbox** (kelas `…Inbox` wujud): Facebook, Instagram, Threads, X, LinkedIn (Page sahaja), YouTube, Google Business, Bluesky, Mastodon, Telegram (kumpulan), WordPress. Tiada untuk TikTok, Pinterest, Tumblr. Jenis dan tindakan setiap satu: kelas `…Inbox` connector itu. Channel boleh guna satu jenis hanya bila superadmin hidupkan inbox untuk platform itu dan channel diberi skop yang jenis itu perlukan; kalau tidak ia dilapor "reconnect to enable inbox" (`InboxSources`), bukan ralat.
- **Webhook** (Meta: Facebook dan Instagram; Telegram): controller cuma sahkan (HMAC `X-Hub-Signature-256` dengan `app_secret`; token rahsia Telegram dibanding masa-tetap; handshake GET Meta dengan `webhook_verify_token`), kemudian queue job. Akaun yang sama boleh disambung di beberapa workspace: setiap channelnya dapat item. **Tiada jadual peristiwa webhook masuk mentah**; dedupe bergantung pada penyimpanan yang idempoten.
- **Polling** untuk setiap sumber, ber-webhook atau tidak — ia yang menampung webhook yang terlepas atau tak pernah dipasang. Tarikan due bila `next_sync_at` tiba atau channel belum pernah ditarik; kekerapan ialah nombor connector sendiri (`InboxManifest::$pollSeconds`). Tarikan pertama pergi 7 hari ke belakang; setiap tarikan kemudian melihat 6 jam sebelum yang terakhir; maks 5 halaman sekali (`config/inbox.php`). Kegagalan ditulis pada keadaan sync dan dicuba semula dengan jeda membesar (maks 1 jam). Ia **tak pernah** mengubah channel: sama ada channel perlu sambung semula ialah keputusan semakan kesihatan, dan kebenaran inbox yang hilang tak boleh menghalang terbit.
- **Dedupe**: `inbox_messages` unik pada channel + ID mesej platform. Webhook dan polling untuk mesej sama → satu baris.
- **Model seragam**: `inbox_threads.kind` ∈ `comment` / `dm` / `review` / `mention`.
- **Balasan** (`ReplyToThread`): disimpan dulu sebagai "sending", dihantar `SendInboxReplyJob` → `DeliverReply`, kemudian `sent` (dengan ID platform) atau `failed` (dengan sebab). **Tak diulang automatik**: cubaan kedua selepas timeout boleh menghantar jawapan yang sama dua kali; orang tekan Retry. Balasan yang masih "sending" selepas 10 minit ditanda gagal oleh `inbox:sync`. Tetingkap balas dan panjang maksimum datang dari manifest dan disemak sebelum hantar.
- **Tindakan mesej** (like, hide, delete; `ActOnMessage`): perubahan dipapar serta-merta, job memberitahu platform; kalau platform menolak, mesej dikembalikan dengan sebabnya. Hanya tindakan yang manifest isytihar dipaparkan (`ThreadActions`).
- **Kerja team**: assign (`inbox:assign`, `inbox:assign-self`), status `open` / `done`, **snooze**, nota dalaman (`inbox_notes`, tak pernah dihantar ke platform), saved replies, tindakan pukal (`BulkUpdateThreads`, melalui Action yang sama satu-satu), lampiran. **Snooze bukan status**: thread yang disnooze kekal `open` dengan `snoozed_until` dan dikeluarkan dari senarai Open sehingga masanya (`ThreadQueries`). Mesej masuk baru membuka semula thread `done` dan menamatkan snooze.
- **Lencana** pada rail: bilangan thread terbuka yang ada sesuatu belum dibaca, dikongsi sebagai prop Inertia `inboxUnread` (`InboxBadge`).
- **Flows** melihat Inbox melalui `App\Flows\Contracts\InboxGateway`, yang diikat ke `App\Inbox\FlowsGateway` dalam `FlowsServiceProvider`. Balasan flow lalu jalan yang sama dengan balasan orang (`sent_via = flow`).
- **Webhook keluar**: `thread.created`, `message.received`, `message.failed` dari listener; `thread.updated` dipanggil terus oleh `UpdateThread`.

**Belum dibina:** realtime (Reverb): skrin Inbox guna polling; selang polling adaptif; webhook untuk platform selain Meta dan Telegram.

### 7.2 Sync Insights

- **Harian**: `insights:sync` (setiap jam, minit ke-20) menolak `SyncChannelInsightsJob` untuk channel yang sync terakhirnya lebih 20 jam lalu (`insights_sync_states`). Setiap jam, supaya sync tersebar dan setiap hari workspace dapat satu dalam mana-mana timezone. Sync gagal tak dicuba semula sebelum 55 minit.
- **`SyncChannelInsights`** menulis, semuanya berkunci pada hari dalam timezone workspace: `channel_metrics_daily` (apa yang platform lapor per hari, untuk hari yang masih boleh dibetulkan — `correctionDays` — dan, kali pertama, sejarahnya sehingga 90 hari; ditambah bilangan follower hari ini); `post_metrics_daily` (jumlah hari ini bagi post terkini channel, disalin ke `post_targets.metrics_latest`). Untuk metrik yang platform hanya lapor per post, nombor channel hari ini ialah apa yang post-post itu peroleh sejak snapshot sebelumnya. Setiap tulisan ialah upsert pada (pemilik, hari). Kegagalan direkod pada keadaan sync dan tak pernah dilempar.
- **Atas permintaan**: "Refresh now" (`RequestInsightsSync`) — setiap channel paling banyak sekali per 15 minit, dan tak pernah semasa platform minta tunggu.
- **Sumber** (`MetricsSources`): 11 platform ada `MetricsSource`. Telegram, Tumblr dan WordPress tiada. Channel yang connectornya tiada dalam pelan dilangkau.
- **Metrik seragam**: `impressions`, `reach`, `engagement`, `clicks`, `followers` (+ `video_views`). Empat yang pertama dijumlah merentas hari; `followers` ialah aras (nilai terakhir dalam tempoh). **Metrik yang platform tak lapor ialah `null`, bukan 0**, dan `null` ditinggalkan dari jumlah. Nota per metrik dari manifest dipapar sebagai petunjuk.
- **Laporan** (`InsightsReport`): tak pernah memanggil platform. Channel yang diputus dan disambung semula ialah satu channel. Tempoh sebelumnya hanya dibanding selagi semua harinya masih disimpan.
- **Had sejarah ikut pelan**: `insights.history_days` (`InsightsHistory`); melebihinya → 402 (`HistoryLimitExceeded`). `insights:prune` memadam baris harian lebih lama daripada sejarah terpanjang mana-mana pelan/override + 30 hari.
- **Masa terbaik** (`BestTimes`): dari post terbit workspace sendiri dan nombor engagement terbarunya — tak pernah dari platform atau data orang lain. Setiap post dibanding dengan purata channelnya sendiri; sel dengan kurang daripada 2 post dipapar tapi tak dipanggil masa terbaik; kurang daripada 10 post terukur → tiada heatmap.
- **Eksport CSV** (`InsightsCsv`): metrik tak dilapor = sel kosong.
- Webhook `insights.synced` dikenali tapi **belum dicetus**.

### 7.3 Enjin Flows

Linear sahaja: **Bila → Jika → Buat**. Tiada graf, tiada cabang. Tiada outbox: flow dicetus oleh event domain (`App\Listeners\TriggerFlows`) dan oleh poll suapan.

```mermaid
flowchart LR
    EV[event: PostPublished · PostFailed · MessageReceived] --> FE[FlowEngine]
    SRC[flows:poll-sources → PollSource<br/>item RSS/Atom baru] --> FE
    FE -->|satu run per flow + trigger_key| RUN[(flow_runs)]
    RUN --> J[RunFlowJob → FlowRunner<br/>tuntut dengan lease]
    J --> ST[tindakan 1 → 2 → …]
    ST -->|tindakan tertunda| WT[waiting · resume_at dalam PG]
    WT -->|flows:run, setiap minit| J
    ST --> DN[succeeded / failed / skipped]
```

| Bahagian     | Dalam kod                                                                                                                                                                                                                              |
| ------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Pencetus** (`TriggerType`) | `source_item_found` (item RSS/Atom baru) · `post_published` · `post_failed` · `message_keyword_matched`                                                                                                                 |
| **Syarat** (`Conditions`)    | Semua mesti benar: `channel` (in/not_in) · `platform` (in/not_in) · `text` (contains/not_contains) · `item_field` (title, summary, author, link) · `has_image` · `time` (hari + julat jam dalam timezone workspace)      |
| **Tindakan** (`ActionType`)  | `create_post` (draf / queue / jadual dari templat) · `add_first_comment` · `repost_after` · `delete_after` · `send_webhook` · `notify` · `reply_comment` · `send_dm`                                                     |

- `FlowRules` menyemak apa yang dibina dalam pembina flow: hanya kunci yang dikenali, ID milik workspace, dan hanya tindakan yang sesuai dengan pencetus. Maks 10 tindakan dan 10 syarat.
- **Run ditulis dahulu, dilaksana kemudian.** Semua yang run masih perlu buat ada dalam barisnya: tindakan seperti ketika ia bermula (suntingan flow kemudian tak menjejaskannya), hasil setiap satu, dan `resume_at`. Queue cuma bawa hint; `flows:run` ambil apa yang due.
- **Lease** (300 s): run dituntut sebelum apa-apa berlaku, jadi job yang sampai dua kali buat kerja sekali. Tindakan yang berjaya tak dijalankan lagi. Tindakan yang terpotong di tengah dijalankan semula hanya bila itu tak memudaratkan; yang bercakap di platform digagalkan, supaya tiada yang dikata dua kali.
- **Setiap tindakan** ialah kelas `Flows/Steps/*` yang memanggil Action biasa (`SavePost`, `SchedulePost`, `QueuePost`, connector, notifikasi) sebagai ahli yang flow bertindak baginya (`FlowActor`, "Acts as") — jadi kebenaran, had pelan dan validasi sama. `ReassignFlowActors` (dalam `flows:run`) menyerah flow ahli yang dah keluar kepada pemilik workspace dan mengauditnya; flow tak berhenti kerananya. **Pemberitahuan bila flow ditukar pemilik belum dihantar.**
- **Tindakan tertunda** ("post semula selepas N jam", "padam kemudian") = run `waiting` dengan `resume_at` dalam Postgres. Bukan delayed job.
- **RSS** (`CreateSource`, `PollSource`): melalui `SafeHttp`, maks 2 MB; item dikenali dengan hash GUID (atau pautan) dalam `source_items`. Bacaan pertama hanya mengingat apa yang ada. Item bertarikh sebelum suapan ditambah tak pernah mencetus, dan paling banyak 10 item per semakan. Suapan yang tak boleh dibaca dicuba semula makin jarang dan dipapar gagal selepas 3 kali. Selang: 15 minit / 1 jam / 6 jam / 24 jam; maks 25 suapan per workspace.
- **Test run** (`TestFlow`): jalankan flow sekali dengan apa yang mencetusnya kali terakhir (atau benda sebenar terbaru, atau sampel). Lalai tiada apa dihantar: setiap tindakan hanya kata apa yang ia akan buat (`DryRun`). Larian sebenar perlu disahkan di halaman dan perlu sesuatu yang sebenar. Test tak dikira pada flow, tak menggerakkan fius dan tak dihantar sebagai webhook. **Retry** (`RetryRun`): tindakan yang gagal dicuba semula dan yang selepasnya menyusul; run yang sama, jadi tak dikira semula.
- **Webhook keluar**: `flow_run.succeeded` / `flow_run.failed` dihantar bila run tamat.
- **Inbox dalam Flows** (`InboxAccess`): pencetus kata kunci dan tindakan balas/DM perlukan Inbox wujud dan pelan workspace merangkuminya (`Feature::Inbox`).

**After-publish berjalan sebagai flow run.** Bahagian "After it is published" composer (`posts.options.after_publish`: komen pertama, post semula selepas N jam, padam kemudian) dilaksana oleh `Actions\Engine\StartAfterPublish` sebaik satu target terbit. Tiada apa dibina dua kali: setiap hajat jadi satu run mesin Flows dengan step yang sama (`AddFirstCommentStep`, `RepostAfterStep`, `DeleteAfterStep`) dan runner yang sama. Run tergantung pada **carrier flow tersembunyi**: satu per workspace dan pengarang, disimpan soft-deleted (jadi setiap query Flows melangkaunya), dinamakan dengan `recipe_key` (`system.after_publish`). Satu run per target dan hajat (`after_publish:{target}:{hajat}`). Hajat yang platform tak boleh tunaikan ditulis sebagai run `skipped` dengan sebab. Hasilnya dibaca semula untuk paparan post oleh `App\Posts\AfterPublishOutcomes`; hajat yang gagal memaklumkan pengarang dalam app sahaja (`AfterPublishFailedNotification`) dan boleh dicuba semula dari post (`POST /app/posts/{post}/targets/{target}/after-publish/{run}/retry`). (Ketiga-tiganya baru ditambah 25 Nov, sedang disunting; belum dilihat dalam browser.)

**Perlindungan gelung** (`config/flows.php`):

1. Flow tak pernah dicetus oleh kerjanya sendiri; rantaian flow berhenti selepas `max_depth` (3). Post yang dibuat flow bawa `origin = flow` dan ingat flow mana yang membawanya.
2. Pencetus inbox hanya untuk apa yang orang lain tulis (`MessageReceived` tak dicetus untuk mesej channel sendiri atau balasan flow).
3. Dedupe: `(flow_id, trigger_key)` unik — satu item/mesej, satu run.
4. Cooldown auto-balas: satu balasan automatik per orang per flow dalam 24 jam.
5. Had run per flow per jam (60, `HourlyLimit`): run untuk item suapan baru yang dapati jam penuh **menunggu** tempat kosong (`admitted_at` null); run jenis lain dilangkau (`skipped`).
6. Fius: 10 kegagalan berturut-turut → flow `errored` (dijeda oleh Zenister) + notifikasi kepada pemiliknya. Menghidupkannya semula menetapkan semula fius.

---

## 8. API awam, webhook keluar, OpenAPI, MCP

Kontrak penuh (setiap endpoint, medan, kod ralat, payload event, skema tool) ada dalam **`API.md`** dan `docs/openapi.yaml`. Bahagian ni ringkaskan konvensyen dan terangkan macam mana ia dilaksana.

### 8.1 Konvensyen REST v1 — satu gaya sahaja

Setiap route (`routes/api.php`, di bawah `/api/v1`) lalu, mengikut turutan: `StartApiRequest` → `AuthenticateApiKey` → `ThrottleApi` → `RequireScope` → `RequireFeature` → `Idempotency`.

| Perkara | Peraturan | Dilaksana oleh |
|---|---|---|
| Asas | JSON sahaja, `snake_case`, medan tak dikenali **ditolak** (`unknown_field`), badan maks 1 MB | `StartApiRequest`, `App\Api\Input` |
| Auth | `Authorization: Bearer zen_live_…` atau `zen_test_…`. **Satu key = satu workspace**; tiada ID workspace dalam laluan. Token OAuth **tak** diterima oleh REST hari ini (hanya `/mcp`) | `AuthenticateApiKey` → `ApiContext` |
| API key | Disimpan sebagai hash; nilai penuh ditunjuk sekali. Bertindak sebagai ahli yang menciptanya. Maks 50 key aktif per workspace. Dicipta dalam app sahaja (Settings → API keys) | `App\Api\Keys\CreateApiKey`, `RevokeApiKey` |
| Skop | 16 skop (`App\Api\ApiScope`). Setiap endpoint perlu tepat satu skop **dan** satu `TeamPermission` yang peranan pencipta key mesti benarkan: `403 insufficient_scope` / `403 role_forbidden` (keputusan owner #5: kedua-duanya) | `RequireScope` |
| Ciri pelan | Inbox dan Insights: `402 feature_not_in_plan`. API sendiri perlukan `api.access` | `RequireFeature`, `ThrottleApi` |
| Mod ujian | Key `zen_test_…`: post dan media ada salinan ujian (`livemode = false`, terbit disimulasi §5.3). Semua yang lain adalah sebenar, jadi key ujian membacanya dan tak pernah mengubahnya (`403 live_key_required`) | Controller |
| ID | Awam berprefiks: prefiks jenis + ID rekod dalam base32 huruf kecil (`post_01jdqk…`; UUID jadi 26 aksara; workspace dan ahli ber-ID nombor jadi nombor base32 pendek). Dalaman: lajur `uuid` biasa (dijana app oleh trait `HasUuids` Laravel, iaitu UUIDv7; tiada lajur ID awam berasingan) dan `bigint` untuk `users`/`teams` | `App\Api\PublicId` |
| Masa | Respons: ISO 8601 UTC, saat penuh, berakhir `Z`. Permintaan **mesti** ada `Z`/offset dan berada di masa depan; tak pernah diteka | `App\Api\ApiTime` |
| Senarai | **Cursor sahaja**: `limit` + `cursor` → `{ "data": [...], "next_cursor": "…"|null }`. Halaman dicari ikut kedudukan (nilai sort + ID baris terakhir). Cursor bertandatangan, sah 24 jam, terikat pada tapisan dan sort | `App\Api\Pagination\CursorPaginator` |
| Idempotensi | `Idempotency-Key` pada setiap `POST` (§8.2) | `Idempotency` |
| Had kadar | Dimiliki **workspace** (dikongsi semua key): baldi `standard` 600/minit, `heavy` 60/minit, dan `batch_create`. Header `RateLimit-*` pada setiap respons; `429 rate_limited`. Kuota bulanan dari pelan: `429 api_quota_exceeded` | `ThrottleApi` (`RateLimiter` atas cache; kuota melalui `Entitlements::reserve(Limit::ApiCallsMonthly)`) |
| Jejak | Header `Request-Id: req_…` pada setiap respons; sama dengan `request_id` dalam ralat | `App\Api\RequestId` |

Liputan (senarai tepat dalam `docs/openapi.yaml`): workspace, usage, members + invites, channels (termasuk `DELETE /channels/{id}` dan `POST /connect_links`), queue slots, media (termasuk `media/upload_links`), posts, post targets, siri, batch, inbox (threads termasuk `snoozed_until` dan tindakan pukal, messages, saved replies), insights, flows + sources, webhooks. **Belum ada:** billing.

### 8.2 `Idempotency-Key`

| Situasi | Hasil |
|---|---|
| Key baru | Baris `api_idempotency_keys`; respons 2xx disimpan |
| Key sama, badan sama, dah selesai | Respons asal dimainkan semula + header `Idempotent-Replayed: true` |
| Key sama, masih berjalan | 409 `idempotency_in_progress` (permintaan yang tak pernah selesai menyekat cubaan semula selama 60 s) |
| Key sama, badan **berbeza** | 409 `idempotency_key_reused` |
| Permintaan asal berakhir dengan ralat | Key dilepas; cubaan semula benar-benar dijalankan |

Skop: workspace + mod (live atau test) + kaedah + laluan. Hayat 24 jam; baris luput dipadam setiap jam. `PATCH`, `PUT` dan `DELETE` idempoten dengan sendirinya: header diabaikan. Middleware jalan selepas `RequireScope`, jadi respons hanya dimainkan semula kepada key yang boleh membuat permintaan itu sendiri.

### 8.3 Ralat `problem+json` + katalog kod

Semua ralat 4xx/5xx di bawah `api/v1` ialah `application/problem+json` (RFC 9457) dan sentiasa ada `code` dan `request_id` — juga yang timbul sebelum route dicapai (kaedah salah), kerana `bootstrap/app.php` menghala semua exception `api/v1/*` ke `ProblemFactory::fromThrowable()`.

```json
{
  "type": "https://zenister.ai/problems/preflight_failed",
  "title": "Preflight failed",
  "status": 422,
  "detail": "1 target has issues.",
  "code": "preflight_failed",
  "request_id": "req_…",
  "issues": [
    { "target_index": 0, "channel_id": "ch_…", "severity": "error", "code": "text_too_long", "field": "text", "limit": 280, "actual": 312 }
  ]
}
```

(Contoh ilustrasi; bentuk tepat dalam `API.md` §2 dan `docs/openapi.yaml`.)

Pelaksanaan: `App\Api\Problems\Problem` ialah exception yang dijangka (tak dilaporkan) dengan kod sebagai string dari katalog `API.md` §2; `ProblemFactory` menukar apa-apa yang lain (exception domain, validasi, entitlements, 404) kepada format yang sama. Jawapan 402 membawa `upgrade_url` (`App\Billing\UpgradeUrl`). `App\Api\Posts\Preflight` menukar laporan `PostValidator` jadi `issues[]`.

**Belum dibina:** enum `ErrorCode` tunggal dan ujian yang membanding kod dalam kod dengan katalog dokumen. Kod ralat ialah string di tempat ia dilempar.

### 8.4 Webhook keluar

21 nama event dikenali (`App\Webhooks\WebhookEventType`; payload dalam `API.md` §5):

| Kumpulan | Event | Dihantar hari ini? |
|---|---|---|
| Post | `post.scheduled` · `post.published` · `post.partial` · `post.failed` | Ya |
| Target | `post_target.published` · `post_target.failed` | Ya |
| Channel | `channel.connected` · `channel.reconnect_required` · `channel.disconnected` | Ya |
| Media | `media.ready` · `media.failed` | Ya |
| Inbox | `thread.created` · `thread.updated` · `message.received` · `message.failed` | Ya |
| Flows | `flow_run.succeeded` · `flow_run.failed` | Ya |
| Pelan | `usage.limit_reached` | Ya |
| Ujian | `webhook.test` | Ya ("Send test event") |
| Batch | `batch.completed` | **Belum dicetus** |
| Insights | `insights.synced` | **Belum dicetus** |

- **Sumber**: **tiada outbox**. `App\Webhooks\WebhookEvents` ialah satu tempat app berkata "ini berlaku" kepada dunia luar. Enjin dan Inbox mengumumkan event Laravel selepas commit; listener (`SendPostWebhooks`, `SendInboxWebhooks`) dan beberapa Action memanggil `WebhookEvents`. Ia menulis satu baris `webhook_deliveries` per endpoint yang hidup dan melanggan (di dalam transaksi pemanggil bila ada), dan job di-queue selepas commit. Kegagalan di sini dilaporkan dan ditelan: webhook tak boleh mengganggu terbit atau penyimpanan mesej. Event yang berlaku semasa endpoint dijeda atau dimatikan tak disimpan untuk kemudian.
- **Endpoint live atau test**, seperti API key (`webhook_endpoints.livemode`). Event tentang sesuatu yang dibuat dengan key ujian pergi ke endpoint test sahaja; semua event lain ke endpoint live. Endpoint boleh ditapis mengikut channel. Maks 20 endpoint per workspace.
- **Sampul**: `{ id, type, created_at, workspace_id, livemode, test, data }`. `data` dibina oleh `WebhookPayloads` dengan nama medan `PostPresenter` (belum berkongsi kelas dengan `App\Api\Resources`, jadi bentuk webhook dan REST boleh hanyut). Penghantaran sekurang-kurangnya sekali; susunan tak dijamin.
- **Tandatangan** ikut Standard Webhooks: `webhook-id`, `webhook-timestamp`, `webhook-signature: v1,<base64 HMAC-SHA256("{id}.{timestamp}.{badan mentah}")>`. Rahsia `whsec_…` per endpoint; semasa putaran, rahsia lama sah 24 jam dan setiap penghantaran bawa dua tandatangan.
- **Penghantaran** (`WebhookSender`, satu cubaan per job): dituntut dengan lease (60 s); melalui `SafeHttp`; timeout 10 s (sambung 5 s); mana-mana 2xx = jaya; redirect tak diikut. **8 cubaan**: selepas gagal tunggu 30s → 2m → 10m → 1j → 4j → 12j → 24j (+ sehingga 10% jitter); `Retry-After` pada 429/503 diikut sehingga 1 jam. Jadual cuba semula hidup dalam `next_attempt_at`; `webhooks:work` menolak semula yang jobnya hilang. Selepas cubaan ke-8 → `exhausted`. `410 Gone` → endpoint terus dimatikan. Workspace yang pelannya tiada akses API: penghantaran tamat `not_in_plan`.
- **Auto-disable** bila tiada satu pun penghantaran jaya selama 5 hari **dan** 10 event habis cubaan dalam tempoh itu; pemilik diberi amaran selepas 2 hari (`WebhookEndpointFailingNotification`). Penghantaran disimpan, dan boleh dihantar semula, selama 30 hari. "Resend" = event yang sama bait demi bait dengan `webhook-id` asal dan cap masa baru.
- Diurus dari Settings → workspace → Webhooks dan `/api/v1/webhooks`.

### 8.5 OpenAPI

`docs/openapi.yaml` (OpenAPI 3.1) dihidang awam di `GET /api/v1/openapi.yaml` (tiada key, tiada had). Scramble tak dipasang. Fail itu dijana: fragmen YAML ditulis tangan di `app/Api/OpenApi/` (`components.yaml`, `paths/*.yaml`) dan arahan `php artisan api:openapi` (`Console\Commands\GenerateOpenApi`) mencantumkannya. Jangan sunting `docs/openapi.yaml` terus. `tests/Feature/Api/OpenApiTest.php` gagal bila ada route yang tiada dalam fail itu — itu sahaja yang mengekalkannya segerak. `API.md` ialah spesifikasi reka bentuk yang fail itu mesti padan.

### 8.6 Pelayan MCP

`laravel/mcp` di `/mcp` (Streamable HTTP; `routes/ai.php`), dalam app yang sama, tanpa sesi atau cookie.

- **Auth: OAuth 2.1 melalui Passport sahaja** — pendaftaran klien dinamik (`POST /oauth/register`, RFC 7591), PKCE S256 wajib, dokumen metadata `.well-known`. API key **tak** diterima di `/mcp`. Alamat balik klien: https, loopback, atau skema app yang dibenarkan (`claude`, `cursor`, `vscode`).
- **Skrin izin** sentiasa dipapar (juga kepada yang pernah menyambung app yang sama), kerana satu workspace mesti dipilih setiap kali. Skop yang klien minta diganti dengan tepat apa yang orang itu tanda, ditambah `mcp:use` dan `ws:{id}` — satu-satunya tempat token dapat workspacenya.
- **`AuthenticateMcp`**: token sah dan tak dibatal, bawa `mcp:use` dan tepat satu `ws:{id}`, milik akaun aktif yang masih ahli workspace itu. **`EnsureMcpInPlan`**: workspace tanpa `mcp.access` tak boleh senaraikan tool pun. Had: 120 permintaan/minit per ejen (`throttle:mcp`).
- Token akses 60 minit, refresh token 30 hari (berputar). Settings → Connected apps menyenarai dan membatalkan sambungan; `passport:purge` harian.
- Setiap tool (`App\Mcp\Tools\ZenisterTool`) isytihar satu skop dan bekerja dalam `run()`; asasnya menyemak token, skop, pelan, **mengira panggilan terhadap `api.calls_monthly`**, dan menukar setiap penolakan jadi hasil `isError: true` + `{ code, status, detail, … }`. Kebenaran peranan diputuskan oleh Action yang sama dengan app. Tiada tool generik "panggil mana-mana endpoint", tiada carian tool.
- CORS untuk klien browser: `config/cors.php`; origin lain ditolak sehingga ditambah ke `allowed_origins` dalam `config/mcp.php`.

**39 tool** (`ZenisterServer::$tools`; skema input: `API.md` §6.3):

| Kumpulan  | Tool                                                                                                                                                                                             |
| --------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Workspace | `get_workspace`                                                                                                                                                                                  |
| Channels  | `list_channels` · `get_channel_options` · `check_channel_health` · `create_connect_link`                                                                                                                                 |
| Queue     | `get_queue_slots` · `set_queue_slots` · `get_next_slots`                                                                                                                                         |
| Media     | `list_media` · `get_media` · `import_media_from_url` · `create_media_upload_link` · `get_media_upload_link`                                                                                                                |
| Posts     | `validate_post` · `create_post` · `list_posts` · `get_post` · `update_post` · `schedule_post` · `queue_post` · `reschedule_post` · `publish_post` · `unschedule_post` · `duplicate_post` · `delete_post` · `retry_post` |
| Batch     | `create_batch` · `get_batch` · `schedule_batch`                                                                                                                                                  |
| Inbox     | `list_threads` · `get_thread_messages` · `reply_to_thread` · `update_thread`                                                                                                                                       |
| Insights  | `get_insights_overview` · `get_post_insights` · `get_best_times`                                                                                                                                                    |
| Flows     | `list_flows` · `get_flow_runs` · `set_flow_enabled`                                                                                                                                              |

Yang khas untuk MCP:

- **`ChannelSelector`**: pemilih boleh berupa ID channel, platform, handle/nama (atau sebahagiannya), atau platform + nama. Tepat satu padanan → teruskan; lebih daripada satu → `ambiguous_channel` dengan `candidates`; tiada → `channel_not_found` dengan `available`. **Tak pernah teka.** Hanya channel yang bersambung boleh dipilih.
- Ejen tak boleh menghantar bait fail. `create_media_upload_link` beri pautan muat naik (§5.9) untuk fail di komputer pengguna dan `get_media_upload_link` melaporkan fail yang tiba; `create_connect_link` beri pautan untuk pengguna menyambung platform sendiri (§4.5).
- Panggilan MCP bukan-tool (`initialize`, `tools/list`) tak dikira ke `api.calls_monthly`.

**Belum dibina:** API key sebagai Bearer untuk ejen tanpa pelayar; skema input tool dijana dari kelas Data.

---

## 9. Lapisan SaaS

### 9.1 Auth

| Perkara                                                           | Dalam kod                                                                                                                                                                                                                                                       |
| ----------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Email + kata laluan, sahkan email, reset, 2FA TOTP + kod sandaran, passkey | **Fortify** (halaman React kita dalam `resources/js/pages/auth`). Login dihadkan 5/minit per email+IP                                                                                                                                                  |
| Google, GitHub                                                    | **Socialite** (`SocialAuthController`). `social_identities` simpan identiti provider. Kunci provider dari tetapan sistem (§9.7)                                                                                                                                 |
| Pautan akaun                                                      | Akaun provider dilekat pada pengguna sedia ada hanya bila pengguna itu sedang login (Settings → Security → Connect), **atau** bila provider menjamin alamat email yang pengguna itu juga dah sahkan dengan kita — dalam kes kedua pautan dibuat terus, kecuali akaun ber-2FA: pautan menunggu sehingga kod diterima (`CompletePendingSocialLink`). |
| Nyahpaut provider                                                 | Dibenarkan hanya kalau masih ada cara login lain (kata laluan atau passkey)                                                                                                                                                                                     |
| Akaun tanpa kata laluan                                           | `RequirePasswordWhenSet`: akaun yang daftar dengan Google/GitHub tak diminta sahkan kata laluan yang mereka tiada                                                                                                                                               |
| Sesi                                                              | Pemacu sesi biasa (Redis di produksi). "Sign out everywhere" menaikkan `users.session_version`; `EnsureSessionIsCurrent` menamatkan sesi lama dengan mana-mana pemacu                                                                                           |
| Akaun digantung                                                   | `users.status` (`UserStatus`); borang login menolak, dan `EnsureAccountIsActive` melog keluar sesi yang dah terbuka                                                                                                                                             |
| Superadmin                                                        | Lajur `users.admin_role`; `AuthenticateAdmin`: 2FA (atau passkey) **wajib** untuk masuk `/admin` (dimatikan di `local` dengan `ADMIN_REQUIRE_2FA=false`). Dicipta dengan `php artisan zenister:make-superadmin {email}`                                          |
| Audit                                                             | `RecordAuthActivity` menulis login dan event keselamatan akaun ke log audit                                                                                                                                                                                     |
| Pengguna baru                                                     | Onboarding (`/onboarding`, `user_onboardings`), email selamat datang selepas alamat disahkan (`SendWelcomeEmail`)                                                                                                                                               |

**Belum dibina:** magic link; jadual `user_sessions` ("log keluar peranti lain" per peranti); tukar email dengan `pending_email`; Turnstile pada daftar/login/reset (kunci boleh disimpan dalam `/admin` → Integrations, tapi tiada kod yang menguatkuasakannya); senarai domain email pakai-buang; sesi admin lebih pendek.

### 9.2 Tenancy & skop workspace

Model: **satu DB, lajur `team_id` pada setiap jadual tenant** (termasuk anak seperti `post_targets`, `publish_steps` dan `inbox_messages`, didenormalisasi dengan sengaja). `teams` ber-ID `bigint`; UI menyebutnya "workspace".

```mermaid
flowchart LR
    RQ[Permintaan] --> MW{pintu}
    MW -->|web: sesi login, /app/…| A1[EnsureTeamMembership<br/>workspace semasa + semak keahlian]
    MW -->|API: Bearer key| A2[AuthenticateApiKey<br/>workspace dari key → ApiContext]
    MW -->|MCP: token OAuth| A3[AuthenticateMcp<br/>workspace dari skop ws:id → McpContext]
    A1 --> Q[setiap query: where team_id = ?]
    A2 --> Q
    A3 --> Q
```

- **Web: skrin app di bawah `/app`, dalam workspace semasa** (`/app/plan`, `/app/inbox`, …; keputusan owner 25 Nov, ganti #8). `EnsureTeamMembership` ambil workspace semasa pengguna (atau workspace peribadi bila workspace semasa sudah tiada), menyemak keahlian pada **setiap** permintaan (ahli yang dibuang hilang akses serta-merta), dan menukar ke workspace yang dinamakan `?workspace=slug` (pautan emel dan notifikasi). Halaman Settings kekal `/settings/workspaces/{slug}/…`. Alamat lama `/{slug}/{skrin}/…` melencong 301 ke `/app/{skrin}/…?workspace={slug}`.
- API dan MCP: workspace datang dari credential, tak pernah dari input. `AuthenticateMcp` menjadikan workspace token sebagai workspace semasa untuk permintaan itu sahaja.
- **Skop ditulis tangan.** Tiada global scope: setiap query model tenant menulis `where('team_id', …)` sendiri, dan controller mencari rekod di dalam workspace sebelum memanggil Action. Tiada route model binding untuk model tenant.
- Job membawa ID rekod dan membaca `team_id` dari rekod itu.

**Belum dibina** (lapis keselamatan dari rancangan asal): trait `BelongsToWorkspace` dengan global scope; gagal-tertutup bila tiada konteks workspace; ujian seni bina yang mewajibkan skop; Row-Level Security Postgres. Hari ini pengasingan workspace bergantung pada disiplin setiap query dan pada ujian feature kawasan masing-masing — ini patut disemak dalam semakan keselamatan sebelum pelancaran.

### 9.3 RBAC

Lima peranan tetap: Owner, Admin, Editor, Contributor, Viewer. Tiada peranan tersuai, tiada approval workflow. **Matriks penuh ada dalam `App\Enums\TeamPermission`.**

- Matriks hidup dalam kod: `App\Enums\TeamRole` → senarai `App\Enums\TeamPermission`.
- Semakan: `$user->hasTeamPermission($team, TeamPermission::X)` atau `Gate::authorize('workspace', TeamPermission::X)`. Untuk post, `App\Posts\PostAccess` menggabungkan peranan dengan pemilikan (Contributor: draf sendiri sahaja; terbit dan jadual perlukan Editor ke atas); `App\Batch\BatchAccess` mengikut peraturan yang sama.
- UI terima senarai kebenaran sebagai prop kongsi Inertia (`permissions`) dan hook `useCan()` hanya untuk sorok butang.
- **Token MCP**: skop ∩ peranan ahli, dibaca setiap panggilan. **API key**: skop ∩ peranan semasa pencipta key (§8.1).
- Superadmin bukan peranan workspace: ia wujud di `/admin` sahaja.

**Belum dibina:** had akses per Set channel (`set_ids`); impersonate (lajur `audit_logs.impersonator_id` wujud, tiada kod yang mengisinya); ujian yang membanding matriks kod dengan jadual bertulis.

### 9.4 Entitlements & meter

Satu pintu: `Entitlements::for($team)` (singleton berskop: jawapan di-cache untuk permintaan atau job semasa sahaja).

```php
$e = $entitlements->for($team);
$e->allows(Feature::Inbox);                 // bool
$e->allowsConnector('instagram');           // pelan menawarkan platform ni untuk connect baru?
$e->limit(Limit::Channels);                 // ?int — null = tanpa had
$e->used(Limit::Channels);  $e->remaining(Limit::Channels);
$e->ensure(Limit::Channels);                // lempar PlanLimitReached (402) kalau tak muat
$e->ensureFeature(Feature::Api);            // lempar FeatureNotInPlan (402)
$e->reserve(Limit::PostsMonthly, $n, $at);  // semak + guna secara atomik
$e->release(Limit::PostsMonthly, $n, $at);  // balik draf / padam sebelum terbit
$e->summary();                              // untuk prop Inertia `entitlements`
```

**Resolusi nilai** (yang pertama kena, menang): override workspace (`teams.limit_overrides`, ditetapkan admin, boleh ada tarikh luput) → pelan langganan hidup workspace → pelan lalai. Kunci yang tiada siapa takrif = **ditolak**: had 0, ciri mati.

- Pelan hidup **dalam DB** (`plans.entitlements`). Kunci: `channels.max`, `members.max`, `posts.monthly`, `media.storage_gb`, `flows.active`, `api.calls_monthly`, `insights.history_days` (`Limit`); `inbox.access`, `insights.access`, `api.access`, `mcp.access` (`Feature`); dan senarai connector yang ditawarkan. `PlanSeeder` men-seed pelan contoh; self-hosted tidak memakai had pelan (`SELF_HOSTED=true`).
- **Ketersediaan connector per pelan**: untuk connect baru melalui `ConnectorRegistry::availability()`; untuk channel yang dah disambung, `inPlan()` kini menahan post dan melangkau sync (§4.3; baru, sedang disunting).

**Dua jenis had, dua cara kira** (`UsageMeter`):

| Jenis | Had | Cara |
|---|---|---|
| **Stok** (berapa ada sekarang) | Channel, ahli, flow aktif, storan media | Dibaca dari jadual yang memegang benda itu. Tiada pembilang yang boleh hanyut |
| **Bermeter** (berapa dalam tempoh) | Post sebulan, panggilan API sebulan | Satu baris per workspace, metrik dan bulan kalendar dalam `usage_counters`, diubah secara atomik |

"Post sebulan" dikira **satu per target channel** yang meninggalkan draf, terhadap **bulan kalendar** masanya jatuh, dalam timezone workspace (keputusan owner #7; `PostQuota`). Bulan yang ditempah disimpan pada target (`usage_period`). Tempahan dilepas bila target balik draf atau dipadam sebelum terbit, dan mengikut post bila dijadual semula ke bulan lain. Panggilan API (dan panggilan tool MCP) ditempah satu-satu dalam jadual yang sama. **Setiap had bermeter dipotong ikut bulan kalendar dalam timezone workspace** (`UsageMeter::periodStart($at, $team)`); kunci baris kekal tarikh hari pertama bulan, sama seperti dahulu, jadi pembilang sedia ada tak perlu ditukar (hanya beberapa jam di sekitar hujung bulan dibaca dari kalendar workspace).

- Bila sesuatu ditolak kerana had pelan habis, event webhook `usage.limit_reached` dihantar.
- Had ahli dikuatkuasakan pada jemputan. Free membenarkan 1 flow aktif (`EnableFlow`).
- UI: prop `entitlements` (`Inertia::optional`) supaya had dipapar sebaris; draf sentiasa boleh disimpan. API/MCP dapat 402 dengan `limit`, `used`, `upgrade_url`.

**Selepas pelan tamat / turun taraf** (`App\Entitlements\PlanEnforcement`; tiada apa dipadam, tiada apa digagalkan). Dijalankan dalam transaksi yang sama setiap kali pelan workspace berubah (`Subscriptions`, `AssignPlan`), dan untuk semua workspace kira-kira sejam sekali dari `billing:run` (override admin yang luput, angka pelan disunting). Event `PlanLimitsApplied` (selepas commit) ialah cangkuk untuk memaklumkan pemilik.

| Lebihan | Peraturan |
|---|---|
| Channel | Yang disambung dahulu kekal; yang terbaru melebihi had **dijeda** (`status_reason = plan_limit`) dan post berjadualnya ditahan (`channel_over_plan`). Pemilik pilih yang mana kekal di skrin Channels: jeda/putus satu yang aktif, kemudian sambung semula yang dikehendaki (sambung semula ditolak 402 bila semua tempat penuh). Bila pelan ada ruang, channel yang dijeda kerana pelan aktif semula sendiri, yang tertua dahulu; yang dijeda dengan tangan kekal |
| Flow aktif | Yang dicipta dahulu kekal; yang terbaru **dimatikan** dengan sebab pada flow. Tak dihidupkan semula sendiri |
| Ahli | Semua kekal akses; tiada jemputan baru dan jemputan terbuka tak boleh diterima sehingga dalam had |
| Post sebulan | Setiap bulan: yang dah keluar dikira dahulu, kemudian yang dijadual ikut masa. Yang melebihi **ditahan** (`plan_post_limit`), kekal masa dan tempatnya, dilepas bila ada ruang (naik taraf, atau post lebih awal bulan itu balik ke draf; `posts:dispatch` menyemak setiap minit). Worker juga menyemak sejurus sebelum mula |
| Storan media | Fail kekal; muat naik baru menunggu ruang (semakan sedia ada) |

UI: notis "This workspace has more than its plan includes" di Plan & billing (`overPlan`, `PlanEnforcement::standing()`), notis + cip "Paused by plan" di Channels, ayat hold pada post.

### 9.5 Billing melalui `PaymentGateway`

Antara muka sebenar ialah `App\Billing\Contracts\Gateway`; satu kelas per gateway memegang setiap permintaan yang dihantar dan setiap respons dan webhook yang dibaca. **Cashier tak dipasang**: `StripeGateway` dan `ChipGateway` memanggil API gateway terus dengan klien HTTP Laravel. Gateway tak pernah mengubah langganan, invois atau bayaran sendiri — ia melapor apa yang berlaku sebagai `GatewayEvent`, dan `App\Billing\Subscriptions` memutuskan maksudnya.

```php
interface Gateway
{
    public function key(): string;  public function label(): string;  public function description(): string;
    public function isConfigured(): bool;
    public function supportsCurrency(string $currency): bool;
    public function drivesRenewals(): bool;      // Stripe: true (ia sendiri keluarkan invois dan caj pembaharuan). CHIP: false
    public function subscribePage(BillingCheckout $checkout, PlanPrice $price, Quote $quote, ?Coupon $coupon, ReturnUrls $urls): HostedPage;
    public function invoicePage(BillingCheckout $checkout, Invoice $invoice, ReturnUrls $urls): HostedPage;
    public function paymentMethodPage(BillingCheckout $checkout, ReturnUrls $urls): HostedPage;
    public function chargeInvoice(Invoice $invoice, BillingCustomer $customer): ChargeResult;
    public function swap(Subscription $subscription, PlanPrice $to, DateTimeInterface $at): void;
    public function scheduleSwap(Subscription $subscription, ?PlanPrice $to): array;   // turun taraf di hujung tempoh
    public function cancel(Subscription $subscription, bool $atPeriodEnd): void;
    public function resume(Subscription $subscription): void;
    public function applyCoupon(Subscription $subscription, Coupon $coupon): void;
    public function refund(Payment $payment, int $amountMinor): int;
    public function portalUrl(BillingCustomer $customer, string $returnUrl): ?string;
    public function checkoutEvents(BillingCheckout $checkout): array;
    public function subscriptionEvent(string $reference): ?GatewayEvent;
    public function parseWebhook(Request $request): GatewayEvent;                      // sahkan tandatangan, normalkan
}
```

|                 | **Stripe** (`StripeGateway`)                                                       | **CHIP** (`ChipGateway`)                                                                                                                                 |
| --------------- | ---------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Untuk           | Kad, mana-mana mata wang                                                           | FPX, kad Malaysia, e-wallet, MYR sahaja                                                                                                                  |
| Enjin langganan | Stripe Billing (Checkout, invois dan pembaharuan oleh Stripe; lapor melalui webhook) | **Kita**: `Subscriptions::tick()` (dari `billing:run`) keluarkan invois dan caj token berulang bila tempoh tamat. FPX/e-wallet tak tinggalkan token → pembaharuan dibayar dengan tangan dari pautan yang diemel |
| Turun taraf     | `subscription_schedules` dua fasa                                                  | Disimpan pada langganan, dilaksana `tick()`                                                                                                              |
| Portal          | Customer Portal Stripe                                                             | Halaman Plan & billing kita                                                                                                                              |
| Versi API       | Dipin `Stripe-Version: 2024-06-20` (`config/billing.php`)                          | —                                                                                                                                                        |

`config/billing.php`: mata wang `MYR`, `USD`; gateway untuk MYR: `chip`, `stripe`; lain-lain: `stripe`.

Peraturan yang sama untuk kedua-dua:

- **`subscriptions` kita ialah sumber kebenaran** untuk entitlements, dan **`App\Billing\Subscriptions` ialah satu-satunya tempat langganan berubah keadaan** (controller, panel admin, webhook gateway dan scheduler semua lalu situ). Workspace sentiasa ada tepat satu langganan hidup: pada pelan lalai itu baris dengan gateway `manual` (begitu juga trial dan pelan yang diberi admin, `AssignPlan`).
- **Kitaran hayat**: `free → trial (kalau pelan ada) → active → past due → ended → free`.
- **Webhook idempoten** (`GatewayEvents`): event disimpan dahulu dalam `billing_events` (`(gateway, event id)` unik), kemudian diterap sekali. Yang gagal dicuba semula bila gateway mengulangnya atau bila admin memintanya dalam `/admin` → Gateway events. `Subscriptions::handle()` selamat dipanggil dua kali dan dengan event dalam susunan salah.
- **Dunning**: pembaharuan yang gagal → `past_due` + tempoh tangguh **7 hari**; cubaan semula pada hari **1, 3, 5** (`next_dunning_at`, `dunning_step`) dengan makluman kepada pemilik. Bayar → pulih serta-merta. **Tamat tangguh → pelan tamat (`expired`) dan workspace balik ke pelan lalai** — bukan mod "restricted / baca sahaja" seperti rancangan asal: nilai `Restricted` sudah dibuang dari `SubscriptionStatus`. Pelan lalai dengan lebihan dijeda/ditahan (§9.4) ialah keadaan itu; target `scheduled` tak dipindah ke draf, yang melebihi had ditahan.
- **`ChoosePlan`**: dari Free → trial percuma (kalau pelan ada dan workspace belum pernah) atau checkout di gateway; dari trial → checkout; dari pelan berbayar → naik taraf dicaj sekarang dengan prorata (`Proration`: ke saat, sebelum cukai, unit minor), atau turun taraf di hujung tempoh. `preview()` kata yang mana, dengan jumlahnya, sebelum apa-apa berlaku.
- **Batal** = di hujung tempoh (`cancel_at_period_end`), boleh disambung semula sebelum tamat. Trial atau pelan `past_due` tamat serta-merta.
- **Invois** (`Invoicing`): dari sebut harga yang Zenister kira, atau sebagai salinan invois yang gateway keluarkan. Nombor diberi sekali, berturutan, bila invois dikeluarkan (`ZN-YYYY-NNNNNN`). Dipapar sebagai halaman biasa untuk dicetak — "Save as PDF" dalam dialog cetak browser. **Tiada PDF dijana di server** dan tiada apa disimpan dalam R2.
- **Cukai** (`Tax`): satu kadar (SST) dari `/admin`, dicaj kepada pelanggan yang dibil di negara asal.
- **Kupon** (`Coupons`) dalam DB; dicipta di Stripe bila perlu.
- **Wang** ialah integer unit minor + mata wang (`Money`); tak pernah float.
- `billing:run` (setiap 5 minit): perbaharui langganan CHIP, cuba semula bayaran gagal, tamatkan trial dan pelan yang masanya habis, tutup checkout yang tak diselesaikan (24 jam), peringatan trial 3 hari sebelum tamat.
- Admin: Plans, Coupons, Subscriptions, Invoices, Payments, Gateway events, widget hasil (`RevenueReport`: nilai sebulan langganan berbayar per mata wang; tak pernah dijumlah merentas mata wang).

**Tiada gateway pernah dipanggil sebenar.** Senarai apa yang perlu disahkan (token berulang CHIP, tandatangan `X-Signature`, jadual turun taraf Stripe, dsb.) ada dalam docblock `StripeGateway` dan `ChipGateway`.

### 9.6 Email: transport Sendscape

- `SendscapeTransport` (transport Symfony Mailer, HTTP API), didaftar dalam `MailServiceProvider`. Mailer `sendscape` dipilih dari `/admin` → Integrations (`mail.sendscape.enabled` menimpa `mail.default`). Dev: Mailpit.
- **Webhook bounce/complaint**: `POST /webhooks/sendscape` → `VerifySendscapeSignature` (`Sendscape-Signature: v1=<hex>`, HMAC-SHA256 atas `"{timestamp}.{badan mentah}"`, cap masa dalam 5 minit) → `email_suppressions`. Listener `SkipSuppressedRecipients` membuang penerima yang tersekat sebelum mesej dihantar dan membatalkan hantaran bila tiada yang tinggal.
- Email yang ada: sahkan/reset (Fortify), selamat datang, jemputan team, post gagal, post ditahan, bayaran gagal, resit, trial hampir tamat, langganan dibatal, flow dijeda, endpoint webhook gagal, mesej flow (`NotifyStep`). Templat English sahaja, tema Zenister (`resources/views/vendor/mail`).
- Kontrak Sendscape diambil dari dokumen awam; **belum diuji dengan API key sebenar**.

**Belum dibina:** keutamaan notifikasi per pengguna (`notification_prefs`); ringkasan mingguan; pengecualian "email keselamatan kritikal" untuk alamat tersekat.

### 9.7 Tetapan sistem (tersulit, boleh disunting dari admin)

`system_settings`: kunci → nilai tersulit (`APP_KEY`). Kumpulan (`App\Settings\IntegrationCatalog`): `auth.google`, `auth.github`, `mail.sendscape`, `billing.stripe`, `billing.chip`, `billing.tax`, `storage.r2`, `security.turnstile`, `observability.sentry`, `analytics.posthog`.

- **Cara baca**: `config()` biasa. Nilai yang disimpan dalam `/admin` ditulis ke atas kunci config-nya semasa but (`SettingsServiceProvider`, peta dalam `IntegrationCatalog` melalui `->config('a.b.c')`), jadi ia menang atas `.env`; tanpa nilai tersimpan, config kekal dengan nilai `.env`.
- **Proses lain**: setiap simpan meletak versi baru dalam cache kongsi. Setiap permintaan (`ApplySystemSettings`) dan setiap job yang di-queue membanding versi itu dengan versi yang proses ini pakai (satu bacaan cache) dan memasang semula tetapan bila berbeza — jadi worker `queue:work` yang panjang umur tak pernah simpan nilai lama. Cache hanya pegang baris tersulit; nilai dinyahsulit dalam memori, per permintaan. Sebab itulah `CACHE_STORE` mesti `redis` atau `database` (dikongsi semua servis), dan **`config:cache` mesti kekal mati**.
- Kelayakan connector app dibaca berasingan melalui `ConnectorApps` (§4.4), bukan `config()`.
- Simpan = audit log (kunci mana, oleh siapa — **bukan** nilainya).
- Env kekal **hanya** untuk rahsia but: `APP_KEY`, DB, Redis (dan butiran `SITE_*` / `BILLING_BUSINESS_*` syarikat).

**Belum dibina:** butang **Test** per kumpulan; pengesahan semula 2FA semasa simpan. Kunci Turnstile, Sentry dan PostHog boleh disimpan, tapi **tiada SDK atau kod yang menggunakannya** lagi.

### 9.8 Struktur admin Filament (`/admin`)

Filament 5. Hanya superadmin (`users.admin_role`) dengan 2FA.

| Kumpulan nav   | Isi                                                                                                                                                                                                  |
| -------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Customers**  | Users (cari, gantung, sahkan email, reset 2FA, hantar reset kata laluan, log keluar, beri/tarik superadmin) · Workspaces (lihat, tukar pelan, override had) · Usage (penggunaan lawan had per workspace) |
| **Billing**    | Plans (+ harga, borang entitlements) · Coupons · Subscriptions · Invoices · Payments · Gateway events (log event gateway, cuba semula)                                                               |
| **Connectors** | Satu halaman: 14 platform, suis connector dan per keupayaan, **borang kelayakan dijana dari `ConnectorDefinition`**, URL redirect/webhook sedia disalin, skop, status semakan app                     |
| **System**     | Integrations (§9.7) · Email suppressions · Audit log (baca sahaja)                                                                                                                                   |
| Papan pemuka   | Widget `PlatformStats`, `RevenueStats`                                                                                                                                                               |

Tindakan admin yang ada kesan ialah `Actions/Admin/*` (`SuspendUser`, `SetSuperadmin`, `SignOutUser`, `ResetUserTwoFactor`, `VerifyUserEmail`, `SendUserPasswordReset`, `OverrideLimits`, `SaveConnectorApp`, `SaveIntegrationSettings`) dan `Actions/Billing/AssignPlan` — diaudit melalui `Audit::admin()`.

**Belum dibina:** impersonate; padam pengguna dari admin; lanjut trial dan nota workspace; feature flags; pengumuman; pautan Horizon/Pulse (tak dipasang); log webhook masuk platform; log penghantaran webhook keluar dalam admin; kesihatan connector (kadar gagal, token tamat); override operasi connector.

---

## 10. Keselamatan, operasi, dev, ujian

### 10.1 Penyulitan & rahsia

| Data                                                                        | Perlindungan                                                                                                                             |
| --------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------- |
| Token channel (`channel_credentials`)                                       | Tersulit, dalam jadual berasingan supaya senarai channel tak pernah muat rahsia                                                          |
| Kelayakan app connector, tetapan sistem, rahsia webhook keluar, rahsia tandatangan flow | Tersulit (`APP_KEY`). Kelayakan yang dinyahsulit hanya hidup dalam memori permintaan/job; cache hanya pegang baris tersulit    |
| Akaun yang menunggu dipilih selepas OAuth                                   | Disimpan di server 15 minit, tersulit; hanya nama dan gambar sampai ke browser                                                           |
| API key                                                                     | Hash sahaja; tak boleh dipulihkan                                                                                                        |
| Kata laluan, kod sandaran 2FA                                               | Hash / tersulit (Fortify)                                                                                                                |
| Audit                                                                       | `Audit` menggantikan apa-apa di bawah kunci yang nampak macam rahsia sebelum disimpan; simpan _medan apa_ berubah, bukan nilai rahsia    |
| Imej produksi                                                               | `config:cache` mati supaya rahsia `/admin` tak ditulis ke fail dalam teks biasa                                                          |

**Belum dibina:** penggiliran `APP_KEY` dengan arahan sulit-semula; penapis log/Sentry untuk `authorization`/`token`/`secret`.

### 10.2 SSRF guard (`Support\SafeHttp`)

Untuk URL yang datang dari pengguna: server Mastodon, tapak WordPress, PDS Bluesky, suapan RSS, import media by-URL, endpoint webhook keluar, tindakan flow "Call a webhook".

1. `https` sahaja, port lalai sahaja, tiada kelayakan dalam URL, tiada IP literal.
2. Hos diselesaikan dan ditolak bila **mana-mana** alamat adalah peribadi, loopback, link-local atau tak boleh dihala secara awam.
3. Sambungan **dipin** ke alamat yang dah disemak, jadi jawapan DNS kedua tak boleh menghalanya ke tempat lain.
4. Redirect tak pernah diikut secara buta: `pending()` tak mengikutnya langsung; `get()` menyemak semula setiap lompatan.
5. Timeout pendek.

Ujian: `tests/Feature/Channels/SafeHttpTest.php`. Tiada ujian seni bina yang melarang `Http::` mentah dengan URL pengguna di luar `SafeHttp`.

### 10.3 Pengesahan tandatangan webhook masuk

Sentiasa atas **badan mentah**, perbandingan masa-tetap, sebelum apa-apa dibaca.

| Sumber                    | Semakan                                                                                                                                     |
| ------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------- |
| Meta (Facebook, Instagram) | `MetaWebhookController`: POST — `X-Hub-Signature-256` = HMAC badan mentah dengan `app_secret` app itu; GET — handshake langganan dengan `webhook_verify_token` |
| Telegram                  | `TelegramWebhookController`: Telegram tak menandatangani; ia mengulang rahsia yang diberi kepada `setWebhook` dalam header. Tanpa rahsia tersimpan, endpoint menolak semuanya |
| Stripe                    | `StripeSignature` (toleransi 300 s), dalam `StripeGateway::parseWebhook()`                                                                  |
| CHIP                      | `ChipSignature` dengan kunci awam dari `GET /public_key/`                                                                                   |
| Sendscape                 | `VerifySendscapeSignature` (HMAC + cap masa dalam 5 minit)                                                                                  |

Route webhook dimuat tanpa kumpulan middleware `web` (tiada sesi, tiada CSRF) dan masing-masing ada `throttle`. Event gateway bayaran disimpan dan didedupe dalam `billing_events`; webhook platform tak disimpan mentah (§7.1).

**Belum dibina:** callback deauthorize dan data-deletion Meta (wajib untuk app review); webhook inbox untuk platform lain.

### 10.4 Audit log

`audit_logs` (jadual biasa, **tak ber-partition**): `team_id`, siapa (`actor_type` + `actor_id`, `impersonator_id`), `action`, pada apa (`subject_type` + `subject_id`), `summary`, `changes`, `ip`, `user_agent`, `request_id`, `created_at`.

```php
Audit::record('workspace.member.removed', $member, ['role' => 'editor'], team: $team);
Audit::admin('admin.user.suspended', $user, ['reason' => $reason], by: $admin);
Audit::system('post.published', $post, team: $post->team);
```

Dipanggil di sebelah tulisan yang diterangkannya, dalam transaksi yang sama bila ada. Paparan: `/admin` → System → Audit log (superadmin, baca sahaja).

**Belum dibina:** paparan audit workspace untuk Owner/Admin dalam app; halaman Developer → Log.

### 10.5 Senarai semak PDPA

Semakan keselamatan/PDPA penuh **belum dibuat**. Kedudukan setiap item:

- [ ] Notis privasi + persetujuan semasa daftar — halaman `/privacy`, `/terms`, `/security` wujud sebagai **draf untuk semakan peguam**; notis privasi dalam BM dan DPA belum ada
- [x] Eksport data akaun — Settings → Profile → "Your data": `RequestDataExport` (sekali setiap 24 jam) → job `BuildDataExport` → zip fail JSON (`App\Privacy\DataExportBuilder`: akaun + workspace yang dimiliki; tanpa kata laluan, token, rahsia, dan tanpa mesej Inbox yang ditulis orang luar) pada disk peribadi; dimuat turun hanya oleh pemintanya melalui alamat bertandatangan; dibuang selepas 7 hari
- [ ] Padam akaun dengan tempoh bertenang 30 hari + job pembersihan — **sebahagian**: `App\Actions\Account\DeleteAccount` memadam akaun dan data peribadinya serta-merta (workspace milik tunggal dipadam melalui `DeleteTeam` + job `PurgeWorkspace`; ditolak selagi dia satu-satunya owner workspace yang ada ahli lain; entri audit dikekalkan tanpa orangnya). Tempoh bertenang 30 hari belum dibina
- [x] Jadual pengekalan dikuatkuasakan oleh kod — `retention:prune` (inbox, audit, cubaan terbit, batch, notifikasi, pautan muat naik, eksport; `config/retention.php`), `media:prune`, `insights:prune`, penghantaran webhook 30 hari, `flow_runs` 90 hari, idempotency key 24 jam, `passport:purge` (lihat `DATA-MODEL.md` §5). Masih tiada: `publish_steps`, `source_items`, `billing_events`, post yang di-soft-delete
- [x] Data pihak ketiga dalam Inbox (penulis komen/DM): pengekalan terhad — perbualan tanpa mesej baru selama 365 hari dipadam (`retention.inbox_days`); dipadam juga bila workspace dipadam; tak dimasukkan dalam eksport data
- [ ] Senarai sub-pemproses + lokasi — belum ditulis
- [ ] PostHog & Sentry tanpa PII — tak terpakai lagi (tiada SDK dipasang)
- [ ] Prosedur pelanggaran data + pegawai perlindungan data — belum
- [x] Akses admin: 2FA wajib, tindakan admin diaudit (impersonate belum wujud)
- [ ] Backup tersulit + ujian restore berkala — belum (§10.7)

### 10.6 Pemerhatian

| Alat                                   | Status                                                                                                   |
| -------------------------------------- | -------------------------------------------------------------------------------------------------------- |
| **Log**                                | Saluran log Laravel; `stderr` dalam produksi. Setiap respons API bawa `Request-Id`                       |
| **Widget admin**                       | `PlatformStats`, `RevenueStats`; halaman Usage dan Gateway events                                        |
| **`publish_attempts`, `flow_runs`, `webhook_deliveries`, `billing_events`** | Sejarah setiap cubaan, dalam DB — sumber utama untuk menyiasat hari ini           |
| **Sentry**, **PostHog**                | **Belum dipasang.** Hanya medan tetapan dalam `/admin`                                                   |
| **Pulse**, **Horizon**                 | **Belum dipasang**                                                                                       |

**Belum dibina:** `zen:health:check` dan amaran (lag dispatcher > 60 s, lease tamat, kadar gagal terbit per connector, kegagalan refresh token, penghantaran webhook tertunggak, backup terakhir > 26 jam). Ambang ini kekal sebagai sasaran.

### 10.7 Backup

**Belum dibina dalam kod.** Tiada arahan backup atau ujian restore dalam app. Rancangan kekal: `pg_dump` harian tersulit ke baldi berasingan (30 harian + 12 bulanan), ujian restore automatik mingguan, pengekalan padam pada baldi media, tiada backup Redis (dengan reka bentuk, tiada apa di dalamnya yang tak boleh dibina semula — kehilangannya melog keluar semua orang dan melambatkan kerja seminit). Lihat `DEPLOY.md` untuk apa yang Easypanel sediakan.

### 10.8 Jalan scale

```mermaid
flowchart LR
    A[1 VPS<br/>web · worker · scheduler] --> B[web ×N · worker ×N<br/>di belakang Traefik]
    B --> C[PgBouncer<br/>mod transaksi]
    C --> D[read replica<br/>Insights + senarai berat]
    D --> E[VPS kedua<br/>worker / DB diasing]
```

Rancangan, belum diuji (tiada ujian beban). Yang menyokongnya dalam kod: sesi + cache + queue dalam Redis di produksi, kerja berjadual dalam Postgres, kunci yang enjin guna ialah kunci baris dan `SKIP LOCKED` (serasi PgBouncer mod transaksi). Yang perlu diselesaikan dahulu: media masih di disk tempatan sehingga R2 disediakan (jadi `web` ×N perlukan R2 atau volume kongsi); queue berasingan per jenis kerja (§10.9).

### 10.9 Queue Horizon

Horizon tak dipasang; ini queue yang wujud. **Secara lalai hampir semua job pergi ke queue `default`**, supaya mana-mana worker mengambilnya.

| Kerja                                     | Queue (lalai → cara asingkan)                              | Nota                                                                                                   |
| ----------------------------------------- | ---------------------------------------------------------- | ------------------------------------------------------------------------------------------------------ |
| Terbit (`PublishTargetJob`)               | `default` → `PUBLISH_QUEUE=publish`                        | `tries = 1`, timeout 80 s — retry diurus enjin dalam PG                                                |
| Webhook keluar (`DeliverWebhookJob`)      | `default` → `WEBHOOK_QUEUE=deliver`                        | `tries = 1`, timeout 30 s                                                                              |
| Sync Insights (`SyncChannelInsightsJob`)  | `default` → `INSIGHTS_QUEUE`                               | `tries = 1`, timeout 80 s                                                                              |
| Proses media (`ProcessMediaJob`)          | `media` (`MEDIA_QUEUE`) — hanya bila `MEDIA_PROCESSING=queue`; lalai `sync` | Kalau dihidupkan, worker mesti dimulakan dengan `--queue=media,default`                 |
| Flow (`RunFlowJob`)                       | `default`                                                  | `tries = 1`, timeout 120 s                                                                             |
| Inbox (sync, balas, tindakan, webhook)    | `default`                                                  | `tries = 1` kecuali `IngestInboxWebhookJob` (3: penyimpanan idempoten)                                 |
| Batch, refresh token, semakan kesihatan   | `default`                                                  | `tries = 1`                                                                                            |
| Email dan notifikasi                      | `default`                                                  |                                                                                                        |

`retry_after` queue ialah 90 s; timeout job enjin sengaja di bawahnya supaya job perlahan tak diserah dua kali. Worker dev: `queue:listen --queue=publish,media,default --tries=1 --timeout=90`. Worker produksi: `queue:work --tries=3 --timeout=60 --sleep=3` (queue `default` sahaja melainkan `WORKER_ARGS` diubah).

Pembahagian empat queue yang dirancang (`publish` / `media` / `sync` / `deliver`, dengan supervisor sendiri supaya media berat tak melambatkan terbit) **belum dibuat**; suis env di atas ialah jalannya.

### 10.10 Setup dev tempatan

**Docker sahaja** (jangan guna PHP/Herd di hos). `docker compose -f docker-compose.dev.yml up -d`:

| Servis (`docker-compose.dev.yml`) | Port hos                        | Nota                                                                                             |
| --------------------------------- | ------------------------------- | ------------------------------------------------------------------------------------------------ |
| `app`                             | **8090**                        | `php artisan serve`; pasang dan bina hanya bila ada yang tiada; jalankan `migrate --force`       |
| `worker`                          | —                               | `queue:listen` (satu proses per job, jadi perubahan kod diambil tanpa restart)                   |
| `scheduler`                       | —                               | `schedule:work`                                                                                  |
| `postgres`                        | **5450**                        | DB `zenister`                                                                                    |
| `redis` (Valkey)                  | **6390**                        | Tersedia; `.env.example` guna `database` untuk queue, cache dan sesi                             |
| `mailpit`                         | **1050** (SMTP) · **8050** (UI) | semua email dev                                                                                  |

- Tetapan mesti dalam `.env` (hostname Docker: `postgres`, `redis`, `mailpit`), bukan blok `environment` compose: `php artisan serve` tak meneruskan env var container.
- `vendor` dan `node_modules` dalam container ialah volume Docker. Frontend dibina (`pnpm run build`); tiada servis Vite HMR, MinIO atau Reverb dalam compose.
- Login demo, seeder (`DemoSeeder`, `DemoContentSeeder`) dan arahan harian: `README.md`. `DemoContentSeeder` menghidupkan 8 connector dengan kelayakan palsu: skrin berfungsi, sambung akaun sebenar tidak.
- `docker-compose.yml` menjalankan imej produksi (self-host) di port 8091 (web, worker, scheduler, Postgres, Redis).

**Belum dibina:** connector `sandbox` dalaman untuk kerja UI dan ujian beban.

### 10.11 Strategi ujian

2366 ujian lulus pada gelombang kesepuluh; Pint, PHPStan, `pnpm run check`, tsc dan build bersih.

| Lapisan                 | Status                                                                                                                                                         |
| ----------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Feature                 | **Dibina.** `tests/Feature/{kawasan}` — Pest 4 sebagai pelari, kebanyakan ujian gaya kelas PHPUnit. Setiap kawasan diuji melalui pintunya (web, `Api`, `Mcp`)  |
| Unit                    | Hampir kosong (`tests/Unit/ExampleTest.php`); logik tulen (proration, peraturan siri, slot) diuji dalam `tests/Feature`                                        |
| Connector               | `Http::fake` per platform (§4.6). **Tiada panggilan sebenar pernah dibuat**                                                                                    |
| Kontrak                 | `OpenApiTest` (route ↔ `docs/openapi.yaml`); `CatalogConsistencyTest`                                                                                          |
| CI                      | Pint, PHPStan, ujian, jenis + lint + build JS, bina imej                                                                                                       |
| Arch, Parity, Ketahanan | **Belum dibina** (§3.4)                                                                                                                                        |
| Frontend (Vitest)       | **Belum dibina**                                                                                                                                               |
| Browser                 | **Belum dibina** sebagai ujian; skrin disemak dengan tangan dalam browser                                    |
| Beban                   | **Belum dibuat**                                                                                                                                               |
| Hidup                   | **Belum dibuat**: senarai semak terbit sebenar per connector menunggu kelayakan                                                                                |

**Ujian guna sqlite dalam memori** (`phpunit.xml`: `DB_CONNECTION=sqlite`, queue `sync`, cache `array`), bukan Postgres seperti yang dirancang. Pengecualian: kumpulan `tests/Postgres` (`--group=postgres`) menjalankan pernyataan `FOR UPDATE SKIP LOCKED` dalam `ClaimDueTargets` dan kunci terbit per-channel terhadap Postgres sebenar, pada pangkalan data sendiri `zenister_testing` (nama yang tak berakhir `_testing` ditolak sebelum dan selepas sambung), dilangkau bila Postgres tiada, wajib dalam CI (`PG_TEST_REQUIRED`). Selebihnya laluan khusus Postgres (indeks separa dsb.) masih hanya diuji pada sqlite.

---

## 11. Sahkan semasa scaffold

Senarai asal perkara yang perlu disemak sebelum di-pin, dengan apa yang akhirnya berlaku:

| #   | Perkara                              | Keputusan dalam kod                                                                                                                             |
| --- | ------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------- |
| 1   | Laravel 13 + PHP + Octane/FrankenPHP | Laravel 13, PHP ^8.3, FrankenPHP **mod klasik**. Octane belum dipasang. Dev dalam container (`php artisan serve`)                                |
| 2   | Inertia v3 (React)                   | Inertia 3, React 19, Tailwind 4, Motion; Wayfinder (`--with-form`)                                                                              |
| 3   | spatie/laravel-data                  | **Tak dipakai** (§3.1)                                                                                                                          |
| 4   | TypeScript transformer               | **Tak dipakai**; jenis ditulis tangan                                                                                                           |
| 5   | Scramble                             | **Tak dipakai**; `docs/openapi.yaml` + `OpenApiTest` (§8.5)                                                                                     |
| 6   | laravel/mcp                          | `laravel/mcp` ^1.3, `Mcp::web('/mcp', …)`; tool melanjutkan `ZenisterTool`                                                                      |
| 7   | Passport                             | Passport ^13: DCR, PKCE; workspace diikat sebagai skop `ws:{id}` (bukan model token tersuai)                                                    |
| 8   | Filament                             | Filament 5; 2FA dari Fortify dikuatkuasakan oleh `AuthenticateAdmin`; borang dijana dari `Field`                                                |
| 9   | Cashier (Stripe)                     | **Tak dipakai**; `StripeGateway` memanggil API terus. SST: kadar manual (`Tax`)                                                                 |
| 10  | CHIP                                 | `ChipGateway` ditulis dari dokumen awam; token berulang, `skip_capture`, tandatangan — **semua belum disahkan**                                 |
| 11  | Sendscape                            | Transport + webhook ditulis dari dokumen awam; bentuk `email.complained` belum disahkan                                                         |
| 12  | Scheduler                            | `schedule:work`, `everyMinute()` + `withoutOverlapping()`. Tiada `everyFiveSeconds()`, tiada `onOneServer()`                                    |
| 13  | Reverb + Echo                        | **Belum dipasang**                                                                                                                              |
| 14  | PostgreSQL                           | Postgres 17. ID ialah lajur `uuid` yang dijana app (`HasUuids` → UUIDv7) dan `bigint` untuk jadual bawaan starter kit (`users`, `teams`, …); ID awam diterbit, bukan disimpan. Tiada partition, tiada `citext` |
| 15  | Pest                                 | Pest 4 dipasang; ujian lama kekal gaya kelas. Ujian atas sqlite (§10.11). Tiada plugin browser atau arch                                        |
| 16  | Feature flags                        | **Belum dibina**                                                                                                                                |
| 17  | Easypanel                            | Migrasi dijalankan peranan `web` semasa mula; butiran dalam `DEPLOY.md`. Staging belum dibuat                                                   |
| 18  | R2                                   | Kod presign bahagian wujud (`MediaStorage`); **belum pernah dipanggil sebenar**; baldi perlukan CORS (PUT, dedah `ETag`)                         |
| 19  | Imej Docker                          | `ffmpeg`/`ffprobe` statik disalin ke imej; imej dengan GD + EXIF (bukan vips/imagick)                                                           |
| 20  | Pakej kecil                          | Turnstile: tak dikuatkuasakan. Senarai email pakai-buang: tiada. PDF invois: tiada (cetak browser)                                              |
| 21  | Platform sosial                      | Skop dan medan kelayakan dalam `ConnectorCatalog` datang dari pengetahuan am, **belum disemak dengan dokumentasi platform semasa**              |
| 22  | Standard Webhooks                    | Dilaksana sendiri (`WebhookSignature`), tanpa pustaka rujukan                                                                                   |
