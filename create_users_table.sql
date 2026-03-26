-- SQL Schema for Secure Login System
-- Cemetery Records Management System
-- Run: mysql -u root cemetery_db < create_users_table.sql

DROP TABLE IF EXISTS `users`;

CREATE TABLE `users` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `email` VARCHAR(255) NOT NULL UNIQUE,
  `password` VARCHAR(255) NOT NULL,
  `role` ENUM('admin', 'staff') NOT NULL DEFAULT 'staff',
  `attempts` INT(11) NOT NULL DEFAULT 0,
  `last_attempt` DATETIME NULL,
  `status` ENUM('active', 'pending', 'inactive') DEFAULT 'active',
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_email` (`email`),
  INDEX `idx_attempts` (`attempts`),
  INDEX `idx_last_attempt` (`last_attempt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sample data (optional - remove if not needed)
-- Admin account (password: admin123)
INSERT INTO `users` (`email`, `password`, `role`) VALUES 
('admin@cemetery.local', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'admin'),
('staff@cemetery.local', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'staff');

-- Indexes for performance
ALTER TABLE `users` ADD INDEX `idx_role_status` (`role`, `status`);

-- Verify structure
DESCRIBE users;
SELECT COUNT(*) as user_count FROM users;

