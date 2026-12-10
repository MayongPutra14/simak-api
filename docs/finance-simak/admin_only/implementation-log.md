# Implementation Log — Admin-Only Finance, Role-Scoped Writes & Shared Audit Trail (Phase 2)

**Purpose:** chronological, technical record of the PHP backend work for the fourteen Phase 2 finance actions: five admin-only actions, eight role-scoped mutations shared with Leader, and one shared audit-log read. This file is the raw material for the Frontend API reference, so every entry must keep exact action names, request fields, defaults, response keys, ordering rules, Indonesian error copy, audit snapshot keys, and verification evidence.

**Status:** Phase 0 initialized (documents only, 2026-12-10). No application code, no DDL, no database connection, no `database/migrations.sql` / `database/schema.sql` edit. Phase 1.2 (`finance_audit_logs` DDL) is an open, hard approval gate; Phases 1.3–10 are not started.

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
| 0 — Pre-flight and decision lock | 0.1–0.2 | Initialized: this entry records the document scope only; baseline capture starts in 0.1 |
| 1 — Database audit and DDL confirmation | 1.1–1.6 | Not started. **1.2 approval pending** — no DDL, no `database/` edit |
| 2 — Controller foundation and atomic audit helper | 2.1–2.6 | Not started |
| 3 — Admin-only payment item endpoints | 3.1–3.5 | Not started |
| 4 — Admin-only Holy Land payment report | 4.1–4.3 | Not started |
| 5 — Shared pilgrim payment and obligation mutations | 5.1–5.5 | Not started |
| 6 — Shared organization cash mutations | 6.1–6.3 | Not started |
| 7 — Shared audit log read endpoint | 7.1–7.3 | Not started |
| 8 — Entrypoint wiring | 8.1–8.3 | Not started |
| 9 — HTTP smoke tests and checksum verification | 9.1–9.7 | Not started |
| 10 — Handoff documentation | 10.1–10.2 | Not started |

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

- [ ] `app_settings` — prior reference `2010996451`
- [ ] `attendances` — prior reference `402448775`
- [ ] `events` — prior reference `1814920635`
- [ ] `keberangkatan` — prior reference `2731923509`
- [ ] `landing_sections` — prior reference `3603662873`
- [ ] `users` — prior reference `4201796024`
- [ ] `payment_items` — prior reference `2942867016`
- [ ] `user_payment_obligations` — prior reference `3542475513`
- [ ] `payment_transactions` — prior reference `140080092`
- [ ] `exchange_rates` — prior reference drifted to `1730191838` between Phase 1 and the Phase 6 wiring; **re-measure, do not reuse**
- [ ] `organization_transactions` — 27 seeded rows in the `admin-leader` fixture; no checksum recorded, so **measure it now**

| Table | Measured (0.1) | Row count | AUTO_INCREMENT | Expected at 9.6 |
| ----- | -------------- | --------- | -------------- | --------------- |
| `app_settings` | — | — | n/a | unchanged |
| `attendances` | — | — | — | unchanged |
| `events` | — | — | — | unchanged |
| `keberangkatan` | — | — | — | unchanged |
| `landing_sections` | — | — | — | unchanged |
| `users` | — | — | — | unchanged (no row, no zone, no role change) |
| `payment_items` | — | — | — | changed only by item create/update/active |
| `user_payment_obligations` | — | — | — | changed only by bulk assignment and override |
| `payment_transactions` | — | — | — | changed only by record/update/verify/reject |
| `exchange_rates` | — | — | — | unchanged by Phase 2 code (service writes only on refresh) |
| `organization_transactions` | — | — | — | changed only by record/update/void |

### Additive table and structural counts

- [ ] `finance_audit_logs` absent in `simak_db`, `database/migrations.sql`, and `database/schema.sql` before Phase 1.3.
- [ ] `SHOW TABLES` = 11 before approval, 12 after Phase 1.5.
- [ ] Foreign keys = 10 before and after (the audit table adds none).
- [ ] Row counts and `AUTO_INCREMENT` for the five finance tables recorded, so Phase 9 can attribute every delta.

### Toolchain and actor map

- [ ] PHP version and `php -l` baseline (expected PHP 8.2.12).
- [ ] MariaDB server version (expected 10.4.32) and how it renders `JSON`.
- [ ] Actor map: `SELECT id, nama_lengkap, role, zona FROM users WHERE role IN ('admin','leader')` — expected admin id `1`, leader id `296` zone `F` locally. Record the real values.
- [ ] `SELECT COUNT(*) FROM users WHERE role = 'user'` — the `create_payment_item` assignment target size (expected 178 locally).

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

## DDL gate (Phase 1.2) — open approval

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

Approval record: **pending**. No table exists, no migration block is written, and `database/schema.sql` is unchanged.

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
