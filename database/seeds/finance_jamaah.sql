-- ========================================================
-- SIMAK — Jamaah Finance deterministic seed (local only)
-- Date: 2026-12-03
--
-- Scope of this file:
--   * Writes ONLY to the four finance tables created by
--     database/migrations.sql: payment_items,
--     user_payment_obligations, payment_transactions, exchange_rates.
--   * NEVER inserts, updates, or deletes rows in the protected
--     existing tables: app_settings, attendances, events,
--     keberangkatan, landing_sections, users.
--   * The target jamaah and the optional admin `recorded_by` are
--     resolved at runtime with SELECT from `users`; no user id is
--     hardcoded and no user is ever created.
--
-- Idempotency:
--   * Items are guarded by name (INSERT ... WHERE NOT EXISTS).
--   * Obligations rely on UNIQUE (user_id, payment_item_id).
--   * Transactions rely on UNIQUE reference_no.
--   * The rate row relies on UNIQUE (base, quote, rate_date).
--   Re-running this file does not duplicate rows.
--
-- Expected totals for the seeded jamaah (used by Phase 4 verification):
--   totalObligation  = 58000000
--   totalPaid        = 37000000   (verified only)
--   totalOutstanding = 21000000
--   paidPercentage   = 63.8
--   totalItems       = 5  (paid 1 / partial 2 / unpaid 2)
--   nextDueDate      = 2025-04-14
--   verified count   = 4, last payment 19500000 on 2025-03-15
--   history years    = [2025, 2024]
--
-- Reference: docs/finance-simak/jamaah/tasks.md §1.5–§1.6
-- ========================================================

-- --------------------------------------------------------
-- 1. Runtime identity resolution (no hardcoded ids)
-- --------------------------------------------------------

-- Target jamaah: resolved by nomor_porsi placeholder, jamaah role only.
SET @jamaah_porsi := '1234567890';
SET @jamaah_id := (
  SELECT id FROM users
  WHERE nomor_porsi = @jamaah_porsi AND role = 'user'
  ORDER BY id LIMIT 1
);

-- Optional admin for payment_transactions.recorded_by (NULL when absent).
SET @admin_id := (
  SELECT id FROM users
  WHERE role = 'admin'
  ORDER BY id LIMIT 1
);

-- Deterministic rate date; keeps the exchange_rates row reproducible.
SET @seed_rate_date := '2026-12-03';

-- --------------------------------------------------------
-- 2. Payment items: 4 active across both categories + 1 inactive (BR-09)
-- --------------------------------------------------------

INSERT INTO payment_items (name, description, category, amount_idr, is_active)
SELECT 'Pendaftaran & Manasik Haji',
       'Biaya pendaftaran, administrasi, dan bimbingan manasik',
       'pilgrim_payment', 12500000, 1
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM payment_items WHERE name = 'Pendaftaran & Manasik Haji');

INSERT INTO payment_items (name, description, category, amount_idr, is_active)
SELECT 'Akomodasi Maktab Mina-Arafah',
       'Tenda ber-AC dan fasilitas maktab Armuzna',
       'holy_land_payment', 25000000, 1
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM payment_items WHERE name = 'Akomodasi Maktab Mina-Arafah');

INSERT INTO payment_items (name, description, category, amount_idr, is_active)
SELECT 'Konsumsi & Transportasi Armuzna',
       'Katering dan bus shalawat selama rangkaian Armuzna',
       'holy_land_payment', 10000000, 1
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM payment_items WHERE name = 'Konsumsi & Transportasi Armuzna');

INSERT INTO payment_items (name, description, category, amount_idr, is_active)
SELECT 'Perlengkapan Jamaah',
       'Koper, ihram, dan perlengkapan keberangkatan',
       'pilgrim_payment', 5000000, 1
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM payment_items WHERE name = 'Perlengkapan Jamaah');

-- Inactive item: obligation and history must still be returned (BR-09).
INSERT INTO payment_items (name, description, category, amount_idr, is_active)
SELECT 'Pembinaan Karu & Safari Wukuf',
       'Program pembinaan karu dan safari wukuf (item nonaktif)',
       'pilgrim_payment', 5500000, 0
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM payment_items WHERE name = 'Pembinaan Karu & Safari Wukuf');

-- --------------------------------------------------------
-- 3. Five obligations for the seeded jamaah
--    paid 1 (D2 manual override) / partial 2 / unpaid 2
--    one NULL due_date, one inactive item, total 58000000
-- --------------------------------------------------------

