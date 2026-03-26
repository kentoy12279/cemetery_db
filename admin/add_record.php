<?php
/**
 * Admin - Add New Cemetery Record
 * Cemetery Records and Payment Management System
 * Enhanced with payment fields, duplicate check, auto-lock functionality,
 * real-time OR validation, and Last Payment Update auto-save
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Add New Record';

$error = '';
$success = '';
$existingRecord = null;
$updateMode = false;

// Check if we're updating an existing record (from duplicate detection)
if (isset($_GET['update_id'])) {
    $updateId = (int)$_GET['update_id'];
    
    $existingRecord = getRecordById($updateId);
    if ($existingRecord) {
        $updateMode = true;
    }
}

// Handle AJAX OR Number validation request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'validate_or') {
    header('Content-Type: application/json');
    $orNumber = sanitize($_POST['or_number'] ?? '');
    $excludeId = (int)($_POST['exclude_id'] ?? 0);
    
    if (empty($orNumber)) {
        echo json_encode(['valid' => false, 'message' => 'OR Number is required']);
        exit;
    }
    
    $exists = checkORNumberExists($orNumber, $excludeId);
    
    if ($exists) {
        echo json_encode(['valid' => false, 'message' => 'OR Number already exists. Please use a unique OR Number.']);
    } else {
        echo json_encode(['valid' => true, 'message' => 'OR Number is available']);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Get all form fields
    $deceasedName = sanitize($_POST['deceased_name'] ?? '');
    $dateOfBurial = sanitize($_POST['date_of_burial'] ?? '');
    $funeralTime = sanitize($_POST['funeral_time'] ?? '');
    $lotNumber = sanitize($_POST['lot_number'] ?? '');
    $blockNumber = sanitize($_POST['block_number'] ?? '');
    $address = sanitize($_POST['address'] ?? '');
    $payerName = sanitize($_POST['payer_name'] ?? '');
    $payerContact = sanitize($_POST['payer_contact'] ?? '');
    
    // Payment related fields
    $orNumber = sanitize($_POST['or_number'] ?? '');
    $paymentAmount = sanitize($_POST['payment_amount'] ?? '');
    $totalAmountToPay = sanitize($_POST['payment_amount'] ?? ''); // Total Amount to Pay - maps to total_amount_to_pay column
    $paymentDate = sanitize($_POST['payment_date'] ?? '');
    $coverageYear = sanitize($_POST['coverage_year'] ?? date('Y'));
    $paymentStatus = sanitize($_POST['payment_status'] ?? 'unpaid');

    
    $updateRecordId = isset($_POST['update_record_id']) ? (int)$_POST['update_record_id'] : null;
    
    // Validation
    if (empty($deceasedName) || empty($dateOfBurial) || empty($lotNumber) || empty($payerName)) {
        $error = 'Please fill in all required fields (Deceased Name, Date of Burial, Lot Number, Payer Name)';
    } elseif (!empty($orNumber)) {
        // Validate OR Number uniqueness
        $existingOrId = checkORNumberExists($orNumber, $updateRecordId);
        if ($existingOrId) {
            // Find the record with this OR number
            $db->query("SELECT cr.id, cr.record_code, cr.deceased_name FROM payments p 
                        JOIN cemetery_records cr ON p.record_id = cr.id 
                        WHERE p.or_number = :or_number AND p.id != :exclude_id");
            $db->bind(':or_number', $orNumber);
            $db->bind(':exclude_id', $updateRecordId ?? 0);
            $existingOrRecord = $db->single();
            
            if ($existingOrRecord) {
                $error = "OR Number '$orNumber' already exists for record: {$existingOrRecord['deceased_name']} ({$existingOrRecord['record_code']}). Please use a different OR Number or update the existing record.";
            } else {
                $error = "OR Number '$orNumber' already exists. Please use a unique OR Number.";
            }
        } else {
            // OR number is valid - proceed
            try {
                $db->beginTransaction();
                
                $isUpdate = !empty($updateRecordId);
                
                if ($isUpdate) {
                    // UPDATE EXISTING RECORD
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
                    $db->bind(':id', $updateRecordId);
                    
                    $result = $db->execute();
                    
                    if (!$result) {
                        $db->rollback();
                        $error = 'Failed to update record. Please try again.';
                    } else {
                        logAudit($_SESSION['user_id'], 'update_record', "Updated record ID: $updateRecordId");
                        
                        // If OR number provided and payment info provided, also update/add payment
                        if (!empty($orNumber) && !empty($paymentAmount) && !empty($paymentDate)) {
                            $thisRecordId = $updateRecordId;
                            
                            // Check if payment already exists for this record
                            $db->query("SELECT id FROM payments WHERE record_id = :record_id");
                            $db->bind(':record_id', $thisRecordId);
                            $existingPayment = $db->single();
                            
                            // Calculate due date
                            $dueDate = date('Y-m-d', strtotime($paymentDate . ' + ' . PAYMENT_DUE_DAYS . ' days'));
                            
                            if ($existingPayment) {
                                // Update existing payment
                                $db->query("UPDATE payments 
                                            SET or_number = :or_number, 
                                                amount = :amount, 
                                                date_paid = :date_paid, 
                                                coverage_year = :coverage_year, 
                                                due_date = :due_date, 
payment_status = :status
                                            WHERE record_id = :record_id");
                                
                                $db->bind(':or_number', $orNumber);
                                $db->bind(':amount', floatval($paymentAmount));
                                $db->bind(':date_paid', $paymentDate);
                                $db->bind(':coverage_year', !empty($coverageYear) ? $coverageYear : date('Y'));
                                $db->bind(':due_date', $dueDate);
$db->bind(':status', $paymentStatus);
                                $db->bind(':record_id', $thisRecordId);
                                $db->execute();
                            } else {
                                // Create new payment
                                $db->query("INSERT INTO payments 
                                            (record_id, or_number, payer_name, amount, date_paid, coverage_year, due_date, payment_status, remarks, created_by)
                                            VALUES (:record_id, :or_number, :payer_name, :amount, :date_paid, :coverage_year, :due_date, :status, :remarks, :created_by)");
                                
                                $db->bind(':record_id', $thisRecordId);
                                $db->bind(':or_number', $orNumber);
                                $db->bind(':payer_name', $payerName);
                                $db->bind(':amount', floatval($paymentAmount));
                                $db->bind(':date_paid', $paymentDate);
                                $db->bind(':coverage_year', !empty($coverageYear) ? $coverageYear : date('Y'));
                                $db->bind(':due_date', $dueDate);
                                $db->bind(':status', $paymentStatus);
                                $db->bind(':remarks', $remarks);
                                $db->bind(':created_by', $_SESSION['user_id']);
                                $db->execute();
                            }
                            
                            // Update last_payment_date and last_payment_update in cemetery_records
                            $db->query("UPDATE cemetery_records SET last_payment_date = :last_payment, last_payment_update = NOW() WHERE id = :id");
                            $db->bind(':last_payment', $paymentDate);
                            $db->bind(':id', $thisRecordId);
                            $db->execute();
                            
                            // AUTO-LOCK: If payment is confirmed, lock the record
                            if ($paymentStatus === 'paid') {
                                lockRecord($thisRecordId, $_SESSION['user_id'], 'Payment paid - auto-locked');
                                logAudit($_SESSION['user_id'], 'auto_lock', "Record auto-locked due to confirmed payment: $thisRecordId");
                            }
                        }
                        
                        $db->commit();
                        header('Location: records.php?success=1');
                        exit;
                    }
                } else {
                    // CHECK FOR EXISTING RECORD FIRST
                    // Check by record_code
                    $recordCodeInput = sanitize($_POST['record_code'] ?? '');
                    
                    $existingByCode = checkRecordCodeExists($recordCodeInput);
                    $existingByOR = !empty($orNumber) ? checkORNumberInPayments($orNumber) : false;
                    
                    if ($existingByCode) {
                        // Record exists by code - redirect to update
                        $db->rollback();
                        header('Location: add_record.php?update_id=' . $existingByCode);
                        exit;
                    } elseif ($existingByOR) {
                        // Record exists by OR number - redirect to update
                        $db->rollback();
                        header('Location: add_record.php?update_id=' . $existingByOR['record_id']);
                        exit;
                    } else {
                        // No duplicate - create new record
                        $recordCode = generateRecordCode();
                        
                        $db->query("INSERT INTO cemetery_records 
                                    (record_code, deceased_name, date_of_burial, funeral_time, lot_number, block_number, address, payer_name, payer_contact, total_amount_to_pay, created_by) 
                                    VALUES (:code, :deceased, :burial, :time, :lot, :block, :address, :payer, :contact, :total_amount, :created_by)");
                        
                        $db->bind(':code', $recordCode);
                        $db->bind(':deceased', $deceasedName);
                        $db->bind(':burial', $dateOfBurial);
                        $db->bind(':time', $funeralTime);
                        $db->bind(':lot', $lotNumber);
                        $db->bind(':block', $blockNumber);
                        $db->bind(':address', $address);
                        $db->bind(':payer', $payerName);
                        $db->bind(':contact', $payerContact);
                        $db->bind(':total_amount', floatval($totalAmountToPay));
                        $db->bind(':created_by', $_SESSION['user_id']);
                        
                        $result = $db->execute();
                        
                        if (!$result) {
                            $db->rollback();
                            $error = 'Failed to insert record. Please try again.';
                        } else {
                            $recordId = $db->lastInsertId();
                            logAudit($_SESSION['user_id'], 'add_record', "Created new record: $recordCode");
                            
                            // Also update total_amount_to_pay in the record after creating payment
                            if (!empty($orNumber) && !empty($paymentAmount) && !empty($paymentDate)) {
                                $db->query("UPDATE cemetery_records SET total_amount_to_pay = :total_amount WHERE id = :id");
                                $db->bind(':total_amount', floatval($totalAmountToPay));
                                $db->bind(':id', $recordId);
                                $db->execute();
                                $dueDate = date('Y-m-d', strtotime($paymentDate . ' + ' . PAYMENT_DUE_DAYS . ' days'));
                                
                                $db->query("INSERT INTO payments 
                                            (record_id, or_number, payer_name, amount, date_paid, coverage_year, due_date, payment_status, remarks, created_by)
                                            VALUES (:record_id, :or_number, :payer_name, :amount, :date_paid, :coverage_year, :due_date, :payment_status, :remarks, :created_by)");
                                
                                $db->bind(':record_id', $recordId);
                                $db->bind(':or_number', $orNumber);
                                $db->bind(':payer_name', $payerName);
                                $db->bind(':amount', floatval($paymentAmount));
                                $db->bind(':date_paid', $paymentDate);
                                $db->bind(':coverage_year', !empty($coverageYear) ? $coverageYear : date('Y'));
                                $db->bind(':due_date', $dueDate);
                                $db->bind(':payment_status', $paymentStatus);
                                $db->bind(':remarks', $remarks);
                                $db->bind(':created_by', $_SESSION['user_id']);
                                
                                $db->execute();
                                
                            // Update last_payment_date and payment_status in cemetery_records
                                $db->query("UPDATE cemetery_records SET last_payment_date = :last_payment, payment_status = :payment_status WHERE id = :id");
                                $db->bind(':last_payment', $paymentDate);
                                $db->bind(':payment_status', ucfirst($paymentStatus));
                                $db->bind(':id', $recordId);
                                $db->execute();
                                
                                // AUTO-LOCK: If payment is paid, lock the record
                                if ($paymentStatus === 'paid') {
                                    lockRecord($recordId, $_SESSION['user_id'], 'Payment paid - auto-locked');
                                    logAudit($_SESSION['user_id'], 'auto_lock', "Record auto-locked due to confirmed payment: $recordId");
                                }
                            } else {
                                // Auto-create payment entry with status "unpaid" for new records
                                // This ensures every record has a corresponding payment entry
                                $db->query("INSERT INTO payments 
                                            (record_id, payer_name, amount, date_paid, coverage_year, due_date, payment_status, remarks, created_by)
                                            VALUES (:record_id, :payer_name, 0, NULL, :coverage_year, NULL, 'unpaid', 'Auto-created - initial record', :created_by)");
                                
                                $db->bind(':record_id', $recordId);
                                $db->bind(':payer_name', $payerName);
                                $db->bind(':coverage_year', date('Y'));
                                $db->bind(':created_by', $_SESSION['user_id']);
                                
                                $db->execute();
                                
                                // Set payment_status to Unpaid in cemetery_records
                                $db->query("UPDATE cemetery_records SET payment_status = 'Unpaid' WHERE id = :id");
                                $db->bind(':id', $recordId);
                                $db->execute();
                            }
                            
                            $db->commit();
                            header('Location: records.php?success=1');
                            exit;
                        }
                    }
                }
                
            } catch (PDOException $e) {
                $db->rollback();
                $error = 'Database error: ' . $e->getMessage();
                error_log('Add record PDO Error: ' . $e->getMessage());
            } catch (Exception $e) {
                $db->rollback();
                $error = 'Failed to create record: ' . $e->getMessage();
                error_log('Add record error: ' . $e->getMessage());
            }
        }
    } else {
        // No OR number provided - proceed with record only
        try {
            $db->beginTransaction();
            
            $isUpdate = !empty($updateRecordId);
            
            if ($isUpdate) {
                // UPDATE EXISTING RECORD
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
                $db->bind(':id', $updateRecordId);
                
                $result = $db->execute();
                
                if (!$result) {
                    $db->rollback();
                    $error = 'Failed to update record. Please try again.';
                } else {
                    logAudit($_SESSION['user_id'], 'update_record', "Updated record ID: $updateRecordId");
                    $db->commit();
                    header('Location: records.php?success=1');
                    exit;
                }
            } else {
                // CHECK FOR EXISTING RECORD FIRST
                $recordCodeInput = sanitize($_POST['record_code'] ?? '');
                $existingByCode = checkRecordCodeExists($recordCodeInput);
                
                if ($existingByCode) {
                    $db->rollback();
                    header('Location: add_record.php?update_id=' . $existingByCode);
                    exit;
                } else {
                    // No duplicate - create new record
                    $recordCode = generateRecordCode();
                    
                    $db->query("INSERT INTO cemetery_records 
                                (record_code, deceased_name, date_of_burial, funeral_time, lot_number, block_number, address, payer_name, payer_contact, total_amount_to_pay, created_by) 
                                VALUES (:code, :deceased, :burial, :time, :lot, :block, :address, :payer, :contact, :total_amount, :created_by)");
                    
                    $db->bind(':code', $recordCode);
                    $db->bind(':deceased', $deceasedName);
                    $db->bind(':burial', $dateOfBurial);
                    $db->bind(':time', $funeralTime);
                    $db->bind(':lot', $lotNumber);
                    $db->bind(':block', $blockNumber);
                    $db->bind(':address', $address);
                    $db->bind(':payer', $payerName);
                    $db->bind(':contact', $payerContact);
                    $db->bind(':total_amount', floatval($totalAmountToPay));
                    $db->bind(':created_by', $_SESSION['user_id']);
                    
                    $result = $db->execute();
                    
                    if (!$result) {
                        $db->rollback();
                        $error = 'Failed to insert record. Please try again.';
                    } else {
                        $recordId = $db->lastInsertId();
                        logAudit($_SESSION['user_id'], 'add_record', "Created new record: $recordCode");
                        
                        // If OR number and payment info provided, create payment
                        if (!empty($orNumber) && !empty($paymentAmount) && !empty($paymentDate)) {
                            $dueDate = date('Y-m-d', strtotime($paymentDate . ' + ' . PAYMENT_DUE_DAYS . ' days'));
                            
                            $db->query("INSERT INTO payments 
                                        (record_id, or_number, payer_name, amount, date_paid, coverage_year, due_date, payment_status, remarks, created_by) 
                                        VALUES (:record_id, :or_number, :payer_name, :amount, :date_paid, :coverage_year, :due_date, :payment_status, :remarks, :created_by)");
                            
                            $db->bind(':record_id', $recordId);
                            $db->bind(':or_number', $orNumber);
                            $db->bind(':payer_name', $payerName);
                            $db->bind(':amount', floatval($paymentAmount));
                            $db->bind(':date_paid', $paymentDate);
                            $db->bind(':coverage_year', !empty($coverageYear) ? $coverageYear : date('Y'));
                            $db->bind(':due_date', $dueDate);
                            $db->bind(':payment_status', $paymentStatus);
                            $db->bind(':remarks', $remarks);
                            $db->bind(':created_by', $_SESSION['user_id']);
                            
                            $db->execute();
                            
                            // Update last_payment_date and payment_status
                            $db->query("UPDATE cemetery_records SET last_payment_date = :last_payment, payment_status = :payment_status WHERE id = :id");
                            $db->bind(':last_payment', $paymentDate);
                            $db->bind(':payment_status', ucfirst($paymentStatus));
                            $db->bind(':id', $recordId);
                            $db->execute();
                            
                            // AUTO-LOCK: If payment is paid, lock the record
                            if ($paymentStatus === 'paid') {
                                lockRecord($recordId, $_SESSION['user_id'], 'Payment paid - auto-locked');
                                logAudit($_SESSION['user_id'], 'auto_lock', "Record auto-locked due to confirmed payment: $recordId");
                            }
                        } else {
                            // Auto-create payment entry with status "unpaid" for new records
                            $db->query("INSERT INTO payments 
                                        (record_id, payer_name, amount, date_paid, coverage_year, due_date, payment_status, remarks, created_by)
                                        VALUES (:record_id, :payer_name, 0, NULL, :coverage_year, NULL, 'unpaid', 'Auto-created - initial record', :created_by)");
                            
                            $db->bind(':record_id', $recordId);
                            $db->bind(':payer_name', $payerName);
                            $db->bind(':coverage_year', date('Y'));
                            $db->bind(':created_by', $_SESSION['user_id']);
                            
                            $db->execute();
                            
                            // Set payment_status to Unpaid in cemetery_records
                            $db->query("UPDATE cemetery_records SET payment_status = 'Unpaid' WHERE id = :id");
                            $db->bind(':id', $recordId);
                            $db->execute();
                        }
                        
                        $db->commit();
                        header('Location: records.php?success=1');
                        exit;
                    }
                }
            }
            
        } catch (PDOException $e) {
            $db->rollback();
            $error = 'Database error: ' . $e->getMessage();
            error_log('Add record PDO Error: ' . $e->getMessage());
        } catch (Exception $e) {
            $db->rollback();
            $error = 'Failed to create record: ' . $e->getMessage();
            error_log('Add record error: ' . $e->getMessage());
        }
    }
}

// Get existing payer names for autocomplete (alphabetically sorted)
$db->query("SELECT DISTINCT payer_name FROM cemetery_records WHERE payer_name IS NOT NULL AND payer_name != '' ORDER BY payer_name ASC");
$existingPayers = $db->resultSet();
?>

<?php include_once __DIR__ . '/../templates/header.php'; ?>

<style>
.record-form-section {
    background: #f8f9fa;
    border-radius: 8px;
    padding: 20px;
    margin-bottom: 20px;
}
.record-form-section h5 {
    color: #2c3e50;
    margin-bottom: 15px;
    padding-bottom: 10px;
    border-bottom: 2px solid #3498db;
}
.form-label .required {
    color: #e74c3c;
}
.payment-summary {
    background: #e8f5e9;
    border: 1px solid #4caf50;
    border-radius: 8px;
    padding: 15px;
    margin-top: 15px;
}
.payment-summary h6 {
    color: #2e7d32;
    margin-bottom: 10px;
}
</style>

<div class="page-header-simple d-flex justify-content-between align-items-center">
    <div>
        <?php if ($updateMode && $existingRecord): ?>
        <h4>Update Cemetery Record</h4>
        <p class="text-muted mb-0">Updating existing record: <?php echo htmlspecialchars($existingRecord['record_code']); ?></p>
        <?php else: ?>
        <h4>Add New Cemetery Record</h4>
        <p class="text-muted mb-0">Create a new burial record with payment information</p>
        <?php endif; ?>
    </div>
</div>

<?php if ($updateMode && $existingRecord): ?>
<div class="alert alert-info">
    <i class="bi bi-info-circle me-2"></i>
    <strong>Update Mode:</strong> You are updating an existing record. The system detected a matching record. Click "Save Record" to save changes.
</div>
<?php endif; ?>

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
        <form method="POST" action="" id="recordForm">
            <!-- Hidden field for update mode -->
            <?php if ($updateMode && $existingRecord): ?>
            <input type="hidden" name="update_record_id" value="<?php echo $existingRecord['id']; ?>">
            <input type="hidden" name="record_code" value="<?php echo htmlspecialchars($existingRecord['record_code']); ?>">
            <?php endif; ?>
            
            <!-- Section 1: Deceased Information -->
            <div class="record-form-section">
                <h5><i class="bi bi-person-x me-2"></i>Deceased Information</h5>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label for="deceased_name" class="form-label">Name of Deceased <span class="required">*</span></label>
                        <input type="text" class="form-control" id="deceased_name" name="deceased_name" required 
                               value="<?php echo htmlspecialchars($_POST['deceased_name'] ?? $existingRecord['deceased_name'] ?? ''); ?>">
                    </div>
                    
                    <div class="col-md-6 mb-3">
                        <label for="date_of_burial" class="form-label">Funeral Date (San o gn lubong) <span class="required">*</span></label>
                        <input type="date" class="form-control" id="date_of_burial" name="date_of_burial" required 
                               value="<?php echo htmlspecialchars($_POST['date_of_burial'] ?? $existingRecord['date_of_burial'] ?? ''); ?>">
                    </div>
                    
                    <div class="col-md-6 mb-3">
                        <label for="funeral_time" class="form-label">Funeral Time</label>
                        <input type="time" class="form-control" id="funeral_time" name="funeral_time" 
                               value="<?php echo htmlspecialchars($_POST['funeral_time'] ?? $existingRecord['funeral_time'] ?? ''); ?>">
                    </div>
                </div>
            </div>
            
            <!-- Section 2: Lot Information -->
            <div class="record-form-section">
                <h5><i class="bi bi-geo-alt me-2"></i>Lot Information</h5>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label for="lot_number" class="form-label">Lot Number <span class="required">*</span></label>
                        <input type="text" class="form-control" id="lot_number" name="lot_number" required 
                               value="<?php echo htmlspecialchars($_POST['lot_number'] ?? $existingRecord['lot_number'] ?? ''); ?>">
                    </div>
                    
                    <div class="col-md-6 mb-3">
                        <label for="block_number" class="form-label">Block Number</label>
                        <input type="text" class="form-control" id="block_number" name="block_number" 
                               value="<?php echo htmlspecialchars($_POST['block_number'] ?? $existingRecord['block_number'] ?? ''); ?>">
                    </div>
                </div>
            </div>
            
            <!-- Section 3: Payer Information -->
            <div class="record-form-section">
                <h5><i class="bi bi-person-check me-2"></i>Payer Information</h5>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label for="payer_name" class="form-label">Payer Name <span class="required">*</span></label>
                        <input type="text" class="form-control" id="payer_name" name="payer_name" required list="payer_names"
                               value="<?php echo htmlspecialchars($_POST['payer_name'] ?? $existingRecord['payer_name'] ?? ''); ?>">
                        <datalist id="payer_names">
                            <?php foreach ($existingPayers as $payer): ?>
                            <option value="<?php echo htmlspecialchars($payer['payer_name']); ?>">
                            <?php endforeach; ?>
                        </datalist>
                        <small class="text-muted">Start typing to see existing payer names (alphabetically sorted)</small>
                    </div>
                    
                    <div class="col-md-6 mb-3">
                        <label for="payer_contact" class="form-label">Contact Number</label>
                        <input type="text" class="form-control" id="payer_contact" name="payer_contact" 
                               value="<?php echo htmlspecialchars($_POST['payer_contact'] ?? $existingRecord['payer_contact'] ?? ''); ?>">
                    </div>
                    
                    <div class="col-12 mb-3">
                        <label for="address" class="form-label">Address</label>
                        <textarea class="form-control" id="address" name="address" rows="2"><?php echo htmlspecialchars($_POST['address'] ?? $existingRecord['address'] ?? ''); ?></textarea>
                    </div>
                </div>
            </div>
            
            <!-- Section 4: Payment Information -->
            <div class="record-form-section">
                <h5><i class="bi bi-credit-card me-2"></i>Payment Information</h5>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label for="or_number" class="form-label">OR Number <span class="required">*</span></label>
                        <input type="text" class="form-control" id="or_number" name="or_number" required
                               placeholder="e.g., OR-202603-00001"
                               value="<?php echo htmlspecialchars($_POST['or_number'] ?? ''); ?>">
                        <small class="text-muted">Must be unique. System will prevent duplicate OR numbers.</small>
                    </div>
                    
                    <div class="col-md-6 mb-3">
<label for="payment_amount" class="form-label">Total Amount to Pay <span class="required">*</span></label>
                        <div class="input-group">
                            <span class="input-group-text">Php</span>
                            <input type="number" class="form-control" id="payment_amount" name="payment_amount" 
                                   step="0.01" min="0" required
                                   value="<?php echo htmlspecialchars($_POST['payment_amount'] ?? ''); ?>">
                        </div>
                    </div>
                    
                    <div class="col-md-6 mb-3">
                        <label for="payment_date" class="form-label">Payment Date <span class="required">*</span></label>
                        <input type="date" class="form-control" id="payment_date" name="payment_date" required
                               value="<?php echo htmlspecialchars($_POST['payment_date'] ?? date('Y-m-d')); ?>">
                    </div>
                    
                    <div class="col-md-6 mb-3">
                        <label for="coverage_year" class="form-label">Payment Year / Valid Until</label>
                        <input type="number" class="form-control" id="coverage_year" name="coverage_year" 
                               min="2000" max="2100" 
                               value="<?php echo htmlspecialchars($_POST['coverage_year'] ?? date('Y')); ?>"
                               onchange="updateDueDate(); updatePaymentSummary();">
                    </div>
                    
                    <div class="col-md-6 mb-3">
                        <label for="due_date" class="form-label">Due Date (Auto-calculated)</label>
                        <input type="text" class="form-control" id="due_date_display" readonly
                               value="<?php 
                                   $paymentDate = $_POST['payment_date'] ?? date('Y-m-d');
                                   $coverageYear = $_POST['coverage_year'] ?? date('Y');
                                   // Due date is 1 year from payment date
                                   echo date('F j, Y', strtotime($paymentDate . ' +1 year'));
                               ?>">
                        <input type="hidden" id="due_date" name="due_date" value="<?php echo date('Y-m-d', strtotime($paymentDate . ' +1 year')); ?>">
                        <small class="text-muted">Auto-calculated from Payment Year (1 year from payment date)</small>
                    </div>
                    
                    <div class="col-md-6 mb-3">
                        <label for="payment_status" class="form-label">Payment Status</label>
                        <select class="form-select" id="payment_status" name="payment_status">
                            <option value="paid" <?php echo (isset($_POST['payment_status']) && $_POST['payment_status'] == 'paid') ? 'selected' : ''; ?>>Paid</option>
                            <option value="partial" <?php echo (isset($_POST['payment_status']) && $_POST['payment_status'] == 'partial') ? 'selected' : ''; ?>>Partial</option>
                            <option value="unpaid" <?php echo (isset($_POST['payment_status']) && $_POST['payment_status'] == 'unpaid') ? 'selected' : (!isset($_POST['payment_status']) ? 'selected' : ''); ?>>Unpaid</option>
                        </select>
                        <small class="text-muted">Select the payment status. This will affect the record lock status.</small>
                    </div>
                    
                    <div class="col-md-6 mb-3">
                        <label for="last_payment_update" class="form-label">Last Payment Update</label>
                        <input type="text" class="form-control" id="last_payment_update" readonly
                               value="<?php echo date('F j, Y g:i A'); ?>">
                        <small class="text-muted">Auto-generated timestamp</small>
                    </div>
                    
                    <div class="col-12 mb-3">
                        <label for="remarks" class="form-label">Remarks / Notes</label>
                        <textarea class="form-control" id="remarks" name="remarks" rows="3" 
                                  placeholder="Any additional notes about this payment..."><?php echo htmlspecialchars($_POST['remarks'] ?? ''); ?></textarea>
                    </div>
                </div>
                
                <!-- Auto-lock warning -->
                <div class="payment-summary" id="paymentSummary" style="display: none;">
                    <h6><i class="bi bi-info-circle me-2"></i>Payment Summary</h6>
                    <p class="mb-1"><strong>OR Number:</strong> <span id="summaryOR"></span></p>
                    <p class="mb-1"><strong>Amount:</strong> Php<span id="summaryAmount"></span></p>
                    <p class="mb-1"><strong>Payment Date:</strong> <span id="summaryDate"></span></p>
                    <p class="mb-1"><strong>Valid Until:</strong> <span id="summaryYear"></span></p>
                    <p class="mb-0"><strong>Status:</strong> <span id="summaryStatus"></span></p>
                </div>
            </div>
            
            <div class="d-flex justify-content-end gap-2">
                <a href="records.php" class="btn btn-secondary">Cancel</a>
                <button type="button" class="btn btn-primary" onclick="confirmSubmission()">
                    <i class="bi bi-check-circle me-2"></i><?php echo $updateMode ? 'Save Changes' : 'Create Record'; ?>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
var isUpdateMode = <?php echo $updateMode ? 'true' : 'false'; ?>;
var orValidationTimeout = null;

// Real-time OR Number validation
document.addEventListener('DOMContentLoaded', function() {
    var orInput = document.getElementById('or_number');
    if (orInput) {
        orInput.addEventListener('blur', function() {
            validateORNumbers(this.value);
        });
        
        // Also validate on form submit if not validated yet
        orInput.addEventListener('input', function() {
            // Clear previous timeout
            if (orValidationTimeout) {
                clearTimeout(orValidationTimeout);
            }
            // Remove validation styling on input
            this.classList.remove('is-valid', 'is-invalid');
            var feedback = this.parentElement.querySelector('.invalid-feedback');
            if (feedback) feedback.remove();
        });
    }
});

function validateORNumbers(orNumber) {
    if (!orNumber || orNumber.length < 3) return;
    
    var orInput = document.getElementById('or_number');
    if (!orInput) return;
    
    // Create form data
    var formData = new FormData();
    formData.append('action', 'validate_or');
    formData.append('or_number', orNumber);
    formData.append('exclude_id', isUpdateMode ? '<?php echo $existingRecord['id'] ?? 0; ?>' : '0');
    
    // Show loading state
    orInput.classList.add('is-validating');
    
    fetch(window.location.href, {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        orInput.classList.remove('is-validating');
        
        // Remove existing feedback
        var existingFeedback = orInput.parentElement.querySelector('.invalid-feedback');
        if (existingFeedback) existingFeedback.remove();
        
        if (data.valid) {
            orInput.classList.add('is-valid');
            orInput.classList.remove('is-invalid');
        } else {
            orInput.classList.add('is-invalid');
            orInput.classList.remove('is-valid');
            
            // Add error message
            var feedback = document.createElement('div');
            feedback.className = 'invalid-feedback';
            feedback.textContent = data.message;
            orInput.parentElement.appendChild(feedback);
        }
    })
    .catch(error => {
        orInput.classList.remove('is-validating');
        console.error('Validation error:', error);
    });
}

function confirmSubmission() {
    var orNumber = document.getElementById('or_number').value;
    var paymentAmount = document.getElementById('payment_amount').value;
    var paymentDate = document.getElementById('payment_date').value;
    var paymentStatus = document.getElementById('payment_status').value;
    var deceasedName = document.getElementById('deceased_name').value;
    var payerName = document.getElementById('payer_name').value;
    
    if (!deceasedName || !paymentDate || !payerName) {
        alert('Please fill in all required fields.');
        return false;
    }
    
    var hasPayment = orNumber && paymentAmount && paymentDate;
    var actionText = isUpdateMode ? 'update' : 'create';
    var confirmMessage = 'Are you sure you want to ' + actionText + ' this record?';
    
    if (hasPayment) {
        confirmMessage += '\n\nPayment Details:\n';
        confirmMessage += '- OR Number: ' + orNumber + '\n';
        confirmMessage += '- Amount: Php' + paymentAmount + '\n';
        confirmMessage += '- Date: ' + paymentDate + '\n';
        confirmMessage += '- Status: ' + paymentStatus + '\n';
        
        if (paymentStatus === 'paid') {
            confirmMessage += '\nWARNING: Selecting "PAID" status will AUTO-LOCK this record!';
        }
    }
    
    if (confirm(confirmMessage)) {
        document.getElementById('recordForm').submit();
        return true;
    }
    return false;
}

// Update due date based on payment date
function updateDueDate() {
    var paymentDateInput = document.getElementById('payment_date');
    var coverageYearInput = document.getElementById('coverage_year');
    var dueDateDisplay = document.getElementById('due_date_display');
    var dueDateHidden = document.getElementById('due_date');
    
    if (paymentDateInput && dueDateDisplay && dueDateHidden) {
        var paymentDate = paymentDateInput.value || '<?php echo date('Y-m-d'); ?>';
        // Due date is 1 year from payment date
        var dueDate = new Date(paymentDate);
        dueDate.setFullYear(dueDate.getFullYear() + 1);
        
        var options = { year: 'numeric', month: 'long', day: 'numeric' };
        dueDateDisplay.value = dueDate.toLocaleDateString('en-US', options);
        dueDateHidden.value = dueDate.toISOString().split('T')[0];
    }
}

// Update payment summary when form fields change
// Also auto-calculate payment status based on amount
document.addEventListener('DOMContentLoaded', function() {
    var orInput = document.getElementById('or_number');
    var amountInput = document.getElementById('payment_amount');
    var dateInput = document.getElementById('payment_date');
    var yearInput = document.getElementById('coverage_year');
    var statusInput = document.getElementById('payment_status');
    var summaryDiv = document.getElementById('paymentSummary');
    
    // Default maintenance fee - used for status calculation
    var defaultFee = 500.00;
    
    function calculateStatus(amount) {
        amount = parseFloat(amount) || 0;
        if (amount == 0) {
            return 'Unpaid';
        } else if (amount >= defaultFee) {
            return 'Paid';
        } else {
            return 'Partial';
        }
    }
    
    function updatePaymentSummary() {
        if (orInput.value && amountInput.value && dateInput.value) {
            summaryDiv.style.display = 'block';
            document.getElementById('summaryOR').textContent = orInput.value;
            document.getElementById('summaryAmount').textContent = parseFloat(amountInput.value).toFixed(2);
            document.getElementById('summaryDate').textContent = dateInput.value;
            document.getElementById('summaryYear').textContent = yearInput.value || '<?php echo date('Y'); ?>';
            
            // Auto-calculate status based on amount
            var calculatedStatus = calculateStatus(amountInput.value);
            document.getElementById('summaryStatus').textContent = calculatedStatus;
            
            // Update visual styling based on status
            if (calculatedStatus === 'Paid') {
                summaryDiv.style.borderColor = '#27ae60';
                summaryDiv.style.background = '#e8f5e9';
            } else if (calculatedStatus === 'Partial') {
                summaryDiv.style.borderColor = '#f39c12';
                summaryDiv.style.background = '#fff3e0';
            } else {
                summaryDiv.style.borderColor = '#e74c3c';
                summaryDiv.style.background = '#ffebee';
            }
        } else {
            summaryDiv.style.display = 'none';
        }
    }
    
    orInput.addEventListener('input', updatePaymentSummary);
    amountInput.addEventListener('input', updatePaymentSummary);
    dateInput.addEventListener('change', function() {
        updateDueDate();
        updatePaymentSummary();
    });
    yearInput.addEventListener('input', updatePaymentSummary);
    statusInput.addEventListener('change', updatePaymentSummary);
    
    // Initial calculation for due date
    updateDueDate();
});
</script>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>

