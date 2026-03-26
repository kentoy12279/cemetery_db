<?php
/**
 * Admin - Edit Cemetery Record
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Edit Record';

$error = '';
$success = '';

// Get record ID from URL
$recordId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($recordId === 0) {
    header('Location: records.php');
    exit;
}

// Get existing record
$record = getRecordById($recordId);

if (!$record) {
    header('Location: records.php');
    exit;
}

if ($record['payment_status'] === 'Paid') {
    $error = 'Cannot edit records with Paid status. This record is locked.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($error)) {
    $deceasedName = sanitize($_POST['deceased_name'] ?? '');
    $dateOfBurial = sanitize($_POST['date_of_burial'] ?? '');
    $funeralTime = sanitize($_POST['funeral_time'] ?? '');
    $lotNumber = sanitize($_POST['lot_number'] ?? '');
    $blockNumber = sanitize($_POST['block_number'] ?? '');
    $address = sanitize($_POST['address'] ?? '');
    $payerName = sanitize($_POST['payer_name'] ?? '');
    $payerContact = sanitize($_POST['payer_contact'] ?? '');
    
    if (empty($deceasedName) || empty($dateOfBurial) || empty($lotNumber) || empty($payerName)) {
        $error = 'Please fill in all required fields';
    } else {
        try {
            $db->query("UPDATE cemetery_records 
                        SET deceased_name = :deceased, 
                            date_of_burial = :burial, 
                            funeral_time = :time, 
                            lot_number = :lot, 
                            block_number = :block, 
                            address = :address, 
                            payer_name = :payer, 
                            payer_contact = :contact 
                        WHERE id = :id");
            
            $db->bind(':deceased', $deceasedName);
            $db->bind(':burial', $dateOfBurial);
            $db->bind(':time', $funeralTime);
            $db->bind(':lot', $lotNumber);
            $db->bind(':block', $blockNumber);
            $db->bind(':address', $address);
            $db->bind(':payer', $payerName);
            $db->bind(':contact', $payerContact);
            $db->bind(':id', $recordId);
            
            $db->execute();
            
            logAudit($_SESSION['user_id'], 'edit_record', "Updated record ID: $recordId");
            
            $success = 'Record updated successfully!';
            
            // Refresh record data
            $record = getRecordById($recordId);
            
        } catch (Exception $e) {
            $error = 'Failed to update record. Please try again.';
            error_log('Edit record error: ' . $e->getMessage());
        }
    }
}
?>
<?php include_once __DIR__ . '/../templates/header.php'; ?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h4>Edit Record</h4>
        <p class="text-muted mb-0">Update burial record information</p>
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

<?php if ($record['is_locked']): ?>
<div class="alert alert-warning">
    <i class="bi bi-lock me-2"></i>
    <strong>This record is locked.</strong> Editing is disabled. 
    <a href="unlock_record.php?id=<?php echo $recordId; ?>">Unlock this record</a> to enable editing.
</div>
<?php endif; ?>

<div class="card">
    <div class="card-body">
        <form method="POST" action="">
            <div class="row">
                <div class="col-md-6 mb-3">
                    <label for="deceased_name" class="form-label">Deceased Name *</label>
                    <input type="text" class="form-control" id="deceased_name" name="deceased_name" required 
                           value="<?php echo htmlspecialchars($record['deceased_name']); ?>"
                           <?php echo $record['is_locked'] ? 'disabled' : ''; ?>>
                </div>
                
                <div class="col-md-6 mb-3">
                    <label for="date_of_burial" class="form-label">Date of Burial *</label>
                    <input type="date" class="form-control" id="date_of_burial" name="date_of_burial" required 
                           value="<?php echo htmlspecialchars($record['date_of_burial']); ?>"
                           <?php echo $record['is_locked'] ? 'disabled' : ''; ?>>
                </div>
                
                <div class="col-md-6 mb-3">
                    <label for="funeral_time" class="form-label">Funeral Time</label>
                    <input type="time" class="form-control" id="funeral_time" name="funeral_time" 
                           value="<?php echo htmlspecialchars($record['funeral_time'] ?? ''); ?>"
                           <?php echo $record['is_locked'] ? 'disabled' : ''; ?>>
                </div>
                
                <div class="col-md-6 mb-3">
                    <label for="lot_number" class="form-label">Lot Number *</label>
                    <input type="text" class="form-control" id="lot_number" name="lot_number" required 
                           value="<?php echo htmlspecialchars($record['lot_number']); ?>"
                           <?php echo $record['is_locked'] ? 'disabled' : ''; ?>>
                </div>
                
                <div class="col-md-6 mb-3">
                    <label for="block_number" class="form-label">Block Number</label>
                    <input type="text" class="form-control" id="block_number" name="block_number" 
                           value="<?php echo htmlspecialchars($record['block_number'] ?? ''); ?>"
                           <?php echo $record['is_locked'] ? 'disabled' : ''; ?>>
                </div>
                
                <div class="col-12 mb-3">
                    <label for="address" class="form-label">Address</label>
                    <textarea class="form-control" id="address" name="address" rows="2" 
                              <?php echo $record['is_locked'] ? 'disabled' : ''; ?>><?php echo htmlspecialchars($record['address'] ?? ''); ?></textarea>
                </div>
                
                <div class="col-md-6 mb-3">
                    <label for="payer_name" class="form-label">Payer Name *</label>
                    <input type="text" class="form-control" id="payer_name" name="payer_name" required 
                           value="<?php echo htmlspecialchars($record['payer_name']); ?>"
                           <?php echo $record['is_locked'] ? 'disabled' : ''; ?>>
                </div>
                
                <div class="col-md-6 mb-3">
                    <label for="payer_contact" class="form-label">Contact Number</label>
                    <input type="text" class="form-control" id="payer_contact" name="payer_contact" 
                           value="<?php echo htmlspecialchars($record['payer_contact'] ?? ''); ?>"
                           <?php echo $record['is_locked'] ? 'disabled' : ''; ?>>
                </div>
            </div>
            
            <div class="d-flex justify-content-end gap-2">
                <a href="records.php" class="btn btn-secondary">
                    <i class="bi bi-arrow-left me-2"></i>Back to Records
                </a>
                <?php if (!$record['is_locked']): ?>
                <button type="submit" class="btn btn-primary">
                    <i class="bi bi-check-circle me-2"></i>Update Record
                </button>
                <?php else: ?>
                <button type="button" class="btn btn-secondary" disabled>Record is Locked</button>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>

