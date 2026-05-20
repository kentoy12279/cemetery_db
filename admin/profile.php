<?php
/**
 * Admin - My Profile
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'My Profile';
global $db;

$currentUserId = getCurrentUserId();
$success = '';
$error   = '';

// Fetch user
$db->query("SELECT * FROM users WHERE id = :id");
$db->bind(':id', $currentUserId);
$user = $db->single();

if (!$user) {
    die('User not found.');
}

// Handle profile update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile'])) {
    $name  = trim(sanitize($_POST['name']  ?? ''));
    $email = trim(sanitize($_POST['email'] ?? ''));
    $phone = trim(sanitize($_POST['phone'] ?? ''));

    if (empty($email)) {
        $error = 'Email is required.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } else {
        // Check email uniqueness (excluding self)
        $db->query("SELECT id FROM users WHERE email = :email AND id != :id");
        $db->bind(':email', $email);
        $db->bind(':id',    $currentUserId);
        $existing = $db->single();

        if ($existing) {
            $error = 'That email is already used by another account.';
        } else {
            // Build update — only update name/phone if columns exist
            try {
                $db->query("UPDATE users SET email = :email, updated_at = NOW() WHERE id = :id");
                $db->bind(':email', $email);
                $db->bind(':id',    $currentUserId);
                $db->execute();
            } catch (Exception $e) {}

            // Try to update name if column exists
            try {
                $db->query("UPDATE users SET name = :name WHERE id = :id");
                $db->bind(':name', $name);
                $db->bind(':id',   $currentUserId);
                $db->execute();
            } catch (Exception $e) {}

            // Try to update phone if column exists
            try {
                $db->query("UPDATE users SET phone = :phone WHERE id = :id");
                $db->bind(':phone', $phone);
                $db->bind(':id',    $currentUserId);
                $db->execute();
            } catch (Exception $e) {}

            logAudit($currentUserId, 'update_profile', 'Admin updated their profile');
            $success = 'Profile updated successfully!';

            // Refresh user data
            $db->query("SELECT * FROM users WHERE id = :id");
            $db->bind(':id', $currentUserId);
            $user = $db->single();
        }
    }
}

$adminName  = $user['name']  ?? ($user['email'] ?? 'Admin');
$adminEmail = $user['email'] ?? '';
$adminRole  = $user['role']  ?? 'admin';
$initials   = strtoupper(mb_substr($adminName, 0, 1));
if (strpos($adminName, ' ') !== false) {
    $initials .= strtoupper(mb_substr(substr($adminName, strpos($adminName, ' ') + 1), 0, 1));
}
?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<style>
.profile-hero {
    background: linear-gradient(135deg, #1e3a8a 0%, #2563eb 50%, #7c3aed 100%);
    border-radius: 18px; padding: 2.5rem 2rem;
    color: #fff; text-align: center; margin-bottom: 2rem;
    box-shadow: 0 8px 30px rgba(37,99,235,.3);
}
.profile-avatar {
    width: 90px; height: 90px;
    background: rgba(255,255,255,.2);
    border-radius: 50%; display: flex; align-items: center;
    justify-content: center; font-size: 2.2rem; font-weight: 900;
    color: #fff; margin: 0 auto 1rem;
    border: 3px solid rgba(255,255,255,.4);
}
.profile-card {
    border-radius: 16px; border: 1px solid #e2e8f0;
    box-shadow: 0 4px 20px rgba(0,0,0,.07);
}
.profile-card .card-header {
    background: linear-gradient(90deg, #f5f3ff, #ede9fe);
    border-bottom: 1px solid #ddd6fe; border-radius: 16px 16px 0 0;
    padding: .9rem 1.5rem;
}
.form-label { font-weight: 600; font-size: .84rem; color: #374151; }
.form-control:focus { border-color: #7c3aed; box-shadow: 0 0 0 .2rem rgba(124,58,237,.2); }
</style>

<div class="container-fluid px-4">

<div class="profile-hero mt-3">
    <div class="profile-avatar"><?= htmlspecialchars($initials) ?></div>
    <h3 class="mb-1 fw-bold"><?= htmlspecialchars($adminName) ?></h3>
    <p class="mb-1" style="opacity:.85;"><?= htmlspecialchars($adminEmail) ?></p>
    <span class="badge" style="background:rgba(255,255,255,.25);font-size:.75rem;padding:.4em .9em;border-radius:10px;">
        <?= strtoupper(htmlspecialchars($adminRole)) ?>
    </span>
    <div class="mt-2" style="font-size:.8rem;opacity:.7;">
        Member since <?= !empty($user['created_at']) ? date('F Y', strtotime($user['created_at'])) : 'N/A' ?>
    </div>
</div>

<?php if ($success): ?>
<div class="alert alert-success alert-dismissible fade show mb-3" style="border-radius:10px;border-left:4px solid #059669;">
    <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($success) ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>
<?php if ($error): ?>
<div class="alert alert-danger alert-dismissible fade show mb-3" style="border-radius:10px;border-left:4px solid #dc2626;">
    <i class="bi bi-exclamation-circle-fill me-2"></i><?= htmlspecialchars($error) ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<div class="row g-4">
    <!-- Profile Form -->
    <div class="col-lg-7">
        <div class="card profile-card">
            <div class="card-header">
                <h6 class="mb-0 fw-bold"><i class="bi bi-person-fill me-2" style="color:#7c3aed;"></i>Edit Profile Information</h6>
            </div>
            <div class="card-body p-4">
                <form method="POST">
                    <div class="mb-3">
                        <label class="form-label">Full Name</label>
                        <input type="text" name="name" class="form-control"
                               value="<?= htmlspecialchars($user['name'] ?? '') ?>"
                               placeholder="Enter your full name">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Email Address <span class="text-danger">*</span></label>
                        <input type="email" name="email" class="form-control" required
                               value="<?= htmlspecialchars($user['email'] ?? '') ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Phone Number</label>
                        <input type="text" name="phone" class="form-control"
                               value="<?= htmlspecialchars($user['phone'] ?? '') ?>"
                               placeholder="e.g. 09xx-xxx-xxxx">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Role</label>
                        <input type="text" class="form-control" value="<?= htmlspecialchars(ucfirst($adminRole)) ?>" disabled>
                        <div class="form-text">Role cannot be changed here. Contact your system administrator.</div>
                    </div>
                    <div class="d-flex gap-2">
                        <button type="submit" name="update_profile" value="1"
                                class="btn btn-primary fw-bold"
                                style="background:#7c3aed;border-color:#7c3aed;">
                            <i class="bi bi-save me-1"></i>Save Changes
                        </button>
                        <a href="dashboard.php" class="btn btn-outline-secondary">Cancel</a>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Account Info -->
    <div class="col-lg-5">
        <div class="card profile-card mb-3">
            <div class="card-header">
                <h6 class="mb-0 fw-bold"><i class="bi bi-info-circle me-2" style="color:#2563eb;"></i>Account Info</h6>
            </div>
            <div class="card-body">
                <table class="table table-sm mb-0">
                    <tr>
                        <td class="text-muted fw-semibold" style="font-size:.82rem;">User ID</td>
                        <td><code>#<?= $currentUserId ?></code></td>
                    </tr>
                    <tr>
                        <td class="text-muted fw-semibold" style="font-size:.82rem;">Role</td>
                        <td><span class="badge" style="background:#7c3aed;"><?= htmlspecialchars(ucfirst($adminRole)) ?></span></td>
                    </tr>
                    <tr>
                        <td class="text-muted fw-semibold" style="font-size:.82rem;">Account Status</td>
                        <td><span class="badge bg-success"><?= htmlspecialchars(ucfirst($user['status'] ?? 'active')) ?></span></td>
                    </tr>
                    <tr>
                        <td class="text-muted fw-semibold" style="font-size:.82rem;">Registered</td>
                        <td style="font-size:.82rem;"><?= !empty($user['created_at']) ? date('M j, Y', strtotime($user['created_at'])) : '—' ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted fw-semibold" style="font-size:.82rem;">Last Updated</td>
                        <td style="font-size:.82rem;"><?= !empty($user['updated_at']) ? date('M j, Y g:i A', strtotime($user['updated_at'])) : '—' ?></td>
                    </tr>
                </table>
            </div>
        </div>

        <div class="card profile-card">
            <div class="card-header">
                <h6 class="mb-0 fw-bold"><i class="bi bi-shield-lock me-2" style="color:#dc2626;"></i>Security</h6>
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">Keep your account secure by using a strong password and updating it regularly.</p>
                <a href="change_password.php" class="btn btn-outline-danger w-100 fw-bold">
                    <i class="bi bi-key me-2"></i>Change Password
                </a>
            </div>
        </div>
    </div>
</div>

</div>
<?php include __DIR__ . '/../templates/footer.php'; ?>