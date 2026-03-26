<?php
/**
 * Staff - Reports (No cards layout, filter bar, export/print)
 */
require_once __DIR__ . '/templates/auth_guard.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

$pageTitle    = 'Reports';
$defaultFee   = defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500;
$reportType   = sanitize($_GET['report_type']  ?? 'daily');
$startDate    = sanitize($_GET['start_date']   ?? date('Y-m-01'));
$endDate      = sanitize($_GET['end_date']     ?? date('Y-m-d'));
$statusFilter = sanitize($_GET['status']       ?? '');
$search       = sanitize($_GET['search']       ?? '');
$reportData   = [];

switch ($reportType) {
    case 'daily':
        $db->query("SELECT p.or_number, cr.payer_name, cr.deceased_name, cr.lot_number, p.amount, p.date_paid, p.due_date, p.payment_status, p.coverage_year
                    FROM payments p JOIN cemetery_records cr ON p.record_id=cr.id
                    WHERE DATE(p.date_paid) BETWEEN :s AND :e ORDER BY p.date_paid DESC");
        $db->bind(':s', $startDate); $db->bind(':e', $endDate);
        $reportData = $db->resultSet(); break;

    case 'monthly':
        $db->query("SELECT p.or_number, cr.payer_name, cr.deceased_name, cr.lot_number, p.amount, p.date_paid, p.due_date, p.payment_status, p.coverage_year
                    FROM payments p JOIN cemetery_records cr ON p.record_id=cr.id
                    WHERE MONTH(p.date_paid)=MONTH(:s) AND YEAR(p.date_paid)=YEAR(:s) ORDER BY p.date_paid DESC");
        $db->bind(':s', $startDate);
        $reportData = $db->resultSet(); break;

    case 'records':
        $db->query("SELECT cr.record_code as or_number, cr.payer_name, cr.deceased_name, cr.lot_number,
                    COALESCE(cr.total_amount_to_pay,$defaultFee) as amount, cr.date_of_burial as date_paid,
                    NULL as due_date, COALESCE(cr.payment_status,'Unpaid') as payment_status, NULL as coverage_year
                    FROM cemetery_records cr
                    WHERE cr.date_of_burial BETWEEN :s AND :e ORDER BY cr.date_of_burial DESC");
        $db->bind(':s', $startDate); $db->bind(':e', $endDate);
        $reportData = $db->resultSet(); break;

    case 'overdue':
        $db->query("SELECT p.or_number, cr.payer_name, cr.deceased_name, cr.lot_number, p.amount, p.date_paid, p.due_date, p.payment_status, p.coverage_year
                    FROM payments p JOIN cemetery_records cr ON p.record_id=cr.id
                    WHERE p.due_date < CURDATE() AND p.payment_status NOT IN ('confirmed','cancelled')
                    ORDER BY p.due_date ASC");
        $reportData = $db->resultSet(); break;

    case 'summary':
    default:
        $db->query("SELECT p.or_number, cr.payer_name, cr.deceased_name, cr.lot_number, p.amount, p.date_paid, p.due_date, p.payment_status, p.coverage_year
                    FROM payments p JOIN cemetery_records cr ON p.record_id=cr.id
                    WHERE p.date_paid BETWEEN :s AND :e ORDER BY p.date_paid DESC");
        $db->bind(':s', $startDate); $db->bind(':e', $endDate);
        $reportData = $db->resultSet(); break;
}

// Search & status filter
if (!empty($search)) {
    $reportData = array_values(array_filter($reportData, function($r) use ($search) {
        $q = strtolower($search);
        return str_contains(strtolower($r['payer_name']   ?? ''), $q)
            || str_contains(strtolower($r['deceased_name']?? ''), $q)
            || str_contains(strtolower($r['lot_number']   ?? ''), $q)
            || str_contains(strtolower($r['or_number']    ?? ''), $q);
    }));
}
if (!empty($statusFilter)) {
    $reportData = array_values(array_filter($reportData, function($r) use ($statusFilter) {
        return strtolower($r['payment_status'] ?? 'unpaid') === strtolower($statusFilter);
    }));
}

$totalAmount = array_sum(array_column($reportData, 'amount'));
$reportLabels = ['daily'=>'Daily Payments','monthly'=>'Monthly Payments','records'=>'Records Report','overdue'=>'Overdue Accounts','summary'=>'Payment Summary'];
$currentLabel = $reportLabels[$reportType] ?? 'Report';

$extraCSS = '<style>
@media print {
  .sb-topnav, #layoutSidenav_nav, .controls-bar, .no-print, .page-header-compact, .dashboard-footer { display:none !important; }
  #layoutSidenav_content { margin-left:0 !important; }
  #layoutSidenav_content main { padding-top:10px !important; }
  .card { box-shadow:none !important; border:1px solid #ddd !important; }
}
</style>';

include_once __DIR__ . '/templates/header.php';
?>

<!-- PAGE HEADER (no cards) -->
<div class="page-header-compact mb-3 no-print">
    <div>
        <h4 class="page-header-title"><i class="fas fa-chart-bar me-2"></i>Reports</h4>
        <p class="page-header-subtitle mb-0"><?php echo htmlspecialchars($currentLabel); ?> &mdash; <?php echo date('M j, Y', strtotime($startDate)); ?> to <?php echo date('M j, Y', strtotime($endDate)); ?></p>
    </div>
    <div class="d-flex gap-2">
        <button onclick="exportPDF()" class="btn btn-danger btn-sm">
            <i class="fas fa-file-pdf me-1"></i>Export PDF
        </button>
        <button onclick="window.print()" class="btn btn-primary btn-sm">
            <i class="fas fa-print me-1"></i>Print Report
        </button>
    </div>
</div>

<!-- FILTER BAR (no cards layout) -->
<div class="controls-bar mb-3 no-print">
    <form method="GET" class="d-flex align-items-center gap-2 flex-wrap flex-grow-1">
        <select name="report_type" class="form-select" style="max-width:180px;" onchange="this.form.submit()">
            <option value="daily"   <?php echo $reportType==='daily'   ?'selected':''; ?>>Daily Payments</option>
            <option value="monthly" <?php echo $reportType==='monthly' ?'selected':''; ?>>Monthly Payments</option>
            <option value="records" <?php echo $reportType==='records' ?'selected':''; ?>>Records Report</option>
            <option value="overdue" <?php echo $reportType==='overdue' ?'selected':''; ?>>Overdue Accounts</option>
            <option value="summary" <?php echo $reportType==='summary' ?'selected':''; ?>>Summary</option>
        </select>

        <?php if (!in_array($reportType, ['overdue'])): ?>
        <input type="date" name="start_date" class="form-control" style="max-width:160px;"
               value="<?php echo htmlspecialchars($startDate); ?>">
        <input type="date" name="end_date" class="form-control" style="max-width:160px;"
               value="<?php echo htmlspecialchars($endDate); ?>">
        <?php endif; ?>

        <select name="status" class="form-select" style="max-width:150px;">
            <option value="">All Statuses</option>
            <option value="paid"      <?php echo $statusFilter==='paid'      ?'selected':''; ?>>Paid</option>
            <option value="partial"   <?php echo $statusFilter==='partial'   ?'selected':''; ?>>Partial</option>
            <option value="unpaid"    <?php echo $statusFilter==='unpaid'    ?'selected':''; ?>>Unpaid</option>
            <option value="confirmed" <?php echo $statusFilter==='confirmed' ?'selected':''; ?>>Confirmed</option>
        </select>

        <input type="text" name="search" class="form-control" placeholder="Search…" style="max-width:200px;"
               value="<?php echo htmlspecialchars($search); ?>">

        <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-search me-1"></i>Generate</button>
        <a href="reports.php" class="btn btn-outline-secondary btn-sm"><i class="fas fa-times me-1"></i>Reset</a>
    </form>
</div>

<!-- PRINT HEADER (visible only when printing) -->
<div style="display:none;" class="print-header" id="printHeader">
    <h3 class="text-center mb-1">Cemetery Records &amp; Payment Management System</h3>
    <h5 class="text-center text-muted"><?php echo htmlspecialchars($currentLabel); ?></h5>
    <p class="text-center small text-muted">Period: <?php echo date('F j, Y', strtotime($startDate)); ?> &mdash; <?php echo date('F j, Y', strtotime($endDate)); ?> | Generated: <?php echo date('F j, Y g:i A'); ?></p>
    <hr>
</div>

<!-- REPORT TABLE (no cards) -->
<div class="card" id="reportTable">
    <div class="card-header">
        <div class="card-title">
            <i class="fas fa-table me-2"></i><?php echo htmlspecialchars($currentLabel); ?>
        </div>
        <div class="actions-container">
            <span class="badge bg-secondary"><?php echo count($reportData); ?> entries</span>
            <?php if (count($reportData) > 0): ?>
            <span class="badge bg-success ms-2">Total: ₱<?php echo number_format($totalAmount,2); ?></span>
            <?php endif; ?>
        </div>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0" id="dataTable">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>OR / Record#</th>
                        <th>Payer Name</th>
                        <th>Deceased Name</th>
                        <th>Lot No.</th>
                        <th>Amount (₱)</th>
                        <th>Payment Date</th>
                        <th>Due Date</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($reportData)): ?>
                    <?php foreach ($reportData as $i => $r):
                        $st = strtolower($r['payment_status'] ?? 'unpaid');
                        if ($st==='confirmed'||$st==='paid') { $badge='bg-success'; $lbl='Paid'; }
                        elseif ($st==='partial') { $badge='bg-warning'; $lbl='Partial'; }
                        else { $badge='bg-danger'; $lbl='Unpaid'; }
                        $isOverdue = !empty($r['due_date']) && strtotime($r['due_date']) < time() && $st !== 'paid' && $st !== 'confirmed';
                    ?>
                    <tr <?php echo $isOverdue ? 'class="table-danger"' : ''; ?>>
                        <td class="text-muted small"><?php echo $i+1; ?></td>
                        <td><strong><?php echo htmlspecialchars($r['or_number'] ?? '—'); ?></strong></td>
                        <td><?php echo htmlspecialchars($r['payer_name'] ?? '—'); ?></td>
                        <td><?php echo htmlspecialchars($r['deceased_name'] ?? '—'); ?></td>
                        <td><?php echo htmlspecialchars($r['lot_number'] ?? '—'); ?></td>
                        <td class="fw-semibold">₱<?php echo number_format($r['amount'] ?? 0, 2); ?></td>
                        <td class="small"><?php echo !empty($r['date_paid']) ? date('M j, Y', strtotime($r['date_paid'])) : '—'; ?></td>
                        <td class="small <?php echo $isOverdue ? 'text-danger fw-semibold' : ''; ?>">
                            <?php echo !empty($r['due_date']) ? date('M j, Y', strtotime($r['due_date'])) : '—'; ?>
                            <?php if ($isOverdue): ?><i class="fas fa-exclamation-circle text-danger ms-1"></i><?php endif; ?>
                        </td>
                        <td><span class="badge <?php echo $badge; ?> rounded-pill"><?php echo $lbl; ?></span></td>
                    </tr>
                    <?php endforeach; ?>
                    <!-- Totals Row -->
                    <tr class="table-light fw-bold">
                        <td colspan="5" class="text-end">TOTAL:</td>
                        <td>₱<?php echo number_format($totalAmount, 2); ?></td>
                        <td colspan="3"></td>
                    </tr>
                    <?php else: ?>
                    <tr>
                        <td colspan="9" class="text-center py-5 text-muted">
                            <i class="fas fa-chart-bar fa-3x mb-3 d-block"></i>
                            No report data available for the selected filters.
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
function exportPDF() {
    const s = document.createElement('style');
    s.id = '__pdfStyle';
    s.textContent = '@media print{@page{size:A4 landscape;margin:12mm;} body{-webkit-print-color-adjust:exact;print-color-adjust:exact;}}';
    document.head.appendChild(s);
    document.getElementById('printHeader').style.display = 'block';
    window.print();
    setTimeout(function() {
        const el = document.getElementById('__pdfStyle');
        if (el) el.remove();
        document.getElementById('printHeader').style.display = 'none';
    }, 1500);
}
</script>

<?php include_once __DIR__ . '/templates/footer.php'; ?>