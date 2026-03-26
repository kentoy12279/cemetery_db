<?php
/**
 * Staff - Verify Payments
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireStaff();

$pageTitle = 'Verify Payments';
$pageDescription = '';

// Default total due amount
$totalDueAmount = defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500.00;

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
        
        if ($payment && $payment['payment_status'] === 'pending') {
            // Get the record's total_amount_to_pay
            $db->query("SELECT COALESCE(total_amount_to_pay, :default_fee) as total_amount_to_pay FROM cemetery_records WHERE id = :record_id");
            $db->bind(':default_fee', $totalDueAmount);
            $db->bind(':record_id', $payment['record_id']);
            $recordResult = $db->single();
            $recordTotalAmount = floatval($recordResult['total_amount_to_pay'] ?? $totalDueAmount);
            
            // Calculate total paid - use MAX because payments.amount stores CUMULATIVE totals
            // We only look at 'paid' and 'partial' status (not 'confirmed')
            $db->query("SELECT COALESCE(MAX(amount), 0) as total_paid 
                        FROM payments 
                        WHERE record_id = :record_id 
                        AND payment_status IN ('paid', 'partial')");
            $db->bind(':record_id', $payment['record_id']);
            $result = $db->single();
            $currentTotalPaid = floatval($result['total_paid'] ?? 0);
            
            // Add the verified payment amount
            $newTotalPaid = $currentTotalPaid + floatval($payment['amount']);
            
            // Calculate remaining balance
            $remainingBalance = max(0, $recordTotalAmount - $newTotalPaid);
            
            // Determine payment status
            $recordPaymentStatus = 'Unpaid';
            if ($newTotalPaid >= $recordTotalAmount) {
                $recordPaymentStatus = 'Paid';
            } elseif ($newTotalPaid > 0) {
                $recordPaymentStatus = 'Partial';
            }
            
            // Update payment status to confirmed
            $db->query("UPDATE payments SET payment_status = 'confirmed', verified_by = :verified_by, verified_at = NOW() WHERE id = :id");
            $db->bind(':verified_by', $_SESSION['user_id']);
            $db->bind(':id', $paymentId);
            $db->execute();
            
            // Update payment balance
            $db->query("UPDATE payments SET balance = :balance WHERE id = :id");
            $db->bind(':balance', $remainingBalance);
            $db->bind(':id', $paymentId);
            $db->execute();
            
            // Update cemetery_records with total_paid, balance, and payment_status
            $db->query("UPDATE cemetery_records 
                        SET total_paid = :total_paid,
                            balance = :balance,
                            payment_status = :payment_status,
                            last_payment_date = :last_payment_date,
                            last_payment_update = NOW()
                        WHERE id = :record_id");
            $db->bind(':total_paid', $newTotalPaid);
            $db->bind(':balance', $remainingBalance);
            $db->bind(':payment_status', $recordPaymentStatus);
            $db->bind(':last_payment_date', $payment['date_paid']);
            $db->bind(':record_id', $payment['record_id']);
            $db->execute();
            
            // Lock the payment record if fully paid
            if ($newTotalPaid >= $recordTotalAmount) {
                autoLockPayment($paymentId, $_SESSION['user_id'], 'Auto-locked: Payment verified and fully paid');
                
                // Lock the cemetery record
                $db->query("UPDATE cemetery_records SET is_locked = 1, locked_at = NOW(), locked_by = :locked_by, lock_reason = 'Payment fully paid - auto-locked' WHERE id = :record_id");
                $db->bind(':locked_by', $_SESSION['user_id']);
                $db->bind(':record_id', $payment['record_id']);
                $db->execute();
            }
            
            logAudit($_SESSION['user_id'], 'verify_payment', "Verified payment ID: $paymentId, OR#: {$payment['or_number']} - Amount: {$payment['amount']} - Total Paid: $newTotalPaid - Balance: $remainingBalance - Status: $recordPaymentStatus");
            
            $db->commit();
            $success = 'Payment verified successfully!';
            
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

// Get pending payments
$pendingPayments = getPendingPayments();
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

