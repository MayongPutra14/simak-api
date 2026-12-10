# Implementation Log — Admin & Leader Finance API (Shared Read Scope)

**Purpose:** chronological, technical record of the PHP backend work for the six shared read-only Admin & Leader finance actions. This file is the raw material for the later Frontend API reference, so every entry must keep exact field names, defaults, error messages, ordering rules, and verification evidence.

**Status:** Phase 1 complete (additive table + deterministic seed applied locally), Phase 2 complete (shared controller foundation: envelope, session/scope guard, validators, serializers, status authority), Phase 3 complete (shared read model, including the unified ledger), Phase 6 complete (the six actions are mounted on both `api/admin.php` and `api/leader.php` with additive edits), and Phase 7 complete (7.1–7.7: static checks, SQL reconciliation, Admin/Leader HTTP matrices, payload integrity, error-envelope/leak checks, and regression), plus a post-Phase 7 fix aligning the organization-list `summary` with the role scope (contract §9 rule 7), Phase 8.1 complete (handoff audit and acceptance checklist; documents only), and Phase 8.2 complete (Frontend API reference published as `docs/finance-simak/admin-leader/admin-leader-docs-api-v1.md`). Phase 8 is closed; all planned sub-phases are done.

**Contract:** `docs/finance-simak/admin-leader/api-contract.md` (§1–§12)
**Task plan:** `docs/finance-simak/admin-leader/tasks.md` (Phases 0–8)
**Precedent:** `docs/finance-simak/jamaah/implementation-log.md` (schema signedness, WIB handling, envelope behaviour, verification style)

---

## How to use this log

1. One entry per **1–2 sub-phase batch**, appended after the batch is verified. Do not rewrite earlier entries; corrections go in a new entry with a pointer to the one being amended.
2. Keep entries factual: what changed, where, why, and how it was proven.
3. Always record deviations from the contract with the reason and the approval (if one was required).
4. End every entry with **State after this batch** and **Open items** so the next session can resume without re-reading the code.
5. Never paste credentials, session IDs, cookies, or full SQL result dumps.

### Entry template

```markdown
## Phase X.Y — <short title>

**Date:** YYYY-MM-DD
**Runtime:** <PHP version, Apache/CLI, MariaDB version, database>
**Scope:** <files/areas; explicit "no schema change" / "documents only" when true>

### Files touched
| File | Change |

### What changed
- <behaviour, field names, defaults, ordering, messages>

### Verification
| Check | Expected | Actual |

### State after this batch
- <schema/table counts, protected-object checks, git status>

### Open items
- <next sub-phase, approvals still pending>
```

---

## Progress board

| Phase | Sub-phases | Status |
| ----- | ---------- | ------ |
| 0 — Decisions and mapping | 0.1–0.4 | Drafted in `tasks.md`; D1–D14 pending confirmation during Phase 1 |
| 1 — Schema gate, migration, fixtures | 1.1–1.7 | 1.1–1.7 done (table applied locally; deterministic seed applied and isolation proven) |
| 2 — Controller foundation | 2.1–2.5 | Complete: envelope, session guard, role/zone/batch scope, capabilities, strict validators, serializers, status authority |
| 3 — Shared read model | 3.1–3.5 | Complete: 3.1–3.5 including the unified ledger merge, filters, summaries, and pagination |
| 4 — Endpoints A (overview, jamaah) | 4.1–4.3 | Complete: 4.1, 4.2, 4.3 implemented and CLI-verified for both roles |
| 5 — Endpoints B (organization, zone, history) | 5.1–5.3 | Complete: 5.1, 5.2, 5.3 implemented and CLI-verified for both roles |
| 6 — Entrypoint wiring | 6.1–6.3 | Complete: 6.1, 6.2, 6.3 (additive `require_once` + six `case` blocks on both entrypoints, live HTTP smoke checks passed) |
| 7 — Verification | 7.1–7.7 | Complete: 7.1–7.7 (static greps, SQL reconciliation, Admin/Leader HTTP matrices, payload integrity, error envelope/leaks, regression all clean) |
| 8 — Handoff and acceptance | 8.1–8.2 | Complete: 8.1 (SQL/file/decision inventory + 18 acceptance boxes from recorded evidence) and 8.2 (Frontend API reference `admin-leader-docs-api-v1.md`; Phase 8 closed) |

---

## Phase 0 — Documentation initialized

**Date:** 2026-12-07
**Runtime:** not applicable (documents only)
**Scope:** `docs/finance-simak/admin-leader/` only. No application code, no DDL, no database connection, and no seed execution.

### Files touched

| File | Change |
| ---- | ------ |
| `docs/finance-simak/admin-leader/tasks.md` | Created. Phases 0–8 with numbered sub-phases and `- [ ]` checkboxes, executable 1–2 sub-phases per session. |
| `docs/finance-simak/admin-leader/implementation-log.md` | Created. This file: purpose, entry template, progress board, baseline and first entry. |

### What changed

- Locked the scope to the six shared read-only actions mounted on both `POST api/admin.php` and `POST api/leader.php`: `get_finance_overview`, `get_jamaah_payment_summary`, `get_jamaah_payment_detail`, `get_organization_finance`, `get_zone_finance_summary`, `get_finance_transaction_history`.
- Recorded the protected objects: the six legacy SIMAK tables (`app_settings`, `attendances`, `events`, `keberangkatan`, `landing_sections`, `users`) and the four existing Jamaah finance tables (`payment_items`, `user_payment_obligations`, `payment_transactions`, `exchange_rates`) stay untouched; no write action, no exchange-rate lookup, no audit table.
- Proposed exactly **one** additive table, `organization_transactions` (contract §10.2), gated behind the **Phase 1.2 confirmation checkpoint**: rationale (`party`, `relatedJamaah`, `recordedBy`, `zone`, `occurredAt`, and a status the unified ledger can normalize) and blast radius (1 table, 1 PK, 1 unique key, 2 secondary keys, 2 FKs; zero statements against protected tables) must be presented and explicitly approved before any DDL runs.
- Recorded the signedness deviation for that table: `related_user_id` and `recorded_by` are signed `INT(11) NULL`, because `users.id` is signed `int(11)` and the Jamaah phase proved an `INT UNSIGNED` FK to it fails with MariaDB errno 150. `id` stays `INT(11) UNSIGNED`; money stays `BIGINT UNSIGNED`.
- Captured the session facts that shape scope: `api/auth.php` exposes `id`, `nama_lengkap`, `role`, `zona` and refreshes `role`/`zona` from `users` per request, but never sets a batch. Leader therefore resolves `zona` from the session (locked) and reports `batch: "all"` with `batchLocked: false`; `batch` for Admin maps to `keberangkatan.kloter` using the Jamaah D3 precedence (`status_jamaah = 'aktif'` first, then `id DESC`).
- Captured the legacy-entrypoint facts: `api/admin.php` and `api/leader.php` both reflect the request `Origin` with credentials, log the request, parse JSON with a `$_POST` fallback, dispatch on `body.action`, and fall back to the existing `404` branch. The new work is additive routers plus two `require_once` lines, mirroring the proven Jamaah Phase 5 pattern.
- Fixed the response conventions: `200` carries `status`, `message`, `data` (never `null`, `[]` when empty) plus `capabilities` and `scope`; `400` carries exactly one `errors` key; `401`/`500` carry neither `data` nor `errors`; `500` copy is generic and the cause goes to `error_log` only.
- Fixed the type conventions: IDR as raw JSON integers, foreign amount max 2 decimals, exchange rate max 4 decimals, percentage 0–100 with 1 decimal, dates `YYYY-MM-DD`, timestamps ISO-8601 `+07:00`, numeric IDs as numbers, empty scalar `null`, empty list `[]`, `pagination.totalPages` `0` when empty.
- Fixed the money semantics: jamaah totals count only `payment_transactions.status = 'verified'`; organization totals count only `organization_transactions.status = 'posted'`; normalized statuses are `posted`/`pending`/`cancelled`, with `corrected` reserved for Phase 2 and never emitted in Phase 1.

### Baselines to re-capture before Phase 1.7

The Jamaah phase recorded these `CHECKSUM TABLE` values as its baseline. They are **not** re-measured in this batch and must be re-captured immediately before the Phase 1.6 seed and compared after it:

| Table | Baseline from `jamaah/implementation-log.md` |
| ----- | -------------------------------------------- |
| `users` | 4201796024 |
| `keberangkatan` | 2731923509 |
| `attendances` | 402448775 |
| `events` | 1814920635 |
| `landing_sections` | 3603662873 |
| `app_settings` | 2010996451 |

Existing table counts to confirm at the same time: 10 tables in `simak_db` (6 legacy + 4 Jamaah finance), 8 foreign keys. After Phase 1.5 the target is 11 tables and 10 foreign keys.

### Verification

| Check | Expected | Actual |
| ----- | -------- | ------ |
| Turn scope | Only two markdown files created | Confirmed: `tasks.md`, `implementation-log.md` |
| Application code | 0 `.php` / `.sql` changes | Confirmed |
| Schema changes executed | None | Confirmed |
| Sub-phase granularity | Every phase broken into numbered sub-phases with `- [ ]` | Confirmed (Phases 0–8) |
| Logging rule | Every batch must append an entry here | Stated in `tasks.md` working rules and in this template |
| Approval gate | Phase 1.2 marked as a hard checkpoint before DDL | Confirmed |

### State after this batch

- Documents only; `database/schema.sql`, `database/migrations.sql`, `api/admin.php`, `api/leader.php`, all controllers, and all seeds are unchanged.
- No database connection was opened; no table was created, altered, or queried.
- `organization_transactions` does not exist yet, and Phase 1.2 approval is outstanding.

### Open items

1. Phase 1.1 — confirm schema facts and MariaDB capabilities (read-only).
2. Phase 1.2 — present the DDL and rationale, then wait for explicit approval before writing `database/migrations.sql` or touching `database/schema.sql`.
3. Phase 1.6/1.7 — define the organization fixture expectations and re-capture the protected-table baselines before seeding.

---

## Phase 1.1 — Schema audit, session/zone resolution, DDL confirmation proposal

**Date:** 2026-12-07
**Runtime:** MariaDB 10.4.32 (`C:\xampp\mysql\bin\mysql.exe`), database `simak_db`. Read-only queries only.
**Scope:** Audit only. No DDL, no `database/migrations.sql` / `database/schema.sql` edit, no `.php` change, no seed run.

### Files touched

| File | Change |
| ---- | ------ |
| `docs/finance-simak/admin-leader/tasks.md` | Sub-phase 1.1 checked off; 1.2 annotated as "presented, awaiting approval". |
| `docs/finance-simak/admin-leader/implementation-log.md` | This entry. |

### Schema facts (measured via `information_schema` + `SHOW TABLES`)

| Fact | Value |
| ---- | ----- |
| Server | `10.4.32-MariaDB` — supports `ENUM`, `BIGINT UNSIGNED`, additive InnoDB FKs |
| Tables in `simak_db` | 10 = 6 legacy + 4 Jamaah finance; `organization_transactions` absent |
| Foreign keys | 8 (3 legacy + 5 Jamaah finance) |
| `users.id` | `int(11)` **signed**, `NO` null, `PRI` |
| `users.nama_lengkap` | `varchar(150) NOT NULL` |
| `users.nomor_porsi` | `varchar(50) NOT NULL`, unique |
| `users.role` | `enum('admin','user','leader') NULL` |
| `users.zona` | `enum('A','B','C','D','E','F') NULL` — letters only, no `"Zona A"` text |
| `keberangkatan.kloter` | `varchar(50) NULL` |
| `keberangkatan.status_jamaah` | `enum('aktif','alumni') NULL` |
| Existing finance tables | `payment_items`, `user_payment_obligations`, `payment_transactions`, `exchange_rates` — shapes match `database/schema.sql`; **no change needed** |

Data observed (read-only): 1 admin, 1 leader (zone set), 178 jamaah; jamaah by zone A 44, B 35, C 32, D 48, E 0, F 18, `NULL` 1. Zone E currently has no jamaah — the zero-filled `get_zone_finance_summary` case stays testable.

### Session / role / zone resolution

| Layer | Behaviour |
| ----- | --------- |
| `api/login.php` | On success sets `$_SESSION['user_id']`, `$_SESSION['role']`, `$_SESSION['zona']`; the response echoes `role` and `zone`. |
| `api/auth.php::getAuthenticatedUser()` | Starts the session, reads `user_id`, re-queries `users` for `id, nama_lengkap, role, zona`, refreshes `$_SESSION['role'|'zona']`, returns `null` for a missing/deleted user. |
| `api/admin.php` / `api/leader.php` | Require `api/auth.php` but **never call** `getAuthenticatedUser()`; every existing action trusts the payload. No `batch`/kloter value is ever stored in the session. |
| Consequence for this feature | The shared controller must own the guard: `admin` role on `admin.php`, `leader` role on `leader.php`, blank leader `zona` → `401`, body `zone`/`batch` ignored for leaders. Leader `batch` therefore resolves to `"all"` with `batchLocked: false` (D3); Admin `batch` maps to `keberangkatan.kloter` (D2). |

### DDL proposal presented (not executed)

Table `organization_transactions`, additive only, matching the signed `users.id` convention (contract §10.2 draft corrected per D1):

| Column | Type | Null | Notes |
| ------ | ---- | ---- | ----- |
| `id` | `int(11) unsigned` | no | `AUTO_INCREMENT`, PK |
| `reference_no` | `varchar(30)` | no | unique per table |
| `zone` | `char(1)` | no | `A`–`F` |
| `type` | `enum('income','expense')` | no | drives `direction` |
| `amount_idr` | `bigint(20) unsigned` | no | raw IDR integer, never float |
| `description` | `varchar(255)` | no | free text |
| `party_name` | `varchar(150)` | yes | source/recipient |
| `related_user_id` | `int(11)` | yes | **signed** FK → `users.id`, `ON DELETE SET NULL` |
| `occurred_at` | `datetime` | no | WIB business date/time |
| `status` | `enum('posted','pending','void')` | no | default `posted`; no `corrected` value (D12) |
| `notes` | `varchar(255)` | yes | |
| `recorded_by` | `int(11)` | yes | **signed** FK → `users.id`, `ON DELETE SET NULL` |
| `created_at` / `updated_at` | `datetime` | no | `CURRENT_TIMESTAMP`, `ON UPDATE CURRENT_TIMESTAMP` |

Indexes/FKs: `PRIMARY KEY (id)`, `UNIQUE KEY uq_org_reference (reference_no)`, `KEY idx_zone_date (zone, occurred_at)`, `KEY idx_type_status (type, status)`, `fk_org_user (related_user_id)`, `fk_org_actor (recorded_by)`. Engine `InnoDB`, charset `utf8mb4` / `utf8mb4_general_ci`.

Why it cannot be avoided: `get_organization_finance` and `get_zone_finance_summary` need zone-scoped income/expense rows with amount, description, party, optional related jamaah, actor, and a normalizable status. None of the 10 existing tables holds organizational cash flow, and the four Jamaah finance tables are contractually frozen; reusing `payment_transactions` would violate BR-01/BR-13/BR-14.

### Verification

| Check | Expected | Actual |
| ----- | -------- | ------ |
| Tables after audit | 10, no `organization_transactions` | 10, absent |
| Foreign keys | 8 | 8 |
| `users.id` type | signed `int(11)` | confirmed |
| `users.zona` shape | `enum('A'–'F') NULL` | confirmed |
| `keberangkatan.kloter` | `varchar(50) NULL` | confirmed |
| Entrypoint session guard | none today | confirmed in both files |
| DDL executed | none | none |
| `database/migrations.sql` / `database/schema.sql` | unchanged | unchanged (migration file still the 4 Jamaah tables only) |

### State after this batch

- Audit complete; Phase 1.1 checked off in `tasks.md`.
- Schema still 10 tables / 8 FKs; the new table exists only as a proposal.
- `git status` shows only the `docs/finance-simak/admin-leader/` tracking files.

### Open items

