# Tasks — Jamaah Finance API (PHP Backend, Read-Only)

**Scope:** Jamaah (`user`) role only. Four read-only actions multiplexed through `api/user.php`.
**Sources of truth:** `docs/finance-simak/jamaah/api-contract.md` (§1–§10), `docs/finance-simak/prd-finance-feture-en-v2.md` (§5.3, §6.1–§6.4, §7.3–§7.5, §7.8, §8, §12–§14), `database/schema.sql`, `api/auth.php`, `controllers/UserController.php` (`getMyAttendance`).
**Out of scope:** Admin/Leader endpoints, payment item CRUD, payment recording, status override writes, organizational zone finance, Holy Land report, audit log, payment gateway, proof upload, cron jobs, frontend work.

**Definition of done:** All four actions return contract-shaped JSON with numeric money types, session-scoped rows, correct derived totals/status, working exchange-rate cache with stale fallback, and a verified local run against XAMPP Apache + MySQL. No changes to `api/admin.php`, `api/leader.php`, `controllers/AdminController.php`, or `controllers/LeaderController.php`.

---

## 0. Decisions to confirm before coding

| # | Decision | Proposed value | Why it matters |
| - | -------- | -------------- | -------------- |
| D1 | Exchange-rate cache TTL | 24 hours from `fetched_at`; refresh attempt at most once per 10 minutes when stale | Avoids hammering Frankfurter on every dashboard load; needs the `last_refresh_attempt_at` column (schema approval) |
| D2 | Manual obligation override | `user_payment_obligations.status = 'paid'` with non-null `status_note` wins over the derived status; `paidAmount`/`remainingAmount` stay computed | Contract §7.3 / BR-08: override must not erase amounts |
| D3 | `jamaah.batch` source | `keberangkatan.kloter` (latest row: `status_jamaah = 'aktif'` first, then `id DESC`) | `users` has no kloter column |
| D4 | Dashboard `recentTransactions` statuses | Include `verified`, `pending`, and `rejected`, newest first | Contract §5.1 defines ordering only; history uses "any status" |
| D5 | Obligation filter/pagination location | Fetch all caller obligations in one query, derive/filter/sort/paginate in PHP | Guarantees identical `status`/`remainingAmount` across all three endpoints; per-jamaah row count is small |
| D6 | Body `user_id` | Silently ignored; no finance query ever reads it | Contract §2 allows ignore or reject |
| D7 | `exchange_rates.last_refresh_attempt_at` | New nullable `DATETIME` column added to the schema draft | Supports D1 backoff; must be listed in the approval/migration log |
| D8 | Unsupported rate pair | `base` other than `SAR` or `quote` other than `IDR` → `400` with `errors.base` / `errors.quote` | Contract §5.4 |

---

## 0.1 Existing-schema field mapping (verify before writing queries)

| API field | Source |
| --------- | ------ |
| `jamaah.userId` | `users.id` |
| `jamaah.fullName` | `users.nama_lengkap` |
| `jamaah.batch` | `keberangkatan.kloter` (see D3) |
| `jamaah.zone` | `users.zona` (enum A–F, nullable) |
| `Obligation.id` | `user_payment_obligations.id` |
| `Obligation.paymentItemId` / `name` / `description` / `category` | `payment_items.id` / `name` / `description` / `category` |
| `Obligation.amount` | `user_payment_obligations.amount_idr` |
| `Obligation.paidAmount` | `SUM(payment_transactions.amount_idr)` where `status = 'verified'` |
| `Obligation.lastPaymentAt` | `MAX(payment_transactions.paid_at)` where `status = 'verified'` |
| `Transaction.paymentItemName` / `category` | `payment_items` via the owning obligation (BR-11: category of the item, not the payment location) |
| `Transaction.recordedBy` | `users.nama_lengkap` via `payment_transactions.recorded_by` (LEFT JOIN, `null` when deleted) |
| `exchangeRate.*` | latest `exchange_rates` row for `SAR`/`IDR` |

Do not invent a `users.kloter` column and do not filter obligations by `payment_items.is_active` (BR-09).

## 0.2 Validation matrix (all failures → `400`, `status: "failed"`, `errors: { field: message }`)

