<?php
/**
 * Staff Dashboard - Main Overview
 * Cemetery Records and Payment Management System
 * Bayan ng Oton, Iloilo
 * Note: Staff can only VIEW and ADD records/payments
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireStaff();

$pageTitle = 'Staff Dashboard';
$pageDescription = 'Overview of cemetery records, payments, and system statistics';

// Auto-update overdue payments to ensure accurate counts
autoUpdateOverduePayments();

$stats = getStaffStats();

// Get payment monitoring data
$db->query("SELECT 
                cr.payer_name,
                cr.deceased_name,
                cr.lot_number,
                p.or_number,
                p.date_paid as last_payment_date,
                p.due_date as next_due_date,
                p.amount,
                p.payment_status,
                p.coverage_year
            FROM payments p 
            JOIN cemetery_records cr ON p.record_id = cr.id 
            ORDER BY p.due_date ASC, p.payment_status ASC
            LIMIT 15");
$paymentMonitoring = $db->resultSet();

// Get recent payments encoded by this staff
$db->query("SELECT p.*, cr.deceased_name, cr.lot_number, cr.payer_name
            FROM payments p 
            JOIN cemetery_records cr ON p.record_id = cr.id 
            WHERE p.created_by = :user_id
            ORDER BY p.created_at DESC LIMIT 10");
$db->bind(':user_id', $_SESSION['user_id']);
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

// Get monthly payment data for graph - FIXED: Use date_paid properly
$monthLabels = ['Nov', 'Dec', 'Jan', 'Feb', 'Mar', 'Apr'];

// Get actual data for the last 6 months from payments table using date_paid
$db->query("SELECT 
                DATE_FORMAT(date_paid, '%Y-%m') as month,
                SUM(amount) as total_amount
            FROM payments 
            WHERE date_paid >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
            AND payment_status IN ('paid', 'confirmed')
            GROUP BY DATE_FORMAT(date_paid, '%Y-%m')
            ORDER BY month ASC");
$monthlyPayments = $db->resultSet();

// Format data for Chart.js - ensure we have exactly 6 data points
$paymentData = [0, 0, 0, 0, 0, 0]; // Default to zeros

if (!empty($monthlyPayments)) {
    $dataMap = [];
    foreach ($monthlyPayments as $row) {
        $dataMap[$row['month']] = (float)$row['total_amount'];
    }
    
    // Get current month and map to labels
    $currentMonth = date('n'); // 1-12
    $startMonth = $currentMonth - 5;
    
    for ($i = 0; $i < 6; $i++) {
        $monthNum = $startMonth + $i;
        if ($monthNum <= 0) $monthNum += 12;
        if ($monthNum > 12) $monthNum -= 12;
        
        $monthKey = date('Y-m', strtotime("-$i months"));
        if (isset($dataMap[$monthKey])) {
            $paymentData[$i] = $dataMap[$monthKey];
        }
    }
    
    // Reverse to match chronological order (Nov -> Apr)
    $paymentData = array_reverse($paymentData);
}

// If still no data, try to get data from the past year
if (array_sum($paymentData) == 0) {
    $db->query("SELECT 
                    DATE_FORMAT(date_paid, '%Y-%m') as month,
                    SUM(amount) as total_amount
                FROM payments 
                WHERE payment_status IN ('paid', 'confirmed')
                GROUP BY DATE_FORMAT(date_paid, '%Y-%m')
                ORDER BY month ASC
                LIMIT 12");
    $yearlyPayments = $db->resultSet();
    
    if (!empty($yearlyPayments)) {
        $dataMap = [];
        foreach ($yearlyPayments as $row) {
            $dataMap[$row['month']] = (float)$row['total_amount'];
        }
        
        // Fill in the last 6 months
        for ($i = 0; $i < 6; $i++) {
            $monthKey = date('Y-m', strtotime("-$i months"));
            if (isset($dataMap[$monthKey])) {
                $paymentData[5 - $i] = $dataMap[$monthKey];
            }
        }
    }
}

$monthsJson = json_encode($monthLabels);
$paymentDataJson = json_encode($paymentData);

// FIXED: Get record-level payment status counts for pie chart (matching admin/API)
$db->query("SELECT 
    COUNT(CASE WHEN COALESCE(payment_totals.total_paid, 0) >= COALESCE(cr.total_amount_to_pay, " . (defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500) . ") THEN 1 END) as paid_count,
    COUNT(CASE WHEN COALESCE(payment_totals.total_paid, 0) > 0 AND COALESCE(payment_totals.total_paid, 0) < COALESCE(cr.total_amount_to_pay, " . (defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500) . ") THEN 1 END) as partial_count,
    COUNT(CASE WHEN COALESCE(payment_totals.total_paid, 0) = 0 THEN 1 END) as unpaid_count
    FROM cemetery_records cr 
    LEFT JOIN (
        SELECT record_id, SUM(amount) as total_paid 
        FROM payments 
        WHERE payment_status IN ('paid', 'confirmed', 'partial')
        GROUP BY record_id
    ) payment_totals ON cr.id = payment_totals.record_id");

$statusCounts = $db->single();
$paidCount = (int)($statusCounts['paid_count'] ?? 0);
$partialCount = (int)($statusCounts['partial_count'] ?? 0);
$unpaidCount = (int)($statusCounts['unpaid_count'] ?? 0);
$confirmedCount = 0; // Not used for pie chart
$pendingCount = 0;
$overdueCount = 0;

// DEBUG: Log the counts to see what's happening
error_log("Staff Dashboard Status Counts - Paid: $paidCount, Unpaid: $unpaidCount, Pending: $pendingCount, Overdue: $overdueCount");

// Remove sample data fallback - use actual data only
// if ($confirmedCount == 0 && $pendingCount == 0 && $overdueCount == 0) {
//     $confirmedCount = 75;
//     $pendingCount = 20;
//     $overdueCount = 15;
// }
?>

<?php include_once __DIR__ . '/../templates/header.php'; ?>

<!-- Page Title -->
<h4 class="mb-3">Bayan ng Oton, Iloilo</h4>

<!-- Statistics Cards Row -->
<div class="row dashboard-stats g-3">
    <div class="col-xl-3 col-md-6">
        <div class="stat-card stat-card-blue">
            <div class="stat-card-content">
                <div class="stat-card-label">Total Records</div>
                <div class="stat-card-value"><?php echo number_format($stats['total_records']); ?></div>
                <a href="view_records.php" class="stat-card-link">View Details <i class="fas fa-arrow-right ms-1"></i></a>
            </div>
            <div class="stat-card-icon">
                <i class="fas fa-folder-open"></i>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="stat-card stat-card-green">
            <div class="stat-card-content">
                <div class="stat-card-label">Payments Collected</div>
                <div class="stat-card-value">₱<?php echo number_format($stats['total_payments_collected'], 0); ?></div>
                <a href="my_payments.php" class="stat-card-link">View Details <i class="fas fa-arrow-right ms-1"></i></a>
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
                <a href="payments.php?filter=due_this_month" class="stat-card-link">View Due This Month <i class="fas fa-arrow-right ms-1"></i></a>
            </div>
            <div class="stat-card-icon">
                <i class="fas fa-calendar-check"></i>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="stat-card stat-card-red">
            <div class="stat-card-content">
                <div class="stat-card-label">Overdue Payments</div>
                <div class="stat-card-value"><?php echo number_format($stats['overdue_payments']); ?></div>
                <a href="my_payments.php?status=overdue" class="stat-card-link">View Details <i class="fas fa-arrow-right ms-1"></i></a>
            </div>
            <div class="stat-card-icon">
                <i class="fas fa-exclamation-triangle"></i>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="stat-card stat-card-purple">
            <div class="stat-card-content">
                <div class="stat-card-label">My Records Added</div>
                <div class="stat-card-value"><?php echo number_format($stats['my_records'] ?? 0); ?></div>
                <a href="view_records.php" class="stat-card-link">View Details <i class="fas fa-arrow-right ms-1"></i></a>
            </div>
            <div class="stat-card-icon">
                <i class="fas fa-user"></i>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="stat-card stat-card-teal">
            <div class="stat-card-content">
                <div class="stat-card-label">OR Issued</div>
                <div class="stat-card-value"><?php echo number_format($stats['total_or_issued'] ?? 0); ?></div>
                <a href="my_payments.php" class="stat-card-link">View Details <i class="fas fa-arrow-right ms-1"></i></a>
            </div>
            <div class="stat-card-icon">
                <i class="fas fa-receipt"></i>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="stat-card stat-card-pink">
            <div class="stat-card-content">
                <div class="stat-card-label">Pending Payments</div>
                <div class="stat-card-value"><?php echo number_format($stats['pending_payments'] ?? 0); ?></div>
                <a href="payments.php" class="stat-card-link">View Details <i class="fas fa-arrow-right ms-1"></i></a>
            </div>
            <div class="stat-card-icon">
                <i class="fas fa-clock"></i>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="stat-card stat-card-green">
            <div class="stat-card-content">
                <div class="stat-card-label">Confirmed Payments</div>
                <div class="stat-card-value"><?php echo number_format($confirmedCount); ?></div>
                <a href="my_payments.php" class="stat-card-link">View Details <i class="fas fa-arrow-right ms-1"></i></a>
            </div>
            <div class="stat-card-icon">
                <i class="fas fa-check-circle"></i>
            </div>
        </div>
    </div>
</div>

<!-- Charts Row -->
<div class="row g-3 mb-4">
    <div class="col-xl-8">
        <div class="card chart-card">
            <div class="card-header">
                <i class="fas fa-chart-line me-2"></i>
                Payment Trends
                <span class="text-muted ms-2 small">(November to April)</span>
            </div>
            <div class="card-body">
                <div class="chart-wrapper">
                    <canvas id="paymentTrendChart"></canvas>
                </div>
            </div>
        </div>
    </div>
    <div class="col-xl-4">
        <div class="card chart-card">
            <div class="card-header">
                <i class="fas fa-chart-pie me-2"></i>
                Payment Status
            </div>
            <div class="card-body">
                <div class="chart-container">
                    <canvas id="paymentStatusChart"></canvas>
                </div>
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
                    <a href="my_payments.php" class="btn-view-all">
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
    // Global Chart.js Defaults for Dark Text Visibility
    // ============================================================
    Chart.defaults.color = '#374151';
    Chart.defaults.font.family = "'Poppins', sans-serif";
    
    // Line Chart - Payment Trends
    const ctx = document.getElementById('paymentTrendChart').getContext('2d');
    const paymentTrendChart = new Chart(ctx, {
        type: 'line',
        data: {
            labels: <?php echo $monthsJson; ?>,
            datasets: [{
                label: 'Payments Collected (₱)',
                data: <?php echo $paymentDataJson; ?>,
                fill: true,
                backgroundColor: 'rgba(59, 130, 246, 0.15)',
                borderColor: '#3B82F6',
                borderWidth: 3,
                pointBackgroundColor: '#3B82F6',
                pointBorderColor: '#ffffff',
                pointBorderWidth: 2,
                pointRadius: 5,
                pointHoverRadius: 7,
                tension: 0.4,
                lineCap: 'round'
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
                        pointStyle: 'circle',
                        padding: 20,
                        font: {
                            size: 12,
                            family: "'Poppins', sans-serif"
                        }
                    }
                },
                tooltip: {
                    backgroundColor: '#1e3a5f',
                    titleColor: '#000000',
                    bodyColor: '#000000',
                    titleFont: {
                        size: 13,
                        family: "'Poppins', sans-serif"
                    },
                    bodyFont: {
                        size: 12,
                        family: "'Poppins', sans-serif"
                    },
                    padding: 12,
                    cornerRadius: 8,
                    displayColors: false,
                    callbacks: {
                        label: function(context) {
                            return '₱ ' + context.parsed.y.toLocaleString('en-PH', {
                                minimumFractionDigits: 2,
                                maximumFractionDigits: 2
                            });
                        }
                    }
                }
            },
            scales: {
                x: {
                    grid: {
                        display: false
                    },
                    ticks: {
                        font: {
                            size: 11,
                            family: "'Poppins', sans-serif"
                        },
                        color: '#374151'
                    }
                },
                y: {
                    beginAtZero: true,
                    grid: {
                        color: 'rgba(0, 0, 0, 0.05)'
                    },
                    ticks: {
                        font: {
                            size: 11,
                            family: "'Poppins', sans-serif"
                        },
                        color: '#374151',
                        callback: function(value) {
                            return '₱ ' + value.toLocaleString();
                        }
                    }
                }
            }
        }
    });
    
    // Doughnut Chart
    const statusCtx = document.getElementById('paymentStatusChart').getContext('2d');
    
    const paymentStatusChart = new Chart(statusCtx, {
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
                            const total = context.dataset.data.reduce((a, b) => a + b, 0);
                            const percentage = total > 0 ? ((context.parsed / total) * 100).toFixed(1) : 0;
                            return context.label + ': ' + context.parsed + ' (' + percentage + '%)';
                        }
                    }
                }
            }
        }
    });
});

<?php include_once __DIR__ . '/../templates/footer.php'; ?>

