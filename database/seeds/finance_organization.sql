-- ========================================================
-- SIMAK — Organization finance deterministic seed (local only)
-- Date: 2026-12-07
--
-- Scope of this file:
--   * Writes ONLY to `organization_transactions`, the single
--     additive table created in database/migrations.sql.
--   * NEVER inserts, updates, or deletes rows in the protected
--     tables: app_settings, attendances, events, keberangkatan,
--     landing_sections, users (6 legacy) and payment_items,
--     user_payment_obligations, payment_transactions,
--     exchange_rates (4 Jamaah finance).
--   * `related_user_id` and `recorded_by` are resolved at runtime
--     with SELECT from `users`; no user id is hardcoded and no
--     user is ever created.
--
-- Idempotency:
--   * Every row carries a deterministic `reference_no`
--     (UNIQUE uq_org_reference) and the inserts use
--     ON DUPLICATE KEY UPDATE. Re-running this file updates the
--     same 27 rows and never duplicates a row.
--
-- Date strategy (why there are two reference families):
--   * ORG-2025-* : the stable cross-month fixture (Jan–Sep 2025,
--     6 posted months + the pending/void rows). Survives forever
--     and drives design 02/04/05 ordering, filters, and periods.
--   * ORG-2026-* : posted income + expense per zone inside the
--     current 6-month WIB window (2026-08, 2026-10, 2026-12) so
--     design 01 `monthlyActivity` (current month + previous 5)
--     is non-empty when Phase 4 is verified on the 2026-12
--     baseline. monthlyActivity is date-relative by contract.
--
-- Expected totals for the seeded family (Phase 1.7 / Phase 7 proof):
--   seeded rows            = 27
--   posted rows            = 24   (effective: 12 × 2025 + 12 × 2026)
--   pending rows           = 2    (C income 5000000, E expense 2500000)
--   void rows              = 1    (D expense 3100000)
--   posted income          = 156000000
--   posted expense         = 67150000
--   posted balance         = 88850000
--   per-zone posted (income / expense / balance / any-status rows):
--     A  34000000 / 12150000 / 21850000 / 4
--     B  26200000 / 15650000 / 10550000 / 4
--     C  26000000 / 10800000 / 15200000 / 5
--     D  28600000 / 12900000 / 15700000 / 5
--     E  18900000 /  6500000 / 12400000 / 5
--     F  22300000 /  9150000 / 13150000 / 4
--   monthlyActivity (posted, 2026 window):
--     2026-08 income 17200000 / expense 6300000
--     2026-10 income 18600000 / expense 7700000
--     2026-12 income 12200000 / expense 4100000
--
-- Reference: docs/finance-simak/admin-leader/tasks.md §1.6–§1.7
-- ========================================================

-- --------------------------------------------------------
-- 1. Runtime identity resolution (no hardcoded ids)
-- --------------------------------------------------------

-- Admin actor for recorded_by (NULL when no admin exists).
SET @admin_id := (
  SELECT id FROM users
  WHERE role = 'admin'
  ORDER BY id LIMIT 1
);

-- Realistic related jamaah, resolved per zone by lowest id.
-- Zone E has no jamaah in the current data set, so its rows stay NULL.
SET @jamaah_b := (
  SELECT id FROM users
  WHERE role = 'user' AND zona = 'B'
  ORDER BY id LIMIT 1
);
SET @jamaah_f := (
  SELECT id FROM users
  WHERE role = 'user' AND zona = 'F'
  ORDER BY id LIMIT 1
);

-- --------------------------------------------------------
-- 2. 2025 posted fixture — zones A–F, income + expense,
--    one month per zone (Jan–Jun), statuses all 'posted'.
-- --------------------------------------------------------

INSERT INTO organization_transactions
  (reference_no, zone, type, amount_idr, description, party_name,
   related_user_id, occurred_at, status, notes, recorded_by)