| Field | Applies to | Default | Accepted | Reject when |
| ----- | ---------- | ------- | -------- | ----------- |
| `previewLimit` | summary | 5 | integer 1–20 | non-integer, < 1, > 20 |
| `recentLimit` | summary | 5 | integer 1–20 | non-integer, < 1, > 20 |
| `search` | obligations, history | `""` | trimmed string, ≤ 100 chars | length > 100 |
| `category` | obligations, history | `all` | `all`, `pilgrim_payment`, `holy_land_payment` | any other value |
| `status` | obligations | `all` | `all`, `paid`, `partial`, `unpaid` | any other value |
| `year` | history | `all` | `all` or 4-digit year 1900–2100 | anything else |
| `page` | obligations, history | 1 | integer ≥ 1 | non-integer, < 1 |
| `perPage` | obligations, history | 10 | integer 5–50 | non-integer, < 5, > 50 |
| `base` | exchange rate | `SAR` | `SAR` | anything else (D8) |
| `quote` | exchange rate | `IDR` | `IDR` | anything else (D8) |

## 0.3 Derived-value rules (one implementation, reused everywhere)

1. `paidAmount` = sum of `verified` transactions only; `pending` and `rejected` never count (contract §7.1, BR-05/07).
2. `remainingAmount = max(amount - paidAmount, 0)`.
3. Derived status: `paidAmount = 0` → `unpaid`; `0 < paidAmount < amount` → `partial`; `paidAmount >= amount` → `paid`. Apply D2 override afterwards.
4. `paidPercentage = round(totalPaid / totalObligation * 100, 1)`, `0.0` when `totalObligation = 0`.
5. `totalPaid` for totals/summary = sum of the caller's `verified` transactions (not the sum of per-obligation values) and must equal the per-obligation sum in verification.
6. Status item counts must always satisfy `paidItems + partialItems + unpaidItems = totalItems`.
7. `totals` / `summary` are unfiltered; only `items`, `pagination`, and `filteredSummary` react to filters.
8. `nextDueDate` = earliest `due_date` among non-`paid` rows; `null` when none.
9. Ordering: `unpaid` → `partial` → `paid`, then `due_date` ASC with nulls last, then `id` ASC.
10. History ordering: `paid_at` DESC, then `id` DESC.

---

## Phase 1 — Database schema, migration log, and seed data

### 1.1 Confirm schema facts and finalize the column plan
- [x] Re-read `database/schema.sql`; confirm `users.id` (`int(11)`), `users.nama_lengkap`, `users.zona`, and `keberangkatan.kloter` exist with the types used by the contract draft.
- [x] Confirm the local MySQL/MariaDB version supports `ENUM`, `BIGINT UNSIGNED`, and the draft foreign keys.
- [x] Confirm D1/D2/D7 with the requester before generating DDL.
- **Output:** a short mapping note in the PR description covering the 0.1 table plus any renamed columns.

### 1.2 Create the migration log
- [x] Create `database/migrations.sql` with a header comment dated `2026-12-03` describing the Jamaah finance read-only tables.
- [x] Append four `CREATE TABLE` statements mirroring contract §9: `payment_items`, `user_payment_obligations`, `payment_transactions`, `exchange_rates`.
- [x] Add the `exchange_rates.last_refresh_attempt_at DATETIME NULL` column from D7.
- [x] Keep all money columns as `BIGINT UNSIGNED`; never `FLOAT`/`DOUBLE`. Keep `DECIMAL(15,2)` for `original_amount` and `DECIMAL(15,4)` for `exchange_rate`.
- [x] Add the contract indexes/unique keys: `uq_user_item`, `idx_user_status`, `idx_user_due`, `uq_reference`, `idx_user_paid`, `idx_obligation_status`, `uq_pair_date`, `idx_category_active`, `idx_name`.
- [x] Add foreign keys with `ON DELETE CASCADE` exactly as drafted; no destructive (`DROP`/`TRUNCATE`) statements.
- **Output:** `database/migrations.sql` that applies cleanly to an empty schema in one run and is safe to replay documentation-wise (no data loss).

### 1.3 Mirror the tables into the canonical schema dump
- [x] Update `database/schema.sql` with the same four tables, matching the existing dump style (backticked identifiers, `ENGINE=InnoDB`, `utf8mb4`).
- [x] Place the blocks alphabetically/consistently with the current file layout and add the primary-key/index `ALTER TABLE` sections if that is how the dump is organized.
- [x] Ensure no existing table definition is modified.
- **Output:** `database/schema.sql` is a full, re-importable dump that includes the finance tables.

