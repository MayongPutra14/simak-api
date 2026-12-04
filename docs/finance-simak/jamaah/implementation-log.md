# Implementation Log — Jamaah Finance API

## Phase 1 (1.1–1.4) — Database schema, migration log, local verification

**Date:** 2026-12-03
**Runtime:** MariaDB 10.4.32 (`xampp/mysql/bin/mysql.exe`), `localhost:3306`, database `simak_db`.
**Scope:** Database only. No PHP/controller/routing changes. Phase 1.5 (seed) and 1.6 (seed isolation) were executed in a follow-up batch — see the next section.

### Files touched

| File | Change |
| ---- | ------ |
| `database/migrations.sql` | Created. Additive migration with the 4 finance tables, indexes, and FKs. |
| `database/schema.sql` | Updated. +153 lines / −0 lines; only new table blocks, index/AUTO_INCREMENT/constraint sections added. No existing table definition modified. |
| `docs/finance-simak/jamaah/tasks.md` | Sub-phases 1.1–1.4 checked off. |

### 1.1 Schema facts confirmed

| Fact | Value |
| ---- | ----- |
| `users.id` | `int(11)` signed, PK |
| `users.nama_lengkap` | `varchar(150)` NOT NULL |
| `users.zona` | `enum('A','B','C','D','E','F')` NULL |
| `keberangkatan.kloter` | `varchar(50)` NULL (source for `jamaah.batch`) |
| Existing tables | `app_settings`, `attendances`, `events`, `keberangkatan`, `landing_sections`, `users` — all left untouched |
| MariaDB capabilities | `ENUM`, `BIGINT UNSIGNED`, InnoDB FKs supported |

### 1.2 New tables (`database/migrations.sql`)

| Table | Key columns |
| ----- | ----------- |
| `payment_items` | `id` INT UNSIGNED AI, `name`, `description`, `category` ENUM(`pilgrim_payment`,`holy_land_payment`), `amount_idr` BIGINT UNSIGNED, `is_active`, `created_by`, timestamps |
| `user_payment_obligations` | `id` INT UNSIGNED AI, `user_id`, `payment_item_id`, `amount_idr` BIGINT UNSIGNED, `status` ENUM(`unpaid`,`partial`,`paid`), `status_note`, `due_date` NULL, timestamps |
| `payment_transactions` | `id` INT UNSIGNED AI, `obligation_id`, `user_id`, `reference_no`, `amount_idr` BIGINT UNSIGNED, `currency` CHAR(3), `original_currency`, `original_amount` DECIMAL(15,2), `exchange_rate` DECIMAL(15,4), `exchange_rate_date`, `method`, `paid_at`, `status` ENUM(`verified`,`pending`,`rejected`), `notes`, `recorded_by`, timestamps |
| `exchange_rates` | `id` INT UNSIGNED AI, `base_currency`, `quote_currency`, `rate` DECIMAL(15,4), `rate_date`, `source`, `fetched_at`, `last_refresh_attempt_at` DATETIME NULL (D1/D7) |

Unique/index keys: `uq_user_item`, `idx_user_status`, `idx_user_due`, `uq_reference`, `idx_user_paid`, `idx_obligation_status`, `uq_pair_date`, `idx_category_active`, `idx_name`.

### Deviations from the contract §9 draft (all approved by scope rules)

1. **Signedness aligned with `users.id`.** Finance `id`/`obligation_id`/`payment_item_id` are `INT(11) UNSIGNED`; `user_id`, `created_by`, `recorded_by` are signed `INT(11)`.
   Reason: `users.id` is signed `int(11)`; the draft's `INT UNSIGNED` FK caused MariaDB errno 150 on first apply. No protected table was altered.
2. **Fifth FK added:** `fk_tx_recorded_by` (`payment_transactions.recorded_by` → `users.id` ON DELETE SET NULL). Supports contract §6.2 (`recordedBy` is `null` when the actor account no longer exists). The draft only defined the column.
3. **`payment_items.created_by` has no FK** (not required by the contract draft).
4. Money types match the contract: IDR = `BIGINT UNSIGNED`, `original_amount` = `DECIMAL(15,2)`, `exchange_rate` = `DECIMAL(15,4)`.

### Foreign keys (5, all resolved)

| Constraint | Child column | Parent | Delete rule |
| ---------- | ------------ | ------ | ----------- |
| `fk_obl_user` | `user_payment_obligations.user_id` | `users.id` | CASCADE |
| `fk_obl_item` | `user_payment_obligations.payment_item_id` | `payment_items.id` | RESTRICT |
| `fk_tx_obl` | `payment_transactions.obligation_id` | `user_payment_obligations.id` | RESTRICT |
| `fk_tx_user` | `payment_transactions.user_id` | `users.id` | CASCADE |
| `fk_tx_recorded_by` | `payment_transactions.recorded_by` | `users.id` | SET NULL |

### 1.3 Canonical dump

`database/schema.sql` now contains the same 4 tables in phpMyAdmin dump style: alphabetical `CREATE TABLE` blocks, separate `ALTER TABLE` sections for indexes, `AUTO_INCREMENT` (all new tables at `1`), and constraints. Re-imported into a scratch database (`simak_schema_verify`) with 0 errors → 10 tables, 8 FKs (3 pre-existing + 5 new). Scratch DB dropped afterwards.

### 1.4 Verification results

| Check | Result |
| ----- | ------ |
| Apply migration to `simak_db` | Passed; 10 tables present |
| New tables count | 4 |
| Columns/types/nullability | Match `migrations.sql` (`information_schema.columns`) |
| Duplicate `(user_id, payment_item_id)` | Rejected: errno 1062 `uq_user_item` |
| Duplicate `reference_no` | Rejected: errno 1062 `uq_reference` |
| Obligation with unknown `user_id` | Rejected: errno 1452 `fk_obl_user` |
| Transaction with unknown `obligation_id` | Rejected: errno 1452 `fk_tx_obl` |
| `due_date` / `recorded_by` / `last_refresh_attempt_at` nullable | Confirmed YES |
| Organizational zone finance tables | None created |
| Constraint test cleanup | Test rows rolled back; all 4 finance tables empty, AUTO_INCREMENT reset to 1 |

### Production apply note

Run `database/migrations.sql` once against `simak_db`. It only creates the 4 new tables; it does not alter, drop, or add/remove columns on `app_settings`, `attendances`, `events`, `keberangkatan`, `landing_sections`, or `users`.

### Local state after this batch

Finance tables exist and are populated with the deterministic seed. Ready for Phase 2–4 verification.

## Phase 1.5–1.6 — Deterministic seed data and seed isolation

**Date:** 2026-12-03
**Runtime:** MariaDB 10.4.32, `localhost:3306`, database `simak_db`, applied with `mysql.exe --default-character-set=utf8mb4`.
**Scope:** Database only. No PHP/controller/routing changes. No schema change.

### Files touched

| File | Change |
| ---- | ------ |
| `database/seeds/finance_jamaah.sql` | Created. Idempotent seed + commented teardown + read-only self-check queries. |
| `docs/finance-simak/jamaah/tasks.md` | Sub-phases 1.5 and 1.6 checked off. |

### Target identity resolution (no hardcoded ids, no user creation)

| Placeholder | Resolution | Local result |
| ----------- | ---------- | ------------ |
| Seed jamaah | `SELECT id FROM users WHERE nomor_porsi = '1234567890' AND role = 'user' ORDER BY id LIMIT 1` | `users.id = 43` (Gilang Mayong Saputra) |
| `payment_transactions.recorded_by` | `SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1` | `users.id = 1` (Admin) |

Every insert is `INSERT ... SELECT` joined to `users`/`payment_items`, so an unresolvable jamaah inserts nothing instead of dangling rows. The seed never writes to `users`, `keberangkatan`, `attendances`, `events`, `landing_sections`, or `app_settings`.

### Seed contents

| Table | Rows | Detail |
| ----- | ---- | ------ |
| `payment_items` | 5 | 4 active (2 `pilgrim_payment`, 2 `holy_land_payment`) + 1 inactive `pilgrim_payment` (`Pembinaan Karu & Safari Wukuf`, `is_active = 0`) for BR-09 |
| `user_payment_obligations` | 5 | O1 override `paid` + `status_note` (D2, remaining 2 500 000); O2 `partial` 19 500 000/25 000 000; O3 `partial` 7 500 000/10 000 000 with `due_date = NULL`; O4 `unpaid`; O5 `unpaid` on the inactive item |
| `payment_transactions` | 8 | 4 `verified` (10 000 000; 5 000 000 SAR; 19 500 000; 2 500 000), 2 `pending` (2025), 1 `rejected`, 1 `pending` (2024). One SAR row (`original_amount = 1020.41`, `exchange_rate = 4900.0000`, `exchange_rate_date = 2025-02-10`), one row with `recorded_by = 1` |
| `exchange_rates` | 1 | `SAR`/`IDR`, `rate = 4901.5200`, `rate_date = 2026-12-03`, `source = 'frankfurter'`, `fetched_at = NOW()` |

Idempotency: items guarded by `WHERE NOT EXISTS (name)`, obligations rely on `uq_user_item`, transactions on `uq_reference`, the rate on `uq_pair_date` — all with `ON DUPLICATE KEY UPDATE`.

### Verified SQL totals (seed active, `user_id = 43`)

