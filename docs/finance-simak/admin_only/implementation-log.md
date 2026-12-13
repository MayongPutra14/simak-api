# Implementation Log — Admin-Only Finance, Role-Scoped Writes & Shared Audit Trail (Phase 2)

**Purpose:** chronological, technical record of the PHP backend work for the fourteen Phase 2 finance actions: five admin-only actions, eight role-scoped mutations shared with Leader, and one shared audit-log read. This file is the raw material for the Frontend API reference, so every entry must keep exact action names, request fields, defaults, response keys, ordering rules, Indonesian error copy, audit snapshot keys, and verification evidence.

**Status:** ALL PHASES COMPLETE (2026-12-13). Phase 0–1 baseline/DDL, Phase 2.1–2.6, Phase 3, Phase 4, Phase 5, Phase 6, Phase 7, Phase 8, Phase 9 and Phase 10 are done; the task list has 0 unchecked boxes. Legacy detail: Phase 2.1–2.6 complete (2026-12-11); Phase 3 complete (2026-12-12); Phase 4 complete (2026-12-12); Phase 5 complete (2026-12-13). `finance_audit_logs` exists locally (0 rows in `simak_db`), the full Phase 2 `capabilities` block ships on every `200`, `requireAdminAction()` answers the contract `401`, the shared mutation transaction skeleton is in place, the audit authority (snapshots, canonical resolvers, atomic writer, D4 lookup) and the four row locks are proven, and the FX gateway, amount helpers, `TRX-`/`ORG-` reference generators, and the full §0.C validator set with D15 precedence are in. `getPaymentItems()`, `createPaymentItem()`, `updatePaymentItem()`, and `setPaymentItemActive()` serve the design 01 list, create, edit, and deactivate/reactivate flows, and Phase 3.5 proved the admin-only guard, the exact payloads, and the `summary` / `assignment` / `obligationImpact` / audit reconciliation against raw SQL. `getHolyLandPaymentReport()` now serves the design 02 unfiltered cards and status breakdown plus the filtered transaction and obligation tables with independent pagination, and Phase 4.3 proved zero row multiplication and full numeric reconciliation. `recordJamaahPayment()` serves both the IDR and SAR paths with the frozen FX snapshot and the fail-closed `errors.exchangeRate` guard, `updateJamaahPayment()` corrects a payment across all three currency transitions with the `correct` audit trail, `verifyJamaahPayment()` / `rejectJamaahPayment()` own the money gate with a D4-idempotent audit trail, and `overrideObligationStatus()` writes the manual status plus note without touching any amount. No protected table, entrypoint, or frozen controller changed. Phase 6 is next.

**Contract:** `docs/finance-simak/admin_only/api-contract.md` (§1–§16)
**Task plan:** `docs/finance-simak/admin_only/tasks.md` (Phases 0–10)
**Precedents:** `docs/finance-simak/admin-leader/implementation-log.md` (envelope, session/scope, status authority, verification style), `docs/finance-simak/jamaah/implementation-log.md` (schema signedness, WIB handling, seed isolation).
**Code under change:** `controllers/AdminLeaderFinanceController.php`, `api/admin.php`, `api/leader.php`, `database/migrations.sql`, `database/schema.sql`.

---

## How to use this log

1. One entry per **1–2 sub-phase batch**, appended after the batch is verified. Never rewrite an earlier entry; corrections go in a new entry that points at the one being amended.
2. Keep entries factual: what changed, where, why, and how it was proven. Exact strings, keys, and numbers only — no "improved".
3. Record every deviation from the contract with the reason and the approval that allowed it. D6 (FX snapshot semantics) is the first such deviation and must be restated in the entries that depend on it.
4. Record DDL approvals verbatim. If Phase 1.2 is not approved, the log must say so and no later entry may claim a table exists.
5. Every mutation entry lists the audit row it produced: `action_type`, `entity_type`, `entity_id`, `zone`, snapshot keys, and how atomicity was proven.
6. Never paste credentials, session IDs, cookies, or full SQL result dumps.
7. End every entry with **State after this batch** and **Open items** so the next session can resume without re-reading the code.

### Entry template

```markdown
## Phase X.Y — <short title>

**Date:** YYYY-MM-DD
**Runtime:** <PHP version, Apache/CLI, MariaDB version, database>
**Scope:** <files/areas; explicit "no schema change" / "documents only" when true>

### Files touched
| File | Change |

### What changed
- <behaviour, field names, defaults, ordering, messages, audit snapshot keys>

### Contract checks
| Rule | Expected | Actual |

### Verification
| Check | Expected | Actual |

### State after this batch
- <table counts, checksum comparison, protected-file checks, git status>

### Open items
- <next sub-phase, approvals still pending>
```

---

## Progress board

| Phase | Sub-phases | Status |
| ----- | ---------- | ------ |
| 0 — Pre-flight and decision lock | 0.1–0.2 | **Complete 2026-12-11.** Baseline frozen (0.1), D1–D16 + mount table + freeze list + §0.G locked (0.2) |
| 1 — Database audit and DDL confirmation | 1.1–1.6 | **Complete 2026-12-10.** 1.2 approved, DDL appended/applied, 11 protected checksums unchanged |
| 2 — Controller foundation and atomic audit helper | 2.1–2.6 | **Complete 2026-12-11.** 2.1–2.4 capabilities, admin guard, transaction skeleton, audit snapshots/writer, row locks and target resolvers. 2.5–2.6 FX gateway, amount helpers, `TRX-`/`ORG-` references, and the full §0.C validator set with D15 precedence |
| 3 — Admin-only payment item endpoints | 3.1–3.5 | **Complete 2026-12-12.** 3.1 `getPaymentItems()`, 3.2 `createPaymentItem()`, 3.3 `updatePaymentItem()`, 3.4 `setPaymentItemActive()`, and the 3.5 admin/leader CLI matrix |
| 4 — Admin-only Holy Land payment report | 4.1–4.3 | **Complete 2026-12-12.** 4.1 aggregates, 4.2 transaction/obligation blocks, and 4.3 no-double-count/reconciliation proof |
| 5 — Shared pilgrim payment and obligation mutations | 5.1–5.5 | **Complete 2026-12-13.** 5.1 `recordJamaahPayment()` IDR path, 5.2 SAR/FX path, 5.3 `updateJamaahPayment()`, 5.4 verify/reject, and 5.5 `overrideObligationStatus()` |
| 6 — Shared organization cash mutations | 6.1–6.3 | **Complete 2026-12-13.** 6.1 `recordOrganizationTransaction()`, 6.2 `updateOrganizationTransaction()`, and 6.3 `voidOrganizationTransaction()` |
| 7 — Shared audit log read endpoint | 7.1–7.3 | **Complete 2026-12-13.** 7.1–7.2 `getFinanceAuditLogs()` shipped; 7.3 verification matrix passed (`31 passed, 0 failed`) |
| 8 — Entrypoint wiring | 8.1–8.3 | **Complete 2026-12-13.** Fourteen cases mounted on both entrypoints, additions only |
| 9 — HTTP smoke tests and checksum verification | 9.1–9.7 | **Complete 2026-12-13.** Static checks, admin and leader HTTP matrices, rollback proofs, edge cases, checksums, and workspace hygiene all passed |
| 10 — Handoff documentation | 10.1–10.2 | **Complete 2026-12-13.** Distillation input, SQL change list, §15 checklist, and the frontend reference `frontend-api-docs-admin-only.md` |

---

## Contract summary (what Phase 2 must deliver)

### Transport, session, and roles

| Item | Rule |
| ---- | ---- |
| Method / URL | `POST <API_BASE>/admin.php` or `POST <API_BASE>/leader.php` |
| Body | Pure JSON object `{ "action": "...", ...params }`; no query string, no `Authorization` header |
| Auth | Existing per-role axios instance with `withCredentials: true` (`PHPSESSID`) |
| Identity source | PHP session only (`getAuthenticatedUser()` refreshes `role`/`zona` from `users`); body `userId`, `leaderId`, `role`, `zone` are never authority |
| Leader zone | `$_SESSION['zona']`, locked; blank → `401` `Akun leader belum memiliki zona yang ditetapkan. Hubungi admin.` |
| Admin-only action on `leader.php` | `401` `Aksi ini hanya dapat diakses oleh admin.` |
| Cross-zone target | `401` `Anda tidak memiliki akses ke data di luar zona Anda.` |

### Actions and mount points

| Action | admin.php | leader.php | Leader restriction |
| ------ | --------- | ---------- | ------------------ |
| `get_payment_items` | yes | route present, `401` | admin-only |
| `create_payment_item` | yes | route present, `401` | admin-only |
| `update_payment_item` | yes | route present, `401` | admin-only |
| `set_payment_item_active` | yes | route present, `401` | admin-only |
| `get_holy_land_payment_report` | yes | route present, `401` | admin-only |
| `record_jamaah_payment` | any zone | own zone | target jamaah must be in the session zone |
| `update_jamaah_payment` | any zone | own zone | same |
| `verify_jamaah_payment` | any zone | own zone | same |
| `reject_jamaah_payment` | any zone | own zone | same |
| `override_obligation_status` | any zone | own zone | same |
| `record_organization_transaction` | any zone | own zone | body `zone` ignored; session zone inserted |
| `update_organization_transaction` | any zone | own zone | row must be in the session zone |
| `void_organization_transaction` | any zone | own zone | row must be in the session zone |
| `get_finance_audit_logs` | all zones + Global | session zone | Global rows excluded; `zone: "global"` → `400` |

### Capabilities and scope

Every `200` carries the server-resolved Phase 2 `capabilities`: `role`, `canManage`, `canManagePaymentItems`, `canViewAllZones`, `canViewAuditLog`, `canRecordPayments`, `canManageOrganizationFinance`, `canOverrideObligationStatus`, `writeActionsEnabled`.

| Key | Admin | Leader |
| --- | ----- | ------ |
| `role` | `admin` | `leader` |
| `canManage` | `true` | `false` |
| `canManagePaymentItems` | `true` | `false` (even if the body claims admin) |
| `canViewAllZones` | `true` | `false` |
| `canViewAuditLog` | `true` | `true` |
| `canRecordPayments` | `true` | `true` |
| `canManageOrganizationFinance` | `true` | `true` |
| `canOverrideObligationStatus` | `true` | `true` |
| `writeActionsEnabled` | `true` | `true` |

`scope` reuses the Phase 1 shape. Admin: `zone`/`batch` from the validated body, `all` default, both locks `false`. Leader: `zone` from the session with `zoneLocked: true`; `batch` stays `all` with `batchLocked: false` because `api/auth.php` never stores a batch. `batch` is always `"all"` on these pages — Phase 2 has no kloter filter.

### Envelopes and types

| Code | `status` | `data` | `errors` |
| ---- | -------- | ------ | -------- |
| `200` | `success` | present, never `null` | absent |
| `400` | `failed` | absent | exactly one key |
| `401` | `failed` | absent | absent |
| `500` | `error` | absent | absent |

Money is a raw JSON integer (`4250000`); SAR max 2 decimals; rates max 4 decimals; percentages 0–100 with 1 decimal; dates `YYYY-MM-DD`; timestamps ISO-8601 `+07:00`; empty scalars `null`; empty lists `[]`; `pagination.totalPages` is `0` when empty. `isActive` is a JSON boolean, never `0`/`1`.

### Audit contract (the only additive table)

- `finance_audit_logs` columns exactly as contract §14.2; `actor_id` has no FK on purpose, `zone` `NULL` means Global and only `payment_item` rows may use it, `before_values` is `NULL` only on create, `after_values` is never `NULL`, `changed_keys` is not stored.
- One mutation = one audit row, inserted inside the same DB transaction as the source write.
- Snapshot keys: `payment_item` (`name`, `description`, `category`, `amount`, `isActive`), `jamaah_payment` (`obligationId`, `userId`, `amount`, `currency`, `originalCurrency`, `originalAmount`, `exchangeRate`, `exchangeRateDate`, `method`, `paidAt`, `status`, `notes`), `jamaah_obligation` (`status`, `statusNote`), `organization_transaction` (`zone`, `type`, `amount`, `description`, `party`, `relatedUserId`, `occurredAt`, `status`, `notes`).
- `reference_no` snapshots: transaction reference, `ITM-%04d`, `OPB-<created year>-%04d`.
- `corrected` is derived from a `correct` audit row; `rejected`/`void` emit `cancelled`; only `posted`/`corrected` count toward money.

### Money and status invariants reused from Phase 1

1. `paidAmount` sums `verified` transactions only; `pending`/`rejected` never count.
2. `remainingAmount = max(amount_idr - paidAmount, 0)`.
3. Obligation status is derived, except a stored `paid` with non-blank `status_note`, which wins without rewriting amounts.
4. Pilgrim money and organization cash never combine (BR-01/BR-13/BR-14).
5. A correction keeps counting; a rejection or void stops counting but stays visible.
6. Inactive payment items keep their obligations, transactions, and audit rows.

---

## Baseline: table checksum checklist

Measured in **Phase 0.1**, before any write. Fill the "Measured" column from the live database and compare every later phase against it. The "Prior reference" column is copied from the earlier `admin-leader`/`jamaah` logs for orientation only — it is **not** a baseline and must never be used as one.

### 11 protected tables

- [x] `app_settings` — prior reference `2010996451`
- [x] `attendances` — prior reference `402448775`
- [x] `events` — prior reference `1814920635`
- [x] `keberangkatan` — prior reference `2731923509`
- [x] `landing_sections` — prior reference `3603662873`
- [x] `users` — prior reference `4201796024`
- [x] `payment_items` — prior reference `2942867016`
- [x] `user_payment_obligations` — prior reference `3542475513`
- [x] `payment_transactions` — prior reference `140080092`
- [x] `exchange_rates` — prior reference drifted to `1730191838` between Phase 1 and the Phase 6 wiring; **re-measure, do not reuse**
- [x] `organization_transactions` — 27 seeded rows in the `admin-leader` fixture; no checksum recorded, so **measure it now**

| Table | Measured (0.1) | Row count | AUTO_INCREMENT | Expected at 9.6 |
| ----- | -------------- | --------- | -------------- | --------------- |
| `app_settings` | `2010996451` | 1 | n/a | unchanged |
| `attendances` | `402448775` | 1 | 48 | unchanged |
| `events` | `1814920635` | 14 | 29 | unchanged |
| `keberangkatan` | `2731923509` | 179 | 206 | unchanged |
| `landing_sections` | `3603662873` | 7 | 12 | unchanged |
| `users` | `4201796024` | 180 | 308 | unchanged (no row, no zone, no role change) |
| `payment_items` | `2942867016` | 5 | 11 | changed only by item create/update/active |
| `user_payment_obligations` | `3542475513` | 5 | 21 | changed only by bulk assignment and override |
| `payment_transactions` | `140080092` | 8 | 33 | changed only by record/update/verify/reject |
| `exchange_rates` | `4050221879` | 3 | 18 | unchanged by Phase 2 code (service writes only on refresh) |
| `organization_transactions` | `1101286274` | 27 | 82 | changed only by record/update/void |

> Measured 2026-12-10 immediately before the `finance_audit_logs` DDL. `information_schema.table_rows` is an estimate for InnoDB, so the row counts above are `COUNT(*)`. Row counts and `AUTO_INCREMENT` are recorded for attribution at Phase 9.6, not as a checksum input: `CHECKSUM TABLE` ignores `AUTO_INCREMENT`.

### Additive table and structural counts

- [x] `finance_audit_logs` absent in `simak_db`, `database/migrations.sql`, and `database/schema.sql` before Phase 1.3.
- [x] `SHOW TABLES` = 11 before approval, 12 after Phase 1.5.
- [x] Foreign keys = 10 before and after (the audit table adds none).
- [x] Row counts and `AUTO_INCREMENT` for the five finance tables recorded, so Phase 9 can attribute every delta.

### Toolchain and actor map

- [x] PHP version and `php -l` baseline (expected PHP 8.2.12).
- [x] MariaDB server version (expected 10.4.32) and how it renders `JSON`.
- [x] Actor map: `SELECT id, nama_lengkap, role, zona FROM users WHERE role IN ('admin','leader')` — expected admin id `1`, leader id `296` zone `F` locally. Record the real values.
- [x] `SELECT COUNT(*) FROM users WHERE role = 'user'` — the `create_payment_item` assignment target size (expected 178 locally).

| Item | Measured |
| ---- | -------- |
| PHP | `8.2.12` (ZTS, built Oct 24 2023) |
| MariaDB server | `10.4.32-MariaDB`, started from `C:\xampp\mysql\bin\mysqld --defaults-file=my.ini --standalone` |
| `@@GLOBAL.sql_mode` | `NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION` (**not** strict; see Phase 1 entry) |
| `JSON` rendering | `longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin` + `CHECK (json_valid(...))` |
| Actor map | `1 / Admin / admin / NULL` and `296 / Anita Wayna / leader / F` |
| `users WHERE role = 'user'` | `178` |
| Pre-DDL `git status` | clean working tree (only the two `database/` files are dirty after this batch) |

### Protected-file freeze checklist (run `git diff --quiet -- <file>` after every batch)

- [ ] `api/user.php`
- [ ] `api/auth.php`
- [ ] `controllers/JamaahFinanceController.php`
- [ ] `controllers/UserController.php`
- [ ] `controllers/AdminController.php`
- [ ] `controllers/LeaderController.php`
- [ ] `controllers/AttendanceRecapService.php`
- [ ] `controllers/ExchangeRateService.php`
- [ ] `controllers/AdminLeaderFinanceController.php` — **allowed to change**; every batch records its diff scope
- [ ] `api/admin.php`, `api/leader.php` — allowed to change in Phase 8 only, additions only

---

## DDL gate (Phase 1.2) — APPROVED 2026-12-10

`finance_audit_logs` is the **only** proposed additive object in Phase 2. Nothing in Phase 1.3–1.6 may run until the user explicitly approves the contract §14.2 statement.

Present at the checkpoint, and record the answers here:

| Item | Must state |
| ---- | ---------- |
| DDL | The `CREATE TABLE finance_audit_logs` text from contract §14.2, verbatim, including the four secondary keys |
| Rationale | Every mutation must leave one immutable before/after row with actor, action, entity, reference, zone, and note; the five existing finance tables are contractually frozen, so the trail cannot live in them; design 03 reads only this table |
| Blast radius | 1 table, 1 primary key, 4 secondary keys, 0 foreign keys, 0 statements against the six legacy or five finance tables |
| Signedness note | `actor_id INT UNSIGNED` is kept as written and deliberately has no FK; `users.id` is signed `int(11)`, but cascade deletion of audit history is forbidden |
| Retention | Append-only; no update/delete endpoint; no cascade delete; `before_values` `NULL` only on create; not exposed by any other endpoint |
| Rollback | Dropping the table is the only unwind and needs the same explicit approval |
| Approval | Date + wording recorded here before `1.3` starts |

Approval record (verbatim, 2026-12-10):

> "Approved. The DDL, rationale, blast radius, and rollback plan for `finance_audit_logs` are confirmed. Please proceed with completing Phase 1 (DDL gate approval, appending `finance_audit_logs` to `database/migrations.sql`, mirroring it into `database/schema.sql`, applying it to local `simak_db`, and verifying table structure + `CHECKSUM TABLE` isolation on all 11 protected tables) from `@docs/finance-simak/admin-only/tasks.md`."

The same message restated the hard constraint used throughout this batch: zero `ALTER`/`DROP`/column changes on the six legacy tables or the five existing finance tables. `1.3`–`1.6` ran under that approval only; no other DDL was proposed or executed.

---

## Locked scope (Phase 0.2)

Locked 2026-12-11, before the first Phase 2 controller line was written. Every later sub-phase reads this block instead of re-deriving scope.

### Fourteen Phase 2 actions and mount points

Five actions exist on `admin.php` only and answer `401` `Aksi ini hanya dapat diakses oleh admin.` on `leader.php`; nine are shared and run on both entrypoints. The six Phase 1 reads (`get_finance_overview`, `get_jamaah_payment_summary`, `get_jamaah_payment_detail`, `get_organization_finance`, `get_zone_finance_summary`, `get_finance_transaction_history`) are already mounted on both and are not part of this table.

| Action | `admin.php` | `leader.php` | Leader restriction |
| ------ | ----------- | ------------ | ------------------ |
| `get_payment_items` | yes | route present, `401` | admin-only |
| `create_payment_item` | yes | route present, `401` | admin-only |
| `update_payment_item` | yes | route present, `401` | admin-only |
| `set_payment_item_active` | yes | route present, `401` | admin-only |
| `get_holy_land_payment_report` | yes | route present, `401` | admin-only |
| `record_jamaah_payment` | any zone | own zone | obligation owner must be in the session zone |
| `update_jamaah_payment` | any zone | own zone | same |
| `verify_jamaah_payment` | any zone | own zone | same |
| `reject_jamaah_payment` | any zone | own zone | same |
| `override_obligation_status` | any zone | own zone | same |
| `record_organization_transaction` | any zone | own zone | body `zone` ignored; session zone inserted |
| `update_organization_transaction` | any zone | own zone | row must be in the session zone |
| `void_organization_transaction` | any zone | own zone | row must be in the session zone |
| `get_finance_audit_logs` | all zones + Global | session zone | Global rows invisible; `zone: "global"` → `400` |

Count check: 5 admin-only + 8 shared mutations + 1 shared read = 14.

### Decision register D1–D16 (locked)

| # | Decision | Locked value |
| - | -------- | ------------ |
| D1 | Audit table gate | `finance_audit_logs` exactly as contract §14.2. Approved 2026-12-10; no other additive object in Phase 2 |
| D2 | `actor_id` signedness | `INT UNSIGNED NOT NULL`, **no FK** on purpose, so deleting a user can never delete or block audit history |
| D3 | Mutation boundary | `beginTransaction()` → `SELECT … FOR UPDATE` → source write → audit `INSERT` → `commit()`; any `Throwable` rolls back both, `data.auditId` = audit insert `lastInsertId()` |
| D4 | Idempotent no-op `auditId` | No new row; return the latest existing audit id for that entity + `actionType`. A first-ever no-op on legacy data writes one row so `auditId` is never fabricated |
| D5 | Canonical status in snapshots | `verified`→`posted`, `posted`→`posted`, raw `pending`→`pending`, `rejected`/`void`→`cancelled`; `corrected` derived only when a `correct` audit row exists |
| D6 | FX freeze semantics | `ExchangeRateService::getSnapshot()` newest verified `SAR`→`IDR`; persist `rate`/`rateDate` as `exchange_rate`/`exchange_rate_date`; no back-dating, no service change, no hardcoded fallback |
| D7 | Missing rate | `null` snapshot → `400` `errors.exchangeRate`, zero writes, zero audit rows |
| D8 | Reference numbers | `TRX-YYYYMMDD-NNNN` / `ORG-YYYYMMDD-NNNN`, WIB date, per-day zero-padded sequence computed inside the mutation transaction, unique-key retry max 3 |
| D9 | Zone authority | Leader zone from session only; organization rows forced to session zone; jamaah rows resolve `users.zona`; admin may target any zone; body `zone` is a filter, never identity |
| D10 | Bulk assignment set | Every `users` row with `role = 'user'`; `amount_idr` = item amount snapshot; `status = 'unpaid'`; `due_date = NULL`; `ON DUPLICATE KEY UPDATE id = id` |
| D11 | Item update isolation | `update_payment_item` touches `payment_items` only; `obligationImpact.updatedCount = 0`, `preservedCount = COUNT(*)` of that item's obligations |
| D12 | Holy Land single-source reads | `payment_transactions → user_payment_obligations → payment_items` filtered by `pi.category = 'holy_land_payment'`; obligations from their own join; summary/breakdown from separate aggregates; no report table, no duplicated row |
| D13 | Audit `zone` snapshot | Jamaah entities → jamaah's current `users.zona`; organization entities → transaction `zone`; `payment_item` → `NULL` (Global) |
| D14 | `changedKeys` derivation | Compare snapshots key by key in §14.3 canonical order, loose compare, keep differences; `[]` on create and on a no-op correction; never stored |
| D15 | Error precedence | session/role → scope → target id existence → enums → numeric amounts → text lengths → dates; `collectError()` keeps the first offender only |
| D16 | WIB persistence | `SET time_zone = '+07:00'` once per request via `prepareFinanceSession()`; audit `created_at` written by SQL `NOW()` under that session |

No value changed during 0.2. D1 is settled by the Phase 1 approval; D2–D16 are unchanged from the task plan.

### Protected-file freeze list and additive edit surface

