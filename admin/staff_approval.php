<?php
/**
 * Admin - Staff Approval (IMPROVED v2)
 * Cemetery Records and Payment Management System
 *
 * IMPROVEMENTS v2:
 *  - Premium refined UI with Sora font and dark navy accents
 *  - Real-time staff count badge updates
 *  - Smooth animations and hover effects
 *  - Better table layout with status badges
 *  - Search/filter on staff list
 *  - Confirmation modals with SweetAlert2
 *  - No dependency on "Staff" class — uses direct DB queries
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Staff Approval';
global $db;

$error   = '';
$success = '';

// ── Handle POST actions ────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $userId = (int)($_POST['user_id'] ?? 0);
    $action = trim($_POST['action'] ?? '');

    if ($userId <= 0) {
        $error = 'Invalid user ID.';
    } elseif (!in_array($action, ['approve', 'reject', 'delete'])) {
        $error = 'Invalid action.';
    } else {
        try {
            $db->query("SELECT id, email, status FROM users WHERE id = :id AND role = 'staff'");
            $db->bind(':id', $userId);
            $staffUser = $db->single();

            if (!$staffUser) {
                $error = 'Staff user not found.';
            } else {
                if ($action === 'approve') {
                    $db->query("UPDATE users SET status = 'active' WHERE id = :id");
                    $db->bind(':id', $userId);
                    $db->execute();

                    try {
                        $db->query("UPDATE staff_approvals SET status='approved', approved_by=:ab, approved_at=NOW() WHERE user_id=:uid");
                        $db->bind(':ab',  getCurrentUserId());
                        $db->bind(':uid', $userId);
                        $db->execute();
                    } catch (Exception $e) { /* table may not exist */ }

                    logAudit(getCurrentUserId(), 'approve_staff', "Approved staff ID $userId ({$staffUser['email']})");
                    $success = 'Staff account approved successfully!';

                } elseif ($action === 'reject') {
                    $db->query("UPDATE users SET status = 'rejected' WHERE id = :id");
                    $db->bind(':id', $userId);
                    $db->execute();

                    try {
                        $db->query("UPDATE staff_approvals SET status='rejected', approved_by=:ab, approved_at=NOW() WHERE user_id=:uid");
                        $db->bind(':ab',  getCurrentUserId());
                        $db->bind(':uid', $userId);
                        $db->execute();
                    } catch (Exception $e) { /* table may not exist */ }

                    logAudit(getCurrentUserId(), 'reject_staff', "Rejected staff ID $userId ({$staffUser['email']})");
                    $success = 'Staff account rejected.';

                } elseif ($action === 'delete') {
                    $db->query("DELETE FROM users WHERE id = :id");
                    $db->bind(':id', $userId);
                    $db->execute();

                    logAudit(getCurrentUserId(), 'delete_staff', "Deleted staff ID $userId ({$staffUser['email']})");
                    $success = 'Staff account deleted successfully!';
                }
            }
        } catch (Exception $e) {
            error_log('Staff approval error: ' . $e->getMessage());
            $error = 'Failed to process request: ' . $e->getMessage();
        }
    }
}

// ── Fetch pending staff ────────────────────────────────────────────────────
$db->query("SELECT id, email, status, created_at FROM users WHERE role = 'staff' AND status = 'pending' ORDER BY created_at DESC");
$pendingStaff = $db->resultSet() ?: [];

// ── Fetch ALL staff ────────────────────────────────────────────────────────
$db->query("SELECT id, email, status, created_at FROM users WHERE role = 'staff' ORDER BY created_at DESC");
$allStaff = $db->resultSet() ?: [];

// Count by status
$statusCounts = ['active' => 0, 'pending' => 0, 'rejected' => 0, 'locked' => 0];
foreach ($allStaff as $s) {
    $st = $s['status'] ?? 'unknown';
    if (isset($statusCounts[$st])) $statusCounts[$st]++;
}
?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<style>
/* ══════════════════════════════════════════════════════════════════════════
   STAFF APPROVAL — IMPROVED v2
   Design: Clean institutional, dark navy header, warm ivory cards
   Font: Sora
   ══════════════════════════════════════════════════════════════════════════ */
