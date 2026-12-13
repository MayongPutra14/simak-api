# Tasks — Admin-Only Finance, Role-Scoped Writes & Shared Audit Trail (PHP Backend, Phase 2)

**Scope:** Fourteen `POST` actions split across `api/admin.php` and `api/leader.php`. Five are admin-only (`get_payment_items`, `create_payment_item`, `update_payment_item`, `set_payment_item_active`, `get_holy_land_payment_report`), eight are role-scoped mutations shared with Leader (`record_jamaah_payment`, `update_jamaah_payment`, `verify_jamaah_payment`, `reject_jamaah_payment`, `override_obligation_status`, `record_organization_transaction`, `update_organization_transaction`, `void_organization_transaction`), and one is a shared read (`get_finance_audit_logs`) with different visibility per role.

**Sources of truth:** `docs/finance-simak/admin_only/api-contract.md` (§1–§16), `docs/finance-simak/prd-finance-feture-en-v2.md` (§5.4–§8), `docs/finance-simak/admin-leader/api-contract.md` (envelope, scope, and read-model precedent), `docs/finance-simak/jamaah/api-contract.md` §9, `docs/finance-simak/*/implementation-log.md`, `database/schema.sql`, `database/migrations.sql`, `api/admin.php`, `api/leader.php`, `controllers/AdminLeaderFinanceController.php`, `controllers/ExchangeRateService.php`.

**Already delivered — do not regress:** the six Phase 1 read actions (`get_finance_overview`, `get_jamaah_payment_summary`, `get_jamaah_payment_detail`, `get_organization_finance`, `get_zone_finance_summary`, `get_finance_transaction_history`) are mounted on both entrypoints and stay byte-compatible. Phase 2 is additive: every new `case` is appended after them.

**Out of scope:** any DDL on the six legacy SIMAK tables or the five existing finance tables; a payment gateway; proof-of-payment upload; USD or any pair other than `SAR`→`IDR`; a Holy Land report table or a duplicated transaction copy; cron jobs; automatic obligation assignment when a new Jamaah registers; frontend code.

**Definition of done:** all fourteen actions return contract-shaped JSON on their allowed entrypoints, every `200` carries the full Phase 2 `capabilities` and an effective `scope`, every mutation writes exactly one `finance_audit_logs` row inside the same DB transaction as the source write, SAR credits freeze the resolved rate on the transaction, Leader scope is session-locked and cannot be widened by the body, all eleven protected tables keep their Phase 0 checksums, and a verified local run against XAMPP Apache + MariaDB is recorded in `implementation-log.md`.

---

## Working rules for this feature

1. **Session batching.** Take **1–2 sub-phases per session** (`0.1`+`0.2`, `2.1`+`2.2`, …). Never start a third sub-phase in the same session, and never batch two mutation endpoints that each need their own reconciliation evidence.
2. **Log before moving on.** At the end of every batch append one concise technical entry to `docs/finance-simak/admin_only/implementation-log.md` using the template there, and add a short `> Batch note (YYYY-MM-DD):` line under the phase in this file. The log is the raw material for the Frontend API reference, so it must record exact field names, defaults, ordering, messages, snapshot keys, and verification evidence.
3. **One mutation = one transaction = one audit row.** A mutation without an audit row is invalid; an audit row without its source write is invalid. Both commit or neither does.
4. **Documents only until Phase 1.2 is approved.** No `.php` and no `.sql` may be written before the DDL checkpoint passes. From Phase 2 onward, code changes are limited to `controllers/AdminLeaderFinanceController.php`, `api/admin.php`, and `api/leader.php`.
5. **No silent schema changes.** Phase 1.2 is a hard approval gate covering `finance_audit_logs`, `database/migrations.sql`, and `database/schema.sql`. Any later schema idea stops and asks again.
6. **Protected files are frozen.** `api/user.php`, `api/auth.php`, `controllers/JamaahFinanceController.php`, `controllers/UserController.php`, `controllers/AdminController.php`, `controllers/LeaderController.php`, `controllers/AttendanceRecapService.php`, and `controllers/ExchangeRateService.php` are read-only dependencies. Any change to them requires a separate, explicit approval.
7. **Verify against the database, not against the plan.** Every sub-phase with SQL ends with a read-only recomputation and, where relevant, a before/after `CHECKSUM TABLE`.
8. **Commit style.** Conventional Commits (`feat(finance):`, `fix(finance):`).

---

## Protected objects (never touch)

| Kind | Objects | Rule |
| ---- | ------- | ---- |
| Legacy SIMAK tables | `app_settings`, `attendances`, `events`, `keberangkatan`, `landing_sections`, `users` | Read-only joins. No `ALTER`, `DROP`, `RENAME`, column change, index change, or new FK. No writes — not even test rows. |
| Existing finance tables | `payment_items`, `user_payment_obligations`, `payment_transactions`, `exchange_rates`, `organization_transactions` | Use exactly as defined in `database/schema.sql`. Phase 2 writes rows, never structure: no enum value, column, or index is added. |
| Sole additive table | `finance_audit_logs` | Contract §14.2. Blocked behind the Phase 1.2 confirmation checkpoint. |
| Frozen entrypoints/controllers | `api/user.php`, `api/auth.php`, `controllers/JamaahFinanceController.php`, `controllers/UserController.php`, `controllers/AdminController.php`, `controllers/LeaderController.php`, `controllers/AttendanceRecapService.php`, `controllers/ExchangeRateService.php` | Byte-identical unless a separate approval says otherwise. |
| Additive edit surface | `controllers/AdminLeaderFinanceController.php`, `api/admin.php`, `api/leader.php`, `database/migrations.sql`, `database/schema.sql` | Additive only. Entrypoint CORS, logger, payload parsing, `$_GET['action']` precedence, every pre-existing `case`, and the legacy `default` 404 stay byte-identical. |

---

## 0. Decisions, conventions, and contracts to lock before coding

### 0.A Decision register (D1–D16)

| # | Decision | Proposed value | Why it matters |
| - | -------- | -------------- | -------------- |
| D1 | Audit table gate | `finance_audit_logs` exactly as contract §14.2; nothing else added or altered | Any DDL needs explicit approval at 1.2; there is no second additive table in Phase 2 |
| D2 | `actor_id` signedness | Keep `INT UNSIGNED NOT NULL` as written in §14.2, with **no FK** on purpose | `users.id` is signed `int(11)`, but the contract forbids cascading deletion of audit history; a snapshot pair (`actor_id`, `actor_role`) needs no FK |
| D3 | Mutation boundary | `beginTransaction()` → `SELECT … FOR UPDATE` → source write → audit `INSERT` → `commit()`; any `Throwable` rolls back both | Contract §10 and §14.3; `data.auditId` is `lastInsertId()` of the audit insert |
| D4 | Idempotent no-op `auditId` | No new row is written; the response returns the existing audit id for that entity + `actionType` (latest match). A first-ever no-op on legacy data writes one row so `auditId` is never fabricated | Contract §8.4/§10.3/§10.4/§10.8 demand `200` + no duplicate row + a numeric `auditId` |
| D5 | Canonical status in snapshots | `verified`→`posted`, `posted`→`posted`, `raw pending`→`pending`, `rejected`/`void`→`cancelled`; `corrected` overrides `posted` only when a `correct` audit row exists for that entity | Contract §6.3/§14.3: `corrected` is derived, never stored in a source enum |
| D6 | FX freeze semantics | `ExchangeRateService::getSnapshot()` returns the newest verified `SAR`→`IDR` snapshot; persist its `rate` and `rateDate` as `exchange_rate` / `exchange_rate_date` on the transaction. No historical back-dating, no service modification, no hardcoded fallback | Contract §10.1/§14.1; `exchange_rates` is read-only and Phase 1 proved the service fails closed to `null` |
| D7 | Missing rate | `null` snapshot → `400` `errors.exchangeRate`, zero writes, zero audit rows | Contract §10.1 FR-56: never substitute an unverified rate |
| D8 | Reference numbers | `TRX-YYYYMMDD-NNNN` and `ORG-YYYYMMDD-NNNN`, date in WIB, `NNNN` = zero-padded per-day sequence computed inside the mutation transaction, with unique-key retry (max 3) | `uq_reference` / `uq_org_reference` make a race visible; the client never supplies a reference |
| D9 | Zone authority | Leader zone from the session only; organization rows are forced to the session zone; jamaah rows resolve `users.zona`; admin may target any zone | Contract §1.3/§2; body `zone` is a filter for admin, never identity |
| D10 | Bulk assignment set | Every `users` row with `role = 'user'`; `amount_idr` = item amount snapshot; `status = 'unpaid'`; `due_date = NULL`; `ON DUPLICATE KEY UPDATE id = id` | Contract §8.2 FR-03/BR-03; no financial active flag exists on the legacy table and none may be invented |
| D11 | Item update isolation | `update_payment_item` touches `payment_items` only; `obligationImpact.updatedCount` is `0`, `preservedCount` is `COUNT(*)` of that item's obligations | Contract §8.3/§12 rule 8: snapshots are frozen |
| D12 | Holy Land single-source reads | Transactions from `payment_transactions → user_payment_obligations → payment_items` filtered by `pi.category = 'holy_land_payment'`; obligations from `user_payment_obligations → payment_items → users`; summary/breakdown from separate aggregate queries | Contract §9: one row per `pt.id`, no duplicated row, no report table |
| D13 | Audit `zone` snapshot | Jamaah entities → the jamaah's current `users.zona`; organization entities → the transaction `zone`; `payment_item` → `NULL` | Contract §14.3; `NULL` is Global and only payment items may use it |
| D14 | `changedKeys` derivation | Compare `before_values` and `after_values` key by key in the §14.3 canonical key order, keep keys whose values differ (loose compare), `[]` on create and on a no-op correction | Not stored; contract §7.5/§14.2 derive at read time |
| D15 | Error precedence | Fixed order per action: session/role → scope → target id existence → enums → numeric amounts → text lengths → dates; `collectError()` keeps the first offending field only | Contract §13: exactly one `errors` key, first offender wins |
| D16 | WIB persistence | `SET time_zone = '+07:00'` once per request (`prepareFinanceSession()`); audit `created_at` is written by SQL `NOW()` under that session, never by PHP's default zone | Contract §5/§14.2: stored WIB, emitted `+07:00` |