| Kind | Objects | Rule |
| ---- | ------- | ---- |
| Frozen files | `api/user.php`, `api/auth.php`, `controllers/JamaahFinanceController.php`, `controllers/UserController.php`, `controllers/AdminController.php`, `controllers/LeaderController.php`, `controllers/AttendanceRecapService.php`, `controllers/ExchangeRateService.php` | Byte-identical unless a separate explicit approval says otherwise |
| Entrypoints (Phase 8 only) | `api/admin.php`, `api/leader.php` | Additive `case` blocks only; CORS, logger, payload parsing, `$_GET['action']` precedence, every existing `case`, and the legacy `default` 404 stay byte-identical |
| Controller (Phase 2–7) | `controllers/AdminLeaderFinanceController.php` | Additive only; no Phase 1 behaviour rewritten |
| SQL (Phase 1, closed) | `database/migrations.sql`, `database/schema.sql` | Already applied; no further DDL without a new approval |

`controllers/ExchangeRateService.php` is read-only: Phase 2 calls `getSnapshot()` and never writes `exchange_rates`.

### §0.G acceptance traceability (no gaps)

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
| Holy Land report reuses existing rows without duplication | 4.1–4.3 |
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

Every §15 line has an owner. Nothing is unmapped.

---

## Distillation map (log → Frontend API reference)

| Reference section | Source entries in this log |
| ----------------- | -------------------------- |
| Transport, auth, role/zone scope | Contract summary above; Phase 2.1, 8.1–8.3, 9.3 |
| Envelope, types, nullability | Contract summary; Phase 2.2, 2.5, 9.7 |
| Error catalogue per action | Phase 2.6, 9.2, 9.3 |
| Payment item pages | Phase 3.1–3.5 |
| Holy Land report | Phase 4.1–4.3 |
| Pilgrim payment dialogs | Phase 5.1–5.5 |
| Organization cash dialogs | Phase 6.1–6.3 |
| Audit log page | Phase 7.1–7.3, 2.3 |
| Idempotency and correction badges | Phase 2.3, 9.5 |
| Production SQL to apply | Phase 1.3–1.6, 10.1 |
| Acceptance checklist results | Phase 10.1 |

---

## Phase 0 — Documentation initialized

**Date:** 2026-12-10
**Runtime:** not applicable (documents only)
**Scope:** `docs/finance-simak/admin_only/` only. No `.php` or `.sql` application code, no DDL, no database connection, no migration or schema edit.

### Files touched

| File | Change |
| ---- | ------ |
| `docs/finance-simak/admin_only/tasks.md` | Created. Phases 0–10 with numbered sub-phases and `- [ ]` checkboxes, each batch sized at 1–2 sub-phases. |
| `docs/finance-simak/admin_only/implementation-log.md` | Created. This file: purpose, entry template, progress board, contract summary, baseline checksum checklist, DDL gate, distillation map. |

### What changed

- Locked the scope to fourteen actions: five admin-only (`get_payment_items`, `create_payment_item`, `update_payment_item`, `set_payment_item_active`, `get_holy_land_payment_report`), eight role-scoped mutations (`record_jamaah_payment`, `update_jamaah_payment`, `verify_jamaah_payment`, `reject_jamaah_payment`, `override_obligation_status`, `record_organization_transaction`, `update_organization_transaction`, `void_organization_transaction`), and one shared read (`get_finance_audit_logs`).
- Recorded that all fourteen actions are routed on **both** entrypoints, with the five admin-only actions answering `401` `Aksi ini hanya dapat diakses oleh admin.` on `leader.php` instead of the legacy `404`.
- Recorded the protected objects: the six legacy SIMAK tables (`app_settings`, `attendances`, `events`, `keberangkatan`, `landing_sections`, `users`) and the five finance tables (`payment_items`, `user_payment_obligations`, `payment_transactions`, `exchange_rates`, `organization_transactions`) keep their exact structure; Phase 2 writes rows only.
- Proposed exactly **one** additive table, `finance_audit_logs` (contract §14.2), gated behind the Phase 1.2 confirmation checkpoint: rationale, blast radius (1 table / 1 PK / 4 secondary keys / 0 FKs), retention rule, and rollback plan must be presented and explicitly approved before any DDL or `database/` edit.
- Fixed the decisions that shape the code and must not drift: single transaction per mutation with the audit insert last (D3); idempotent no-op returns the existing audit id instead of writing a duplicate (D4); canonical `posted`/`pending`/`corrected`/`cancelled` status in snapshots with `corrected` derived from a `correct` audit row (D5); SAR credits freeze the `ExchangeRateService` snapshot (`rate` + `rateDate`) and never back-date a historical rate (D6, the first recorded deviation); missing rate fails closed with `errors.exchangeRate` (D7); reference numbers generated server-side with unique-key retry (D8); zone authority from the session only (D9); bulk assignment targets every `users.role = 'user'` row with a frozen amount snapshot (D10); item updates never rewrite obligations (D11); Holy Land reads never duplicate a transaction row (D12); audit zone resolution per entity (D13); `changedKeys` derived at read time (D14); one error key per response in a fixed order (D15); WIB persistence via `SET time_zone = '+07:00'` (D16).
- Added the code conventions every sub-phase must honour: English code and comments, ALL-UPPERCASE section banners, all-lowercase numbered step comments, prepared statements only, raw integer IDR, ISO-8601 `+07:00` timestamps, and contract-verbatim Indonesian copy.
- Added an acceptance traceability table mapping every contract §15 line to the phase that proves it.

### Contract checks

| Rule | Expected | Actual |
| ---- | -------- | ------ |
| Turn scope | Two markdown files created | Confirmed: `tasks.md`, `implementation-log.md` |
| Application code | 0 `.php` / `.sql` changes | Confirmed |
| DDL executed | None | Confirmed |
| `database/migrations.sql` / `database/schema.sql` | unchanged | unchanged |
| Sub-phase granularity | Every phase split into numbered sub-phases with `- [ ]`, sized at 1–2 per batch | Confirmed (Phases 0–10) |
| DDL gate | Phase 1.2 marked as a hard checkpoint before any DDL or `database/` edit | Confirmed |
| Logging rule | Every batch appends an entry here and a batch note in `tasks.md` | Stated in working rules and in the entry template |
| Protected objects | Six legacy tables, five finance tables, and eight frozen files listed | Confirmed in `tasks.md` §0.A and the freeze checklist above |

### State after this batch

- Documents only; `database/schema.sql`, `database/migrations.sql`, `api/admin.php`, `api/leader.php`, every controller, and every seed are unchanged.
- No database connection was opened; no table was created, altered, or queried; no checksum was measured yet.
- `finance_audit_logs` does not exist and Phase 1.2 approval is outstanding.

### Open items

1. Phase 0.1 — capture the checksum baseline, row counts, `AUTO_INCREMENT`, actor map, and toolchain versions; fill the checklist above.
2. Phase 0.2 — confirm D1–D16 and the §0.G traceability map with the requester.
3. Phase 1.1 — read-only schema audit (table count, FK count, MariaDB `JSON` behaviour, index-name collisions).
4. Phase 1.2 — present the `finance_audit_logs` DDL, rationale, blast radius, and rollback plan, then **wait for explicit approval** before writing any SQL.

---

## Phase 0.1 + 1.1–1.6 — Baseline, schema audit, approved DDL, and additive proof

**Date:** 2026-12-10
**Runtime:** PHP `8.2.12` (ZTS, CLI checks only), MariaDB `10.4.32-MariaDB` on `localhost:3306`, database `simak_db`. MySQL/MariaDB was not running at session start and was started with `C:\xampp\mysql\bin\mysqld --defaults-file=C:\xampp\mysql\bin\my.ini --standalone`.
**Scope:** `database/migrations.sql`, `database/schema.sql`, `docs/finance-simak/admin_only/tasks.md`, this log. **No `.php` file touched. No change to any existing table.**

### Files touched

| File | Change |
| ---- | ------ |
| `database/migrations.sql` | `+45 / -0`: appended the `2026-12-10` banner and one `CREATE TABLE \`finance_audit_logs\`` statement |
| `database/schema.sql` | `+37 / -0`: added the `finance_audit_logs` table block after `exchange_rates`, plus its index block and `AUTO_INCREMENT` block |
| `docs/finance-simak/admin_only/tasks.md` | Phase 0.1 and 1.1–1.6 checked off; batch notes added |
| `docs/finance-simak/admin_only/implementation-log.md` | Baseline tables filled, DDL gate marked approved, this entry |

### What changed

- **0.1 baseline frozen before any DDL.** Recorded in the "Baseline: table checksum checklist" section above: 11 protected tables, their `CHECKSUM TABLE` values, exact `COUNT(*)`, `AUTO_INCREMENT`, the actor map (`admin` 1, `leader` 296 zone `F`), `178` `role = 'user'` rows, PHP `8.2.12`, MariaDB `10.4.32-MariaDB`. `exchange_rates` measured `4050221879` (the earlier narrative reference `1730191838` is stale and is not used); `organization_transactions` measured `1101286274` for the first time.
- **1.1 read-only audit.** `SHOW TABLES` = 11 and `information_schema` = 11 base tables, `finance_audit_logs` absent; 10 foreign keys. Only 5 of the 11 protected tables have no FK involvement at all — the stated 10 FKs are exactly the existing ones (`attendances` 2, `keberangkatan` 1, `organization_transactions` 2, `payment_transactions` 3, `user_payment_obligations` 2). No `ALTER` was needed on any of them.
- Id-width facts: `users.id` is `int(11)` **signed**; `payment_items.id`, `user_payment_obligations.id`, `payment_transactions.id`, `organization_transactions.id` are `int(11) unsigned`. `entity_id BIGINT UNSIGNED` and `actor_id INT UNSIGNED` therefore hold every id without a FK.
- No index-name collision: no object in `simak_db` used `idx_zone_created`, `idx_entity`, `idx_actor`, or `idx_action_created` (pre-check returned zero rows; post-check shows each name exactly once, on the new table).
- `JSON` on this server is `longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin` with `CHECK (json_valid(...))`. A throwaway probe database (`simak_json_probe`, created and dropped in the same step) proved round-trip fidelity: `150000` returns as a JSON number, `true` as a boolean, `null` as JSON null, and a SQL `NULL` stays `NULL` (`JSON_TYPE(before_values) = NULL`).
- **1.2 approval recorded verbatim** in the DDL gate section. DDL frozen to contract §14.2; no other statement proposed, no `changed_keys`, no `updated_at`, no FK.
- **1.3 migration block.** New date-stamped banner referencing `api-contract.md` §14.2 and naming the approval; one `CREATE TABLE`, `id bigint(20) unsigned NOT NULL AUTO_INCREMENT`, `actor_id int(10) unsigned NOT NULL` (no FK), `entity_id bigint(20) unsigned NOT NULL`, `PRIMARY KEY (id)`, the four secondary keys, `ENGINE=InnoDB`, `utf8mb4_general_ci`. `JSON` columns are written in the server-normalized form (`longtext ... CHECK (json_valid(...))`) so the file matches both the approved semantics and what phpMyAdmin dumps.
- **1.4 canonical dump.** The same table is mirrored into `database/schema.sql` in dump style with `id bigint(20) unsigned NOT NULL` and the `AUTO_INCREMENT` applied in the separate section, placed alphabetically after `exchange_rates` in all three sections (table, indexes, `AUTO_INCREMENT`). No constraints entry, because there is no FK. No existing block was edited.
- **1.5 applied and verified.** The `CREATE TABLE` was extracted verbatim from `database/migrations.sql` (not retyped) and applied to `simak_db`; `SHOW CREATE TABLE` matches point for point. `database/schema.sql` re-imported into a fresh `simak_schema_verify` with no error and produced 12 tables / 10 FKs; the scratch database was then dropped and confirmed absent.
- **1.6 additive proof.** All 11 protected tables returned byte-identical checksums before and after. `git diff --numstat database/` = `45 0 migrations.sql` and `37 0 schema.sql`: additions only. `finance_audit_logs` has 0 rows and `AUTO_INCREMENT = 1`; Phase 1 wrote no audit row.

### Contract checks

| Rule | Expected | Actual |
| ---- | -------- | ------ |
| Sole additive object | `finance_audit_logs` only | Confirmed: 12th table, no other object created |
| Existing 11 tables | No `ALTER`/`DROP`/column/index change | Confirmed: all checksums identical, no protected statement in the diff |
| Foreign keys | 10 before, 10 after | Confirmed (10 → 10) |
| `actor_id` | `INT UNSIGNED NOT NULL`, no FK | `int(10) unsigned NOT NULL`, no constraint |
| `entity_id` | `BIGINT UNSIGNED NOT NULL` | `bigint(20) unsigned NOT NULL` |
| `zone` | `CHAR(1) NULL`, `NULL` = Global | `char(1) DEFAULT NULL`; `NULL` insert accepted |
| `before_values` | JSON `NULL` only on create | `longtext ... DEFAULT NULL` + `json_valid` check; `NULL` accepted |
| `after_values` | JSON `NOT NULL` | `longtext ... NOT NULL` + `json_valid` check; `NULL` rejected with `1048` |
| `created_at` | `DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`, no `updated_at` | `datetime DEFAULT current_timestamp()`; no `updated_at` column |
| Secondary keys | 4, exact names and columns | `idx_zone_created(zone,created_at)`, `idx_entity(entity_type,entity_id)`, `idx_actor(actor_id)`, `idx_action_created(action_type,created_at)` |
| `changed_keys` | Not stored | Column absent |
| Retention | Append-only, no delete endpoint | No code written in Phase 1 |

### Verification

**1.1 facts**

| Check | Expected | Actual |
| ----- | -------- | ------ |
| Base tables in `simak_db` (pre-DDL) | 11 | 11 |
| `finance_audit_logs` present (pre-DDL) | no | no rows from `information_schema.tables` |
| Foreign keys | 10 | 10 |
| `idx_zone_created` / `idx_entity` / `idx_actor` / `idx_action_created` collisions | none | none (pre-check empty result) |
| JSON support | object + null round-trip | `OBJECT` / `NULL` / number `150000` / boolean `true` verified |

**1.5 structure**

| Check | Expected | Actual |
| ----- | -------- | ------ |
| Tables after DDL | 12 | 12 |
| Foreign keys after DDL | 10 | 10 |
| `id` | `bigint unsigned`, auto_increment | `bigint(20) unsigned`, `auto_increment` |
| `action_type` members | 9 values | `create, update, correct, manual_override, deactivate, reactivate, verify, reject, void` |
| `entity_type` members | 4 values | `payment_item, jamaah_payment, jamaah_obligation, organization_transaction` |
| `actor_role` members | `admin`, `leader` | same |
| Large `entity_id` | accepted | `18446744073709551615` inserted and read back unchanged (probe row in the scratch clone) |
| Invalid `after_values` JSON | rejected | `ERROR 4025 ... CONSTRAINT \`after_values\` failed` |
| `NULL` `after_values` | rejected | `ERROR 1048` |
| Unknown enum value under strict mode | rejected | `ERROR 1265 Data truncated for column 'action_type' / 'entity_type' / 'actor_role'` |
| `zone` longer than 1 char under strict mode | rejected | `ERROR 1406 Data too long for column 'zone'` |
| Scratch import `simak_schema_verify` | 12 tables / 10 FKs / 0 errors | 12 / 10 / no error, no warnings |
| Scratch database dropped | absent | `information_schema.schemata` count 0 |

**Environment caveat (must not be forgotten in Phase 2/9):** the local server runs `sql_mode = NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION` — **not** strict. Under that mode MariaDB silently truncates an unknown `ENUM` value to `''` and `zone = 'FG'` to `'F'` with only a warning, so the enum/`CHAR(1)` guards were re-proved under `SET SESSION sql_mode='STRICT_ALL_TABLES'` and rejected as shown above. Phase 2 code must therefore validate enum/zone values in PHP (as the contract already requires) rather than rely on the local server to enforce them. The server configuration was **not** changed.

Behavioural insert tests were run on the imported clone `simak_schema_verify`, not on the live table, so `simak_db.finance_audit_logs` stayed at 0 rows / `AUTO_INCREMENT = 1`.

**1.6 checksum isolation (before 0.1 → after 1.6)**

| Table | Before | After | Row count | Verdict |
| ----- | ------ | ----- | --------- | ------- |
| `app_settings` | `2010996451` | `2010996451` | 1 | identical |
| `attendances` | `402448775` | `402448775` | 1 | identical |
| `events` | `1814920635` | `1814920635` | 14 | identical |
| `keberangkatan` | `2731923509` | `2731923509` | 179 | identical |
| `landing_sections` | `3603662873` | `3603662873` | 7 | identical |
| `users` | `4201796024` | `4201796024` | 180 | identical |
| `payment_items` | `2942867016` | `2942867016` | 5 | identical |
| `user_payment_obligations` | `3542475513` | `3542475513` | 5 | identical |
| `payment_transactions` | `140080092` | `140080092` | 8 | identical |
| `exchange_rates` | `4050221879` | `4050221879` | 3 | identical |
| `organization_transactions` | `1101286274` | `1101286274` | 27 | identical |

**1.6 diffstat**

| File | Added | Deleted | Protected statement in diff |
| ---- | ----- | ------- | -------------------------- |
| `database/migrations.sql` | 45 | 0 | none |
| `database/schema.sql` | 37 | 0 | none |
| every other tracked file | 0 | 0 | n/a |

### State after this batch

- `simak_db` has 12 tables and 10 FKs. `finance_audit_logs` exists with 0 rows and `AUTO_INCREMENT = 1`.
- All 11 protected tables are structurally and byte-identical to the pre-DDL baseline (checksums and `COUNT(*)` unchanged, `AUTO_INCREMENT` unchanged).
- `database/schema.sql` and `database/migrations.sql` contain the same table definition; `schema.sql` re-imports cleanly as 12 tables / 10 FKs.
- `api/admin.php`, `api/leader.php`, every controller, and every protected file are untouched (`git status` shows only the two `database/` files and the two docs).
- No audit row was produced: Phase 1 performs no mutation.

### Open items

1. Phase 0.2 — re-confirm D2–D16 with the requester before Phase 2 code; D1 (audit table gate) is settled by this approval.
2. Phase 2.1 — Phase 2 `capabilities`, the admin-only `401` guard, and the `scope` regression check on the six Phase 1 read actions.
3. Phase 2.2–2.3 — `beginMutation()`/`commitMutation()`/`rollbackMutation()` and the single `insertFinanceAuditLog()` writer; the first audit row is written only there.
4. Production rollout still needs the `finance_audit_logs` block from `database/migrations.sql` applied by hand under the same approval; no `.php` deployment is implied by this batch.

---

## Phase 0.2 + 2.1–2.2 — Scope lock, Phase 2 capabilities, admin guard, transaction skeleton

**Date:** 2026-12-11
**Runtime:** PHP `8.2.12` CLI for `php -l` and the throwaway probes; MariaDB `10.4.32-MariaDB`, database `simak_db` (read-only in this batch).
**Scope:** `controllers/AdminLeaderFinanceController.php` plus the two tracking docs. No schema change, no entrypoint change, no protected file change, no write to `simak_db`.

### Files touched

| File | Change |
| ---- | ------ |
| `controllers/AdminLeaderFinanceController.php` | `+145 / -8`: `buildCapabilities()` expanded to contract §3, `requireAdminAction()` added, `MSG_ADMIN_ACTION_ONLY` + `MSG_SERVER_ERROR` constants, mutation transaction section (`beginMutation()`, `commitMutation()`, `rollbackMutation()`, `resolveMutationAuditId()`), `rejectResponseInsideMutation()` wired into `respond()` |
| `docs/finance-simak/admin_only/tasks.md` | 0.2 and 2.1–2.2 checked off, batch notes added |
| `docs/finance-simak/admin_only/implementation-log.md` | "Locked scope (Phase 0.2)" section, progress board, this entry |

### What changed

- **0.2 locked.** Reproduced in the "Locked scope (Phase 0.2)" section above: the fourteen-action mount table (5 admin-only / 8 shared mutations / 1 shared read), the D1–D16 register with no value changed, the eight-file freeze list plus the additive edit surface, and the §0.G traceability map with every contract §15 line owned. `ExchangeRateService.php` stays read-only.
- **2.1 capabilities.** `buildCapabilities($role)` now returns the nine contract §3 keys in contract order. Admin: `canManage`, `canManagePaymentItems`, `canViewAllZones` `true`. Leader: the same three `false`, and `canViewAuditLog`, `canRecordPayments`, `canManageOrganizationFinance`, `canOverrideObligationStatus`, `writeActionsEnabled` `true` for both roles. The role comes from `resolveEntrypointRole()` (entrypoint file name) cross-checked against the session account by `requireSessionRole()`, so a body `role: "admin"` cannot raise a leader's flags — proven below.
- **2.1 admin guard.** `requireAdminAction(array $context)` returns silently for `role: "admin"` and otherwise answers `401` with `Aksi ini hanya dapat diakses oleh admin.` (`MSG_ADMIN_ACTION_ONLY`, contract §13 verbatim). It is the single guard the five admin-only actions call after `getFinanceContext()` and before any payload field or query.
- **2.2 transaction skeleton.** `beginMutation()` calls `prepareFinanceSession()` (so `SET time_zone = '+07:00'` is active before any timestamp), refuses to nest, then `beginTransaction()`. `commitMutation()` refuses to run without an open transaction and is the only commit point. `rollbackMutation()` is a no-op when no transaction is open, so `catch (Throwable $e)` blocks can call it unconditionally. `resolveMutationAuditId($context)` returns `(int) lastInsertId()` and throws when the value is not positive, so `data.auditId` can never be fabricated.
- **2.2 response ordering.** `respond()` now runs `rejectResponseInsideMutation()` first: if a transaction is still open it rolls back, logs the fault, answers the generic `500` (`MSG_SERVER_ERROR`) and exits. A `200` can therefore only describe committed data; the guard is inert for read actions, which never open a transaction. `respondServerError()` now reuses `MSG_SERVER_ERROR` (same string as before).
- No Phase 1 action body was touched. `scope`, ordering, defaults, and every other payload key are unchanged; only `data.capabilities` grew, which is the Phase 2 contract.

### Contract checks

| Rule | Expected | Actual |
| ---- | -------- | ------ |
| `capabilities` on every `200` | full nine-key block | present on all 11 successful probe calls (6 actions × roles that return data) |
| Admin capabilities | §3 admin block | exact match, key order included |
| Leader capabilities | §3 leader block | exact match, `canManagePaymentItems: false` |
| Leader claiming `role: "admin"` in body | still `canManagePaymentItems: false` | confirmed |
| `canViewAuditLog` | `true` for both roles | `true` / `true` |
| `writeActionsEnabled` | `true` for both roles | `true` / `true` |
| Admin-only guard on leader | `401` `Aksi ini hanya dapat diakses oleh admin.` | exact message, HTTP 401 |
| Admin-only guard for admin | allowed | returned without output, no status code set |
| `scope` unchanged | Phase 1 shape | admin `D/all/false/false`; leader body `zone D` ignored → `F/all/true/false` |
| `data.auditId` source | `lastInsertId()` of the audit insert | `resolveMutationAuditId()` returns the insert id; throws on `0` |
| Response before commit | impossible | `respond()` rolls back and answers `500` |

### Verification

**Toolchain**

| Check | Expected | Actual |
| ----- | -------- | ------ |
| `php -l controllers/AdminLeaderFinanceController.php` | no syntax errors | `No syntax errors detected` |

**Phase 1 regression (6 actions × 2 entrypoints, before → after)**

Payloads were captured before the edit and compared after, with `data.capabilities` removed from both sides so any other drift would surface.

| Entrypoint | Action | Status before → after | Non-capabilities payload | Capabilities |
| ---------- | ------ | --------------------- | ------------------------ | ------------ |
| `admin.php` | `get_finance_overview` | 200 → 200 | identical | §3 admin |
| `admin.php` | `get_organization_finance` | 200 → 200 | identical | §3 admin |
| `admin.php` | `get_jamaah_payment_summary` | 200 → 200 | identical | §3 admin |
| `admin.php` | `get_jamaah_payment_detail` | 200 → 200 | identical | §3 admin |
| `admin.php` | `get_zone_finance_summary` | 200 → 200 | identical | §3 admin |
| `admin.php` | `get_finance_transaction_history` | 200 → 200 | identical | §3 admin |
| `leader.php` | `get_finance_overview` | 200 → 200 | identical | §3 leader |
| `leader.php` | `get_organization_finance` | 200 → 200 | identical | §3 leader |
| `leader.php` | `get_jamaah_payment_summary` | 200 → 200 | identical | §3 leader |
| `leader.php` | `get_jamaah_payment_detail` | 401 → 401 | identical (`MSG_CROSS_ZONE`) | n/a |
| `leader.php` | `get_zone_finance_summary` | 200 → 200 | identical | §3 leader |
| `leader.php` | `get_finance_transaction_history` | 200 → 200 | identical | §3 leader |

