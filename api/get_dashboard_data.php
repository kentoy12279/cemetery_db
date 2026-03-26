<?php
/**
 * API - Get Dashboard Data
 * Returns JSON data for all dashboard charts
 * Cemetery Records and Payment Management System
 */

header('Content-Type: application/json');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Authentication check
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? '', ['admin', 'staff'])) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'error' => 'Unauthorized access. Please login.'
    ]);
    exit;
}

$api_key = $_GET['api_key'] ?? '';

$response = [
    'success' => true,
    'timestamp' => date('Y-m-d H:i:s'),
    'data' => [
        'stats' => [],
        'payment_status' => [
            'paid' => 0,
            'partial' => 0,
            'unpaid' => 0,
            'total' => 0
        ],
        'monthly_payments' => [
            'labels' => ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
            'data' => [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0]
        ],
        'yearly_payments' => [
            'labels' => [],
            'data' => []
        ],
        'burials_per_month' => [
            'labels' => ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
            'data' => [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0]
        ],
        'legacy_payment_status' => [
            'confirmed' => 0,
            'pending' => 0,
            'overdue' => 0,
            'total' => 0
        ],
        'overdue' => [
            'count' => 0,
            'amount' => 0
        ]
    ]
];

try {
    // 1. Payment Status per RECORD - FIXED SQL (use direct fallback like dashboard.php)
    $defaultFee = defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500.00;
    $db->query("SELECT 
        COUNT(CASE WHEN COALESCE(payment_totals.total_paid, 0) >= COALESCE(cr.total_amount_to_pay, " . $defaultFee . ") THEN 1 END) as paid_count,
        COUNT(CASE WHEN COALESCE(payment_totals.total_paid, 0) > 0 AND COALESCE(payment_totals.total_paid, 0) < COALESCE(cr.total_amount_to_pay, " . $defaultFee . ") THEN 1 END) as partial_count,
        COUNT(CASE WHEN COALESCE(payment_totals.total_paid, 0) = 0 THEN 1 END) as unpaid_count,
        COUNT(DISTINCT cr.id) as total_count
    FROM cemetery_records cr 
    LEFT JOIN (
        SELECT record_id, SUM(amount) as total_paid 
        FROM payments 
        WHERE payment_status IN ('paid', 'confirmed', 'partial')
        GROUP BY record_id
    ) payment_totals ON cr.id = payment_totals.record_id");
    $db->execute();
    $counts = $db->single();
    $paidCount = (int)($counts['paid_count'] ?? 0);
    $partialCount = (int)($counts['partial_count'] ?? 0);
    $unpaidCount = (int)($counts['unpaid_count'] ?? 0);
    $totalClients = (int)($counts['total_count'] ?? 0);

    $response['data']['payment_status'] = [
        'paid' => $paidCount,
        'partial' => $partialCount,
        'unpaid' => $unpaidCount,
        'total' => $totalClients,
        'paid_pct' => $totalClients > 0 ? round(($paidCount / $totalClients) * 100, 1) : 0,
        'unpaid_pct' => $totalClients > 0 ? round(($unpaidCount / $totalClients) * 100, 1) : 0
    ];

    $response['data']['stats']['paid_clients'] = $paidCount;
    $response['data']['stats']['partial_payments'] = $partialCount;
    $response['data']['stats']['unpaid_clients'] = $unpaidCount;

    // 2. Monthly payments (current year)
    $currentYear = date('Y');
    $monthlyPaymentData = array_fill(0, 12, 0);
    $db->query("SELECT MONTH(date_paid) as month_num, SUM(amount) as total_amount
                FROM payments 
                WHERE YEAR(date_paid) = :year 
                AND payment_status IN ('confirmed', 'paid', 'partial')
                AND date_paid IS NOT NULL
                GROUP BY MONTH(date_paid)
                ORDER BY month_num ASC");
    $db->bind(':year', $currentYear);
    $db->execute();
    $monthlyPayments = $db->resultSet();
    
    foreach ($monthlyPayments as $payment) {
        $monthIndex = intval($payment['month_num']) - 1;
        if ($monthIndex >= 0 && $monthIndex < 12) {
            $monthlyPaymentData[$monthIndex] = floatval($payment['total_amount']);
        }
    }
    $response['data']['monthly_payments']['data'] = $monthlyPaymentData;

    // 3. Yearly payments (last 10 years)
    $db->query("SELECT YEAR(date_paid) as payment_year, SUM(amount) as total_amount
                FROM payments 
                WHERE payment_status IN ('confirmed', 'paid', 'partial')
                AND date_paid IS NOT NULL
                GROUP BY YEAR(date_paid)
                ORDER BY payment_year DESC
                LIMIT 10");
    $db->execute();
    $yearlyPayments = $db->resultSet();
    
    $yearlyLabels = [];
    $yearlyData = [];
    if (!empty($yearlyPayments)) {
        $yearlyPaymentsReversed = array_reverse($yearlyPayments);
        foreach ($yearlyPaymentsReversed as $payment) {
            $yearlyLabels[] = strval($payment['payment_year']);
            $yearlyData[] = floatval($payment['total_amount']);
        }
    }
    $response['data']['yearly_payments']['labels'] = $yearlyLabels;
    $response['data']['yearly_payments']['data'] = $yearlyData;

    // 4. Burials per month
    $burialsPerMonthData = array_fill(0, 12, 0);
    $db->query("SELECT MONTH(date_of_burial) AS month, COUNT(*) AS total_burials
                FROM cemetery_records
                WHERE date_of_burial IS NOT NULL
                GROUP BY MONTH(date_of_burial)
                ORDER BY MONTH(date_of_burial)");
    $db->execute();
    $burialsByMonth = $db->resultSet();
    
    foreach ($burialsByMonth as $burial) {
        $monthIndex = intval($burial['month']) - 1;
        if ($monthIndex >= 0 && $monthIndex < 12) {
            $burialsPerMonthData[$monthIndex] = intval($burial['total_burials']);
        }
    }
    $response['data']['burials_per_month']['data'] = $burialsPerMonthData;

    // 5. Legacy payment status (KEEP EXISTING)
    $db->query("SELECT 
        SUM(CASE WHEN payment_status = 'confirmed' THEN 1 ELSE 0 END) as confirmed_count,
        SUM(CASE WHEN payment_status = 'pending' THEN 1 ELSE 0 END) as pending_count,
        SUM(CASE WHEN payment_status = 'overdue' OR (due_date < CURDATE() AND payment_status NOT IN ('confirmed', 'cancelled')) THEN 1 ELSE 0 END) as overdue_count
        FROM payments");
    $db->execute();
    $statusCounts = $db->single();
    
    $confirmedCount = $statusCounts['confirmed_count'] ?? 0;
    $pendingCount = $statusCounts['pending_count'] ?? 0;
    $overdueCount = $statusCounts['overdue_count'] ?? 0;
    $response['data']['legacy_payment_status'] = [
        'confirmed' => (int)$confirmedCount,
        'pending' => (int)$pendingCount,
        'overdue' => (int)$overdueCount,
        'total' => (int)($confirmedCount + $pendingCount + $overdueCount)
    ];

    // NEW: Attention Status Counts (REQUIRED for new logic)
    require_once __DIR__ . '/../config/functions.php';
    
    // Get attention_required_count: records where balance > 0 AND latest due_date < CURDATE()
    $db->query("SELECT COUNT(DISTINCT cr.id) as attention_required_count
                FROM cemetery_records cr
                LEFT JOIN payments p ON cr.id = p.record_id
                WHERE (cr.balance > 0 OR (cr.payment_status != 'Paid'))
                AND p.due_date < CURDATE()
                GROUP BY cr.id
                HAVING MAX(p.due_date) < CURDATE()");
    $db->execute();
    $attentionResult = $db->single();
    $attentionRequiredCount = (int)($attentionResult['attention_required_count'] ?? 0);
    
    // Get no_attention_count: balance = 0 OR payment_status = 'Paid'
    $db->query("SELECT COUNT(*) as no_attention_count
                FROM cemetery_records cr
                WHERE cr.balance = 0 OR cr.payment_status = 'Paid'");
    $db->execute();
    $noAttentionResult = $db->single();
    $noAttentionCount = (int)($noAttentionResult['no_attention_count'] ?? 0);
    
    // Get on_track_count: total records - attention_required - no_attention
    $db->query("SELECT COUNT(*) as total_records FROM cemetery_records");
    $db->execute();
    $totalRecordsResult = $db->single();
    $totalRecords = (int)($totalRecordsResult['total_records'] ?? 0);
    $onTrackCount = $totalRecords - $attentionRequiredCount - $noAttentionCount;
    
    // Add to response
    $response['data']['attention_status'] = [
        'attention_required' => $attentionRequiredCount,
        'no_attention_required' => $noAttentionCount,
        'on_track' => max(0, $onTrackCount),
        'total' => $totalRecords
    ];

    // 6. FIXED Overdue info (only balance > 0 records)
    $db->query("SELECT COALESCE(SUM(p.amount), 0) as total_overdue_amount
                FROM cemetery_records cr
                JOIN payments p ON cr.id = p.record_id
                WHERE cr.balance > 0
                AND p.due_date < CURDATE()
                AND p.payment_status NOT IN ('confirmed', 'cancelled')"); 
    $db->execute();
    $overdueResult = $db->single();
    $overdueAmount = $overdueResult['total_overdue'] ?? 0;
    
    $response['data']['overdue'] = [
        'count' => (int)$overdueCount,
        'amount' => floatval($overdueAmount)
    ];

    // 7. Stats cards
    $db->query("SELECT COUNT(*) as total FROM cemetery_records");
    $db->execute();
    $totalRecords = $db->single()['total'] ?? 0;
    
    $db->query("SELECT COALESCE(SUM(amount), 0) as total FROM payments WHERE payment_status IN ('confirmed', 'paid', 'partial')");
    $db->execute();
    $totalPaymentsCollected = $db->single()['total'] ?? 0;
    
$db->query("SELECT COUNT(*) as count, COALESCE(SUM(amount), 0) as amount FROM payments WHERE MONTH(due_date) = MONTH(CURDATE()) AND YEAR(due_date) = YEAR(CURDATE()) AND payment_status = 'pending'");
    $db->execute();
    $dueThisMonthResult = $db->single();
    $dueThisMonthCount = $dueThisMonthResult['count'] ?? 0;
    $dueThisMonthAmount = floatval($dueThisMonthResult['amount'] ?? 0);
    
    $db->query("SELECT COUNT(*) as total FROM users WHERE role = 'staff' AND status = 'active'");
    $db->execute();
    $totalStaff = $db->single()['total'] ?? 0;
    
    $db->query("SELECT COUNT(*) as total FROM payments WHERE or_number IS NOT NULL AND or_number != '' AND or_number != 'N/A'");
    $db->execute();
    $orIssued = $db->single()['total'] ?? 0;
    
    // NEW: Payments by status totals (SUM amounts for collected charts)
    $db->query("SELECT 
        COALESCE(SUM(CASE WHEN payment_status = 'paid' THEN amount ELSE 0 END), 0) as total_paid_amount,
        COALESCE(SUM(CASE WHEN payment_status = 'partial' THEN amount ELSE 0 END), 0) as total_partial_amount,
        COALESCE(SUM(CASE WHEN payment_status IN ('paid', 'partial') THEN amount ELSE 0 END), 0) as total_collected
        FROM payments 
        WHERE date_paid IS NOT NULL AND date_paid != '0000-00-00'");
    $db->execute();
    $paymentsByStatus = $db->single();
    
    $response['data']['payments_by_status'] = [
        'paid_amount' => floatval($paymentsByStatus['total_paid_amount']),
        'partial_amount' => floatval($paymentsByStatus['total_partial_amount']),
        'total_collected' => floatval($paymentsByStatus['total_collected'])
    ];

    $response['data']['stats'] = [
        'total_records' => (int)$totalRecords,
        'total_payments_collected' => (float)$totalPaymentsCollected,
        'due_this_month_count' => (int)$dueThisMonthCount,
        'due_this_month_amount' => $dueThisMonthAmount,
        'total_staff' => (int)$totalStaff,
        'or_issued' => (int)$orIssued,
        'paid_clients' => $paidCount,
        'partial_payments' => $partialCount,
        'unpaid_clients' => $unpaidCount
    ];

} catch (Exception $e) {
    $response['success'] = false;
    $response['error'] = $e->getMessage();
}

echo json_encode($response, JSON_NUMERIC_CHECK);
?>