1. **Awaiting explicit user approval** for the `organization_transactions` DDL (Phase 1.2). Nothing in 1.3–1.7 may run before it.
2. After approval: append the block to `database/migrations.sql`, mirror it in `database/schema.sql`, apply locally, then build the seed and isolation evidence (1.3–1.7).

---

## Phase 1.3–1.5 — Approved DDL appended, mirrored, applied, and verified

**Date:** 2026-12-07
**Runtime:** MariaDB 10.4.32 (`C:\xampp\mysql\bin\mysql.exe`), database `simak_db`; scratch database `simak_schema_verify` (dropped afterwards).
**Scope:** `database/migrations.sql`, `database/schema.sql`, plus tracking docs. No `.php` change, no seed, no data write in `simak_db`.

### Files touched

| File | Change |
| ---- | ------ |
| `database/migrations.sql` | +55 / −0. New date-stamped block: `CREATE TABLE organization_transactions` + `ALTER TABLE … AUTO_INCREMENT`. Appended after the Jamaah finance section. |
| `database/schema.sql` | +47 / −0. New table block placed alphabetically after `landing_sections`, plus its index, `AUTO_INCREMENT`, and constraint sections. |
| `docs/finance-simak/admin-leader/tasks.md` | 1.2 approved; 1.3–1.5 checked off. |
| `docs/finance-simak/admin-leader/implementation-log.md` | This entry. |

### Applied DDL (as approved)

| Column | Type | Null | Notes |
| ------ | ---- | ---- | ----- |
| `id` | `int(11) unsigned` | no | `AUTO_INCREMENT`, PK |
| `reference_no` | `varchar(30)` | no | `uq_org_reference` |
| `zone` | `char(1)` | no | `A`–`F` |
| `type` | `enum('income','expense')` | no | drives `direction` |
| `amount_idr` | `bigint(20) unsigned` | no | never `FLOAT`/`DOUBLE` |
| `description` | `varchar(255)` | no | free text |
| `party_name` | `varchar(150)` | yes | source/recipient |
| `related_user_id` | `int(11)` | yes | signed FK → `users.id`, `ON DELETE SET NULL` |
| `occurred_at` | `datetime` | no | WIB business date/time |
| `status` | `enum('posted','pending','void')` | no | default `posted`; no `corrected` |
| `notes` | `varchar(255)` | yes | |
| `recorded_by` | `int(11)` | yes | signed FK → `users.id`, `ON DELETE SET NULL` |
| `created_at` / `updated_at` | `datetime` | no | `CURRENT_TIMESTAMP`, `ON UPDATE CURRENT_TIMESTAMP` |

Keys: `PRIMARY KEY (id)`, `UNIQUE KEY uq_org_reference (reference_no)`, `KEY idx_zone_date (zone, occurred_at)`, `KEY idx_type_status (type, status)`, `KEY fk_org_user (related_user_id)`, `KEY fk_org_actor (recorded_by)`; constraints `fk_org_user` and `fk_org_actor`. Engine `InnoDB`, `utf8mb4` / `utf8mb4_general_ci`.

Apply method: the appended block was extracted from `migrations.sql` and piped to `mysql.exe` (the earlier 4-table block is already applied and is not replayable as a whole). The block is additive only.

### Verification

Baseline captured **before** the DDL: `CHECKSUM TABLE` for all 10 existing tables, full `information_schema` column/index/FK snapshot, and row counts.

| Check | Expected | Result |
| ----- | -------- | ------ |
| Table created | 11 tables in `simak_db` | 11 |
| Foreign keys | 10 | 10 |
| Columns/types/nullability | Match the approved table | Match (`SHOW CREATE TABLE` + `information_schema`) |
| `id` | `int(11) unsigned AUTO_INCREMENT` | confirmed |
| `amount_idr` | `bigint(20) unsigned` | confirmed |
| `related_user_id` / `recorded_by` | signed `int(11)` NULL | confirmed |
| `status` default | `posted` | confirmed |
| Unique `reference_no` | duplicate rejected | errno 1062 `Duplicate entry 'ORG-SCRATCH-0001' for key 'uq_org_reference'` |
| Unknown `related_user_id` | FK rejected | errno 1452 `fk_org_user` |
| Unknown `recorded_by` | FK rejected | errno 1452 `fk_org_actor` |
| `ON DELETE SET NULL` | linked id becomes `NULL` after user delete | `310` → `NULL` (scratch DB only) |
| Defaults on insert | `status = posted`, `created_at` filled | `posted`, non-null |
| `schema.sql` re-import | 11 tables, 10 FKs, 0 errors | 11 / 10 |
| Scratch database | dropped afterwards | dropped |
| `CHECKSUM TABLE` on 10 existing tables | identical before vs after | identical (`users` 4201796024, `keberangkatan` 2731923509, `attendances` 402448775, `events` 1814920635, `landing_sections` 3603662873, `app_settings` 2010996451, `payment_items` 2942867016, `user_payment_obligations` 3542475513, `payment_transactions` 140080092, `exchange_rates` 3891002012) |
| Column/index/FK snapshot of existing tables | no change | identical diff after normalizing line endings and excluding the new table |
| Row counts | unchanged | `users` 180, `keberangkatan` 179, `attendances` 2, `events` 14, `landing_sections` 7, `app_settings` 1, `payment_items` 5, `user_payment_obligations` 5, `payment_transactions` 8, `exchange_rates` 1 |
| `git diff --numstat database/` | additions only | `55 0 database/migrations.sql`, `47 0 database/schema.sql` |
| `organization_transactions` in `simak_db` | empty, `AUTO_INCREMENT = 1` | 0 rows, 1 |

Constraint tests ran in a throwaway `simak_schema_verify` database created from `database/schema.sql`, so `simak_db` never received test rows or test users.

### State after this batch

- `simak_db`: 11 tables, 10 foreign keys; `organization_transactions` present and empty.
- The 6 legacy tables and 4 Jamaah finance tables are byte-identical in structure and data (checksums + snapshot diff + row counts).
- `migrations.sql` / `schema.sql` changes are strictly additive.
- No `.php` file, seed, or entrypoint was touched.

### Open items

1. Phase 1.6 — create `database/seeds/finance_organization.sql` (idempotent, zones A–F, posted/pending/void rows, multi-month spread) and record expectations.
2. Phase 1.7 — prove fixture isolation (checksums + row counts before/after, teardown, re-seed).
3. Phase 2 — shared controller foundation (only after Phase 1 is fully closed).

---

## Phase 1.6–1.7 — Deterministic organization seed applied, isolation proven

**Date:** 2026-12-07
**Runtime:** MariaDB 10.4.32 (`C:\xampp\mysql\bin\mysql.exe`), database `simak_db`, session time zone `SYSTEM` (WIB).
**Scope:** new `database/seeds/finance_organization.sql` + tracking docs. No `.php` change, no DDL, no write to any protected table.

### Files touched

| File | Change |
| ---- | ------ |
| `database/seeds/finance_organization.sql` | Created (new file, 0 deletions). 27 deterministic `organization_transactions` rows, runtime identity resolution, commented teardown, read-only self-check. |
| `docs/finance-simak/admin-leader/tasks.md` | 1.6 and 1.7 checked off. |
| `docs/finance-simak/admin-leader/implementation-log.md` | This entry; Phase 1 progress board updated. |

### Seed design

| Aspect | Decision |
| ------ | -------- |
| Target table | `organization_transactions` only. The 6 legacy and 4 Jamaah finance tables are never written. |
| Idempotency | Deterministic `reference_no` + `UNIQUE uq_org_reference` + `ON DUPLICATE KEY UPDATE` on every mutable column. Running the file twice leaves 27 rows and 0 duplicate references. |
| Identity resolution | `@admin_id` = `SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1`; `@jamaah_b` / `@jamaah_f` = lowest `users.id` with `role = 'user'` and that `zona`. No hardcoded ids, no user created. Resolved today: admin `1`, jamaah B `101`, jamaah F `117`. |
| Reference families | `ORG-2025-MMDD-NNNN` for the stable Jan–Sep 2025 fixture; `ORG-2026-MMDD-NNNN` for posted rows inside the current 6-month WIB window (2026-08/10/12) so design 01 `monthlyActivity` is non-empty on the 2026-12 baseline. `monthlyActivity` is date-relative by contract, so both families are required. |
| Zone coverage | Zones A–F each carry posted income **and** posted expense in 2025 and again in 2026. Zone E has no jamaah, so all its `related_user_id` values are `NULL` (no user fabricated). |
| Status coverage | 24 `posted`, 2 `pending` (C income 5000000, E expense 2500000), 1 `void` (D expense 3100000). Pending/void rows sit in 2025-07/2025-08 so they are outside every posted total but inside `transactionCount` / `totalTransactions`. |
| Optional links | `related_user_id` only on `ORG-2025-0210-0003` (zone B jamaah, `party_name` pulled from `users.nama_lengkap` by scalar subquery) and `ORG-2025-0610-0011` (zone F jamaah); every other row is `NULL`. `recorded_by` is `@admin_id` except `ORG-2025-0720-0013` and `ORG-2026-1204-0112`, kept `NULL` to exercise the `recordedBy: null` branch. |
| Teardown | Commented block, limited to `reference_no LIKE 'ORG-2025-%' OR reference_no LIKE 'ORG-2026-%'`, so API-created Phase 2 rows survive. |

### Expectations (self-check output, `simak_db`)

| Metric | Expected | Actual |
| ------ | -------- | ------ |
| Seeded rows / distinct references / duplicates | 27 / 27 / 0 | 27 / 27 / 0 |
| Rows by status (posted / pending / void) | 24 / 2 / 1 | 24 / 2 / 1 |
| Posted income | 156000000 | 156000000 |
| Posted expense | 67150000 | 67150000 |
| Posted balance | 88850000 | 88850000 |

Per-zone posted totals (`posted_income / posted_expense / posted_balance / any-status rows`):

| Zone | Income | Expense | Balance | Rows (any status) |
| ---- | ------ | ------- | ------- | ----------------- |
| A | 34000000 | 12150000 | 21850000 | 4 |
| B | 26200000 | 15650000 | 10550000 | 4 |
| C | 26000000 | 10800000 | 15200000 | 5 |
| D | 28600000 | 12900000 | 15700000 | 5 |
| E | 18900000 | 6500000 | 12400000 | 5 |
| F | 22300000 | 9150000 | 13150000 | 4 |

`monthlyActivity` (posted, date-relative window 2026-07…2026-12): 2026-08 income 17200000 / expense 6300000; 2026-10 income 18600000 / expense 7700000; 2026-12 income 12200000 / expense 4100000; 2026-07/09/11 zero-filled by the API.

2025 spread: one posted income + one posted expense per month Jan–Jun; pending in 2025-07 (C income, E expense); void in 2025-08 (D expense).

### Verification

| Check | Expected | Actual |
| ----- | -------- | ------ |
| Seed run #1 | 27 rows, all PASS anchors | 27 rows, 5/5 PASS |
| Seed run #2 (idempotency) | still 27 rows, 0 duplicates, no new `id` | 27 rows, `MAX(id)` unchanged, 0 duplicates |
| Teardown block executed | `organization_transactions` back to 0 rows | 0 rows |
| Re-seed after teardown | 27 rows, expectations re-confirmed | 27 rows, all 5 PASS anchors PASS |
| `CHECKSUM TABLE` on the 10 protected tables vs Phase 1.5 baseline | identical | identical: `app_settings` 2010996451, `attendances` 402448775, `events` 1814920635, `keberangkatan` 2731923509, `landing_sections` 3603662873, `users` 4201796024, `payment_items` 2942867016, `user_payment_obligations` 3542475513, `payment_transactions` 140080092, `exchange_rates` 3891002012 |
| Row counts before vs after | unchanged | `users` 180, `keberangkatan` 179, `attendances` 1, `events` 14, `landing_sections` 7, `app_settings` 1, `payment_items` 5, `user_payment_obligations` 5, `payment_transactions` 8, `exchange_rates` 1 (identical both sides) |
| Users / zones / obligations / transactions created or modified | none | none (checksums + counts prove it) |
| `git status` | only the new seed + tracking docs | `?? database/seeds/finance_organization.sql`; docs modified |

Note: the Phase 1.5 entry recorded `attendances` = 2 rows; the pre-seed measurement today is 1 row (`id` 44) while its checksum still equals the 1.5 baseline `402448775`. The difference predates 1.6 (captured before any seed write) and is a documentation artefact of the 1.5 entry, not a fixture side effect.

### State after this batch

- `simak_db`: 11 tables, 10 FKs; `organization_transactions` holds the 27 seeded rows and is **left applied** for Phase 2–4 testing.
- All 10 protected tables byte-identical to the Phase 1.5 baseline (checksums + row counts).
- No `.php`, DDL, migration, or schema change in this batch.

### Open items

1. Phase 2 — shared controller foundation (`controllers/AdminLeaderFinanceController.php`): envelope, session guard, scope resolver, validators, serializers, status normalizer.
2. Phase 4 verification must remember `monthlyActivity` is date-relative: re-seed (or accept an empty window) if the calendar moves beyond 2027-05.

---

## Phase 2.1–2.2 — Controller skeleton, response envelope, session guard, scope and capabilities

**Date:** 2026-12-07
**Runtime:** PHP 8.2.12 (CLI), MariaDB 10.4.32, database `simak_db` (`C:\xampp\mysql\bin\mysql.exe`).
**Scope:** one new file `controllers/AdminLeaderFinanceController.php`. No entrypoint wiring, no DDL, no schema change, no write to any protected table.

### Files touched

| File | Change |
| ---- | ------ |
| `controllers/AdminLeaderFinanceController.php` | Created (new file). Envelope, generic 500 branch, entrypoint-role guard, session guard, `capabilities` / `scope` builders, payload-free scope accessor. |
| `docs/finance-simak/admin-leader/tasks.md` | 2.1 and 2.2 checked off; the 2.2 Admin line annotated with the 2.3 strict-validation follow-up. |
| `docs/finance-simak/admin-leader/implementation-log.md` | This entry; Phase 2 progress board updated. |

### What changed

- **Constructor and requires (2.1).** `__construct($dbConnection)` stores the PDO handle. The file requires only `api/auth.php`, so `getAuthenticatedUser()` stays the single session authority.
- **`respond($statusCode, $statusText, $message, $data = null, $errors = null)`.** `200` always carries `data` (`null` → `[]`); `400` carries `errors` only when a non-empty map is passed; `401`/`500` carry `status` + `message` only. Encoding flags are `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`, then `exit()`.
- **`respondServerError($context, Throwable $exception)`.** Writes `"<context>: <message>"` to `error_log` and answers `500` `{"status":"error","message":"Terjadi kesalahan pada server. Silakan coba lagi."}`; no SQL, table, or stack text reaches the client.
- **Entrypoint role (2.2).** `resolveEntrypointRole()` maps `basename($_SERVER['SCRIPT_FILENAME'] ?? $_SERVER['SCRIPT_NAME'])` to `admin.php` → `admin` and `leader.php` → `leader`. Any other mount point fails closed with the generic `500` envelope plus an `error_log` line, so a mis-mounted controller can never guess a role.
- **Session guard.** `requireSessionRole($expectedRole)` calls `getAuthenticatedUser($this->conn)` first; no/expired session or a deleted user → `401` `Sesi login tidak valid, silakan login kembali.`; a role mismatch answers `401` `Endpoint ini hanya dapat diakses oleh admin.` on `admin.php` or `Endpoint ini hanya dapat diakses oleh leader.` on `leader.php`.
- **Payload-free accessor.** Public `getFinanceContext($data)` returns `['user' => <session row>, 'role' => 'admin'|'leader', 'capabilities' => [...], 'scope' => [...]]`. Every Phase 4/5 action must call it before reading a body field or running a query. Body `leader_id`, `user_id`, `zone`, and `batch` are never used to identify the caller.
- **`capabilities` (contract §6.1).** Admin `{role:"admin", canManage:true, canViewAllZones:true, canViewAuditLog:true, writeActionsEnabled:false}`; Leader `{role:"leader", canManage:false, canViewAllZones:false, canViewAuditLog:false, writeActionsEnabled:false}`.
- **`scope` (contract §6.2).** Admin: `zone`/`batch` read from the body, trimmed, `all` default, `zoneLocked:false`, `batchLocked:false`. Leader: `zone` from `$_SESSION['zona']` (refreshed from `users.zona`), `batch` from `$_SESSION['batch']` only → `all` today with `batchLocked:false` (D3), `zoneLocked:true`; blank `zona` → `401` `Akun leader belum memiliki zona yang ditetapkan. Hubungi admin.` A non-`all` session batch would set `batchLocked:true`.
- **Deferred by design.** `readAdminScopeValue()` currently only normalizes to a trimmed string so downstream SQL always receives a string; the strict zone/batch `400` validation is Phase 2.3, as are the serializers (2.4) and the status normalizer (2.5). No action methods exist yet, so no query can run before scope resolution.