Verdict: `0 differences outside capabilities`.

**Guard matrix**

| Caller | Call | Result |
| ------ | ---- | ------ |
| Admin session, `admin.php` | `requireAdminAction($context)` | allowed (no output, no status) |
| Leader session, `leader.php` | `requireAdminAction($context)` | `401` `{"status":"failed","message":"Aksi ini hanya dapat diakses oleh admin."}` |
| No session, `admin.php` | `getFinanceContext()` | `401` `Sesi login tidak valid, silakan login kembali.` (guard not reached) |

**Transaction skeleton (throwaway database `simak_probe_p22`, dropped afterwards; `simak_db` never written)**

| Check | Expected | Actual |
| ----- | -------- | ------ |
| `rollbackMutation()` with no transaction | silent | silent, no exception |
| `beginMutation()` | transaction open | `inTransaction = true` |
| `resolveMutationAuditId()` after an insert | positive id | `1` |
| source write + audit write + `rollbackMutation()` | both rows gone | `source=0 audit=0`, `inTransaction = false` |
| source write + audit write + `commitMutation()` | both rows kept | `source=1 audit=1`, `inTransaction = false`, `auditId = 2` |
| `resolveMutationAuditId()` with no insert | fail closed | `RuntimeException: … audit insert returned no row id` |
| `commitMutation()` with no transaction | fail closed | `RuntimeException: commitMutation() called without an open transaction` |
| `respond()` while a transaction is open | no `200`; rollback + `500` | `500` `{"status":"error","message":"Terjadi kesalahan pada server. Silakan coba lagi."}`, post-state `source=0 audit=0` |

**Isolation**

| Check | Expected | Actual |
| ----- | -------- | ------ |
| 11 protected table checksums | unchanged from 0.1 baseline | all 11 identical |
| `finance_audit_logs` | 0 rows, `AUTO_INCREMENT = 1` | 0 / 1 |
| Scratch databases after the probes | none | `simak_probe_p22` dropped, no `simak_probe%` left |
| `git diff --name-only` | controller + docs only | `controllers/AdminLeaderFinanceController.php`, both docs |
| Protected files | no diff | `git diff --quiet` clean for `api/admin.php`, `api/leader.php`, `api/user.php`, `api/auth.php`, and all six frozen controllers |

### State after this batch

- `controllers/AdminLeaderFinanceController.php`: `+145 / -8`. Phase 2 `capabilities`, `requireAdminAction()`, the four transaction helpers, and the response guard exist and are proven; no Phase 1 behaviour changed apart from the intended capabilities expansion.
- No entrypoint is wired yet, so the fourteen new actions still fall through to the legacy `404` until Phase 8; the guard and helpers are reachable only after 8.1–8.2.
- `simak_db` unchanged: 11 protected tables byte-identical, `finance_audit_logs` empty at `AUTO_INCREMENT = 1`. No audit row was written: no mutation exists yet.
- Temporary probes lived outside the repository and were deleted.

### Open items

1. Phase 2.3 — `build*Snapshot()`, `resolveCanonicalStatus()`, `resolveAuditReferenceNo()`, `resolveAuditZone()`, `insertFinanceAuditLog()`, `findExistingAuditId()`.
2. Phase 2.4 — the `SELECT … FOR UPDATE` lock helpers, `fetchObligationContext()`, and the organization write-zone resolver.
3. Phase 2.5 / 2.6 — the FX gateway and reference-number generators, then the Phase 2 validators and the D15 precedence table.
4. Phase 8 remains the first point where `api/admin.php` / `api/leader.php` change, and it stays additions-only.

---

## Phase 2.3–2.4 — Audit authority, row locks, and target resolvers

**Date:** 2026-12-11
**Runtime:** PHP `8.2.12` CLI for `php -l` and the throwaway probes; MariaDB `10.4.32-MariaDB`. `simak_db` was read-only in this batch; every write probe ran in `simak_probe_p234` / `simak_probe_p234b`, both created from `database/schema.sql` and dropped immediately afterward.
**Scope:** `controllers/AdminLeaderFinanceController.php` plus the two tracking docs. No schema change, no entrypoint change, no protected file change, no write to `simak_db`.

### Files touched

| File | Change |
| ---- | ------ |
| `controllers/AdminLeaderFinanceController.php` | `+853 / -0`: audit trail constants, four snapshot builders, canonical status/reference/zone resolvers, atomic `insertFinanceAuditLog()`, D4 `findExistingAuditId()`, four `SELECT … FOR UPDATE` lock helpers, `fetchObligationContext()`, `resolveOrganizationWriteZone()`, `fetchOneRow()`, `requireMutationTransaction()` |
| `docs/finance-simak/admin_only/tasks.md` | 2.3 and 2.4 checked off, batch note added under Phase 2 |
| `docs/finance-simak/admin_only/implementation-log.md` | Status line, progress board, this entry |

### What changed

- **Audit constants.** `payment_item` / `jamaah_payment` / `jamaah_obligation` / `organization_transaction` (contract §6.2) and all nine `action_type` values (contract §6.1) are named constants; the writer validates against both lists before SQL. `AUDIT_REFERENCE_MAX_LENGTH = 40` and `AUDIT_NOTE_MAX_LENGTH = 255` mirror §14.2 and are enforced in PHP because the local `sql_mode` is not strict.
- **2.3 snapshot builders.** Each returns the §14.3 key order and raw typed values:
  - `buildPaymentItemSnapshot()` → `name`, `description`, `category`, `amount` (IDR `int`), `isActive` (JSON `bool`; `tinyint(1)` `"1"` becomes `true`); blank `description` becomes `null`.
  - `buildJamaahPaymentSnapshot()` → `obligationId`, `userId`, `amount` (IDR `int`), `currency`, `originalCurrency`, `originalAmount` (float, max 2 decimals), `exchangeRate` (float, max 4 decimals), `exchangeRateDate` (`YYYY-MM-DD` or `null`), `method`, `paidAt` (`+07:00` ISO-8601), `status`, `notes`.
  - `buildJamaahObligationSnapshot()` → `status`, `statusNote`; the caller passes the derived status (contract §9.3), otherwise the stored enum is used.
  - `buildOrganizationSnapshot()` → `zone`, `type`, `amount` (IDR `int`), `description`, `party` (from `party_name`), `relatedUserId` (`int` or `null`), `occurredAt`, `status`, `notes`.
- **2.3 canonical status (D5).** `resolveCanonicalStatus()` reuses `normalizeTransactionStatus()`: `verified`/`posted` → `posted`, raw `pending` → `pending`, `rejected`/`void` → `cancelled`, and `corrected` overlays `posted` when a `correct` audit row exists for that `entity_type` + `entity_id`. `corrected` is never written to a source enum. The third argument (`true`/`false`/`null`) lets a `correct` mutation snapshot `corrected` before its own audit row exists; `null` auto-detects through `hasCorrectionAuditRow()`. An obligation stays `paid`/`partial`/`unpaid`, and an unknown obligation value fails closed to `unpaid`; a payment item has no status (`null`).
- **2.3 reference and zone resolvers.** `resolveAuditReferenceNo()` returns the stored `reference_no` for `jamaah_payment` / `organization_transaction`, `ITM-%04d` for an item, and `OPB-<created year>-%04d` for an obligation (year read from the WIB `created_at`). `resolveAuditZone()` (D13) uses the jamaah's current zone (`jamaah_zone` / `zona`), the organization row's `zone`, and `null` for a payment item — the only entity allowed a `NULL` zone. A value outside `A`–`F` becomes `null`.
- **2.3 atomic writer.** `insertFinanceAuditLog($actor, $actionType, $entityType, $entityId, $referenceNo, $zone, $before, $after, $note)` refuses to run outside the mutation transaction, validates the actor (`admin`/`leader` only, `actor_id` + `actor_role` snapshotted, no FK per D2), the enums, the positive entity id, the 40/255 column limits, and the snapshot rules (`before_values` `NULL` only on `create`, `after_values` always present). It runs one prepared `INSERT` with `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES` and `created_at = NOW()` under the `+07:00` session (D16), then returns the positive `lastInsertId()` or throws so the transaction rolls back.
- **2.3 idempotent lookup.** `findExistingAuditId($entityType, $entityId, $actionType)` reads the latest matching row (`ORDER BY id DESC LIMIT 1`) and writes nothing; `null` when the entity has no such row or the id is `0`. This is the D4 no-op path that lets a repeated request answer `200` with a real `auditId`.
- **2.4 locks.** `lockObligation()`, `lockJamaahPayment()`, `lockOrganizationTransaction()`, and `lockPaymentItem()` each run one prepared `SELECT … FOR UPDATE` through the shared `lockMutationRow()`. They throw outside an open mutation transaction (a lock released at once would be a lie), return `null` for an unknown or non-positive id, and otherwise return the locked row (obligation: id, user, item, amount, status, `status_note`, due date; payment: all mutable columns incl. frozen FX; organization: all mutable columns; item: definition columns).
- **2.4 obligation context.** `fetchObligationContext()` returns one projection with camelCase keys: `obligationId`, `userId`, `jamaahName`, `jamaahZone`, `paymentItemId`, `paymentItemName`, `paymentItemCategory`, `amount`, `paidAmount` (sum of `verified` rows only), `remainingAmount = max(amount - paidAmount, 0)`, `status` (derived, D2 override preserved), `storedStatus`, `statusNote`, `dueDate`. Callers lock first; the helper only reads.
- **2.4 zone authority.** `resolveOrganizationWriteZone()` is the single write-zone helper: a leader returns `scope.zone` and the body `zone` is never read; an admin returns the normalized body zone, keeps the supplied fallback (stored zone of an update) when the field is absent/blank, and records `zone harus 'all' atau salah satu dari A, B, C, D, E, F.` for `all`, a non-scalar, or an out-of-alphabet value. `requireLeaderZoneMatch()` is unchanged and remains the cross-zone `401` gate with `Anda tidak memiliki akses ke data di luar zona Anda.`
- **Plumbing.** `fetchOneRow()` was added next to `fetchAllRows()` (same binding rules) and `requireMutationTransaction()` next to the 2.2 skeleton; both are shared, not duplicated.

### Contract checks

| Rule | Expected | Actual |
| ---- | -------- | ------ |
| Snapshot keys | exactly §14.3, in order | all four builders match byte-for-byte, key order included |
| Snapshot value types | raw: IDR `int`, foreign float ≤ 2 dp, rate ≤ 4 dp, `isActive` bool | `8500000` / `1738.24` / `4890.0` / `true`; `description: null` when blank |
| Status precedence (§6.3) | `cancelled` > `pending` > `corrected` > `posted` | `rejected` → `cancelled`, `pending` → `pending`, verified → `posted`, `correct` audit row → `corrected` |
| `corrected` derivation | from a `correct` audit row, never stored | derived row 4 → `corrected`; explicit `false` → `posted`; source enum untouched |
| Reference formats (§14.4) | `TRX-…`, `ORG-…`, `ITM-%04d`, `OPB-<year>-%04d` | `TRX-20250518-0001`, `ORG-20261204-0019`, `ITM-0004`, `OPB-2024-0031`, `OPB-2026-0032` |
| Audit zone (D13) | jamaah current zone, organization own zone, item `NULL` | `A` / `A` / `null`; `Z` → `null`; lowercase normalizes |
| One audit row per mutation | writer refuses outside the transaction | `RuntimeException … requires an open mutation transaction` |
| `before_values` rule | `NULL` only on `create` | non-create + `null` refused; create row stored `NULL` |
| `after_values` | never `NULL` | `null` refused before SQL |
| JSON encoding | `JSON_UNESCAPED_UNICODE` | `café` / `–` stored literally, `café` visible in `after_values` |
| WIB persistence | SQL `NOW()` under `+07:00` | stored `created_at` equals WIB `NOW()`, `@@session.time_zone` = `+07:00` |
| Actor snapshot | `admin`/`leader` only | admin/leader rows written with the right `actor_role`; `user` refused |
| D4 lookup | latest matching row, no write | returns the existing id, `null` for unknown; rolled-back row not found |
| Row locks | `SELECT … FOR UPDATE` inside the mutation | all four return the row; unknown/`0` → `null`; outside transaction refused |
| Lock contention | second connection waits | second connection hit `1205` (lock wait timeout) while the first held the row, succeeded after rollback |
| Obligation money | `verified` only, remaining ≥ 0, override wins | `4250000` of `8500000`, remaining `4250000`, `partial`; override row stays `paid` with remaining `4250000` |
| Leader zone | body `zone` ignored | body `A` on a zone `F` leader → `F` |
| Admin zone | validated body zone | `B` accepted, `b` → `B`; `all`, `Z`, non-scalar → `null` + exact message; update keeps stored zone |
| Cross-zone message | `Anda tidak memiliki akses ke data di luar zona Anda.` | unchanged constant, still the single `401` gate |

### Verification

**Toolchain**

| Check | Expected | Actual |
| ----- | -------- | ------ |
| `php -l controllers/AdminLeaderFinanceController.php` | no syntax errors | `No syntax errors detected` |

**Isolated CLI probe (`simak_probe_p234`, full run)**

| Check | Expected | Actual |
| ----- | -------- | ------ |
| Snapshot builders (4), canonical status, references, zones | every case passes | 138 checks passed, 0 failed |
| Writer guards (transaction, `before`/`after`, note 256, reference 41, actor, action type) | each refused, zero rows written | each threw the named `RuntimeException`; audit count unchanged |
| Failed writes leave no audit row | count stable | stable across all six refusals |
| `findExistingAuditId` | latest id, `null` when absent, no write on rollback | matched, and the rolled-back `verify` row was not found |
| `fetchObligationContext` | verified-only sum + D2 override | verified-only `4250000`; override row `paid` with remaining `4250000` (intentional) |
| `resolveOrganizationWriteZone` | admin body / leader session / exact message | all branches matched |
| Concurrency | `FOR UPDATE` blocks a second connection | driver code `1205`, lock released after rollback |

**Focused re-probe after the non-scalar hardening (`simak_probe_p234b`)**

| Check | Expected | Actual |
| ----- | -------- | ------ |
| `resolveOrganizationWriteZone` scalar / `all` / array / `null` / missing / `0` / leader | same results as above | 18 checks passed, 0 failed |
| `normalizeAuditZone()` / `resolveAuditZone()` with an array | fail closed to `null`, no PHP warning | `null`, no warning |
| `insertFinanceAuditLog()` with an array zone | stored `zone` `NULL` | row written with `zone IS NULL` |

**Isolation**

| Check | Expected | Actual |
| ----- | -------- | ------ |
| 11 protected table checksums | identical to the 0.1 baseline | all 11 identical (incl. `users` `4201796024`, `payment_items` `2942867016`, `organization_transactions` `1101286274`) |
| `finance_audit_logs` in `simak_db` | 0 rows, `AUTO_INCREMENT = 1` | 0 / 1 |
| Scratch databases | dropped | `simak_probe_p234`, `simak_probe_p234b` dropped; `SHOW DATABASES LIKE 'simak%'` → only `simak_db` |
| `git diff --numstat` | controller only | `853 0 controllers/AdminLeaderFinanceController.php` (additions only) |
| Protected files | no diff | `git diff --quiet` clean for `api/admin.php`, `api/leader.php`, `api/user.php`, `api/auth.php`, and all six frozen controllers |
| SQL hygiene | prepared statements, no interpolation, no DDL | one `INSERT` + fixed `SELECT`s with named parameters; 0 `CREATE`/`ALTER`/`DROP`/`TRUNCATE` statements; 0 `number_format`/`"Rp"` |

### State after this batch

- `controllers/AdminLeaderFinanceController.php`: `+853 / -0`. Phase 2.3 and 2.4 helpers exist and are proven; no Phase 1 or 2.1/2.2 behaviour changed.
- No action calls the new helpers yet, so the fourteen Phase 2 actions still fall through to the legacy `404` until Phase 8, and no audit row can be produced by HTTP yet.
- `simak_db` unchanged: 11 protected tables byte-identical, `finance_audit_logs` empty at `AUTO_INCREMENT = 1`.
- Temporary probes lived outside the repository and were deleted.

### Open items

1. Phase 2.5 — `resolveSarRate()` through the read-only `ExchangeRateService`, the `errors.exchangeRate` mapping, `computeIdrFromSar()`, the IDR/SAR amount assertions, and `nextJamaahReferenceNo()` / `nextOrganizationReferenceNo()` with the unique-key retry.
2. Phase 2.6 — the Phase 2 validators and the D15 precedence table, reusing the new zone resolver for organization writes.
3. Phases 3–7 — action bodies that call these helpers exactly once per mutation; Phase 8 remains the first point where `api/admin.php` / `api/leader.php` change, and it stays additions-only.

---

## Phase 2.5–2.6 — FX gateway, amount helpers, `TRX-`/`ORG-` references, and the validator set

**Date:** 2026-12-11
**Runtime:** PHP `8.2.12` (CLI), MariaDB `10.4.32-MariaDB`, scratch database `simak_probe_p256`; the live `simak_db` was opened read-only for `CHECKSUM TABLE` only.
**Scope:** `controllers/AdminLeaderFinanceController.php` only. No schema change, no entrypoint change, no change to `controllers/ExchangeRateService.php` or any frozen controller.

### Files touched
| File | Change |
| ---- | ------ |
| `controllers/AdminLeaderFinanceController.php` | `+1488 / -15`: `require_once ExchangeRateService.php`, Phase 2 message constants, write enums and column limits, D15 stage constants, reference constants, the FX/amount/reference helpers, and every §0.C validator; `collectError()`, `validateBoundedInt()`, `validateEnum()`, `buildScope()`, and `getFinanceContext()` gained additive parameters only |
| `docs/finance-simak/admin_only/tasks.md` | 2.5 / 2.6 checked off plus the batch note |
| `docs/finance-simak/admin_only/implementation-log.md` | this entry, the status line, and the Phase 2 progress row |

### What changed

**FX gateway (2.5).** `resolveSarRate()` lazily builds one `ExchangeRateService` per request and reads `getSnapshot('SAR', 'IDR')`. A missing, non-numeric, non-finite, non-positive, or dateless snapshot collapses to `null`, so no rate is ever invented and no fallback value exists. `requireSarRate()` collects `errors.exchangeRate` with the verbatim `Kurs SAR–IDR tidak tersedia. Transaksi belum dapat dicatat.` at the D15 rate stage (55). The controller never issues SQL against `exchange_rates` and never mutates the service; a stale cache may still make the service refresh on its own, which is the accepted D6 behaviour and not a controller write.

**Amounts (2.5).** `computeIdrFromSar()` is `(int) round($originalAmount * $rate)`. `assertIdrAmount()` accepts a JSON integer or an integral float `>= 1`, rejects booleans, digit strings, fractions, `0`, negatives, and arrays with `amount harus bilangan bulat positif.`, and takes an optional remaining-balance bound that answers `Nominal pembayaran melebihi sisa kewajiban.`. `assertSarAmount()` accepts a number `> 0` with at most two decimals (`originalAmount harus berupa angka lebih dari 0.`). `assertAmountOmitted()` answers `amount harus dikosongkan untuk pembayaran SAR.` when both shapes are sent.

**References (2.5, D8).** `nextJamaahReferenceNo()` → `TRX-YYYYMMDD-NNNN`, `nextOrganizationReferenceNo()` → `ORG-YYYYMMDD-NNNN`. Both refuse to run outside an open mutation transaction (`requireMutationTransaction()`), derive the day from the validated `paidAt` / `occurredAt` date part or the current WIB day otherwise, read the day's highest suffix with `SELECT … LIKE :pattern … ORDER BY LENGTH(reference_no) DESC, reference_no DESC LIMIT 1 FOR UPDATE`, and confirm each candidate against the unique key before returning it. `isDuplicateReferenceError()` recognises MySQL `1062`, and `withReferenceRetry()` wraps the caller's `INSERT` in a three-attempt loop so an insert-time race retries instead of losing the mutation.

**Validators (2.6).** All of `itemId`, `transactionId`, `obligationId`, `name`, `description` (item + organization), `category`, `amount`, `originalAmount`, `isActive`, `currency`, `paidAt`, `occurredAt`, `method`, `notes`, `note`, `statusNote`, `status` (items / Holy Land / override), `type`, `party`, `relatedUserId`, `entityType`, `actionType`, `searchJamaah`, `searchItem`, `obligationPage`, `obligationPerPage`, and the audit `zone` variant exist as named helpers returning a safe default while collecting at most one error. Every message is the §13 copy verbatim. Existence helpers (`assertPaymentItemExists`, `assertObligationExists`, `assertJamaahPaymentExists`, `assertOrganizationTransactionExists`, `assertRelatedJamaahExists`) and state guards (`assertJamaahPaymentEditable`, `assertJamaahPaymentVerifiable`, `assertOrganizationTransactionEditable`) live next to them.

**Precedence (D15).** `collectError()` gained an optional stage argument. A staged error replaces only a higher-stage one, so the documented order holds regardless of call order: scope `20` → target id/existence `30` → enum `40` → amount `50` → exchange rate `55` → text `60` → date `70`. A call without a stage keeps the Phase 1 first-wins rule untouched, so no read action can regress. `getFinanceContext()` resets the tracker on entry.

**Audit zone mode.** `getFinanceContext()` and `buildScope()` accept `SCOPE_ZONE_AUDIT`; in that mode the admin scope zone is validated by `validateAuditZoneForRole()`, which keeps `all`, `global`, and `A`–`F` (leader: `all` or own zone only, `global` → `zone harus 'all' atau zona Anda sendiri.`). Standard mode still rejects `global` with the unchanged `zone` copy.

### Contract checks
| Rule | Expected | Actual |
| ---- | -------- | ------ |
| SAR credit with no verified rate | `400` `errors.exchangeRate`, zero source and audit writes | `requireSarRate()` returns `null` + the exact message; the caller's `assertValidInput()` turns it into the single-key `400` before any write |
| `amount`/`originalAmount` types | integers only for IDR, ≤ 2-decimal numbers for SAR | booleans, strings, fractions, `0`, negatives all refused with the contract copy |
| Both amount shapes on a SAR credit | `errors.amount` | `amount harus dikosongkan untuk pembayaran SAR.` |
| Reference format | `TRX-YYYYMMDD-NNNN` / `ORG-YYYYMMDD-NNNN`, per-day sequence | highest stored suffix + 1; `TRX-20250518-0001/0002/0010` → `TRX-20250518-0011`; `ORG-20261204-0027/0028` → `ORG-20261204-0029` |
| Reference outside a transaction | refused | `RuntimeException` naming `requires an open mutation transaction` |
| Duplicate reference | retried, max three attempts | one synthetic `1062` → second attempt accepted; three `1062`s → exception after three calls; non-duplicate error → no retry |
| D15 order | target → enum → amount → rate → text → date | every pair-wise probe kept the earlier stage; same-stage pairs keep the first |
| `errors` shape | exactly one key | every probe produced 0 or 1 key, never two |
| Legacy validator behaviour | unchanged | untagged `collectError()` still keeps the first message |

### Verification

**Toolchain**

| Check | Expected | Actual |
| ----- | -------- | ------ |
| `php -l controllers/AdminLeaderFinanceController.php` | no syntax errors | `No syntax errors detected` |

**Isolated CLI probe (`simak_probe_p256`, full run)**

| Check | Expected | Actual |
| ----- | -------- | ------ |
| FX, amounts, references, retry, every validator, D15 table | all pass | 193 checks passed, 0 failed, 0 PHP warnings |
| `computeIdrFromSar(869.12, 4890)` | contract §10.1 formula | `4249997` (`4249996.8` rounded; the §10.1 `4250000` example uses a display-rounded rate, the formula is unchanged) |
| `resolveSarRate()` with a fresh cache row | `rate` + `rateDate` | `['rate' => 4901.52, 'rateDate' => '2026-12-03']` |
| `resolveSarRate()` with no row and an unreachable upstream | `null`, no exception | `null`; `requireSarRate()` then produced the exact `exchangeRate` copy |
| `nextJamaahReferenceNo()` default day | current WIB day, never PHP's zone | `TRX-<WIB Ymd>-0001` |
| Target existence and state guards | exact copy, `null` when the id is absent | item / obligation / payment / organization / related-jamaah probes all matched (`assertRelatedJamaahExists` also refuses a cross-zone jamaah and a non-`user` account) |
| `buildScope` audit vs standard mode | audit accepts `global`, standard rejects it, leader body zone ignored | all three branches matched |
| Scratch fixture isolation | throwaway database only | `simak_probe_p256` cloned from `database/schema.sql`; the live `simak_db` was never the PDO target |