-- O1: manual override (D2). Stored status 'paid' + note although
-- verified paid is 10000000 < 12500000; remainingAmount stays computed.
INSERT INTO user_payment_obligations (user_id, payment_item_id, amount_idr, status, status_note, due_date)
SELECT @jamaah_id, pi.id, 12500000, 'paid',
       'Override manual: pelunasan disepakati, sisa dicicil terpisah',
       '2025-01-31'
FROM payment_items pi
WHERE pi.name = 'Pendaftaran & Manasik Haji' AND @jamaah_id IS NOT NULL
ON DUPLICATE KEY UPDATE
  amount_idr  = VALUES(amount_idr),
  status      = VALUES(status),
  status_note = VALUES(status_note),
  due_date    = VALUES(due_date);

-- O2: partial — 19500000 of 25000000 verified; earliest open due date.
INSERT INTO user_payment_obligations (user_id, payment_item_id, amount_idr, status, status_note, due_date)
SELECT @jamaah_id, pi.id, 25000000, 'partial', NULL, '2025-04-14'
FROM payment_items pi
WHERE pi.name = 'Akomodasi Maktab Mina-Arafah' AND @jamaah_id IS NOT NULL
ON DUPLICATE KEY UPDATE
  amount_idr  = VALUES(amount_idr),
  status      = VALUES(status),
  status_note = VALUES(status_note),
  due_date    = VALUES(due_date);

-- O3: partial — 7500000 of 10000000 verified; NULL due_date case.
INSERT INTO user_payment_obligations (user_id, payment_item_id, amount_idr, status, status_note, due_date)
SELECT @jamaah_id, pi.id, 10000000, 'partial', NULL, NULL
FROM payment_items pi
WHERE pi.name = 'Konsumsi & Transportasi Armuzna' AND @jamaah_id IS NOT NULL
ON DUPLICATE KEY UPDATE
  amount_idr  = VALUES(amount_idr),
  status      = VALUES(status),
  status_note = VALUES(status_note),
  due_date    = VALUES(due_date);

-- O4: unpaid.
INSERT INTO user_payment_obligations (user_id, payment_item_id, amount_idr, status, status_note, due_date)
SELECT @jamaah_id, pi.id, 5000000, 'unpaid', NULL, '2025-06-30'
FROM payment_items pi
WHERE pi.name = 'Perlengkapan Jamaah' AND @jamaah_id IS NOT NULL
ON DUPLICATE KEY UPDATE
  amount_idr  = VALUES(amount_idr),
  status      = VALUES(status),
  status_note = VALUES(status_note),
  due_date    = VALUES(due_date);

-- O5: unpaid on the INACTIVE item — proves BR-09 (no is_active filter).
INSERT INTO user_payment_obligations (user_id, payment_item_id, amount_idr, status, status_note, due_date)
SELECT @jamaah_id, pi.id, 5500000, 'unpaid', NULL, '2025-12-31'
FROM payment_items pi
WHERE pi.name = 'Pembinaan Karu & Safari Wukuf' AND @jamaah_id IS NOT NULL
ON DUPLICATE KEY UPDATE
  amount_idr  = VALUES(amount_idr),
  status      = VALUES(status),
  status_note = VALUES(status_note),
  due_date    = VALUES(due_date);

-- --------------------------------------------------------
-- 4. Eight transactions:
--    4 verified / 2 pending (2025) / 1 rejected / 1 pending (2024)
--    Includes one SAR-FX row and one recorded_by admin.
-- --------------------------------------------------------

-- TX01: verified, O1, 10000000 (2025)
INSERT INTO payment_transactions
  (obligation_id, user_id, reference_no, amount_idr, currency,
   original_currency, original_amount, exchange_rate, exchange_rate_date,
   method, paid_at, status, notes, recorded_by)
SELECT o.id, o.user_id, 'SEED-TRX-2025-0001', 10000000, 'IDR',
       NULL, NULL, NULL, NULL,
       'Transfer Bank BSI', '2025-01-15 09:30:00', 'verified',
       'Angsuran 1 (Pendaftaran)', NULL
FROM user_payment_obligations o
JOIN payment_items pi ON pi.id = o.payment_item_id
WHERE o.user_id = @jamaah_id AND pi.name = 'Pendaftaran & Manasik Haji'
ON DUPLICATE KEY UPDATE
  obligation_id      = VALUES(obligation_id),
  user_id            = VALUES(user_id),
  amount_idr         = VALUES(amount_idr),
  currency           = VALUES(currency),
  original_currency  = VALUES(original_currency),
  original_amount    = VALUES(original_amount),
  exchange_rate      = VALUES(exchange_rate),
  exchange_rate_date = VALUES(exchange_rate_date),
  method             = VALUES(method),
  paid_at            = VALUES(paid_at),
  status             = VALUES(status),
  notes              = VALUES(notes),
  recorded_by        = VALUES(recorded_by);

