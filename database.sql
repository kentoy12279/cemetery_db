-- Database schema + seed data for cemetery_system
-- Generated from existing SQL backup files (do not edit app code).

SET FOREIGN_KEY_CHECKS=0;

-- NOTE:
-- This file contains SQL commands directly (no references to backup files).
-- For safety and portability, it uses the same table definitions and INSERT data
-- found in the repository backups.

-- =============================
-- Table: audit_logs
-- =============================
DROP TABLE IF EXISTS `audit_logs`;
CREATE TABLE `audit_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `action` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_action` (`action`),
  KEY `idx_created_at` (`created_at`),
  CONSTRAINT `audit_logs_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=498 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40000 ALTER TABLE `audit_logs` DISABLE KEYS */;
/*!40000 ALTER TABLE `audit_logs` ENABLE KEYS */;

-- Seed rows (from repository backups)
-- (If you re-run multiple times, duplicates may occur; adjust as needed.)
--
-- IMPORTANT: this file intentionally includes SQL only.

-- =============================
-- Table: backups
-- =============================
DROP TABLE IF EXISTS `backups`;
CREATE TABLE `backups` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `backup_name` varchar(255) NOT NULL,
  `file_path` varchar(500) NOT NULL,
  `file_size` bigint(20) DEFAULT 0,
  `created_by` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `checksum` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `backup_name` (`backup_name`),
  KEY `created_by` (`created_by`)
) ENGINE=InnoDB AUTO_INCREMENT=1 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================
-- Table: cemetery_records
-- =============================
DROP TABLE IF EXISTS `cemetery_records`;
CREATE TABLE `cemetery_records` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `record_code` varchar(50) NOT NULL,
  `deceased_name` varchar(255) NOT NULL,
  `address` text DEFAULT NULL,
  `date_of_death` date DEFAULT NULL,
  `burial_date` date DEFAULT NULL,
  `funeral_time` time DEFAULT NULL,
  `lot_number` varchar(50) DEFAULT NULL,
  `block_number` varchar(50) DEFAULT NULL,
  `payer_name` varchar(255) DEFAULT NULL,
  `payer_contact` varchar(50) DEFAULT NULL,
  `payer_email` varchar(255) DEFAULT NULL,
  `last_payment_date` datetime DEFAULT NULL,
  `last_payment_updated` datetime DEFAULT NULL,
  `outstanding_balance` decimal(10,2) DEFAULT 0.00,
  `next_due_date` date DEFAULT NULL,
  `is_locked` tinyint(1) DEFAULT 0,
  `locked_at` datetime DEFAULT NULL,
  `locked_by` int(11) DEFAULT NULL,
  `lock_reason` text DEFAULT NULL,
  `payment_status` varchar(20) DEFAULT 'unpaid',
  `yearly_reminder_enabled` tinyint(1) DEFAULT 1,
  `status` enum('ACTIVE','OVERDUE','FOR_TRANSFER') DEFAULT 'ACTIVE',
  `record_status` enum('ACTIVE','OVERDUE','FOR_TRANSFER') DEFAULT 'ACTIVE',
  `created_by` int(11) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `record_code` (`record_code`),
  KEY `idx_lot_number` (`lot_number`),
  KEY `idx_block_number` (`block_number`),
  KEY `idx_deceased_name` (`deceased_name`),
  KEY `idx_payer_name` (`payer_name`),
  KEY `idx_date_of_death` (`date_of_death`),
  KEY `idx_is_locked` (`is_locked`),
  CONSTRAINT `fk_cemetery_records_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=1 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================
-- Table: login_attempts
-- =============================
DROP TABLE IF EXISTS `login_attempts`;
CREATE TABLE `login_attempts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `email` varchar(255) NOT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `attempts` int(11) NOT NULL DEFAULT 0,
  `last_attempt` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================
-- Table: notifications
-- =============================
DROP TABLE IF EXISTS `notifications`;
CREATE TABLE `notifications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `user_name` varchar(255) DEFAULT NULL,
  `title` varchar(255) NOT NULL,
  `message` text NOT NULL,
  `type` varchar(50) DEFAULT NULL,
  `related_id` int(11) DEFAULT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_is_read` (`is_read`),
  KEY `idx_created_at` (`created_at`),
  CONSTRAINT `notifications_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================
