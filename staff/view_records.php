<?php
/**
 * Staff - View Records
 * Cemetery Records and Payment Management System
 * Note: Staff can only VIEW records (no edit/delete)
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireStaff();

$pageTitle = 'View Records';

$search = sanitize($_GET['search'] ?? '');
$searchField = sanitize($_GET['field'] ?? 'all');
$successMessage = '';

// Check for success message from redirect
if (isset($_GET['success']) && $_GET['success'] == 1) {
    $successMessage = 'Record created successfully!';
}


if (!empty($search)) {
    $records = searchRecordsEnhanced($search, $searchField);
} else {
    // Use chronological order - newest records first (no limit)
    $records = getAllRecordsChronological();
}

// Add payment status to each record
    foreach ($records as &$record) {
        $db->query("SELECT payment_status, is_locked
                    FROM cemetery_records 
                    WHERE id = :record_id");
        $db->bind(':record_id', $record['id']);
        $recordInfo = $db->single();
        $record['payment_status'] = $recordInfo['payment_status'] ?? 'Unpaid';
        $record['is_locked'] = $recordInfo['is_locked'] ?? 0;
    }
?>

<?php include_once __DIR__ . '/../templates/header.php'; ?>

<style>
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
</style>

<?php if (!empty($successMessage)): ?>
<div class="alert alert-success alert-dismissible fade show" role="alert">
    <i class="bi bi-check-circle me-2"></i><?php echo $successMessage; ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<div class="page-header-simple">
    <div>
        <h4>View Records</h4>
        <p class="text-muted mb-0">Browse cemetery records</p>
    </div>
    <div class="d-flex gap-2">
class="btn btn-primary btn-sm btn-xs">
            <i class="bi bi-plus-circle me-2"></i>Add New Record
        </a>
    </div>
</div>

<!-- Controls Bar: Search and Add Record -->
<form method="GET" action="" class="controls-bar">
    <div class="row g-2 align-items-center">
        <div class="col-md-2">
            <select class="form-select" name="field">
                <option value="all" <?php echo $searchField === 'all' ? 'selected' : ''; ?>>All Fields</option>
                <option value="deceased_name" <?php echo $searchField === 'deceased_name' ? 'selected' : ''; ?>>Deceased Name</option>
                <option value="lot_number" <?php echo $searchField === 'lot_number' ? 'selected' : ''; ?>>Lot Number</option>
                <option value="record_code" <?php echo $searchField === 'record_code' ? 'selected' : ''; ?>>Record Code</option>
                <option value="payer_contact" <?php echo $searchField === 'payer_contact' ? 'selected' : ''; ?>>Contact Number</option>
                <option value="payer_name" <?php echo $searchField === 'payer_name' ? 'selected' : ''; ?>>Payer Name</option>
            </select>
        </div>
        <div class="col-md-6">
            <div class="input-group">
                <input type="text" class="form-control" name="search" placeholder="Search records..." value="<?php echo htmlspecialchars($search); ?>">
                <button type="submit" class="btn btn-primary">
                    <i class="bi bi-search"></i> Search
                </button>
            </div>
        </div>
        <div class="col-md-4 text-end">
class="btn btn-success btn-xs">
                <i class="bi bi-plus-circle me-1"></i>+ Add New Record
            </a>
        </div>
    </div>
</form>

<!-- Records Table -->
<div class="card">
    <div class="card-body p-0">
        <div class="table-responsive">
                <table class="table table-hover mb-0 records-table payments-table">
                <thead class="table-light">
                    <tr>
                        <th>Record Code</th>
                        <th>Deceased Name</th>
                        <th>Date of Burial</th>
                        <th>Lot/Block</th>
                        <th>Payer</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($records)): ?>
                    <?php foreach ($records as $record): ?>
                    <tr>
                        <td><strong><?php echo htmlspecialchars($record['record_code']); ?></strong></td>
                        <td><?php echo htmlspecialchars($record['deceased_name']); ?></td>
                        <td><?php echo formatDate($record['date_of_burial']); ?></td>
                        <td><?php echo htmlspecialchars($record['lot_number']); ?>
                            <?php if (!empty($record['block_number'])): ?>
                            / <?php echo htmlspecialchars($record['block_number']); ?>
                            <?php endif; ?>
                        </td>
                        <td><?php echo htmlspecialchars($record['payer_name']); ?></td>
                        <td>
                            <?php 
                            $statusTitle = '';
                            $statusClass = 'status-unpaid';
                            $statusText = 'Unpaid';
                            
                            if ($record['payment_status'] === 'Paid' || $record['is_locked']): 
                                $statusClass = 'status-paid';
                                $statusText = 'Paid';
                                $statusTitle = 'This record is locked because it is fully paid';
                            elseif ($record['payment_status'] === 'Partial'): 
                                $statusClass = 'status-partial';
                                $statusText = 'Partial';
                            endif; 
                            ?>
                            <span class="status-badge <?php echo $statusClass; ?>" title="<?php echo htmlspecialchars($statusTitle); ?>">
                                <?php echo $statusText; ?>
                            </span>
                        </td>
                        <td>
                            <div class="table-action-buttons">
                                <a href="view_record.php?id=<?php echo $record['id']; ?>" class="table-action-btn view btn-icon-sm" title="View Record">
                                    <i class="bi bi-eye"></i>
                                </a>
                                <?php if ($record['payment_status'] !== 'Paid'): ?>
                                <a href="edit_record.php?id=<?php echo $record['id']; ?>" class="table-action-btn edit btn-icon-sm" title="Edit Record">
                                    <i class="bi bi-pencil"></i>
                                </a>
                                <?php else: ?>
                                <span class="table-action-btn lock btn-icon-sm" title="This record is locked because it is fully paid">
                                    <i class="bi bi-lock-fill"></i>
                                </span>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php else: ?>
                    <tr>
                        <td colspan="7" class="text-center text-muted py-4">
                            <?php if (!empty($search)): ?>
                            No records found matching "<?php echo htmlspecialchars($search); ?>"
                            <?php else: ?>
                            No records found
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