-- TX02: verified, O3, SAR -> IDR (FX metadata frozen per transaction, 2025)
INSERT INTO payment_transactions
  (obligation_id, user_id, reference_no, amount_idr, currency,
   original_currency, original_amount, exchange_rate, exchange_rate_date,
   method, paid_at, status, notes, recorded_by)
SELECT o.id, o.user_id, 'SEED-TRX-2025-0002', 5000000, 'IDR',
       'SAR', 1020.41, 4900.0000, '2025-02-10',
       'Setoran Tunai Sekretariat', '2025-02-10 10:15:00', 'verified',
       'Setoran tunai dalam SAR', NULL
FROM user_payment_obligations o
JOIN payment_items pi ON pi.id = o.payment_item_id
WHERE o.user_id = @jamaah_id AND pi.name = 'Konsumsi & Transportasi Armuzna'
ON DUPLICATE KEY UPDATE
  obligation_id      = VALUES(obligation_id),
  user_id            = VALUES(user_id),
  amount_idr         = VALUES(amount_idr),
  currency           = VALUES(currency),
  original_currency  = VALUES(original_currency),
  original_amount    = VALUES(original_amount),
  exchange_rate      = VALUES(exchange_rate),
  exchange_rate_date = VALUES(exchange_rate_date),
  method             = VALUES(method),
  paid_at            = VALUES(paid_at),
  status             = VALUES(status),
  notes              = VALUES(notes),
  recorded_by        = VALUES(recorded_by);

-- TX03: verified, O2, 19500000 — latest verified payment (2025-03-15)
INSERT INTO payment_transactions
  (obligation_id, user_id, reference_no, amount_idr, currency,
   original_currency, original_amount, exchange_rate, exchange_rate_date,
   method, paid_at, status, notes, recorded_by)
SELECT o.id, o.user_id, 'SEED-TRX-2025-0003', 19500000, 'IDR',
       NULL, NULL, NULL, NULL,
       'Transfer Bank BSI', '2025-03-15 14:22:00', 'verified',
       'Angsuran 2 (Tahap Pelunasan)', @admin_id
FROM user_payment_obligations o
JOIN payment_items pi ON pi.id = o.payment_item_id
WHERE o.user_id = @jamaah_id AND pi.name = 'Akomodasi Maktab Mina-Arafah'
ON DUPLICATE KEY UPDATE
  obligation_id      = VALUES(obligation_id),
  user_id            = VALUES(user_id),
  amount_idr         = VALUES(amount_idr),
  currency           = VALUES(currency),
  original_currency  = VALUES(original_currency),
  original_amount    = VALUES(original_amount),
  exchange_rate      = VALUES(exchange_rate),
  exchange_rate_date = VALUES(exchange_rate_date),
  method             = VALUES(method),
  paid_at            = VALUES(paid_at),
  status             = VALUES(status),
  notes              = VALUES(notes),
  recorded_by        = VALUES(recorded_by);

-- TX04: verified, O3, 2500000 (2025)
INSERT INTO payment_transactions
  (obligation_id, user_id, reference_no, amount_idr, currency,
   original_currency, original_amount, exchange_rate, exchange_rate_date,
   method, paid_at, status, notes, recorded_by)
SELECT o.id, o.user_id, 'SEED-TRX-2025-0004', 2500000, 'IDR',
       NULL, NULL, NULL, NULL,
       'Setoran Tunai Sekretariat', '2025-03-01 08:05:00', 'verified',
       'Angsuran 1 (Konsumsi Armuzna)', NULL
FROM user_payment_obligations o
JOIN payment_items pi ON pi.id = o.payment_item_id
WHERE o.user_id = @jamaah_id AND pi.name = 'Konsumsi & Transportasi Armuzna'
ON DUPLICATE KEY UPDATE
  obligation_id      = VALUES(obligation_id),
  user_id            = VALUES(user_id),
  amount_idr         = VALUES(amount_idr),
  currency           = VALUES(currency),
  original_currency  = VALUES(original_currency),
  original_amount    = VALUES(original_amount),
  exchange_rate      = VALUES(exchange_rate),
  exchange_rate_date = VALUES(exchange_rate_date),
  method             = VALUES(method),
  paid_at            = VALUES(paid_at),
  status             = VALUES(status),
  notes              = VALUES(notes),
  recorded_by        = VALUES(recorded_by);