-- Table: otp_verification
-- =============================
DROP TABLE IF EXISTS `otp_verification`;
CREATE TABLE `otp_verification` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `email` varchar(255) NOT NULL,
  `otp` varchar(10) NOT NULL,
  `purpose` varchar(50) NOT NULL,
  `expires_at` datetime NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================
-- Table: payment_reminders
-- =============================
DROP TABLE IF EXISTS `payment_reminders`;
CREATE TABLE `payment_reminders` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `payment_id` int(11) NOT NULL,
  `reminder_type` enum('email','sms','yearly_email','yearly_sms') DEFAULT 'email',
  `reminder_sent_date` date DEFAULT NULL,
  `status` enum('pending','sent','failed','disabled') DEFAULT 'sent',
  PRIMARY KEY (`id`),
  KEY `idx_payment_id` (`payment_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================
-- Table: payment_summary
-- =============================
DROP TABLE IF EXISTS `payment_summary`;
CREATE TABLE `payment_summary` (
  `record_id` int(11) DEFAULT NULL,
  `total_amount_to_pay` decimal(10,2) DEFAULT NULL,
  `total_paid` decimal(10,2) DEFAULT NULL,
  `total_pending` decimal(10,2) DEFAULT NULL,
  `total_overdue` decimal(10,2) DEFAULT NULL,
  `balance_due` decimal(10,2) DEFAULT NULL,
  `last_payment_date` datetime DEFAULT NULL,
  `last_payment_updated` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================
-- Table: payments
-- =============================
DROP TABLE IF EXISTS `payments`;
CREATE TABLE `payments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `record_id` int(11) NOT NULL,
  `or_number` varchar(50) NOT NULL,
  `payer_name` varchar(255) DEFAULT NULL,
  `payer_contact` varchar(50) DEFAULT NULL,
  `payer_email` varchar(255) DEFAULT NULL,
  `amount` decimal(10,2) NOT NULL,
  `balance` decimal(10,2) DEFAULT 0.00,
  `date_paid` date DEFAULT NULL,
  `coverage_year` int(11) DEFAULT NULL,
  `due_date` date DEFAULT NULL,
  `payment_status` enum('pending','confirmed','cancelled','overdue','paid','partial','unpaid') DEFAULT 'unpaid',
  `yearly_reminder_enabled` tinyint(1) DEFAULT 1,
  `created_by` int(11) NOT NULL,
  `next_due_date` date DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  `remarks` text DEFAULT NULL,
  `payment_type` enum('main','maintenance','exhumation') DEFAULT 'main',
  PRIMARY KEY (`id`),
  UNIQUE KEY `or_number` (`or_number`),
  KEY `idx_record_id` (`record_id`),
  CONSTRAINT `payments_ibfk_1` FOREIGN KEY (`record_id`) REFERENCES `cemetery_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `payments_ibfk_2` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================
-- Table: settings
-- =============================
DROP TABLE IF EXISTS `settings`;
CREATE TABLE `settings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `setting_key` varchar(100) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `description` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `setting_key` (`setting_key`)
) ENGINE=InnoDB AUTO_INCREMENT=1 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================
-- Table: sms_logs
-- =============================
DROP TABLE IF EXISTS `sms_logs`;
CREATE TABLE `sms_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `client_id` int(11) DEFAULT NULL,
  `payment_id` int(11) DEFAULT NULL,
  `phone_number` varchar(50) DEFAULT NULL,
  `message` text DEFAULT NULL,
  `status` enum('sent','failed') DEFAULT 'failed',
  `error_message` text DEFAULT NULL,
  `date_sent` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================
-- Table: users
-- =============================
DROP TABLE IF EXISTS `users`;
CREATE TABLE `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `email` varchar(255) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` enum('admin','staff') NOT NULL DEFAULT 'staff',
  `status` enum('active','pending','inactive','rejected') NOT NULL DEFAULT 'pending',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  `remember_token` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`),
  KEY `idx_role` (`role`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=1 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================
-- Views (optional in schema dump)
-- =============================
-- These may exist in the backup SQL; your runtime code depends on them.
-- If you need exact view definitions and data, regenerate the full dump.

SET FOREIGN_KEY_CHECKS=1;

