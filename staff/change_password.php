<?php
/**
 * Staff - Change Password
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireStaff();

$pageTitle = 'Change Password';
global $db;

$currentUserId = getCurrentUserId();
$success = '';
$error   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $current  = $_POST['current_password']  ?? '';
    $newPass  = $_POST['new_password']       ?? '';
    $confirm  = $_POST['confirm_password']   ?? '';

    // Fetch current hash
    $db->query("SELECT password_hash FROM users WHERE id = :id");
    $db->bind(':id', $currentUserId);
    $user = $db->single();

    if (!$user) {
        $error = 'User not found.';
    } elseif (empty($current) || empty($newPass) || empty($confirm)) {
        $error = 'All fields are required.';
    } elseif (!password_verify($current, $user['password_hash'])) {
        $error = 'Current password is incorrect.';
    } elseif (strlen($newPass) < 8) {
        $error = 'New password must be at least 8 characters.';
    } elseif ($newPass !== $confirm) {
        $error = 'New passwords do not match.';
    } elseif (password_verify($newPass, $user['password_hash'])) {
        $error = 'New password must be different from your current password.';
    } else {
        $hashed = password_hash($newPass, PASSWORD_DEFAULT);
        $db->query("UPDATE users SET password_hash = :pw, updated_at = NOW() WHERE id = :id");
        $db->bind(':pw', $hashed);
        $db->bind(':id', $currentUserId);
        $db->execute();

        logAudit($currentUserId, 'change_password', 'Staff changed their password');
        $success = 'Password changed successfully! Please use your new password next time you log in.';
    }
}
?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<style>
.cp-card {
    max-width: 520px; margin: 2rem auto;
    border-radius: 18px; border: 1px solid #e2e8f0;
    box-shadow: 0 8px 32px rgba(0,0,0,.1);
    overflow: hidden;
}
.cp-header {
    background: linear-gradient(135deg, #065f46, #0d9488);
    padding: 1.8rem; text-align: center; color: #fff;
}
.cp-header .icon { font-size: 2.5rem; margin-bottom: .5rem; }
.cp-header h4 { margin: 0; font-weight: 800; }
.cp-header p  { margin: 0; opacity: .8; font-size: .85rem; }
.cp-body { padding: 2rem; }
.form-label { font-weight: 600; font-size: .85rem; color: #374151; }
.form-control:focus { border-color: #0d9488; box-shadow: 0 0 0 .2rem rgba(13,148,136,.2); }
.btn-primary-staff {
    background: #0d9488; border-color: #0d9488;
}
.btn-primary-staff:hover {
    background: #0f766e; border-color: #0f766e;
}

/* Password strength bar */
.strength-bar { height: 5px; border-radius: 3px; transition: all .3s; background: #e5e7eb; margin-top: 6px; }
.strength-bar .fill { height: 100%; border-radius: 3px; transition: all .3s; }
.strength-text { font-size: .72rem; margin-top: 3px; }

/* Rules checklist */
.rule-item { font-size: .78rem; color: #94a3b8; display: flex; align-items: center; gap: 6px; margin-bottom: 3px; }
.rule-item.pass { color: #059669; }
.rule-item .dot { width: 8px; height: 8px; border-radius: 50%; background: #d1d5db; flex-shrink: 0; }
.rule-item.pass .dot { background: #059669; }
</style>

<div class="container-fluid px-4">
<div class="cp-card mt-4">
    <div class="cp-header">
        <div class="icon">🔐</div>
        <h4>Change Password</h4>
        <p>Update your account password</p>
    </div>
    <div class="cp-body">

        <?php if ($success): ?>
        <div class="alert alert-success d-flex align-items-center gap-2" style="border-radius:10px;">
            <i class="bi bi-check-circle-fill fs-5"></i>
            <div><?= htmlspecialchars($success) ?></div>
        </div>
        <?php elseif ($error): ?>
        <div class="alert alert-danger d-flex align-items-center gap-2" style="border-radius:10px;">
            <i class="bi bi-exclamation-circle-fill fs-5"></i>
            <div><?= htmlspecialchars($error) ?></div>
        </div>
        <?php endif; ?>

        <form method="POST" id="cpForm">
            <div class="mb-3">
                <label class="form-label">Current Password</label>
                <div class="input-group">
                    <input type="password" name="current_password" id="currentPw" class="form-control" required
                           placeholder="Enter current password">
                    <button type="button" class="btn btn-outline-secondary" onclick="togglePw('currentPw', this)">
                        <i class="bi bi-eye"></i>
                    </button>
                </div>
            </div>

            <div class="mb-1">
                <label class="form-label">New Password</label>
                <div class="input-group">
                    <input type="password" name="new_password" id="newPw" class="form-control" required
                           placeholder="Enter new password (min. 8 characters)"
                           oninput="checkStrength(this.value)">
                    <button type="button" class="btn btn-outline-secondary" onclick="togglePw('newPw', this)">
                        <i class="bi bi-eye"></i>
                    </button>
                </div>
                <!-- Strength bar -->
                <div class="strength-bar"><div class="fill" id="strengthFill" style="width:0%;"></div></div>
                <div class="strength-text" id="strengthText"></div>
            </div>

            <!-- Rules -->
            <div class="mb-3 mt-2">
                <div class="rule-item" id="rule-len"><span class="dot"></span> At least 8 characters</div>
                <div class="rule-item" id="rule-upper"><span class="dot"></span> Contains uppercase letter</div>
                <div class="rule-item" id="rule-num"><span class="dot"></span> Contains a number</div>
                <div class="rule-item" id="rule-special"><span class="dot"></span> Contains special character</div>
            </div>

            <div class="mb-4">
                <label class="form-label">Confirm New Password</label>
                <div class="input-group">
                    <input type="password" name="confirm_password" id="confirmPw" class="form-control" required
                           placeholder="Re-enter new password" oninput="checkMatch()">
                    <button type="button" class="btn btn-outline-secondary" onclick="togglePw('confirmPw', this)">
                        <i class="bi bi-eye"></i>
                    </button>
                </div>
                <div class="form-text" id="matchText"></div>
            </div>

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary-staff fw-bold flex-fill text-white">
                    <i class="bi bi-shield-check me-1"></i>Update Password
                </button>
                <a href="profile.php" class="btn btn-outline-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>
</div>

<script>
function togglePw(id, btn) {
    const input = document.getElementById(id);
    const icon  = btn.querySelector('i');
    if (input.type === 'password') {
        input.type = 'text';
        icon.className = 'bi bi-eye-slash';
    } else {
        input.type = 'password';
        icon.className = 'bi bi-eye';
    }
}

function checkStrength(val) {
    const fill = document.getElementById('strengthFill');
    const text = document.getElementById('strengthText');
    const rules = {
        len:     val.length >= 8,
        upper:   /[A-Z]/.test(val),
        num:     /[0-9]/.test(val),
        special: /[^A-Za-z0-9]/.test(val),
    };

    // Update rule indicators
    Object.entries(rules).forEach(([k,v]) => {
        const el = document.getElementById('rule-' + k);
        if (el) el.classList.toggle('pass', v);
    });

    const score = Object.values(rules).filter(Boolean).length;
    const configs = [
        {w:'0%',   color:'#e5e7eb', label:''},
        {w:'25%',  color:'#ef4444', label:'Weak'},
        {w:'50%',  color:'#f59e0b', label:'Fair'},
        {w:'75%',  color:'#3b82f6', label:'Good'},
        {w:'100%', color:'#10b981', label:'Strong'},
    ];
    const cfg = configs[score];
    fill.style.width = cfg.w;
    fill.style.background = cfg.color;
    text.textContent = cfg.label;
    text.style.color = cfg.color;
}

function checkMatch() {
    const nw = document.getElementById('newPw').value;
    const cf = document.getElementById('confirmPw').value;
    const mt = document.getElementById('matchText');
    if (!cf) { mt.textContent = ''; return; }
    if (nw === cf) {
        mt.textContent = '✓ Passwords match';
        mt.style.color = '#059669';
    } else {
        mt.textContent = '✗ Passwords do not match';
        mt.style.color = '#dc2626';
    }
}
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>