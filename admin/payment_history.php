<?php
/**
 * Admin - Payment History
 * Cemetery Records and Payment Management System
 * Displays payment summary per client/record (ONE row per record)
 * 
 * IMPORTANT: This file shows ONE payment record per client/record.
 * The payments.amount field stores the CUMULATIVE total paid.
 * 
 * Display Logic:
 * - Total Amount to Pay: From cemetery_records.total_amount_to_pay (fixed)
 * - Total Paid: From payments.amount (cumulative) or cemetery_records.total_paid
 * - Balance: Total Amount to Pay - Total Paid
 * - Status: Unpaid/Partial/Paid based on balance
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Payment History';


$successMessage = '';
$errorMessage = '';

// Check for success/error message from redirect
if (isset($_GET['status'])) {
    if ($_GET['status'] === 'added') {
        $successMessage = 'Payment added successfully.';
    } elseif ($_GET['status'] === 'updated') {
        $successMessage = 'Payment updated successfully.';
    }
}

if (isset($_GET['error'])) {
    if ($_GET['error'] === 'not_found') {
        $errorMessage = 'Payment not found.';
    } elseif ($_GET['error'] === 'locked') {
        $errorMessage = 'This payment is locked and cannot be edited.';
    }
}

// Get search parameters
$search = sanitize($_GET['search'] ?? '');
$statusFilter = sanitize($_GET['status'] ?? '');

// Default total due amount
$defaultTotalDue = defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500.00;

/**
 * CRITICAL PAYMENT LOGIC:
 * - Total Amount to Pay comes from cemetery_records.total_amount_to_pay (fixed value)
 * - Total Paid comes from payments.amount (cumulative total) OR cemetery_records.total_paid
 * - Balance = Total Amount to Pay - Total Paid
 * - Status: 
 *   - If total_paid = 0 → Unpaid
 *   - If total_paid < total_amount_to_pay → Partial
 *   - If total_paid >= total_amount_to_pay → Paid
 */

