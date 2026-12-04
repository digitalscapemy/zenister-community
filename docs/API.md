# Zenister — Spesifikasi API awam & MCP (v1)

Status: **dilaksana** (dikemas kini 2026-11-25). 80 endpoint + dokumen OpenAPI wujud dalam kod, 39 MCP tool, 21 event webhook dikenali. Senarai tepat apa yang wujud, dan di mana kod menyimpang daripada rancangan asal, ada di **bahagian 4.0**; bahagian lain di bawah masih memuatkan reka bentuk asal dan ditanda "Belum dibina" di tempat yang berkenaan. Rujukan mesin: `docs/openapi.yaml` (OpenAPI 3.1), dihidang di `GET /api/v1/openapi.yaml`.

Sasaran: API yang **kecil dan seragam 100%**. Satu gaya pagination, satu format ralat, satu nama parameter tarikh, satu cara tandatangan webhook. Setiap endpoint dan setiap MCP tool memanggil kelas Action yang sama dengan UI, jadi tiga-tiga permukaan tak boleh berbeza tingkah laku.

Nota bacaan:

- Semua identifier, JSON dan contoh dalam bahasa Inggeris. Prosa dalam BM.
- ID dalam contoh **dipendekkan** supaya mudah dibaca (cth. `post_01jdqk2m8v`). ID sebenar lebih panjang (lihat 1.4).
- "**sahkan semasa bina**" = butiran yang bergantung pada platform atau keputusan teknikal yang belum disahkan. Jangan anggap nilai itu muktamad.
- Had platform (panjang teks, saiz media, bilangan media) **tidak ditulis dalam dokumen ini**. Ia datang dari manifest connector dan dibaca masa nyata melalui `GET /channels/{channel_id}/options`.

---

## 1. Peraturan reka bentuk

Dinyatakan sekali di sini, dipakai di semua endpoint tanpa pengecualian.

### 1.1 Asas

| Perkara            | Peraturan                                                                                                                                      |
| ------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------- |
| Base URL           | `https://api.zenister.ai/v1`                                                                                                                   |
| Format             | JSON UTF-8 untuk request dan respons. Satu-satunya pengecualian: `GET /insights/export` pulangkan `text/csv`                                   |
| Nama medan         | `snake_case` di mana-mana: body, query, path, respons, webhook, MCP                                                                            |
| Medan kosong       | Sentiasa hadir dengan nilai `null`, tak pernah dibuang dari respons                                                                            |
| Medan tak dikenali | Body atau query yang ada medan tak dikenali **ditolak** dengan `validation_failed` (kod medan `unknown_field`). Tiada typo yang ditelan senyap |
| Enum               | `lower_snake_case`. Nilai baru boleh ditambah bila-bila; client mesti tahan nilai yang dia tak kenal                                           |
| Kod status         | `200` baca/kemas kini/tindakan, `201` cipta, `204` padam. Tiada `202` atau `207`; kerja async diwakili medan `status` pada objek               |
| Kaedah             | `GET` baca, `POST` cipta atau tindakan, `PATCH` kemas kini separa, `PUT` ganti keseluruhan (hanya queue slots), `DELETE` padam                 |
| Request ID         | Setiap respons ada header `Request-Id: req_…`. Ralat ulang nilai yang sama dalam `request_id`                                                  |
| OpenAPI            | `GET /api/v1/openapi.yaml` (awam, tanpa key): fail `docs/openapi.yaml`, OpenAPI 3.1. Ujian `tests/Feature/Api/OpenApiTest.php` gagal kalau ada route yang tiada dalam dokumen, atau sebaliknya |

### 1.2 Pengesahan & API key

Hantar `Authorization: Bearer <credential>`. Dua jenis credential:

| Jenis              | Bentuk                         | Kegunaan                                                                                              |
| ------------------ | ------------------------------ | ----------------------------------------------------------------------------------------------------- |
| API key            | `zen_live_…` atau `zen_test_…` | Server-ke-server. Dicipta di Developer → API keys. Nilai penuh ditunjuk sekali sahaja; DB simpan hash |
| OAuth access token | token Passport                 | MCP dan app pihak ketiga (lihat bahagian 6)                                                           |

- `zen_live_…` bertindak ke atas data sebenar dan betul-betul terbit ke platform.
- `zen_test_…` ialah mod ujian. **Hanya post dan media ada salinan ujian**: post yang dicipta bawa `livemode: false`, hanya nampak kepada test key, publishing-nya **disimulasi** dan tak pernah sampai ke platform, tak dikira dalam had pelan, dan tak menghantar webhook. Semua benda lain adalah sebenar, jadi test key boleh **membacanya** tetapi tak boleh mengubahnya: channel (pause/resume/check), queue slots, series (termasuk `repeat` pada `POST /posts`), batch, inbox (balas, nota, assign, status, saved replies), flows dan sources, serta endpoint webhook. Cubaan itu dijawab `403 live_key_required`. Test key tak pernah menyebabkan panggilan ke platform, balasan kepada orang sebenar, atau panggilan ke URL webhook.
- Post ujian dengan `schedule.mode: "queue"` dijadualkan pada masa slot kosong seterusnya **tanpa mengambil slot itu**, supaya queue sebenar tak terjejas.
- Key boleh ada tarikh luput dan boleh dihadkan kepada Set tertentu. Channel di luar Set yang dibenarkan nampak sebagai tak wujud (`resource_not_found`).
- Pengurusan key (cipta, tarik balik) dibuat dalam app sahaja, bukan melalui API. Ini sengaja: key tak boleh mencipta key.

### 1.3 Scope

Setiap key bawa senarai scope. Setiap endpoint perlukan tepat satu scope. Tak cukup scope → `403 insufficient_scope` dengan medan `required_scope`.

| Scope            | Benarkan                                               |
| ---------------- | ------------------------------------------------------ |
| `workspace:read` | Baca workspace, penggunaan dan kelayakan pelan         |
| `members:read`   | Baca ahli dan jemputan                                 |
| `members:write`  | Hantar dan batal jemputan, tukar peranan, buang ahli   |
| `channels:read`  | Baca channel, kesihatan, options, queue slots          |
| `channels:write` | Cipta connect link, jeda, putuskan channel, queue slots |
| `media:read`     | Baca media dan upload link                             |
| `media:write`    | Muat naik media, cipta upload link                     |
| `posts:read`     | Baca post, post target, batch, series                  |
| `posts:write`    | Cipta, ubah, padam, terbit, cuba semula; batch; series |
| `inbox:read`     | Baca thread, mesej, saved replies                      |
| `inbox:write`    | Balas, assign, status, snooze, nota, saved replies     |
| `insights:read`  | Baca dan eksport insights                              |
| `flows:read`     | Baca flow, run dan source                              |
| `flows:write`    | Cipta, ubah, padam, hidup/matikan flow; urus source    |
| `webhooks:read`  | Baca endpoint webhook dan log penghantaran             |
| `webhooks:write` | Cipta, ubah, padam, uji, hantar semula                 |