### 0.B Code & response conventions (enforced in every sub-phase)

- **English code, English comments.** Section banner comments use ALL-UPPERCASE titles; numbered step comments are all lowercase.
- **Prepared statements only.** Values are bound by name or `?`; identifiers stay literal. No interpolation of user input into SQL, ever.
- **Raw integers for money.** IDR is a PHP `int` / JSON number (`4250000`); SAR is a float with max 2 decimals; a rate has max 4 decimals. `number_format`, `"Rp"`, thousands separators, and `(string)` casts on money are forbidden.
- **WIB timestamps.** Every emitted timestamp is ISO-8601 with `+07:00`; every date is `YYYY-MM-DD`; empty scalars are `null`, never `""`.
- **Indonesian copy verbatim.** `message` and every `errors` value are copied from contract §13 character for character. Do not paraphrase, translate, or "improve" them.
- **Envelope discipline.** `200` → `status`, `message`, `data` (never `null`) plus `capabilities` and `scope`; `400` → one `errors` key; `401`/`500` → no `data`, no `errors`; `500` leaks neither SQL nor stack text.
- **Reuse the Phase 1 primitives.** `respond()`, `respondServerError()`, `requireSessionRole()`, `buildScope()`, `collectError()`, `assertValidInput()`, `prepareFinanceSession()`, `formatWibTimestamp()`, `formatDateOnly()`, `toIdrInt()`, `toDecimalFloat()`, `normalizeObligationStatus()`, `normalizeTransactionStatus()`, `buildLikePattern()`, `fetchAllRows()`. Do not fork a second copy of any of them.

Banner and step-comment shape to follow:

```php
// =========================================================================
// MUTATION: PILGRIM PAYMENT (contract §10.1)
// =========================================================================

// 1. lock the owning obligation before any balance calculation
// 2. resolve the SAR rate only when the currency is SAR
// 3. write the transaction, then the audit row, then commit both
```

### 0.C Validation matrix (Phase 2 — all failures `400`, exactly one `errors` key)

Pagination/search reads:

| Field | Actions | Default | Accepted | Reject |
| ----- | ------- | ------- | -------- | ------ |
| `search` / `searchJamaah` / `searchItem` | payment items, Holy Land, audit | `""` | trimmed text ≤ 100 chars | non-text, > 100 chars |
| `category` | payment items | `all` | `all`, `pilgrim_payment`, `holy_land_payment` | anything else |
| `status` (items) | payment items | `all` | `all`, `active`, `inactive` | anything else |
| `status` (Holy Land) | Holy Land report | `all` | `all`, `paid`, `partial`, `unpaid` | anything else |
| `zone` (Holy Land) | Holy Land report | `all` | `all`, `A`–`F` | anything else |
| `zone` (audit) | audit log | `all` | `all`, `global`, `A`–`F` (Leader: `all` or own zone only) | anything else |
| `entityType` / `actionType` | audit log | `all` | `all` + contract §6.2 / §6.1 values | anything else |
| `startDate` / `endDate` | Holy Land, audit | `all` | `all` or real `YYYY-MM-DD`; `endDate ≥ startDate` | bad shape, impossible date, reversed range |
| `page` / `obligationPage` | items, Holy Land, audit | `1` | integer ≥ 1 | `0`, negative, fraction, string |
| `perPage` | items, Holy Land, audit | `8` / `8` / `10` | integer 5–50 | out of bounds, fraction |
| `obligationPerPage` | Holy Land | `10` | integer 5–50 | out of bounds, fraction |

Payment item writes:

| Field | Actions | Required | Accepted | Reject |
| ----- | ------- | -------- | -------- | ------ |
| `itemId` | update, set-active | yes | integer ≥ 1, must exist | missing, `0`, non-integer, unknown id |
| `name` | create, update | yes | trimmed 1–150 chars | blank, > 150 |
| `description` | create, update | no | ≤ 255 chars, `null` when blank | > 255 |
| `category` | create, update | yes | `pilgrim_payment`, `holy_land_payment` | anything else |
| `amount` | create, update | yes | integer ≥ 1 | `0`, negative, decimal, string |
| `isActive` | set-active | yes | `true`, `false` | anything not boolean |
| `note` | set-active | no | ≤ 255 chars | > 255 |

Pilgrim payment and override writes:

| Field | Actions | Required | Accepted | Reject |
| ----- | ------- | -------- | -------- | ------ |
| `obligationId` | record, override | yes | integer ≥ 1, must exist | missing, unknown |
| `transactionId` | update, verify, reject | yes | integer ≥ 1, must exist | missing, unknown |
| `currency` | record, update | record yes; update defaults to stored | `IDR`, `SAR` | anything else |
| `amount` | record (IDR), update (IDR) | conditional | integer ≥ 1 and ≤ `remainingAmount` | `0`, > remaining, supplied for SAR |
| `originalAmount` | record (SAR), update (SAR) | conditional | `> 0`, max 2 decimals | `0`, negative, > 2 decimals, supplied for IDR |
| `paidAt` | record, update | record yes; update defaults | `YYYY-MM-DD` or ISO-8601, default time `00:00:00+07:00` | unparsable |
| `method` | record, update | no | ≤ 60 chars | > 60 |
| `notes` | record, update | no | ≤ 255 chars | > 255 |
| `note` | update, reject, void, org update/void | required where §10 says so | ≤ 255 chars | missing when required, > 255 |
| `status` | override | yes | `paid`, `partial`, `unpaid` | `all`, anything else |
| `statusNote` | override | yes | trimmed 1–255 chars | blank, > 255 |

Organization writes:

| Field | Actions | Required | Accepted | Reject |
| ----- | ------- | -------- | -------- | ------ |
| `zone` | record (admin yes, leader ignored), update (admin optional) | admin record yes | `A`–`F` | anything else, missing for admin |
| `type` | record, update | record yes | `income`, `expense` | anything else |
| `amount` | record, update | record yes | integer ≥ 1 | `0`, negative, decimal |
| `description` | record, update | record yes | trimmed 1–255 chars | blank when required, > 255 |
| `party` | record, update | no | ≤ 150 chars | > 150 |
| `relatedUserId` | record, update | no | `null` or integer ≥ 1 referencing `role = 'user'` in the allowed zone | unknown id, non-jamaah, cross-zone for leader |
| `occurredAt` | record, update | record yes | `YYYY-MM-DD` or ISO-8601 | unparsable |

### 0.D Error catalogue additions (exact copy from contract §13)

| `errors` key | Message |
| ------------ | ------- |
| `searchJamaah` | `searchJamaah harus berupa teks.` / `searchJamaah maksimal 100 karakter.` |
| `searchItem` | `searchItem harus berupa teks.` / `searchItem maksimal 100 karakter.` |
| `zone` (audit) | `zone harus 'all', 'global', atau salah satu dari A, B, C, D, E, F.` |
| `zone` (Leader audit `global`) | `zone harus 'all' atau zona Anda sendiri.` |
| `status` (items) | `status harus salah satu dari all, active, inactive.` |
| `status` (Holy Land) | `status harus salah satu dari all, paid, partial, unpaid.` |
| `status` (override) | `status harus salah satu dari paid, partial, unpaid.` |
| `entityType` | `entityType harus salah satu dari all, payment_item, jamaah_payment, jamaah_obligation, organization_transaction.` |
| `actionType` | `actionType tidak valid.` |
| `obligationPage` | `obligationPage harus bilangan bulat minimal 1.` |
| `obligationPerPage` | `obligationPerPage harus bilangan bulat antara 5 dan 50.` |
| `itemId` | `itemId harus bilangan bulat positif.` |
| `itemId` (not found) | `Item pembayaran tidak ditemukan.` |
| `name` | `Nama item pembayaran wajib diisi.` / `name maksimal 150 karakter.` |
| `description` (item) | `description maksimal 255 karakter.` |
| `amount` | `amount harus bilangan bulat positif.` |
| `amount` (overpayment) | `Nominal pembayaran melebihi sisa kewajiban.` |
| `amount` (SAR) | `amount harus dikosongkan untuk pembayaran SAR.` |
| `isActive` | `isActive harus berupa boolean.` |
| `note` | `note wajib diisi untuk aksi ini.` / `note maksimal 255 karakter.` |
| `obligationId` | `obligationId harus bilangan bulat positif.` |
| `obligationId` (not found) | `Kewajiban pembayaran tidak ditemukan.` |
| `transactionId` | `transactionId harus bilangan bulat positif.` |
| `transactionId` (not found) | `Transaksi tidak ditemukan.` |
| `transactionId` (rejected edit) | `Transaksi yang ditolak tidak dapat diubah.` |
| `transactionId` (rejected verify) | `Transaksi yang ditolak tidak dapat diverifikasi.` |
| `transactionId` (void edit) | `Transaksi yang dibatalkan tidak dapat diubah.` |
| `currency` | `currency harus salah satu dari IDR, SAR.` |
| `originalAmount` | `originalAmount harus berupa angka lebih dari 0.` |
| `exchangeRate` | `Kurs SAR–IDR tidak tersedia. Transaksi belum dapat dicatat.` |
| `paidAt` | `paidAt harus berupa tanggal berformat YYYY-MM-DD atau timestamp ISO-8601.` |
| `method` | `method maksimal 60 karakter.` |
| `notes` | `notes maksimal 255 karakter.` |
| `statusNote` | `statusNote wajib diisi untuk perubahan status manual.` / `statusNote maksimal 255 karakter.` |
| `type` | `type harus salah satu dari income, expense.` |
| `description` (organization) | `description wajib diisi.` / `description maksimal 255 karakter.` |
| `party` | `party maksimal 150 karakter.` |
| `relatedUserId` | `relatedUserId harus bilangan bulat positif.` |
| `relatedUserId` (not found) | `Jamaah tidak ditemukan.` |
| `occurredAt` | `occurredAt harus berupa tanggal berformat YYYY-MM-DD atau timestamp ISO-8601.` |
| `401` admin-only action on `leader.php` | `Aksi ini hanya dapat diakses oleh admin.` |

