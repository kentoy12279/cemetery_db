<?php
/**
 * Staff - Payment History
 */
require_once __DIR__ . '/templates/auth_guard.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

$pageTitle   = 'Payment History';
$defaultFee  = defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500;
$search      = sanitize($_GET['search'] ?? '');
$statusFilter= sanitize($_GET['status'] ?? '');
$successMsg  = '';
$errorMsg    = '';

if (isset($_GET['success'])) $successMsg = 'Payment recorded successfully!';
if (isset($_GET['error']))   $errorMsg   = 'An error occurred. Please try again.';

$db->query("SELECT
    cr.id as record_id, cr.record_code, cr.deceased_name, cr.lot_number, cr.payer_name as record_payer,
    COALESCE(cr.total_amount_to_pay,$defaultFee) as total_due,
    COALESCE(ps.total_paid,0) as total_paid,
    GREATEST(COALESCE(cr.total_amount_to_pay,$defaultFee)-COALESCE(ps.total_paid,0),0) as balance,
    COALESCE(ps.latest_status,'Unpaid') as display_status,
    ps.or_number, ps.last_paid, ps.coverage_year
    FROM cemetery_records cr
    LEFT JOIN (
        SELECT record_id, SUM(amount) as total_paid,
               MAX(or_number) as or_number, MAX(date_paid) as last_paid,
               MAX(coverage_year) as coverage_year,
               MAX(payment_status) as latest_status
        FROM payments WHERE payment_status IN ('paid','partial','confirmed')
        GROUP BY record_id
    ) ps ON cr.id=ps.record_id
    ORDER BY cr.payer_name ASC");
$payments = $db->resultSet();

// Compute display_status
foreach ($payments as &$p) {
    $tp  = floatval($p['total_paid']);
    $due = floatval($p['total_due']);
    $bal = floatval($p['balance']);
    if ($tp <= 0)              $p['display_status'] = 'Unpaid';
    elseif ($bal <= 0 && $tp>0)$p['display_status'] = 'Paid';
    else                        $p['display_status'] = 'Partial';
}
unset($p);

if (!empty($search)) {
    $payments = array_values(array_filter($payments, function($p) use ($search) {
        $q = strtolower($search);
        return str_contains(strtolower($p['record_code']   ?? ''), $q)
            || str_contains(strtolower($p['deceased_name'] ?? ''), $q)
            || str_contains(strtolower($p['record_payer']  ?? ''), $q)
            || str_contains(strtolower($p['lot_number']    ?? ''), $q)
            || str_contains(strtolower($p['or_number']     ?? ''), $q);
    }));
}
if (!empty($statusFilter)) {
    $payments = array_values(array_filter($payments, function($p) use ($statusFilter) {
        return strtolower($p['display_status']) === strtolower($statusFilter);
    }));
}

$totalPaidSum = array_sum(array_column($payments, 'total_paid'));
$totalDueSum  = array_sum(array_column($payments, 'total_due'));

include_once __DIR__ . '/templates/header.php';
?>

<div class="page-header-compact mb-3">
    <div>
        <h4 class="page-header-title"><i class="fas fa-history me-2"></i>Payment History</h4>
        <p class="page-header-subtitle mb-0"><?php echo count($payments); ?> record(s)</p>
    </div>
    <a href="payments.php" class="btn btn-success btn-sm"><i class="fas fa-plus me-1"></i>Add Payment</a>
</div>

<?php if ($successMsg): ?>
<div class="alert alert-success alert-dismissible fade show">
    <i class="fas fa-check-circle me-2"></i><?php echo $successMsg; ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>
<?php if ($errorMsg): ?>
<div class="alert alert-danger alert-dismissible fade show">
    <i class="fas fa-exclamation-circle me-2"></i><?php echo $errorMsg; ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<!-- CONTROLS -->
<div class="controls-bar mb-3">
    <form method="GET" class="d-flex align-items-center gap-2 flex-wrap flex-grow-1">
        <div class="input-group" style="max-width:280px;">
            <span class="input-group-text bg-white"><i class="fas fa-search text-muted"></i></span>
            <input type="text" name="search" class="form-control" placeholder="Search OR#, name, lot…"
                   value="<?php echo htmlspecialchars($search); ?>">
        </div>
        <select name="status" class="form-select" style="max-width:150px;">
            <option value="">All Statuses</option>
            <option value="Paid"    <?php echo $statusFilter==='Paid'    ?'selected':''; ?>>Paid</option>
            <option value="Partial" <?php echo $statusFilter==='Partial' ?'selected':''; ?>>Partial</option>
            <option value="Unpaid"  <?php echo $statusFilter==='Unpaid'  ?'selected':''; ?>>Unpaid</option>
        </select>
        <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-filter me-1"></i>Filter</button>
        <?php if ($search||$statusFilter): ?><a href="payment_history.php" class="btn btn-outline-secondary btn-sm"><i class="fas fa-times"></i></a><?php endif; ?>
    </form>
</div>

<!-- SUMMARY PILLS -->
<div class="row g-3 mb-3">
    <div class="col-6 col-md-3">
        <div class="card text-center py-3">
            <div class="small text-muted mb-1">Records</div>
            <div class="h5 mb-0 fw-bold"><?php echo count($payments); ?></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card text-center py-3">
            <div class="small text-muted mb-1">Total Due</div>
            <div class="h5 mb-0 fw-bold">₱<?php echo number_format($totalDueSum,2); ?></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card text-center py-3">
            <div class="small text-muted mb-1">Total Collected</div>
            <div class="h5 mb-0 fw-bold text-success">₱<?php echo number_format($totalPaidSum,2); ?></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card text-center py-3">
            <div class="small text-muted mb-1">Total Balance</div>
            <div class="h5 mb-0 fw-bold text-danger">₱<?php echo number_format(max(0,$totalDueSum-$totalPaidSum),2); ?></div>
        </div>
    </div>
</div>

<!-- TABLE -->
<div class="card">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-table me-2"></i>All Payments</div>
        <div class="actions-container"><span class="badge bg-secondary"><?php echo count($payments); ?></span></div>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Record Code</th>
                        <th>Deceased Name</th>
                        <th>Payer Name</th>
                        <th>Lot</th>
                        <th>OR Number</th>
                        <th>Last Payment</th>
                        <th>Total Due</th>
                        <th>Total Paid</th>
                        <th>Balance</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($payments)): ?>
                    <?php foreach ($payments as $i => $p):
                        $st = strtolower($p['display_status']);
                        if ($st === 'paid') { $badge='bg-success'; $icon='fa-check-circle'; }
                        elseif ($st === 'partial') { $badge='bg-warning'; $icon='fa-minus-circle'; }
                        else { $badge='bg-danger'; $icon='fa-times-circle'; }
                    ?>
                    <tr>
                        <td class="text-muted small"><?php echo $i+1; ?></td>
                        <td><strong><?php echo htmlspecialchars($p['record_code'] ?? '—'); ?></strong></td>
                        <td><?php echo htmlspecialchars($p['deceased_name']); ?></td>
                        <td><?php echo htmlspecialchars($p['record_payer']); ?></td>
                        <td><?php echo htmlspecialchars($p['lot_number']); ?></td>
                        <td class="small text-muted"><?php echo htmlspecialchars($p['or_number'] ?? '—'); ?></td>
                        <td class="small"><?php echo !empty($p['last_paid']) ? date('M j, Y', strtotime($p['last_paid'])) : '—'; ?></td>
                        <td>₱<?php echo number_format($p['total_due'],2); ?></td>
                        <td class="text-success fw-semibold">₱<?php echo number_format($p['total_paid'],2); ?></td>
                        <td class="<?php echo $p['balance']>0?'text-danger fw-semibold':'text-success'; ?>">
                            ₱<?php echo number_format($p['balance'],2); ?>
                        </td>
                        <td>
                            <span class="badge <?php echo $badge; ?> rounded-pill">
                                <i class="fas <?php echo $icon; ?> me-1"></i><?php echo ucfirst($st); ?>
                            </span>
                        </td>
                        <td>
                            <a href="view_record.php?id=<?php echo $p['record_id']; ?>" class="btn btn-sm btn-outline-primary">
                                <i class="fas fa-eye me-1"></i>View
                            </a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php else: ?>
                    <tr><td colspan="12" class="text-center py-5 text-muted">
                        <i class="fas fa-history fa-3x mb-3 d-block"></i>No payment records found.
                    </td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include_once __DIR__ . '/templates/footer.php'; ?>