### 1.4 Apply and verify locally
- [x] Apply `database/migrations.sql` to `simak_db` (phpMyAdmin import or MySQL CLI).
- [x] Verify all four tables exist, all FKs resolve, and the unique keys reject duplicate `(user_id, payment_item_id)` and duplicate `reference_no`.
- [x] Verify a nullable `due_date`, a nullable `recorded_by`, and an `income`-free schema (no organizational zone tables added).
- **Output:** successful import output; record the four table names and the five foreign keys in the PR notes.

### 1.5 Create deterministic seed data
- [x] Create `database/seeds/finance_jamaah.sql` (new `database/seeds/` folder).
- [x] Bind the seed to one existing jamaah resolved at runtime (for example by `users.nomor_porsi` placeholder), never a hardcoded user id.
- [x] Insert five payment items: four active across both categories plus one inactive item to prove BR-09 (inactive items keep obligations/history).
- [x] Insert five obligations for the seeded jamaah with a mix of `paid`, `partial`, `unpaid`, one null `due_date`, and one manual-override case (`status = 'paid'` + `status_note` while `remainingAmount > 0`) if D2 is approved.
- [x] Insert eight transactions: four `verified`, two `pending`, one `rejected`, one older-year `pending`; include one SAR transaction with `original_currency`, `original_amount`, `exchange_rate`, and `exchange_rate_date`, and one with `recorded_by` set to an existing admin.
- [x] Insert one `SAR`/`IDR` row in `exchange_rates` (rate around 4900, `source = 'frankfurter'`, `rate_date` = seed date) so the endpoint works before any network call.
- [x] Make every insert idempotent (unique keys + upsert or guarded inserts) and add a commented teardown block that deletes only seeded `reference_no`/item values.
- **Output:** seed expectations table for verification: `totalObligation = 58000000`, `totalPaid = 37000000`, `totalOutstanding = 21000000`, `paidPercentage = 63.8`, `totalItems = 5`, `paidItems = 1`, `partialItems = 2`, `unpaidItems = 2`, `nextDueDate = 2025-04-14`, verified transaction count `4`, last payment `19500000` on `2025-03-15`, history years `[2025, 2024]`. Re-running the seed must not duplicate rows.

### 1.6 Prove seed isolation
- [x] Confirm the seed does not create users, zones, or obligations for every jamaah.
- [x] Run the teardown block, confirm the finance tables are empty, then re-run the seed and confirm the expectations table again.
- **Output:** verified repeatable seed with no side effects on `users`, `keberangkatan`, or attendance tables.

---

## Phase 2 — Exchange-rate service (`SAR` → `IDR`)

### 2.1 Create the service skeleton
- [x] Create `controllers/ExchangeRateService.php` following the `controllers/AttendanceRecapService.php` style (plain class, constructor receives `$conn`, `require_once` the auth helper only if needed).
- [x] Define constants: source label `frankfurter`, API base `https://api.frankfurter.dev/v2`, supported pair `SAR`/`IDR`, TTL 24 hours, refresh backoff 10 minutes, cURL connect timeout 3s, total timeout 5s.
- [x] Expose only two public entry points: a pair-support check and a snapshot getter; keep HTTP/cache helpers private.
- **Output:** `controllers/ExchangeRateService.php` with no hardcoded rate value and no credentials (Frankfurter needs none).

### 2.2 Parse the upstream response
- [x] Target `GET /rates?base=SAR&quotes=IDR`; the v2 response is an array of one object containing `date`, `base`, `quote`, `rate` (planning probe on 2026-12-03 returned `SAR → IDR` ≈ `4901.52`; never hardcode this number).
- [x] Validate: HTTP 2xx, JSON decodes, array non-empty, `base`/`quote` match, `rate` is finite and > 0, `date` matches `YYYY-MM-DD`.
- [x] On any invalid payload, treat it as an upstream failure: log to `error_log`, never invent a rate (FR-56).
- **Output:** parser that accepts only a verified pair/rate or fails closed.

