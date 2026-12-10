# Tasks — Admin & Leader Finance API (PHP Backend, Shared Read Scope)

**Scope:** One shared read-only controller mounted on both `POST api/admin.php` and `POST api/leader.php`. Six actions: `get_finance_overview`, `get_jamaah_payment_summary`, `get_jamaah_payment_detail`, `get_organization_finance`, `get_zone_finance_summary`, `get_finance_transaction_history`.
**Sources of truth:** `docs/finance-simak/admin-leader/api-contract.md` (§1–§12), `docs/finance-simak/prd-finance-feture-en-v2.md` (§5.1–§5.2, §6, §7.6, §7.9, §8, §10.2–§10.3, §12–§13), `docs/finance-simak/jamaah/api-contract.md` §9, `docs/finance-simak/jamaah/implementation-log.md`, `database/schema.sql`, `api/auth.php`, `api/admin.php`, `api/leader.php`, `controllers/JamaahFinanceController.php`.
**Out of scope (Phase 2):** payment item CRUD and bulk apply, obligation assignment/generation, manual status override with note, audit-log read, Holy Land report, standalone live exchange-rate action, and every write action (record/verify/reject jamaah payment, create/update/void organization transaction, correction). No payment gateway, proof upload, USD support, or duplicate Holy Land transaction table.

**Definition of done:** All six actions return contract-shaped JSON on both entrypoints, every `200` carries `capabilities` and `scope`, leader scope is resolved from the session and cannot be widened by the body, every IDR money field is a raw JSON number, timestamps are ISO-8601 `+07:00`, only 1 additive table is added, and a verified local run against XAMPP Apache + MySQL is recorded in `implementation-log.md`.

---

## Working rules for this feature

1. **Session batching.** Each work session takes **1–2 sub-phases** only (for example `1.1` + `1.2`, or `4.1` + `4.2`). Do not start a third sub-phase in the same session.
2. **Log before moving on.** At the end of every batch, append one concise technical entry to `docs/finance-simak/admin-leader/implementation-log.md` using the template there. The log is the raw material for the later Frontend API reference, so it must record exact field names, defaults, messages, ordering, and verification evidence.
3. **Tracking files only until Phase 1 is approved.** This batch creates documents, not `.php` or `.sql` code.
4. **No silent schema changes.** Phase 1.2 is a hard approval gate (see below).

## Protected objects (never touch)

| Kind | Objects | Rule |
| ---- | ------- | ---- |
| Legacy SIMAK tables | `app_settings`, `attendances`, `events`, `keberangkatan`, `landing_sections`, `users` | Read-only joins. No `ALTER`, `DROP`, column add/remove, index change, or new FK. |
| Existing Jamaah finance tables | `payment_items`, `user_payment_obligations`, `payment_transactions`, `exchange_rates` | Use exactly as defined in `database/schema.sql`. Never alter or recreate. |
| Legacy entrypoints/controllers | `api/user.php`, `controllers/UserController.php`, `controllers/AdminController.php`, `controllers/LeaderController.php`, `controllers/JamaahFinanceController.php`, `controllers/ExchangeRateService.php` | Except for the two additive router/require edits in Phase 6, leave byte-identical. |
| New table | `organization_transactions` | Only additive table proposed (contract §10.2). Requires the Phase 1.2 confirmation checkpoint. |

---

## 0. Decisions to confirm before coding

### 0.1 Decision register