VALUES
  ('ORG-2025-0115-0001', 'A', 'income', 25000000,
   'Donasi Operasional Sekretariat', 'H. Ahmad Fauzi (Donatur)',
   NULL, '2025-01-15 09:00:00', 'posted', NULL, @admin_id),
  ('ORG-2025-0120-0002', 'A', 'expense', 8750000,
   'Konsumsi Rapat Kerja Zona A', 'CV Berkah Catering Karawang',
   NULL, '2025-01-20 10:30:00', 'posted', NULL, @admin_id),
  ('ORG-2025-0210-0003', 'B', 'income', 18000000,
   'Infaq Pembangunan Aula Manasik',
   (SELECT nama_lengkap FROM users WHERE id = @jamaah_b),
   @jamaah_b, '2025-02-10 08:45:00', 'posted',
   'Infaq sukarela dari jamaah zona B', @admin_id),
  ('ORG-2025-0212-0004', 'B', 'expense', 12750000,
   'Konsumsi & Perlengkapan Manasik', 'Panitia Manasik Zona B',
   NULL, '2025-02-12 13:00:00', 'posted', NULL, @admin_id),
  ('ORG-2025-0310-0005', 'C', 'income', 15000000,
   'Sponsorship Safari Wukuf', 'PT Barokah Travel',
   NULL, '2025-03-10 09:15:00', 'posted', NULL, @admin_id),
  ('ORG-2025-0315-0006', 'C', 'expense', 6200000,
   'Transportasi Bus Shalawat', 'PO Haryanto',
   NULL, '2025-03-15 14:00:00', 'posted', NULL, @admin_id),
  ('ORG-2025-0408-0007', 'D', 'income', 21000000,
   'Donasi Yatim & Dhuafa', 'Yayasan Nurul Iman',
   NULL, '2025-04-08 10:00:00', 'posted', NULL, @admin_id),
  ('ORG-2025-0412-0008', 'D', 'expense', 9800000,
   'Perbaikan Ruang Klinik Zona D', 'CV Karya Bangunan',
   NULL, '2025-04-12 11:20:00', 'posted', NULL, @admin_id),
  ('ORG-2025-0510-0009', 'E', 'income', 12500000,
   'Infaq Operasional Zona E', 'H. Mansur (Donatur)',
   NULL, '2025-05-10 09:30:00', 'posted', NULL, @admin_id),
  ('ORG-2025-0515-0010', 'E', 'expense', 4300000,
   'ATK & Cetak Formulir Manasik', 'Toko Sinar Jaya',
   NULL, '2025-05-15 15:45:00', 'posted', NULL, @admin_id),
  ('ORG-2025-0610-0011', 'F', 'income', 16500000,
   'Infaq Pembinaan Jamaah Zona F',
   (SELECT nama_lengkap FROM users WHERE id = @jamaah_f),
   @jamaah_f, '2025-06-10 08:20:00', 'posted',
   'Infaq sukarela dari jamaah zona F', @admin_id),
  ('ORG-2025-0614-0012', 'F', 'expense', 7250000,
   'Sewa Tenda Manasik', 'CV Tenda Berkah',
   NULL, '2025-06-14 10:10:00', 'posted', NULL, @admin_id)
ON DUPLICATE KEY UPDATE
  zone            = VALUES(zone),
  type            = VALUES(type),
  amount_idr      = VALUES(amount_idr),
  description     = VALUES(description),
  party_name      = VALUES(party_name),
  related_user_id = VALUES(related_user_id),
  occurred_at     = VALUES(occurred_at),
  status          = VALUES(status),
  notes           = VALUES(notes),
  recorded_by     = VALUES(recorded_by);

-- --------------------------------------------------------
-- 3. Non-effective rows — must never reach money totals,
--    but must appear in history / transactionCount.
--    1 pending income (C), 1 pending expense (E), 1 void (D).
--    ORG-2025-0720-0013 keeps recorded_by NULL on purpose so the
--    "actor account missing → recordedBy null" branch is testable.
-- --------------------------------------------------------