-- TX05: pending (2025), O4 — must not count toward paidAmount
INSERT INTO payment_transactions
  (obligation_id, user_id, reference_no, amount_idr, currency,
   original_currency, original_amount, exchange_rate, exchange_rate_date,
   method, paid_at, status, notes, recorded_by)
SELECT o.id, o.user_id, 'SEED-TRX-2025-0005', 3000000, 'IDR',
       NULL, NULL, NULL, NULL,
       'Transfer Bank Mandiri', '2025-03-20 11:00:00', 'pending',
       'Menunggu verifikasi admin', NULL
FROM user_payment_obligations o
JOIN payment_items pi ON pi.id = o.payment_item_id
WHERE o.user_id = @jamaah_id AND pi.name = 'Perlengkapan Jamaah'
ON DUPLICATE KEY UPDATE
  obligation_id      = VALUES(obligation_id),
  user_id            = VALUES(user_id),
  amount_idr         = VALUES(amount_idr),
  currency           = VALUES(currency),
  original_currency  = VALUES(original_currency),
  original_amount    = VALUES(original_amount),
  exchange_rate      = VALUES(exchange_rate),
  exchange_rate_date = VALUES(exchange_rate_date),
  method             = VALUES(method),
  paid_at            = VALUES(paid_at),
  status             = VALUES(status),
  notes              = VALUES(notes),
  recorded_by        = VALUES(recorded_by);

-- TX06: pending (2025) on the INACTIVE item — proves history is kept (BR-09)
INSERT INTO payment_transactions
  (obligation_id, user_id, reference_no, amount_idr, currency,
   original_currency, original_amount, exchange_rate, exchange_rate_date,
   method, paid_at, status, notes, recorded_by)
SELECT o.id, o.user_id, 'SEED-TRX-2025-0006', 2500000, 'IDR',
       NULL, NULL, NULL, NULL,
       'Transfer Bank BRI', '2025-04-02 09:45:00', 'pending',
       'Angsuran pembinaan karu', NULL
FROM user_payment_obligations o
JOIN payment_items pi ON pi.id = o.payment_item_id
WHERE o.user_id = @jamaah_id AND pi.name = 'Pembinaan Karu & Safari Wukuf'
ON DUPLICATE KEY UPDATE
  obligation_id      = VALUES(obligation_id),
  user_id            = VALUES(user_id),
  amount_idr         = VALUES(amount_idr),
  currency           = VALUES(currency),
  original_currency  = VALUES(original_currency),
  original_amount    = VALUES(original_amount),
  exchange_rate      = VALUES(exchange_rate),
  exchange_rate_date = VALUES(exchange_rate_date),
  method             = VALUES(method),
  paid_at            = VALUES(paid_at),
  status             = VALUES(status),
  notes              = VALUES(notes),
  recorded_by        = VALUES(recorded_by);

-- TX07: rejected, O2 — excluded from paidAmount/totalPaid
INSERT INTO payment_transactions
  (obligation_id, user_id, reference_no, amount_idr, currency,
   original_currency, original_amount, exchange_rate, exchange_rate_date,
   method, paid_at, status, notes, recorded_by)
SELECT o.id, o.user_id, 'SEED-TRX-2025-0007', 2000000, 'IDR',
       NULL, NULL, NULL, NULL,
       'Transfer Bank BSI', '2025-02-20 16:40:00', 'rejected',
       'Bukti transfer tidak terbaca', NULL
FROM user_payment_obligations o
JOIN payment_items pi ON pi.id = o.payment_item_id
WHERE o.user_id = @jamaah_id AND pi.name = 'Akomodasi Maktab Mina-Arafah'
ON DUPLICATE KEY UPDATE
  obligation_id      = VALUES(obligation_id),
  user_id            = VALUES(user_id),
  amount_idr         = VALUES(amount_idr),
  currency           = VALUES(currency),
  original_currency  = VALUES(original_currency),
  original_amount    = VALUES(original_amount),
  exchange_rate      = VALUES(exchange_rate),
  exchange_rate_date = VALUES(exchange_rate_date),
  method             = VALUES(method),
  paid_at            = VALUES(paid_at),
  status             = VALUES(status),
  notes              = VALUES(notes),
  recorded_by        = VALUES(recorded_by);

-- TX08: older-year pending (2024), inactive item — drives history year [2024]
INSERT INTO payment_transactions
  (obligation_id, user_id, reference_no, amount_idr, currency,
   original_currency, original_amount, exchange_rate, exchange_rate_date,
   method, paid_at, status, notes, recorded_by)
