-- Cemetery System Database Backup
-- Generated: 2026-03-27 05:36:34

DROP TABLE IF EXISTS `audit_logs`;
CREATE TABLE `audit_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `action` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_action` (`action`),
  KEY `idx_created_at` (`created_at`),
  CONSTRAINT `audit_logs_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=350 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `audit_logs` VALUES ('322', '14', 'admin_register', 'Admin account created successfully: canaskentjohn@gmail.com', '::1', '2026-03-27 02:48:04');
INSERT INTO `audit_logs` VALUES ('323', '14', 'add_record', 'Created new record: OTN-2026-0001', '::1', '2026-03-27 02:55:27');
INSERT INTO `audit_logs` VALUES ('324', '14', 'add_payment', 'Added payment OR#: OR-202603-00001 for record ID: 50 - Amount: 5000 - Status: partial - Total Paid: 5000 - Balance: 20000', '::1', '2026-03-27 02:55:52');
INSERT INTO `audit_logs` VALUES ('325', '14', 'add_payment', 'Added payment OR#: OR-202603-00002 for record ID: 50 - Amount: 20000 - Status: paid - Total Paid: 25000 - Balance: 0', '::1', '2026-03-27 02:56:50');
INSERT INTO `audit_logs` VALUES ('326', '14', 'logout', 'User logged out', '::1', '2026-03-27 02:57:00');
INSERT INTO `audit_logs` VALUES ('327', '14', 'admin_hidden_access', 'Admin accessed via hidden hotkey', '::1', '2026-03-27 03:22:40');
INSERT INTO `audit_logs` VALUES ('328', '14', 'logout', 'User logged out', '::1', '2026-03-27 03:23:06');
INSERT INTO `audit_logs` VALUES ('329', '15', 'staff_register', 'Staff registered successfully - pending approval', '::1', '2026-03-27 03:24:09');
INSERT INTO `audit_logs` VALUES ('330', '14', 'admin_hidden_access', 'Admin accessed via hidden hotkey', '::1', '2026-03-27 03:24:18');
INSERT INTO `audit_logs` VALUES ('331', '14', 'approve_staff', 'Approved staff user ID: 15 (kentcanas5@gmail.com)', '::1', '2026-03-27 03:24:23');
INSERT INTO `audit_logs` VALUES ('332', '14', 'logout', 'User logged out', '::1', '2026-03-27 03:24:26');
INSERT INTO `audit_logs` VALUES ('333', '15', 'logout', 'Staff logged out', '::1', '2026-03-27 04:24:12');
INSERT INTO `audit_logs` VALUES ('334', '15', 'staff_login', 'Staff logged in', '::1', '2026-03-27 04:27:00');
INSERT INTO `audit_logs` VALUES ('335', '15', 'staff_add_record', 'Staff added record: OTN-2026-0002', '::1', '2026-03-27 04:30:03');
INSERT INTO `audit_logs` VALUES ('336', '15', 'logout', 'User logged out', '::1', '2026-03-27 04:47:39');
INSERT INTO `audit_logs` VALUES ('337', '14', 'admin_hidden_access', 'Admin accessed via hidden hotkey', '::1', '2026-03-27 04:47:46');
INSERT INTO `audit_logs` VALUES ('338', '14', 'add_payment', 'Added payment OR#: OR-202603-00003 for record ID: 51 - Amount: 250 - Status: partial - Total Paid: 250 - Balance: 250', '::1', '2026-03-27 04:48:18');
INSERT INTO `audit_logs` VALUES ('339', '14', 'logout', 'User logged out', '::1', '2026-03-27 04:49:49');
INSERT INTO `audit_logs` VALUES ('340', '15', 'staff_login', 'Staff logged in', '::1', '2026-03-27 04:50:09');
INSERT INTO `audit_logs` VALUES ('341', '15', 'logout', 'Staff logged out', '::1', '2026-03-27 05:10:34');
INSERT INTO `audit_logs` VALUES ('342', '14', 'admin_hidden_access', 'Admin accessed via hidden hotkey', '::1', '2026-03-27 05:15:06');
INSERT INTO `audit_logs` VALUES ('343', '14', 'lock_payment', 'Locked payment ID: 97. Reason: Payment verified (confirmed)', '::1', '2026-03-27 05:19:47');
INSERT INTO `audit_logs` VALUES ('344', '14', 'lock_payment', 'Locked payment ID: 97. Reason: Payment verified (confirmed)', '::1', '2026-03-27 05:19:47');
INSERT INTO `audit_logs` VALUES ('345', '14', 'verify_payment', 'Verified payment ID: 97 (status: unpaid → confirmed), OR#: 234324', '::1', '2026-03-27 05:19:47');
INSERT INTO `audit_logs` VALUES ('346', '14', 'delete_record', 'Deleted record ID: 51', '::1', '2026-03-27 05:25:17');
INSERT INTO `audit_logs` VALUES ('347', '14', 'add_record', 'Created new record: OTN-2026-0002', '::1', '2026-03-27 05:25:50');
INSERT INTO `audit_logs` VALUES ('348', '14', 'add_payment', 'Added payment OR#: OR-202603-00003 for record ID: 52 - Amount: 999 - Status: partial - Total Paid: 999 - Balance: 3000', '::1', '2026-03-27 05:26:06');
INSERT INTO `audit_logs` VALUES ('349', '14', 'update_settings', 'Updated payment settings', '::1', '2026-03-27 05:28:34');

DROP TABLE IF EXISTS `backups`;
CREATE TABLE `backups` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `backup_name` varchar(255) NOT NULL,
  `file_path` varchar(500) NOT NULL,
  `file_size` bigint(20) DEFAULT 0,
  `created_by` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `checksum` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_created_by` (`created_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

DROP TABLE IF EXISTS `cemetery_records`;
CREATE TABLE `cemetery_records` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `record_code` varchar(50) NOT NULL,
  `deceased_name` varchar(255) NOT NULL,
  `date_of_burial` date NOT NULL,
  `funeral_time` time DEFAULT NULL,
  `lot_number` varchar(50) NOT NULL,
  `block_number` varchar(50) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `payer_name` varchar(255) NOT NULL,
  `payer_contact` varchar(50) DEFAULT NULL,
  `payer_email` varchar(255) DEFAULT NULL,
  `last_payment_date` date DEFAULT NULL,
  `last_payment_update` datetime DEFAULT NULL,
  `outstanding_balance` decimal(10,2) DEFAULT 0.00,
  `next_due_date` date DEFAULT NULL,
  `is_locked` tinyint(1) NOT NULL DEFAULT 0,
  `locked_at` datetime DEFAULT NULL,
  `locked_by` int(11) DEFAULT NULL,
  `lock_reason` text DEFAULT NULL,
  `payment_status` varchar(20) DEFAULT 'unpaid',
  `total_amount_to_pay` decimal(10,2) DEFAULT 500.00,
  `total_paid` decimal(10,2) DEFAULT 0.00,
  `balance` decimal(10,2) DEFAULT 0.00,
  `created_by` int(11) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL ON UPDATE current_timestamp(),
  `DEFAULT_MAINTENANCE_FEE` decimal(10,2) NOT NULL DEFAULT 500.00 COMMENT 'Default yearly maintenance fee',
  PRIMARY KEY (`id`),
  UNIQUE KEY `record_code` (`record_code`),
  KEY `idx_record_code` (`record_code`),
  KEY `idx_lot_number` (`lot_number`),
  KEY `idx_deceased_name` (`deceased_name`),
  KEY `idx_payer_name` (`payer_name`),
  KEY `idx_date_of_burial` (`date_of_burial`),
  KEY `idx_is_locked` (`is_locked`),
  KEY `created_by` (`created_by`),
  CONSTRAINT `cemetery_records_ibfk_1` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=53 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `cemetery_records` VALUES ('50', 'OTN-2026-0001', 'kent John', '2002-02-02', '14:22:00', '5', '3', 'asfasf', 'JOHN', '09302166950', NULL, '2026-03-27', '2026-03-27 02:56:50', '0.00', NULL, '1', '2026-03-27 02:56:50', '14', 'Payment fully paid - auto-locked', 'Paid', '25000.00', '25000.00', '0.00', '14', '2026-03-27 02:55:27', '2026-03-27 02:56:50', '500.00');
INSERT INTO `cemetery_records` VALUES ('52', 'OTN-2026-0002', 'dsfdsf', '2002-05-05', '15:33:00', '3', '2', 'dsfsfs', 'dfsdf', '324324324', NULL, '2026-03-27', '2026-03-27 05:26:06', '0.00', NULL, '0', NULL, NULL, NULL, 'Partial', '3999.00', '999.00', '3000.00', '14', '2026-03-27 05:25:50', '2026-03-27 05:26:06', '500.00');

DROP TABLE IF EXISTS `login_attempts`;
CREATE TABLE `login_attempts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `email` varchar(255) NOT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `attempts` int(11) DEFAULT 0,
  `locked_until` datetime DEFAULT NULL,
  `last_attempt` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_email` (`email`),
  KEY `idx_locked` (`locked_until`),
  KEY `idx_attempts` (`attempts`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `notifications`;
CREATE TABLE `notifications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `type` varchar(50) NOT NULL,
  `title` varchar(255) NOT NULL,
  `message` text NOT NULL,
  `link` varchar(500) DEFAULT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `read_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_is_read` (`is_read`),
  KEY `idx_type` (`type`),
  KEY `idx_created_at` (`created_at`),
  CONSTRAINT `notifications_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `otp_verification`;
CREATE TABLE `otp_verification` (
  `id` int(11) NOT NULL,
  `email` varchar(255) NOT NULL,
  `otp` varchar(10) NOT NULL,
  `purpose` varchar(50) NOT NULL,
  `expires_at` datetime NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `payment_reminders`;
CREATE TABLE `payment_reminders` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `payment_id` int(11) NOT NULL,
  `reminder_type` enum('email','sms') NOT NULL,
  `reminder_sent_date` date NOT NULL,
  `status` enum('sent','failed') DEFAULT 'sent',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_payment_id` (`payment_id`),
  KEY `idx_reminder_date` (`reminder_sent_date`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

DROP TABLE IF EXISTS `payment_summary`;
CREATE TABLE `payment_summary` (
  `record_id` int(11) DEFAULT NULL,
  `record_code` varchar(50) DEFAULT NULL,
  `deceased_name` varchar(255) DEFAULT NULL,
  `lot_number` varchar(50) DEFAULT NULL,
  `total_amount_to_pay` decimal(10,2) DEFAULT NULL,
  `total_paid` decimal(32,2) DEFAULT NULL,
  `total_pending` decimal(32,2) DEFAULT NULL,
  `total_overdue` decimal(32,2) DEFAULT NULL,
  `balance_due` decimal(33,2) DEFAULT NULL,
  `last_payment_date` date DEFAULT NULL,
  `payment_count` bigint(21) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `payments`;
CREATE TABLE `payments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `record_id` int(11) NOT NULL,
  `or_number` varchar(50) NOT NULL,
  `payer_name` varchar(255) DEFAULT NULL,
  `amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `balance` decimal(10,2) DEFAULT 0.00,
  `date_paid` date DEFAULT NULL,
  `coverage_year` int(11) NOT NULL,
  `due_date` date NOT NULL,
  `next_due_date` date DEFAULT NULL,
  `payment_status` enum('pending','confirmed','cancelled','overdue','paid','partial','unpaid') NOT NULL DEFAULT 'pending',
  `is_locked` tinyint(1) NOT NULL DEFAULT 0,
  `locked_by` int(11) DEFAULT NULL,
  `locked_at` datetime DEFAULT NULL,
  `lock_reason` text DEFAULT NULL,
  `yearly_reminder_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `reminder_sent` enum('no','yes') DEFAULT 'no',
  `remarks` text DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL ON UPDATE current_timestamp(),
  `status` varchar(20) DEFAULT 'pending',
  `verified_by` int(11) DEFAULT NULL,
  `verified_at` datetime DEFAULT NULL,
  `checksum` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `or_number` (`or_number`),
  KEY `idx_record_id` (`record_id`),
  KEY `idx_or_number` (`or_number`),
  KEY `idx_payment_status` (`payment_status`),
  KEY `idx_due_date` (`due_date`),
  KEY `idx_coverage_year` (`coverage_year`),
  KEY `idx_date_paid` (`date_paid`),
  KEY `idx_record_coverage` (`record_id`,`coverage_year`),
  KEY `created_by` (`created_by`),
  CONSTRAINT `payments_ibfk_1` FOREIGN KEY (`record_id`) REFERENCES `cemetery_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `payments_ibfk_2` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=101 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `payments` VALUES ('94', '50', '12434324', 'JOHN', '25000.00', '0.00', '2026-03-27', '2026', '2026-04-26', NULL, 'unpaid', '0', NULL, NULL, NULL, '1', 'no', NULL, '14', '2026-03-27 02:55:27', NULL, 'pending', NULL, NULL, NULL);
INSERT INTO `payments` VALUES ('95', '50', 'OR-202603-00001', NULL, '5000.00', '20000.00', '2026-03-27', '2026', '2027-03-27', NULL, 'partial', '0', NULL, NULL, NULL, '1', 'no', '', '14', '2026-03-27 02:55:52', '2026-03-27 02:55:52', 'pending', NULL, NULL, NULL);
INSERT INTO `payments` VALUES ('96', '50', 'OR-202603-00002', NULL, '20000.00', '0.00', '2026-03-27', '2026', '2027-03-27', NULL, 'paid', '1', '14', '2026-03-27 02:56:50', 'Payment fully paid - auto-locked', '1', 'no', '', '14', '2026-03-27 02:56:50', '2026-03-27 02:56:50', 'pending', NULL, NULL, NULL);
INSERT INTO `payments` VALUES ('99', '52', '324324', 'dfsdf', '3999.00', '0.00', '2026-03-27', '2026', '2026-04-26', NULL, 'unpaid', '0', NULL, NULL, NULL, '1', 'no', NULL, '14', '2026-03-27 05:25:50', NULL, 'pending', NULL, NULL, NULL);
INSERT INTO `payments` VALUES ('100', '52', 'OR-202603-00003', NULL, '999.00', '3000.00', '2026-03-27', '2026', '2027-03-27', NULL, 'partial', '0', NULL, NULL, NULL, '1', 'no', '', '14', '2026-03-27 05:26:06', '2026-03-27 05:26:06', 'pending', NULL, NULL, NULL);

DROP TABLE IF EXISTS `settings`;
CREATE TABLE `settings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `setting_key` varchar(100) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `description` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `setting_key` (`setting_key`),
  KEY `idx_setting_key` (`setting_key`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `settings` VALUES ('1', 'payment_settings', '{\"default_due_days\":30,\"enable_reminders\":true,\"reminder_days_before\":7}', 'Payment configuration', '2026-03-27 05:28:34', '2026-03-27 05:28:34');

DROP TABLE IF EXISTS `sms_logs`;
CREATE TABLE `sms_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `client_id` int(11) DEFAULT NULL,
  `payment_id` int(11) DEFAULT NULL,
  `phone_number` varchar(50) NOT NULL,
  `message` text NOT NULL,
  `status` enum('pending','sent','failed','disabled') NOT NULL DEFAULT 'pending',
  `error_message` text DEFAULT NULL,
  `message_id` varchar(100) DEFAULT NULL,
  `date_sent` datetime NOT NULL DEFAULT current_timestamp(),
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_client_id` (`client_id`),
  KEY `idx_payment_id` (`payment_id`),
  KEY `idx_status` (`status`),
  KEY `idx_date_sent` (`date_sent`),
  CONSTRAINT `sms_logs_ibfk_1` FOREIGN KEY (`client_id`) REFERENCES `cemetery_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `sms_logs_ibfk_2` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `users`;
CREATE TABLE `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `email` varchar(255) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` enum('admin','staff') NOT NULL DEFAULT 'staff',
  `status` enum('active','pending','inactive','rejected') NOT NULL DEFAULT 'pending',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL ON UPDATE current_timestamp(),
  `remember_token` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`),
  KEY `idx_email` (`email`),
  KEY `idx_role` (`role`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=16 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `users` VALUES ('14', 'canaskentjohn@gmail.com', '$2y$10$SlxF53Al/UsnrUd8NcSZj.QC8d12ivf9fUDoAWcOXQGoquttabDFm', 'admin', 'active', '2026-03-27 02:48:04', NULL, NULL);
INSERT INTO `users` VALUES ('15', 'kentcanas5@gmail.com', '$2y$10$uoHa3.ZbKEUzu5o9r1i3suJE5sAKMpCUrkwj8PK5dLfQqCed8G1.K', 'staff', 'active', '2026-03-27 03:24:09', '2026-03-27 03:24:23', NULL);

DROP TABLE IF EXISTS `v_overdue_payments`;
CREATE TABLE `v_overdue_payments` (
  `payment_id` int(11) DEFAULT NULL,
  `or_number` varchar(50) DEFAULT NULL,
  `amount` decimal(10,2) DEFAULT NULL,
  `due_date` date DEFAULT NULL,
  `coverage_year` int(11) DEFAULT NULL,
  `payment_status` enum('pending','confirmed','cancelled','overdue','paid','partial','unpaid') DEFAULT NULL,
  `record_id` int(11) DEFAULT NULL,
  `record_code` varchar(50) DEFAULT NULL,
  `deceased_name` varchar(255) DEFAULT NULL,
  `lot_number` varchar(50) DEFAULT NULL,
  `payer_name` varchar(255) DEFAULT NULL,
  `payer_contact` varchar(50) DEFAULT NULL,
  `days_overdue` int(7) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `v_payment_status_summary`;
CREATE TABLE `v_payment_status_summary` (
  `payment_status` enum('pending','confirmed','cancelled','overdue','paid','partial','unpaid') DEFAULT NULL,
  `total_count` bigint(21) DEFAULT NULL,
  `total_amount` decimal(32,2) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `v_payment_summary`;
CREATE TABLE `v_payment_summary` (
  `record_id` int(11) DEFAULT NULL,
  `record_code` varchar(50) DEFAULT NULL,
  `deceased_name` varchar(255) DEFAULT NULL,
  `lot_number` varchar(50) DEFAULT NULL,
  `payer_name` varchar(255) DEFAULT NULL,
  `is_locked` tinyint(1) DEFAULT NULL,
  `total_payments` bigint(21) DEFAULT NULL,
  `total_paid` decimal(32,2) DEFAULT NULL,
  `total_pending` decimal(32,2) DEFAULT NULL,
  `last_payment_date` date DEFAULT NULL,
  `last_due_date` date DEFAULT NULL,
  `latest_coverage_year` bigint(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

