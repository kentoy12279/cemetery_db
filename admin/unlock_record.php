<?php
/**
 * Admin - Lock/Unlock Records
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Lock Records';
$pageDescription = '';

$error = '';
$success = '';

// Get filter status
$filter = sanitize($_GET['filter'] ?? 'all');

// Handle unlock request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['unlock_record'])) {
    $recordId = (int)$_POST['record_id'];
    
    // Validate record exists
    if ($recordId <= 0) {
        $error = 'Invalid record ID';
    } else {
        // Check if record exists
        $db->query("SELECT id, deceased_name, is_locked FROM cemetery_records WHERE id = :id");
        $db->bind(':id', $recordId);
        $recordCheck = $db->single();
        
        if (!$recordCheck) {
            $error = 'Record not found';
        } else {
            try {
                $db->beginTransaction();
                
                // Unlock the record
                $db->query("UPDATE cemetery_records SET is_locked = 0, locked_at = NULL, locked_by = NULL, lock_reason = NULL WHERE id = :id");
                $db->bind(':id', $recordId);
                $db->execute();
                
                logAudit($_SESSION['user_id'], 'unlock_record', "Unlocked record ID: $recordId");
                
                $db->commit();
                $success = 'Record unlocked successfully!';
            } catch (Exception $e) {
                $db->rollback();
                $error = 'Failed to unlock record: ' . $e->getMessage();
            }
        }
    }
}

// Handle lock request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['lock_record'])) {
    $recordId = (int)$_POST['record_id'];
    
    // Validate record exists
    if ($recordId <= 0) {
        $error = 'Invalid record ID';
    } else {
        // Check if record exists
        $db->query("SELECT id, deceased_name, is_locked FROM cemetery_records WHERE id = :id");
        $db->bind(':id', $recordId);
        $recordCheck = $db->single();
        
        if (!$recordCheck) {
            $error = 'Record not found';
        } else {
            try {
                $db->beginTransaction();
                
                // Lock the record
                $db->query("UPDATE cemetery_records 
                            SET is_locked = 1, locked_at = NOW(), locked_by = :locked_by, lock_reason = NULL 
                            WHERE id = :id");
                $db->bind(':id', $recordId);
                $db->bind(':locked_by', $_SESSION['user_id']);
                $db->execute();
                
                logAudit($_SESSION['user_id'], 'lock_record', "Locked record ID: $recordId");
                
                $db->commit();
                $success = 'Record locked successfully!';
            } catch (Exception $e) {
                $db->rollback();
                $error = 'Failed to lock record: ' . $e->getMessage();
            }
        }
    }
}

// Build query based on filter
$whereClause = '';
switch ($filter) {
    case 'locked':
        $whereClause = 'WHERE cr.is_locked = 1';
        break;
    case 'unlocked':
        $whereClause = 'WHERE cr.is_locked = 0';
        break;
    default:
        $whereClause = '';
}

// Get all records with lock info
$db->query("SELECT cr.*, u.email as locked_by_email 
            FROM cemetery_records cr 
            LEFT JOIN users u ON cr.locked_by = u.id 
            $whereClause
            ORDER BY cr.is_locked DESC, cr.deceased_name ASC");
$records = $db->resultSet();

// Count stats
$db->query("SELECT 
    COUNT(*) as total,
    SUM(CASE WHEN is_locked = 1 THEN 1 ELSE 0 END) as locked_count,
    SUM(CASE WHEN is_locked = 0 THEN 1 ELSE 0 END) as unlocked_count
    FROM cemetery_records");
$stats = $db->single();
?>

<?php include_once __DIR__ . '/../templates/header.php'; ?>

<!-- Page Header - Compact -->
<div class="page-header-compact">
    <div>
        <h4 class="page-header-title">Lock Records</h4>
    </div>
    <div class="d-flex gap-2">
        <span class="badge bg-primary"><?php echo $stats['total'] ?? 0; ?> Total</span>
        <span class="badge bg-danger"><?php echo $stats['locked_count'] ?? 0; ?> Locked</span>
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

<!-- Statistics Cards -->
<div class="row mb-4">
    <div class="col-md-4">
        <div class="card bg-primary text-white">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h6 class="mb-0">Total Records</h6>
                        <h2 class="mb-0"><?php echo $stats['total'] ?? 0; ?></h2>
                    </div>
                    <div>
                        <i class="bi bi-database fs-1 opacity-50"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card bg-danger text-white">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h6 class="mb-0">Locked Records</h6>
                        <h2 class="mb-0"><?php echo $stats['locked_count'] ?? 0; ?></h2>
                    </div>
                    <div>
                        <i class="bi bi-lock fs-1 opacity-50"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card bg-success text-white">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h6 class="mb-0">Unlocked Records</h6>
                        <h2 class="mb-0"><?php echo $stats['unlocked_count'] ?? 0; ?></h2>
                    </div>
                    <div>
                        <i class="bi bi-unlock fs-1 opacity-50"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Filter Tabs -->
<ul class="nav nav-pills mb-3">
    <li class="nav-item">
        <a class="nav-link <?php echo $filter === 'all' ? 'active' : ''; ?>" href="?filter=all">
            All Records
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?php echo $filter === 'locked' ? 'active' : ''; ?>" href="?filter=locked">
            <i class="bi bi-lock me-1"></i>Locked
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?php echo $filter === 'unlocked' ? 'active' : ''; ?>" href="?filter=unlocked">
            <i class="bi bi-unlock me-1"></i>Unlocked
        </a>
    </li>
</ul>

<!-- Records Table -->
<div class="card">
    <div class="card-header">
        <h5 class="mb-0">
            <?php 
            switch ($filter) {
                case 'locked':
                    echo 'Locked Records (' . count($records) . ')';
                    break;
                case 'unlocked':
                    echo 'Unlocked Records (' . count($records) . ')';
                    break;
                default:
                    echo 'All Records (' . count($records) . ')';
            }
            ?>
        </h5>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Record Code</th>
                        <th>Deceased Name</th>
                        <th>Lot/Block</th>
                        <th>Status</th>
                        <th>Locked By</th>
                        <th>Locked At</th>
                        <th>Lock Reason</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($records)): ?>
                    <?php foreach ($records as $record): ?>
                    <tr>
                        <td><strong><?php echo htmlspecialchars($record['record_code']); ?></strong></td>
                        <td><?php echo htmlspecialchars($record['deceased_name']); ?></td>
                        <td><?php echo htmlspecialchars($record['lot_number']); ?>
                            <?php if (!empty($record['block_number'])): ?>
                            / <?php echo htmlspecialchars($record['block_number']); ?>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($record['is_locked']): ?>
                            <span class="badge bg-danger"><i class="bi bi-lock me-1"></i>Locked</span>
                            <?php else: ?>
                            <span class="badge bg-success"><i class="bi bi-unlock me-1"></i>Active</span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo $record['is_locked'] ? htmlspecialchars($record['locked_by_email'] ?? 'System') : '-'; ?></td>
                        <td><?php echo $record['is_locked'] ? formatDateTime($record['locked_at']) : '-'; ?></td>
                        <td><?php echo $record['is_locked'] ? htmlspecialchars($record['lock_reason'] ?? 'No reason') : '-'; ?></td>
                        <td>
                            <?php if ($record['is_locked']): ?>
                            <!-- Unlock Button -->
                            <form method="POST" class="d-inline">
                                <input type="hidden" name="record_id" value="<?php echo $record['id']; ?>">
                                <button type="submit" name="unlock_record" class="btn btn-success btn-sm" onclick="return confirm('Are you sure you want to UNLOCK this record? This action cannot be undone.');">
                                    <i class="bi bi-unlock me-1"></i>Unlock
                                </button>
                            </form>
                            <?php else: ?>
                            <!-- Lock Button -->
                            <form method="POST" class="d-inline">
                                <input type="hidden" name="record_id" value="<?php echo $record['id']; ?>">
                                <button type="submit" name="lock_record" class="btn btn-warning btn-sm" onclick="return confirm('Are you sure you want to LOCK this record? This action cannot be undone.');">
                                    <i class="bi bi-lock me-1"></i>Lock
                                </button>
                            </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php else: ?>
                    <tr>
                        <td colspan="8" class="text-center text-muted py-4">
                            No records found
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="alert alert-info mt-4">
    <i class="bi bi-info-circle me-2"></i>
    Records are automatically locked when a payment is verified. Administrators can manually lock or unlock records using this page.
</div>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>