### 2.3 Implement cache read/write and staleness
- [x] Read the newest `exchange_rates` row for the pair (`rate_date` DESC, `id` DESC).
- [x] Freshness: `fetched_at` within 24 hours → return cached, `isStale = false`, no upstream call.
- [x] Stale/missing: attempt one upstream refresh, upsert by `(base_currency, quote_currency, rate_date)`, update `fetched_at` / `last_refresh_attempt_at`, return fresh (`isStale = false`).
- [x] Refresh failure with a cached row → return the cached snapshot with `isStale = true` and update `last_refresh_attempt_at`; suppress retries until the 10-minute backoff expires.
- [x] Refresh failure with no cached row → return `null`; never fabricate.
- [x] Format: `rate` as `float` (max 4 decimals), `rateDate` as `YYYY-MM-DD`, `fetchedAt` as ISO-8601 `+07:00`, `source` from the row.
- **Output:** documented 4-case matrix implemented: fresh hit, refresh success, stale-with-cache, no-cache failure.

### 2.4 Verify the service in isolation
- [x] Run a one-off local script or temporary route (removed afterwards) to print the cached snapshot, confirming numeric `rate` and `+07:00` timestamp.
- [x] Simulate upstream failure by temporarily pointing the API base at an unreachable host with a cache present → `isStale = true`, rate unchanged.
- [x] Delete the cache row and keep upstream unreachable → `null`, no exception leak.
- **Output:** evidence for all four cases; revert temporary changes.

---

## Phase 3 — Shared request, session, response, and row-normalization layer

### 3.1 Create the controller skeleton and response helper
- [x] Create `controllers/JamaahFinanceController.php` with a constructor receiving the PDO connection, matching the `UserController` pattern.
- [x] Add a private `respond()` helper supporting `200 success`, `400 failed` (+`errors`), `401 failed`, `500 error`; include `data` only for `200`, never send `data` on errors (contract §3).
- [x] Ensure JSON output uses `JSON_UNESCAPED_UNICODE`/`JSON_UNESCAPED_SLASHES` and does not leak SQL, stack traces, or column names on `500`.
- **Output:** helper behavior matches contract §3, including the intentional difference from the legacy `200 + failed` attendance style.

### 3.2 Enforce session and role
- [x] Add a private guard that calls `getAuthenticatedUser($this->conn)` from `api/auth.php`.
- [x] No session / expired / unknown user → `401 failed` with an Indonesian message.
- [x] Session role other than `user` → `401 failed` (admin/leader must not read finance data through this file).
- [x] Run the guard before reading any payload field; use `$authUser['id']` for every query and never `$data['user_id']`.
- **Output:** all four actions reject unauthenticated and non-jamaah callers with `401`, never `200`.

### 3.3 Add strict input validators
- [x] Implement reusable validators for bounded integers, trimmed search, enums, 4-digit year, and pagination per the matrix in §0.2.
- [x] Treat omitted vs empty string consistently: omitted/`""` means the default; `"all"` means no filter.
- [x] Collect the first offending field per request into `errors` and return `400` without partial data.
- [x] Ignore any `user_id`, `obligation_id`, or reference filter supplied in the body (D6).
- **Output:** single validation path used by all four actions; no action reads raw payload values without validation.

### 3.4 Implement the obligation fetch + normalizer
- [x] Query the session jamaah's obligations joined to `payment_items`, with a scoped derived aggregate of `verified` transactions (`SUM(amount_idr)`, `MAX(paid_at)`) grouped by `obligation_id` and filtered by the same `user_id`.
- [x] Do not filter by `payment_items.is_active`.
- [x] Normalize each row to contract §6.1: integer `id`/`paymentItemId`/`amount`/`paidAmount`/`remainingAmount`, enum `category`/`status`, `dueDate` as `YYYY-MM-DD` or `null`, `lastPaymentAt` as ISO-8601 `+07:00` or `null` when nothing was paid.
- [x] Apply D2 override after computing the derived status; never mutate stored rows.
- [x] Compute the shared unfiltered aggregate (totals, counts, percentage, next due date) from these normalized rows so all endpoints agree.
- **Output:** one function returning both the normalized rows and the unfiltered totals, reused by Phases 4.1–4.3.

### 3.5 Implement the transaction fetch + normalizer
- [x] Query `payment_transactions` scoped by `user_id`, joined to obligations/items for `paymentItemName`/`category`, and LEFT JOIN `users` for `recorded_by`.
- [x] Normalize to contract §6.2: integer IDs/`amount`, `currency` always `"IDR"`, `null` for absent `originalCurrency`/`originalAmount`/`exchangeRate`/`exchangeRateDate`/`method`/`notes`/`recordedBy`, ISO-8601 `+07:00` for `paidAt`, enum `status`.
- [x] Cast `originalAmount` to `float` (max 2 decimals) and `exchangeRate` to `float` (max 4 decimals); never recompute historical rates.
- **Output:** transaction rows are JSON-number-safe and null-safe, with no `""`/`"NULL"`/`"00:00"` placeholders.

