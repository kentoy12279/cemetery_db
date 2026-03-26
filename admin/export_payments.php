<?php
/**
 * Admin - Export Payment History
 * Cemetery Records and Payment Management System
 * Handles CSV export of filtered payment history data
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

// Check if export requested
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    // Get filter parameters (same as payment_history.php)
    $search = sanitize($_GET['search'] ?? '');
    $statusFilter = sanitize($_GET['status'] ?? '');
    
    // Default total due amount (same constant)
    $defaultTotalDue = defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500.00;
    
    // EXACT SAME SQL QUERY as payment_history.php
    $db->query("SELECT 
                    cr.id as record_id,
                    cr.record_code,
                    cr.deceased_name,
                    cr.lot_number,
                    cr.block_number,
                    cr.payer_name as record_payer_name,
                    cr.payer_contact,
                    cr.is_locked,
                    -- Total Amount to Pay
                    COALESCE(cr.total_amount_to_pay, {$defaultTotalDue}) as total_amount_to_pay,
                    -- Total Paid from payments (SUM of paid/partial)
                    COALESCE(payment_stats.total_paid, 0) as total_paid,
                    -- Balance calculation
                    GREATEST(COALESCE(cr.total_amount_to_pay, {$defaultTotalDue}) - COALESCE(payment_stats.total_paid, 0), 0) as balance,
                    -- Latest payment details
                    COALESCE(payment_stats.latest_status, 'unpaid') as payment_status,
                    payment_stats.payment_id,
                    payment_stats.or_number,
                    payment_stats.last_payment_date,
                    payment_stats.coverage_year,
                    payment_stats.due_date,
                    payment_stats.payment_created_at,
                    payment_stats.payment_updated_at,
                    payment_stats.payment_is_locked
                FROM cemetery_records cr
                LEFT JOIN (
                    SELECT 
                        p.record_id,
                        SUM(p.amount) as total_paid,
                        MAX(p.id) as payment_id,
                        MAX(p.or_number) as or_number,
                        MAX(p.date_paid) as last_payment_date,
                        MAX(p.coverage_year) as coverage_year,
                        MAX(p.due_date) as due_date,
                        MAX(p.payment_status) as latest_status,
                        MAX(p.remarks) as payment_remarks,
                        MAX(p.created_at) as payment_created_at,
                        MAX(p.updated_at) as payment_updated_at,
                        MAX(p.is_locked) as payment_is_locked
                    FROM payments p
                    WHERE p.payment_status IN ('paid', 'partial')
                    GROUP BY p.record_id
                ) payment_stats ON cr.id = payment_stats.record_id
                ORDER BY cr.payer_name ASC, cr.deceased_name ASC");
    
    $payments = $db->resultSet();
    
    // Process each payment to calculate display_status (EXACT SAME LOGIC)
    $processedPayments = [];
    foreach ($payments as $payment) {
        $totalAmountToPay = floatval($payment['total_amount_to_pay'] ?? $defaultTotalDue);
        $totalPaid = floatval($payment['total_paid'] ?? 0);
        $balance = floatval($payment['balance'] ?? 0);
        
        // Determine status based on balance (same logic as payment_history.php)
        if ($totalPaid <= 0) {
            $displayStatus = 'Unpaid';
        } elseif ($balance <= 0 && $totalPaid > 0) {
            $displayStatus = 'Paid';
        } else {
            $displayStatus = 'Partial';
        }
        
        $payment['display_status'] = $displayStatus;
        $processedPayments[] = $payment;
    }
    $payments = $processedPayments;
    
    // Apply search filter (EXACT SAME LOGIC)
    if (!empty($search)) {
        $payments = array_filter($payments, function($payment) use ($search) {
            $searchLower = strtolower($search);
            return strpos(strtolower($payment['or_number'] ?? ''), $searchLower) !== false ||
                   strpos(strtolower($payment['record_code'] ?? ''), $searchLower) !== false ||
                   strpos(strtolower($payment['deceased_name'] ?? ''), $searchLower) !== false ||
                   strpos(strtolower($payment['record_payer_name'] ?? ''), $searchLower) !== false ||
                   strpos(strtolower($payment['lot_number'] ?? ''), $searchLower) !== false;
        });
    }
    
    // Apply status filter (EXACT SAME LOGIC)
    if (!empty($statusFilter)) {
        $payments = array_filter($payments, function($payment) use ($statusFilter) {
            return strtolower($payment['display_status']) === strtolower($statusFilter);
        });
    }
    
    // Re-index after filtering
    $payments = array_values($payments);
    
    // Transform for CSV export (matches table columns)
    $exportData = [];
    foreach ($payments as $payment) {
        $exportData[] = [
            'Record ID' => $payment['record_id'],
            'Record Code' => $payment['record_code'] ?? '',
            'Deceased Name' => $payment['deceased_name'] ?? '',
            'Payer Name' => $payment['record_payer_name'] ?? '',
            'Lot/Block' => ($payment['lot_number'] ?? '') . ($payment['block_number'] ? ' / ' . $payment['block_number'] : ''),
            'Payment Date' => !empty($payment['last_payment_date']) ? date('M j, Y', strtotime($payment['last_payment_date'])) : '',
            'OR Number' => $payment['or_number'] ?? '',
            'Total Amount to Pay' => formatCurrency($payment['total_amount_to_pay']),
            'Valid Until' => !empty($payment['coverage_year']) ? $payment['coverage_year'] . ' Coverage' : '',
            'Total Paid' => formatCurrency($payment['total_paid']),
            'Balance' => formatCurrency($payment['balance']),
            'Status' => $payment['display_status']
        ];
    }
    
    // Export using existing function
    exportToCSV($exportData, 'payment_history_' . date('Y-m-d_H-i-s') . '.csv');
}

// If not export, redirect to payment_history.php
header('Location: payment_history.php');
exit;
?>