| Expectation | Expected | Verified |
| ----------- | -------- | -------- |
| `totalObligation` | 58 000 000 | 58 000 000 |
| `totalPaid` (verified only) | 37 000 000 | 37 000 000 |
| `totalOutstanding` | 21 000 000 | 21 000 000 |
| `paidPercentage` | 63.8 | 63.8 |
| `totalItems` | 5 | 5 |
| `paidItems` / `partialItems` / `unpaidItems` | 1 / 2 / 2 | 1 / 2 / 2 (after D2 override) |
| `nextDueDate` | 2025-04-14 | 2025-04-14 |
| Verified transaction count | 4 | 4 |
| Last payment | 19 500 000 on 2025-03-15 | 19 500 000 on 2025-03-15 14:22:00 |
| History years | `[2025, 2024]` | `[2025, 2024]` |
| Transaction status counts | 4 verified / 2 pending 2025 + 1 pending 2024 / 1 rejected | 4 / 3 / 1 |

Per-obligation verified sums: 10 000 000 + 5 000 000 + 19 500 000 + 2 500 000 = 37 000 000 (equals `totalPaid`).

### 1.6 Isolation evidence

| Check | Result |
| ----- | ------ |
| Protected table row counts before vs after seed | Unchanged: `users` 180, `keberangkatan` 179, `attendances` 1, `events` 14, `landing_sections` 7, `app_settings` 1 |
| Protected table `CHECKSUM TABLE` before vs after | Identical for all 6 tables (`users` 4201796024, `keberangkatan` 2731923509, `attendances` 402448775, `events` 1814920635, `landing_sections` 3603662873, `app_settings` 2010996451) |
| Distinct jamaah with obligations / transactions | 1 / 1 |
| Obligations for any other jamaah | 0 |
| Users or zones created by the seed | 0 |
| Re-run seed without teardown | Counts stay 5 items / 5 obligations / 8 transactions / 1 rate; totals unchanged |
| Teardown block | All 4 finance tables return 0 rows |
| Re-seed after teardown | Counts and all expectations above reproduced exactly |

### Local state after this batch

`database/seeds/finance_jamaah.sql` is left applied (seed active: 5 items, 5 obligations, 8 transactions, 1 rate) for Phase 2–4 testing. MySQL-generated ids differ from comments in the file; the seed always resolves them by name/reference at runtime.

### Production apply note

Do not run this seed in production. It is a local verification fixture bound to `nomor_porsi = '1234567890'`; the four finance tables are schema-only in production until real data is imported.

## Phase 2 — Exchange-rate service (`SAR` → `IDR`)

**Date:** 2026-12-03
**Runtime:** PHP 8.2.12 CLI (`C:\xampp\php\php.exe`), MariaDB 10.4.32, `simak_db`.
**Scope:** `controllers/ExchangeRateService.php` only. No schema change, no entrypoint/controller edits, no writes outside `exchange_rates`.

### Files touched

| File | Change |
| ---- | ------ |
| `controllers/ExchangeRateService.php` | Created. Plain class, `$conn` constructor, two public methods, private HTTP/cache helpers. |
| `docs/finance-simak/jamaah/tasks.md` | Sub-phases 2.1–2.4 checked off. |

### Public surface

```php
public function __construct($dbConnection)
public function isPairSupported($base, $quote): bool
public function getSnapshot($base = 'SAR', $quote = 'IDR')   // array|null
```

`getSnapshot()` returns exactly the contract §5.4 shape, or `null`:

```php
[
  'base'      => 'SAR',                        // string
  'quote'     => 'IDR',                        // string
  'rate'      => 4901.52,                      // float, round(..., 4)
  'rateDate'  => '2026-12-03',                 // YYYY-MM-DD
  'source'    => 'frankfurter',                // from the stored row
  'fetchedAt' => '2026-12-03T21:18:55+07:00',  // ISO-8601, Asia/Jakarta
  'isStale'   => false,                        // bool
]
```

Everything else is `private`: `readCachedRate()`, `isRefreshBackedOff()`, `storeRate()`, `markRefreshAttempt()`, `fetchUpstreamRate()`, `parseUpstreamPayload()`, `prepareSession()`, `formatSnapshot()`, `formatTimestamp()`, `isValidDate()`, `normalizeCurrency()`.

### Constants

| Constant | Value |
| -------- | ----- |
| `SOURCE` | `frankfurter` |
| `API_BASE` / `API_PATH` | `https://api.frankfurter.dev/v2` / `/rates` (called as `/rates?base=SAR&quotes=IDR`) |
| `BASE_CURRENCY` / `QUOTE_CURRENCY` | `SAR` / `IDR` |
| `CACHE_TTL_SECONDS` | `86400` (24 h) |
| `REFRESH_BACKOFF_SECONDS` | `600` (10 min) |
| `CONNECT_TIMEOUT_SECONDS` / `TOTAL_TIMEOUT_SECONDS` | `3` / `5` |
| `TIMEZONE` | `Asia/Jakarta` (`+07:00`) |

No rate literal exists in the file. `prepareSession()` sets `SET time_zone = '+07:00'`; cache age and backoff are computed with `TIMESTAMPDIFF` so PHP and MariaDB cannot disagree.

### Fail-closed validation (2.2)

Accepted only when all hold: cURL transport clean, HTTP 2xx, JSON decodes to a non-empty array, entry `base`/`quote` match the requested pair, `rate` is numeric, finite and `> 0`, `date` is a real `YYYY-MM-DD` (`checkdate`). Every rejection logs to `error_log` and returns `null`; the payload is never partially trusted.

### Cache matrix (2.3)

| Condition | Behaviour |
| --------- | --------- |
| `fetched_at` age ≤ 24 h | return cached snapshot, `isStale = false`, no HTTP call |
| stale/missing cache | one upstream call; upsert on `uq_pair_date`; `fetched_at` + `last_refresh_attempt_at` = `NOW()`; `isStale = false` |
| stale cache + upstream failure | cache served with `isStale = true`, row's `last_refresh_attempt_at` updated |
| failure inside 10-min backoff | cache served with `isStale = true`, no upstream call |
| no cache + upstream failure | `null` (no fabricated rate) |
| any unexpected exception | logged, cached value if available, otherwise `null` |

### 2.4 Verification results

`php -l controllers/ExchangeRateService.php` → `No syntax errors detected`.

Temporary CLI script (`%TEMP%\opencode\verify_exchange_rate.php`, deleted after the run) exercised every path against `simak_db`. The script redirected the HTTP base by reflection on the private `$apiBase` property (no public setter; production stays on `API_BASE`).

| Case | Procedure | Result |
| ---- | --------- | ------ |
| 1. Fresh hit | upstream pointed at `http://127.0.0.1:1/v2`, cache fresh | `rate = 4901.52`, `isStale = false`, `fetchedAt = 2026-12-03T19:02:31+07:00`, DB row unchanged → no network call |
| 2. Refresh success | `fetched_at = NOW() - 25 HOUR`, real API | `rate = 4906` (live, was `4901.5200`), `rateDate = 2026-12-03`, `isStale = false`, `ageSeconds = 0`, 0.51 s, `last_refresh_attempt_at` set |
| 3. Stale + failure | cached `4901.5200` aged 25 h, unreachable host | `rate = 4901.52` unchanged, `isStale = true`, `last_refresh_attempt_at` written |
| 3b. Backoff | real API restored immediately after case 3 | `rate = 4901.52`, `isStale = true`, no refresh (upstream `~4906`) |
| 4. No cache + failure | row deleted, unreachable host | `null`, 0 rows, no exception |
| Guard | `getSnapshot('USD', 'IDR')`, `isPairSupported()` | `null`, `true` for `SAR/IDR`, `false` for `USD/IDR` |

Script summary: 6/6 passed. `curl` connect failures logged as `Exchange rate request failed: …`; no stack trace or SQL text reached the caller.

### State after this batch

- Seed re-applied: `exchange_rates` = `SAR`/`IDR`, `4901.5200`, `rate_date 2026-12-03`, `fetched_at` refreshed, `last_refresh_attempt_at = NULL`.
- Finance tables: 5 items / 5 obligations / 8 transactions (Phase 1.5 seed intact).
- Protected table `CHECKSUM TABLE` unchanged from the Phase 1.5 baseline (`users`, `keberangkatan`, `attendances`, `events`, `landing_sections`, `app_settings`).
- Temporary CLI script removed; no test route or debug code left in the service.

## Phase 3 Batch A (3.1–3.3) — Controller skeleton, response envelope, guard, validators

**Date:** 2026-12-03
**Runtime:** PHP 8.2.12 CLI, MariaDB 10.4.32, `simak_db`.
**Scope:** `controllers/JamaahFinanceController.php` only. No entrypoint wiring (Phase 5), no schema change, no DB writes.

### Files touched

| File | Change |
| ---- | ------ |
| `controllers/JamaahFinanceController.php` | Created. Constructor + private `respond()`, `respondServerError()`, `requireJamaahSession()`, seven validators. No public action methods yet (Phase 4). |
| `docs/finance-simak/jamaah/tasks.md` | Sub-phases 3.1–3.3 checked off. |

### Class surface

```php
public function __construct($dbConnection)
```

`require_once __DIR__ . '/../api/auth.php'` is the only include. Everything else is `private`:

