<?php
/**
 * Admin - Staff Approval
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Staff Approval';
$pageDescription = '';

$error = '';
$success = '';

// Handle approval/rejection
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $userId = (int)$_POST['user_id'];
    $action = $_POST['action'] ?? '';
    
    // Validate user_id
    if ($userId <= 0) {
        $error = 'Invalid user ID';
    } else {
        try {
            // First verify the user exists
            $db->query("SELECT id, email, status FROM users WHERE id = :id AND role = 'staff'");
            $db->bind(':id', $userId);
            $user = $db->single();
            
            if (!$user) {
                $error = 'Staff user not found';
            } else {
                $db->beginTransaction();
                
                if ($action === 'approve') {
                    // Update user status
                    $db->query("UPDATE users SET status = 'active' WHERE id = :id");
                    $db->bind(':id', $userId);
                    $db->execute();
                    
                    // Try to update staff_approvals table if it exists
                    try {
                        $db->query("UPDATE staff_approvals SET status = 'approved', approved_by = :approved_by, approved_at = NOW() WHERE user_id = :user_id");
                        $db->bind(':approved_by', $_SESSION['user_id']);
                        $db->bind(':user_id', $userId);
                        $db->execute();
                    } catch (Exception $e) {
                        // Staff_approvals table might not exist or have no record - continue anyway
                        error_log("Staff approvals update skipped: " . $e->getMessage());
                    }
                    
                    logAudit($_SESSION['user_id'], 'approve_staff', "Approved staff user ID: $userId ({$user['email']})");
                    $success = 'Staff account approved successfully!';
                } elseif ($action === 'reject') {
                    $db->query("UPDATE users SET status = 'rejected' WHERE id = :id");
                    $db->bind(':id', $userId);
                    $db->execute();
                    
                    // Try to update staff_approvals table if it exists
                    try {
                        $db->query("UPDATE staff_approvals SET status = 'rejected', approved_by = :approved_by, approved_at = NOW() WHERE user_id = :user_id");
                        $db->bind(':approved_by', $_SESSION['user_id']);
                        $db->bind(':user_id', $userId);
                        $db->execute();
                    } catch (Exception $e) {
                        // Staff_approvals table might not exist or have no record - continue anyway
                        error_log("Staff approvals update skipped: " . $e->getMessage());
                    }
                    
                    logAudit($_SESSION['user_id'], 'reject_staff', "Rejected staff user ID: $userId ({$user['email']})");
                    $success = 'Staff account rejected.';
                } elseif ($action === 'delete') {
                    // Delete the user and all related records
                    $db->query("DELETE FROM users WHERE id = :id");
                    $db->bind(':id', $userId);
                    $db->execute();
                    
                    logAudit($_SESSION['user_id'], 'delete_staff', "Deleted staff user ID: $userId ({$user['email']})");
                    $success = 'Staff account deleted successfully!';
                } else {
                    $error = 'Invalid action';
                }
                
                $db->commit();
            }
        } catch (Exception $e) {
            if (isset($db) && $db) {
                $db->rollback();
            }
            // Log the actual error for debugging
            error_log("Staff approval error: " . $e->getMessage());
            $error = 'Failed to process request: ' . $e->getMessage();
        }
    }
}

// Get pending approvals
$pendingStaff = getPendingStaffApprovals();
?>

<?php include_once __DIR__ . '/../templates/header.php'; ?>

<!-- Page Header - Compact -->
<div class="page-header-compact">
    <div>
        <h4 class="page-header-title">Staff Approval</h4>
    </div>
    <span class="badge bg-warning"><?php echo count($pendingStaff); ?> pending</span>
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

<div class="card">
    <div class="card-header">
        <h5 class="mb-0">Pending Staff Approvals (<?php echo count($pendingStaff); ?>)</h5>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Email</th>
                        <th>Role</th>
                        <th>Status</th>
                        <th>Registered Date</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($pendingStaff)): ?>
                    <?php foreach ($pendingStaff as $staff): ?>
                    <tr>
                        <td><?php echo htmlspecialchars($staff['email']); ?></td>
                        <td><span class="badge bg-info">Staff</span></td>
                        <td><span class="badge bg-warning">Pending</span></td>
                        <td><?php echo formatDate($staff['created_at']); ?></td>
                        <td>
                            <form method="POST" class="d-inline">
                                <input type="hidden" name="user_id" value="<?php echo $staff['id']; ?>">
                                <button type="submit" name="action" value="approve" class="btn btn-success btn-sm" onclick="return confirm('Are you sure you want to APPROVE this staff account? This action cannot be undone.');">
                                    <i class="bi bi-check-circle me-1"></i>Approve
                                </button>
                            </form>
                            <form method="POST" class="d-inline">
                                <input type="hidden" name="user_id" value="<?php echo $staff['id']; ?>">
                                <button type="submit" name="action" value="reject" class="btn btn-danger btn-sm" onclick="return confirm('Are you sure you want to REJECT this staff account? This action cannot be undone.');">
                                    <i class="bi bi-x-circle me-1"></i>Reject
                                </button>
                            </form>
                            <form method="POST" class="d-inline">
                                <input type="hidden" name="user_id" value="<?php echo $staff['id']; ?>">
                                <button type="submit" name="action" value="delete" class="btn btn-danger btn-sm" onclick="return confirm('Are you sure you want to DELETE this staff account? This action cannot be undone.');">
                                    <i class="bi bi-trash me-1"></i>Delete
                                </button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php else: ?>
                    <tr>
                        <td colspan="5" class="text-center text-muted py-4">
                            No pending staff approvals
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- All Staff Users -->
<div class="card mt-4">
    <div class="card-header">
        <h5 class="mb-0">All Staff Accounts</h5>
    </div>
    <div class="card-body p-0">
        <?php
        $db->query("SELECT * FROM users WHERE role = 'staff' ORDER BY created_at DESC");
        $allStaff = $db->resultSet();
        ?>
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Email</th>
                        <th>Status</th>
                        <th>Created Date</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($allStaff)): ?>
                    <?php foreach ($allStaff as $staffMember): ?>
                    <tr>
                        <td><?php echo htmlspecialchars($staffMember['email']); ?></td>
                        <td>
                            <?php
                            $statusColors = ['active' => 'success', 'pending' => 'warning', 'locked' => 'danger', 'rejected' => 'secondary'];
                            ?>
                            <span class="badge bg-<?php echo $statusColors[$staffMember['status']] ?? 'secondary'; ?>">
                                <?php echo ucfirst($staffMember['status']); ?>
                            </span>
                        </td>
                        <td><?php echo formatDate($staffMember['created_at']); ?></td>
                        <td>
                            <form method="POST" class="d-inline">
                                <input type="hidden" name="user_id" value="<?php echo $staffMember['id']; ?>">
                                <button type="submit" name="action" value="delete" class="btn btn-danger btn-sm" onclick="return confirm('Are you sure you want to delete this staff account? This action cannot be undone.');">
                                    <i class="bi bi-trash me-1"></i>Delete
                                </button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php else: ?>
                    <tr>
                        <td colspan="4" class="text-center text-muted py-4">No staff accounts</td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>
