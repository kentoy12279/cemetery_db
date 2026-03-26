<?php
/**
 * Admin - Reports
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Reports';
$pageDescription = '';

$reportType = sanitize($_GET['type'] ?? 'daily');
$startDate = sanitize($_GET['start_date'] ?? date('Y-m-01'));
$endDate = sanitize($_GET['end_date'] ?? date('Y-m-d'));

// Build report data based on type
$reportData = [];
$reportTitle = '';

switch ($reportType) {
    case 'daily':
        $reportTitle = 'Daily Collection Report';
        $db->query("SELECT p.*, cr.deceased_name, cr.lot_number, cr.record_code 
                    FROM payments p 
                    JOIN cemetery_records cr ON p.record_id = cr.id 
                    WHERE DATE(p.date_paid) = :date 
                    ORDER BY p.date_paid DESC");
        $db->bind(':date', $startDate);
        $reportData = $db->resultSet();
        break;
        
    case 'monthly':
        $reportTitle = 'Monthly Summary Report';
        $db->query("SELECT 
                    DATE(p.date_paid) as collection_date,
                    COUNT(*) as total_transactions,
                    SUM(p.amount) as total_amount
                    FROM payments p 
                    WHERE p.payment_status = 'confirmed'
                    AND MONTH(p.date_paid) = MONTH(:start_date)
                    AND YEAR(p.date_paid) = YEAR(:start_date)
                    GROUP BY DATE(p.date_paid)
                    ORDER BY collection_date DESC");
        $db->bind(':start_date', $startDate);
        $reportData = $db->resultSet();
        break;
        
    case 'annual':
        $reportTitle = 'Annual Revenue Report';
        $db->query("SELECT 
                    YEAR(p.date_paid) as year,
                    MONTH(p.date_paid) as month,
                    COUNT(*) as total_transactions,
                    SUM(p.amount) as total_amount
                    FROM payments p 
                    WHERE p.payment_status = 'confirmed'
                    AND YEAR(p.date_paid) = YEAR(:start_date)
                    GROUP BY YEAR(p.date_paid), MONTH(p.date_paid)
                    ORDER BY year DESC, month DESC");
        $db->bind(':start_date', $startDate);
        $reportData = $db->resultSet();
        break;
        
    case 'overdue':
        $reportTitle = 'Overdue Accounts List';
        $reportData = getOverduePayments();
        break;
}

// Export to CSV
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $exportData = [];
    foreach ($reportData as $row) {
        if ($reportType === 'daily') {
            $exportData[] = [
                'OR Number' => $row['or_number'],
                'Deceased Name' => $row['deceased_name'],
                'Lot Number' => $row['lot_number'],
                'Amount' => $row['amount'],
                'Date Paid' => $row['date_paid'],
                'Status' => $row['payment_status']
            ];
        } elseif ($reportType === 'overdue') {
            $exportData[] = [
                'Record Code' => $row['record_code'],
                'Deceased Name' => $row['deceased_name'],
                'Lot Number' => $row['lot_number'],
                'Payer Name' => $row['payer_name'],
                'Amount' => $row['amount'],
                'Due Date' => $row['due_date']
            ];
        } else {
            $exportData[] = $row;
        }
    }
    exportToCSV($exportData, $reportType . '_report_' . date('Y-m-d') . '.csv');
}
?>

<?php include_once __DIR__ . '/../templates/header.php'; ?>

<!-- Page Header - Compact -->
<div class="page-header-compact">
    <div>
        <h4 class="page-header-title">Reports</h4>
    </div>
    <a href="?type=<?php echo $reportType; ?>&start_date=<?php echo $startDate; ?>&end_date=<?php echo $endDate; ?>&export=csv" class="btn btn-success btn-sm">
        <i class="bi bi-file-earmark-excel me-1"></i>Export
    </a>
</div>

<!-- Controls Bar: Report Filters -->
<div class="controls-bar">
    <form method="GET" action="" class="d-flex align-items-center gap-2 flex-grow-1">
        <select class="form-select" name="type" onchange="this.form.submit()">
            <option value="daily" <?php echo $reportType === 'daily' ? 'selected' : ''; ?>>Daily Collection</option>
            <option value="monthly" <?php echo $reportType === 'monthly' ? 'selected' : ''; ?>>Monthly Summary</option>
            <option value="annual" <?php echo $reportType === 'annual' ? 'selected' : ''; ?>>Annual Revenue</option>
            <option value="overdue" <?php echo $reportType === 'overdue' ? 'selected' : ''; ?>>Overdue Accounts</option>
        </select>
        <input type="date" class="form-control" name="start_date" value="<?php echo $startDate; ?>">
        <input type="date" class="form-control" name="end_date" value="<?php echo $endDate; ?>">
        <button type="submit" class="btn btn-primary">
            <i class="bi bi-search me-1"></i>Generate
        </button>
    </form>
</div>

<!-- Report Results -->
<div class="card">
    <div class="card-header">
        <h5 class="mb-0"><?php echo $reportTitle; ?></h5>
        <p class="text-muted mb-0">Period: <?php echo formatDate($startDate); ?> to <?php echo formatDate($endDate); ?></p>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="table-light">
                    <tr>
                        <?php if ($reportType === 'daily'): ?>
                        <th>OR Number</th>
                        <th>Deceased Name</th>
                        <th>Lot Number</th>
                        <th>Amount</th>
                        <th>Date Paid</th>
                        <th>Status</th>
                        <?php elseif ($reportType === 'monthly'): ?>
                        <th>Date</th>
                        <th>Transactions</th>
                        <th>Total Amount</th>
                        <?php elseif ($reportType === 'annual'): ?>
                        <th>Year</th>
                        <th>Month</th>
                        <th>Transactions</th>
                        <th>Total Amount</th>
                        <?php elseif ($reportType === 'overdue'): ?>
                        <th>Record Code</th>
                        <th>Deceased Name</th>
                        <th>Lot Number</th>
                        <th>Payer</th>
                        <th>Amount</th>
                        <th>Due Date</th>
                        <th>Days Overdue</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($reportData)): ?>
                    <?php foreach ($reportData as $row): ?>
                    <tr>
                        <?php if ($reportType === 'daily'): ?>
                        <td><strong><?php echo htmlspecialchars($row['or_number']); ?></strong></td>
                        <td><?php echo htmlspecialchars($row['deceased_name']); ?></td>
                        <td><?php echo htmlspecialchars($row['lot_number']); ?></td>
                        <td><?php echo formatCurrency($row['amount']); ?></td>
                        <td><?php echo formatDate($row['date_paid']); ?></td>
                        <td>
                            <?php $statusClass = ['pending' => 'warning', 'confirmed' => 'success', 'overdue' => 'danger']; ?>
                            <span class="badge bg-<?php echo $statusClass[$row['payment_status']] ?? 'secondary'; ?>">
                                <?php echo ucfirst($row['payment_status']); ?>
                            </span>
                        </td>
                        <?php elseif ($reportType === 'monthly'): ?>
                        <td><?php echo formatDate($row['collection_date']); ?></td>
                        <td><?php echo $row['total_transactions']; ?></td>
                        <td><?php echo formatCurrency($row['total_amount']); ?></td>
                        <?php elseif ($reportType === 'annual'): ?>
                        <td><?php echo $row['year']; ?></td>
                        <td><?php echo date('F', mktime(0, 0, 0, $row['month'], 1)); ?></td>
                        <td><?php echo $row['total_transactions']; ?></td>
                        <td><?php echo formatCurrency($row['total_amount']); ?></td>
                        <?php elseif ($reportType === 'overdue'): ?>
                        <td><strong><?php echo htmlspecialchars($row['record_code']); ?></strong></td>
                        <td><?php echo htmlspecialchars($row['deceased_name']); ?></td>
                        <td><?php echo htmlspecialchars($row['lot_number']); ?></td>
                        <td><?php echo htmlspecialchars($row['payer_name']); ?></td>
                        <td><?php echo formatCurrency($row['amount']); ?></td>
                        <td><?php echo formatDate($row['due_date']); ?></td>
                        <td><span class="badge bg-danger"><?php echo $row['days_overdue']; ?> days</span></td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                    <tr class="table-success">
                        <td colspan="<?php echo $reportType === 'daily' ? 3 : ($reportType === 'overdue' ? 5 : 2); ?>" class="text-end"><strong>Total:</strong></td>
                        <td colspan="3">
                            <?php 
                            if ($reportType === 'daily') {
                                echo formatCurrency(array_sum(array_column($reportData, 'amount')));
                            } elseif ($reportType === 'monthly' || $reportType === 'annual') {
                                echo formatCurrency(array_sum(array_column($reportData, 'total_amount')));
                            } elseif ($reportType === 'overdue') {
                                echo formatCurrency(array_sum(array_column($reportData, 'amount')));
                            }
                            ?>
                        </td>
                    </tr>
                    <?php else: ?>
                    <tr>
                        <td colspan="7" class="text-center text-muted py-4">No data available</td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>