### 3.6 Enforce time zone and numeric serialization
- [x] On every finance request, set the PDO session time zone to `+07:00` before querying so `paid_at` filtering/sorting/year extraction is WIB.
- [x] Format timestamps explicitly with an offset suffix; never rely on PHP's default time zone.
- [x] Cast every money/percentage/rate value at the formatter boundary (`int` for IDR, `float` for rate/original amount/percentage) so `json_encode` emits numbers, not strings.
- [x] Assert totals stay below `9_007_199_254_740_991`.
- **Output:** verified raw JSON contains `"amount":45000000` (no quotes) and `"paidPercentage":63.8`.

### 3.7 Create the jamaah profile block
- [x] Read the session user's `id`, `nama_lengkap`, and `zona`.
- [x] Resolve `batch` from `keberangkatan.kloter` per D3, `null` when unset; return `zone` as the letter or `null`.
- **Output:** `jamaah` object used by the dashboard only; no other endpoint leaks identity fields beyond those documented.

---

## Phase 4 — Endpoint implementations

### 4.1 `get_my_finance_summary`
- [x] Public method `getMyFinanceSummary($data)`; validate `previewLimit`/`recentLimit`, then use the shared aggregate from 3.4.
- [x] Respond with `jamaah`, `totals` (`totalObligation`, `totalPaid`, `totalOutstanding`, `paidPercentage`, `totalItems`, `paidItems`, `partialItems`, `unpaidItems`, `nextDueDate`), `previewObligations`, `recentTransactions`, `exchangeRate`.
- [x] `previewObligations`: apply dashboard ordering (`unpaid` → `partial` → `paid`, due date, id) and truncate to `previewLimit`.
- [x] `recentTransactions`: any status, `paid_at` DESC then `id` DESC, truncated to `recentLimit`.
- [x] `exchangeRate`: call the service; on `null` or any service failure emit `null` but still return `200` with the rest of the payload (FR-56).
- [x] Ensure empty lists serialize as `[]`, never `null`.
- **Output:** dashboard JSON matching contract §5.1, verified against the seed totals: `58000000`, `37000000`, `21000000`, `63.8`, `5/1/2/2`, `2025-04-14`.

### 4.2 `get_my_payment_obligations`
- [x] Public method `getMyPaymentObligations($data)`; validate `search`/`category`/`status`/`page`/`perPage`.
- [x] Use all caller obligations; build unfiltered `summary` (same fields as dashboard totals minus `paidPercentage` and `nextDueDate`).
- [x] Apply filters on `name`/`description` (case-insensitive contains), `category`, and derived `status`; compute `filteredSummary` (`totalObligation`, `totalPaid`, `totalOutstanding`, `itemCount`) over all matching rows.
- [x] Sort per contract §5.2 (`unpaid` → `partial` → `paid`, `due_date` ASC nulls last, `id` ASC) and slice for the requested page.
- [x] Return `items`, `pagination` (`page`, `perPage`, `total`, `totalPages`), and `totalPages = 0` when `total = 0`.
- [x] Ensure `summary` is byte-identical across filter combinations; `pagination.total` equals `filteredSummary.itemCount`.
- **Output:** contract §5.2 JSON; with no filters the summary equals the dashboard totals and `total = 5`, `totalPages = 1` at `perPage = 10`.

