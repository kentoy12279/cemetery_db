<?php
/**
 * Admin — Audit Logs
 * Shows all system activity: admin logins, staff logins/logouts, payments, records, reminders, etc.
 * Enhanced: shows ALL users currently in the system with their activity summary.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Audit Logs';
global $db;

// ── CHECK IF users.name COLUMN EXISTS ──────────────────────────────────────
$hasNameCol = false;
try {
    $db->query("SELECT name FROM users LIMIT 1");
    $db->single();
    $hasNameCol = true;
} catch (Exception $e) { $hasNameCol = false; }

$userDisplayExpr = $hasNameCol
    ? "COALESCE(NULLIF(u.name,''), u.email) AS user_display, u.email AS user_email, u.role AS user_role"
    : "u.email AS user_display, u.email AS user_email, u.role AS user_role";

// Filters
$search    = sanitize($_GET['search']    ?? '');
$action_f  = sanitize($_GET['action']    ?? '');
$role_f    = sanitize($_GET['role']      ?? '');
$user_f    = sanitize($_GET['user_id']   ?? '');
$date_from = sanitize($_GET['date_from'] ?? '');
$date_to   = sanitize($_GET['date_to']   ?? '');

$where    = "WHERE 1=1";
$bindings = [];

if (!empty($search)) {
    $where .= " AND (u.email LIKE :search OR al.action LIKE :search2 OR al.description LIKE :search3 OR al.ip_address LIKE :search4)";
    $bindings[':search']  = '%' . $search . '%';
    $bindings[':search2'] = '%' . $search . '%';
    $bindings[':search3'] = '%' . $search . '%';
    $bindings[':search4'] = '%' . $search . '%';
}
if (!empty($action_f)) {
    $where .= " AND al.action LIKE :action_f";
    $bindings[':action_f'] = '%' . $action_f . '%';
}
if (!empty($role_f)) {
    $where .= " AND u.role = :role_f";
    $bindings[':role_f'] = $role_f;
}
if (!empty($user_f)) {
    $where .= " AND al.user_id = :user_f";
    $bindings[':user_f'] = (int)$user_f;
}
if (!empty($date_from)) {
    $where .= " AND DATE(al.created_at) >= :date_from";
    $bindings[':date_from'] = $date_from;
}
if (!empty($date_to)) {
    $where .= " AND DATE(al.created_at) <= :date_to";
    $bindings[':date_to'] = $date_to;
}

$db->query("
    SELECT
        al.id,
        al.user_id,
        al.action,
        al.description,
        al.ip_address,
        al.created_at,
        {$userDisplayExpr}
    FROM audit_logs al
    LEFT JOIN users u ON al.user_id = u.id
    {$where}
    ORDER BY al.created_at DESC
");
foreach ($bindings as $k => $v) $db->bind($k, $v);
$logs = $db->resultSet() ?: [];

// Distinct actions for filter dropdown
$db->query("SELECT DISTINCT action FROM audit_logs ORDER BY action ASC");
$allActions = $db->resultSet() ?: [];

// ── ALL USERS IN THE SYSTEM (with activity counts) ─────────────────────────
$nameColSelect = $hasNameCol ? "COALESCE(NULLIF(u.name,''), u.email)" : "u.email";
$db->query("
    SELECT
        u.id,
        u.email,
        u.role,
        u.status,
        u.created_at,
        {$nameColSelect} AS display_name,
        COUNT(al.id) AS total_actions,
        MAX(al.created_at) AS last_active,
        SUM(CASE WHEN al.action IN ('staff_login','admin_login') THEN 1 ELSE 0 END) AS login_count
    FROM users u
    LEFT JOIN audit_logs al ON al.user_id = u.id
    GROUP BY u.id, u.email, u.role, u.status, u.created_at
    ORDER BY u.role ASC, u.email ASC
");
$allUsers = $db->resultSet() ?: [];

// Summary stats by role
$db->query("
    SELECT u.role, COUNT(DISTINCT al.user_id) as user_count, COUNT(*) as action_count
    FROM audit_logs al
    LEFT JOIN users u ON al.user_id = u.id
    GROUP BY u.role
");
$roleSummary = $db->resultSet() ?: [];

// Login/Logout stats
$db->query("
    SELECT
        u.role,
        SUM(CASE WHEN al.action IN ('staff_login','admin_login') THEN 1 ELSE 0 END) AS login_count,
        SUM(CASE WHEN al.action = 'logout' THEN 1 ELSE 0 END) AS logout_count
    FROM audit_logs al
    LEFT JOIN users u ON al.user_id = u.id
    WHERE al.action IN ('staff_login','admin_login','logout')
    GROUP BY u.role
");
$loginStats = $db->resultSet() ?: [];

// CSV Export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="audit_logs_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Date/Time','User','Email','Role','Action','Description','IP Address']);
    foreach ($logs as $log) {
        fputcsv($out, [
            $log['created_at'],
            $log['user_display'] ?? 'System',
            $log['user_email']   ?? '—',
            $log['user_role']    ?? '—',
            $log['action'],
            $log['description'],
            $log['ip_address'],
        ]);
    }
    fclose($out);
    exit;
}

function classifyAction(string $action): array {
    $a = strtolower($action);
    if ($a === 'staff_login' || $a === 'admin_login')                          return ['cls'=>'action-login',    'icon'=>'bi bi-box-arrow-in-right', 'label'=>'Login'];
    if ($a === 'logout')                                                        return ['cls'=>'action-logout',   'icon'=>'bi bi-box-arrow-right',    'label'=>'Logout'];
    if (str_contains($a,'payment'))                                             return ['cls'=>'action-payment',  'icon'=>'bi bi-cash-coin',          'label'=>'Payment'];
    if (str_contains($a,'record') || str_contains($a,'import'))                return ['cls'=>'action-record',   'icon'=>'bi bi-file-earmark-text',  'label'=>'Record'];
    if (str_contains($a,'admin') || str_contains($a,'register') || str_contains($a,'verify')) return ['cls'=>'action-admin', 'icon'=>'bi bi-shield-check', 'label'=>'Admin'];
    if (str_contains($a,'reminder') || str_contains($a,'email') || str_contains($a,'sms'))    return ['cls'=>'action-reminder','icon'=>'bi bi-bell',       'label'=>'Notification'];
    if (str_contains($a,'approve') || str_contains($a,'reject'))               return ['cls'=>'action-admin',   'icon'=>'bi bi-person-check',       'label'=>'Approval'];
    if (str_contains($a,'setting') || str_contains($a,'update'))               return ['cls'=>'action-record',  'icon'=>'bi bi-gear',               'label'=>'Settings'];
    return ['cls'=>'action-default', 'icon'=>'bi bi-circle-fill', 'label'=>ucfirst($action)];
}
?>
<?php include_once __DIR__ . '/../templates/header.php'; ?>

<style>
/* ── PAGE WRAPPER ───────────────────────────────────────────────────────── */
.page-wrapper { padding: 1.5rem; background: #f1f5f9; min-height: 100vh; }

/* ── HERO HEADER ─────────────────────────────────────────────────────────── */
.audit-hero {
    background: linear-gradient(135deg, #0f172a 0%, #1e293b 55%, #334155 100%);
    border-radius: 16px; padding: 1.6rem 2rem; margin-bottom: 1.5rem; color: #fff;
    display: flex; align-items: center; justify-content: space-between;
    flex-wrap: wrap; gap: 1rem;
    box-shadow: 0 8px 24px rgba(15,23,42,.25); position: relative; overflow: hidden;
}
.audit-hero::before {
    content:''; position:absolute; inset:0;
    background:url("data:image/svg+xml,%3Csvg width='60' height='60' viewBox='0 0 60 60' xmlns='http://www.w3.org/2000/svg'%3E%3Cg fill='%23ffffff' fill-opacity='0.03'%3E%3Cpath d='M36 34v-4h-2v4h-4v2h4v4h2v-4h4v-2h-4zm0-30V0h-2v4h-4v2h4v4h2V6h4V4h-4zM6 34v-4H4v4H0v2h4v4h2v-4h4v-2H6zM6 4V0H4v4H0v2h4v4h2V6h4V4H6z'/%3E%3C/g%3E%3C/svg%3E");
    pointer-events: none;
}
.audit-hero-title { font-size:1.45rem; font-weight:800; margin:0; color:#fff; position:relative; }
.audit-hero-sub   { font-size:.84rem; color:rgba(255,255,255,.65); margin:.2rem 0 0; position:relative; }
.hero-stat-pill {
    display:inline-flex; align-items:center; gap:6px;
    background:rgba(255,255,255,.12); border:1px solid rgba(255,255,255,.2);
    border-radius:10px; padding:.35rem 1rem;
    font-size:.82rem; font-weight:700; color:#fff; backdrop-filter:blur(8px);
    position: relative;
}
.btn-export {
    display:inline-flex; align-items:center; gap:6px;
    background:rgba(255,255,255,.15); border:1px solid rgba(255,255,255,.3);
    color:#fff; border-radius:9px; padding:.45rem 1rem; font-size:.82rem; font-weight:700;
    text-decoration:none; transition:background .15s; backdrop-filter:blur(8px); position:relative;
}
.btn-export:hover { background:rgba(255,255,255,.25); color:#fff; }

/* ── SUMMARY STAT CARDS ─────────────────────────────────────────────────── */
.summary-cards { display:grid; grid-template-columns:repeat(auto-fit, minmax(150px,1fr)); gap:1rem; margin-bottom:1.5rem; }
.s-card {
    background:#fff; border-radius:14px; padding:1.1rem 1.25rem;
    box-shadow:0 2px 12px rgba(0,0,0,.06); border:1px solid #e2e8f0;
    display:flex; align-items:center; gap:.9rem;
}
.s-card-icon { width:42px; height:42px; border-radius:10px; display:flex; align-items:center; justify-content:center; font-size:1.1rem; flex-shrink:0; }
.s-card-val  { font-size:1.45rem; font-weight:900; color:#0f172a; line-height:1; }
.s-card-lbl  { font-size:.7rem; font-weight:600; color:#64748b; text-transform:uppercase; letter-spacing:.04em; margin-top:2px; }
.s-icon-blue   { background:#dbeafe; color:#1d4ed8; }
.s-icon-green  { background:#d1fae5; color:#065f46; }
.s-icon-purple { background:#ede9fe; color:#4c1d95; }
.s-icon-amber  { background:#fef3c7; color:#92400e; }
.s-icon-cyan   { background:#cffafe; color:#164e63; }

/* ── ALL USERS PANEL ─────────────────────────────────────────────────────── */
.users-panel {
    background:#fff; border-radius:16px; box-shadow:0 4px 20px rgba(0,0,0,.07);
    border:1px solid #e2e8f0; margin-bottom:1.5rem; overflow:hidden;
}
.users-panel-header {
    background:linear-gradient(135deg,#1e40af,#7c3aed);
    padding:.85rem 1.5rem; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:.5rem;
}
.users-panel-header h6 { color:#fff; margin:0; font-weight:800; font-size:.9rem; }
.user-row { display:flex; align-items:center; gap:.75rem; padding:.7rem 1.25rem; border-bottom:1px solid #f8fafc; transition:background .1s; }
.user-row:last-child { border-bottom:none; }
.user-row:hover { background:#f8fafc; }
.user-avatar {
    width:36px; height:36px; border-radius:50%; display:flex; align-items:center; justify-content:center;
    font-size:.9rem; font-weight:700; flex-shrink:0; color:#fff;
}
.avatar-admin { background:linear-gradient(135deg,#4f46e5,#7c3aed); }
.avatar-staff { background:linear-gradient(135deg,#0ea5e9,#0284c7); }
.user-info-name  { font-weight:700; font-size:.82rem; color:#0f172a; }
.user-info-email { font-size:.7rem; color:#64748b; }
.user-stat-pill {
    display:inline-flex; align-items:center; gap:3px;
    font-size:.68rem; font-weight:700; padding:.2em .55em; border-radius:6px;
    background:#f1f5f9; color:#475569;
}
.user-stat-actions { background:#dbeafe; color:#1e40af; }
.user-stat-logins  { background:#d1fae5; color:#065f46; }
.user-last-active  { font-size:.69rem; color:#94a3b8; }
.filter-user-btn { font-size:.7rem; padding:.2rem .5rem; border-radius:6px; border:1px solid #e2e8f0; background:#f8fafc; color:#475569; text-decoration:none; }
.filter-user-btn:hover { background:#ede9fe; color:#4f46e5; border-color:#c4b5fd; }

/* ── ACTIVITY STRIP ─────────────────────────────────────────────────────── */
.activity-strip {
    display:flex; flex-wrap:wrap; gap:.6rem; align-items:center;
    background:#fff; border:1px solid #e2e8f0; border-radius:12px;
    padding:.85rem 1.25rem; margin-bottom:1rem;
    box-shadow:0 1px 6px rgba(0,0,0,.04);
}
.activity-strip-label { font-size:.75rem; font-weight:700; color:#475569; text-transform:uppercase; letter-spacing:.05em; }
.ls-badge {
    display:inline-flex; align-items:center; gap:5px;
    border-radius:8px; font-size:.76rem; font-weight:700; padding:.28rem .7rem;
}
.ls-login-admin  { background:#ede9fe; color:#4c1d95; border:1px solid #c4b5fd; }
.ls-login-staff  { background:#dbeafe; color:#1e40af; border:1px solid #bfdbfe; }
.ls-logout-admin { background:#fce7f3; color:#831843; border:1px solid #fbcfe8; }
.ls-logout-staff { background:#fee2e2; color:#991b1b; border:1px solid #fecaca; }

/* ── ROLE SUMMARY ───────────────────────────────────────────────────────── */
.role-summary { display:flex; flex-wrap:wrap; gap:.5rem; align-items:center; background:#f0f9ff; border:1px solid #bae6fd; border-radius:12px; padding:.75rem 1.25rem; margin-bottom:1rem; }
.role-pill { font-size:.78rem; font-weight:700; padding:.3em .75em; border-radius:8px; }
.rp-admin { background:#ede9fe; color:#4c1d95; }
.rp-staff { background:#dbeafe; color:#1e40af; }
.rp-sys   { background:#f1f5f9; color:#475569; }

/* ── FILTER BAR ─────────────────────────────────────────────────────────── */
.filter-card {
    background:#fff; border:1px solid #e2e8f0; border-radius:14px;
    padding:1.25rem 1.5rem; margin-bottom:1.5rem;
    box-shadow:0 2px 10px rgba(0,0,0,.05);
}
.filter-card .form-label { font-size:.72rem; font-weight:700; color:#374151; text-transform:uppercase; letter-spacing:.04em; margin-bottom:4px; }
.filter-card .form-control,
.filter-card .form-select {
    border-radius:8px; border:1.5px solid #e2e8f0; font-size:.83rem;
    color:#111827 !important; background-color:#fff !important;
}
.filter-card .form-control:focus,
.filter-card .form-select:focus { border-color:#6366f1; box-shadow:0 0 0 3px rgba(99,102,241,.12); }
.btn-filter {
    background:linear-gradient(135deg,#4f46e5,#6366f1);
    color:#fff; border:none; border-radius:8px; padding:.5rem 1.2rem; font-weight:700; font-size:.83rem;
}
.btn-filter:hover { opacity:.9; color:#fff; }
.btn-clear { background:#f1f5f9; color:#475569; border:1.5px solid #e2e8f0; border-radius:8px; padding:.5rem .9rem; font-weight:600; font-size:.83rem; text-decoration:none; display:inline-flex; align-items:center; }
.btn-clear:hover { background:#e2e8f0; color:#374151; }

/* ── MAIN TABLE CARD ─────────────────────────────────────────────────────── */
.table-card { background:#fff; border-radius:16px; overflow:hidden; box-shadow:0 4px 20px rgba(0,0,0,.07); border:1px solid #e2e8f0; }
.table-card-header {
    display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:.5rem;
    padding:1rem 1.5rem; border-bottom:1px solid #f1f5f9;
    background:linear-gradient(135deg,#f8fafc,#f1f5f9);
}
.table-card-title { font-size:.9rem; font-weight:800; color:#0f172a; display:flex; align-items:center; gap:.5rem; }
.count-badge { background:#1e293b; color:#fff; font-size:.68rem; font-weight:700; padding:.2em .65em; border-radius:6px; }
.log-table { width:100%; border-collapse:collapse; }
.log-table thead th {
    font-size:.68rem; font-weight:800; text-transform:uppercase; letter-spacing:.06em;
    color:#475569; background:#f8fafc; padding:.75rem 1rem;
    border-bottom:2px solid #e2e8f0; white-space:nowrap;
}
.log-table tbody td { font-size:.81rem; color:#1e293b; padding:.75rem 1rem; border-bottom:1px solid #f1f5f9; vertical-align:middle; }
.log-table tbody tr:hover { background:#f8fafc; }
.log-table tbody tr:last-child td { border-bottom:none; }
.td-date-main { font-weight:700; font-size:.78rem; color:#0f172a; }
.td-date-time { font-size:.7rem; color:#64748b; margin-top:1px; }
.user-cell-name  { font-weight:700; font-size:.82rem; color:#0f172a; }
.user-cell-email { font-size:.7rem; color:#64748b; margin-top:1px; }
.action-tag { display:inline-flex; align-items:center; gap:5px; font-size:.68rem; font-weight:700; padding:.28em .75em; border-radius:8px; white-space:nowrap; }
.action-login    { background:#d1fae5; color:#065f46; }
.action-logout   { background:#fee2e2; color:#991b1b; }
.action-payment  { background:#dbeafe; color:#1e40af; }
.action-record   { background:#fef3c7; color:#92400e; }
.action-admin    { background:#ede9fe; color:#4c1d95; }
.action-reminder { background:#e0f2fe; color:#0c4a6e; }
.action-default  { background:#f1f5f9; color:#475569; }
.role-badge { font-size:.66rem; font-weight:700; display:inline-flex; align-items:center; gap:3px; padding:.22em .6em; border-radius:6px; }
.role-admin  { background:#4f46e5; color:#fff; }
.role-staff  { background:#0ea5e9; color:#fff; }
.role-system { background:#64748b; color:#fff; }
.ip-code { font-family:'Courier New',monospace; font-size:.72rem; color:#475569; background:#f1f5f9; padding:2px 6px; border-radius:4px; }
.table-footer { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:.5rem; padding:.85rem 1.5rem; background:#f8fafc; border-top:1px solid #e2e8f0; font-size:.78rem; color:#64748b; }
.empty-state { text-align:center; padding:4rem 2rem; color:#94a3b8; }
.empty-state i { font-size:3rem; opacity:.25; display:block; margin-bottom:1rem; }
.desc-text { font-size:.78rem; color:#374151; }
.status-dot { width:8px; height:8px; border-radius:50%; display:inline-block; flex-shrink:0; }
.dot-active  { background:#22c55e; }
.dot-pending { background:#f59e0b; }
.dot-rejected{ background:#ef4444; }
.dot-locked  { background:#64748b; }

.navbar, .navbar * { color:#000 !important; }

@media (max-width:768px) {
    .audit-hero { padding:1.2rem 1.25rem; }
    .page-wrapper { padding:1rem; }
    .summary-cards { grid-template-columns:repeat(2,1fr); }
}
</style>

<div class="page-wrapper">

<!-- ── HERO HEADER ──────────────────────────────────────────────────────── -->
<div class="audit-hero">
    <div>
        <h2 class="audit-hero-title"><i class="bi bi-shield-lock me-2"></i>Audit Logs</h2>
        <p class="audit-hero-sub">All system activity — logins, payments, records, reminders, approvals</p>
    </div>
    <div class="d-flex align-items-center gap-2 flex-wrap">
        <span class="hero-stat-pill"><i class="bi bi-list-ul"></i> <?= number_format(count($logs)) ?> entries</span>
        <span class="hero-stat-pill"><i class="bi bi-people-fill"></i> <?= count($allUsers) ?> users</span>
        <a href="?export=csv&<?= http_build_query(['search'=>$search,'action'=>$action_f,'role'=>$role_f,'date_from'=>$date_from,'date_to'=>$date_to]) ?>"
           class="btn-export"><i class="bi bi-download"></i> Export CSV</a>
    </div>
</div>

<!-- ── SUMMARY STAT CARDS ────────────────────────────────────────────────── -->
<?php
$totalEntries = count($logs);
$totalAdmins = 0; $totalStaff = 0;
foreach ($roleSummary as $rs) {
    if (strtolower($rs['role'] ?? '') === 'admin') $totalAdmins = (int)$rs['user_count'];
    if (strtolower($rs['role'] ?? '') === 'staff') $totalStaff  = (int)$rs['user_count'];
}
$loginTotal = 0;
foreach ($loginStats as $ls) $loginTotal += (int)($ls['login_count'] ?? 0);
$activeUsers = count(array_filter($allUsers, fn($u) => strtolower($u['status'] ?? '') === 'active'));
?>
<div class="summary-cards">
    <div class="s-card">
        <div class="s-card-icon s-icon-blue"><i class="bi bi-journal-text"></i></div>
        <div><div class="s-card-val"><?= number_format($totalEntries) ?></div><div class="s-card-lbl">Log Entries</div></div>
    </div>
    <div class="s-card">
        <div class="s-card-icon s-icon-cyan"><i class="bi bi-people-fill"></i></div>
        <div><div class="s-card-val"><?= count($allUsers) ?></div><div class="s-card-lbl">Total Users</div></div>
    </div>
    <div class="s-card">
        <div class="s-card-icon s-icon-purple"><i class="bi bi-shield-halved"></i></div>
        <div><div class="s-card-val"><?= $totalAdmins ?></div><div class="s-card-lbl">Admins</div></div>
    </div>
    <div class="s-card">
        <div class="s-card-icon s-icon-green"><i class="bi bi-person-badge-fill"></i></div>
        <div><div class="s-card-val"><?= $totalStaff ?></div><div class="s-card-lbl">Staff</div></div>
    </div>
    <div class="s-card">
        <div class="s-card-icon s-icon-amber"><i class="bi bi-box-arrow-in-right"></i></div>
        <div><div class="s-card-val"><?= $loginTotal ?></div><div class="s-card-lbl">Total Logins</div></div>
    </div>
</div>

<!-- ── ALL USERS IN THE SYSTEM ────────────────────────────────────────────── -->
<div class="users-panel">
    <div class="users-panel-header">
        <h6><i class="bi bi-people-fill me-2"></i>All System Users
            <span style="background:rgba(255,255,255,.2);border-radius:6px;padding:1px 8px;font-size:.75rem;margin-left:6px;"><?= count($allUsers) ?></span>
        </h6>
        <span style="color:rgba(255,255,255,.7);font-size:.76rem;">Click <strong style="color:#fff;">Filter</strong> beside a user to see their activity</span>
    </div>
    <?php if (empty($allUsers)): ?>
    <div class="empty-state"><i class="bi bi-people"></i><p>No users found</p></div>
    <?php else: ?>
    <?php foreach ($allUsers as $u):
        $role = strtolower($u['role'] ?? '');
        $status = strtolower($u['status'] ?? '');
        $dotClass = match($status) { 'active'=>'dot-active','pending'=>'dot-pending','rejected'=>'dot-rejected','locked'=>'dot-locked',default=>'dot-active' };
        $avatarClass = $role === 'admin' ? 'avatar-admin' : 'avatar-staff';
        $initial = strtoupper(substr($u['display_name'] ?? $u['email'] ?? '?', 0, 1));
    ?>
    <div class="user-row">
        <div class="user-avatar <?= $avatarClass ?>"><?= $initial ?></div>
        <div style="flex:1;min-width:0;">
            <div class="user-info-name">
                <span class="status-dot <?= $dotClass ?>" style="margin-right:4px;"></span>
                <?= htmlspecialchars($u['display_name'] ?? $u['email'] ?? '—') ?>
            </div>
            <?php if (($u['display_name'] ?? '') !== $u['email']): ?>
            <div class="user-info-email"><?= htmlspecialchars($u['email'] ?? '') ?></div>
            <?php endif; ?>
        </div>
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <span class="role-badge <?= $role === 'admin' ? 'role-admin' : 'role-staff' ?>">
                <i class="bi bi-<?= $role === 'admin' ? 'shield-halved' : 'person-badge' ?>"></i>
                <?= ucfirst(htmlspecialchars($u['role'] ?? '—')) ?>
            </span>
            <?php if ((int)$u['total_actions'] > 0): ?>
            <span class="user-stat-pill user-stat-actions"><i class="bi bi-activity"></i> <?= number_format($u['total_actions']) ?> actions</span>
            <?php endif; ?>
            <?php if ((int)$u['login_count'] > 0): ?>
            <span class="user-stat-pill user-stat-logins"><i class="bi bi-box-arrow-in-right"></i> <?= $u['login_count'] ?> logins</span>
            <?php endif; ?>
            <?php if (!empty($u['last_active'])): ?>
            <span class="user-last-active"><i class="bi bi-clock me-1"></i><?= date('M j, Y', strtotime($u['last_active'])) ?></span>
            <?php else: ?>
            <span class="user-last-active">No activity</span>
            <?php endif; ?>
            <a href="?user_id=<?= $u['id'] ?>" class="filter-user-btn">
                <i class="bi bi-funnel"></i> Filter
            </a>
        </div>
    </div>
    <?php endforeach; ?>
    <?php endif; ?>
</div>

<!-- ── LOGIN ACTIVITY STRIP ──────────────────────────────────────────────── -->
<?php if (!empty($loginStats)): ?>
<div class="activity-strip">
    <span class="activity-strip-label"><i class="bi bi-person-check me-1"></i>Login Activity:</span>
    <?php foreach ($loginStats as $ls):
        $r = strtolower($ls['role'] ?? '');
        $rLabel = ucfirst($r ?: 'Unknown');
        if ($ls['login_count'] > 0): ?>
        <span class="ls-badge ls-login-<?= $r ?>">
            <i class="bi bi-box-arrow-in-right"></i>
            <?= $rLabel ?> Logins: <?= number_format($ls['login_count']) ?>
        </span>
        <?php endif;
        if ($ls['logout_count'] > 0): ?>
        <span class="ls-badge ls-logout-<?= $r ?>">
            <i class="bi bi-box-arrow-right"></i>
            <?= $rLabel ?> Logouts: <?= number_format($ls['logout_count']) ?>
        </span>
        <?php endif;
    endforeach; ?>
</div>
<?php endif; ?>

<!-- ── ROLE ACTIVITY SUMMARY ─────────────────────────────────────────────── -->
<?php if (!empty($roleSummary)): ?>
<div class="role-summary">
    <span class="activity-strip-label me-1">Activity by Role:</span>
    <?php foreach ($roleSummary as $rs):
        $r = strtolower($rs['role'] ?? '');
        $pillCls = match($r) { 'admin'=>'rp-admin','staff'=>'rp-staff', default=>'rp-sys' };
        $icon    = match($r) { 'admin'=>'🔐','staff'=>'👤', default=>'⚙️' };
    ?>
    <span class="role-pill <?= $pillCls ?>">
        <?= $icon ?> <?= ucfirst(htmlspecialchars($rs['role'] ?? 'System')) ?>:
        <?= $rs['user_count'] ?> user<?= $rs['user_count']!=1?'s':'' ?>,
        <?= number_format($rs['action_count']) ?> action<?= $rs['action_count']!=1?'s':'' ?>
    </span>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- ── FILTER BAR ──────────────────────────────────────────────────────────── -->
<div class="filter-card">
    <form method="GET">
        <div class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label">🔍 Search</label>
                <input type="search" class="form-control" name="search"
                    value="<?= htmlspecialchars($search) ?>"
                    placeholder="Email, action, description, IP…">
            </div>
            <div class="col-md-2">
                <label class="form-label">Action Type</label>
                <select class="form-select" name="action">
                    <option value="">All Actions</option>
                    <option value="staff_login"  <?= $action_f==='staff_login'?'selected':'' ?>>Staff Login</option>
                    <option value="admin_login"  <?= $action_f==='admin_login'?'selected':'' ?>>Admin Login</option>
                    <option value="logout"       <?= $action_f==='logout'?'selected':'' ?>>Logout</option>
                    <?php foreach ($allActions as $a):
                        if (in_array($a['action'],['staff_login','admin_login','logout'])) continue; ?>
                    <option value="<?= htmlspecialchars($a['action']) ?>" <?= $action_f===$a['action']?'selected':'' ?>>
                        <?= htmlspecialchars($a['action']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Role</label>
                <select class="form-select" name="role">
                    <option value="">All Roles</option>
                    <option value="admin" <?= $role_f==='admin'?'selected':'' ?>>🔐 Admin</option>
                    <option value="staff" <?= $role_f==='staff'?'selected':'' ?>>👤 Staff</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">From Date</label>
                <input type="date" class="form-control" name="date_from" value="<?= htmlspecialchars($date_from) ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label">To Date</label>
                <input type="date" class="form-control" name="date_to" value="<?= htmlspecialchars($date_to) ?>">
            </div>
            <?php if (!empty($user_f)): ?>
            <input type="hidden" name="user_id" value="<?= (int)$user_f ?>">
            <?php endif; ?>
            <div class="col-md-1 d-flex gap-1">
                <button type="submit" class="btn-filter flex-fill"><i class="bi bi-funnel-fill"></i></button>
                <a href="audit_logs.php" class="btn-clear"><i class="bi bi-x"></i></a>
            </div>
        </div>
        <?php if (!empty($user_f)): ?>
        <div class="mt-2">
            <span class="badge" style="background:#ede9fe;color:#4c1d95;font-size:.78rem;">
                <i class="bi bi-funnel me-1"></i>Filtered by user ID: <?= (int)$user_f ?>
                <a href="audit_logs.php" class="ms-2 text-decoration-none" style="color:#4c1d95;">✕ Clear</a>
            </span>
        </div>
        <?php endif; ?>
    </form>
</div>

<!-- ── MAIN TABLE ────────────────────────────────────────────────────────── -->
<div class="table-card">
    <div class="table-card-header">
        <div class="table-card-title">
            <i class="bi bi-shield-lock" style="color:#4f46e5;"></i>
            System Activity Log
            <span class="count-badge"><?= number_format(count($logs)) ?></span>
        </div>
        <a href="?export=csv&<?= http_build_query(['search'=>$search,'action'=>$action_f,'role'=>$role_f,'date_from'=>$date_from,'date_to'=>$date_to]) ?>"
           class="btn btn-sm fw-bold" style="background:#f1f5f9;color:#374151;border:1px solid #e2e8f0;border-radius:8px;font-size:.78rem;">
            <i class="bi bi-download me-1"></i>Export CSV
        </a>
    </div>

    <div class="table-responsive">
        <table class="log-table">
            <thead>
                <tr>
                    <th style="width:140px;">Date &amp; Time</th>
                    <th>User</th>
                    <th style="width:85px;">Role</th>
                    <th style="width:190px;">Action</th>
                    <th>Description</th>
                    <th style="width:130px;">IP Address</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($logs)): ?>
                <?php foreach ($logs as $log):
                    $ac        = classifyAction($log['action'] ?? '');
                    $role      = strtolower($log['user_role'] ?? '');
                    $roleClass = $role==='admin' ? 'role-admin' : ($role==='staff' ? 'role-staff' : 'role-system');
                    $roleIcon  = $role==='admin'
                        ? '<i class="bi bi-shield-halved"></i>'
                        : ($role==='staff' ? '<i class="bi bi-person-badge"></i>' : '<i class="bi bi-gear"></i>');
                    $display   = $log['user_display'] ?? '';
                    $email     = $log['user_email']   ?? '';
                    $showBoth  = $display && $email && $display !== $email;
                ?>
                <tr>
                    <td>
                        <div class="td-date-main"><?= date('M j, Y', strtotime($log['created_at'])) ?></div>
                        <div class="td-date-time"><?= date('g:i:s A', strtotime($log['created_at'])) ?></div>
                    </td>
                    <td>
                        <?php if (!empty($display)): ?>
                        <div class="user-cell-name"><?= htmlspecialchars($display) ?></div>
                        <?php if ($showBoth): ?>
                        <div class="user-cell-email"><?= htmlspecialchars($email) ?></div>
                        <?php endif; ?>
                        <?php else: ?>
                        <span style="font-size:.78rem;color:#94a3b8;">System / Unknown</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (!empty($log['user_role'])): ?>
                        <span class="role-badge <?= $roleClass ?>">
                            <?= $roleIcon ?> <?= ucfirst(htmlspecialchars($log['user_role'])) ?>
                        </span>
                        <?php else: ?>
                        <span class="role-badge role-system"><i class="bi bi-gear"></i> —</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span class="action-tag <?= $ac['cls'] ?>">
                            <i class="<?= $ac['icon'] ?>"></i>
                            <?= htmlspecialchars($log['action'] ?? '—') ?>
                        </span>
                    </td>
                    <td>
                        <span class="desc-text" title="<?= htmlspecialchars($log['description']??'') ?>">
                            <?= htmlspecialchars(mb_strimwidth($log['description'] ?? '—', 0, 100, '…')) ?>
                        </span>
                    </td>
                    <td>
                        <code class="ip-code"><?= htmlspecialchars($log['ip_address'] ?? '—') ?></code>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php else: ?>
                <tr>
                    <td colspan="6">
                        <div class="empty-state">
                            <i class="bi bi-shield-check"></i>
                            <h6 style="color:#94a3b8;font-weight:700;">No audit log entries found</h6>
                            <?php if (!empty($search)||!empty($action_f)||!empty($date_from)||!empty($role_f)||!empty($user_f)): ?>
                            <a href="audit_logs.php" class="btn btn-sm btn-outline-secondary mt-2">Clear Filters</a>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if (!empty($logs)): ?>
    <div class="table-footer">
        <span>Showing <strong><?= number_format(count($logs)) ?></strong> entries</span>
        <span>Latest: <?= !empty($logs[0]['created_at']) ? date('M j, Y g:i A', strtotime($logs[0]['created_at'])) : '—' ?></span>
    </div>
    <?php endif; ?>
</div>

</div><!-- /page-wrapper -->
<?php include_once __DIR__ . '/../templates/footer.php'; ?>