<?php
/**
 * Admin - Audit Logs
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Audit Logs';
$pageDescription = '';

$logs = getAuditLogs(100);
?>

<?php include_once __DIR__ . '/../templates/header.php'; ?>

<!-- Page Header - Compact -->
<div class="page-header-compact">
    <div>
        <h4 class="page-header-title">Audit Logs</h4>
    </div>
    <span class="badge bg-secondary"><?php echo count($logs); ?> entries</span>
</div>

<div class="card">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Date & Time</th>
                        <th>User</th>
                        <th>Role</th>
                        <th>Action</th>
                        <th>Description</th>
                        <th>IP Address</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($logs)): ?>
                    <?php foreach ($logs as $log): ?>
                    <tr>
                        <td><?php echo formatDateTime($log['created_at']); ?></td>
                        <td><?php echo htmlspecialchars($log['email']); ?></td>
                        <td><span class="badge bg-<?php echo $log['role'] === 'admin' ? 'primary' : 'info'; ?>"><?php echo ucfirst($log['role']); ?></span></td>
                        <td><?php echo htmlspecialchars($log['action']); ?></td>
                        <td><?php echo htmlspecialchars($log['description']); ?></td>
                        <td><small class="text-muted"><?php echo htmlspecialchars($log['ip_address']); ?></small></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php else: ?>
                    <tr>
                        <td colspan="6" class="text-center text-muted py-4">No audit logs available</td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>
