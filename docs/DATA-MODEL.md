# Zenister — Model Data

Skema pangkalan data Zenister **seperti yang wujud dalam `database/migrations/`** (dikemas kini selepas gelombang 10). Nilai status dan peranan: enum dalam `app/Enums`. Bentuk objek awam: `API.md`. Cara jadual-jadual ni dipakai: `ARCHITECTURE.md`.

**Saiz**: 69 jadual dicipta oleh migration (50 fail, sehingga `2026_11_29_200001`): **56 jadual milik app** + 6 jadual package (Passport 5, passkey Fortify 1) + 7 jadual framework (`sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `password_reset_tokens`). Reka bentuk asal dokumen ni (55 jadual, semuanya UUID, tujuh jadual ber-partition) ditulis sebelum kod; bahagian yang dirancang tetapi tiada migration ditanda **belum dibina** dan tidak dikira. Bandingan: sistem lama ~120 model.

Nota nama: UI dan API sebut "workspace"; dalam kod dan pangkalan data ia **team** (`teams`, `team_members`, lajur `team_id`), sebab starter kit Laravel.

---

## 1. Konvensyen

| Perkara | Peraturan (seperti dalam kod) |
|---|---|
| **Kunci utama** | Dua jenis. Jadual bawaan starter kit guna `bigint` auto-increment: `users`, `teams`, `team_members`, `team_invitations`, `social_identities`, `user_onboardings`, `passkeys`, `api_idempotency_keys`, `billing_gateway_refs`, `media_upload_link_files`. Semua jadual domain lain guna `id uuid`, dijana app oleh trait `HasUuids` Laravel (`Str::uuid7()`, tersusun ikut masa). Tiada `uuidv7()` di aras Postgres. Kunci semula jadi: `connectors.platform`, `system_settings.key`, `billing_sequences.key`; kunci komposit: `usage_counters`, `channel_metrics_daily`, `post_metrics_daily`; 1:1 berkunci `channel_id`: `channel_credentials`, `insights_sync_states` |
| **ID awam** | `prefiks_` + ID dikod base32 huruf kecil (abjad Crockford `0-9a-z` tanpa `i l o u`), dalam `App\Api\PublicId`. UUID → 26 aksara; ID `bigint` (workspace, ahli) → kod pendek. **Diterbit, bukan disimpan** — tiada lajur tambahan. Dipakai oleh API awam dan MCP sahaja; route web dan UI Inertia guna UUID mentah / slug workspace |
| **Tenancy** | Setiap jadual tenant ada `team_id bigint NOT NULL` (FK → `teams`, cascade), termasuk jadual anak (didenormalisasi dengan sengaja). Pengecualian: `invoices` dan `payments` (`team_id` nullable, `SET NULL`, sebab disimpan untuk cukai), `audit_logs` (tiada FK langsung), `inbox_sync_states` dan `channel_credentials` (melalui `channel_id` sahaja) |
| **Enum** | Lajur `string` + cast ke enum PHP. **Tiada kekangan `CHECK`** dan tiada jenis `ENUM` Postgres; nilai yang sah dijaga oleh kod |
| **Masa** | `timestampTz`, UTC. Masa tempatan (slot, siri) = teks `"HH:MM"` + timezone IANA berasingan (supaya sama di SQLite, yang dipakai ujian). Beberapa jadual bawaan framework/starter kit guna `timestamp` biasa |
| **Wang** | `bigint` unit minor (`amount_minor`) + `currency char(3)` |
| **Rahsia** | Lajur bertanda 🔒 = `text` tersulit di aras app (cast `encrypted` Eloquent, `APP_KEY`). Tak pernah diindeks |
| **Email / slug** | `string` biasa (bukan `citext`). Email senarai sekat disimpan huruf kecil oleh model; kod kupon disimpan huruf besar |
| **Padam** | `deleted_at` (soft delete) hanya pada `teams`, `connector_apps`, `media`, `posts`, `flows`. Selain tu padam keras |
| **JSON** | `json` pada kebanyakan jadual; `jsonb` hanya pada jadual pelan/billing, `connectors` dan `teams.limit_overrides`. Senarai (skop, event, hari minggu, `channel_ids`) juga disimpan sebagai JSON, bukan array Postgres |
| **Lajur lalai** | Semua jadual ada `created_at`, `updated_at` kecuali dinyatakan |
| **Nama lajur lawan API** | Nama dalaman boleh berbeza dari medan awam (cth. `posts.body` ↔ `text`, `post_targets.external_id` ↔ `platform_post_id`) |
| **Indeks separa** | Dicipta dengan `DB::statement` (pembina skema tiada `WHERE`): `plans_single_default_unique`, `plan_prices_active_unique`, `subscriptions_team_live_unique`, `connector_apps_active_unique`, `connector_apps_instance_unique`, `channels_account_unique`, `post_targets_channel_slot_unique` |

### Prefiks ID awam

Seperti dalam `App\Api\PublicId` (lihat `API.md`).

| Prefiks | Jadual | Prefiks | Jadual |
|---|---|---|---|
| `ws_` | teams (ID integer) | `thr_` | inbox_threads |
| `mem_` | team_members (ID integer) | `msg_` | inbox_messages **dan** inbox_notes |
| `key_` | api_keys | `rep_` | saved_replies |
| `ch_` | channels | `flow_` | flows |
| `med_` | media | `run_` | flow_runs |
| `post_` | posts | `src_` | sources |
| `pt_` | post_targets | `wh_` | webhook_endpoints |
| `bat_` | batch_imports | `dlv_` | webhook_deliveries |
| `ser_` | post_series | `req_` | ID permintaan (bukan jadual) |
| `upl_` | media_upload_links | | |

`evt_…` ialah ID event webhook: nilai teks dalam `webhook_deliveries.event_id`, bukan jadual. Prefiks yang dirancang tetapi **belum dibina** (tiada dalam `PublicId`): `inv_`, `cl_` (jemputan / pautan connect), `usr_`, `plan_`, `sub_`, `invc_`, `pay_`, `set_`.

Rahsia ada prefiks sendiri (bukan ID): `zen_live_…` / `zen_test_…` (API key), `whsec_…` (rahsia webhook).

---

## 2. Rajah ER

Dipecah tiga supaya boleh dibaca. Lajur ada di §3. Hanya jadual yang wujud.

### 2.1 Teras: workspace, channel, publishing

```mermaid
erDiagram
    users ||--o{ social_identities : "paut"
    users ||--o{ passkeys : ""
    users ||--o| user_onboardings : ""
    users ||--o{ team_members : "ahli"
    teams ||--o{ team_members : ""
    teams ||--o{ team_invitations : ""
    teams ||--o{ channels : ""

    connectors ||--o{ connector_apps : "app dev"
    connector_apps |o--o{ channels : "keluarkan token"
    channels ||--|| channel_credentials : "token tersulit"
    channels ||--o{ queue_slots : ""

    teams ||--o{ media : ""
    media ||--o{ media_variants : ""
    teams ||--o{ media_upload_links : ""
    media_upload_links ||--o{ media_upload_link_files : ""
    media ||--o{ media_upload_link_files : ""

    teams ||--o{ posts : ""
    posts ||--o{ post_targets : "satu per channel"
    channels ||--o{ post_targets : ""
    posts ||--o{ post_media : ""
    post_targets |o--o{ post_media : "override"
    media ||--o{ post_media : "tanpa FK"
    post_targets ||--o{ publish_attempts : ""
    post_targets ||--o{ publish_steps : "checkpoint"
    post_series |o--o{ posts : "kejadian"
    batch_imports ||--o{ batch_rows : ""
    batch_rows |o--o| posts : "baris dijadual"
```

### 2.2 Inbox, Insights, Flows, API

```mermaid
erDiagram
    channels ||--o{ inbox_threads : ""
    inbox_threads ||--o{ inbox_messages : ""
    inbox_threads ||--o{ inbox_notes : ""
    post_targets |o--o{ inbox_threads : "komen pada post kita"
    teams ||--o{ saved_replies : ""
    channels ||--o{ inbox_sync_states : "kursor per aliran"

    channels ||--o{ channel_metrics_daily : "tanpa FK"
    post_targets ||--o{ post_metrics_daily : "tanpa FK"
    channels ||--o| insights_sync_states : "tanpa FK"

    teams ||--o{ flows : ""
    flows ||--o{ flow_runs : ""
    teams ||--o{ sources : "RSS"
    sources ||--o{ source_items : ""

    teams ||--o{ api_keys : ""
    teams ||--o{ api_idempotency_keys : ""
    teams ||--o{ webhook_endpoints : ""
    webhook_endpoints ||--o{ webhook_deliveries : ""
    users ||--o{ oauth_access_tokens : "MCP"
    oauth_clients ||--o{ oauth_access_tokens : ""
```

### 2.3 SaaS: pelan, billing, platform

```mermaid
erDiagram
    plans ||--o{ plan_prices : ""
    teams ||--o| billing_customers : ""
    teams ||--o{ subscriptions : ""
    plans ||--o{ subscriptions : ""
    plan_prices |o--o{ subscriptions : ""
    coupons ||--o{ coupon_redemptions : ""
    teams ||--o{ coupon_redemptions : ""
    subscriptions |o--o{ invoices : ""
    invoices |o--o{ payments : ""
    teams ||--o{ billing_checkouts : ""
    teams ||--o{ usage_counters : ""

    users ||--o{ notifications : ""
    teams |o--o{ audit_logs : "tanpa FK"
    users |o--o{ audit_logs : "pelaku, tanpa FK"
```

Jadual tanpa hubungan (global): `system_settings`, `email_suppressions`, `billing_events`, `billing_sequences`, `billing_gateway_refs`.

---

## 3. Jadual

Notasi: **PK** kunci utama · **FK** kunci asing · **U** unik · 🔒 tersulit · `?` boleh null. "bigint" pada FK bermaksud `foreignId` ke jadual ber-ID integer.

### 3.1 Pengguna & auth

#### `users`
Akaun manusia. Satu baris per orang, merentas workspace. Bawaan starter kit + lajur admin.

| Lajur | Jenis | Nota |
|---|---|---|
| id | bigint PK | |
| name | string | |
| email | string U | |
| email_verified_at | timestamp? | |
| password | string? | hash; null = sign-in Google/GitHub atau passkey sahaja |
| current_team_id | bigint? FK → teams | workspace semasa; `SET NULL` |
| two_factor_secret 🔒 | text? | Fortify |
| two_factor_recovery_codes 🔒 | text? | |
| two_factor_confirmed_at | timestamp? | |
| admin_role | string? | `superadmin` \| `support`; null = bukan admin. Diindeks |
| status | string | `active` \| `suspended` (lalai `active`) |
| status_reason | text? | |
| session_version | int | lalai 0. "Sign out everywhere" menaikkannya; sesi yang nombornya berbeza ditamatkan (`EnsureSessionIsCurrent`) |
| remember_token | string? | |

Indeks: U(`email`) · (`admin_role`).

**Belum dibina** (dirancang, tiada lajur): `pending_email`, `locale`, `timezone` peribadi, `avatar_key`, `notification_prefs`, `ui_state`, `last_login_at`, `deletion_requested_at`, `deleted_at` (aliran padam akaun PDPA 30 hari).

#### `social_identities`
Paut akaun Google/GitHub untuk login. **Tiada token disimpan** — login sahaja.

| Lajur | Jenis | Nota |
|---|---|---|
| id | bigint PK | |
| user_id | bigint FK → users | cascade |
| provider | string | `google` \| `github` |
| provider_user_id | string | |
| email | string? | email di provider semasa paut |
| avatar_url | text? | |

Indeks: U(`provider`, `provider_user_id`) · U(`user_id`, `provider`).

#### `passkeys` — jadual package (Fortify)
`id bigint`, `user_id` FK → users (cascade), `name`, `credential_id` U, `credential json`, `last_used_at?`.

#### `user_onboardings`
Kedudukan setiap orang dalam panduan mula di Plan, dan sama ada email selamat datang dah dihantar. Satu baris per pengguna, dicipta bila perlu.

| Lajur | Jenis | Nota |
|---|---|---|
| id | bigint PK | |
| user_id | bigint FK → users, U | cascade |
| step | string | `workspace` \| `channel` \| `post` \| `done` (`App\Onboarding\OnboardingStep`); lalai `workspace` |
| finished_at | timestamp? | panduan siap atau ditutup |
| welcomed_at | timestamp? | email selamat datang dihantar (sekali) |

#### `user_sessions` — **belum dibina**
Dirancang sebagai indeks peranti aktif dengan sesi dalam Redis. Yang wujud: jadual `sessions` bawaan Laravel (§3.12) dan `users.session_version` untuk "log keluar semua peranti". Tiada skrin "peranti aktif" dan tiada penyamaran admin (`impersonator_id`).

### 3.2 Workspace & team

#### `teams` (workspace)
Tenant: unit team **dan** billing. Dirancang sebagai `workspaces`.

| Lajur | Jenis | Nota |
|---|---|---|
| id | bigint PK | |
| name | string | |
| slug | string U | dalam pautan `?workspace=` dan Settings `/settings/workspaces/{slug}` |
| is_personal | boolean | workspace peribadi yang dicipta semasa daftar |
| limit_overrides | jsonb? | override had dari admin: kunci entitlement → `{value, expires_at?}` |
| timezone | string | IANA, lalai `UTC`; slot giliran, siri, hari kalendar Plan, sempadan hari Insights |
| deleted_at | timestamp? | soft delete |

Tiada lajur `owner_id`: Owner ialah baris `team_members` dengan `role = owner`. **Belum dibina**: `locale`, `logo_key`, `status` (`restricted`/`suspended` di aras workspace), `onboarding`, `settings`, `admin_notes`.

#### `team_members`
Keahlian + peranan. Model: `App\Models\Membership`.

| Lajur | Jenis | Nota |
|---|---|---|
| id | bigint PK | ID awam `mem_` |
| team_id | bigint FK → teams | cascade |
| user_id | bigint FK → users | cascade |
| role | string | `owner` \| `admin` \| `editor` \| `contributor` \| `viewer` (`member` lama ditukar ke `editor` oleh migration) |

Indeks: U(`team_id`, `user_id`). **Belum dibina**: `set_ids` (had akses ikut Set), `last_seen_at`.

#### `team_invitations`
Jemputan ahli melalui email.

| Lajur | Jenis | Nota |
|---|---|---|
| id | bigint PK | |
| code | string(64) U | kod dalam pautan jemputan (disimpan terus, bukan hash) |
| team_id | bigint FK → teams | cascade |
| email | string | |
| role | string | |
| invited_by | bigint FK → users | cascade |
| expires_at | timestamp? | jemputan tamat dipadam harian (`routes/console.php`) |
| accepted_at | timestamp? | |

**Belum dibina**: reka bentuk `workspace_invites` dengan `kind = channel_connect` (pautan "connect untuk klien", `cl_`), `token_hash`, `max_uses`/`uses`, `revoked_at`, `set_ids`.

#### `channel_sets`, `channel_set_channel` — **belum dibina**
"Set" (label kumpulan channel) dan pivotnya tiada migration. Kebenaran `set:manage` dan `member:limit-access` wujud dalam `TeamPermission`, tetapi tiada jadual di belakangnya.

### 3.3 Connector, channel, tetapan

#### `connectors`
Satu baris per platform (14). Suis dan override admin. Manifest sendiri hidup dalam kod (`App\Connectors\ConnectorCatalog`). Ketersediaan per pelan disimpan pada pelan (`connectors.allowed`).

| Lajur | Jenis | Nota |
|---|---|---|
| platform | string PK | `facebook`, `instagram`, … (kunci semula jadi) |
| enabled | boolean | suis utama; lalai `false` |
| publish_enabled | boolean | lalai `true` |
| inbox_enabled | boolean | lalai `true` |
| insights_enabled | boolean | lalai `true` |
| overrides | jsonb? | override operasi (bentuk = `ops` manifest) |
| api_version | string? | cth. versi Graph |
| review_status | string | `not_required` \| `not_submitted` \| `in_review` \| `approved` \| `rejected`; lalai `not_submitted` |
| review_notes | text? | |
| updated_by | bigint? FK → users | `SET NULL` |

#### `connector_apps`
Kelayakan app developer, **tersulit**, berbilang per platform. Juga app Mastodon yang didaftar per instance.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| platform | string FK → connectors.platform | cascade |
| label | string | |
| environment | string | `production` \| `test` |
| is_active | boolean | app untuk sambungan **baru** |
| instance_host | string? | Mastodon: hos instance; null = app biasa |
| credentials 🔒 | text? | JSON medan kelayakan admin dari manifest (`encrypted:array`) |
| credentials_hint | jsonb? | medan → 4 aksara akhir (untuk paparan) |
| health | string | `ok` \| `failing` \| `unknown` |
| last_test_at | timestampTz? | |
| last_test_error | text? | |
| created_by | bigint? FK → users | |
| deleted_at | timestamp? | soft delete |

Indeks: U(`platform`) WHERE `is_active AND instance_host IS NULL AND deleted_at IS NULL` (tepat satu aktif) · U(`platform`, `instance_host`) WHERE `instance_host IS NOT NULL`.

#### `channels`
Akaun sosial yang disambung ke workspace. **Tiada rahsia di sini.**

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | cascade |
| platform | string | tiada FK ke `connectors` |
| connector_app_id | uuid? FK → connector_apps | app yang keluarkan token; `SET NULL` |
| external_id | string | ID akaun di platform |
| kind | string | `page` \| `profile` \| `business` \| `channel` \| `group` \| `blog` \| `location`; lalai `profile` |
| name | string | |
| handle | string? | |
| avatar_url | text? | |
| profile_url | text? | |
| status | string | `active` \| `reconnect_required` \| `paused` \| `disconnected` |
| status_reason | string? | kod katalog (`token_revoked`, `token_expired`, `bot_removed`, …) |
| scopes | json? | skop yang benar-benar diberi |
| metadata | json? | bukan rahsia: hos instance, had akaun, akar API |
| rate_limited_until | timestampTz? | cooldown dari 429 |
| consecutive_failures | int | |
| last_published_at | timestampTz? | |
| last_health_check_at | timestampTz? | |
| last_health_error | text? | ayat dari semakan kesihatan terakhir |
| position | int | susunan di UI |
| connected_by | bigint? FK → users | |
| disconnected_at | timestampTz? | putus = soft; sejarah post/insights kekal |

Indeks: U(`team_id`, `platform`, `external_id`) WHERE `disconnected_at IS NULL` · (`team_id`, `status`) · (`platform`, `external_id`) (hala webhook masuk → channel). **Belum dibina**: `connect_link_id`.

#### `channel_credentials`
Token channel, 1:1, jadual berasingan: senarai channel tak pernah muat rahsia, dan kunci baris refresh tak bertembung dengan kemas kini channel.

| Lajur | Jenis | Nota |
|---|---|---|
| channel_id | uuid PK, FK → channels | cascade |
| access_token 🔒 | text? | |
| refresh_token 🔒 | text? | |
| extra 🔒 | text? | JSON rahsia tambahan (`encrypted:array`): pengguna application password, token page, … |
| expires_at | timestampTz? | |
| refresh_expires_at | timestampTz? | |
| refreshable | boolean | false = perlu sambung semula bila tamat |
| next_refresh_at | timestampTz? | dipilih `channels:refresh-tokens` (tiap 5 minit) |
| version | int | naik setiap refresh; kesan refresh serentak |
| refresh_failures | smallint | |
| last_refresh_error | text? | |
| last_refreshed_at | timestampTz? | |
| grant_key | string(64)? | HMAC-SHA256 refresh token (atau access token) dengan `APP_KEY`; bukan rahsia, tak boleh dibalik. Channel dari satu sign-in yang berkongsi token yang sama (beberapa Page LinkedIn, blog Tumblr, lokasi Google) ada `grant_key` yang sama, supaya ia dikunci dan di-refresh bersama |

Indeks: (`next_refresh_at`) · (`grant_key`).

#### `channel_sync_states` — **belum dibina** (diganti)
Jadual kursor tunggal yang dirancang tak wujud. Gantinya dua jadual berasingan: `inbox_sync_states` (§3.6) dan `insights_sync_states` (§3.7).

#### `system_settings`
Tetapan sistem & kunci integrasi, tersulit, disunting dari `/admin`. Nilai di sini menimpa `.env` (`SettingsServiceProvider`).

| Lajur | Jenis | Nota |
|---|---|---|
| key | string PK | cth. `auth.google.client_secret` |
| group | string | `auth.google`, `mail.sendscape`, … Diindeks |
| value 🔒 | text | JSON tersulit |
| is_secret | boolean | false = boleh dipapar semula (cth. ID klien) |
| hint | string? | 4 aksara akhir |
| updated_by | bigint? FK → users | |

Pembilang nombor invois **tidak** di sini: ia dalam `billing_sequences` (§3.10).

### 3.4 Media

#### `media`
Fail yang dimuat naik (pustaka workspace).

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | cascade |
| uploaded_by | bigint? FK → users | |
| origin | string | lalai `upload`. Nilai yang ditulis kod: `upload`, `url_import` (`ImportMediaFromUrl`), `url` (`App\Mcp\Support\MediaImporter`). `rss`, `upload_link`, `batch` disebut dalam komen migration tetapi tak ditulis mana-mana kod |
| kind | string | `image` \| `video` \| `gif` \| `document` |
| status | string | `awaiting_upload` \| `processing` \| `ready` \| `failed` |
| storage_key | string U | kunci objek (rawak) |
| original_name | string | |
| mime | string | dari bait fail selepas dimuat naik; dakwaan klien sebelum itu |
| size_bytes | bigint | → meter storan |
| variants_bytes | bigint | jumlah `media_variants.size_bytes` fail ni (thumbnail, poster), lalai 0; dijaga oleh `App\Models\MediaVariant`. Storan yang dikira = `size_bytes + variants_bytes` (`Media::STORAGE_BYTES`). Baris lama diisi oleh `php artisan media:recount-storage` |
| checksum | string(64)? | SHA-256 |
| width, height | int? | |
| duration_ms | int? | |
| probe | json? | codec, fps, bitrate, audio, orientasi |
| alt_text | text? | alt text lalai pustaka; post boleh menimpanya |
| upload_id | string? | ID multipart semasa `awaiting_upload` |
| upload_expires_at | timestampTz? | |
| error_code | string? | `unsupported_format` \| `corrupt_file` \| `too_large` \| `storage_full` \| `upload_incomplete` |
| livemode | boolean | lalai `true`; lihat nota mod ujian §3.9 |
| last_used_at | timestampTz? | |
| deleted_at | timestampTz? | soft delete |

Indeks: U(`storage_key`) · (`team_id`, `created_at`) · (`team_id`, `checksum`) · (`status`, `upload_expires_at`) · (`deleted_at`). Tiada lajur `upload_link_id`: hubungan ke pautan upload melalui `media_upload_link_files`.

#### `media_variants`
Terbitan: thumbnail dan poster video. Transcode per profil platform **belum dibina** (lajur `profile` sudah bersedia).

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| media_id | uuid FK → media | cascade |
| profile | string | `thumb`, `poster`, … |
| status | string | `pending` \| `ready` \| `failed` |
| storage_key | string? | |
| mime | string? | |
| size_bytes | bigint? | |
| width, height, duration_ms | int? | |
| error_code | string? | |

Indeks: U(`media_id`, `profile`).

#### `media_upload_links`
Pautan upload berhos (`upl_`, `API.md` E15/E16): halaman yang dibuka seseorang tanpa sign-in untuk melepaskan fail ke pustaka media workspace. Dicipta oleh API key atau klien MCP. Migration `2026_11_29_200001` (ditambah semasa dokumen ni dikemas kini; kod di sekelilingnya masih disunting). Pada 25 Nov ~14:40: model `App\Api\UploadLinks\UploadLink` (di luar `app/Models`), servis `App\Api\UploadLinks\UploadLinks`, endpoint `POST /api/v1/media/upload_links` dan `GET …/{upload_link}`, tool MCP `create_media_upload_link` / `get_media_upload_link`, dan halaman tanpa login `/u/{link}` (`Api\Hosted\UploadLinkController`). Token disimpan sebagai SHA-256 sahaja. Belum ada pemangkasan baris yang luput.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | cascade |
| created_by | bigint? FK → users | ahli yang fail dimuat naik atas namanya: ahli key, atau pengguna MCP |
| api_key_id | uuid? FK → api_keys | key yang mencipta pautan; `SET NULL` |
| created_via | string(10) | `api` \| `mcp` |
| client_name | string(100)? | nama app yang disambung, untuk pautan melalui MCP |
| livemode | boolean | false = dicipta key `zen_test_`: failnya fail ujian |
| token_hash | char(64) U | SHA-256 token dalam pautan; token dipapar sekali, tak disimpan |
| max_files | smallint | |
| max_total_bytes | bigint | |
| expires_at | timestampTz | |
| opened_at | timestampTz? | |
| completed_at | timestampTz? | orang tu kata siap, atau fail terakhir tiba: pautan habis dipakai |

Indeks: U(`token_hash`) · (`team_id`, `created_at`). Tiada lajur `status`.

#### `media_upload_link_files`
Fail mana yang masuk melalui pautan mana. `id bigint PK`, `upload_link_id` uuid FK → media_upload_links (cascade), `media_id` uuid FK → media (cascade), `created_at`. Indeks: U(`upload_link_id`, `media_id`).

### 3.5 Publishing

#### `posts`
Kandungan asas + status agregat. Kejadian siri dan baris batch yang dijadual juga post biasa.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | cascade |
| author_id | bigint? FK → users | |
| origin | string | `web` \| `api` \| `mcp` \| `flow` \| `series` \| `batch` |
| status | string | `draft` \| `scheduled` \| `publishing` \| `published` \| `partial` \| `failed` — ditulis `SettlePost` sahaja |
| body | text? | kapsyen asas (`text` dalam API) |
| options | json? | aras post: `chain` (bahagian thread) dan `after_publish` |
| metadata | json? | data bebas pemanggil API |
| schedule_mode | string | `draft` \| `now` \| `at` \| `queue` |
| scheduled_at | timestampTz? | target terawal, UTC |
| timezone | string? | timezone IANA yang dipakai orang masa memilih waktu |
| published_at | timestampTz? | |
| sort_at | timestampTz? | `scheduled_at`, jika tiada `published_at`, jika tiada `created_at`: susunan Plan |
| revision | int | kunci optimistik autosave |
| livemode | boolean | false = dicipta dengan test key: tak pernah dihantar ke platform |
| api_key_id | uuid? | API key yang mencipta; tiada FK (post hidup lebih lama dari key) |
| series_id | uuid? FK → post_series | `SET NULL` |
| occurrence_at | timestampTz? | kejadian siri yang mana; tak berubah walau post dialih |
| series_detached | boolean | disunting/dialih dengan tangan: perubahan siri tak menyentuhnya |
| batch_import_id | uuid? | batch asal; tiada FK (padam batch tak padam post). Diindeks |
| deleted_at | timestampTz? | soft delete |

Indeks: (`team_id`, `status`, `scheduled_at`) · (`team_id`, `sort_at`, `id`) · (`team_id`, `updated_at`) · U(`series_id`, `occurrence_at`) (termasuk yang dipadam: kejadian yang dilangkau tak dicipta semula) · (`batch_import_id`). **Tiada** `is_template` (templat siri ialah JSON pada `post_series`), `origin_ref`, `preflight`.

#### `post_media`
Media pada post, tersusun. `post_target_id` null = media asas; diisi = override untuk channel tu.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | |
| post_id | uuid FK → posts | cascade |
| post_target_id | uuid? FK → post_targets | cascade |
| media_id | uuid | **tiada FK** (pustaka media modul berasingan); `DeleteMedia` menolak media yang masih dipakai |
| part | smallint | 0 = post itu sendiri; n = bahagian susulan ke-n dalam thread |
| position | smallint | |
| alt_text | text? | |

Indeks: (`post_id`, `post_target_id`, `part`, `position`) (bukan unik) · (`media_id`).

#### `post_targets`
**Jadual paling penting.** Satu baris per channel per post; inilah yang dijadual, dituntut dan diterbit.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | |
| post_id | uuid FK → posts | cascade |
| channel_id | uuid FK → channels | cascade |
| platform | string | didenormalisasi |
| post_type | string | kunci jenis post manifest (`feed`, `reel`, `article`, …); lalai `feed` |
| status | string | `draft` \| `scheduled` \| `queued` \| `publishing` \| `processing` \| `retrying` \| `published` \| `failed` \| `removed` |
| body_override | text? | kapsyen khas channel |
| has_media_override | boolean | false = guna media asas; true + tiada baris = tiada media |
| options | json? | tetapan khas platform |
| **scheduled_at** | timestampTz? | masa yang pengguna mahu; enjin tak pernah mengubahnya |
| has_time_override | boolean | channel ni ada waktu sendiri, berbeza dari post |
| slot_at | timestampTz? | slot giliran yang diduduki; null = ada waktu sendiri |
| **due_at** | timestampTz? | bila tindakan enjin seterusnya (publish / cubaan semula / poll). Null semasa ditahan untuk channel |
| hold_reason | string? | `channel_reconnect_required` \| `channel_paused` \| `connector_disabled` \| `connector_not_in_plan` \| `app_credentials` \| `rate_limited` (`App\Enums\HoldReason`) |
| held_at | timestampTz? | |
| attempts | smallint | cubaan yang guna bajet retry |
| **lease_token** | uuid? | baru setiap tuntutan |
| **lease_expires_at** | timestampTz? | |
| claimed_at | timestampTz? | |
| processing_since | timestampTz? | |
| published_at | timestampTz? | |
| external_id | text? | ID post di platform |
| external_url | text? | permalink |
| error_class | string? | `retry` \| `reconnect_required` \| `user_error` |
| error_code | string? | |
| error_message | text? | |
| error_detail | json? | |
| usage_period | date? | hari pertama bulan kuota yang ditempah target ni |
| notified_at | timestampTz? | bila penulis diberitahu tentang kegagalan/tahanan semasa |
| metrics_latest | json? | metrik terkini (senarai tak perlu baca jadual harian) |
| metrics_synced_at | timestampTz? | |
| removed_at | timestampTz? | |

Indeks (biasa, bukan separa, kecuali yang terakhir):

| Indeks | Untuk |
|---|---|
| (`status`, `due_at`) | **dispatcher** |
| (`status`, `lease_expires_at`) | pulih lease mati |
| U(`post_id`, `channel_id`) | satu target per channel |
| U(`channel_id`, `slot_at`) WHERE `slot_at IS NOT NULL AND status NOT IN ('draft','failed','removed')` | dua post hidup tak boleh kongsi slot |
| (`channel_id`, `status`) | tahan/lepas ikut channel |
| (`channel_id`, `published_at`) | Insights |
| (`team_id`, `status`, `scheduled_at`) | Plan |

#### `publish_attempts`
Satu baris per cubaan. Tambah sahaja; tiada `created_at`/`updated_at`.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | |
| post_target_id | uuid FK → post_targets | cascade |
| attempt_no | smallint | |
| trigger | string | `schedule` \| `retry_auto` \| `recovery` \| `poll` |
| outcome | string? | `published` \| `waiting` \| `retry` \| `held` \| `failed` \| `lost_lease` |
| error_kind | string? | jenis dalaman enjin |
| error_code | string? | |
| error_message | text? | |
| http_status | smallint? | |
| worker | string? | hos/proses |
| started_at | timestampTz | |
| finished_at | timestampTz? | |

Indeks: U(`post_target_id`, `attempt_no`) · (`started_at`).

#### `publish_steps`
Checkpoint: satu baris per langkah per target. Inilah yang menghalang post berganda. Tiada `created_at`/`updated_at`.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | |
| post_target_id | uuid FK → post_targets | cascade |
| step_key | string | stabil: `media:0:upload`, `create_record`, `thread:2`, … |
| seq | smallint | |
| repeatable | boolean | false = mengulanginya boleh menerbit dua kali |
| status | string | `started` \| `waiting` \| `succeeded` \| `failed` |
| result | json? | ID platform untuk dipakai semula |
| attempt_no | smallint | |
| started_at | timestampTz | |
| finished_at | timestampTz? | |

Indeks: U(`post_target_id`, `step_key`).

#### `queue_slots`
Slot giliran mingguan per channel. Ditafsir dalam timezone workspace.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | |
| channel_id | uuid FK → channels | cascade |
| weekday | tinyint | 1 (Isnin) – 7 (Ahad), ISO |
| local_time | string(5) | `"HH:MM"` |
| active | boolean | |

Indeks: U(`channel_id`, `weekday`, `local_time`).

#### `post_series`
Peraturan ulang. Kejadian = baris `posts` (`posts.series_id`, `occurrence_at`), ditulis lebih awal oleh `series:materialise` (tiap jam).

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | |
| template | json | kandungan setiap kejadian: input `App\Actions\Posts\SavePost` (**bukan** post templat) |
| frequency | string | `daily` \| `weekly` \| `monthly` |
| interval | smallint | setiap N |
| weekdays | json? | untuk `weekly`: hari ISO |
| month_day | tinyint? | untuk `monthly`; bulan lebih pendek guna hari terakhir |
| local_time | string(5) | `"HH:MM"` dalam `timezone` |
| timezone | string | timezone workspace masa siri dicipta |
| starts_on | date | |
| ends_on | date? | |
| max_occurrences | int? | |
| occurrences_created | int | |
| materialized_until | timestampTz? | kejadian sehingga saat ni dah diurus |
| status | string | `active` \| `paused` \| `ended` |
| uses_queue | boolean | true = setiap kejadian ambil slot giliran kosong seterusnya pada/selepas harinya, bukan waktu tetap |
| created_by | bigint? FK → users | |

Indeks: (`status`, `materialized_until`) · (`team_id`).

#### `batch_imports`
Satu sesi mod Batch (`bat_`).

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | |
| created_by | bigint? FK → users | |
| scheduled_by | bigint? FK → users | siapa menekan "Schedule": post dicipta atas namanya |
| name | string? | |
| source | string | `csv` \| `paste` \| `grid` |
| column_map | json? | tajuk import → medan |
| defaults | json? | apa yang dipakai baris bila ia tak menyebut: `channel_ids` |
| timezone | string | timezone tarikh/waktu baris |
| status | string | `ready` \| `scheduling` \| `completed` \| `failed` |
| total_rows, valid_rows, invalid_rows, scheduled_rows, failed_rows | int | |
| run_rows | int | bilangan baris yang diambil larian penjadualan semasa/terakhir |
| media_map | json? | pautan media → fail media yang diimport (pautan diambil sekali) |
| error | text? | |
| started_at, progress_at, completed_at | timestampTz? | `progress_at` lama = larian tersangkut; `batches:resume` (tiap 2 minit) menyambungnya |

Indeks: (`team_id`, `created_at`). Tiada `file_key`, `dry_run`, `cursor`, `livemode`.

#### `batch_rows`
Satu baris input per baris batch. **Baris bukan post draf**: ia hanya data yang disunting dalam grid; post biasa dicipta bila baris dijadual, dalam transaksi yang sama yang mengisi `post_id`.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | |
| batch_import_id | uuid FK → batch_imports | cascade |
| row_no | int | |
| status | string | `valid` \| `invalid` \| `queued` \| `scheduled` \| `failed`; lalai `invalid` |
| data | json | baris seperti yang dilihat dan disunting |
| issues | json? | senarai `{severity, code, field, message, channel_id}` |
| post_id | uuid? FK → posts | `SET NULL` |

Indeks: U(`batch_import_id`, `row_no`) · (`batch_import_id`, `status`).

### 3.6 Inbox

#### `inbox_threads`
Satu thread seragam untuk komen, DM, review, mention.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | |
| channel_id | uuid FK → channels | cascade |
| platform | string | didenormalisasi |
| kind | string | `comment` \| `dm` \| `review` \| `mention` |
| external_thread_id | string | perbualan / komen aras atas / review di platform |
| post_target_id | uuid? FK → post_targets | bila komen pada post yang diterbit dari Zenister; `SET NULL` |
| external_post_id | string? | |
| external_post_url | text? | |
| post_excerpt | text? | |
| participant | json? | `{id, name, handle, avatar_url, profile_url}` |
| participant_external_id | string? | |
| participant_search | string? | salinan nama dan handle, huruf kecil, untuk carian |
| status | string | `open` \| `done` (`App\Inbox\ThreadStatus`). **Tiada status `snoozed`** |
| snoozed_until | timestampTz? | thread `open` dengan nilai masa depan disorok dari senarai Open sehingga saat tu. Tiada job: senarai membandingkan lajur dengan jam. Dikosongkan bila orang tu menulis lagi |
| snoozed_by | bigint? FK → users | |
| assignee_id | bigint? FK → users | |
| rating | tinyint? | review 1–5 |
| unread_count | int | |
| message_count | int | |
| last_message_at | timestampTz | |
| last_inbound_at | timestampTz? | |
| last_message_preview | text? | |
| reply_window_ends_at | timestampTz? | selepas ni platform menolak balasan |
| external_url | text? | |
| platform_meta | json? | apa yang connector perlukan untuk membalas kemudian |

Indeks: U(`channel_id`, `kind`, `external_thread_id`) · (`team_id`, `status`, `last_message_at`) · (`team_id`, `assignee_id`, `status`) · (`team_id`, `updated_at`) · (`team_id`, `status`, `snoozed_until`) · (`post_target_id`).

#### `inbox_messages`
Setiap komen / mesej / balasan, masuk dan keluar. **Tidak ber-partition** (jadual biasa; ujian berjalan di SQLite).

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | |
| channel_id | uuid FK → channels | cascade |
| thread_id | uuid FK → inbox_threads | cascade |
| external_id | string? | null untuk balasan yang belum dihantar |
| parent_external_id | string? | |
| direction | string | `in` \| `out` |
| from_self | boolean | ditulis akaun channel sendiri, di Zenister atau di luar |
| author | json? | |
| body | text | |
| attachments | json? | `[{type, url}]` |
| hidden, liked | boolean | |
| delivery_status | string? | balasan dari Zenister: `pending` \| `sent` \| `failed` |
| error_class, error_code | string? | |
| error_message | text? | |
| sent_by | bigint? FK → users | |
| sent_via | string? | `web` \| `api` \| `mcp` \| `flow` |
| external_url | text? | |
| platform_meta | json? | |
| sent_at | timestampTz | |
| removed_at | timestampTz? | dipadam di platform |

Indeks: U(`channel_id`, `external_id`) (webhook dan polling simpan mesej sekali; null tak bertembung) · (`thread_id`, `sent_at`) · (`delivery_status`, `created_at`).

#### `inbox_notes`
Nota dalaman team pada thread. Tak pernah dihantar ke platform.

| Lajur | Jenis |
|---|---|
| id | uuid PK |
| team_id | bigint FK → teams |
| thread_id | uuid FK → inbox_threads (cascade) |
| author_id | bigint? FK → users (`SET NULL`) |
| body | text |

Indeks: (`thread_id`, `created_at`).

#### `saved_replies`
Balasan tersimpan workspace.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | |
| title | string | |
| body | text | boleh ada `{first_name}`, `{name}`, `{channel_name}` |
| usage_count | int | |
| created_by | bigint? FK → users | |

Indeks: U(`team_id`, `title`). Tiada lajur `shortcut`.

#### `inbox_sync_states`
Kursor tarikan (polling) Inbox per channel per aliran. `inbox:sync` (tiap minit) memilih baris yang sampai masanya.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| channel_id | uuid FK → channels | cascade. Tiada `team_id` |
| stream | string | satu `InboxKind` (`comment`, `dm`, `review`, `mention`), atau `webhook` untuk langganan webhook channel |
| cursor | json? | khas platform |
| last_synced_at | timestampTz? | |
| next_sync_at | timestampTz? | |
| failures | int | |
| last_error | text? | |
| last_error_kind | string? | `auth` \| `rate_limited` \| `transient` \| `permanent` \| … |

Indeks: U(`channel_id`, `stream`) · (`next_sync_at`).

#### `inbound_webhook_events` — **belum dibina**
Log + dedupe umum untuk setiap webhook masuk tiada migration. Webhook platform sosial diproses terus (dedupe muktamad = U(`channel_id`, `external_id`) pada `inbox_messages`); event gateway bayaran disimpan dalam `billing_events` (§3.10); webhook Sendscape tidak dilog.

### 3.7 Insights

Ketiga-tiga jadual sengaja **tanpa FK ke `channels`/`post_targets`**: sejarah hidup lebih lama dari channel. Semuanya jadual biasa, **tidak ber-partition**.

#### `channel_metrics_daily`
Snapshot harian per channel.

| Lajur | Jenis | Nota |
|---|---|---|
| channel_id | uuid | PK (`channel_id`, `day`) |
| day | date | hari dalam timezone workspace |
| team_id | bigint FK → teams | cascade |
| platform | string | |
| followers | bigint? | paras di hujung hari. null = platform tak beri (bukan 0) |
| impressions, reach, engagement, clicks | bigint? | apa yang berlaku pada hari tu |
| breakdown | json? | likes/komen/kongsi/simpan + metrik khas platform; `derived` menyenaraikan metrik yang dijumlah dari post |
| is_final | boolean | false = platform masih boleh membetulkan hari ni |
| synced_at | timestampTz | |

Indeks: PK(`channel_id`, `day`) · (`team_id`, `day`). Tiada `posts_count`, tiada `created_at`/`updated_at`.

#### `post_metrics_daily`
Snapshot harian per target yang terbit. Nilai = **jumlah terkumpul setakat hari tu**.

| Lajur | Jenis | Nota |
|---|---|---|
| post_target_id | uuid | PK (`post_target_id`, `day`) |
| day | date | |
| team_id | bigint FK → teams | cascade |
| channel_id | uuid | |
| impressions, reach, engagement, clicks, video_views | bigint? | |
| breakdown | json? | |
| synced_at | timestampTz | |

Indeks: PK(`post_target_id`, `day`) · (`channel_id`, `day`) · (`team_id`, `day`).

#### `insights_sync_states`
Kedudukan sync setiap channel. Satu baris per channel.

| Lajur | Jenis | Nota |
|---|---|---|
| channel_id | uuid PK | |
| team_id | bigint FK → teams | cascade |
| platform | string | |
| status | string | `pending` \| `ok` \| `failed` \| `rate_limited` \| `missing_scope` \| `reconnect` |
| last_synced_at | timestampTz? | |
| last_attempt_at | timestampTz? | |
| requested_at | timestampTz? | "refresh now" terakhir (had kadar per channel) |
| retry_at | timestampTz? | jangan panggil platform sebelum ni |
| synced_through | date? | hari workspace terakhir yang ditulis |
| last_error | text? | |

Indeks: (`team_id`, `status`) · (`last_synced_at`).

### 3.8 Flows

#### `flows`
Satu automation linear: satu pencetus, syarat pilihan, satu atau lebih tindakan.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | |
| name | string | |
| recipe_key | string? | resipi sedia ada tempat ia bermula. `system.after_publish` = **flow pembawa tersembunyi** bagi tindakan "After it is published" composer (run-nya hidup dalam `flow_runs`) |
| status | string | `active` \| `paused` \| `errored` (dijeda Zenister selepas gagal berulang); lalai `paused`. Tiada `draft` |
| trigger_type | string | `source_item_found` \| `post_published` \| `post_failed` \| `message_keyword_matched` |
| trigger_config | json? | |
| conditions | json? | senarai syarat (AND) |
| actions | json | senarai tindakan tersusun. Jenis: `create_post`, `add_first_comment`, `repost_after`, `delete_after`, `send_webhook`, `notify`, `reply_comment`, `send_dm` |
| signing_secret 🔒 | text? | menandatangani tindakan "call a webhook" |
| version | int | naik setiap sunting |
| run_count | int | run ujian tak dikira |
| last_run_at | timestampTz? | |
| last_run_status | string? | |
| consecutive_failures | smallint | fius |
| paused_reason | text? | |
| created_by | bigint? FK → users | |
| acts_as | bigint? FK → users | ahli yang flow bertindak sebagainya; null = pembuatnya. Flow ahli yang keluar diserah kepada Owner oleh `flows:run` |
| deleted_at | timestampTz? | soft delete |

Indeks: (`team_id`, `status`) · (`trigger_type`, `status`).

#### `flow_runs`
Log setiap run + keadaan run yang menunggu: setiap "nanti" ialah `resume_at`. Tidak ber-partition.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | |
| flow_id | uuid FK → flows | cascade |
| flow_version | int | |
| trigger_key | string | apa yang mencetus (item, target, mesej). Satu run per flow dan kunci |
| subject_key | string? | tentang siapa run ni (penulis komen), untuk peraturan "sekali per orang" |
| depth | smallint | perlindungan gelung |
| status | string | `pending` \| `running` \| `waiting` \| `succeeded` \| `failed` \| `skipped` |
| context | json | data pencetus: pemboleh ubah, fakta, ID |
| actions | json | tindakan seperti semasa run bermula |
| steps | json? | per tindakan: status, output, ralat, masa |
| current_step | smallint | |
| resume_at | timestampTz? | bila dispatcher mengambilnya (semula) |
| lease_expires_at | timestampTz? | |
| error | text? | |
| started_at, finished_at | timestampTz? | |
| is_test | boolean | dimulakan ahli dengan "Test run": tak dikira pada flow, tak dihantar sebagai event webhook |
| dry_run | boolean | ujian yang hanya menyatakan apa setiap tindakan akan buat |
| admitted_at | timestampTz? | bila run mengambil tempat di bawah had sejam; null = masih menunggu tempat |
| retries | smallint | berapa kali ahli menekan "Retry" |

Indeks: U(`flow_id`, `trigger_key`) · (`status`, `resume_at`) · (`flow_id`, `created_at`) · (`flow_id`, `subject_key`, `created_at`) · (`flow_id`, `admitted_at`). Tiada `outbox_event_id`.

#### `sources`
Sumber RSS/Atom yang boleh mencetus flow.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | |
| kind | string | `rss` (meliputi Atom) |
| url | text | |
| url_hash | string(64) | SHA-256 alamat; indeks unik di atasnya |
| title | string? | |
| site_url | text? | |
| status | string | `active` \| `failing` |
| etag, last_modified | text? | GET bersyarat |
| baselined_at | timestampTz? | item yang dah ada dalam feed ditanda sudah dilihat |
| poll_interval_seconds | int | lalai 900 |
| next_poll_at | timestampTz? | dipilih `flows:poll-sources` (tiap 5 minit) |
| lease_expires_at | timestampTz? | |
| last_polled_at, last_item_at | timestampTz? | |
| failures | smallint | |
| last_error | text? | |
| created_by | bigint? FK → users | |

Indeks: U(`team_id`, `url_hash`) · (`status`, `next_poll_at`).

#### `source_items`
Item yang dah dilihat (dedupe) + data untuk templat post.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | |
| source_id | uuid FK → sources | cascade |
| guid_hash | string(64) | SHA-256 GUID, jika tiada pautannya |
| url, title, summary | text? | |
| author | string? | |
| image_url | text? | |
| published_at | timestampTz? | |
| triggered | boolean | false = dah ada dalam feed sebelum sumber ditambah, atau lebih tua dari sumber |

Indeks: U(`source_id`, `guid_hash`) · (`source_id`, `created_at`). Tiada lajur `payload`.

### 3.9 API, idempotensi, webhook keluar

**Nota mod ujian.** Key `zen_test_…` (`api_keys.livemode = false`) mencipta objek `livemode: false` yang penerbitannya disimulasi. Lajur `livemode boolean DEFAULT true` wujud pada `api_keys`, `api_idempotency_keys`, `posts`, `media`, `webhook_endpoints`. Event tentang objek mod ujian pergi ke endpoint ujian sahaja; selebihnya ke endpoint live.

#### `api_keys`
API key berskop, terikat satu workspace. Key tak boleh buat lebih dari yang peranan penciptanya benarkan.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | |
| created_by | bigint? FK → users | ahli yang key bertindak sebagainya |
| name | string(100) | |
| livemode | boolean | false = key `zen_test_` |
| token_prefix | string(20) | permulaan key, untuk paparan |
| token_last_four | string(4) | |
| token_hash | char(64) U | SHA-256 key penuh; key sendiri dipapar sekali, tak disimpan |
| scopes | json | cth. `["posts:read", "posts:write"]` |
| expires_at | timestampTz? | |
| last_used_at | timestampTz? | |
| last_used_ip | string(45)? | |
| revoked_at | timestampTz? | |
| revoked_by | bigint? FK → users | |

Indeks: U(`token_hash`) · (`team_id`, `revoked_at`, `created_at`). Tiada `set_ids`.

#### `api_idempotency_keys`
Ingatan di belakang `Idempotency-Key`. Hayat 24 jam; baris tamat dipadam tiap jam (`routes/console.php`). Dirancang sebagai `idempotency_keys`.

| Lajur | Jenis | Nota |
|---|---|---|
| id | bigint PK | |
| team_id | bigint FK → teams | |
| livemode | boolean | key ujian dan live tak nampak jawapan satu sama lain |
| key | string(255) | |
| method | string(10) | |
| path | string(255) | |
| request_hash | char(64) | SHA-256 badan; key sama dengan badan lain ditolak |
| response_status | smallint? | null semasa permintaan pertama masih berjalan |
| response_body | longText? | |
| locked_until | timestampTz? | |
| expires_at | timestampTz | diindeks |
| created_at | timestampTz | tiada `updated_at` |

Indeks: U(`team_id`, `livemode`, `method`, `path`, `key`) · (`expires_at`).

#### `outbox_events` — **belum dibina**
Outbox transaksi tiada migration. Event domain dikembangkan terus menjadi baris `webhook_deliveries` (`App\Webhooks\WebhookEvents`), dan Flows dicetus terus oleh kod yang berkenaan.

#### `webhook_endpoints`
Langganan webhook keluar pelanggan.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | |
| url | string(1000) | https sahaja; disemak `SafeHttp` semasa simpan dan setiap hantar |
| description | string? | |
| secret 🔒 | text | `whsec_…` |
| previous_secret 🔒 | text? | masih ditandatangani 24 jam selepas putaran |
| previous_secret_expires_at | timestampTz? | |
| events | json | nama event atau `["*"]` |
| channel_ids | json? | hanya event tentang channel ni; null = semua |
| livemode | boolean | endpoint live atau ujian (lalai `true`) |
| status | string | `enabled` \| `paused` (ahli) \| `disabled` (sistem) |
| disabled_reason | string? | `consecutive_failures` \| `gone` |
| consecutive_failures | int | |
| failing_since | timestampTz? | kegagalan pertama selepas kejayaan terakhir |
| warned_at | timestampTz? | bila pemilik diberi amaran |
| last_success_at, last_failure_at | timestampTz? | |
| created_by | bigint? FK → users | |

Indeks: U(`team_id`, `url`) · (`team_id`, `status`). Tiada soft delete.

#### `webhook_deliveries`
Satu baris per (event × endpoint). Log dan baris gilir cuba semula: `next_attempt_at` ialah jadual cuba semula. **Tidak ber-partition.**

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | |
| webhook_endpoint_id | uuid FK → webhook_endpoints | cascade |
| event_id | string | `evt_…`: header `webhook-id`; sama untuk setiap endpoint, cubaan dan hantar semula |
| event_type | string | |
| payload | longText | sampul tepat seperti dihantar |
| trigger | string | `event` \| `test` \| `redelivery` |
| status | string | `pending` \| `succeeded` \| `failed` \| `exhausted` |
| attempts | smallint | |
| next_attempt_at | timestampTz? | null bila penghantaran tamat |
| lease_expires_at | timestampTz? | |
| response_status | smallint? | |
| response_excerpt | text? | kilobait pertama jawapan |
| error | string? | `timeout` \| `connection_failed` \| `tls_error` \| `dns_error` \| `blocked_address` \| `endpoint_paused` \| `endpoint_disabled` |
| duration_ms | int? | |
| last_attempt_at, completed_at | timestampTz? | |

Indeks: (`webhook_endpoint_id`, `created_at`) · (`status`, `next_attempt_at`) · (`team_id`, `event_id`) · (`created_at`).

#### OAuth (Passport) — jadual package
`oauth_clients` (PK uuid), `oauth_auth_codes`, `oauth_access_tokens`, `oauth_refresh_tokens`, `oauth_device_codes` (PK `char(80)`; `user_id bigint`). Dipakai MCP. Skema ikut package, **tiada lajur tambahan**: workspace yang dipilih di skrin izin dibawa sebagai skop `ws:{id}` pada token, bukan lajur `workspace_id`. Token tamat/dibatalkan dibuang `passport:purge` (harian 03:10).

### 3.10 Pelan & billing

#### `plans`
Pelan ditakrif dalam DB, diurus dari `/admin`. `PlanSeeder` menyemai Free, Pro dan Team (angka placeholder).

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| key | string U | |
| name | string | |
| description | text? | |
| tier | smallint | susunan naik/turun taraf |
| status | string | `active` \| `legacy` \| `archived` |
| is_public | boolean | dipapar di page harga |
| is_default | boolean | pelan yang diberi kepada workspace baru. Paling banyak satu (indeks unik separa) |
| trial_days | smallint | |
| entitlements | jsonb | had: `channels.max`, `members.max`, `posts.monthly`, `media.storage_gb`, `flows.active`, `api.calls_monthly`, `insights.history_days`; ciri: `inbox.access`, `insights.access`, `api.access`, `mcp.access`; `connectors.allowed` |
| sort | int | |

Indeks: U(`key`) · (`status`, `sort`) · U(`is_default`) WHERE `is_default`.

#### `plan_prices`
Harga per mata wang per selang. Harga lama diarkib, tak diubah.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| plan_id | uuid FK → plans | cascade |
| currency | char(3) | |
| interval | string | `month` \| `year` |
| amount_minor | bigint | |
| tax_inclusive | boolean | |
| stripe_price_id | string? | |
| status | string | `active` \| `archived` |

Indeks: U(`plan_id`, `currency`, `interval`) WHERE `status='active'`.

#### `billing_customers`
Butiran bil workspace + identitinya di setiap gateway. Satu baris per workspace, dicipta kali pertama billing dibuka.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams, U | cascade |
| legal_name | string? | |
| email | string? | email bil |
| address_line1, address_line2, city, state | string? | |
| postcode | string(20)? | |
| country | char(2)? | |
| tax_id | string? | |
| stripe_id | string? U | pelanggan Stripe |
| chip_client_id | string? | |
| chip_token 🔒 | text? | token berulang CHIP untuk kad tersimpan |
| pm_gateway, pm_type, pm_brand | string? | ringkasan kaedah bayar |
| pm_last_four | string(4)? | |
| pm_expires | string(7)? | |
| trial_used_at | timestampTz? | satu workspace dapat satu percubaan sahaja |

Tiada lajur `currency`.

#### `subscriptions`
**Sumber kebenaran** langganan untuk entitlements, neutral gateway. Semua perubahan melalui `App\Billing\Subscriptions`.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | cascade |
| plan_id | uuid FK → plans | restrict |
| plan_price_id | uuid? FK → plan_prices | restrict; null untuk pelan tanpa harga (Free) |
| gateway | string | `stripe` \| `chip` \| `manual`; lalai `manual` |
| gateway_subscription_id | string? | |
| status | string | `trialing` \| `active` \| `past_due` \| `restricted` \| `canceled` \| `expired` |
| trial_ends_at | timestampTz? | |
| current_period_start, current_period_end | timestampTz? | |
| cancel_at_period_end | boolean | |
| canceled_at, ended_at | timestampTz? | |
| grace_ends_at | timestampTz? | |
| dunning_step | smallint | |
| past_due_since | timestampTz? | |
| next_dunning_at | timestampTz? | |
| pending_plan_price_id | uuid? | turun taraf di hujung tempoh; tiada FK |
| coupon_id | uuid? | tiada FK |
| coupon_ends_at | timestampTz? | |
| cancel_reason | string(500)? | |
| trial_reminded_at | timestampTz? | |
| gateway_synced_at | timestampTz? | berita gateway yang lebih lama diabaikan |
| meta | jsonb? | |

Indeks: U(`team_id`) WHERE `status NOT IN ('canceled','expired')` (satu langganan hidup) · (`team_id`) · U(`gateway`, `gateway_subscription_id`) · (`next_dunning_at`) · (`gateway`, `current_period_end`).

#### `invoices`
Invois bernombor. Disimpan untuk cukai walaupun workspace dipadam (`team_id` jadi null).

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint? FK → teams | `SET NULL` |
| subscription_id | uuid? FK → subscriptions | `SET NULL` |
| number | string? U | diberi semasa muktamad (`ZN-2026-000123`) |
| kind | string | `subscription` \| `renewal` \| `proration` \| `manual` |
| status | string | `draft` \| `open` \| `paid` \| `void` \| `uncollectible` \| `refunded` |
| currency | char(3) | |
| subtotal_minor, discount_minor, tax_minor, total_minor | bigint | |
| tax_rate | decimal(5,2) | |
| tax_inclusive | boolean | |
| lines | jsonb | |
| billing_snapshot | jsonb? | butiran penjual dan pembeli pada masa keluar |
| period_start, period_end | timestampTz? | |
| gateway | string | |
| gateway_invoice_id | string? | |
| hosted_url | text? | |
| plan_price_id, coupon_id | uuid? | tiada FK |
| note | string(500)? | |
| issued_at, due_at, paid_at | timestampTz? | |

Indeks: U(`number`) · (`team_id`, `issued_at`) · U(`gateway`, `gateway_invoice_id`). Tiada `pdf_key`: **PDF invois belum dibina**, invois dicetak dari browser.

#### `payments`
Setiap cubaan bayar + bayar balik.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint? FK → teams | `SET NULL` |
| invoice_id | uuid? FK → invoices | `SET NULL` |
| gateway | string | |
| gateway_payment_id | string | kunci idempotensi |
| method | string? | |
| status | string | `pending` \| `succeeded` \| `failed` \| `refunded` \| `partially_refunded` |
| amount_minor | bigint | |
| refunded_minor | bigint | |
| currency | char(3) | |
| failure_code | string? | |
| failure_message | string(500)? | |
| paid_at | timestampTz? | |
| raw | jsonb? | ID lain di gateway; tak pernah butiran kad |

Indeks: U(`gateway`, `gateway_payment_id`) · (`team_id`, `created_at`) · (`invoice_id`) · (`status`).

#### `coupons`

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| code | string(64) U | disimpan huruf besar |
| name | string | |
| percent_off | decimal(5,2)? | tepat satu daripada dua |
| amount_off_minor | bigint? | |
| currency | char(3)? | untuk amaun tetap |
| duration | string | `once` \| `repeating` \| `forever` |
| duration_months | smallint? | |
| max_redemptions | int? | |
| times_redeemed | int | |
| plan_ids | jsonb? | null = semua pelan |
| starts_at, expires_at | timestampTz? | |
| status | string | lalai `active` |

Tiada `stripe_coupon_id`: ID di gateway hidup dalam `billing_gateway_refs`.

#### `coupon_redemptions`
Satu workspace guna satu kupon sekali.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| coupon_id | uuid FK → coupons | cascade |
| team_id | bigint FK → teams | cascade |
| subscription_id | uuid? | tiada FK |
| redeemed_at | timestampTz | |

Indeks: U(`coupon_id`, `team_id`).

#### `billing_sequences`
Pembilang nombor invois: satu per tahun, dikunci semasa nombor seterusnya diambil. `key string PK`, `value bigint`.

#### `billing_checkouts`
Setiap perjalanan ke halaman hos gateway: untuk apa, dan bagaimana ia berakhir.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint FK → teams | cascade |
| user_id | bigint? FK → users | |
| gateway | string | |
| kind | string | `subscribe` \| `change` \| `invoice` \| `payment_method` |
| status | string | `pending` \| `completed` \| `failed` \| `canceled` \| `expired` |
| plan_price_id, coupon_id, invoice_id | uuid? | tiada FK |
| gateway_reference | string? | Stripe: ID Checkout Session. CHIP: ID purchase |
| amount_minor | bigint | |
| currency | char(3) | |
| completed_at | timestampTz? | |

Indeks: U(`gateway`, `gateway_reference`) · (`team_id`, `status`).

#### `billing_events`
Setiap event yang gateway hantar: disimpan dahulu, diproses sekali. Log event gateway di `/admin`.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| gateway | string | |
| event_id | string | |
| type | string | |
| kind | string | |
| status | string | `received` \| `processed` \| `ignored` \| `failed` |
| attempts | smallint | |
| error | string(1000)? | |
| payload | jsonb | |
| occurred_at, processed_at | timestampTz? | |

Indeks: U(`gateway`, `event_id`) · (`status`, `created_at`).

#### `billing_gateway_refs`
Benda yang Zenister cipta di gateway untuk mencerminkan rekodnya sendiri (harga, kupon, kadar cukai Stripe). Disimpan per mod, sebab ID ujian dan live objek berbeza.

`id bigint PK`, `gateway`, `mode`, `kind`, `local_key`, `remote_id`. Indeks: U(`gateway`, `mode`, `kind`, `local_key`) · (`gateway`, `mode`, `kind`, `remote_id`).

#### `usage_counters`
Meter had jenis **aliran**. Had jenis stok (channel, ahli, flow, storan) dikira terus dari jadual masing-masing.

| Lajur | Jenis | Nota |
|---|---|---|
| team_id | bigint FK → teams | PK (`team_id`, `metric`, `period_start`); cascade |
| metric | string | `posts.monthly` \| `api.calls_monthly` |
| period_start | date | hari pertama bulan kalendar dalam **timezone app** (`config('app.timezone')`, `UsageMeter::periodStart()`), bukan timezone workspace |
| used | bigint | dinaik/diturun secara atomik oleh `App\Entitlements\UsageMeter` |
| notified_80_at | timestampTz? | lajur wujud; tiada kod yang menulis atau membacanya |
| updated_at | timestampTz? | tiada `created_at` |

#### Cashier (Stripe) — **tidak dipasang**
`laravel/cashier` tiada dalam `composer.json`; tiada jadual `stripe_subscriptions`. `StripeGateway` memanggil API Stripe terus dan menulis ke jadual di atas.

### 3.11 Platform: notifikasi, audit, flag, pengumuman

#### `notifications`
Notifikasi dalam app, bentuk bawaan Laravel (tiada `team_id`).

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| type | string | kelas notifikasi |
| notifiable_type, notifiable_id | string, bigint | pengguna (morph, diindeks) |
| data | text | |
| read_at | timestamp? | |

#### `audit_logs`
Audit workspace **dan** audit superadmin. Tambah sahaja; tiada `updated_at`. **Tiada FK dengan sengaja** (entri mesti hidup lebih lama dari pengguna/workspace/rekodnya). Tidak ber-partition.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| team_id | bigint? | null = tindakan aras platform |
| actor_type | string(20) | `user` \| `admin` \| `system` (`App\Audit\AuditActor`) |
| actor_id | bigint? | |
| impersonator_id | bigint? | lajur wujud; penyamaran admin **belum dibina** |
| action | string(100) | `admin.user.suspended`, `workspace.member.invited`, `auth.login`, … |
| subject_type | string(50)? | |
| subject_id | string(100)? | |
| summary | text? | |
| changes | json? | nama medan yang berubah; nilai rahsia tak pernah direkod |
| ip | string(45)? | |
| user_agent | text? | |
| request_id | string(100)? | |
| created_at | timestamp | diindeks |

Indeks: (`created_at`) · (`team_id`, `created_at`) · (`subject_type`, `subject_id`, `created_at`) · (`actor_id`, `created_at`) · (`action`, `created_at`).

#### `feature_flags`, `announcements` — **belum dibina**
Tiada migration, model atau skrin admin.

#### `email_suppressions`
Senarai sekat dalaman dari webhook Sendscape (bounce/complaint) atau admin.

| Lajur | Jenis | Nota |
|---|---|---|
| id | uuid PK | |
| email | string U | disimpan huruf kecil oleh model |
| reason | string | `hard_bounce` \| `complaint` \| `manual` |
| source | string | `sendscape` \| `admin` |
| detail | json? | |
| created_at | timestampTz? | tiada `updated_at` |
| expires_at | timestampTz? | |

### 3.12 Jadual framework (tak dikira)

`migrations`, `password_reset_tokens`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`. Jadual ni sentiasa dicipta. Sama ada ia dipakai bergantung pada pemacu: `.env.example` (dev) guna pemacu `database` untuk sesi, cache dan queue; `docker-compose.yml` menetapkan `redis` untuk ketiga-tiganya. Pulse tidak dipasang.

---

## 4. Partition

**Belum dibina.** Tiada jadual ber-partition: semua jadual di §3 ialah jadual biasa pada Postgres dan SQLite (ujian). Arahan `zen:partitions:ensure` dan `zen:health:check` tak wujud. Migration Inbox dan Insights mencatat sebabnya: ujian berjalan di SQLite, dan kunci utama jadual harian dah bermula dengan pemilik dan berakhir dengan hari, jadi bacaan julat kekal imbasan indeks dan partition boleh ditambah kemudian tanpa mengubah query.

Rancangan asal (kekal sebagai rujukan bila isipadu memerlukannya): partition `RANGE` bulanan untuk `inbox_messages` (`sent_at`), `channel_metrics_daily` dan `post_metrics_daily` (`day`), `webhook_deliveries` dan `audit_logs` (`created_at`), dengan PK yang mengandungi kunci partition. `post_targets`, `flow_runs`, `publish_attempts`, `publish_steps` dan `batch_rows` dirancang kekal tanpa partition.

---

## 5. Pengekalan

Hanya baris bertanda "dikuatkuasakan" ada kod di belakangnya. Bilangan hari untuk `retention:prune` ada dalam `config/retention.php` (boleh ditimpa dengan `RETENTION_*_DAYS`; kosong = simpan selamanya). Selebihnya **belum dibina**: data kekal selama-lamanya sehingga arahan ditulis.

| Jadual | Pengekalan | Cara | Keadaan |
|---|---|---|---|
| `flow_runs` | 90 hari selepas selesai (`succeeded`/`failed`/`skipped`); run `waiting` tak disentuh | `flows:run` (tiap minit, 5,000 baris sekali), `RunFlows::KEEP_DAYS` | dikuatkuasakan |
| `webhook_deliveries` | 30 hari (`webhooks.retention_days`; sama dengan tetingkap hantar semula) | `webhooks:work` (tiap minit) | dikuatkuasakan |
| `channel_metrics_daily`, `post_metrics_daily` | sejarah terpanjang yang mana-mana pelan/override benarkan (`insights.history_days`) + 30 hari margin; tiada apa dibuang kalau ada pelan tanpa had | `insights:prune` (harian 04:10) | dikuatkuasakan |
| `api_idempotency_keys` | 24 jam | padam ikut `expires_at`, tiap jam | dikuatkuasakan |
| `media` (upload tak selesai / gagal) | 24 jam (`media.abandon_after`) | `media:prune` (harian 03:30): batal multipart + padam baris | dikuatkuasakan |
| `media` (dipadam pengguna) | fail dibuang dari storan 7 hari selepas `deleted_at` (`media.purge_after`); media yang masih dipakai post dilangkau | `media:prune` | dikuatkuasakan |
| `team_invitations` | dipadam selepas `expires_at` | harian | dikuatkuasakan |
| `oauth_*` | token dan kod yang tamat/dibatalkan | `passport:purge` (harian 03:10) | dikuatkuasakan |
| `channel_credentials` | dipadam bila channel diputus | dalam Action | dikuatkuasakan |
| `invoices`, `payments` | disimpan walaupun workspace dipadam (`team_id` → null) | tak dibuang | dikuatkuasakan (oleh FK) |
| `inbox_threads`, `inbox_messages`, `inbox_notes` | 365 hari tanpa mesej baru dalam perbualan (`retention.inbox_days`); perbualan dipadam bersama mesej dan notanya | `retention:prune` (harian 04:40), seksyen `inbox` | dikuatkuasakan |
| `audit_logs` | 730 hari (`retention.audit_days`). Bila akaun dipadam, entri kekal tetapi tanpa orangnya: `actor_id`, `ip`, `user_agent` dikosongkan dan nama/emel diganti `[deleted user]` (`DeleteAccount`) | `retention:prune`, seksyen `audit` | dikuatkuasakan |
| `publish_attempts` | 180 hari dari `started_at` (`retention.publish_attempts_days`) | `retention:prune`, seksyen `publish-attempts` | dikuatkuasakan |
| `publish_steps` | dirancang 30 hari selepas keadaan akhir | — | belum dibina |
| `batch_imports`, `batch_rows` | 90 hari selepas batch `completed` (`retention.batches_days`); batch dipadam bersama barisnya, post kekal | `retention:prune`, seksyen `batches` | dikuatkuasakan |
| `source_items` | dirancang 12 bulan | — | belum dibina |
| `notifications` | yang dah dibaca: 90 hari selepas `read_at` (`retention.notifications_read_days`); apa-apa pun: 365 hari (`retention.notifications_days`) | `retention:prune`, seksyen `notifications` | dikuatkuasakan |
| `billing_events` | tiada rancangan | — | belum dibina |
| `media_upload_links` | 7 hari selepas tamat atau selesai (`retention.upload_links_days`); fail yang dimuat naik kekal dalam pustaka | `retention:prune`, seksyen `upload-links` | dikuatkuasakan |
| `data_exports` | arkib dibuang dari disk bila `expires_at` lepas (7 hari, `retention.exports.download_days`); baris dipadam 30 hari kemudian (`retention.exports.record_days`) | `retention:prune`, seksyen `exports` | dikuatkuasakan |
| workspace yang dipadam (`teams.deleted_at`) | serta-merta tak boleh dicapai; semua datanya dipadam oleh job `PurgeWorkspace` (token platform dibatalkan, fail media dibuang, baris dipadam), kemudian baris `teams` dipadam keras. `invoices`/`payments` kekal (`team_id` → null) | `DeleteTeam` + job; `workspaces:purge-deleted` (tiap jam) mengulang job yang hilang | dikuatkuasakan |
| `posts` (soft-deleted) | dirancang 30 hari, kemudian padam keras | — | belum dibina |
| `users` (minta padam, PDPA) | dipadam serta-merta bersama data peribadinya (`DeleteAccount`): sesi, passkey, identiti sign-in, token OAuth, notifikasi, jemputan, eksport; workspace milik tunggal dipadam; API key dibatalkan. Tempoh bertenang 30 hari **belum dibina** | Settings → Profile | dikuatkuasakan (tanpa tempoh bertenang) |

---

## 6. Peta liputan

Semakan pantas bahawa setiap kawasan dalam masterplan ada rumah:

| Kawasan | Jadual |
|---|---|
| Akaun & login | `users`, `social_identities`, `passkeys`, `user_onboardings`, `sessions`, `password_reset_tokens` |
| Workspace, team, jemputan | `teams`, `team_members`, `team_invitations` |
| Channel + kelayakan | `channels`, `channel_credentials` |
| Set | belum dibina |
| Connector (admin) | `connectors`, `connector_apps` |
| Tetapan sistem | `system_settings` |
| Media | `media`, `media_variants`, `media_upload_links`, `media_upload_link_files` |
| Post & publish | `posts`, `post_media`, `post_targets`, `publish_attempts`, `publish_steps` |
| Slot giliran · siri · batch | `queue_slots` · `post_series` · `batch_imports`, `batch_rows` |
| Inbox | `inbox_threads`, `inbox_messages`, `inbox_notes`, `saved_replies`, `inbox_sync_states` |
| Insights | `channel_metrics_daily`, `post_metrics_daily`, `insights_sync_states` |
| Flows + RSS | `flows`, `flow_runs`, `sources`, `source_items` |
| API | `api_keys`, `api_idempotency_keys` |
| OAuth / MCP | `oauth_*` (Passport) |
| Webhook keluar | `webhook_endpoints`, `webhook_deliveries` |
| Pelan & billing | `plans`, `plan_prices`, `billing_customers`, `subscriptions`, `invoices`, `payments`, `coupons`, `coupon_redemptions`, `billing_sequences`, `billing_checkouts`, `billing_events`, `billing_gateway_refs`, `usage_counters` |
| Notifikasi · audit | `notifications` · `audit_logs` |
| Flag · pengumuman | belum dibina |
| Email | `email_suppressions` |

## Calon gabung kalau nak lebih kurus

Tak dibuat sekarang sebab setiap satu ada sebab:

| Gabung | Jadi | Harga yang dibayar |
|---|---|---|
| `media_variants` | `media.variants json` | Kemas kini serentak perlu kemas kini JSON atomik |
| `inbox_notes` | baris `inbox_messages` dengan `direction = 'note'` | Nota dalaman bercampur dengan data platform (tapi padan dengan aliran tunggal API) |
| `inbox_sync_states` + `insights_sync_states` | satu jadual kursor per channel per aliran (reka bentuk asal `channel_sync_states`) | Dua modul berkongsi satu jadual dan satu bentuk status |
| `billing_customers` | lajur pada `teams` | PII bil dan ID gateway dalam jadual yang dibaca setiap permintaan |
| `billing_sequences` | baris dalam `system_settings` | Pembilang yang dikunci `FOR UPDATE` bercampur dengan tetapan tersulit |
