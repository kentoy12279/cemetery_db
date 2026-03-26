<?php
/**
 * Cron Job - Automated Database Backup
 * Cemetery Records and Payment Management System
 * 
 * This file should be run daily via cron job or task scheduler
 * Example: 0 0 * * * curl -s http://localhost/api/cron_backup.php
 * Or: 0 0 * * * php /path/to/api/cron_backup.php
 */

// Prevent direct web access for security - optional check
// Uncomment the following lines if you want to restrict direct access
// if (php_sapi_name() !== 'cli' && empty($_SERVER['CRON_JOB'])) {
//     http_response_code(403);
//     echo "Direct access not allowed. This file is intended for cron job execution only.";
//     exit;
// }

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

// Set error logging for cron jobs
error_log("Cron backup job started at " . date('Y-m-d H:i:s'));

try {
    // Check if scheduled backups are enabled
    $db->query("SELECT * FROM settings WHERE setting_key = 'scheduled_backup'");
    $scheduledBackup = $db->single();
    
    $scheduleConfig = ['enabled' => false, 'frequency' => 'daily', 'time' => '00:00'];
    
    if ($scheduledBackup && !empty($scheduledBackup['setting_value'])) {
        $scheduleConfig = json_decode($scheduledBackup['setting_value'], true);
    }
    
    // Check if scheduled backup is enabled
    if (empty($scheduleConfig['enabled'])) {
        $message = "Scheduled backup is disabled. No backup created.";
        error_log($message);
        echo $message . "\n";
        exit(0);
    }
    
    // Determine if we should run backup based on frequency
    $shouldRunBackup = false;
    $frequency = $scheduleConfig['frequency'] ?? 'daily';
    $currentHour = date('H');
    $currentDayOfWeek = date('N'); // 1 (Monday) to 7 (Sunday)
    $currentDayOfMonth = date('j'); // 1 to 31
    
    // Get scheduled time from settings (default 00:00)
    $scheduledTime = $scheduleConfig['time'] ?? '00:00';
    $scheduledHour = explode(':', $scheduledTime)[0];
    
    // Only run at the scheduled hour
    if ((int)$currentHour !== (int)$scheduledHour) {
        $message = "Not scheduled time. Current hour: $currentHour, Scheduled hour: $scheduledHour. No backup created.";
        error_log($message);
        echo $message . "\n";
        exit(0);
    }
    
    // Check frequency
    switch ($frequency) {
        case 'daily':
            $shouldRunBackup = true;
            break;
        case 'weekly':
            // Run on Sunday (day 7) or Monday (day 1) - adjust as needed
            $shouldRunBackup = ($currentDayOfWeek == 1); // Run every Monday
            break;
        case 'monthly':
            // Run on first day of month
            $shouldRunBackup = ($currentDayOfMonth == 1);
            break;
    }
    
    if (!$shouldRunBackup) {
        $message = "Backup skipped based on frequency ($frequency).";
        error_log($message);
        echo $message . "\n";
        exit(0);
    }
    
    // Check if backup already exists for today
    $today = date('Y-m-d');
    $db->query("SELECT COUNT(*) as count FROM backups WHERE DATE(created_at) = :today");
    $db->bind(':today', $today);
    $existingBackup = $db->single();
    
    if ($existingBackup && $existingBackup['count'] > 0) {
        $message = "Backup already exists for today ($today). Skipping.";
        error_log($message);
        echo $message . "\n";
        exit(0);
    }
    
    // Create backups directory if not exists
    if (!is_dir(BACKUP_PATH)) {
        mkdir(BACKUP_PATH, 0755, true);
    }
    
    // Generate backup filename
    $backupName = 'cemetery_backup_' . date('Y-m-d_H-i-s') . '.sql';
    $backupPath = BACKUP_PATH . $backupName;
    
    // Create database backup using the existing function
    $sql = backupDatabase($backupName);
    
    // Write backup to file
    file_put_contents($backupPath, $sql);
    
    // Calculate checksum for integrity verification
    $checksum = hash_file('sha256', $backupPath);
    
    // Get file size
    $fileSize = filesize($backupPath);
    
    // Get system user ID for admin operations (use first admin user)
    $db->query("SELECT id FROM users WHERE role = 'admin' AND status = 'active' ORDER BY id ASC LIMIT 1");
    $adminUser = $db->single();
    $createdBy = $adminUser ? $adminUser['id'] : null;
    
    // Record backup in database
    $db->query("INSERT INTO backups (backup_name, file_path, created_by, file_size, checksum) VALUES (:name, :path, :user_id, :size, :checksum)");
    $db->bind(':name', $backupName);
    $db->bind(':path', $backupPath);
    $db->bind(':user_id', $createdBy);
    $db->bind(':size', $fileSize);
    $db->bind(':checksum', $checksum);
    $db->execute();
    
    // Log the automated backup in audit logs
    if ($createdBy) {
        logAudit($createdBy, 'scheduled_backup', "Automated scheduled backup created: $backupName");
    }
    
    // Clean up old backups (keep last 30 backups)
    $db->query("SELECT id FROM backups ORDER BY created_at DESC LIMIT 30 OFFSET 30");
    $oldBackups = $db->resultSet();
    
    foreach ($oldBackups as $oldBackup) {
        $db->query("SELECT file_path FROM backups WHERE id = :id");
        $db->bind(':id', $oldBackup['id']);
        $backupFile = $db->single();
        
        if ($backupFile && file_exists($backupFile['file_path'])) {
            unlink($backupFile['file_path']);
        }
        
        $db->query("DELETE FROM backups WHERE id = :id");
        $db->bind(':id', $oldBackup['id']);
        $db->execute();
    }
    
    $message = "Scheduled backup completed successfully: $backupName (Size: " . number_format($fileSize / 1024, 2) . " KB)";
    error_log($message);
    echo $message . "\n";
    exit(0);
    
} catch (Exception $e) {
    $errorMessage = "Scheduled backup failed: " . $e->getMessage();
    error_log($errorMessage);
    echo $errorMessage . "\n";
    exit(1);
}
