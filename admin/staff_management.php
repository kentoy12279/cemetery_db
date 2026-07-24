<?php
/**
 * Admin - Staff Management
 * Cemetery Records and Payment Management System
 *
 * REPLACES staff_approval.php's self-registration/pending-approval flow.
 * Staff accounts are now created directly by the admin (no public
 * registration form). New accounts get a temp password and must
 * change it on first login (force_password_change = 1).
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Staff Management';
global $db;

$error         = '';
$success       = '';
$generatedInfo = null; // holds temp password to show admin once, right after creation

// ── Handle POST actions ────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCsrfToken();
    $action = trim($_POST['action'] ?? '');

    if ($action === 'create') {
        $email = trim($_POST['email'] ?? '');

        $result = createStaffAccount($email, getCurrentUserId());
        if ($result['success']) {
            $success = 'Staff account created successfully!' . (!$result['email_sent'] ? ' (Email could not be sent — share the password below manually.)' : ' Login details were emailed to ' . htmlspecialchars($email) . '.');
            $generatedInfo = ['email' => $email, 'password' => $result['temp_password']];
        } else {
            $error = $result['error'];
        }

    } elseif ($action === 'reset_password') {
        $userId = (int)($_POST['user_id'] ?? 0);
        $result = resetStaffPassword($userId, getCurrentUserId());
        if ($result['success']) {
            $db->query("SELECT email FROM users WHERE id = :id");
            $db->bind(':id', $userId);
            $u = $db->single();
            $success = 'Password reset successfully!' . (!$result['email_sent'] ? ' (Email could not be sent — share the password below manually.)' : '');
            $generatedInfo = ['email' => $u['email'] ?? '', 'password' => $result['temp_password']];
        } else {
            $error = $result['error'];
        }

    } elseif ($action === 'lock' || $action === 'unlock') {
        $userId = (int)($_POST['user_id'] ?? 0);
        $newStatus = $action === 'lock' ? 'locked' : 'active';
        $db->query("SELECT id, email FROM users WHERE id = :id AND role = 'staff'");
        $db->bind(':id', $userId);
        $staffUser = $db->single();
        if ($staffUser) {
            $db->query("UPDATE users SET status = :status WHERE id = :id");
            $db->bind(':status', $newStatus);
            $db->bind(':id', $userId);
            $db->execute();
            logAudit(getCurrentUserId(), $action . '_staff', ucfirst($action) . "ed staff ID $userId ({$staffUser['email']})");
            $success = 'Staff account ' . ($action === 'lock' ? 'locked' : 'unlocked') . ' successfully!';
        } else {
            $error = 'Staff user not found.';
        }

    } elseif ($action === 'delete') {
        $userId = (int)($_POST['user_id'] ?? 0);
        $db->query("SELECT id, email FROM users WHERE id = :id AND role = 'staff'");
        $db->bind(':id', $userId);
        $staffUser = $db->single();
        if ($staffUser) {
            $db->query("DELETE FROM users WHERE id = :id");
            $db->bind(':id', $userId);
            $db->execute();
            logAudit(getCurrentUserId(), 'delete_staff', "Deleted staff ID $userId ({$staffUser['email']})");
            $success = 'Staff account deleted successfully!';
        } else {
            $error = 'Staff user not found.';
        }
    } else {
        $error = 'Invalid action.';
    }
}

// ── Fetch ALL staff ────────────────────────────────────────────────────────
$db->query("SELECT id, email, status, created_at FROM users WHERE role = 'staff' ORDER BY created_at DESC");
$allStaff = $db->resultSet() ?: [];

$statusCounts = ['active' => 0, 'locked' => 0];
foreach ($allStaff as $s) {
    $st = $s['status'] ?? 'unknown';
    if (isset($statusCounts[$st])) $statusCounts[$st]++;
}
?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<style>
:root {
    --sa-bg:#f4f6fb; --sa-surface:#fff; --sa-border:#e4e8f2; --sa-navy:#0d1b2a; --sa-ink:#1c2536;
    --sa-sub:#5a6483; --sa-radius:13px; --sa-shadow:0 2px 14px rgba(13,27,42,.07); --sa-shadow-lg:0 6px 28px rgba(13,27,42,.12);
}
.sa-page { font-family:'Sora',sans-serif; background:var(--sa-bg); min-height:100vh; }
.sa-header { background:linear-gradient(135deg,#0d1b2a 0%,#1e3a5f 60%,#14213d 100%); border-radius:16px; padding:1.5rem 2rem; margin-bottom:1.5rem; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:1rem; box-shadow:0 6px 28px rgba(13,27,42,.28); }
.sa-header h2 { margin:0; font-size:1.35rem; font-weight:800; color:#fff; display:flex; align-items:center; gap:.6rem; }
.sa-header p { margin:.3rem 0 0; color:rgba(255,255,255,.55); font-size:.8rem; }
.sa-header-stats { display:flex; gap:.6rem; flex-wrap:wrap; }
.sa-stat-chip { display:inline-flex; align-items:center; gap:.4rem; padding:.4rem 1rem; border-radius:8px; font-size:.78rem; font-weight:700; border:1px solid transparent; }
.sc-active { background:rgba(5,150,105,.2); border-color:rgba(5,150,105,.35); color:#6ee7b7; }
.sc-locked { background:rgba(220,38,38,.2); border-color:rgba(220,38,38,.35); color:#fca5a5; }
.sc-total { background:rgba(255,255,255,.12); border-color:rgba(255,255,255,.2); color:#fff; }
.sa-btn-create { display:inline-flex; align-items:center; gap:.5rem; padding:.6rem 1.2rem; border-radius:9px; background:#fff; color:#0d1b2a; font-weight:800; font-size:.82rem; border:none; cursor:pointer; }
.sa-btn-create:hover { background:#f0f9ff; }
.sa-card { background:var(--sa-surface); border-radius:var(--sa-radius); border:1px solid var(--sa-border); box-shadow:var(--sa-shadow); margin-bottom:1.5rem; overflow:hidden; }
.sa-card-header { padding:.9rem 1.4rem; border-bottom:1px solid var(--sa-border); display:flex; align-items:center; justify-content:space-between; gap:.75rem; background:linear-gradient(135deg,#eff6ff,#dbeafe); border-bottom-color:#bfdbfe; }
.sa-card-title { display:flex; align-items:center; gap:.6rem; font-size:.9rem; font-weight:700; color:#1e3a5f; margin:0; }
.sa-card-title i { color:#2563eb; }
.sa-table { width:100%; border-collapse:collapse; }
.sa-table th { font-size:.65rem; font-weight:700; text-transform:uppercase; letter-spacing:.07em; color:#64748b; padding:.75rem 1.1rem; background:#f8fafc; border-bottom:2px solid var(--sa-border); white-space:nowrap; }
.sa-table td { font-size:.82rem; color:var(--sa-ink); padding:.75rem 1.1rem; border-bottom:1px solid #f1f5f9; vertical-align:middle; }
.sa-table tbody tr:hover td { background:#f8fafc; }
.staff-email { font-weight:600; color:var(--sa-ink); font-size:.84rem; display:flex; align-items:center; gap:.5rem; }
.email-avatar { width:30px; height:30px; border-radius:8px; display:flex; align-items:center; justify-content:center; font-size:.72rem; font-weight:800; flex-shrink:0; text-transform:uppercase; background:#e0e7ff; color:#3730a3; }
.sa-badge { display:inline-flex; align-items:center; gap:.3rem; padding:.3rem .85rem; border-radius:20px; font-size:.68rem; font-weight:700; text-transform:uppercase; }
.badge-active { background:#dcfce7; color:#166534; }
.badge-locked { background:#f1f5f9; color:#475569; }
.sa-btn { display:inline-flex; align-items:center; gap:.35rem; padding:.35rem .9rem; font-size:.76rem; font-weight:700; border-radius:8px; border:1.5px solid transparent; cursor:pointer; }
.btn-reset  { background:#e0e7ff; color:#3730a3; border-color:#c7d2fe; }
.btn-lock   { background:#fef3c7; color:#78350f; border-color:#fcd34d; }
.btn-unlock { background:#dcfce7; color:#166534; border-color:#86efac; }
.btn-delete { background:#f8fafc; color:#475569; border-color:#e2e8f0; }
.btn-delete:hover { background:#fee2e2; color:#991b1b; border-color:#fca5a5; }
.sa-search { position:relative; max-width:240px; }
.sa-search input { width:100%; padding:.38rem .75rem .38rem 2.1rem; font-size:.8rem; color:#1c2536!important; background:#f8fafc!important; border:1.5px solid var(--sa-border); border-radius:8px; }
.sa-search i { position:absolute; left:.65rem; top:50%; transform:translateY(-50%); color:#94a3b8; }
.sa-empty { text-align:center; padding:3rem 2rem; color:#94a3b8; }
.sa-empty i { font-size:2.5rem; display:block; margin-bottom:.75rem; opacity:.18; }

/* Modal form */
.cs-field { margin-bottom:1rem; }
.cs-label { font-size:.8rem; font-weight:700; color:#1c2536; margin-bottom:.35rem; display:block; text-align:left; }
.cs-input { width:100%; padding:.6rem .85rem; border:1.5px solid #e4e8f2; border-radius:9px; font-size:.86rem; font-family:'Sora',sans-serif; }

/* Temp password reveal card */
.pw-reveal { background:#f0fdf4; border:1.5px dashed #86efac; border-radius:10px; padding:1rem; margin-bottom:1rem; text-align:left; }
.pw-reveal code { font-size:1.05rem; font-weight:800; color:#166534; background:#dcfce7; padding:.3rem .7rem; border-radius:6px; display:inline-block; margin-top:.3rem; }
</style>

<div class="sa-page">
<div class="container-fluid px-4 py-3">

<div class="sa-header mt-2">
    <div>
        <h2><i class="bi bi-people-fill"></i> Staff Management</h2>
        <p>Create, manage, and control access for staff accounts</p>
    </div>
    <div class="d-flex align-items-center gap-3 flex-wrap">
        <div class="sa-header-stats">
            <div class="sa-stat-chip sc-total"><i class="bi bi-people-fill"></i> <?= count($allStaff) ?> Total</div>
            <div class="sa-stat-chip sc-active"><i class="bi bi-check-circle-fill"></i> <?= $statusCounts['active'] ?> Active</div>
            <?php if ($statusCounts['locked'] > 0): ?>
            <div class="sa-stat-chip sc-locked"><i class="bi bi-lock-fill"></i> <?= $statusCounts['locked'] ?> Locked</div>
            <?php endif; ?>
        </div>
        <button type="button" class="sa-btn-create" onclick="openCreateModal()">
            <i class="bi bi-person-plus-fill"></i> Create Staff Account
        </button>
    </div>
</div>

<?php if ($error): ?>
<div class="alert alert-danger alert-dismissible fade show shadow-sm mb-3" style="border-radius:10px;border:none;">
    <i class="bi bi-exclamation-circle-fill me-2"></i><?= htmlspecialchars($error) ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<?php if ($success): ?>
<div class="alert alert-success alert-dismissible fade show shadow-sm mb-3" style="border-radius:10px;border:none;background:#dcfce7;color:#166534;">
    <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($success) ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<?php if ($generatedInfo): ?>
<div class="sa-card">
    <div class="sa-card-header"><h5 class="sa-card-title"><i class="bi bi-key-fill"></i> Temporary Password (shown once)</h5></div>
    <div class="p-3">
        <div class="pw-reveal">
            <div style="font-size:.78rem;color:#166534;font-weight:600;">Account: <?= htmlspecialchars($generatedInfo['email']) ?></div>
            <div>Temporary password: <code><?= htmlspecialchars($generatedInfo['password']) ?></code></div>
            <div style="font-size:.72rem;color:#5a6483;margin-top:.5rem;">Share this with the staff member securely. They'll be required to set their own password on first login.</div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ── Create Staff Modal ─────────────────────────────────────────────── -->
<div class="modal fade" id="createStaffModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content" style="border-radius:14px;border:none;font-family:'Sora',sans-serif;">
            <form method="POST">
                <?= csrfTokenField() ?>
                <input type="hidden" name="action" value="create">
                <div class="modal-header" style="background:linear-gradient(135deg,#0d1b2a,#1e3a5f);color:#fff;border-radius:14px 14px 0 0;">
                    <h5 class="modal-title"><i class="bi bi-person-plus-fill me-2"></i>Create Staff Account</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-4">
                    <div class="cs-field">
                        <label class="cs-label">Email Address</label>
                        <input type="email" name="email" class="cs-input" required placeholder="staff@example.com">
                    </div>
                    <div style="font-size:.74rem;color:#5a6483;background:#f8fafc;padding:.7rem 1rem;border-radius:8px;">
                        <i class="bi bi-info-circle me-1"></i>
                        A secure temporary password will be generated and emailed to this address. The staff member must change it before accessing the system.
                    </div>
                </div>
                <div class="modal-footer" style="border-top:1px solid #f1f5f9;">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn" style="background:#0d1b2a;color:#fff;font-weight:700;">Create Account</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ── All Staff Card ─────────────────────────────────────────────────── -->
<div class="sa-card">
    <div class="sa-card-header">
        <h5 class="sa-card-title"><i class="bi bi-people-fill"></i> All Staff Accounts</h5>
        <div class="sa-search">
            <i class="bi bi-search"></i>
            <input type="text" id="staffSearch" placeholder="Search by email…">
        </div>
    </div>
    <div style="overflow-x:auto;">
        <table class="sa-table">
            <thead><tr><th>#</th><th>Staff Member</th><th>Status</th><th>Created</th><th>Actions</th></tr></thead>
            <tbody id="allStaffBody">
                <?php if (!empty($allStaff)): ?>
                    <?php foreach ($allStaff as $i => $s): ?>
                    <?php
                    $isLocked = $s['status'] === 'locked';
                    $initial = strtoupper(substr($s['email'], 0, 1));
                    ?>
                    <tr>
                        <td><?= $i + 1 ?></td>
                        <td>
                            <div class="staff-email">
                                <div class="email-avatar"><?= $initial ?></div>
                                <div>
                                    <div style="font-weight:600;font-size:.84rem;"><?= htmlspecialchars($s['email']) ?></div>
                                    <div style="font-size:.7rem;color:#94a3b8;">ID: <?= $s['id'] ?></div>
                                </div>
                            </div>
                        </td>
                        <td>
                            <span class="sa-badge <?= $isLocked ? 'badge-locked' : 'badge-active' ?>">
                                <i class="bi <?= $isLocked ? 'bi-lock-fill' : 'bi-check-circle-fill' ?>"></i>
                                <?= $isLocked ? 'Locked' : 'Active' ?>
                            </span>
                        </td>
                        <td><?= !empty($s['created_at']) ? date('M j, Y', strtotime($s['created_at'])) : '—' ?></td>
                        <td>
                            <div class="d-flex gap-2 flex-wrap">
                                <form method="POST" class="d-inline" id="resetForm-<?= $s['id'] ?>">
                                    <?= csrfTokenField() ?>
                                    <input type="hidden" name="action" value="reset_password">
                                    <input type="hidden" name="user_id" value="<?= $s['id'] ?>">
                                    <button type="button" class="sa-btn btn-reset" onclick="confirmReset(<?= $s['id'] ?>, '<?= htmlspecialchars(addslashes($s['email'])) ?>')">
                                        <i class="bi bi-key-fill"></i> Reset Password
                                    </button>
                                </form>
                                <form method="POST" class="d-inline" id="toggleForm-<?= $s['id'] ?>">
                                    <?= csrfTokenField() ?>
                                    <input type="hidden" name="action" value="<?= $isLocked ? 'unlock' : 'lock' ?>">
                                    <input type="hidden" name="user_id" value="<?= $s['id'] ?>">
                                    <button type="button" class="sa-btn <?= $isLocked ? 'btn-unlock' : 'btn-lock' ?>"
                                        onclick="confirmToggle(<?= $s['id'] ?>, <?= $isLocked ? 'true' : 'false' ?>, '<?= htmlspecialchars(addslashes($s['email'])) ?>')">
                                        <i class="bi <?= $isLocked ? 'bi-unlock-fill' : 'bi-lock-fill' ?>"></i> <?= $isLocked ? 'Unlock' : 'Lock' ?>
                                    </button>
                                </form>
                                <form method="POST" class="d-inline" id="deleteForm-<?= $s['id'] ?>">
                                    <?= csrfTokenField() ?>
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="user_id" value="<?= $s['id'] ?>">
                                    <button type="button" class="sa-btn btn-delete" onclick="confirmDelete(<?= $s['id'] ?>, '<?= htmlspecialchars(addslashes($s['email'])) ?>')">
                                        <i class="bi bi-trash-fill"></i> Delete
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                <tr><td colspan="5"><div class="sa-empty"><i class="bi bi-people"></i><p>No staff accounts yet<br><small>Click "Create Staff Account" to add one</small></p></div></td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

</div>
</div>

<script>
function openCreateModal() {
    new bootstrap.Modal(document.getElementById('createStaffModal')).show();
}

function confirmReset(userId, email) {
    Swal.fire({
        title: '🔑 Reset Password',
        html: `Generate a new temporary password for <code>${email}</code>? They will be required to change it on next login.`,
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: 'Yes, Reset',
        confirmButtonColor: '#4f46e5',
    }).then(r => { if (r.isConfirmed) document.getElementById('resetForm-' + userId).submit(); });
}

function confirmToggle(userId, isLocked, email) {
    const action = isLocked ? 'Unlock' : 'Lock';
    Swal.fire({
        title: `${action} Account`,
        html: `${action} access for <code>${email}</code>?`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: `Yes, ${action}`,
        confirmButtonColor: isLocked ? '#059669' : '#d97706',
    }).then(r => { if (r.isConfirmed) document.getElementById('toggleForm-' + userId).submit(); });
}

function confirmDelete(userId, email) {
    Swal.fire({
        title: '🗑️ Delete Staff Account',
        html: `Permanently delete <code>${email}</code>? This cannot be undone.`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Yes, Delete',
        confirmButtonColor: '#dc2626',
    }).then(r => { if (r.isConfirmed) document.getElementById('deleteForm-' + userId).submit(); });
}

document.getElementById('staffSearch').addEventListener('input', function() {
    const q = this.value.toLowerCase();
    document.querySelectorAll('#allStaffBody tr').forEach(row => {
        row.style.display = row.textContent.toLowerCase().includes(q) ? '' : 'none';
    });
});

<?php if ($generatedInfo): ?>
document.addEventListener('DOMContentLoaded', () => {
    const modalEl = document.getElementById('createStaffModal');
    const modal = bootstrap.Modal.getInstance(modalEl);
    if (modal) modal.hide();
});
<?php endif; ?>
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>