```php
respond($statusCode, $statusText, $message, $data = null, $errors = null)   // echoes JSON + exit
respondServerError($context, Throwable $exception)                          // logs, then generic 500
requireJamaahSession()                                                      // array{id,nama_lengkap,role,zona}
collectError(&$errors, $field, $message)                                    // first error wins
validateBoundedInt($data, $field, $default, $min, $max, $message, &$errors)
validateSearch($data, &$errors)                                             // string, trimmed
validateEnum($data, $field, array $allowed, $default, $message, &$errors)
validateYear($data, &$errors)                                               // 'all' | int 1900–2100
validatePagination($data, &$errors)                                         // ['page','perPage']
validateSummaryLimits($data, &$errors)                                      // ['previewLimit','recentLimit']
validateCurrencyPair($data, &$errors)                                       // ['base','quote']
```

### Response envelope (3.1)

`respond()` emits `status` + `message` always; `data` only on `200` (never null, `[]` when empty); `errors` only on `400`; `401`/`500` carry no `data` and no `errors`. Encoding uses `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`. `500` messages are fixed Indonesian copy; the real cause goes to `error_log` only.

Verified by temporary reflection script (four subprocess runs, exact bodies):

| Case | Body |
| ---- | ---- |
| 200 | `{"status":"success","message":"Ringkasan / berhasil ✓","data":{"amount":45000000}}` |
| 400 (+data passed) | `{"status":"failed","message":"Parameter permintaan tidak valid.","errors":{"perPage":"perPage harus bilangan bulat antara 5 dan 50."}}` — no `data` |
| 401 (+data passed) | `{"status":"failed","message":"Sesi login tidak valid, silakan login kembali."}` — no `data`, no `errors` |
| 500 (+SQL string passed) | `{"status":"error","message":"Terjadi kesalahan pada server. Silakan coba lagi."}` — no `data`, no SQL |

Slash and `✓` rendered literally, confirming both JSON flags.

### Session and role guard (3.2)

`requireJamaahSession()` calls `getAuthenticatedUser($this->conn)` before any payload access and returns the session user. Verified in CLI against real `users` rows:

| Session | Result |
| ------- | ------ |
| none | `401 failed` — "Sesi login tidak valid, silakan login kembali." |
| `user_id = 43` (jamaah) | guard passes, returns `id=43 role=user` |
| `user_id = 1` (admin) | `401 failed` — "Endpoint ini hanya dapat diakses oleh jamaah." |

Admin and leader roles are rejected by the same `role !== 'user'` branch. No `$data['user_id']` read exists in the file (grep: 0 matches), so D6 is enforced structurally.

### Validators (3.3)

| Validator | Accepted | Rejected (`400` field) |
| --------- | -------- | ---------------------- |
| `previewLimit` / `recentLimit` | int or digit string 1–20 | `< 1`, `> 20`, float fraction, boolean |
| `search` | trimmed string ≤ 100 chars (mb-aware) | > 100 chars, array/non-text |
| `category` | `all`, `pilgrim_payment`, `holy_land_payment` | any other value, wrong case |
| `status` | `all`, `paid`, `partial`, `unpaid` | any other value |
| `year` | `all`, 4-digit 1900–2100 (int or string) | `20xx`, `2024-01`, `1899`, `2101`, `2024.5` |
| `page` | int ≥ 1 | `0`, negative, non-integer |
| `perPage` | int 5–50 | `2`, `51`, non-integer |
| `base` / `quote` | exact `SAR` / `IDR` | `USD`, lowercase `sar`, non-string |

Omitted, `null`, or `""` → default; `all` → no filter. `collectError()` keeps only the first offending field even when later fields are also invalid.

Temporary reflection script: **26/26 validator assertions passed**, including defaults, numeric-string acceptance, page-0/perPage-2 first-error ordering, 100/101-char search boundary, enum case sensitivity, all year rejects, and base/quote ordering. Script deleted after the run.

### Checks

- `php -l controllers/JamaahFinanceController.php` → `No syntax errors detected`.
- Finance tables unchanged: 5 items / 5 obligations / 8 transactions / 1 rate.
- Protected `CHECKSUM TABLE` values identical to the Phase 1.5 baseline (`users` 4201796024, `keberangkatan` 2731923509, `attendances` 402448775, `events` 1814920635, `landing_sections` 3603662873, `app_settings` 2010996451).
- `api/user.php`, `api/admin.php`, `api/leader.php`, `UserController.php` untouched; no temporary files left in the repository.

## Phase 3 Batch B (3.4–3.7) — Obligation/transaction normalizers, WIB serialization, jamaah profile

**Date:** 2026-12-03
**Runtime:** PHP 8.2.12 CLI, MariaDB 10.4.32, `simak_db`, seeded jamaah `users.id = 43`.
**Scope:** `controllers/JamaahFinanceController.php` only. No entrypoint wiring (Phase 5), no schema change, no DB writes.

### Files touched

| File | Change |
| ---- | ------ |
| `controllers/JamaahFinanceController.php` | Added the serialization helpers, obligation fetcher/normalizer + shared totals, transaction fetcher/normalizer, and jamaah profile block. No public action methods yet (Phase 4). |
| `docs/finance-simak/jamaah/tasks.md` | Sub-phases 3.4–3.7 checked off. |

### New private surface

```php
prepareFinanceSession()                                  // one-time SET time_zone = '+07:00'
formatWibTimestamp($value)                               // ISO-8601 +07:00 | null
formatDateOnly($value)                                   // YYYY-MM-DD | null
nullIfBlank($value)                                      // null instead of "" / "NULL" / "-" / "00:00"
toIdrInt($value, $context)                               // int + MAX_SAFE_INTEGER assertion
toDecimalFloat($value, $precision)                       // float | null
fetchObligationsWithTotals($userId)                      // ['rows' => Obligation[], 'totals' => array]
buildObligationTotals(array $obligations, $totalPaid)    // shared unfiltered aggregate
fetchTransactions($userId)                               // Transaction[]
fetchJamaahProfile($userId)                              // ['userId','fullName','batch','zone']
```

`requireJamaahSession()` remains the only identity source; the fetchers take the id from the session guard and never read `$data['user_id']`.

### 3.4 Obligation fetcher and normalizer

- `user_payment_obligations` joined to `payment_items`; **no** `is_active` filter, so the inactive-item obligation is returned (BR-09).
- Scoped aggregate: `SUM(amount_idr)` + `MAX(paid_at)` from `payment_transactions` where `user_id = ? AND status = 'verified'`, grouped by `obligation_id`, LEFT JOINed to the obligation.
- Per row: integer `id`/`paymentItemId`/`amount`/`paidAmount`/`remainingAmount`, `remainingAmount = max(amount - paidAmount, 0)`, `dueDate` as `YYYY-MM-DD|null`, `lastPaymentAt` as ISO-8601 `+07:00|null` when `paidAmount = 0`.
- D2 applied after the derived status: stored `status = 'paid'` + non-null `status_note` forces `paid` without changing the amounts.
- `totalPaid` is the caller's verified transaction sum (separate scoped query), not a per-row sum. Totals are computed once and reused by Phases 4.1–4.3.

### 3.5 Transaction fetcher and normalizer

- `payment_transactions` scoped by `t.user_id = ?`, joined to `user_payment_obligations` + `payment_items` for `paymentItemName`/`category` (BR-11), `LEFT JOIN users` for `recordedBy`.
- Per row: integer `id`/`obligationId`/`amount`, `currency = "IDR"`, `originalAmount` float (2 decimals), `exchangeRate` float (4 decimals), `exchangeRateDate` date, ISO-8601 `+07:00` `paidAt`, `status` enum.
- FX fields and `exchangeRateDate` are `null` for IDR transactions; `recordedBy` is `null` when the actor account is missing. Historical rates are never recomputed.
- Order: `paid_at DESC`, then `id DESC`.

### 3.6 Time zone and numeric serialization

- `SET time_zone = '+07:00'` runs once per request before the first finance query.
- Timestamps are parsed in a fixed `+07:00` zone and formatted with the `P` token, never with the PHP default zone.
- IDR values are cast to `int`; percentage/rate/original amount are cast to `float` before `json_encode`.
- `toIdrInt()` rejects any amount above `9007199254740991`.

### 3.7 Jamaah profile block

- Reads `users.id`, `users.nama_lengkap`, `users.zona` from the database.
- `batch` from `keberangkatan.kloter`, ordered by `(status_jamaah = 'aktif') DESC, id DESC` (D3); blank kloter becomes `null`. Seeded `users.id = 43` has an empty kloter, so `batch = null`, `zone = "A"`.

### Verification (temporary CLI script, 49/49 assertions passed)

Script: `%TEMP%\opencode\verify_jamaah_finance.php` (deleted after the run) invoked the private methods through reflection with `user_id = 43`.

| Check | Expected | Actual |
| ----- | -------- | ------ |
| `totals.totalObligation` | 58000000 | 58000000 |
| `totals.totalPaid` | 37000000 | 37000000 |
| `totals.totalOutstanding` | 21000000 | 21000000 |
| `totals.paidPercentage` | 63.8 | 63.8 |
| `totals.totalItems` | 5 | 5 |
| `paidItems / partialItems / unpaidItems` | 1 / 2 / 2 | 1 / 2 / 2 |
| `totals.nextDueDate` | 2025-04-14 | 2025-04-14 |
| Obligation rows | 5 | 5 (inactive item included) |
| D2 override (O1) | `paid`, amount 12500000, paid 10000000, remaining 2500000 | identical |
| Null `dueDate` (O3) | `null` | `null` |
| O3 `lastPaymentAt` | `2025-03-01T08:05:00+07:00` | `2025-03-01T08:05:00+07:00` |
| Unpaid `lastPaymentAt` | `null` | `null` |
| Transaction rows | 8 | 8 |
| SAR row `originalAmount` / `exchangeRate` | 1020.41 / 4900.0 (floats) | 1020.41 / 4900.0 |
| IDR row FX fields | all `null` | all `null` |
| `recordedBy` (TX03) | `Admin` | `Admin` |
| `jamaah` block | `43`, `Gilang Mayong Saputra`, `batch null`, `zone A` | identical |
| PDO `@@session.time_zone` | `+07:00` | `+07:00` |
| Raw JSON | `"amount":12500000`, `"paidPercentage":63.8`, `"originalAmount":1020.41`, no quoted money | identical |