### Verification

Temporary CLI harness in the OS temp directory (one PHP process per case because `respond()` exits), removed afterwards; the session file `sess_simakfinancetest` was deleted too.

| Check | Expected | Actual |
| ----- | -------- | ------ |
| `php -l controllers/AdminLeaderFinanceController.php` | no syntax errors | `No syntax errors detected` |
| No session, `admin.php` | `401` `/ Sesi login tidak valid, silakan login kembali.` | match |
| Admin session on `leader.php` | `401` `/ Endpoint ini hanya dapat diakses oleh leader.` | match |
| Leader session on `admin.php` | `401` `/ Endpoint ini hanya dapat diakses oleh admin.` | match |
| Unrecognized entrypoint (`other.php`) | generic `500`, no data/errors | match, cause only in `error_log` |
| Leader with blank `zona` (guard exercised directly) | `401` `/ Akun leader belum memiliki zona yang ditetapkan. Hubungi admin.` | match |
| Admin, empty body | `capabilities` all-true + `writeActionsEnabled:false`; `scope {zone:"all",batch:"all",zoneLocked:false,batchLocked:false}` | match |
| Admin, body `{zone:"A", batch:" 14 "}` | `scope {zone:"A",batch:"14",... unlocked}` | match (batch trimmed) |
| Leader (id 296, zona `F`), body `{zone:"B", batch:"99"}` | `scope {zone:"F",batch:"all",zoneLocked:true,batchLocked:false}` | match — body filters ignored |
| Leader + `$_SESSION['batch']="14"` (builder exercised directly) | `scope {zone:"F",batch:"14",zoneLocked:true,batchLocked:true}` | match |
| Envelope `200` with `data: null` | `{"status":"success","message":"…","data":[]}` | match |
| Envelope `400` | `status:"failed"` + exactly one `errors` key | match (`errors.perPage`) |
| Envelope `401` | no `data`, no `errors` | match |
| Envelope `500` | generic Indonesian message, cause on stderr/`error_log` | match |
| `CHECKSUM TABLE` on the 10 protected tables | unchanged vs Phase 1 baselines | identical (`app_settings` 2010996451, `attendances` 402448775, `events` 1814920635, `keberangkatan` 2731923509, `landing_sections` 3603662873, `users` 4201796024, `payment_items` 2942867016, `user_payment_obligations` 3542475513, `payment_transactions` 140080092, `exchange_rates` 3891002012) |
| Temp harness / session file removed | 0 leftovers in repo or `C:\xampp\tmp` | 0 |
| `git status --porcelain` | only the new controller + tracking docs | `?? controllers/AdminLeaderFinanceController.php` + docs |

### State after this batch

- `controllers/AdminLeaderFinanceController.php` exists with the envelope, session guard, entrypoint role, and `capabilities` / `scope` builders; no action is routed and no endpoint is wired.
- `api/admin.php`, `api/leader.php`, `api/user.php`, `controllers/JamaahFinanceController.php`, `api/auth.php`, `database/` are byte-identical; `simak_db` is byte-identical (checksums above).
- `simak_db` still 11 tables / 10 FKs, with the 27 seeded `organization_transactions` rows left applied for later phases.

### Open items

1. Phase 2.3 — strict input validators (bounded int, search, enum, zone, batch, period, ISO date, pagination, `userId`, `transactionLimit`, `startDate` ≤ `endDate`), replacing the temporary lenient `readAdminScopeValue()` normalization.
2. Phase 2.4 — `SET time_zone = '+07:00'` plus `formatWibTimestamp()`, `formatDateOnly()`, `nullIfBlank()`, `toIdrInt()`, `toDecimalFloat()`.
3. Phase 2.5 — role/all/zone/effective-status constants, `normalizeTransactionStatus()`, effective-row predicates.
4. Phase 4/5 actions must call `getFinanceContext($data)` first and echo its `capabilities` / `scope` on every `200`.

---

## Phase 2.3–2.5 — Strict validators, WIB/IDR serializers, status authority

**Date:** 2026-12-07
**Runtime:** PHP 8.2.12 (CLI), MariaDB 10.4.32, database `simak_db` (`C:\xampp\mysql\bin\mysql.exe`).
**Scope:** `controllers/AdminLeaderFinanceController.php` only. No entrypoint wiring, no DDL, no schema change, no write to any protected table.

### Files touched

| File | Change |
| ---- | ------ |
| `controllers/AdminLeaderFinanceController.php` | Replaced the lenient admin scope normalization with the strict validator set; added the WIB/IDR serializer section, the status authority section, and the cross-zone guard helper. |
| `docs/finance-simak/admin-leader/tasks.md` | 2.3–2.5 checked off; the stale 2.2 annotation updated. |
| `docs/finance-simak/admin-leader/implementation-log.md` | This entry; progress board and header status updated. |

### What changed — 2.3 validators

- `collectError($errors, $field, $message)` keeps only the first offending field; `assertValidInput($errors)` answers the contract §4.2 envelope: `{"status":"failed","message":"Parameter permintaan tidak valid.","errors":{...one key...}}`.
- `getFinanceContext($data, &$errors = null)` now validates admin `zone` / `batch` inside `buildScope()` and shares the collector with the action, so the scope exists before any query and the action only reports one `400` at the end. Leader bodies are still never read for `zone` / `batch`.
- Signature/semantics: `validateBoundedInt($data,$field,$default,$min,$max,$message,&$errors)` accepts true integers, integral floats, and digit-only strings, and rejects booleans, arrays, fractions, and out-of-range values (falls back to the default so the caller never queries with it). `validateSearch` → trimmed string, ≤100 chars. `validateEnum` → exact list match. `validateZone` → `all` or `A`–`F` (case-sensitive). `validateBatch` → `all` or trimmed text ≤20 chars (numeric scalars coerced). `validatePeriod` → `all`, `YYYY-MM`, `YYYY-Q1`–`YYYY-Q4`, year 1900–2100. `validateIsoDate($data,$field,$message,&$errors)` → `all` or a real calendar date via `checkdate()` (`2025-02-30` rejected). `validateDateRange()` → error on `startDate` when `startDate > endDate`. `validatePagination()` → `page` ≥1, `perPage` 5–50. `validateRecentLimit()` → default 5, 1–20. `validateTransactionLimit()` → default 20, 1–50. `validateUserId()` → required integer ≥1, returns `0` when invalid. Omitted/`null`/`""` always means the default; `all` means no filter.
- Every message is a class constant copied verbatim from contract §8 (`MSG_ZONE`, `MSG_BATCH`, `MSG_PERIOD`, `MSG_START_DATE`, `MSG_END_DATE`, `MSG_DATE_RANGE`, `MSG_PAGE`, `MSG_PER_PAGE`, `MSG_RECENT_LIMIT`, `MSG_TRANSACTION_LIMIT`, `MSG_USER_ID`, `MSG_SEARCH_TEXT`, `MSG_SEARCH_LENGTH`, `MSG_TYPE_ORGANIZATION`, `MSG_TYPE_HISTORY`, `MSG_STATUS_JAMAAH`, `MSG_STATUS_HISTORY`).
- `requireLeaderZoneMatch($scope, $jamaahZone)` implements the §8 cross-zone `401` (`Anda tidak memiliki akses ke data di luar zona Anda.`); it is a no-op for an unlocked (admin) scope and is consumed by Phase 3.2.
- Filter enums are centralized: `OBLIGATION_STATUSES`, `ORGANIZATION_TYPES`, `HISTORY_TYPES`, `HISTORY_STATUSES`.

### What changed — 2.4 serializers

- `prepareFinanceSession()` runs `SET time_zone = '+07:00'` once per request (guarded by `$financeSessionPrepared`).
- `formatWibTimestamp()` → `Y-m-d\TH:i:sP` in `+07:00` (a date-only input renders `T00:00:00+07:00`); blank / `0000-00-00` / unparsable → `null`. `formatDateOnly()` → `YYYY-MM-DD` or `null`. `nullIfBlank()` → `null` for `""`/whitespace. `toIdrInt()` → `int` + safe-integer assert (negative allowed for `balance`). `toDecimalFloat($value,$precision)` → rounded float or `null`. `toPercentage($part,$whole)` → 0–100 with 1 decimal, `0.0` when the whole is 0.

### What changed — 2.5 status authority

- Constants: raw payment statuses (`verified`/`pending`/`rejected`), raw organization statuses (`posted`/`pending`/`void`, no `corrected` enum value), display statuses (`posted`/`pending`/`corrected`/`cancelled`), derived obligation statuses (`paid`/`partial`/`unpaid`), plus the D6 maps `JAMAAH_STATUS_MAP` and `ORGANIZATION_STATUS_MAP`.
- `normalizeTransactionStatus($source, $raw, $hasCorrection = false)` — D6 map; `corrected` is derived only when the caller passes `$hasCorrection = true` for a row that still normalizes to `posted`, so Phase 1 output never contains `corrected`. Unknown raw values fail closed to `cancelled` (never count toward money).
- `normalizeObligationStatus($amount, $paidAmount, $storedStatus, $statusNote)` — D2 override first (`status = 'paid'` with a non-blank `status_note`), then verified-only ratio: nothing paid → `unpaid`, below amount → `partial`, at/above → `paid`.
- `normalizeJamaahAggregateStatus(array $obligations)` — contract §9.4 (all paid → `paid`; any `partial` or any `paidAmount > 0` → `partial`; else `unpaid`).
- Effective-row predicates: `isEffectiveTransactionStatus()` (`posted`/`corrected`), `isEffectiveJamaahPaymentStatus()` (`verified`), `isEffectiveOrganizationStatus()` (`posted`).

### Verification

Temporary CLI harness in the OS temp directory (one PHP process per case because `respond()` exits), removed afterwards; `sess_simakfinancetest` deleted too.

| Validator | Accepted (value, no error) | Rejected (error key + exact message) |
| --------- | -------------------------- | ------------------------------------ |
| `zone` | absent/`""` → `all`; `all`; `A`; `F` | `a`, `G`, `5`, `["A"]` → `zone harus 'all' atau salah satu dari A, B, C, D, E, F.` |
| `batch` | absent → `all`; `" 14 "` → `14`; `14` → `14`; `all`; 20 chars | 21 chars, `["14"]` → `batch harus 'all' atau berupa teks maksimal 20 karakter.` |
| `search` | absent → `""`; `"  ahmad  "` → `ahmad`; 100 chars; `42` → `"42"` | 101 chars → `search maksimal 100 karakter.`; `true` → `search harus berupa teks.` |
| `period` | `2025-05`; `2025-Q4`; `2025-01`; `1900-01`; `2100-Q4` | `2025-13`, `2025-Q5`, `1899-12`, `2101-Q1`, `2025-5`, `["2025-05"]` → `period harus 'all', format YYYY-MM, atau YYYY-Q1 sampai YYYY-Q4.` |
| `startDate`/`endDate` | `2025-05-14`; absent → `all` | `2025-02-30`, `2025-5-1`, `20250514` → `startDate harus 'all' atau tanggal berformat YYYY-MM-DD.` |
| date range | equal dates; one side `all` | `2025-06-01` → `2025-05-01` → `startDate tidak boleh melebihi endDate.` |
| `page`/`perPage` | `3`/`50`; `"12"` → `12`; defaults `1`/`10` | `0`, `-2`, `1.5`, `true` → `page harus bilangan bulat minimal 1.`; `4`, `51` → `perPage harus bilangan bulat antara 5 dan 50.` |
| `recentLimit` | default `5`; `20` | `0`, `21` → `recentLimit harus bilangan bulat antara 1 dan 20.` |
| `transactionLimit` | default `20`; `50` | `0`, `51` → `transactionLimit harus bilangan bulat antara 1 dan 50.` |
| `userId` | `42`, `"42"` → `42` | missing, `0`, `-1`, `1.2` → `userId harus bilangan bulat positif.` |
| enums | `income`; `corrected` (history status) | `pemasukan` (org type); `posted` for jamaah status |

| Integration / serializer / status check | Expected | Actual |
| --------------------------------------- | -------- | ------ |
| `getFinanceContext` admin `{zone:"G", batch:21 chars}` | scope falls back to `all`/`all` + one `zone` error | match |
| `getFinanceContext` admin `{zone:"B", batch:" 14 "}` | scope `B`/`14`, no errors | match |
| `getFinanceContext` leader + invalid body `{zone:"G", batch:21 chars}` | body ignored, scope `F`/`all`, no errors | match |
| `assertValidInput` with one error | `400` `failed` + `Parameter permintaan tidak valid.` + single `errors.zone` | match |
| `requireLeaderZoneMatch` leader F vs jamaah B | `401` `Anda tidak memiliki akses ke data di luar zona Anda.` | match |
| `requireLeaderZoneMatch` F vs F; admin unlocked | passes through | match |
| `prepareFinanceSession` ×2 | `@@session.time_zone = +07:00` | `+07:00` |
| `formatWibTimestamp('2025-05-14 14:22:00')` | `2025-05-14T14:22:00+07:00` | match |
| `formatWibTimestamp('2025-06-14')` | `2025-06-14T00:00:00+07:00` | match |
| `formatWibTimestamp('   ')` / `0000-00-00 00:00:00` | `null` | `null` |
| `nullIfBlank('   ')` / `nullIfBlank('  x ')` | `null` / `x` | match |
| `toIdrInt('45000000')` | int, JSON `{"amount":45000000}` | integer, unquoted |
| `toIdrInt('-500')` | int, JSON `{"balance":-500}` | integer, unquoted |
| `toDecimalFloat('3529.416',2)` / `('4250.12344',4)` | `3529.42` / `4250.1234` | match |
| `toDecimalFloat('abc',2)` | `null` | `null` |
| `toPercentage(55000000,55000000)` / `(35000000,55000000)` / `(0,0)` | `100` / `63.6` / `0` | match |
| `normalizeTransactionStatus` jamaah | `verified→posted`, `pending→pending`, `rejected→cancelled` | match |
| `normalizeTransactionStatus` organization | `posted→posted`, `pending→pending`, `void→cancelled`, `mystery→cancelled` | match |
| `normalizeTransactionStatus(..., true)` | `posted→corrected`, `void→cancelled` | match |
| `normalizeObligationStatus` | `(55M,0)→unpaid`, `(55M,35M)→partial`, `(55M,55M)→paid`, `(55M,60M)→paid` | match |
| `normalizeObligationStatus` D2 | `(55M,10M,'paid','note')→paid`; note `null`/blank → `partial` | match |
| `normalizeJamaahAggregateStatus` | `[]→unpaid`, all paid → `paid`, paid+unpaid → `partial`, all zero → `unpaid` | match |
| `isEffectiveTransactionStatus` / raw predicates | `posted/corrected` true, `pending/cancelled` false; `verified` true, `rejected` false; org `posted` true, `void` false | match |
| Live `simak_db` row cross-check (read-only) | latest `payment_transactions` `pending` → `pending`, amount `1500000` int, `paidAt` `2024-12-05T13:10:00+07:00`, not effective; `void` org row → `cancelled`, `3100000`, `2025-08-15T16:30:00+07:00`, not effective; `NOW()` = `2026-12-07 14:49:05` WIB | match |
| `php -l controllers/AdminLeaderFinanceController.php` | no syntax errors | `No syntax errors detected` |
| Grep `INSERT|UPDATE|DELETE|REPLACE|CREATE|DROP|ALTER|TRUNCATE` | 0 matches | 0 |
| Grep `number_format`, `"Rp"`, `rtrim`, `$data['user_id']`/`$data['leader_id']` | 0 matches | 0 |
| `CHECKSUM TABLE` on the 10 protected tables | unchanged vs Phase 1 baselines | identical (`app_settings` 2010996451, `attendances` 402448775, `events` 1814920635, `keberangkatan` 2731923509, `landing_sections` 3603662873, `users` 4201796024, `payment_items` 2942867016, `user_payment_obligations` 3542475513, `payment_transactions` 140080092, `exchange_rates` 3891002012) |
| Temp harness / session file removed | 0 leftovers | 0 |
| `git status --porcelain` | only the controller + tracking docs | controller modified; docs modified |

