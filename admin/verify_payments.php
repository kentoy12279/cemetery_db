<?php
/**
 * Admin - Verify Payments
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Verify Payments';
$pageDescription = '';

$error = '';
$success = '';

// Handle payment verification
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['verify_payment'])) {
    $paymentId = (int)$_POST['payment_id'];
    
    try {
        $db->beginTransaction();
        
        // Get payment details
        $db->query("SELECT * FROM payments WHERE id = :id");
        $db->bind(':id', $paymentId);
        $payment = $db->single();
        
        if ($payment && in_array($payment['payment_status'], ['unpaid', 'partial', 'paid'])) {
            $newStatus = 'confirmed';
            
            // Update payment status
            $db->query("UPDATE payments SET payment_status = :new_status, verified_by = :verified_by, verified_at = NOW() WHERE id = :id");
            $db->bind(':new_status', $newStatus);
            $db->bind(':verified_by', $_SESSION['user_id']);
            $db->bind(':id', $paymentId);
            $db->execute();
            
            // Lock the payment record
            autoLockPayment($paymentId, $_SESSION['user_id'], "Auto-locked: Payment verified ($newStatus)");
            
            // Lock the cemetery record if fully paid
            if ($newStatus === 'confirmed' || $newStatus === 'paid') {
                $db->query("UPDATE cemetery_records SET is_locked = 1, locked_at = NOW(), locked_by = :locked_by WHERE id = :record_id");
                $db->bind(':locked_by', $_SESSION['user_id']);
                $db->bind(':record_id', $payment['record_id']);
                $db->execute();
            }
            
            logAudit($_SESSION['user_id'], 'verify_payment', "Verified payment ID: $paymentId (status: {$payment['payment_status']} → $newStatus), OR#: {$payment['or_number']}");
            
            $db->commit();
            $success = "Staff payment verified and confirmed successfully! Locked for record: {$payment['deceased_name']} (Lot: {$payment['lot_number']})";
            
            // Redirect to prevent resubmission and show success
            header('Location: verify_payments.php?status=verified');
            exit;
        } else {
            $db->rollback();
            $error = 'Payment not found or already verified';
        }
    } catch (Exception $e) {
        $db->rollback();
        $error = 'Failed to verify payment';
        error_log('Verify payment error: ' . $e->getMessage());
    }
}

// Handle filter parameter
$filter = $_GET['filter'] ?? '';

if ($filter === 'due_this_month') {
    // Get due this month payments
    $db->query("SELECT p.*, cr.deceased_name, cr.lot_number, cr.record_code 
                FROM payments p 
                JOIN cemetery_records cr ON p.record_id = cr.id 
                JOIN users u ON p.created_by = u.id
                WHERE u.role = 'staff' 
                AND p.payment_status IN ('unpaid', 'partial', 'paid') 
                AND p.verified_by IS NULL
                AND MONTH(p.due_date) = MONTH(CURDATE()) 
                AND YEAR(p.due_date) = YEAR(CURDATE())
                ORDER BY p.due_date ASC");
    $pendingPayments = $db->resultSet();
    $pageTitle = 'Due This Month Payments';
} else {
    // Get pending payments
    $pendingPayments = getPendingPayments();
}
?>

<?php include_once __DIR__ . '/../templates/header.php'; ?>

<!-- Page Header - Compact -->
<div class="page-header-compact">
    <div>
        <h4 class="page-header-title">Verify Payments</h4>
    </div>
    <span class="badge bg-primary"><?php echo count($pendingPayments); ?> pending</span>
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

<div class="card">
    <div class="card-header">
        <h5 class="mb-0">Pending Payments (<?php echo count($pendingPayments); ?>)</h5>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="table-light">
                    <tr>
                        <th>OR Number</th>
                        <th>Deceased Name</th>
                        <th>Lot Number</th>
                        <th>Amount</th>
                        <th>Date Paid</th>
                        <th>Coverage Year</th>
                        <th>Due Date</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($pendingPayments)): ?>
                    <?php foreach ($pendingPayments as $payment): ?>
                    <tr>
                        <td><strong><?php echo htmlspecialchars($payment['or_number']); ?></strong></td>
                        <td><?php echo htmlspecialchars($payment['deceased_name']); ?></td>
                        <td><?php echo htmlspecialchars($payment['lot_number']); ?></td>
                        <td><?php echo formatCurrency($payment['amount']); ?></td>
                        <td><?php echo formatDate($payment['date_paid']); ?></td>
                        <td><?php echo $payment['coverage_year']; ?></td>
                        <td><?php echo formatDate($payment['due_date']); ?></td>
                        <td>
                            <form method="POST" class="d-inline">
                                <input type="hidden" name="payment_id" value="<?php echo $payment['id']; ?>">
                                <button type="submit" name="verify_payment" class="btn btn-success btn-sm confirm-approve">
                                    <i class="bi bi-check-circle me-1"></i>Verify
                                </button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php else: ?>
                    <tr>
                        <td colspan="8" class="text-center text-muted py-4">
                            No pending payments to verify
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>