| # | Decision | Proposed value | Why it matters |
| - | -------- | -------------- | -------------- |
| D1 | `organization_transactions` FK signedness | `id INT(11) UNSIGNED`; `related_user_id INT(11) NULL` and `recorded_by INT(11) NULL` (**signed**, deviating from the contract §10.2 draft) | `users.id` is signed `int(11)`. The Jamaah phase proved an `INT UNSIGNED` FK to `users.id` fails with MariaDB errno 150. Must be approved with the DDL. |
| D2 | `batch` source | `keberangkatan.kloter`, resolved per jamaah with `ORDER BY (status_jamaah = 'aktif') DESC, id DESC`, blank → `null` | `users` has no kloter column; mirrors Jamaah decision D3. |
| D3 | Leader `batch` | `api/auth.php` never sets `$_SESSION['batch']`, so the effective leader scope is `batch: "all"` with `batchLocked: false`; only `zona` is locked | Keeps `scope` honest instead of inventing a batch assignment field. |
| D4 | Leader zone source | `getAuthenticatedUser()` refreshes `role` and `zona` from `users` on every request; blank `zona` → `401` "Akun leader belum memiliki zona yang ditetapkan. Hubungi admin." | Contract §2.1/§3; session is the only scope authority. |
| D5 | Effective money rows | Jamaah: only `payment_transactions.status = 'verified'`. Organization: only `organization_transactions.status = 'posted'`. `pending`/`rejected`/`rejected→cancelled`/`void` never count. | Contract §5.1, §7. |
| D6 | Status normalization | `verified → posted`, `rejected → cancelled`, `void → cancelled`, `pending → pending`; `corrected` is never emitted in Phase 1 | Contract §5.1; `corrected` arrives with Phase 2 corrections. |
| D7 | Search semantics | Literal, case-insensitive substring. SQL path escapes `%`, `_`, `\` and uses `LIKE … ESCAPE '\\'`; PHP path uses `mb_stripos()`. Never treat user input as a wildcard. | Contract §7.2/§7.4/§7.6. |
| D8 | Aggregation location | SQL aggregation + SQL-side scope filtering **before** `LIMIT` for both list endpoints; PHP only for formatting, month zero-fill, ledger merge, and sorting ties | Contract §9.12; keeps leader pagination counts honest. |
| D9 | Ordering ties | Lists: `occurredAt DESC, id DESC`. Jamaah list: `unpaid → partial → paid`, then `fullName ASC`, then `userId ASC`. | Contract §7.2/§7.4/§7.6. |
| D10 | Error precedence | One fixed validation order per action; `collectError()` keeps only the first offending field | Contract §4.2/§8. |
| D11 | Shared implementation shape | One new `controllers/AdminLeaderFinanceController.php` instantiated by both entrypoints, with private helpers; do not call `JamaahFinanceController` (it is session-locked to role `user`) | Avoids two drifting copies of the same SQL. |
| D12 | `corrected`/audit | No audit table, no correction column, no `corrected` enum value in Phase 1 | Contract §10.2 note. |
| D13 | Fixture scope | Seed only `organization_transactions` plus optional extra jamaah finance rows bound to existing users; never create users/zones, never write to protected tables | `AGENTS.md` + Jamaah Phase 1.6 precedent. |
| D14 | Currency | IDR only; `exchange_rates` is never queried live by these six actions | Contract §1.2/§6.8. |

### 0.2 Validation matrix (all failures → `400`, `status: "failed"`, exactly one `errors` key)

| Field | Actions | Default | Accepted | Reject when |
| ----- | ------- | ------- | -------- | ----------- |
| `search` | jamaah summary, organization finance, history | `""` | trimmed text ≤ 100 chars | non-text, > 100 chars |
| `zone` | overview, jamaah summary, organization finance, zone summary, history (Admin only) | `all` | `all` or `A`–`F` | anything else |
| `batch` | overview, jamaah summary (Admin only) | `all` | `all` or trimmed text ≤ 20 chars | non-text, > 20 chars |
| `type` (organization) | organization finance | `all` | `all`, `income`, `expense` | anything else |
| `type` (history) | history | `all` | `all`, `jamaah_payment`, `organization_income`, `organization_expense` | anything else |
| `status` (jamaah) | jamaah summary | `all` | `all`, `paid`, `partial`, `unpaid` | anything else |
| `status` (history) | history | `all` | `all`, `posted`, `pending`, `corrected`, `cancelled` | anything else |
| `period` | organization finance, zone summary | `all` | `all`, `YYYY-MM`, `YYYY-Q1`–`YYYY-Q4`, year 1900–2100 | bad shape, out-of-range year |
| `startDate` / `endDate` | history | `all` | `all` or `YYYY-MM-DD` | invalid date; `startDate > endDate` |
| `page` | summary lists | `1` | integer ≥ 1 | 0, negative, non-integer |
| `perPage` | summary lists | `10` | integer 5–50 | outside bounds, non-integer |
| `recentLimit` | overview | `5` | integer 1–20 | outside bounds, non-integer |
| `transactionLimit` | jamaah detail | `20` | integer 1–50 | outside bounds, non-integer |
| `userId` | jamaah detail | — | integer ≥ 1 | missing, 0, negative, non-integer |

Exact Indonesian messages come from contract §8 verbatim; do not paraphrase.

### 0.3 Derived-value rules (one implementation, reused everywhere)

1. `paidAmount(obligation) = SUM(payment_transactions.amount_idr) WHERE status = 'verified'`.
2. `remainingAmount = max(amount_idr - paidAmount, 0)`.
3. Obligation status: `0` paid → `unpaid`; `0 < paid < amount` → `partial`; `paid >= amount` → `paid`. A stored `paid` + non-null `status_note` (D2 override) wins without rewriting amounts.
4. Jamaah aggregate: all obligations `paid` → `paid`; else any `partial` or any `paidAmount > 0` → `partial`; else `unpaid`. Jamaah with zero obligations are excluded from the list and every count.
5. `paidPercentage = round(totalPaid / totalObligation * 100, 1)`, `0` when `totalObligation = 0`.
6. Organization `balance = totalIncome - totalExpense`, effective rows only; may be negative.
7. `summary` is unfiltered within the caller's role scope; `filteredSummary` follows filters. `pagination.total` = matching row count (`filteredSummary.transactionCount` for org lists, `filteredSummary.totalTransactions` for history, jamaah count for the jamaah list).
8. `totalPages = ceil(total / perPage)`, `0` when `total = 0`; a page past the last row returns `items: []`.
9. `monthlyActivity` is exactly 6 ascending WIB months (current + previous 5), organization-only, zero-filled.
10. History `totalTransactions` counts rows of any status; `totalIncome`/`totalExpense`/`totalJamaahPayment` count effective rows only, and `totalJamaahPayment` is never added to organization totals.
11. Leader scope filter is applied in SQL before `LIMIT`; leader body `zone`/`batch` are ignored and cannot widen scope.
12. Inactive payment items keep their obligations and history (BR-09).

### 0.4 Field mapping (verify against `database/schema.sql` before writing SQL)

| API field | Source |
| --------- | ------ |
| `JamaahPaymentRow.fullName` / `nomorPorsi` / `zone` | `users.nama_lengkap` / `users.nomor_porsi` / `users.zona` |
| `JamaahPaymentRow.batch` | `keberangkatan.kloter` (D2) |
| `totalObligation` | `SUM(user_payment_obligations.amount_idr)` per jamaah |
| `totalPaid` / `lastPaymentAt` | `SUM` / `MAX(paid_at)` of `payment_transactions` where `status = 'verified'` |
| `Obligation.*` | `user_payment_obligations` + `payment_items` (reuse the Jamaah normalizer shape) |
| `AdminTransaction.*` | `payment_transactions` + inventory of frozen FX fields |
| `OrganizationTransaction.*` | `organization_transactions` (new, Phase 1) + `users` for `recordedBy`/`relatedJamaah` |
| `LedgerRow.zone` | current `users.zona` for pilgrim rows; `organization_transactions.zone` for org rows |
| `recordedBy` | `users.nama_lengkap` via LEFT JOIN; `null` when the actor account is gone |
| `scope.zone` / `scope.batch` | resolved from `$_SESSION` for Leader; from the validated body for Admin |

---

## Phase 1 — Schema facts, approval gate, additive migration, and fixtures

> **Hard checkpoint.** Nothing in `1.3`–`1.7` may run until the user explicitly approves the DDL in `1.2`. No `.php` code is written in Phase 1.

### 1.1 Confirm schema facts and the additive-table plan
- [x] Re-read `database/schema.sql`; record `users.id` (`int(11)` signed), `users.nama_lengkap`, `users.nomor_porsi`, `users.zona`, `users.role`, `keberangkatan.kloter`/`status_jamaah`.
- [x] Record the exact current shape of `payment_items`, `user_payment_obligations`, `payment_transactions`, `exchange_rates`; confirm none of them needs a change.
- [x] Confirm `organization_transactions` does not already exist in the local database and is absent from `database/schema.sql`.
- [x] Confirm the local MariaDB version supports `ENUM`, `BIGINT UNSIGNED`, and additive InnoDB FKs.
- [x] Confirm how Admin/Leader identity, role, and zone are resolved: `api/login.php` seeds `$_SESSION['user_id'|'role'|'zona']`; `api/auth.php::getAuthenticatedUser()` re-reads `id`, `nama_lengkap`, `role`, `zona` from `users` per request; **neither `api/admin.php` nor `api/leader.php` calls it today**, so the new shared controller must own the session/role/zone guard.
- [x] Confirm `users.zona` is `enum('A','B','C','D','E','F') NULL` (no `"Zona A"` text) and that `api/auth.php` never sets a batch — `keberangkatan.kloter` remains the only kloter source.
- **Output:** a short facts table in the log entry for this batch (types + "no change needed" statements).

### 1.2 CONFIRMATION CHECKPOINT — one additive table (approval required)

> **Approved 2026-12-07.** The DDL, rationale, and blast radius were presented and the user explicitly approved (signed `INT(11)` for `related_user_id`/`recorded_by`, `BIGINT UNSIGNED` for `amount_idr`). Applied in 1.3–1.5.

- [x] Present the exact `CREATE TABLE organization_transactions` DDL from contract §10.2 to the user, together with the D1 signedness correction (`related_user_id`/`recorded_by` → `INT(11) NULL`) and the reason (`users.id` is signed; errno 150 precedent).
- [x] State the rationale explicitly: design 02/04/05 need organization income/expense rows with zone, type, amount, description, party, related jamaah, recorded actor, and a status the unified history can normalize.
- [x] State the blast radius: 1 new table, 1 primary key, 1 unique key, 2 secondary keys, 2 FKs to `users.id`; **zero** statements touching the six legacy tables or the four Jamaah finance tables.
- [x] Obtain explicit user approval in the conversation. **Do not execute any DDL before that approval.**
- **Output:** approval recorded in the log; the DDL text frozen for 1.3.

### 1.3 Append the approved DDL to the migration log
- [x] Append the approved `CREATE TABLE organization_transactions` (plus `AUTO_INCREMENT`/index/constraint statements in the file's existing style) to `database/migrations.sql` with a `2026-12-07` date comment.
- [x] Keep money as `BIGINT UNSIGNED`; never `FLOAT`/`DOUBLE`. `zone` stores `A`–`F` only.
- [x] Add no `corrected` enum value and no audit/correction table (D12).
- **Output:** additive-only migration block, replay-safe, no `DROP`/`TRUNCATE`/`ALTER` on protected tables.

### 1.4 Mirror the table into the canonical dump
- [x] Add the same table to `database/schema.sql` in phpMyAdmin dump style (backticked identifiers, `ENGINE=InnoDB`, `utf8mb4`, separate index/`AUTO_INCREMENT`/constraint sections, alphabetical placement).
- [x] Do not modify any existing table block, index block, or FK block in that file.
- **Output:** `schema.sql` remains a full re-importable dump (11 tables).

### 1.5 Apply and verify locally
- [x] Apply the new block to `simak_db` via phpMyAdmin import or `mysql.exe`.
- [x] Verify the table exists with the approved columns/types/nullability, both FKs resolve to `users.id`, and `reference_no` rejects a duplicate (errno 1062).
- [x] Verify an insert with an unknown `related_user_id`/`recorded_by` is rejected (errno 1452) and that `ON DELETE SET NULL` is in place.
- [x] Re-import `database/schema.sql` into a scratch database and confirm 0 errors, then drop the scratch database.
- **Output:** verification table (check → result) in the log.

### 1.6 Create deterministic organization fixtures
- [x] Create `database/seeds/finance_organization.sql` (idempotent; unique `reference_no` + `ON DUPLICATE KEY UPDATE` or guarded inserts).
- [x] Insert `posted` income and expense rows across zones A–F and at least three WIB months so design 01 `monthlyActivity` and design 04 zone rows are non-empty.
- [x] Include one `pending` and one `void` row so history status normalization and "effective rows only" totals are provable.
- [x] Bind `recorded_by` to an existing admin resolved at runtime (`SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1`); bind `related_user_id` to existing jamaah only where a relation is realistic, otherwise `NULL`.
- [x] Anchor date-relative expectations in the seed's read-only self-check queries; add a commented teardown block limited to seeded `reference_no` values.
- [x] Never insert into or update `users`, `keberangkatan`, `attendances`, `events`, `landing_sections`, `app_settings`, or the four Jamaah finance tables.
- **Output:** expectations table for later verification (per-zone income/expense/balance, effective totals, 6-month matrix, history counts by status).

### 1.7 Prove fixture isolation
- [x] Capture `CHECKSUM TABLE` + row counts for the six legacy tables and the four Jamaah finance tables before and after the seed.
- [x] Run the teardown block, confirm `organization_transactions` returns to 0 rows, re-run the seed, and re-confirm the expectations table.
- [x] Confirm no user, zone, obligation, or transaction row was created or modified.
- **Output:** before/after evidence recorded in the log; seed left applied locally for Phase 3–7 testing.

---

## Phase 2 — Shared controller foundation (no endpoints yet)

### 2.1 Controller skeleton and response envelope
- [x] Create `controllers/AdminLeaderFinanceController.php`: constructor receives the PDO connection; `require_once __DIR__ . '/../api/auth.php'` only.
- [x] Add private `respond($statusCode, $statusText, $message, $data = null, $errors = null)`: `data` on `200` only (never `null`, `[]` when empty), `errors` on `400` only, nothing extra on `401`/`500`.
- [x] Use `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`; `500` copy is the fixed Indonesian message and the real cause goes to `error_log` only.
- **Output:** envelope behaviour matches contract §4.1–§4.3 and the Jamaah envelope already proven in production.

### 2.2 Session guard, role resolution, and scope resolver
- [x] Call `getAuthenticatedUser($this->conn)` before reading any payload field.
- [x] No session/expired/deleted user → `401` "Sesi login tidak valid, silakan login kembali."
- [x] Resolve the expected role per entrypoint (`admin` for `admin.php`, `leader` for `leader.php`) and answer the exact §8 `401` message on mismatch.
- [x] Leader: take `zona` from the session, ignore body `zone`/`batch`, and answer `401` when `zona` is blank.
- [x] Admin: read validated `zone`/`batch` from the body (`all` default). *(Strict `all`/A–F and ≤20-character enforcement now provided by the 2.3 validators.)*
- [x] Build `scope` = `{ zone, batch, zoneLocked, batchLocked }` per contract §6.2 (leader: zone locked, batch `all` + unlocked per D3).
- [x] Build `capabilities` = `{ role, canManage, canViewAllZones, canViewAuditLog, writeActionsEnabled: false }` per contract §6.1.
- **Output:** both metadata objects available to every action; no query can run before scope resolution.

### 2.3 Strict input validators
- [x] Implement reusable validators: bounded integer, trimmed search, enum, zone (`all`/A–F), batch text ≤ 20, `period` (`all`/`YYYY-MM`/`YYYY-Qn`, year 1900–2100), ISO date, and pagination.
- [x] Implement `userId` and `transactionLimit` validation for the detail action.
- [x] Implement `startDate`/`endDate` cross-field check (`startDate` must not exceed `endDate`).
- [x] Collect only the first offending field; return `400` with the exact contract §8 message and no partial data.
- [x] Treat omitted/`null`/`""` as default and `"all"` as no filter.
- **Output:** validator matrix evidence (accept/reject cases) recorded in the log.

### 2.4 Serialization helpers
- [x] Run `SET time_zone = '+07:00'` once per request before the first finance query.
- [x] Add `formatWibTimestamp()` (`Y-m-d\TH:i:sP`), `formatDateOnly()` (`YYYY-MM-DD`), `nullIfBlank()`, `toIdrInt()` (int + safe-integer assert), and `toDecimalFloat()` (fixed precision).
- [x] Ensure nullable fields emit `null`, never `""`/`"NULL"`/`"-"`/`"00:00"`.
- **Output:** raw JSON money values unquoted (for example `"amount":45000000`).

### 2.5 Status normalizer and effective-row constants
- [x] Add constants for roles, `all`, zones A–F, effective statuses, and the §5.1 normalization map.
- [x] Add `normalizeTransactionStatus($source, $raw)` implementing D6; never emit `corrected` in Phase 1.
- [x] Add the effective-row predicates used by every aggregate (jamaah `verified`; organization `posted`).
- **Output:** one status/enum authority reused by all six actions.

---

## Phase 3 — Shared read model (queries + normalizers)

### 3.1 Jamaah payment aggregate query
- [x] Write the scoped aggregate: `users` → obligations → `payment_items` → verified transaction sums, grouped per jamaah.
- [x] Apply the scope predicate in SQL: Admin `(:zone = 'all' OR u.zona = :zone)` and batch via the D2 subquery; Leader `u.zona = :session_zone`.
- [x] Resolve `batch` with the D2 precedence expression and expose it as a derived column.
- [x] Derive per-jamaah `totalObligation`, `totalPaid`, `totalOutstanding`, `paidPercentage`, aggregate `status` (D2 override honored), and `lastPaymentAt` (latest verified).
- [x] Exclude jamaah with zero obligations.
- **Output:** one query shape reusable by 4.1 and 4.2; no N+1 per jamaah.

> **Batch 1 (2026-12-07):** the scoped per-obligation aggregate landed as `buildPilgrimSummary()` for §7.1 — verified-only sums pre-grouped per obligation, D2 override, zero-obligation jamaah excluded, zone + D2 batch predicate in SQL. The derived `batch` column, `lastPaymentAt`, and the per-jamaah row projection stay open for 4.2.
>
> **Batch 2 (2026-12-08):** `buildJamaahAggregateRowsSql()` completes 3.1 — one scoped SQL aggregate (`users` → `user_payment_obligations` → `payment_items` → verified pre-aggregate) exposing the D2 `batch` column, `totalObligation` / `totalPaid` / `totalItems` / `paidItems` / `partialItems`, the `paid`/`partial`/`unpaid` aggregate status (same D2 override expression as `normalizeObligationStatus()`), and `lastPaymentAt = MAX(verified paid_at)`. Zone and D2 batch run in SQL before `LIMIT`; zero-obligation jamaah never enter the derived table. Verified byte-identical to `buildPilgrimSummary()` on both `simak_db` and a scratch copy.

### 3.2 Obligation and transaction fetcher for the detail action
- [x] Fetch one jamaah's obligations with the verified aggregate, joined to `payment_items`, **without** an `is_active` filter (BR-09).
- [x] Normalize to the contract §6.7 `Obligation` shape (identical to the Jamaah contract).
- [x] Fetch the jamaah's `payment_transactions` joined for `paymentItemName`/`category` and LEFT JOIN `users` for `recordedBy`; order `paid_at DESC, id DESC`.
- [x] Normalize to the contract §6.8 `AdminTransaction` shape with the D6 status map and frozen FX fields.
- [x] Enforce the leader cross-zone check **before** returning data → `401` "Anda tidak memiliki akses ke data di luar zona Anda."
- **Output:** detail payload builder with `transactionsTotal` counting all rows and `transactions` sliced to `transactionLimit`.

> **Batch 2 (2026-12-08):** `fetchJamaahIdentity()`, `fetchJamaahObligations()`, `buildJamaahDetailSummary()`, `fetchJamaahTransactions()`, `normalizeAdminTransactionRow()`, and `countJamaahTransactions()` land the §6.7 / §6.8 builders. `requireLeaderZoneMatch()` runs before any obligation or transaction read; `transactionsTotal` is a separate `COUNT(*)`; D2 override, frozen FX, and D6 status normalization are reused, not re-implemented.

### 3.3 Organization transaction fetcher and normalizer
- [x] Query `organization_transactions` joined to `users` (actor) and LEFT JOIN `users` (related jamaah).
- [x] Apply leader `t.zone = :session_zone`, admin `(:zone = 'all' OR t.zone = :zone)`, `type`, WIB `period`, and escaped literal search in SQL before `LIMIT`.
- [x] Normalize to contract §6.5 `OrganizationTransaction` (`occurredAt` at `00:00:00+07:00` when no time is captured, `direction` from `type`, `relatedJamaah` only when the user still exists).
- [x] Build scoped `summary` (`totalIncome`, `totalExpense`, `balance`, `transactionCount`) from effective rows only, plus `filteredSummary`.
- **Output:** org list rows + both summaries with counts that equal `pagination.total`.

### 3.4 Ledger mapping, merge, and pagination helpers
- [x] Map an organization row to the contract §6.6 `LedgerRow` and map a verified/pending/rejected jamaah payment to the same shape (`jamaah_payment`).
- [x] Merge both sources in PHP, sort `occurredAt DESC, id DESC`, and paginate; keep `sourceId` distinct from the string `id`.
- [x] Compute `summary` (`totalTransactions` any status, `totalIncome`/`totalExpense`/`totalJamaahPayment` effective only) and `filteredSummary`.
- [x] Ensure `search`, `type`, `status`, and inclusive WIB date range filter the merged list, while `batch` is never accepted here.
- **Output:** one merge helper used by 4.1 `recentTransactions` and 5.3 history.

> **Batch 1 (2026-12-07):** both `LedgerRow` mappers (`jamaah_payment` and `organization_income`/`organization_expense`) plus the merge, `occurredAt DESC, id DESC` sort, and slice landed for §7.1 `recentTransactions`. The merged-list pagination, the history summaries, and the search/status/date-range filters stay open for 5.3.
>
> **Batch 3 (2026-12-08):** 3.4 closed. `buildJamaahLedgerWhere()` / `buildOrganizationLedgerWhere()` push zone scope, `type`, `status` (display → raw enum via `JAMAAH_RAW_STATUS_BY_DISPLAY` / `ORGANIZATION_RAW_STATUS_BY_DISPLAY`, `corrected` matches nothing), escaped literal `search`, and the half-open WIB bounds of `resolveDateRangeBounds()` into SQL. `fetchJamaahLedgerTotals()` / `fetchOrganizationLedgerTotals()` feed `buildLedgerSummaryBlock()` (`totalTransactions` any status; the three money fields effective only, one domain each). `fetchLedgerSlice()` caps each source at `offset + perPage`, merges, sorts through the shared `sortLedgerRows()`, and slices; `totalPages` is `0` on an empty result. `batch` is stripped before scope resolution.

### 3.5 Filter options and month matrix builders
- [x] `filterOptions.zones`: A–F for Admin, session zone only for Leader.
- [x] `filterOptions.batches`: derived from scoped jamaah rows (Admin) / visible session scope (Leader); never hardcoded.
- [x] `filterOptions.periods`: derived from scoped organization rows, descending.
- [x] `monthlyActivity`: exactly 6 ascending WIB months ending at the current month, zero-filled from organization rows only.
- **Output:** DB-derived option lists, no literals beyond the fixed zone alphabet.

> **Batch 1 (2026-12-07):** `filterOptions.zones`, `filterOptions.periods`, and the zero-filled 6-month `monthlyActivity` landed. `filterOptions.batches` stays open for 4.2.
>
> **Batch 2 (2026-12-08):** `fetchJamaahBatchOptions()` closes 3.5 — `DISTINCT` D2 kloter values from the scoped jamaah aggregate, blanks dropped, natural order (`9` before `10`). A leader sees only the session-zone batches. Proven dynamic: `[]` on `simak_db` (all kloter blank), `["14","15"]` admin and `["15"]` leader in a scratch copy, and zone-filtered `["14"]` for zone B.

---

## Phase 4 — Endpoints A: overview and jamaah views

### 4.1 `get_finance_overview`
- [x] Public `getFinanceOverview($data)`; validate `zone`, `batch`, `recentLimit` (Admin fields; leader values ignored).
- [x] Assemble `capabilities`, `scope`, `pilgrimSummary` (batch-narrowed), `organizationSummary` (zone-scoped), `monthlyActivity`, `recentTransactions`.
- [x] Ensure `pilgrimSummary` uses verified rows only and `organizationSummary` never includes pilgrim payments (BR-01/BR-13/BR-14).
- [x] Sort `recentTransactions` by `occurredAt DESC, id DESC` and slice to `recentLimit`; empty list → `[]`.
- **Output:** contract §7.1 payload; `monthlyActivity` always 6 entries.

> **Batch 1 (2026-12-07):** implemented as `getFinanceOverview()`. Scope resolves before any payload field; `recentLimit` defaults to 5 and rejects non-integers/out-of-range; `batch` narrows only `pilgrimSummary`; leader body `zone`/`batch` are ignored. CLI-verified for Admin (all/zones A–F, batch, recentLimit 1/20) and Leader zone F.

### 4.2 `get_jamaah_payment_summary`
- [x] Public `getJamaahPaymentSummary($data)`; validate `search`, `zone`, `batch`, `status`, `page`, `perPage`.
- [x] Return scoped `summary` (unfiltered) and `filteredSummary` (no `paidPercentage`) built from the 3.1 aggregate.
- [x] Filter by literal search over `fullName` + `nomorPorsi`, exact `zone`/`batch`/`status`; order `unpaid → partial → paid`, `fullName ASC`, `userId ASC`; paginate in SQL.
- [x] Return `filterOptions` and `pagination` (`totalPages = 0` when empty; page past the end → `items: []`).
- [x] Leader: `filterOptions.zones` = session zone only, `filterOptions.batches` = visible scope only.
- **Output:** contract §7.2 payload; `pagination.total` equals the jamaah count.

> **Batch 2 (2026-12-08):** implemented as `getJamaahPaymentSummary()`. `summary` ignores admin `zone`/`batch` (role scope) while `filteredSummary`/`items`/`pagination` follow every filter; ordering and status rank live in SQL; leader body `zone`/`batch` are ignored. CLI-verified for Admin (filters, search literals, pagination boundaries, validation errors) and Leader zone F.

### 4.3 `get_jamaah_payment_detail`
- [x] Public `getJamaahPaymentDetail($data)`; validate required `userId` and optional `transactionLimit` (default 20, 1–50).
- [x] Enforce leader same-zone check before any row is returned.
- [x] Return `capabilities`, `scope`, `jamaah`, `summary` (item counts + `nextDueDate`), `obligations`, `transactions`, `transactionsTotal`.
- [x] Ensure `summary.totalItems = paidItems + partialItems + unpaidItems` and `transactionsTotal` counts all rows.
- **Output:** contract §7.3 payload; obligations for inactive items included.

> **Batch 2 (2026-12-08):** implemented as `getJamaahPaymentDetail()`. A non-existent or non-jamaah `userId` answers `400` with `errors.userId = "Jamaah tidak ditemukan."`; cross-zone leaders get `401` before any read. Inactive item 10 is returned, the D2 override marks obligation 11 `paid`, FX fields come from the stored snapshot, and `transactionsTotal` (8) is independent of `transactionLimit` (1/20/50 verified).

---

## Phase 5 — Endpoints B: organization, zone summary, history

### 5.1 `get_organization_finance`
- [x] Public `getOrganizationFinance($data)`; validate `search`, `type`, `zone`, `period`, `page`, `perPage`.
- [x] Return scoped `summary`, `filteredSummary`, `items`, `filterOptions`, `pagination` from the 3.3 fetcher.
- [x] Order `occurredAt DESC, id DESC`; empty result → `items: []`, `totalPages: 0`; `balance` may be negative.
- **Output:** contract §7.4 payload with `transactionCount == pagination.total`.

> **Batch 1 (2026-12-07):** implemented as `getOrganizationFinance()`. `batch` is stripped before scope resolution (no kloter filter on this action); `summary` ignores filters while `filteredSummary`/`items`/`pagination` follow them; `page` past the last row returns `items: []`. CLI-verified for Admin (filters, literal `%`/`_`/quote search) and Leader zone F.

### 5.2 `get_zone_finance_summary`
- [x] Public `getZoneFinanceSummary($data)`; validate `zone` and `period`.
- [x] Admin `zone: "all"` → all six zones A–F, zero-filled when a zone has no rows; Admin specific zone → exactly one row.
- [x] Leader always receives one row for the session zone, even when the body sends `zone: "all"`.
- [x] Build `summary` as the sum of the returned rows with `zoneCount` = row count; effective money rows, any-status `transactionCount`.
- **Output:** contract §7.5 payload usable directly as the design 04 chart series.

> **Batch 3 (2026-12-08):** implemented as `getZoneFinanceSummary()`. `resolveZoneSummaryZones()` returns A–F (admin `all`), one zone (admin filter), or the locked session zone (leader). `fetchZoneOrganizationTotals()` groups `posted` income/expense plus any-status `transactionCount` per zone with the WIB `period`; `fetchZonePilgrimTotals()` groups the shared jamaah aggregate per zone, so `batch` narrows pilgrim money only. Every zone row carries `pilgrim` (batch-narrowed) and `organization` (zone/period only) as separate objects, with the §7.5 flat organization fields mirrored for the chart; `totals` keeps both domains apart. Admin `batch` is validated by the scope resolver but never narrows `organization`. CLI-verified for Admin (all/zones/period/batch) and Leader zone F.

### 5.3 `get_finance_transaction_history`
- [x] Public `getFinanceTransactionHistory($data)`; validate `search`, `type`, `zone`, `status`, `startDate`, `endDate`, `page`, `perPage`.
- [x] Merge jamaah payments and organization rows via 3.4; apply scope in SQL before merge/pagination.
- [x] Return `summary`, `filteredSummary`, `items`, `filterOptions`, `pagination`; `totalTransactions` counts any status, money totals effective only.
- [x] Keep `totalJamaahPayment` separate from organization income/expense; never expose `batch` here.
- **Output:** contract §7.6 payload; no separate detail action is required.

> **Batch 3 (2026-12-08):** implemented as `getFinanceTransactionHistory()`. `batch` is stripped before scope resolution; `zone` is validated for Admin and locked for Leader. `summary` uses the role scope with empty filters, `filteredSummary` every filter, and `pagination.total` equals `filteredSummary.totalTransactions`. `filterOptions` returns `zones` (A–F / session zone), `types`, and `statuses` without the `all` sentinel; the `status` filter also accepts the raw `verified` / `rejected` aliases and normalizes them to `posted` / `cancelled`. CLI-verified for Admin (types, statuses, zones, date range, search literals, pagination, merged tie-break) and Leader zone F.

---

## Phase 6 — Entrypoint wiring (additive only)

### 6.1 Mount on `api/admin.php`
- [x] Add `require_once __DIR__ . '/../controllers/AdminLeaderFinanceController.php'` beside the existing controller require.
- [x] Instantiate after `$adminController` with the same `$conn`.
- [x] Append six `case` blocks before `default`, each passing `$requestData` and `break`ing; keep `snake_case` action names.
- [x] Leave CORS, logger, session bootstrap, payload parsing, and every existing case byte-identical.
- **Output:** `git diff api/admin.php` strictly additive.

### 6.2 Mount on `api/leader.php`
- [x] Mirror 6.1 with `$leaderController` untouched and the same six cases.
- [x] Do not change the leader CORS/logger block or the `default` branch.
- **Output:** `git diff api/leader.php` strictly additive; both entrypoints share one controller.

### 6.3 Scope-creep guard
- [x] Confirm `api/user.php` receives no new route and no finance action leaks into the jamaah surface.
- [x] Grep the new controller for `INSERT`/`UPDATE`/`DELETE`/`REPLACE`/`CREATE`/`DROP`/`ALTER`/`TRUNCATE` → 0 matches.
- [x] Confirm the six legacy tables and four Jamaah finance tables have no DDL anywhere in the diff.
- **Output:** diff limited to the new controller, the two entrypoints, `database/`, and tracking docs.

> **Batch 1 (2026-12-09):** wiring landed on both entrypoints. `git diff --numstat` reports `30 0 api/admin.php` and `30 0 api/leader.php` — one `require_once`, one instantiation, and six `case` blocks each, nothing else. Live Apache checks: unknown action keeps the legacy `404`; no session → `401` session message; admin cookie on `leader.php` / leader cookie on `admin.php` → `401` role message; all six actions → `200` for Admin (id 1, `scope.zone: all`, `canManage: true`) and Leader (id 296, zone F, `scope.zone: F`, `canManage: false`). Controller grep for write keywords → 0 SQL statements (5 prose hits: "replace", "Drop", "deleted", `str_replace`, "dropping"). `CHECKSUM TABLE` unchanged on all 10 protected tables before vs after the edit.

---

## Phase 7 — Verification

### 7.1 Static checks
- [x] `php -l` on the new controller and both entrypoints (`C:\xampp\php\php.exe -l` if `php` is not on PATH).
- [x] Grep for `number_format`, `"Rp"`, `rtrim`, `. "0"`, and `(string)` casts on money fields.
- [x] Grep for `$data['user_id']`, `$data['zone']`, `$data['batch']` reads that bypass scope resolution.

### 7.2 Database assertions
- [x] Recompute with SQL: total obligations, verified sums, per-obligation paid sums, per-zone income/expense/balance, effective vs any-status counts, 6-month matrix.
- [x] Confirm pending/rejected/void rows are absent from every money total but present in `totalTransactions`.
- [x] Confirm `paidItems + partialItems + unpaidItems = totalItems` and that `summary` ignores filters while `filteredSummary` follows them.
- [x] Confirm `totalJamaahPayment` never appears in organization income/expense.

> **Batch 1 (2026-12-09):** 7.1–7.2 closed without touching production code. `php -l` clean on all three files; 0 hits for `number_format`/`"Rp"`/`rtrim`/`. "0"` and 0 `(string)` casts on money fields; the only `$data['zone']`/`$data['batch']` reads are inside the Admin branch of `buildScope()`, and `$data['user_id']` is never read. SQL recomputation matched the live Admin `200` payloads exactly (obligations `58000000`, verified `37000000`, org income/expense/balance `156000000`/`67150000`/`88850000`, org any-status count `27`, history `35` rows, 6-month matrix `2026-07`–`2026-12`, per-zone balances A–F). Pending/rejected/void rows are counted but never summed; `paidItems + partialItems + unpaidItems = totalItems` (1+2+2=5); `totalJamaahPayment` stays outside organization totals.

### 7.3 Admin HTTP matrix (`POST admin.php`, JSON body, real session cookie)
- [x] Six actions with defaults → `200`, `capabilities.canManage = true`, `writeActionsEnabled = false`, `scope` unlocked.
- [x] `zone`/`batch` filters narrow `pilgrimSummary` and the lists; invalid values → `400` with the matching field.
- [x] `get_jamaah_payment_summary` pagination boundaries, `status` filter, search trimming, wildcard characters.
- [x] `get_jamaah_payment_detail` missing/invalid `userId`, `transactionLimit` bounds, `transactionsTotal`.
- [x] Organization `period` (`YYYY-MM`, `YYYY-Qn`, `all`) and history `startDate`/`endDate` including the reversed-range error.
- [x] Unknown action keeps the existing `404` branch.

### 7.4 Leader scope matrix (`POST leader.php`)
- [x] Missing session → `401` session message; admin cookie → `401` leader-only message.
- [x] Leader without `zona` → `401` "Akun leader belum memiliki zona yang ditetapkan. Hubungi admin."
- [x] Body `zone`/`batch` cannot widen scope; responses echo the locked session scope.
- [x] Cross-zone `userId` → `401` "Anda tidak memiliki akses ke data di luar zona Anda."
- [x] `get_zone_finance_summary` returns exactly one zone row even for `zone: "all"`.
- [x] `filterOptions.zones` contains only the session zone.

> **Batch 2 (2026-12-09):** 7.3–7.4 closed without touching production code. Admin defaults are `200` with `canManage: true`, `writeActionsEnabled: false`, `scope.zone: "all"`, both locks `false`; `zone`/`batch` narrow `pilgrimSummary` and the lists while invalid values answer `400` with one `errors` key; pagination, `status`, trimmed/literal `search`, `period`, and date-range checks all match expectations (reversed range → `errors.startDate`, unknown action → legacy `404`). Leader checks pass: no session → session `401`, admin cookie → leader-only `401`, body `zone: "A"`/`batch: "14"` ignored (`scope.zone: F`, locked), cross-zone `userId` → cross-zone `401`, zone summary → one `F` row, `filterOptions.zones` → `["F"]`. The blank-zone branch was exercised at controller level (no leader row with blank `zona` exists locally) and emits the exact `401` message. Observation recorded in the log: organization-list `summary` follows the Admin `zone` filter while jamaah/history `summary` stay role-scoped — inconsistent, left for a decision.

### 7.5 Payload integrity
- [x] Raw JSON: money/percentage/IDs unquoted; `transactionLimit`/`page` numbers.
- [x] Nullable fields emit `null`; empty lists `[]`; `pagination.totalPages = 0` when empty.
- [x] Timestamps end `+07:00`; `occurredAt` date-only rows render `T00:00:00+07:00`.
- [x] `corrected` never appears in any Phase 1 response.

### 7.6 Error envelope and leak checks
- [x] Every `400` has `status: "failed"`, Indonesian `message`, and exactly one `errors` key with the contract §8 text.
- [x] Every `401` carries no `data`/`errors`; every `500` is the generic Indonesian message with no SQL, table, or stack text.
- [x] No response returns `200` with `status: "failed"`.

> **Batch 3 (2026-12-09):** 7.5–7.6 closed without touching production code. 29 live probes (13 success, 12 validation `400`, 4 `401`) parsed clean: 0 quoted numerics on `200` (`"totalPaid":37000000`, `"paidPercentage":63.8`, `"userId":43`, `"page":9`), all 10 observed nullable fields emit `null` and never `""`, empty results return `items: []` with `totalPages 0` (and `1` only for a page past the end), 45 ISO timestamps all end `+07:00`, and no transaction status is `corrected` (it survives only as an accepted `filterOptions.statuses` enum value). Every `400` is `status: "failed"` + `Parameter permintaan tidak valid.` + exactly one `errors` key and no `data`; every `401` carries only `status`/`message`; no `200` reported `failed`, and no response leaked SQL, table names, or stack text. No `500` occurred, so that path was confirmed statically (`respondServerError()` emits the fixed Indonesian message and logs the cause). The date-only `occurredAt` → `T00:00:00+07:00` case is not observable from current fixtures (0 of 27 organization rows sit at `00:00:00`); the single formatter path was checked in code instead.

### 7.7 Regression
- [x] Existing admin actions (for example `get_users_list`, `get_events`) still behave identically.
- [x] Existing leader actions still behave identically.
- [x] `logs/api_request_YYYY-MM-DD.log` records all six actions.
- [x] `git status` shows only intended files; no temporary harness, session file, or seed leftover outside `database/seeds/`.

> **Batch 4 (2026-12-09):** 7.7 closed Phase 7. `admin.php get_users_list` → `200` `Successfully retrieved all users.`; `admin.php get_events` → `200` `Daftar event berhasil diambil`; `leader.php get_events` without payload identity → `400` `Leader ID atau Zone diperlukan untuk otorisasi.` (both match the Phase 6 baseline). `api/admin.php`, `api/leader.php`, and the controller are byte-identical to the Phase 6 commit, so the rest of the legacy surface is unchanged by construction. `logs/api_request_2026-12-09.log` contains all six finance actions (`get_finance_overview` 39, `get_jamaah_payment_summary` 28, `get_jamaah_payment_detail` 24, `get_organization_finance` 21, `get_zone_finance_summary` 12, `get_finance_transaction_history` 21 occurrences). No untracked files, no probe scripts or test `sess_*` files remain, and `database/seeds/` holds only the two expected seed files.

---

## Phase 8 — Handoff and definition of done

### 8.1 Documentation and log distillation
- [x] Distill the `implementation-log.md` entries into a Frontend API reference for Admin & Leader (action → request fields → response fields → errors), reusing the contract examples. *(Delivered in Sub-phase 8.2 as `docs/finance-simak/admin-leader/admin-leader-docs-api-v1.md`.)*
- [x] Final response lists every SQL change (the single `organization_transactions` block in `database/migrations.sql` + `database/schema.sql`) so production can be updated safely.
- [x] Final response lists changed/created files and records decisions D1–D14 plus the fixture expectations.

> **Batch 1 (2026-12-09):** 8.1 handoff audit closed, documentation only — no `.php`/`.sql`, seed, or protected-table change. The SQL change list and the file/decision/fixture inventory were re-derived from the Phase 1.3–1.7 entries rather than re-read from code, and are reported in the session's final response. `git status --porcelain --untracked-files=all` is clean. The Frontend API reference checkbox stayed open in that batch and was closed in 8.2.

> **Batch 2 (2026-12-10):** the Frontend API reference landed as `docs/finance-simak/admin-leader/admin-leader-docs-api-v1.md` (documents only — no `.php`/`.sql`, seed, or protected-table change). It covers transport/auth/role scope, the verified envelope + type + error catalogue, all six actions with request bounds and response shapes, and the deterministic seed expectations for `USE_MOCK = false`. The remaining 8.1 checkbox is now `[x]`, so Phase 8 is fully closed.

### 8.2 Acceptance checklist (mirrors contract §12)
- [x] Six actions are `POST` to `admin.php`/`leader.php`, JSON body, no query string, no `Authorization` header.
- [x] Missing/expired session or wrong entrypoint role → `401` with the exact Indonesian message.
- [x] Leader scope comes from the session; body `zone`/`batch` cannot widen it.
- [x] Leader without a zone → `401`; cross-zone `userId` → `401`.
- [x] Admin can filter `zone`/`batch`; leader sees only session-zone data.
- [x] Every `200` includes `capabilities` and `scope`.
- [x] `canManage` is `true` for Admin / `false` for Leader; `writeActionsEnabled` is `false`.
- [x] Money fields are JSON numbers, never formatted strings.
- [x] Timestamps are ISO-8601 `+07:00`; dates are `YYYY-MM-DD`.
- [x] `data` is never `null`; lists are `[]`; `totalPages` is `0` when empty.
- [x] `summary` ignores filters; `filteredSummary` follows filters.
- [x] Only `verified` transactions increase `paidAmount`/`totalPaid`/`totalJamaahPayment`.
- [x] `totalJamaahPayment` is never added to organization income/expense.
- [x] History `totalTransactions` counts any status; money totals count effective rows only.
- [x] `corrected` is derived and never stored.
- [x] `400` has exactly one `errors` key with the exact Indonesian message; `500` leaks nothing.
- [x] No `ALTER`/`CREATE` on the six legacy SIMAK tables; the four Jamaah finance tables keep their schema.
- [x] Exactly one new table exists: `organization_transactions`.

> **Batch 1 (2026-12-09):** all 18 acceptance items ticked against evidence already recorded in the log (Phase 6 wiring, 7.1–7.7, and the post-Phase 7 `summary` fix); no test was re-run in this batch. Two items rest on recorded qualifications: `corrected` is accepted only as a `filterOptions.statuses` enum value and never emitted as a row status (7.5 entry), and the `500` envelope is proven statically because no live `500` was induced (7.6 entry).

---

**Sequencing note:** Phase 1 must be approved and applied before Phases 3–5 can be verified. Phase 2 is a prerequisite for every endpoint. Phases 4 and 5 are independent of each other and can be split across sessions. Phase 6 is a small additive edit that should land after the controller is verified, and Phase 7 is the only phase allowed to change nothing but tests/tracking docs. Phases 7 and 8 must run one sub-phase at a time.