`php -l controllers/JamaahFinanceController.php` → `No syntax errors detected`.

### State after this batch

- Finance tables unchanged: 5 items / 5 obligations / 8 transactions / 1 rate. No write path was added.
- Protected `CHECKSUM TABLE` values identical to the Phase 1.5 baseline (`users` 4201796024, `keberangkatan` 2731923509, `attendances` 402448775, `events` 1814920635, `landing_sections` 3603662873, `app_settings` 2010996451).
- `api/user.php`, `api/admin.php`, `api/leader.php`, `UserController.php` untouched; Phase 5 wiring still pending.
- Temporary verification script removed; no debug route or debug code left in the repository.

## Phase 4 Batch A (4.1–4.2) — Dashboard summary and payment-obligations list

**Date:** 2026-12-04
**Runtime:** PHP 8.2.12 CLI (`C:\xampp\php\php.exe`), MariaDB 10.4.32, `simak_db`, seeded jamaah `users.id = 43`.
**Scope:** `controllers/JamaahFinanceController.php` only. No entrypoint wiring (Phase 5), no schema change, no new write path.

### Files touched

| File | Change |
| ---- | ------ |
| `controllers/JamaahFinanceController.php` | Added the two public actions, the shared obligation sorter, the filter + filtered-summary helpers, and the exchange-rate snapshot helper. |
| `docs/finance-simak/jamaah/tasks.md` | Sub-phases 4.1 and 4.2 checked off. |

### New surface

```php
public function getMyFinanceSummary($data)        // 4.1, contract §5.1
public function getMyPaymentObligations($data)    // 4.2, contract §5.2

private function sortObligations(array $obligations)
private function statusSortPriority($status)      // unpaid 0, partial 1, paid 2
private function filterObligations(array $obligations, $search, $category, $status)
private function buildFilteredObligationSummary(array $obligations)
private function fetchExchangeRateSnapshot()      // array|null, never throws
```

`require_once __DIR__ . '/ExchangeRateService.php'` was added beside the existing `api/auth.php` include; the class is instantiated per summary request only.

### 4.1 Summary

- Order: `requireJamaahSession()` → `prepareFinanceSession()` → `validateSummaryLimits()` → `400` when invalid → shared Phase 3 fetchers. Identity is always the session `users.id`; the body `user_id` is never read.
- `previewObligations` reuses the normalized rows, sorted `unpaid` → `partial` → `paid`, then `dueDate` ASC with nulls last, then `id` ASC, then sliced to `previewLimit`.
- `recentTransactions` uses the fetcher's `paid_at DESC, id DESC` order (any status) sliced to `recentLimit`.
- Both lists pass through `array_values()` + `array_slice()`, so empty results encode as `[]`.
- `exchangeRate` calls `ExchangeRateService::getSnapshot('SAR', 'IDR')`; a `null` result or any throwable is logged and returned as JSON `null` while the summary still answers `200` (FR-56). `totals`/`jamaah` are never computed from the rate.

### 4.2 Payment obligations

- Validation order: `search` → `category` → `status` → `page`/`perPage`; the first offending field is reported with `errors`, never partial data.
- `summary` is the unfiltered shared totals array with `paidPercentage` and `nextDueDate` removed, so its key order matches contract §5.2 exactly and cannot drift with filters.
- `filterObligations()` runs literal, case-insensitive `mb_stripos()` checks on `name` + `description` (no SQL wildcards), exact `category`, and derived `status` (post-D2 override). Inactive-item obligations stay eligible (BR-09).
- `filteredSummary.totalPaid` is the sum of the matching rows' `paidAmount`, so the footer agrees with the visible table; `totalOutstanding = max(totalObligation - totalPaid, 0)`; `itemCount = count(matching rows)`.
- Rows are sorted with the same comparator as 4.1, then paginated. `totalPages = ceil(total / perPage)`, forced to `0` when `total = 0`; a page beyond the last row yields `items: []`. Overflowing page arithmetic is clamped to `total` before `array_slice()`.

### Verification (`php -l` + temporary CLI harness, 73/73 assertions passed)

`php -l controllers/JamaahFinanceController.php` → `No syntax errors detected`.

Temporary scripts `%TEMP%\opencode\pf4a_verify.php` + `pf4a_target.php` (deleted after the run) ran each case in its own subprocess because `respond()` exits, with `$_SESSION['user_id']` set to the seeded jamaah.

| Check | Expected | Actual |
| ----- | -------- | ------ |
| `totals` (4.1) | 58000000 / 37000000 / 21000000 / 63.8 / 5 / 1 / 2 / 2 / 2025-04-14 | identical |
| `jamaah` block | 43, Gilang Mayong Saputra, batch null, zone A | identical |
| `previewObligations` order | ids `[14, 15, 12, 13, 11]`, statuses `[unpaid, unpaid, partial, partial, paid]`, O3 `dueDate` null last | identical |
| `recentTransactions` order | ids `[22, 21, 19, 20, 23]`, statuses `[pending, pending, verified, verified, rejected]` | identical |
| `previewLimit` / `recentLimit` | defaults 5/5; `2`/`3` slice; digit string `"3"` accepted | identical |
| Limit validation | `previewLimit: 50` and `recentLimit: 0` → `400` with the matching `errors` field | identical |
| `exchangeRate` | object `SAR`/`IDR`, numeric rate, `+07:00` `fetchedAt`, `isStale: false` | identical |
| `summary` (4.2) | exactly 7 keys, byte-identical to the dashboard totals minus `paidPercentage`/`nextDueDate` | identical |
| Default list | order `[14, 15, 12, 13, 11]`, `total 5`, `totalPages 1`, `filteredSummary` 58000000/37000000/21000000/5 | identical |
| `status: paid` | one row (id 11), filtered 12500000/10000000/2500000/1, `summary` unchanged | identical |
| `category: holy_land_payment` | ids `[12, 13]`, filtered 35000000/27000000/8000000/2, `summary` unchanged | identical |
| `search: "  AKOMODASI  "` | id 12 only (trimmed, case-insensitive) | identical |
| `search: "TENDA BER-AC"` | id 12 via `description`, `total 1` | identical |
| `search: "zzz-no-match"` | raw `"items":[]`, zeroed `filteredSummary`, `totalPages 0` | identical |
| Page beyond last | `perPage 5, page 9` → `items: []`, `totalPages 1` | identical |
| Filter validation | `perPage: 2`, `page: 0`, unknown `category`, unknown `status` → `400` with the matching field | identical |
| Tampering | body `user_id: 1` with session 43 → still only user 43 rows | identical |
| Guard | admin session and no session → `401`, no `data` key | identical |
| Rate outage | cache row deleted + unreachable upstream → `200`, `"exchangeRate":null`, totals intact | identical |
| Raw JSON | `"totalObligation":58000000`, `"paidPercentage":63.8`, numeric IDs, no quoted money | identical |

`perPage: 2` was asserted as `400 errors.perPage`, per validation matrix §0.2 and contract §5.2 (`perPage` 5–50); the §6.3 row expecting 2 rows for `perPage: 2` conflicts with those two sources.

### State after this batch

- Finance tables unchanged: 5 items / 5 obligations / 8 transactions / 1 rate (`SAR`/`IDR` `4901.5200` restored after the outage test).
- Protected `CHECKSUM TABLE` values identical to the Phase 1.5 baseline (`users` 4201796024, `keberangkatan` 2731923509, `attendances` 402448775, `events` 1814920635, `landing_sections` 3603662873, `app_settings` 2010996451).
- `api/user.php`, `api/admin.php`, `api/leader.php`, `UserController.php` untouched; Phase 5 wiring still pending.
- Temporary verification scripts removed; no debug route or debug code left in the repository.

## Phase 4 Batch B (4.3–4.4) — Payment history and standalone exchange rate

**Date:** 2026-12-04
**Runtime:** PHP 8.2.12 CLI (`C:\xampp\php\php.exe`), MariaDB 10.4.32, `simak_db`, seeded jamaah `users.id = 43`.
**Scope:** `controllers/JamaahFinanceController.php` only. No entrypoint wiring (Phase 5), no schema change, no new write path. Phase 4 is now complete.

### Files touched

| File | Change |
| ---- | ------ |
| `controllers/JamaahFinanceController.php` | Added the two public actions, the transaction summary/year/filter helpers, and the transaction-status constants. File header updated to the completed Phase 4 scope. |
| `docs/finance-simak/jamaah/tasks.md` | Sub-phases 4.3 and 4.4 checked off. |

### New surface

```php
public function getMyPaymentHistory($data)        // 4.3, contract §5.3
public function getExchangeRate($data)            // 4.4, contract §5.4

private function buildTransactionSummary(array $transactions)
private function collectTransactionYears(array $transactions)
private function filterTransactions(array $transactions, $search, $category, $year)
```

