# Implementation Log — Admin & Leader Finance API (Shared Read Scope)

**Purpose:** chronological, technical record of the PHP backend work for the six shared read-only Admin & Leader finance actions. This file is the raw material for the later Frontend API reference, so every entry must keep exact field names, defaults, error messages, ordering rules, and verification evidence.

**Status:** initialization only. No `.php`, `.sql`, or seed code has been written, and no DDL has been executed. Phase 1.2 (one additive table) is an open approval checkpoint.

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
| 1 — Schema gate, migration, fixtures | 1.1–1.7 | 1.1–1.5 done (table applied locally); 1.6–1.7 next |
| 2 — Controller foundation | 2.1–2.5 | Not started |
| 3 — Shared read model | 3.1–3.5 | Not started |
| 4 — Endpoints A (overview, jamaah) | 4.1–4.3 | Not started |
| 5 — Endpoints B (organization, zone, history) | 5.1–5.3 | Not started |
| 6 — Entrypoint wiring | 6.1–6.3 | Not started |
| 7 — Verification | 7.1–7.7 | Not started |
| 8 — Handoff and acceptance | 8.1–8.2 | Not started |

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
