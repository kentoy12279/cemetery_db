<?php
/**
 * Admin - Edit Payment
 * Cemetery Records and Payment Management System
 * Enhanced with payment locking functionality
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Edit Payment';

$error = '';
$success = '';
$paymentId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

// Get payment details
$db->query("SELECT p.*, cr.deceased_name, cr.lot_number, cr.record_code, cr.payer_name as record_payer_name
            FROM payments p 
            JOIN cemetery_records cr ON p.record_id = cr.id 
            WHERE p.id = :id");
$db->bind(':id', $paymentId);
$payment = $db->single();

if (!$payment) {
    header('Location: payment_history.php');
    exit;
}

// Check if payment is locked
// Check if payment is Paid (server-side enforcement)
$isPaid = ($payment['payment_status'] === 'Paid');

// Get records for dropdown
$db->query("SELECT * FROM cemetery_records ORDER BY deceased_name ASC");
$records = $db->resultSet();

// Handle form submission only if not Paid
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$isPaid) {
    $recordId = (int)$_POST['record_id'];
    $amount = floatval($_POST['amount']);
    $datePaid = sanitize($_POST['date_paid'] ?? '');
    $coverageYear = (int)$_POST['coverage_year'];
    $paymentStatus = sanitize($_POST['payment_status'] ?? 'paid');
    $payerName = sanitize($_POST['payer_name'] ?? '');
    
    if (empty($recordId) || empty($amount) || empty($coverageYear)) {
        $error = 'Please fill in all required fields';
    } else {
        try {
            $db->beginTransaction();
            
            // Check if record exists
            $db->query("SELECT * FROM cemetery_records WHERE id = :id");
            $db->bind(':id', $recordId);
            $record = $db->single();
            
            if (!$record) {
                $db->rollback();
                $error = 'Record not found.';
            } else {
                // Calculate due date if date paid is provided
                $dueDate = !empty($datePaid) ? date('Y-m-d', strtotime($datePaid . ' + ' . PAYMENT_DUE_DAYS . ' days')) : $payment['due_date'];
                
                $db->query("UPDATE payments 
                            SET record_id = :record_id, amount = :amount, date_paid = :date_paid, 
                                coverage_year = :coverage_year, due_date = :due_date, 
                                payment_status = :payment_status,
                                payer_name = :payer_name
                            WHERE id = :id");
                
                $db->bind(':id', $paymentId);
                $db->bind(':record_id', $recordId);
                $db->bind(':amount', $amount);
                $db->bind(':date_paid', !empty($datePaid) ? $datePaid : null);
                $db->bind(':coverage_year', $coverageYear);
                $db->bind(':due_date', $dueDate);
                $db->bind(':payment_status', $paymentStatus);
                $db->bind(':payer_name', !empty($payerName) ? $payerName : $payment['payer_name']);
                
                $updateResult = $db->execute();
                
                if (!$updateResult) {
                    $db->rollback();
                    $error = 'Failed to update payment. Database Error: ' . $db->getLastError();
                } else {
                    // ============================================
                    // PAYMENT STATUS SYNCHRONIZATION
                    // Sync payment status between payments and records tables
                    // ============================================
                    
                    // Map payment status to record payment status
                    $recordPaymentStatus = 'Unpaid';
                    if ($paymentStatus === 'paid') {
                        $recordPaymentStatus = 'Paid';
                    } elseif ($paymentStatus === 'partial') {
                        $recordPaymentStatus = 'Partial';
                    } else {
                        $recordPaymentStatus = 'Unpaid';
                    }
                    
                    // Update payment_status in cemetery_records table for the same record
                    $db->query("UPDATE cemetery_records 
                                SET payment_status = :payment_status,
                                    last_payment_update = NOW()
                                WHERE id = :record_id");
                    $db->bind(':payment_status', $recordPaymentStatus);
                    $db->bind(':record_id', $recordId);
                    $db->execute();
                    
                    // Also update last_payment_date if date_paid is provided
                    if (!empty($datePaid)) {
                        $db->query("UPDATE cemetery_records 
                                    SET last_payment_date = :last_payment 
                                    WHERE id = :record_id");
                        $db->bind(':last_payment', $datePaid);
                        $db->bind(':record_id', $recordId);
                        $db->execute();
                    }
                    
                    // ============================================
                    // UPDATE TOTAL PAID AND BALANCE IN RECORDS TABLE
                    // Calculate new total_paid and balance after payment update
                    // ============================================
                    
                    // Get the record's total_amount_to_pay
                    $db->query("SELECT COALESCE(total_amount_to_pay, :default_fee) as total_amount_to_pay FROM cemetery_records WHERE id = :record_id");
                    $db->bind(':default_fee', $totalDueAmount);
                    $db->bind(':record_id', $recordId);
                    $recordAmount = $db->single();
                    $totalDueAmount = floatval($recordAmount['total_amount_to_pay'] ?? $totalDueAmount);
                    
                    // Get total paid from all payments for this record (including the updated payment)
                    // Include all payment statuses: paid, partial, confirmed
                    $db->query("SELECT COALESCE(SUM(amount), 0) as total_paid 
                                FROM payments 
                                WHERE record_id = :record_id 
                                AND payment_status IN ('paid', 'partial', 'confirmed')");
                    $db->bind(':record_id', $recordId);
                    $totalPaidResult = $db->single();
                    $newTotalPaid = floatval($totalPaidResult['total_paid'] ?? 0);
                    
                    // Calculate remaining balance
                    $newBalance = max(0, $totalDueAmount - $newTotalPaid);
                    
                    // Update total_paid and balance in cemetery_records table
                    $db->query("UPDATE cemetery_records 
                                SET total_paid = :total_paid,
                                    balance = :balance,
                                    last_payment_update = NOW()
                                WHERE id = :record_id");
                    $db->bind(':total_paid', $newTotalPaid);
                    $db->bind(':balance', $newBalance);
                    $db->bind(':record_id', $recordId);
                    $db->execute();
                    
                    // ============================================
                    // END TOTAL PAID AND BALANCE UPDATE
                    // ============================================
                    
                    // Auto-lock if paid
                    if ($paymentStatus === 'paid') {
                        autoLockPayment($paymentId, $_SESSION['user_id']);
                        $isLocked = true;
                    }
                    
                    logAudit($_SESSION['user_id'], 'edit_payment', "Edited payment ID: $paymentId - Status: $paymentStatus - Synced to records: $recordPaymentStatus");
                    
                    $db->commit();
                    
                    // Refresh payment data
                    $db->query("SELECT p.*, cr.deceased_name, cr.lot_number, cr.record_code, cr.payer_name as record_payer_name
                                FROM payments p 
                                JOIN cemetery_records cr ON p.record_id = cr.id 
                                WHERE p.id = :id");
                    $db->bind(':id', $paymentId);
                    $payment = $db->single();
                    
                    // Redirect to payment_history with success message
                    header('Location: payment_history.php?status=updated');
                    exit;
                }
            }
        } catch (Exception $e) {
            $db->rollback();
            $error = 'Failed to update payment. Please try again.';
            error_log('Edit payment error: ' . $e->getMessage());
        }
    }
}
?>

<?php include_once __DIR__ . '/../templates/header.php'; ?>

<div class="page-header-detail">
    <div>
        <h4>Edit Payment</h4>
        <p class="text-muted mb-0">OR Number: <?php echo htmlspecialchars($payment['or_number']); ?></p>
    </div>
    <div>
        <a href="payment_history.php" class="btn btn-secondary">
            <i class="bi bi-arrow-left me-2"></i>Back to History
        </a>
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

<div class="card">
    <div class="card-body">
        <?php if ($isPaid): ?>
        <div class="alert alert-warning">
            <i class="bi bi-lock-fill me-2"></i>
            <strong>This payment record is fully paid and cannot be modified or updated.</strong>
        </div>
        <?php else: ?>
        <form method="POST" action="">
            <div class="row">
                <div class="col-md-12 mb-3">
                    <label for="record_id" class="form-label">Select Record *</label>
                    <select class="form-select" id="record_id" name="record_id" required>
                        <option value="">-- Select Cemetery Record --</option>
                        <?php foreach ($records as $record): ?>
                        <option value="<?php echo $record['id']; ?>" <?php echo ($payment['record_id'] == $record['id']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($record['record_code'] . ' - ' . $record['deceased_name'] . ' (Lot: ' . $record['lot_number'] . ')'); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="col-md-6 mb-3">
                    <label for="amount" class="form-label">Amount *</label>
                    <div class="input-group">
                        <span class="input-group-text">₱</span>
                        <input type="number" class="form-control" id="amount" name="amount" step="0.01" min="0" value="<?php echo $payment['amount']; ?>" required>
                    </div>
                </div>
                
                <div class="col-md-6 mb-3">
                    <label for="date_paid" class="form-label">Date Paid</label>
                    <input type="date" class="form-control" id="date_paid" name="date_paid" value="<?php echo $payment['date_paid']; ?>">
                </div>
                
                <div class="col-md-6 mb-3">
                    <label for="coverage_year" class="form-label">Coverage Year *</label>
                    <input type="number" class="form-control" id="coverage_year" name="coverage_year" min="2000" max="2100" value="<?php echo $payment['coverage_year']; ?>" required>
                </div>
                
                <div class="col-md-6 mb-3">
                    <label for="payment_status" class="form-label">Payment Status</label>
                    <select class="form-select" id="payment_status" name="payment_status">
                        <option value="paid" <?php echo ($payment['payment_status'] == 'paid') ? 'selected' : ''; ?>>Paid</option>
                        <option value="partial" <?php echo ($payment['payment_status'] == 'partial') ? 'selected' : ''; ?>>Partial</option>
                        <option value="unpaid" <?php echo ($payment['payment_status'] == 'unpaid') ? 'selected' : ''; ?>>Unpaid</option>
                    </select>
                    <small class="text-muted">Note: Status is automatically calculated based on payment amount</small>
                </div>
            </div>
            
            <div class="alert alert-info">
                <i class="bi bi-info-circle me-2"></i>
                Payment status will be auto-calculated based on total paid vs total due amount.
            </div>
            
            <div class="d-flex justify-content-end gap-2">
                <button type="submit" class="btn btn-primary"><i class="bi bi-save me-2"></i>Update Payment</button>
                <a href="payment_history.php" class="btn btn-secondary">
                    <i class="bi bi-arrow-left me-2"></i>Cancel
                </a>
            </div>
        </form>
        <?php endif; ?>
    </div>
</div>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>

