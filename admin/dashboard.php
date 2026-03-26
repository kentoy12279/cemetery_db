<?php
/**
 * Admin Dashboard - Main Overview
 * Cemetery Records and Payment Management System
 * Bayan ng Oton, Iloilo
 * Enhanced with AJAX auto-refresh and dynamic chart updates
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Admin Dashboard';
$pageDescription = 'Overview of cemetery records, payments, and system statistics';


$stats = getAdminStats();

// ============================================================
// INITIAL DATA LOAD (for fast first page load)
// These values will be used initially, then AJAX will update them
// ============================================================

// Get total due amount (DEFAULT_MAINTENANCE_FEE)
$totalDue = defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500.00;

// Match new API logic - TRUE status calculation per record
    $db->query("SELECT 
        COUNT(CASE WHEN COALESCE(payment_totals.total_paid, 0) >= COALESCE(cr.total_amount_to_pay, " . (defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500) . ") THEN 1 END) as paid_count,
        COUNT(CASE WHEN COALESCE(payment_totals.total_paid, 0) > 0 AND COALESCE(payment_totals.total_paid, 0) < COALESCE(cr.total_amount_to_pay, " . (defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500) . ") THEN 1 END) as partial_count,
        COUNT(CASE WHEN COALESCE(payment_totals.total_paid, 0) = 0 THEN 1 END) as unpaid_count,
        COUNT(DISTINCT cr.id) as total_count
    FROM cemetery_records cr 
    LEFT JOIN (
        SELECT record_id, SUM(amount) as total_paid 
        FROM payments 
        WHERE payment_status IN ('paid', 'confirmed', 'partial')
        GROUP BY record_id
    ) payment_totals ON cr.id = payment_totals.record_id");

    $counts = $db->single();
    $paidCount = (int)($counts['paid_count'] ?? 0);
    $unpaidCount = (int)($counts['unpaid_count'] ?? 0);
    $partialCount = (int)($counts['partial_count'] ?? 0);
    $totalClients = (int)($counts['total_count'] ?? 0);

// ============================================================
// Monthly Payments Line Graph Data - Use date_paid
// ============================================================
$monthLabels = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
$monthlyPaymentData = [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0];

$currentYear = date('Y');

// Get monthly confirmed payments for current year
$db->query("SELECT MONTH(date_paid) as month_num, SUM(amount) as total_amount
            FROM payments 
            WHERE YEAR(date_paid) = :year 
AND payment_status IN ('paid', 'partial')
            AND date_paid IS NOT NULL
            AND date_paid != '0000-00-00'
            GROUP BY MONTH(date_paid)
            ORDER BY month_num ASC");
$db->bind(':year', $currentYear);
$monthlyPayments = $db->resultSet();

if (!empty($monthlyPayments)) {
    foreach ($monthlyPayments as $payment) {
        $monthIndex = intval($payment['month_num']) - 1;
        if ($monthIndex >= 0 && $monthIndex < 12) {
            $monthlyPaymentData[$monthIndex] = floatval($payment['total_amount']);
        }
    }
}

// Also get payments from previous year if current year has no data
if (array_sum($monthlyPaymentData) == 0) {
    $prevYear = $currentYear - 1;
    $db->query("SELECT MONTH(date_paid) as month_num, SUM(amount) as total_amount
                FROM payments 
                WHERE YEAR(date_paid) = :year 
AND payment_status = 'paid'
                AND date_paid IS NOT NULL
                AND date_paid != '0000-00-00'
                GROUP BY MONTH(date_paid)
                ORDER BY month_num ASC");
    $db->bind(':year', $prevYear);
    $monthlyPayments = $db->resultSet();
    
    if (!empty($monthlyPayments)) {
        foreach ($monthlyPayments as $payment) {
            $monthIndex = intval($payment['month_num']) - 1;
            if ($monthIndex >= 0 && $monthIndex < 12) {
                $monthlyPaymentData[$monthIndex] = floatval($payment['total_amount']);
            }
        }
    }
}

// JSON encode for JavaScript
$monthlyPaymentLabelsJson = json_encode($monthLabels);
$monthlyPaymentDataJson = json_encode($monthlyPaymentData);

// ============================================================
// Yearly Payments Bar Graph Data
// ============================================================

// Get yearly payment totals (last 10 years)
$db->query("SELECT YEAR(date_paid) as payment_year, SUM(amount) as total_amount
            FROM payments 
WHERE payment_status IN ('paid', 'partial')
            AND date_paid IS NOT NULL
            AND date_paid != '0000-00-00'
            GROUP BY YEAR(date_paid)
            ORDER BY payment_year DESC
            LIMIT 10");
$yearlyPayments = $db->resultSet();

// Build arrays for chart (reverse to show oldest to newest)
$yearlyLabels = [];
$yearlyData = [];

if (!empty($yearlyPayments)) {
    $yearlyPaymentsReversed = array_reverse($yearlyPayments);
    foreach ($yearlyPaymentsReversed as $payment) {
        $yearlyLabels[] = strval($payment['payment_year']);
        $yearlyData[] = floatval($payment['total_amount']);
    }
} else {
    $currentYearNum = date('Y');
    for ($i = 9; $i >= 0; $i--) {
        $year = $currentYearNum - $i;
        $yearlyLabels[] = strval($year);
        $yearlyData[] = 0;
    }
}

// JSON encode for JavaScript
$yearlyLabelsJson = json_encode($yearlyLabels);
$yearlyDataJson = json_encode($yearlyData);

// ============================================================
// Legacy: Payment Status for existing functionality
// ============================================================

// Get payment monitoring data
$db->query("SELECT 
                cr.payer_name,
                p.or_number,
                p.date_paid as last_payment_date,
                p.due_date as next_due_date,
                p.amount,
                p.payment_status,
                p.coverage_year,
                cr.deceased_name,
                cr.lot_number
            FROM payments p 
            JOIN cemetery_records cr ON p.record_id = cr.id 
            ORDER BY p.due_date ASC, p.payment_status ASC
            LIMIT 15");
$paymentMonitoring = $db->resultSet();

// Get recent payments
$db->query("SELECT p.*, cr.deceased_name, cr.lot_number, cr.payer_name
            FROM payments p 
            JOIN cemetery_records cr ON p.record_id = cr.id 
            ORDER BY p.created_at DESC LIMIT 10");
$recentPayments = $db->resultSet();

// Get upcoming reminders (next 30 days)
$db->query("SELECT p.*, cr.deceased_name, cr.lot_number, cr.payer_name, cr.payer_contact, 
            pt.total_paid, cr.total_amount_to_pay,
            GREATEST(COALESCE(cr.total_amount_to_pay, " . (defined('DEFAULT_MAINTENANCE_FEE') ? 'DEFAULT_MAINTENANCE_FEE' : '500') . ") - COALESCE(pt.total_paid, 0), 0) as balance
        FROM payments p 
        JOIN cemetery_records cr ON p.record_id = cr.id 
        LEFT JOIN (
            SELECT record_id, SUM(amount) as total_paid 
            FROM payments 
            WHERE payment_status IN ('paid', 'confirmed', 'partial')
            GROUP BY record_id
        ) pt ON cr.id = pt.record_id
        WHERE p.due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)
        AND p.payment_status NOT IN ('confirmed', 'cancelled')
        AND COALESCE(pt.total_paid, 0) < COALESCE(cr.total_amount_to_pay, " . (defined('DEFAULT_MAINTENANCE_FEE') ? 'DEFAULT_MAINTENANCE_FEE' : '500') . ")
        ORDER BY p.due_date ASC
        LIMIT 10");
$upcomingReminders = $db->resultSet();

// Get overdue payments for the table
$db->query("SELECT p.id, p.or_number, cr.payer_name, p.amount, p.due_date, p.payment_status,
            DATEDIFF(CURDATE(), p.due_date) as days_overdue
            FROM payments p 
            JOIN cemetery_records cr ON p.record_id = cr.id 
            WHERE (p.payment_status = 'overdue' OR (p.due_date < CURDATE() AND p.payment_status NOT IN ('confirmed', 'cancelled')))
            ORDER BY days_overdue DESC
            LIMIT 20");
$overduePayments = $db->resultSet();

// Get payment status counts for doughnut chart - LEGACY
$db->query("SELECT 
    SUM(CASE WHEN payment_status = 'confirmed' THEN 1 ELSE 0 END) as confirmed_count,
    SUM(CASE WHEN payment_status = 'pending' THEN 1 ELSE 0 END) as pending_count,
    SUM(CASE WHEN payment_status = 'overdue' OR (due_date < CURDATE() AND payment_status NOT IN ('confirmed', 'cancelled')) THEN 1 ELSE 0 END) as overdue_count
    FROM payments");
$statusCounts = $db->single();
$confirmedCount = $statusCounts['confirmed_count'] ?? 0;
$pendingCount = $statusCounts['pending_count'] ?? 0;
$overdueCount = $statusCounts['overdue_count'] ?? 0;

// Get total payments
$totalPayments = $confirmedCount + $pendingCount + $overdueCount;

// Get overdue amount
$db->query("SELECT COALESCE(SUM(amount), 0) as total_overdue 
            FROM payments 
            WHERE (payment_status = 'overdue' OR (due_date < CURDATE() AND payment_status NOT IN ('confirmed', 'cancelled')))");
$overdueAmount = $db->single()['total_overdue'] ?? 0;

// Get overdue by month for chart
$db->query("SELECT 
    MONTH(due_date) as month,
    COUNT(*) as count,
    SUM(amount) as total
    FROM payments 
    WHERE due_date < CURDATE() 
    AND payment_status NOT IN ('confirmed', 'cancelled')
    AND YEAR(due_date) = :year
    GROUP BY MONTH(due_date)
    ORDER BY month ASC");
$db->bind(':year', $currentYear);
$overdueByMonth = $db->resultSet();

// Get monthly burials
$monthlyBurialData = [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0];

$db->query("SELECT MONTH(date_of_burial) as month_num, COUNT(*) as burial_count
            FROM cemetery_records 
            WHERE YEAR(date_of_burial) = :year AND date_of_burial IS NOT NULL
            GROUP BY MONTH(date_of_burial)
            ORDER BY month_num ASC");
$db->bind(':year', $currentYear);
$monthlyBurials = $db->resultSet();

if (!empty($monthlyBurials)) {
    foreach ($monthlyBurials as $burial) {
        $monthIndex = intval($burial['month_num']) - 1;
        if ($monthIndex >= 0 && $monthIndex < 12) {
            $monthlyBurialData[$monthIndex] = intval($burial['burial_count']);
        }
    }
}

// JSON for burial data
$monthlyBurialDataJson = json_encode($monthlyBurialData);

// ============================================================
// Burials Per Month Bar Graph Data (All-time from records table)
// ============================================================
$burialMonthLabels = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
$burialsPerMonthData = [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0];

// Get burials grouped by month from cemetery_records table using date_of_burial
$db->query("SELECT MONTH(date_of_burial) AS month, COUNT(*) AS total_burials
            FROM cemetery_records
            WHERE date_of_burial IS NOT NULL
            GROUP BY MONTH(date_of_burial)
            ORDER BY MONTH(date_of_burial)");
$burialsByMonth = $db->resultSet();

if (!empty($burialsByMonth)) {
    foreach ($burialsByMonth as $burial) {
        $monthIndex = intval($burial['month']) - 1;
        if ($monthIndex >= 0 && $monthIndex < 12) {
            $burialsPerMonthData[$monthIndex] = intval($burial['total_burials']);
        }
    }
}

// JSON encode for JavaScript
$burialMonthLabelsJson = json_encode($burialMonthLabels);
$burialsPerMonthDataJson = json_encode($burialsPerMonthData);

// Calculate total burials for the year
$totalBurialsThisYear = array_sum($monthlyBurialData);

// Calculate overdue percentage
$overduePercentage = $totalPayments > 0 ? round(($overdueCount / $totalPayments) * 100, 1) : 0;
?>

<?php include_once __DIR__ . '/../templates/header.php'; ?>

<!-- Page Title -->
<h4 class="mb-3">Bayan ng Oton, Iloilo</h4>

<!-- Statistics Cards Row - ENHANCED with Paid/Partial/Unpaid -->
<div class="row dashboard-stats g-3 mb-4">
    <div class="col-xl-3 col-md-6">
        <div class="stat-card stat-card-blue">
            <div class="stat-card-content">
                <div class="stat-card-label">Total Records</div>
                <div class="stat-card-value"><?php echo number_format($stats['total_records']); ?></div>
                <a href="records.php" class="stat-card-link">View Details <i class="fas fa-arrow-right ms-1"></i></a>
            </div>
            <div class="stat-card-icon">
                <i class="fas fa-folder-open"></i>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="stat-card stat-card-green">
            <div class="stat-card-content">
                <div class="stat-card-label">Paid Clients</div>
                <div class="stat-card-value"><?php echo number_format($paidCount); ?></div>
                <span class="badge bg-success"><?php echo $totalClients > 0 ? round(($paidCount / $totalClients) * 100, 1) : 0; ?>% of total</span>
                <a href="payment_history.php" class="stat-card-link">View Details <i class="fas fa-arrow-right ms-1"></i></a>
            </div>
            <div class="stat-card-icon">
                <i class="fas fa-check-circle"></i>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="stat-card stat-card-yellow">
            <div class="stat-card-content">
                <div class="stat-card-label">Partial Payments</div>
                <div class="stat-card-value"><?php echo number_format($partialCount); ?></div>
                <span class="badge bg-warning text-dark"><?php echo $totalClients > 0 ? round(($partialCount / $totalClients) * 100, 1) : 0; ?>% of total</span>
                <a href="payment_history.php" class="stat-card-link">View Details <i class="fas fa-arrow-right ms-1"></i></a>
            </div>
            <div class="stat-card-icon">
                <i class="fas fa-minus-circle"></i>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="stat-card stat-card-red">
            <div class="stat-card-content">
                <div class="stat-card-label">Unpaid Clients</div>
                <div class="stat-card-value"><?php echo number_format($unpaidCount); ?></div>
                <span class="badge bg-danger"><?php echo $totalClients > 0 ? round(($unpaidCount / $totalClients) * 100, 1) : 0; ?>% of total</span>
                <a href="payment_history.php" class="stat-card-link">View Details <i class="fas fa-arrow-right ms-1"></i></a>
            </div>
            <div class="stat-card-icon">
                <i class="fas fa-times-circle"></i>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="stat-card stat-card-purple">
            <div class="stat-card-content">
                <div class="stat-card-label">Total Staff</div>
                <div class="stat-card-value"><?php echo number_format($stats['total_staff'] ?? 0); ?></div>
                <a href="staff_approval.php" class="stat-card-link">View Details <i class="fas fa-arrow-right ms-1"></i></a>
            </div>
            <div class="stat-card-icon">
                <i class="fas fa-users"></i>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="stat-card stat-card-teal">
            <div class="stat-card-content">
                <div class="stat-card-label">OR Issued</div>
                <div class="stat-card-value"><?php echo number_format($stats['or_issued'] ?? 0); ?></div>
                <a href="payment_history.php" class="stat-card-link">View Details <i class="fas fa-arrow-right ms-1"></i></a>
            </div>
            <div class="stat-card-icon">
                <i class="fas fa-receipt"></i>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="stat-card stat-card-pink">
            <div class="stat-card-content">
                <div class="stat-card-label">Payments Collected</div>
                <div class="stat-card-value">₱<?php echo number_format($stats['total_payments_collected'], 0); ?></div>
                <a href="payment_history.php" class="stat-card-link">View Details <i class="fas fa-arrow-right ms-1"></i></a>
            </div>
            <div class="stat-card-icon">
                <i class="fas fa-money-bill-wave"></i>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="stat-card stat-card-orange">
            <div class="stat-card-content">
                <div class="stat-card-label">Due This Month</div>
                <div class="stat-card-value"><?php echo number_format($stats['due_this_month_count']); ?> <small class="text-muted fs-6">(₱<?php echo number_format($stats['due_this_month_amount'], 0); ?>)</small></div>
                <a href="payment_history.php?filter=due_this_month" class="stat-card-link">View Due This Month <i class="fas fa-arrow-right ms-1"></i></a>
            </div>
            <div class="stat-card-icon">
                <i class="fas fa-calendar-check"></i>
            </div>
        </div>
    </div>
</div>





<!-- CHARTS SECTION - ENHANCED LAYOUT -->
<div class="row g-3 mb-4">
    <!-- Pie Chart - Payment Status (Paid/Partial/Unpaid) -->
    <div class="col-xl-4">
        <div class="card chart-card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="fas fa-chart-pie me-2"></i>
                    Payment Status Distribution
                </div>
                <a href="payment_history.php" class="btn btn-sm btn-outline-primary">
                    <i class="fas fa-eye me-1"></i>View All
                </a>
            </div>
            <div class="card-body">
                <div class="chart-container" style="height: 280px;">
                    <canvas id="paymentStatusPieChart"></canvas>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Bar Graph - Burials Per Month -->
    <div class="col-xl-8">
        <div class="card chart-card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="fas fa-chart-bar me-2"></i>
                    Burials Per Month
                </div>
                <span class="badge bg-success">All Time</span>
            </div>
            <div class="card-body">
                <div class="chart-wrapper" style="height: 280px;">
                    <canvas id="burialsPerMonthBarChart"></canvas>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Monthly Payments Line Chart (NEW - Replaces Yearly Chart) -->
<div class="row g-3 mb-4">
    <div class="col-12">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="fas fa-chart-line me-2"></i>
                    Monthly Payments Overview
                </div>
                <span class="badge bg-primary">Current Year</span>
            </div>
            <div class="card-body">
                <div class="chart-wrapper" style="height: 300px;">
                    <canvas id="paymentsChart"></canvas>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- OVERDUE PAYMENTS TABLE -->
<div class="row g-3 mb-4">
    <div class="col-12">
        <div class="card border-danger">
            <div class="card-header bg-danger text-white">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <i class="fas fa-exclamation-circle me-2"></i>
                        Overdue Payments (Requires Immediate Attention)
                    </div>
                    <span class="badge bg-white text-danger"><?php echo count($overduePayments); ?> records</span>
                </div>
            </div>
            <div class="card-body p-0">
                <?php if (!empty($overduePayments)): ?>
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>OR Number</th>
                                <th>Payer Name</th>
                                <th>Amount Due</th>
                                <th>Due Date</th>
                                <th>Days Overdue</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($overduePayments as $overdue): ?>
                            <tr class="table-danger">
                                <td><strong><?php echo htmlspecialchars($overdue['or_number']); ?></strong></td>
                                <td><?php echo htmlspecialchars($overdue['payer_name']); ?></td>
                                <td><strong class="text-danger"><?php echo formatCurrency($overdue['amount']); ?></strong></td>
                                <td><?php echo formatDate($overdue['due_date']); ?></td>
                                <td><span class="badge bg-danger"><?php echo $overdue['days_overdue']; ?> days</span></td>
                                <td><span class="badge bg-danger">OVERDUE</span></td>
                                <td>
                                    <a href="reminders.php?filter=overdue" class="btn btn-sm btn-outline-danger" title="Send Reminder">
                                        <i class="fas fa-bell"></i>
                                    </a>
                                    <a href="payment_history.php?status=overdue" class="btn btn-sm btn-outline-secondary" title="View">
                                        <i class="fas fa-eye"></i>
                                    </a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                <div class="text-center py-4 text-muted">
                    <i class="fas fa-check-circle fs-1 mb-3 text-success"></i>
                    <p class="mb-0">No overdue payments!</p>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Recent Payments and Upcoming Reminders -->
<div class="row">
    <div class="col-lg-6">
        <div class="card panel-card mb-4">
            <div class="card-header">
                <div class="card-title">
                    <i class="fas fa-clock-rotate-left me-1"></i>
                    Recent Payments
                </div>
                <div class="actions-container">
                    <a href="payment_history.php" class="btn-view-all">
                        <i class="fas fa-eye"></i>View All
                    </a>
                </div>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-sm table-hover">
                        <thead>
                            <tr>
                                <th>Deceased Name/Payer</th>
                                <th>OR Number</th>
                                <th>Amount</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($recentPayments)): ?>
                            <?php foreach ($recentPayments as $payment): ?>
                            <tr>
                                <td>
                                    <strong><?php echo htmlspecialchars($payment['deceased_name']); ?></strong>
                                    <div class="small text-muted">(Paid by: <?php echo htmlspecialchars($payment['payer_name']); ?>)</div>
                                </td>
                                <td><strong><?php echo htmlspecialchars($payment['or_number'] ?? 'N/A'); ?></strong></td>
                                <td><?php echo formatCurrency($payment['amount']); ?></td>
                                <td>
                                    <?php
                                    $statusClass = [
                                        'pending' => 'bg-warning text-dark',
                                        'confirmed' => 'bg-success',
                                        'overdue' => 'bg-danger',
                                        'cancelled' => 'bg-secondary'
                                    ];
                                    ?>
                                    <span class="badge <?php echo $statusClass[$payment['payment_status']] ?? 'bg-secondary'; ?> rounded-pill">
                                        <?php echo ucfirst($payment['payment_status']); ?>
                                    </span>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <?php else: ?>
                            <tr>
                                <td colspan="4" class="text-center text-muted py-3">No recent payments</td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card panel-card mb-4">
            <div class="card-header">
                <div class="card-title">
                    <i class="fas fa-bell me-1"></i>
                    Upcoming Reminders
                </div>
                <div class="actions-container">
                    <span class="badge-header bg-primary">Next 30 Days</span>
                </div>
            </div>
            <div class="card-body">
                <?php if (!empty($upcomingReminders)): ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($upcomingReminders as $reminder): ?>
                    <?php
                    $dueDate = strtotime($reminder['due_date']);
                    $now = time();
$daysUntilDue = ceil(($dueDate - $now) / (60 * 60 * 24));
                    $urgentClass = '';

                    if ($daysUntilDue < 0) {
                        $urgentClass = 'list-group-item-danger';
                    } elseif ($daysUntilDue <= 3) {
                        $urgentClass = 'list-group-item-warning';
                    } elseif ($daysUntilDue <= 7) {
                        $urgentClass = 'list-group-item-info';
                    }
                    ?>
                    <div class="list-group-item <?php echo $urgentClass; ?>">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <h6 class="mb-1"><?php echo htmlspecialchars($reminder['deceased_name']); ?></h6>
                                <p class="mb-0 small text-muted">
                                    <i class="fas fa-user me-1"></i><?php echo htmlspecialchars($reminder['payer_name']); ?>
                                    <span class="mx-2">|</span>
                                    <i class="fas fa-map-marker-alt me-1"></i>Lot <?php echo htmlspecialchars($reminder['lot_number']); ?>
                                </p>
                            </div>
                            <div class="text-end">
                                <strong><?php echo formatCurrency($reminder['amount']); ?></strong>
                                <br>
                                <small class="<?php echo $daysUntilDue <= 3 ? 'text-danger' : 'text-muted'; ?>">
                                    <i class="fas fa-calendar me-1"></i><?php echo formatDate($reminder['due_date']); ?>
                                </small>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php else: ?>
                <div class="text-center py-4 text-muted">
                    <i class="fas fa-calendar-check fs-2 mb-3 opacity-50"></i>
                    <p class="mb-0">No upcoming reminders</p>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Chart.js Scripts -->
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    // ============================================================
    // Global Chart.js Defaults
    // ============================================================
    Chart.defaults.color = '#374151';
    Chart.defaults.font.family = "'Poppins', sans-serif";
    
    // ============================================================
    // Initialize Charts with PHP data (initial load)
    // ============================================================
    
    // Payment Status Pie Chart - 3 slices (Paid/Partial/Unpaid)
    const pieCtx = document.getElementById('paymentStatusPieChart').getContext('2d');
    let paymentStatusPieChart = new Chart(pieCtx, {
        type: 'pie',
        data: {
            labels: ['Paid', 'Partial', 'Unpaid'],
            datasets: [{
                data: [<?php echo $paidCount; ?>, <?php echo $partialCount; ?>, <?php echo $unpaidCount; ?>],
                backgroundColor: [
                    'rgba(34, 197, 94, 0.85)',   // Green - Paid
                    'rgba(251, 191, 36, 0.85)',  // Yellow - Partial
                    'rgba(239, 68, 68, 0.85)'    // Red - Unpaid
                ],
                borderColor: ['#22C55E', '#FBBF24', '#EF4444'],
                borderWidth: 2,
                hoverOffset: 8,
                hoverBorderWidth: 3
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: {
                    display: true,
                    position: 'bottom',
                    labels: {
                        color: '#111827',
                        usePointStyle: true,
                        pointStyle: 'circle',
                        padding: 20,
                        font: { size: 12, family: "'Poppins', sans-serif" }
                    }
                },
                tooltip: {
                    backgroundColor: '#1e3a5f',
                    titleColor: '#000000',
                    bodyColor: '#000000',
                    padding: 12,
                    cornerRadius: 8,
                    callbacks: {
                        label: function(context) {
                            const total = <?php echo $totalClients; ?>;
                            const percentage = total > 0 ? ((context.parsed / total) * 100).toFixed(1) : 0;
                            return context.label + ': ' + context.parsed + ' (' + percentage + '%)';
                        }
                    }
                }
            }
        }
    });
    
    // Burials Per Month Bar Chart
    const burialBarCtx = document.getElementById('burialsPerMonthBarChart').getContext('2d');
    let burialsPerMonthBarChart = new Chart(burialBarCtx, {
        type: 'bar',
        data: {
            labels: <?php echo $burialMonthLabelsJson; ?>,
            datasets: [{
                label: 'Total Burials',
                data: <?php echo $burialsPerMonthDataJson; ?>,
                backgroundColor: 'rgba(34, 197, 94, 0.75)',
                borderColor: '#22C55E',
                borderWidth: 1,
                borderRadius: 6,
                hoverBackgroundColor: 'rgba(34, 197, 94, 0.9)',
                hoverBorderColor: '#16A34A',
                hoverBorderWidth: 2
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: {
                    display: true,
                    position: 'top',
                    align: 'end',
                    labels: {
                        color: '#111827',
                        usePointStyle: true,
                        pointStyle: 'rect',
                        padding: 20,
                        font: { size: 12, family: "'Poppins', sans-serif" }
                    }
                },
                tooltip: {
                    backgroundColor: '#166534',
                    titleColor: '#ffffff',
                    bodyColor: '#ffffff',
                    padding: 12,
                    cornerRadius: 8,
                    displayColors: false,
                    callbacks: {
                        label: function(context) {
                            return context.parsed.y + ' burial(s)';
                        }
                    }
                }
            },
            scales: {
                x: {
                    grid: { display: false },
                    ticks: { font: { size: 11 }, color: '#374151' }
                },
                y: {
                    beginAtZero: true,
                    grid: { color: 'rgba(0, 0, 0, 0.05)' },
                    ticks: { font: { size: 11 }, color: '#374151', stepSize: 1 }
                }
            }
        }
    });
    
    // Monthly Payments Line Chart (NEW - Replaces Yearly Chart)
    const paymentsCtx = document.getElementById('paymentsChart').getContext('2d');

    let paymentsChart = new Chart(paymentsCtx, {
        type: 'line',
        data: {
            labels: <?php echo $monthlyPaymentLabelsJson; ?>,
            datasets: [{
                label: 'Monthly Payments (₱)',
                data: <?php echo $monthlyPaymentDataJson; ?>,
                borderColor: '#3B82F6',
                backgroundColor: 'rgba(59,130,246,0.2)',
                borderWidth: 3,
                tension: 0.4,
                fill: true,
                pointRadius: 4,
                pointBackgroundColor: '#3B82F6'
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: {
                    labels: {
                        color: "#111827"
                    }
                }
            },
            scales: {
                x: {
                    ticks: { color: "#374151" }
                },
                y: {
                    beginAtZero: true,
                    ticks: { color: "#374151" }
                }
            }
        }
    });
    
    // ============================================================
    // AJAX: Fetch and Update Dashboard Data
    // ============================================================
    
    let refreshInterval = null;
    const REFRESH_INTERVAL = 30000; // 30 seconds
    
    async function fetchDashboardData() {
        try {
            const response = await fetch('../api/get_dashboard_data.php?t=' + Date.now());
            const result = await response.json();
            
            if (result.success && result.data) {
                updateDashboardCharts(result.data);
                updateDashboardStats(result.data.stats);
            }
        } catch (error) {
            console.error('Error fetching dashboard data:', error);
        }
    }
    
    function updateDashboardCharts(data) {
        // Update Payment Status Pie Chart - 3 slices
        if (data.payment_status) {
            paymentStatusPieChart.data.labels = ['Paid', 'Partial', 'Unpaid'];
            paymentStatusPieChart.data.datasets[0].data = [
                data.payment_status.paid,
                data.payment_status.partial,
                data.payment_status.unpaid
            ];
            paymentStatusPieChart.update('none');
        }
        
        // Update Burials Per Month Bar Chart
        if (data.burials_per_month) {
            burialsPerMonthBarChart.data.datasets[0].data = data.burials_per_month.data;
            burialsPerMonthBarChart.update();
        }
        
        // Update Monthly Payments Line Chart
        if (data.monthly_payments) {
            paymentsChart.data.labels = data.monthly_payments.labels;
            paymentsChart.data.datasets[0].data = data.monthly_payments.data;
            paymentsChart.update();
        }
    }
    
    function updateDashboardStats(stats) {
        if (!stats) return;
        
        // Update stat card values - find by label text
        const statCards = document.querySelectorAll('.stat-card');
        
        statCards.forEach(card => {
            const label = card.querySelector('.stat-card-label');
            const value = card.querySelector('.stat-card-value');
            
            if (label && value) {
                const labelText = label.textContent.trim();
                
                if (labelText === 'Total Records' && stats.total_records !== undefined) {
                    value.textContent = stats.total_records.toLocaleString();
                } else if (labelText === 'Paid Clients' && stats.paid_clients !== undefined) {
                    value.textContent = stats.paid_clients.toLocaleString();
                    // Update percentage
                    const badge = card.querySelector('.badge');
                    const total = stats.paid_clients + stats.partial_payments + stats.unpaid_clients;
                    if (badge && total > 0) {
                        badge.textContent = ((stats.paid_clients / total) * 100).toFixed(1) + '% of total';
                    }
                } else if (labelText === 'Partial Payments' && stats.partial_payments !== undefined) {
                    value.textContent = stats.partial_payments.toLocaleString();
                } else if (labelText === 'Unpaid Clients' && stats.unpaid_clients !== undefined) {
                    value.textContent = stats.unpaid_clients.toLocaleString();
                } else if (labelText === 'Total Staff' && stats.total_staff !== undefined) {
                    value.textContent = stats.total_staff.toLocaleString();
                } else if (labelText === 'OR Issued' && stats.or_issued !== undefined) {
                    value.textContent = stats.or_issued.toLocaleString();
                } else if (labelText === 'Payments Collected' && stats.total_payments_collected !== undefined) {
                    value.textContent = '₱' + Math.round(stats.total_payments_collected).toLocaleString();
                } else if (labelText === 'Due This Month' && stats.due_this_month !== undefined) {
                    value.textContent = stats.due_this_month.toLocaleString();
                }
            }
        });
        
        // Update overdue alert
        if (data.overdue && data.overdue.count > 0) {
            const alertBox = document.querySelector('.alert-danger');
            if (alertBox) {
                const countEl = alertBox.querySelector('strong');
                if (countEl) {
                    countEl.textContent = data.overdue.count + ' overdue payment(s)';
                }
            }
        }
    }
    
    // Start auto-refresh
    function startAutoRefresh() {
        if (refreshInterval) {
            clearInterval(refreshInterval);
        }
        refreshInterval = setInterval(fetchDashboardData, REFRESH_INTERVAL);
    }
    
    // Stop auto-refresh
    function stopAutoRefresh() {
        if (refreshInterval) {
            clearInterval(refreshInterval);
            refreshInterval = null;
        }
    }
    
    // Manual refresh button handler
    window.refreshDashboard = function() {
        fetchDashboardData();
    };
    
    // Listen for custom event to refresh from other pages
    window.addEventListener('dashboardRefresh', function() {
        fetchDashboardData();
    });
    
    // Start auto-refresh on page load
    startAutoRefresh();
    
    // Refresh when page becomes visible again (user returns to tab)
    document.addEventListener('visibilitychange', function() {
        if (!document.hidden) {
            fetchDashboardData();
        }
    });
});
</script>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>