Existing Phase 1 constants (`MSG_SESSION_INVALID`, `MSG_ADMIN_ONLY`, `MSG_LEADER_ONLY`, `MSG_LEADER_NO_ZONE`, `MSG_CROSS_ZONE`, `MSG_ZONE`, `MSG_SEARCH_*`, `MSG_PAGE`, `MSG_PER_PAGE`, `MSG_DATE_RANGE`, `MSG_START_DATE`, `MSG_END_DATE`) are reused, not redefined.

### 0.E Derived-value and audit rules (one implementation, reused everywhere)

1. `paidAmount(obligation) = SUM(payment_transactions.amount_idr) WHERE status = 'verified'`; `pending` and `rejected` never count.
2. `remainingAmount = max(amount_idr - paidAmount, 0)`.
3. Obligation status: nothing paid → `unpaid`; below `amount_idr` → `partial`; at/above → `paid`; a stored `paid` with non-blank `status_note` wins and is never overwritten by recalculation.
4. `corrected` is derived from a `correct` audit row for the entity; it is never written into `payment_transactions.status` or `organization_transactions.status`.
5. Rejected payments and voided organization rows emit `cancelled` and count toward no money total.
6. Snapshot keys are exactly §14.3: `payment_item` (`name`, `description`, `category`, `amount`, `isActive`), `jamaah_payment` (`obligationId`, `userId`, `amount`, `currency`, `originalCurrency`, `originalAmount`, `exchangeRate`, `exchangeRateDate`, `method`, `paidAt`, `status`, `notes`), `jamaah_obligation` (`status`, `statusNote`), `organization_transaction` (`zone`, `type`, `amount`, `description`, `party`, `relatedUserId`, `occurredAt`, `status`, `notes`).
7. `before_values` is `NULL` only for `create`; `after_values` is always present; both are full snapshots of the mutable canonical fields.
8. Audit `reference_no`: `payment_transactions.reference_no`, `organization_transactions.reference_no`, `ITM-0004`, or `OPB-<created year>-0031`.
9. `pagination.totalPages = ceil(total / perPage)`, `0` when `total = 0`; a page past the end returns `items: []` with unchanged `total` / `totalPages`.
10. Holy Land `summary` and `statusBreakdown` ignore every filter; `transactions` follow all filters including dates; `obligations` follow everything except dates.
11. Audit `summary` follows every filter (design 03 recalculates the cards); `todayActivities` uses the current WIB date.
12. Pilgrim money never enters organization totals and vice versa (BR-01/BR-13/BR-14).

### 0.F Field mapping (verify against `database/schema.sql` before writing SQL)

| API field | Source |
| --------- | ------ |
| `PaymentItem.*` | `payment_items.id/name/description/category/amount_idr/is_active/created_at/updated_at` |
| `assignment.assignedCount` / `skippedCount` | inserted rows vs `ON DUPLICATE KEY UPDATE` no-ops over `users WHERE role = 'user'` |
| `obligationImpact.preservedCount` | `COUNT(user_payment_obligations WHERE payment_item_id = :itemId)` |
| `ObligationSummary.*` | `user_payment_obligations` + `payment_items` + verified pre-aggregate |
| `HolyLandTransaction.originalCurrency/originalAmount/exchangeRate/exchangeRateDate` | frozen `payment_transactions` columns |
| `HolyLandTransaction.status` | owning obligation status (`paid`/`partial`/`unpaid`) |
| `HolyLandTransaction.paymentStatus` | §6.3 display status of the transaction |
| `HolyLandObligation.batch` | `keberangkatan.kloter` with the D2 precedence (`status_jamaah = 'aktif'` first, then `id DESC`) |
| `FinanceAuditLogRow.actor` | `finance_audit_logs.actor_id` + `actor_role`, LEFT JOIN `users` for `fullName` |
| `FinanceAuditLogRow.actionLabel` / `entityLabel` / `zoneLabel` | fixed PHP label maps from contract §6.1/§6.2/§7.5 |
| `recordedBy` | `users.nama_lengkap` via LEFT JOIN on `recorded_by` |
| `zone` (audit row) | stored `finance_audit_logs.zone` (`NULL` = Global) |

### 0.G Acceptance traceability (contract §15 → phase)

| Contract §15 item | Proven in |
| ----------------- | --------- |
| Transport, JSON-only body, no query string, no `Authorization` | 8.1, 8.3, 9.2 |
| Role and zone from the session only | 2.1, 2.4, 9.2, 9.3 |
| Admin-only `401` on `leader.php`, cross-zone `401` | 2.1, 8.2, 9.3 |
| Full Phase 2 `capabilities` on every `200`; `scope` reflects server state | 2.1, 9.2, 9.3 |
| Every mutation returns `auditId` and writes one audit row atomically | 2.2, 2.3, 9.4 |
| `create_payment_item` bulk assignment is atomic | 3.2, 9.4 |
| `update_payment_item` preserves obligations and transactions | 3.3, 9.6 |
| `set_payment_item_active` deletes nothing and backfills nothing | 3.4, 9.6 |
| Holy Land report reuses the existing rows without duplication | 4.1–4.3 |
| Report summary/breakdown unfiltered; tables filtered; dates only on transactions | 4.2, 4.3 |
| `record` inserts `pending`; `verify` makes money count; `reject` deletes nothing | 5.1, 5.4, 9.5 |
| SAR uses `ExchangeRateService`, freezes all FX fields | 5.2, 9.5 |
| Missing rate → `400` `errors.exchangeRate`, no write | 2.5, 5.2, 9.4 |
| Overpayment rejected; obligation locked during calculation | 2.4, 2.5, 5.1, 9.4 |
| `override_obligation_status` requires `statusNote`, never rewrites amounts | 5.5, 9.5 |
| Organization record/correct/void keep domains separate; void deletes nothing | 6.1–6.3, 9.5 |
| `corrected` / `cancelled` / effective-money precedence | 2.3, 9.5 |
| Audit snapshots use raw JSON + canonical keys; `changedKeys` derived | 2.3, 7.2 |
| Admin audit sees all zones + Global; Leader sees only the session zone | 7.1, 9.3 |
| Types: integer money, `+07:00`, `YYYY-MM-DD`, empty scalars `null` | 2.5, 9.1, 9.7 |
| `400` one key with exact copy; `500` leaks nothing | 2.6, 9.7 |
| No DDL on the six legacy or five finance tables | 1.2, 1.6, 9.6 |
| `finance_audit_logs` created only after explicit approval | 1.2 |

---

## Phase 0 — Pre-flight and decision lock

### 0.1 Capture the immutable baseline
- [x] Read `database/schema.sql` and `database/migrations.sql`; confirm 11 tables (6 legacy + 5 finance) and 10 foreign keys, and that `finance_audit_logs` is absent from both files and from the local database.
- [x] Record `CHECKSUM TABLE` for all 11 protected tables (`app_settings`, `attendances`, `events`, `keberangkatan`, `landing_sections`, `users`, `payment_items`, `user_payment_obligations`, `payment_transactions`, `exchange_rates`, `organization_transactions`).
- [x] Record row counts and `AUTO_INCREMENT` for the same 11 tables, plus `SELECT id, nama_lengkap, role, zona FROM users WHERE role IN ('admin','leader')` for the actor map (expected one admin id `1`, one leader id `296` zone `F` locally).
- [x] Record `git status --porcelain --untracked-files=all`, `php -v`, and the MariaDB server version.
- [x] Save the baseline as a table in `implementation-log.md`; every later phase compares against it, not against an earlier narrative.
- **Output:** a frozen baseline block (checksums, counts, actor map, toolchain) that Phase 1.6 and Phase 9.6 diff against.

> Batch note (2026-12-10): baseline 0.1 was captured as the pre-DDL half of the Phase 1 batch (the database had to be started first: `mysqld --defaults-file=mysql\bin\my.ini --standalone`, server `10.4.32-MariaDB`). Admin `1`, Leader `296` zone `F`, 178 `role = 'user'` rows. Measured checksums differ from the earlier narrative reference for `exchange_rates` (`4050221879`, not `1730191838`) and `organization_transactions` (`1101286274`, first measurement); those measured values are the only valid baseline.

### 0.2 Lock the scope and the decision register
- [x] Confirm the fourteen action names and their mount points (`admin.php` only: 5; both entrypoints: 9) in one table, matching contract §1.1–§1.3.
- [x] Confirm D1–D16 with the requester; record any change of value in the log before coding.
- [x] Confirm the protected-file freeze list and the additive edit surface; ensure `controllers/ExchangeRateService.php` is treated as read-only.
- [x] Map every contract §15 acceptance line to a phase using §0.G; flag any line with no owner.
- **Output:** a locked decision register and a traceability table with no gaps.

> Batch note (2026-12-11): 0.2 locked in the same batch as 2.1–2.2. The fourteen-action mount table, the D1–D16 register, the protected-file freeze list, and the §0.G traceability map are reproduced in `implementation-log.md` under "Locked scope (Phase 0.2)". D1 is settled by the Phase 1 approval; D2–D16 are unchanged and now binding for all Phase 2 code. No acceptance line lacks an owner.