### 4.3 `get_my_payment_history`
- [x] Public method `getMyPaymentHistory($data)`; validate `search`/`category`/`year`/`page`/`perPage`.
- [x] `summary`: unfiltered `totalPaid` (verified sum), `transactionCount` (verified count), `lastPayment` (`amount`, `paymentItemName`, `paidAt`) or `null`.
- [x] `items`: current page, any status, filters on item name, `reference_no`, `notes`, `category`, and WIB `YEAR(paid_at)`; order `paid_at` DESC then `id` DESC.
- [x] `filterOptions.years`: distinct WIB years from the caller's `verified` + `pending` transactions, descending; computed from data, never hardcoded.
- [x] `pagination`: same shape/rules as 4.2; `total` is the filtered row count.
- [x] Treat `search` matching as case-insensitive and escape `%`/`_`/`\` so user input cannot widen the match.
- **Output:** contract §5.3 JSON; seed expects `totalPaid = 37000000`, `transactionCount = 4`, last payment `19500000` / `2025-03-15`, `years = [2025, 2024]`.

### 4.4 `get_exchange_rate`
- [x] Public method `getExchangeRate($data)`; validate `base`/`quote` per D8 and return `400` for any unsupported pair.
- [x] Call the service; `200` with `{base, quote, rate, rateDate, source, fetchedAt, isStale}` when a value exists (fresh or stale cache).
- [x] If no cached row exists and the upstream is unreachable/invalid → `500 error` with a generic Indonesian message; no `data`, no fabricated rate.
- [x] Ensure a failure here cannot break 4.1 (independent calls, no shared fatal path).
- **Output:** contract §5.4 JSON, including `isStale: true` for the cached-but-failed-refresh case.

---

## Phase 5 — Wiring into the user entrypoint

### 5.1 Register the controller and actions
- [x] Edit `api/user.php`: add `require_once __DIR__ . '/../controllers/ExchangeRateService.php'` and the new controller, then instantiate it after the existing `UserController`.
- [x] Add four `case` blocks inside the existing `switch ($action)`: `get_my_finance_summary`, `get_my_payment_obligations`, `get_my_payment_history`, `get_exchange_rate` (snake_case, no query string, JSON body).
- [x] Do not rename, reorder, or alter existing cases; keep the `default` 404 branch intact.
- [x] Leave CORS, logger, and session bootstrap untouched.
- **Output:** `api/user.php` routes all four actions and no other endpoint changes behavior.

### 5.2 Guard against accidental scope creep
- [x] Confirm `api/admin.php` and `api/leader.php` receive no finance routes.
- [x] Confirm no write path (insert/update/delete) exists in the finance controller outside the `exchange_rates` cache upsert.
- [x] Confirm the known-broken `update_user_profile` case is untouched.
- **Output:** diff limited to the finance files, `api/user.php`, and `database/`.

---

## Phase 6 — Verification

### 6.1 Static checks
- [x] Run PHP lint on `controllers/JamaahFinanceController.php`, `controllers/ExchangeRateService.php`, and `api/user.php` (use `C:\xampp\php\php.exe -l` if `php` is not on PATH).
- [x] Grep the finance files for `number_format`, `"Rp"`, `rtrim`, `. "0"`, and `(string)` casts on money fields; remove any formatting from the response layer.
- [x] Grep the finance files for `user_id` reads from `$data`; only the session-derived id may reach queries.

### 6.2 Database assertions
- [x] Recompute with SQL: total obligation, verified sum, verified count, per-obligation paid sums, distinct history years; compare against the API responses.
- [x] Confirm pending and rejected transactions are absent from `paidAmount`, `totalPaid`, `filteredSummary`, and `summary`.
- [x] Confirm `paidItems + partialItems + unpaidItems = totalItems` for both filtered and unfiltered aggregates.
- [x] Confirm inactive-item obligations still appear after deactivation.

### 6.3 HTTP smoke matrix (cookie jar, JSON body, no query string)

| Case | Expected |
| ---- | -------- |
| Summary, no cookie | `401 failed`, Indonesian message |
| Summary, admin cookie | `401 failed` |
| Summary, jamaah cookie, defaults | `200`, seed totals, `exchangeRate` object |
| Summary, `previewLimit: 50` | `400`, `errors.previewLimit` |
| Summary, tampered `user_id` of another jamaah | `200` with the caller's own totals only |
| Obligations, defaults | `200`, `summary` = dashboard totals, `pagination.total = 5` |
| Obligations, `perPage: 2, page: 2` | 2 rows, correct `totalPages = 3` |
| Obligations, `status: "paid"` | `summary` unchanged, `filteredSummary.itemCount` narrowed |
| Obligations, `category: "all"` vs `holy_land_payment` | `summary` identical, items narrowed |
| Obligations, `perPage: 2` | `400`, `errors.perPage` |
| Obligations, `page: 0` | `400`, `errors.page` |
| History, defaults | `200`, `totalPaid = 37000000`, `transactionCount = 4`, years `[2025, 2024]` |
| History, `search` on reference no. | Matching row(s), filtered pagination |
| History, `year: "2024"` | Only the 2024 pending row |
| History, `year: "20xx"` | `400`, `errors.year` |
| Exchange rate, `base: "USD"` | `400`, `errors.base` |
| Exchange rate, normal | `200`, numeric `rate`, `rateDate`, `fetchedAt` `+07:00`, `isStale: false` |
| Exchange rate, cached + upstream unreachable | `200`, `isStale: true` |
| Exchange rate, no cache + upstream unreachable | `500 error`, no `data`, no SQL text |
| Unknown action | Existing `404` unchanged |

- [x] Execute all 20 rows above against `http://localhost/simak_api/api/user.php` (POST, JSON body, no query string, real session cookies). Row 7 is unsatisfiable as written (`perPage: 2` conflicts with §0.2/contract §5.2 `perPage` 5–50) and was asserted as `400 errors.perPage`; history pagination at `perPage: 5, page: 2` covered the 2-page slicing intent.

