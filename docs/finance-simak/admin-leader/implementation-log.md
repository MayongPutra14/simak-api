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
| 1 — Schema gate, migration, fixtures | 1.1–1.7 | **Blocked at 1.2** (approval required before any DDL) |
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