**Isolation**

| Check | Expected | Actual |
| ----- | -------- | ------ |
| 11 protected table checksums | identical to the 0.1 baseline | identical: `app_settings` `2010996451`, `attendances` `402448775`, `events` `1814920635`, `keberangkatan` `2731923509`, `landing_sections` `3603662873`, `users` `4201796024`, `payment_items` `2942867016`, `user_payment_obligations` `3542475513`, `payment_transactions` `140080092`, `exchange_rates` `4050221879`, `organization_transactions` `1101286274` |
| `finance_audit_logs` in `simak_db` | 0 rows | 0 rows |
| Scratch databases | dropped | `simak_probe_p256` dropped; `SHOW DATABASES LIKE 'simak%'` → only `simak_db` |
| `git status --short` | controller + docs only | `M controllers/AdminLeaderFinanceController.php` before the docs edit; `git diff --numstat` → `1488 15 controllers/AdminLeaderFinanceController.php` (the 15 deletions are the five rewritten signatures/guards, nothing else) |
| Protected files | no diff | no diff on `api/*.php`, `controllers/ExchangeRateService.php`, `controllers/JamaahFinanceController.php`, `database/schema.sql`, `database/migrations.sql` |
| SQL hygiene | prepared statements, no DDL, no interpolation | named parameters only; 0 `CREATE`/`ALTER`/`DROP`/`TRUNCATE` in the new code |
| Temporary probe | outside the repo, then deleted | `%TEMP%/opencode/p256_probe.php` deleted |

### State after this batch

- `controllers/AdminLeaderFinanceController.php` is now `+1488 / -15` against the Phase 2.1–2.4 state; Phase 2.5 and 2.6 helpers exist and are proven, and no Phase 1 behaviour changed.
- No action body calls the new helpers yet, so the fourteen Phase 2 actions still fall through to the legacy `404` until Phase 8, and no audit row can be produced over HTTP.
- `simak_db` is unchanged: all 11 protected checksums identical to 0.1 and `finance_audit_logs` empty.
- Digit-only strings remain accepted for ids and pagination (form-data bodies and the Phase 1 `page`/`perPage` convention); money fields and `paidAt`/`occurredAt` stay strict.

### Open items

