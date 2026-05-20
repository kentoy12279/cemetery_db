<?php
/**
 * Staff — My Profile
 * Styled to match admin panel.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireStaff();

$pageTitle = 'My Profile';
global $db;

$userId  = getCurrentUserId();
$user    = getUserById($userId);

if (!$user) {
    header('Location: dashboard.php');
    exit;
}

$errors   = [];
$success  = '';
$tab      = $_GET['tab'] ?? 'profile';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (isset($_POST['update_profile'])) {
        $name  = sanitize($_POST['name']  ?? '');
        $email = sanitize($_POST['email'] ?? '');

        if (empty($name))                $errors[] = 'Full name is required.';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'A valid email address is required.';

        if (empty($errors)) {
            // Check email uniqueness (exclude self)
            $db->query("SELECT id FROM users WHERE email=:email AND id!=:uid LIMIT 1");
            $db->bind(':email', $email);
            $db->bind(':uid',   $userId);
            $dup = $db->single();
            if ($dup) {
                $errors[] = 'That email is already in use by another account.';
            } else {
                $db->query("UPDATE users SET name=:name, email=:email WHERE id=:id");
                $db->bind(':name',  $name);
                $db->bind(':email', $email);
                $db->bind(':id',    $userId);
                if ($db->execute()) {
                    $_SESSION['user_email'] = $email;
                    $success = 'Profile updated successfully!';
                    $user    = getUserById($userId);
                    logAudit($userId, 'update_profile', "Updated name/email");
                } else {
                    $errors[] = 'Failed to update profile. Please try again.';
                }
            }
        }
        $tab = 'profile';
    }

    if (isset($_POST['change_password'])) {
        $current = $_POST['current_password'] ?? '';
        $new     = $_POST['new_password']     ?? '';
        $confirm = $_POST['confirm_password'] ?? '';

        if (!verifyPassword($current, $user['password'])) {
            $errors[] = 'Current password is incorrect.';
        } elseif (strlen($new) < 6) {
            $errors[] = 'New password must be at least 6 characters.';
        } elseif ($new !== $confirm) {
            $errors[] = 'New passwords do not match.';
        }

        if (empty($errors)) {
            $hashed = hashPassword($new);
            $db->query("UPDATE users SET password=:pw WHERE id=:id");
            $db->bind(':pw', $hashed);
            $db->bind(':id', $userId);
            if ($db->execute()) {
                $success = 'Password changed successfully!';
                logAudit($userId, 'change_password', 'Changed own password');
            } else {
                $errors[] = 'Failed to change password.';
            }
        }
        $tab = 'password';
    }
}

$name     = $user['name']       ?? '';
$email    = $user['email']      ?? '';
$role     = $user['role']       ?? 'staff';
$status   = $user['status']     ?? 'active';
$created  = $user['created_at'] ?? null;
$initials = strtoupper(mb_substr($name, 0, 1))
          . (strpos($name, ' ') !== false
              ? strtoupper(mb_substr(substr($name, strpos($name, ' ') + 1), 0, 1))
              : '');

// My activity counts
$db->query("SELECT COUNT(*) as c FROM payments WHERE created_by=:uid AND status='confirmed'");
$db->bind(':uid', $userId);
$myConfirmed = (int)($db->single()['c'] ?? 0);

$db->query("SELECT COUNT(*) as c FROM payments WHERE created_by=:uid AND status='pending'");
$db->bind(':uid', $userId);
$myPending = (int)($db->single()['c'] ?? 0);

$db->query("SELECT COUNT(*) as c FROM cemetery_records WHERE created_by=:uid");
$db->bind(':uid', $userId);
$myRecords = (int)($db->single()['c'] ?? 0);
?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<style>
.profile-banner {
    background:linear-gradient(135deg,#059669 0%,#047857 60%,#065f46 100%);
    border-radius:16px; padding:2rem; margin-bottom:1.5rem; color:#fff; position:relative; overflow:hidden;
}
.profile-banner::after {
    content:''; position:absolute; right:-40px; top:-40px;
    width:200px; height:200px; border-radius:50%; background:rgba(255,255,255,.06);
}
.profile-avatar {
    width:80px; height:80px; border-radius:50%;
    background:rgba(255,255,255,.2); border:3px solid rgba(255,255,255,.4);
    display:flex; align-items:center; justify-content:center;
    font-size:2rem; font-weight:900; color:#fff; flex-shrink:0;
}
.profile-banner h3 { color:#fff; margin:0; font-weight:800; }
.profile-banner p  { color:rgba(255,255,255,.8); margin:0; font-size:.85rem; }
.role-chip {
    background:rgba(255,255,255,.2); border:1px solid rgba(255,255,255,.35);
    color:#fff; border-radius:10px; padding:2px 12px;
    font-size:.72rem; font-weight:700; text-transform:uppercase; letter-spacing:.05em;
}
.stat-box {
    background:rgba(255,255,255,.15); border:1px solid rgba(255,255,255,.25);
    border-radius:10px; padding:.6rem 1.2rem; text-align:center;
}
.stat-box .sv { font-size:1.4rem; font-weight:900; line-height:1; }
.stat-box .sl { font-size:.7rem; opacity:.8; }

.profile-card { border-radius:14px; border:1px solid #e2e8f0; box-shadow:0 2px 12px rgba(0,0,0,.06); }
.profile-nav .nav-link { border-radius:8px; font-weight:600; font-size:.85rem; color:#374151; }
.profile-nav .nav-link.active { background:#059669; color:#fff; }

.form-floating label { font-size:.85rem; }
</style>

<div class="container-fluid px-4">

<!-- Profile Banner -->
<div class="profile-banner mt-3">
    <div class="d-flex align-items-center gap-3 flex-wrap">
        <div class="profile-avatar"><?= htmlspecialchars($initials ?: '?') ?></div>
        <div class="flex-grow-1">
            <h3><?= htmlspecialchars($name) ?></h3>
            <p><?= htmlspecialchars($email) ?></p>
            <div class="d-flex gap-2 mt-2 flex-wrap align-items-center">
                <span class="role-chip"><?= htmlspecialchars($role) ?></span>
                <span class="role-chip" style="<?= $status === 'active' ? 'background:rgba(16,185,129,.3)' : 'background:rgba(239,68,68,.25)' ?>">
                    <?= $status === 'active' ? '✅' : '⚫' ?> <?= ucfirst($status) ?>
                </span>
                <?php if ($created): ?>
                <span style="font-size:.72rem;color:rgba(255,255,255,.7);">
                    Member since <?= date('M j, Y', strtotime($created)) ?>
                </span>
                <?php endif; ?>
            </div>
        </div>
        <div class="d-flex gap-3 flex-wrap">
            <div class="stat-box">
                <div class="sv"><?= number_format($myRecords) ?></div>
                <div class="sl">Records Added</div>
            </div>
            <div class="stat-box">
                <div class="sv"><?= number_format($myConfirmed) ?></div>
                <div class="sl">Payments Confirmed</div>
            </div>
            <div class="stat-box">
                <div class="sv"><?= number_format($myPending) ?></div>
                <div class="sl">Pending Approval</div>
            </div>
        </div>
    </div>
</div>

<?php if (!empty($success)): ?>
<div class="alert alert-success alert-dismissible fade show mb-3" style="border-radius:10px;">
    <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($success) ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>
<?php if (!empty($errors)): ?>
<div class="alert alert-danger alert-dismissible fade show mb-3" style="border-radius:10px;">
    <i class="bi bi-exclamation-triangle-fill me-2"></i>
    <ul class="mb-0 mt-1">
        <?php foreach ($errors as $e): ?><li><?= htmlspecialchars($e) ?></li><?php endforeach; ?>
    </ul>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<div class="row g-4">

    <!-- Left Nav -->
    <div class="col-lg-3">
        <div class="card profile-card">
            <div class="card-body p-3">
                <nav class="nav flex-column gap-1 profile-nav">
                    <a class="nav-link d-flex align-items-center gap-2 <?= $tab==='profile'?'active':'' ?>"
                       href="?tab=profile">
                        <i class="bi bi-person-circle"></i> Profile Info
                    </a>
                    <a class="nav-link d-flex align-items-center gap-2 <?= $tab==='password'?'active':'' ?>"
                       href="?tab=password">
                        <i class="bi bi-shield-lock"></i> Change Password
                    </a>
                    <hr class="my-2">
                    <a class="nav-link d-flex align-items-center gap-2 text-danger"
                       href="../auth/logout.php"
                       onclick="return confirm('Are you sure you want to logout?')">
                        <i class="bi bi-box-arrow-right"></i> Logout
                    </a>
                </nav>
            </div>
        </div>

        <!-- Security Note -->
        <div class="card profile-card mt-3">
            <div class="card-body text-center py-4">
                <i class="bi bi-shield-check fs-2 text-success d-block mb-2"></i>
                <h6 class="mb-1">Account Security</h6>
                <small class="text-muted">Your account uses strong password hashing. Change your password regularly for best security.</small>
            </div>
        </div>
    </div>

    <!-- Right Panel -->
    <div class="col-lg-9">

        <?php if ($tab === 'profile'): ?>
        <div class="card profile-card">
            <div class="card-header py-3 px-4" style="background:#f8fafc;border-radius:14px 14px 0 0;">
                <h6 class="mb-0 fw-bold"><i class="bi bi-person-fill me-2 text-success"></i>Profile Information</h6>
            </div>
            <div class="card-body p-4">
                <form method="POST">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Full Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="name"
                                   value="<?= htmlspecialchars($_POST['name'] ?? $name) ?>"
                                   placeholder="Your full name" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Email Address <span class="text-danger">*</span></label>
                            <input type="email" class="form-control" name="email"
                                   value="<?= htmlspecialchars($_POST['email'] ?? $email) ?>"
                                   placeholder="your@email.com" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Role</label>
                            <input type="text" class="form-control bg-light" value="<?= ucfirst(htmlspecialchars($role)) ?>" readonly>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Account Status</label>
                            <input type="text" class="form-control bg-light"
                                   value="<?= ucfirst(htmlspecialchars($status)) ?>" readonly>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Member Since</label>
                            <input type="text" class="form-control bg-light"
                                   value="<?= $created ? date('F j, Y', strtotime($created)) : '—' ?>" readonly>
                        </div>
                    </div>
                    <div class="d-flex gap-2 mt-4">
                        <button type="submit" name="update_profile" class="btn btn-success fw-bold px-4">
                            <i class="bi bi-save me-1"></i>Save Changes
                        </button>
                        <a href="dashboard.php" class="btn btn-outline-secondary">Cancel</a>
                    </div>
                </form>
            </div>
        </div>

        <?php elseif ($tab === 'password'): ?>
        <div class="card profile-card">
            <div class="card-header py-3 px-4" style="background:#f8fafc;border-radius:14px 14px 0 0;">
                <h6 class="mb-0 fw-bold"><i class="bi bi-shield-lock me-2 text-success"></i>Change Password</h6>
            </div>
            <div class="card-body p-4">
                <form method="POST">
                    <div class="row g-3">
                        <div class="col-md-12">
                            <label class="form-label fw-bold">Current Password <span class="text-danger">*</span></label>
                            <input type="password" class="form-control" name="current_password" required
                                   placeholder="Enter your current password">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">New Password <span class="text-danger">*</span></label>
                            <input type="password" class="form-control" name="new_password"
                                   minlength="6" required placeholder="Min. 6 characters">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Confirm New Password <span class="text-danger">*</span></label>
                            <input type="password" class="form-control" name="confirm_password"
                                   minlength="6" required placeholder="Repeat new password">
                        </div>
                    </div>
                    <div class="alert alert-info mt-3 p-2 px-3" style="font-size:.82rem;border-radius:8px;">
                        <i class="bi bi-info-circle me-1"></i>
                        Password must be at least 6 characters. After a successful change, please log in again.
                    </div>
                    <div class="d-flex gap-2 mt-3">
                        <button type="submit" name="change_password" class="btn btn-success fw-bold px-4">
                            <i class="bi bi-key me-1"></i>Change Password
                        </button>
                        <a href="?tab=profile" class="btn btn-outline-secondary">Cancel</a>
                    </div>
                </form>
            </div>
        </div>
        <?php endif; ?>

    </div>
</div>

</div>

<?php include __DIR__ . '/../templates/footer.php'; ?>