<?php
/**
 * Admin - Unlock Payment
 * Cemetery Records and Payment Management System
 * Allows admin to unlock locked payments
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Unlock Payment';

$error = '';
$success = '';
$paymentId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

// Get payment details if ID provided
$payment = null;
if ($paymentId > 0) {
    $db->query("SELECT p.*, cr.deceased_name, cr.lot_number, cr.record_code, cr.payer_name as record_payer_name,
                u.email as locked_by_email
                FROM payments p 
                JOIN cemetery_records cr ON p.record_id = cr.id
                LEFT JOIN users u ON p.locked_by = u.id
                WHERE p.id = :id");
    $db->bind(':id', $paymentId);
    $payment = $db->single();
}

// Handle unlock request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['unlock_payment']) && $payment) {
    $paymentId = (int)$_POST['payment_id'];
    
    try {
        // Check if payment is actually locked
        if (!isPaymentLocked($paymentId)) {
            $error = 'Payment is not locked.';
        } else {
            unlockPayment($paymentId, $_SESSION['user_id']);
            $success = 'Payment unlocked successfully!';
            
            // Refresh payment data
            $db->query("SELECT p.*, cr.deceased_name, cr.lot_number, cr.record_code, cr.payer_name as record_payer_name,
                        u.email as locked_by_email
                        FROM payments p 
                        JOIN cemetery_records cr ON p.record_id = cr.id
                        LEFT JOIN users u ON p.locked_by = u.id
                        WHERE p.id = :id");
            $db->bind(':id', $paymentId);
            $payment = $db->single();
        }
    } catch (Exception $e) {
        $error = 'Failed to unlock payment: ' . $e->getMessage();
    }
}

// Get all locked payments
$db->query("SELECT p.*, cr.deceased_name, cr.lot_number, cr.record_code, cr.payer_name as record_payer_name,
            u.email as locked_by_email
            FROM payments p 
            JOIN cemetery_records cr ON p.record_id = cr.id
            LEFT JOIN users u ON p.locked_by = u.id
            WHERE p.is_locked = 1
            ORDER BY p.locked_at DESC");
$lockedPayments = $db->resultSet();

// Get stats
$db->query("SELECT 
    COUNT(*) as total_payments,
    SUM(CASE WHEN is_locked = 1 THEN 1 ELSE 0 END) as locked_count
    FROM payments");
$stats = $db->single();
?>

<?php include_once __DIR__ . '/../templates/header.php'; ?>

<!-- Page Header - Compact -->
<div class="page-header-compact">
    <div>
        <h4 class="page-header-title">Unlock Payment</h4>
        <p class="text-muted mb-0">Manage locked payment records</p>
    </div>
    <div class="d-flex gap-2">
        <span class="badge bg-primary"><?php echo $stats['total_payments'] ?? 0; ?> Total</span>
        <span class="badge bg-danger"><?php echo $stats['locked_count'] ?? 0; ?> Locked</span>
    </div>
</div>

<?php if (!empty($error)): ?>
<div class="alert alert-danger alert-dismissible fade show" role="alert">
    <i class="bi bi-exclamation-circle me-2"></i><?php echo $error; ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<?php if (!empty($success)): ?>
<div class="alert alert-success alert-dismissible fade show" role="alert">
    <i class="bi bi-check-circle me-2"></i><?php echo $success; ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<?php if ($payment && isPaymentLocked($paymentId)): ?>
<!-- Payment Details Card -->
<div class="card mb-4">
    <div class="card-header bg-danger text-white">
        <h5 class="mb-0"><i class="bi bi-lock me-2"></i>Locked Payment Details</h5>
    </div>
    <div class="card-body">
        <div class="row">
            <div class="col-md-6">
                <div class="mb-3">
                    <label class="text-muted small">OR Number</label>
                    <p class="mb-0 fw-bold"><?php echo htmlspecialchars($payment['or_number']); ?></p>
                </div>
            </div>
            <div class="col-md-6">
                <div class="mb-3">
                    <label class="text-muted small">Record Code</label>
                    <p class="mb-0 fw-bold"><?php echo htmlspecialchars($payment['record_code']); ?></p>
                </div>
            </div>
            <div class="col-md-6">
                <div class="mb-3">
                    <label class="text-muted small">Deceased Name</label>
                    <p class="mb-0"><?php echo htmlspecialchars($payment['deceased_name']); ?></p>
                </div>
            </div>
            <div class="col-md-6">
                <div class="mb-3">
                    <label class="text-muted small">Payer Name</label>
                    <p class="mb-0"><?php echo htmlspecialchars($payment['payer_name'] ?? $payment['record_payer_name'] ?? 'N/A'); ?></p>
                </div>
            </div>
            <div class="col-md-6">
                <div class="mb-3">
                    <label class="text-muted small">Amount</label>
                    <p class="mb-0"><?php echo formatCurrency($payment['amount']); ?></p>
                </div>
            </div>
            <div class="col-md-6">
                <div class="mb-3">
                    <label class="text-muted small">Payment Status</label>
                    <p class="mb-0">
                        <?php
                        $statusClass = [
                            'pending' => 'warning',
                            'confirmed' => 'success',
                            'overdue' => 'danger',
                            'cancelled' => 'secondary'
                        ];
                        ?>
                        <span class="badge bg-<?php echo $statusClass[$payment['payment_status']] ?? 'secondary'; ?>">
                            <?php echo ucfirst($payment['payment_status']); ?>
                        </span>
                    </p>
                </div>
            </div>
            <div class="col-md-6">
                <div class="mb-3">
                    <label class="text-muted small">Locked By</label>
                    <p class="mb-0"><?php echo htmlspecialchars($payment['locked_by_email'] ?? 'System'); ?></p>
                </div>
            </div>
            <div class="col-md-6">
                <div class="mb-3">
                    <label class="text-muted small">Locked At</label>
                    <p class="mb-0"><?php echo formatDateTime($payment['locked_at']); ?></p>
                </div>
            </div>
            <div class="col-12">
                <div class="mb-3">
                    <label class="text-muted small">Lock Reason</label>
                    <p class="mb-0"><?php echo htmlspecialchars($payment['lock_reason'] ?? 'No reason provided'); ?></p>
                </div>
            </div>
        </div>
        
        <!-- Confirmation Dialog -->
        <div class="alert alert-warning mt-3">
            <i class="bi bi-exclamation-triangle me-2"></i>
            <strong>Warning:</strong> You are about to unlock this payment record. Unlocked payments can be edited or deleted.
        </div>
        
        <form method="POST" action="" class="mt-3">
            <input type="hidden" name="payment_id" value="<?php echo $paymentId; ?>">
            <div class="d-flex gap-2">
                <button type="submit" name="unlock_payment" class="btn btn-danger" 
                        onclick="return confirm('Are you sure you want to unlock this payment record?\n\nThis action cannot be undone.');">
                    <i class="bi bi-unlock me-2"></i>Unlock Payment
                </button>
                <a href="unlock_payment.php" class="btn btn-secondary">
                    <i class="bi bi-arrow-left me-2"></i>Back to List
                </a>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- Locked Payments Table -->
<div class="card">
    <div class="card-header">
        <h5 class="mb-0">
            <i class="bi bi-lock me-2"></i>Locked Payments
            <span class="badge bg-danger ms-2"><?php echo count($lockedPayments); ?></span>
        </h5>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="table-light">
                    <tr>
                        <th>OR Number</th>
                        <th>Record Code</th>
                        <th>Deceased Name</th>
                        <th>Payer</th>
                        <th>Amount</th>
                        <th>Status</th>
                        <th>Locked By</th>
                        <th>Locked At</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($lockedPayments)): ?>
                    <?php foreach ($lockedPayments as $locked): ?>
                    <tr>
                        <td><strong><?php echo htmlspecialchars($locked['or_number']); ?></strong></td>
                        <td><?php echo htmlspecialchars($locked['record_code']); ?></td>
                        <td><?php echo htmlspecialchars($locked['deceased_name']); ?></td>
                        <td><?php echo htmlspecialchars($locked['payer_name'] ?? $locked['record_payer_name'] ?? '-'); ?></td>
                        <td><?php echo formatCurrency($locked['amount']); ?></td>
                        <td>
                            <span class="badge bg-<?php echo $statusClass[$locked['payment_status']] ?? 'secondary'; ?>">
                                <?php echo ucfirst($locked['payment_status']); ?>
                            </span>
                        </td>
                        <td><?php echo htmlspecialchars($locked['locked_by_email'] ?? 'System'); ?></td>
                        <td><?php echo formatDateTime($locked['locked_at']); ?></td>
                        <td>
                            <a href="unlock_payment.php?id=<?php echo $locked['id']; ?>" class="btn btn-danger btn-sm" title="Unlock">
                                <i class="bi bi-unlock"></i> Unlock
                            </a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php else: ?>
                    <tr>
                        <td colspan="9" class="text-center text-muted py-4">
                            <i class="bi bi-unlock fs-1 d-block mb-2"></i>
                            No locked payments found
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="alert alert-info mt-4">
    <i class="bi bi-info-circle me-2"></i>
    <strong>How payments get locked:</strong> Payments are automatically locked when marked as "Confirmed" (Fully Paid). 
    Locked payments cannot be edited or deleted. Administrators can unlock payments using this page.
</div>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>