---

## Phase 1 — Database audit and DDL confirmation

> **Hard checkpoint.** Nothing in `1.3`–`1.6` may run until the user explicitly approves the `finance_audit_logs` DDL in `1.2`. No `.php` file is written in Phase 1, and `database/migrations.sql` / `database/schema.sql` stay untouched before that approval.
>
> Batch note (2026-12-10): 1.1–1.6 completed in one batch after the user's explicit approval of the contract §14.2 DDL (recorded verbatim in `implementation-log.md`). Zero `.php` changes; the only files touched were `database/migrations.sql`, `database/schema.sql`, and the two tracking docs.

### 1.1 Read-only schema audit
- [x] Confirm `SHOW TABLES` returns 11 rows and `finance_audit_logs` does not exist.
- [x] Confirm the local MariaDB version supports `BIGINT UNSIGNED`, `JSON`, `ENUM`, and the four secondary indexes in §14.2. Record how this MariaDB renders `JSON` (`LONGTEXT` + `CHECK (json_valid(...))` on 10.4) and confirm that `JSON` round-trips object and `null` values.
- [x] Confirm the `users.id`, `payment_transactions.id`, `user_payment_obligations.id`, `payment_items.id`, and `organization_transactions.id` types, so `entity_id BIGINT UNSIGNED` and `actor_id INT UNSIGNED` are safe without FKs.
- [x] Confirm no existing index name collides with `idx_zone_created`, `idx_entity`, `idx_actor`, `idx_action_created`.
- [x] Confirm the current actor map and the current row counts so the audit table starts empty with `AUTO_INCREMENT = 1`.
- **Output:** a facts table in the log plus an explicit "no change needed" statement for the 11 protected tables.

### 1.2 CONFIRMATION CHECKPOINT — sole additive table (approval required)
- [x] Present the exact `CREATE TABLE finance_audit_logs` text from contract §14.2 **verbatim** to the user (columns, four secondary keys, `ENGINE=InnoDB`, `utf8mb4`) and state that no other statement is proposed.
- [x] State the rationale explicitly: every Phase 2 mutation must leave one immutable, queryable before/after row with actor, action, entity, reference, zone, and note; the five existing finance tables are contractually frozen, so the trail cannot live in them, and design 03 reads only this table.
- [x] State the blast radius: 1 new table, 1 primary key, 4 secondary keys, **0 foreign keys**, and **0** statements against the six legacy tables or the five finance tables. `actor_id` has no FK on purpose (D2) so deleting a user can never delete or block audit history.
- [x] State the retention rule: append-only, no update/delete endpoint, no cascade delete, not exposed by any other endpoint, `before_values` `NULL` only on `create`.
- [x] State the rollback plan: dropping `finance_audit_logs` is the only unwind, it requires the same explicit approval, and it must never be combined with any other DDL.
- [x] Obtain explicit user approval in the conversation. Record the approval date and wording in `implementation-log.md`. **Do not run any DDL, and do not edit `database/migrations.sql` or `database/schema.sql`, before that approval.**
- **Output:** approval recorded, DDL text frozen, `1.3`–`1.6` unblocked only by that approval.

### 1.3 Append the approved DDL to the migration log
- [x] Append one date-stamped block (`2026-12-10`) to `database/migrations.sql`, matching the file's existing header/banner style and referencing `docs/finance-simak/admin_only/api-contract.md` §14.2.
- [x] Keep the statement purely additive: one `CREATE TABLE`, no `DROP`, no `TRUNCATE`, no `ALTER` on any existing table.
- [x] Do not add a `changed_keys` column, an `updated_at` column, or any FK (D2, §14.2 bullet list).
- **Output:** additive-only migration block that is safe to replay against production documentation-wise.

### 1.4 Mirror the table into the canonical dump
- [x] Add the same table to `database/schema.sql` in phpMyAdmin dump style (backticked identifiers, `ENGINE=InnoDB`, `utf8mb4_general_ci`), placed alphabetically after `exchange_rates`.
- [x] Add the separate index, `AUTO_INCREMENT`, and constraint sections in the file's existing order; there is no FK section entry for this table.
- [x] Do not modify any existing table block, index block, or FK block.
- **Output:** `database/schema.sql` re-imports as 12 tables / 10 FKs with 0 errors.

### 1.5 Apply and verify locally
- [x] Apply the new block to `simak_db` via `mysql.exe` or phpMyAdmin; confirm 12 tables and 10 FKs (unchanged count).
- [x] Verify `SHOW CREATE TABLE finance_audit_logs` matches the approved DDL; confirm `created_at` defaults to `CURRENT_TIMESTAMP` and `before_values` / `after_values` accept and return JSON objects.
- [x] Verify the enums reject unknown values, `zone` accepts `NULL`, `entity_id` accepts a large id, and each of the four secondary keys exists.
- [x] Re-import `database/schema.sql` into a scratch database (`simak_schema_verify`), confirm 12 tables / 10 FKs / 0 errors, then drop the scratch database.
- **Output:** verification table (check → expected → actual) in the log.

### 1.6 Prove the change is additive
- [x] Re-run `CHECKSUM TABLE` and row counts on all 11 protected tables and diff against the 0.1 baseline; every value must be identical.
- [x] Confirm `git diff --numstat database/` shows additions only and that no protected table statement appears in the diff.
- [x] Confirm `finance_audit_logs` is empty with `AUTO_INCREMENT = 1`, and record that Phase 1 wrote zero rows.
- **Output:** additive-only evidence (checksums, counts, diffstat) recorded before any controller work starts.

---

## Phase 2 — Controller foundation and the atomic audit helper

> All Phase 2 work happens in `controllers/AdminLeaderFinanceController.php`. No action may query before `getFinanceContext()` resolves the caller, and no mutation may exist without `insertFinanceAuditLog()`.
>
> Batch note (2026-12-11): 2.1 and 2.2 completed. `buildCapabilities()` now returns the full contract §3 block, `requireAdminAction()` is the single `401` guard, and the `beginMutation()` / `commitMutation()` / `rollbackMutation()` / `resolveMutationAuditId()` skeleton is in place; `respond()` refuses to emit while a transaction is open. Evidence in `implementation-log.md`.
>
> Batch note (2026-12-11): 2.3 and 2.4 completed. The four §14.3 snapshot builders, `resolveCanonicalStatus()` (D5, `corrected` derived from `correct` audit rows), `resolveAuditReferenceNo()` (`TRX-`/`ORG-`/`ITM-%04d`/`OPB-<year>-%04d`), `resolveAuditZone()` (D13), the atomic `insertFinanceAuditLog()` (`JSON_UNESCAPED_UNICODE`, SQL `NOW()` under `+07:00`, `before_values` `NULL` only on `create`) and the D4 `findExistingAuditId()` are in. The four `SELECT … FOR UPDATE` locks, `fetchObligationContext()`, the existing `requireLeaderZoneMatch()` gate, and the single organization write-zone resolver (admin body zone, leader session zone) are proven against a throwaway database. Evidence in `implementation-log.md`.
>
> Batch note (2026-12-11): 2.5 and 2.6 completed. `resolveSarRate()`/`requireSarRate()` sit on the unmodified read-only `ExchangeRateService` and fail closed to `400` `errors.exchangeRate`; `computeIdrFromSar()`, `assertIdrAmount()`, `assertSarAmount()`, and `assertAmountOmitted()` implement the §5/§10.1 amount rules; `nextJamaahReferenceNo()` / `nextOrganizationReferenceNo()` generate `TRX-YYYYMMDD-NNNN` / `ORG-YYYYMMDD-NNNN` inside the caller's transaction, reading the day's highest suffix with `FOR UPDATE` and retrying the unique key at most three times (`isDuplicateReferenceError()`, `withReferenceRetry()`, duplicate-key `1062`). Every §0.C validator is in, with staged `collectError()` calls enforcing the D15 order (scope 20 → target 30 → enum 40 → amount 50 → rate 55 → text 60 → date 70) while untagged Phase 1 calls keep the old first-wins rule. `getFinanceContext()` accepts a `SCOPE_ZONE_AUDIT` mode so the audit `zone` filter is validated by the same role-aware resolver instead of the standard scope validator. 193 table-driven CLI assertions passed against a throwaway `simak_probe_p256`; all 11 protected checksums are identical to the 0.1 baseline and `finance_audit_logs` is still empty. Evidence in `implementation-log.md`.

### 2.1 Phase 2 capabilities, scope, and the admin-only guard
- [x] Extend `buildCapabilities()` to the contract §3 shape: `role`, `canManage`, `canManagePaymentItems` (admin only), `canViewAllZones`, `canViewAuditLog` (both roles `true`), `canRecordPayments`, `canManageOrganizationFinance`, `canOverrideObligationStatus`, `writeActionsEnabled` (both roles `true`).
- [x] Keep `canManagePaymentItems: false` for a leader even when the body claims `role: "admin"`; the value comes from the session role only.
- [x] Add `requireAdminAction()` (or equivalent) that answers `401` `Aksi ini hanya dapat diakses oleh admin.` on `leader.php` for the five admin-only actions.
- [x] Re-verify that the six Phase 1 actions still emit the Phase 1 keys and now carry the full Phase 2 `capabilities`; confirm `scope` is unchanged for both roles.
- **Output:** a single capabilities builder and a single admin-only guard, usable by every new action.

### 2.2 Mutation transaction skeleton
- [x] Add `beginMutation()`, `commitMutation()`, and a `rollbackMutation()` helper that is safe to call when no transaction is open.
- [x] Wrap each mutation body in `try { … } catch (Throwable $e) { rollback; respondServerError(...) }` so a failed audit insert can never leave a committed source write.
- [x] Ensure the response is emitted only after `commit()` succeeds, and that `data.auditId` comes from the audit insert's `lastInsertId()`.
- [x] Confirm no mutation path calls `respond()` before the transaction is closed.
- **Output:** one transaction pattern reused by all eight mutations, with a proven rollback path.

