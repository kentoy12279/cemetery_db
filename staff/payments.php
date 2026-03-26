<?php
/**
 * Staff - Payments List
 * Shows all records with payment status and Add Payment button
 */
require_once __DIR__ . '/templates/auth_guard.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

$pageTitle   = 'Payments';
$defaultFee  = defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500;
$search      = sanitize($_GET['search'] ?? '');
$statusFilter= sanitize($_GET['status'] ?? '');

$db->query("SELECT cr.*,
    COALESCE(cr.total_amount_to_pay,$defaultFee) as total_amount_to_pay,
    COALESCE(ps.total_paid,0)  as total_paid,
    GREATEST(COALESCE(cr.total_amount_to_pay,$defaultFee) - COALESCE(ps.total_paid,0),0) as balance,
    COALESCE(cr.payment_status,'Unpaid') as payment_status,
    ps.last_paid, ps.latest_or
    FROM cemetery_records cr
    LEFT JOIN (
        SELECT record_id, SUM(amount) as total_paid, MAX(date_paid) as last_paid, MAX(or_number) as latest_or
        FROM payments WHERE payment_status IN ('paid','partial','confirmed') GROUP BY record_id
    ) ps ON cr.id = ps.record_id
    ORDER BY cr.payer_name ASC");
$records = $db->resultSet();

if (!empty($search)) {
    $records = array_values(array_filter($records, function($r) use ($search) {
        $q = strtolower($search);
        return str_contains(strtolower($r['deceased_name'] ?? ''), $q)
            || str_contains(strtolower($r['payer_name'] ?? ''), $q)
            || str_contains(strtolower($r['lot_number'] ?? ''), $q)
            || str_contains(strtolower($r['record_code'] ?? ''), $q);
    }));
}
if (!empty($statusFilter)) {
    $records = array_values(array_filter($records, function($r) use ($statusFilter) {
        return strtolower($r['payment_status'] ?? 'unpaid') === strtolower($statusFilter);
    }));
}

include_once __DIR__ . '/templates/header.php';
?>

<div class="page-header-compact mb-3">
    <div>
        <h4 class="page-header-title"><i class="fas fa-credit-card me-2"></i>Payments</h4>
        <p class="page-header-subtitle mb-0">Manage payments for cemetery records</p>
    </div>
    <a href="add_payment.php" class="btn btn-success btn-sm">
        <i class="fas fa-plus me-1"></i>Add Payment
    </a>
</div>

<!-- CONTROLS BAR -->
<div class="controls-bar mb-3">
    <form method="GET" class="d-flex align-items-center gap-2 flex-wrap flex-grow-1">
        <div class="input-group" style="max-width:280px;">
            <span class="input-group-text bg-white"><i class="fas fa-search text-muted"></i></span>
            <input type="text" name="search" class="form-control" placeholder="Search record, payer…"
                   value="<?php echo htmlspecialchars($search); ?>">
        </div>
        <select name="status" class="form-select" style="max-width:150px;">
            <option value="">All Statuses</option>
            <option value="Paid"    <?php echo $statusFilter==='Paid'    ?'selected':''; ?>>Paid</option>
            <option value="Partial" <?php echo $statusFilter==='Partial' ?'selected':''; ?>>Partial</option>
            <option value="Unpaid"  <?php echo $statusFilter==='Unpaid'  ?'selected':''; ?>>Unpaid</option>
        </select>
        <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-filter me-1"></i>Filter</button>
        <?php if ($search || $statusFilter): ?><a href="payments.php" class="btn btn-outline-secondary btn-sm"><i class="fas fa-times"></i></a><?php endif; ?>
    </form>
    <div class="ms-auto text-muted small"><?php echo count($records); ?> record(s)</div>
</div>

<div class="card">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-list me-2"></i>Records with Payment Status</div>
        <div class="actions-container">
            <a href="payment_history.php" class="btn-view-all"><i class="fas fa-history me-1"></i>Payment History</a>
        </div>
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
                        <th>Total Due</th>
                        <th>Total Paid</th>
                        <th>Balance</th>
                        <th>Last Payment</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($records)): ?>
                    <?php foreach ($records as $i => $r):
                        $st = strtolower($r['payment_status'] ?? 'unpaid');
                        if ($st==='paid'||$st==='confirmed'){ $badge='bg-success'; $lbl='Paid'; }
                        elseif($st==='partial'){ $badge='bg-warning'; $lbl='Partial'; }
                        else { $badge='bg-danger'; $lbl='Unpaid'; }
                        $canPay = !$r['is_locked'] && $st !== 'paid';
                    ?>
                    <tr>
                        <td class="text-muted small"><?php echo $i+1; ?></td>
                        <td><strong><?php echo htmlspecialchars($r['record_code'] ?? '—'); ?></strong></td>
                        <td><?php echo htmlspecialchars($r['deceased_name']); ?></td>
                        <td><?php echo htmlspecialchars($r['payer_name']); ?></td>
                        <td><?php echo htmlspecialchars($r['lot_number']); ?></td>
                        <td>₱<?php echo number_format($r['total_amount_to_pay'],2); ?></td>
                        <td class="text-success fw-semibold">₱<?php echo number_format($r['total_paid'],2); ?></td>
                        <td class="<?php echo $r['balance']>0?'text-danger fw-semibold':'text-success'; ?>">
                            ₱<?php echo number_format($r['balance'],2); ?>
                        </td>
                        <td class="small text-muted">
                            <?php echo !empty($r['last_paid']) ? date('M j, Y', strtotime($r['last_paid'])) : '—'; ?>
                        </td>
                        <td><span class="badge <?php echo $badge; ?> rounded-pill"><?php echo $lbl; ?></span></td>
                        <td>
                            <?php if ($canPay): ?>
                            <a href="add_payment.php?record_id=<?php echo $r['id']; ?>" class="btn btn-sm btn-success">
                                <i class="fas fa-plus me-1"></i>Pay
                            </a>
                            <?php else: ?>
                            <span class="badge bg-secondary"><i class="fas fa-lock me-1"></i>Locked</span>
                            <?php endif; ?>
                            <a href="view_record.php?id=<?php echo $r['id']; ?>" class="btn btn-sm btn-outline-primary ms-1">
                                <i class="fas fa-eye"></i>
                            </a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php else: ?>
                    <tr><td colspan="11" class="text-center py-5 text-muted">
                        <i class="fas fa-credit-card fa-3x mb-3 d-block"></i>No records found.
                    </td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include_once __DIR__ . '/templates/footer.php'; ?>