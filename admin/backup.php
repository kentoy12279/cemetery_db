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
        
        if (!is_dir(BACKUP_PATH)) {
            mkdir(BACKUP_PATH, 0755, true);
        }
        
        $sql = backupDatabase($backupName);
        file_put_contents($backupPath, $sql);
        
        $checksum = hash_file('sha256', $backupPath);
        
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
        
$backupFile = 'backups/cemetery_backup_2026-05-11_21-18-51.sql';

if (file_exists($backupFile)) {

    $sql = file_get_contents($backupFile);

    try {
        $db->getConnection()->exec($sql);
        echo "Database restored successfully.";
    } catch (PDOException $e) {
        echo "Failed to restore database: " . $e->getMessage();
    }

} else {
    echo "Backup file not found.";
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
            if (file_exists($backup['file_path'])) {
                unlink($backup['file_path']);
            }
            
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
        
        $db->query("SELECT id FROM system_settings WHERE setting_key = 'scheduled_backup'");
        $existing = $db->single();
        
        if ($existing) {
            $db->query("UPDATE system_settings SET setting_value = :value WHERE setting_key = 'scheduled_backup'");
        } else {
            $db->query("INSERT INTO system_settings (setting_key, setting_value, description) VALUES ('scheduled_backup', :value, 'Scheduled backup configuration')");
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
$db->query("SELECT * FROM system_settings WHERE setting_key = 'scheduled_backup'");
$scheduledBackup = $db->single();
$scheduleConfig = $scheduledBackup ? json_decode($scheduledBackup['setting_value'], true) : ['enabled' => false, 'frequency' => 'daily', 'time' => '00:00'];
?>

<?php include_once __DIR__ . '/../templates/header.php'; ?>

<style>
/* ════════════════════════════════════════════
   BACKUP PAGE — Matching Dashboard Design
════════════════════════════════════════════ */
.bk-banner {
    display: flex; align-items: center; justify-content: space-between;
    margin-bottom: 24px; gap: 12px; flex-wrap: wrap;
}
.bk-banner-title { font-size: 1.45rem; font-weight: 800; color: #1e293b; margin: 0; letter-spacing: -.02em; }
.bk-banner-sub   { font-size: .83rem; color: #64748b; margin: 3px 0 0; }

.dash-card {
    background: #fff; border-radius: 16px; border: 1px solid #f1f5f9;
    box-shadow: 0 2px 12px rgba(0,0,0,.06); overflow: hidden;
}
.dash-card-header {
    display: flex; align-items: center; justify-content: space-between;
    padding: 14px 18px; border-bottom: 1px solid #f1f5f9;
}
.dash-card-title {
    font-size: .82rem; font-weight: 700; color: #1e293b;
    display: flex; align-items: center; gap: 7px; margin: 0;
}
.dash-card-title i { color: #6366f1; }
.dash-card-body { padding: 20px 22px; }

/* Stat cards */
.stat-card {
    background: #fff; border-radius: 16px; padding: 20px 22px;
    box-shadow: 0 2px 12px rgba(0,0,0,.06); border: 1px solid #f1f5f9;
    transition: transform .2s, box-shadow .2s;
}
.stat-card:hover { transform: translateY(-3px); box-shadow: 0 8px 28px rgba(0,0,0,.1); }
.stat-card-icon  { width: 48px; height: 48px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 1.3rem; margin-bottom: 14px; }
.stat-card-label { font-size: .7rem; font-weight: 700; text-transform: uppercase; letter-spacing: .07em; color: #94a3b8; margin-bottom: 4px; }
.stat-card-value { font-size: 1.85rem; font-weight: 900; color: #1e293b; line-height: 1; }
.ic-blue   { background: #eff6ff; color: #3b82f6; }
.ic-green  { background: #f0fdf4; color: #10b981; }
.ic-amber  { background: #fffbeb; color: #f59e0b; }
.ic-red    { background: #fff1f2; color: #ef4444; }
.ic-purple { background: #f5f3ff; color: #8b5cf6; }

/* Tables */
.dash-table { width: 100%; border-collapse: collapse; }
.dash-table th {
    font-size: .68rem; font-weight: 700; text-transform: uppercase;
    letter-spacing: .06em; color: #94a3b8; padding: 10px 12px;
    background: #f8fafc; border-bottom: 1px solid #f1f5f9; white-space: nowrap;
}
.dash-table td { font-size: .8rem; color: #374151; padding: 10px 12px; border-bottom: 1px solid #f8fafc; vertical-align: middle; }
.dash-table tr:last-child td { border-bottom: none; }
.dash-table tr:hover td { background: #fafbff; }

.table-wrap { overflow-x: auto; }
.table-wrap::-webkit-scrollbar { height: 4px; }
.table-wrap::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 2px; }

/* Action btns */
.act-btn {
    display: inline-flex; align-items: center; gap: .3rem;
    padding: .28rem .75rem; font-size: .73rem; border-radius: 7px;
    text-decoration: none; border: none; cursor: pointer; font-weight: 600;
    transition: all .15s; white-space: nowrap;
}
.act-btn:hover { transform: scale(1.04); }
.act-dl     { background: #dbeafe; color: #1e40af; }
.act-verify { background: #d1fae5; color: #065f46; }
.act-restore{ background: #fef3c7; color: #92400e; }
.act-del    { background: #fee2e2; color: #991b1b; }

.btn-xs { font-size: .7rem; padding: 3px 10px; border-radius: 7px; }
.form-label { font-weight: 600; font-size: .85rem; color: #374151; }
.form-text  { font-size: .76rem; }

/* Upload zone */
.upload-zone {
    border: 2px dashed #c7d2fe; border-radius: 12px;
    background: #f8faff; padding: 24px; text-align: center;
    transition: border-color .15s, background .15s; cursor: pointer;
}
.upload-zone:hover { border-color: #6366f1; background: #f0f4ff; }
.upload-zone i { font-size: 2rem; color: #a5b4fc; }

.badge-verify   { background: #d1fae5; color: #065f46; font-size: .68rem; }
.badge-unverify { background: #fef3c7; color: #92400e; font-size: .68rem; }
</style>

<!-- Welcome Banner -->
<div class="bk-banner">
    <div>
        <h1 class="bk-banner-title"><i class="bi bi-database me-2 text-primary" style="font-size:1.2rem;"></i>Backup & Restore</h1>
        <p class="bk-banner-sub">Create, manage, and restore database backups securely.</p>
    </div>
    <span class="badge" style="background:#f0f4ff;color:#6366f1;font-weight:700;font-size:.78rem;padding:.5em 1em;border-radius:8px;">
        <i class="bi bi-archive me-1"></i><?php echo count($backups); ?> backup<?php echo count($backups) != 1 ? 's' : ''; ?>
    </span>
</div>

<!-- Alerts -->
<?php if (!empty($error)): ?>
<div class="alert alert-danger alert-dismissible fade show mb-3" style="border-radius:12px;border-left:4px solid #dc2626;">
    <i class="bi bi-exclamation-circle-fill me-2"></i><?php echo $error; ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>
<?php if (!empty($success)): ?>
<div class="alert alert-success alert-dismissible fade show mb-3" style="border-radius:12px;border-left:4px solid #059669;">
    <i class="bi bi-check-circle-fill me-2"></i><?php echo $success; ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<!-- Stat Cards -->
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="stat-card">
            <div class="stat-card-icon ic-blue"><i class="bi bi-archive-fill"></i></div>
            <div class="stat-card-label">Total Backups</div>
            <div class="stat-card-value"><?php echo count($backups); ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="stat-card">
            <div class="stat-card-icon ic-green"><i class="bi bi-shield-check"></i></div>
            <div class="stat-card-label">Verified</div>
            <div class="stat-card-value"><?php echo count(array_filter($backups ?: [], fn($b) => !empty($b['checksum']))); ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="stat-card">
            <div class="stat-card-icon ic-amber"><i class="bi bi-calendar3"></i></div>
            <div class="stat-card-label">Latest Backup</div>
            <div class="stat-card-value" style="font-size:1rem;line-height:1.4;">
                <?php echo !empty($backups[0]['created_at']) ? date('M j, Y', strtotime($backups[0]['created_at'])) : '—'; ?>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="stat-card">
            <div class="stat-card-icon ic-purple"><i class="bi bi-hdd"></i></div>
            <div class="stat-card-label">Total Size</div>
            <div class="stat-card-value" style="font-size:1rem;line-height:1.4;">
                <?php
                    $totalSize = array_sum(array_column($backups ?: [], 'file_size'));
                    echo $totalSize > 1048576 ? round($totalSize/1048576, 2).' MB' : round($totalSize/1024, 1).' KB';
                ?>
            </div>
        </div>
    </div>
</div>

<!-- Action Cards -->
<div class="row g-3 mb-4">
    <!-- Create Backup -->
    <div class="col-lg-6">
        <div class="dash-card h-100">
            <div class="dash-card-header">
                <h6 class="dash-card-title"><i class="bi bi-database-add"></i> Create Backup</h6>
            </div>
            <div class="dash-card-body">
                <p style="font-size:.84rem;color:#64748b;margin-bottom:16px;">Create a full database backup including all records, payments, and user data. A SHA-256 checksum will be generated for integrity verification.</p>
                <form method="POST">
                    <button type="submit" name="create_backup"
                            class="btn btn-primary fw-bold"
                            style="background:#6366f1;border-color:#6366f1;border-radius:10px;"
                            onclick="return confirm('Create a new backup now?');">
                        <i class="bi bi-database-add me-2"></i>Create New Backup
                    </button>
                </form>
            </div>
        </div>
    </div>

    <!-- Restore Backup -->
    <div class="col-lg-6">
        <div class="dash-card h-100">
            <div class="dash-card-header">
                <h6 class="dash-card-title"><i class="bi bi-database-up" style="color:#f59e0b;"></i> Restore from File</h6>
            </div>
            <div class="dash-card-body">
                <div class="alert" style="background:#fef3c7;border:1px solid #fde68a;border-radius:10px;font-size:.8rem;padding:.75rem 1rem;margin-bottom:14px;">
                    <i class="bi bi-exclamation-triangle-fill text-warning me-2"></i>
                    <strong>Warning:</strong> Restoring will replace ALL current data. This cannot be undone!
                </div>
                <form method="POST" enctype="multipart/form-data">
                    <div class="mb-3">
                        <label class="form-label">Select Backup File (.sql)</label>
                        <div class="upload-zone" onclick="document.getElementById('backup_file').click();">
                            <i class="bi bi-cloud-arrow-up"></i>
                            <p class="mt-2 mb-0" style="font-size:.8rem;color:#64748b;">Click to choose a .sql file</p>
                            <input type="file" class="d-none" id="backup_file" name="backup_file" accept=".sql" required
                                   onchange="document.querySelector('.upload-zone p').textContent = this.files[0]?.name || 'Click to choose a .sql file';">
                        </div>
                    </div>
                    <button type="submit" name="restore_backup" class="btn btn-warning fw-bold"
                            style="border-radius:10px;"
                            onclick="return confirm('RESTORE from this backup? All current data will be lost!');">
                        <i class="bi bi-arrow-counterclockwise me-2"></i>Restore Database
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Import Old Records -->
<div class="dash-card mb-4">
    <div class="dash-card-header">
        <h6 class="dash-card-title"><i class="bi bi-file-earmark-arrow-up" style="color:#10b981;"></i> Import Old Records</h6>
    </div>
    <div class="dash-card-body">
        <p style="font-size:.84rem;color:#64748b;margin-bottom:16px;">Import old cemetery records from CSV, Excel (.xlsx), or SQL files. The system will automatically validate and prevent duplicate entries based on Lot Number and OR Number.</p>

        <form id="importForm" enctype="multipart/form-data">
            <div class="row g-3 align-items-end">
                <div class="col-md-6">
                    <label class="form-label">Select File to Import</label>
                    <input type="file" class="form-control" id="import_file" name="import_file" accept=".csv,.xlsx,.sql" required>
                    <div class="form-text">Supported: CSV, Excel (.xlsx), SQL</div>
                </div>
                <div class="col-md-3">
                    <button type="button" class="btn btn-outline-info w-100 fw-bold" onclick="previewImport()" style="border-radius:10px;">
                        <i class="bi bi-eye me-1"></i>Preview
                    </button>
                </div>
                <div class="col-md-3">
                    <button type="button" class="btn btn-success w-100 fw-bold" id="importBtn" disabled
                            onclick="confirmImport()" style="border-radius:10px;">
                        <i class="bi bi-upload me-1"></i>Import
                    </button>
                </div>
            </div>
        </form>

        <div id="previewSection" class="mt-4" style="display:none;">
            <div class="dash-card-header px-0" style="border-top:1px solid #f1f5f9;margin-top:16px;">
                <span style="font-size:.82rem;font-weight:700;color:#1e293b;">
                    <i class="bi bi-table me-1"></i>Data Preview
                </span>
                <span class="badge bg-secondary" id="totalRowsBadge">0 rows</span>
            </div>
            <div class="table-wrap mt-2" style="max-height:280px;overflow-y:auto;">
                <table class="dash-table" id="previewTable">
                    <thead><tr id="previewHeader"></tr></thead>
                    <tbody id="previewBody"></tbody>
                </table>
            </div>
            <div id="duplicateWarnings" class="mt-3" style="display:none;">
                <div class="alert" style="background:#fef3c7;border:1px solid #fde68a;border-radius:10px;font-size:.8rem;">
                    <i class="bi bi-exclamation-triangle-fill text-warning me-2"></i>
                    <strong>Duplicate Warnings:</strong>
                    <ul class="mb-0 mt-2" id="warningList"></ul>
                </div>
            </div>
        </div>
        <div id="importMessage" class="mt-3"></div>
    </div>
</div>

<!-- Scheduled Backup Settings -->
<div class="dash-card mb-4">
    <div class="dash-card-header">
        <h6 class="dash-card-title"><i class="bi bi-clock"></i> Scheduled Backup Configuration</h6>
    </div>
    <div class="dash-card-body">
        <form method="POST" class="row g-3">
            <div class="col-md-4">
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" id="scheduled_enabled" name="scheduled_enabled"
                           <?php echo !empty($scheduleConfig['enabled']) ? 'checked' : ''; ?>>
                    <label class="form-check-label fw-bold" for="scheduled_enabled">Enable Scheduled Backup</label>
                </div>
            </div>
            <div class="col-md-4">
                <label class="form-label">Frequency</label>
                <select class="form-select" id="backup_frequency" name="backup_frequency" style="border-radius:10px;">
                    <option value="daily"   <?php echo ($scheduleConfig['frequency'] ?? '') === 'daily'   ? 'selected' : ''; ?>>Daily</option>
                    <option value="weekly"  <?php echo ($scheduleConfig['frequency'] ?? '') === 'weekly'  ? 'selected' : ''; ?>>Weekly</option>
                    <option value="monthly" <?php echo ($scheduleConfig['frequency'] ?? '') === 'monthly' ? 'selected' : ''; ?>>Monthly</option>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label">Time</label>
                <input type="time" class="form-control" name="backup_time" value="<?php echo $scheduleConfig['time'] ?? '00:00'; ?>" style="border-radius:10px;">
            </div>
            <div class="col-12">
                <div class="alert" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;font-size:.8rem;">
                    <i class="bi bi-terminal me-2"></i>Cron job:
                    <code>0 0 * * * curl -s <?php echo (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS']==='on'?'https':'http').'://'.$_SERVER['HTTP_HOST']; ?>/api/cron_backup.php</code>
                </div>
            </div>
            <div class="col-12">
                <button type="submit" name="save_schedule" class="btn btn-outline-secondary fw-bold" style="border-radius:10px;">
                    <i class="bi bi-save me-1"></i>Save Schedule Settings
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Backup History -->
<div class="dash-card mb-4">
    <div class="dash-card-header">
        <h6 class="dash-card-title"><i class="bi bi-clock-history"></i> Backup History</h6>
        <span class="badge" style="background:#f0f4ff;color:#6366f1;font-size:.7rem;font-weight:700;"><?php echo count($backups); ?> backups</span>
    </div>
    <div class="table-wrap">
        <table class="dash-table">
            <thead>
                <tr>
                    <th>Backup Name</th>
                    <th>Created By</th>
                    <th>Size</th>
                    <th>Integrity</th>
                    <th>Created</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($backups)): ?>
                    <?php foreach ($backups as $backup): ?>
                    <tr>
                        <td>
                            <i class="bi bi-file-earmark-zip me-1" style="color:#6366f1;"></i>
                            <code style="font-size:.72rem;color:#475569;"><?php echo htmlspecialchars($backup['backup_name']); ?></code>
                        </td>
                        <td><?php echo htmlspecialchars($backup['created_by_email']); ?></td>
                        <td><?php echo number_format($backup['file_size'] / 1024, 2); ?> KB</td>
                        <td>
                            <?php if (!empty($backup['checksum'])): ?>
                                <span class="badge badge-verify"><i class="bi bi-shield-check me-1"></i>Verified</span>
                            <?php else: ?>
                                <span class="badge badge-unverify"><i class="bi bi-shield-exclamation me-1"></i>Unverified</span>
                            <?php endif; ?>
                        </td>
                        <td style="font-size:.78rem;"><?php echo !empty($backup['created_at']) ? date('M j, Y g:i A', strtotime($backup['created_at'])) : '—'; ?></td>
                        <td>
                            <div style="display:flex;gap:4px;flex-wrap:nowrap;">
                                <a href="<?php echo htmlspecialchars($backup['file_path']); ?>" class="act-btn act-dl" download title="Download">
                                    <i class="bi bi-download"></i> Download
                                </a>
                                <form method="POST" class="d-inline" onsubmit="return confirm('Verify backup integrity?');">
                                    <input type="hidden" name="backup_id" value="<?php echo $backup['id']; ?>">
                                    <button type="submit" name="verify_backup" class="act-btn act-verify">
                                        <i class="bi bi-shield-check"></i> Verify
                                    </button>
                                </form>
                                <form method="POST" class="d-inline" onsubmit="return confirm('RESTORE from this backup? All current data will be LOST!');">
                                    <input type="hidden" name="backup_id" value="<?php echo $backup['id']; ?>">
                                    <button type="submit" name="restore_from_history" class="act-btn act-restore">
                                        <i class="bi bi-arrow-counterclockwise"></i> Restore
                                    </button>
                                </form>
                                <form method="POST" class="d-inline" onsubmit="return confirm('DELETE this backup permanently?');">
                                    <input type="hidden" name="backup_id" value="<?php echo $backup['id']; ?>">
                                    <button type="submit" name="delete_backup" class="act-btn act-del">
                                        <i class="bi bi-trash"></i> Delete
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                <tr>
                    <td colspan="6" class="text-center py-5">
                        <i class="bi bi-archive" style="font-size:2.5rem;color:#cbd5e1;display:block;margin-bottom:12px;"></i>
                        <span class="text-muted">No backups available. Create your first backup above.</span>
                    </td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Import JS -->
<script>
let previewData = null, previewHeaders = null;

function previewImport() {
    const fileInput = document.getElementById('import_file');
    const file = fileInput.files[0];
    if (!file) { showMessage('Please select a file first.', 'warning'); return; }
    const formData = new FormData();
    formData.append('action', 'preview');
    formData.append('import_file', file);
    const btn = event.target;
    const orig = btn.innerHTML;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Processing...';
    btn.disabled = true;
    fetch('../api/import_records.php', { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        btn.innerHTML = orig; btn.disabled = false;
        if (data.success) {
            previewData = data.data; previewHeaders = data.headers;
            displayPreview(data.headers, data.data, data.total_rows);
            if (data.duplicate_warnings?.length > 0) displayWarnings(data.duplicate_warnings);
            document.getElementById('importBtn').disabled = false;
        } else {
            showMessage(data.error, 'danger');
            document.getElementById('previewSection').style.display = 'none';
            document.getElementById('importBtn').disabled = true;
        }
    })
    .catch(err => { btn.innerHTML = orig; btn.disabled = false; showMessage('Error: ' + err.message, 'danger'); });
}

function displayPreview(headers, data, totalRows) {
    const hRow = document.getElementById('previewHeader');
    const bRow = document.getElementById('previewBody');
    hRow.innerHTML = ''; bRow.innerHTML = '';
    headers.forEach(h => { const th = document.createElement('th'); th.textContent = h; hRow.appendChild(th); });
    data.forEach(row => {
        const tr = document.createElement('tr');
        row.forEach(cell => { const td = document.createElement('td'); td.textContent = cell || '-'; tr.appendChild(td); });
        bRow.appendChild(tr);
    });
    document.getElementById('totalRowsBadge').textContent = totalRows + ' rows';
    document.getElementById('previewSection').style.display = 'block';
}

function displayWarnings(warnings) {
    const list = document.getElementById('warningList');
    list.innerHTML = '';
    warnings.forEach(w => { const li = document.createElement('li'); li.textContent = w; list.appendChild(li); });
    document.getElementById('duplicateWarnings').style.display = 'block';
}

function confirmImport() {
    if (!previewData?.length) { showMessage('No data to import. Preview the file first.', 'warning'); return; }
    if (!confirm('Import these records into the database?')) return;
    const formData = new FormData();
    formData.append('action', 'import');
    formData.append('import_file', document.getElementById('import_file').files[0]);
    const btn = document.getElementById('importBtn');
    const orig = btn.innerHTML;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Importing...';
    btn.disabled = true;
    fetch('../api/import_records.php', { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        btn.innerHTML = orig; btn.disabled = false;
        if (data.success) {
            let msg = '<strong>Records successfully imported!</strong><br>Imported: ' + data.imported + '<br>Skipped: ' + data.skipped;
            if (data.duplicates > 0) msg += '<br>Duplicates: ' + data.duplicates;
            showMessage(msg, 'success');
            document.getElementById('importForm').reset();
            document.getElementById('previewSection').style.display = 'none';
            document.getElementById('duplicateWarnings').style.display = 'none';
            document.getElementById('importBtn').disabled = true;
            previewData = previewHeaders = null;
        } else { showMessage(data.error, 'danger'); }
    })
    .catch(err => { btn.innerHTML = orig; btn.disabled = false; showMessage('Error: ' + err.message, 'danger'); });
}

function showMessage(msg, type) {
    document.getElementById('importMessage').innerHTML =
        '<div class="alert alert-' + type + ' alert-dismissible fade show" style="border-radius:10px;">' +
        msg + '<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>';
}
</script>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>