// Get payment summary per record - ONE row per client/record
// Use LEFT JOIN to include records without payments
// CRITICAL FIX: Calculate total_paid by SUM of all payments, NOT from cemetery_records
$db->query("SELECT 
                cr.id as record_id,
                cr.record_code,
                cr.deceased_name,
                cr.lot_number,
                cr.block_number,
                cr.payer_name as record_payer_name,
                cr.payer_contact,
                cr.is_locked,
                -- Total Amount to Pay - NEVER changes, comes from cemetery_records
                COALESCE(cr.total_amount_to_pay, {$defaultTotalDue}) as total_amount_to_pay,
                -- Total Paid - calculate by SUM of all paid/partial payments from payments table
                -- CRITICAL: This must NEVER include total_amount_to_pay
                -- Note: 'confirmed' status does NOT count towards total_paid (treated as unpaid)
                COALESCE(payment_stats.total_paid, 0) as total_paid,
                -- Balance = Total Amount to Pay - Total Paid
                GREATEST(COALESCE(cr.total_amount_to_pay, {$defaultTotalDue}) - COALESCE(payment_stats.total_paid, 0), 0) as balance,
                -- Payment Status from the latest payment record
                COALESCE(payment_stats.latest_status, 'unpaid') as payment_status,
                -- Payment details from the latest payment record
                payment_stats.payment_id,
                payment_stats.or_number,
                payment_stats.last_payment_date,
                payment_stats.coverage_year,
                payment_stats.due_date,
                payment_stats.payment_created_at,
                payment_stats.payment_updated_at,
                payment_stats.payment_is_locked
            FROM cemetery_records cr
            LEFT JOIN (
                -- Get payment stats for each record: SUM of all payments, latest payment details
                -- IMPORTANT: Each payment is stored as a SEPARATE record
                -- We use SUM() to get the cumulative total of all payments
                -- This correctly calculates total when client pays partially (multiple payments)
                -- Note: Only 'paid' and 'partial' status count towards total_paid
                -- 'confirmed' is treated as unpaid for calculation purposes
                SELECT 
                    p.record_id,
                    SUM(p.amount) as total_paid,
                    MAX(p.id) as payment_id,
                    MAX(p.or_number) as or_number,
                    MAX(p.date_paid) as last_payment_date,
                    MAX(p.coverage_year) as coverage_year,
                    MAX(p.due_date) as due_date,
                    MAX(p.payment_status) as latest_status,
                    MAX(p.remarks) as payment_remarks,
                    MAX(p.created_at) as payment_created_at,
                    MAX(p.updated_at) as payment_updated_at,
                    MAX(p.is_locked) as payment_is_locked
                FROM payments p
                WHERE p.payment_status IN ('paid', 'partial')
                GROUP BY p.record_id
            ) payment_stats ON cr.id = payment_stats.record_id
            ORDER BY cr.payer_name ASC, cr.deceased_name ASC");

$payments = $db->resultSet();

// Process each payment to calculate correct status based on balance
$processedPayments = [];
foreach ($payments as $payment) {
    $totalAmountToPay = floatval($payment['total_amount_to_pay'] ?? $defaultTotalDue);
    $totalPaid = floatval($payment['total_paid'] ?? 0);
    $balance = floatval($payment['balance'] ?? 0);
    
    // Determine status based on balance calculation (NOT from database)
    // This ensures accuracy: Balance = Total Amount to Pay - Total Paid
    if ($totalPaid <= 0) {
        $displayStatus = 'Unpaid';
        $statusClass = 'status-unpaid';
    } elseif ($balance <= 0 && $totalPaid > 0) {
        $displayStatus = 'Paid';
        $statusClass = 'status-paid';
    } else {
        $displayStatus = 'Partial';
        $statusClass = 'status-partial';
    }
    
    // Note: 'confirmed' status is treated as unpaid for display purposes
    // It no longer counts towards total_paid
    
    $payment['display_status'] = $displayStatus;
    $payment['status_class'] = $statusClass;
    
    $processedPayments[] = $payment;
}

$payments = $processedPayments;

// Apply search filter
if (!empty($search)) {
    $payments = array_filter($payments, function($payment) use ($search) {
        $searchLower = strtolower($search);
        return strpos(strtolower($payment['or_number']), $searchLower) !== false ||
               strpos(strtolower($payment['record_code']), $searchLower) !== false ||
               strpos(strtolower($payment['deceased_name']), $searchLower) !== false ||
               strpos(strtolower($payment['record_payer_name']), $searchLower) !== false ||
               strpos(strtolower($payment['lot_number']), $searchLower) !== false;
    });
}

// Apply status filter
if (!empty($statusFilter) && $statusFilter !== 'added' && $statusFilter !== 'updated') {
    $payments = array_filter($payments, function($payment) use ($statusFilter) {
        return strtolower($payment['display_status']) === strtolower($statusFilter);
    });
}

// Re-index array after filtering
$payments = array_values($payments);
?>

<?php include_once __DIR__ . '/../templates/header.php'; ?>

<style>
.payments-table th {
    background-color: #f8f9fa;
    font-weight: 600;
    font-size: 0.8rem;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    padding: 8px 10px;
}
.payments-table td {
    vertical-align: middle;
    font-size: 0.85rem;
    padding: 8px 10px;
}
.payments-table th:nth-child(9), .payments-table td:nth-child(9) {
    width: 100px;
}
.status-badge {
    padding: 4px 10px;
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
.status-unpaid, .status-pending {
    background-color: #f8d7da;
    color: #721c24;
}
.status-overdue {
    background-color: #f5c6cb;
    color: #721c24;
}
.action-buttons {
    display: flex;
    gap: 5px;
}
.action-btn {
    padding: 4px 8px;
    font-size: 0.8rem;
    border-radius: 4px;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    gap: 3px;
}
.table-action-buttons {
    display: flex;
    gap: 2px;
    align-items: center;
}
.table-action-btn {
    padding: 4px 6px;
    font-size: 0.75rem;
    border-radius: 4px;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    gap: 1px;
    transition: all 0.2s;
    border: 1px solid;
    min-width: unset;
}
.table-action-btn i {
    font-size: 0.7rem !important;
    margin: 0 !important;
}
.table-action-btn.view {
    background-color: #cfe2ff;
    color: #084298;
    border-color: #b6d4fe;
}
.table-action-btn.view:hover {
    background-color: #b6d4fe;
    color: #084298;
    transform: scale(1.05);
}
.table-action-btn.edit {
    background-color: #fff3cd;
    color: #856404;
    border-color: #ffeaa7;
}
.table-action-btn.edit:hover {
    background-color: #ffeaa7;
    color: #856404;
    transform: scale(1.05);
}
.table-action-btn.add-payment {
    background-color: #d1ecf1;
    color: #0c5460;
    border-color: #bee5eb;
}
.table-action-btn.add-payment:hover {
    background-color: #bee5eb;
    color: #0c5460;
    transform: scale(1.05);
}
.table-action-btn.lock {
    background-color: #f8d7da;
    color: #721c24;
    border-color: #f5c6cb;
    cursor: not-allowed;
}
.table-action-btn.lock:hover {
    background-color: #f5c6cb;
    color: #721c24;
}
.table-action-btn:disabled {
    opacity: 0.5;
    cursor: not-allowed;
}
.paid-row {
    background-color: #f0f9f0 !important;
}
.paid-row:hover {
    background-color: #e6f4e6 !important;
}
.filter-bar {
    background: #f8f9fa;
    padding: 15px;
    border-radius: 8px;
    margin-bottom: 20px;
}
.amount-cell {
    font-family: 'Courier New', monospace;
    font-weight: 600;
}
.balance-positive {
    color: #dc3545;
}
.balance-zero {
    color: #28a745;
}

/* Payment Modal Enhancements */
.payment-modal-body {
    font-size: 0.95rem;
}

.payment-modal-field {
    display: flex;
    flex-direction: column;
    margin-bottom: 1rem;
    padding-bottom: 0.75rem;
    border-bottom: 1px solid #e9ecef;
}

.payment-modal-field:last-child {
    margin-bottom: 0;
    border-bottom: none;
}

.payment-modal-label {
    font-weight: 600;
    color: #495057;
    font-size: 0.9rem;
    margin-bottom: 0.25rem;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.payment-modal-value {
    color: #212529;
    font-weight: 500;
    font-size: 1rem;
}

.balance-highlight {
    background: #fee2e2 !important;
    color: #991b1b !important;
    padding: 4px 8px !important;
    border-radius: 4px !important;
    font-weight: 700 !important;
    animation: pulse-highlight 2s infinite;
}

@keyframes pulse-highlight {
    0%, 100% { box-shadow: 0 0 0 0 rgba(239, 68, 68, 0.4); }
    50% { box-shadow: 0 0 0 6px rgba(239, 68, 68, 0); }
}

.payment-modal-remarks {
    font-style: italic;
    color: #6c757d;
    line-height: 1.5;
}

@media (max-width: 576px) {
    .payment-modal-field {
        margin-bottom: 1.25rem;
    }
    
    .payment-modal-label {
        font-size: 0.85rem;
    }
}

@media (max-width: 768px) {
    .table-action-buttons {
        flex-direction: column;
        gap: 1px;
    }
    .table-action-btn {
        width: 100%;
        padding: 3px 5px;
        justify-content: center;
    }
}
</style>

<?php if (!empty($successMessage)): ?>
<div class="alert alert-success alert-dismissible fade show" role="alert">
    <i class="bi bi-check-circle me-2"></i><?php echo $successMessage; ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<?php if (!empty($errorMessage)): ?>
<div class="alert alert-danger alert-dismissible fade show" role="alert">
    <i class="bi bi-exclamation-circle me-2"></i><?php echo $errorMessage; ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<div class="page-header-simple">
    <div>
        <h4>Payment History</h4>
        <p class="text-muted mb-0">Track all payment transactions</p>
    </div>
</div>

<!-- Filter Bar -->
<form method="GET" action="" class="filter-bar">
    <div class="row g-3 align-items-center">
        <div class="col-md-3">
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search"></i></span>
                <input type="text" class="form-control" name="search" placeholder="Search by OR#, client, lot..." 
                       value="<?php echo htmlspecialchars($search); ?>">
            </div>
        </div>
        <div class="col-md-2">
            <select class="form-select" name="status">
                <option value="">All Status</option>
                <option value="paid" <?php echo $statusFilter === 'paid' ? 'selected' : ''; ?>>Paid</option>
                <option value="partial" <?php echo $statusFilter === 'partial' ? 'selected' : ''; ?>>Partial</option>
                <option value="unpaid" <?php echo $statusFilter === 'unpaid' ? 'selected' : ''; ?>>Unpaid</option>
                <option value="pending" <?php echo $statusFilter === 'pending' ? 'selected' : ''; ?>>Pending</option>
                <option value="overdue" <?php echo $statusFilter === 'overdue' ? 'selected' : ''; ?>>Overdue</option>
            </select>
        </div>
        <div class="col-md-2">
            <button type="submit" class="btn btn-primary w-100">
                <i class="bi bi-filter me-1"></i>Filter
            </button>
        </div>
        <div class="col-md-2">
            <a href="export_payments.php?export=csv<?php echo (!empty($search) ? '&search=' . urlencode($search) : ''); ?><?php echo (!empty($statusFilter) ? '&status=' . urlencode($statusFilter) : ''); ?>" 
               class="btn btn-success btn-sm w-100" 
               title="Export filtered data to CSV">
                <i class="bi bi-download me-1"></i>Export
            </a>
        </div>
        <div class="col-md-3 text-end">
            <span class="text-muted">
                <strong><?php echo count($payments); ?></strong> payment(s) found
            </span>
        </div>
    </div>
</form>

<!-- Payments Table -->
<div class="card">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0 payments-table">
                <thead>
                    <tr>

                        <th>Payer Name</th>
                        <th>Payment Date</th>
                        <th>OR Number</th>
                        <th class="text-end">Total Amount to Pay</th>
                        <th>Valid Until</th>
                        <th class="text-end">Total Paid</th>
                        <th class="text-end">Balance</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($payments)): ?>
                    <?php foreach ($payments as $payment): 
                        // Use processed balance value
                        $totalAmountToPay = floatval($payment['total_amount_to_pay'] ?? $defaultTotalDue);
                        $totalPaid = floatval($payment['total_paid'] ?? 0);
                        $remainingBalance = floatval($payment['balance'] ?? 0);
                        
                        // Use the pre-calculated display status
                        $displayStatus = $payment['display_status'] ?? 'Unpaid';
                        $statusClass = $payment['status_class'] ?? 'status-unpaid';
                    ?>
                    <tr <?php if ($payment['display_status'] === 'Paid') echo 'class="paid-row"'; ?>>

                        <td>
                            <?php if (!empty($payment['record_code'])): ?>
                                <?php echo htmlspecialchars($payment['record_code']); ?> <br>
                            <?php endif; ?>
                            <?php echo htmlspecialchars($payment['record_payer_name'] ?? '-'); ?>
                        </td>
                        <td><?php echo !empty($payment['last_payment_date']) ? date('M j, Y', strtotime($payment['last_payment_date'])) : '-'; ?></td>
                        <td><?php echo htmlspecialchars($payment['or_number'] ?? '-'); ?></td>
                        <td class="text-end amount-cell"><?php echo formatCurrency($payment['total_amount_to_pay']); ?></td>
                        <td><?php echo !empty($payment['coverage_year']) ? $payment['coverage_year'] . ' Coverage' : '-'; ?></td>
                        <td class="text-end amount-cell"><?php echo formatCurrency($payment['total_paid']); ?></td>
                        <td class="text-end amount-cell <?php echo $remainingBalance > 0 ? 'balance-positive' : 'balance-zero'; ?>">
                            <?php echo formatCurrency($remainingBalance); ?>
                        </td>
                        <td>
                        <span class="status-badge <?php echo $statusClass; ?>">
                                <?php echo $displayStatus; ?>
                                <?php if ($displayStatus === 'Paid🔒'): ?>
                                <?php endif; ?>
                            </span>

                        </td>
                        <td>
                            <div class="table-action-buttons">
                                <button type="button" 
                                    class="table-action-btn view" 
                                    data-bs-toggle="modal" 
                                    data-bs-target="#detailsModal<?php echo $payment['record_id']; ?>"
                                    data-bs-toggle="tooltip" 
                                    data-bs-placement="top" 
                                    title="View Payment Details">
                                    <i class="bi bi-eye"></i>
                                </button>
                                <?php if ($payment['display_status'] !== 'Paid'): ?>
                                    <?php if (!empty($payment['payment_id'])): ?>
                                    <a href="edit_payment.php?id=<?php echo $payment['payment_id']; ?>" 
                                       class="table-action-btn edit" 
                                       data-bs-toggle="tooltip" 
                                       data-bs-placement="top" 
                                       title="Edit Payment">
                                        <i class="bi bi-pencil"></i>
                                    </a>
                                    <?php endif; ?>
                                    <a href="add_payment.php?record_id=<?php echo $payment['record_id']; ?>" 
                                       class="table-action-btn add-payment" 
                                       data-bs-toggle="tooltip" 
                                       data-bs-placement="top" 
                                       title="Add Payment">
                                        <i class="bi bi-plus-circle"></i>
                                    </a>
                                <?php else: ?>
                                    <span class="table-action-btn lock" 
                                          data-bs-toggle="tooltip" 
                                          data-bs-placement="top" 
                                          title="🔒 This record is locked because it is fully paid">
                                        <i class="bi bi-lock-fill"></i>
                                    </span>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>

                    <!-- View Details Modal for this payment -->
                    <div class="modal fade" id="detailsModal<?php echo $payment['record_id']; ?>" tabindex="-1">

                        <div class="modal-dialog modal-lg">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title"> 
                                    <i class="bi bi-info-circle me-2"></i>Payment Details                                </h5>

                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                </div>
                                <div class="modal-body payment-modal-body" style="max-height: 70vh; overflow-y: auto;">
                                    <div class="row g-3">
                                        <div class="col-12 col-md-6">
                                             <div class="payment-modal-field">
                      <span class="payment-modal-label"><strong>Payment ID:</strong></span>
                            <span class="payment-modal-value">
                            <?php echo htmlspecialchars($payment['payment_id'] ?? 'N/A'); ?>
               </span>
</div>

                                            <div class="payment-modal-field">
                                                <span class="payment-modal-label"><strong>Record ID:</strong></span>
                                                <span class="payment-modal-value"><?php echo $payment['record_id']; ?></span>
                                            </div>
                                            <div class="payment-modal-field">
                                                <span class="payment-modal-label"><strong>Record Code:</strong></span>
                                                <span class="payment-modal-value"><?php echo htmlspecialchars($payment['record_code'] ?? '-'); ?></span>
                                            </div>
                                            <div class="payment-modal-field">
                                                <span class="payment-modal-label"><strong>Payer Name:</strong></span>
                                                <span class="payment-modal-value"><?php echo htmlspecialchars($payment['record_payer_name'] ?? $payment['payer_name'] ?? '-'); ?></span>
                                            </div>
                                            <div class="payment-modal-field">
                                                <span class="payment-modal-label"><strong>Payment Date:</strong></span>
                                                <span class="payment-modal-value"><?php echo !empty($payment['last_payment_date']) ? date('M j, Y', strtotime($payment['last_payment_date'])) : '-'; ?></span>
                                            </div>
                                            <div class="payment-modal-field">
                                                <span class="payment-modal-label"><strong>OR Number:</strong></span>
                                                <span class="payment-modal-value"><?php echo htmlspecialchars($payment['or_number'] ?? '-'); ?></span>
                                            </div>
                                        </div>
                                        <div class="col-12 col-md-6">
                                            <div class="payment-modal-field">
                                                <span class="payment-modal-label"><strong>Total Amount:</strong></span>
                                                <span class="payment-modal-value"><?php echo formatCurrency($payment['total_amount_to_pay']); ?></span>
                                            </div>
                                            <div class="payment-modal-field">
                                                <span class="payment-modal-label"><strong>Total Paid:</strong></span>
                                                <span class="payment-modal-value"><?php echo formatCurrency($payment['total_paid']); ?></span>
                                            </div>
                                            <div class="payment-modal-field">
                                                <span class="payment-modal-label"><strong>Balance:</strong></span>
                                                <span class="payment-modal-value <?php echo ($payment['balance'] ?? 0) > 0 ? 'balance-highlight' : ''; ?>">
                                                    <?php echo formatCurrency($payment['balance'] ?? 0); ?>
                                                </span>
                                            </div>
                                            <div class="payment-modal-field">
                                                <span class="payment-modal-label"><strong>Status:</strong></span>
                                                <span class="payment-modal-value">
                                                    <span class="status-badge <?php echo $payment['status_class']; ?>">
                                                        <?php echo $payment['display_status']; ?>
                                                    </span>
                                                </span>
                                            </div>
                                            <div class="payment-modal-field">
                                                <span class="payment-modal-label"><strong>Valid Until:</strong></span>
                                                <span class="payment-modal-value"><?php echo !empty($payment['coverage_year']) ? $payment['coverage_year'] . ' Coverage' : (!empty($payment['due_date']) ? date('M j, Y', strtotime($payment['due_date'])) : '-'); ?></span>
                                            </div>
                                            <div class="payment-modal-field">
                                                <span class="payment-modal-label"><strong>Last Update:</strong></span>
                                                <span class="payment-modal-value">
                                                    <?php 
                                                    if (!empty($payment['payment_updated_at'])) {
                                                        echo date('M j, Y g:i A', strtotime($payment['payment_updated_at']));
                                                    } elseif (!empty($payment['payment_created_at'])) {
                                                        echo date('M j, Y g:i A', strtotime($payment['payment_created_at']));
                                                    } else {
                                                        echo '-';
                                                    }
                                                    ?>
                                                </span>
                                            </div>
                                        </div>
                                    </div>
                                    <?php if (!empty($payment['payment_remarks'])): ?>
                                    <hr class="my-3">
                                    <div class="payment-modal-field">
                                        <span class="payment-modal-label"><strong>Remarks:</strong></span>
                                        <div class="payment-modal-remarks border rounded p-3 bg-light mt-2" style="max-height: 120px; overflow-y: auto;">
                                            <?php echo nl2br(htmlspecialchars($payment['payment_remarks'])); ?>
                                        </div>
                                    </div>
                                    <?php endif; ?>
                                </div>
                                <div class="modal-footer">
                                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <?php else: ?>
                    <tr>
                        <td colspan="12" class="text-center text-muted py-4">

                            <i class="bi bi-inbox d-block mb-2" style="font-size: 2rem;"></i>
                            <?php if (!empty($search) || !empty($statusFilter)): ?>
                            No payments found matching your criteria
                            <?php else: ?>
                            No payments found. Add a new record in the Records section to create payments.
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>

