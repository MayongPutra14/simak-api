-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Nov 24, 2026 at 12:17 AM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `simak_db`
--

-- --------------------------------------------------------

--
-- Table structure for table `app_settings`
--

CREATE TABLE `app_settings` (
  `setting_key` varchar(50) NOT NULL,
  `setting_value` decimal(10,2) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `attendances`
--

CREATE TABLE `attendances` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `event_id` int(11) NOT NULL,
  `waktu_absen` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `events`
--

CREATE TABLE `events` (
  `id` int(11) NOT NULL,
  `nama_event` varchar(150) NOT NULL,
  `deskripsi_event` text DEFAULT NULL,
  `tempat` varchar(255) DEFAULT NULL,
  `pembicara` varchar(150) DEFAULT NULL,
  `latitude` decimal(10,8) DEFAULT NULL,
  `longitude` decimal(11,8) DEFAULT NULL,
  `radius` int(11) DEFAULT 100,
  `qr_hash` varchar(50) DEFAULT NULL,
  `waktu_event` datetime DEFAULT NULL,
  `waktu_selesai` datetime DEFAULT NULL,
  `status` enum('mendatang','live','selesai') DEFAULT 'mendatang',
  `jenis_event` enum('leader','jamaah') DEFAULT 'jamaah',
  `zona_target` enum('A','B','C','D','E','F','umum') DEFAULT NULL,
  `file_path` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `exchange_rates`
--

CREATE TABLE `exchange_rates` (
  `id` int(11) unsigned NOT NULL,
  `base_currency` char(3) NOT NULL,
  `quote_currency` char(3) NOT NULL,
  `rate` decimal(15,4) NOT NULL,
  `rate_date` date NOT NULL,
  `source` varchar(30) NOT NULL DEFAULT 'frankfurter',
  `fetched_at` datetime NOT NULL DEFAULT current_timestamp(),
  `last_refresh_attempt_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `finance_audit_logs`
--

CREATE TABLE `finance_audit_logs` (
  `id` bigint(20) unsigned NOT NULL,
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
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `keberangkatan`
--

CREATE TABLE `keberangkatan` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `status_jamaah` enum('aktif','alumni') DEFAULT 'aktif',
  `plot` varchar(50) DEFAULT NULL,
  `kloter` varchar(50) DEFAULT NULL,
  `rombongan` varchar(50) DEFAULT NULL,
  `regu` varchar(50) DEFAULT NULL,
  `posisi_porsi` varchar(100) DEFAULT NULL,
  `status_porsi` varchar(100) DEFAULT NULL,
  `passport` varchar(100) DEFAULT NULL,
  `status_passport` enum('ok','menunggu') DEFAULT 'menunggu',
  `visa` varchar(100) DEFAULT NULL,
  `status_visa` enum('ok','menunggu') DEFAULT 'menunggu',
  `mutasi` enum('ok','menunggu') DEFAULT 'menunggu',
  `bio_metrik` enum('ok','menunggu') DEFAULT 'menunggu',
  `puskesmas` enum('ok','menunggu') DEFAULT 'menunggu',
  `mcu` enum('ok','menunggu') DEFAULT 'menunggu',
  `pelunasan` enum('ok','menunggu') DEFAULT 'menunggu',
  `gform` enum('ok','menunggu') DEFAULT 'menunggu',
  `foto` enum('ok','menunggu') DEFAULT 'menunggu',
  `spph` enum('ok','menunggu') DEFAULT 'menunggu'
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `landing_sections`
--

CREATE TABLE `landing_sections` (
  `id` int(11) NOT NULL,
  `section_key` varchar(50) NOT NULL,
  `is_active` tinyint(4) DEFAULT 1,
  `sort_order` int(11) DEFAULT 1,
  `content` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`content`)),
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `login_rate_limits`
--

CREATE TABLE `login_rate_limits` (
  `scope` enum('account','ip') NOT NULL,
  `identifier_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `failed_count` int(11) NOT NULL DEFAULT 0,
  `block_count` int(11) NOT NULL DEFAULT 0,
  `window_started_at` datetime NOT NULL,
  `blocked_until` datetime DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `organization_transactions`
--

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
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `payment_items`
--

CREATE TABLE `payment_items` (
  `id` int(11) unsigned NOT NULL,
  `name` varchar(150) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `category` enum('pilgrim_payment','holy_land_payment') NOT NULL,
  `amount_idr` bigint(20) unsigned NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `payment_transactions`
--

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
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `refresh_token_history`
--

CREATE TABLE `refresh_token_history` (
  `id` bigint(20) NOT NULL,
  `session_id` varchar(64) NOT NULL,
  `token_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `used_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `user_payment_obligations`
--

CREATE TABLE `user_payment_obligations` (
  `id` int(11) unsigned NOT NULL,
  `user_id` int(11) NOT NULL,
  `payment_item_id` int(11) unsigned NOT NULL,
  `amount_idr` bigint(20) unsigned NOT NULL,
  `status` enum('unpaid','partial','paid') NOT NULL DEFAULT 'unpaid',
  `status_note` varchar(255) DEFAULT NULL,
  `due_date` date DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `user_sessions`
--

CREATE TABLE `user_sessions` (
  `id` bigint(20) NOT NULL,
  `user_id` int(11) NOT NULL,
  `session_id` varchar(64) NOT NULL,
  `refresh_token_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `expires_at` datetime NOT NULL,
  `revoked_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `last_used_at` datetime DEFAULT NULL,
  `user_agent` varchar(500) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` int(11) NOT NULL,
  `nama_lengkap` varchar(150) NOT NULL,
  `nomor_porsi` varchar(50) NOT NULL,
  `whatsapp` varchar(20) NOT NULL,
  `password` varchar(255) NOT NULL,
  `role` enum('admin','user','leader') DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `address` varchar(255) DEFAULT NULL,
  `birthDate` date DEFAULT NULL,
  `birthPlace` varchar(100) DEFAULT NULL,
  `companion` varchar(100) DEFAULT NULL,
  `nama_mahram` varchar(100) DEFAULT NULL,
  `education` varchar(100) DEFAULT NULL,
  `experience` varchar(100) DEFAULT NULL,
  `fatherName` varchar(150) DEFAULT NULL,
  `gender` enum('laki-laki','perempuan') DEFAULT NULL,
  `healthCondition` text DEFAULT NULL,
  `is_completed` tinyint(1) DEFAULT 0,
  `job` varchar(100) DEFAULT NULL,
  `positiveTrait` text DEFAULT NULL,
  `program` varchar(50) DEFAULT NULL,
  `skill` text DEFAULT NULL,
  `subDistrict` varchar(100) DEFAULT NULL,
  `zona` enum('A','B','C','D','E','F') DEFAULT NULL,
  `village` varchar(100) DEFAULT NULL,
  `referensi_nama` varchar(150) DEFAULT NULL,
  `referensi_wa` varchar(20) DEFAULT NULL,
  `referensi_asal` varchar(100) DEFAULT NULL,
  `gambar` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `app_settings`
--
ALTER TABLE `app_settings`
  ADD PRIMARY KEY (`setting_key`);

--
-- Indexes for table `attendances`
--
ALTER TABLE `attendances`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_user_event` (`user_id`,`event_id`),
  ADD KEY `user_id` (`user_id`),
  ADD KEY `event_id` (`event_id`);

--
-- Indexes for table `events`
--
ALTER TABLE `events`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `keberangkatan`
--
ALTER TABLE `keberangkatan`
  ADD PRIMARY KEY (`id`),
  ADD KEY `user_id` (`user_id`);

--
-- Indexes for table `landing_sections`
--
ALTER TABLE `landing_sections`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uk_landing_section_key` (`section_key`);

--
-- Indexes for table `login_rate_limits`
--
ALTER TABLE `login_rate_limits`
  ADD PRIMARY KEY (`scope`,`identifier_hash`),
  ADD KEY `idx_blocked_until` (`blocked_until`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `email` (`nomor_porsi`),
  ADD UNIQUE KEY `nomor_porsi` (`nomor_porsi`);

--
-- Indexes for table `exchange_rates`
--
ALTER TABLE `exchange_rates`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_pair_date` (`base_currency`,`quote_currency`,`rate_date`);

--
-- Indexes for table `finance_audit_logs`
--
ALTER TABLE `finance_audit_logs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_zone_created` (`zone`,`created_at`),
  ADD KEY `idx_entity` (`entity_type`,`entity_id`),
  ADD KEY `idx_actor` (`actor_id`),
  ADD KEY `idx_action_created` (`action_type`,`created_at`);

--
-- Indexes for table `organization_transactions`
--
ALTER TABLE `organization_transactions`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_org_reference` (`reference_no`),
  ADD KEY `idx_zone_date` (`zone`,`occurred_at`),
  ADD KEY `idx_type_status` (`type`,`status`),
  ADD KEY `fk_org_user` (`related_user_id`),
  ADD KEY `fk_org_actor` (`recorded_by`);

--
-- Indexes for table `payment_items`
--
ALTER TABLE `payment_items`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_category_active` (`category`,`is_active`),
  ADD KEY `idx_name` (`name`);

--
-- Indexes for table `payment_transactions`
--
ALTER TABLE `payment_transactions`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_reference` (`reference_no`),
  ADD KEY `idx_user_paid` (`user_id`,`paid_at`),
  ADD KEY `idx_obligation_status` (`obligation_id`,`status`),
  ADD KEY `fk_tx_recorded_by` (`recorded_by`);

--
-- Indexes for table `user_payment_obligations`
--
ALTER TABLE `user_payment_obligations`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_user_item` (`user_id`,`payment_item_id`),
  ADD KEY `idx_user_status` (`user_id`,`status`),
  ADD KEY `idx_user_due` (`user_id`,`due_date`),
  ADD KEY `fk_obl_item` (`payment_item_id`);

--
-- Indexes for table `refresh_token_history`
--
ALTER TABLE `refresh_token_history`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_session_token` (`session_id`,`token_hash`),
  ADD KEY `idx_session_id` (`session_id`);

--
-- Indexes for table `user_sessions`
--
ALTER TABLE `user_sessions`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_session_id` (`session_id`),
  ADD KEY `idx_user_id` (`user_id`),
  ADD KEY `idx_expires_at` (`expires_at`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `attendances`
--
ALTER TABLE `attendances`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=48;

--
-- AUTO_INCREMENT for table `events`
--
ALTER TABLE `events`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=29;

--
-- AUTO_INCREMENT for table `keberangkatan`
--
ALTER TABLE `keberangkatan`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=206;

--
-- AUTO_INCREMENT for table `landing_sections`
--
ALTER TABLE `landing_sections`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=12;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=308;

--
-- AUTO_INCREMENT for table `exchange_rates`
--
ALTER TABLE `exchange_rates`
  MODIFY `id` int(11) unsigned NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;

--
-- AUTO_INCREMENT for table `finance_audit_logs`
--
ALTER TABLE `finance_audit_logs`
  MODIFY `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;

--
-- AUTO_INCREMENT for table `organization_transactions`
--
ALTER TABLE `organization_transactions`
  MODIFY `id` int(11) unsigned NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;

--
-- AUTO_INCREMENT for table `payment_items`
--
ALTER TABLE `payment_items`
  MODIFY `id` int(11) unsigned NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;

--
-- AUTO_INCREMENT for table `payment_transactions`
--
ALTER TABLE `payment_transactions`
  MODIFY `id` int(11) unsigned NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;

--
-- AUTO_INCREMENT for table `user_payment_obligations`
--
ALTER TABLE `user_payment_obligations`
  MODIFY `id` int(11) unsigned NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;

--
-- AUTO_INCREMENT for table `refresh_token_history`
--
ALTER TABLE `refresh_token_history`
  MODIFY `id` bigint(20) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;

--
-- AUTO_INCREMENT for table `user_sessions`
--
ALTER TABLE `user_sessions`
  MODIFY `id` bigint(20) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `attendances`
--
ALTER TABLE `attendances`
  ADD CONSTRAINT `attendances_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
  ADD CONSTRAINT `attendances_ibfk_2` FOREIGN KEY (`event_id`) REFERENCES `events` (`id`);

--
-- Constraints for table `keberangkatan`
--
ALTER TABLE `keberangkatan`
  ADD CONSTRAINT `keberangkatan_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `organization_transactions`
--
ALTER TABLE `organization_transactions`
  ADD CONSTRAINT `fk_org_user` FOREIGN KEY (`related_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_org_actor` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `payment_transactions`
--
ALTER TABLE `payment_transactions`
  ADD CONSTRAINT `fk_tx_obl` FOREIGN KEY (`obligation_id`) REFERENCES `user_payment_obligations` (`id`),
  ADD CONSTRAINT `fk_tx_recorded_by` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_tx_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `user_payment_obligations`
--
ALTER TABLE `user_payment_obligations`
  ADD CONSTRAINT `fk_obl_item` FOREIGN KEY (`payment_item_id`) REFERENCES `payment_items` (`id`),
  ADD CONSTRAINT `fk_obl_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `user_sessions`
--
ALTER TABLE `user_sessions`
  ADD CONSTRAINT `fk_user_sessions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
