-- ========================================================
-- SIMAK — Jamaah Finance (read-only) schema
-- Date: 2026-12-03
--
-- Additive migration only:
--   * Creates 4 new tables: payment_items, user_payment_obligations,
--     payment_transactions, exchange_rates.
--   * Does NOT alter, drop, or recreate any existing table.
--
-- Reference: docs/finance-simak/jamaah/api-contract.md §9
--            docs/finance-simak/jamaah/tasks.md Phase 1 (D1–D8 approved)
--
-- Type notes:
--   * All IDR amounts are BIGINT UNSIGNED (never FLOAT/DOUBLE).
--   * original_amount is DECIMAL(15,2); exchange_rate is DECIMAL(15,4).
--   * user_id / created_by / recorded_by are signed INT(11) so they can
--     reference the existing `users`.`id` int(11) column.
--   * exchange_rates.last_refresh_attempt_at backs the 10-minute refresh
--     backoff (decision D1/D7).
-- ========================================================

-- --------------------------------------------------------
-- Table structure for table `payment_items`
-- --------------------------------------------------------

CREATE TABLE `payment_items` (
  `id` int(11) unsigned NOT NULL,
  `name` varchar(150) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `category` enum('pilgrim_payment','holy_land_payment') NOT NULL,
  `amount_idr` bigint(20) unsigned NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_category_active` (`category`,`is_active`),
  KEY `idx_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table structure for table `user_payment_obligations`
-- --------------------------------------------------------

CREATE TABLE `user_payment_obligations` (
  `id` int(11) unsigned NOT NULL,
  `user_id` int(11) NOT NULL,
  `payment_item_id` int(11) unsigned NOT NULL,
  `amount_idr` bigint(20) unsigned NOT NULL,
  `status` enum('unpaid','partial','paid') NOT NULL DEFAULT 'unpaid',
  `status_note` varchar(255) DEFAULT NULL,
  `due_date` date DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_item` (`user_id`,`payment_item_id`),
  KEY `idx_user_status` (`user_id`,`status`),
  KEY `idx_user_due` (`user_id`,`due_date`),
  KEY `fk_obl_item` (`payment_item_id`),
  CONSTRAINT `fk_obl_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_obl_item` FOREIGN KEY (`payment_item_id`) REFERENCES `payment_items` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table structure for table `payment_transactions`
-- --------------------------------------------------------

CREATE TABLE `payment_transactions` (
  `id` int(11) unsigned NOT NULL,
  `obligation_id` int(11) unsigned NOT NULL,
  `user_id` int(11) NOT NULL,
  `reference_no` varchar(30) NOT NULL,
  `amount_idr` bigint(20) unsigned NOT NULL,
  `currency` char(3) NOT NULL DEFAULT 'IDR',
  `original_currency` char(3) DEFAULT NULL,
  `original_amount` decimal(15,2) DEFAULT NULL,
  `exchange_rate` decimal(15,4) DEFAULT NULL,
  `exchange_rate_date` date DEFAULT NULL,
  `method` varchar(60) DEFAULT NULL,
  `paid_at` datetime NOT NULL,
  `status` enum('verified','pending','rejected') NOT NULL DEFAULT 'pending',
  `notes` varchar(255) DEFAULT NULL,
  `recorded_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_reference` (`reference_no`),
  KEY `idx_user_paid` (`user_id`,`paid_at`),
  KEY `idx_obligation_status` (`obligation_id`,`status`),
  KEY `fk_tx_recorded_by` (`recorded_by`),
  CONSTRAINT `fk_tx_obl` FOREIGN KEY (`obligation_id`) REFERENCES `user_payment_obligations` (`id`),
  CONSTRAINT `fk_tx_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_tx_recorded_by` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table structure for table `exchange_rates`
-- --------------------------------------------------------

CREATE TABLE `exchange_rates` (
  `id` int(11) unsigned NOT NULL,
  `base_currency` char(3) NOT NULL,
  `quote_currency` char(3) NOT NULL,
  `rate` decimal(15,4) NOT NULL,
  `rate_date` date NOT NULL,
  `source` varchar(30) NOT NULL DEFAULT 'frankfurter',
  `fetched_at` datetime NOT NULL DEFAULT current_timestamp(),
  `last_refresh_attempt_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pair_date` (`base_currency`,`quote_currency`,`rate_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- AUTO_INCREMENT for new tables
-- --------------------------------------------------------

ALTER TABLE `payment_items`
  MODIFY `id` int(11) unsigned NOT NULL AUTO_INCREMENT;

ALTER TABLE `user_payment_obligations`
  MODIFY `id` int(11) unsigned NOT NULL AUTO_INCREMENT;

ALTER TABLE `payment_transactions`
  MODIFY `id` int(11) unsigned NOT NULL AUTO_INCREMENT;

ALTER TABLE `exchange_rates`
  MODIFY `id` int(11) unsigned NOT NULL AUTO_INCREMENT;

-- ========================================================
-- SIMAK — Admin & Leader Finance (shared read scope) schema
-- Date: 2026-12-07
--
-- Additive migration only:
--   * Creates 1 new table: organization_transactions.
--   * Does NOT alter, drop, or recreate any existing table, including the
--     6 legacy tables and the 4 Jamaah finance tables.
--
-- Reference: docs/finance-simak/admin-leader/api-contract.md §10.2
--            docs/finance-simak/admin-leader/tasks.md Phase 1 (D1 approved)
--
-- Type notes:
--   * amount_idr is BIGINT UNSIGNED (never FLOAT/DOUBLE).
--   * related_user_id / recorded_by are signed INT(11) so they can
--     reference the existing `users`.`id` int(11) column.
--   * status has no 'corrected' value; corrections arrive in Phase 2.
-- ========================================================

-- --------------------------------------------------------
-- Table structure for table `organization_transactions`
-- --------------------------------------------------------

CREATE TABLE `organization_transactions` (
  `id` int(11) unsigned NOT NULL,
  `reference_no` varchar(30) NOT NULL,
  `zone` char(1) NOT NULL,
  `type` enum('income','expense') NOT NULL,
  `amount_idr` bigint(20) unsigned NOT NULL,
  `description` varchar(255) NOT NULL,
  `party_name` varchar(150) DEFAULT NULL,
  `related_user_id` int(11) DEFAULT NULL,
  `occurred_at` datetime NOT NULL,
  `status` enum('posted','pending','void') NOT NULL DEFAULT 'posted',
  `notes` varchar(255) DEFAULT NULL,
  `recorded_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_org_reference` (`reference_no`),
  KEY `idx_zone_date` (`zone`,`occurred_at`),
  KEY `idx_type_status` (`type`,`status`),
  KEY `fk_org_user` (`related_user_id`),
  KEY `fk_org_actor` (`recorded_by`),
  CONSTRAINT `fk_org_user` FOREIGN KEY (`related_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_org_actor` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- AUTO_INCREMENT for the new table
-- --------------------------------------------------------

ALTER TABLE `organization_transactions`
  MODIFY `id` int(11) unsigned NOT NULL AUTO_INCREMENT;

-- ========================================================
-- SIMAK — Admin-Only Finance & Shared Audit Trail schema
-- Date: 2026-12-10
--
-- Additive migration only:
--   * Creates 1 new table: finance_audit_logs.
--   * Does NOT alter, drop, or recreate any existing table, including the
--     6 legacy tables and the 5 existing finance tables.
--
-- Reference: docs/finance-simak/admin_only/api-contract.md §14.2
--            docs/finance-simak/admin_only/tasks.md Phase 1.3 (DDL approved 2026-12-10)
--
-- Type notes:
--   * actor_id is INT UNSIGNED and deliberately has NO foreign key, so
--     deleting a user can never delete or block audit history (D2).
--   * entity_id is BIGINT UNSIGNED so no legacy id width is assumed.
--   * before_values is NULL only on create; after_values is never NULL.
--   * No updated_at and no changed_keys column: audit rows are append-only
--     and changed keys are derived at read time.


-- LATEST TABLE
-- ========================================================

-- --------------------------------------------------------
-- Table structure for table `finance_audit_logs`
-- --------------------------------------------------------

CREATE TABLE `finance_audit_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `actor_id` int(10) unsigned NOT NULL,
  `actor_role` enum('admin','leader') NOT NULL,
  `action_type` enum('create','update','correct','manual_override','deactivate','reactivate','verify','reject','void') NOT NULL,
  `entity_type` enum('payment_item','jamaah_payment','jamaah_obligation','organization_transaction') NOT NULL,
  `entity_id` bigint(20) unsigned NOT NULL,
  `reference_no` varchar(40) DEFAULT NULL,
  `zone` char(1) DEFAULT NULL,
  `before_values` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`before_values`)),
  `after_values` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`after_values`)),
  `note` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_zone_created` (`zone`,`created_at`),
  KEY `idx_entity` (`entity_type`,`entity_id`),
  KEY `idx_actor` (`actor_id`),
  KEY `idx_action_created` (`action_type`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ========================================================
-- SIMAK — Security Update: Session & Refresh Token schema
-- Date: 2026-12-17
--
-- Additive migration only:
--   * Creates 2 new tables: user_sessions, refresh_token_history.
--   * Does NOT alter, drop, or recreate any existing table or data.
--
-- Reference: docs/security-update/prd-security-update.md §5.2
--            docs/security-update/tasks.md Phase 2.3
--
-- Rollback:
--   DROP TABLE IF EXISTS `refresh_token_history`;
--   DROP TABLE IF EXISTS `user_sessions`;
--
-- Type notes:
--   * user_sessions.user_id is signed INT(11) to match users.id.
--   * Token hash columns are ASCII/binary so comparisons are exact.
--   * refresh_token_history has no FK so history can outlive sessions.
-- ========================================================

-- --------------------------------------------------------
-- Table structure for table `user_sessions`
-- --------------------------------------------------------

CREATE TABLE `user_sessions` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `session_id` varchar(64) NOT NULL,
  `refresh_token_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `expires_at` datetime NOT NULL,
  `revoked_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `last_used_at` datetime DEFAULT NULL,
  `user_agent` varchar(500) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_session_id` (`session_id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_expires_at` (`expires_at`),
  CONSTRAINT `fk_user_sessions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table structure for table `refresh_token_history`
-- --------------------------------------------------------

CREATE TABLE `refresh_token_history` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `session_id` varchar(64) NOT NULL,
  `token_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `used_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_session_id` (`session_id`),
  UNIQUE KEY `uq_session_token` (`session_id`,`token_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ========================================================
-- SIMAK — Security Update: Login Rate Limit schema
-- Date: 2026-12-17
--
-- Additive migration only:
--   * Creates 1 new table: login_rate_limits.
--   * Does NOT alter, drop, or recreate any existing table or data.
--
-- Reference: docs/security-update/prd-security-update.md §10.2
--            docs/security-update/tasks.md Phase 3.6 (approved 2026-12-17)
--
-- Rollback:
--   DROP TABLE IF EXISTS `login_rate_limits`;
--
-- Type notes:
--   * scope + identifier_hash form the primary key; no user FK because
--     unknown accounts must be rate limited too.
--   * identifier_hash stores SHA-256 of normalized nomor_porsi or client IP;
--     raw credentials/IPs are never stored.
-- ========================================================

-- --------------------------------------------------------
-- Table structure for table `login_rate_limits`
-- --------------------------------------------------------

CREATE TABLE `login_rate_limits` (
  `scope` enum('account','ip') NOT NULL,
  `identifier_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `failed_count` int(11) NOT NULL DEFAULT 0,
  `block_count` int(11) NOT NULL DEFAULT 0,
  `window_started_at` datetime NOT NULL,
  `blocked_until` datetime DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`scope`,`identifier_hash`),
  KEY `idx_blocked_until` (`blocked_until`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