### State after this batch

- Phase 2 is complete: `controllers/AdminLeaderFinanceController.php` owns the envelope, session/entrypoint guard, strict validators, WIB/IDR serializers, and the status/effective-row authority. No action is routed; `api/admin.php`, `api/leader.php`, `api/user.php`, `controllers/JamaahFinanceController.php`, `api/auth.php`, and `database/` are untouched.
- `simak_db` is byte-identical (checksums above); 11 tables / 10 FKs; the 27 seeded `organization_transactions` rows remain applied.
- Row-shape normalizers (`Obligation`, `AdminTransaction`, `OrganizationTransaction`, `LedgerRow`) are intentionally **not** in Phase 2 — they are 3.2–3.4 and must compose the primitives added here.

### Open items

1. Phase 3.1 — scoped jamaah aggregate query using `(:zone = 'all' OR u.zona = :zone)`, the D2 batch subquery, and `u.zona = :session_zone` for leaders.
2. Phase 3.2–3.4 — row normalizers and the ledger merge, reusing `normalizeObligationStatus()`, `normalizeJamaahAggregateStatus()`, `normalizeTransactionStatus()`, `formatWibTimestamp()`, and `toIdrInt()`; call `requireLeaderZoneMatch()` before returning a detail payload.
3. Phase 4/5 actions must call `getFinanceContext($data, $errors)` first, validate their remaining fields into the same `$errors`, then `assertValidInput($errors)`, and echo `capabilities` / `scope` on every `200`.



## Phase 3.1/3.3/3.5 + 4.1/5.1 — First shared read-model batch and the two read actions

**Date:** 2026-12-07
**Runtime:** PHP 8.2.12 CLI (`C:/xampp/php/php.exe`), MariaDB `simak_db` via `mysql.exe`; no Apache request (actions called directly, Phase 6 wiring still pending)
**Scope:** `controllers/AdminLeaderFinanceController.php` plus the two tracking docs. No entrypoint, schema, seed, or non-finance file was touched.

### Files touched

| File | Change |
| ---- | ------ |
| `controllers/AdminLeaderFinanceController.php` | Added `getFinanceOverview()`, `getOrganizationFinance()`, `withoutBatchFilter()`, the shared query helpers, the organization read model, `buildPilgrimSummary()`, `buildMonthlyActivity()`, the `LedgerRow` mappers/merge, and `buildZoneFilterOptions()`. |
| `docs/finance-simak/admin-leader/tasks.md` | Ticked 3.3, 4.1, 5.1; added batch notes to 3.1, 3.4, 3.5 describing exactly what landed and what stays open. |
| `docs/finance-simak/admin-leader/implementation-log.md` | This entry; progress board rows 3–5 updated. |

### What changed

**Actions (both roles, session-scoped).** `getFinanceOverview()` resolves the caller and scope through `getFinanceContext()` *before* any payload field is read, then validates only `recentLimit` (default `5`, integer `1–20`). `getOrganizationFinance()` strips `batch` (`withoutBatchFilter()`) so an action with no kloter filter neither validates nor echoes one, then validates `search`, `type`, `zone`, `period`, `page`, `perPage`. Validation order stays zone-first (`zone`/`batch` are collected by `getFinanceContext()` → `buildScope()` before the action fields), and `assertValidInput()` still returns the first offending field only.

**Money separation.** `pilgrimSummary` is built from `buildPilgrimSummary()`: `users` → `user_payment_obligations` → a subquery that pre-aggregates `payment_transactions WHERE status = 'verified'` per obligation. Pre-aggregating before the join is what makes `totalPaid` impossible to inflate; no `payment_items` join exists in the aggregate, so an inactive item (BR-09) cannot drop a row. The D2 override (`status = 'paid'` with a non-blank `status_note`) is applied per obligation through `normalizeObligationStatus()`, then the jamaah aggregate through `normalizeJamaahAggregateStatus()`. `organizationSummary` reads `organization_transactions` only and sums `posted` rows, so pilgrim money can never become organization income (BR-01/BR-13/BR-14). `batch` narrows only `pilgrimSummary`, via the D2 `ORDER BY (status_jamaah = 'aktif') DESC, id DESC LIMIT 1` subquery.

**Organization read model.** One predicate builder (`buildOrganizationWhere()`) feeds the summary, the page, and the period list. Filters append in a fixed order — zone scope, `type`, WIB `period` half-open range (`resolvePeriodBounds()`), literal `search` — and every value is bound by name. `search` escapes `\`, `%`, `_` (`buildLikePattern()`) and uses `LIKE … ESCAPE '\'` with a distinct parameter per column, so `%` and `_` match literally. `summary` ignores filters; `filteredSummary`, `items`, and `pagination` follow them. `transactionCount` counts rows of any status; money counts `posted` only. `void` normalizes to `cancelled` via the Phase 2 authority, never by string rewrite.

**Window, ordering, and options.** `buildMonthlyActivity()` anchors to the current WIB month (never the PHP default zone), emits exactly six ascending zero-filled months, and reads organization rows only. `recentTransactions` fetches `recentLimit` rows from each source, maps both to the §6.6 `LedgerRow`, sorts `occurredAt DESC, id DESC`, and slices; any status is included per contract §7.1. `filterOptions.zones` is A–F for an admin and the locked session zone for a leader; `filterOptions.periods` is `DISTINCT DATE_FORMAT(occurred_at, '%Y-%m')` descending from the scoped rows. `pagination.totalPages` is `0` when `total = 0`, and a page past the last row returns `items: []`.

### Verification

Temporary CLI harness (one PHP process per case because `respond()` exits), removed afterwards together with its session files. Every case ran against the applied `simak_db` seed.

