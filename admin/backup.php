<?php
/**
 * Admin - Backup & Restore
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Backup & Restore';
$pageDescription = '';

$error = '';
$success = '';

// Create backup
if (isset($_POST['create_backup'])) {
    try {
        $backupName = 'cemetery_backup_' . date('Y-m-d_H-i-s') . '.sql';
        $backupPath = BACKUP_PATH . $backupName;
        
        // Create backups directory if not exists
        if (!is_dir(BACKUP_PATH)) {
            mkdir(BACKUP_PATH, 0755, true);
        }
        
        $sql = backupDatabase($backupName);
        file_put_contents($backupPath, $sql);
        
        // Calculate checksum for integrity verification
        $checksum = hash_file('sha256', $backupPath);
        
        // Record backup in database
        $db->query("INSERT INTO backups (backup_name, file_path, created_by, file_size, checksum) VALUES (:name, :path, :user_id, :size, :checksum)");
        $db->bind(':name', $backupName);
        $db->bind(':path', $backupPath);
        $db->bind(':user_id', $_SESSION['user_id']);
        $db->bind(':size', filesize($backupPath));
        $db->bind(':checksum', $checksum);
        $db->execute();
        
        logAudit($_SESSION['user_id'], 'create_backup', "Created backup: $backupName");
        
        $success = 'Backup created successfully with checksum verification!';
    } catch (Exception $e) {
        $error = 'Failed to create backup: ' . $e->getMessage();
    }
}

// Restore backup from upload
if (isset($_POST['restore_backup']) && isset($_FILES['backup_file'])) {
    $file = $_FILES['backup_file'];
    
    if ($file['error'] === UPLOAD_ERR_OK) {
        $sql = file_get_contents($file['tmp_name']);
        
        try {
            // Execute the SQL
            $db->query($sql);
            
            logAudit($_SESSION['user_id'], 'restore_backup', "Restored database from uploaded backup");
            
            $success = 'Database restored successfully!';
        } catch (Exception $e) {
            $error = 'Failed to restore database: ' . $e->getMessage();
        }
    } else {
        $error = 'Failed to upload backup file';
    }
}

// Restore from existing backup (one-click restore)
if (isset($_POST['restore_from_history'])) {
    $backupId = (int)$_POST['backup_id'];
    
    try {
        $db->query("SELECT * FROM backups WHERE id = :id");
        $db->bind(':id', $backupId);
        $backup = $db->single();
        
        if ($backup && file_exists($backup['file_path'])) {
            $sql = file_get_contents($backup['file_path']);
            
            // Verify checksum before restore
            if (!empty($backup['checksum'])) {
                $currentChecksum = hash_file('sha256', $backup['file_path']);
                if ($currentChecksum !== $backup['checksum']) {
                    $error = 'Backup file integrity check failed! The file may be corrupted.';
                } else {
                    $db->query($sql);
                    logAudit($_SESSION['user_id'], 'restore_backup', "Restored database from backup ID: $backupId");
                    $success = 'Database restored successfully from verified backup!';
                }
            } else {
                $db->query($sql);
                logAudit($_SESSION['user_id'], 'restore_backup', "Restored database from backup ID: $backupId");
                $success = 'Database restored successfully!';
            }
        } else {
            $error = 'Backup file not found';
        }
    } catch (Exception $e) {
        $error = 'Failed to restore database: ' . $e->getMessage();
    }
}

// Delete backup
if (isset($_POST['delete_backup'])) {
    $backupId = (int)$_POST['backup_id'];
    
    try {
        $db->query("SELECT * FROM backups WHERE id = :id");
        $db->bind(':id', $backupId);
        $backup = $db->single();
        
        if ($backup) {
            // Delete file from server
            if (file_exists($backup['file_path'])) {
                unlink($backup['file_path']);
            }
            
            // Delete from database
            $db->query("DELETE FROM backups WHERE id = :id");
            $db->bind(':id', $backupId);
            $db->execute();
            
            logAudit($_SESSION['user_id'], 'delete_backup', "Deleted backup: " . $backup['backup_name']);
            $success = 'Backup deleted successfully!';
        }
    } catch (Exception $e) {
        $error = 'Failed to delete backup: ' . $e->getMessage();
    }
}

// Verify backup integrity
if (isset($_POST['verify_backup'])) {
    $backupId = (int)$_POST['backup_id'];
    
    try {
        $db->query("SELECT * FROM backups WHERE id = :id");
        $db->bind(':id', $backupId);
        $backup = $db->single();
        
        if ($backup && file_exists($backup['file_path'])) {
            $currentChecksum = hash_file('sha256', $backup['file_path']);
            
            if (!empty($backup['checksum'])) {
                if ($currentChecksum === $backup['checksum']) {
                    $success = 'Backup integrity verified! Checksum matches.';
                } else {
                    $error = 'WARNING: Backup file may be corrupted! Checksum mismatch.';
                }
            } else {
                // No checksum stored, save current one
                $db->query("UPDATE backups SET checksum = :checksum WHERE id = :id");
                $db->bind(':checksum', $currentChecksum);
                $db->bind(':id', $backupId);
                $db->execute();
                $success = 'Backup verified and checksum saved!';
            }
        } else {
            $error = 'Backup file not found';
        }
    } catch (Exception $e) {
        $error = 'Failed to verify backup: ' . $e->getMessage();
    }
}

// Save scheduled backup settings
if (isset($_POST['save_schedule'])) {
    try {
        $enabled = isset($_POST['scheduled_enabled']) ? true : false;
        $frequency = sanitize($_POST['backup_frequency'] ?? 'daily');
        $time = sanitize($_POST['backup_time'] ?? '00:00');
        
        $scheduleValue = json_encode([
            'enabled' => $enabled,
            'frequency' => $frequency,
            'time' => $time
        ]);
        
        // Check if settings exists
        $db->query("SELECT id FROM settings WHERE setting_key = 'scheduled_backup'");
        $existing = $db->single();
        
        if ($existing) {
            $db->query("UPDATE settings SET setting_value = :value WHERE setting_key = 'scheduled_backup'");
        } else {
            $db->query("INSERT INTO settings (setting_key, setting_value, description) VALUES ('scheduled_backup', :value, 'Scheduled backup configuration')");
        }
        $db->bind(':value', $scheduleValue);
        $db->execute();
        
        logAudit($_SESSION['user_id'], 'update_settings', "Updated scheduled backup settings");
        $success = 'Scheduled backup settings saved successfully!';
    } catch (Exception $e) {
        $error = 'Failed to save schedule settings: ' . $e->getMessage();
    }
}

// Get backup history
$db->query("SELECT b.*, u.email as created_by_email FROM backups b JOIN users u ON b.created_by = u.id ORDER BY b.created_at DESC LIMIT 20");
$backups = $db->resultSet();

// Get scheduled backup settings
$db->query("SELECT * FROM settings WHERE setting_key = 'scheduled_backup'");
$scheduledBackup = $db->single();
$scheduleConfig = $scheduledBackup ? json_decode($scheduledBackup['setting_value'], true) : ['enabled' => false, 'frequency' => 'daily', 'time' => '00:00'];
?>

<?php include_once __DIR__ . '/../templates/header.php'; ?>

<!-- Page Header - Compact -->
<div class="page-header-compact">
    <div>
        <h4 class="page-header-title">Backup & Restore</h4>
    </div>
    <span class="badge bg-primary"><?php echo count($backups); ?> backups</span>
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

<div class="row g-4">
    <!-- Create Backup -->
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header">
                <h5 class="mb-0"><i class="bi bi-download me-2"></i>Create Backup</h5>
            </div>
            <div class="card-body">
                <p>Create a full backup of the database including all records, payments, and user data.</p>
                <form method="POST" action="">
                    <button type="submit" name="create_backup" class="btn btn-primary confirm-backup" data-action="create">
                        <i class="bi bi-database-add me-2"></i>Create New Backup
                    </button>
                </form>
            </div>
        </div>
    </div>
    
<!-- Restore Backup -->
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header">
                <h5 class="mb-0"><i class="bi bi-upload me-2"></i>Restore Backup</h5>
            </div>
            <div class="card-body">
                <p>Restore database from a previous backup file. Warning: This will replace all current data!</p>
                <form method="POST" action="" enctype="multipart/form-data">
                    <div class="mb-3">
                        <label for="backup_file" class="form-label">Select Backup File (.sql)</label>
                        <input type="file" class="form-control" id="backup_file" name="backup_file" accept=".sql" required>
                    </div>
                    <div class="alert alert-warning">
                        <i class="bi bi-exclamation-triangle me-2"></i>Warning: This action cannot be undone!
                    </div>
                    <button type="submit" name="restore_backup" class="btn btn-warning" onclick="return confirm('Are you sure you want to restore? All current data will be lost!');">
                        <i class="bi bi-database-arrow-up me-2"></i>Restore Database
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Import Old Records Section -->
<div class="row g-4 mt-2">
    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h5 class="mb-0"><i class="bi bi-file-earmark-arrow-up me-2"></i>Import Old Records</h5>
            </div>
            <div class="card-body">
                <p>Import old cemetery records from CSV, Excel (.xlsx), or SQL files. The system will automatically validate and prevent duplicate entries based on Lot Number and OR Number.</p>
                
                <!-- Import Form -->
                <form id="importForm" enctype="multipart/form-data">
                    <div class="row g-3 align-items-end">
                        <div class="col-md-6">
                            <label for="import_file" class="form-label">Select File to Import</label>
                            <input type="file" class="form-control" id="import_file" name="import_file" accept=".csv,.xlsx,.sql" required>
                            <div class="form-text">Supported formats: CSV, Excel (.xlsx), SQL</div>
                        </div>
                        <div class="col-md-4">
                            <button type="button" class="btn btn-info w-100" onclick="previewImport()">
                                <i class="bi bi-eye me-2"></i>Preview Data
                            </button>
                        </div>
                        <div class="col-md-2">
                            <button type="button" class="btn btn-primary w-100 confirm-import" id="importBtn" disabled>
                                <i class="bi bi-upload me-2"></i>Import
                            </button>
                        </div>
                    </div>
                </form>
                
                <!-- Preview Section -->
                <div id="previewSection" class="mt-4" style="display: none;">
                    <h6 class="border-bottom pb-2 mb-3">
                        <i class="bi bi-table me-2"></i>Data Preview
                        <span class="badge bg-secondary ms-2" id="totalRowsBadge">0 rows</span>
                    </h6>
                    <div class="table-responsive" style="max-height: 300px; overflow-y: auto;">
                        <table class="table table-sm table-bordered table-hover" id="previewTable">
                            <thead class="table-light sticky-top">
                                <tr id="previewHeader"></tr>
                            </thead>
                            <tbody id="previewBody"></tbody>
                        </table>
                    </div>
                    
                    <!-- Duplicate Warnings -->
                    <div id="duplicateWarnings" class="mt-3" style="display: none;">
                        <div class="alert alert-warning">
                            <i class="bi bi-exclamation-triangle-fill me-2"></i>
                            <strong>Duplicate Warnings:</strong>
                            <ul class="mb-0 mt-2" id="warningList"></ul>
                        </div>
                    </div>
                </div>
                
                <!-- Error/Success Messages -->
                <div id="importMessage" class="mt-3"></div>
            </div>
        </div>
    </div>
</div>

<!-- JavaScript for Import Functionality -->
<script>
let previewData = null;
let previewHeaders = null;

function previewImport() {
    const fileInput = document.getElementById('import_file');
    const file = fileInput.files[0];
    
    if (!file) {
        showMessage('Please select a file first.', 'warning');
        return;
    }
    
    const formData = new FormData();
    formData.append('action', 'preview');
    formData.append('import_file', file);
    
    // Show loading
    const btn = event.target;
    const originalText = btn.innerHTML;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Processing...';
    btn.disabled = true;
    
    fetch('../api/import_records.php', {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        btn.innerHTML = originalText;
        btn.disabled = false;
        
        if (data.success) {
            previewData = data.data;
            previewHeaders = data.headers;
            
            // Display preview
            displayPreview(data.headers, data.data, data.total_rows);
            
            // Display duplicate warnings
            if (data.duplicate_warnings && data.duplicate_warnings.length > 0) {
                displayWarnings(data.duplicate_warnings);
            }
            
            // Enable import button
            document.getElementById('importBtn').disabled = false;
        } else {
            showMessage(data.error, 'danger');
            document.getElementById('previewSection').style.display = 'none';
            document.getElementById('importBtn').disabled = true;
        }
    })
    .catch(error => {
        btn.innerHTML = originalText;
        btn.disabled = false;
        showMessage('Error processing file: ' + error.message, 'danger');
    });
}

function displayPreview(headers, data, totalRows) {
    const previewSection = document.getElementById('previewSection');
    const headerRow = document.getElementById('previewHeader');
    const bodyRow = document.getElementById('previewBody');
    const totalBadge = document.getElementById('totalRowsBadge');
    
    // Clear previous content
    headerRow.innerHTML = '';
    bodyRow.innerHTML = '';
    
    // Add headers
    headers.forEach(header => {
        const th = document.createElement('th');
        th.textContent = header;
        headerRow.appendChild(th);
    });
    
    // Add data rows
    data.forEach(row => {
        const tr = document.createElement('tr');
        row.forEach(cell => {
            const td = document.createElement('td');
            td.textContent = cell || '-';
            tr.appendChild(td);
        });
        bodyRow.appendChild(tr);
    });
    
    // Update total rows badge
    totalBadge.textContent = totalRows + ' rows';
    
    // Show preview section
    previewSection.style.display = 'block';
}

function displayWarnings(warnings) {
    const warningDiv = document.getElementById('duplicateWarnings');
    const warningList = document.getElementById('warningList');
    
    warningList.innerHTML = '';
    warnings.forEach(warning => {
        const li = document.createElement('li');
        li.textContent = warning;
        warningList.appendChild(li);
    });
    
    warningDiv.style.display = 'block';
}

function confirmImport() {
    if (!previewData || previewData.length === 0) {
        showMessage('No data to import. Please preview the file first.', 'warning');
        return;
    }
    
    if (!confirm('Are you sure you want to import these records into the database?')) {
        return;
    }
    
    const fileInput = document.getElementById('import_file');
    const file = fileInput.files[0];
    
    if (!file) {
        showMessage('Please select a file first.', 'warning');
        return;
    }
    
    const formData = new FormData();
    formData.append('action', 'import');
    formData.append('import_file', file);
    
    // Show loading
    const btn = document.getElementById('importBtn');
    const originalText = btn.innerHTML;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Importing...';
    btn.disabled = true;
    
    fetch('../api/import_records.php', {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        btn.innerHTML = originalText;
        btn.disabled = false;
        
        if (data.success) {
            let message = '<strong>Records successfully imported!</strong><br>';
            message += 'Imported: ' + data.imported + ' records<br>';
            message += 'Skipped: ' + data.skipped + ' records';
            
            if (data.duplicates > 0) {
                message += '<br>Duplicates found: ' + data.duplicates;
            }
            
            showMessage(message, 'success');
            
            // Reset form
            document.getElementById('importForm').reset();
            document.getElementById('previewSection').style.display = 'none';
            document.getElementById('duplicateWarnings').style.display = 'none';
            document.getElementById('importBtn').disabled = true;
            previewData = null;
            previewHeaders = null;
        } else {
            showMessage(data.error, 'danger');
        }
    })
    .catch(error => {
        btn.innerHTML = originalText;
        btn.disabled = false;
        showMessage('Error importing file: ' + error.message, 'danger');
    });
}

function showMessage(message, type) {
    const messageDiv = document.getElementById('importMessage');
    messageDiv.innerHTML = '<div class="alert alert-' + type + ' alert-dismissible fade show" role="alert">' +
        message +
        '<button type="button" class="btn-close" data-bs-dismiss="alert"></button>' +
        '</div>';
}
</script>

<!-- Scheduled Backup Settings -->
<div class="card mt-4">
    <div class="card-header">
        <h5 class="mb-0"><i class="bi bi-clock me-2"></i>Scheduled Backup Configuration</h5>
    </div>
    <div class="card-body">
        <form method="POST" action="" class="row g-3">
            <div class="col-md-4">
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" id="scheduled_enabled" name="scheduled_enabled" <?php echo !empty($scheduleConfig['enabled']) ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="scheduled_enabled">Enable Scheduled Backup</label>
                </div>
            </div>
            <div class="col-md-4">
                <label for="backup_frequency" class="form-label">Frequency</label>
                <select class="form-select" id="backup_frequency" name="backup_frequency">
                    <option value="daily" <?php echo $scheduleConfig['frequency'] === 'daily' ? 'selected' : ''; ?>>Daily</option>
                    <option value="weekly" <?php echo $scheduleConfig['frequency'] === 'weekly' ? 'selected' : ''; ?>>Weekly</option>
                    <option value="monthly" <?php echo $scheduleConfig['frequency'] === 'monthly' ? 'selected' : ''; ?>>Monthly</option>
                </select>
            </div>
            <div class="col-md-4">
                <label for="backup_time" class="form-label">Time</label>
                <input type="time" class="form-control" id="backup_time" name="backup_time" value="<?php echo $scheduleConfig['time'] ?? '00:00'; ?>">
            </div>
            <div class="col-12">
                <p class="text-muted small mb-0">
                    <i class="bi bi-info-circle me-1"></i>
                    To enable scheduled backups, add this cron job on your server:<br>
                    <code>0 0 * * * curl -s <?php echo (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http'); ?>://<?php echo $_SERVER['HTTP_HOST']; ?>/api/cron_backup.php</code>
                </p>
            </div>
            <div class="col-12">
                <button type="submit" name="save_schedule" class="btn btn-secondary">
                    <i class="bi bi-save me-2"></i>Save Schedule Settings
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Backup History -->
<div class="card mt-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0">Backup History</h5>
        <span class="badge bg-primary"><?php echo count($backups); ?> backups</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Backup Name</th>
                        <th>Created By</th>
                        <th>Size</th>
                        <th>Checksum</th>
                        <th>Created Date</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($backups)): ?>
                    <?php foreach ($backups as $backup): ?>
                    <tr>
                        <td><?php echo htmlspecialchars($backup['backup_name']); ?></td>
                        <td><?php echo htmlspecialchars($backup['created_by_email']); ?></td>
                        <td><?php echo number_format($backup['file_size'] / 1024, 2); ?> KB</td>
                        <td>
                            <?php if (!empty($backup['checksum'])): ?>
                            <span class="text-success" title="<?php echo htmlspecialchars($backup['checksum']); ?>">
                                <i class="bi bi-check-circle-fill"></i> Verified
                            </span>
                            <?php else: ?>
                            <span class="text-warning">
                                <i class="bi bi-exclamation-circle"></i> Not verified
                            </span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo formatDateTime($backup['created_at']); ?></td>
                        <td>
                            <div class="table-action-buttons">
                                <a href="<?php echo htmlspecialchars($backup['file_path']); ?>" class="table-action-btn download" download title="Download">
                                    <i class="bi bi-download"></i> Download
                                </a>
                                <form method="POST" class="d-inline" onsubmit="return confirm('Verify backup integrity? This will check if the file is corrupted.');">
                                    <input type="hidden" name="backup_id" value="<?php echo $backup['id']; ?>">
                                    <button type="submit" name="verify_backup" class="table-action-btn edit" title="Verify Integrity">
                                        <i class="bi bi-shield-check"></i> Verify
                                    </button>
                                </form>
                                <form method="POST" class="d-inline" onsubmit="return confirm('Are you sure you want to RESTORE from this backup? All current data will be lost!');">
                                    <input type="hidden" name="backup_id" value="<?php echo $backup['id']; ?>">
                                    <button type="submit" name="restore_from_history" class="table-action-btn payment" title="Restore">
                                        <i class="bi bi-arrow-counterclockwise"></i> Restore
                                    </button>
                                </form>
                                <form method="POST" class="d-inline" onsubmit="return confirm('Are you sure you want to DELETE this backup? This action cannot be undone!');">
                                    <input type="hidden" name="backup_id" value="<?php echo $backup['id']; ?>">
                                    <button type="submit" name="delete_backup" class="table-action-btn delete" title="Delete">
                                        <i class="bi bi-trash"></i> Delete
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php else: ?>
                    <tr>
                        <td colspan="6" class="text-center text-muted py-4">No backups available</td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>