INSERT INTO organization_transactions
  (reference_no, zone, type, amount_idr, description, party_name,
   related_user_id, occurred_at, status, notes, recorded_by)
VALUES
  ('ORG-2025-0720-0013', 'C', 'income', 5000000,
   'Setoran Infaq Belum Diverifikasi', 'H. Ridwan (Donatur)',
   NULL, '2025-07-20 09:00:00', 'pending',
   'Menunggu verifikasi admin', NULL),
  ('ORG-2025-0722-0014', 'E', 'expense', 2500000,
   'Pembelian Perlengkapan Belum Diverifikasi', 'Toko Sinar Jaya',
   NULL, '2025-07-22 13:30:00', 'pending',
   'Menunggu verifikasi admin', @admin_id),
  ('ORG-2025-0815-0015', 'D', 'expense', 3100000,
   'Pengeluaran Dibatalkan (Salah Input)', 'CV Karya Bangunan',
   NULL, '2025-08-15 16:30:00', 'void',
   'Dibatalkan: input ganda', @admin_id)
ON DUPLICATE KEY UPDATE
  zone            = VALUES(zone),
  type            = VALUES(type),
  amount_idr      = VALUES(amount_idr),
  description     = VALUES(description),
  party_name      = VALUES(party_name),
  related_user_id = VALUES(related_user_id),
  occurred_at     = VALUES(occurred_at),
  status          = VALUES(status),
  notes           = VALUES(notes),
  recorded_by     = VALUES(recorded_by);

-- --------------------------------------------------------
-- 4. 2026 posted rows — inside the current 6-month WIB window
--    (2026-08 / 2026-10 / 2026-12), income + expense per zone,
--    so design 01 `monthlyActivity` is non-empty.
--    ORG-2026-1204-0112 keeps recorded_by NULL on purpose.
-- --------------------------------------------------------

INSERT INTO organization_transactions
  (reference_no, zone, type, amount_idr, description, party_name,
   related_user_id, occurred_at, status, notes, recorded_by)
VALUES
  ('ORG-2026-0805-0101', 'A', 'income', 9000000,
   'Donasi Kegiatan Manasik Zona A', 'H. Ahmad Fauzi (Donatur)',
   NULL, '2026-08-05 09:00:00', 'posted', NULL, @admin_id),
  ('ORG-2026-0806-0102', 'A', 'expense', 3400000,
   'Konsumsi Rapat Koordinasi Zona A', 'CV Berkah Catering Karawang',
   NULL, '2026-08-06 10:00:00', 'posted', NULL, @admin_id),
  ('ORG-2026-0807-0103', 'B', 'income', 8200000,
   'Infaq Operasional Zona B', 'Hj. Nur Aisyah (Donatur)',
   NULL, '2026-08-07 09:30:00', 'posted', NULL, @admin_id),
  ('ORG-2026-0808-0104', 'B', 'expense', 2900000,
   'Cetak Buku Panduan Manasik', 'Percetakan Amanah',
   NULL, '2026-08-08 14:00:00', 'posted', NULL, @admin_id),
  ('ORG-2026-1005-0105', 'C', 'income', 11000000,
   'Sponsorship Perlengkapan Jamaah', 'PT Barokah Travel',
   NULL, '2026-10-05 09:00:00', 'posted', NULL, @admin_id),
  ('ORG-2026-1006-0106', 'C', 'expense', 4600000,
   'Sewa Kendaraan Operasional', 'PO Haryanto',
   NULL, '2026-10-06 11:15:00', 'posted', NULL, @admin_id),
  ('ORG-2026-1007-0107', 'D', 'income', 7600000,
   'Donasi Program Kesehatan Jamaah', 'Yayasan Nurul Iman',
   NULL, '2026-10-07 10:30:00', 'posted', NULL, @admin_id),
  ('ORG-2026-1008-0108', 'D', 'expense', 3100000,
   'Obat & Peralatan Klinik', 'Apotek Sehat Sentosa',
   NULL, '2026-10-08 15:00:00', 'posted', NULL, @admin_id),
  ('ORG-2026-1201-0109', 'E', 'income', 6400000,
   'Infaq Operasional Zona E', 'H. Mansur (Donatur)',
   NULL, '2026-12-01 09:00:00', 'posted', NULL, @admin_id),
  ('ORG-2026-1202-0110', 'E', 'expense', 2200000,
   'Konsumsi Rapat Zona E', 'Warung Bu Tini',
   NULL, '2026-12-02 13:00:00', 'posted', NULL, @admin_id),
  ('ORG-2026-1203-0111', 'F', 'income', 5800000,
   'Infaq Pembinaan Zona F', 'Hj. Nur Aisyah (Donatur)',
   NULL, '2026-12-03 08:45:00', 'posted', NULL, @admin_id),
  ('ORG-2026-1204-0112', 'F', 'expense', 1900000,
   'Perlengkapan Manasik Zona F', 'Toko Sinar Jaya',
   NULL, '2026-12-04 10:20:00', 'posted', 'Dibayar tunai', NULL)