Kebenaran berkesan = scope yang diberi **silang** peranan ahli (Owner, Admin, Editor, Contributor, Viewer), untuk OAuth token **dan** untuk API key (keputusan #5): API key bertindak sebagai ahli yang menciptanya dan tak boleh buat lebih daripada peranan ahli itu hari ini. Contoh: Contributor dengan `posts:write` boleh simpan draft tapi dapat `403 role_forbidden` (dengan `required_role`) bila cuba jadual atau terbit; Editor dengan `webhooks:write` tetap ditolak kerana hanya Admin dan Owner mengurus webhook. Kalau ahli itu keluar dari workspace, key-nya ditolak.

Semua scope di atas boleh diletak pada key. Peranan minimum bagi setiap tulisan: jemputan, tukar peranan dan buang ahli Admin; putuskan channel dan connect link Admin; upload link Contributor; queue slots Editor; series dan jadual batch Editor; batch (tulis baris) Contributor; balas inbox dan saved replies Editor, nota dan "ambil untuk diri sendiri" Contributor; flows dan sources Editor; webhooks Admin; eksport insights Editor.

Scope juga tertakluk kepada pelan: Inbox, Insights, API dan MCP ialah kelayakan pelan. Tiada akses → `402 feature_not_in_plan`. Setiap jawapan penolakan pelan (`feature_not_in_plan`, `plan_limit_reached`, `api_quota_exceeded`) membawa `upgrade_url`: halaman Plan & billing workspace itu.

### 1.4 Resolusi workspace & ID

- **Satu credential = satu workspace.** Tiada ID workspace dalam path atau header. API key lahir dalam satu workspace; OAuth token diikat pada workspace yang dipilih di skrin izin. Agensi yang urus banyak workspace guna satu key per workspace.
- `GET /workspace` sentiasa beritahu workspace mana yang sedang dipakai.
- ID awam = prefiks + UUIDv7 (dikod base32 huruf kecil, 26 aksara; pengekodan tepat: sahkan semasa bina). ID tak pernah berubah, termasuk selepas channel disambung semula. Anggap ID sebagai string legap; jangan urai.

| Prefiks | Objek             | Prefiks | Objek                |
| ------- | ----------------- | ------- | -------------------- |
| `ws_`   | Workspace         | `ser_`  | Series (repeat)      |
| `mem_`  | Member            | `thr_`  | Thread inbox         |
| `inv_`  | Invite            | `msg_`  | Mesej / nota inbox   |
| `key_`  | API key           | `rep_`  | Saved reply          |
| `ch_`   | Channel           | `flow_` | Flow                 |
| `cl_`   | Connect link      | `run_`  | Flow run             |
| `med_`  | Media             | `src_`  | Source (RSS)         |
| `upl_`  | Media upload link | `wh_`   | Endpoint webhook     |
| `post_` | Post              | `dlv_`  | Penghantaran webhook |
| `pt_`   | Post target       | `evt_`  | Event webhook        |
| `bat_`  | Batch             | `req_`  | Request ID           |

### 1.5 Masa & timezone

- Semua cap masa dalam respons: ISO-8601 UTC, saat penuh, berakhir `Z` (cth. `2026-12-01T01:00:00Z`). Nama medan berakhir `_at`.
- Cap masa dalam request **mesti** ada `Z` atau offset (`2026-12-01T09:00:00+08:00`). Masa tanpa zon ditolak dengan kod medan `invalid_timestamp`. Tiada tekaan zon, jadi tiada kejutan DST.
- Workspace ada satu medan `timezone` (nama IANA, cth. `Asia/Kuala_Lumpur`). Ia dipakai untuk semua benda "waktu dinding": queue slots, series, sempadan hari dalam insights, masa terbaik. Respons yang bergantung padanya sertakan medan `timezone` supaya client tak perlu panggilan kedua.
- Masa lampau untuk jadual ditolak (`in_the_past`), bukan diterbit serta-merta secara senyap. Nak terbit sekarang, guna `schedule.mode: "now"`.

### 1.6 Pagination (satu gaya sahaja)

Semua endpoint senarai guna cursor:

| Parameter | Nilai                                                                             |
| --------- | --------------------------------------------------------------------------------- |
| `limit`   | 1–100, lalai 25. Di luar julat ditolak (`validation_failed`), tak dipotong senyap |
| `cursor`  | Nilai `next_cursor` dari halaman sebelum. Legap; hantar balik tanpa ubah          |

Bentuk respons sentiasa sama:

```json
{
    "data": [{ "id": "post_01jdqk2m8v" }],
    "next_cursor": "eyJpZCI6InBvc3RfMDFqZHFrMm04diJ9"
}
```

`next_cursor: null` bermaksud habis. Tiada `total`, tiada `page`, tiada `offset`. Cursor sah selama 24 jam dan terikat pada penapis dan `sort` yang sama; kalau tak padan → `400 invalid_cursor`.

### 1.7 Penapis, carian & susunan

| Konvensyen        | Peraturan                                                                                                                                                                    |
| ----------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Penapis           | Nama parameter = nama medan: `status`, `channel_id`, `platform`, `set`, `kind`. Beberapa nilai dipisah koma (`status=failed,partial`) = ATAU                                 |
| Julat masa        | Sentiasa `from` dan `to` (cap masa ISO, selang separuh terbuka `[from, to)`). Tiada nama lain. Medan yang ditapis dinyatakan pada setiap endpoint                            |
| Sync berperingkat | `updated_since` (cap masa) pada senarai posts, post targets dan threads                                                                                                      |
| Carian teks       | `q`                                                                                                                                                                          |
| Susunan           | Satu parameter `sort`; awalan `-` untuk menurun (`sort=-scheduled_at`). Nilai dibenarkan dan lalai disenarai pada setiap endpoint. ID jadi pemecah seri supaya cursor stabil |

### 1.8 Idempotency

- Header `Idempotency-Key` diterima pada **setiap** `POST`. Nilai pilihan client (UUID disyorkan), maksimum 255 aksara.
- Skop: workspace + kaedah + path. Disimpan 24 jam.
- Key sama + body sama → respons asal dimain semula (status asal) dengan header `Idempotent-Replayed: true`.
- Key sama + body berbeza → `409 idempotency_key_reused`. Peraturan ini sama untuk semua endpoint, termasuk `POST /posts`.
- Request pertama masih berjalan → `409 idempotency_in_progress` dengan `Retry-After`.
- Hanya respons `2xx` disimpan. Ralat melepaskan key, jadi cubaan semula betul-betul dijalankan.
- `PATCH`, `PUT`, `DELETE` memang idempoten; header diabaikan.
- Tiada dedup tersembunyi ikut kandungan. Post dengan teks serupa ke channel sama dalam masa singkat hanya dapat amaran preflight `duplicate_content`.

### 1.9 Had kadar

Had dimiliki workspace, dikongsi semua credential. Had seminit ikut berapa channel yang workspace sambung (`config/api.php` `rate_tiers`), dan window-nya bergerak (sliding).

| Channel disambung | `standard`          |
| ----------------- | ------------------- |
| 0 – 2             | 60 request / minit  |
| 3 – 2,000         | 600 request / minit |
| 2,001 ke atas     | 1,200 request / minit |

| Baldi          | Had                                                  | Meliputi                                      |
| -------------- | ---------------------------------------------------- | --------------------------------------------- |
| `standard`     | ikut tier di atas                                    | Semua endpoint                                |
| `heavy`        | max(6, tier / 60) request / **saat**                 | `/insights/*`, `GET /batches/{batch_id}/rows` |
| `batch_create` | 10 request / minit                                   | `POST /batches`                               |
| Kuota bulanan  | tiada pada mana-mana pelan (`api_calls_per_month` null; admin boleh set sebagai fair-use) | Semua panggilan API dan MCP |

`/mcp` guna tier yang sama, sebagai baldi berasingan yang dikongsi semua orang yang sambung ke workspace itu. `API_RATE_LIMIT_STANDARD`, `API_RATE_LIMIT_HEAVY` dan `MCP_RATE_LIMIT` menetapkan satu nombor untuk semua workspace (ganti tier).

Header pada **setiap** respons (untuk baldi yang paling hampir habis):

| Header                | Maksud                                                                |
| --------------------- | --------------------------------------------------------------------- |
| `RateLimit-Limit`     | Had baldi                                                             |
| `RateLimit-Remaining` | Baki dalam tetingkap semasa                                           |
| `RateLimit-Reset`     | Saat sehingga baldi diisi semula                                      |
| `Retry-After`         | Hanya pada `429` dan `409 idempotency_in_progress`: saat untuk tunggu |

Lebih had → `429 rate_limited` (medan `bucket`). Habis kuota bulanan → `429 api_quota_exceeded`. Kedua-duanya selamat diulang selepas menunggu.

Had penerbitan per channel (had harian platform, had kadar connector) **bukan** ralat HTTP. Post tetap diterima; target ditahan dan diterbit bila ada ruang, atau preflight beri amaran `daily_limit_would_exceed`.

### 1.10 Format ralat

Semua ralat `4xx`/`5xx` ialah `application/problem+json` (RFC 9457) dan **sentiasa** ada `code`.

```json
{
    "type": "https://zenister.ai/problems/validation_failed",
    "title": "Validation failed",
    "status": 422,
    "detail": "2 fields are invalid.",
    "instance": "urn:zenister:request:req_01jdqm4n7p",
    "code": "validation_failed",
    "request_id": "req_01jdqm4n7p",
    "errors": [
        {
            "field": "targets[0].channel_id",
            "code": "unknown_reference",
            "message": "Channel does not exist in this workspace."
        },
        {
            "field": "schedule.at",
            "code": "in_the_past",
            "message": "Must be in the future."
        }
    ]
}
```

| Medan                    | Stabil? | Maksud                                                                                        |
| ------------------------ | ------- | --------------------------------------------------------------------------------------------- |
| `type`                   | Ya      | URI unik bagi `code`; juga pautan ke docs                                                     |
| `title`, `detail`        | Tidak   | Teks untuk manusia. Boleh berubah ayat; jangan buat logik atasnya                             |
| `status`                 | Ya      | Sama dengan kod HTTP                                                                          |
| `code`                   | Ya      | Pengecam mesin, `lower_snake_case`. Buang atau tukar nama = perubahan pecah                   |
| `request_id`, `instance` | Ya      | Untuk sokongan dan log                                                                        |
| `errors[]`               | Ya      | Hanya pada `validation_failed`: `field` (laluan bertitik), `code`, `message`                  |
| Medan tambahan           | Ya      | Ikut `code`, disenarai dalam katalog (cth. `required_scope`, `limit`, `issues`, `candidates`) |

---

## 2. Katalog kod ralat

Semua kod `lower_snake_case`. Tiada kod huruf besar, tiada dua ejaan untuk benda sama. Katalog ini lengkap untuk v1; kod baru dicatat dalam changelog.

### 2.1 Ralat HTTP

| `code`                       | HTTP | Bila                                                                                  | Medan tambahan                                                 | Ulang?                       |
| ---------------------------- | ---- | ------------------------------------------------------------------------------------- | -------------------------------------------------------------- | ---------------------------- |
| `invalid_json`               | 400  | Body bukan JSON sah                                                                   | —                                                              | Tidak                        |
| `invalid_cursor`             | 400  | Cursor rosak, luput, atau penapis/sort berubah                                        | —                                                              | Tidak; mula semula           |
| `missing_credentials`        | 401  | Tiada header `Authorization`                                                          | —                                                              | Tidak                        |
| `invalid_credentials`        | 401  | Key/token tak dikenali atau ditarik balik                                             | —                                                              | Tidak                        |
| `credentials_expired`        | 401  | Key atau token dah luput                                                              | `expired_at`                                                   | Tidak; perbaharui            |
| `plan_limit_reached`         | 402  | Had pelan dicapai (channel, ahli, post sebulan, storan, flow aktif)                   | `limit`, `used`, `allowed`, `upgrade_url`                      | Tidak                        |
| `feature_not_in_plan`        | 402  | Pelan tiada akses Inbox / Insights / API / MCP, atau connector tak ditawar pada pelan | `feature`, `upgrade_url`                                       | Tidak                        |
| `subscription_inactive`      | 402  | Langganan tamat atau lepas tempoh tangguh; hanya bacaan dibenarkan                    | `billing_url`                                                  | Tidak                        |
| `insufficient_scope`         | 403  | Credential tiada scope yang perlu                                                     | `required_scope`                                               | Tidak                        |
| `role_forbidden`             | 403  | Peranan ahli (OAuth) tak benarkan tindakan                                            | `required_role`                                                | Tidak                        |
| `resource_not_found`         | 404  | ID dalam path tak wujud, dah dipadam, atau di luar Set credential                     | `resource`, `id`                                               | Tidak                        |
| `route_not_found`            | 404  | Path tak wujud                                                                        | —                                                              | Tidak                        |
| `method_not_allowed`         | 405  | Kaedah salah untuk path                                                               | `allowed_methods`                                              | Tidak                        |
| `idempotency_key_reused`     | 409  | `Idempotency-Key` sama, body berbeza                                                  | —                                                              | Tidak                        |
| `idempotency_in_progress`    | 409  | Request asal dengan key itu belum siap                                                | —                                                              | Ya, selepas `Retry-After`    |
| `invalid_state`              | 409  | Objek bukan dalam status yang benarkan tindakan                                       | `current_status`, `allowed_statuses`                           | Tidak                        |
| `already_exists`             | 409  | Objek unik dah ada (jemputan email sama, URL webhook sama, URL source sama)           | `existing_id`                                                  | Tidak                        |
| `resource_in_use`            | 409  | Tak boleh padam kerana masih dirujuk                                                  | `used_by[]`                                                    | Tidak                        |
| `channel_reconnect_required` | 409  | Tindakan perlukan channel sihat, tapi channel perlu disambung semula                  | `channel_id`, `reconnect_url`                                  | Selepas sambung semula       |
| `no_queue_slots`             | 409  | `schedule.mode: "queue"` tapi channel tiada slot                                      | `channel_ids[]`                                                | Tidak                        |
| `payload_too_large`          | 413  | Body lebih 1 MB (10 MB untuk `POST /batches`), atau saiz fail melebihi had            | `max_bytes`                                                    | Tidak                        |
| `unsupported_media_type`     | 415  | `Content-Type` bukan `application/json`                                               | —                                                              | Tidak                        |
| `validation_failed`          | 422  | Bentuk atau nilai request salah                                                       | `errors[]`                                                     | Tidak                        |
| `preflight_failed`           | 422  | Bentuk betul, tapi kandungan tak lulus manifest sekurang-kurangnya satu channel       | `issues[]` (lihat 2.3)                                         | Tidak; betulkan              |
| `capability_not_supported`   | 422  | Platform tak sokong tindakan itu (cth. balas mention)                                 | `platform`, `capability`                                       | Tidak                        |
| `media_not_ready`            | 422  | Media masih `awaiting_upload` / `processing`, atau `failed`                           | `media_id`, `media_status`                                     | Ya, bila `ready`             |
| `reply_window_closed`        | 422  | Tetingkap balas platform dah tutup (cth. DM)                                          | `closed_at`                                                    | Tidak                        |
| `ambiguous_channel`          | 422  | MCP sahaja: pemilih channel padan lebih daripada satu                                 | `candidates[]`                                                 | Ya, dengan `channel_id`      |
| `channel_not_found`          | 422  | MCP sahaja: pemilih channel tak padan apa-apa                                         | `available[]`                                                  | Tidak                        |
| `live_key_required`          | 403  | Test key cuba mengubah sesuatu yang tiada salinan ujian (lihat 1.2)                   | —                                                              | Tidak; guna live key         |
| `rate_limited`               | 429  | Had kadar workspace                                                                   | `bucket`                                                       | Ya, selepas `Retry-After`    |
| `api_quota_exceeded`         | 429  | Kuota panggilan bulanan pelan habis                                                   | `resets_at`, `upgrade_url`                                     | Selepas `resets_at`          |
| `internal_error`             | 500  | Ralat di pihak Zenister                                                               | —                                                              | Ya, dengan `Idempotency-Key` |
| `platform_error`             | 502  | Panggilan segerak ke platform gagal (cth. muat options)                               | `platform`, `error_class`, `platform_code`, `platform_message` | Ikut `error_class`           |
| `service_unavailable`        | 503  | Zenister sedang diselenggara atau terlebih beban                                      | —                                                              | Ya, selepas `Retry-After`    |
| `connector_disabled`         | 503  | Connector atau keupayaannya dimatikan oleh superadmin                                 | `platform`, `capability`                                       | Kemudian                     |

### 2.2 Kod medan (`errors[].code`)

`required`, `invalid_type`, `invalid_format`, `invalid_value`, `invalid_timestamp`, `in_the_past`, `too_short`, `too_long`, `too_many`, `unknown_field`, `unknown_reference`, `mutually_exclusive`.

### 2.3 Kod preflight (`issues[].code`)

Dipulangkan oleh `POST /posts/validate`, dan dalam `preflight_failed`. Setiap isu: `target_index`, `channel_id`, `severity` (`error` / `warning`), `code`, `field`, `message`, dan `limit` + `actual` bila berkaitan.

| Kod                               | Lalai   | Maksud                                                |
| --------------------------------- | ------- | ----------------------------------------------------- |
| `text_required`                   | error   | Platform perlukan teks                                |
| `text_too_long`                   | error   | Teks melebihi had manifest                            |
| `media_required`                  | error   | Platform/format perlukan media                        |
| `too_many_media`                  | error   | Bilangan media melebihi had                           |
| `media_type_not_supported`        | error   | Jenis fail tak diterima untuk format itu              |
| `mixed_media_not_supported`       | error   | Campuran imej + video tak dibenarkan                  |
| `media_too_large`                 | error   | Saiz fail melebihi had platform                       |
| `media_duration_out_of_range`     | error   | Tempoh video di luar julat                            |
| `media_aspect_ratio_out_of_range` | error   | Nisbah bidang di luar julat                           |
| `media_not_ready`                 | error   | Media belum `ready`                                   |
| `option_required`                 | error   | Option wajib tiada (cth. `board_id`, `title`)         |
| `option_invalid`                  | error   | Nilai option tak sah untuk channel ini                |
| `channel_reconnect_required`      | error   | Channel perlu disambung semula                        |
| `connector_disabled`              | error   | Connector dimatikan                                   |
| `no_queue_slots`                  | error   | Mod queue tapi tiada slot                             |
| `scheduled_in_past`               | error   | Masa target dah lepas                                 |
| `daily_limit_would_exceed`        | warning | Akan melepasi had harian channel; target akan ditahan |
| `duplicate_content`               | warning | Kandungan serupa ke channel sama dalam 24 jam         |
| `option_ignored`                  | warning | Option tak dipakai untuk format yang dipilih          |

### 2.4 Kod ralat terbit (`PostTarget.error.code`)

Ralat masa terbit bukan ralat HTTP; ia hidup pada post target. Setiap kod tergolong dalam tepat satu kelas (lihat 3.5).

| Kelas                | Kod                                                                                                                                                               |
| -------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `retry`              | `platform_unavailable`, `platform_rate_limited`, `network_timeout`, `media_processing_timeout`, `daily_limit_reached`, `internal_error`, `unknown_platform_error` |
| `reconnect_required` | `token_expired`, `token_revoked`, `permission_missing`, `channel_disconnected`                                                                                    |
| `user_error`         | `content_rejected`, `media_rejected`, `duplicate_content`, `destination_not_found`, `account_restricted`, `feature_not_available`                                 |

---

## 3. Objek Post dan PostTarget

Satu **Post** = satu kandungan. Ia ada satu **PostTarget** bagi setiap channel yang dituju. Target boleh override teks, media dan masa, dan bawa `options` khas platform. Status post dikira dari status target.

### 3.1 Post

```json
{
    "id": "post_01jdqk2m8v",
    "status": "scheduled",
    "text": "Menu baharu minggu ini. Jumpa di kedai!",
    "media": [
        { "media_id": "med_01jdqh7t3c", "alt_text": "Latte ais atas meja kayu" }
    ],
    "schedule": { "mode": "at", "at": "2026-12-01T01:00:00Z" },
    "scheduled_at": "2026-12-01T01:00:00Z",
    "published_at": null,
    "targets": [
        {
            "id": "pt_01jdqk2m9a",
            "channel_id": "ch_01jdq3f8ig",
            "platform": "instagram",
            "status": "scheduled"
        }
    ],
    "series_id": null,
    "batch_id": null,
    "source": "api",
    "created_by": {
        "type": "api_key",
        "id": "key_01jdq9x2ab",
        "name": "Server produksi"
    },
    "metadata": { "campaign": "dec-menu" },
    "livemode": true,
    "created_at": "2026-11-25T08:14:02Z",
    "updated_at": "2026-11-25T08:14:02Z"
}
```

(`targets` di atas dipendekkan; bentuk penuh di 3.2.)

| Medan                      | Jenis             | Nota                                                                                                         |
| -------------------------- | ----------------- | ------------------------------------------------------------------------------------------------------------ |
| `id`                       | string            | `post_…`                                                                                                     |
| `status`                   | enum              | Lihat 3.3. Baca sahaja                                                                                       |
| `text`                     | string \| null    | Kapsyen asas untuk semua target yang tiada override                                                          |
| `media`                    | array             | `{ media_id, alt_text }`. Asas untuk semua target. Susunan = susunan carousel                                |
| `schedule`                 | object            | `mode`: `draft` \| `now` \| `at` \| `queue`. `at` wajib bila mode `at`, `null` selainnya                     |
| `scheduled_at`             | timestamp \| null | Masa target terawal. Baca sahaja; `null` untuk draft                                                         |
| `published_at`             | timestamp \| null | Masa target pertama terbit                                                                                   |
| `targets`                  | array PostTarget  | Sekurang-kurangnya satu, kecuali draft                                                                       |
| `series_id`                | string \| null    | Diisi kalau post ini dijana oleh series                                                                      |
| `batch_id`                 | string \| null    | Diisi kalau dicipta oleh batch                                                                               |
| `source`                   | enum              | `app`, `api`, `mcp`, `batch`, `flow`, `series`                                                               |
| `created_by`               | object            | `type`: `member` \| `api_key` \| `oauth_client` \| `flow` \| `series`                                        |
| `metadata`                 | object            | Sehingga 20 kunci string → string (maks 500 aksara). Dipulangkan dalam bacaan dan webhook. Tak boleh ditapis |
| `livemode`                 | boolean           | `false` untuk objek test key                                                                                 |
| `created_at`, `updated_at` | timestamp         | `updated_at` bergerak bila post atau mana-mana targetnya berubah                                             |

### 3.2 PostTarget

```json
{
    "id": "pt_01jdqk2m9a",
    "post_id": "post_01jdqk2m8v",
    "channel_id": "ch_01jdq3f8ig",
    "platform": "instagram",
    "status": "published",
    "text": null,
    "media": null,
    "scheduled_at": "2026-12-01T01:00:00Z",
    "published_at": "2026-12-01T01:00:07Z",
    "options": { "format": "reel", "share_to_feed": true },
    "platform_post_id": "18043219876543210",
    "permalink": "https://www.instagram.com/reel/DCxyz123/",
    "attempts": 1,
    "next_attempt_at": null,
    "error": null,
    "created_at": "2026-11-25T08:14:02Z",
    "updated_at": "2026-12-01T01:00:07Z"
}
```

| Medan                   | Jenis             | Nota                                                                                                                                                               |
| ----------------------- | ----------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `id`                    | string            | `pt_…`                                                                                                                                                             |
| `post_id`, `channel_id` | string            |                                                                                                                                                                    |
| `platform`              | enum              | `facebook`, `instagram`, `threads`, `tiktok`, `x`, `bluesky`, `mastodon`, `telegram`, `pinterest`, `linkedin`, `youtube`, `google_business`, `tumblr`, `wordpress` |
| `status`                | enum              | Lihat 3.3                                                                                                                                                          |
| `text`                  | string \| null    | Override kapsyen. `null` = guna `post.text`                                                                                                                        |
| `media`                 | array \| null     | Override media. `null` = guna `post.media`; `[]` = tiada media untuk target ini                                                                                    |
| `scheduled_at`          | timestamp \| null | Masa tamat tempoh target ini (`due_at` dalaman). Boleh berbeza antara target                                                                                       |
| `published_at`          | timestamp \| null |                                                                                                                                                                    |
| `options`               | object            | Tetapan khas platform. Skema ikut `platform` (lihat 3.4). Sentiasa objek, `{}` bila kosong                                                                         |
| `platform_post_id`      | string \| null    | ID asli selepas terbit                                                                                                                                             |
| `permalink`             | string \| null    | Boleh `null` seketika pada platform yang beri URL lewat (cth. TikTok); diisi kemudian                                                                              |
| `attempts`              | integer           | Bilangan cubaan terbit                                                                                                                                             |
| `next_attempt_at`       | timestamp \| null | Diisi hanya bila status `retrying` atau target ditahan had harian                                                                                                  |
| `error`                 | object \| null    | Lihat 3.5. Dikosongkan bila target terbit                                                                                                                          |

### 3.3 Status

**PostTarget.status**

| Nilai        | Maksud                                                                     | Peralihan seterusnya                               |
| ------------ | -------------------------------------------------------------------------- | -------------------------------------------------- |
| `draft`      | Post masih draft                                                           | `scheduled`                                        |
| `scheduled`  | Menunggu `scheduled_at`                                                    | `publishing`                                       |
| `publishing` | Sedang dihantar (termasuk muat naik dan poll status video)                 | `published`, `retrying`, `failed`                  |
| `retrying`   | Gagal sementara; sistem akan cuba lagi pada `next_attempt_at`              | `publishing`, `failed`                             |
| `published`  | Sah terbit di platform                                                     | — (muktamad)                                       |
| `failed`     | Gagal dan sistem berhenti mencuba. `error.class` beritahu apa perlu dibuat | `publishing` melalui `POST /posts/{post_id}/retry` |

**Post.status** — dikira, tak boleh ditetapkan:

| Nilai        | Syarat                                                             |
| ------------ | ------------------------------------------------------------------ |
| `draft`      | `schedule.mode` ialah `draft`                                      |
| `scheduled`  | Ada target `scheduled`, tiada yang sedang jalan                    |
| `publishing` | Sekurang-kurangnya satu target `publishing` atau `retrying`        |
| `published`  | Semua target `published`                                           |
| `partial`    | Semua target dah muktamad: ada yang `published`, ada yang `failed` |
| `failed`     | Semua target `failed`                                              |

Apa yang dibenarkan pada setiap status post:

| Operasi                  | Status dibenarkan                                                                        |
| ------------------------ | ---------------------------------------------------------------------------------------- |
| `PATCH /posts/{post_id}` | `draft`, `scheduled`, `partial`, `failed` (target yang dah `published` tak boleh diubah) |
| `POST …/publish`         | `draft`, `scheduled`                                                                     |
| `POST …/retry`           | `partial`, `failed`                                                                      |
| `POST …/duplicate`       | semua                                                                                    |
| `DELETE`                 | semua kecuali `publishing`                                                               |

Jaminan penerbitan: jadual disimpan dalam Postgres (`post_targets.due_at`), jadi kehilangan Redis tak hilangkan post. Publish ber-checkpoint: selepas langkah yang tak boleh diulang (cth. Instagram `media_publish`), cubaan semula sambung dari checkpoint dan tak pernah menghasilkan post berganda.

### 3.4 `options` per platform

Peraturan am:

- `options` ialah objek rata; skemanya dipilih oleh platform channel target itu. Tiada pembungkus nama platform.
- Kunci tak dikenali untuk platform itu → `validation_failed` (`unknown_field`).
- Pilihan dinamik (board, playlist, kategori, tahap privasi yang dibenarkan) dan semua had dibaca dari `GET /channels/{channel_id}/options`.
- Menukar jenis media tak reset `options`; option yang tak relevan hanya beri amaran `option_ignored`.
- `chain` (X, Threads, Bluesky, Mastodon): tatasusunan bahagian susulan `{ text, media }` yang diterbit sebagai balasan berantai selepas post utama. Skop v1 dan had bilangan: sahkan semasa bina.
- First comment, repost dan padam-selepas-tarikh **bukan** option; ia tindakan Flow (lihat 4.12).

**Facebook** (`facebook`) — Page

| Option   | Jenis                       | Nota                                   |
| -------- | --------------------------- | -------------------------------------- |
| `format` | `post` \| `reel` \| `story` | Lalai `post`                           |
| `link`   | string (URL)                | Lampiran pautan untuk post tanpa media |
| `title`  | string                      | Tajuk video / reel                     |

**Instagram** (`instagram`) — akaun profesional

| Option            | Jenis                       | Nota                                                           |
| ----------------- | --------------------------- | -------------------------------------------------------------- |
| `format`          | `post` \| `reel` \| `story` | Lalai `post`. Carousel = `post` dengan lebih satu media        |
| `share_to_feed`   | boolean                     | Reel sahaja. Lalai `true`                                      |
| `cover_media_id`  | string                      | Imej muka depan reel                                           |
| `cover_offset_ms` | integer                     | Bingkai video sebagai muka depan, kalau tiada `cover_media_id` |
| `collaborators`   | array string                | Username kolaborator. Sahkan semasa bina                       |
| `location_id`     | string                      | Sahkan semasa bina                                             |

**Threads** (`threads`)

| Option          | Jenis                                    | Nota                            |
| --------------- | ---------------------------------------- | ------------------------------- |
| `reply_control` | `everyone` \| `followers` \| `mentioned` | Nilai tepat: sahkan semasa bina |
| `topic_tag`     | string                                   | Sahkan semasa bina              |
| `chain`         | array `{ text, media }`                  |                                 |

**TikTok** (`tiktok`)

| Option                                         | Jenis                                             | Nota                                                                         |
| ---------------------------------------------- | ------------------------------------------------- | ---------------------------------------------------------------------------- |
| `format`                                       | `video` \| `photo`                                | Lalai ikut media                                                             |
| `privacy`                                      | `public` \| `friends` \| `followers` \| `private` | **Wajib.** Nilai yang dibenarkan untuk akaun itu datang dari `GET …/options` |
| `allow_comments`, `allow_duet`, `allow_stitch` | boolean                                           | Duet/stitch untuk video sahaja                                               |
| `commercial_content`                           | object                                            | `{ your_brand: boolean, branded_content: boolean }`                          |
| `ai_generated`                                 | boolean                                           | Label kandungan AI                                                           |
| `title`                                        | string                                            | Post foto sahaja                                                             |
| `cover_offset_ms`                              | integer                                           | Video sahaja                                                                 |
| `auto_add_music`                               | boolean                                           | Foto sahaja. Sahkan semasa bina                                              |
| `send_to_inbox`                                | boolean                                           | Hantar sebagai draf ke inbox TikTok, bukan terbit terus. Sahkan semasa bina  |

**X** (`x`)

| Option          | Jenis                                                                   | Nota                            |
| --------------- | ----------------------------------------------------------------------- | ------------------------------- |
| `reply_control` | `everyone` \| `following` \| `mentioned` \| `subscribers` \| `verified` | Nilai tepat: sahkan semasa bina |
| `chain`         | array `{ text, media }`                                                 |                                 |

**Bluesky** (`bluesky`)

| Option           | Jenis                   | Nota                                                       |
| ---------------- | ----------------------- | ---------------------------------------------------------- |
| `languages`      | array string (BCP-47)   |                                                            |
| `content_labels` | array string            | Label kendiri kandungan. Senarai nilai: sahkan semasa bina |
| `chain`          | array `{ text, media }` |                                                            |

**Mastodon** (`mastodon`)

| Option         | Jenis                                           | Nota                     |
| -------------- | ----------------------------------------------- | ------------------------ |
| `visibility`   | `public` \| `unlisted` \| `private` \| `direct` | Lalai ikut tetapan akaun |
| `spoiler_text` | string                                          | Amaran kandungan         |
| `sensitive`    | boolean                                         | Tanda media sensitif     |
| `language`     | string (BCP-47)                                 |                          |
| `chain`        | array `{ text, media }`                         |                          |

**Telegram** (`telegram`) — channel atau group melalui bot

| Option                 | Jenis                          | Nota                               |
| ---------------------- | ------------------------------ | ---------------------------------- |
| `parse_mode`           | `none` \| `markdown` \| `html` | Lalai `none`                       |
| `silent`               | boolean                        | Hantar tanpa bunyi notifikasi      |
| `protect_content`      | boolean                        | Halang forward dan simpan          |
| `disable_link_preview` | boolean                        |                                    |
| `pin`                  | boolean                        | Sematkan mesej. Sahkan semasa bina |

**Pinterest** (`pinterest`)

| Option             | Jenis        | Nota                                    |
| ------------------ | ------------ | --------------------------------------- |
| `board_id`         | string       | **Wajib.** Pilihan dari `GET …/options` |
| `board_section_id` | string       |                                         |
| `title`            | string       |                                         |
| `link`             | string (URL) | Destinasi pin                           |
| `cover_offset_ms`  | integer      | Pin video                               |

**LinkedIn** (`linkedin`) — profil atau halaman organisasi

| Option                 | Jenis                     | Nota                       |
| ---------------------- | ------------------------- | -------------------------- |
| `visibility`           | `public` \| `connections` | Profil peribadi sahaja     |
| `document_title`       | string                    | Wajib bila media ialah PDF |
| `disable_link_preview` | boolean                   | Sahkan semasa bina         |

**YouTube** (`youtube`)

| Option                     | Jenis                               | Nota                                      |
| -------------------------- | ----------------------------------- | ----------------------------------------- |
| `title`                    | string                              | **Wajib**                                 |
| `visibility`               | `public` \| `unlisted` \| `private` | Lalai `public`                            |
| `made_for_kids`            | boolean                             | **Wajib**                                 |
| `category_id`              | string                              | Pilihan dari `GET …/options`              |
| `tags`                     | array string                        |                                           |
| `playlist_id`              | string                              | Pilihan dari `GET …/options`              |
| `notify_subscribers`       | boolean                             | Lalai `true`                              |
| `thumbnail_media_id`       | string                              |                                           |
| `contains_synthetic_media` | boolean                             | Pendedahan kandungan diubah/AI            |
| `format`                   | `video` \| `short`                  | Cara Short ditentukan: sahkan semasa bina |

**Google Business** (`google_business`) — satu channel = satu lokasi

| Option     | Jenis                            | Nota                                                                         |
| ---------- | -------------------------------- | ---------------------------------------------------------------------------- |
| `topic`    | `standard` \| `event` \| `offer` | Lalai `standard`                                                             |
| `cta`      | object                           | `{ type, url }`. Nilai `type` dari `GET …/options`                           |
| `event`    | object                           | `{ title, start_at, end_at }`. Wajib bila `topic` ialah `event` atau `offer` |
| `offer`    | object                           | `{ coupon_code, redeem_url, terms }`                                         |
| `language` | string (BCP-47)                  |                                                                              |

**Tumblr** (`tumblr`) — satu channel = satu blog

| Option       | Jenis        | Nota               |
| ------------ | ------------ | ------------------ |
| `tags`       | array string |                    |
| `source_url` | string (URL) |                    |
| `slug`       | string       | Sahkan semasa bina |

**WordPress** (`wordpress`) — satu channel = satu laman

| Option              | Jenis                             | Nota                                     |
| ------------------- | --------------------------------- | ---------------------------------------- |
| `title`             | string                            | **Wajib**                                |
| `post_status`       | `publish` \| `draft` \| `pending` | Lalai `publish`                          |
| `slug`              | string                            |                                          |
| `excerpt`           | string                            |                                          |
| `categories`        | array string                      | ID kategori dari `GET …/options`         |
| `tags`              | array string                      | Nama tag; dicipta kalau belum ada        |
| `featured_media_id` | string                            | Imej utama                               |
| `content_format`    | `html` \| `markdown`              | Cara `text` ditafsir. Sahkan semasa bina |

### 3.5 Model kelas ralat

`PostTarget.error` sentiasa bentuk yang sama:

| Medan                               | Maksud                                                                      |
| ----------------------------------- | --------------------------------------------------------------------------- |
| `class`                             | `retry` \| `reconnect_required` \| `user_error` — **siapa perlu bertindak** |
| `code`                              | Kod stabil dari 2.4                                                         |
| `message`                           | Ayat untuk manusia (English)                                                |
| `platform_code`, `platform_message` | Ralat mentah platform, kalau ada                                            |
| `action_url`                        | Pautan untuk selesaikan (cth. halaman sambung semula), kalau ada            |
| `occurred_at`                       | Masa ralat terakhir                                                         |

| Kelas                | Maksud                                       | Sistem buat                                                                                                                                                                                                | Client buat                                                               |
| -------------------- | -------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------- |
| `retry`              | Masalah sementara di platform atau rangkaian | Cuba semula sendiri dengan backoff (sehingga 5 cubaan; selang lalai 1 min, 5 min, 15 min, 1 jam — sahkan semasa bina). Kalau platform beri masa reset, ikut masa itu. Status `retrying` sepanjang masa ini | Tunggu. Bila habis cubaan → `failed`; boleh panggil `retry` secara manual |
| `reconnect_required` | Token luput/ditarik, kebenaran hilang        | Cuba refresh token sekali (berkunci per channel). Gagal → target `failed` serta-merta, channel jadi `reconnect_required`, target lain channel itu ditahan                                                  | Sambung semula channel (`action_url` atau connect link), kemudian `retry` |
| `user_error`         | Kandungan atau tetapan ditolak platform      | Tak cuba semula                                                                                                                                                                                            | Betulkan post (`PATCH`), kemudian `retry`                                 |

Contoh `retry` (target masih `retrying`):

```json
{
    "class": "retry",
    "code": "platform_rate_limited",
    "message": "Instagram is rate limiting this account. Zenister will try again automatically.",
    "platform_code": "4",
    "platform_message": "Application request limit reached",
    "action_url": null,
    "occurred_at": "2026-12-01T01:00:05Z"
}
```

Contoh `reconnect_required`:

```json
{
    "class": "reconnect_required",
    "code": "token_revoked",
    "message": "The connection to this LinkedIn page was revoked. Reconnect the channel, then retry.",
    "platform_code": "REVOKED_ACCESS_TOKEN",
    "platform_message": "The token used in the request has been revoked by the user",
    "action_url": "https://app.zenister.ai/channels/ch_01jdq5k2li/reconnect",
    "occurred_at": "2026-12-01T01:00:03Z"
}
```

Contoh `user_error`:

```json
{
    "class": "user_error",
    "code": "media_rejected",
    "message": "TikTok rejected the video: resolution is below the minimum.",
    "platform_code": "picture_size_check_failed",
    "platform_message": "The resolution of the video is too low",
    "action_url": null,
    "occurred_at": "2026-12-01T01:02:41Z"
}
```

---

## 4. Rujukan resource

Reka bentuk asal: 67 endpoint, bernombor E01–E67 (apa yang benar-benar wujud: 4.0). Setiap satu: kaedah + path, scope, body/query, contoh respons, ralat khusus. Ralat umum (`401`, `403 insufficient_scope`, `402`, `404 resource_not_found` untuk ID dalam path, `422 validation_failed`, `429`, `5xx`) boleh berlaku pada mana-mana endpoint dan tak diulang di bawah.

### 4.0 Apa yang wujud sekarang (2026-11-25)

Senarai ini ialah kebenaran; ia sepadan satu-satu dengan `routes/api.php` dan `docs/openapi.yaml`. Di mana aplikasi dan rancangan asal berbeza, **aplikasi menang** dan perbezaannya dicatat di sini. Bahagian 4.1–4.14 di bawah kekal sebagai reka bentuk asal.

| Kumpulan | Endpoint | Scope |
| --- | --- | --- |
| Workspace | `GET /workspace`, `GET /usage` | `workspace:read` |
| Members | `GET /members`, `GET /invites` | `members:read` |
| Members | `PATCH /members/{id}`, `DELETE /members/{id}`, `POST /invites`, `DELETE /invites/{id}` | `members:write` |
| Channels | `GET /channels`, `GET /channels/{id}`, `GET …/health`, `GET …/options` | `channels:read` |
| Channels | `POST …/pause`, `POST …/resume`, `POST …/check`, `DELETE /channels/{id}`, `POST /connect_links` | `channels:write` |
| Queue slots | `GET /channels/{id}/queue_slots`, `GET …/queue_slots/next` | `channels:read` |
| Queue slots | `PUT /channels/{id}/queue_slots` | `channels:write` |
| Media | `POST /media`, `POST /media/{id}/complete`, `POST /media/upload_links` | `media:write` |
| Media | `GET /media/{id}`, `GET /media/upload_links/{id}` | `media:read` |
| Posts | `GET /posts`, `POST /posts/validate`, `GET /posts/{id}`, `GET /post_targets` | `posts:read` |
| Posts | `POST /posts`, `PATCH /posts/{id}`, `DELETE /posts/{id}`, `POST …/publish`, `POST …/retry`, `POST …/duplicate`, `PATCH /post_targets/{id}` | `posts:write` |
| Series | `GET /series`, `GET /series/{id}` | `posts:read` |
| Series | `PATCH /series/{id}` | `posts:write` |
| Batch | `GET /batches`, `GET /batches/{id}`, `GET /batches/{id}/rows` | `posts:read` |
| Batch | `POST /batches`, `POST /batches/{id}/schedule`, `DELETE /batches/{id}` | `posts:write` |
| Inbox | `GET /threads`, `GET /threads/{id}`, `GET /threads/{id}/messages`, `GET /saved_replies`, `POST /threads/sync` | `inbox:read` |
| Inbox | `PATCH /threads/{id}`, `POST /threads/bulk`, `POST /threads/{id}/messages`, `POST /threads/{id}/notes`, `POST /saved_replies`, `DELETE /saved_replies/{id}` | `inbox:write` |
| Insights | `GET /insights/overview`, `GET /insights/channels`, `GET /insights/channels/{id}`, `GET /insights/posts`, `GET /insights/best_times`, `GET /insights/export` | `insights:read` |
| Flows | `GET /flows`, `GET /flows/{id}`, `GET /flows/{id}/runs`, `GET /sources` | `flows:read` |
| Flows | `POST /flows`, `PATCH /flows/{id}`, `DELETE /flows/{id}`, `POST …/enable`, `POST …/disable`, `POST /sources`, `DELETE /sources/{id}` | `flows:write` |
| Webhooks | `GET /webhooks`, `GET /webhooks/{id}`, `GET /webhooks/{id}/deliveries` | `webhooks:read` |
| Webhooks | `POST /webhooks`, `PATCH /webhooks/{id}`, `DELETE /webhooks/{id}`, `POST …/test`, `POST …/deliveries/{id}/redeliver` | `webhooks:write` |
| Meta | `GET /openapi.yaml` (awam) | — |

Jumlah: **80 endpoint** + `GET /openapi.yaml`. Semua nombor E01–E67 rancangan asal kini ada padanannya kecuali import media dari URL melalui REST (`source_url` pada `POST /media`; MCP ada `import_media_from_url`). Billing tiada dalam API: `GET /usage` ialah satu-satunya bacaan pelan.

`docs/openapi.yaml` **dijana**, jangan sunting dengan tangan: `php artisan api:openapi` membinanya daripada route (`routes/api.php`: scope, pagar pelan, baldi had kadar, parameter path) dan serpihan tulisan tangan dalam `app/Api/OpenApi/` (`document.yaml`, `components.yaml`, `paths/*.yaml`). Route tanpa serpihan, atau serpihan tanpa route, menghentikan arahan itu; `php artisan api:openapi --check` gagal bila fail dalam repo tidak sama dengan yang dijana (untuk CI).

**Di mana kod berbeza daripada rancangan asal**

| Perkara | Dalam kod |
| --- | --- |
| `GET /usage` | `limits` hanya memuatkan apa yang **dikira** (`channels`, `members`, `posts_per_month`, `media_storage_bytes`, `active_flows`, `api_calls_per_month`, `workspaces` — bilangan workspace yang dimiliki pemilik workspace ini). `plan.insights_history_days` (berapa hari ke belakang insights boleh dilihat; `null` = tiada had) ialah sifat pelan, bukan meter |
| Queue (4.8) | Respons `GET`/`PUT` juga bawa `waiting` (bilangan post yang memegang slot). Maksimum 200 slot seminggu. `PUT` perlukan live key |
| `schedule.mode: "queue"` | Berfungsi pada `POST /posts`, `PATCH /posts/{id}` dan `POST /posts/validate` (`resolved.targets[].scheduled_at` = slot yang akan diambil; channel tanpa slot kosong memberi isu `no_queue_slots`). Ralat cipta: `409 no_queue_slots` dengan `channel_ids` |
| `repeat` (4.9) | Hanya dengan `schedule.mode: "at"` dan live key; tidak boleh digabung dengan `queue`. Post itu jadi ulangan pertama; ulangan seterusnya ditulis lebih awal (`GET /posts?series_id=…`) |
| Objek Series | Tiada `template_post_id` / `last_post_id` (templat disimpan pada series). Ada `summary`, `month_day`, `starts_on`. `ends.at` ialah tarikh `YYYY-MM-DD`. `GET /series/{id}` wujud. `PATCH` juga terima `time` (`HH:MM`) dan `from_post_id` (ambil kandungan ulangan ini sebagai templat baru). `status: "ended"` muktamad dan tak boleh digabung dengan medan lain |
| Batch (4.7) | Dua langkah, sama seperti skrin Batch: `POST /batches` menulis dan **menyemak** baris (tiada post dicipta; ini "dry run"), `POST /batches/{id}/schedule` menjadikan baris yang sedia sebagai post berjadual di latar. Tiada `dry_run` atau `distribute`. Status batch: `ready`, `scheduling`, `completed`, `failed`. Status baris: `valid`, `invalid`, `queued`, `scheduled`, `failed`. `counts`: `total`, `valid`, `invalid`, `queued`, `scheduled`, `failed`. Baris: `text`, `scheduled_at` (dengan zon) **atau** `date` + `time` (waktu dinding dalam `timezone` batch), `channel_ids`, `media_ids`, `media_urls`, `post_type`, `title`, `link`. Lalai channel: `channel_ids` di peringkat batch. Maksimum 5,000 baris; body 1 MB. Semua tulisan perlukan live key; `GET /batches` dan `DELETE /batches/{id}` wujud. Ahli yang tak boleh urus draf orang lain hanya nampak batch sendiri |
| Thread (4.10) | `status` hanya `open` \| `done`. Snooze bukan status: thread yang di-snooze kekal `open` dengan `snoozed_until` terisi, keluar dari senarai `open` dan muncul di `GET /threads?status=snoozed` sehingga masanya. `GET /threads` menapis **satu** senarai (`open` lalai, `snoozed`, `done`); penapis: `kind`, `status`, `channel_id`, `assignee_member_id` (ID atau `none`), `unread`, `q`. Sort tetap `-last_message_at`. Medan tambahan: `unread_count`, `external_url`, `reply_blocked`, `reply_max_chars`, `reply_window_ends_at`; `capabilities` mengandungi `reply` bila balasan dibenarkan. `PATCH`: `status`, `assignee_member_id`, `snoozed_until` (masa berzon, paling lama setahun; `null` tamatkan snooze; thread `done` tak boleh di-snooze → `409 invalid_state`), `unread: false` (tanda sudah dibaca; perlukan peranan yang bekerja dalam inbox). `POST /threads/bulk`: `{ thread_ids (≤100), action: done \| open \| assign \| read \| snooze, assignee_member_id, snoozed_until }` → `{ updated: [id], failed: [{ id, detail }] }`; setiap thread melalui peraturan yang sama dengan `PATCH`, dan yang gagal tak menghalang yang lain |
| Message | `GET …/messages` meliputi 200 mesej dan 200 nota terbaru; sort `-sent_at` (lalai) atau `sent_at`. Medan: `via`, `hidden`, `liked`, `removed`, `external_url`; `author.type`: `participant`, `member`, `flow`, `channel`. `in_reply_to_platform_message_id` = `platform_message_id` mesej yang dijawab (null kalau ia jawab post). Balasan: `text`, `saved_reply_id`, `reply_to_message_id`, `set_status`; `media_ids` belum disokong |
| Saved replies | Objek bawa `usage_count`. Sort tetap `title` |
| Insights (4.11) | Tempoh ialah **hari penuh** dalam timezone workspace: `range` (`7d`, `30d`, `90d`, `this_month`, `last_month`) atau `from` + `to` sebagai `YYYY-MM-DD` (kedua-dua termasuk). Lalai 30 hari. Tempoh yang terbalik, terlalu panjang, atau bermula sebelum sejarah yang dibenarkan pelan **ditolak** (`422` / `402`). Penapis hanya `channel_id` (tiada `platform`, `set`). `GET /insights/channels` (satu baris per channel) ialah tambahan. `best_times` pulangkan `enough` dan `reason` bila sampel terlalu kecil. `export`: `report` = `overview` \| `channels` \| `posts`; perlukan kebenaran eksport (Editor ke atas). Post test key tak pernah dikira |
| Flows (4.12) | `trigger.type`: `source_item_found`, `post_published`, `post_failed`, `message_keyword_matched`. Tindakan: `{ type, config, delay_minutes }`. Bentuk `config`, syarat dan had ditentukan oleh `App\Flows\FlowRules` (sama dengan pembina Flows); ID dalam `config` (`channel_ids`, `source_id`) dan nilai syarat jenis `channel` ialah ID awam. Objek bawa `enabled` **dan** `status` (`active`, `paused`, `errored`). `POST /flows` dengan `enabled: true` yang tak muat dalam pelan tidak mencipta apa-apa. Run: `status` `running` \| `succeeded` \| `failed` \| `skipped`; `from`/`to` atas `created_at` |
| Sources (4.13) | Sort tetap `-created_at`. `check_interval_minutes` boleh dihantar semasa cipta |
| Webhooks (4.14) | `GET /webhooks/{id}` wujud. Objek bawa `previous_secret_expires_at`. URL sama ditolak sebagai `422 validation_failed` (medan `url`), bukan `409`. Semua tulisan (termasuk `test`) perlukan live key dan peranan Admin |
| Had kadar | Baldi `heavy` meliputi `/insights/*` dan `GET /batches/{id}/rows`; `batch_create` (10/minit) meliputi `POST /batches`. Ketiga-tiga nilai ada dalam `config/api.php` (`rate_limits.standard`, `.heavy`, `.batch_create`; env `API_RATE_LIMIT_*`) |
| Members (4.2) | `PATCH /members/{id}` (`{ role }`) dan `DELETE /members/{id}` ialah tambahan. Peraturan sama dengan skrin Workspaces (`App\Api\Members\MemberAdmin`): tiada siapa dijadikan `owner`, tiada siapa memberi peranan lebih tinggi daripada peranannya sendiri (`403 role_forbidden`), peranan owner tak berubah dan owner tak boleh dibuang. Ahli yang dibuang: key dan connected app miliknya berhenti serta-merta. Semua tulisan perlukan live key dan peranan Admin |
| Invites (4.2) | `POST /invites` `{ email, role }` (tiada `sets`); luput 3 hari. `409 already_exists` (dengan `existing_id`) bila orang itu sudah ahli atau ada jemputan menunggu. Jemputan yang menunggu **memegang satu tempat** had ahli pelan (`402 plan_limit_reached`, `limit: "members"`). `GET /invites`: penapis `status` (`pending`, `accepted`, `expired`), sort tetap `-created_at`; objek bawa `accepted_at`. `DELETE /invites/{id}` membatalkan (`409 invalid_state` bila sudah diterima) |
| `DELETE /channels/{id}` (E08) | Tiada `force`: channel diputuskan seperti di skrin Channels (token dipadam, platform diminta melupakannya, sejarah kekal) dan post yang masih menunggu channel itu **ditahan**, bukan dibuang. Respons `204`. Perlukan live key dan peranan Admin |
| Connect link (E11) | `POST /connect_links` `{ platform \| reconnect_channel_id, expires_in_minutes (5–1440, lalai 30) }` → `201 { url, platform, reconnect_channel_id, requires_sign_in: true, expires_at, created_at }`. **Tiada apa disimpan** (tiada `id`, `status`, `set`, `redirect_url`, `GET`): `url` ialah alamat bertandatangan `/connect-links/{platform}?workspace=…&expires=…&signature=…`. Pautan itu **tidak membawa dan tidak memberi identiti key**: orang yang membukanya log masuk ke Zenister sebagai dirinya sendiri, mesti ahli workspace itu dengan kebenaran menyambung channel (Admin), kemudian melalui permulaan OAuth biasa (`/connect/{platform}`). Jadi ia bukan "connect untuk klien tanpa login Zenister". Ditolak awal: `503 connector_disabled`, `402 connector_not_in_plan`, `402 plan_limit_reached` (`limit: "channels"`, channel baharu sahaja). Perlukan live key |
| Upload link (E15, E16) | `POST /media/upload_links` `{ max_files (1–20, lalai 10), max_total_bytes (≤ 2 GB), expires_in_minutes (5–120, lalai 30) }` → objek dengan `url` `/u/upl_…?t=<token>`. Token disimpan sebagai SHA-256 sahaja, jadi `url` diberi **sekali** (jawapan `POST`); `GET /media/upload_links/{id}` memulangkan `url: null`, `status` (`pending`, `completed`, `expired`), `media` (fail yang sampai), `opened_at`, `completed_at`. Halaman itu tak perlukan log masuk; pautan **sekali guna**: tamat bila orang itu tekan Done, bila fail terakhir sampai, atau bila luput. Fail dimuat naik atas nama ahli di belakang key melalui aliran multipart yang sama (semakan jenis dan saiz yang sama, had storan pelan → `402` dipaparkan di halaman). Pautan mati bila key ditarik balik atau luput, bila ahli itu keluar atau hilang kebenaran muat naik, atau bila pelan hilang API. Test key boleh mencipta pautan; failnya fail ujian (`livemode: false`) dan hanya test key nampak pautan itu |

### 4.1 Workspace & penggunaan

**E01 · `GET /workspace`** — workspace bagi credential ini. Scope `workspace:read`.

```json
{
    "id": "ws_01jdq1a2ws",
    "name": "Kedai Kopi Aman",
    "timezone": "Asia/Kuala_Lumpur",
    "locale": "en",
    "now": "2026-11-25T08:14:02Z",
    "credential": {
        "type": "api_key",
        "id": "key_01jdq9x2ab",
        "name": "Server produksi",
        "livemode": true,
        "scopes": ["channels:read", "media:write", "posts:read", "posts:write"],
        "sets": null,
        "expires_at": null
    },
    "created_at": "2026-10-02T03:11:40Z"
}
```

**E02 · `GET /usage`** — meter penggunaan lawan had pelan, dari servis `Entitlements` yang sama dipakai UI. Scope `workspace:read`. `allowed: null` = tiada had.

```json
{
    "plan": {
        "name": "Team",
        "status": "active",
        "trial_ends_at": null,
        "current_period_ends_at": "2026-12-02T00:00:00Z"
    },
    "period": { "from": "2026-11-02T00:00:00Z", "to": "2026-12-02T00:00:00Z" },
    "limits": {
        "channels": { "used": 9, "allowed": 15 },
        "members": { "used": 4, "allowed": 5 },
        "posts_per_month": { "used": 212, "allowed": 1000 },
        "media_storage_bytes": { "used": 3489660928, "allowed": 21474836480 },
        "active_flows": { "used": 2, "allowed": 10 },
        "api_calls_per_month": { "used": 18422, "allowed": 100000 }
    },
    "features": { "inbox": true, "insights": true, "api": true, "mcp": true }
}
```

`plan.status`: `trialing`, `active`, `past_due`, `canceled`.

### 4.2 Members & invites

**E03 · `GET /members`** — Scope `members:read`. Query: `role`, `limit`, `cursor`. Sort: `name` (lalai), `-joined_at`.

```json
{
    "data": [
        {
            "id": "mem_01jdq1b7ow",
            "name": "Aina Rahman",
            "email": "aina@example.com",
            "role": "owner",
            "sets": null,
            "joined_at": "2026-10-02T03:11:40Z",
            "last_active_at": "2026-11-25T07:58:10Z"
        }
    ],
    "next_cursor": null
}
```

`role`: `owner`, `admin`, `editor`, `contributor`, `viewer`. `sets: null` = akses semua channel; tatasusunan = hanya channel dalam Set itu.

**E04 · `GET /invites`** _(dibina; beza: lihat 4.0)_ — Scope `members:read`. Query: `status` (`pending`, `accepted`, `expired`), `limit`, `cursor`.

```json
{
    "data": [
        {
            "id": "inv_01jdqn5v2e",
            "email": "hafiz@example.com",
            "role": "editor",
            "sets": ["Klien A"],
            "status": "pending",
            "invited_by": "mem_01jdq1b7ow",
            "expires_at": "2026-12-02T08:20:00Z",
            "created_at": "2026-11-25T08:20:00Z"
        }
    ],
    "next_cursor": null
}
```

**E05 · `POST /invites`** _(dibina; beza: lihat 4.0)_ — hantar jemputan email (melalui Sendscape). Scope `members:write`.

| Medan   | Jenis                | Wajib | Nota                                                                   |
| ------- | -------------------- | ----- | ---------------------------------------------------------------------- |
| `email` | string               | Ya    |                                                                        |
| `role`  | enum                 | Ya    | `admin`, `editor`, `contributor`, `viewer`. `owner` tak boleh dijemput |
| `sets`  | array string \| null | Tidak | Hadkan akses kepada Set tertentu                                       |

Respons `201`: objek Invite seperti E04. Ralat: `already_exists` (dah jadi ahli atau ada jemputan `pending`), `plan_limit_reached` (`limit: "members"`), `role_forbidden`.

### 4.3 Channels

**Objek Channel**

```json
{
    "id": "ch_01jdq3f8ig",
    "platform": "instagram",
    "account_type": "business",
    "name": "Kedai Kopi Aman",
    "handle": "kedaikopiaman",
    "avatar_url": "https://cdn.zenister.ai/a/ch_01jdq3f8ig.jpg",
    "profile_url": "https://www.instagram.com/kedaikopiaman/",
    "status": "active",
    "sets": ["Kedai sendiri"],
    "capabilities": {
        "publish": true,
        "inbox": ["comment", "dm", "mention"],
        "insights": true
    },
    "token_expires_at": "2027-01-18T02:40:11Z",
    "connected_at": "2026-10-03T02:40:11Z",
    "connected_by": "mem_01jdq1b7ow",
    "last_published_at": "2026-11-24T01:00:07Z",
    "created_at": "2026-10-03T02:40:11Z",
    "updated_at": "2026-11-24T01:00:07Z"
}
```

`status`: `active`, `reconnect_required`, `disconnected` (diputuskan di platform atau oleh pengguna), `disabled` (connector dimatikan oleh superadmin). `capabilities.inbox` senaraikan jenis thread yang disokong: `comment`, `dm`, `review`, `mention`.

**E06 · `GET /channels`** — Scope `channels:read`. Query: `platform`, `status`, `set`, `q` (nama atau handle), `connect_link_id`, `limit`, `cursor`. Sort: `name` (lalai), `-connected_at`. Respons: `{ "data": [Channel], "next_cursor": null }`.

**E07 · `GET /channels/{channel_id}`** — Scope `channels:read`. Respons: objek Channel.

**E08 · `DELETE /channels/{channel_id}`** _(dibina tanpa `force`; lihat 4.0)_ — putuskan channel dan buang tokennya. Scope `channels:write`. Query: `force` (boolean, lalai `false`). Respons `204`. Sejarah post dan insights kekal. Ralat: `resource_in_use` bila channel ada target `scheduled` dan `force` bukan `true` (`used_by` senaraikan ID post); dengan `force=true`, target itu dibuang dari post masing-masing.

**E09 · `GET /channels/{channel_id}/health`** — Scope `channels:read`.

```json
{
    "channel_id": "ch_01jdq3f8ig",
    "status": "active",
    "checked_at": "2026-11-25T08:00:00Z",
    "checks": [
        { "name": "token", "status": "ok", "detail": "Expires in 54 days." },
        {
            "name": "permissions",
            "status": "warning",
            "detail": "Missing permission for direct messages."
        },
        {
            "name": "recent_publishes",
            "status": "ok",
            "detail": "0 of 12 failed in the last 7 days."
        },
        { "name": "platform_rate_limit", "status": "ok", "detail": null },
        { "name": "inbox_subscription", "status": "ok", "detail": null }
    ],
    "missing_permissions": ["instagram_manage_messages"],
    "daily_posts": { "used": 3, "allowed": 25 },
    "publish_failure_rate_7d": 0.0,
    "reconnect_url": "https://app.zenister.ai/channels/ch_01jdq3f8ig/reconnect"
}
```

`checks[].status`: `ok`, `warning`, `error`. `daily_posts.allowed` datang dari manifest/override admin, bukan dari dokumen ini.

**E10 · `GET /channels/{channel_id}/options`** — manifest keupayaan + pilihan dinamik untuk channel ini. Ini tempat tunggal untuk had platform. Scope `channels:read`. Query: `refresh` (boolean; paksa baca semula dari platform, baldi `heavy`).

```json
{
    "channel_id": "ch_01jdq8p1nt",
    "platform": "pinterest",
    "fetched_at": "2026-11-25T08:14:02Z",
    "limits": {
        "text_max_chars": 500,
        "media_max_count": 5,
        "formats": ["post"],
        "media": [
            {
                "kind": "image",
                "content_types": ["image/jpeg", "image/png"],
                "max_bytes": 20971520
            }
        ]
    },
    "fields": [
        {
            "name": "board_id",
            "type": "string",
            "required": true,
            "choices": [
                { "value": "912345678901234567", "label": "Resipi kopi" },
                { "value": "912345678901234999", "label": "Hiasan kedai" }
            ]
        },
        {
            "name": "title",
            "type": "string",
            "required": false,
            "max_chars": 100
        },
        { "name": "link", "type": "url", "required": false }
    ]
}
```

Nombor dalam contoh ialah ilustrasi bentuk sahaja, bukan had sebenar. Ralat: `platform_error`, `channel_reconnect_required`.

**E11 · `POST /connect_links`** _(dibina dalam bentuk lebih kecil; lihat 4.0)_ — pautan hos untuk sambung channel, termasuk "connect untuk klien" tanpa beri login Zenister. Scope `channels:write`.

| Medan                  | Jenis          | Wajib | Nota                                                                        |
| ---------------------- | -------------- | ----- | --------------------------------------------------------------------------- |
| `platform`             | enum           | Ya    | Salah satu 14 platform                                                      |
| `set`                  | string         | Tidak | Label Set untuk channel yang terhasil                                       |
| `reconnect_channel_id` | string         | Tidak | Sambung semula channel sedia ada; ID channel kekal                          |
| `redirect_url`         | string (https) | Tidak | Ke mana pelayar dibawa selepas siap. Ditambah `?connect_link_id=…&status=…` |
| `expires_in_minutes`   | integer        | Tidak | 10–10080, lalai 1440                                                        |

Respons `201`:

```json
{
    "id": "cl_01jdqp2c7k",
    "url": "https://app.zenister.ai/connect/cl_01jdqp2c7k?t=Zk3…",
    "platform": "instagram",
    "set": "Klien A",
    "status": "pending",
    "channel_ids": [],
    "expires_at": "2026-11-26T08:30:00Z",
    "created_at": "2026-11-25T08:30:00Z"
}
```

Halaman hos urus semua cara sambung: OAuth, dan platform bukan-OAuth (Bluesky app password, bot Telegram, instance Mastodon, WordPress application password). Hasil diketahui melalui webhook `channel.connected` (bawa `connect_link_id`) atau `GET /channels?connect_link_id=…`. Ralat: `plan_limit_reached` (`limit: "channels"`), `feature_not_in_plan`, `connector_disabled`.

### 4.4 Media

Aliran: cipta sesi → `PUT` bahagian terus ke storan (R2, presigned multipart) → complete → tunggu `ready`. Media mesti `ready` sebelum post boleh dijadual. Saiz maksimum per fail dan storan keseluruhan ikut pelan.

**Objek Media**

```json
{
    "id": "med_01jdqh7t3c",
    "status": "ready",
    "kind": "video",
    "filename": "latte-reel.mp4",
    "content_type": "video/mp4",
    "size_bytes": 18734211,
    "width": 1080,
    "height": 1920,
    "duration_ms": 14200,
    "url": "https://media.zenister.ai/ws_01jdq1a2ws/med_01jdqh7t3c.mp4",
    "thumbnail_url": "https://media.zenister.ai/ws_01jdq1a2ws/med_01jdqh7t3c.jpg",
    "error": null,
    "created_at": "2026-11-25T08:02:11Z",
    "updated_at": "2026-11-25T08:02:49Z"
}
```

`status`: `awaiting_upload`, `processing` (semak, transcode, thumbnail), `ready`, `failed`. `kind`: `image`, `video`, `gif`, `document`. `error` bila `failed`: `{ "code": "unsupported_format" | "corrupt_file" | "too_large" | "fetch_failed", "message": "…" }`.

**E12 · `POST /media`** — cipta sesi muat naik, atau import dari URL. Scope `media:write`.

| Medan          | Jenis          | Wajib               | Nota                                                                                         |
| -------------- | -------------- | ------------------- | -------------------------------------------------------------------------------------------- |
| `filename`     | string         | Ya, untuk muat naik |                                                                                              |
| `content_type` | string         | Ya, untuk muat naik | Jenis MIME                                                                                   |
| `size_bytes`   | integer        | Ya, untuk muat naik | Menentukan bilangan bahagian                                                                 |
| `source_url`   | string (https) | Ya, untuk import    | Zenister tarik fail itu. Tak boleh digabung dengan tiga medan di atas (`mutually_exclusive`) |

Respons `201` (muat naik): Media dengan `status: "awaiting_upload"` dan blok `upload`:

```json
{
    "id": "med_01jdqh7t3c",
    "status": "awaiting_upload",
    "kind": "video",
    "filename": "latte-reel.mp4",
    "upload": {
        "part_size_bytes": 10485760,
        "expires_at": "2026-11-25T09:02:11Z",
        "parts": [
            {
                "part_number": 1,
                "url": "https://…r2.cloudflarestorage.com/…&partNumber=1"
            },
            {
                "part_number": 2,
                "url": "https://…r2.cloudflarestorage.com/…&partNumber=2"
            }
        ]
    }
}
```

Untuk import, respons ialah Media dengan `status: "processing"` dan `upload: null`. Ralat: `plan_limit_reached` (`limit: "media_storage_bytes"`), `payload_too_large`.

**E13 · `POST /media/{media_id}/complete`** — tutup sesi selepas semua bahagian di-`PUT`. Scope `media:write`.

| Medan   | Jenis | Wajib | Nota                                                                           |
| ------- | ----- | ----- | ------------------------------------------------------------------------------ |
| `parts` | array | Ya    | `{ part_number, etag }` bagi setiap bahagian; `etag` dari header respons `PUT` |

Respons `200`: Media dengan `status: "processing"`. Ralat: `invalid_state` (bukan `awaiting_upload`, atau sesi luput).

**E14 · `GET /media/{media_id}`** — Scope `media:read`. Respons: objek Media. Poll di sini, atau dengar `media.ready` / `media.failed`.

**E15 · `POST /media/upload_links`** _(dibina; beza: lihat 4.0)_ — pautan halaman muat naik untuk manusia (pelayar). Dibuat untuk agen AI yang tak boleh baca fail tempatan (lihat 6.5), tapi boleh dipakai sesiapa. Scope `media:write`.

| Medan                | Jenis   | Wajib | Nota            |
| -------------------- | ------- | ----- | --------------- |
| `max_files`          | integer | Tidak | 1–20, lalai 10  |
| `expires_in_minutes` | integer | Tidak | 5–120, lalai 30 |

Respons `201`:

```json
{
    "id": "upl_01jdqr8w4y",
    "url": "https://app.zenister.ai/u/upl_01jdqr8w4y?t=Qm9…",
    "status": "pending",
    "max_files": 10,
    "media": [],
    "expires_at": "2026-11-25T09:00:00Z",
    "created_at": "2026-11-25T08:30:00Z"
}
```

**E16 · `GET /media/upload_links/{upload_link_id}`** _(dibina; beza: lihat 4.0)_ — Scope `media:read`. `status`: `pending`, `completed`, `expired`. Bila `completed`, `media` berisi objek Media (mungkin masih `processing`).

```json
{
    "id": "upl_01jdqr8w4y",
    "url": "https://app.zenister.ai/u/upl_01jdqr8w4y?t=Qm9…",
    "status": "completed",
    "max_files": 10,
    "media": [
        {
            "id": "med_01jdqs1a9d",
            "status": "ready",
            "kind": "image",
            "filename": "kek-pandan.jpg"
        }
    ],
    "expires_at": "2026-11-25T09:00:00Z",
    "created_at": "2026-11-25T08:30:00Z"
}
```

### 4.5 Posts

**E17 · `POST /posts`** — cipta post tunggal (draft, sekarang, tarikh tetap, atau slot queue). Scope `posts:write`.

| Medan      | Jenis  | Wajib             | Nota                                                                             |
| ---------- | ------ | ----------------- | -------------------------------------------------------------------------------- |
| `text`     | string | Bersyarat         | Wajib kecuali ada media atau semua target ada `text` sendiri                     |
| `media`    | array  | Tidak             | `{ media_id, alt_text? }`                                                        |
| `targets`  | array  | Ya, kecuali draft | Lihat jadual seterusnya. Satu channel hanya boleh muncul sekali                  |
| `schedule` | object | Ya                | `{ mode, at? }`. `mode`: `draft`, `now`, `at`, `queue`                           |
| `repeat`   | object | Tidak             | Jadikan post ini templat series (lihat 4.9). Hanya dengan mode `at` atau `queue` |
| `metadata` | object | Tidak             | Lihat 3.1                                                                        |

`targets[]`:

| Medan          | Jenis          | Wajib | Nota                                                   |
| -------------- | -------------- | ----- | ------------------------------------------------------ |
| `channel_id`   | string         | Ya    |                                                        |
| `text`         | string \| null | Tidak | Override kapsyen                                       |
| `media`        | array \| null  | Tidak | Override media                                         |
| `scheduled_at` | timestamp      | Tidak | Override masa untuk target ini. Hanya dengan mode `at` |
| `options`      | object         | Tidak | Lihat 3.4                                              |

Tingkah laku ikut `schedule.mode`:

| Mode    | Hasil                                                                                                                                     |
| ------- | ----------------------------------------------------------------------------------------------------------------------------------------- |
| `draft` | Disimpan. Tiada preflight; target berstatus `draft`                                                                                       |
| `now`   | Preflight, kemudian target masuk queue terbit. Respons kembali segera dengan `status: "publishing"`; keputusan melalui `GET` atau webhook |
| `at`    | Preflight, target `scheduled` pada `schedule.at` (atau `targets[].scheduled_at`)                                                          |
| `queue` | Preflight, setiap target ambil slot kosong seterusnya bagi channelnya; `scheduled_at` diisi dalam respons                                 |

Respons `201`: objek Post penuh (3.1). Ralat: `preflight_failed` (dengan `issues[]`), `no_queue_slots`, `media_not_ready`, `plan_limit_reached` (`limit: "posts_per_month"`), `role_forbidden` (Contributor dengan mode selain `draft`), `idempotency_key_reused`.

**E18 · `POST /posts/validate`** — preflight tanpa mencipta apa-apa. Body sama persis dengan E17. Scope `posts:read`. Sentiasa `200` bila body berbentuk betul, walaupun ada isu.

```json
{
    "valid": false,
    "issues": [
        {
            "target_index": 1,
            "channel_id": "ch_01jdq8p1nt",
            "severity": "error",
            "code": "option_required",
            "field": "targets[1].options.board_id",
            "message": "Pinterest needs a board.",
            "limit": null,
            "actual": null
        },
        {
            "target_index": 0,
            "channel_id": "ch_01jdq4x7tw",
            "severity": "error",
            "code": "text_too_long",
            "field": "text",
            "message": "Text is longer than this channel allows.",
            "limit": 280,
            "actual": 312
        }
    ],
    "resolved": {
        "targets": [
            {
                "channel_id": "ch_01jdq4x7tw",
                "scheduled_at": "2026-12-01T01:00:00Z"
            },
            {
                "channel_id": "ch_01jdq8p1nt",
                "scheduled_at": "2026-12-01T01:00:00Z"
            }
        ]
    }
}
```

`valid` ialah `true` bila tiada isu `severity: "error"`. `resolved` tunjuk masa yang akan dipakai (berguna untuk mode `queue`).

**E19 · `GET /posts`** — Scope `posts:read`. Query: `status`, `channel_id`, `platform`, `set`, `series_id`, `batch_id`, `source`, `q` (teks), `from`/`to` (atas `scheduled_at`), `updated_since`, `limit`, `cursor`. Sort: `-created_at` (lalai), `created_at`, `scheduled_at`, `-scheduled_at`. Respons: `{ "data": [Post], "next_cursor": "…" }`.

**E20 · `GET /posts/{post_id}`** — Scope `posts:read`. Respons: objek Post dengan semua target penuh.

**E21 · `PATCH /posts/{post_id}`** — Scope `posts:write`. Body: mana-mana medan E17 kecuali `repeat` (urus melalui 4.9). Medan yang tak dihantar kekal. `targets`, bila dihantar, menggantikan senarai target yang **belum terbit**; target dikenal pasti melalui `channel_id`. Menukar `schedule.mode` dari `draft` kepada mode lain = menjadualkan draft. Respons `200`: Post. Ralat: `invalid_state` (post `publishing` atau `published`, atau cuba ubah target yang dah `published`), `preflight_failed`, `no_queue_slots`, `media_not_ready`.

**E22 · `DELETE /posts/{post_id}`** — Scope `posts:write`. Respons `204`. Memadam rekod Zenister sahaja; kandungan yang dah terbit di platform **tidak** dipadam. Ralat: `invalid_state` (post sedang `publishing`).

**E23 · `POST /posts/{post_id}/publish`** — terbit sekarang untuk post `draft` atau `scheduled`. Scope `posts:write`. Body: `{}`. Respons `200`: Post dengan `status: "publishing"`. Ralat: `invalid_state`, `preflight_failed`, `media_not_ready`, `role_forbidden`.

**E24 · `POST /posts/{post_id}/retry`** — cuba semula target yang `failed`. Target yang dah `published` tak disentuh; cubaan sambung dari checkpoint. Scope `posts:write`.

| Medan        | Jenis        | Wajib | Nota                         |
| ------------ | ------------ | ----- | ---------------------------- |
| `target_ids` | array string | Tidak | Lalai: semua target `failed` |

Respons `200`: Post. Ralat: `invalid_state` (tiada target `failed`), `channel_reconnect_required` (target kelas `reconnect_required` dan channel masih belum sihat), `preflight_failed`.

**E25 · `POST /posts/{post_id}/duplicate`** — salinan sebagai draft baru (teks, media, target dan options disalin; masa tidak). Scope `posts:write`. Body: `{}`. Respons `201`: Post baru dengan `status: "draft"`.

### 4.6 Post targets

**E26 · `GET /post_targets`** — senarai rata semua target; suapan kalendar dan paparan "ikut channel". Scope `posts:read`. Query: `channel_id`, `platform`, `set`, `status`, `error_class`, `post_id`, `from`/`to` (atas `scheduled_at`), `updated_since`, `limit`, `cursor`. Sort: `scheduled_at` (lalai), `-scheduled_at`, `-published_at`.

```json
{
    "data": [
        {
            "id": "pt_01jdqk2m9a",
            "post_id": "post_01jdqk2m8v",
            "channel_id": "ch_01jdq3f8ig",
            "platform": "instagram",
            "status": "scheduled",
            "text": null,
            "media": null,
            "scheduled_at": "2026-12-01T01:00:00Z",
            "published_at": null,
            "options": { "format": "reel" },
            "platform_post_id": null,
            "permalink": null,
            "attempts": 0,
            "next_attempt_at": null,
            "error": null,
            "created_at": "2026-11-25T08:14:02Z",
            "updated_at": "2026-11-25T08:14:02Z"
        }
    ],
    "next_cursor": null
}
```

**E27 · `PATCH /post_targets/{post_target_id}`** — ubah satu target sahaja (cth. seret dalam kalendar). Scope `posts:write`.

| Medan          | Jenis          | Nota                                     |
| -------------- | -------------- | ---------------------------------------- |
| `text`         | string \| null |                                          |
| `media`        | array \| null  |                                          |
| `scheduled_at` | timestamp      |                                          |
| `options`      | object         | Menggantikan keseluruhan objek `options` |

Respons `200`: PostTarget. Ralat: `invalid_state` (target `publishing`, `retrying` atau `published`), `preflight_failed`.

### 4.7 Batch

Satu baris = satu post. Sama dengan mod Batch dalam composer. Had: 5,000 baris per batch (sahkan semasa bina).

**E28 · `POST /batches`** — Scope `posts:write`. Baldi `batch_create`.

| Medan        | Jenis   | Wajib      | Nota                                                                                                                                                |
| ------------ | ------- | ---------- | --------------------------------------------------------------------------------------------------------------------------------------------------- |
| `rows`       | array   | Salah satu | Tatasusunan objek baris (jadual bawah)                                                                                                              |
| `csv`        | string  | Salah satu | Teks CSV dengan baris pengepala. Lajur = medan baris; `channels` dan `media_urls` dipisah `;`. Tak boleh bersama `rows`                             |
| `defaults`   | object  | Tidak      | `{ channel_ids, options_by_channel }` untuk baris yang tak menyatakannya                                                                            |
| `distribute` | enum    | Tidak      | `none` (lalai; baris tanpa `scheduled_at` jadi draft) atau `queue` (baris tanpa `scheduled_at` diagih ke slot queue seterusnya, ikut susunan baris) |
| `dry_run`    | boolean | Tidak      | `true` = semak sahaja, tiada post dicipta. Lalai `false`                                                                                            |

Baris:

| Medan           | Jenis        | Nota                                                     |
| --------------- | ------------ | -------------------------------------------------------- |
| `text`          | string       |                                                          |
| `channels`      | array string | `channel_id`. Kosong = guna `defaults.channel_ids`       |
| `scheduled_at`  | timestamp    |                                                          |
| `media_ids`     | array string | Media sedia ada                                          |
| `media_urls`    | array string | Diimport dulu; baris menunggu sehingga `ready`           |
| `title`, `link` | string       | Dipeta ke option `title` / `link` pada platform yang ada |

Respons `201`: objek Batch (diproses async).

```json
{
    "id": "bat_01jdqt6h2r",
    "status": "validating",
    "dry_run": false,
    "distribute": "queue",
    "counts": {
        "total": 500,
        "valid": 0,
        "invalid": 0,
        "created": 0,
        "failed": 0
    },
    "created_at": "2026-11-25T08:40:00Z",
    "completed_at": null
}
```

Baris tak sah **tidak** menggagalkan batch; baris sah tetap dicipta. Ralat: `payload_too_large`, `plan_limit_reached`, `validation_failed` (struktur CSV rosak, lebih had baris).

**E29 · `GET /batches/{batch_id}`** — Scope `posts:read`. `status`: `validating`, `processing` (mengimport media, mencipta post), `completed`, `failed` (ralat sistem; tiada baris dicipta).

```json
{
    "id": "bat_01jdqt6h2r",
    "status": "completed",
    "dry_run": false,
    "distribute": "queue",
    "counts": {
        "total": 500,
        "valid": 497,
        "invalid": 3,
        "created": 497,
        "failed": 0
    },
    "created_at": "2026-11-25T08:40:00Z",
    "completed_at": "2026-11-25T08:41:12Z"
}
```

**E30 · `GET /batches/{batch_id}/rows`** — keputusan per baris. Scope `posts:read`. Baldi `heavy`. Query: `status` (`valid`, `invalid`, `created`, `failed`), `limit`, `cursor`. Sort: `row` (tetap).

```json
{
    "data": [
        {
            "row": 14,
            "status": "invalid",
            "post_id": null,
            "scheduled_at": null,
            "issues": [
                {
                    "target_index": 0,
                    "channel_id": "ch_01jdq4x7tw",
                    "severity": "error",
                    "code": "text_too_long",
                    "field": "text",
                    "message": "Text is longer than this channel allows.",
                    "limit": 280,
                    "actual": 301
                }
            ]
        },
        {
            "row": 15,
            "status": "created",
            "post_id": "post_01jdqt7b3k",
            "scheduled_at": "2026-12-03T04:00:00Z",
            "issues": []
        }
    ],
    "next_cursor": "eyJyb3ciOjE1fQ"
}
```

### 4.8 Queue slots

Slot ialah jadual mingguan per channel, dalam timezone workspace.

**E31 · `GET /channels/{channel_id}/queue_slots`** — Scope `channels:read`.

```json
{
    "channel_id": "ch_01jdq3f8ig",
    "timezone": "Asia/Kuala_Lumpur",
    "slots": [
        { "weekday": 1, "time": "09:00" },
        { "weekday": 1, "time": "20:30" },
        { "weekday": 3, "time": "09:00" },
        { "weekday": 5, "time": "12:15" }
    ]
}
```

`weekday`: 1 = Isnin … 7 = Ahad (ISO 8601). `time`: `HH:MM`, 24 jam.

**E32 · `PUT /channels/{channel_id}/queue_slots`** — ganti keseluruhan jadual. Scope `channels:write`.

| Medan   | Jenis | Wajib | Nota                                                                           |
| ------- | ----- | ----- | ------------------------------------------------------------------------------ |
| `slots` | array | Ya    | `{ weekday, time }`. `[]` mengosongkan queue. Pendua ditolak (`invalid_value`) |

Respons `200`: bentuk sama dengan E31. Target yang dah dijadual kekal pada masanya; hanya penempatan baru ikut jadual baru.

**E33 · `GET /channels/{channel_id}/queue_slots/next`** — slot kosong seterusnya. Scope `channels:read`. Query: `count` (1–50, lalai 5), `from` (lalai sekarang).

```json
{
    "channel_id": "ch_01jdq3f8ig",
    "timezone": "Asia/Kuala_Lumpur",
    "data": [
        {
            "at": "2026-11-30T01:00:00Z",
            "local_time": "2026-11-30T09:00:00+08:00"
        },
        {
            "at": "2026-11-30T12:30:00Z",
            "local_time": "2026-11-30T20:30:00+08:00"
        }
    ]
}
```

Ralat: `no_queue_slots`.

### 4.9 Series (repeat)

Series dicipta dengan medan `repeat` pada `POST /posts`; post itu jadi templat. Setiap ulangan ialah Post baru dengan `series_id`, dijana sebelum masanya, dan melalui preflight sendiri.

`repeat` (dalam E17):

| Medan       | Jenis                            | Wajib | Nota                                                                                          |
| ----------- | -------------------------------- | ----- | --------------------------------------------------------------------------------------------- |
| `frequency` | `daily` \| `weekly` \| `monthly` | Ya    |                                                                                               |
| `interval`  | integer                          | Tidak | Setiap N unit. Lalai 1                                                                        |
| `weekdays`  | array integer                    | Tidak | 1–7; hanya untuk `weekly`                                                                     |
| `ends`      | object                           | Tidak | `{ type: "never" }` (lalai), `{ type: "after_count", count }`, atau `{ type: "on_date", at }` |

**E34 · `GET /series`** — Scope `posts:read`. Query: `status`, `channel_id`, `limit`, `cursor`. Sort: `next_run_at` (lalai), `-created_at`.

```json
{
    "data": [
        {
            "id": "ser_01jdqv3n8s",
            "template_post_id": "post_01jdqk2m8v",
            "status": "active",
            "frequency": "weekly",
            "interval": 1,
            "weekdays": [1],
            "time": "09:00",
            "timezone": "Asia/Kuala_Lumpur",
            "ends": { "type": "after_count", "count": 12, "at": null },
            "occurrences_created": 3,
            "next_run_at": "2026-12-07T01:00:00Z",
            "last_post_id": "post_01jdqw4c2m",
            "created_at": "2026-11-10T02:00:00Z",
            "updated_at": "2026-11-30T01:00:00Z"
        }
    ],
    "next_cursor": null
}
```

`status`: `active`, `paused`, `ended`.

**E35 · `PATCH /series/{series_id}`** — Scope `posts:write`.

| Medan                                       | Jenis                           | Nota                                           |
| ------------------------------------------- | ------------------------------- | ---------------------------------------------- |
| `status`                                    | `active` \| `paused` \| `ended` | `ended` muktamad                               |
| `frequency`, `interval`, `weekdays`, `ends` | seperti `repeat`                | Berkuat kuasa untuk ulangan akan datang sahaja |

Respons `200`: objek Series. Ralat: `invalid_state` (series dah `ended`).

### 4.10 Inbox

Empat jenis thread dalam satu model: `comment`, `dm`, `review`, `mention`. Perlukan kelayakan pelan Inbox.

**Objek Thread**

```json
{
    "id": "thr_01jdqx5p7q",
    "channel_id": "ch_01jdq3f8ig",
    "platform": "instagram",
    "kind": "comment",
    "status": "open",
    "snoozed_until": null,
    "assignee_member_id": "mem_01jdq2c4ed",
    "unread": true,
    "participant": {
        "name": "Siti Nur",
        "handle": "sitinur_",
        "avatar_url": "https://cdn.zenister.ai/p/8f2c.jpg"
    },
    "subject": {
        "post_target_id": "pt_01jdqk2m9a",
        "permalink": "https://www.instagram.com/reel/DCxyz123/",
        "text_preview": "Menu baharu minggu ini."
    },
    "rating": null,
    "message_count": 2,
    "last_message_preview": "Buka pukul berapa esok?",
    "last_message_at": "2026-12-01T03:12:44Z",
    "capabilities": ["reply", "like", "hide", "delete"],
    "created_at": "2026-12-01T03:10:02Z",
    "updated_at": "2026-12-01T03:12:44Z"
}
```

`status`: `open`, `snoozed`, `done`. `rating` (1–5) hanya untuk `review`. `subject` ialah post yang dikomen atau menyebut; `null` untuk DM. `capabilities` ikut platform dan jenis thread.

**Objek Message**

```json
{
    "id": "msg_01jdqx6t1w",
    "thread_id": "thr_01jdqx5p7q",
    "kind": "inbound",
    "text": "Buka pukul berapa esok?",
    "attachments": [],
    "author": { "type": "participant", "member_id": null, "name": "Siti Nur" },
    "status": "received",
    "error": null,
    "platform_message_id": "17912345678901234",
    "in_reply_to_platform_message_id": null,
    "sent_at": "2026-12-01T03:12:44Z",
    "created_at": "2026-12-01T03:12:46Z"
}
```

`kind`: `inbound`, `outbound`, `note` (nota dalaman, tak pernah dihantar ke platform). `author.type`: `participant`, `member`, `api_key`, `oauth_client`, `flow`. `status`: `received`, `sending`, `sent`, `failed`.

**E36 · `GET /threads`** — Scope `inbox:read`. Query: `kind`, `status`, `channel_id`, `platform`, `set`, `assignee_member_id` (ID atau `none`), `unread`, `q`, `from`/`to` (atas `last_message_at`), `updated_since`, `limit`, `cursor`. Sort: `-last_message_at` (lalai), `last_message_at`. Respons: `{ "data": [Thread], "next_cursor": "…" }`.

**E37 · `GET /threads/{thread_id}`** — Scope `inbox:read`. Respons: objek Thread.

**E38 · `PATCH /threads/{thread_id}`** — assign dan status dalam satu endpoint. Scope `inbox:write`.

| Medan                | Jenis                         | Nota                                                                                                |
| -------------------- | ----------------------------- | --------------------------------------------------------------------------------------------------- |
| `status`             | `open` \| `snoozed` \| `done` |                                                                                                     |
| `snoozed_until`      | timestamp                     | Wajib bila `status` ialah `snoozed`; thread kembali `open` pada masa itu atau bila mesej baru masuk |
| `assignee_member_id` | string \| null                | `null` = buang assign                                                                               |
| `unread`             | boolean                       |                                                                                                     |

Respons `200`: Thread. Ralat: `validation_failed` (`unknown_reference` bila ahli tiada akses ke channel itu).

**`POST /threads/sync`** — tarik semua channel workspace, atau satu (`channel_id`), sekarang tanpa tunggu giliran tarikan automatik. Scope `inbox:read`; key ujian dibenarkan (ia hanya membaca platform). Tarikan berjalan di latar: senaraikan thread semula selepas 10–20 saat. Sekali setiap 30 saat bagi setiap workspace, dikongsi dengan tool MCP `sync_inbox`; lebih awal → `429 rate_limited` dengan `retry_after` dan header `Retry-After`. Respons: `{ "queued": 2, "channel_id": null }` (`queued` = bilangan tarikan, satu bagi setiap channel dan jenis perbualan). Ralat: `resource_not_found` (channel bukan milik workspace).

**E39 · `GET /threads/{thread_id}/messages`** — mesej dan nota dalam satu aliran. Scope `inbox:read`. Query: `kind`, `limit`, `cursor`. Sort: `-created_at` (lalai), `created_at`. Respons: `{ "data": [Message], "next_cursor": null }`.

**E40 · `POST /threads/{thread_id}/messages`** — balas di platform. Scope `inbox:write`.

| Medan            | Jenis            | Wajib     | Nota                                                   |
| ---------------- | ---------------- | --------- | ------------------------------------------------------ |
| `text`           | string           | Bersyarat | Wajib kecuali `saved_reply_id` diberi                  |
| `saved_reply_id` | string           | Tidak     | Guna teks saved reply; `text` (kalau ada) mengatasinya |
| `reply_to_message_id` | string      | Tidak     | Mesej inbound (`msg_…`) dalam thread ini yang dijawab; di komen, balasan masuk di bawah komen itu. Lalai: mesej inbound terbaru |
| `media_ids`      | array string     | Tidak     | Hanya di platform/jenis yang sokong lampiran           |
| `set_status`     | `open` \| `done` | Tidak     | Tukar status thread selepas balas                      |

Respons `201`: Message dengan `kind: "outbound"`, `status: "sending"`. Penghantaran async; gagal → `message.failed`. Ralat: `capability_not_supported` (thread tiada `reply`), `reply_window_closed`, `channel_reconnect_required`, `media_not_ready`.

**E41 · `POST /threads/{thread_id}/notes`** — nota dalaman. Scope `inbox:write`.

| Medan  | Jenis  | Wajib | Nota              |
| ------ | ------ | ----- | ----------------- |
| `text` | string | Ya    | Maks 5,000 aksara |

Respons `201`: Message dengan `kind: "note"`, `status: "sent"`.

**E42 · `GET /saved_replies`** — Scope `inbox:read`. Query: `q`, `limit`, `cursor`. Sort: `title` (lalai), `-created_at`.

```json
{
    "data": [
        {
            "id": "rep_01jdqy2k5h",
            "title": "Waktu operasi",
            "text": "Kami buka setiap hari, 8 pagi hingga 10 malam.",
            "created_by": "mem_01jdq1b7ow",
            "created_at": "2026-11-02T06:00:00Z",
            "updated_at": "2026-11-02T06:00:00Z"
        }
    ],
    "next_cursor": null
}
```

**E43 · `POST /saved_replies`** — Scope `inbox:write`.

| Medan   | Jenis  | Wajib | Nota                 |
| ------- | ------ | ----- | -------------------- |
| `title` | string | Ya    | Unik dalam workspace |
| `text`  | string | Ya    |                      |

Respons `201`: objek SavedReply. Ralat: `already_exists`.

**E44 · `DELETE /saved_replies/{saved_reply_id}`** — Scope `inbox:write`. Respons `204`. Ralat: `resource_in_use` (dirujuk oleh flow aktif).

### 4.11 Insights

Metrik seragam untuk semua platform: `impressions`, `reach`, `engagement`, `clicks`, `followers`. Platform yang tak beri sesuatu metrik pulangkan `null`, bukan `0`. Data datang dari snapshot sync harian; `synced_at` beritahu kesegarannya. Hari dikira dalam timezone workspace. Semua endpoint di sini: scope `insights:read`, baldi `heavy`, julat `from`/`to` maksimum 366 hari, lalai 30 hari terakhir.

**E45 · `GET /insights/overview`** — Query: `from`, `to`, `channel_id`, `platform`, `set`.

```json
{
    "from": "2026-10-26T16:00:00Z",
    "to": "2026-11-25T16:00:00Z",
    "timezone": "Asia/Kuala_Lumpur",
    "synced_at": "2026-11-25T02:00:00Z",
    "totals": {
        "impressions": 184200,
        "reach": 96150,
        "engagement": 7312,
        "clicks": 1840,
        "followers": 12480
    },
    "previous": {
        "impressions": 151900,
        "reach": 88020,
        "engagement": 6105,
        "clicks": 1502,
        "followers": 12130
    },
    "posts_published": 42,
    "daily": [
        {
            "date": "2026-11-24",
            "impressions": 6120,
            "reach": 3310,
            "engagement": 244,
            "clicks": 61,
            "followers": 12471
        }
    ]
}
```

`previous` = tempoh sama panjang sejurus sebelum `from`.

**E46 · `GET /insights/channels/{channel_id}`** — Query: `from`, `to`. Bentuk sama dengan E45 ditambah `channel_id`, `platform` dan `follower_change`.

```json
{
    "channel_id": "ch_01jdq3f8ig",
    "platform": "instagram",
    "from": "2026-10-26T16:00:00Z",
    "to": "2026-11-25T16:00:00Z",
    "timezone": "Asia/Kuala_Lumpur",
    "synced_at": "2026-11-25T02:00:00Z",
    "totals": {
        "impressions": 92110,
        "reach": 51230,
        "engagement": 4120,
        "clicks": null,
        "followers": 8140
    },
    "previous": {
        "impressions": 80440,
        "reach": 47100,
        "engagement": 3608,
        "clicks": null,
        "followers": 7985
    },
    "follower_change": 155,
    "posts_published": 18,
    "daily": []
}
```

**E47 · `GET /insights/posts`** — jadual prestasi per post target. Query: `from`/`to` (atas `published_at`), `channel_id`, `platform`, `set`, `limit`, `cursor`. Sort: `-published_at` (lalai), `-impressions`, `-reach`, `-engagement`, `-clicks`.

```json
{
    "data": [
        {
            "post_target_id": "pt_01jdqk2m9a",
            "post_id": "post_01jdqk2m8v",
            "channel_id": "ch_01jdq3f8ig",
            "platform": "instagram",
            "text_preview": "Menu baharu minggu ini.",
            "permalink": "https://www.instagram.com/reel/DCxyz123/",
            "published_at": "2026-12-01T01:00:07Z",
            "synced_at": "2026-12-02T02:00:00Z",
            "metrics": {
                "impressions": 5210,
                "reach": 3120,
                "engagement": 388,
                "clicks": null
            }
        }
    ],
    "next_cursor": null
}
```

**E48 · `GET /insights/best_times`** — masa terbaik ikut sejarah engagement. Query: `channel_id`, `platform`, `set`, `from`, `to` (lalai 90 hari).

```json
{
    "timezone": "Asia/Kuala_Lumpur",
    "sample_size": 164,
    "metric": "engagement",
    "data": [
        { "weekday": 5, "hour": 12, "score": 1.0, "posts": 9 },
        { "weekday": 1, "hour": 9, "score": 0.86, "posts": 14 },
        { "weekday": 3, "hour": 20, "score": 0.81, "posts": 11 }
    ]
}
```

`weekday` dan `hour` dalam timezone workspace. `score` dinormal 0–1. `sample_size` kecil bermaksud cadangan lemah; ambang minimum: sahkan semasa bina.

**E49 · `GET /insights/export`** — CSV. Query: `report` (`overview`, `channel`, `posts`; wajib), `channel_id` (wajib untuk `channel`), `from`, `to`, `platform`, `set`. Respons `200` dengan `Content-Type: text/csv; charset=utf-8` dan `Content-Disposition: attachment`. Ralat masih `application/problem+json`.

```csv
date,impressions,reach,engagement,clicks,followers
2026-11-24,6120,3310,244,61,12471
```

### 4.12 Flows

Automation linear _Bila → Jika → Buat_. Tiada graf, tiada cabang.

**Objek Flow**

```json
{
    "id": "flow_01jdqz4m6e",
    "name": "Blog baharu ke queue",
    "enabled": true,
    "trigger": {
        "type": "source_item_found",
        "config": { "source_id": "src_01jdqz1a3b" }
    },
    "conditions": [
        { "field": "item.title", "operator": "contains", "value": "resipi" }
    ],
    "actions": [
        {
            "type": "create_post",
            "config": {
                "schedule_mode": "queue",
                "channel_ids": ["ch_01jdq3f8ig", "ch_01jdq4x7tw"],
                "text_template": "{{item.title}} {{item.url}}",
                "include_image": true
            }
        }
    ],
    "last_run_at": "2026-11-24T05:10:00Z",
    "disabled_reason": null,
    "created_at": "2026-11-01T04:00:00Z",
    "updated_at": "2026-11-24T05:10:00Z"
}
```

| `trigger.type`            | Bila                        | `config`                                                                     |
| ------------------------- | --------------------------- | ---------------------------------------------------------------------------- |
| `source_item_found`       | Item RSS baru               | `source_id`                                                                  |
| `message_keyword_matched` | Komen atau DM padan keyword | `channel_ids`, `kinds` (`comment`, `dm`), `keywords`, `match` (`any`, `all`) |
| `post_published`          | Post target terbit          | `channel_ids` (kosong = semua)                                               |
| `post_failed`             | Post target gagal           | `channel_ids`, `error_classes`                                               |

`conditions[]`: `{ field, operator, value }`; `operator`: `equals`, `not_equals`, `contains`, `not_contains`, `matches`, `greater_than`, `less_than`. Semua syarat mesti benar (DAN).

| `actions[].type`    | Buat                                             | `config`                                                                                                           |
| ------------------- | ------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------ |
| `create_post`       | Cipta post dari templat                          | `schedule_mode` (`draft`, `queue`, `at_offset`), `offset_minutes`, `channel_ids`, `text_template`, `include_image` |
| `reply_comment`     | Balas komen pencetus                             | `text` atau `saved_reply_id`                                                                                       |
| `send_dm`           | Hantar DM kepada pengirim                        | `text` atau `saved_reply_id`                                                                                       |
| `add_first_comment` | Komen pertama pada post yang baru terbit         | `text`                                                                                                             |
| `repost_after`      | Terbit semula selepas N jam                      | `hours`                                                                                                            |
| `delete_after`      | Padam post di platform selepas tempoh            | `hours` atau `at`                                                                                                  |
| `send_webhook`      | `POST` ke URL (ditandatangan seperti bahagian 5) | `url`                                                                                                              |
| `notify`            | Notifikasi dalam app / email                     | `member_ids`, `channels` (`in_app`, `email`)                                                                       |

Tindakan dijalankan ikut susunan; yang gagal menghentikan run. Tindakan yang tak disokong platform pencetus ditolak semasa simpan (`capability_not_supported`).

**E50 · `GET /flows`** — Scope `flows:read`. Query: `enabled`, `trigger_type`, `limit`, `cursor`. Sort: `name` (lalai), `-last_run_at`. Respons: `{ "data": [Flow], "next_cursor": null }`.

**E51 · `POST /flows`** — Scope `flows:write`.

| Medan        | Jenis   | Wajib | Nota               |
| ------------ | ------- | ----- | ------------------ |
| `name`       | string  | Ya    |                    |
| `trigger`    | object  | Ya    | `{ type, config }` |
| `conditions` | array   | Tidak | Lalai `[]`         |
| `actions`    | array   | Ya    | 1–10 tindakan      |
| `enabled`    | boolean | Tidak | Lalai `false`      |

Respons `201`: Flow. Ralat: `capability_not_supported`, `plan_limit_reached` (`limit: "active_flows"`, hanya bila `enabled: true`).

**E52 · `GET /flows/{flow_id}`** — Scope `flows:read`. Respons: Flow.

**E53 · `PATCH /flows/{flow_id}`** — Scope `flows:write`. Body: `name`, `trigger`, `conditions`, `actions` (setiap satu menggantikan keseluruhan nilainya). `enabled` tak diterima di sini; guna E55/E56. Respons `200`: Flow. Ralat: `capability_not_supported`.

**E54 · `DELETE /flows/{flow_id}`** — Scope `flows:write`. Respons `204`. Sejarah run kekal 90 hari.

**E55 · `POST /flows/{flow_id}/enable`** — Scope `flows:write`. Body: `{}`. Respons `200`: Flow dengan `enabled: true`. Idempoten. Ralat: `plan_limit_reached` (`limit: "active_flows"`), `channel_reconnect_required`.

**E56 · `POST /flows/{flow_id}/disable`** — Scope `flows:write`. Body: `{}`. Respons `200`: Flow dengan `enabled: false`. Idempoten. Run yang sedang jalan dibiar habis.

**E57 · `GET /flows/{flow_id}/runs`** — setiap run direkod. Scope `flows:read`. Query: `status`, `from`/`to` (atas `started_at`), `limit`, `cursor`. Sort: `-started_at` (tetap).

```json
{
    "data": [
        {
            "id": "run_01jdr0b8c4",
            "flow_id": "flow_01jdqz4m6e",
            "status": "succeeded",
            "trigger": {
                "type": "source_item_found",
                "summary": "New item: Resipi kopi susu gula apong"
            },
            "steps": [
                {
                    "index": 0,
                    "type": "create_post",
                    "status": "succeeded",
                    "output": { "post_id": "post_01jdr0c2x9" },
                    "error": null
                }
            ],
            "started_at": "2026-11-24T05:10:00Z",
            "finished_at": "2026-11-24T05:10:02Z"
        }
    ],
    "next_cursor": null
}
```

`status`: `running`, `succeeded`, `failed`, `skipped` (syarat tak dipenuhi). `steps[].error` guna bentuk `{ code, message }`.

### 4.13 Sources (RSS)

**E58 · `GET /sources`** — Scope `flows:read`. Query: `status`, `limit`, `cursor`. Sort: `title` (lalai), `-created_at`.

```json
{
    "data": [
        {
            "id": "src_01jdqz1a3b",
            "type": "rss",
            "url": "https://blog.example.com/feed.xml",
            "title": "Blog Kedai Kopi Aman",
            "status": "active",
            "check_interval_minutes": 15,
            "last_checked_at": "2026-11-25T08:00:00Z",
            "last_item_at": "2026-11-24T05:09:31Z",
            "error": null,
            "used_by_flow_ids": ["flow_01jdqz4m6e"],
            "created_at": "2026-11-01T03:58:00Z",
            "updated_at": "2026-11-25T08:00:00Z"
        }
    ],
    "next_cursor": null
}
```

`status`: `active`, `failing` (suapan gagal dibaca berulang kali; `error` diisi).

**E59 · `POST /sources`** — Scope `flows:write`. Suapan dibaca sekali semasa cipta untuk pengesahan; item sedia ada **tidak** mencetus flow.

| Medan   | Jenis          | Wajib | Nota                     |
| ------- | -------------- | ----- | ------------------------ |
| `url`   | string (https) | Ya    | URL suapan RSS atau Atom |
| `title` | string         | Tidak | Lalai: tajuk suapan      |

Respons `201`: objek Source. Ralat: `already_exists`, `validation_failed` (`invalid_value` bila URL bukan suapan yang sah).

**E60 · `DELETE /sources/{source_id}`** — Scope `flows:write`. Respons `204`. Ralat: `resource_in_use` (dipakai oleh flow; `used_by` senaraikan ID flow).

### 4.14 Webhooks (pengurusan)

Kontrak penghantaran dan senarai event di bahagian 5. Maksimum 20 endpoint per workspace.

**Objek WebhookEndpoint**

```json
{
    "id": "wh_01jdr1e5g7",
    "url": "https://example.com/hooks/zenister",
    "description": "Server produksi",
    "status": "enabled",
    "disabled_reason": null,
    "events": ["post.published", "post.failed", "post_target.failed"],
    "channel_ids": null,
    "livemode": true,
    "last_success_at": "2026-11-25T08:02:49Z",
    "last_failure_at": null,
    "consecutive_failures": 0,
    "created_at": "2026-11-20T02:00:00Z",
    "updated_at": "2026-11-25T08:02:49Z"
}
```

`status`: `enabled`, `paused` (oleh pengguna), `disabled` (oleh sistem; lihat 5.5). `secret` (`whsec_…`) dijana Zenister dan hanya muncul dalam respons cipta dan bila diputar.

**E61 · `GET /webhooks`** — Scope `webhooks:read`. Query: `status`, `limit`, `cursor`. Sort: `-created_at` (tetap). Respons: `{ "data": [WebhookEndpoint], "next_cursor": null }`.

**E62 · `POST /webhooks`** — Scope `webhooks:write`.

| Medan         | Jenis                | Wajib | Nota                                                        |
| ------------- | -------------------- | ----- | ----------------------------------------------------------- |
| `url`         | string (https)       | Ya    | Hos awam sahaja; alamat dalaman/loopback ditolak            |
| `events`      | array string         | Ya    | Nama event dari 5.2, atau `["*"]` untuk semua               |
| `description` | string               | Tidak |                                                             |
| `channel_ids` | array string \| null | Tidak | Hanya hantar event yang berkait channel ini. `null` = semua |

Respons `201`: WebhookEndpoint ditambah `"secret": "whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw"`. Ralat: `already_exists` (URL sama), `plan_limit_reached`.

**E63 · `PATCH /webhooks/{webhook_id}`** — Scope `webhooks:write`.

| Medan                                         | Jenis                 | Nota                                                                                                                                     |
| --------------------------------------------- | --------------------- | ---------------------------------------------------------------------------------------------------------------------------------------- |
| `url`, `events`, `description`, `channel_ids` | seperti E62           |                                                                                                                                          |
| `status`                                      | `enabled` \| `paused` | `enabled` juga menghidupkan semula endpoint yang `disabled` dan set semula kiraan gagal                                                  |
| `rotate_secret`                               | boolean               | `true` menjana secret baru (dipulangkan sekali). Secret lama kekal sah 24 jam; dalam tempoh itu `webhook-signature` bawa dua tandatangan |

Respons `200`: WebhookEndpoint (dengan `secret` hanya bila diputar).

**E64 · `DELETE /webhooks/{webhook_id}`** — Scope `webhooks:write`. Respons `204`.

**E65 · `GET /webhooks/{webhook_id}/deliveries`** — log cubaan, disimpan 30 hari. Scope `webhooks:read`. Query: `status` (`succeeded`, `failed`, `pending`), `event_type`, `event_id`, `from`/`to` (atas `created_at`), `limit`, `cursor`. Sort: `-created_at` (tetap).

```json
{
    "data": [
        {
            "id": "dlv_01jdr2h9k3",
            "webhook_id": "wh_01jdr1e5g7",
            "event_id": "evt_01jdr2h8a1",
            "event_type": "post.published",
            "status": "failed",
            "attempt": 3,
            "response_status": 503,
            "response_body_preview": "upstream unavailable",
            "duration_ms": 412,
            "error": null,
            "next_attempt_at": "2026-12-01T01:12:37Z",
            "created_at": "2026-12-01T01:02:37Z"
        }
    ],
    "next_cursor": null
}
```

Satu baris per cubaan. `error` diisi untuk kegagalan rangkaian: `timeout`, `connection_failed`, `tls_error`, `dns_error`.

**E66 · `POST /webhooks/{webhook_id}/deliveries/{delivery_id}/redeliver`** — hantar semula event itu, bait demi bait, dengan `webhook-id` asal dan `webhook-timestamp` baru. Scope `webhooks:write`. Body: `{}`. Respons `201`: baris penghantaran baru (`status: "pending"`). Ralat: `invalid_state` (endpoint `disabled` atau `paused`).

**E67 · `POST /webhooks/{webhook_id}/test`** — hantar satu event contoh, secara segerak, tanpa cubaan semula. Scope `webhooks:write`.

| Medan        | Jenis  | Wajib | Nota                                                                            |
| ------------ | ------ | ----- | ------------------------------------------------------------------------------- |
| `event_type` | string | Tidak | Lalai `webhook.test`. Event lain dihantar dengan data contoh dan `"test": true` |

Respons `200`: baris penghantaran dengan keputusan sebenar (`succeeded` atau `failed`). Endpoint yang gagal menjawab bukan ralat API; baca `status`.

---

## 5. Webhooks

### 5.1 Sampul event

```json
{
    "id": "evt_01jdr2h8a1",
    "type": "post.published",
    "created_at": "2026-12-01T01:00:09Z",
    "workspace_id": "ws_01jdq1a2ws",
    "livemode": true,
    "test": false,
    "data": {}
}
```

- `id` dicipta sekali per event dan sama pada semua endpoint, cubaan semula dan hantar semula. Dedup atas `id`.
- `data` bawa objek dalam bentuk yang **sama persis** dengan respons REST (Post, PostTarget, Channel, …). Tiada bentuk khas webhook.
- Penghantaran sekurang-kurangnya sekali. Susunan **tidak dijamin**; guna `created_at` dan `updated_at` objek untuk tentukan mana lebih baru.

### 5.2 Senarai event (21)

| Event                        | Bila                                                                              | `data`                                      |
| ---------------------------- | --------------------------------------------------------------------------------- | ------------------------------------------- |
| `post.scheduled`             | Post masuk status `scheduled` (dicipta, draft dijadualkan, ulangan series dijana) | `post`                                      |
| `post.published`             | Semua target terbit                                                               | `post`                                      |
| `post.partial`               | Semua target muktamad; ada terbit, ada gagal                                      | `post`                                      |
| `post.failed`                | Semua target gagal                                                                | `post`                                      |
| `post_target.published`      | Satu target terbit, tanpa tunggu yang lain                                        | `post_target`                               |
| `post_target.failed`         | Satu target `failed` (muktamad; `retrying` tak dihantar)                          | `post_target`                               |
| `channel.connected`          | Channel disambung atau disambung semula                                           | `channel`, `connect_link_id`, `reconnected` |
| `channel.reconnect_required` | Token/kebenaran rosak; channel perlukan tindakan                                  | `channel`, `reason`, `reconnect_url`        |
| `channel.disconnected`       | Channel diputuskan (oleh pengguna atau di platform)                               | `channel`, `initiated_by`                   |
| `media.ready`                | Media lulus pemprosesan                                                           | `media`                                     |
| `media.failed`               | Media gagal diproses atau diimport                                                | `media`                                     |
| `batch.completed`            | Batch habis diproses (termasuk dry run)                                           | `batch`                                     |
| `thread.created`             | Thread inbox baru                                                                 | `thread`                                    |
| `thread.updated`             | Status atau assign berubah                                                        | `thread`, `changes`                         |
| `message.received`           | Mesej masuk (komen, DM, review, mention)                                          | `message`, `thread`                         |
| `message.failed`             | Balasan gagal dihantar ke platform                                                | `message`, `thread`                         |
| `insights.synced`            | Kitaran sync insights satu channel selesai                                        | `channel_id`, `synced_at`, `posts_updated`  |
| `flow_run.succeeded`         | Run flow selesai                                                                  | `flow_run`                                  |
| `flow_run.failed`            | Run flow gagal                                                                    | `flow_run`                                  |
| `usage.limit_reached`        | Meter pelan mencapai 100%                                                         | `limit`, `used`, `allowed`                  |
| `webhook.test`               | Dihantar oleh E67                                                                 | `message`                                   |

Tepat satu daripada `post.published` / `post.partial` / `post.failed` dihantar bagi setiap kitaran terbit. `retry` yang berjaya kemudian menghantar event rollup baru.

### 5.3 Contoh `data`

Objek dipendekkan; bentuk penuh sama dengan bahagian 3 dan 4.

`post.scheduled`, `post.published`, `post.partial`, `post.failed`:

```json
{
    "post": {
        "id": "post_01jdqk2m8v",
        "status": "partial",
        "text": "Menu baharu minggu ini. Jumpa di kedai!",
        "scheduled_at": "2026-12-01T01:00:00Z",
        "published_at": "2026-12-01T01:00:07Z",
        "metadata": { "campaign": "dec-menu" },
        "targets": [
            {
                "id": "pt_01jdqk2m9a",
                "channel_id": "ch_01jdq3f8ig",
                "platform": "instagram",
                "status": "published",
                "permalink": "https://www.instagram.com/reel/DCxyz123/",
                "error": null
            },
            {
                "id": "pt_01jdqk2m9b",
                "channel_id": "ch_01jdq5k2li",
                "platform": "linkedin",
                "status": "failed",
                "permalink": null,
                "error": {
                    "class": "reconnect_required",
                    "code": "token_revoked",
                    "message": "The connection to this LinkedIn page was revoked."
                }
            }
        ]
    }
}
```

`post_target.published`, `post_target.failed`:

```json
{
    "post_target": {
        "id": "pt_01jdqk2m9b",
        "post_id": "post_01jdqk2m8v",
        "channel_id": "ch_01jdq5k2li",
        "platform": "linkedin",
        "status": "failed",
        "attempts": 1,
        "platform_post_id": null,
        "permalink": null,
        "error": {
            "class": "reconnect_required",
            "code": "token_revoked",
            "message": "The connection to this LinkedIn page was revoked.",
            "action_url": "https://app.zenister.ai/channels/ch_01jdq5k2li/reconnect",
            "occurred_at": "2026-12-01T01:00:03Z"
        }
    }
}
```

`channel.connected`:

```json
{
    "channel": {
        "id": "ch_01jdq3f8ig",
        "platform": "instagram",
        "name": "Kedai Kopi Aman",
        "handle": "kedaikopiaman",
        "status": "active",
        "sets": ["Klien A"]
    },
    "connect_link_id": "cl_01jdqp2c7k",
    "reconnected": false
}
```

`channel.reconnect_required`:

```json
{
    "channel": {
        "id": "ch_01jdq5k2li",
        "platform": "linkedin",
        "name": "Kedai Kopi Aman",
        "status": "reconnect_required"
    },
    "reason": "token_revoked",
    "reconnect_url": "https://app.zenister.ai/channels/ch_01jdq5k2li/reconnect"
}
```

`channel.disconnected`:

```json
{
    "channel": {
        "id": "ch_01jdq5k2li",
        "platform": "linkedin",
        "name": "Kedai Kopi Aman",
        "status": "disconnected"
    },
    "initiated_by": "member"
}
```

`initiated_by`: `member`, `api`, `platform`.

`media.ready`, `media.failed`:

```json
{
    "media": {
        "id": "med_01jdqh7t3c",
        "status": "failed",
        "kind": "video",
        "filename": "latte-reel.mp4",
        "error": {
            "code": "unsupported_format",
            "message": "The video codec is not supported."
        }
    }
}
```

`batch.completed`:

```json
{
    "batch": {
        "id": "bat_01jdqt6h2r",
        "status": "completed",
        "dry_run": false,
        "counts": {
            "total": 500,
            "valid": 497,
            "invalid": 3,
            "created": 497,
            "failed": 0
        },
        "completed_at": "2026-11-25T08:41:12Z"
    }
}
```

`thread.created`:

```json
{
    "thread": {
        "id": "thr_01jdqx5p7q",
        "channel_id": "ch_01jdq3f8ig",
        "platform": "instagram",
        "kind": "comment",
        "status": "open",
        "assignee_member_id": null,
        "participant": { "name": "Siti Nur", "handle": "sitinur_" },
        "last_message_preview": "Nampak sedap!"
    }
}
```

`thread.updated`:

```json
{
    "thread": {
        "id": "thr_01jdqx5p7q",
        "kind": "comment",
        "status": "done",
        "assignee_member_id": "mem_01jdq2c4ed"
    },
    "changes": {
        "status": { "from": "open", "to": "done" },
        "assignee_member_id": { "from": null, "to": "mem_01jdq2c4ed" }
    }
}
```

`message.received`, `message.failed`:

```json
{
    "message": {
        "id": "msg_01jdqx6t1w",
        "thread_id": "thr_01jdqx5p7q",
        "kind": "inbound",
        "text": "Buka pukul berapa esok?",
        "attachments": [],
        "author": { "type": "participant", "name": "Siti Nur" },
        "status": "received",
        "error": null,
        "sent_at": "2026-12-01T03:12:44Z"
    },
    "thread": {
        "id": "thr_01jdqx5p7q",
        "channel_id": "ch_01jdq3f8ig",
        "platform": "instagram",
        "kind": "comment",
        "status": "open"
    }
}
```

Untuk `message.failed`, `message.kind` ialah `outbound`, `status` ialah `failed`, dan `error` berbentuk `{ class, code, message }` dengan kelas yang sama seperti 3.5.

`insights.synced`:

```json
{
    "channel_id": "ch_01jdq3f8ig",
    "synced_at": "2026-11-25T02:00:00Z",
    "posts_updated": 18
}
```

`flow_run.succeeded`, `flow_run.failed`:

```json
{
    "flow_run": {
        "id": "run_01jdr0b8c5",
        "flow_id": "flow_01jdqz4m6e",
        "status": "failed",
        "trigger": {
            "type": "source_item_found",
            "summary": "New item: Promosi hujung tahun"
        },
        "steps": [
            {
                "index": 0,
                "type": "create_post",
                "status": "failed",
                "output": null,
                "error": {
                    "code": "preflight_failed",
                    "message": "Text is longer than one channel allows."
                }
            }
        ],
        "started_at": "2026-11-25T05:10:00Z",
        "finished_at": "2026-11-25T05:10:01Z"
    }
}
```

`usage.limit_reached`:

```json
{
    "limit": "posts_per_month",
    "used": 1000,
    "allowed": 1000,
    "upgrade_url": "https://app.zenister.ai/settings/billing"
}
```

`webhook.test`:

```json
{ "message": "This is a test event from Zenister." }
```

### 5.4 Tandatangan (Standard Webhooks)

Setiap penghantaran ialah `POST` dengan `Content-Type: application/json`, `User-Agent: Zenister-Webhooks/1`, dan tiga header:

| Header              | Nilai                                                                    |
| ------------------- | ------------------------------------------------------------------------ |
| `webhook-id`        | ID event (`evt_…`). Sama pada setiap cubaan dan hantar semula            |
| `webhook-timestamp` | Saat Unix bagi **cubaan ini**                                            |
| `webhook-signature` | `v1,<base64>`; boleh ada beberapa, dipisah ruang (semasa putaran secret) |

Kandungan yang ditandatangan ialah `{webhook-id}.{webhook-timestamp}.{raw body}`. Algoritma: HMAC-SHA256, kunci = bait hasil nyahkod base64 bahagian secret selepas `whsec_`, keputusan dikod base64.

Penerima mesti:

1. Guna **body mentah** (bait asal), bukan JSON yang dah diurai dan disiri semula.
2. Tolak kalau `webhook-timestamp` lebih 5 minit dari masa sekarang (halang replay).
3. Banding dengan fungsi masa-malar.
4. Dedup atas `webhook-id`.
5. Jawab `2xx` dalam 10 saat; buat kerja berat selepas itu.

PHP:

```php
<?php

function verifyZenisterWebhook(string $rawBody, string $id, string $timestamp, string $signatureHeader, string $secret, int $tolerance = 300): array
{
    if ($id === '' || $signatureHeader === '' || !ctype_digit($timestamp)) {
        throw new RuntimeException('Missing webhook headers.');
    }
    if (abs(time() - (int) $timestamp) > $tolerance) {
        throw new RuntimeException('Webhook timestamp is outside the tolerance window.');
    }

    $key = base64_decode(substr($secret, strlen('whsec_')), true);
    if ($key === false) {
        throw new RuntimeException('Invalid webhook secret.');
    }
    $expected = base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$rawBody}", $key, true));

    foreach (explode(' ', $signatureHeader) as $candidate) {
        [$version, $signature] = array_pad(explode(',', $candidate, 2), 2, '');
        if ($version === 'v1' && hash_equals($expected, $signature)) {
            return json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        }
    }

    throw new RuntimeException('Webhook signature does not match.');
}

// Laravel: gunakan $request->getContent() untuk body mentah.
$event = verifyZenisterWebhook(
    $request->getContent(),
    (string) $request->header('webhook-id'),
    (string) $request->header('webhook-timestamp'),
    (string) $request->header('webhook-signature'),
    config('services.zenister.webhook_secret'),
);
```

Node:

```js
import { createHmac, timingSafeEqual } from 'node:crypto';

// rawBody mesti string body mentah, cth. express.raw({ type: 'application/json' }) lalu req.body.toString('utf8').
export function verifyZenisterWebhook(
    rawBody,
    headers,
    secret,
    toleranceSeconds = 300,
) {
    const id = headers['webhook-id'];
    const timestamp = headers['webhook-timestamp'];
    const signatureHeader = headers['webhook-signature'];
    if (!id || !signatureHeader || !/^\d+$/.test(String(timestamp))) {
        throw new Error('Missing webhook headers.');
    }
    if (
        Math.abs(Math.floor(Date.now() / 1000) - Number(timestamp)) >
        toleranceSeconds
    ) {
        throw new Error('Webhook timestamp is outside the tolerance window.');
    }

    const key = Buffer.from(secret.slice('whsec_'.length), 'base64');
    const expected = createHmac('sha256', key)
        .update(`${id}.${timestamp}.${rawBody}`)
        .digest();

    for (const candidate of String(signatureHeader).split(' ')) {
        const [version, signature] = candidate.split(',');
        if (version !== 'v1' || !signature) continue;
        const given = Buffer.from(signature, 'base64');
        if (
            given.length === expected.length &&
            timingSafeEqual(given, expected)
        ) {
            return JSON.parse(rawBody);
        }
    }

    throw new Error('Webhook signature does not match.');
}
```

### 5.5 Cubaan semula & auto-disable

Berjaya = sebarang `2xx` dalam 10 saat. Selain itu (bukan-`2xx`, timeout, ralat sambungan/TLS/DNS) dikira gagal dan dicuba lagi. Redirect tak diikut.

| Cubaan | Tunggu selepas cubaan sebelum | Masa berlalu (anggaran) |
| ------ | ----------------------------- | ----------------------- |
| 1      | serta-merta                   | 0                       |
| 2      | 30 saat                       | 30 saat                 |
| 3      | 2 minit                       | 2.5 minit               |
| 4      | 10 minit                      | 12.5 minit              |
| 5      | 1 jam                         | 1 jam 12 minit          |
| 6      | 4 jam                         | 5 jam 12 minit          |
| 7      | 12 jam                        | 17 jam 12 minit         |
| 8      | 24 jam                        | 41 jam 12 minit         |

- Setiap tunggu ditambah jitter sehingga 10%.
- `429` atau `503` dengan `Retry-After`: masa itu dipakai kalau lebih panjang daripada jadual (maksimum 1 jam).
- `410 Gone`: endpoint terus `disabled` (`disabled_reason: "gone"`), tiada cubaan lagi.
- Selepas cubaan ke-8 gagal, event ditanda habis. Ia masih boleh dihantar semula secara manual (E66) selama 30 hari.

**Auto-disable.** Endpoint ditukar ke `disabled` (`disabled_reason: "consecutive_failures"`) bila **kedua-dua** benar: tiada satu pun penghantaran berjaya selama 5 hari, dan sekurang-kurangnya 10 event dah habis kesemua 8 cubaan dalam tempoh itu. Owner dan Admin dapat email amaran pada hari ke-2 dan email kedua bila endpoint dimatikan. Sebarang kejayaan set semula `consecutive_failures`. Hidupkan semula dengan `PATCH` `status: "enabled"`. Event yang berlaku semasa `disabled` atau `paused` **tidak** dibarisgilirkan; padankan semula melalui `GET` dengan `updated_since`.

---

## 6. MCP server

### 6.1 Endpoint

| Perkara     | Nilai                                                                                                            |
| ----------- | ---------------------------------------------------------------------------------------------------------------- |
| URL         | `https://api.zenister.ai/mcp`                                                                                    |
| Transport   | Streamable HTTP                                                                                                  |
| Pelaksanaan | `laravel/mcp` dalam app yang sama; setiap tool memanggil satu Action                                             |
| Auth        | OAuth 2.1 (disyorkan), atau API key sebagai `Bearer` untuk agen tanpa pelayar                                    |
| Kelayakan   | Pelan mesti ada akses MCP (`feature_not_in_plan` kalau tiada). Panggilan tool dikira dalam `api_calls_per_month` |

Tiada mod stdio berasingan dan tiada tool "generik" yang memanggil endpoint sewenang-wenang. Katalog ialah 39 tool di bawah, semuanya disenarai dalam `tools/list`. Tiada `search_tools`.

### 6.2 Aliran OAuth 2.1 (ringkas)

1. Client panggil `/mcp` tanpa token → `401` dengan `WWW-Authenticate: Bearer resource_metadata="https://api.zenister.ai/.well-known/oauth-protected-resource"`.
2. Client baca metadata resource (RFC 9728), kemudian metadata authorization server di `/.well-known/oauth-authorization-server` (RFC 8414).
3. Client daftar diri melalui dynamic client registration (RFC 7591). Redirect yang diterima: `https`, loopback, atau skema app.
4. Authorization code + **PKCE S256** (wajib), dengan parameter `resource=https://api.zenister.ai/mcp` (RFC 8707).
5. Di skrin izin, pengguna log masuk, **pilih satu workspace**, dan luluskan scope (perbendaharaan kata sama dengan 1.3). Token terikat pada workspace itu dan bertindak sebagai ahli tersebut, dengan peranannya.
6. Access token jangka pendek + refresh token berputar. Tempoh tepat: sahkan semasa bina.
7. Pengguna boleh tarik balik client pada bila-bila masa di Developer → Connected apps; berkuat kuasa pada request seterusnya.

Token yang dikeluarkan untuk `resource` MCP juga diterima oleh REST API dengan scope yang sama.

### 6.3 Katalog tool (39)

Semua tool: input `snake_case`, output `structuredContent` ditambah satu ayat ringkasan teks. Ralat = `isError: true` dengan objek problem (`code`, `status`, `detail`, medan tambahan; penolakan pelan bawa `upgrade_url`). ID dalam MCP ialah ID rekod (UUID), bukan ID awam REST. Setiap tool menyemak scope token, peranan ahli dan pelan pada setiap panggilan.

| Tool | Tujuan | Scope |
| --- | --- | --- |
| `get_workspace` | Workspace, timezone, masa sekarang, peranan, penggunaan pelan | `workspace:read` |
| `list_channels` | Cari channel dan statusnya | `channels:read` |
| `get_channel_options` | Had dan pilihan khas platform (board, playlist, privasi) | `channels:read` |
| `check_channel_health` | Tanya platform sama ada sambungan masih berfungsi | `channels:write` |
| `create_connect_link` | Pautan bertandatangan untuk pengguna sambung platform atau sambung semula channel (`reconnect_channel`); pengguna log masuk sebagai dirinya sendiri | `channels:write` |
| `get_queue_slots` | Slot mingguan satu channel, bilangan menunggu, slot kosong seterusnya | `channels:read` |
| `set_queue_slots` | Ganti keseluruhan slot mingguan satu channel | `channels:write` |
| `get_next_slots` | Slot queue kosong seterusnya | `channels:read` |
| `list_media` | Fail dalam pustaka media | `media:read` |
| `get_media` | Status pemprosesan media | `media:read` |
| `import_media_from_url` | Import media dari URL awam | `media:write` |
| `create_media_upload_link` | Pautan bertoken ke halaman muat naik berhos, tanpa log masuk (lihat 6.5). Input: `max_files`, `expires_in_minutes` | `media:write` |
| `get_media_upload_link` | Status pautan itu dan fail yang sudah sampai | `media:read` |
| `validate_post` | Preflight tanpa mencipta | `posts:read` |
| `create_post` | Cipta draft, jadual (`at`), terbit (`now`), atau masuk queue (`queue`) | `posts:write` |
| `list_posts`, `get_post` | Baca post dengan status dan ralat setiap target | `posts:read` |
| `update_post` | Ubah teks, media, target | `posts:write` |
| `schedule_post`, `reschedule_post`, `unschedule_post` | Beri, tukar atau buang masa | `posts:write` |
| `queue_post` | Beri post slot kosong seterusnya bagi setiap channelnya | `posts:write` |
| `publish_post`, `retry_post`, `duplicate_post`, `delete_post` | Terbit sekarang, cuba semula, salin, padam | `posts:write` |
| `create_batch` | Tulis banyak baris dan semak semuanya; `schedule: true` untuk terus menjadual | `posts:write` |
| `get_batch` | Kemajuan dan 20 baris bermasalah pertama | `posts:read` |
| `schedule_batch` | Jadikan baris yang sedia sebagai post berjadual | `posts:write` |
| `list_threads` | Perbualan inbox dengan penapis | `inbox:read` |
| `get_thread_messages` | Mesej dan nota satu perbualan; tidak menanda sudah dibaca | `inbox:read` |
| `sync_inbox` | Tarik inbox dari platform sekarang (semua channel atau satu `channel`), tanpa tunggu tarikan automatik setiap minit; berjalan di latar, panggil `list_threads` semula selepas 10–20 saat. Sekali setiap 30 saat bagi setiap workspace (`rate_limited` dengan `retry_after`) | `inbox:read` |
| `reply_to_thread` | Balas di platform (sampai kepada orang sebenar) | `inbox:write` |
| `update_thread` | Tanda `done`/`open`, assign (`me`, `none` atau id ahli), snooze (`snoozed_until`) atau tamatkan snooze (`end_snooze`); dalam Zenister sahaja | `inbox:write` |
| `get_insights_overview` | Jumlah, tempoh sebelum, satu baris per channel | `insights:read` |
| `get_post_insights` | Prestasi per post, boleh disusun ikut metrik | `insights:read` |
| `get_best_times` | Jam terbaik dalam seminggu ikut engagement post workspace sendiri; `enough: false` bila sampel terlalu kecil | `insights:read` |
| `list_flows` | Flow, pencetus, tindakan dan statusnya | `flows:read` |
| `get_flow_runs` | Run terbaru satu flow dan apa setiap langkah buat | `flows:read` |
| `set_flow_enabled` | Hidup atau matikan flow | `flows:write` |

Tool inbox perlukan Inbox dalam pelan, tool insights perlukan Insights (`feature_not_in_plan`). `list_threads` juga menerima `status: "snoozed"`, dan setiap thread membawa `snoozed_until`. Tiada tool untuk ahli dan jemputan, dan mencipta atau mengubah flow dibuat dalam app.

Seluruh protokol MCP berpagar pelan: tanpa `mcp.access`, `initialize`, `tools/list` dan `ping` dijawab dengan ralat JSON-RPC (`error.data.code: "feature_not_in_plan"`, dengan `upgrade_url`); panggilan tool ditolak oleh tool itu sendiri. **Hanya panggilan tool (`tools/call`) dikira dalam `api_calls_per_month`**; panggilan protokol lain (`initialize`, `tools/list`, `ping`, notifikasi) percuma dan hanya tertakluk kepada had kadar `/mcp` (`MCP_RATE_LIMIT`, lalai 120 seminit bagi setiap agen). Ini disengajakan: klien memanggilnya sendiri tanpa diminta pengguna.

**CORS.** `/mcp`, `/.well-known/*`, `/oauth/register` dan `/oauth/token` (serta `/api/*`) menjawab preflight dan membenarkan sebarang origin tanpa kuki (`config/cors.php`); `WWW-Authenticate` dan `Mcp-Session-Id` didedahkan. Skrin izin `/oauth/authorize` sengaja tidak. Origin mana yang diterima oleh `/mcp` itu sendiri ditentukan oleh `laravel/mcp` (`Laravel\Mcp\Server\Middleware\ValidateOrigin`): request tanpa header `Origin` (klien desktop dan server) tak disemak; `app.url` dan `localhost` / `127.0.0.1` / `[::1]` pada mana-mana port sentiasa lulus; origin lain mesti ada dalam `mcp.allowed_origins` (`config/mcp.php`), yang dibaca dari env `MCP_ALLOWED_ORIGINS` (senarai `https://host[:port]` dipisah koma; `*` = semua). Lalai kosong, jadi klien pelayar dari origin lain dapat `403` sehingga disenaraikan. Token OAuth yang ditarik balik atau luput dibuang setiap hari (`passport:purge`).

Anotasi: tool `get_*` dan `list_*` serta `validate_post` bawa `readOnlyHint: true`. `delete_post` bawa `destructiveHint: true`. `create_post` (mode `now`), `publish_post`, `retry_post`, `reply_to_thread` dan `check_channel_health` bawa `openWorldHint: true` kerana kesannya kelihatan di platform luar.

Perbezaan bentuk berbanding REST (hanya untuk kemudahan agen; Action yang dipanggil sama):

- `create_post` dan `create_batch` terima `channels` (senarai pemilih, lihat 6.4), bukan ID awam; `create_post` juga `options_by_channel`.
- `get_batch` sertakan sehingga 20 baris `invalid`/`failed` pertama dalam jawapan.
- Senarai pulangkan `next_cursor`; `limit` lalai 25.

Masa: agen patut panggil `get_workspace` dulu untuk `timezone` dan `now`, kemudian hantar `schedule.at` dengan offset (cth. `2026-12-01T09:00:00+08:00`). Jawapan sentiasa pulangkan UTC dan `local_time`.

### 6.4 Peraturan channel kabur: pulangkan calon, jangan teka

Di mana-mana input `channel` / `channels`, pemilih boleh berupa:

| Bentuk pemilih   | Contoh                                          |
| ---------------- | ----------------------------------------------- |
| ID channel       | `"ch_01jdq3f8ig"`                               |
| Platform         | `"instagram"`                                   |
| Handle atau nama | `"@kedaikopiaman"`, `"Kedai Kopi Aman"`         |
| Platform + Set   | `{ "platform": "instagram", "set": "Klien A" }` |

Peraturan, tanpa pengecualian:

- Pemilih padan **tepat satu** channel → diteruskan, dan jawapan sertakan `resolved_channels` supaya agen boleh sahkan kepada pengguna.
- Padan **lebih daripada satu** → tool gagal dengan `ambiguous_channel` dan `candidates[]`. **Tiada apa-apa dicipta.** Server tak pernah pilih "yang pertama", "yang lalai" atau "yang paling baru dipakai".
- Padan **sifar** → `channel_not_found` dengan `available[]` (channel pada platform itu, kalau ada).
- Kalau satu daripada beberapa pemilih kabur, keseluruhan panggilan ditolak; tiada kejayaan separa.
- Arahan server MCP memberitahu agen: tanya pengguna dan ulang dengan `channel_id`.

```json
{
    "isError": true,
    "structuredContent": {
        "code": "ambiguous_channel",
        "status": 422,
        "detail": "\"instagram\" matches 2 channels. Ask the user which one, then call again with channel_id.",
        "selector": "instagram",
        "candidates": [
            {
                "channel_id": "ch_01jdq3f8ig",
                "platform": "instagram",
                "name": "Kedai Kopi Aman",
                "handle": "kedaikopiaman",
                "sets": ["Kedai sendiri"],
                "status": "active"
            },
            {
                "channel_id": "ch_01jdq6t9yz",
                "platform": "instagram",
                "name": "Aman Roastery",
                "handle": "amanroastery",
                "sets": ["Klien A"],
                "status": "active"
            }
        ]
    }
}
```

### 6.5 Aliran muat naik media

Agen tak boleh baca fail di komputer pengguna, jadi:

1. Agen panggil `create_media_upload_link` (pilihan: `max_files`, `expires_in_minutes`) → dapat `upload_link_id`, `url` dan `expires_at`.
2. Agen beri `url` kepada pengguna, tepat seperti diterima. Halaman itu (`/u/upl_…?t=…`) **tak perlukan log masuk**: token dalam alamat ialah kebenarannya, dan ia hanya membenarkan menambah fail ke pustaka media workspace itu, dalam had bilangan fail, jumlah bait dan storan pelan. Fail dimuat naik atas nama pengguna yang menyambungkan agen.
3. Pengguna lepaskan fail dan tekan Done. Pautan itu sekali guna: selepas Done, selepas fail terakhir sampai, atau selepas luput, ia tak menerima apa-apa lagi.
4. Agen panggil `get_media_upload_link` → `status` (`pending`, `completed`, `expired`) dan `files`. Kalau ada fail masih `processing`, panggil lagi atau `get_media` sehingga `ready`.
5. Agen guna `media_ids` dalam `validate_post` / `create_post`.

Token disimpan sebagai hash, jadi `url` hanya diberi sekali (jawapan `create_media_upload_link`). Pautan mati bila pengguna itu keluar dari workspace, hilang kebenaran muat naik, atau pelan hilang MCP. Fail yang dah ada di URL awam tak perlukan pautan: guna `import_media_from_url`. Agen jangan sekali-kali cuba hantar bait fail atau base64 melalui tool.

### 6.6 Contoh perbualan agen

Contoh di bawah ditulis untuk reka bentuk asal. Bentuk jawapan sebenar berbeza sedikit: ID dalam MCP ialah UUID, `get_media_upload_link` memulangkan `files` (bukan `media`), dan `create_connect_link` memulangkan `url` bertandatangan tanpa `id`.

**A. Jadual post, channel kabur**

Pengguna: "Jadualkan 'Promosi 12.12 bermula esok!' ke Instagram esok pukul 9 pagi."

```text
1. get_workspace {}
   → { "timezone": "Asia/Kuala_Lumpur", "now": "2026-12-10T06:20:00Z" }
2. create_post { "text": "Promosi 12.12 bermula esok!", "channels": ["instagram"],
                 "schedule": { "mode": "at", "at": "2026-12-11T09:00:00+08:00" } }
   → isError: ambiguous_channel, candidates: [ ch_01jdq3f8ig "Kedai Kopi Aman", ch_01jdq6t9yz "Aman Roastery" ]
3. (agen tanya pengguna: "Akaun Instagram yang mana — Kedai Kopi Aman atau Aman Roastery?" → "Kedai Kopi Aman")
4. validate_post { "text": "Promosi 12.12 bermula esok!", "channels": ["ch_01jdq3f8ig"],
                   "schedule": { "mode": "at", "at": "2026-12-11T09:00:00+08:00" } }
   → { "valid": false, "issues": [ { "code": "media_required", "severity": "error", "channel_id": "ch_01jdq3f8ig" } ] }
5. (agen beritahu: Instagram perlukan gambar atau video; sambung ke aliran B)
```

**B. Media tempatan, kemudian masuk queue**

Pengguna: "Guna gambar poster dalam laptop saya. Masukkan dalam queue je."

```text
1. create_media_upload_link { "max_files": 1 }
   → { "upload_link_id": "upl_01jdqr8w4y", "url": "https://app.zenister.ai/u/upl_01jdqr8w4y?t=Qm9…", "expires_at": "2026-12-10T06:55:00Z" }
2. (agen beri pautan; pengguna muat naik dan jawab "dah")
3. get_media_upload_link { "upload_link_id": "upl_01jdqr8w4y" }
   → { "status": "completed", "media": [ { "id": "med_01jdqs1a9d", "status": "ready", "kind": "image" } ] }
4. get_next_slots { "channel": "ch_01jdq3f8ig", "count": 1 }
   → { "data": [ { "at": "2026-12-11T01:00:00Z", "local_time": "2026-12-11T09:00:00+08:00" } ] }
5. validate_post { "text": "Promosi 12.12 bermula esok!", "media_ids": ["med_01jdqs1a9d"], "channels": ["ch_01jdq3f8ig"], "schedule": { "mode": "queue" } }
   → { "valid": true, "issues": [], "resolved": { "targets": [ { "channel_id": "ch_01jdq3f8ig", "scheduled_at": "2026-12-11T01:00:00Z" } ] } }
6. create_post { "text": "Promosi 12.12 bermula esok!", "media_ids": ["med_01jdqs1a9d"], "channels": ["ch_01jdq3f8ig"], "schedule": { "mode": "queue" } }
   → { "id": "post_01jdr4k7p2", "status": "scheduled", "scheduled_at": "2026-12-11T01:00:00Z",
       "resolved_channels": [ { "channel_id": "ch_01jdq3f8ig", "name": "Kedai Kopi Aman" } ] }
7. (agen sahkan: "Dijadual ke Kedai Kopi Aman, Khamis 11 Dis, 9:00 pagi.")
```

**C. Semak post gagal dan pulihkan**

Pengguna: "Ada post yang gagal minggu ni? Betulkan."

```text
1. list_posts { "status": "failed,partial", "from": "2026-12-07T00:00:00+08:00", "to": "2026-12-14T00:00:00+08:00" }
   → { "data": [ { "id": "post_01jdqk2m8v", "status": "partial" } ], "next_cursor": null }
2. get_post { "post_id": "post_01jdqk2m8v" }
   → targets: instagram published; linkedin failed,
     error { "class": "reconnect_required", "code": "token_revoked", "action_url": "https://app.zenister.ai/channels/ch_01jdq5k2li/reconnect" }
3. create_connect_link { "platform": "linkedin", "reconnect_channel": "ch_01jdq5k2li" }
   → { "id": "cl_01jdr5m2q8", "url": "https://app.zenister.ai/connect/cl_01jdr5m2q8?t=Hx2…" }
4. (agen terangkan: sambungan LinkedIn ditarik balik; beri pautan; pengguna sambung semula dan jawab "siap")
5. list_channels { "platform": "linkedin" }
   → { "data": [ { "id": "ch_01jdq5k2li", "status": "active" } ] }
6. retry_post { "post_id": "post_01jdqk2m8v" }
   → { "id": "post_01jdqk2m8v", "status": "publishing" }
7. get_post { "post_id": "post_01jdqk2m8v" }
   → { "status": "published" }   (target Instagram tak disentuh; tiada post berganda)
```

Kalau ralat itu kelas `user_error`, langkah 3–5 diganti dengan `update_post` untuk membetulkan kandungan, kemudian `retry_post`. Kalau kelas `retry` dan target masih `retrying`, agen hanya memaklumkan `next_attempt_at`; tiada tindakan diperlukan.

---

## 7. Quickstart: jadual satu post dalam 3 langkah

Sediakan key dengan scope `channels:read`, `posts:read`, `posts:write`.

```bash
export ZENISTER_KEY="zen_live_xxxxxxxxxxxxxxxxxxxxxxxx"
```

**Langkah 1 — cari channel.**

```bash
curl -s "https://api.zenister.ai/v1/channels?platform=bluesky" \
  -H "Authorization: Bearer $ZENISTER_KEY"
```

```json
{
    "data": [
        {
            "id": "ch_01jdq7b3sk",
            "platform": "bluesky",
            "handle": "kedaikopiaman.bsky.social",
            "status": "active"
        }
    ],
    "next_cursor": null
}
```

**Langkah 2 — preflight.** Tiada apa dicipta; kalau `valid` ialah `false`, betulkan ikut `issues`.

```bash
curl -s -X POST "https://api.zenister.ai/v1/posts/validate" \
  -H "Authorization: Bearer $ZENISTER_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "text": "Kami buka awal esok, 7 pagi. Jumpa di sana!",
    "targets": [ { "channel_id": "ch_01jdq7b3sk" } ],
    "schedule": { "mode": "at", "at": "2026-12-01T06:00:00+08:00" }
  }'
```

```json
{
    "valid": true,
    "issues": [],
    "resolved": {
        "targets": [
            {
                "channel_id": "ch_01jdq7b3sk",
                "scheduled_at": "2026-11-30T22:00:00Z"
            }
        ]
    }
}
```

**Langkah 3 — jadualkan.** Body sama, dengan `Idempotency-Key` supaya cubaan semula selamat.

```bash
curl -s -X POST "https://api.zenister.ai/v1/posts" \
  -H "Authorization: Bearer $ZENISTER_KEY" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: 5f0c2c1e-8a44-4b53-9d0e-2b6f0a1c7e11" \
  -d '{
    "text": "Kami buka awal esok, 7 pagi. Jumpa di sana!",
    "targets": [ { "channel_id": "ch_01jdq7b3sk" } ],
    "schedule": { "mode": "at", "at": "2026-12-01T06:00:00+08:00" }
  }'
```

```json
{
    "id": "post_01jdr6n9t4",
    "status": "scheduled",
    "scheduled_at": "2026-11-30T22:00:00Z",
    "targets": [
        {
            "id": "pt_01jdr6n9t5",
            "channel_id": "ch_01jdq7b3sk",
            "platform": "bluesky",
            "status": "scheduled",
            "error": null
        }
    ]
}
```

Untuk tahu bila ia terbit: langgan `post.published` dan `post_target.failed` (E62), atau `GET /posts/post_01jdr6n9t4`. Dengan gambar: mula dengan E12 → `PUT` bahagian → E13, tunggu `media.ready`, kemudian tambah `"media": [ { "media_id": "med_…" } ]`.

---

## 8. Versi & changelog

### 8.1 Dasar versi

- Versi utama dalam path (`/v1`). Tiada versi bertarikh dalam header.
- **Perubahan tambahan** masuk ke `/v1` tanpa notis awal: endpoint baru, medan respons baru, medan request pilihan baru, nilai enum baru, event webhook baru, kod ralat baru, MCP tool baru. Client mesti tahan semua ini.
- **Perubahan pecah** hanya dalam versi utama baru (`/v2`): buang atau tukar nama medan/endpoint/kod ralat/event/tool, tukar jenis, ketatkan validasi sedia ada, tukar maksud nilai lalai.
- Bila `/v2` keluar, `/v1` kekal berfungsi sekurang-kurangnya 12 bulan. Endpoint yang akan dibuang membawa header `Deprecation` dan `Sunset`, dan ditanda `deprecated` dalam OpenAPI.
- MCP ikut dasar sama: nama tool dan bentuk input dianggap kontrak.
- Had kadar lalai, jadual cubaan semula dan had saiz **bukan** kontrak; ia boleh ditala dan dicatat dalam changelog.
- Ujian seni bina dalam CI menggagalkan build kalau controller API atau MCP tool ada logik sendiri (tak memanggil Action), dan kalau OpenAPI yang dijana berbeza daripada yang dikomit.

### 8.2 Changelog

| Tarikh     | Versi                 | Perubahan                                                                                                                         |
| ---------- | --------------------- | --------------------------------------------------------------------------------------------------------------------------------- |
| 2026-11-25 | v1 (draf spesifikasi) | Dokumen pertama: 67 endpoint, 21 event webhook, 26 MCP tool. Belum dilaksana (sasaran Fasa 3; Inbox/Insights/Flows ikut Fasa 4–6) |
| 2026-11-25 | v1                    | Dilaksana: 24 endpoint pertama (workspace, members, channels, media, posts, post targets) dan 19 MCP tool                         |
| 2026-11-25 | v1                    | Endpoint baharu: `GET/POST /invites`, `DELETE /invites/{id}`, `PATCH/DELETE /members/{id}`, `DELETE /channels/{id}`, `POST /connect_links`, `POST /media/upload_links`, `GET /media/upload_links/{id}`, `POST /threads/bulk` (80 endpoint). `members:write` boleh diletak pada key. Thread: `snoozed_until` dan `status=snoozed`. 4 MCP tool baharu (39): `create_connect_link`, `get_media_upload_link`, `update_thread`, `get_best_times`; `create_media_upload_link` kini memberi pautan berhos bertoken. `MCP_ALLOWED_ORIGINS`. `docs/openapi.yaml` dijana oleh `php artisan api:openapi` |
| 2026-11-25 | v1                    | `schedule.mode: "queue"` dan `repeat` berfungsi. Endpoint baharu: queue slots, series, batches, inbox, insights, flows, sources, webhooks, `GET /openapi.yaml` (70 endpoint + OpenAPI). 16 MCP tool baharu (35). Kod ralat baharu `live_key_required`. `upgrade_url` pada penolakan pelan. `GET /usage`: `plan.insights_history_days`. CORS untuk `/mcp` dan endpoint OAuth; protokol MCP berpagar pelan |
| 2026-12-03 | v1                    | Endpoint baharu `POST /threads/sync` (82 operasi). MCP tool baharu `sync_inbox`. Kedua-duanya sekali setiap 30 saat bagi setiap workspace (`429 rate_limited`, `retry_after`) |

### 8.3 Perkara "sahkan semasa bina"

Senarai ringkas supaya tak tercicir masa pelaksanaan:

| Perkara                                                                                                     | Di mana   |
| ----------------------------------------------------------------------------------------------------------- | --------- |
| Pengekodan tepat ID awam (base32 26 aksara)                                                                 | 1.4       |
| Tingkah laku simulator `zen_test_…`                                                                         | 1.2       |
| Bilangan dan selang cubaan semula terbit automatik                                                          | 3.5       |
| Skop dan had `chain` (X, Threads, Bluesky, Mastodon)                                                        | 3.4       |
| Option bertanda pada Instagram, Threads, TikTok, X, Bluesky, Telegram, LinkedIn, YouTube, Tumblr, WordPress | 3.4       |
| Semua had platform (teks, media, had harian) — dari manifest, bukan dokumen                                 | 4.3 (E10) |
| Had baris per batch                                                                                         | 4.7       |
| Ambang `sample_size` untuk masa terbaik                                                                     | 4.11      |
| Tempoh hayat access/refresh token OAuth                                                                     | 6.2       |
