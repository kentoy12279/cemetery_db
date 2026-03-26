<?php
/**
 * SMS Payment Reminders - Automated Script
 * Cemetery Records and Payment Management System
 * 
 * This script sends automatic SMS reminders to clients for:
 * - 3 days before due date
 * - On due date
 * - Overdue payments
 * 
 * Run this script daily via Windows Task Scheduler or cron job
 * 
 * Usage: php send_reminders.php
 * 
 * Example cron (Linux): 0 8 * * * php /path/to/api/send_reminders.php
 * Example Task Scheduler (Windows): Create task to run php.exe with this script
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

// Set timezone
date_default_timezone_set('Asia/Manila');

// Disable session requirements for CLI
define('CLI_MODE', true);

// Output formatting for CLI
function cli_output($message, $type = 'info') {
    $timestamp = date('Y-m-d H:i:s');
    $prefix = match($type) {
        'success' => '[✓]',
        'error' => '[✗]',
        'warning' => '[!]',
        default => '[i]'
    };
    echo "$timestamp $prefix $message\n";
}

// Check if running from CLI
$isCLI = php_sapi_name() === 'cli';

if (!$isCLI) {
    // Web access - show simple message
    die('This script should be run via command line or scheduled task.');
}

cli_output("Starting SMS Payment Reminders Process...");
cli_output("Date: " . date('Y-m-d') . " | Time: " . date('H:i:s'));

// ============================================
// CONFIGURATION
// ============================================

$settings = [
    'reminder_days_before' => defined('SMS_REMINDER_DAYS_BEFORE') ? SMS_REMINDER_DAYS_BEFORE : 3,
    'send_on_due_date' => defined('SMS_SEND_ON_DUE_DATE') ? SMS_SEND_ON_DUE_DATE : true,
    'send_overdue' => defined('SMS_SEND_OVERDUE') ? SMS_SEND_OVERDUE : true,
    'sms_enabled' => defined('SMS_ENABLED') ? SMS_ENABLED : false
];

if (!$settings['sms_enabled']) {
    cli_output("SMS reminders are disabled. Enable in config/constants.php", 'warning');
    exit(0);
}

// ============================================
// GET PAYMENTS THAT NEED REMINDERS
// ============================================

// Query: Get all unpaid payments with their client information
$db->query("SELECT 
                p.id as payment_id,
                p.or_number,
                p.amount,
                p.due_date,
                p.payment_status,
                cr.id as record_id,
                cr.deceased_name,
                cr.lot_number,
                cr.payer_name,
                cr.payer_contact,
                cr.record_code
            FROM payments p
            JOIN cemetery_records cr ON p.record_id = cr.id
            WHERE p.payment_status IN ('pending', 'overdue')
            AND (p.due_date <= DATE_ADD(CURDATE(), INTERVAL :days_ahead DAY))
            ORDER BY p.due_date ASC");

$db->bind(':days_ahead', $settings['reminder_days_before'], PDO::PARAM_INT);
$payments = $db->resultSet();

$totalPayments = count($payments);
cli_output("Found $totalPayments payments to check for reminders");

// ============================================
// PROCESS EACH PAYMENT
// ============================================

$sentCount = 0;
$failedCount = 0;
$skippedCount = 0;
$today = strtotime(date('Y-m-d'));

foreach ($payments as $payment) {
    $dueDate = strtotime($payment['due_date']);
    $daysUntilDue = floor(($dueDate - $today) / (60 * 60 * 24));
    
    // Determine if we should send a reminder
    $shouldRemind = false;
    $reminderType = '';
    
    // Check: 3 days before due date
    if ($daysUntilDue == $settings['reminder_days_before']) {
        $shouldRemind = true;
        $reminderType = 'upcoming';
    }
    
    // Check: On due date
    if ($settings['send_on_due_date'] && $daysUntilDue == 0) {
        $shouldRemind = true;
        $reminderType = 'due_today';
    }
    
    // Check: Overdue
    if ($settings['send_overdue'] && $daysUntilDue < 0) {
        $shouldRemind = true;
        $reminderType = 'overdue';
    }
    
    // Skip if no reminder needed
    if (!$shouldRemind) {
        $skippedCount++;
        continue;
    }
    
    // Check if reminder already sent today (prevent duplicates)
    $db->query("SELECT COUNT(*) as count FROM sms_logs 
                WHERE payment_id = :payment_id 
                AND DATE(date_sent) = CURDATE() 
                AND status = 'sent'");
    $db->bind(':payment_id', $payment['payment_id']);
    $result = $db->single();
    
    if ($result['count'] > 0) {
        cli_output("Skipping payment #{$payment['or_number']} - reminder already sent today", 'warning');
        $skippedCount++;
        continue;
    }
    
    // Validate phone number
    if (empty($payment['payer_contact'])) {
        cli_output("Skipping payment #{$payment['or_number']} - no phone number", 'warning');
        
        // Log the failed attempt
        $db->query("INSERT INTO sms_logs (client_id, payment_id, phone_number, message, status, error_message, date_sent) 
                    VALUES (:client_id, :payment_id, NULL, NULL, 'failed', 'No phone number', NOW())");
        $db->bind(':client_id', $payment['record_id']);
        $db->bind(':payment_id', $payment['payment_id']);
        $db->execute();
        
        $failedCount++;
        continue;
    }
    
    // Validate and normalize phone number
    $validPhone = validatePhoneNumber($payment['payer_contact']);
    
    if (!$validPhone) {
        cli_output("Invalid phone number for payment #{$payment['or_number']}: {$payment['payer_contact']}", 'error');
        
        // Log the failed attempt
        $db->query("INSERT INTO sms_logs (client_id, payment_id, phone_number, message, status, error_message, date_sent) 
                    VALUES (:client_id, :payment_id, :phone, NULL, 'failed', 'Invalid phone format', NOW())");
        $db->bind(':client_id', $payment['record_id']);
        $db->bind(':payment_id', $payment['payment_id']);
        $db->bind(':phone', $payment['payer_contact']);
        $db->execute();
        
        $failedCount++;
        continue;
    }
    
    // Determine if overdue
    $isOverdue = ($daysUntilDue < 0);
    
    // Format the message
    $message = formatReminderMessage(
        $payment['payer_name'],
        $payment['due_date'],
        $payment['amount'],
        $isOverdue
    );
    
    // Send the SMS
    $smsResult = sendSMS(
        $validPhone,
        $message,
        $payment['record_id'],
        $payment['payment_id']
    );
    
    // Update reminder_sent in payments table if successful
    if ($smsResult['success']) {
        $db->query("UPDATE payments SET reminder_sent = 'yes' WHERE id = :id");
        $db->bind(':id', $payment['payment_id']);
        $db->execute();
        
        cli_output("SMS sent to {$payment['payer_name']} ({$validPhone}) - {$reminderType}", 'success');
        $sentCount++;
    } else {
        cli_output("Failed to send SMS to {$payment['payer_name']}: " . ($smsResult['error'] ?? 'Unknown error'), 'error');
        $failedCount++;
    }
}

// ============================================
// UPDATE OVERDUE PAYMENTS STATUS
// ============================================

$db->query("UPDATE payments 
            SET payment_status = 'overdue' 
            WHERE due_date < CURDATE() 
            AND payment_status NOT IN ('confirmed', 'cancelled', 'overdue')");
$db->execute();

$overdueUpdated = $db->rowCount();

if ($overdueUpdated > 0) {
    cli_output("Updated $overdueUpdated payments to overdue status");
}

// ============================================
// SUMMARY
// ============================================

cli_output("========================================");
cli_output("SMS Reminder Process Completed");
cli_output("========================================");
cli_output("Total payments checked: $totalPayments");
cli_output("SMS sent successfully: $sentCount");
cli_output("SMS failed: $failedCount");
cli_output("Skipped (not due yet or already sent): $skippedCount");
cli_output("========================================");

// Log to file for debugging
$logMessage = date('Y-m-d H:i:s') . " | Sent: $sentCount | Failed: $failedCount | Skipped: $skippedCount\n";
file_put_contents(__DIR__ . '/../logs/sms_reminders.log', $logMessage, FILE_APPEND);

exit(0);