ON DUPLICATE KEY UPDATE
  zone            = VALUES(zone),
  type            = VALUES(type),
  amount_idr      = VALUES(amount_idr),
  description     = VALUES(description),
  party_name      = VALUES(party_name),
  related_user_id = VALUES(related_user_id),
  occurred_at     = VALUES(occurred_at),
  status          = VALUES(status),
  notes           = VALUES(notes),
  recorded_by     = VALUES(recorded_by);

-- --------------------------------------------------------
-- 5. TEARDOWN — commented out by design. Uncomment and run this
--    whole section to remove ONLY the rows created above.
--    Limited to the seeded reference_no families, so any Phase 2
--    row created through the API is left untouched.
-- --------------------------------------------------------
/*
DELETE FROM organization_transactions
WHERE reference_no LIKE 'ORG-2025-%'
   OR reference_no LIKE 'ORG-2026-%';
*/

-- --------------------------------------------------------
-- 6. Seed self-check (read-only; safe to keep enabled)
-- --------------------------------------------------------

-- 6.1 Resolved runtime identities.
SELECT @admin_id AS recorded_by_user_id,
       @jamaah_b AS related_jamaah_zone_b,
       @jamaah_f AS related_jamaah_zone_f;

-- 6.2 Row counts + duplicate guard for the seeded families.
SELECT
  COUNT(*)                                                    AS seeded_rows,
  COUNT(DISTINCT reference_no)                                AS distinct_references,
  COUNT(*) - COUNT(DISTINCT reference_no)                     AS duplicate_references,
  SUM(status = 'posted')                                      AS posted_rows,
  SUM(status = 'pending')                                     AS pending_rows,
  SUM(status = 'void')                                        AS void_rows
FROM organization_transactions
WHERE reference_no LIKE 'ORG-2025-%'
   OR reference_no LIKE 'ORG-2026-%';

-- 6.3 Per-zone effective money + any-status counts (design 04).
SELECT
  zone,
  SUM(CASE WHEN type = 'income'  AND status = 'posted' THEN amount_idr ELSE 0 END) AS posted_income,
  SUM(CASE WHEN type = 'expense' AND status = 'posted' THEN amount_idr ELSE 0 END) AS posted_expense,
  SUM(CASE WHEN type = 'income'  AND status = 'posted' THEN amount_idr ELSE 0 END)
    - SUM(CASE WHEN type = 'expense' AND status = 'posted' THEN amount_idr ELSE 0 END) AS posted_balance,
  COUNT(*)                                                                        AS any_status_rows