SELECT o.id, o.user_id, 'SEED-TRX-2024-0008', 1500000, 'IDR',
       NULL, NULL, NULL, NULL,
       'Setoran Tunai Sekretariat', '2024-12-05 13:10:00', 'pending',
       'Setoran awal (arsip 2024)', NULL
FROM user_payment_obligations o
JOIN payment_items pi ON pi.id = o.payment_item_id
WHERE o.user_id = @jamaah_id AND pi.name = 'Pembinaan Karu & Safari Wukuf'
ON DUPLICATE KEY UPDATE
  obligation_id      = VALUES(obligation_id),
  user_id            = VALUES(user_id),
  amount_idr         = VALUES(amount_idr),
  currency           = VALUES(currency),
  original_currency  = VALUES(original_currency),
  original_amount    = VALUES(original_amount),
  exchange_rate      = VALUES(exchange_rate),
  exchange_rate_date = VALUES(exchange_rate_date),
  method             = VALUES(method),
  paid_at            = VALUES(paid_at),
  status             = VALUES(status),
  notes              = VALUES(notes),
  recorded_by        = VALUES(recorded_by);

-- --------------------------------------------------------
-- 5. SAR -> IDR reference rate (no network call needed for Phase 2)
-- --------------------------------------------------------

INSERT INTO exchange_rates
  (base_currency, quote_currency, rate, rate_date, source, fetched_at, last_refresh_attempt_at)
VALUES
  ('SAR', 'IDR', 4901.5200, @seed_rate_date, 'frankfurter', NOW(), NULL)
ON DUPLICATE KEY UPDATE
  rate                    = VALUES(rate),
  source                  = VALUES(source),
  fetched_at              = NOW(),
  last_refresh_attempt_at = NULL;

-- --------------------------------------------------------
-- 6. TEARDOWN — commented out by design. Uncomment and run this
--    whole section to remove ONLY the rows created above.
--    Order matters: transactions -> obligations -> items -> rate.
-- --------------------------------------------------------
/*
SET @jamaah_porsi := '1234567890';
SET @seed_rate_date := '2026-12-03';
SET @jamaah_id := (
  SELECT id FROM users
  WHERE nomor_porsi = @jamaah_porsi AND role = 'user'
  ORDER BY id LIMIT 1
);

DELETE FROM payment_transactions
WHERE reference_no LIKE 'SEED-TRX-%';

DELETE FROM user_payment_obligations
WHERE user_id = @jamaah_id
  AND payment_item_id IN (
    SELECT id FROM payment_items WHERE name IN (
      'Pendaftaran & Manasik Haji',
      'Akomodasi Maktab Mina-Arafah',
      'Konsumsi & Transportasi Armuzna',
      'Perlengkapan Jamaah',
      'Pembinaan Karu & Safari Wukuf'
    )
  );

DELETE FROM payment_items
WHERE name IN (
  'Pendaftaran & Manasik Haji',
  'Akomodasi Maktab Mina-Arafah',
  'Konsumsi & Transportasi Armuzna',
  'Perlengkapan Jamaah',
  'Pembinaan Karu & Safari Wukuf'
);

DELETE FROM exchange_rates
WHERE base_currency = 'SAR'
  AND quote_currency = 'IDR'
  AND rate_date = @seed_rate_date;
*/

-- --------------------------------------------------------
-- 7. Seed self-check (read-only; safe to keep enabled)
-- --------------------------------------------------------

SELECT @jamaah_id AS seeded_user_id, @admin_id AS recorded_by_user_id;

SELECT
  (SELECT COUNT(*) FROM payment_items)                AS payment_items_total,
  (SELECT COUNT(*) FROM user_payment_obligations)     AS obligations_total,
  (SELECT COUNT(*) FROM payment_transactions)         AS transactions_total,
  (SELECT COUNT(*) FROM exchange_rates)               AS exchange_rates_total;

SELECT
  SUM(o.amount_idr)                                            AS total_obligation,
  (
    SELECT COALESCE(SUM(t.amount_idr), 0)
    FROM payment_transactions t
    WHERE t.user_id = @jamaah_id AND t.status = 'verified'
  )                                                            AS total_paid,
  SUM(o.amount_idr) - (
    SELECT COALESCE(SUM(t.amount_idr), 0)
    FROM payment_transactions t
    WHERE t.user_id = @jamaah_id AND t.status = 'verified'
  )                                                            AS total_outstanding
FROM user_payment_obligations o
WHERE o.user_id = @jamaah_id;