:root {
    --sa-bg:        #f4f6fb;
    --sa-surface:   #ffffff;
    --sa-border:    #e4e8f2;
    --sa-navy:      #0d1b2a;
    --sa-ink:       #1c2536;
    --sa-sub:       #5a6483;
    --sa-emerald:   #059669;
    --sa-crimson:   #dc2626;
    --sa-amber:     #d97706;
    --sa-indigo:    #4f46e5;
    --sa-radius:    13px;
    --sa-shadow:    0 2px 14px rgba(13,27,42,.07);
    --sa-shadow-lg: 0 6px 28px rgba(13,27,42,.12);
}

.sa-page { font-family: 'Sora', sans-serif; background: var(--sa-bg); min-height: 100vh; }

/* ── PAGE HEADER ── */
.sa-header {
    background: linear-gradient(135deg, #0d1b2a 0%, #1e3a5f 60%, #14213d 100%);
    border-radius: 16px;
    padding: 1.5rem 2rem;
    margin-bottom: 1.5rem;
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 1rem;
    box-shadow: 0 6px 28px rgba(13,27,42,.28);
    position: relative;
    overflow: hidden;
}
.sa-header::after {
    content: '';
    position: absolute;
    bottom: -30px; right: 60px;
    width: 160px; height: 160px;
    border-radius: 50%;
    background: rgba(79,70,229,.1);
    pointer-events: none;
}
.sa-header h2 {
    margin: 0;
    font-size: 1.35rem;
    font-weight: 800;
    color: #fff;
    display: flex;
    align-items: center;
    gap: .6rem;
    letter-spacing: -.02em;
}
.sa-header p { margin: .3rem 0 0; color: rgba(255,255,255,.55); font-size: .8rem; }

/* ── STAT BADGES IN HEADER ── */
.sa-header-stats { display: flex; gap: .6rem; flex-wrap: wrap; align-items: center; }
.sa-stat-chip {
    display: inline-flex;
    align-items: center;
    gap: .4rem;
    padding: .4rem 1rem;
    border-radius: 8px;
    font-size: .78rem;
    font-weight: 700;
    border: 1px solid transparent;
    white-space: nowrap;
    font-family: 'Sora', sans-serif;
}
.sc-active   { background: rgba(5,150,105,.2);  border-color: rgba(5,150,105,.35);  color: #6ee7b7; }
.sc-pending  { background: rgba(217,119,6,.2);  border-color: rgba(217,119,6,.35);  color: #fcd34d; }
.sc-rejected { background: rgba(220,38,38,.2);  border-color: rgba(220,38,38,.35);  color: #fca5a5; }
.sc-total    { background: rgba(255,255,255,.12); border-color: rgba(255,255,255,.2); color: #fff; }

/* ── SECTION CARD ── */
.sa-card {
    background: var(--sa-surface);
    border-radius: var(--sa-radius);
    border: 1px solid var(--sa-border);
    box-shadow: var(--sa-shadow);
    margin-bottom: 1.5rem;
    overflow: hidden;
    transition: box-shadow .2s;
}
.sa-card:hover { box-shadow: var(--sa-shadow-lg); }

.sa-card-header {
    padding: .9rem 1.4rem;
    border-bottom: 1px solid var(--sa-border);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: .75rem;
}
.sa-card-title {
    display: flex;
    align-items: center;
    gap: .6rem;
    font-size: .9rem;
    font-weight: 700;
    color: var(--sa-ink);
    margin: 0;
}
.sa-card-title i { font-size: .95rem; }

/* ── PENDING HEADER ── */
.sa-card.pending-card .sa-card-header {
    background: linear-gradient(135deg, #fffbeb, #fef9c3);
    border-bottom-color: #fcd34d;
}
.sa-card.pending-card .sa-card-title { color: #78350f; }
.sa-card.pending-card .sa-card-title i { color: #d97706; }

/* ── ALL STAFF HEADER ── */
.sa-card.all-card .sa-card-header {
    background: linear-gradient(135deg, #eff6ff, #dbeafe);
    border-bottom-color: #bfdbfe;
}
.sa-card.all-card .sa-card-title { color: #1e3a5f; }
.sa-card.all-card .sa-card-title i { color: #2563eb; }

/* ── TABLE ── */
.sa-table { width: 100%; border-collapse: collapse; font-family: 'Sora', sans-serif; }
.sa-table th {
    font-size: .65rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .07em;
    color: #64748b;
    padding: .75rem 1.1rem;
    background: #f8fafc;
    border-bottom: 2px solid var(--sa-border);
    white-space: nowrap;
}
.sa-table td {
    font-size: .82rem;
    color: var(--sa-ink);
    padding: .75rem 1.1rem;
    border-bottom: 1px solid #f1f5f9;
    vertical-align: middle;
}
.sa-table tr:last-child td { border-bottom: none; }
.sa-table tbody tr { transition: background .15s; }
.sa-table tbody tr:hover td { background: #f8fafc; }

/* ── NUM COL ── */
.sa-table th:first-child,
.sa-table td:first-child {
    width: 42px;
    text-align: center;
    color: #94a3b8;
    font-size: .72rem;
}

/* ── ACTIONS COL ── */
.sa-table th:last-child,
.sa-table td:last-child {
    white-space: nowrap;
    min-width: 200px;
    text-align: left;
}

/* ── EMAIL ── */
.staff-email {
    font-weight: 600;
    color: var(--sa-ink);
    font-size: .84rem;
    display: flex;
    align-items: center;
    gap: .5rem;
}
.staff-email .email-avatar {
    width: 30px; height: 30px;
    border-radius: 8px;
    display: flex; align-items: center; justify-content: center;
    font-size: .72rem;
    font-weight: 800;
    flex-shrink: 0;
    text-transform: uppercase;
}
.avatar-pending  { background: #fef3c7; color: #92400e; }
.avatar-active   { background: #dcfce7; color: #166534; }
.avatar-rejected { background: #fee2e2; color: #991b1b; }
.avatar-default  { background: #e0e7ff; color: #3730a3; }

/* ── STATUS BADGES ── */
.sa-badge {
    display: inline-flex;
    align-items: center;
    gap: .3rem;
    padding: .3rem .85rem;
    border-radius: 20px;
    font-size: .68rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .04em;
    white-space: nowrap;
}
.badge-active   { background: #dcfce7; color: #166534; }
.badge-pending  { background: #fef3c7; color: #78350f; animation: sa-pulse 2.5s infinite; }
.badge-rejected { background: #fee2e2; color: #991b1b; }
.badge-locked   { background: #f1f5f9; color: #475569; }
@keyframes sa-pulse { 0%,100%{opacity:1} 50%{opacity:.7} }

/* ── ROLE BADGE ── */
.role-badge {
    font-size: .65rem;
    font-weight: 700;
    padding: .2rem .7rem;
    border-radius: 6px;
    background: #e0e7ff;
    color: #3730a3;
    letter-spacing: .03em;
}

/* ── ACTION BUTTONS ── */
.sa-btn {
    display: inline-flex;
    align-items: center;
    gap: .35rem;
    padding: .35rem .9rem;
    font-size: .76rem;
    font-weight: 700;
    border-radius: 8px;
    border: 1.5px solid transparent;
    cursor: pointer;
    text-decoration: none;
    transition: all .18s;
    white-space: nowrap;
    font-family: 'Sora', sans-serif;
}
.sa-btn:hover { transform: translateY(-1px); }
.btn-approve  { background: #dcfce7; color: #166534; border-color: #86efac; }
.btn-approve:hover { background: #bbf7d0; box-shadow: 0 4px 12px rgba(5,150,105,.2); }
.btn-reject   { background: #fee2e2; color: #991b1b; border-color: #fca5a5; }
.btn-reject:hover  { background: #fecaca; box-shadow: 0 4px 12px rgba(220,38,38,.2); }
.btn-delete   { background: #f8fafc; color: #475569; border-color: #e2e8f0; }
.btn-delete:hover  { background: #fee2e2; color: #991b1b; border-color: #fca5a5; box-shadow: 0 4px 12px rgba(220,38,38,.15); }

/* ── SEARCH BOX ── */
.sa-search {
    position: relative;
    max-width: 240px;
}
.sa-search input {
    width: 100%;
    padding: .38rem .75rem .38rem 2.1rem;
    font-size: .8rem;
    color: #1c2536 !important;
    background: #f8fafc !important;
    border: 1.5px solid var(--sa-border);
    border-radius: 8px;
    font-family: 'Sora', sans-serif;
    transition: border-color .2s, box-shadow .2s;
}
.sa-search input:focus { outline: none; border-color: #4f46e5; box-shadow: 0 0 0 3px rgba(79,70,229,.1); }
.sa-search input::placeholder { color: #94a3b8 !important; }
.sa-search i { position: absolute; left: .65rem; top: 50%; transform: translateY(-50%); color: #94a3b8; font-size: .8rem; pointer-events: none; }

/* ── EMPTY STATE ── */
.sa-empty {
    text-align: center;
    padding: 3rem 2rem;
    color: #94a3b8;
}
.sa-empty i { font-size: 2.5rem; display: block; margin-bottom: .75rem; opacity: .18; }
.sa-empty p { font-size: .82rem; margin: 0; line-height: 1.6; }

/* ── SCROLL ── */
.sa-scroll { overflow-x: auto; -webkit-overflow-scrolling: touch; }
.sa-scroll::-webkit-scrollbar { height: 4px; }
.sa-scroll::-webkit-scrollbar-thumb { background: #e2e8f0; border-radius: 2px; }

/* ── DATE DISPLAY ── */
.date-chip {
    font-size: .74rem;
    color: var(--sa-sub);
    display: flex;
    align-items: center;
    gap: .3rem;
}
.date-chip i { font-size: .65rem; opacity: .6; }

/* ── FOOTER SUMMARY ── */
.sa-card-footer {
    background: #f8fafc;
    border-top: 1px solid var(--sa-border);
    padding: .65rem 1.1rem;
    font-size: .76rem;
    color: var(--sa-sub);
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: .5rem;
}

/* ── RESPONSIVE ── */
@media (max-width: 768px) {
    .sa-header { padding: 1rem 1.2rem; }
    .sa-header h2 { font-size: 1.1rem; }
    .sa-table td:nth-child(4) { display: none; }
}
@media (max-width: 576px) {
    .sa-table td:nth-child(3) { display: none; }
    .sa-btn span { display: none; }
    .sa-btn { padding: .3rem .5rem; }
}
</style>

<div class="sa-page">
<div class="container-fluid px-4 py-3">

<!-- Page Header -->
<div class="sa-header mt-2">
    <div>
        <h2><i class="bi bi-person-check-fill"></i> Staff Approval</h2>
        <p>Manage staff registration requests, approve or reject access, view all accounts</p>
    </div>
    <div class="sa-header-stats">
        <div class="sa-stat-chip sc-total">
            <i class="bi bi-people-fill"></i>
            <?= count($allStaff) ?> Total
        </div>
        <div class="sa-stat-chip sc-active">
            <i class="bi bi-check-circle-fill"></i>
            <?= $statusCounts['active'] ?> Active
        </div>
        <div class="sa-stat-chip sc-pending">
            <i class="bi bi-hourglass-split"></i>
            <?= $statusCounts['pending'] ?> Pending
        </div>
        <?php if ($statusCounts['rejected'] > 0): ?>
        <div class="sa-stat-chip sc-rejected">
            <i class="bi bi-x-circle-fill"></i>
            <?= $statusCounts['rejected'] ?> Rejected
        </div>
        <?php endif; ?>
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

<!-- ── Pending Approvals Card ─────────────────────────────────────────────── -->
<div class="sa-card pending-card">
    <div class="sa-card-header">
        <h5 class="sa-card-title">
            <i class="bi bi-hourglass-split"></i>
            Pending Approvals
            <?php if (count($pendingStaff) > 0): ?>
            <span class="sa-badge badge-pending ms-1"><?= count($pendingStaff) ?> waiting</span>
            <?php endif; ?>
        </h5>
        <?php if (count($pendingStaff) > 0): ?>
        <span style="font-size:.74rem;color:#92400e;font-weight:600;">
            <i class="bi bi-clock-history me-1"></i>
            Requires your attention
        </span>
        <?php endif; ?>
    </div>

    <div class="sa-scroll">
        <table class="sa-table" id="pendingTable">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Staff Member</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Registered</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($pendingStaff)): ?>
                    <?php foreach ($pendingStaff as $i => $s): ?>
                    <?php $initial = strtoupper(substr($s['email'], 0, 1)); ?>
                    <tr id="pending-row-<?= $s['id'] ?>">
                        <td><?= $i + 1 ?></td>
                        <td>
                            <div class="staff-email">
                                <div class="email-avatar avatar-pending"><?= $initial ?></div>
                                <div>
                                    <div style="font-weight:600;font-size:.84rem;"><?= htmlspecialchars($s['email']) ?></div>
                                    <div style="font-size:.7rem;color:#94a3b8;">ID: <?= $s['id'] ?></div>
                                </div>
                            </div>
                        </td>
                        <td><span class="role-badge">Staff</span></td>
                        <td><span class="sa-badge badge-pending"><i class="bi bi-clock"></i> Pending</span></td>
                        <td>
                            <div class="date-chip">
                                <i class="bi bi-calendar3"></i>
                                <?= !empty($s['created_at']) ? date('M j, Y', strtotime($s['created_at'])) : '—' ?>
                            </div>
                            <?php if (!empty($s['created_at'])): ?>
                            <div style="font-size:.67rem;color:#94a3b8;margin-top:1px;"><?= date('g:i A', strtotime($s['created_at'])) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="d-flex gap-2">
                                <!-- Approve -->
                                <form method="POST" class="d-inline" id="approveForm<?= $s['id'] ?>">
                                    <input type="hidden" name="user_id" value="<?= $s['id'] ?>">
                                    <input type="hidden" name="action" value="approve">
                                    <button type="button" class="sa-btn btn-approve"
                                        onclick="confirmAction('approve', <?= $s['id'] ?>, '<?= htmlspecialchars(addslashes($s['email'])) ?>')">
                                        <i class="bi bi-check-circle-fill"></i>
                                        <span>Approve</span>
                                    </button>
                                </form>
                                <!-- Reject -->
                                <form method="POST" class="d-inline" id="rejectForm<?= $s['id'] ?>">
                                    <input type="hidden" name="user_id" value="<?= $s['id'] ?>">
                                    <input type="hidden" name="action" value="reject">
                                    <button type="button" class="sa-btn btn-reject"
                                        onclick="confirmAction('reject', <?= $s['id'] ?>, '<?= htmlspecialchars(addslashes($s['email'])) ?>')">
                                        <i class="bi bi-x-circle-fill"></i>
                                        <span>Reject</span>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                <tr>
                    <td colspan="6">
                        <div class="sa-empty">
                            <i class="bi bi-inbox-fill"></i>
                            <p>No pending staff approvals<br><small>All requests have been processed</small></p>
                        </div>
                    </td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if (!empty($pendingStaff)): ?>
    <div class="sa-card-footer">
        <span><?= count($pendingStaff) ?> pending request<?= count($pendingStaff) > 1 ? 's' : '' ?> awaiting review</span>
        <span style="font-size:.72rem;color:#92400e;">
            <i class="bi bi-info-circle me-1"></i>
            Approve to grant system access, Reject to deny
        </span>
    </div>
    <?php endif; ?>
</div>

<!-- ── All Staff Card ─────────────────────────────────────────────────────── -->
<div class="sa-card all-card">
    <div class="sa-card-header">
        <h5 class="sa-card-title">
            <i class="bi bi-people-fill"></i>
            All Staff Accounts
            <span class="sa-badge" style="background:#dbeafe;color:#1e40af;font-size:.63rem;"><?= count($allStaff) ?> total</span>
        </h5>
        <div class="sa-search">
            <i class="bi bi-search"></i>
            <input type="text" id="staffSearch" placeholder="Search by email…">
        </div>
    </div>

    <div class="sa-scroll">
        <table class="sa-table" id="allStaffTable">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Staff Member</th>
                    <th>Status</th>
                    <th>Created</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody id="allStaffBody">
                <?php if (!empty($allStaff)): ?>
                    <?php foreach ($allStaff as $i => $s): ?>
                    <?php
                    $badgeClass = match($s['status']) {
                        'active'   => 'badge-active',
                        'pending'  => 'badge-pending',
                        'rejected' => 'badge-rejected',
                        'locked'   => 'badge-locked',
                        default    => 'badge-locked',
                    };
                    $badgeIcon = match($s['status']) {
                        'active'   => 'bi-check-circle-fill',
                        'pending'  => 'bi-hourglass-split',
                        'rejected' => 'bi-x-circle-fill',
                        default    => 'bi-lock-fill',
                    };
                    $avatarClass = match($s['status']) {
                        'active'   => 'avatar-active',
                        'pending'  => 'avatar-pending',
                        'rejected' => 'avatar-rejected',
                        default    => 'avatar-default',
                    };
                    $initial = strtoupper(substr($s['email'], 0, 1));
                    ?>
                    <tr id="staff-row-<?= $s['id'] ?>">
                        <td><?= $i + 1 ?></td>
                        <td>
                            <div class="staff-email">
                                <div class="email-avatar <?= $avatarClass ?>"><?= $initial ?></div>
                                <div>
                                    <div><?= htmlspecialchars($s['email']) ?></div>
                                    <div style="font-size:.68rem;color:#94a3b8;">ID: <?= $s['id'] ?></div>
                                </div>
                            </div>
                        </td>
                        <td>
                            <span class="sa-badge <?= $badgeClass ?>">
                                <i class="bi <?= $badgeIcon ?>"></i>
                                <?= ucfirst(htmlspecialchars($s['status'])) ?>
                            </span>
                        </td>
                        <td>
                            <div class="date-chip">
                                <i class="bi bi-calendar3"></i>
                                <?= !empty($s['created_at']) ? date('M j, Y', strtotime($s['created_at'])) : '—' ?>
                            </div>
                        </td>
                        <td>
                            <div class="d-flex gap-2 flex-wrap">
                                <?php if ($s['status'] === 'pending'): ?>
                                <form method="POST" class="d-inline" id="approveForm2-<?= $s['id'] ?>">
                                    <input type="hidden" name="user_id" value="<?= $s['id'] ?>">
                                    <input type="hidden" name="action" value="approve">
                                    <button type="button" class="sa-btn btn-approve"
                                        onclick="confirmAction('approve', <?= $s['id'] ?>, '<?= htmlspecialchars(addslashes($s['email'])) ?>', '2-')">
                                        <i class="bi bi-check-circle-fill"></i>
                                        <span>Approve</span>
                                    </button>
                                </form>
                                <?php elseif ($s['status'] === 'rejected'): ?>
                                <form method="POST" class="d-inline" id="approveForm2-<?= $s['id'] ?>">
                                    <input type="hidden" name="user_id" value="<?= $s['id'] ?>">
                                    <input type="hidden" name="action" value="approve">
                                    <button type="button" class="sa-btn btn-approve"
                                        onclick="confirmAction('approve', <?= $s['id'] ?>, '<?= htmlspecialchars(addslashes($s['email'])) ?>', '2-')">
                                        <i class="bi bi-arrow-counterclockwise"></i>
                                        <span>Re-Approve</span>
                                    </button>
                                </form>
                                <?php endif; ?>
                                <!-- Delete always visible -->
                                <form method="POST" class="d-inline" id="deleteForm-<?= $s['id'] ?>">
                                    <input type="hidden" name="user_id" value="<?= $s['id'] ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <button type="button" class="sa-btn btn-delete"
                                        onclick="confirmAction('delete', <?= $s['id'] ?>, '<?= htmlspecialchars(addslashes($s['email'])) ?>')">
                                        <i class="bi bi-trash-fill"></i>
                                        <span>Delete</span>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                <tr>
                    <td colspan="5">
                        <div class="sa-empty">
                            <i class="bi bi-people"></i>
                            <p>No staff accounts found<br><small>Staff who register will appear here</small></p>
                        </div>
                    </td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if (!empty($allStaff)): ?>
    <div class="sa-card-footer">
        <span>
            <?= count($allStaff) ?> staff account<?= count($allStaff) > 1 ? 's' : '' ?> total
        </span>
        <div class="d-flex gap-2">
            <span class="sa-badge badge-active" style="font-size:.65rem;"><?= $statusCounts['active'] ?> Active</span>
            <span class="sa-badge badge-pending" style="font-size:.65rem;"><?= $statusCounts['pending'] ?> Pending</span>
            <?php if ($statusCounts['rejected'] > 0): ?>
            <span class="sa-badge badge-rejected" style="font-size:.65rem;"><?= $statusCounts['rejected'] ?> Rejected</span>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
</div>

</div><!-- /container -->
</div><!-- /sa-page -->

<script>
// ── SweetAlert2 confirm actions ────────────────────────────────────────────
function confirmAction(action, userId, email, prefix) {
    prefix = prefix || '';
    const formPrefix = prefix === '2-' ? '2-' : '';

    const configs = {
        approve: {
            title: '✅ Approve Staff Account',
            html: `<p style="font-size:.88rem;color:#374151;margin-bottom:.5rem;">Grant system access to:</p><code style="background:#f0fdf4;color:#166534;padding:.3rem .8rem;border-radius:6px;font-size:.82rem;">${email}</code><p style="margin-top:.75rem;font-size:.78rem;color:#64748b;">This staff member will be able to log in and manage records.</p>`,
            confirmButtonText: '<i class="bi bi-check-circle-fill me-1"></i> Yes, Approve',
            confirmButtonColor: '#059669',
            icon: 'question',
            formId: `approveForm${formPrefix}${userId}`,
        },
        reject: {
            title: '❌ Reject Staff Account',
            html: `<p style="font-size:.88rem;color:#374151;margin-bottom:.5rem;">Reject access for:</p><code style="background:#fef2f2;color:#991b1b;padding:.3rem .8rem;border-radius:6px;font-size:.82rem;">${email}</code><p style="margin-top:.75rem;font-size:.78rem;color:#64748b;">This account will be marked as rejected. The user cannot log in.</p>`,
            confirmButtonText: '<i class="bi bi-x-circle-fill me-1"></i> Yes, Reject',
            confirmButtonColor: '#dc2626',
            icon: 'warning',
            formId: `rejectForm${userId}`,
        },
        delete: {
            title: '🗑️ Delete Staff Account',
            html: `<p style="font-size:.88rem;color:#374151;margin-bottom:.5rem;">Permanently delete:</p><code style="background:#fef2f2;color:#991b1b;padding:.3rem .8rem;border-radius:6px;font-size:.82rem;">${email}</code><p style="margin-top:.75rem;font-size:.82rem;color:#dc2626;font-weight:600;">⚠️ This action is permanent and cannot be undone.</p>`,
            confirmButtonText: '<i class="bi bi-trash-fill me-1"></i> Yes, Delete',
            confirmButtonColor: '#dc2626',
            icon: 'warning',
            formId: `deleteForm-${userId}`,
        }
    };

    const cfg = configs[action];
    Swal.fire({
        title: cfg.title,
        html: cfg.html,
        icon: cfg.icon,
        showCancelButton: true,
        confirmButtonText: cfg.confirmButtonText,
        cancelButtonText: 'Cancel',
        cancelButtonColor: '#6b7280',
        customClass: {
            popup: 'sa-swal-popup',
            confirmButton: 'sa-swal-confirm',
        },
        buttonsStyling: true,
    }).then(result => {
        if (result.isConfirmed) {
            const form = document.getElementById(cfg.formId);
            if (form) form.submit();
        }
    });
}

// ── Live search on All Staff table ────────────────────────────────────────
document.getElementById('staffSearch').addEventListener('input', function() {
    const q = this.value.toLowerCase();
    document.querySelectorAll('#allStaffBody tr').forEach(row => {
        row.style.display = row.textContent.toLowerCase().includes(q) ? '' : 'none';
    });
});

// ── Auto-dismiss success alert after 4s ───────────────────────────────────
setTimeout(() => {
    const alerts = document.querySelectorAll('.alert-success');
    alerts.forEach(a => {
        const bsAlert = bootstrap.Alert.getOrCreateInstance(a);
        bsAlert.close();
    });
}, 4000);
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>