| Case | Expected | Actual |
| ---- | -------- | ------ |
| Admin overview defaults | `pilgrimSummary` 58,000,000 / 37,000,000 / 21,000,000, 63.8%, 1 jamaah partial | match; org 156,000,000 / 67,150,000 / 88,850,000 |
| `monthlyActivity` | 6 entries 2026-07 … 2026-12, org only | match (2026-08 17.2M/6.3M, 2026-10 18.6M/7.7M, 2026-12 12.2M/4.1M) |
| Admin `zone: "A"` | pilgrim unchanged, org 34,000,000 / 12,150,000 / 21,850,000 | match; recent list includes `SEED-TRX-2025-0006` (jamaah source merged) |
| Admin `zone: "B"` | pilgrim 0 (no obligations in B), org 26,200,000 / 15,650,000 / 10,550,000 | match |
| Admin `batch: "14"` | `pilgrimSummary` narrowed to 0 (user 43's kloter is blank → D2 `null`), org totals unchanged | match |
| `recentLimit` 1 / 20 | slice 1 / 20 rows, same order | match |
| `recentLimit` `0` / `21` / `1.5` | `400`, `recentLimit harus bilangan bulat antara 1 dan 20.` | match |
| `zone: "G"`, 21-char `batch` | `400`, one error key | match |
| Org defaults | `summary` = `filteredSummary`, 27 rows, `totalPages` 3 | match; `items` 10, first `ORG-2026-1204-0112` |
| Org `perPage: 50` / `page: 4` | 27 items / `items: []` with `totalPages: 3` | match |
| Org `type: "expense"` | filtered 0 / 67,150,000 / −67,150,000, 14 rows | match (negative balance preserved as int) |
| Org `period: "2025-Q1"` / `"2026-12"` | 6 rows 58M/27.7M / 4 rows 12.2M/4.1M | match |
| Org `search: "manasik"` | 7 rows, 27M/29.1M/−2.1M | match |
| Org `search: "%"` and `"_"` | literal, 0 rows (no wildcard behaviour) | match |
| Org `search: "' OR 1=1 --"` / `"\\"` | literal, 0 rows, no SQL error | match |
| Org `zone: "B"` | 4 rows, 26.2M/15.65M/10.55M, `filterOptions.periods` 2 | match |
| Org `batch: "zzz"` | stripped: scope `batch: "all"`, 27 rows | match |
| Org invalid `type` / `period` / `page` / `perPage` / `zone` | `400` with the exact §8 message | match |
| Leader 296 overview with body `zone: "B"`, `batch: "14"` | scope `F` / `all`, `zoneLocked: true`; org 22.3M/9.15M/13.15M | match |
| Leader org defaults / body `zone: "A"` | scope `F`, 4 rows, `filterOptions.zones` `["F"]` | match |
| Leader overview with body `zone: "G"` | ignored, `200` | match |
| Admin session on `leader.php` / leader on `admin.php` / no session | `401` role message / `401` role message / `401` session message | match |
| `recentTransactions` any status | zone C shows `pending`; zone D shows `void` → `cancelled` | match |
| `php -l controllers/AdminLeaderFinanceController.php` | no syntax errors | `No syntax errors detected` |
| Grep `INSERT|UPDATE|DELETE|REPLACE|CREATE|DROP|ALTER|TRUNCATE` | 0 matches | 0 |
| Grep `number_format`, `"Rp"`, `rtrim`, `$data['user_id']`, `$data['leader_id']` | 0 matches | 0 |
| `CHECKSUM TABLE` on the 10 protected tables | unchanged vs Phase 1 baseline | identical (all 10 values match) |
| Temp harness / session files removed | 0 leftovers | removed |
| `git status --porcelain` | controller + 2 tracking docs only | `M controllers/AdminLeaderFinanceController.php`, `M docs/.../tasks.md`, `M docs/.../implementation-log.md` |

### State after this batch

- Two actions are callable and contract-shaped for both roles: `get_finance_overview` (§7.1) and `get_organization_finance` (§7.4). Nothing is routed yet — `api/admin.php` and `api/leader.php` are byte-identical, so the actions are only reachable through Phase 6.
- The shared read model now owns: named-parameter execution, WIB period bounds, escaped literal search, the organization predicate/summary/page/period readers, the pre-aggregated pilgrim summary, the 6-month matrix, and the `LedgerRow` mappers/merge.
- `simak_db` is byte-identical: all 10 protected-table checksums match, and the 27 seeded `organization_transactions` rows are unchanged (no writes were executed).
- The remaining `Obligation` / `AdminTransaction` detail normalizers (3.2), the jamaah list query (4.2), and the merged-history filters/pagination (3.4/5.3) are still open.

### Open items

1. Phase 3.2 — `Obligation` and `AdminTransaction` detail normalizers, plus the leader cross-zone check before the detail payload is returned.
2. Phase 4.2 — jamaah list query reusing the 3.1 aggregate, with `filterOptions.batches` derived from scoped rows.
3. Phase 5.2/5.3 — zone summary (zero-filled A–F) and the merged history list with `search`/`type`/`status`/date-range filters and its own summaries.
4. Phase 6 — additive `case` blocks + `require_once` on both entrypoints; until then the two new actions have no HTTP route.

---

## Phase 3.1/3.2/3.5 + 4.2/4.3 — Jamaah read model and the two jamaah read actions

**Date:** 2026-12-08
**Runtime:** PHP 8.2.12 CLI (`C:/xampp/php/php.exe`), MariaDB 10.4.32 `simak_db` plus a throwaway `simak_b2_verify` copy (dropped afterwards); no Apache request, no entrypoint wiring
**Scope:** `controllers/AdminLeaderFinanceController.php` plus the two tracking docs. No DDL, no seed, no entrypoint, no non-finance controller, and no write to any protected table.

### Files touched

| File | Change |
| ---- | ------ |
| `controllers/AdminLeaderFinanceController.php` | Added `getJamaahPaymentSummary()`, `getJamaahPaymentDetail()`, the jamaah aggregate read model (`buildRoleScope()`, `jamaahObligationStatusSql()`, `buildJamaahAggregateRowsSql()`, `fetchJamaahAggregateSummary()`, `fetchJamaahAggregatePage()`, `normalizeJamaahPaymentRow()`, `buildJamaahSummaryBlock()`, `fetchJamaahBatchOptions()`) and the detail read model (`fetchJamaahIdentity()`, `fetchJamaahObligations()`, `buildJamaahDetailSummary()`, `fetchJamaahTransactions()`, `normalizeAdminTransactionRow()`, `countJamaahTransactions()`). Added `MSG_JAMAAH_NOT_FOUND`. |
| `docs/finance-simak/admin-leader/tasks.md` | 3.1, 3.2, 3.5, 4.2, 4.3 checked off with batch notes. |
| `docs/finance-simak/admin-leader/implementation-log.md` | This entry; header status and progress board rows 3–4 updated. |

### What changed — 3.1 / 3.5 jamaah aggregate

- **One scoped aggregate.** `buildJamaahAggregateRowsSql()` is the only jamaah list query: `users` → `user_payment_obligations` → `payment_items` (no `is_active` filter, BR-09) → a subquery that pre-aggregates `verified` `payment_transactions` per obligation. The inner level groups per jamaah (`total_obligation`, `total_paid`, `total_items`, `paid_items`, `partial_items`, `touched_items`, `last_payment_at`); the middle level derives `unpaid_items`, `aggregate_status` and the D2 `batch_key`.
- **D2 batch.** `(SELECT k.kloter FROM keberangkatan k WHERE k.user_id = u.id ORDER BY (k.status_jamaah = 'aktif') DESC, k.id DESC LIMIT 1) AS batch_key`, filtered on the derived column, never on a body value.
- **Status parity.** `jamaahObligationStatusSql()` reproduces `normalizeObligationStatus()`: stored `paid` + non-blank `status_note` wins, then `paid <= 0 → unpaid`, `paid < amount → partial`, otherwise `paid`. Aggregate status: all items paid → `paid`; any partial or any paid amount → `partial`; else `unpaid`.
- **Scope before LIMIT.** `u.role = 'user'` and `u.zona = :zoneFilter` (when the resolved zone is not `all`) run in SQL; `buildRoleScope()` resets an admin's `zone`/`batch` to `all` for the unfiltered header cards while a locked leader keeps the session zone. Search (`full_name`, `nomor_porsi`, escaped `LIKE … ESCAPE '\'`), `status`, and the D2 batch narrow the derived rows.
- **`filterOptions.batches`.** `DISTINCT batch_key` over the scoped aggregate, blanks dropped, `strnatcmp` order; never hardcoded. `filterOptions.zones` reuses `buildZoneFilterOptions()`.

### What changed — 3.2 / 4.3 detail

- **Identity.** `fetchJamaahIdentity()` reads `id`, `nama_lengkap`, `nomor_porsi`, `zona` and the D2 `batch_key` for `role = 'user'` only; missing ids answer `400` `{"errors":{"userId":"Jamaah tidak ditemukan."}}` (the contract catalogue has no entry for this case, kept inside the standard `400` envelope).
- **Obligations (§6.7).** Verified per-obligation pre-aggregate, `payment_items` joined without `is_active`, `normalizeObligationStatus()` applied, `lastPaymentAt` only when a verified amount exists, `ORDER BY o.id ASC`.
- **Transactions (§6.8).** `paid_at DESC, id DESC`, `LIMIT :rowLimit`; `status` normalized with the D6 map; `currency` always `IDR`; `originalCurrency` / `originalAmount` / `exchangeRate` / `exchangeRateDate` copied from the frozen snapshot and `null` for IDR-only rows; `recordedBy` from a LEFT JOIN actor.
- **Summary and totals.** `totalPaid` is the sum of the obligations' verified `paidAmount`; `nextDueDate` is the earliest deadline among non-paid obligations; `totalItems = paidItems + partialItems + unpaidItems`; `transactionsTotal` is a separate `COUNT(*)` independent of `transactionLimit`.
- **Cross-zone guard.** `requireLeaderZoneMatch()` runs after identity lookup and before any obligation or transaction read → `401` `Anda tidak memiliki akses ke data di luar zona Anda.`

### Verification

Temporary CLI harness in the OS temp directory (one process per case because `respond()` exits), removed with its two session files and the scratch database. `simak_db` was read-only throughout; multi-jamaah ordering, batch options, and leader `filterOptions.batches` were proven on a throwaway copy.

| Case | Expected | Actual |
| ---- | -------- | ------ |
| Admin summary defaults | `58,000,000 / 37,000,000 / 21,000,000`, 63.8%, 1 jamaah partial | match; identity to `get_finance_overview` `pilgrimSummary` |
| Admin `zone: "A"` | `summary` unchanged, filtered 1 row | match |
| Admin `zone: "B"` | `summary` unchanged (role scope), filtered 0, `items: []`, `totalPages: 0` | match |
| Admin `batch: "14"` | `summary` unchanged, filtered 0 (kloter blank → `null`) | match |
| Admin `status: paid` / `unpaid` | filtered 0; `summary` unchanged | match |
| Admin `search` `"mayong"` and `"1234567890"` | 1 row, case-insensitive over name and nomor porsi | match |
| Admin `search` `"%"`, `"_"`, `"\""`, `"' OR 1=1 --"` | literal, 0 rows, no SQL error | match |
| Admin `perPage: 5, page: 2` | `items: []` with `total: 1`, `totalPages: 1` | match |
| Invalid `status` / `page` / `perPage` / `zone` / `batch` / `search` | `400` + exact §8 message on that field | match (6/6) |
| Detail default `userId: 43` | 5 obligations, `paidItems 1`, `partialItems 2`, `unpaidItems 2`, `nextDueDate 2025-04-14`, `transactionsTotal 8` | match |
| D2 override (obligation 11) | `status: paid`, `remainingAmount: 2500000` | match |
| Inactive item (id 10) | obligation present, not filtered | match |
| Transactions order / limit | `paid_at DESC, id DESC`; `transactionLimit 1` → 1 row, 50 → 8 rows, `transactionsTotal 8` unchanged | match |
| Frozen FX (transaction 18) | `SAR`, `1020.41`, `4900`, `2025-02-10`, `status: posted` | match |
| Status map | `rejected` → `cancelled`, `pending` → `pending`, `verified` → `posted` | match |
| `userId` missing / `0` / `1.2` | `400` `userId harus bilangan bulat positif.` | match |
| `userId` `999999` / `1` (admin account) | `400` `errors.userId = Jamaah tidak ditemukan.` | match |
| `transactionLimit` `0` / `51` | `400` `transactionLimit harus bilangan bulat antara 1 dan 50.` | match |
| `userId` 71 (no obligations) | `200`, empty lists, `totalItems 0`, `nextDueDate null` | match |
| Leader 296 (zone F) summary | scope `F`/`all` locked, `filterOptions.zones ["F"]`, `totalPages 0` on `simak_db` | match |
| Leader body `zone: "A"`, `batch: "14"` | ignored, `200`, scope stays `F`/`all` | match |
| Leader detail `userId: 43` (zone A) | `401` `Anda tidak memiliki akses ke data di luar zona Anda.` | match |
| Leader detail `userId: 117` (zone F) | `200`, empty obligations on `simak_db` | match |
| Admin session on `leader.php` / leader on `admin.php` / no session | `401` role message / `401` role message / `401` session message | match |
| Scratch copy: ordering (6 jamaah) | `unpaid` (`117 ABDUL`, `102 RIYAN`, `104 YUHANA`) → `partial` (`43 Gilang`, `101 YANTI`) → `paid` (`103 WIKA`) | match |
| Scratch copy: pagination `perPage 5` pages 1/2/9 | 5 rows / 1 row (`103`) / `items: []` with `total 6`, `totalPages 2` | match |
| Scratch copy: D2 precedence | user 43 reports `batch "15"` (active) not `"99"` (newer alumni) | match |
| Scratch copy: `filterOptions.batches` | admin `["14","15"]`, zone B `["14"]`, leader F `["15"]`; `simak_db` `[]` | match — derived, never hardcoded |
| Scratch copy: batch filters | `14` → 2 rows, `15` → 2 rows, `summary` unchanged in both | match |
| Overview vs list parity | identical counters on `simak_db` (58M/37M/21M, 63.8%, 1 partial) and scratch (95M/51M/44M, 53.7%, 1 paid / 2 partial / 3 unpaid) | match |
| `php -l controllers/AdminLeaderFinanceController.php` | no syntax errors | `No syntax errors detected` |
| Grep `INSERT|UPDATE|DELETE|REPLACE|CREATE|DROP|ALTER|TRUNCATE` | 0 matches | 0 |
| Grep `number_format`, `"Rp"`, `rtrim`, `$data['user_id'|'leader_id'|'zona']` | 0 matches | 0 |
| `CHECKSUM TABLE` on the 10 protected tables | unchanged vs Phase 1 baseline | identical (`app_settings` 2010996451, `attendances` 402448775, `events` 1814920635, `keberangkatan` 2731923509, `landing_sections` 3603662873, `users` 4201796024, `payment_items` 2942867016, `user_payment_obligations` 3542475513, `payment_transactions` 140080092, `exchange_rates` 3891002012) |
| Scratch database / temp harness / session files | removed | `simak_b2_verify` dropped; 0 leftovers |
| `git status --porcelain` | controller + 2 tracking docs only | match |

### Deviations and clarifications

- **SQL aggregate status.** D8 asks for SQL-side aggregation. The per-obligation status is therefore mirrored as a SQL `CASE` (`jamaahObligationStatusSql()`), and the list summary is asserted equal to the PHP `buildPilgrimSummary()` output on two databases, including the D2 override case.
- **Unfiltered `summary`.** §7.2 defines `summary` as unfiltered inside the role scope, so an admin `zone`/`batch` filter narrows only `filteredSummary`, `items`, and `pagination`.
- **Unknown `userId`.** The contract has no message for a missing jamaah, so the action answers `400` with `errors.userId = "Jamaah tidak ditemukan."` (standard envelope, no new status code).
- **Batch option order.** The contract fixes no order for `filterOptions.batches`; natural ascending order is used.

### State after this batch

- Four actions are callable and contract-shaped for both roles: `get_finance_overview`, `get_organization_finance`, `get_jamaah_payment_summary`, `get_jamaah_payment_detail`. Phase 6 wiring is still pending, so none has an HTTP route yet.
- `api/admin.php`, `api/leader.php`, `api/user.php`, `api/auth.php`, `controllers/JamaahFinanceController.php`, `database/`, and every non-finance file are byte-identical; `simak_db` is byte-identical (checksums above) with the 27 seeded `organization_transactions` rows intact.

### Open items

1. Phase 3.4/5.3 — merged history pagination, `search`/`type`/`status`/date-range filters, and its own `summary`/`filteredSummary`.
2. Phase 5.2 — zero-filled A–F zone summary.
3. Phase 6 — additive `require_once` + four `case` blocks on both entrypoints, including `get_jamaah_payment_summary` and `get_jamaah_payment_detail`.
4. Phase 7 — HTTP matrices, payload integrity, and regression checks on the routed entrypoints.

---

## Phase 3.4 + 5.2/5.3 — Unified ledger filters/pagination, zone summary, history

**Date:** 2026-12-08
**Runtime:** PHP 8.2.12 CLI (`C:/xampp/php/php.exe`), MariaDB 10.4.32 `simak_db` plus a throwaway `simak_b3_verify` copy (dropped afterwards); no Apache request, no entrypoint wiring
**Scope:** `controllers/AdminLeaderFinanceController.php` plus the two tracking docs. No DDL, no seed, no entrypoint, no non-finance controller, and no write to any protected table.

### Files touched

| File | Change |
| ---- | ------ |
| `controllers/AdminLeaderFinanceController.php` | Added `getZoneFinanceSummary()`, `getFinanceTransactionHistory()`, `validateHistoryStatus()`, `resolveDateRangeBounds()`, the zone-summary read model (`resolveZoneSummaryZones()`, `fetchZoneOrganizationTotals()`, `fetchZonePilgrimTotals()`, `buildZoneSummaryRow()`, `buildZoneSummaryTotals()`), and the ledger helpers (`emptyLedgerFilters()`, `buildLedgerEnumOptions()`, `ledgerIncludesJamaahPayments()`, `ledgerIncludesOrganizationPayments()`, `resolveJamaahLedgerStatus()`, `resolveOrganizationLedgerStatus()`, `buildJamaahLedgerWhere()`, `buildOrganizationLedgerWhere()`, `fetchJamaahLedgerTotals()`, `fetchOrganizationLedgerTotals()`, `buildLedgerSummaryBlock()`, `fetchLedgerSlice()`, `sortLedgerRows()`, `fetchJamaahLedgerRows()`, `fetchOrganizationLedgerRows()`) plus the `JAMAAH_RAW_STATUS_BY_DISPLAY`, `ORGANIZATION_RAW_STATUS_BY_DISPLAY`, and `HISTORY_STATUS_ALIASES` constants. `buildRecentTransactions()` and `fetchRecentJamaahPayments()` were refactored onto the shared sorter and filtered fetcher without changing their output. |
| `docs/finance-simak/admin-leader/tasks.md` | 3.4, 5.2, 5.3 checked off with batch notes. |
| `docs/finance-simak/admin-leader/implementation-log.md` | This entry; header status and progress board rows 3–5 updated. |

### What changed — 3.4 unified ledger

- **Per-source predicates.** `buildJamaahLedgerWhere()` and `buildOrganizationLedgerWhere()` push the zone scope, `type`, `status`, escaped literal `search`, and the date range into SQL before any merge. Search columns are the ledger-visible ones: pilgrim `reference_no` + payment item name + jamaah name, organization `reference_no` + `description` + `party_name`; `%`, `_`, and `\` stay literal (`LIKE … ESCAPE '\'`).
- **Status mapping.** The display filter maps back to the raw enum through the inverse D6 maps (`posted → verified`/`posted`, `pending → pending`, `cancelled → rejected`/`void`). `corrected` is derived and never stored, so it becomes a `1 = 0` predicate rather than a raw comparison. The action also accepts the raw aliases `verified` → `posted` and `rejected` → `cancelled`.
- **Inclusive WIB dates.** `resolveDateRangeBounds()` turns `startDate`/`endDate` into `startDate 00:00:00` inclusive and `endDate + 1 day 00:00:00` exclusive, so the range is inclusive on the WIB date of `occurredAt` while the column stays index-friendly.
- **Summaries.** `buildLedgerSummaryBlock()` composes one query per source: `totalTransactions` sums `COUNT(*)` of both (any status), `totalIncome`/`totalExpense` sum `posted` organization rows by type, and `totalJamaahPayment` sums `verified` pilgrim rows. No total mixes domains. A `type` filter that excludes a source contributes zero from it without querying.
- **Merge and pagination.** `fetchLedgerSlice()` caps each source at `offset + perPage` (the global page can only come from the top of each source), merges, sorts through `sortLedgerRows()` (`occurredAt DESC, id DESC`, the reference string breaking ties), and slices. `total` comes from `filteredSummary.totalTransactions`, `totalPages` is `0` when empty, and a page past the end returns `items: []`.

### What changed — 5.2 zone summary

- `resolveZoneSummaryZones()` returns `A`–`F` for an admin `all`, exactly one row for an admin zone, and always the locked session zone for a leader, even when the body sends `zone: "all"`.
- `fetchZoneOrganizationTotals()` groups `organization_transactions` per zone: `posted` income/expense money plus any-status `transactionCount`, restricted by the WIB `period`. Missing zones are zero-filled by `buildZoneSummaryRow()`.
- `fetchZonePilgrimTotals()` groups the shared jamaah aggregate per zone, so verified-only money and the zero-obligation exclusion match the list action. `batch` narrows this block only; the organization block never sees a batch.
- Every zone row carries separate `pilgrim` and `organization` objects, plus the §7.5 flat `totalIncome`/`totalExpense`/`balance`/`transactionCount` mirror for the chart. `summary` is the organization sum with `zoneCount`; `totals` repeats both domains separately.
- Admin `batch` is accepted (validated by the scope resolver, echoed in `scope`) but never narrows organization money; a leader body `zone`/`batch` is still ignored.

### Verification

Temporary CLI harness in the OS temp directory (one process per action because `respond()` exits), removed afterwards with its four session files and the scratch database. `simak_db` was read-only throughout; batch narrowing and the merged tie-break were proven on a throwaway copy.

| Case | Expected | Actual |
| ---- | -------- | ------ |
| Admin zone summary defaults | 6 zones A–F, org `156,000,000 / 67,150,000 / 88,850,000`, `zoneCount 6` | match; per-zone org rows equal the Phase 1.6 expectations (A 34/12.15, B 26.2/15.65, C 26/10.8, D 28.6/12.9, E 18.9/6.5, F 22.3/9.15) |
| Zone summary pilgrim block | identical to `pilgrimSummary` (58,000,000 / 37,000,000 / 21,000,000, 63.8%, 1 jamaah, zone A only) | match |
| Admin `zone: "B"` | 1 row, `zoneCount 1`, org 26.2M/15.65M/10.55M | match |
| Admin `period: "2026-12"` | org 12.2M/4.1M across E+F, pilgrim untouched | match (per-zone 6.4/2.2 and 5.8/1.9) |
| Admin `period: "2025-Q1"` | org 58M/27.7M, D–F zero-filled with `transactionCount 0` | match |
| Admin `batch: "14"` on `simak_db` | pilgrim 0 (kloter blank → D2 `null`), org unchanged | match |
| Scratch: `batch 14` (user 43) | zone A pilgrim 58M/37M/21M/63.8%/1; org unchanged by batch | match |
| Scratch: `batch 15` | pilgrim 0, org still 159M/67.15M (probe rows included) | match — organization never batch-filtered |
| Leader F, body `zone:"all"`, `batch:"99"` | scope F/`all` locked, 1 zone row, org 22.3M/9.15M/13.15M | match |
| History defaults | `totalTransactions 35` (8 payments + 27 org), income 156M, expense 67.15M, jamaah 37M; `totalPages 4` at `perPage 10` | match; counters equal the raw SQL |
| History `type` filters | `jamaah_payment` 8/0/0/37M; `organization_income` 13/156M/0/0; `organization_expense` + zone B 2/0/15.65M/0 | match |
| History `status` filters | `pending` 5 (3 pilgrim + 2 org), `cancelled` 2 (rejected + void), `verified` alias → 28 effective rows, `rejected` alias → 2, `corrected` → 0 rows with `totalPages 0` | match |
| History date range | `2026-12-01`…`2026-12-03` → 3 org rows, income 12.2M, expense 2.2M, the 12-04 row excluded | match (inclusive on both WIB dates) |
| History search | `manasik` 8 rows; `%` literal → 0 rows | match |
| History pagination | `perPage 5` pages 1–7 concatenate exactly to the `perPage 50` list; `page 5` → `items: []` with `total 35`, `totalPages 4`; empty range → `totalPages 0` | match |
| Merged tie-break | scratch `ZZZ-TIE-0001`, `SEED-TRX-2025-0003`, `AAA-TIE-0002` share `2025-03-15 14:22:00` → id DESC order ZZZ, SEED, AAA | match |
| Leader history | scope F locked, 4 rows, 22.3M/9.15M/0, `filterOptions.zones ["F"]` | match; body `zone:"B"` ignored |
| New actions without a session | `401` `Sesi login tidak valid, silakan login kembali.`, no `data`/`errors` | match (both actions) |
| Invalid filters | `status`, `type`, `startDate` shape, reversed range, `page 0`, `perPage 51` → `400` with the exact §8 message on that field | match (6/6) |
| Regression: overview / org list / jamaah list / detail | same payloads as Batch 2 (recent first `ORG-2026-1204-0112`, 27 org rows, 58M summary, 5 obligations + 8 transactions) | match |
| `php -l controllers/AdminLeaderFinanceController.php` | no syntax errors | `No syntax errors detected` |
| Grep `INSERT|UPDATE|DELETE|REPLACE|CREATE|DROP|ALTER|TRUNCATE` | 0 matches | 0 |
| Grep `number_format`, `"Rp"`, `rtrim`, `$data['user_id'|'leader_id'|'zona']` | 0 matches | 0 |
| `CHECKSUM TABLE` on the 10 protected tables | unchanged vs Phase 1 baseline | identical (`app_settings` 2010996451, `attendances` 402448775, `events` 1814920635, `keberangkatan` 2731923509, `landing_sections` 3603662873, `users` 4201796024, `payment_items` 2942867016, `user_payment_obligations` 3542475513, `payment_transactions` 140080092, `exchange_rates` 3891002012) |
| `organization_transactions` rows | 27, untouched in `simak_db` | 27 |
| Scratch database / harness / session files | removed | `simak_b3_verify` dropped; 0 leftovers |
| `git status --porcelain` | controller + 2 tracking docs only | match |

### Deviations and clarifications

- **Extended `status` input.** Contract §7.6 documents `all`/`posted`/`pending`/`corrected`/`cancelled`. The action additionally accepts the raw aliases `verified` and `rejected` and normalizes them, so a client that forwards the source enum is not rejected; responses still only ever carry display statuses.
- **Zone summary shape.** §7.5 defines flat per-zone organization fields. Those are kept verbatim for the chart, and the batch-narrowed pilgrim block is added as a separate `pilgrim` object (with a mirrored `organization` object and a `totals` pair) so pilgrim and organization money can never be read as one total.
- **`filterOptions` in history.** §7.6 shows only `zones`; `types` and `statuses` are added as concrete value lists (no `all` sentinel) for the shared filter selects.
- **`batch` on zone summary.** Accepted for an admin and echoed in `scope`, never used in a query, because organization rows have no kloter and pilgrim narrowing is the only contract-sanctioned use.

### State after this batch

- All six actions are implemented and contract-shaped for both roles: `get_finance_overview`, `get_organization_finance`, `get_jamaah_payment_summary`, `get_jamaah_payment_detail`, `get_zone_finance_summary`, `get_finance_transaction_history`. Phase 6 wiring is still pending, so none has an HTTP route.
- `api/admin.php`, `api/leader.php`, `api/user.php`, `api/auth.php`, `controllers/JamaahFinanceController.php`, `database/`, and every non-finance file are byte-identical; `simak_db` is byte-identical (checksums above) with the 27 seeded `organization_transactions` rows intact.

### Open items

1. Phase 6 — additive `require_once` + six `case` blocks on both entrypoints; until then no action has an HTTP route.
2. Phase 7 — HTTP matrices on the routed entrypoints, payload-integrity and leak checks, and regression runs for the existing admin/leader actions.
3. Phase 8 — distillation into the Frontend API reference and the acceptance checklist.

---

## Phase 6.1–6.3 — Entrypoint wiring on admin.php and leader.php (additive only)

**Date:** 2026-12-09
**Runtime:** PHP 8.2.12 under XAMPP Apache (`http://localhost/simak_api/api`), MariaDB 10.4.32, database `simak_db`.
**Scope:** `api/admin.php` and `api/leader.php` only, plus the two tracking docs. No controller change, no DDL, no seed, no entrypoint CORS/logger/payload/default edit, and no write to any protected table.

### Files touched

| File | Change |
| ---- | ------ |
| `api/admin.php` | `+30 / −0`. One `require_once` for `controllers/AdminLeaderFinanceController.php`, one `$adminLeaderFinanceController = new AdminLeaderFinanceController($conn);` after `$adminController`, and six `case` blocks added immediately before `default`. |
| `api/leader.php` | `+30 / −0`. Same three additions mirrored after `$leaderController`; the leader CORS/logger block and the `default` branch are untouched. |
| `docs/finance-simak/admin-leader/tasks.md` | 6.1–6.3 checked off with a batch note. |
| `docs/finance-simak/admin-leader/implementation-log.md` | This entry; header status and progress board row 6 updated. |

### What changed

- **Mount points.** Both entrypoints resolve the same shared controller, so one implementation serves `POST admin.php` and `POST leader.php`. The controller keeps owning the session/role/zone guard through `resolveEntrypointRole()` + `requireSessionRole()`; the entrypoints only dispatch.
- **Action names.** `snake_case`, identical on both files and in the order of contract §7: `get_finance_overview`, `get_organization_finance`, `get_jamaah_payment_summary`, `get_jamaah_payment_detail`, `get_zone_finance_summary`, `get_finance_transaction_history`. Each case passes `$requestData` and `break`s.
- **Untouched surface.** CORS headers, `logIncomingRequest()`, `auth.php` bootstrap, `koneksi.php`, JSON/`$_POST` payload parsing, `$_GET['action']` precedence, every pre-existing `case`, and the legacy `default` 404 body are byte-identical.
- **Scope handling unchanged.** Leader identity/zone still comes from the PHP session; a leader body `zone`/`batch` is ignored (proven below with `zone: "all"` on `leader.php`).

### Verification

Live checks ran through Apache with throwaway session files (`user_id` only, role/zone re-read by `api/auth.php`), removed afterwards. Unknown-action and no-session probes used no cookie.

| Check | Expected | Actual |
| ----- | -------- | ------ |
| `php -l api/admin.php` / `php -l api/leader.php` | no syntax errors | `No syntax errors detected` (both) |
| `git diff --numstat` | additions only | `30 0 api/admin.php`, `30 0 api/leader.php` |
| Unknown action, no cookie, both entrypoints | original `404` `Endpoint tidak ditemukan atau Action salah.` | match |
| Finance action, no session, both entrypoints | `401` `Sesi login tidak valid, silakan login kembali.`, no `data`/`errors` | match |
| Admin cookie on `leader.php` | `401` `Endpoint ini hanya dapat diakses oleh leader.` | match |
| Leader cookie on `admin.php` | `401` `Endpoint ini hanya dapat diakses oleh admin.` | match |
| Admin (id 1) six actions | `200`, `capabilities.role: admin`, `canManage: true`, `scope.zone: all` | match (6/6) |
| Admin data keys | `capabilities`+`scope` on every `200`, then per-action blocks | overview: `pilgrimSummary,organizationSummary,monthlyActivity,recentTransactions`; org list: `summary,filteredSummary,items,filterOptions,pagination`; jamaah list: same list shape; detail: `jamaah,summary,obligations,transactions,transactionsTotal`; zone summary: `summary,totals,zones`; history: `summary,filteredSummary,items,filterOptions,pagination` |
| Leader (id 296, zone F) six actions | `200`, `capabilities.role: leader`, `canManage: false`, `scope.zone: F` | match (6/6) |
| Leader `get_zone_finance_summary` with body `zone: "all"` | locked to session zone | match: exactly one zone row, `scope.zone: F` |
| Regression `admin.php get_events` | unchanged `200` | `200` `Daftar event berhasil diambil` |
| Regression `leader.php get_events` (no payload identity) | unchanged `400` `Leader ID atau Zone diperlukan untuk otorisasi.` | match |
| `api/user.php` diff | no new route, no finance leak | no diff |
| Controller grep `INSERT\|UPDATE\|DELETE\|REPLACE\|CREATE\|DROP\|ALTER\|TRUNCATE` | 0 SQL statements | 0 SQL (5 prose hits: "replace", "Drop", "deleted", `str_replace`, "dropping") |
| DDL in diff | none | none (both entrypoints only) |
| `CHECKSUM TABLE` on the 10 protected tables | identical before vs after the edit | identical: `app_settings` 2010996451, `attendances` 402448775, `events` 1814920635, `keberangkatan` 2731923509, `landing_sections` 3603662873, `users` 4201796024, `payment_items` 2942867016, `user_payment_obligations` 3542475513, `payment_transactions` 140080092, `exchange_rates` 1730191838 |
| Temporary probe/session files | removed | 0 leftovers (`sess_*` in `C:\xampp\tmp`, htdocs probe, harness script) |
| `git status --porcelain` | entrypoints + tracking docs only | match |

### Deviations and clarifications

- **`exchange_rates` baseline drift.** The Phase 1 entries recorded `exchange_rates` = `3891002012`; today's pre-edit and post-edit reads both return `1730191838`. The value is stable across the Phase 6 edit and no finance code writes this table, so the drift happened between Phase 1 and this phase (rate data), not as a side effect of the wiring. The other 9 checksums still equal the Phase 1 baseline.
- **Session cookie name.** Local PHP serves sessions with the default `PHPSESSID` name and `sess_` file prefix; the smoke harness wrote `user_id`-only session files to `C:\xampp\tmp` because the seeded admin/leader passwords are not stored in this repo.

### State after this batch

- All six shared read-only actions are reachable over HTTP on both entrypoints for their matching role; cross-role and anonymous calls fail closed with the contract §8 messages.
- `controllers/AdminLeaderFinanceController.php`, `api/user.php`, `api/auth.php`, `controllers/JamaahFinanceController.php`, `database/`, and every non-finance file are byte-identical; `simak_db` is byte-identical (checksums above) with the 27 seeded `organization_transactions` rows intact.
- Repo diff is limited to `api/admin.php`, `api/leader.php`, and the two tracking docs.

### Open items

1. Phase 7.1–7.7 — static greps on the routed surface, DB assertions, the full Admin/Leader HTTP matrices (filters, pagination, date ranges, payload integrity, leak checks), and regression on existing actions.
2. Phase 8.1–8.2 — distill this log into the Frontend API reference, list the SQL changes, and run the acceptance checklist.

---

## Phase 7.1–7.2 — Static checks and SQL/response number reconciliation

**Date:** 2026-12-09
**Runtime:** PHP 8.2.12 CLI (`C:/xampp/php/php.exe`), MariaDB 10.4.32, database `simak_db`; read probes through Apache `http://localhost/simak_api/api/admin.php` with throwaway `user_id`-only session files (removed afterwards).
**Scope:** verification only — no `.php`, `.sql`, seed, or protected-table change.

### Files touched

| File | Change |
| ---- | ------ |
| `docs/finance-simak/admin-leader/tasks.md` | 7.1–7.2 checked off with a batch note. |
| `docs/finance-simak/admin-leader/implementation-log.md` | This entry; header status and progress board row 7 updated. |

### What changed

- **7.1 static checks.** `php -l` reports no syntax errors on `controllers/AdminLeaderFinanceController.php`, `api/admin.php`, `api/leader.php`. A scan for `number_format`, `"Rp"`/`'Rp'`, `rtrim`, `. "0"`/`. '0'` returned 0 hits. The controller contains 31 `(string)` casts, all on identifiers/text (`reference_no`, `description`, `zone`, `type`, `status`, item/user names, `search`, `period`, `month_key`); a money-field cross-scan (`amount|total|income|expense|balance|paid|outstanding|percentage`) found 0 casts. `$data['user_id']` is never read; the only `$data['zone']`/`$data['batch']` reads (lines 1046–1083) sit inside `validateZone()`/`validateBatch()`, which are called only from the Admin branch of `buildScope()` — the Leader branch reads `$_SESSION`/`$authUser` and never the body.
- **7.2 SQL recomputation.** Baseline from `simak_db`: obligations 5 rows / `58000000`; `payment_transactions` verified 4 / `37000000`, pending 3 / `7000000`, rejected 1 / `2000000`; `organization_transactions` posted 24 / `223150000` (income 12 / `156000000`, expense 12 / `67150000`), pending 2 / `7500000`, void 1 / `3100000`. Per-obligation verified sums: 11 `10000000`, 12 `19500000`, 13 `7500000`, 14 `0`, 15 `0`; obligation 11 carries the stored `paid` + `status_note` override at `paidAmount 10000000 < amount 12500000`. Per-zone posted balance: A `21850000`, B `10550000`, C `15200000`, D `15700000`, E `12400000`, F `13150000`; any-status row counts A4/B4/C5/D5/E5/F4 (`27`). 6-month WIB matrix (`2026-07`–`2026-12`): `0/0/0`, `17200000/6300000/4`, `0/0/0`, `18600000/7700000/4`, `0/0/0`, `12200000/4100000/4`.

### Verification

| Check | Expected | Actual |
| ----- | -------- | ------ |
| `php -l` × 3 files | no syntax errors | `No syntax errors detected` (all 3) |
| Money formatting greps | 0 hits | 0 |
| `(string)` casts on money fields | 0 | 0 (31 casts, all text/IDs) |
| `$data['user_id']` reads | 0 | 0 |
| `$data['zone']`/`$data['batch']` outside Admin scope path | 0 | 0 |
| Overview `pilgrimSummary`/`organizationSummary` | obligations `58000000`, paid `37000000`, outstanding `21000000`; org income `156000000`, expense `67150000`, balance `88850000` | match |
| `monthlyActivity` | 6 ascending WIB months, zero-filled | match (`2026-07` … `2026-12`, values above) |
| Jamaah list `summary` | 1 jamaah, obligations `58000000`, paid `37000000`, `paidPercentage 63.8` | match |
| Jamaah detail (user 43) | `totalItems 5 = paidItems 1 + partialItems 2 + unpaidItems 2`; `transactionsTotal 8` | match; obligations 11–15 match the SQL paid sums |
| Org list `summary` vs SQL | income `156000000`, expense `67150000`, balance `88850000`, `transactionCount 27` (any status) | match; count includes 2 pending + 1 void, money does not |
| History `summary` | `totalTransactions 35` (= 27 org + 8 jamaah), `totalIncome 156000000`, `totalExpense 67150000`, `totalJamaahPayment 37000000` | match |
| Pending rows | count only, money 0 | history `status: pending` → `filteredSummary.totalTransactions 5`, all money `0` |
| Rejected + void rows | count only, money 0 | history `status: cancelled` → `totalTransactions 2`, all money `0` |
| `summary` ignores filters | unchanged under `status: unpaid` / `type: expense` / `status: posted,pending` | unchanged (`1` jamaah, `27` org rows, `35` history rows) |
| `filteredSummary` follows filters | narrows to the filter | jamaah `status: unpaid` → `0` rows; org `type: expense` → `transactionCount 14`, balance `-67150000`; history `posted` → `28` |
| Zone summary rows | per-zone balance = posted income − posted expense, counts any status | match for all six zones; only zone A shows `pilgrim.totalPaid 37000000` |
| `totalJamaahPayment` in organization totals | never added | org income/expense/balance equal the org-only SQL sums |
| Temporary probe/session files | removed | 0 leftovers (5 response dumps + 2 `sess_*` files deleted) |

### Deviations and clarifications

- **Leader HTTP checks deferred.** Only Admin probes were needed to reconcile 7.2's money/count assertions; the leader scope matrix is 7.4 and was not pre-empted here.
- **Zone summary key shape.** Per-zone income/expense live under `zones[].organization`; the reconciliation used the mirrored flat `balance`/`transactionCount` plus `pilgrim`, and the organization income/expense totals came from `summary`/`totals`.

### State after this batch

- `controllers/AdminLeaderFinanceController.php`, `api/admin.php`, `api/leader.php`, `api/user.php`, `api/auth.php`, `controllers/JamaahFinanceController.php`, `database/`, and every non-finance file are byte-identical to the Phase 6 end state. `simak_db` is unchanged (27 seeded `organization_transactions` rows, 5 obligations, 8 `payment_transactions`).
- Repo diff for this batch is limited to `tasks.md` and this log.

### Open items

1. Phase 7.3 — full Admin HTTP matrix (defaults, filter narrowing, pagination, detail validation, `period`, date ranges, unknown-action `404`).
2. Phase 7.4 — Leader scope matrix (missing session, wrong role, no zone, body widening attempts, cross-zone `userId`, single-zone summary, `filterOptions.zones`).
3. Phase 7.5–7.7 — payload integrity, error envelope/leak checks, existing-action regression, log coverage, and `git status` cleanliness.
4. Phase 8.1–8.2 — Frontend API reference, SQL change list, acceptance checklist.

---

## Phase 7.3–7.4 — Admin HTTP matrix and Leader scope matrix

**Date:** 2026-12-09
**Runtime:** PHP 8.2.12 under XAMPP Apache (`http://localhost/simak_api/api`), MariaDB 10.4.32, database `simak_db`; throwaway `user_id`-only session files for admin id 1 and leader id 296 (zone F), removed afterwards.
**Scope:** verification only — no `.php`, `.sql`, seed, or protected-table change.

### Files touched

| File | Change |
| ---- | ------ |
| `docs/finance-simak/admin-leader/tasks.md` | 7.3–7.4 checked off with a batch note. |
| `docs/finance-simak/admin-leader/implementation-log.md` | This entry; header status and progress board row 7 updated. |

### What changed

- **7.3 Admin matrix (47 requests).** Six actions with a JSON body and no filters. Filter narrowing (`zone` A/B, `batch` 15 vs `all`), invalid `zone: "G"` and a 21-character `batch`. Jamaah list pagination (`page` 1/2 at `perPage 5`), `status` `partial`/`unpaid`, `search` trimmed (`"  Gilang  "`) and literal (`%`, `_`). Detail `userId` missing/`0`/`"abc"`/non-existent and `transactionLimit` `0`/`51`/`1`/`50`. Organization `period` `2026-08`/`2026-Q4`/`all`/`2026-13`. History `startDate`/`endDate` for December 2026, a reversed range, and an impossible date (`2026-02-30`). Unknown action.
- **7.4 Leader matrix (10 requests).** No session cookie, admin cookie, all-defaults call, body `zone: "A"` + `batch: "14"` on three list actions, cross-zone `userId: 43` (zone A), and `zone: "all"` on the zone summary.
- **Blank-zone branch.** `simak_db` holds exactly one leader (id 296) and its `users.zona` is `F`, so no HTTP session can reach the blank-zone path. The branch was exercised directly through a throwaway reflection probe calling `buildScope('leader', [zona => null], [], $errors)` with `$_SESSION['zona']` absent, using the real controller and PDO; the probe was deleted after the run.

### Verification

| Check | Expected | Actual |
| ----- | -------- | ------ |
| Admin six defaults | `200`, `canManage true`, `writeActionsEnabled false`, `scope.zone "all"`, both locks `false` | match (6/6); zone summary returns 6 zone rows; `pagination.total` org `27`, history `35`, detail `transactionsTotal 8` |
| `zone` narrowing | overview `pilgrimSummary`/`organizationSummary` and list rows follow the zone | zone A → pilgrim paid `37000000`, org income `34000000`; zone B → pilgrim paid `0`, org income `26200000`; jamaah zone B `summary.totalJamaah 1` vs `filteredSummary 0`/`total 0`; org zone B `4`/`4` |
| `batch` narrowing | non-matching kloter empties the jamaah block | `batch: "15"` → `scope.batch "15"`, `pilgrimSummary.totalJamaah 0`; `batch: "all"` → `1` |
| Invalid filters | `400` + one `errors` key | `zone: "G"` → `errors.zone`; 21-char batch → `errors.batch` |
| Jamaah pagination | page past the end → `items: []`, `totalPages` stable | `perPage 5` page 1 → 1 item/`totalPages 1`; page 2 → 0 items/`1` |
| Jamaah `status` | `partial` → 1, `unpaid` → 0 (filtered only) | match; `summary.totalJamaah` stays `1` in both |
| Jamaah `search` | trim; `%`/`_` literal | `"  Gilang  "` → `1`; `"%"` → `0`; `"_"` → `0` |
| Pagination bounds | `400` | `page 0` → `errors.page`; `perPage 4` → `errors.perPage` |
| Detail `userId` | `400` | missing/`0`/`"abc"` → `errors.userId`; `99999` → `errors.userId "Jamaah tidak ditemukan."` |
| Detail `transactionLimit` | `1`–`50`, `transactionsTotal` independent | `0`/`51` → `errors.transactionLimit`; limit 1 → 1 of 8; limit 50 → 8 of 8 |
| Organization `period` | month/quarter/all | `2026-08` → 4 rows/income `17200000`; `2026-Q4` → 8 rows/income `30800000`/expense `11800000`; `all` → `27`; `2026-13` → `errors.period` |
| History date range | inclusive WIB window; reversed → `400` | December 2026 → 4 rows; reversed → `errors.startDate`; `2026-02-30` → `errors.startDate` |
| Unknown action | legacy `404` | `404` `Endpoint tidak ditemukan atau Action salah.` |
| Leader no session | `401` session message | match, no `data`/`errors` |
| Admin cookie on `leader.php` | `401` leader-only message | match |
| Leader defaults | role `leader`, `canManage false`, `writeActionsEnabled false`, `scope.zone "F"`, zone locked, batch `all` unlocked | match |
| Leader body widening | body `zone`/`batch` ignored | `zone: "A"`+`batch: "14"` → `scope.zone "F"`/locked, `scope.batch "all"`, pilgrim paid `0` |
| Leader list scope | only zone F data | jamaah `0` rows, organization `4` rows, history `4` rows; `filterOptions.zones` → `["F"]` on all three |
| Cross-zone detail | `401` cross-zone message | `userId 43` → `401` `Anda tidak memiliki akses ke data di luar zona Anda.` |
| Leader zone summary `zone: "all"` | exactly one row | 1 row, `zones[0].zone "F"`, `scope.zone "F"` |
| Leader blank zone | `401` `Akun leader belum memiliki zona yang ditetapkan. Hubungi admin.` | exact message, no `data`/`errors` (reflection probe) |
| Temporary probe/session files | removed | 0 leftovers (response dumps, harness script, no-zone probe, 2 `sess_*` files deleted) |

### Deviations and clarifications

- **Organization-list `summary` follows the Admin `zone` filter.** With `zone: "B"` it reports `transactionCount 4` (and `zone: "A"` → `4`) instead of the role-scope `27`, while the jamaah list and history keep `summary` at the role scope (`1` / `35`) and only `filteredSummary` narrows. This behaviour passed 7.2 (which filtered `type`/`status`, not `zone`) and does not fail any 7.3 acceptance item, so no code was changed in this verification phase. Decision needed before Phase 8: treat Admin `zone` as scope (then history should follow it too) or as a list filter (then the organization summary should stay at `27`).
- **Blank-zone evidence is controller-level, not HTTP.** Adding or editing a `users` row is forbidden by the zero-touch rule, so the exact branch and message were proven by invoking `buildScope()` directly rather than through `POST leader.php`.

### State after this batch

- `controllers/AdminLeaderFinanceController.php`, `api/admin.php`, `api/leader.php`, `api/user.php`, `api/auth.php`, `controllers/JamaahFinanceController.php`, `database/`, and every non-finance file are byte-identical to the Phase 6 end state. No SQL was executed against `simak_db`; the 27 seeded `organization_transactions` rows, 5 obligations, and 8 `payment_transactions` rows are untouched.
- Repo diff for this batch is limited to `tasks.md` and this log.

### Open items

1. Phase 7.5 — payload integrity (raw JSON numbers, `null` nullables, `[]` empties, `totalPages 0`, `+07:00` timestamps, no `corrected`).
2. Phase 7.6 — error envelope and leak checks across the matrix's `400`/`401`/`500` paths.
3. Phase 7.7 — existing admin/leader action regression, `logs/api_request_*.log` coverage, `git status` cleanliness.
4. Decision on the organization-list `summary` + `zone` inconsistency recorded above.
5. Phase 8.1–8.2 — Frontend API reference, SQL change list, acceptance checklist.

---

## Phase 7.5–7.6 — Payload integrity and error-envelope/leak checks

**Date:** 2026-12-09
**Runtime:** PHP 8.2.12 under XAMPP Apache (`http://localhost/simak_api/api`), MariaDB 10.4.32, database `simak_db`; throwaway `user_id`-only session files for admin id 1 and leader id 296 (zone F), removed afterwards.
**Scope:** verification only — no `.php`, `.sql`, seed, or protected-table change.

### Files touched

| File | Change |
| ---- | ------ |
| `docs/finance-simak/admin-leader/tasks.md` | 7.5–7.6 checked off with a batch note. |
| `docs/finance-simak/admin-leader/implementation-log.md` | This entry; header status and progress board row 7 updated. |

### What changed

- **Probe set (29 requests).** 13 success calls: six Admin actions plus leader overview/zone summary, detail at `transactionLimit` 1, and four empty-result calls (`status: "unpaid"`, `page: 9`, and a no-match `search` on the organization list and history). 12 validation `400`s: `zone`, `batch`, `page`, `perPage`, `period`, organization `type`, jamaah `status`, history `status`, reversed date range, missing `userId`, `transactionLimit` 51, and a non-existent `userId` (99999). 4 `401`s: no session on `admin.php`, leader cookie on `admin.php`, admin cookie on `leader.php`, cross-zone `userId` on `leader.php`.
- **Raw-text assertions.** Dumps were scanned as text (not only as decoded arrays) for quoted numerics, `""` on nullable keys, `corrected` as a status value, and every ISO string's offset. Envelope rules were checked per HTTP code, including a leak scan of `message` for `SELECT`/`INSERT`/`PDO`/`SQLSTATE`/`simak_db`/`Warning`/`Fatal`/`Stack trace`.
- **500 path.** No 500 was induced (fault injection would require a code change), so the path was confirmed from `respondServerError()`: it writes the cause to `error_log` and answers through `respond(500, …)`, which attaches neither `data` nor `errors`.

### Verification

| Check | Expected | Actual |
| ----- | -------- | ------ |
| Quoted numerics on `200` | none for money, percentage, IDs, pagination | 0. Observed unquoted: `"totalPaid":37000000`, `"paidPercentage":63.8`, `"userId":43`, `"amount":12500000`, `"transactionCount":27`, `"page":9`, `"perPage":5`, `"totalPages":1` |
| Nullable fields | `null`, never `""` | `batch`, `dueDate`, `lastPaymentAt`, `originalCurrency`, `originalAmount`, `exchangeRate`, `exchangeRateDate`, `recordedBy`, `relatedJamaah`, `notes` all `null`; 0 empty strings on those keys |
| Empty lists | `items: []` | `status: "unpaid"` → `[]`/`total 0`/`totalPages 0`; no-match search → `[]`/`0` on organization and history; `page: 9` → `[]` with `totalPages 1` |
| Timestamps | all end `+07:00` | 45 ISO strings, 0 deviations |
| Date-only `occurredAt` | `T00:00:00+07:00` | not observable: 0 of 27 `organization_transactions` rows sit at `00:00:00`; the single formatter (`Y-m-d\TH:i:sP`) was checked in code |
| `corrected` | never a Phase 1 status value | observed values: `posted`, `partial`, `paid`, `unpaid`, `pending`, `cancelled`; `"corrected"` appears once per history response only inside `filterOptions.statuses` (accepted enum) |
| `400` envelope (12) | `status: "failed"`, Indonesian message, exactly one `errors` key, no `data` | all 12 match: `Parameter permintaan tidak valid.`, one field each (`zone`, `batch`, `page`, `perPage`, `period`, `type`, `status`, `startDate`, `userId` ×2, `transactionLimit`), `userId` 99999 → `"Jamaah tidak ditemukan."`, `data` absent |
| `401` envelope (4) | `status` + `message` only | match; no `data`/`errors`; messages: session invalid, admin-only, leader-only, cross-zone |
| `200` with `status: "failed"` | none | 0 |
| Leak strings in `message` | none | 0 hits for SQL keywords, `PDO`, `SQLSTATE`, `simak_db`, warnings, fatals, stack traces |
| `500` path | generic Indonesian message, no internals | static: `Terjadi kesalahan pada server. Silakan coba lagi.` emitted with no `data`/`errors`; cause goes to `error_log` only. 0 live 500s |
| Temporary files | removed | response dumps, harness, checker, and both `sess_*` files deleted (one pre-existing `sess_*` from 2026-11-27 left untouched) |

### Deviations and clarifications

- **`"corrected"` in `filterOptions.statuses`.** The history action advertises `corrected` as an accepted `status` filter (contract §8 enum) even though Phase 1 never emits it as a row value. Read as "no `corrected` status value", 7.5 passes; if the task line is meant to forbid the enum token entirely, the filter option list would need to change — no code was touched in this phase.
- **Date-only `occurredAt` unproven live.** The fixture set has no midnight `occurred_at` row and adding one is forbidden, so the claim rests on the formatter plus the uniform `+07:00` evidence.
- **No live `500`.** Fault injection would require editing production code, so the 500 envelope was verified statically rather than by request.

### State after this batch

- `controllers/AdminLeaderFinanceController.php`, `api/admin.php`, `api/leader.php`, `api/user.php`, `api/auth.php`, `controllers/JamaahFinanceController.php`, `database/`, and every non-finance file are byte-identical to the Phase 6 end state. `simak_db` untouched.
- Repo diff for this batch is limited to `tasks.md` and this log.

### Open items

1. Phase 7.7 — existing admin/leader action regression, `logs/api_request_*.log` coverage of all six actions, and `git status` cleanliness.
2. Decision on the organization-list `summary` + `zone` inconsistency from the 7.3–7.4 entry.
3. Phase 8.1–8.2 — Frontend API reference, SQL change list, acceptance checklist.

---

## Phase 7.7 — Regression and workspace cleanliness (Phase 7 closed)

**Date:** 2026-12-09
**Runtime:** PHP 8.2.12 under XAMPP Apache (`http://localhost/simak_api/api`), MariaDB 10.4.32, database `simak_db`; throwaway `user_id`-only session files for admin id 1 and leader id 296 (zone F), removed afterwards.
**Scope:** verification only — no `.php`, `.sql`, seed, or protected-table change.

### Files touched

| File | Change |
| ---- | ------ |
| `docs/finance-simak/admin-leader/tasks.md` | 7.7 checked off with a batch note; Phase 7 is now fully checked. |
| `docs/finance-simak/admin-leader/implementation-log.md` | This entry; header status and progress board row 7 updated. |

### What changed

- **Legacy action probes (3).** `admin.php get_users_list`, `admin.php get_events`, and `leader.php get_events` without payload identity, compared against the Phase 6 baseline recorded in this log.
- **Log coverage.** Counted the six finance action names in today's request log.
- **Workspace scan.** `git status --porcelain --untracked-files=all`, `git diff --stat`, leftover scan in `C:\xampp\tmp` and the temp workspace, and `database/seeds/` contents.

### Verification

| Check | Expected | Actual |
| ----- | -------- | ------ |
| `admin.php get_events` (admin cookie) | unchanged `200` `Daftar event berhasil diambil` | match |
| `admin.php get_users_list` (admin cookie) | unchanged `200` success envelope with a user list | `200` `Successfully retrieved all users.`, list payload |
| `leader.php get_events` (no payload identity) | unchanged `400` `Leader ID atau Zone diperlukan untuk otorisasi.` | match |
| Entrypoint/controller diff vs HEAD | none | `git diff --stat` empty; `api/admin.php`, `api/leader.php`, `controllers/AdminLeaderFinanceController.php` byte-identical to commit `cbbb6fd` |
| `logs/api_request_2026-12-09.log` | all six actions present | `get_finance_overview` 39, `get_jamaah_payment_summary` 28, `get_jamaah_payment_detail` 24, `get_organization_finance` 21, `get_zone_finance_summary` 12, `get_finance_transaction_history` 21 |
| Untracked files | none | `git status --untracked-files=all` clean |
| Temp harness / probe / session leftovers | none from this phase | probe dumps and both `sess_*` files deleted; no `p7*` files in the temp workspace (one pre-existing `sess_*` dated 2026-11-27 remains untouched) |
| `database/seeds/` | expected seeds only | `finance_jamaah.sql`, `finance_organization.sql` |

### Deviations and clarifications

- **Regression depth.** Only the three baseline actions proven in Phase 6 were re-probed live; the remaining legacy actions are covered by the byte-identical entrypoints and untouched controllers rather than by per-action HTTP calls.
- **Log counts are cumulative.** The per-action counts span every Phase 7 probe session today, not this batch alone.

### State after this batch

- Phase 7 (7.1–7.7) is complete: all checkboxes in `tasks.md` Phase 7 are `[x]`.
- `controllers/AdminLeaderFinanceController.php`, `api/admin.php`, `api/leader.php`, `api/user.php`, `api/auth.php`, `controllers/JamaahFinanceController.php`, `database/`, and every non-finance file are byte-identical to the Phase 6 end state. `simak_db` untouched (27 seeded `organization_transactions` rows, 5 obligations, 8 `payment_transactions`).
- Repo diff for this batch is limited to `tasks.md` and this log.

### Open items

1. Decision on the organization-list `summary` + `zone` inconsistency from the 7.3–7.4 entry (no code change made).
2. Phase 8.1–8.2 — Frontend API reference, the single `organization_transactions` SQL change list, and the acceptance checklist.

---

## Post-Phase 7 fix — `getOrganizationFinance` summary follows the role scope (contract §7.4 / §9 rule 7)

**Date:** 2026-12-09
**Runtime:** PHP 8.2.12 under XAMPP Apache (`http://localhost/simak_api/api`), MariaDB 10.4.32, database `simak_db`.
**Scope:** one method in `controllers/AdminLeaderFinanceController.php`; no schema, seed, entrypoint, or protected-table change.

### Files touched

| File | Change |
| ---- | ------ |
| `controllers/AdminLeaderFinanceController.php` | `getOrganizationFinance()` now feeds `summary` a role-scoped copy of the resolved scope (`zone` forced to `all` for Admin); `filteredSummary` still receives the request scope + filters. Method docblock restated. |
| `docs/finance-simak/admin-leader/implementation-log.md` | This note; header status updated. |

### What changed

- **Root cause.** Both summaries were built from the same `$scope`, and the Admin `zone` filter is folded into that scope by `buildScope()`. The unfiltered header therefore narrowed with the filter, contradicting contract §9 rule 7.
- **Fix.** `$roleScope = $scope;` and, only when `capabilities.role === admin`, `$roleScope['zone'] = self::FILTER_ALL`. `$summary = fetchOrganizationSummary($roleScope, [])`; `$filteredSummary`, `items`, and `pagination` keep using `$scope` and `$filters`, so Admin `zone` still narrows them. Leader is untouched: the session zone is already the role scope.
- **No other behaviour moved.** `filterOptions`, ordering, pagination, and the response envelope are byte-identical outside the summary query's zone binding.

### Verification

| Check | Expected | Actual |
| ----- | -------- | ------ |
| `php -l controllers/AdminLeaderFinanceController.php` | no syntax errors | `No syntax errors detected` |
| Admin `zone: "B"` → `summary` | all-zone totals, `transactionCount 27` | `{"totalIncome":156000000,"totalExpense":67150000,"balance":88850000,"transactionCount":27}` |
| Admin `zone: "B"` → `filteredSummary` | zone-B only, `transactionCount 4` | `{"totalIncome":26200000,"totalExpense":15650000,"balance":10550000,"transactionCount":4}`, `pagination.total 4` |
| Admin defaults | both summaries equal at `27` | match |
| Leader id 296 (zone F) | `summary` and `filteredSummary` both zone F | both `{"totalIncome":22300000,"totalExpense":9150000,"balance":13150000,"transactionCount":4}`; body `zone: "A"` ignored (`scope.zone "F"`) |
| `CHECKSUM TABLE` on the 10 protected tables | unchanged | identical to the recorded baseline (`app_settings` 2010996451, `attendances` 402448775, `events` 1814920635, `keberangkatan` 2731923509, `landing_sections` 3603662873, `users` 4201796024, `payment_items` 2942867016, `user_payment_obligations` 3542475513, `payment_transactions` 140080092, `exchange_rates` 1730191838) |
| `organization_transactions` | untouched | 27 rows, same data |
| Temporary files | removed | probe dump and both `sess_*` files deleted |

### State after this batch

- The 7.3–7.4 open decision is resolved in favour of "Admin `zone` is a list filter, not the header scope": organization `summary` now stays at the Admin role scope like the jamaah list and history already did.
- Repo diff is limited to `controllers/AdminLeaderFinanceController.php` and this log; `api/admin.php`, `api/leader.php`, `api/user.php`, `api/auth.php`, `controllers/JamaahFinanceController.php`, `database/`, and the protected tables are untouched.

### Open items

1. Phase 8.2 — the Frontend API reference only (all Phase 8 acceptance boxes and both other 8.1 boxes are `[x]`).

---

## Phase 8.1 — Handoff audit and definition-of-done distillation (documents only)

**Date:** 2026-12-09
**Runtime:** not applicable (no request, no DB query, no PHP execution in this batch)
**Scope:** `docs/finance-simak/admin-leader/` only — no `.php`, `.sql`, seed, seed re-run, entrypoint, or protected-table change. The Frontend API reference file is deliberately not created (Sub-phase 8.2).

### Files touched

| File | Change |
| ---- | ------ |
| `docs/finance-simak/admin-leader/tasks.md` | Phase 8.1: SQL-change and file/decision boxes checked, API-reference box left open with "(Deferred to Sub-phase 8.2)"; all 18 boxes in 8.2 checked; one batch note per sub-phase. |
| `docs/finance-simak/admin-leader/implementation-log.md` | This entry; header status and progress board row 8 updated. |

### What changed

- **Distillation inputs, not outputs.** Evidence was consolidated from the existing entries only: Phase 1.3–1.7 (single additive DDL + seed expectations), Phase 2.1–2.5 (envelope, scope, validators, serializers, status authority), Phases 3–5 (six actions), Phase 6.1–6.3 (wiring), 7.1–7.7 (static, SQL reconciliation, both HTTP matrices, payload integrity, error envelope, regression), and the post-Phase 7 `getOrganizationFinance()` `summary` fix.
- **SQL change inventory (1 statement class, 2 files).** Only `CREATE TABLE organization_transactions` was added — `id INT(11) UNSIGNED` PK/`AUTO_INCREMENT`, unique `reference_no`, secondary keys, `zone` `A`–`F`, `type` income/expense, `amount_idr BIGINT UNSIGNED`, status enum, signed `related_user_id`/`recorded_by` `INT(11) NULL` FKs to `users.id` with `ON DELETE SET NULL` (D1). Mirrored verbatim into `database/schema.sql`; appended with a `2026-12-07` comment to `database/migrations.sql`. Zero `ALTER`/`DROP`/`CREATE` on the six legacy tables and the four Jamaah finance tables.
- **File inventory.** Created: `controllers/AdminLeaderFinanceController.php`, `database/seeds/finance_organization.sql`, this feature's docs. Modified: `api/admin.php` and `api/leader.php` (additive only: 30 added / 0 removed lines each), `database/migrations.sql`, `database/schema.sql`. Left byte-identical: `api/user.php`, `api/auth.php`, `controllers/{User,Admin,Leader,JamaahFinance}Controller.php`, `controllers/ExchangeRateService.php`.
- **Decision record.** D1–D14 as frozen in `tasks.md` §0.1, with three deviations from the draft contract called out explicitly: D1 signed FKs to `users.id`, D3 leader `batch: "all"` + `batchLocked: false`, and the post-Phase 7 resolution of the `summary`/`zone` question (Admin `zone` is a list filter, never the header scope).
- **Fixture expectations (as recorded in 7.1–7.2).** 27 `organization_transactions` rows: 24 `posted` (`223150000` = income `156000000` − expense `67150000`), 2 `pending` (`7500000`), 1 `void` (`3100000`); jamaah side 5 obligations (`58000000`) and 8 `payment_transactions` (4 verified `37000000`). Per-zone posted balance A `21850000`, B `10550000`, C `15200000`, D `15700000`, E `12400000`, F `13150000`; 6-month WIB matrix `2026-07`–`2026-12` = `0/0/0`, `17200000/6300000/4`, `0/0/0`, `18600000/7700000/4`, `0/0/0`, `12200000/4100000/4`.
- **Acceptance checklist.** All 18 §12 items ticked against recorded evidence only; no build, lint, formatter, or HTTP harness was run in this batch.

### Verification

| Check | Expected | Actual |
| ----- | -------- | ------ |
| Phase 8.1 boxes | 2 checked, API-reference box open | 2 `[x]` + 1 `[ ]` marked deferred to 8.2 |
| Phase 8.2 boxes | 18 checked | 18 `[x]` |
| `git status --porcelain --untracked-files=all` | only the two tracking docs | clean before the edit; after the edit only `tasks.md` + this log are modified, 0 untracked |
| `.php` / `.sql` / seed writes | 0 | 0 (no write of any kind outside `docs/`) |
| Frontend API reference file | must not exist yet | not created |

### Deviations and clarifications

- **Two acceptance items rest on recorded qualifications, not new probes.** `corrected` is advertised only as an accepted `filterOptions.statuses` enum value and is never emitted as a row status (7.5 entry); the `500` envelope is proven statically because inducing a live `500` would require a production-code edit (7.6 entry).
- **Two acceptance items rest on the seed's current state.** "Exactly one new table" and "no `ALTER` on protected tables" are supported by the Phase 1.5/1.7 checks, the Phase 6 `CHECKSUM TABLE` comparison, and the post-Phase 7 `CHECKSUM TABLE` rerun — not by a fresh schema dump in this batch.

### State after this batch

- Phase 8.1 complete; Phase 8.2 (Frontend API reference) is the only open Phase 8 item.
- `controllers/AdminLeaderFinanceController.php`, `api/admin.php`, `api/leader.php`, `api/user.php`, `api/auth.php`, `controllers/JamaahFinanceController.php`, `database/`, and every non-finance file are unchanged by this batch; `simak_db` untouched (27 `organization_transactions`, 5 obligations, 8 `payment_transactions`).

### Open items

1. Phase 8.2 — create the Frontend API reference for Admin & Leader (action → request fields → response fields → errors) from this log plus the contract examples.

---

## Phase 8.2 — Frontend API reference published, Phase 8 closed (documents only)

**Date:** 2026-12-10
**Runtime:** not applicable (no request, no DB query, no PHP execution in this batch; MySQL was not running and was deliberately not started)
**Scope:** `docs/finance-simak/admin-leader/` only — no `.php`, `.sql`, seed, entrypoint, or protected-table change.

### Files touched

| File | Change |
| ---- | ------ |
| `docs/finance-simak/admin-leader/admin-leader-docs-api-v1.md` | **Created.** Frontend integration reference for the six shared read actions (§1 transport/auth/role scope, §2 envelope/types/errors, §3 the six actions, §4 deterministic seed + `USE_MOCK = false` E2E reference). |
| `docs/finance-simak/admin-leader/tasks.md` | 8.1 API-reference checkbox ticked; the stale "stays open" note amended; a 8.2 batch note appended. Every Phase 8 box is now `[x]`. |
| `docs/finance-simak/admin-leader/implementation-log.md` | This entry; header status and progress board row 8 updated to complete. |

### What changed

- **§1 Transport, authentication, role scope.** Both endpoints (`POST <VITE_API_BASE_URL>/admin.php` / `leader.php`), pure JSON body with `action`, no query string, no `Authorization`, `withCredentials: true`, the two `capabilities` objects, and a `scope` matrix including the two footnotes the implementation actually has: an Admin body `batch` is **dropped** by `get_organization_finance` / `get_finance_transaction_history` (so `scope.batch` stays `"all"`), and a Leader's `batch` is always `"all"` with `batchLocked: false` because `api/auth.php` never stores one (D3). Leader session-zone lock, blank-zone `401`, cross-zone `401`, and single-zone `get_zone_finance_summary` are stated as UI rules (`zoneLocked` → read-only control).
- **§2 Envelope, types, errors.** Verified `200` / `400` / `401` / `500` shapes (plus the legacy `404` for an unknown action, which supersedes the contract's `400`/`errors.action` draft), raw JSON number IDR, ISO-8601 `+07:00` and `YYYY-MM-DD`, the `null` vs `[]` rules, `totalPages = 0` on empty, the full D6 status table (`verified`/`pending`/`rejected` → `posted`/`pending`/`cancelled`; organization `posted`/`pending`/`void`; `corrected` filter-only), and all 17 `400` messages plus the five `401` and one `500` message verbatim.
- **§3 The six actions.** For each action: request-field table with defaults and bounds, the exact `data` key list as emitted, a shape-valid sample payload, and the endpoint-specific rules and error keys. Schema B is called out explicitly for `get_organization_finance` (Admin `summary` stays at the all-zone role scope while `filteredSummary`/`items`/`pagination` follow `zone`), and `get_zone_finance_summary` documents the `pilgrim` (batch-scoped) vs `organization` (zone + period-scoped, never batch-filtered) separation plus the `totals` block that has no `transactionCount`.
- **§4 Deterministic seed.** Admin `id 1`, the jamaah under test `id 43` / `nomor_porsi "1234567890"` / zone A / blank kloter, Leader `id 296` locked to zone F; 27 organization rows (`156000000` income / `67150000` expense / `88850000` balance) with the per-zone matrix A–F; the single-jamaah obligations (`58000000` / `37000000` / `21000000` / `63.8`, `5 = 1 + 2 + 2`, `transactionsTotal 8`); 35 merged history rows with the filter matrix; the 6-month `monthlyActivity` values; a 14-step `USE_MOCK = false` smoke checklist; and a short frontend do-not list.
- **Field-signature provenance.** Signatures came from this log first. Where the log omitted an exact key list (overview block boundaries, the zone-summary `pilgrim`/`organization`/`totals` members, `filterOptions` per action, ledger row keys), they were read once, read-only, from `controllers/AdminLeaderFinanceController.php` and cross-checked against `api-contract.md` §6–§7. No file outside `docs/` was written.
- **Honesty markers.** Values the log does not assert (row-level amounts, reference numbers, display names, free text, sample timestamps, obligation names) are labelled illustrative both by the top-of-file convention and by an explicit note under the detail sample.

### Verification

| Check | Expected | Actual |
| ----- | -------- | ------ |
| New reference file exists | `docs/finance-simak/admin-leader/admin-leader-docs-api-v1.md` | created |
| Required structure | §1 transport/auth/scope, §2 envelope/types/errors, §3 all six actions, §4 seed/E2E | present in that order |
| Six actions covered | 6 | 6 (`get_finance_overview`, `get_organization_finance`, `get_jamaah_payment_summary`, `get_jamaah_payment_detail`, `get_zone_finance_summary`, `get_finance_transaction_history`) |
| Error messages | verbatim from the recorded catalogue | 17 `errors.*` + 5 `401` + 1 `500`, no paraphrase |
| Schema B rule stated | Admin `summary` = all zones, `filteredSummary` follows `zone` | documented with the zone-B evidence row (`27` vs `4`) |
| Leader zone lock stated | body ignored, `zoneLocked: true`, one zone row, cross-zone `401` | documented |
| Seed totals match the log | `156000000` / `67150000` / `88850000`, 27 rows; 35 history rows; user 43 / Leader 296 | match |
| `tasks.md` checkboxes | 0 unchecked boxes left | Phase 8.1 box ticked; Phase 8 fully `[x]` |
| `.php` / `.sql` / seed writes | 0 | 0 (reads only) |
| Build / lint / formatter / HTTP probes run | none | none |

### State after this batch

- Phase 8 is complete and the whole task plan (Phases 0–8) is closed. The Frontend team has one integration document: `docs/finance-simak/admin-leader/admin-leader-docs-api-v1.md`.
- `controllers/AdminLeaderFinanceController.php`, `api/admin.php`, `api/leader.php`, `api/user.php`, `api/auth.php`, `controllers/JamaahFinanceController.php`, `database/`, and every seed are unchanged by this batch; `simak_db` untouched (27 `organization_transactions`, 5 obligations, 8 `payment_transactions`).
- Repo diff for this batch is limited to one new document plus the two tracking docs.

### Open items

1. None for this feature. Phase 2 write actions (record/verify/reject, organization CRUD, correction + audit, Holy Land report, live exchange rate) remain out of scope by contract §1.2 and would need their own task plan; when they land, `writeActionsEnabled` and the `corrected` status must be revisited in `admin-leader-docs-api-v1.md` §1.2 and §2.4.
2. The `monthlyActivity` window is date-relative: re-seed or update §4.5 after 2027-05, when the 2026 fixture months leave the rolling 6-month window.
