<?php
/**
 * Admin - Records Management
 * Cemetery Records and Payment Management System
 * Displays all client burial records with payment tracking
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Records';


$successMessage = '';
$errorMessage = '';

// Check for success message from redirect
if (isset($_GET['success']) && $_GET['success'] == 1) {
    $successMessage = 'Record created successfully!';
}

// Check for delete action
if (isset($_GET['delete']) && $_GET['delete'] == 1) {
    $successMessage = 'Record deleted successfully!';
}

// Get search parameters
$search = sanitize($_GET['search'] ?? '');
$statusFilter = sanitize($_GET['status'] ?? '');

// Get all records with payment summary
// IMPORTANT: Total Amount to Pay comes from records table (total_amount_to_pay)
// Total Paid is calculated from payments table
// Balance = Total Amount to Pay - Total Paid
$db->query("SELECT 
                cr.*,
                COALESCE(cr.total_amount_to_pay, " . (defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500) . ") as total_amount_to_pay,
                COALESCE(payment_stats.total_paid, 0) as total_paid,
                COALESCE(payment_stats.outstanding, 0) as outstanding,
                COALESCE(cr.payment_status, 'Unpaid') as payment_status,
                payment_stats.latest_payment_date,
                payment_stats.latest_or_number,
                -- Calculate Balance = Total Amount to Pay - Total Paid
                GREATEST(COALESCE(cr.total_amount_to_pay, " . (defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500) . ") - COALESCE(payment_stats.total_paid, 0), 0) as calculated_balance
            FROM cemetery_records cr
            LEFT JOIN (
                -- Get payment stats for each record: SUM of all payments
                -- IMPORTANT: Each payment is stored as a SEPARATE record
                -- We use SUM() to get the cumulative total of all payments
                -- This correctly calculates total when client pays partially (multiple payments)
                -- Note: Only 'paid' and 'partial' status count towards total_paid
                -- 'confirmed' is treated as unpaid for calculation purposes
                SELECT 
                    p.record_id,
                    SUM(p.amount) as total_paid,
                    -- Outstanding: Sum of pending and unpaid payments
                    SUM(CASE WHEN p.payment_status IN ('pending', 'unpaid') THEN p.amount ELSE 0 END) as outstanding,
                    MAX(p.date_paid) as latest_payment_date,
                    MAX(CASE WHEN p.date_paid IS NOT NULL THEN p.or_number END) as latest_or_number
                FROM payments p
                WHERE p.payment_status IN ('paid', 'partial')
                GROUP BY p.record_id
            ) payment_stats ON cr.id = payment_stats.record_id
            ORDER BY cr.created_at DESC");

$records = $db->resultSet();

// Apply search filter
if (!empty($search)) {
    $records = array_filter($records, function($record) use ($search) {
        $searchLower = strtolower($search);
        return strpos(strtolower($record['record_code']), $searchLower) !== false ||
               strpos(strtolower($record['deceased_name']), $searchLower) !== false ||
               strpos(strtolower($record['payer_name']), $searchLower) !== false ||
               strpos(strtolower($record['lot_number']), $searchLower) !== false ||
               strpos(strtolower($record['payer_contact']), $searchLower) !== false;
    });
}

// Apply status filter
if (!empty($statusFilter)) {
    $records = array_filter($records, function($record) use ($statusFilter) {
        $recordStatus = strtolower($record['payment_status'] ?? 'unpaid');
        return $recordStatus === strtolower($statusFilter);
    });
}

// Re-index array after filtering
$records = array_values($records);

// Handle delete record
if (isset($_POST['delete_record']) && isset($_POST['record_id'])) {
    $recordId = (int)$_POST['record_id'];
    
    // Check if record is Paid
    $db->query("SELECT payment_status FROM cemetery_records WHERE id = :id");
    $db->bind(':id', $recordId);
    $targetRecord = $db->single();
    
    if ($targetRecord && $targetRecord['payment_status'] === 'Paid') {
        $errorMessage = 'Cannot delete records with Paid status. This record is locked.';
    } else {
        try {
            $db->beginTransaction();
            
            // Delete related payments first
            $db->query("DELETE FROM payments WHERE record_id = :record_id");
            $db->bind(':record_id', $recordId);
            $db->execute();
            
            // Delete the record
            $db->query("DELETE FROM cemetery_records WHERE id = :id");
            $db->bind(':id', $recordId);
            $db->execute();
            
            logAudit($_SESSION['user_id'], 'delete_record', "Deleted record ID: $recordId");
            
            $db->commit();
            
            header('Location: records.php?delete=1');
            exit;
        } catch (Exception $e) {
            $db->rollback();
            $errorMessage = 'Failed to delete record: ' . $e->getMessage();
        }
    }
}
?>

<?php include_once __DIR__ . '/../templates/header.php'; ?>

<style>
.records-table th {
    background-color: #f8f9fa;
    font-weight: 600;
    font-size: 0.85rem;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}
.records-table td {
    vertical-align: middle;
    font-size: 0.9rem;
}
/* Status badges already defined in dashboard.css */
.table-action-buttons {
    display: flex;
    gap: 4px;
    align-items: center;
}
.table-action-buttons {
    display: flex;
    gap: 3px;
    align-items: center;
}
.table-action-btn {
    padding: 4px 6px;
    font-size: 0.75rem;
    border-radius: 6px;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    gap: 2px;
    transition: all 0.2s;
    border: 1px solid;
    min-width: 32px;
    height: 32px;
    justify-content: center;
}
.table-action-btn i {
    font-size: 12px !important;
    width: 12px;
    height: 12px;
}
.btn-icon-sm {
    padding: 4px 6px !important;
    font-size: 0.75rem !important;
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
.table-action-btn.delete {
    background-color: #f8d7da;
    color: #842029;
    border-color: #f5c2c7;
}
.table-action-btn.delete:hover {
    background-color: #f5c2c7;
    color: #842029;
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

.status-paid-locked {
    background-color: #d4edda !important;
    color: #155724 !important;
    border: 1px solid #c3e6cb;
    position: relative;
}

.status-paid-locked::before {
    content: '🔒';
    margin-right: 4px;
    font-size: 0.8em;
}

.paid-locked-row {
    background-color: #f0f9f0 !important;
    font-weight: 500;
}

.paid-locked-row:hover {
    background-color: #e6f4e6 !important;
}

/* NEW: Attention Status Row Colors */
.attention-required-row {
    background-color: #fff5f5 !important;
}
.attention-required-row:hover {
    background-color: #ffe6e6 !important;
}
.no-attention-row {
    background-color: #f0fff0 !important;
}
.no-attention-row:hover {
    background-color: #e6ffe6 !important;
}
.on-track-row {
    background-color: #f0f8ff !important;
}
.on-track-row:hover {
    background-color: #e6f2ff !important;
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

<div class="page-header-simple d-flex justify-content-between align-items-center">
    <div>
        <h4>Records</h4>
        <p class="text-muted mb-0">Manage all client burial records</p>
    </div>
<div class="d-flex gap-2">
<a href="add_record.php" class="btn btn-primary btn-sm btn-xs">
            <i class="bi bi-plus-circle me-2"></i>Add New Record
        </a>
        <a href="export_records.php?search=<?= urlencode($search) ?>&status=<?= urlencode($statusFilter) ?>" 
class="btn btn-success btn-sm btn-xs" title="Export filtered records (CSV)">
            <i class="bi bi-download"></i> Export
        </a>
    </div>
</div>

<!-- Filter Bar -->
<form method="GET" action="" class="filter-bar">
    <div class="row g-3 align-items-center">
        <div class="col-md-4">
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search"></i></span>
                <input type="text" class="form-control" name="search" placeholder="Search by name, code, lot number..." 
                       value="<?php echo htmlspecialchars($search); ?>">
            </div>
        </div>
        <div class="col-md-3">
            <select class="form-select" name="status">
                <option value="">All Status</option>
                <option value="paid" <?php echo $statusFilter === 'paid' ? 'selected' : ''; ?>>Paid</option>
                <option value="partial" <?php echo $statusFilter === 'partial' ? 'selected' : ''; ?>>Partial</option>
                <option value="unpaid" <?php echo $statusFilter === 'unpaid' ? 'selected' : ''; ?>>Unpaid</option>
            </select>
        </div>
        <div class="col-md-2">
            <button type="submit" class="btn btn-primary w-100">
                <i class="bi bi-filter me-1"></i>Filter
            </button>
        </div>
        <div class="col-md-3 text-end">
            <span class="text-muted">
                <strong><?php echo count($records); ?></strong> record(s) found
            </span>
        </div>
    </div>
</form>

<!-- Records Table -->
<div class="card">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0 records-table payments-table">
                <thead>
                    <tr>
                        <th>Record ID</th>
                        <th>Payer Name</th>
                        <th>Deceased Name</th>
                        <th>Burial Date</th>
                        <th>Lot/Block</th>
                        <th>Contact</th>
                        <th class="text-end">Total Amount to Pay</th>
                        <th class="text-end">Balance</th>
                        <th>Payment Status</th> 
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($records)): ?>
                    <?php foreach ($records as $record): 
                        // IMPORTANT: Use total_amount_to_pay from the record (or default)
                        $totalAmountToPay = floatval($record['total_amount_to_pay'] ?? (defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500));
                        
                        // Total Paid comes from payments table (calculated in query)
                        $totalPaid = floatval($record['total_paid'] ?? 0);
                        
                        // Balance = Total Amount to Pay - Total Paid
                        $balance = max(0, $totalAmountToPay - $totalPaid);
                        
                        // Determine status and lock status
                        $isLocked = ($record['payment_status'] === 'Paid');
                        if ($record['payment_status'] === 'Paid') {
                            $displayStatus = 'Paid';
                            $statusClass = 'status-paid';
                            $statusTitle = 'This record is locked because it is fully paid';
                        } elseif ($balance <= 0 && $totalPaid > 0) {
                            $displayStatus = 'Paid';
                            $statusClass = 'status-paid';
                            $statusTitle = '';
                        } elseif ($totalPaid > 0 && $balance > 0) {
                            $displayStatus = 'Partial';
                            $statusClass = 'status-partial';
                            $statusTitle = '';
                        } else {
                            $displayStatus = 'Unpaid';
                            $statusClass = 'status-unpaid';
                            $statusTitle = '';
                        }
                    ?>
                    <tr <?php if ($isLocked): ?>class="paid-locked-row"<?php endif; ?>>
                        <td><strong><?php echo htmlspecialchars($record['record_code']); ?></strong></td>
                        <td><?php echo htmlspecialchars($record['payer_name'] ?? '-'); ?></td>
                        <td><?php echo htmlspecialchars($record['deceased_name']); ?></td>
                        <td><?php echo !empty($record['date_of_burial']) ? date('M j, Y', strtotime($record['date_of_burial'])) : '-'; ?></td>
                        <td>
                            <?php echo htmlspecialchars($record['lot_number']); ?>
                            <?php if (!empty($record['block_number'])): ?>
                            / <?php echo htmlspecialchars($record['block_number']); ?>
                            <?php endif; ?>
                        </td>
                        <td><?php echo htmlspecialchars($record['payer_contact'] ?? '-'); ?></td>
                        <td class="text-end amount-cell"><?php echo formatCurrency($totalAmountToPay); ?></td>
                        <td class="text-end amount-cell <?php echo $balance > 0 ? 'balance-positive' : 'balance-zero'; ?>">
                            <?php echo formatCurrency($balance); ?>
                        </td>
                        <td>
                            <span class="status-badge <?php echo $statusClass; ?>" title="<?php echo htmlspecialchars($statusTitle); ?>">
                                <?php echo $displayStatus; ?>
                            </span>
                        </td>
                        <td>
                           
                            <div class="table-action-buttons">
                                <a href="#" class="table-action-btn view btn-icon-sm" data-bs-toggle="modal" data-bs-target="#recordDetailsModal<?php echo $record['id']; ?>" title="View Record">
                                    <i class="bi bi-eye"></i>
                                </a>
                                <?php if (!$isLocked): ?>
                                <a href="edit_record.php?id=<?php echo $record['id']; ?>" class="table-action-btn edit btn-icon-sm" title="Edit Record">
                                    <i class="bi bi-pencil"></i>
                                </a>
                                <button type="button" class="table-action-btn delete btn-icon-sm" title="Delete Record" onclick="confirmDelete(<?php echo $record['id']; ?>, '<?php echo htmlspecialchars($record['record_code']); ?>')">
                                    <i class="bi bi-trash"></i>
                                </button>
                                <?php else: ?>
                                <span class="table-action-btn lock btn-icon-sm" title="<?php echo $statusTitle; ?>">
                                    <i class="bi bi-lock-fill"></i>
                                </span>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>

                    <!-- Record Details Modal -->
                    <div class="modal fade" id="recordDetailsModal<?php echo $record['id']; ?>" tabindex="-1">
                        <div class="modal-dialog modal-lg">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title">
                                        <i class="bi bi-info-circle me-2"></i>Record Summary #<?php echo htmlspecialchars($record['record_code']); ?>
                                    </h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                </div>
                                <div class="modal-body payment-modal-body" style="max-height: 70vh; overflow-y: auto;">
                                    <div class="row g-3">
                                        <div class="col-12 col-md-6">
                                            <div class="payment-modal-field">
                                                <span class="payment-modal-label"><strong>Record ID:</strong></span>
                                                <span class="payment-modal-value"><?php echo htmlspecialchars($record['record_code']); ?></span>
                                            </div>
                                            <div class="payment-modal-field">
                                                <span class="payment-modal-label"><strong>Payer Name:</strong></span>
                                                <span class="payment-modal-value"><?php echo htmlspecialchars($record['payer_name'] ?? '-'); ?></span>
                                            </div>
                                            <div class="payment-modal-field">
                                                <span class="payment-modal-label"><strong>Deceased Name:</strong></span>
                                                <span class="payment-modal-value"><?php echo htmlspecialchars($record['deceased_name']); ?></span>
                                            </div>
                                            <div class="payment-modal-field">
                                                <span class="payment-modal-label"><strong>Burial Date:</strong></span>
                                                <span class="payment-modal-value"><?php echo !empty($record['date_of_burial']) ? date('M j, Y', strtotime($record['date_of_burial'])) : '-'; ?></span>
                                            </div>
                                            <div class="payment-modal-field">
                                                <span class="payment-modal-label"><strong>Contact:</strong></span>
                                                <span class="payment-modal-value"><?php echo htmlspecialchars($record['payer_contact'] ?? '-'); ?></span>
                                            </div>
                                        </div>
                                        <div class="col-12 col-md-6">
                                            <div class="payment-modal-field">
                                                <span class="payment-modal-label"><strong>Lot/Block:</strong></span>
                                                <span class="payment-modal-value">
                                                    <?php echo htmlspecialchars($record['lot_number']); ?>
                                                    <?php if (!empty($record['block_number'])): ?> / <?php echo htmlspecialchars($record['block_number']); ?><?php endif; ?>
                                                </span>
                                            </div>
                                            <div class="payment-modal-field">
                                                <span class="payment-modal-label"><strong>Total Amount to Pay:</strong></span>
                                                <span class="payment-modal-value"><?php echo formatCurrency($totalAmountToPay); ?></span>
                                            </div>
                                            <div class="payment-modal-field">
                                            </div>
                                            <div class="payment-modal-field">
                                                <span class="payment-modal-label"><strong>Balance:</strong></span>
                                                <span class="payment-modal-value <?php echo $balance > 0 ? 'balance-highlight' : ''; ?>">
                                                    <?php echo formatCurrency($balance); ?>
                                                </span>
                                            </div>
                                            <div class="payment-modal-field">
                                                <span class="payment-modal-label"><strong>Status:</strong></span>
                                                <span class="payment-modal-value">
                                                    <span class="status-badge <?php echo $statusClass; ?>"><?php echo $displayStatus; ?></span>
                                                </span>
                                            </div>
                                            <div class="payment-modal-field">
                                                <span class="payment-modal-label"><strong>Created:</strong></span>
                                                <span class="payment-modal-value"><?php echo date('M j, Y g:i A', strtotime($record['created_at'])); ?></span>
                                            </div>
                                        </div>
                                    </div>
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
colspan="9"
                            <i class="bi bi-inbox d-block mb-2" style="font-size: 2rem;"></i>
                            <?php if (!empty($search) || !empty($statusFilter)): ?>
                            No records found matching your criteria
                            <?php else: ?>
                            No records found. Click "Add New Record" to create one.
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Delete Confirmation Modal -->
<div class="modal fade" id="deleteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Confirm Delete</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p>Are you sure you want to delete this record?</p>
                <p class="mb-0"><strong>Record Code:</strong> <span id="deleteRecordCode"></span></p>
                <p class="text-danger mt-2"><small>This will also delete all associated payment records. This action cannot be undone.</small></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <form method="POST" id="deleteForm">
                    <input type="hidden" name="record_id" id="deleteRecordId">
                    <input type="hidden" name="delete_record" value="1">
                    <button type="submit" class="btn btn-danger">Delete Record</button>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
function confirmDelete(recordId, recordCode) {
    document.getElementById('deleteRecordId').value = recordId;
    document.getElementById('deleteRecordCode').textContent = recordCode;
    
    var deleteModal = new bootstrap.Modal(document.getElementById('deleteModal'));
    deleteModal.show();
}
</script>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>