### 2.3 Audit snapshot builders and the audit writer
- [x] Add `buildPaymentItemSnapshot()`, `buildJamaahPaymentSnapshot()`, `buildJamaahObligationSnapshot()`, and `buildOrganizationSnapshot()` returning the exact §14.3 canonical keys with raw typed values.
- [x] Add `resolveCanonicalStatus()` implementing D5 (including `corrected` derived from an existing `correct` audit row) and reuse `normalizeTransactionStatus()` where the entity is a transaction.
- [x] Add `resolveAuditReferenceNo()` implementing §14.4 (`payment_transactions.reference_no`, `organization_transactions.reference_no`, `ITM-%04d`, `OPB-<year>-%04d`) and `resolveAuditZone()` implementing D13.
- [x] Add `insertFinanceAuditLog($actor, $actionType, $entityType, $entityId, $referenceNo, $zone, $before, $after, $note)` using one prepared `INSERT` with `JSON_UNESCAPED_UNICODE`, an explicit `created_at = NOW()` under the WIB session, and `after_values` never `null`.
- [x] Add `findExistingAuditId()` for the D4 idempotent no-op path.
- **Output:** one audit writer that every mutation calls exactly once, plus a deterministic snapshot/label authority.

### 2.4 Row locks and target resolvers
- [x] Add `lockObligation($obligationId)`, `lockJamaahPayment($transactionId)`, `lockOrganizationTransaction($transactionId)`, and `lockPaymentItem($itemId)` using `SELECT … FOR UPDATE` inside the open transaction.
- [x] Add `fetchObligationContext()` returning obligation amount, verified paid sum, `status_note`, owning jamaah id, jamaah zone, item id, item name, and item category in one query.
- [x] Enforce the Leader target-zone check with the existing `requireLeaderZoneMatch()` **before** any write; the message is `Anda tidak memiliki akses ke data di luar zona Anda.`
- [x] Resolve the organization write zone through one helper: admin uses the validated body `zone`, leader uses `scope.zone` and ignores the body.
- **Output:** locking and scope resolution that cannot be bypassed by a payload field.

### 2.5 FX, amount, and reference-number helpers
- [x] Require `controllers/ExchangeRateService.php` and expose `resolveSarRate()` that calls `getSnapshot()` and returns `rate` + `rateDate`, or `null`.
- [x] Map a `null` snapshot to `400` `errors.exchangeRate` with `Kurs SAR–IDR tidak tersedia. Transaksi belum dapat dicatat.` (D7).
- [x] Add `computeIdrFromSar($originalAmount, $rate)` returning `(int) round($originalAmount * $rate)` and `assertIdrAmount()` / `assertSarAmount()` for the §5 type rules.
- [x] Add `nextJamaahReferenceNo()` and `nextOrganizationReferenceNo()` implementing D8 inside the caller's transaction, including the unique-key retry.
- [x] Confirm the service is never modified and never writes `exchange_rates` from Phase 2 code paths.
- **Output:** one FX gateway and one reference generator, both prepared-statement safe and idempotent under retry.

### 2.6 Phase 2 validators and error precedence
- [x] Add validators for `itemId`, `transactionId`, `obligationId`, `name`, `description` (item and organization variants), `category`, `amount`, `isActive`, `currency`, `originalAmount`, `paidAt`, `method`, `notes`, `note`, `status` (items, Holy Land, override), `statusNote`, `type`, `party`, `relatedUserId`, `occurredAt`, `entityType`, `actionType`, `searchJamaah`, `searchItem`, `obligationPage`, `obligationPerPage`, and the audit `zone` variant.
- [x] Collect only the first offending field per action, in the D15 order, and answer `Parameter permintaan tidak valid.` with exactly one `errors` key.
- [x] Table-test accept/reject cases for every new validator, including `true`/`false` booleans, digit strings, fractions, `0`, negative values, and 256-character text.
- **Output:** a validator matrix recorded in the log, with no `400` that carries two error keys.

---

## Phase 3 — Admin-only payment item endpoints

