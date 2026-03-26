<?php
/**
 * Export Cemetery Records to CSV
 * Handles filtered exports from records.php
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Export Records';

// Get filter parameters (exact same as records.php)
$search = sanitize($_GET['search'] ?? '');
$statusFilter = sanitize($_GET['status'] ?? '');

// EXACT same query as records.php for identical data
$db->query("SELECT 
                cr.*,
                COALESCE(cr.total_amount_to_pay, " . (defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500) . ") as total_amount_to_pay,
                COALESCE(payment_stats.total_paid, 0) as total_paid,
                COALESCE(payment_stats.outstanding, 0) as outstanding,
                COALESCE(cr.payment_status, 'Unpaid') as payment_status,
                payment_stats.latest_payment_date,
                payment_stats.latest_or_number,
                GREATEST(COALESCE(cr.total_amount_to_pay, " . (defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500) . ") - COALESCE(payment_stats.total_paid, 0), 0) as calculated_balance
            FROM cemetery_records cr
            LEFT JOIN (
                SELECT 
                    p.record_id,
                    SUM(p.amount) as total_paid,
                    SUM(CASE WHEN p.payment_status IN ('pending', 'unpaid') THEN p.amount ELSE 0 END) as outstanding,
                    MAX(p.date_paid) as latest_payment_date,
                    MAX(CASE WHEN p.date_paid IS NOT NULL THEN p.or_number END) as latest_or_number
                FROM payments p
                WHERE p.payment_status IN ('paid', 'partial')
                GROUP BY p.record_id
            ) payment_stats ON cr.id = payment_stats.record_id
            ORDER BY cr.created_at DESC");

$records = $db->resultSet();

// Apply EXACT same search filter as records.php
if (!empty($search)) {
    $records = array_filter($records, function($record) use ($search) {
        $searchLower = strtolower($search);
        return strpos(strtolower($record['record_code']), $searchLower) !== false ||
               strpos(strtolower($record['deceased_name']), $searchLower) !== false ||
               strpos(strtolower($record['payer_name']), $searchLower) !== false ||
               strpos(strtolower($record['lot_number']), $searchLower) !== false ||
               strpos(strtolower($record['payer_contact']), $searchLower) !== false;
    });
}

// Apply EXACT same status filter as records.php
if (!empty($statusFilter)) {
    $records = array_filter($records, function($record) use ($statusFilter) {
        $recordStatus = strtolower($record['payment_status'] ?? 'unpaid');
        return $recordStatus === strtolower($statusFilter);
    });
}

// Re-index array after filtering
$records = array_values($records);

// Prepare CSV data with exact required columns
$csvData = [];
foreach ($records as $record) {
    $lotBlock = trim(($record['lot_number'] ?? '') . ($record['block_number'] ? ' / ' . $record['block_number'] : ''));
    $burialDate = !empty($record['date_of_burial']) ? date('M j, Y', strtotime($record['date_of_burial'])) : '';
    
    $csvData[] = [
        'Record ID' => $record['record_code'] ?? '',
        'Payer Name' => $record['payer_name'] ?? '',
        'Deceased Name' => $record['deceased_name'] ?? '',
        'Burial Date' => $burialDate,
        'Lot/Block' => $lotBlock,
        'Contact' => $record['payer_contact'] ?? '',
        'Total Amount to Pay' => formatCurrency(floatval($record['total_amount_to_pay'] ?? 0)),
        'Total Paid' => formatCurrency(floatval($record['total_paid'] ?? 0)),
        'Balance' => formatCurrency(floatval($record['calculated_balance'] ?? 0)),
        'Payment Status' => ucfirst(strtolower($record['payment_status'] ?? 'Unpaid'))
    ];
}

// Force CSV download
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="cemetery_records_export_' . date('Y-m-d_H-i-s') . '.csv"');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

// Output CSV with UTF-8 BOM for Excel compatibility
$output = fopen('php://output', 'w');
fwrite($output, chr(0xEF).chr(0xBB).chr(0xBF)); // UTF-8 BOM

if (!empty($csvData)) {
    // Header row
    fputcsv($output, array_keys($csvData[0]));
    
    // Data rows
    foreach ($csvData as $row) {
        fputcsv($output, $row);
    }
} else {
    // Empty export
    fputcsv($output, ['No records found']);
}

fclose($output);
exit;
?>