Constants added: `TRANSACTION_VERIFIED = 'verified'`, `TRANSACTION_PENDING = 'pending'`. The public-actions section is now labelled §4.1–§4.4.

### 4.3 History

- Order: `requireJamaahSession()` → `prepareFinanceSession()` → `validateSearch()` → `validateEnum(category)` → `validateYear()` → `validatePagination()`; `400` on the first offending field with no partial data.
- One scoped `fetchTransactions()` call (already `paid_at DESC, id DESC`) feeds everything; no second query.
- `summary` ignores filters: `totalPaid` and `transactionCount` count `verified` rows only, and `lastPayment` is the first verified row (`amount`, `paymentItemName`, `paidAt`) or `null` when the caller has none.
- `filterTransactions()` applies exact `category`, WIB `YEAR(paid_at)` via the `+07:00` ISO prefix, and literal case-insensitive `mb_stripos()` across `paymentItemName` / `referenceNo` / `notes`. Because matching happens on decoded strings, `%`, `_`, and `\` are never wildcards.
- `filterOptions.years` is derived from `verified` + `pending` rows only (rejected excluded), de-duplicated and `rsort`ed; it ignores the request filters just like `summary`.
- Pagination mirrors 4.2: `totalPages = 0` on an empty result, overflowing offsets clamp to `total`, `items` passes through `array_values()` so empty encodes as `[]`.

### 4.4 Exchange rate

- Requires the jamaah session, then validates the pair through the existing `validateCurrencyPair()` (D8). Unsupported values answer `400` with `errors.base` / `errors.quote`; the first offending field wins.
- Calls `ExchangeRateService::getSnapshot()` directly (not the 4.1 helper) so a missing rate can be surfaced as `500` instead of `null`. Fresh and stale cache paths both return `200` with the contract shape, including `isStale: true`.
- When the service returns `null` (no cached row + failed/invalid upstream) the action answers `500 error` with `Kurs referensi sedang tidak tersedia. Silakan coba lagi nanti.` — no `data`, no fabricated rate, no SQL text. Unexpected exceptions go through `respondServerError()`.

### Verification (`php -l` + temporary CLI harness, 72/72 assertions passed)

`php -l controllers/JamaahFinanceController.php` → `No syntax errors detected`.

Temporary scripts `%TEMP%\opencode\pf4b_verify.php` + `pf4b_target.php` (deleted after the run) ran each case in its own subprocess with `$_SESSION['user_id']` set to the seeded jamaah. Upstream failure was simulated with `HTTPS_PROXY=http://127.0.0.1:1` (verified to force a cURL connect failure).

| Check | Expected | Actual |
| ----- | -------- | ------ |
| `summary` (4.3) | 37000000 / 4 / last `19500000`, `Akomodasi Maktab Mina-Arafah`, `2025-03-15T14:22:00+07:00` | identical |
| `items` order | ids `[22,21,19,20,23,18,17,24]`, statuses `[pending, pending, verified, verified, rejected, verified, verified, pending]` | identical |
| `filterOptions.years` | `[2025, 2024]`, unchanged by filters | identical |
| Default pagination | page 1, perPage 10, total 8, totalPages 1 | identical |
| Search `referenceNo` | `seed-trx-2025-0003` → id 19, total 1 | identical |
| Search `notes` | `ANGSURAN 2` → id 19 | identical |
| Search `paymentItemName` | `konsumsi` → ids `[20,18]` | identical |
| Wildcard escaping | `%`, `SEED-TRX-2025-000_`, `\` → `[]`, total 0 | identical |
| `category: holy_land_payment` | ids `[19,20,23,18]`, `summary` unchanged | identical |
| `year: "2024"` / `2025` | 1 archived row / 7 rows; `years` and `summary` unchanged | identical |
| Page slicing | perPage 5, page 2 → ids `[18,17,24]`, totalPages 2 | identical |
| Empty result | search miss and a jamaah with no finance rows → `"items":[]`, total 0, totalPages 0, `lastPayment: null`, `years: []` | identical |
| Filter validation | `perPage: 2`, `page: 0`, unknown `category`, `year: "20xx"`, 101-char `search` → `400` with the matching field | identical |
| Tampering / guard | body `user_id: 1` ignored; admin and no session → `401` | identical |
| Rate normal | `200`, 7 keys in contract order, `SAR`/`IDR`, numeric rate, `+07:00`, `isStale: false` | identical |
| Rate pair validation | `base: USD`, `quote: USD`, lowercase `sar` → `400`; both invalid reports `errors.base` only | identical |
| Rate stale path | cache aged 25 h + unreachable upstream → `200`, `isStale: true`, stored rate/rateDate unchanged | identical |
| Rate no-cache path | cache row deleted + unreachable upstream → `500 error`, no `data`, safe Indonesian message, zero fabricated rows | identical |
| 4.1 independence | no cache + unreachable upstream → `200`, `exchangeRate: null`, totals intact (no shared fatal path) | identical |
| Raw JSON | `"totalPaid":37000000`, `"amount":19500000`, `"rate":…` unquoted | identical |

The seed cache row (`SAR`/`IDR` `4901.5200`, `rate_date 2026-12-03`) was restored after both outage simulations.

### State after this batch

- Finance tables unchanged: 5 items / 5 obligations / 8 transactions / 1 rate.
- Protected `CHECKSUM TABLE` values identical to the Phase 1.5 baseline (`users` 4201796024, `keberangkatan` 2731923509, `attendances` 402448775, `events` 1814920635, `landing_sections` 3603662873, `app_settings` 2010996451).
- `api/user.php`, `api/admin.php`, `api/leader.php`, `UserController.php` untouched; Phase 5 wiring still pending.
- Temporary verification scripts removed; no debug route or debug code left in the repository.

## Phase 5 (5.1–5.2) — Entrypoint wiring and scope-boundary verification

**Date:** 2026-12-04
**Runtime:** PHP 8.2.12 CLI (`C:\xampp\php\php.exe`), XAMPP Apache (`http://localhost/simak_api`), MariaDB 10.4.32, `simak_db`.
**Scope:** `api/user.php` only (plus tracking docs). No controller, schema, `database/`, `api/admin.php`, `api/leader.php`, `AdminController`, `LeaderController`, or `UserController` change.

### Files touched

| File | Change |
| ---- | ------ |
| `api/user.php` | +20 / −0. Two `require_once` lines, one controller instantiation, four router cases. |
| `docs/finance-simak/jamaah/tasks.md` | Sub-phases 5.1 and 5.2 checked off. |

### 5.1 Wiring

| Location | Addition |
| -------- | -------- |
| Requires (after `UserController.php`) | `require_once __DIR__ . '/../controllers/ExchangeRateService.php'` and `require_once __DIR__ . '/../controllers/JamaahFinanceController.php'` |
| Instantiation (after `$userController`) | `$jamaahFinanceController = new JamaahFinanceController($conn);` |
| Router (after `get_doa_by_category`, before `default`) | `get_my_finance_summary` → `getMyFinanceSummary`, `get_my_payment_obligations` → `getMyPaymentObligations`, `get_my_payment_history` → `getMyPaymentHistory`, `get_exchange_rate` → `getExchangeRate`, each passing `$requestData` and `break`ing |

The four cases were appended at the end of the existing `switch ($action)` so the original case order stays byte-identical. CORS headers, `logIncomingRequest()`, `api/auth.php`, the `$conn` guard, JSON/form payload parsing, and the `?action=` / body resolution are unchanged. The finance section carries a one-line comment marking the actions read-only and `user`-role-only.

`git diff api/user.php` is strictly additive: 3 hunks, 20 insertions, 0 deletions, no reordered or removed lines.

### 5.2 Scope boundaries

| Check | Result |
| ----- | ------ |
| Finance routes in `api/admin.php` / `api/leader.php` | None (grep for the four action names + `finance`: no matches) |
| Write statements in `controllers/JamaahFinanceController.php` | None (grep for `INSERT/UPDATE/DELETE/REPLACE/CREATE/DROP/ALTER/TRUNCATE`: 0 matches) |
| Only permitted write path | `controllers/ExchangeRateService.php`: `INSERT INTO exchange_rates … ON DUPLICATE KEY UPDATE` (line 224) and `UPDATE exchange_rates SET last_refresh_attempt_at` (line 250) — cache upsert/backoff only |
| `update_user_profile` case | Unchanged; still delegates to the (still undefined) `$adminController` as documented in `AGENTS.md` |
| `default` 404 branch | Unchanged |
| Protected tables / files | Untouched; `git status` shows only `api/user.php` and `docs/finance-simak/jamaah/tasks.md` modified |

### Verification

| Check | Command | Result |
| ----- | ------- | ------ |
| Lint | `"C:/xampp/php/php.exe" -l api/user.php` | `No syntax errors detected in api/user.php` |
| Additive diff | `git diff -- api/user.php` / `--numstat` | `20 0 api/user.php`; additions only |
| Unknown action regression | `POST user.php` `{"action":"nonexistent_probe"}` | `404` + existing `"Endpoint tidak ditemukan atau Action salah."` |
| Four new routes resolve | `POST user.php` each action, no cookie | All four `401` + `"Sesi login tidak valid, silakan login kembali."` (router reaches the finance controller; the guard answers before any query) |

