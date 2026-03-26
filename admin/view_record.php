<?php
/**
 * Admin - View Cemetery Record Details
 * Cemetery Records and Payment Management System
 * Enhanced with complete payment history, timeline, last payment year, and next due year
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'View Record';

// Get record ID from URL
$recordId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($recordId === 0) {
    header('Location: records.php');
    exit;
}

// Get record with payment history
$record = getRecordWithPaymentHistory($recordId);

if (!$record) {
    header('Location: records.php');
    exit;
}

// Get payment summary for this record
$paymentSummary = getPaymentSummaryForRecord($recordId);

// Calculate last payment year and next due year
$lastPaymentYear = null;
$nextDueYear = null;
$currentYear = date('Y');

if (!empty($record['payments'])) {
    // Find the latest confirmed payment
    $latestConfirmed = null;
    foreach ($record['payments'] as $payment) {
        if ($payment['payment_status'] === 'confirmed') {
            if (!$latestConfirmed || strtotime($payment['date_paid']) > strtotime($latestConfirmed['date_paid'])) {
                $latestConfirmed = $payment;
            }
        }
    }
    
    if ($latestConfirmed) {
        $lastPaymentYear = $latestConfirmed['coverage_year'];
        // Next due year is coverage year + 1
        $nextDueYear = $lastPaymentYear + 1;
    } else {
        // If no confirmed payments, next due year would be current year
        $nextDueYear = $currentYear;
    }
} else {
    // No payments at all
    $nextDueYear = $currentYear;
}

// Get creator info
$createdBy = getUserById($record['created_by']);

// Check if record has any confirmed payments
$hasConfirmedPayment = false;
if (!empty($record['payments'])) {
    foreach ($record['payments'] as $payment) {
        if ($payment['payment_status'] === 'confirmed') {
            $hasConfirmedPayment = true;
            break;
        }
    }
}
?>

<?php include_once __DIR__ . '/../templates/header.php'; ?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h4>Record Details</h4>
        <p class="text-muted mb-0">View complete burial record information</p>
    </div>
    <div class="d-flex gap-2">
        <a href="records.php" class="btn btn-secondary">
            <i class="bi bi-arrow-left me-2"></i>Back to Records
        </a>
        <?php if (!$hasConfirmedPayment): ?>
        <a href="edit_record.php?id=<?php echo $recordId; ?>" class="btn btn-primary">
            <i class="bi bi-pencil me-2"></i>Edit Record
        </a>
        <?php endif; ?>
    </div>
</div>

<!-- Record Information Card -->
<div class="card mb-4">
    <div class="card-header">
        <div class="d-flex justify-content-between align-items-center">
            <h5 class="mb-0">
                <i class="bi bi-person-fill me-2"></i>Deceased Information
            </h5>
            <?php if ($record['is_locked']): ?>
            <span class="badge bg-danger"><i class="bi bi-lock me-1"></i>Locked</span>
            <?php else: ?>
            <span class="badge bg-success"><i class="bi bi-unlock me-1"></i>Active</span>
            <?php endif; ?>
        </div>
    </div>
    <div class="card-body">
        <div class="row">
            <div class="col-md-6">
                <div class="mb-3">
                    <label class="text-muted small">Record Code</label>
                    <p class="mb-0 fw-bold"><?php echo htmlspecialchars($record['record_code']); ?></p>
                </div>
            </div>
            <div class="col-md-6">
                <div class="mb-3">
                    <label class="text-muted small">Deceased Name</label>
                    <p class="mb-0 fw-bold"><?php echo htmlspecialchars($record['deceased_name']); ?></p>
                </div>
            </div>
            <div class="col-md-6">
                <div class="mb-3">
                    <label class="text-muted small">Date of Burial (Funeral Date)</label>
                    <p class="mb-0"><?php echo formatDate($record['date_of_burial']); ?></p>
                </div>
            </div>
            <div class="col-md-6">
                <div class="mb-3">
                    <label class="text-muted small">Funeral Time</label>
                    <p class="mb-0"><?php echo !empty($record['funeral_time']) ? date('g:i A', strtotime($record['funeral_time'])) : 'N/A'; ?></p>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Lot Information Card -->
<div class="card mb-4">
    <div class="card-header">
        <h5 class="mb-0"><i class="bi bi-geo-alt me-2"></i>Lot Information</h5>
    </div>
    <div class="card-body">
        <div class="row">
            <div class="col-md-6">
                <div class="mb-3">
                    <label class="text-muted small">Lot Number</label>
                    <p class="mb-0 fw-bold"><?php echo htmlspecialchars($record['lot_number']); ?></p>
                </div>
            </div>
            <div class="col-md-6">
                <div class="mb-3">
                    <label class="text-muted small">Block Number</label>
                    <p class="mb-0"><?php echo !empty($record['block_number']) ? htmlspecialchars($record['block_number']) : 'N/A'; ?></p>
                </div>
            </div>
            <div class="col-12">
                <div class="mb-3">
                    <label class="text-muted small">Address</label>
                    <p class="mb-0"><?php echo !empty($record['address']) ? htmlspecialchars($record['address']) : 'N/A'; ?></p>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Payer Information Card -->
<div class="card mb-4">
    <div class="card-header">
        <h5 class="mb-0"><i class="bi bi-person-badge me-2"></i>Payer Information</h5>
    </div>
    <div class="card-body">
        <div class="row">
            <div class="col-md-6">
                <div class="mb-3">
                    <label class="text-muted small">Payer Name</label>
                    <p class="mb-0 fw-bold"><?php echo htmlspecialchars($record['payer_name']); ?></p>
                </div>
            </div>
            <div class="col-md-6">
                <div class="mb-3">
                    <label class="text-muted small">Contact Number</label>
                    <p class="mb-0"><?php echo !empty($record['payer_contact']) ? htmlspecialchars($record['payer_contact']) : 'N/A'; ?></p>
                </div>
            </div>
            <div class="col-md-6">
                <div class="mb-3">
                    <label class="text-muted small">Email Address</label>
                    <p class="mb-0"><?php echo !empty($record['payer_email']) ? htmlspecialchars($record['payer_email']) : 'N/A'; ?></p>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Payment Summary Card - Enhanced with Complete Payment Tracking -->
<div class="card mb-4 border-primary">
    <div class="card-header bg-primary text-white">
        <h5 class="mb-0"><i class="bi bi-credit-card me-2"></i>Payment Summary</h5>
    </div>
    <div class="card-body">
        <?php 
        // Get complete payment tracking info
        $paymentTracking = getClientPaymentTracking($recordId);
        ?>
        <div class="row">
            <div class="col-md-2">
                <div class="text-center">
                    <h6 class="text-muted">Total Paid</h6>
                    <h4 class="text-success"><?php echo formatCurrency($paymentTracking['total_paid'] ?? 0); ?></h4>
                </div>
            </div>
            <div class="col-md-2">
                <div class="text-center">
                    <h6 class="text-muted">Outstanding</h6>
                    <h4 class="<?php echo ($paymentTracking['outstanding_balance'] ?? 0) > 0 ? 'text-danger' : 'text-success'; ?>">
                        <?php echo formatCurrency($paymentTracking['outstanding_balance'] ?? 0); ?>
                    </h4>
                </div>
            </div>
            <div class="col-md-2">
                <div class="text-center">
                    <h6 class="text-muted">Last Payment</h6>
                    <h6 class="<?php echo $paymentTracking['last_payment_date'] ? 'text-primary' : 'text-muted'; ?>">
                        <?php echo $paymentTracking['last_payment_date'] ? date('M j, Y', strtotime($paymentTracking['last_payment_date'])) : 'N/A'; ?>
                    </h6>
                </div>
            </div>
            <div class="col-md-2">
                <div class="text-center">
                    <h6 class="text-muted">Last Update</h6>
                    <h6 class="text-muted">
                        <?php echo $paymentTracking['last_payment_update'] ? date('M j, Y g:i A', strtotime($paymentTracking['last_payment_update'])) : 'N/A'; ?>
                    </h6>
                </div>
            </div>
            <div class="col-md-2">
                <div class="text-center">
                    <h6 class="text-muted">Next Due Year</h6>
                    <?php 
                    $nextDueYear = !empty($paymentTracking['latest_coverage_year']) ? $paymentTracking['latest_coverage_year'] + 1 : date('Y');
                    $currentYear = date('Y');
                    ?>
                    <h4 class="<?php echo ($nextDueYear <= $currentYear) ? 'text-danger' : 'text-warning'; ?>">
                        <?php echo $nextDueYear; ?>
                    </h4>
                </div>
            </div>
            <div class="col-md-2">
                <div class="text-center">
                    <h6 class="text-muted">Payment Status</h6>
                    <?php
                    $paymentStatus = 'No Payments';
                    $paymentBadge = 'secondary';
                    
                    if ($paymentTracking['total_paid'] > 0) {
                        if ($paymentTracking['outstanding_balance'] > 0) {
                            $paymentStatus = 'WITH BALANCE';
                            $paymentBadge = 'warning';
                        } else {
                            $paymentStatus = 'CURRENT';
                            $paymentBadge = 'success';
                        }
                    } else {
                        $paymentStatus = 'NO PAYMENTS';
                        $paymentBadge = 'danger';
                    }
                    ?>
                    <h4><span class="badge bg-<?php echo $paymentBadge; ?>"><?php echo $paymentStatus; ?></span></h4>
                </div>
            </div>
        </div>
        
        <?php if (!empty($record['payments'])): ?>
        <div class="mt-3 pt-3 border-top">
            <div class="row">
                <div class="col-md-3">
                    <small class="text-muted">Total Transactions:</small>
                    <strong><?php echo count($record['payments']); ?></strong>
                </div>
                <div class="col-md-3">
                    <small class="text-muted">Confirmed:</small>
                    <strong class="text-success"><?php echo count(array_filter($record['payments'], function($p) { return $p['payment_status'] === 'confirmed'; })); ?></strong>
                </div>
                <div class="col-md-3">
                    <small class="text-muted">Pending/Overdue:</small>
                    <strong class="text-danger"><?php echo count(array_filter($record['payments'], function($p) { return $p['payment_status'] !== 'confirmed'; })); ?></strong>
                </div>
                <div class="col-md-3">
                    <small class="text-muted">Latest OR#:</small>
                    <strong><?php echo $paymentTracking['latest_or_number'] ?? 'N/A'; ?></strong>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- Record Info Card -->
<div class="card mb-4">
    <div class="card-header">
        <h5 class="mb-0"><i class="bi bi-info-circle me-2"></i>Record Information</h5>
    </div>
    <div class="card-body">
        <div class="row">
            <div class="col-md-6">
                <div class="mb-3">
                    <label class="text-muted small">Created By</label>
                    <p class="mb-0"><?php echo htmlspecialchars($createdBy['email'] ?? 'Unknown'); ?></p>
                </div>
            </div>
            <div class="col-md-6">
                <div class="mb-3">
                    <label class="text-muted small">Created At</label>
                    <p class="mb-0"><?php echo formatDateTime($record['created_at']); ?></p>
                </div>
            </div>
            <div class="col-md-6">
                <div class="mb-3">
                    <label class="text-muted small">Last Updated</label>
                    <p class="mb-0"><?php echo formatDateTime($record['updated_at']); ?></p>
                </div>
            </div>
        </div>
        <?php if ($record['is_locked']): ?>
        <div class="alert alert-danger mt-2">
            <i class="bi bi-lock me-2"></i>
            <strong>This record is locked.</strong>
            <?php if (!empty($record['lock_reason'])): ?>
            <br>Reason: <?php echo htmlspecialchars($record['lock_reason']); ?>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>