1. Phase 3.1 — `get_payment_items` with `search`, `category`, `status`, `page`, `perPage`, `summary`, `filterOptions`, and the `%`/`_`/`\` escape.
2. Phase 3.2–3.5 — item create/update/set-active and the Holy Land report, each wired to `assertValidInput()`, the §2.4 locks, and one audit row.
3. Phase 7 must call `getFinanceContext($data, $errors, SCOPE_ZONE_AUDIT)` (and not the standard scope) so the audit `zone` filter keeps `global`; Phase 8 stays the first entrypoint change and remains additions-only.

---

## Phase 3.1–3.2 — Payment item list and atomic create

**Date:** 2026-12-12
**Runtime:** PHP `8.2.12` (CLI), MariaDB `10.4.32-MariaDB`, scratch database `simak_probe_p31` imported from `database/schema.sql`; the live `simak_db` was opened read-only for `CHECKSUM TABLE` and a row-count check.
**Scope:** `controllers/AdminLeaderFinanceController.php` only. No schema change, no entrypoint change, no change to `controllers/ExchangeRateService.php` or any frozen controller.

### Files touched
| File | Change |
| ---- | ------ |
| `controllers/AdminLeaderFinanceController.php` | `+459 / -0`: `ITEM_PER_PAGE_DEFAULT = 8`, `ITEM_STATUS_OPTIONS`, `getPaymentItems()`, `createPaymentItem()`, `validatePaymentItemFilterCategory()`, `validatePaymentItemPagination()`, `fetchPaymentItemSummary()`, `buildPaymentItemWhere()`, `countPaymentItems()`, `fetchPaymentItemPage()`, `normalizePaymentItemRow()`, `assignPaymentItemToJamaah()` |
| `docs/finance-simak/admin_only/tasks.md` | 3.1 / 3.2 checked off plus the Phase 3 batch note |
| `docs/finance-simak/admin_only/implementation-log.md` | this entry, the status line, and the Phase 3 progress row |

### What changed

**`getPaymentItems($data)` (contract §8.1).** Resolves the context with `getFinanceContext()`, then `requireAdminAction()`; a leader on `leader.php` receives `401` `Aksi ini hanya dapat diakses oleh admin.` before any field is read. Payment items are Global, so the context is resolved without body `zone`/`batch` and the emitted `scope` is always `{ "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false }`. Fields: `search` (trimmed, ≤ 100, literal), `category` (`all` default), `status` (`all` default), `page` (`1`), `perPage` (`8`, 5–50). `search` uses the staged `validateSearchField()` so D15 puts the enum errors (`category`, `status`, stage 40) ahead of the text error (stage 60). `data.summary` is unfiltered (`totalItems`, `activeItems`, `inactiveItems`, `categoryCounts.pilgrimPayment` / `holyLandPayment`); `items` and `pagination` follow all filters. Ordering is `is_active DESC, created_at DESC, id DESC`; `totalPages = 0` on an empty result, and a page past the end returns `items: []` with unchanged `total` / `totalPages`. `filterOptions.categories` is `["pilgrim_payment","holy_land_payment"]` and `filterOptions.statuses` is `["active","inactive"]` (no `all`). Rows are normalized to `PaymentItem` (§7.1): raw IDR `amount`, boolean `isActive`, `+07:00` `createdAt` / `updatedAt`, `null` description.

**`createPaymentItem($data)` (contract §8.2).** Same admin guard and Global scope. Validation runs in D15 order: `category` (enum 40) → `amount` (50, integer ≥ 1) → `name` (60, trimmed 1–150) → `description` (60, ≤ 255, blank → `null`). Then `beginMutation()` opens one transaction: `INSERT payment_items` (always `is_active = 1`, `created_by` = session actor) → bulk `INSERT INTO user_payment_obligations (...) SELECT ... FROM users WHERE role = 'user' ON DUPLICATE KEY UPDATE user_payment_obligations.id = user_payment_obligations.id` → read the stored row → `insertFinanceAuditLog(...)` → `commitMutation()`. Obligations snapshot `amount_idr` = item amount, `status = 'unpaid'`, `due_date = NULL`. `assignment.assignedCount` is the statement `rowCount()` (inserted rows); `assignment.skippedCount = max(cohort role = 'user' count - assignedCount, 0)`. The audit row is `action_type = "create"`, `entity_type = "payment_item"`, `reference_no = ITM-%04d`, `zone = NULL`, `before_values = NULL`, `after_values` = the §14.3 item snapshot (`name`, `description`, `category`, `amount`, `isActive`); `auditId` is the audit `lastInsertId()`. Any `Throwable` runs `rollbackMutation()` before the generic `500`.

**Bulk statement note.** `ON DUPLICATE KEY UPDATE id = id` is ambiguous inside `INSERT ... SELECT` because both the target table and `users u` expose `id`; MariaDB answers `1052 Column 'id' in field list is ambiguous`. The statement qualifies the no-op as `user_payment_obligations.id = user_payment_obligations.id`, which still writes nothing on a duplicate (proven below). This is the only adjustment to a literal from the task text.

### Contract checks
| Rule | Expected | Actual |
| ---- | -------- | ------ |
| Leader calls `get_payment_items` / `create_payment_item` | `401` `Aksi ini hanya dapat diakses oleh admin.` | both matched, no `data` / `errors` |
| `scope` on both actions | `all` / `all`, both locks `false` | matched; body `zone`/`batch` never echoed |
| Literal `%` search | only the item containing `%` | 1 row (`Diskon 100% Test`), not all 8 |
| Literal `_` search | only the item containing `_` | 1 row (`Biaya_Visa`) |
| Literal `\` search | only the item containing `\` | 1 row (`Biaya\Visa`) |
| `summary` unfiltered | unchanged under `category` / `status` filters | `8 / 6 / 2 / 4 / 4` on every filtered call |
| Ordering | active first, `created_at` DESC | `8, 6, 5, 4, 2, 1, 7, 3` |
| `perPage` default / `totalPages` empty | `8`; `0` on empty | `8`; `{ total: 0, totalPages: 0 }` |
| Page past the end | `items: []`, unchanged totals | `page 99` → `items: []`, `total 8`, `totalPages 2` |
| `400` copy | exact §13, one key | `search maksimal 100 karakter.`, `category harus salah satu dari all, pilgrim_payment, holy_land_payment.`, `page harus bilangan bulat minimal 1.`, `perPage harus bilangan bulat antara 5 dan 50.`, `Nama item pembayaran wajib diisi.`, `amount harus bilangan bulat positif.`, `description maksimal 255 karakter.` |
| D15 precedence | enum before text | invalid `search` + invalid `category` → `errors.category` |
| Create payload | item + assignment + auditId | `id 9`, `assignedCount 10`, `skippedCount 0`, `auditId 1`, item active, `amount 150000` |
| Obligation delta | one row per `role = 'user'`, amount snapshot | 10 rows, `SUM(amount_idr) = 1500000`, all `unpaid`, all `due_date IS NULL` |
| Audit row | `create` / `payment_item` / `ITM-0009` / `zone NULL` / before `NULL` | matched; `after_values` = `{"name":"Syal SIMAK","description":"Syal seragam jamaah SIMAK.","category":"pilgrim_payment","amount":150000,"isActive":true}` |
| Bulk failure | item and obligations rolled back, no audit row | forced trigger `SIGNAL` on `user_payment_obligations` → `500`, item count stayed 9, audit count stayed 1 |
| Duplicate no-op | `assignedCount 0`, `skippedCount 10` | `{ "assignedCount": 0, "skippedCount": 10 }` against item 1's existing 10 obligations |

### Verification

**Toolchain**

| Check | Expected | Actual |
| ----- | -------- | ------ |
| `php -l controllers/AdminLeaderFinanceController.php` | no syntax errors | `No syntax errors detected` |

**Isolated CLI probe (`simak_probe_p31`, full run)**

| Check | Expected | Actual |
| ----- | -------- | ------ |
| Fixture | 1 admin, 1 leader, 10 `role = 'user'`, 8 items, 10 pre-existing obligations | seeded exactly; 12 tables imported from `database/schema.sql` |
| Read cases | 12 probes | all matched the table above, 0 PHP warnings |
| Create cases | success, 4 validation failures, leader `401`, forced rollback, duplicate no-op | all matched |
| Scratch isolation | throwaway database only | `simak_probe_p31` created and dropped; `SHOW DATABASES LIKE 'simak%'` → only `simak_db` |

**Isolation**

| Check | Expected | Actual |
| ---- | -------- | ------ |
| 11 protected table checksums | identical to the 0.1 baseline | identical: `app_settings` `2010996451`, `attendances` `402448775`, `events` `1814920635`, `keberangkatan` `2731923509`, `landing_sections` `3603662873`, `users` `4201796024`, `payment_items` `2942867016`, `user_payment_obligations` `3542475513`, `payment_transactions` `140080092`, `exchange_rates` `4050221879`, `organization_transactions` `1101286274` |
| `finance_audit_logs` in `simak_db` | 0 rows | 0 rows |
| `git status --short` | controller + docs only | `M controllers/AdminLeaderFinanceController.php` before the docs edit; `git diff --numstat` → `459 0` |
| Protected files | no diff | no diff on `api/*.php`, `controllers/ExchangeRateService.php`, `controllers/JamaahFinanceController.php`, `database/schema.sql`, `database/migrations.sql` |
| SQL hygiene | prepared statements, no DDL, no interpolation | named/positional parameters only; no `CREATE`/`ALTER`/`DROP`/`TRUNCATE` in the new code |
| Temporary probe | outside the repo, then deleted | `%TEMP%/opencode/p31_probe.php` and `p31_seed.php` deleted |

### State after this batch

- `controllers/AdminLeaderFinanceController.php` is `+459 / -0`; `getPaymentItems()` and `createPaymentItem()` exist and are proven, and no Phase 1 or Phase 2 helper changed.
- Neither action is mounted in `api/admin.php` yet, so both still fall through to the legacy `404` over HTTP until Phase 8.
- `simak_db` is unchanged: all 11 protected checksums identical to 0.1 and `finance_audit_logs` empty.
- `finance_audit_logs` may now contain one `create` / `payment_item` row per fresh item in any environment after Phase 8 wiring.

### Open items

1. Phase 3.3 — `update_payment_item` with a full before/after snapshot and `obligationImpact { updatedCount: 0, preservedCount }` (D11).
2. Phase 3.4 — `set_payment_item_active` with the D4 idempotent no-op and `deactivate` / `reactivate` audit types.
3. Phase 3.5 — admin/leader CLI matrix for 3.1–3.4 plus the `summary` / `assignment` / `obligationImpact` reconciliation.

---

## Phase 3.3–3.4 — Payment item update and deactivate/reactivate

**Date:** 2026-12-12
**Runtime:** PHP `8.2.12` (CLI), MariaDB `10.4.32-MariaDB`, scratch database `simak_probe_p33` imported from `database/schema.sql`; the live `simak_db` was opened read-only for `CHECKSUM TABLE` and a row-count check.
**Scope:** `controllers/AdminLeaderFinanceController.php` only. No schema change, no entrypoint change, no change to `controllers/ExchangeRateService.php` or any frozen controller.

### Files touched

| File | Change |
| ---- | ------ |
| `controllers/AdminLeaderFinanceController.php` | `+273 / -1`: `updatePaymentItem()`, `setPaymentItemActive()`, and the payment-item section banner now covering §3.1–§3.4 |
| `docs/finance-simak/admin_only/tasks.md` | 3.3 / 3.4 checked off plus the Phase 3 batch note |
| `docs/finance-simak/admin_only/implementation-log.md` | this entry, the status line, and the Phase 3 progress row |

### What changed

**`updatePaymentItem($data)` (contract §8.3).** Resolves the caller with `getFinanceContext()`, then `requireAdminAction()`; a leader on `leader.php` receives `401` `Aksi ini hanya dapat diakses oleh admin.` before any field is read. The emitted `scope` is always `{ "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false }` because payment items are Global. Validation follows D15: `itemId` + read-only existence (stage 30) → `category` (40) → `amount` (50, integer ≥ 1) → `name` (60, trimmed 1–150) → `description` (60, ≤ 255, blank → `null`). `assertPaymentItemExists()` gives the `400` `itemId` answer before the transaction; `lockPaymentItem()` re-reads the row `FOR UPDATE` inside `beginMutation()`, and a row that disappeared between the two reads is answered as the same `400` after an explicit rollback.

The statement writes only `name`, `description`, `category`, and `amount_idr` on `payment_items`. `user_payment_obligations.amount_idr` and every `payment_transactions` row are untouched (FR-06 / D11); category changes are allowed and both categories are kept in the audit snapshot. `preservedCount` is `SELECT COUNT(*) FROM user_payment_obligations WHERE payment_item_id = :item_id`; `updatedCount` is always `0`. One `update` / `payment_item` audit row is inserted with `reference_no = ITM-%04d`, `zone = NULL`, full §14.3 `beforeValues` / `afterValues`, and `note = null`; `auditId` is the audit `lastInsertId()`. Response message is `Item pembayaran berhasil diperbarui.`

**`setPaymentItemActive($data)` (contract §8.4).** Same admin guard and Global scope. Validation follows D15: `itemId` + read-only existence (30) → `isActive` (40, strict JSON boolean) → optional `note` (60, ≤ 255). `lockPaymentItem()` runs inside `beginMutation()` before the stored state is compared.

On a real change the statement writes only `payment_items.is_active` (`0` / `1`); nothing is deleted, no obligation is created or backfilled, and the item is read back for the payload. One audit row is written with `action_type = "deactivate"` or `"reactivate"`, `entity_type = "payment_item"`, `reference_no = ITM-%04d`, `zone = NULL`, full before/after snapshots (`isActive` differs), and the request `note`.

Per D4, a request whose `isActive` already matches `is_active` writes no state change and no duplicate audit row: `findExistingAuditId()` returns the latest matching `deactivate` / `reactivate` row id. If the entity has no such row yet (legacy data), one seed audit row is written with identical before/after snapshots so `auditId` is never fabricated; a repeated no-op then reuses that id. Both paths return `200` with `capabilities`, `scope`, `item`, and `auditId`; the message is `Item pembayaran berhasil diaktifkan.` or `Item pembayaran berhasil dinonaktifkan.` following the requested state.

### Contract checks

| Rule | Expected | Actual |
| ---- | -------- | ------ |
| Leader calls `update_payment_item` / `set_payment_item_active` | `401` `Aksi ini hanya dapat diakses oleh admin.` | both matched, no `data` / `errors` |
| `scope` on both actions | `all` / `all`, both locks `false` | matched; body `zone`/`batch` never echoed |
| `update` writes only `payment_items` | obligations and transactions frozen | both checksums identical before/after the update |
| `obligationImpact` | `{ updatedCount: 0, preservedCount }` | `{ "updatedCount": 0, "preservedCount": 2 }` for an item with two obligations |
| Category change | allowed, before/after kept | `pilgrim_payment` → `holy_land_payment` in one `update` audit row |
| Blank description | `null` | stored `NULL`, response `"description": null` |
| Update audit row | `update` / `payment_item` / `ITM-0004` / `zone NULL` | `{"name":"Syal SIMAK","description":"Syal seragam jamaah SIMAK.","category":"pilgrim_payment","amount":150000,"isActive":true}` → `{"name":"Syal SIMAK Updated","description":null,"category":"holy_land_payment","amount":175000,"isActive":true}` |
| Deactivate | `is_active = 0`, `deactivate` audit | item 9 `true` → `false`, audit 2, `note` stored |
| Reactivate | `is_active = 1`, `reactivate` audit | item 9 `false` → `true`, audit 3, `note NULL` |
| D4 no-op with prior audit | `200`, same `auditId`, no new row | repeat deactivate / reactivate both returned audit `2` / `3`, audit count unchanged |
| D4 no-op on legacy data | one seed row, then reused | item 7 (already inactive, no audit) → seed audit `4`; repeat returned `4`, no second row |
| Deactivation deletes nothing | obligations, transactions, audit rows intact | 3 obligations, 1 transaction, 4 audits after every call |
| Reactivation backfills nothing | no new obligations | item 9 stayed at 0 obligations |
| `400` copy | exact §13, one key | `itemId harus bilangan bulat positif.`, `Item pembayaran tidak ditemukan.`, `category harus salah satu dari all, pilgrim_payment, holy_land_payment.`, `amount harus bilangan bulat positif.`, `Nama item pembayaran wajib diisi.`, `description maksimal 255 karakter.`, `isActive harus berupa boolean.`, `note maksimal 255 karakter.` |
| D15 precedence | target → enum → amount → text | `itemId` beat `category`/`name`; `category` beat blank `name`; `amount` beat `name`; `note` length answered alone |
| Atomicity | failed audit insert rolls the item update back | forced `SIGNAL` on `finance_audit_logs` → `500`, item stayed `175000`/`holy_land_payment`, audit count stayed 4 |

### Verification

**Toolchain**

| Check | Expected | Actual |
| ----- | -------- | ------ |
| `php -l controllers/AdminLeaderFinanceController.php` | no syntax errors | `No syntax errors detected` |

**Isolated CLI probe (`simak_probe_p33`, full run)**

| Check | Expected | Actual |
| ----- | -------- | ------ |
| Fixture | 1 admin, 1 leader zone `F`, 2 jamaah, 3 items (active / inactive / active-without-history), 3 obligations, 1 verified transaction | seeded exactly; 12 tables imported from `database/schema.sql` |
| Update cases | success, leader `401`, bad/unknown `itemId`, enum/amount/text failures, forced audit rollback | all matched the table above, 0 PHP warnings |
| Set-active cases | deactivate, repeat no-op, reactivate, repeat no-op, legacy seed no-op, invalid `isActive`, over-long `note`, missing `itemId`, leader `401` | all matched |
| Scratch isolation | throwaway database only | `simak_probe_p33` created and dropped; `SHOW DATABASES LIKE 'simak%'` → only `simak_db` |

**Isolation**

| Check | Expected | Actual |
| ---- | -------- | ------ |
| 11 protected table checksums | identical to the 0.1 baseline | identical: `app_settings` `2010996451`, `attendances` `402448775`, `events` `1814920635`, `keberangkatan` `2731923509`, `landing_sections` `3603662873`, `users` `4201796024`, `payment_items` `2942867016`, `user_payment_obligations` `3542475513`, `payment_transactions` `140080092`, `exchange_rates` `4050221879`, `organization_transactions` `1101286274` |
| `finance_audit_logs` in `simak_db` | 0 rows | 0 rows |
| `git status --short` | controller + docs only | `M controllers/AdminLeaderFinanceController.php` before the docs edit; `git diff --numstat` → `273 1` |
| Protected files | no diff | no diff on `api/*.php`, `controllers/ExchangeRateService.php`, `controllers/JamaahFinanceController.php`, `database/schema.sql`, `database/migrations.sql` |
| SQL hygiene | prepared statements, no DDL, no interpolation | named parameters only; no `CREATE`/`ALTER`/`DROP`/`TRUNCATE` in the new code |
| Temporary probe | outside the repo, then deleted | `%TEMP%/p33_run.php` and `%TEMP%/p33_seed.sql` deleted |

### State after this batch

- `controllers/AdminLeaderFinanceController.php` is `+273 / -1`; `updatePaymentItem()` and `setPaymentItemActive()` exist and are proven, and no Phase 1 or Phase 2 helper changed.
- Neither action is mounted in `api/admin.php` yet, so both still fall through to the legacy `404` over HTTP until Phase 8.
- `simak_db` is unchanged: all 11 protected checksums identical to 0.1 and `finance_audit_logs` empty.
- The contract has no catalogue entry for the success message of `set_payment_item_active`; the two messages above are the only new Indonesian copy in this batch.

### Open items

1. Phase 3.5 — admin/leader CLI matrix for 3.1–3.4 plus the `summary` / `assignment` / `obligationImpact` reconciliation.
2. Phase 4 — `get_holy_land_payment_report` aggregates, transaction / obligation blocks, and the no-double-count proof.
3. Phase 8 remains the first entrypoint change and stays additions-only.

---

## Phase 3.5 — Admin-only guard matrix and Phase 3 closing verification

**Date:** 2026-12-12
**Runtime:** PHP `8.2.12` (CLI), MariaDB `10.4.32-MariaDB`, throwaway database `simak_probe_p35` imported from `database/schema.sql`; the live `simak_db` was opened read-only for `CHECKSUM TABLE` and a row-count check.
**Scope:** verification only. No `.php` and no `.sql` change; the only files touched were the two tracking docs.

### Files touched

| File | Change |
| ---- | ------ |
| `docs/finance-simak/admin_only/tasks.md` | 3.5 checked off plus the Phase 3 closing batch note |
| `docs/finance-simak/admin_only/implementation-log.md` | this entry and the status line |

### What was verified

A per-case CLI harness injected the session identity exactly like `login.php` (`$_SESSION['user_id']`) and faked the entrypoint through `$_SERVER['SCRIPT_FILENAME']`, so `resolveEntrypointRole()` and `requireSessionRole()` ran unchanged. Each action ran in its own process because `respond()` exits; stdout had to stay pure JSON with empty stderr.

**Admin matrix (`admin.php`, user `1`, `role = 'admin'`)** — all four actions returned `200` with the exact contract message, the full §3 `capabilities`, the Global `scope`, raw integer IDR, `+07:00` timestamps, and a numeric `auditId` on mutations:

| Action | Message | Verified payload |
| ------ | ------- | ---------------- |
| `get_payment_items` | `Daftar item pembayaran berhasil diambil.` | `summary` `4 / 3 / 1 / 3 / 1`, order `[4,2,1,3]`, `filterOptions` exactly `["pilgrim_payment","holy_land_payment"]` / `["active","inactive"]`, first item `amount 25000000` as a JSON int, `createdAt` / `updatedAt` `2025-01-10T00:00:00+07:00`, no `auditId` on a read |
| `create_payment_item` | `Item pembayaran berhasil dibuat dan diterapkan kepada seluruh jamaah.` | item `5`, `amount 150000` int, `isActive true`, `createdAt == updatedAt` with `+07:00`, `assignment { assignedCount: 5, skippedCount: 0 }`, `auditId 1` |
| `update_payment_item` | `Item pembayaran berhasil diperbarui.` | item `1`, `amount 26000000` int, category `holy_land_payment`, blank description `null`, `obligationImpact { updatedCount: 0, preservedCount: 3 }`, `auditId 2` |
| `set_payment_item_active` | `Item pembayaran berhasil dinonaktifkan.` / `Item pembayaran berhasil diaktifkan.` | deactivate `isActive false` + `auditId 3`; repeat no-op returned the same `auditId 3` with no new row; reactivate `isActive true` + `auditId 4` |

`capabilities` was asserted as the complete §3 object on every `200` (`role admin`, `canManagePaymentItems true`, all other flags `true`); `scope` was asserted as exactly `{ "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false }`. A body `role: "admin"` is never read, so the leader matrix below is the negative proof.

**§13 error copy (admin):** `get_payment_items` with `category: "bogus"` → `Parameter permintaan tidak valid.` + only `errors.category = "category harus salah satu dari all, pilgrim_payment, holy_land_payment."`; `create_payment_item` `amount: 0` → only `errors.amount = "amount harus bilangan bulat positif."`; `update_payment_item` `itemId: 0` → only `errors.itemId = "itemId harus bilangan bulat positif."`; `set_payment_item_active` `isActive: "true"` → only `errors.isActive = "isActive harus berupa boolean."` No `400` carried `data`; no `400` carried two keys.

**Leader matrix (`leader.php`, user `296`, `role = 'leader'`, `zona = 'F'`)** — all four actions answered `401` exactly `Aksi ini hanya dapat diakses oleh admin.` with no `data` and no `errors`. The 12-table `CHECKSUM TABLE` snapshot of `simak_probe_p35` was byte-identical before and after the four calls, and `finance_audit_logs` stayed at `0` rows: zero DB writes, zero audit rows.

### Reconciliation vs raw SQL

| Reported value | Raw SQL | Match |
| -------------- | ------- | ----- |
| post-mutation `summary` `totalItems 5`, `activeItems 4`, `inactiveItems 1`, `pilgrimPayment 3`, `holyLandPayment 2` | same aggregate over `payment_items` | yes |
| post-mutation item order `[5,4,2,1,3]` | `is_active DESC, created_at DESC, id DESC` | yes |
| `assignment.assignedCount 5` / `skippedCount 0` | 5 obligations for item 5 vs cohort of 5 `role = 'user'` rows | yes |
| obligation snapshots for item 5 | `COUNT 5`, `SUM(amount_idr) 750000`, all `unpaid`, all `due_date IS NULL` | yes |
| `obligationImpact.preservedCount 3` | 3 obligations for item 1, all still `amount_idr 25000000` | yes |
| frozen money | `payment_transactions.amount_idr` still `5000000`; `payment_items.id 1` now `26000000` / `holy_land_payment` | yes |
| `finance_audit_logs` | exactly 4 rows: `1 create ITM-0005`, `2 update ITM-0001`, `3 deactivate ITM-0002 note "Item tidak lagi digunakan."`, `4 reactivate ITM-0002`; all `actor_id 1` / `actor_role admin` / `zone NULL`; `before_values NULL` only on create; `created_at` WIB today | yes |

The D4 no-op is proven by the count: deactivate + repeat deactivate + reactivate produced 3 audit rows, not 4.

### Verification

| Check | Expected | Actual |
| ----- | -------- | ------ |
| CLI assertion matrix | admin + leader + reconciliation | `172 passed, 0 failed` |
| Process hygiene | pure JSON stdout, empty stderr, exit `0` per case | every case clean |
| Scratch isolation | throwaway database only | `simak_probe_p35` created from `database/schema.sql` and dropped; `SHOW DATABASES LIKE 'simak%'` → only `simak_db` |
| 11 protected checksums in `simak_db` | identical to the 0.1 baseline | identical: `app_settings` `2010996451`, `attendances` `402448775`, `events` `1814920635`, `keberangkatan` `2731923509`, `landing_sections` `3603662873`, `users` `4201796024`, `payment_items` `2942867016`, `user_payment_obligations` `3542475513`, `payment_transactions` `140080092`, `exchange_rates` `4050221879`, `organization_transactions` `1101286274` |
| `finance_audit_logs` in `simak_db` | 0 rows | 0 rows |
| Temporary probes | outside the repo, then deleted | `%TEMP%/opencode/p35/` (`p35_probe.php`, `p35_run.php`, `p35_seed.sql`) deleted |
| `git status --short` | tracking docs only | `tasks.md` + `implementation-log.md`; no `.php` / `.sql` diff |

### State after this batch

- **Phase 3 is complete.** `getPaymentItems()`, `createPaymentItem()`, `updatePaymentItem()`, and `setPaymentItemActive()` are contract-verified for payload shape, copy, scope, capabilities, integer money, WIB timestamps, admin-only `401`, and audit reconciliation.
- The controller was not modified in this batch; Phase 3.1–3.4 remain the only code changes in Phase 3.
- `simak_db` is unchanged: all 11 protected checksums identical to 0.1 and `finance_audit_logs` still empty.
- The four actions are still unmounted in `api/admin.php`, so over HTTP they fall through to the legacy `404` until Phase 8.

### Open items

1. Phase 4.1–4.3 — `get_holy_land_payment_report` aggregate blocks, transaction/obligation blocks, and the no-double-count proof.
2. Phase 8 remains the first entrypoint change and stays additions-only.

---

## Phase 4.1–4.2 — Holy Land report aggregates, transaction block, and obligation block

**Date:** 2026-12-12
**Runtime:** PHP `8.2.12` (CLI), MariaDB `10.4.32-MariaDB`, live `simak_db` read-only; one temporary CLI probe outside the repo.
**Scope:** `controllers/AdminLeaderFinanceController.php` only. Additive: one public action plus six private read-model helpers. No `.sql` change, no schema change, no entrypoint change, no frozen controller change.

### Files touched

| File | Change |
| ---- | ------ |
| `controllers/AdminLeaderFinanceController.php` | `getHolyLandPaymentReport()` + `fetchHolyLandAggregates()`, `buildHolyLandWhere()`, `countHolyLandTransactions()`, `fetchHolyLandTransactions()`, `normalizeHolyLandTransactionRow()`, `countHolyLandObligations()`, `fetchHolyLandObligations()`, `normalizeHolyLandObligationRow()` (578 added lines, 0 removed) |
| `docs/finance-simak/admin_only/tasks.md` | 4.1 and 4.2 checked off plus the Phase 4 batch note |
| `docs/finance-simak/admin_only/implementation-log.md` | this entry, the status line, and the progress board |

### What changed

- `getHolyLandPaymentReport($data)` resolves the caller through `getFinanceContext([], $errors)` and calls `requireAdminAction($context)` before reading any payload field, so `leader.php` answers `401 Aksi ini hanya dapat diakses oleh admin.` The emitted `scope` is always `{ zone: "all", batch: "all", zoneLocked: false, batchLocked: false }`; `zone` is a data filter, not a scope lock (contract §3.1).
- Validation reuses the Phase 2 validators in D15 order: `validateZone` (scope stage, `zone harus 'all' atau salah satu dari A, B, C, D, E, F.`), `validateHolyLandStatus` (`status harus salah satu dari all, paid, partial, unpaid.`), `validatePaymentItemPagination` (`page` default 1, `perPage` default 8, 5–50), `validateObligationPagination` (`obligationPage` default 1, `obligationPerPage` default 10, 5–50), `validateSearchJamaah` / `validateSearchItem` (trimmed text ≤ 100), `validateIsoDate` + `validateDateRange` (`startDate` / `endDate` `all` or real `YYYY-MM-DD`, reversed range reports `startDate tidak boleh melebihi endDate.`). Exactly one `errors` key per `400`.
- `summary`: `totalObligation = SUM(upo.amount_idr)`, `totalPaid = SUM(verified payment_transactions.amount_idr)` via a per-obligation pre-aggregate, `totalOutstanding = max(total - paid, 0)`, `paidPercentage = round(paid / total * 100, 1)` (`0` when `totalObligation = 0`), `jamaahCount = COUNT(DISTINCT upo.user_id)`, `transactionCount = COUNT(*)` of every transaction status.
- `statusBreakdown`: `totalObligations` plus `paid` / `partial` / `unpaid` `{ count, percentage }`, computed over obligations with the same derived-status expression as `jamaahObligationStatusSql()` (D2 override first, then the verified ratio); `unpaid` is the remainder, percentages are `round(count / totalObligations * 100, 1)` and `0` when empty.
- Both card blocks are built by `fetchHolyLandAggregates()` with no filter references, so `zone`, `status`, `searchJamaah`, `searchItem`, and the date range never move them (D12 / tasks §0.E rule 10).
- `transactions`: `payment_transactions pt → user_payment_obligations o → payment_items pi → users u`, `pi.category = 'holy_land_payment'`, one row per `pt.id`, ordered `pt.paid_at DESC, pt.id DESC`. Filters: `searchJamaah` on `u.nama_lengkap`, `searchItem` on `pi.name`, `zone` on `u.zona`, `status` on the owning obligation status, and the date range on `pt.paid_at` (inclusive WIB dates, half-open bounds). Fields: `id`, `referenceNo`, `obligationId`, `paidAt`, `date`, `jamaah { userId, fullName }`, `zone`, `paymentItemId`, `paymentItemName`, `category`, `amount` (raw integer IDR credit), `currency: "IDR"`, frozen `originalCurrency` / `originalAmount` / `exchangeRate` / `exchangeRateDate` (null for IDR), `method`, `status` (owning obligation status), `paymentStatus` (D5 display status, `corrected` derived from a `correct` audit row via an `EXISTS` subquery), `notes`, `recordedBy`.
- `obligations`: `user_payment_obligations o → payment_items pi → users u` with the same verified pre-aggregate, inactive items included (BR-09), ordered `u.nama_lengkap ASC, o.id ASC`. Filters: `searchJamaah`, `searchItem`, `zone`, `status`; dates are intentionally not applied. Fields: `obligationId`, `jamaah { userId, fullName }`, `zone`, `batch` (`keberangkatan.kloter`, D2 precedence `status_jamaah = 'aktif'` first then `id DESC`), `paymentItemId`, `paymentItemName`, `amount`, `paidAmount` (verified only), `remainingAmount = max(amount - paid, 0)`, `status`, `dueDate`, `lastPaymentAt`.
- Pagination is independent: `pagination { page, perPage, total, totalPages }` counts filtered transactions, `obligationPagination` counts filtered obligations, `totalPages = ceil(total / perPage)` and `0` when the total is `0`; a page past the end returns `[]` with unchanged totals.

### Contract checks

| Rule | Expected | Actual |
| ---- | -------- | ------ |
| Envelope | `200` with `status`, `message: "Laporan Holy Land Payment berhasil diambil."`, `data` + `capabilities` + `scope` | matches |
| Guard | leader session → `401 Aksi ini hanya dapat diakses oleh admin.`, no `data`, no `errors` | matches |
| §13 copy | one key per `400`, verbatim Indonesian | `searchJamaah`, `searchItem`, `zone`, `status`, `startDate`, `endDate`, `page`, `perPage`, `obligationPage`, `obligationPerPage` all matched; reversed range reported on `startDate` |
| Summary/breakdown scope | unchanged by every filter | identical block across `zone: "B"`, `status: "paid"`, `searchJamaah: "zzz"`, and a March-only date range |
| Table scope | dates only on transactions | `startDate: "2025-03-01"` / `endDate: "2025-03-31"` → 2 transactions, 2 obligations (unchanged) |
| Money types | raw integer IDR, `+07:00` timestamps, `YYYY-MM-DD` dates, empty scalars `null` | matches (`amount 19500000`, `2025-03-15T14:22:00+07:00`) |

### Verification

| Check | Expected | Actual |
| ----- | -------- | ------ |
| `php -l controllers/AdminLeaderFinanceController.php` | no syntax error | `No syntax errors detected` |
| Baseline call | contract §9.1 shape | `summary { totalObligation 35000000, totalPaid 27000000, totalOutstanding 8000000, paidPercentage 77.1, jamaahCount 1, transactionCount 4 }`; `statusBreakdown { totalObligations 2, paid 0/0, partial 2/100, unpaid 0/0 }`; 4 transactions, 2 obligations |
| Rejected row excluded from money | `id 23` (2000000, `rejected`) not in `totalPaid` | `totalPaid` = 19500000 + 2500000 + 5000000 = 27000000; row present with `paymentStatus: "cancelled"` |
| One row per transaction | returned rows equal `COUNT(DISTINCT pt.id)` | 4 rows for 4 distinct ids; obligations 2 for 2 distinct obligations |
| Filters | tables move, cards do not | `searchItem: "akomodasi"` → 2 transactions / 1 obligation; `status: "partial"` → 4 / 2; `zone: "B"` → 0 / 0 with `totalPages 0` |
| Pagination | independent, `0` on empty | `page 2 perPage 5` / `obligationPage 2 obligationPerPage 5` → both pages past the end, `totalPages 1`, `[]` |
| Error matrix | one `400` key each | 11/11 cases matched the §13 copy; no `400` carried `data` or two keys |
| Leader matrix | `401` only | `Aksi ini hanya dapat diakses oleh admin.` |
| 11 protected checksums in `simak_db` | identical to the 0.1 baseline | identical: `app_settings 2010996451`, `attendances 402448775`, `events 1814920635`, `keberangkatan 2731923509`, `landing_sections 3603662873`, `users 4201796024`, `payment_items 2942867016`, `user_payment_obligations 3542475513`, `payment_transactions 140080092`, `exchange_rates 4050221879`, `organization_transactions 1101286274` |
| `finance_audit_logs` in `simak_db` | 0 rows | 0 rows (this batch writes nothing) |
| Temporary probe | outside the repo, then deleted | `%TEMP%/opencode/p4/probe.php` deleted |
| `git diff --numstat` | additive controller change only | `578 0 controllers/AdminLeaderFinanceController.php` |

### State after this batch

- **4.1 and 4.2 are complete; Phase 4 is not closed.** `getHolyLandPaymentReport()` is code-complete for the summary, breakdown, transaction list, and obligation list. Phase 4.3 (no-double-count proof, independent SQL reconciliation, filter-invariance with every filter toggled) is still open and needs its own evidence.
- No protected table, entrypoint, or frozen controller changed; `git status --short` lists only the controller and the two tracking docs.
- The action is still unmounted in `api/admin.php`, so over HTTP it falls through to the legacy `404` until Phase 8.

### Open items

1. Phase 4.3 — prove `COUNT(DISTINCT pt.id)` per full page, reconcile `totalPaid` / `totalOutstanding` / `paidPercentage` / `statusBreakdown` / `jamaahCount` against independent SQL, and prove the cards stay fixed while the tables move.
2. Phase 5.1–5.2 — the first shared jamaah payment mutations (IDR path, then SAR/FX).
3. Phase 8 remains the first entrypoint change and stays additions-only.

---

## Phase 4.3 — No-double-count and reconciliation proof for the Holy Land report

**Date:** 2026-12-12
**Runtime:** PHP `8.2.12` (CLI), MariaDB `10.4.32-MariaDB`, throwaway `simak_probe_p43` built from `database/schema.sql`; `simak_db` only read for checksums.
**Scope:** verification only. `controllers/AdminLeaderFinanceController.php` was **not** modified: no discrepancy was found. No `.sql` change, no schema change, no entrypoint change, no frozen controller change.

### Files touched

| File | Change |
| ---- | ------ |
| `docs/finance-simak/admin_only/tasks.md` | 4.3 checked off plus the Phase 4 closure batch note |
| `docs/finance-simak/admin_only/implementation-log.md` | this entry plus the status line |

### Fixture (throwaway database only)

`simak_probe_p43` = `database/schema.sql` + seed. 5 Holy Land obligations, 1 pilgrim-category control obligation, 9 transactions, 3 audit rows, 4 departure rows; the point of every row is a multiplication or money trap.

| Row | Shape | Trap it proves |
| --- | ----- | -------------- |
| `201` | jamaah 901 / item 101 / 8,500,000, **two verified installments** (301 `750,000`, 302 `4,250,000` SAR) | an obligation with several payments is still one obligation row and each payment is one row |
| `202` | jamaah 901 / item 102 / 3,000,000, verified 303 = 3,000,000 plus pending 304 | `pending` money is excluded from `paidAmount` but the row stays in the list and in `transactionCount` |
| `203` | jamaah 902 / item 101 / 8,500,000, only rejected 305 | `rejected` money never reaches `totalPaid`; the row is still visible as `cancelled` |
| `204` | jamaah 903 / **inactive** item 103 / 2,000,000, stored `paid` + non-blank `status_note`, verified 306 = 500,000 | D2 manual override wins the breakdown while money stays verified-only; inactive items are included (BR-09) |
| `205` | jamaah 904 / item 102 / 3,000,000, three pending rows (307, 308, 309) | unpaid obligation with transactions on both sides of a date boundary |
| `206` | jamaah 902 / item 104 `pilgrim_payment` | a non-Holy-Land category is excluded from every block |
| audit 1–3 | **two** `correct` rows on payment 301, one on 302 | an `EXISTS` can never duplicate a transaction whose audit trail repeats |

Transaction 308 is `2025-04-30 23:59:59` and 309 is `2025-05-01 00:00:00`, so the April range proves the half-open WIB bound on both sides.

### Reconciliation table

Independent figures were built two ways that share no controller helper: a PHP aggregation over raw `user_payment_obligations` + `payment_transactions` rows, and a correlated `EXISTS` SQL count (a different shape from the controller's joined pre-aggregate).

| Metric | Independent raw SQL / PHP | `data` block | Match |
| ------ | ------------------------- | ------------ | ----- |
| `summary.totalObligation` | `8,500,000 + 3,000,000 + 8,500,000 + 2,000,000 + 3,000,000 = 25,000,000` | `25000000` | yes |
| `summary.totalPaid` (verified only) | `750,000 + 4,250,000 + 3,000,000 + 500,000 = 8,500,000` | `8500000` | yes |
| `summary.totalOutstanding` | `max(25,000,000 − 8,500,000, 0) = 16,500,000` | `16500000` | yes |
| `summary.paidPercentage` | `round(8,500,000 / 25,000,000 × 100, 1) = 34.0` | `34` (JSON `34`) | yes |
| `summary.jamaahCount` | distinct `user_id` = `{901, 902, 903, 904} = 4` | `4` | yes |
| `summary.transactionCount` | all statuses = `9` | `9` | yes |
| `statusBreakdown.totalObligations` | `5` | `5` | yes |
| `statusBreakdown.paid` | `201`→partial, `202`→paid, `203`→unpaid, `204`→**paid (override)**, `205`→unpaid ⇒ `count 2`, `round(2/5×100,1)=40.0` | `{count 2, percentage 40}` | yes |
| `statusBreakdown.partial` | `count 1`, `20.0` | `{count 1, percentage 20}` | yes |
| `statusBreakdown.unpaid` | `count 2`, `40.0` | `{count 2, percentage 40}` | yes |

Per-obligation rows also reconcile: `201 → paidAmount 5,000,000 / remainingAmount 3,500,000 / partial`, `202 → 3,000,000 / paid` (pending 304 excluded), `203 → 0 / unpaid` (rejected 305 excluded), `204 → 500,000 / paid` (override), `205 → 0 / unpaid`. Counts sum to `5` and percentages to `100.0`.

### No-double-count proof set

| Check | Result |
| ----- | ------ |
| Full page `perPage 50` | `9` returned rows, `9` unique `pt.id`, identical to `SELECT pt.id … ORDER BY pt.paid_at DESC, pt.id DESC` — `COUNT(DISTINCT pt.id) = COUNT(*) = 9` |
| Per-obligation row counts | `201→2`, `202→2`, `203→1`, `204→1`, `205→3`; sum `9`; each obligation row appears once |
| Duplicate audit trail | two `correct` rows on `301` still return **one** row with `paymentStatus: "corrected"`; `302` also `corrected`; rejected `305` stays `cancelled` |
| Money once | sum of returned `amount` = `11,500,000`, equal to the raw `SUM(payment_transactions.amount_idr)` over the category |
| Filtered totals | for all 14 cases, `pagination.total = COUNT(*)` **and** `= COUNT(DISTINCT pt.id)` under the same predicate |
| Page boundary | `perPage 8` page 1 → 8 rows of `total 9`, `totalPages 2`; `perPage 5` page 2 → 4 rows |
| Empty result | both tables `[]`, `totalPages 0`, every card `0`, every percentage `0` |
| Date boundary | April range returns 308 (`04-30 23:59:59`) and excludes 309 (`05-01 00:00:00`) |

### Filter movement and card invariance

`summary` and `statusBreakdown` were byte-identical to the baseline in **all 14** cases; only the tables moved. Every cell below was also matched against the independent count.

| Case | `transactions` total / rows | `obligations` total / rows |
| ---- | --------------------------- | ------------------------- |
| full page (`perPage 50`) | 9 / 9 | 5 / 5 |
| defaults (`perPage 8`) | 9 / 8 | 5 / 5 |
| `zone: "A"` | 5 / 5 | 3 / 3 |
| `zone: "B"` | 4 / 4 | 2 / 2 |
| `status: "partial"` | 2 / 2 | 1 / 1 |
| `status: "paid"` | 3 / 3 | 2 / 2 |
| `status: "unpaid"` | 4 / 4 | 2 / 2 |
| `searchJamaah: "ahmad"` | 4 / 4 | 2 / 2 |
| `searchItem: "tenda"` | 3 / 3 | 2 / 2 |
| `2025-04-01 … 2025-04-30` | 3 / 3 | **5 / 5 (dates ignored)** |
| `startDate: "2025-05-01"` | 5 / 5 | **5 / 5 (dates ignored)** |
| zone A + status paid + April | 1 / 1 | 1 / 1 |
| `perPage 5`, `page 2` | 9 / 4 | 5 / 5 |
| `obligationPerPage 5`, `obligationPage 2` | 9 / 9 | 5 / 0 |

### Verification

| Check | Expected | Actual |
| ----- | -------- | ------ |
| CLI assertion matrix | reconciliation, multiplication, invariance, boundary, leader guard | `206 passed, 0 failed` |
| Scratch isolation | throwaway database only | `simak_probe_p43` created from `database/schema.sql` and dropped; `SHOW DATABASES LIKE 'simak%'` → only `simak_db` |
| Temporary probes | outside the repo, then deleted | `%TEMP%/opencode/p43/` (`p43_case.php`, `p43_run.php`, `p43_seed.sql`, session dir) deleted |
| `php -l controllers/AdminLeaderFinanceController.php` | no syntax error | `No syntax errors detected` |
| 11 protected checksums in `simak_db` | identical to the 0.1 baseline | identical: `app_settings 2010996451`, `attendances 402448775`, `events 1814920635`, `keberangkatan 2731923509`, `landing_sections 3603662873`, `users 4201796024`, `payment_items 2942867016`, `user_payment_obligations 3542475513`, `payment_transactions 140080092`, `exchange_rates 4050221879`, `organization_transactions 1101286274` |
| Controller diff | none required | `0` lines changed in this batch |
| `git status --short` | tracking docs only | `tasks.md` + `implementation-log.md` |

### State after this batch

- **Phase 4 is closed.** `getHolyLandPaymentReport()` is verified end to end: one row per `pt.id` under every filter, verified-only money, obligation-derived breakdown, unfiltered cards, filtered tables, and dates only on transactions.
- No code, schema, entrypoint, or protected table changed; `simak_db` and all 11 checksums are untouched.
- The action is still unmounted in `api/admin.php`, so over HTTP it falls through to the legacy `404` until Phase 8.

### Open items

1. Phase 5.1–5.2 — the first shared jamaah payment mutations (IDR path, then SAR/FX).
2. Phase 8 remains the first entrypoint change and stays additions-only.

---

## Phase 5.1 — `recordJamaahPayment()` IDR path

**Date:** 2026-12-12
**Runtime:** PHP `8.2.12` (CLI), MariaDB `10.4.32-MariaDB`, throwaway `simak_probe_p51` built from `database/schema.sql`; `simak_db` read for `CHECKSUM TABLE` only.
**Scope:** `controllers/AdminLeaderFinanceController.php` only. No schema change, no entrypoint change, no change to `controllers/ExchangeRateService.php` or any frozen controller.

### Files touched

| File | Change |
| ---- | ------ |
| `controllers/AdminLeaderFinanceController.php` | `+279 / -7`: `recordJamaahPayment()`, `buildRecordedJamaahPaymentPayload()`, `buildObligationSummaryPayload()`, `CURRENCY_IDR`/`CURRENCY_SAR`, and `fetchObligationContext()` now also returns the last verified `paid_at` |
| `docs/finance-simak/admin_only/tasks.md` | 5.1 checked off plus the Phase 5 batch note |
| `docs/finance-simak/admin_only/implementation-log.md` | this entry and the progress board |

### What changed

**`recordJamaahPayment($data)` (contract §10.1, IDR path).** Both roles own the action, so `getFinanceContext([], $errors)` resolves the session and builds the server-side scope (admin `all`, leader session zone with `zoneLocked: true`). Validation follows D15: `obligationId` + read-only existence (stage 30) → `currency` (40) → `amount` (50, integer ≥ 1; `amount` supplied for SAR answers `amount harus dikosongkan untuk pembayaran SAR.`) → `method` / `notes` / `note` (60, blank → `null`) → `paidAt` (70, `YYYY-MM-DD` defaults to `00:00:00+07:00`).

Inside `beginMutation()`, `lockObligation()` runs **before** `fetchObligationContext()`, so the remaining balance cannot be read stale. A cross-zone leader is answered after an explicit rollback (because `respond()` refuses to emit inside a transaction) and the check itself goes through `requireLeaderZoneMatch()`. Overpayment answers `400` `errors.amount` `Nominal pembayaran melebihi sisa kewajiban.` with zero writes. The insert uses `withReferenceRetry()` → `nextJamaahReferenceNo()` (`TRX-YYYYMMDD-NNNN`), stores `status = 'pending'`, `currency = 'IDR'`, all four FX columns `NULL`, and `recorded_by` = the session actor. Exactly one `create` / `jamaah_payment` audit row (jamaah zone per D13, `before_values = NULL`, §14.3 snapshot including `status: "pending"`) is written before `commitMutation()`.

The response carries `capabilities`, `scope`, `transaction` (§10.1 keys), `obligation` (§7.2, verified-only `paidAmount`, so a fresh `pending` row changes no money), and `auditId`. `fetchObligationContext()` gained `MAX(paid_at)` over `verified` rows so `lastPaymentAt` matches the money rule.

### Verification

| Check | Expected | Actual |
| ----- | -------- | ------ |
| `php -l controllers/AdminLeaderFinanceController.php` | no syntax error | `No syntax errors detected` |
| CLI assertion matrix (`simak_probe_p51`) | success, validation, auth, atomicity | `106 passed, 0 failed` |
| Writes | 4 successful writes, 4 audit rows | `TRX-20250518-0001..0003` + `TRX-20250601-0001`; actor/zone/snapshot all matched |
| Pending exclusion | `paidAmount` unchanged by a new row | `501` stayed `700,000` verified / `7,800,000` remaining / `partial` |
| Pending sibling | `lastPaymentAt` ignores `pending` | obligation `506` returned `null` while a seeded `pending` row existed |
| Manual override | stored `paid` + note survives | obligation `505` returned `paid` with `paidAmount 0` |
| Overpayment / fully paid | `400` `errors.amount` | both answered the exact copy, zero rows written |
| Guards | exact `401`/`400` copy | cross-zone, no session, wrong entrypoint, unknown obligation, missing/zero/fraction/string amount, currency, text limits, bad/missing `paidAt` |
| SAR fail-closed | `500` generic, zero writes | SAR with `amount` → `400` `errors.amount`; SAR without `amount` → generic `500`, no row/audit |
| Audit atomicity | forced audit failure rolls the payment back | trigger raised `1644`, response `500`, `payment_transactions` count unchanged |
| Scratch isolation | throwaway database only | `simak_probe_p51` created/dropped; `SHOW DATABASES LIKE 'simak%'` → only `simak_db` |
| Temporary probes | outside the repo, then deleted | `%TEMP%/opencode/p51/` (`p51_seed.sql`, `p51_case.php`, `p51_run.php`, `p51_ctx.php`) deleted |
| 11 protected checksums in `simak_db` | identical to the 0.1 baseline | identical (all 11 match); `finance_audit_logs` still `0` rows |
| Protected files | no diff | no diff on `api/*.php`, `controllers/ExchangeRateService.php`, `controllers/JamaahFinanceController.php`, `database/*.sql` |

### State after this batch

- 5.1 is complete; the IDR record path is proven end to end for both roles. SAR is deliberately unreachable until 5.2.
- The action is not mounted in `api/admin.php` / `api/leader.php` yet, so over HTTP it still falls through to the legacy `404` until Phase 8.

### Open items

1. Phase 5.2 — the SAR/FX path: `requireSarRate()`, `computeIdrFromSar()`, the frozen FX columns, and the fail-closed `errors.exchangeRate` branch.
2. Phase 5.3–5.5 — update/verify/reject and the obligation override.
3. Phase 8 remains the first entrypoint change and stays additions-only.

---

## Phase 5.2 — `recordJamaahPayment()` SAR / FX path

**Date:** 2026-12-12
**Runtime:** PHP `8.2.12` (CLI), MariaDB `10.4.32-MariaDB`, throwaway `simak_probe_p52` built from `database/schema.sql`; `simak_db` read for `CHECKSUM TABLE` only.
**Scope:** `controllers/AdminLeaderFinanceController.php` only. No schema change, no entrypoint change, no change to `controllers/ExchangeRateService.php` or any frozen controller.

### Files touched

| File | Change |
| ---- | ------ |
| `controllers/AdminLeaderFinanceController.php` | `+49 / -25`: SAR branch in `recordJamaahPayment()`, frozen FX columns on the insert, converted overpayment guard, docblock/banner refresh |
| `docs/finance-simak/admin_only/tasks.md` | 5.2 checked off plus the Phase 5.2 batch note |
| `docs/finance-simak/admin_only/implementation-log.md` | this entry and the progress board |

### What changed

**SAR validation (contract §10.1, D15).** For `currency: "SAR"`, `assertAmountOmitted()` still answers `400` `errors.amount` `amount harus dikosongkan untuk pembayaran SAR.`, then `assertSarAmount()` validates `originalAmount` as a JSON number `> 0` with at most two decimals and answers `400` `errors.originalAmount` `originalAmount harus berupa angka lebih dari 0.` Both are stage 50, so the SAR `amount` error wins when both are wrong. The snapshot is resolved with `requireSarRate()` at stage 55, after the amount fields and before text (60) and `paidAt` (70); the lookup is skipped only when an earlier stage already failed, so the first offending field always wins.

**Fail-closed rate (D6/D7).** `requireSarRate()` calls the unmodified `ExchangeRateService::getSnapshot('SAR', 'IDR')`, accepts only its validated `rate` (max 4 decimals) + `rateDate` (`YYYY-MM-DD`), and treats a malformed snapshot as missing. A `null` result collects `errors.exchangeRate` `Kurs SAR–IDR tidak tersedia. Transaksi belum dapat dicatat.` and `assertValidInput()` answers `400` before `beginMutation()`, so no `payment_transactions` row, no `finance_audit_logs` row, and no fabricated `exchange_rates` row is written. No historical back-dating is done; the newest verified row is used regardless of `paidAt`.

**Frozen credit (contract §10.1, §14.3).** Inside the transaction, after `lockObligation()` + `fetchObligationContext()`, the IDR credit is `computeIdrFromSar(originalAmount, rate)` = `(int) round(originalAmount * rate)`. A converted `amount > remainingAmount` answers `400` `errors.amount` `Nominal pembayaran melebihi sisa kewajiban.` after an explicit rollback. The insert always stores `currency = 'IDR'`, `status = 'pending'`, `amount_idr = amount`, and for SAR also `original_currency = 'SAR'`, `original_amount`, `exchange_rate`, `exchange_rate_date`; the IDR path keeps all four FX columns `NULL`. The transaction is read back and the §14.3 `create` / `jamaah_payment` snapshot (which already covers all FX keys) plus the jamaah zone commit with it. The response is unchanged in shape: `transaction` now carries the frozen FX values, `obligation` still counts `verified` rows only.

### Verification

| Check | Expected | Actual |
| ----- | -------- | ------ |
| `php -l controllers/AdminLeaderFinanceController.php` | no syntax error | `No syntax errors detected` |
| CLI assertion matrix (`simak_probe_p52`) | success, frozen FX, fail-closed, overpayment, leader, IDR regression | `146 passed, 0 failed` |
| SAR credit `869.12 × 4890` | `(int) round(...)` = `4249997` | payload, DB row, and audit snapshot all `4249997`; four FX fields `SAR` / `869.12` / `4890.0000` / `2026-12-10` |
| Frozen invariance | earlier row ignores a newer rate | after inserting `5100.0000` / `2026-12-11`, row 1 still `4890.0000` / `2026-12-10` / `869.12` / `4249997`; the next credit froze `5100` / `2026-12-11` |
| Missing snapshot | `400` `errors.exchangeRate`, zero writes | exact copy; `payment_transactions` and `finance_audit_logs` unchanged; `exchange_rates` stayed empty |
| D15 rate order | rate beats a later text/date error | `SAR` + 61-char `method` with no snapshot → `errors.exchangeRate`, not `errors.method` |
| Converted overpayment | `400` `errors.amount` | `300 SAR × 4890 = 1467000 > 1000000` → exact copy, zero rows |
| SAR shape guards | `amount` supplied / bad `originalAmount` rejected | five cases answered the exact `amount` / `originalAmount` copy, zero rows |
| Leader SAR | session zone wins, cross-zone `401` | zone `F` credit audited with actor `296`; zone `A` target → `401` `Anda tidak memiliki akses ke data di luar zona Anda.`, zero rows |
| IDR regression | all four FX columns `NULL` | payload and DB row null; `TRX-` reference and `pending` status unchanged |
| Writes and audits | 1:1 | 4 successful writes, 4 `create` / `jamaah_payment` audit rows (`before_values = NULL`, actor/zone/reference matched) |
| Scratch isolation | throwaway database only | `simak_probe_p52` created/dropped; `SHOW DATABASES LIKE 'simak%'` → only `simak_db` |
| Temporary probes | outside the repo, then deleted | `%TEMP%/opencode/p52/` (`p52_case.php`, `p52_run.php`, session dir) deleted |
| 11 protected checksums in `simak_db` | identical to the 0.1 baseline | identical (all 11 match); `finance_audit_logs` still `0` rows |
| Protected files | no diff | no diff on `api/*.php`, `controllers/ExchangeRateService.php`, `controllers/JamaahFinanceController.php`, `database/*.sql` |

### State after this batch

- 5.2 is complete; `recordJamaahPayment()` serves both currencies with a frozen FX snapshot and a proven fail-closed path.
- The IDR path is behaviourally unchanged and still returns FX fields as `null`.
- The action is not mounted in `api/admin.php` / `api/leader.php` yet, so over HTTP it still falls through to the legacy `404` until Phase 8.

### Open items

1. Phase 5.3 — `update_jamaah_payment`: rejected-row guard, frozen rate reuse, `IDR → SAR` / `SAR → IDR` transitions, and the `correct` audit row.
2. Phase 5.4–5.5 — verify/reject and the obligation override.
3. Phase 8 remains the first entrypoint change and stays additions-only.

---

## Phase 5.3 — `updateJamaahPayment()` correction

**Date:** 2026-12-12
**Runtime:** PHP `8.2.12` (CLI), MariaDB `10.4.32-MariaDB`, throwaway `simak_probe_p53` built from `database/schema.sql`; `simak_db` read for `CHECKSUM TABLE` only.
**Scope:** `controllers/AdminLeaderFinanceController.php` only. No schema change, no entrypoint change, no change to `controllers/ExchangeRateService.php` or any frozen controller.

### Files touched

| File | Change |
| ---- | ------ |
| `controllers/AdminLeaderFinanceController.php` | `+333 / -7`: `updateJamaahPayment()`, `resolveStoredPaymentCurrency()`, the fuller existence projection used by corrections, and a `$hasCorrection` parameter on the shared payment payload builder |
| `docs/finance-simak/admin_only/tasks.md` | 5.3 checked off plus the Phase 5.3 batch note |
| `docs/finance-simak/admin_only/implementation-log.md` | this entry and the progress board |

### What changed

**Caller and target (contract §2, §10.2).** `getFinanceContext()` is the first call, so the role and zone come from the session only. `transactionId` is validated and looked up before any enum or amount (`400` `errors.transactionId` `transactionId harus bilangan bulat positif.` / `Transaksi tidak ditemukan.`), and the rejected guard runs both on the read and again on the `FOR UPDATE` row. Field order follows D15: target → currency → `amount`/`originalAmount` → rate (55) → text (60) → `paidAt` (70).

**Currency transitions (§10.2).** `resolveStoredPaymentCurrency()` reads the frozen `original_currency` first, because a SAR payment stores its IDR credit under `currency = 'IDR'`. `SAR → SAR` never calls `ExchangeRateService`: it reuses the locked `exchange_rate` / `exchange_rate_date`, recomputes `amount = computeIdrFromSar(...)`, and answers `errors.exchangeRate` if a legacy row has no frozen rate. `IDR → SAR` resolves a fresh snapshot through `requireSarRate()` before any write and fails closed to `400` `errors.exchangeRate`; `SAR → IDR` requires `amount` and writes all four FX columns as `NULL`. `IDR → IDR` keeps the stored credit when `amount` is omitted. `method` / `notes` keep their stored value when the key is absent and clear when explicitly blank.

**Balance and status (§0.E).** The overpayment ceiling is `obligation.amount - (paidAmount - own credit when verified)`, so correcting a verified row is measured against the other rows only. `payment_transactions.status` is never rewritten: a verified row stays money-effective and the response plus the after-snapshot emit `corrected` (D5). The obligation status is re-derived with `normalizeObligationStatus()`, so a `paid` + `status_note` override wins and `status_note` is untouched; only a changed derived status is written.

**Audit (§14.2/§14.3).** One `correct` / `jamaah_payment` row commits with the source write. `before_values` is the auto-detected pre-edit snapshot (an earlier correction keeps `corrected`), `after_values` is the post-edit snapshot with `hasCorrection = true`, `zone` is the jamaah's current zone, `reference_no` is the stored `TRX-` value, and `note` is the required request reason.

### Verification

| Check | Expected | Actual |
| ----- | -------- | ------ |
| `php -l controllers/AdminLeaderFinanceController.php` | no syntax error | `No syntax errors detected` |
| CLI assertion matrix (`simak_probe_p53`) | corrections, FX transitions, guards, audit | `218 passed, 0 failed` |
| `IDR → IDR` pending correction | amount/method/paidAt updated, notes kept | `pending`, FX `NULL`, audit `changedKeys` `amount`, `method`, `paidAt` |
| `SAR → SAR` | frozen `4890` / `2026-12-10`, amount `4401000` | unchanged after a later `5200` / `2026-12-12` row; after-snapshot `corrected` |
| `IDR → SAR` | fresh `4890`, credit `2445000` | four FX fields stored, source `pending`, `changedKeys` carries all FX keys |
| Missing snapshot | `400` `errors.exchangeRate`, zero writes | exact copy, row unchanged, `0` audit rows |
| `SAR → IDR` | amount required, FX cleared | four FX columns `NULL`, obligation `paidAmount` `4000000` |
| Rejected row | `400` `Transaksi yang ditolak tidak dapat diubah.` | exact copy, row unchanged, `0` audit rows |
| Manual override | status stays `paid`, note kept | `paidAmount` `1200000`, `remainingAmount` `3800000`, `status_note` unchanged |
| Overpayment ceiling | own verified credit excluded | `5000000` accepted, `6500000` → exact `errors.amount`, row/audit unchanged |
| D15 matrix (14 cases) | one `errors` key, exact copy | all 14 exact; no write, no audit |
| Leader zone | cross-zone `401`, own zone audited `F` | exact `401` message; `J2` actor `296`/`leader`, zone `F` |
| Admin cross-zone | allowed | zone-F row corrected with audit zone `F`, `scope.zone` `all` |
| Writes and audits | 1:1 | every successful case left exactly one `correct` row |
| Scratch isolation | throwaway database only | `simak_probe_p53` created/dropped; `SHOW DATABASES LIKE 'simak%'` → only `simak_db` |
| Temporary probes | outside the repo, then deleted | `%TEMP%/opencode/p53/` deleted |
| 11 protected checksums in `simak_db` | identical to the 0.1 baseline | identical (all 11 match); `finance_audit_logs` still `0` rows |
| Protected files | no diff | `git status` shows only the controller plus the two docs |

### State after this batch

- 5.3 is complete; `updateJamaahPayment()` serves both roles with all three currency transitions and the `correct` audit trail.
- `recordJamaahPayment()` behaviour is unchanged (the payload builder's new parameter defaults to `false`).
- The action is not mounted in `api/admin.php` / `api/leader.php` yet, so over HTTP it still falls through to the legacy `404` until Phase 8.

### Open items

1. Phase 5.4 — `verify_jamaah_payment` / `reject_jamaah_payment` with the idempotency matrix.
2. Phase 5.5 — `override_obligation_status`.
3. Phase 8 remains the first entrypoint change and stays additions-only.

---

## Phase 5.4–5.5 — `verifyJamaahPayment()` / `rejectJamaahPayment()` / `overrideObligationStatus()`

**Date:** 2026-12-13
**Runtime:** PHP `8.2.12` (CLI), MariaDB `10.4.32-MariaDB`, throwaway `simak_probe_p54` built from `database/schema.sql`; `simak_db` read for `CHECKSUM TABLE` only.
**Scope:** `controllers/AdminLeaderFinanceController.php` only. No schema change, no entrypoint change, no change to `controllers/ExchangeRateService.php` or any frozen controller. Phase 5 is now complete.

### Files touched

| File | Change |
| ---- | ------ |
| `controllers/AdminLeaderFinanceController.php` | `+571 / -40`: the three new actions, the shared `fetchJamaahPaymentRow()` / `syncObligationStatus()` helpers, the `normalizeObligationStatus()` override rule, the file header, and `recordJamaahPayment()` / `updateJamaahPayment()` reusing the new row reader |
| `docs/finance-simak/admin_only/tasks.md` | 5.4 and 5.5 checked off plus the closing Phase 5 batch note |
| `docs/finance-simak/admin_only/implementation-log.md` | this entry and the progress board |

### What changed

**Caller and target (contract §2, §10.3–§10.5).** All three actions start with `getFinanceContext()`, so role and zone come from the session only, and all three enforce `requireLeaderZoneMatch()` on the owning jamaah's `users.zona` after the row lock, answering `401` `Anda tidak memiliki akses ke data di luar zona Anda.` Both verify and reject lock the payment (`lockJamaahPayment()`) and then its obligation (`lockObligation()`) before any balance math. D15 order holds: target id + existence → enum → text.

**Verify (§10.3).** `pending → verified` is the only money gate. A `rejected` row answers `400` `errors.transactionId` `Transaksi yang ditolak tidak dapat diverifikasi.` on the read and again on the locked row. The source write touches `status` only, then `syncObligationStatus()` re-reads the obligation context (so `paidAmount` sums `verified` rows) and writes a changed derived status: `partial` when the credit is below the amount, `paid` at or above it, unless a manual override is active. One `verify` / `jamaah_payment` audit row commits with the write: jamaah zone, stored `TRX-` reference, `before_values.status: "pending"`, `after_values.status: "posted"`, and the optional request `note`. Re-verifying is D4: no new row, the latest `verify` audit id is reused, and a legacy `verified` row without an audit row seeds exactly one.

**Reject (§10.4).** Allowed from `pending` or `verified`; the row is never deleted and reads emit `cancelled`. The forced `note` (trimmed 1–255) is stored on the audit row; a blank one answers `note wajib diisi untuk aksi ini.` and an over-long one `note maksimal 255 karakter.` The obligation is recomputed from the remaining `verified` rows, so rejecting a verified payment drops `paidAmount` and can return the obligation to `unpaid`. One `reject` row snapshots the previous canonical status (auto-detected, so an earlier correction stays `corrected`) and `cancelled` afterwards. Re-rejecting is D4-idempotent.

**Override (§10.5).** `status` (`paid` / `partial` / `unpaid`) plus a trimmed 1–255 `statusNote` are validated, then only `user_payment_obligations.status` and `status_note` are written. `amount_idr` and every `payment_transactions` row stay frozen, so `status: "paid"` may coexist with `remainingAmount > 0` by design. The audit row is `manual_override` / `jamaah_obligation` with `OPB-<created year>-%04d`, the jamaah zone, `note = statusNote`, and `{ status, statusNote }` before/after snapshots.

**Override precedence (§0.E rule 3).** `normalizeObligationStatus()` now returns the stored status whenever `status_note` is non-blank, instead of only for a stored `paid`. A later verify/reject recalculation therefore cannot silently replace an overridden status; a new override is the only way to change it. Existing callers keep the same result for every obligation without a note.

### Verification

| Check | Expected | Actual |
| ----- | -------- | ------ |
| `php -l controllers/AdminLeaderFinanceController.php` | no syntax error | `No syntax errors detected` |
| CLI assertion matrix (`simak_probe_p54`) | transitions, idempotency, override, zone, checksums | `162 passed, 0 failed` |
| Verify pending | `verified`, `partial` at `400000/1000000` | `paidAmount` `400000`, `remainingAmount` `600000`, one `verify` audit |
| Verify completes | obligation promoted | `paidAmount` `1000000`, `remainingAmount` `0`, status `paid` |
| verify/verify | one audit row total | `1` row, same `auditId` on the repeat |
| Legacy verified no-op | seeds one row, then stable | `1` row after two calls, same `auditId` |
| Verify rejected | `400` exact copy | `Transaksi yang ditolak tidak dapat diverifikasi.`, row and audits unchanged |
| Reject verified | money leaves the total | `paidAmount` `0`, status `unpaid`, row kept as `rejected`, before `posted` / after `cancelled` |
| Reject pending | obligation untouched | status `unpaid`, `paidAmount` `0`, before `pending` |
| reject/reject | one audit row total | `1` row, same `auditId` |
| Override `paid` | `paid` with `remainingAmount > 0` | status `paid`, `remainingAmount` `1000000`, `amount_idr` `1000000` |
| Override immutability | no FX or amount write | `payment_transactions` `CHECKSUM TABLE` identical before/after |
| Override persistence | recalculation keeps the override | later verify left status `paid` with `paidAmount` `100000` |
| Second override | note replaced, no clearing | status `partial`, new note, `2` audit rows, before `paid` |
| Override audit | `OPB-2026-0506`, zone `F`, note = `statusNote` | exact, `{ status, statusNote }` snapshots |
| D15 matrix (14 cases) | one `errors` key, exact copy | all exact; zero audits, zero writes |
| Leader cross-zone | verify/reject/override → `401` exact | exact message, no `data`, zero writes |
| Leader own zone | allowed and audited | `scope.zone` `F` locked, actor `296` / `leader`, zone `F` |
| Audit totals | one row per mutation | `5` verify, `3` reject, `3` manual_override, no other type |
| Reject deletes nothing | 10 payment rows kept | `10` rows, `4` rejected kept in history |
| Scratch isolation | throwaway database only | `simak_probe_p54` created/dropped; `SHOW DATABASES LIKE 'simak%'` → only `simak_db` |
| Temporary probes | outside the repo, then deleted | `%TEMP%/opencode/p54/` deleted |
| 11 protected checksums in `simak_db` | identical to the 0.1 baseline | identical (all 11 match); `finance_audit_logs` still `0` rows |
| Protected files | no diff | `git status` shows only the controller plus the two docs |

### State after this batch

- Phase 5 is complete: record (IDR + SAR), correct, verify, reject, and the obligation override all live in `AdminLeaderFinanceController`.
- `recordJamaahPayment()` and `updateJamaahPayment()` behaviour is unchanged apart from reading their row back through the shared `fetchJamaahPaymentRow()`.
- The actions are not mounted in `api/admin.php` / `api/leader.php` yet, so over HTTP they still fall through to the legacy `404` until Phase 8.

### Open items

1. Phase 6 — the shared organization cash mutations (`record` / `update` / `void`).
2. Phase 8 remains the first entrypoint change and stays additions-only.

---

## Phase 6.1 — `recordOrganizationTransaction()`

**Date:** 2026-12-13
**Runtime:** PHP `8.2.12` (CLI), MariaDB `10.4.32-MariaDB`; throwaway `simak_probe_p61` built from `database/schema.sql`, dropped after the probe; `simak_db` read for `CHECKSUM TABLE` only.
**Scope:** `controllers/AdminLeaderFinanceController.php` only. No schema change, no entrypoint change, no change to `controllers/ExchangeRateService.php` or any frozen controller. 6.2 and 6.3 remain untouched.

### What changed

- `recordOrganizationTransaction($data)` follows the Phase 5 action shape: `getFinanceContext($data, $errors)`, then `resolveOrganizationWriteZone()` (D9), then the existing Phase 2.6 validators in D15 stage order (`type` → `amount` → `description` / `party` / `notes` → `relatedUserId` → `occurredAt`). A leader's body `zone` is never read; an admin without a concrete `A`–`F` zone answers `errors.zone` with the contract §13 copy.
- `relatedUserId` is only accepted when `assertRelatedJamaahExists()` finds a `role = 'user'` row in the resolved write zone; an unknown id, a non-jamaah account, or a cross-zone jamaah all answer `400` `errors.relatedUserId` `Jamaah tidak ditemukan.`
- One transaction owns the write: `nextOrganizationReferenceNo($occurredAt)` generates `ORG-YYYYMMDD-NNNN`, the row is inserted as `posted` with `recorded_by` = session actor, then one `create` / `organization_transaction` audit row commits with it — transaction zone, `ORG-` reference, `before_values` `NULL`, and the §14.3 snapshot key order.
- `direction` is derived in `normalizeOrganizationRow()` (`income → in`, `expense → out`); the response adds `relatedJamaah` through the new shared `fetchOrganizationTransactionRow()` join used by both the payload and the snapshot.

### Verification

| Check | Result |
| ----- | ------ |
| `php -l controllers/AdminLeaderFinanceController.php` | `No syntax errors detected` |
| CLI assertion matrix (`simak_probe_p61`) | `275 passed, 0 failed` |
| Admin income / expense | `200`, `ORG-20261204-0001` / `-0002`, `in` / `out`, `posted`, recordedBy resolved |
| Leader session lock | body `zone: "A"` ignored, row and `scope.zone` stay `F`, `zoneLocked: true` |
| Leader same-zone jamaah | `200` with `relatedJamaah` `{ userId: 13, fullName: "Jamaah Zona F" }` |
| `relatedUserId` rejects | non-jamaah, unknown id, cross-zone (leader and admin) → `400` `Jamaah tidak ditemukan.`, zero writes |
| ORG sequence | per-day `0001 → 0004` across four rows |
| ISO-8601 offset | `2026-12-06T01:30:00+09:00` stored `2026-12-05 23:30`, emitted `+07:00` |
| D15 matrix (15 cases) | one `errors` key, verbatim §13 copy, no row and no audit row |
| Audit integrity | `6` rows, all `create`, `before_values` all `NULL`, snapshot keys exactly §14.3, zone = row zone |
| Domain isolation | pilgrim tables still empty; organization income `6734000`, expense `755000`, balance `5979000` |
| Protected tables in throwaway DB | checksums unchanged before/after |
| 11 baseline checksums in `simak_db` | all 11 match the 0.1 baseline |
| Scratch hygiene | `simak_probe_p61` dropped, probe scripts deleted, `SHOW DATABASES LIKE 'simak%'` → only `simak_db` |

### State after this batch

- `recordOrganizationTransaction()` is complete and not mounted yet, so over HTTP it still falls through to the legacy `404` until Phase 8.
- `fetchOrganizationTransactionRow()` is the shared read-back for the remaining organization actions.

### Open items

1. Phase 6.2 — `update_organization_transaction` (correction, `void` immutability, zone move for admin).
2. Phase 6.3 — `void_organization_transaction` (idempotent `void`, zero deletion).
3. Phase 8 remains the first entrypoint change and stays additions-only.

---

## Phase 6.2 — `updateOrganizationTransaction()`

**Date:** 2026-12-13
**Runtime:** PHP `8.2.12` (CLI), MariaDB `10.4.32-MariaDB`; throwaway `simak_probe_p62` built from `database/schema.sql`, dropped after the probe; `simak_db` read for `CHECKSUM TABLE` only.
**Scope:** `controllers/AdminLeaderFinanceController.php` only. No schema change, no entrypoint change, no change to `controllers/ExchangeRateService.php`, `controllers/JamaahFinanceController.php`, or any frozen controller. 6.3 remains untouched.

### What changed

- `updateOrganizationTransaction($data)` resolves the caller with `getFinanceContext([], $errors)`, so a body `zone` never enters the scope: a Leader's row and audit zone stay the session zone (`zoneLocked: true`) while an Admin may move a row across `A`–`F` through `resolveOrganizationWriteZone()` with the stored zone as fallback.
- Target guard runs twice: `assertOrganizationTransactionExists()` (`Transaksi tidak ditemukan.`) and `assertOrganizationTransactionEditable()` (`Transaksi yang dibatalkan tidak dapat diubah.`) before validation, then again on the row returned by `lockOrganizationTransaction()` inside `beginMutation()`. A Leader cross-zone row answers `401` only after the lock, so no write and no audit row exists at that point.
- Every §10.7 field is optional and merged with the stored row (`type`, `amount`, `description`, `party`, `relatedUserId`, `occurredAt`, `notes`); `note` is forced. `relatedUserId` distinguishes an absent key (keep) from `null` (clear) and is re-validated as a `role = 'user'` row inside the post-edit zone, so a zone move with a now-foreign jamaah answers `Jamaah tidak menemukan`-style `400` `Jamaah tidak ditemukan.`.
- The `UPDATE` writes only the eight mutable columns: `reference_no` and `status` are never in the statement, so a corrected row keeps `ORG-YYYYMMDD-NNNN` and stays `posted` and therefore balance-effective.
- One `correct` / `organization_transaction` audit row commits with the update: original `ORG-` reference, post-edit transaction zone, `before_values` from the locked row (auto-detecting an earlier correction), `after_values` with `status: "corrected"`, and the request `note`.
- `normalizeOrganizationRow()` gained an optional `$hasCorrection` flag: an explicit `true` shapes the mutation payload and `null` derives the badge from `finance_audit_logs` (D5), so list/ledger reads now emit `corrected` for a corrected row without ever rewriting the source enum.

### Verification

| Check | Result |
| ----- | ------ |
| `php -l controllers/AdminLeaderFinanceController.php` | `No syntax errors detected` |
| CLI assertion matrix (`simak_probe_p62`) | `67 passed, 0 failed` |
| Admin correction | `200`, amount `500000 → 750000`, `description` changed, `referenceNo` `ORG-20261204-0024`, `status: "corrected"`, `direction: "in"`, `relatedJamaah` kept |
| Admin zone move | `200`, row moved `B → C`, `relatedUserId: null` cleared the link, reference unchanged, still `corrected` |
| Leader own-zone edit | `200`, body `zone: "A"` ignored, row and `scope.zone` stay `F`, `zoneLocked: true`, `amount`/`party` corrected |
| Leader cross-zone | `401` `Anda tidak memiliki akses ke data di luar zona Anda.`, no audit row, no row change |
| `void` row | `400` `errors.transactionId` `Transaksi yang dibatalkan tidak dapat diubah.`, row `100000`/`void` untouched |
| Persistence | `reference_no` and raw `status = 'posted'` unchanged for both corrected rows |
| Audit integrity | `3` `correct` rows, `ORG-` references, zones `B` / `C` / `F`, §14.3 snapshot keys in order, `afterValues.status` `corrected`, `beforeValues.status` `posted` → `corrected` → `posted` |
| `changedKeys` (D14) | `[amount, description, status]`, `[relatedUserId, zone]`, `[amount, party, status]` |
| Later reads (D5) | `get_organization_finance` emits `corrected` for both corrected rows, `cancelled` for the void row, summary income `750000` / expense `250000` / balance `500000` |
| D15 matrix (13 cases) | one `errors` key, verbatim §13 copy, no row and no audit row written |
| Protected tables in throwaway DB | 10 non-target checksums byte-identical; `organization_transactions` changed only by the corrections |
| 11 baseline checksums in `simak_db` | all 11 match the 0.1 baseline; `finance_audit_logs` still `0` rows |
| Scratch hygiene | `simak_probe_p62` dropped, probe scripts deleted, `SHOW DATABASES LIKE 'simak%'` → only `simak_db` |

### State after this batch

- `updateOrganizationTransaction()` is complete and not mounted yet, so over HTTP it still falls through to the legacy `404` until Phase 8.
- `normalizeOrganizationRow()` now owns the D5 `corrected` badge for every organization read path.

### Open items

1. Phase 6.3 — `void_organization_transaction` (idempotent `void`, zero deletion).
2. Phase 8 remains the first entrypoint change and stays additions-only.

---

## Phase 6.3 — `voidOrganizationTransaction()`

**Date:** 2026-12-13
**Runtime:** PHP `8.2.12` (CLI), MariaDB `10.4.32-MariaDB`; throwaway `simak_probe_p63` built from `database/schema.sql`, dropped after the probe; `simak_db` read for `CHECKSUM TABLE` only.
**Scope:** `controllers/AdminLeaderFinanceController.php` only. No schema change, no entrypoint change, no change to `controllers/ExchangeRateService.php`, `controllers/JamaahFinanceController.php`, or any frozen controller.

### What changed

- `voidOrganizationTransaction($data)` resolves the caller with `getFinanceContext([], $errors)`, validates `transactionId` (existence → `Transaksi tidak ditemukan.`) and the forced `note` in D15 order, then locks the row through `lockOrganizationTransaction()` inside `beginMutation()`.
- A Leader may only void a row in the session zone (`401` `Anda tidak memiliki akses ke data di luar zona Anda.` after the lock, before any write); a voided row is not an error target, so the `void` immutability guard of 6.2 is deliberately not reused.
- The write is `UPDATE organization_transactions SET status = 'void'` only: `reference_no`, `recorded_by`, and every money/description column stay untouched and nothing is ever deleted.
- One `void` / `organization_transaction` audit row commits with it: original `ORG-` reference, row zone, `before_values` with the previous canonical status (auto-detected `corrected` when a `correct` trail exists, otherwise `posted`), `after_values` with `status: "cancelled"`, and the request `note`.
- D4 idempotency: an already `void` row writes nothing and returns the latest existing `void` audit id through `findExistingAuditId()`; a legacy `void` row without any `void` audit row seeds exactly one (`before` = `after` = the canonical snapshot), so `auditId` is never fabricated.

### Verification

| Check | Result |
| ----- | ------ |
| `php -l controllers/AdminLeaderFinanceController.php` | `No syntax errors detected` |
| CLI assertion matrix (`simak_probe_p63`) | `47 passed, 0 failed` |
| Admin void | `200`, `status: "cancelled"`, `direction: "in"`, `ORG-20261207-0031`, `relatedJamaah` kept, row stored `void` with `amount_idr` intact |
| Leader own-zone void | `200`, body `zone: "B"` ignored, row and audit zone stay `F`, `scope.zoneLocked: true` |
| Leader cross-zone | `401` `Anda tidak memiliki akses ke data di luar zona Anda.`, target still `posted`, zero audit rows |
| Repeat void | `200`, same `auditId`, exactly one `void` audit row, original note preserved |
| Legacy `void` row | one seeded audit row (`before`/`after` both `cancelled`), repeat reuses that id |
| Corrected row void | `beforeValues.status` `corrected` → `afterValues.status` `cancelled`, the `correct` row survives |
| Audit integrity | §14.3 key order, `ORG-` reference, row zone, actor snapshot, `occurredAt` `+07:00`, note verbatim |
| Zero deletion | `organization_transactions` 5 → 5 rows, audit log append-only (`+4`), corrected/voided money columns unchanged |
| Totals | `get_organization_finance` income `111000` / expense `0`; `get_zone_finance_summary` same (`zone A` `111000`, `zone B` `0`, `zone F` `0`); `get_finance_overview` same |
| History | all 5 rows still listed, 4 emit `cancelled`, ledger keeps the voided lines |
| D15 matrix (5 cases) | one `errors` key, verbatim §13 copy, no row and no audit row written |
| Protected tables in throwaway DB | 10 non-target checksums byte-identical; `organization_transactions` changed only by the voids |
| 11 baseline checksums in `simak_db` | all 11 match the 0.1 baseline; `finance_audit_logs` still `0` rows |
| Scratch hygiene | `simak_probe_p63` dropped, probe scripts deleted, `SHOW DATABASES LIKE 'simak%'` → only `simak_db` |

### State after this batch

- Phase 6 is complete: all three organization mutations exist in the controller and none is mounted yet, so over HTTP they still fall through to the legacy `404` until Phase 8.
- `normalizeOrganizationRow()` is the single D5 status authority for every organization read path.

### Open items

1. Phase 7 — the shared audit log read endpoint.
2. Phase 8 remains the first entrypoint change and stays additions-only.

---

## Phase 7.1–7.2 — `getFinanceAuditLogs()`

**Date:** 2026-12-13
**Runtime:** PHP `8.2.12` (CLI), MariaDB `10.4.32-MariaDB`; throwaway `simak_probe_p71` built from `database/schema.sql`, dropped after the probe; `simak_db` read for `CHECKSUM TABLE` only.
**Scope:** `controllers/AdminLeaderFinanceController.php` only. No schema change, no entrypoint change, no change to `controllers/ExchangeRateService.php`, `controllers/JamaahFinanceController.php`, or any frozen controller. The 7.3 verification matrix was not run.

### What changed

- `getFinanceAuditLogs($data)` resolves the caller with `getFinanceContext($this->withoutBatchFilter($data), $errors, self::SCOPE_ZONE_AUDIT)`, so `batch` is not an audit filter and the `zone` value is validated by the one role-aware helper (`all` / `global` / A–F for an admin; `all` or the session zone for a leader).
- `buildScope()` now also runs `validateAuditZoneForRole(ROLE_LEADER, $zone, …)` in `SCOPE_ZONE_AUDIT` mode, so a leader body `zone: "global"` (or any foreign zone) answers `400` `zone harus 'all' atau zona Anda sendiri.` while `scope.zone` stays locked to the session zone. The standard scope path is byte-identical.
- `buildAuditLogWhere()` owns the SQL predicate: a leader is always `fal.zone = :auditZone`, an admin may narrow to `global` (`fal.zone IS NULL`) or one zone, and the enum filters, the half-open WIB date range (`>= start 00:00`, `< end+1 day`) and the literal search all run before `LIMIT`. Search compares `LOWER()` actor name / `reference_no` / `CAST(entity_id AS CHAR)` plus the §6.2 entity types whose Indonesian label matches, with `ESCAPE '\'` so `%`, `_`, and `\` stay literal.
- `fetchAuditLogSummary()` counts the filtered set (`totalActivities`, `todayActivities` via `CURDATE()` under the WIB session, `changeActivities` over `update|correct|verify|reject|manual_override`, `entityTypeCount` as `COUNT(DISTINCT)`), and `fetchAuditLogPage()` returns `created_at DESC, id DESC` rows through `normalizeAuditLogRow()`.
- Row shaping matches contract §7.5 exactly: ISO `+07:00` `occurredAt`, WIB `date`, `actor {userId, fullName, role}`, §6.1/§6.2 label maps, `zone` `null` for Global, `zoneLabel` `Global` / `Zona X`, decoded `beforeValues`/`afterValues`, `changedKeys` derived per D14 in §14.3 canonical key order (`[]` on create), and `note`. `filterOptions` is server-scoped: `global` + A–F for an admin, one zone for a leader, with the four entity and nine action enums.

### Verification

| Check | Result |
| ----- | ------ |
| `php -l controllers/AdminLeaderFinanceController.php` | `No syntax errors detected` |
| CLI assertion matrix (`simak_probe_p71`) | `52 passed, 0 failed` |
| Admin visibility | `8/8` rows: zones `A`, `B`, `F` and three Global (`zone: null`, `zoneLabel: "Global"`) |
| Leader visibility | `2` rows, both `zone: "F"`, zero Global, `filterOptions.zones: ["F"]`; `zone: "all"` accepted, `zone: "global"` / `"B"` → `400` leader copy |
| Shape | §7.5 key order, `actor` resolved through `users`, `+07:00` / `YYYY-MM-DD`, labels `Pembatalan Transaksi` / `Kas Organisasi` / `Kewajiban Jamaah` |
| `changedKeys` (D14) | `[]` on create, `["amount"]` on an item update, `["amount","description","status"]` on a correction, `["status","statusNote"]` on an override |
| Summary | `totalActivities 8`, `todayActivities 3`, `changeActivities 5`, `entityTypeCount 4` |
| Filters | `entityType` 3, `actionType` 1, actor search 6, entity-label search 3, reference search 2, `entity_id` 1, today range 3, yesterday range 5 |
| Literal search | `%` → 0 and `Ahmad_Fauzi` → 0, so neither wildcard is honoured |
| Pagination | `page 2 / perPage 5` → 3 rows, `totalPages 2`; page past end → `items: []`; empty filter → `totalPages 0` |
| D15 matrix (10 cases) | one `errors` key, verbatim §13 copy; an invalid `zone` outranks an invalid `entityType` |
| Read-only | audit row count unchanged (`8`), no stored value rewritten |
| 11 baseline checksums in `simak_db` | all 11 match the 0.1 baseline; `finance_audit_logs` still `0` rows |
| Scratch hygiene | `simak_probe_p71` dropped, probe scripts deleted, `SHOW DATABASES LIKE 'simak%'` → only `simak_db` |

### State after this batch

- `getFinanceAuditLogs()` is complete and not mounted yet, so over HTTP it still falls through to the legacy `404` until Phase 8.
- The 7.3 visibility/summary/`beforeValues` matrix is the only Phase 7 work left.

### Open items

1. Phase 7.3 — the audit verification matrix (counts per filter, WIB `todayActivities`, `beforeValues: null` only on create).
2. Phase 8 remains the first entrypoint change and stays additions-only.

---

## Phase 7.3 — Audit verification matrix (closing Phase 7)

**Date:** 2026-12-13
**Runtime:** PHP `8.2.12` (CLI), MariaDB `10.4.32-MariaDB`; throwaway `simak_probe_p73` built from `database/schema.sql`, dropped after the probe; `simak_db` read for `CHECKSUM TABLE` and a row count only.
**Scope:** Verification only. No code change: the matrix found no discrepancy, so `controllers/AdminLeaderFinanceController.php` was not modified. No schema, entrypoint, or frozen file changed.

### Probe fixture

- 14 `finance_audit_logs` rows on `simak_probe_p73`: all 9 `action_type` values (`create`, `update`, `correct`, `manual_override`, `deactivate`, `reactivate`, `verify`, `reject`, `void`), all 4 `entity_type` values, zones `NULL` (Global) + `A`–`F`, and WIB dates today, yesterday, and 2/5/10 days ago.
- Users: admin `1` (`Ahmad Fauzi`, zone `A`), leader `2` (`Siti Leader`, zone `B`). `before_values` is `NULL` on the 3 `create` rows and a JSON object on the other 11.
- Each case ran in its own CLI process with `$_SERVER['SCRIPT_FILENAME']` set to `admin.php` / `leader.php` and a session user id; expected counts came from an independent reference filter over the raw seeded rows, not from controller code.

### Verification

| Check | Result |
| ----- | ------ |
| CLI assertion matrix (`simak_probe_p73`) | `31 passed, 0 failed` |
| Admin visibility | 14 rows; zones seen `A,B,C,D,E,F,global`; every Global row has `zone: null` and `zoneLabel: "Global"` |
| Admin `filterOptions.zones` | `["global","A","B","C","D","E","F"]` |
| Leader visibility (zone `B`) | 2 rows, both `B`, zero Global; `filterOptions.zones ["B"]` |
| Leader zone handling | `zone: "all"` and `"B"` accepted (same 2 rows); `"global"` and foreign `"A"` → `400` with exactly `errors.zone: "zone harus 'all' atau zona Anda sendiri."` |
| Summary (admin all) | `totalActivities 14`, `todayActivities 4`, `changeActivities 8`, `entityTypeCount 4` |
| Summary (leader all) | `totalActivities 2`, `todayActivities 1`, `changeActivities 1`, `entityTypeCount 2` |
| `zone` filter | `global` 3, `A` 2, `F` 1 (each with its own today/change/entity-type counts) |
| `entityType` filter | `jamaah_payment` 3 (admin), `organization_transaction` 1 (leader) |
| `actionType` filter | `create` 3, `verify` 2 (admin) |
| `search` | actor `Siti` 1, reference `REF-0007` 1 |
| Date ranges | today 4 (admin) / 1 (leader); 5-days-ago..yesterday 8; 2-days-ago..yesterday 6 |
| Combined + pagination | `zone B + actionType void` 1; `page 2 / perPage 5` 5 items with `total 14`, `totalPages 3` |
| `beforeValues` / `afterValues` | `null` only on the 3 `create` rows; the 11 other rows have both JSON objects and an array `changedKeys`; `changedKeys []` on every create |
| 11 baseline checksums in `simak_db` | all 11 match the 0.1 baseline (`app_settings 2010996451`, `attendances 402448775`, `events 1814920635`, `keberangkatan 2731923509`, `landing_sections 3603662873`, `users 4201796024`, `payment_items 2942867016`, `user_payment_obligations 3542475513`, `payment_transactions 140080092`, `exchange_rates 4050221879`, `organization_transactions 1101286274`) |
| `finance_audit_logs` in `simak_db` | still `0` rows |
| Scratch hygiene | `simak_probe_p73` dropped, probe scripts deleted, `SHOW DATABASES LIKE 'simak%'` → only `simak_db` |

### State after this batch

- **Phase 7 is closed.** `getFinanceAuditLogs()` is complete and verified but not mounted yet, so over HTTP it still falls through to the legacy `404` until Phase 8.
- Phase 8 is next: additive entrypoint wiring on `api/admin.php` and `api/leader.php`.

---

## Phase 8 — Entrypoint wiring (additive only)

**Date:** 2026-12-13
**Runtime:** PHP `8.2.12` (CLI) for `php -l`; no database was opened and no SQL was run.
**Scope:** `api/admin.php` and `api/leader.php` only. `controllers/AdminLeaderFinanceController.php`, `api/user.php`, `api/auth.php`, `controllers/JamaahFinanceController.php`, `controllers/ExchangeRateService.php`, and every non-finance file are unchanged.

### What changed

- Both entrypoints append the same fourteen `case` branches in the same order, right after the six Phase 1 finance cases and before `default`: `get_payment_items`, `create_payment_item`, `update_payment_item`, `set_payment_item_active`, `get_holy_land_payment_report`, `record_jamaah_payment`, `update_jamaah_payment`, `verify_jamaah_payment`, `reject_jamaah_payment`, `override_obligation_status`, `record_organization_transaction`, `update_organization_transaction`, `void_organization_transaction`, `get_finance_audit_logs`.
- Every branch calls the existing `$adminLeaderFinanceController` instance with `$requestData` and breaks. No `require_once`, CORS, logger, payload-parsing, `$_GET['action']` precedence, pre-existing case, or `default` 404 was touched.
- On `leader.php` the five admin-only actions now reach `requireAdminAction()` and answer `401` `Aksi ini hanya dapat diakses oleh admin.` instead of the legacy `404`; the shared eight mutations and the audit read resolve the session zone through `getFinanceContext()` and never read `$requestData['zone']` for identity.

### Verification

| Check | Result |
| ----- | ------ |
| `php -l api/admin.php` | `No syntax errors detected` |
| `php -l api/leader.php` | `No syntax errors detected` |
| `git diff --numstat api/admin.php` | `58 0` (additions only) |
| `git diff --numstat api/leader.php` | `58 0` (additions only) |
| Frozen files | zero diff on `api/user.php`, `api/auth.php`, `controllers/AdminLeaderFinanceController.php`, `controllers/JamaahFinanceController.php`, `controllers/ExchangeRateService.php` |
| DDL keywords in controller SQL strings | 0 |
| `{$var}` interpolation in controller SQL | only internal fragments (`$where`, `$statusExpr`, `$rowsSql`, `$innerSql`, `$outerWhere`, `$changeList`) built from constant clauses with bound parameters; no user input |
| `api/user.php` routes | unchanged; no new finance route, no finance action added to the Jamaah surface |

### State after this batch

- **Phase 8 is closed.** All fourteen actions are reachable over HTTP on both entrypoints.
- Phase 9 (HTTP smoke tests and checksum verification) is next and was not started.

---

## Phase 9.1–9.2 — Static checks and admin HTTP matrix

**Date:** 2026-12-13
**Runtime:** PHP `8.2.12` (CLI + Apache module), MariaDB `10.4.32-MariaDB`, local Apache serving `http://localhost/simak_api/api/admin.php`, live `simak_db` with a controlled harness that restored state afterwards.
**Scope:** Verification only. No source file changed. The harness lived outside the repo and was deleted after the run; the database rows it created were removed and `AUTO_INCREMENT` reset.

### 9.1 Static checks

| Check | File | Result |
| ----- | ---- | ------ |
| `php -l` | `controllers/AdminLeaderFinanceController.php` | `No syntax errors detected` |
| `php -l` | `api/admin.php` | `No syntax errors detected` |
| `php -l` | `api/leader.php` | `No syntax errors detected` |
| `number_format` / `"Rp"` / `rtrim` on money | controller | 0 / 0 / 0 |
| money fields cast to string | controller | 0; money uses `(int)` (42 casts); the only `(string)` hits near "payment" are `paymentItemName` / `category` |
| `mysqli_` / `query(` | controller | 0 / 0; all statements go through `prepare()` with bound parameters |
| `$data['user_id']` / `['leader_id']` / `['role']` | controller | 0 |
| `$data['zone']` | controller | only `validateZone()`, the organization write-zone resolver, and `validateAuditZoneForRole()` (the admin scope path) |

### 9.2 Admin HTTP matrix

Real admin session (`users.id = 1`) via a PHP session file; every request was `POST` JSON to `api/admin.php`.

| Group | Count | Expected | Actual |
| ----- | ----- | -------- | ------ |
| Reads (`get_payment_items`, `get_holy_land_payment_report`, `get_finance_audit_logs`) | 3 | `200`, admin capabilities, `scope.zone "all"` | 3/3 |
| Mutations (12: item create/update/active, payment record/update/verify/reject/override, org record/update/void) | 12 | `200`, admin capabilities, integer `data.auditId` | 12/12 (`auditId` 1–12) |
| Validation cases (`400`, one `errors` key, exact §0.D copy) | 22 | exact message | 22/22 |
| Boundaries | 5 | `perPage 50` accepted, page past end empty, literal `%` → 0, reversed audit/Holy Land ranges `400` | 5/5 |
| Unknown action | 1 | legacy `404` `Endpoint tidak ditemukan atau Action salah.` | 1/1 |

- Validation coverage includes `category`, `status` (items and Holy Land), `amount`, `name`, `itemId`, `isActive`, `currency`, `transactionId` (update and verify), `note` (reject, org update, org void), `status` (override), `type` (org), `entityType`, `actionType`, `page`, `perPage`, and both reversed date ranges.
- `record_organization_transaction` with body `zone: "A"` returned `scope.zone: "A"` (the admin scope path), all other calls returned `"all"`.
- Cleanup: test rows deleted from `finance_audit_logs`, `payment_transactions`, `user_payment_obligations`, `payment_items`, `organization_transactions`; `AUTO_INCREMENT` reset to the pre-test values; final counts `payment_items 5`, `user_payment_obligations 5`, `payment_transactions 8`, `organization_transactions 27`, `finance_audit_logs 0`.
- All 11 protected checksums are identical to the 0.1 baseline after cleanup. Session file and harness deleted.

### State after this batch

- 9.1 and 9.2 are complete. 9.3 (Leader HTTP matrix) through 9.7 remain pending.

---

## Phase 9.3–9.5 — Leader matrix, rollback proofs, and edge cases

**Date:** 2026-12-13
**Runtime:** PHP `8.2.12` (CLI + Apache), MariaDB `10.4.32-MariaDB`; 9.3 over HTTP on `simak_db` with a controlled harness, 9.4–9.5 on a throwaway `simak_probe_p94` clone built from `database/schema.sql`.
**Scope:** Verification only. No source file changed. Test rows were removed, `AUTO_INCREMENT` reset, the scratch DB and both harnesses deleted.

### 9.3 Leader HTTP matrix (`leader.php`, leader `296`, zone `F`)

| Check | Result |
| ----- | ------ |
| No session | `401` `Sesi login tidak valid, silakan login kembali.` |
| Admin cookie on `leader.php` | `401` `Endpoint ini hanya dapat diakses oleh leader.` |
| Five admin-only actions (`get_payment_items`, `create_payment_item`, `update_payment_item`, `set_payment_item_active`, `get_holy_land_payment_report`) | `401` `Aksi ini hanya dapat diakses oleh admin.` (5/5) |
| Organization write with body `zone: "A"` | `200`, `scope.zone "F"`, stored row `zone = F`, `auditId` integer |
| Cross-zone `record_jamaah_payment` / `verify_jamaah_payment` | `401` `Anda tidak memiliki akses ke data di luar zona Anda.` |
| Audit log after seeding one Global and one A-zone admin row | `1` row, all `zone = F`; `filterOptions.zones ["F"]`; `zone: "all"` accepted (1 row) |
| `zone: "global"` / foreign `"A"` + `batch` | `400` `errors.zone: "zone harus 'all' atau zona Anda sendiri."` |
| Leader capabilities | `role leader`, `canManage false`, `canViewAllZones false`, `canViewAuditLog true` |
| Total | **17 passed, 0 failed** |

### 9.4 Atomicity and rollback (scratch clone, injected triggers)

| Fault | Expected | Actual |
| ----- | -------- | ------ |
| `exchange_rates` absent, SAR payment | `400 errors.exchangeRate`, zero txn/audit | matched; txn/audit unchanged |
| `BEFORE INSERT` audit trigger fails | `500` generic message, no source row | matched; `organization_transactions` and audit unchanged |
| `BEFORE INSERT` obligation trigger fails during `create_payment_item` | `500`, no item row | matched; `payment_items` and obligations unchanged |
| Trigger forces a duplicate `reference_no` | rejected without partial write | `500` after retries; transaction and audit counts unchanged |

### 9.5 Behavioural edge cases

| Case | Expected | Actual |
| ---- | -------- | ------ |
| verify/verify | `200`, one audit, stable `auditId` | matched |
| reject/reject | `200`, one audit, stable `auditId` | matched |
| deactivate/deactivate | `200`, one audit, stable `auditId` | matched |
| reactivate/reactivate | `200`, one audit, stable `auditId` | matched |
| void/void | `200`, one audit, stable `auditId` | matched |
| Manual override then recalculate | `paid` + `status_note` preserved, `remainingAmount > 0` | `paid` / `manual probe` / remaining `89000` |
| Deactivate item | obligations, transactions, audit kept | unchanged |
| Reactivate item | no backfill | unchanged |
| Rejected / void rows | kept as `cancelled`, never money | 1 rejected, 1 void |
| Two parallel 60000 payments on a locked 100000 obligation | lock serializes, no verified double-spend | both accepted as `pending` (pending never counts, §0.E); verified sum stayed `0`, no lost update or DB error |

- Total 9.4–9.5: **17 passed, 0 failed**.
- Final state: `simak_probe_p94` dropped; `simak_db` restored (`payment_items 5`, obligations `5`, transactions `8`, org `27`, audit `0`); all 11 protected checksums match the 0.1 baseline; no `sess_*` files left.

### State after this batch

- 9.3, 9.4, and 9.5 are complete. 9.6 (checksum/additive audit) and 9.7 (envelope, leaks, logs, workspace) remain pending.

---

## Phase 9.6–9.7 — Checksum/additive audit and envelope/workspace hygiene (closing Phase 9)

**Date:** 2026-12-13
**Runtime:** PHP `8.2.12` (CLI + Apache), MariaDB `10.4.32-MariaDB`, local Apache; `simak_db` read-only, one throwaway `simak_probe_p97` clone for the controlled `500`.
**Scope:** Verification only. No source file changed. The scratch database, runner, and session files were deleted.

### 9.6 Checksums and additive-only audit

| Table | Checksum | 0.1 baseline | Rows |
| ----- | -------- | ------------ | ---- |
| `app_settings` | 2010996451 | 2010996451 | 1 |
| `attendances` | 402448775 | 402448775 | 1 |
| `events` | 1814920635 | 1814920635 | 14 |
| `keberangkatan` | 2731923509 | 2731923509 | 179 |
| `landing_sections` | 3603662873 | 3603662873 | 7 |
| `users` | 4201796024 | 4201796024 | 180 |
| `payment_items` | 2942867016 | 2942867016 | 5 |
| `user_payment_obligations` | 3542475513 | 3542475513 | 5 |
| `payment_transactions` | 140080092 | 140080092 | 8 |
| `exchange_rates` | 4050221879 | 4050221879 | 3 |
| `organization_transactions` | 1101286274 | 1101286274 | 27 |

- All 11 checksums and row counts are identical to the 0.1 baseline; `finance_audit_logs` has `0` rows and `AUTO_INCREMENT = 1`; `SHOW DATABASES LIKE 'simak%'` returns only `simak_db`.
- Audit reconciliation: every successful mutation wrote exactly one audit row while the harnesses ran (9.2: 12 mutations → `auditId` 1–12; 9.4–9.5 counts matched each action). After cleanup the audit table is intentionally back to 0, so no mutation row is missing.
- Phase 1 commit `a59180f` adds exactly one `finance_audit_logs` block (`CREATE TABLE` + index + auto-increment `ALTER`) to `migrations.sql`/`schema.sql` and zero statements against a protected table. Earlier statements in those files are the pre-existing baseline history, not Phase 1 changes.

### 9.7 Envelope, leaks, logs, workspace

| Check | Result |
| ----- | ------ |
| `400` envelope | one `errors` key (`category`), `status failed`, `message Parameter permintaan tidak valid.`, no `data` |
| `401` envelope | `status failed`, session message, no `data`, no `errors` |
| Controlled `500` (scratch clone, injected audit trigger) | `{"status":"error","message":"Terjadi kesalahan pada server. Silakan coba lagi."}`; no `data`, no `errors`, no SQL/table/path/stack leak, source row rolled back |
| `200` responses reporting `failed` | 0 |
| `logs/api_request_2026-12-13.log` | all 14 Phase 2 actions recorded (plus `does_not_exist` for the 404 probe) |
| `git status --porcelain --untracked-files=all` | clean: no harness scripts, `sess_*` files, scratch SQL, or scratch database |

### State after this batch

- **Phase 9 is closed.** Phase 10 (handoff documentation) is next and was not started.


---

## Phase 10.1 — Distillation input audit, SQL change list, and contract §15 acceptance

**Date:** 2026-12-13
**Runtime:** not applicable (documents only). No `.php`/`.sql` edit, no HTTP/DB probe, no frontend command.
**Scope:** `docs/finance-simak/admin_only/implementation-log.md` and `tasks.md` only. `frontend-api-reference.md` is not created yet (10.2).

### Distillation input audit (14 actions)

Read against contract §1–§16 and the recorded phase evidence. Shared on every `200`: `capabilities` (§3) and `scope` (§3.1); shared on every `400`: `{status:"failed", message:"Parameter permintaan tidak valid.", errors:{<one key>: <§13 copy>}}`. Exact per-key error copy is contract §13, re-verified by 22 HTTP cases in 9.2 and the leader cases in 9.3.

| Action | Mount | Request fields (default / rule) | `400` keys |
| ------ | ----- | ------------------------------ | ---------- |
| `get_payment_items` | admin + leader (`401`) | `search ""` (≤100, literal) · `category "all"` · `status "all"` · `page 1` · `perPage 8` (5–50) | `search`, `category`, `status`, `page`, `perPage` |
| `create_payment_item` | admin + leader (`401`) | `name` (req, 1–150) · `description` (opt, ≤255) · `category` (req) · `amount` (req, int ≥1) | `name`, `description`, `category`, `amount` |
| `update_payment_item` | admin + leader (`401`) | `itemId` (req, exists) · `name` · `description` · `category` · `amount` | `itemId`, `itemId` (not found), `name`, `description`, `category`, `amount` |
| `set_payment_item_active` | admin + leader (`401`) | `itemId` (req) · `isActive` (req, bool) · `note` (opt, ≤255) | `itemId`, `itemId` (not found), `isActive`, `note` |
| `get_holy_land_payment_report` | admin + leader (`401`) | `searchJamaah ""` · `searchItem ""` · `zone "all"` · `status "all"` · `startDate "all"` · `endDate "all"` · `page 1` · `perPage 8` · `obligationPage 1` · `obligationPerPage 10` | `searchJamaah`, `searchItem`, `zone`, `status`, `startDate`, `endDate`, `startDate` (range), `page`, `perPage`, `obligationPage`, `obligationPerPage` |
| `record_jamaah_payment` | admin + leader | `obligationId` (req) · `currency` (req, IDR/SAR) · `amount` (IDR, ≤ remaining) · `originalAmount` (SAR) · `paidAt` (req) · `method` · `notes` · `note` | `obligationId`, `obligationId` (not found), `currency`, `amount`, `amount` (overpayment), `amount` (SAR), `originalAmount`, `exchangeRate`, `paidAt`, `method`, `notes`, `note` |
| `update_jamaah_payment` | admin + leader | `transactionId` (req) · `amount` · `currency` (stored) · `originalAmount` · `paidAt` (stored) · `method` · `notes` · `note` (req) | `transactionId`, `transactionId` (not found / rejected), `currency`, `amount`, `originalAmount`, `exchangeRate`, `paidAt`, `method`, `notes`, `note` |
| `verify_jamaah_payment` | admin + leader | `transactionId` (req) · `note` (opt) | `transactionId`, `transactionId` (not found / rejected verify), `note` |
| `reject_jamaah_payment` | admin + leader | `transactionId` (req) · `note` (req) | `transactionId`, `transactionId` (not found), `note` |
| `override_obligation_status` | admin + leader | `obligationId` (req) · `status` (req, paid/partial/unpaid) · `statusNote` (req, 1–255) | `obligationId`, `obligationId` (not found), `status`, `statusNote` |
| `record_organization_transaction` | admin + leader | `zone` (admin req, leader ignored) · `type` (req) · `amount` (req) · `description` (req) · `party` · `relatedUserId` · `occurredAt` (req) · `notes` | `zone`, `type`, `amount`, `description`, `party`, `relatedUserId`, `occurredAt`, `notes` |
| `update_organization_transaction` | admin + leader | `transactionId` (req) · `zone` · `type` · `amount` · `description` · `party` · `relatedUserId` · `occurredAt` · `notes` · `note` (req) | `transactionId`, `transactionId` (not found / void), `zone`, `type`, `amount`, `description`, `party`, `relatedUserId`, `occurredAt`, `notes`, `note` |
| `void_organization_transaction` | admin + leader | `transactionId` (req) · `note` (req) | `transactionId`, `transactionId` (not found), `note` |
| `get_finance_audit_logs` | admin + leader | `search ""` · `zone "all"` · `entityType "all"` · `actionType "all"` · `startDate "all"` · `endDate "all"` · `page 1` · `perPage 10` | `search`, `zone` (audit / leader), `entityType`, `actionType`, `startDate`, `endDate`, `startDate` (range), `page`, `perPage` |

| Action | `data` keys | Ordering / scope | Success message | Evidence |
| ------ | ----------- | ---------------- | --------------- | -------- |
| `get_payment_items` | `capabilities`, `scope`, `summary`, `items`, `filterOptions`, `pagination` | items `isActive DESC, createdAt DESC, id DESC`; summary unfiltered | `Daftar item pembayaran berhasil diambil.` | 3.1, 9.2 |
| `create_payment_item` | `capabilities`, `scope`, `item`, `assignment {assignedCount, skippedCount}`, `auditId` | one transaction item → bulk obligations → audit | `Item pembayaran berhasil dibuat dan diterapkan kepada seluruh jamaah.` | 3.2, 9.2, 9.4 |
| `update_payment_item` | `capabilities`, `scope`, `item`, `obligationImpact {updatedCount, preservedCount}`, `auditId` | writes `payment_items` only | `Item pembayaran berhasil diperbarui.` | 3.3, 9.2, 9.6 |
| `set_payment_item_active` | `capabilities`, `scope`, `item`, `auditId` | `is_active` only; idempotent | `Item pembayaran berhasil diaktifkan.` / `Item pembayaran berhasil dinonaktifkan.` | 3.4, 9.2, 9.5 |
| `get_holy_land_payment_report` | `capabilities`, `scope`, `summary`, `statusBreakdown`, `transactions`, `obligations`, `pagination`, `obligationPagination` | transactions `paidAt DESC, id DESC`; obligations `jamaah.fullName ASC, obligationId ASC`; summary/breakdown unfiltered, dates on transactions only | `Laporan Holy Land Payment berhasil diambil.` | 4.1–4.3, 9.2 |
| `record_jamaah_payment` | `capabilities`, `scope`, `transaction`, `obligation`, `auditId` | row inserted `pending`; `TRX-YYYYMMDD-NNNN` | `Pembayaran jamaah berhasil dicatat.` | 5.1–5.2, 9.2, 9.4 |
| `update_jamaah_payment` | `capabilities`, `scope`, `transaction`, `obligation`, `auditId` | audit `correct`; verified row stays money-effective | `Pembayaran jamaah berhasil diperbarui.` | 5.3, 9.2, 9.5 |
| `verify_jamaah_payment` | `capabilities`, `scope`, `transaction`, `obligation`, `auditId` | `pending → verified`; idempotent | `Pembayaran jamaah berhasil diverifikasi.` | 5.4, 9.2, 9.5 |
| `reject_jamaah_payment` | `capabilities`, `scope`, `transaction`, `obligation`, `auditId` | `→ rejected`, row kept, reads emit `cancelled`; idempotent | `Pembayaran jamaah berhasil ditolak.` | 5.4, 9.2, 9.5 |
| `override_obligation_status` | `capabilities`, `scope`, `obligation`, `auditId` | writes `status` + `status_note` only | `Status kewajiban pembayaran berhasil diubah.` | 5.5, 9.2, 9.5 |
| `record_organization_transaction` | `capabilities`, `scope`, `transaction`, `auditId` | `ORG-YYYYMMDD-NNNN`; `status posted`; `direction in/out` | `Transaksi keuangan organisasi berhasil dicatat.` | 6.1, 9.2, 9.4 |
| `update_organization_transaction` | `capabilities`, `scope`, `transaction`, `auditId` | audit `correct`; source stays `posted`, reads emit `corrected` | `Transaksi keuangan organisasi berhasil diperbarui.` | 6.2, 9.2, 9.5 |
| `void_organization_transaction` | `capabilities`, `scope`, `transaction`, `auditId` | `status void`, row kept, reads emit `cancelled`; idempotent | `Transaksi keuangan organisasi berhasil dibatalkan.` | 6.3, 9.2, 9.5 |
| `get_finance_audit_logs` | `capabilities`, `scope`, `summary`, `items`, `filterOptions`, `pagination` | items `occurredAt DESC, id DESC`; summary follows every filter | `Log audit keuangan berhasil diambil.` | 7.1–7.3, 9.2, 9.3 |

Shared response objects are contract §7: `PaymentItem` §7.1, `ObligationSummary` §7.2, `HolyLandTransaction` §7.3, `HolyLandObligation` §7.4, `FinanceAuditLogRow` §7.5, `pagination` §7.6. Every mutation returns a numeric `data.auditId`; no mutation can commit without its audit row (9.4).

### SQL Change List

The only database schema change in the whole project is the additive audit table:

| File | Added block (commit `a59180f`, Phase 1) |
| ---- | -------------------------------------- |
| `database/migrations.sql` | `CREATE TABLE finance_audit_logs (...)` + `ALTER TABLE finance_audit_logs` (primary key / index) + `ALTER TABLE finance_audit_logs` (auto-increment) |
| `database/schema.sql` | The same block mirrored (create + index + auto-increment) |

- Nothing else changed: zero statements against `app_settings`, `attendances`, `events`, `keberangkatan`, `landing_sections`, `users`, `payment_items`, `user_payment_obligations`, `payment_transactions`, `exchange_rates`, `organization_transactions`.
- Confirmed in 9.6: all 11 `CHECKSUM TABLE` values still equal the 0.1 baseline, and Phase 1's diff on `database/` is only `finance_audit_logs` statements.

### Contract §15 acceptance checklist

| # | Acceptance criterion | Evidence | Result |
| - | -------------------- | -------- | ------ |
| 1 | All Phase 2 actions are `POST` to `admin.php`/`leader.php`, pure JSON, no query string, no `Authorization`, `withCredentials: true` | 8.1–8.3, 9.2, 9.3 | Verified for POST/JSON/no query/no auth header; `withCredentials` is the frontend axios setting (§2) |
| 2 | Role and zone come from the session; the body cannot widen either | 2.1, 2.4, 9.2, 9.3 | Verified |
| 3 | Admin-only actions on `leader.php` return `401`; leader cross-zone targets return `401` | 9.3 | Verified (5 admin-only + 2 cross-zone) |
| 4 | Every `200` includes `capabilities`; `scope` reflects the effective server scope | 9.2, 9.3 | Verified |
| 5 | `writeActionsEnabled` true for both roles; `canManagePaymentItems` true for admin only | 9.2, 9.3 | Verified |
| 6 | Every mutation returns `auditId` and inserts exactly one audit row in the same transaction | 9.2, 9.4 | Verified (12 mutations → `auditId` 1–12) |
| 7 | `create_payment_item` assigns to every active Jamaah atomically; a failed bulk insert rolls back the item | 9.4 | Verified (injected obligation trigger; no item row) |
| 8 | `update_payment_item` never rewrites existing obligation amounts or transactions | 3.3, 9.6 | Verified |
| 9 | `set_payment_item_active` never deletes obligations/transactions/audit; reactivation does not backfill | 3.4, 9.5 | Verified |
| 10 | Holy Land report joins the existing rows; no duplicate table or row | 4.1–4.3 | Verified (counts equal `COUNT(DISTINCT pt.id)`) |
| 11 | Holy Land `summary`/`statusBreakdown` unfiltered; tables filtered; dates apply to transactions only | 4.2, 4.3 | Verified |
| 12 | `record` inserts `pending`; `verify` makes it count; `reject` never deletes | 5.1, 5.4, 9.5 | Verified |
| 13 | SAR uses `ExchangeRateService`; FX fields frozen on the transaction | 5.2 | Verified (FX invariance after a newer rate) |
| 14 | Missing rate → `400 errors.exchangeRate`; no fabricated rate | 5.2, 9.4 | Verified |
| 15 | Overpayment rejected; the obligation row is locked during calculation | 5.1, 9.5 | Verified (row lock serialized two parallel requests) |
| 16 | `override_obligation_status` requires `statusNote` and never changes amounts/transactions | 5.5, 9.5 | Verified |
| 17 | Organization record/correct/void keep money separate; void never deletes | 6.1–6.3, 9.5 | Verified |
| 18 | Corrected rows emit `corrected`; rejected/void emit `cancelled`; only posted/corrected count | 2.3, 9.5 | Verified |
| 19 | Audit snapshots are raw JSON with canonical camelCase keys; `changedKeys` derived | 7.2, 7.3 | Verified (all 9 action types / 4 entity types) |
| 20 | Audit admin sees all zones + Global; leader sees only the session zone, never Global | 7.1, 9.3 | Verified |
| 21 | Money is JSON integers; timestamps `+07:00`; dates `YYYY-MM-DD`; empty scalars `null` | 2.5, 9.1 | Verified |
| 22 | `400` has exactly one `errors` key with exact copy; `500` never leaks SQL/stack | 2.6, 9.7 | Verified (controlled 500: generic message, no leak) |
| 23 | No DDL ran on the six legacy tables or the five finance tables | 1.2, 1.6, 9.6 | Verified (11 checksums unchanged) |
| 24 | `finance_audit_logs` was created only after explicit Backend confirmation | 1.2 | Verified (approval recorded in Phase 1) |

### State after this batch

- 10.1 is complete: the log is complete enough to produce the Frontend API reference with zero PHP source reads.
- 10.2 (`frontend-api-reference.md`) is next and was not started.

---

## Phase 10.2 — Frontend API reference and handoff (closing Phase 10)

**Date:** 2026-12-13
**Runtime:** PHP `8.2.12` (CLI) used only to validate the document's fenced JSON; no HTTP/DB probe, no frontend command.
**Scope:** created `docs/finance-simak/admin_only/frontend-api-docs-admin-only.md`; updated `tasks.md` and this log. No `.php` or `.sql` file changed.

### What changed

- `frontend-api-docs-admin-only.md` is an English, zero-ambiguity integration reference with four sections:
  1. Endpoint matrix and role access control: transport rules, the 14-action routing table (5 admin-only `401` on `leader.php`; 8 shared mutations + 1 audit read), the nine-key `capabilities`, and `scope` (`zoneLocked` for Leader).
  2. Global envelopes, data types, status normalization (obligation and transaction precedence), the full verbatim `errors` catalogue, and the D15 precedence order.
  3. Per-action specs grouped A–E, each with mount point, purpose, request table, verified `200` schema plus example, and business rules/edge cases.
  4. Frontend checklist, local accounts (`admin` 1, `leader` 296 zone `F`), the `simak_db` baseline, and the deterministic verification reference.
- Illustrative values in the examples are labelled as illustrative; field names, types, nullability, ordering and messages come from the verified contract and log.

### Verification

| Check | Result |
| ----- | ------ |
| Fenced `json` blocks extracted and decoded | `34 valid, 0 invalid` |
| `.php` / `.sql` diff in this sub-phase | none |
| Files created | `frontend-api-docs-admin-only.md` only |
| Files updated | `tasks.md`, `implementation-log.md` only |
| Unchecked boxes left in `tasks.md` | `0` |

### State after this batch

- **Phase 10 is closed and all phases (0–10) are complete.** The handoff document is ready for a Frontend developer or agent to integrate the 14 actions without reading PHP source.