The 401 probe confirms the entrypoint does not fatal on the new requires/instantiation and that routing reaches `JamaahFinanceController`. Authenticated payload assertions belong to Phase 6 (HTTP smoke matrix §6.3).

### State after this batch

- Phase 5 complete. Phase 5 was the last implementation phase; only Phase 6 verification and Phase 7 handoff remain.
- No entrypoint behavior changed for existing actions, including `update_user_profile` and the 404 default.
- No schema change, no SQL, no new write path outside the pre-existing `exchange_rates` cache upsert.

## Phase 6 (6.1–6.6) — Static checks, DB assertions, live HTTP matrix, integrity, regression

**Date:** 2026-12-04
**Runtime:** PHP 8.2.12 CLI (`C:\xampp\php\php.exe`), XAMPP Apache (`http://localhost/simak_api`), MariaDB 10.4.32, `simak_db`, seeded jamaah `users.id = 43` (`nomor_porsi 1234567890`), admin `users.id = 1`, empty jamaah `users.id = 71`.
**Scope:** Verification only. No application, controller, schema, or seed change. Temporary HTTP session files, harness scripts, and the outage switch were deleted afterwards.

### Files touched

| File | Change |
| ---- | ------ |
| `docs/finance-simak/jamaah/tasks.md` | Sub-phases 6.1–6.6 checked off, including a completion line for the 6.3 matrix. |
| `docs/finance-simak/jamaah/implementation-log.md` | This report. |

`api/user.php`, both finance controllers, `database/schema.sql`, `database/migrations.sql`, and `database/seeds/finance_jamaah.sql` were not modified.

### 6.1 Static checks — all pass

| Check | Command result |
| ----- | -------------- |
| Lint controller | `php -l controllers/JamaahFinanceController.php` → `No syntax errors detected` |
| Lint service | `php -l controllers/ExchangeRateService.php` → `No syntax errors detected` |
| Lint entrypoint | `php -l api/user.php` → `No syntax errors detected` |
| `number_format` | 0 matches |
| `"Rp"` / `Rp ` literal | 0 matches |
| trailing `. "0"` | 0 matches |
| `rtrim` | 1 match, `ExchangeRateService.php:267` — URL base trimming, not money |
| `(string)` casts | only text fields (`name`, `description`, `category`, `referenceNo`, `status`, `notes`, `fullName`); money uses `toIdrInt()` (int + safe-integer assert) and `toDecimalFloat()`; percentage is `(float)` |
| `$data['user_id']` | 0 matches. `user_id` appears only in SQL placeholders bound from the session guard (`:764`, `:767`, `:815`, `:1048`, `:1258`). `$data` reads are limited to `previewLimit`, `recentLimit`, `search`, `category`, `status`, `year`, `page`, `perPage`, `base`, `quote`. |

### 6.2 Database assertions (`user_id = 43`) — all match

| Metric | SQL value | API value |
| ------ | --------- | --------- |
| `totalObligation` | 58 000 000 | 58 000 000 |
| verified sum (`totalPaid`) | 37 000 000 | 37 000 000 |
| verified count | 4 | 4 (`transactionCount`) |
| pending + rejected sum | 9 000 000 | absent from every paid total |
| per-obligation verified sums | 10 000 000 / 19 500 000 / 7 500 000 / 0 / 0 (ids 11–15) | identical `paidAmount` values; sum = 37 000 000 |
| distinct history years | 2025, 2024 | `[2025, 2024]` |
| derived status counts | 1 paid / 2 partial / 2 unpaid = 5 | 1 / 2 / 2 = 5 (D2 override on id 11) |
| paid percentage | `ROUND(37000000/58000000*100,1)` = 63.8 | 63.8 |
| inactive item | obligation 15 on `payment_items.is_active = 0` (`Pembinaan Karu & Safari Wukuf`, 5 500 000) | returned in obligations/preview (BR-09) |

`filteredSummary` values were cross-checked in 6.3 (`status: paid` → 12 500 000/10 000 000/2 500 000/1; `holy_land_payment` → 35 000 000/27 000 000/8 000 000/2). Pending/rejected transactions never reached any paid aggregate.

### 6.3 Live HTTP smoke matrix — 73/73 assertions (main), plus 8/8 stale and 8/8 no-cache

All calls were `POST /simak_api/api/user.php`, JSON body, no query string, no `Authorization`. Sessions were real PHP session files created for users 43, 1, and 71.

| # | Case | Result |
| - | ---- | ------ |
| 1 | Summary, no cookie | `401 failed`, Indonesian session message, no `data` |
| 2 | Summary, admin cookie | `401 failed`, jamaah-only message |
| 3 | Summary, jamaah, defaults | `200`; totals exactly `58000000/37000000/21000000/63.8/5/1/2/2/2025-04-14`; `jamaah` = 43 / Gilang Mayong Saputra / `batch: null` / `zone: "A"`; 5 preview + 5 recent; `exchangeRate` object |
| 4 | Summary, `previewLimit: 50` | `400`, `errors.previewLimit` |
| 5 | Summary, tampered `user_id: 71` | `200` with caller totals only, `jamaah.userId = 43` |
| 6 | Obligations, defaults | `200`; 7-key `summary` identical to dashboard totals minus `paidPercentage`/`nextDueDate`; `pagination` 1/10/5/1 |
| 7 | Obligations, `perPage: 2, page: 2` | `400`, `errors.perPage` — matrix row conflicts with §0.2 and contract §5.2 (min 5); 2-page slicing covered by history at `perPage: 5, page: 2` → 3 rows, `totalPages 2`, total 8 |
| 8 | Obligations, `status: "paid"` | `200`; `summary` unchanged; `filteredSummary.itemCount 1`; one row id 11; filtered 12 500 000/10 000 000/2 500 000 |
| 9 | Obligations, `category: all` vs `holy_land_payment` | `summary` identical; ids `[12, 13]`; filtered 35 000 000/27 000 000/8 000 000/2 |
| 10 | Obligations, `perPage: 2` | `400`, `errors.perPage` |
| 11 | Obligations, `page: 0` | `400`, `errors.page` |
| 12 | History, defaults | `200`; `totalPaid 37000000`, `transactionCount 4`, last payment 19 500 000 at `2025-03-15T14:22:00+07:00`, years `[2025, 2024]`, total 8 |
| 13 | History, `search` on a real verified reference | `200`, exactly 1 matching row, `pagination.total 1` |
| 14 | History, `year: "2024"` | `200`, only the 2024 `pending` row; `summary` and years unchanged |
| 15 | History, `year: "20xx"` | `400`, `errors.year` |
| 16 | Exchange rate, `base: "USD"` | `400`, `errors.base` |
| 17 | Exchange rate, normal | `200`, 7 contract keys in order, `SAR`/`IDR`, numeric `rate 4901.52`, `rateDate`, `fetchedAt` ending `+07:00`, `isStale: false` |
| 18 | Exchange rate, cached + upstream unreachable | `200`, `isStale: true`, cached rate/rateDate unchanged, `last_refresh_attempt_at` written |
| 19 | Exchange rate, no cache + upstream unreachable | `500 error`, no `data`, no `errors`, Indonesian message, zero rows created |
| 20 | Unknown action | `404` with the original `"Endpoint tidak ditemukan atau Action salah."` |

Outage simulation note: Apache `SetEnv HTTPS_PROXY=…` was visible to PHP's `getenv()` (SAPI fallback) but **not** honoured by libcurl, which reads the CRT environment. The working, request-scoped switch was a temporary `api/.htaccess` with `php_value auto_prepend_file` pointing at a temporary file that called `putenv('HTTPS_PROXY=http://127.0.0.1:1')`; PHP restores `putenv` at request shutdown. Settings, prepend file, probes, harness scripts, and session files were all removed afterwards.

### 6.4 Payload integrity — all pass

| Check | Evidence |
| ----- | -------- |
| Money/ID numbers unquoted | raw `"totalObligation":58000000`, `"totalPaid":37000000`, `"userId":43`, `"id":…`; no `"…":"` on money/ID fields |
| Percentage/rate numeric | `"paidPercentage":63.8`, `"rate":4901.52` unquoted |
| Nullable fields | `"dueDate":null` (obligation 13), `"lastPaymentAt":null` (unpaid rows), IDR transactions emit `"originalCurrency":null`, `"exchangeRate":null`, `"exchangeRateDate":null` |
| No placeholders | no `""`, `"NULL"`, `"-"`, `"00:00"` in nullable fields |
| Empty lists | jamaah 71: obligations `"items":[]`, `total 0`, `totalPages 0`; history `"items":[]`, `"years":[]`, `"lastPayment":null`, `totalPages 0` |
| `isStale` boolean | raw `"isStale":false` and `"isStale":true` (no quotes) |

### 6.5 Error envelope and leak checks — all pass

- 6 `400` responses checked: each has `status: "failed"`, an Indonesian `message`, a non-empty `errors` object naming the offending field, and no `data`.
- 12 `200` responses checked: all `status: "success"`; no finance response returns `200` with `status: "failed"`.
- The `500` body contains only `status: "error"` and the generic Indonesian message — no `data`, no `errors`, no SQL/PDO/table/stack text.
- The real cause was captured server-side only: Apache `error.log` shows `Exchange rate request failed: Failed to connect to 127.0.0.1 port 1 …` for the simulated outage.

### 6.6 Regression — all pass