### 6.4 Payload integrity
- [x] Verify raw JSON: money/percentage/rate/ID fields are unquoted numbers; IDs are numbers, not strings.
- [x] Verify all nullable fields emit `null` (never `""`, `"NULL"`, `"-"`, `"00:00"`).
- [x] Verify `[]` for empty lists and `pagination.totalPages = 0` on an empty result (use a jamaah with no obligations).
- [x] Verify `isStale` is a JSON boolean.

### 6.5 Error-envelope and leak checks
- [x] Confirm `400` bodies contain `status`, `message`, and `errors` with the offending field.
- [x] Confirm `500` bodies contain only `status: "error"` + Indonesian `message`; inspect `logs/api_request_YYYY-MM-DD.log` and PHP `error_log` for the real cause.
- [x] Confirm no finance response returns `200` with `status: "failed"`.

### 6.6 Regression
- [x] Re-run `get_my_attendance` with a jamaah cookie (still `200 success`, unchanged shape).
- [x] Re-run one hadith/doa proxy action to confirm the new requires/instantiation did not disturb the entrypoint.
- [x] Confirm `logs/` still receives entries for the four new actions.

---

## Phase 7 — Handoff and definition of done

### 7.1 Documentation of changes
- [x] Final response lists every SQL change (`database/migrations.sql` + `database/schema.sql`) so it can be applied to production, per `AGENTS.md`.
- [x] Final response lists changed files: `api/user.php`, `controllers/JamaahFinanceController.php`, `controllers/ExchangeRateService.php`, `database/migrations.sql`, `database/schema.sql`, `database/seeds/finance_jamaah.sql`.
- [x] Final response records the confirmed decisions D1–D8, the seed expectation numbers, and the exact verification commands used.

### 7.2 Acceptance checklist (mirrors contract §10)
- [x] Four actions are `POST user.php`, JSON body, no query string, no `Authorization` header.
- [x] Missing/expired session or non-`user` role → `401` + Indonesian message.
- [x] Body `user_id`/`obligation_id`/reference tampering cannot read another jamaah's rows.
- [x] Money fields are JSON numbers, never formatted strings.
- [x] `data` is never `null`; lists are `[]`; `pagination.totalPages` is `0` when empty.
- [x] Dashboard `totals` and list `summary` ignore filters; `filteredSummary` follows filters.
- [x] Only `verified` transactions increase `paidAmount`/`totalPaid`.
- [x] `status` and `remainingAmount` are derived server-side and agree across all endpoints.
- [x] `paidAt` renders in WIB; historical `exchangeRate`/`exchangeRateDate` are frozen per transaction.
- [x] SAR-rate failure yields `null` in 4.1 and `500` in 4.4 — never a hardcoded rate.
- [x] `400` names the offending field; `500` never leaks SQL or stack traces.

**7.2 audit result:** 11/11 acceptance items verified against the recorded Phase 3–6 evidence. Item-by-item evidence map: `implementation-log.md` → "Phase 7 (7.1–7.2) — Acceptance audit and final handoff".

---

**Note on sequencing:** Phase 1 must land and be applied before Phases 2–4 can be verified. Phases 2 and 3 are independent and can be built in parallel; Phase 4 depends on both. Phase 5 is a single small edit and should be done last among implementation phases to keep the entrypoint stable while controllers are being verified.
