<?php
/**
 * Cron Job - Automated Payment Reminders
 * Cemetery Records and Payment Management System
 * 
 * This file should be run daily via cron job or task scheduler
 * Example: 0 8 * * * php /path/to/api/cron_reminders.php
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

// Get payments that need reminders
$db->query("SELECT p.*, cr.deceased_name, cr.lot_number, cr.payer_name, cr.payer_contact, u.email as payer_email
            FROM payments p 
            JOIN cemetery_records cr ON p.record_id = cr.id
            JOIN users u ON cr.created_by = u.id
            WHERE p.payment_status IN ('pending', 'overdue')
            AND (p.due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
                 OR p.due_date < CURDATE())
            ORDER BY p.due_date ASC");

$payments = $db->resultSet();

$reminderCount = 0;

foreach ($payments as $payment) {
    $isOverdue = strtotime($payment['due_date']) < time();
    $daysUntilDue = floor((strtotime($payment['due_date']) - time()) / (60 * 60 * 24));
    
    // Determine reminder type
    $reminderType = $isOverdue ? 'Overdue Payment Reminder' : 'Upcoming Due Date Reminder';
    
    // Email reminder
    if (!empty($payment['payer_email'])) {
        $subject = "Cemetery Payment $reminderType - {$payment['or_number']}";
        
        $message = "
        <html>
        <head>
            <style>
                body { font-family: Arial, sans-serif; line-height: 1.6; }
                .container { max-width: 600px; margin: 0 auto; padding: 20px; }
                .header { background-color: #2c3e50; color: white; padding: 20px; text-align: center; }
                .content { padding: 20px; background-color: #f9f9f9; }
                .details { margin: 20px 0; }
                .footer { padding: 10px; text-align: center; font-size: 12px; color: #777; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h2>Cemetery Records Management System</h2>
                </div>
                <div class='content'>
                    <h3>$reminderType</h3>
                    <div class='details'>
                        <p><strong>OR Number:</strong> {$payment['or_number']}</p>
                        <p><strong>Deceased Name:</strong> {$payment['deceased_name']}</p>
                        <p><strong>Lot Number:</strong> {$payment['lot_number']}</p>
                        <p><strong>Amount:</strong> " . formatCurrency($payment['amount']) . "</p>
                        <p><strong>Due Date:</strong> " . formatDate($payment['due_date']) . "</p>
                        <p><strong>Status:</strong> " . ($isOverdue ? 'OVERDUE by ' . abs($daysUntilDue) . ' days' : 'Due in ' . $daysUntilDue . ' days') . "</p>
                    </div>
                    <p>Please make your payment as soon as possible to avoid any inconvenience.</p>
                </div>
                <div class='footer'>
                    <p>&copy; " . date('Y') . " Cemetery Records Management System - LGU</p>
                </div>
            </div>
        </body>
        </html>
        ";
        
        $emailSent = sendEmail($payment['payer_email'], $subject, $message);
        
        // Log reminder
        $db->query("INSERT INTO payment_reminders (payment_id, reminder_type, reminder_sent_date, status) VALUES (:payment_id, 'email', CURDATE(), :status)");
        $db->bind(':payment_id', $payment['id']);
        $db->bind(':status', $emailSent ? 'sent' : 'failed');
        $db->execute();
        
        if ($emailSent) {
            $reminderCount++;
        }
    }
    
    // SMS reminder using Twilio
    if (!empty($payment['payer_contact'])) {
        $smsMessage = "Cemetery Payment Reminder: OR# {$payment['or_number']} - " . 
                      ($isOverdue ? 'OVERDUE by ' . abs($daysUntilDue) . ' days' : 'Due in ' . $daysUntilDue . ' days') . 
                      " - Amount: " . formatCurrency($payment['amount']);
        
        // Use the proper sendSMS function (which uses Twilio when configured)
        $smsResult = sendSMS($payment['payer_contact'], $smsMessage, $payment['record_id'], $payment['id']);
        
        // Log SMS reminder
        $db->query("INSERT INTO payment_reminders (payment_id, reminder_type, reminder_sent_date, status) VALUES (:payment_id, 'sms', CURDATE(), :status)");
        $db->bind(':payment_id', $payment['id']);
        $db->bind(':status', $smsResult['success'] ? 'sent' : 'failed');
        $db->execute();
    }
}

// Update overdue status
$db->query("UPDATE payments 
            SET payment_status = 'overdue' 
            WHERE due_date < CURDATE() 
            AND payment_status NOT IN ('confirmed', 'cancelled')");
$db->execute();

echo "Cron job completed. Sent $reminderCount email reminders.\n";

// ============================================
// YEARLY RECURRING PAYMENT REMINDERS
// ============================================

// Get confirmed payments from last year that need yearly reminders
$db->query("SELECT p.*, cr.deceased_name, cr.lot_number, cr.payer_name, cr.payer_contact, u.email as payer_email
            FROM payments p 
            JOIN cemetery_records cr ON p.record_id = cr.id
            JOIN users u ON cr.created_by = u.id
            WHERE p.payment_status = 'confirmed'
            AND p.yearly_reminder_enabled = 1
            AND YEAR(p.due_date) = YEAR(CURDATE()) - 1
            AND p.next_due_date IS NOT NULL
            AND p.next_due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)
            ORDER BY p.next_due_date ASC");

$yearlyPayments = $db->resultSet();

$yearlyCount = 0;

foreach ($yearlyPayments as $payment) {
    $daysUntilDue = floor((strtotime($payment['next_due_date']) - time()) / (60 * 60 * 24));
    
    // Send yearly reminder email
    if (!empty($payment['payer_email'])) {
        $subject = "Yearly Payment Due Soon - Cemetery System - {$payment['or_number']}";
        
        $message = "
        <html>
        <head>
            <style>
                body { font-family: Arial, sans-serif; line-height: 1.6; }
                .container { max-width: 600px; margin: 0 auto; padding: 20px; }
                .header { background-color: #2c3e50; color: white; padding: 20px; text-align: center; }
                .content { padding: 20px; background-color: #f9f9f9; }
                .details { margin: 20px 0; background: white; padding: 15px; border-radius: 5px; }
                .warning { background: #fff3cd; border: 1px solid #ffc107; padding: 10px; border-radius: 5px; }
                .footer { padding: 10px; text-align: center; font-size: 12px; color: #777; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h2>Cemetery Records Management System</h2>
                </div>
                <div class='content'>
                    <h3>📅 Yearly Payment Reminder</h3>
                    <div class='warning'>
                        <strong>This is your annual payment reminder!</strong><br>
                        Your previous payment for this lot is about to expire.
                    </div>
                    <div class='details'>
                        <p><strong>OR Number:</strong> {$payment['or_number']}</p>
                        <p><strong>Deceased Name:</strong> {$payment['deceased_name']}</p>
                        <p><strong>Lot Number:</strong> {$payment['lot_number']}</p>
                        <p><strong>Previous Amount:</strong> " . formatCurrency($payment['amount']) . "</p>
                        <p><strong>Next Due Date:</strong> " . formatDate($payment['next_due_date']) . "</p>
                        <p><strong>Days Until Due:</strong> $daysUntilDue days</p>
                    </div>
                    <p>Please prepare your payment for the upcoming year. Contact the cemetery office for any questions.</p>
                </div>
                <div class='footer'>
                    <p>&copy; " . date('Y') . " Cemetery Records Management System - LGU</p>
                    <p>This is an automated yearly reminder.</p>
                </div>
            </div>
        </body>
        </html>
        ";
        
        $emailSent = sendEmail($payment['payer_email'], $subject, $message);
        
        if ($emailSent) {
            // Log the yearly reminder
            $db->query("INSERT INTO payment_reminders (payment_id, reminder_type, reminder_sent_date, status) VALUES (:payment_id, 'yearly_email', CURDATE(), 'sent')");
            $db->bind(':payment_id', $payment['id']);
            $db->execute();
            
            $yearlyCount++;
        }
    }
}

if ($yearlyCount > 0) {
    echo "Yearly recurring reminders: Sent $yearlyCount email reminders.\n";
}

// Create pending payments for next year for confirmed payments
$db->query("SELECT p.*, cr.deceased_name
            FROM payments p 
            JOIN cemetery_records cr ON p.record_id = cr.id
            WHERE p.payment_status = 'confirmed'
            AND p.yearly_reminder_enabled = 1
            AND p.next_due_date IS NOT NULL
            AND p.next_due_date < CURDATE()");

$paymentsToRenew = $db->resultSet();

foreach ($paymentsToRenew as $payment) {
    // Check if pending payment already exists for this year
    $nextYear = date('Y', strtotime($payment['next_due_date'] . ' + 1 year'));
    
    $db->query("SELECT id FROM payments 
                WHERE record_id = :record_id 
                AND coverage_year = :year 
                AND payment_status = 'pending'");
    $db->bind(':record_id', $payment['record_id']);
    $db->bind(':year', $nextYear);
    
    $existing = $db->single();
    
    if (!$existing) {
        // Create new pending payment for next year
        $orNumber = generateORNumber();
        $newDueDate = date('Y-m-d', strtotime($payment['next_due_date'] . ' + 1 year'));
        
                                $db->query("INSERT INTO payments 
                    (record_id, or_number, amount, date_paid, coverage_year, due_date, payment_status, yearly_reminder_enabled, created_by, next_due_date) 
                    VALUES (:record_id, :or_number, :amount, NULL, :coverage_year, :due_date, 'pending', 1, NULL, :next_due_date)");
        
        $db->bind(':record_id', $payment['record_id']);
        $db->bind(':or_number', $orNumber);
        $db->bind(':amount', $payment['amount']);
        $db->bind(':coverage_year', $nextYear);
        $db->bind(':due_date', $newDueDate);
        $db->bind(':next_due_date', $newDueDate);
        
        $db->execute();
        
        echo "Created yearly payment reminder for record ID: {$payment['record_id']}, Year: $nextYear\n";
    }
}

echo "Yearly reminder processing completed.\n";
