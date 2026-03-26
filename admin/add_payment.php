<?php


require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Add Payment';
$pageDescription = 'Add new payment for existing clients';

$error = '';
$success = '';


$recordIdParam = isset($_GET['record_id']) ? (int)$_GET['record_id'] : 0;

// Default total due amount
$totalDueAmount = defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500.00;


$recordId = isset($_GET['record_id']) ? (int)$_GET['record_id'] : 0;

if ($recordId <= 0) {
    // No record_id provided - redirect with error
    header('Location: records.php?error=no_record_id');
    exit;
}

// Fetch the SINGLE record with payment summary
$db->query("SELECT 
                cr.id,
                cr.record_code,
                cr.deceased_name,
                cr.lot_number,
                cr.payer_name,
                cr.is_locked,
                COALESCE(cr.total_amount_to_pay, {$totalDueAmount}) as total_amount_to_pay,
                COALESCE(payment_stats.total_paid, 0) as total_paid,
                GREATEST(COALESCE(cr.total_amount_to_pay, {$totalDueAmount}) - COALESCE(payment_stats.total_paid, 0), 0) as balance,
                COALESCE(payment_stats.latest_payment_date, 'None') as latest_payment_date
            FROM cemetery_records cr
            LEFT JOIN (
                SELECT 
                    p.record_id,
                    SUM(CASE WHEN p.payment_status IN ('paid', 'partial', 'confirmed') THEN p.amount ELSE 0 END) as total_paid,
                    MAX(p.date_paid) as latest_payment_date
                FROM payments p
                WHERE p.payment_status IN ('paid', 'partial', 'confirmed')
                GROUP BY p.record_id
            ) payment_stats ON cr.id = payment_stats.record_id
            WHERE cr.id = :record_id");
$db->bind(':record_id', $recordId);
$record = $db->single();

if (!$record) {
    header('Location: records.php?error=record_not_found');
    exit;
}

// Check if record is Paid (server-side enforcement)
$isPaidRecord = (floatval($record['balance']) <= 0);

// Check if record is locked
if ($record['is_locked'] || $isPaidRecord) {
    header('Location: payment_history.php?error=' . ($isPaidRecord ? 'paid_locked' : 'record_locked') . '&id=' . $recordId);
    exit;
}

// Set for form hidden input and calculations
$selectedRecordId = $recordId;
$totalDueAmount = floatval($record['total_amount_to_pay'] ?? $totalDueAmount);


$selectedRecordId = '';

// If record_id is provided in URL, validate and set it
if ($recordIdParam > 0) {
    // Check if record exists
    $db->query("SELECT id FROM cemetery_records WHERE id = :id");
    $db->bind(':id', $recordIdParam);
    $recordExists = $db->single();
    
    if (!$recordExists) {
        header('Location: records.php?error=not_found');
        exit;
    }
    
    // Set selectedRecordId when record_id is provided
    $selectedRecordId = $recordIdParam;
    
    // Check if record is locked
    $db->query("SELECT is_locked FROM cemetery_records WHERE id = :id");
    $db->bind(':id', $recordIdParam);
    $recordLockStatus = $db->single();
    
    if ($recordLockStatus && $recordLockStatus['is_locked']) {
        // Record is locked - redirect with error
        header('Location: payment_history.php?error=record_locked');
        exit;
    }
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $recordId = (int)$_POST['record_id'];
    $amount = floatval($_POST['amount']);
    $datePaid = sanitize($_POST['date_paid'] ?? '');
    $orNumber = sanitize($_POST['or_number'] ?? '');
    $coverageYear = (int)$_POST['coverage_year'];
    $paymentStatus = sanitize($_POST['payment_status'] ?? 'paid');
    $remarks = sanitize($_POST['remarks'] ?? '');
    
    
    // Get the record's total_amount_to_pay for accurate calculation
    $db->query("SELECT COALESCE(total_amount_to_pay, :default_fee) as total_amount_to_pay FROM cemetery_records WHERE id = :record_id");
    $db->bind(':default_fee', $totalDueAmount);
    $db->bind(':record_id', $recordId);
    $recordAmount = $db->single();
    $totalDueAmount = floatval($recordAmount['total_amount_to_pay'] ?? $totalDueAmount);

    // Get current total paid for this record (include all existing payments)
    // Note: Include 'confirmed', 'paid', AND 'partial' status - they all represent payments made
    $db->query("SELECT COALESCE(SUM(amount), 0) as total_paid 
                FROM payments 
                WHERE record_id = :record_id 
                AND payment_status IN ('confirmed', 'paid', 'partial')");
    $db->bind(':record_id', $recordId);
    $prevPayment = $db->single();
    $previousTotalPaid = floatval($prevPayment['total_paid'] ?? 0);

    // Calculate remaining balance
    $remainingBalance = max(0, $totalDueAmount - $previousTotalPaid);

    // Check if record is already Paid
    if ($previousTotalPaid >= $totalDueAmount) {
        $error = 'This payment record is fully paid and cannot be modified or updated.';
    } // Check if new payment amount exceeds remaining balance
    elseif ($amount > $remainingBalance) {
        $error = 'Payment exceeds remaining balance.';
    }
    
    // Validation
    if (empty($recordId)) {
        $error = 'Please select a client/record.';
    } elseif (empty($amount) || $amount <= 0) {
        $error = 'Please enter a valid payment amount.';
    } elseif (empty($datePaid)) {
        $error = 'Please enter the payment date.';
    } elseif (empty($coverageYear)) {
        $error = 'Please enter the coverage year.';
    } else {
        try {
            $db->beginTransaction();
            
            // Check if record exists and is not locked
            $db->query("SELECT * FROM cemetery_records WHERE id = :id");
            $db->bind(':id', $recordId);
            $record = $db->single();
            
            if (!$record) {
                $db->rollback();
                $error = 'Record not found.';
            } elseif ($record['is_locked']) {
                $db->rollback();
                $error = 'This record is locked. Please contact administrator to unlock it first.';
            } else {
                // Generate OR Number if not provided
                if (empty($orNumber)) {
                    try {
                        $orNumber = generateORNumber();
                    } catch (Exception $e) {
                        $db->rollback();
                        $error = 'Failed to generate OR number: ' . $e->getMessage();
                    }
                }
                
                if (empty($error)) {
                    // Calculate due date (1 year from payment date)
                    $dueDate = date('Y-m-d', strtotime($datePaid . ' + 1 year'));
                    
                   
                    
                    // For INSERT: new total is previous total + new payment amount
                    $newTotalPaid = $previousTotalPaid + $amount;
                    
                    // Recalculate remaining balance AFTER determining newTotalPaid
                    $remainingBalance = max(0, $totalDueAmount - $newTotalPaid);
                    
                    // Auto-determine payment status based on amount
                    // If Total Paid = 0 → Unpaid
                    // If Total Paid < Total Due → Partial
                    // If Total Paid ≥ Total Due → Paid
                    $autoStatus = 'unpaid';
                    if ($newTotalPaid >= $totalDueAmount) {
                        $autoStatus = 'paid';
                    } elseif ($newTotalPaid > 0) {
                        $autoStatus = 'partial';
                    }
                    
                    // Use the auto-calculated status if "Auto" is selected or override based on amount
                    if ($paymentStatus === 'auto' || $paymentStatus === 'paid') {
                        $paymentStatus = $autoStatus;
                    }
                    
                    // Insert payment with balance calculated
                    $db->query("INSERT INTO payments 
                                (record_id, or_number, amount, balance, date_paid, coverage_year, due_date, payment_status, remarks, created_by, updated_at) 
                                VALUES (:record_id, :or_number, :amount, :balance, :date_paid, :coverage_year, :due_date, :payment_status, :remarks, :created_by, NOW())");
                    
                    $db->bind(':record_id', $recordId);
                    $db->bind(':or_number', $orNumber);
                    $db->bind(':amount', $amount);
                    $db->bind(':balance', $remainingBalance);
                    $db->bind(':date_paid', $datePaid);
                    $db->bind(':coverage_year', $coverageYear);
                    $db->bind(':due_date', $dueDate);
                    $db->bind(':payment_status', $paymentStatus);
                    $db->bind(':remarks', $remarks);
                    $db->bind(':created_by', $_SESSION['user_id']);
                    
                    $insertResult = $db->execute();
                    
                    if (!$insertResult) {
                        $db->rollback();
                        $dbError = $db->getLastError();
                        $error = 'Failed to add payment. Database Error: ' . ($dbError ?: 'Unknown error');
                        error_log('Add payment insert error: ' . ($dbError ?: 'Unknown'));
                    } else {
                        $paymentId = $db->lastInsertId();
                        $actionType = 'added';
                    }
                    
                    // ============================================
                    // SYNCHRONIZE RECORDS TABLE
                    // Update records table: total_paid, balance, payment_status
                    // ============================================
                    
                    if (empty($error)) {
                        // Map payment status to record payment status
                        $recordPaymentStatus = 'Unpaid';
                        if ($paymentStatus === 'paid' || $paymentStatus === 'confirmed') {
                            $recordPaymentStatus = 'Paid';
                        } elseif ($paymentStatus === 'partial') {
                            $recordPaymentStatus = 'Partial';
                        } else {
                            $recordPaymentStatus = 'Unpaid';
                        }
                        
                        // Update the cemetery_records table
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
                        $db->bind(':last_payment_date', $datePaid);
                        $db->bind(':record_id', $recordId);
                        
                        $db->execute();
                        
                        // ============================================
                        // END RECORDS TABLE SYNCHRONIZATION
                        // ============================================
                        
                        // If status becomes Paid, lock the record (view-only)
                        if ($paymentStatus === 'paid' || $paymentStatus === 'confirmed') {
                            // Lock the record
                            $db->query("UPDATE cemetery_records 
                                        SET is_locked = 1, 
                                            locked_at = NOW(), 
                                            locked_by = :locked_by, 
                                            lock_reason = 'Payment fully paid - auto-locked'
                                        WHERE id = :record_id");
                            $db->bind(':locked_by', $_SESSION['user_id']);
                            $db->bind(':record_id', $recordId);
                            $db->execute();
                            
                            // Also lock the payment
                            $db->query("UPDATE payments 
                                        SET is_locked = 1, 
                                            locked_at = NOW(), 
                                            locked_by = :locked_by, 
                                            lock_reason = 'Payment fully paid - auto-locked'
                                        WHERE id = :payment_id");
                            $db->bind(':locked_by', $_SESSION['user_id']);
                            $db->bind(':payment_id', $paymentId);
                            $db->execute();
                        }
                        
                        $actionDescription = ($actionType === 'updated') 
                            ? "Updated payment OR#: $orNumber for record ID: $recordId - Added Amount: $amount - New Total: $newTotalPaid - Status: $paymentStatus"
                            : "Added payment OR#: $orNumber for record ID: $recordId - Amount: $amount - Status: $paymentStatus - Total Paid: $newTotalPaid - Balance: $remainingBalance";
                        
                        logAudit($_SESSION['user_id'], 'add_payment', $actionDescription);
                        
                        $db->commit();
                        
                        // Redirect to payment_history with success message
                        header('Location: payment_history.php?status=' . $actionType . '&or=' . urlencode($orNumber));
                        exit;
                    }
                }
            }
        } catch (PDOException $e) {
            $db->rollback();
            $error = 'Failed to process payment. Database Error: ' . $e->getMessage();
            error_log('Add payment error: ' . $e->getMessage());
        } catch (Exception $e) {
            $db->rollback();
            $error = 'Failed to process payment. Please try again. Error: ' . $e->getMessage();
            error_log('Add payment error: ' . $e->getMessage());
        }
    }
}
?>

<?php include_once __DIR__ . '/../templates/header.php'; ?>

<style>
.add-payment-form .form-label {
    font-weight: 600;
    color: #495057;
}
.add-payment-form .form-select, 
.add-payment-form .form-control {
    border-radius: 8px;
}
.add-payment-form .input-group-text {
    background-color: #f8f9fa;
    border-radius: 8px 0 0 8px;
}
.add-payment-form .form-control:focus,
.add-payment-form .form-select:focus {
    border-color: #0d6efd;
    box-shadow: 0 0 0 0.25rem rgba(13, 110, 253, 0.15);
}
.record-info-card {
    background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
    border-radius: 12px;
    padding: 15px;
    margin-bottom: 20px;
}
.record-info-card h6 {
    color: #495057;
    margin-bottom: 10px;
}
.record-info-card .info-row {
    display: flex;
    justify-content: space-between;
    padding: 5px 0;
    border-bottom: 1px solid #dee2e6;
}
.record-info-card .info-row:last-child {
    border-bottom: none;
}
.record-info-card .info-label {
    color: #6c757d;
    font-size: 0.85rem;
}
.record-info-card .info-value {
    font-weight: 600;
    color: #212529;
}
.status-indicator {
    display: inline-block;
    padding: 3px 10px;
    border-radius: 20px;
    font-size: 0.75rem;
    font-weight: 600;
    text-transform: uppercase;
}
.status-paid, .status-confirmed {
    background-color: #d4edda;
    color: #155724;
}
.status-partial {
    background-color: #fff3cd;
    color: #856404;
}
.status-unpaid {
    background-color: #f8d7da;
    color: #721c24;
}
</style>

<div class="page-header-simple d-flex justify-content-between align-items-center">
    <div>
        <h4>Add Payment</h4>
        <p class="text-muted mb-0">Add new payment for existing clients</p>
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

<div class="card">
    <div class="card-body">
        <?php if ($isPaidRecord): ?>
        <div class="alert alert-warning">
            <i class="bi bi-lock-fill me-2"></i>
            <strong>This payment record is fully paid and cannot be modified or updated.</strong>
        </div>
        <?php else: ?>
        <form method="POST" action="" id="addPaymentForm">
            <!-- Hidden Record ID -->
            <input type="hidden" name="record_id" value="<?php echo $record['id']; ?>"> 
            
            <!-- Record Information (Read-Only) -->
            <div class="row mb-4">
                <div class="col-md-12">
                    <label class="form-label fw-bold">
                        <i class="bi bi-info-circle me-2 text-primary"></i>Record Information
                    </label>
                </div>
            </div>
            
            <!-- Record Info Display - ALWAYS VISIBLE & POPULATED -->
            <div class="record-info-card">
                <h6><i class="bi bi-info-circle me-2"></i>Record Information</h6>
                <div class="row">
                    <div class="col-md-6">
                        <div class="info-row">
                            <span class="info-label">Record ID:</span>
                            <span class="info-value"><?php echo htmlspecialchars($record['record_code']); ?></span>
                        </div>
                        <div class="info-row">
                            <span class="info-label">Client Name:</span>
                            <span class="info-value"><?php echo htmlspecialchars($record['payer_name']); ?></span>
                        </div>
                        <div class="info-row">
                            <span class="info-label">Deceased Name:</span>
                            <span class="info-value"><?php echo htmlspecialchars($record['deceased_name']); ?></span>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="info-row">
                            <span class="info-label">Lot Number:</span>
                            <span class="info-value"><?php echo htmlspecialchars($record['lot_number']); ?></span>
                        </div>
                        <div class="info-row">
                            <span class="info-label">Total Paid:</span>
                            <span class="info-value"><?php echo formatCurrency($record['total_paid']); ?></span>
                        </div>
                        <div class="info-row">
                            <span class="info-label">Remaining Balance:</span>
                            <span class="info-value <?php echo $record['balance'] > 0 ? 'balance-positive' : 'balance-zero'; ?>">
                                <?php echo formatCurrency($record['balance']); ?>
                            </span>
                        </div>
                    </div>
                </div>
            </div>
            
            <!-- Payment Form Fields -->
            <div class="row">
                <div class="col-md-6 mb-3">
                    <label for="amount" class="form-label">
                        <i class="bi bi-currencyPeso me-2"></i>Payment Amount *
                    </label>
                    <div class="input-group">
                        <span class="input-group-text">₱</span>
                        <input type="number" class="form-control" id="amount" name="amount" step="0.01" min="0" 
                               value="<?php echo isset($_POST['amount']) ? htmlspecialchars($_POST['amount']) : ''; ?>" 
                               required oninput="calculateStatus()">
                    </div>
                    <small class="text-muted">Total Due: <?php echo formatCurrency($totalDueAmount); ?></small>
                </div>
                
                <div class="col-md-6 mb-3">
                    <label for="date_paid" class="form-label">
                        <i class="bi bi-calendar-check me-2"></i>Payment Date *
                    </label>
                    <input type="date" class="form-control" id="date_paid" name="date_paid" 
                           value="<?php echo isset($_POST['date_paid']) ? htmlspecialchars($_POST['date_paid']) : date('Y-m-d'); ?>" 
                           required>
                </div>
                
                <div class="col-md-6 mb-3">
                    <label for="or_number" class="form-label">
                        <i class="bi bi-receipt me-2"></i>OR Number
                    </label>
                    <input type="text" class="form-control" id="or_number" name="or_number" 
                           placeholder="Auto-generated if left blank" 
                           value="<?php echo isset($_POST['or_number']) ? htmlspecialchars($_POST['or_number']) : ''; ?>">
                    <small class="text-muted">Leave blank to auto-generate</small>
                </div>
                
                <div class="col-md-6 mb-3">
                    <label for="coverage_year" class="form-label">
                        <i class="bi bi-calendar-range me-2"></i>Coverage Year / Valid Until *
                    </label>
                    <input type="number" class="form-control" id="coverage_year" name="coverage_year" min="2000" max="2100" 
                           value="<?php echo isset($_POST['coverage_year']) ? htmlspecialchars($_POST['coverage_year']) : date('Y'); ?>" 
                           required>
                </div>
                
                <div class="col-md-6 mb-3">
                    <label for="payment_status" class="form-label">
                        <i class="bi bi-check-circle me-2"></i>Payment Status
                    </label>
                    <select class="form-select" id="payment_status" name="payment_status" onchange="calculateStatus()">
                        <option value="auto" selected>Auto-Calculate</option>
                        <option value="paid">Paid</option>
                        <option value="partial">Partial</option>
                        <option value="unpaid">Unpaid</option>
                    </select>
                    <small class="text-muted">Status will be auto-calculated based on payment amount</small>
                </div>
                
                <div class="col-md-6 mb-3">
                    <label for="remarks" class="form-label">
                        <i class="bi bi-chat-text me-2"></i>Remarks / Notes
                    </label>
                    <textarea class="form-control" id="remarks" name="remarks" rows="2" placeholder="Optional notes">
                        <?php echo isset($_POST['remarks']) ? htmlspecialchars($_POST['remarks']) : ''; ?>
                    </textarea>
                </div>
            </div>
            
            <!-- Payment Calculation Preview -->
            <div class="card mt-4 mb-4">
                <div class="card-header bg-primary text-white">
                    <h6 class="mb-0"><i class="bi bi-calculator me-2"></i>Payment Calculation Preview</h6>
                </div>
                <div class="card-body">
                    <div class="row text-center">
                        <div class="col-md-3">
                            <div class="p-3 border-end">
                                <div class="h6 text-muted mb-1">Current Total Paid</div>
                                <div class="h4 fw-bold text-success"><?php echo formatCurrency($record['total_paid']); ?></div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="p-3 border-end">
                                <div class="h6 text-muted mb-1">+ New Payment</div>
                                <div class="h4 fw-bold text-primary" id="previewNewAmount">₱0.00</div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="p-3 border-end">
                                <div class="h6 text-muted mb-1">= New Total Paid</div>
                                <div class="h4 fw-bold text-info" id="previewNewTotal">₱<?php echo number_format($record['total_paid'], 2); ?></div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="p-3">
                                <div class="h6 text-muted mb-1">New Balance</div>
                                <div class="h4 fw-bold text-warning" id="previewNewBalance"><?php echo formatCurrency($record['balance']); ?></div>
                            </div>
                        </div>
                    </div>
                    <hr>
                    <div id="statusPreview" class="text-center p-3">
                        <i class="bi bi-calculator-fill text-primary me-2" style="font-size: 1.5rem;"></i>
                        <div class="h5 mb-1">Enter payment amount above to preview</div>
                        <div class="text-muted">New Total = Current Paid + Payment Amount<br>Balance auto-updates</div>
                    </div>
                </div>
            </div>
            
            <!-- Lock Warning -->
            <div class="alert alert-warning" id="lockWarning" style="display: none;">
                <i class="bi bi-lock me-2"></i>
                <strong>Note:</strong> This record is currently locked. You cannot add payments to a locked record.
            </div>
            
            <div class="d-flex justify-content-end gap-2 mt-4">
                <a href="payment_history.php" class="btn btn-secondary">
                    <i class="bi bi-x-circle me-2"></i>Cancel
                </a>
                <button type="submit" class="btn btn-primary">
                    <i class="bi bi-check-circle me-2"></i>Add Payment
                </button>
            </div>
        </form>
        <?php endif; ?>
    </div>
</div>

<script>
    // Use record data directly since single record
    var currentRecord = {
        total_paid: <?php echo json_encode($record['total_paid']); ?>,
        total_amount_to_pay: <?php echo json_encode($totalDueAmount); ?>,
        balance: <?php echo json_encode($record['balance']); ?>
    };

    function calculateStatus() {
        var amount = parseFloat(document.getElementById('amount').value) || 0;
        var statusSelect = document.getElementById('payment_status');
        
        var previousTotalPaid = parseFloat(currentRecord.total_paid);
        var recordTotalDue = parseFloat(currentRecord.total_amount_to_pay);
        
        // Calculate new totals
        var newTotalPaid = previousTotalPaid + amount;
        var newBalance = Math.max(0, recordTotalDue - newTotalPaid);
        
        // Update preview elements
        document.getElementById('previewNewAmount').textContent = '₱' + amount.toFixed(2);
        document.getElementById('previewNewTotal').textContent = '₱' + newTotalPaid.toFixed(2);
        document.getElementById('previewNewBalance').textContent = '₱' + newBalance.toFixed(2);
        
        // Auto-determine status
        var status = 'Unpaid';
        var statusClass = 'text-muted';
        
        if (newTotalPaid >= recordTotalDue) {
            status = 'Paid ✅';
            statusClass = 'text-success fw-bold';
        } else if (newTotalPaid > 0) {
            status = 'Partial';
            statusClass = 'text-warning';
        }
        
        // Update status preview
        var statusPreview = document.getElementById('statusPreview');
        statusPreview.innerHTML = `
            <div class="h5 mb-0">
                <i class="bi bi-check-circle ${statusClass === 'text-success fw-bold' ? 'text-success' : ''} me-2"></i>
                ${status}
            </div>
            <div class="text-muted small mt-1">
                New Total Paid: ₱${newTotalPaid.toFixed(2)} | New Balance: ₱${newBalance.toFixed(2)}
            </div>
        `;
        
        // Auto-select status
        if (statusSelect.value === 'auto') {
            if (newTotalPaid >= recordTotalDue) {
                statusSelect.value = 'paid';
            } else if (newTotalPaid > 0) {
                statusSelect.value = 'partial';
            } else {
                statusSelect.value = 'unpaid';
            }
        }
    }
    
    // Initialize on load
    document.addEventListener('DOMContentLoaded', function() {
        // Trigger initial calculation
        calculateStatus();
        
        // Listen for amount changes
        document.getElementById('amount').addEventListener('input', calculateStatus);
    });
</script>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>