FROM organization_transactions
WHERE reference_no LIKE 'ORG-2025-%'
   OR reference_no LIKE 'ORG-2026-%'
GROUP BY zone
ORDER BY zone;

-- 6.4 Overall effective totals (must be 156000000 / 67150000 / 88850000).
SELECT
  SUM(CASE WHEN type = 'income'  AND status = 'posted' THEN amount_idr ELSE 0 END) AS total_income,
  SUM(CASE WHEN type = 'expense' AND status = 'posted' THEN amount_idr ELSE 0 END) AS total_expense,
  SUM(CASE WHEN type = 'income'  AND status = 'posted' THEN amount_idr ELSE 0 END)
    - SUM(CASE WHEN type = 'expense' AND status = 'posted' THEN amount_idr ELSE 0 END) AS balance
FROM organization_transactions
WHERE reference_no LIKE 'ORG-2025-%'
   OR reference_no LIKE 'ORG-2026-%';

-- 6.5 Design 01 monthlyActivity — date-relative 6-month WIB window
--     (current month + previous 5), posted rows only.
SELECT
  DATE_FORMAT(occurred_at, '%Y-%m')                                    AS month,
  SUM(CASE WHEN type = 'income'  THEN amount_idr ELSE 0 END)           AS income,
  SUM(CASE WHEN type = 'expense' THEN amount_idr ELSE 0 END)           AS expense
FROM organization_transactions
WHERE status = 'posted'
  AND occurred_at >= DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 5 MONTH), '%Y-%m-01')
  AND occurred_at <  DATE_FORMAT(DATE_ADD(CURDATE(), INTERVAL 1 MONTH), '%Y-%m-01')
GROUP BY month
ORDER BY month;

-- 6.6 2025 fixture spread by month/type/status (design 02 periods).
SELECT
  DATE_FORMAT(occurred_at, '%Y-%m') AS month,
  type,
  status,
  COUNT(*)                          AS row_count,
  SUM(amount_idr)                   AS amount
FROM organization_transactions
WHERE reference_no LIKE 'ORG-2025-%'
GROUP BY month, type, status
ORDER BY month, type, status;

-- 6.7 PASS/FAIL anchors for the seeded expectations.
SELECT
  CASE WHEN (SELECT COUNT(*) FROM organization_transactions
             WHERE reference_no LIKE 'ORG-2025-%' OR reference_no LIKE 'ORG-2026-%') = 27
       THEN 'PASS' ELSE 'FAIL' END AS seeded_rows_ok,
  CASE WHEN (SELECT COUNT(*) FROM organization_transactions
             WHERE status = 'posted'
               AND (reference_no LIKE 'ORG-2025-%' OR reference_no LIKE 'ORG-2026-%')) = 24
       THEN 'PASS' ELSE 'FAIL' END AS posted_rows_ok,
  CASE WHEN (SELECT COALESCE(SUM(amount_idr), 0) FROM organization_transactions
             WHERE type = 'income' AND status = 'posted'
               AND (reference_no LIKE 'ORG-2025-%' OR reference_no LIKE 'ORG-2026-%')) = 156000000
       THEN 'PASS' ELSE 'FAIL' END AS posted_income_ok,
  CASE WHEN (SELECT COALESCE(SUM(amount_idr), 0) FROM organization_transactions
             WHERE type = 'expense' AND status = 'posted'
               AND (reference_no LIKE 'ORG-2025-%' OR reference_no LIKE 'ORG-2026-%')) = 67150000
       THEN 'PASS' ELSE 'FAIL' END AS posted_expense_ok,
  CASE WHEN (SELECT COUNT(*) FROM organization_transactions
             WHERE status IN ('pending', 'void')
               AND (reference_no LIKE 'ORG-2025-%' OR reference_no LIKE 'ORG-2026-%')) = 3
       THEN 'PASS' ELSE 'FAIL' END AS non_effective_rows_ok;