| Check | Result |
| ----- | ------ |
| `get_my_attendance` with jamaah cookie | `200 success`, `"Riwayat absensi berhasil diambil."`, data is a list with the unchanged row keys `id, eventId, eventName, eventDate, checkInTime, status` |
| Doa proxy action (`get_doa_categories`) | `200 success` — new requires/instantiation did not disturb the entrypoint |
| Request log | the log bytes appended during the run contain all four finance actions (`get_my_finance_summary`, `get_my_payment_obligations`, `get_my_payment_history`, `get_exchange_rate`) |

### State after this batch

- Finance tables unchanged: 5 items / 5 obligations / 8 transactions / 1 rate.
- Seed rate row restored exactly: `id 12`, `SAR`/`IDR`, `4901.5200`, `rate_date 2026-12-03`, `source frankfurter`, `fetched_at` refreshed, `last_refresh_attempt_at NULL`; a post-restore call returns `isStale: false`.
- Protected `CHECKSUM TABLE` identical to the Phase 1.5 baseline: `users` 4201796024, `keberangkatan` 2731923509, `attendances` 402448775, `events` 1814920635, `landing_sections` 3603662873, `app_settings` 2010996451.
- No temporary script, cookie jar, prepend file, `.htaccess`, or scratch session left in the repository or `C:\xampp\tmp`; `git status` shows only the two tracking docs.
- Phase 6 complete. Only Phase 7 (handoff and acceptance checklist) remains.

## Phase 7 (7.1–7.2) — Acceptance audit and final handoff

**Date:** 2026-12-04
**Runtime:** PHP 8.2.12 CLI (`C:\xampp\php\php.exe`), XAMPP Apache (`http://localhost/simak_api`), MariaDB 10.4.32, `simak_db`, seeded jamaah `users.id = 43` (`nomor_porsi 1234567890`), empty jamaah `users.id = 71`.
**Scope:** Documentation only. No `.php`, `.sql`, seed, or entrypoint change. This batch closes the Jamaah finance backend scope.

### Files touched

| File | Change |
| ---- | ------ |
| `docs/finance-simak/jamaah/tasks.md` | Phase 7.1 (3 items) and 7.2 (11 items) checked off, plus the 7.2 audit-result line. |
| `docs/finance-simak/jamaah/implementation-log.md` | This section. |

No application or database file was modified in Phase 7: `api/user.php`, `controllers/JamaahFinanceController.php`, `controllers/ExchangeRateService.php`, `database/migrations.sql`, `database/schema.sql`, and `database/seeds/finance_jamaah.sql` are unchanged from the Phase 6 commits. `git status` shows only the two tracking docs.

### 7.2 Acceptance audit (contract §10) — 11/11 pass

Every item was re-checked against the evidence already recorded in this log; no new HTTP or DB run was required.

| # | Acceptance item (contract §10) | Evidence |
| - | ------------------------------ | -------- |
| 1 | Four actions are `POST user.php`, JSON body, no query string, no `Authorization` header. | Phase 5 wiring (`api/user.php` requires, instantiation, 4 router cases); Phase 6.3 — all 20 cases issued as `POST /simak_api/api/user.php`, JSON body, no query string, no auth header |
| 2 | Missing/expired session or non-`user` role → `401` + Indonesian message. | Phase 3.2 guard matrix (none / admin `id=1` / jamaah `id=43`); Phase 6.3 #1 (no cookie) and #2 (admin cookie) |
| 3 | Body `user_id`/`obligation_id`/reference tampering cannot read another jamaah's rows. | Phase 6.1 — `$data['user_id']` has 0 matches, `user_id` only bound from the session guard; Phase 6.3 #5 (tampered `user_id: 71` → caller totals, `jamaah.userId 43`); Phase 4.2/4.3 tampering rows |
| 4 | Money fields are JSON numbers, never formatted strings. | Phase 3.6 casting boundary (`toIdrInt` / `toDecimalFloat`); Phase 6.4 raw JSON `"totalObligation":58000000`, `"totalPaid":37000000`, `"userId":43`, `"paidPercentage":63.8`, `"rate":4901.52`; Phase 6.1 — 0 `number_format` / `"Rp"` / `. "0"` matches |
| 5 | `data` is never `null`; lists are `[]`; `pagination.totalPages` is `0` when empty. | Phase 3.1 envelope (data only on `200`, never null, no `data` on errors); Phase 6.4 — jamaah 71 returns `"items":[]`, `total 0`, `totalPages 0`, `"years":[]`, `"lastPayment":null`; Phase 4.2/4.3 empty-result rows |
| 6 | Dashboard `totals` and list `summary` ignore filters; `filteredSummary` follows filters. | Phase 4.1/4.2 — one unfiltered aggregate, `summary` built once; Phase 6.3 #8 (`status: paid`, `summary` unchanged, filtered 12 500 000/10 000 000/2 500 000/1) and #9 (`holy_land_payment`, `summary` identical, filtered 35 000 000/27 000 000/8 000 000/2) |
| 7 | Only `verified` transactions increase `paidAmount`/`totalPaid`. | Phase 6.2 — pending + rejected sum 9 000 000 is absent from every paid aggregate; per-obligation verified sums 10 000 000 / 19 500 000 / 7 500 000 / 0 / 0 = 37 000 000 = `totalPaid`; Phase 1.5 seed status counts 4 verified / 3 pending / 1 rejected |
| 8 | `status` and `remainingAmount` are derived server-side and agree across all endpoints. | Phase 3.4 — single `fetchObligationsWithTotals()` + `buildObligationTotals()` used by 4.1–4.3, D2 override applied after derivation; Phase 6.2 status counts 1/2/2 = 5 and per-row `remainingAmount`; Phase 6.3 #3/#6 identical totals in dashboard and obligations |
| 9 | `paidAt` renders in WIB; historical `exchangeRate`/`exchangeRateDate` are frozen per transaction. | Phase 3.6 — `SET time_zone = '+07:00'` + `P` offset formatting; Phase 6.4 all timestamps end `+07:00`; Phase 4.3 — seed SAR row still `originalAmount 1020.41` / `exchangeRate 4900.0` / `exchangeRate_date 2025-02-10` after the live rate moved to `4906` (never recomputed) |
| 10 | SAR-rate failure yields `null` in 4.1 and `500` in 4.4 — never a hardcoded rate. | Phase 4.4 — service `null` → `500 error`, no `data`; Phase 6.3 #18 (stale cache → `200`, `isStale: true`) and #19 (no cache → `500`, zero rows created); Phase 4 Batch A/B 4.1 independence rows (`200`, `"exchangeRate":null`, totals intact); Phase 2.1 — no rate literal in `ExchangeRateService.php` |
| 11 | `400` names the offending field; `500` never leaks SQL or stack traces. | Phase 6.5 — 6 `400` bodies with `status: failed` + `errors.<field>` + no `data`; `500` body only `status: error` + generic Indonesian message; real cause logged server-side (`Exchange rate request failed: …`) |

Documented deviation (unchanged, re-confirmed): the Phase 6.3 matrix row 7 (`perPage: 2, page: 2`) conflicts with §0.2 and contract §5.2 (`perPage` 5–50). It was asserted as `400 errors.perPage`, and the intended 2-page slicing was covered by history at `perPage: 5, page: 2` → 3 rows, `totalPages 2`.

### 7.1 Final handoff

#### 1. Production SQL changes

**Execute `database/migrations.sql` once** against `simak_db` (or the production schema). It is strictly additive — no `ALTER`, `DROP`, `TRUNCATE`, or column change on any pre-existing table.

