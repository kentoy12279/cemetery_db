<?php
/**
 * Staff - View Cemetery Record Details
 * Cemetery Records and Payment Management System
 * Note: Staff can only VIEW records (no edit/delete)
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireStaff();

$pageTitle = 'View Record';

// Get record ID from URL
$recordId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($recordId === 0) {
    header('Location: view_records.php');
    exit;
}

// Get record with payment history
$record = getRecordWithPaymentHistory($recordId);

if (!$record) {
    header('Location: view_records.php');
    exit;
}

// Get creator info
$createdBy = getUserById($record['created_by']);
?>
<?php include_once __DIR__ . '/../templates/header.php'; ?>

<div class="page-header-simple">
    <div>
        <h4>Record Details</h4>
        <p class="text-muted mb-0">View complete burial record information</p>
    </div>
</div>

<div class="d-flex gap-2 mb-4">
    <a href="view_records.php" class="btn btn-secondary">
        <i class="bi bi-arrow-left me-2"></i>Back to Records
    </a>
    <a href="add_record.php" class="btn btn-primary btn-sm">
        <i class="bi bi-plus-circle me-2"></i>Add New Record
    </a>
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
                    <label class="text-muted small">Date of Burial</label>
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
        </div>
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
            <strong>This record is locked.</strong> Please contact admin to unlock.
            <?php if (!empty($record['lock_reason'])): ?>
            <br>Reason: <?php echo htmlspecialchars($record['lock_reason']); ?>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- Payment History Card -->
<div class="card">
    <div class="card-header">
        <div class="d-flex justify-content-between align-items-center">
            <h5 class="mb-0"><i class="bi bi-credit-card me-2"></i>Payment History</h5>
            <?php if (!$record['is_locked']): ?>
            <a href="payments.php?record_id=<?php echo $recordId; ?>" class="btn btn-sm btn-primary">
                <i class="bi bi-pencil-square me-1"></i>Update Payment
            </a>
            <?php endif; ?>
        </div>
    </div>
    <div class="card-body p-0">
        <?php if (!empty($record['payments'])): ?>
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="table-light">
                    <tr>
                        <th>OR Number</th>
                        <th>Amount</th>
                        <th>Date Paid</th>
                        <th>Coverage Year</th>
                        <th>Due Date</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($record['payments'] as $payment): ?>
                    <tr>
                        <td><strong><?php echo htmlspecialchars($payment['or_number']); ?></strong></td>
                        <td><?php echo formatCurrency($payment['amount']); ?></td>
                        <td><?php echo $payment['date_paid'] ? formatDate($payment['date_paid']) : 'N/A'; ?></td>
                        <td><?php echo htmlspecialchars($payment['coverage_year']); ?></td>
                        <td><?php echo formatDate($payment['due_date']); ?></td>
                        <td>
                            <?php 
                            $statusClass = '';
                            $statusText = '';
                            switch($payment['payment_status']) {
                                case 'confirmed':
                                    $statusClass = 'bg-success';
                                    $statusText = 'Confirmed';
                                    break;
                                case 'pending':
                                    $statusClass = 'bg-warning';
                                    $statusText = 'Pending';
                                    break;
                                case 'overdue':
                                    $statusClass = 'bg-danger';
                                    $statusText = 'Overdue';
                                    break;
                                case 'cancelled':
                                    $statusClass = 'bg-secondary';
                                    $statusText = 'Cancelled';
                                    break;
                            }
                            ?>
                            <span class="badge <?php echo $statusClass; ?>"><?php echo $statusText; ?></span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <div class="text-center text-muted py-4">
            <i class="bi bi-credit-card fs-1 d-block mb-2"></i>
            No payments found
        </div>
        <?php endif; ?>
    </div>
</div>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>