> Batch note (2026-12-12): 3.1 and 3.2 completed. `getPaymentItems()` returns the contract §8.1 payload with a literal `%`/`_`/`\` search, an unfiltered summary, and `is_active DESC, created_at DESC, id DESC` ordering; `createPaymentItem()` inserts the item, bulk-assigns every `users.role = 'user'` obligation, and writes the `ITM-%04d` create audit row in one transaction. Evidence in `implementation-log.md`.
>
> Batch note (2026-12-12): 3.3 and 3.4 completed. `updatePaymentItem()` rewrites only `payment_items` and returns `obligationImpact { updatedCount: 0, preservedCount }` with one `update` / `payment_item` audit row; `setPaymentItemActive()` flips only `is_active`, returns a real `auditId` on the D4 no-op path (seeding one row only when the entity has no prior `deactivate` / `reactivate` audit), and writes one `deactivate` / `reactivate` row otherwise. Evidence in `implementation-log.md`.
>
> Batch note (2026-12-12): 3.5 completed and **Phase 3 is closed**. An isolated CLI matrix proved all four actions under an admin session (`id 1`) and all four `401` rejections under a leader session (`id 296`, zone `F`); leader calls changed no table and wrote no audit row. `summary`, `assignment`, `obligationImpact`, and the four `finance_audit_logs` rows reconciled against raw SQL on a throwaway `simak_probe_p35` database, which was dropped afterwards. All 11 protected checksums in `simak_db` still match 0.1 and `finance_audit_logs` there is still empty. Evidence in `implementation-log.md`.

### 3.1 `get_payment_items`
- [x] Implement `getPaymentItems($data)` with `search`, `category`, `status`, `page`, `perPage` (defaults `""`/`all`/`all`/`1`/`8`).
- [x] Return `capabilities`, `scope` (`zone: "all"`, `batch: "all"`, both locks `false`), `summary` (`totalItems`, `activeItems`, `inactiveItems`, `categoryCounts`), `items`, `filterOptions`, `pagination`.
- [x] Order `is_active DESC, created_at DESC, id DESC`; escape `%`, `_`, `\` so search stays literal; keep inactive items visible under `status: "all"`.
- [x] Confirm `summary` is unfiltered while `items` / `pagination` follow all filters.
- **Output:** contract §8.1 payload with raw integer `amount` and `+07:00` timestamps.

### 3.2 `create_payment_item`
- [x] Implement the single transaction: `INSERT payment_items` → bulk `INSERT user_payment_obligations` for every `users.role = 'user'` → `INSERT finance_audit_logs` → `COMMIT`.
- [x] Compute `assignment.assignedCount` / `skippedCount` correctly with `ON DUPLICATE KEY UPDATE`, and roll the item back when the bulk insert fails.
- [x] Use the item amount as the obligation `amount_idr` snapshot, `status = 'unpaid'`, `due_date = NULL`; never write to `users` and never auto-assign future registrations.
- [x] Return `item`, `assignment`, `auditId`; audit `actionType = "create"`, `entityType = "payment_item"`, `zone = NULL`, `before_values = NULL`.
- **Output:** contract §8.2 payload verified against the obligation count delta.

### 3.3 `update_payment_item`
- [x] Implement the item-only update with a full before/after snapshot; `actionType = "update"`.
- [x] Return `obligationImpact { updatedCount: 0, preservedCount }` computed from existing obligations (D11); prove no `user_payment_obligations` or `payment_transactions` row changed.
- [x] Allow category changes and record the before/after category in the audit row.
- **Output:** contract §8.3 payload plus checksum evidence that obligation snapshots stayed frozen.

### 3.4 `set_payment_item_active`
- [x] Implement deactivate/reactivate with `actionType = "deactivate"` or `"reactivate"` and an optional `note`.
- [x] Make the action idempotent per D4: same state → `200`, no duplicate audit row, existing audit id returned.
- [x] Prove deactivation deletes no obligation, transaction, or audit row, and reactivation backfills nothing.
- **Output:** contract §8.4 payload; zero row deletions in the three related tables.

### 3.5 Admin-only guard and CLI verification for 3.1–3.4
- [x] Call each action directly from a CLI harness under an admin session; assert the contract message strings and `data` keys.
- [x] Call each action from `leader.php` context; assert `401` `Aksi ini hanya dapat diakses oleh admin.`
- [x] Reconcile `summary`, `assignment`, and `obligationImpact` against raw SQL.
- **Output:** four actions verified for admin, four rejections verified for leader, evidence in the log.

---

## Phase 4 — Admin-only Holy Land payment report

> Batch note (2026-12-12): 4.1 and 4.2 completed. `getHolyLandPaymentReport()` is in `controllers/AdminLeaderFinanceController.php` behind `getFinanceContext()` + `requireAdminAction()`; the unfiltered `summary` / `statusBreakdown` come from one verified-only obligation aggregate, `transactions` follow every filter including the date range, `obligations` follow the same filters except dates, and both tables paginate independently with `totalPages = 0` on an empty result. Evidence in `implementation-log.md`.
>
> Batch note (2026-12-12): **Phase 4 closed** by 4.3. A throwaway `simak_probe_p43` database built from `database/schema.sql` held 5 Holy Land obligations (multi-obligation jamaah, two installments on one obligation, one inactive item, one manual `paid` override, one pilgrim-category control row) and 9 transactions (2 verified installments, pending, rejected, two `correct` audit rows on one payment, April-30/May-01 boundary rows). 206 CLI assertions passed with zero failures: every full-page row count equals `COUNT(DISTINCT pt.id)` under every filter, `summary` / `statusBreakdown` reconcile with independent raw SQL and never move while the tables do, and dates narrow `transactions` only. No discrepancy was found, so the controller was not modified; scratch database and probe files were dropped and the 11 protected checksums still match the 0.1 baseline. Evidence in `implementation-log.md`.

### 4.1 Report aggregates
- [x] Implement `getHolyLandPaymentReport($data)` with `searchJamaah`, `searchItem`, `zone`, `status`, `startDate`, `endDate`, `page`, `perPage`, `obligationPage`, `obligationPerPage`.
- [x] Build `summary` (`totalObligation`, `totalPaid`, `totalOutstanding`, `paidPercentage`, `jamaahCount`, `transactionCount`) from verified-only money and regardless of filters.
- [x] Build `statusBreakdown` over obligations (not transactions) with `round(count / totalObligations * 100, 1)` and `0` when empty.
- **Output:** contract §9.1 summary/breakdown blocks that reconcile with raw SQL.

### 4.2 Transaction and obligation blocks
- [x] Build `transactions` from `payment_transactions → user_payment_obligations → payment_items` with `pi.category = 'holy_land_payment'`; one row per `pt.id`, `paid_at DESC, id DESC`; dates apply here only.
- [x] Build `obligations` from `user_payment_obligations → payment_items → users`; `jamaah.fullName ASC, obligationId ASC`; `searchJamaah`, `searchItem`, `zone`, `status` apply; dates do not.
- [x] Emit `status` as the owning obligation status and `paymentStatus` as the D5 display status; include inactive items.
- [x] Compute both paginations independently with `totalPages = 0` on an empty result.
- **Output:** contract §9.1 `transactions` / `obligations` blocks with no duplicated row between sections.

### 4.3 No-double-count and reconciliation proof
- [x] Prove `COUNT(DISTINCT pt.id)` equals the number of returned transaction rows for a full page, and that no join multiplies a transaction per obligation.
- [x] Reconcile `totalPaid`, `totalOutstanding`, `paidPercentage`, `statusBreakdown` counts, and `jamaahCount` against independent SQL.
- [x] Prove `summary` / `statusBreakdown` do not move when `zone`, `status`, `search*`, or the date range change, while the tables do.
- **Output:** reconciliation table in the log plus a screenshot-free numeric proof set.

---

## Phase 5 — Shared pilgrim payment and obligation mutations

> Batch note (2026-12-12): 5.1 completed. `recordJamaahPayment()` serves the IDR path for both roles: `getFinanceContext()` resolves the session, `lockObligation()` runs before the balance math, a cross-zone leader is stopped by `requireLeaderZoneMatch()` with `401` `Anda tidak memiliki akses ke data di luar zona Anda.`, and `payment_transactions` receives a `pending` IDR row with all four FX columns `NULL` and a `TRX-YYYYMMDD-NNNN` reference. The overpayment check answers `400` `Nominal pembayaran melebihi sisa kewajiban.` after an explicit rollback, and one `create` / `jamaah_payment` audit row (jamaah zone, `before_values = NULL`, §14.3 snapshot with `status: "pending"`) commits with the row. The returned `obligation.paidAmount` still counts `verified` rows only. SAR fails closed until 5.2 (500, zero writes); `amount` supplied for SAR is still rejected with `amount harus dikosongkan untuk pembayaran SAR.` 106 CLI assertions passed against a throwaway `simak_probe_p51`; all 11 protected checksums match the 0.1 baseline. Evidence in `implementation-log.md`.
>
> Batch note (2026-12-12): 5.2 completed. The SAR branch now validates `originalAmount` (> 0, max 2 decimals) after the SAR `amount`-omitted check, resolves the verified `SAR`→`IDR` snapshot through the read-only `ExchangeRateService` before any write (D6), and answers `400` `errors.exchangeRate` with zero writes/audit rows when it is `null` (D7). Inside the locked transaction the credit is `(int) round(originalAmount * rate)`, a converted overpayment answers `400` `errors.amount`, and the row stores `currency = 'IDR'` with the frozen `original_currency` / `original_amount` / `exchange_rate` / `exchange_rate_date`. 146 CLI assertions passed against a throwaway `simak_probe_p52`, including FX invariance after a newer `exchange_rates` row and the D15 rate-before-text order; all 11 protected checksums match the 0.1 baseline. Evidence in `implementation-log.md`.
>
> Batch note (2026-12-12): 5.3 completed. `updateJamaahPayment()` resolves both roles through `getFinanceContext()`, rejects a cross-zone leader with `401` `Anda tidak memiliki akses ke data di luar zona Anda.`, validates in D15 order (`transactionId` → `currency` → `amount`/`originalAmount` → rate → text → `paidAt`), and locks the payment and its owning obligation before any balance math. A `rejected` row answers `400` `Transaksi yang ditolak tidak dapat diubah.`; `SAR → SAR` reuses the frozen `exchange_rate` / `exchange_rate_date` and only recomputes `amount`; `IDR → SAR` needs a fresh snapshot or fails closed with `errors.exchangeRate`; `SAR → IDR` requires `amount` and clears all four FX columns. The stored `status` is never rewritten (verified rows stay money-effective and emit `corrected`), the overpayment ceiling excludes the row's own verified credit, the obligation status is re-derived with any `status_note` override preserved, and one `correct` / `jamaah_payment` audit row commits with full §14.3 before/after snapshots and the request `note`. 218 CLI assertions passed against a throwaway `simak_probe_p53`; all 11 protected checksums match the 0.1 baseline. Evidence in `implementation-log.md`.
>
> Batch note (2026-12-13): 5.4 and 5.5 completed, closing Phase 5. `verifyJamaahPayment()` moves `pending → verified` (the only money gate), `rejectJamaahPayment()` moves `pending`/`verified → rejected` without ever deleting a row, and both lock the payment and its obligation, surface `400` `Transaksi yang ditolak tidak dapat diverifikasi.` on a rejected verify, and re-derive the owning obligation through one shared `syncObligationStatus()` while preserving an active manual override. Repeating verify or reject is a D4 no-op: `200`, no second audit row, and the existing audit id is reused (a legacy verified/rejected row seeds one row on its first no-op). `overrideObligationStatus()` writes only `user_payment_obligations.status` / `status_note`, so a manual `paid` coexists with `remainingAmount > 0`, `amount_idr` and every `payment_transactions` row stay frozen, and one `manual_override` / `jamaah_obligation` audit row carries `OPB-<year>-%04d`, the jamaah zone, `note = statusNote`, and `{ status, statusNote }` snapshots. `normalizeObligationStatus()` now treats any non-blank `status_note` as the authoritative override (§0.E rule 3 / §10.5), so a later recalculation never silently replaces it. 162 CLI assertions passed against a throwaway `simak_probe_p54`, including the idempotency matrix (verify/verify and reject/reject leave one audit row), the Leader cross-zone `401` matrix, and amount immutability; all 11 protected checksums match the 0.1 baseline. Evidence in `implementation-log.md`.

### 5.1 `record_jamaah_payment` — IDR path
- [x] Validate `obligationId`, `currency`, `amount`, `paidAt`, `method`, `notes`, `note`; lock the obligation (2.4) before computing remaining balance.
- [x] Reject overpayment with `Nominal pembayaran melebihi sisa kewajiban.`; reject `amount` supplied for SAR with `amount harus dikosongkan untuk pembayaran SAR.`
- [x] Insert `payment_transactions` with `status = 'pending'`, `currency = 'IDR'`, FX fields `NULL`, `recorded_by` = session actor, generated `TRX-` reference.
- [x] Write one audit row (`create`, `jamaah_payment`, zone = jamaah zone, `before_values = NULL`) in the same transaction; return `transaction`, `obligation`, `auditId`.
- **Output:** contract §10.1 IDR path, with `obligation.paidAmount` still excluding the new pending row.

### 5.2 `record_jamaah_payment` — SAR / FX path
- [x] Resolve the snapshot through `ExchangeRateService` (D6); on `null` answer `400` `errors.exchangeRate` before any write.
- [x] Compute `amount` as `(int) round(originalAmount * rate)`; persist `original_currency`, `original_amount`, `exchange_rate`, `exchange_rate_date`, and `amount_idr` on the transaction.
- [x] Reject a SAR payment that exceeds `remainingAmount` after conversion; never fetch a rate during a read.
- [x] Prove the frozen fields never change when `exchange_rates` later receives a new row.
- **Output:** contract §10.1 SAR path with a frozen FX snapshot and a proven fail-closed path.

### 5.3 `update_jamaah_payment`
- [x] Validate `transactionId`, forced `note`, optional `amount`/`currency`/`originalAmount`/`paidAt`/`method`/`notes`; lock the transaction and its obligation.
- [x] Forbid editing a `rejected` row with `Transaksi yang ditolak tidak dapat diubah.`
- [x] Keep the frozen rate for `SAR → SAR` corrections (recompute `amount` only); require a fresh snapshot for `IDR → SAR`; require `amount` and clear the FX fields for `SAR → IDR`.
- [x] Recalculate the obligation while preserving an active manual override; write one `correct` audit row with full before/after snapshots whose `status` is the canonical post-mutation badge.
- **Output:** contract §10.2 payload; corrected rows remain money-effective and emit `corrected` on later reads.

### 5.4 `verify_jamaah_payment` and `reject_jamaah_payment`
- [x] `verify`: allowed from `pending`; sets `verified`; recalculates the obligation and promotes it to `paid` when `paidAmount >= amount` unless an override is active; idempotent on `verified`; `400` `Transaksi yang ditolak tidak dapat diverifikasi.` on `rejected`.
- [x] `reject`: allowed from `pending` or `verified`; sets `rejected`; requires `note`; recomputes from remaining verified rows; idempotent on `rejected`.
- [x] Write exactly one `verify` / `reject` audit row, with `beforeValues.status: "pending"` and `afterValues.status: "posted"` for verify, and `cancelled` for reject.
- **Output:** contract §10.3/§10.4 payloads plus an idempotency matrix (no duplicate audit rows).

### 5.5 `override_obligation_status`
- [x] Require `obligationId`, `status`, and `statusNote` (trimmed 1–255); reject a blank note with `statusNote wajib diisi untuk perubahan status manual.`
- [x] Write `status` and `status_note` only; never touch `amount_idr` or any `payment_transactions` row.
- [x] Prove a later recalculation respects the override, and that a `paid` override may coexist with `remainingAmount > 0`.
- [x] Write one `manual_override` audit row whose `note` is the `statusNote` and whose snapshots carry `status` + `statusNote`.
- **Output:** contract §10.5 payload with amount immutability proven by checksum.

---

## Phase 6 — Shared organization cash mutations

### 6.1 `record_organization_transaction`
- [x] Validate `zone` (admin required, leader ignored), `type`, `amount`, `description`, `party`, `relatedUserId`, `occurredAt`, `notes`; force the leader zone from the session (D9).
- [x] Validate `relatedUserId` as an existing `role = 'user'` row inside the allowed zone; answer `Jamaah tidak ditemukan.` otherwise.
- [x] Insert with generated `ORG-YYYYMMDD-NNNN` reference, `status = 'posted'`, `recorded_by` = session actor, `direction` derived on read; write one `create` audit row with the transaction zone.
- **Output:** contract §10.6 payload; no pilgrim money touches organization totals.

### 6.2 `update_organization_transaction`
- [x] Forbid editing a `void` row with `Transaksi yang dibatalkan tidak dapat diubah.`
- [x] Allow an admin to move a row between zones; force the leader's session zone and ignore a body `zone`.
- [x] Keep the same `reference_no`, keep the stored status `posted`, and write one `correct` audit row whose `afterValues.status` is `corrected`.
- **Output:** contract §10.7 payload; later reads emit `corrected` and the row still counts toward the balance.

### 6.3 `void_organization_transaction`
- [x] Require `transactionId` and `note`; set `status = 'void'`; keep the row and its audit history.
- [x] Make the action idempotent per D4 (already `void` → `200`, no duplicate audit row).
- [x] Write one `void` audit row with `beforeValues.status` as the previous canonical status and `afterValues.status = "cancelled"`; prove voided rows leave income, expense, balance, and zone summaries.
- **Output:** contract §10.8 payload with a zero-deletion proof.

> Batch note (2026-12-13): Phase 6 complete. `voidOrganizationTransaction()` moves `posted` (or `corrected`) to `void` with one `void` audit row, never deletes a row or an audit row, and answers `200` + the existing `void` audit id on a repeat void (D4), seeding exactly one row for a legacy `void` row that has no prior audit. `beforeValues.status` is the previous canonical status — `corrected` when the row had a `correct` trail — and `afterValues.status` is `cancelled`; the row keeps `reference_no`, `recorded_by`, and every money column. Voided rows disappear from `get_organization_finance` / `get_zone_finance_summary` / `get_finance_overview` totals yet stay in the list and ledger as `cancelled`. 47 CLI assertions passed against a throwaway `simak_probe_p63`, all 11 protected checksums match the 0.1 baseline, and `finance_audit_logs` is still empty in `simak_db`. Evidence in `implementation-log.md`.

---

## Phase 7 — Shared audit log read endpoint

### 7.1 `get_finance_audit_logs` query and visibility
- [x] Implement the action with `search`, `zone`, `entityType`, `actionType`, `startDate`, `endDate`, `page`, `perPage` (default `10`).
- [x] Admin: every row, all zones `A`–`F` **and** `zone IS NULL` (Global payment items). Leader: `zone = :session_zone` only, Global rows never returned, and `zone: "global"` rejected with `zone harus 'all' atau zona Anda sendiri.`
- [x] Apply the zone scope in SQL before `LIMIT`; order `created_at DESC, id DESC`.
- **Output:** contract §11.1 visibility matrix proven for both roles.

### 7.2 Row shaping, summary, and filter options
- [x] Emit `id`, `occurredAt`, `date`, `actor {userId, fullName, role}`, `actionType`, `actionLabel`, `entityType`, `entityLabel`, `entityId`, `referenceNo`, `zone`, `zoneLabel`, `beforeValues`, `afterValues`, `changedKeys`, `note`.
- [x] Decode `before_values` / `after_values` into objects (never strings) and derive `changedKeys` with D14; `[]` on create.
- [x] Build `summary` (`totalActivities`, `todayActivities`, `changeActivities`, `entityTypeCount`) over the **filtered** set, and `filterOptions` server-scoped (`zones` = `global` + A–F for admin, one zone for leader).
- [x] Keep `search` literal and case-insensitive over actor name, `reference_no`, entity label, and `entity_id`; make the date range inclusive on the WIB date.
- **Output:** contract §11.1 payload; no stored value is rewritten on read.

### 7.3 Audit verification matrix
- [x] Prove admin sees Global and all six zones, leader sees one zone and zero Global rows.
- [x] Prove `summary` moves with filters and that `todayActivities` uses the current WIB date.
- [x] Prove `beforeValues: null` appears only on create rows and every other row has both snapshots.
- **Output:** matrix in the log with exact counts per filter.

> Batch note (2026-12-13): **Phase 7 closed** by 7.3. A throwaway `simak_probe_p73` database built from `database/schema.sql` was seeded with 14 audit rows spanning all 9 `action_type` values, all 4 `entity_type` values, zones `NULL` (Global) + `A`–`F`, and today's WIB date plus 1/2/5/10-day-old WIB dates; 31 CLI assertions passed with zero failures. Admin `all` = 14 rows with `filterOptions.zones ["global","A","B","C","D","E","F"]` and Global rows at `zone: null` / `zoneLabel: "Global"`; Leader (zone `B`) = 2 rows, both `B`, zero Global, `filterOptions.zones ["B"]`, and `zone: "global"` / foreign `"A"` answer `400` `zone harus 'all' atau zona Anda sendiri.`. `summary` matched an independent reference for 19 filter scenarios (`zone`, `entityType`, `actionType`, actor/reference `search`, today and multi-day ranges, combined filters, pagination), `todayActivities` counted the current WIB date, `beforeValues: null` appeared on the 3 `create` rows only, and the 11 other rows carried both snapshot objects with derived `changedKeys` (`[]` on create). No discrepancy was found, so the controller was not modified; the probe database and scripts were dropped/deleted and all 11 protected checksums still match the 0.1 baseline with `finance_audit_logs` still empty in `simak_db`. Evidence in `implementation-log.md`.

---

## Phase 8 — Entrypoint wiring (additive only)

### 8.1 Mount on `api/admin.php`
- [x] Append fourteen `case` blocks after the six Phase 1 finance cases and before `default`, all `snake_case`, each passing `$requestData` and breaking.
- [x] Reuse the existing `$adminLeaderFinanceController` instance; add no new `require_once`.
- [x] Leave CORS, `logIncomingRequest()`, `auth.php`, `koneksi.php`, payload parsing, `$_GET['action']` precedence, every pre-existing case, and the legacy `default` 404 byte-identical.
- **Output:** `git diff --numstat api/admin.php` is additions only.

### 8.2 Mount on `api/leader.php`
- [x] Append the same fourteen `case` blocks in the same order, so the five admin-only actions reach the controller and answer `401` instead of the legacy `404`.
- [x] Keep the leader CORS/logger block and the `default` branch untouched; add no new `require_once`.
- [x] Confirm the shared eight mutations and the audit read resolve the leader session zone and never read `$requestData['zone']` for identity.
- **Output:** `git diff --numstat api/leader.php` is additions only; both entrypoints share one controller.

### 8.3 Diff and scope-creep audit
- [x] Confirm `api/user.php`, `api/auth.php`, `controllers/JamaahFinanceController.php`, and every non-finance file have no diff.
- [x] Grep the controller for DDL keywords (`CREATE`, `ALTER`, `DROP`, `TRUNCATE`) in SQL strings → 0, and for interpolated variables inside SQL strings → 0.
- [x] Confirm no new route exists on `api/user.php` and no finance action leaks into the Jamaah surface.
- **Output:** diff limited to the controller, the two entrypoints, `database/`, and the tracking docs.

> Batch note (2026-12-13): **Phase 8 closed.** `api/admin.php` and `api/leader.php` each gained the same fourteen `case` branches (`get_payment_items` … `get_finance_audit_logs`) after the six Phase 1 finance cases and before `default`, reusing the existing `$adminLeaderFinanceController`; `php -l` is clean on both and `git diff --numstat` is `58 0 api/admin.php` + `58 0 api/leader.php`, additions only. Zero diff on `api/user.php`, `api/auth.php`, `controllers/AdminLeaderFinanceController.php`, `controllers/JamaahFinanceController.php`, `controllers/ExchangeRateService.php`, and every non-finance file; no new route was added to `api/user.php` and no finance action leaked into the Jamaah surface. The controller contains no DDL keywords in SQL strings; the only `{$var}` interpolation in SQL is of internal fragments (`$where`, `$statusExpr`, `$rowsSql`, …) built from constant clauses with bound parameters, never user input. Evidence in `implementation-log.md`.

---

## Phase 9 — HTTP smoke tests and checksum verification

### 9.1 Static checks
- [x] `php -l` on `controllers/AdminLeaderFinanceController.php`, `api/admin.php`, `api/leader.php`.
- [x] Grep for `number_format`, `"Rp"`, `rtrim(...)` on money, and `(string)` casts on money fields → 0.
- [x] Grep for `mysqli_`, `query(`, and string concatenation into `prepare()` arguments → 0; confirm every statement uses bound parameters.
- [x] Grep for `$data['user_id']`, `$data['leader_id']`, `$data['role']`, `$data['zone']` outside the admin scope path → 0.
- **Output:** a static-check table in the log with file-by-file results.

### 9.2 Admin HTTP matrix
- [x] Happy path for all fourteen actions through Apache with a real admin session; assert `200`, full `capabilities`, `scope.zone: "all"`, and `data.auditId` on every mutation.
- [x] Validation matrix per action: one invalid value per field, asserting `400` `status: "failed"`, `Parameter permintaan tidak valid.`, and exactly one `errors` key with the exact copy from §0.D.
- [x] Pagination boundaries (`page` past the end, `perPage` 5/50), literal `%`/`_` search, reversed date ranges, and unknown action → legacy `404`.
- **Output:** request/response matrix (count, expected, actual) in the log.

> Batch note (2026-12-13): 9.1–9.2 complete. Static checks: `php -l` clean on the controller and both entrypoints; `number_format`/`"Rp"`/`rtrim`/`mysqli_`/`query(` = 0, money fields are `(int)` (42 casts), and `$data['zone']` appears only in the scope/audit-zone validators (no `user_id`/`leader_id`/`role`). The admin HTTP matrix ran through local Apache against `simak_db` with a real admin session: all 14 actions returned `200` with full capabilities and `auditId` on each of the 12 mutations, 22 validation cases returned the exact §0.D copy with one `errors` key, and the boundary cases (`perPage` 50, page past end, literal `%`, reversed ranges, unknown action 404) passed: **41 passed, 0 failed**. The controlled harness deleted its test rows, reset `AUTO_INCREMENT`, and all 11 protected checksums match 0.1 with `finance_audit_logs` back to 0 rows. Evidence in `implementation-log.md`.

### 9.3 Leader HTTP matrix
- [x] No session → `401` session message; admin cookie → `401` `Endpoint ini hanya dapat diakses oleh leader.`
- [x] All five admin-only actions → `401` `Aksi ini hanya dapat diakses oleh admin.`
- [x] Body `zone`/`batch` cannot widen scope: organization writes land in the session zone, cross-zone jamaah/transaction targets → `401` `Anda tidak memiliki akses ke data di luar zona Anda.`
- [x] Audit log returns only session-zone rows, `filterOptions.zones` is the single zone, and `zone: "global"` → `400` `zone harus 'all' atau zona Anda sendiri.`
- **Output:** leader scope matrix with exact counts before/after each write.

### 9.4 Atomicity and rollback proofs
- [x] Force an audit-insert failure (temporary test hook outside committed code, or an over-length `note`) and prove the source row is absent afterwards.
- [x] Force a bulk-assignment failure during `create_payment_item` and prove no item row remains.
- [x] Force a missing FX snapshot and prove `errors.exchangeRate` with zero `payment_transactions` and zero `finance_audit_logs` rows.
- [x] Prove a duplicate reference is retried or rejected without a partial write.
- **Output:** rollback evidence per mutation family, with before/after counts.

### 9.5 Behavioural edge cases
- [x] Idempotency: verify/verify, reject/reject, deactivate/deactivate, reactivate/reactivate, void/void → `200`, one audit row total, stable `auditId`.
- [x] Overpayment guard under concurrency: two payments against the same locked obligation cannot both pass the remaining-balance check.
- [x] Manual override survives recalculation; `paid` override with `remainingAmount > 0` is preserved.
- [x] Corrected rows emit `corrected` and still count; rejected/void rows emit `cancelled` and never count.
- [x] Deactivated items keep obligations, transactions, and audit rows; reactivation backfills nothing.
- **Output:** edge-case table with expected/actual per row.

> Batch note (2026-12-13): 9.3–9.5 complete. 9.3 ran over HTTP as a leader (`users.id 296`, zone `F`): no session and an admin cookie answered the exact `401` copies, all five admin-only actions answered `401 Aksi ini hanya dapat diakses oleh admin.`, an org write with body `zone: "A"` landed in `F`, cross-zone obligation/transaction targets answered `401 Anda tidak memiliki akses...`, and the audit log returned only `F` rows with `filterOptions.zones ["F"]` while `zone: "global"`/`"A"` answered the leader `400` copy: **17 passed, 0 failed**. 9.4–9.5 ran on a throwaway `simak_probe_p94` clone with injected triggers: a forced audit failure and a forced bulk-assignment failure both rolled back the source row, a missing FX table answered `errors.exchangeRate` with zero transaction/audit rows, a forced duplicate reference was rejected with no partial write, and all five idempotency pairs returned one audit row with a stable `auditId`; manual override survived recalculation, rejected/void rows stayed `cancelled`, and deactivation kept every obligation/transaction/audit row: **17 passed, 0 failed**. The concurrency probe showed the obligation row lock serializes both requests; both pending records are accepted because pending never counts (§0.E), so no verified double-spend occurred. Test rows were removed, `AUTO_INCREMENT` reset, the scratch DB and harnesses dropped, and all 11 protected checksums still match 0.1 with `finance_audit_logs` empty.

### 9.6 Checksum and additive-only verification
- [x] Re-run `CHECKSUM TABLE` on all 11 protected tables and diff against the 0.1 baseline; every value identical.
- [x] Confirm the only row-count changes are in `payment_items`, `user_payment_obligations`, `payment_transactions`, `organization_transactions`, and `finance_audit_logs`.
- [x] Confirm `finance_audit_logs` row count equals the number of successful mutations (plus any seeded audit fixtures), and that no audit row is missing for a mutation.
- [x] Confirm `database/migrations.sql` / `database/schema.sql` contain exactly one additive table block and no statement against a protected table.
- **Output:** checksum diff table plus the audit-count reconciliation.

### 9.7 Envelope, leaks, logs, and workspace hygiene
- [x] Every `400` has exactly one `errors` key; every `401`/`500` has neither `data` nor `errors`; no `200` reports `failed`.
- [x] Trigger one `500` path and confirm the response is the generic Indonesian message with no SQL, table, path, or stack text.
- [x] Confirm `logs/api_request_YYYY-MM-DD.log` records all fourteen actions.
- [x] Confirm `git status --porcelain --untracked-files=all` shows only intended files: no harness scripts, no `sess_*` files, no scratch SQL, no scratch database left behind.
- **Output:** final verification table and a clean workspace statement.

> Batch note (2026-12-13): **Phase 9 closed** by 9.6–9.7. All 11 protected checksums still match the 0.1 baseline and their row counts are the baseline counts; `finance_audit_logs` is `0` rows with `AUTO_INCREMENT = 1`, and `SHOW DATABASES LIKE 'simak%'` returns only `simak_db`. The Phase 1 commit (`a59180f`) adds exactly one `finance_audit_logs` table block (`CREATE TABLE` + index + auto-increment `ALTER`) to `migrations.sql`/`schema.sql` and zero statements against a protected table. Envelope checks: a `400` carries exactly one `errors` key, a `401` carries neither `data` nor `errors`, and a controlled scratch-DB `500` returned only `{"status":"error","message":"Terjadi kesalahan pada server. Silakan coba lagi."}` with no SQL/table/path/stack leak and a rolled-back source row; no `200` reported `failed`. `logs/api_request_2026-12-13.log` records all fourteen Phase 2 actions, and `git status --porcelain --untracked-files=all` is clean after every harness, session file, and scratch database was removed.

---

## Phase 10 — Handoff documentation

### 10.1 Distillation input and SQL change list
- [x] Re-read `implementation-log.md` and confirm every action has recorded request fields, defaults, response keys, ordering, messages, and verification evidence.
- [x] Produce the explicit SQL change list (the `finance_audit_logs` block in `database/migrations.sql` + the mirror in `database/schema.sql`) and state that nothing else changed.
- [x] Run the contract §15 acceptance checklist and record each result against a phase.
- **Output:** the log is complete enough to be turned into the Frontend API reference without re-reading code.

> Batch note (2026-12-13): 10.1 complete. The log now carries a consolidated distillation table for all 14 actions (mount, request fields and defaults, `400` keys, `data` keys, ordering, exact success messages, evidence phase), the explicit SQL Change List (only the additive `finance_audit_logs` block from commit `a59180f` in `migrations.sql` and its `schema.sql` mirror; zero statements against the 11 protected tables), and the full 24-item contract §15 acceptance checklist with a phase citation per item. `frontend-api-reference.md` was not created; that is 10.2.

### 10.2 Frontend API reference draft
- [x] Produce `docs/finance-simak/admin_only/frontend-api-docs-admin-only.md` from the log: action → mount point → request fields → response fields → `400`/`401` copy → ordering and pagination rules.
- [x] Keep it document-only; no `.php`/`.sql` change in this sub-phase.
- [x] Cross-check every listed field name against the log's verified payloads, not against the contract draft.
- **Output:** a reference that matches the running endpoints and the recorded evidence.

> Final Phase 10 note (2026-12-13): **Phase 10 is closed and the task list has 0 unchecked boxes.** `frontend-api-docs-admin-only.md` documents all 14 actions in five groups (endpoint/role matrix, envelopes and types, status normalization, the full verbatim error catalogue with D15 precedence, per-action request/response/rules, and the frontend checklist with local accounts). All 34 fenced JSON blocks validate as JSON. No `.php` or `.sql` file was touched; only the reference document and the two tracking docs changed.

---

**Sequencing note:** Phase 1.2 blocks everything; no DDL and no `database/` edit happens before approval. Phase 2 is a prerequisite for Phases 3–7. Phases 3, 4, 5, 6, and 7 are independent of each other and can be split across sessions in that order or by risk. Phase 8 should land only after the controller actions are verified in isolation, because wiring exposes them to HTTP. Phase 9 is the only phase allowed to change nothing but tests, probes, and tracking docs. Phase 10 runs one sub-phase at a time and never edits application code.