| # | Statement | Exact definition |
| - | --------- | ---------------- |
| 1 | `CREATE TABLE payment_items` | `id int(11) unsigned NOT NULL`, `name varchar(150) NOT NULL`, `description varchar(255) NULL`, `category enum('pilgrim_payment','holy_land_payment') NOT NULL`, `amount_idr bigint(20) unsigned NOT NULL`, `is_active tinyint(1) NOT NULL DEFAULT 1`, `created_by int(11) NULL`, `created_at`/`updated_at datetime`; `PRIMARY KEY (id)`, `KEY idx_category_active (category,is_active)`, `KEY idx_name (name)` |
| 2 | `CREATE TABLE user_payment_obligations` | `id int(11) unsigned NOT NULL`, `user_id int(11) NOT NULL`, `payment_item_id int(11) unsigned NOT NULL`, `amount_idr bigint(20) unsigned NOT NULL`, `status enum('unpaid','partial','paid') NOT NULL DEFAULT 'unpaid'`, `status_note varchar(255) NULL`, `due_date date NULL`, `created_at`/`updated_at datetime`; `PRIMARY KEY (id)`, `UNIQUE KEY uq_user_item (user_id,payment_item_id)`, `KEY idx_user_status (user_id,status)`, `KEY idx_user_due (user_id,due_date)`, `KEY fk_obl_item (payment_item_id)`, `CONSTRAINT fk_obl_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE`, `CONSTRAINT fk_obl_item FOREIGN KEY (payment_item_id) REFERENCES payment_items(id)` |
| 3 | `CREATE TABLE payment_transactions` | `id int(11) unsigned NOT NULL`, `obligation_id int(11) unsigned NOT NULL`, `user_id int(11) NOT NULL`, `reference_no varchar(30) NOT NULL`, `amount_idr bigint(20) unsigned NOT NULL`, `currency char(3) NOT NULL DEFAULT 'IDR'`, `original_currency char(3) NULL`, `original_amount decimal(15,2) NULL`, `exchange_rate decimal(15,4) NULL`, `exchange_rate_date date NULL`, `method varchar(60) NULL`, `paid_at datetime NOT NULL`, `status enum('verified','pending','rejected') NOT NULL DEFAULT 'pending'`, `notes varchar(255) NULL`, `recorded_by int(11) NULL`, `created_at`/`updated_at datetime`; `PRIMARY KEY (id)`, `UNIQUE KEY uq_reference (reference_no)`, `KEY idx_user_paid (user_id,paid_at)`, `KEY idx_obligation_status (obligation_id,status)`, `KEY fk_tx_recorded_by (recorded_by)`, `CONSTRAINT fk_tx_obl FOREIGN KEY (obligation_id) REFERENCES user_payment_obligations(id)`, `CONSTRAINT fk_tx_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE`, `CONSTRAINT fk_tx_recorded_by FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE SET NULL` |
| 4 | `CREATE TABLE exchange_rates` | `id int(11) unsigned NOT NULL`, `base_currency char(3) NOT NULL`, `quote_currency char(3) NOT NULL`, `rate decimal(15,4) NOT NULL`, `rate_date date NOT NULL`, `source varchar(30) NOT NULL DEFAULT 'frankfurter'`, `fetched_at datetime NOT NULL DEFAULT current_timestamp()`, `last_refresh_attempt_at datetime NULL` (D1/D7); `PRIMARY KEY (id)`, `UNIQUE KEY uq_pair_date (base_currency,quote_currency,rate_date)` |
| 5 | `ALTER TABLE payment_items MODIFY id … AUTO_INCREMENT` | `id int(11) unsigned NOT NULL AUTO_INCREMENT` |
| 6 | `ALTER TABLE user_payment_obligations MODIFY id … AUTO_INCREMENT` | `id int(11) unsigned NOT NULL AUTO_INCREMENT` |
| 7 | `ALTER TABLE payment_transactions MODIFY id … AUTO_INCREMENT` | `id int(11) unsigned NOT NULL AUTO_INCREMENT` |
| 8 | `ALTER TABLE exchange_rates MODIFY id … AUTO_INCREMENT` | `id int(11) unsigned NOT NULL AUTO_INCREMENT` |

Totals: **4 new tables, 4 primary keys, 9 secondary/unique keys, 5 foreign keys.** All tables are `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci`; money stays `BIGINT UNSIGNED` / `DECIMAL`, never `FLOAT`/`DOUBLE`.

`database/schema.sql` carries the identical objects in phpMyAdmin dump style (§1.3): the four `CREATE TABLE` blocks (lines 78–195), their `ALTER TABLE … ADD PRIMARY KEY/KEY` index sections (285–315), `AUTO_INCREMENT=1` sections (354–373), and the FK section (395–405). **Do not replay `schema.sql` over an existing database** — it is the canonical full-dump reference (10 tables, 8 FKs), not a migration.

Not for production: `database/seeds/finance_jamaah.sql` is a local verification fixture bound to `nomor_porsi = '1234567890'`; the finance tables stay empty until real data is imported.

#### 2. Changed / created files

| File | Status | Scope |
| ---- | ------ | ----- |
| `database/migrations.sql` | Created | 127 lines; 4 finance tables + Auto-Increment alters (Phase 1.2) |
| `database/schema.sql` | Modified | +153 / −0; four table blocks, index blocks, AUTO_INCREMENT, constraints — no existing table touched (Phase 1.3) |
| `database/seeds/finance_jamaah.sql` | Created | 467 lines; idempotent local seed + teardown + self-checks (Phase 1.5) |
| `controllers/ExchangeRateService.php` | Created | 445 lines; SAR→IDR fetch, 24 h cache, 10 min backoff, fail-closed parsing (Phase 2) |
| `controllers/JamaahFinanceController.php` | Created | 1 303 lines; envelope, session guard, validators, normalizers, four public actions (Phases 3–4) |
| `api/user.php` | Modified | +20 / −0; two requires, one instantiation, four `case` blocks after `get_doa_by_category` (Phase 5) |
| `docs/finance-simak/jamaah/tasks.md` | Modified | Checkboxes for Phases 1–7 |
| `docs/finance-simak/jamaah/implementation-log.md` | Modified | Phase 1–7 reports |

Untouched, as required: `api/admin.php`, `api/leader.php`, `controllers/AdminController.php`, `controllers/LeaderController.php`, `controllers/UserController.php`, `api/login.php`, `api/register.php`, `api/auth.php`, and the six pre-existing tables (`app_settings`, `attendances`, `events`, `keberangkatan`, `landing_sections`, `users`).

#### 3. Confirmed decisions D1–D8

| # | Decision | Confirmed value |
| - | -------- | --------------- |
| D1 | Exchange-rate cache TTL | 24 h from `fetched_at`; refresh attempted at most once per 10 min (`REFRESH_BACKOFF_SECONDS = 600`) |
| D2 | Manual obligation override | Stored `status = 'paid'` + non-null `status_note` wins over the derived status; `paidAmount`/`remainingAmount` stay computed (seed O1: paid, 12 500 000, paid 10 000 000, remaining 2 500 000) |
| D3 | `jamaah.batch` source | `keberangkatan.kloter`, ordered `(status_jamaah = 'aktif') DESC, id DESC`; blank → `null` (seed user 43: `null`) |
| D4 | Dashboard `recentTransactions` statuses | `verified` + `pending` + `rejected`, `paid_at DESC, id DESC` |
| D5 | Filter/sort/paginate location | All caller obligations fetched once, derived/filtered/sorted/paginated in PHP |
| D6 | Body `user_id` | Silently ignored; `$data['user_id']` has 0 matches, every query binds the session id |
| D7 | `exchange_rates.last_refresh_attempt_at` | Nullable `DATETIME` column added (in both `migrations.sql` and `schema.sql`) |
| D8 | Unsupported rate pair | `base ≠ SAR` / `quote ≠ IDR` → `400` with `errors.base` / `errors.quote` |

#### 4. Seed expectations (local fixture)

Target resolved at runtime: `nomor_porsi = '1234567890'`, `role = 'user'` → **`users.id = 43`** (Gilang Mayong Saputra). `recorded_by` → `users.id = 1` (admin).

| Expectation | Value |
| ----------- | ----- |
| `totalObligation` | 58 000 000 |
| `totalPaid` (verified only) | 37 000 000 |
| `totalOutstanding` | 21 000 000 |
| `paidPercentage` | 63.8 |
| `totalItems` / `paidItems` / `partialItems` / `unpaidItems` | 5 / 1 / 2 / 2 |
| `nextDueDate` | 2025-04-14 |
| Verified transaction count | 4 |
| Last payment | 19 500 000 on 2025-03-15 |
| History years | `[2025, 2024]` |
| Rows | 5 items (1 inactive) / 5 obligations / 8 transactions / 1 rate |
| Seed rate | `SAR`/`IDR` `4901.5200`, `source frankfurter`, `rate_date 2026-12-03` |

#### 5. Verification commands

Verbatim where recorded in Phases 1–6:

```bash
# Lint (PHP 8.2.12)
C:\xampp\php\php.exe -l controllers/JamaahFinanceController.php
C:\xampp\php\php.exe -l controllers/ExchangeRateService.php
C:\xampp\php\php.exe -l api/user.php

# Apply schema + seed (MariaDB 10.4.32, utf8mb4)
C:\xampp\mysql\bin\mysql.exe -u root --default-character-set=utf8mb4 simak_db < database/migrations.sql
C:\xampp\mysql\bin\mysql.exe -u root --default-character-set=utf8mb4 simak_db < database/seeds/finance_jamaah.sql

# Additive-diff proof for the entrypoint
git diff --numstat api/user.php          # → 20  0  api/user.php

# Static scope greps (Phase 6.1)
#   number_format / "Rp" / . "0"  → 0 matches
#   $data['user_id']              → 0 matches
#   INSERT/UPDATE/DELETE in JamaahFinanceController → 0 matches
```

HTTP matrix form used for all 20 Phase 6.3 cases (Postman/curl-equivalent, real PHP session cookie, no query string, no `Authorization`):

```bash
curl -sS -X POST http://localhost/simak_api/api/user.php \
  -H "Content-Type: application/json" \
  -b "<PHPSESSID for users.id 43 / 1 / 71>" \
  -d '{"action":"get_my_finance_summary"}'
```

DB assertions were run with `C:\xampp\mysql\bin\mysql.exe -u root simak_db -e "<aggregate query>"` for total obligation, verified sum/count, per-obligation sums, distinct years, and derived status counts. The Phase 2–4 CLI harnesses (`%TEMP%\opencode\verify_exchange_rate.php`, `verify_jamaah_finance.php`, `pf4a_*`, `pf4b_*`) were temporary and deleted; they are not part of the repeatable suite.

### Definition of done — closed

- Four actions live on `POST api/user.php`, session-scoped to `role = 'user'`, contract-shaped, numerically typed, and verified end to end against XAMPP Apache + MariaDB.
- No finance route or write path exists in `api/admin.php`, `api/leader.php`, `AdminController`, or `LeaderController`; the only write is the `exchange_rates` cache upsert/backoff.
- 7.1 and 7.2 checked off; Phase 6 remains the last executed verification batch and its state (5 items / 5 obligations / 8 transactions / 1 rate, protected-table checksums unchanged) still holds.
- **Jamaah finance backend scope is complete.** Further finance work (Admin/Leader finance endpoints, payment recording, Holy Land report, audit log) is out of scope for this contract.
