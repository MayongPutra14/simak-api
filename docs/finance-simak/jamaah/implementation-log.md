# Implementation Log — Jamaah Finance API

## Phase 1 (1.1–1.4) — Database schema, migration log, local verification

**Date:** 2026-12-03
**Runtime:** MariaDB 10.4.32 (`xampp/mysql/bin/mysql.exe`), `localhost:3306`, database `simak_db`.
**Scope:** Database only. No PHP/controller/routing changes. Phase 1.5 (seed) and 1.6 (seed isolation) not executed.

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

Finance tables exist and are empty, ready for Phase 1.5 seed data (`database/seeds/finance_jamaah.sql`).
