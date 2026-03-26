<?php
/**
 * Staff - Records Management
 * View and search cemetery records (no delete)
 */
require_once __DIR__ . '/templates/auth_guard.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

$pageTitle = 'Cemetery Records';

$defaultFee  = defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500;
$search      = sanitize($_GET['search']  ?? '');
$statusFilter= sanitize($_GET['status']  ?? '');
$successMsg  = '';

if (isset($_GET['success']) && $_GET['success'] == 1) $successMsg = 'Record added successfully!';

// Fetch all records with payment summary
$db->query("SELECT cr.*,
    COALESCE(cr.total_amount_to_pay, $defaultFee) as total_amount_to_pay,
    COALESCE(ps.total_paid, 0)   as total_paid,
    GREATEST(COALESCE(cr.total_amount_to_pay, $defaultFee) - COALESCE(ps.total_paid,0), 0) as balance,
    COALESCE(cr.payment_status,'Unpaid') as payment_status,
    ps.latest_or
    FROM cemetery_records cr
    LEFT JOIN (
        SELECT record_id, SUM(amount) as total_paid, MAX(or_number) as latest_or
        FROM payments WHERE payment_status IN ('paid','partial','confirmed')
        GROUP BY record_id
    ) ps ON cr.id = ps.record_id
    ORDER BY cr.created_at DESC");
$records = $db->resultSet();

// Search filter
if (!empty($search)) {
    $records = array_values(array_filter($records, function($r) use ($search) {
        $q = strtolower($search);
        return str_contains(strtolower($r['record_code'] ?? ''), $q)
            || str_contains(strtolower($r['deceased_name'] ?? ''), $q)
            || str_contains(strtolower($r['payer_name'] ?? ''), $q)
            || str_contains(strtolower($r['lot_number'] ?? ''), $q)
            || str_contains(strtolower($r['payer_contact'] ?? ''), $q);
    }));
}

// Status filter
if (!empty($statusFilter)) {
    $records = array_values(array_filter($records, function($r) use ($statusFilter) {
        return strtolower($r['payment_status'] ?? 'unpaid') === strtolower($statusFilter);
    }));
}

include_once __DIR__ . '/templates/header.php';
?>

<!-- PAGE HEADER -->
<div class="page-header-compact mb-3">
    <div>
        <h4 class="page-header-title"><i class="fas fa-folder-open me-2"></i>Cemetery Records</h4>
        <p class="page-header-subtitle mb-0"><?php echo count($records); ?> record(s) found</p>
    </div>
    <a href="add_record.php" class="btn btn-primary btn-sm">
        <i class="fas fa-plus me-1"></i>Add New Record
    </a>
</div>

<?php if ($successMsg): ?>
<div class="alert alert-success alert-dismissible fade show" role="alert">
    <i class="fas fa-check-circle me-2"></i><?php echo $successMsg; ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<!-- CONTROLS BAR -->
<div class="controls-bar mb-3">
    <form method="GET" action="" class="d-flex align-items-center gap-2 flex-wrap flex-grow-1">
        <div class="input-group" style="max-width:280px;">
            <span class="input-group-text bg-white"><i class="fas fa-search text-muted"></i></span>
            <input type="text" name="search" class="form-control" placeholder="Search name, lot, contact…"
                   value="<?php echo htmlspecialchars($search); ?>">
        </div>
        <select name="status" class="form-select" style="max-width:160px;">
            <option value="">All Statuses</option>
            <option value="Paid"    <?php echo $statusFilter==='Paid'    ?'selected':''; ?>>Paid</option>
            <option value="Partial" <?php echo $statusFilter==='Partial' ?'selected':''; ?>>Partial</option>
            <option value="Unpaid"  <?php echo $statusFilter==='Unpaid'  ?'selected':''; ?>>Unpaid</option>
        </select>
        <button type="submit" class="btn btn-primary btn-sm">
            <i class="fas fa-filter me-1"></i>Filter
        </button>
        <?php if ($search || $statusFilter): ?>
        <a href="records.php" class="btn btn-outline-secondary btn-sm">
            <i class="fas fa-times me-1"></i>Clear
        </a>
        <?php endif; ?>
    </form>
</div>

<!-- RECORDS TABLE -->
<div class="card">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-list me-2"></i>All Records</div>
        <div class="actions-container">
            <span class="badge bg-secondary"><?php echo count($records); ?> total</span>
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
                        <th>Lot / Block</th>
                        <th>Payer Name</th>
                        <th>Contact</th>
                        <th>Burial Date</th>
                        <th>Total Due</th>
                        <th>Total Paid</th>
                        <th>Balance</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($records)): ?>
                    <?php foreach ($records as $i => $r):
                        $st = strtolower($r['payment_status'] ?? 'unpaid');
                        if ($st === 'paid' || $st === 'confirmed') { $badge = 'bg-success'; $label = 'Paid'; }
                        elseif ($st === 'partial') { $badge = 'bg-warning'; $label = 'Partial'; }
                        else { $badge = 'bg-danger'; $label = 'Unpaid'; }
                    ?>
                    <tr>
                        <td class="text-muted small"><?php echo $i+1; ?></td>
                        <td><strong><?php echo htmlspecialchars($r['record_code'] ?? '—'); ?></strong></td>
                        <td><?php echo htmlspecialchars($r['deceased_name']); ?></td>
                        <td>
                            <?php echo htmlspecialchars($r['lot_number']); ?>
                            <?php if (!empty($r['block_number'])): ?> / <?php echo htmlspecialchars($r['block_number']); ?><?php endif; ?>
                        </td>
                        <td><?php echo htmlspecialchars($r['payer_name']); ?></td>
                        <td><?php echo htmlspecialchars($r['payer_contact'] ?? '—'); ?></td>
                        <td><?php echo !empty($r['date_of_burial']) ? date('M j, Y', strtotime($r['date_of_burial'])) : '—'; ?></td>
                        <td>₱<?php echo number_format($r['total_amount_to_pay'],2); ?></td>
                        <td class="text-success fw-semibold">₱<?php echo number_format($r['total_paid'],2); ?></td>
                        <td class="<?php echo $r['balance'] > 0 ? 'text-danger fw-semibold' : 'text-success'; ?>">
                            ₱<?php echo number_format($r['balance'],2); ?>
                        </td>
                        <td><span class="badge <?php echo $badge; ?> rounded-pill"><?php echo $label; ?></span></td>
                        <td>
                            <a href="view_record.php?id=<?php echo $r['id']; ?>" class="btn btn-sm btn-outline-primary" title="View Details">
                                <i class="fas fa-eye me-1"></i>View
                            </a>
                            <?php if (!$r['is_locked'] && $st !== 'paid'): ?>
                            <a href="add_payment.php?record_id=<?php echo $r['id']; ?>" class="btn btn-sm btn-success" title="Add Payment">
                                <i class="fas fa-plus me-1"></i>Pay
                            </a>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php else: ?>
                    <tr>
                        <td colspan="12" class="text-center py-5">
                            <i class="fas fa-folder-open fa-3x text-muted mb-3 d-block"></i>
                            <strong>No records found</strong>
                            <p class="text-muted small mt-1">
                                <?php echo $search || $statusFilter ? 'Try adjusting your filters.' : 'Start by adding a new record.'; ?>
                            </p>
                            <a href="add_record.php" class="btn btn-primary btn-sm">
                                <i class="fas fa-plus me-1"></i>Add Record
                            </a>
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include_once __DIR__ . '/templates/footer.php'; ?>