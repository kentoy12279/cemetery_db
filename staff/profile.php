<?php
/**
 * Staff - My Profile
 */
require_once __DIR__ . '/templates/auth_guard.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

$pageTitle  = 'My Profile';
$error      = '';
$success    = '';
$userId     = (int)$_SESSION['user_id'];

// Fetch current staff data
$db->query("SELECT * FROM users WHERE id = :id AND role = 'staff'");
$db->bind(':id', $userId);
$staffUser = $db->single();

if (!$staffUser) {
    session_destroy();
    header('Location: ../login.php');
    exit;
}

// Count contributions
$db->query("SELECT COUNT(*) as cnt FROM cemetery_records WHERE created_by = :id");
$db->bind(':id', $userId);
$recordCount = (int)($db->single()['cnt'] ?? 0);

$db->query("SELECT COUNT(*) as cnt FROM payments WHERE created_by = :id");
$db->bind(':id', $userId);
$paymentCount = (int)($db->single()['cnt'] ?? 0);

// Handle profile update
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'update_profile') {
        $name  = sanitize($_POST['name']  ?? '');
        $email = sanitize($_POST['email'] ?? '');
        $phone = sanitize($_POST['phone'] ?? '');

        if (empty($name) || empty($email)) {
            $error = 'Name and Email are required.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address.';
        } else {
            // Check email uniqueness (excluding self)
            $db->query("SELECT id FROM users WHERE email = :email AND id != :id");
            $db->bind(':email', $email); $db->bind(':id', $userId);
            if ($db->single()) {
                $error = 'That email is already in use by another account.';
            } else {
                $db->query("UPDATE users SET name = :name, email = :email, phone = :phone WHERE id = :id");
                $db->bind(':name', $name); $db->bind(':email', $email);
                $db->bind(':phone', $phone ?: null); $db->bind(':id', $userId);
                $db->execute();
                $_SESSION['email'] = $email;
                $_SESSION['name']  = $name;
                logAudit($userId, 'update_profile', 'Staff updated profile info');
                $success = 'Profile updated successfully!';
                $staffUser['name']  = $name;
                $staffUser['email'] = $email;
                $staffUser['phone'] = $phone;
            }
        }
    }

    if ($action === 'change_password') {
        $currentPw = $_POST['current_password'] ?? '';
        $newPw     = $_POST['new_password']     ?? '';
        $confirmPw = $_POST['confirm_password'] ?? '';

        if (empty($currentPw) || empty($newPw) || empty($confirmPw)) {
            $error = 'All password fields are required.';
        } elseif (!password_verify($currentPw, $staffUser['password'])) {
            $error = 'Current password is incorrect.';
        } elseif ($newPw !== $confirmPw) {
            $error = 'New passwords do not match.';
        } elseif (strlen($newPw) < 8) {
            $error = 'New password must be at least 8 characters long.';
        } else {
            $hashed = password_hash($newPw, PASSWORD_DEFAULT);
            $db->query("UPDATE users SET password = :pw WHERE id = :id");
            $db->bind(':pw', $hashed); $db->bind(':id', $userId);
            $db->execute();
            logAudit($userId, 'change_password', 'Staff changed password');
            $success = 'Password changed successfully!';
        }
    }
}

include_once __DIR__ . '/templates/header.php';
$initial = strtoupper(substr($staffUser['name'] ?: $staffUser['email'], 0, 1));
?>

<div class="page-header-compact mb-3">
    <div>
        <h4 class="page-header-title"><i class="fas fa-user-circle me-2"></i>My Profile</h4>
        <p class="page-header-subtitle mb-0">View and update your account information</p>
    </div>
</div>

<?php if ($error): ?>
<div class="alert alert-danger alert-dismissible fade show">
    <i class="fas fa-exclamation-circle me-2"></i><?php echo $error; ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>
<?php if ($success): ?>
<div class="alert alert-success alert-dismissible fade show">
    <i class="fas fa-check-circle me-2"></i><?php echo $success; ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<div class="row g-4">
    <!-- Profile Card -->
    <div class="col-lg-4">
        <div class="card text-center">
            <div class="card-body py-4">
                <div style="width:90px;height:90px;background:#1e3a5f;border-radius:50%;
                            display:flex;align-items:center;justify-content:center;
                            font-size:36px;font-weight:700;color:#fff;margin:0 auto 16px;">
                    <?php echo $initial; ?>
                </div>
                <h5 class="mb-1"><?php echo htmlspecialchars($staffUser['name'] ?? $staffUser['email']); ?></h5>
                <p class="text-muted small mb-2"><?php echo htmlspecialchars($staffUser['email']); ?></p>
                <span class="badge bg-primary rounded-pill px-3 py-2 mb-3">
                    <i class="fas fa-shield-alt me-1"></i>Staff Member
                </span>
                <div class="row g-2 mt-2">
                    <div class="col-6">
                        <div class="border rounded p-2">
                            <div class="h5 mb-0 fw-bold text-primary"><?php echo $recordCount; ?></div>
                            <div class="small text-muted">Records Added</div>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="border rounded p-2">
                            <div class="h5 mb-0 fw-bold text-success"><?php echo $paymentCount; ?></div>
                            <div class="small text-muted">Payments Added</div>
                        </div>
                    </div>
                </div>
                <div class="mt-3 text-start small">
                    <div class="text-muted mb-1"><i class="fas fa-calendar me-2"></i>Member since: <strong><?php echo date('M Y', strtotime($staffUser['created_at'] ?? 'now')); ?></strong></div>
                    <div class="text-muted"><i class="fas fa-circle me-2 <?php echo $staffUser['status'] === 'active' ? 'text-success' : 'text-danger'; ?>"></i>
                        Status: <strong><?php echo ucfirst($staffUser['status'] ?? 'active'); ?></strong></div>
                </div>
            </div>
        </div>

        <div class="card mt-3">
            <div class="card-header"><div class="card-title"><i class="fas fa-info-circle me-2"></i>Account Info</div></div>
            <div class="card-body small">
                <div class="mb-2"><strong>Role:</strong> <span class="badge bg-primary">Staff</span></div>
                <div class="mb-2"><strong>User ID:</strong> #<?php echo $userId; ?></div>
                <div class="mb-2"><strong>Contact:</strong> <?php echo htmlspecialchars($staffUser['phone'] ?? '—'); ?></div>
                <div class="alert alert-warning mb-0 mt-3 small">
                    <i class="fas fa-lock me-1"></i>Staff cannot access system settings, approve records, or delete data.
                </div>
            </div>
        </div>
    </div>

    <!-- Edit Forms -->
    <div class="col-lg-8">
        <!-- Update Profile -->
        <div class="card mb-4">
            <div class="card-header"><div class="card-title"><i class="fas fa-edit me-2"></i>Update Profile Information</div></div>
            <div class="card-body">
                <form method="POST" action="">
                    <input type="hidden" name="action" value="update_profile">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Full Name <span class="text-danger">*</span></label>
                            <input type="text" name="name" class="form-control" required
                                   value="<?php echo htmlspecialchars($staffUser['name'] ?? ''); ?>"
                                   placeholder="Your full name">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Email Address <span class="text-danger">*</span></label>
                            <input type="email" name="email" class="form-control" required
                                   value="<?php echo htmlspecialchars($staffUser['email']); ?>"
                                   placeholder="your@email.com">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Contact / Phone</label>
                            <input type="text" name="phone" class="form-control"
                                   value="<?php echo htmlspecialchars($staffUser['phone'] ?? ''); ?>"
                                   placeholder="09XX-XXX-XXXX">
                        </div>
                    </div>
                    <div class="mt-3">
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-save me-2"></i>Save Changes
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Change Password -->
        <div class="card">
            <div class="card-header"><div class="card-title"><i class="fas fa-lock me-2"></i>Change Password</div></div>
            <div class="card-body">
                <form method="POST" action="" id="passwordForm">
                    <input type="hidden" name="action" value="change_password">
                    <div class="row g-3">
                        <div class="col-md-12">
                            <label class="form-label">Current Password <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <input type="password" name="current_password" id="curPw" class="form-control" required placeholder="Enter current password">
                                <button type="button" class="btn btn-outline-secondary" onclick="togglePw('curPw', this)"><i class="fas fa-eye"></i></button>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">New Password <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <input type="password" name="new_password" id="newPw" class="form-control" required
                                       placeholder="Min. 8 characters" oninput="checkStrength(this.value)">
                                <button type="button" class="btn btn-outline-secondary" onclick="togglePw('newPw', this)"><i class="fas fa-eye"></i></button>
                            </div>
                            <div class="progress mt-2" style="height:4px;display:none;" id="strengthBar">
                                <div class="progress-bar" id="strengthFill" style="width:0%;transition:width .3s;"></div>
                            </div>
                            <div class="form-text" id="strengthLabel"></div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Confirm New Password <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <input type="password" name="confirm_password" id="confPw" class="form-control" required placeholder="Re-enter new password">
                                <button type="button" class="btn btn-outline-secondary" onclick="togglePw('confPw', this)"><i class="fas fa-eye"></i></button>
                            </div>
                        </div>
                    </div>
                    <div class="mt-3">
                        <button type="submit" class="btn btn-warning">
                            <i class="fas fa-key me-2"></i>Change Password
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
function togglePw(id, btn) {
    const el = document.getElementById(id);
    const icon = btn.querySelector('i');
    if (el.type === 'password') { el.type = 'text'; icon.className = 'fas fa-eye-slash'; }
    else                        { el.type = 'password'; icon.className = 'fas fa-eye'; }
}
function checkStrength(pw) {
    const bar  = document.getElementById('strengthBar');
    const fill = document.getElementById('strengthFill');
    const lbl  = document.getElementById('strengthLabel');
    bar.style.display = pw.length ? 'flex' : 'none';
    let score = 0;
    if (pw.length >= 8) score++;
    if (/[A-Z]/.test(pw)) score++;
    if (/[0-9]/.test(pw)) score++;
    if (/[^A-Za-z0-9]/.test(pw)) score++;
    const colors = ['#EF4444','#F59E0B','#3B82F6','#22C55E'];
    const labels = ['Weak','Fair','Good','Strong'];
    fill.style.width  = (score * 25) + '%';
    fill.style.background = colors[score-1] || '#EF4444';
    lbl.textContent   = pw.length ? labels[score-1] || 'Weak' : '';
    lbl.style.color   = colors[score-1] || '#EF4444';
}
</script>

<?php include_once __DIR__ . '/templates/footer.php'; ?>