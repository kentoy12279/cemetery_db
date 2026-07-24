<?php
/**
 * STAFF Columbarium Transfer Queue
 *
 * Shows all records flagged DELINQUENT (is_delinquent = 1).
 * These are records reviewed and flagged by Staff or Admin from records.php.
 *
 * ══════════════════════════════════════════════════════════════════════
 * ACCESS RULES (STAFF VIEW)
 * ──────────────────────────────────────────────────────────────────────
 * • Staff may VIEW every record in this queue.
 * • Staff CANNOT restore a record to Active directly.
 * • Staff CANNOT confirm a Columbarium Transfer.
 * • Staff MAY submit a "Restore Request" with a reason/note. This sets
 *   restore_requested = 1 and notifies Admin. An Admin reviews the
 *   request from admin/columbarium_transfer.php and either approves
 *   (restores the record) or declines it (clears the request flag).
 * • Once a restore request is pending, Staff cannot submit another one
 *   for the same record until it's resolved by an Admin.
 *
 * This file is intentionally scoped to STAFF permissions only. It mirrors
 * admin/columbarium_transfer.php but never exposes admin-only actions
 * (restore_active, confirm_transfer). See admin/columbarium_transfer.php
 * for the full admin-capable version.
 * ══════════════════════════════════════════════════════════════════════
 */

require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/constants.php';

// Any authenticated staff member may access this page (view-only + request restore).
requireLogin();

$pageTitle       = 'Columbarium Transfer (Staff)';
$pageDescription = 'Records flagged Delinquent and queued for Columbarium Transfer — Staff view.';

global $db;

$currentUserRole = strtolower(trim($_SESSION['user_role'] ?? $_SESSION['role'] ?? 'staff'));
$currentUserId   = getCurrentUserId();

// ══════════════════════════════════════════════════════════════════════
// DB MIGRATION — Add tracking columns if missing (safe to run standalone)
// ══════════════════════════════════════════════════════════════════════
$migrationColumns = [
    'payment_mode'          => "ENUM('niche_5yr','annual_3yr') NOT NULL DEFAULT 'niche_5yr'",
    'linked_record_id'      => "INT NULL DEFAULT NULL",
    'annual_due_date'       => "DATE NULL DEFAULT NULL",
    'annual_years_unpaid'   => "TINYINT NOT NULL DEFAULT 0",
    'is_delinquent'         => "TINYINT(1) NOT NULL DEFAULT 0",
    'delinquent_flagged_at' => "DATETIME NULL DEFAULT NULL",
    'delinquent_reason'     => "VARCHAR(255) NULL DEFAULT NULL",
    'delinquent_notes'      => "TEXT NULL DEFAULT NULL",
    'reminder_sent_at'      => "DATETIME NULL DEFAULT NULL",
    'reminder_count'        => "SMALLINT NOT NULL DEFAULT 0",
    'reminder_stage'        => "VARCHAR(20) NULL DEFAULT NULL",
    'restore_requested'     => "TINYINT(1) NOT NULL DEFAULT 0",
    'restore_requested_at'  => "DATETIME NULL DEFAULT NULL",
    'restore_requested_by'  => "INT NULL DEFAULT NULL",
    'restore_request_note'  => "TEXT NULL DEFAULT NULL",
];
foreach ($migrationColumns as $colName => $colDef) {
    try {
        $db->query("SHOW COLUMNS FROM cemetery_records LIKE '$colName'");
        $exists = $db->single();
        if (!$exists) {
            $db->query("ALTER TABLE cemetery_records ADD COLUMN `$colName` $colDef");
            $db->execute();
        }
    } catch (\Throwable $e) { /* silently skip */ }
}

// ══════════════════════════════════════════════════════════════════════
// POST HANDLER  (STAFF-SAFE ACTIONS ONLY)
// ══════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'], $_POST['record_id'])) {
    $recordId = (int)$_POST['record_id'];
    $action   = sanitize($_POST['action']);

    // ── Submit a Restore Request (Staff-initiated, Admin approves later) ──
    if ($action === 'request_restore' && $recordId > 0) {
        $note = sanitize($_POST['restore_request_note'] ?? '');
        if (trim($note) === '') {
            setFlashMessage('danger', 'Please provide a reason for the restore request.');
        } else {
            $db->query("UPDATE cemetery_records SET
                            restore_requested      = 1,
                            restore_requested_at    = NOW(),
                            restore_requested_by    = :uid,
                            restore_request_note    = :note
                        WHERE id = :id AND is_delinquent = 1 AND restore_requested = 0
                          AND UPPER(TRIM(status)) <> 'TRANSFERRED'");
            $db->bind(':uid',  $currentUserId);
            $db->bind(':note', $note);
            $db->bind(':id',   $recordId);
            if ($db->execute()) {
                logAudit($currentUserId, 'request_restore',
                    "Staff ($currentUserRole) requested restore for record ID $recordId. Reason: $note. Pending Admin approval.");
                setFlashMessage('success', '📨 Restore request submitted. An Admin will review it shortly.');
            } else {
                setFlashMessage('danger', 'Could not submit restore request. It may already be pending or the record was transferred.');
            }
        }
    }

    // ── Any other action (restore_active, confirm_transfer, etc.) is Admin-only ──
    else {
        setFlashMessage('danger', '⛔ Access Denied. That action requires Admin privileges.');
    }

    $q = http_build_query(array_filter([
        'search' => $_GET['search'] ?? '',
        'page'   => $_GET['page']   ?? 1,
    ], fn($v) => $v !== '' && $v !== 0));
    header("Location: columbarium_transfer.php" . ($q ? "?$q" : ''));
    exit;
}

// ══════════════════════════════════════════════════════════════════════
// QUERY PARAMS
// ══════════════════════════════════════════════════════════════════════
$search = sanitize($_GET['search'] ?? '');
$page   = max(1, (int)($_GET['page'] ?? 1));
$limit  = 25;
$offset = ($page - 1) * $limit;

$whereClauses = ["cr.is_delinquent = 1"];
$params = [];

if (!empty($search)) {
    $whereClauses[] = "(cr.deceased_name LIKE :search OR cr.record_code LIKE :search OR cr.payer_name LIKE :search)";
    $params[':search'] = "%$search%";
}

$whereSQL = 'WHERE ' . implode(' AND ', $whereClauses);

$db->query("SELECT COUNT(*) AS total FROM cemetery_records cr $whereSQL");
foreach ($params as $k => $v) $db->bind($k, $v);
$totalRecords = (int)($db->single()['total'] ?? 0);
$totalPages   = max(1, (int)ceil($totalRecords / $limit));

$db->query("
    SELECT
        cr.id, cr.record_code, cr.deceased_name, cr.address,
        cr.date_of_death, cr.burial_date,
        cr.block, cr.lot, cr.layer, cr.grave_type,
        cr.status, cr.payment_mode, cr.annual_due_date,
        cr.is_locked, cr.lock_reason,
        cr.is_delinquent, cr.delinquent_reason, cr.delinquent_flagged_at, cr.delinquent_notes,
        cr.restore_requested, cr.restore_requested_at, cr.restore_request_note,
        COALESCE(NULLIF(TRIM(cr.payer_name),''), (
            SELECT p1.payer_name FROM payments p1
            WHERE p1.record_id = cr.id AND LOWER(TRIM(p1.status)) = 'confirmed'
            ORDER BY p1.id DESC LIMIT 1
        )) AS payer_name,
        cr.payer_contact, cr.email,
        COALESCE(cr.total_due, 0)       AS niche_due,
        COALESCE(cr.maintenance_due, 0) AS maintenance_due,
        COALESCE(cr.exhume_due, 0)      AS exhume_due,
        COALESCE((
            SELECT SUM(p.amount) FROM payments p
            WHERE p.record_id = cr.id AND LOWER(TRIM(p.status)) = 'confirmed'
        ), 0) AS total_paid
    FROM cemetery_records cr
    $whereSQL
    ORDER BY cr.delinquent_flagged_at DESC
    LIMIT :limit OFFSET :offset
");
foreach ($params as $k => $v) $db->bind($k, $v);
$db->bind(':limit',  $limit);
$db->bind(':offset', $offset);
$records = $db->resultSet() ?: [];

foreach ($records as &$rec) {
    $rec['grave_type'] = (!empty($rec['layer']) && $rec['layer'] > 0) ? 'Layer' : 'Floor';
    $parts = [];
    if ($rec['block']) $parts[] = 'Blk ' . $rec['block'];
    if ($rec['lot'])   $parts[] = 'Lot '  . $rec['lot'];
    if ($rec['layer']) $parts[] = 'Lyr '  . $rec['layer'];
    $rec['location'] = implode(', ', $parts) ?: 'TBD';

    $rec['transferred'] = (strtoupper(trim($rec['status'])) === 'TRANSFERRED');
}
unset($rec);

// ── Summary counts ──────────────────────────────────────────────────
$db->query("SELECT
    SUM(CASE WHEN UPPER(TRIM(status)) != 'TRANSFERRED' THEN 1 ELSE 0 END) AS total_pending,
    SUM(CASE WHEN UPPER(TRIM(status)) = 'TRANSFERRED' THEN 1 ELSE 0 END) AS total_transferred,
    SUM(CASE WHEN restore_requested = 1 AND UPPER(TRIM(status)) != 'TRANSFERRED' THEN 1 ELSE 0 END) AS total_restore_pending
FROM cemetery_records WHERE is_delinquent = 1");
$summary = $db->single() ?: ['total_pending' => 0, 'total_transferred' => 0, 'total_restore_pending' => 0];
$summary['total_delinquent'] = (int)$summary['total_pending'] + (int)$summary['total_transferred'];

function buildUrl(int $pageNum, string $search): string {
    return 'columbarium_transfer.php?' . http_build_query(array_filter(
        ['page' => $pageNum, 'search' => $search],
        fn($v) => $v !== '' && $v !== 0
    ));
}
?>
<?php include '../templates/header.php'; ?>

<link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;700&display=swap" rel="stylesheet">

<style>
:root {
    --ct-bg:#f5f6fa; --ct-surface:#fff; --ct-border:#e8eaf0;
    --ct-radius:12px; --ct-shadow:0 2px 12px rgba(13,27,42,.07);
}
.ct-page { font-family:'Sora',sans-serif; background:var(--ct-bg); min-height:100vh; }

/* Header — teal theme to match staff/records.php */
.ct-header { background:linear-gradient(135deg,#042f2e 0%,#0f766e 55%,#083c3a 100%); border-radius:16px; padding:1.4rem 2rem; margin-bottom:1.4rem; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:.9rem; box-shadow:0 6px 28px rgba(4,47,46,.28); position:relative; overflow:hidden; }
.ct-header::before { content:''; position:absolute; top:-50px; right:-50px; width:220px; height:220px; border-radius:50%; background:rgba(45,212,191,.12); pointer-events:none; }
.ct-header h2 { margin:0; font-size:1.3rem; font-weight:800; color:#fff; display:flex; align-items:center; gap:.55rem; letter-spacing:-.02em; }
.ct-header p  { margin:.25rem 0 0; color:rgba(255,255,255,.6); font-size:.78rem; }
.ct-header-actions { display:flex; gap:.55rem; flex-wrap:wrap; align-items:center; }

.ct-btn { display:inline-flex; align-items:center; gap:.38rem; padding:.45rem 1rem; border-radius:9px; font-size:.77rem; font-weight:700; text-decoration:none; border:none; cursor:pointer; transition:all .18s; white-space:nowrap; font-family:'Sora',sans-serif; }
.ct-btn:hover { transform:translateY(-1px); text-decoration:none; }
.ct-btn-ghost   { background:rgba(255,255,255,.12); color:#fff; border:1px solid rgba(255,255,255,.2); }
.ct-btn-ghost:hover { background:rgba(255,255,255,.22); color:#fff; }
.ct-btn-outline { background:#fff; color:#374151; border:1px solid var(--ct-border); }
.ct-btn-outline:hover { background:#f8fafc; color:#1e293b; }

/* Staff notice */
.staff-notice { display:flex; align-items:center; gap:10px; background:#f0fdfa; border:1px solid #99f6e4; border-radius:12px; padding:10px 16px; margin-bottom:16px; font-size:.8rem; color:#115e59; }

/* Summary cards */
.summary-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(180px,1fr)); gap:1rem; margin-bottom:1.2rem; }
.summary-card { background:#fff; border-radius:14px; padding:1.1rem 1.3rem; box-shadow:var(--ct-shadow); border:1px solid var(--ct-border); display:flex; flex-direction:column; gap:4px; }
.summary-card .sc-num  { font-size:2rem; font-weight:900; line-height:1; font-family:'JetBrains Mono',monospace; }
.summary-card .sc-label{ font-size:.7rem; font-weight:700; text-transform:uppercase; letter-spacing:.07em; color:#64748b; }
.sc-total   .sc-num { color:#0a0a0a; }
.sc-pending .sc-num { color:#7c3aed; }
.sc-done    .sc-num { color:#059669; }
.sc-restore { background:#fef9c3; border-color:#fde68a; }
.sc-restore .sc-num { color:#92400e; }
.sc-restore .sc-label { color:#92400e; }
.sc-role   { background:#f0fdfa; border-color:#99f6e4; }
.sc-role .sc-num { color:#0f766e; font-size:1rem; font-family:'Sora',sans-serif; font-weight:800; }
.sc-role .sc-label { color:#115e59; }

/* Filter card */
.filter-card { background:#fff; border:1px solid var(--ct-border); border-radius:12px; padding:1rem 1.2rem; margin-bottom:1rem; box-shadow:var(--ct-shadow); }
.filter-card .form-label { font-size:.7rem; font-weight:700; color:#64748b; text-transform:uppercase; letter-spacing:.06em; margin-bottom:4px; display:block; }
.filter-card .form-control { font-size:.81rem; border:1.5px solid #e2e8f0; border-radius:8px; color:#1e293b !important; background:#f8fafc !important; padding:.42rem .75rem; }
.filter-card .form-control:focus { border-color:#0d9488; box-shadow:0 0 0 3px rgba(13,148,136,.12); }
.filter-card .input-group-text { background:#f8fafc; border:1.5px solid #e2e8f0; border-right:none; border-radius:8px 0 0 8px; color:#94a3b8; }
.filter-card .input-group .form-control { border-left:none; border-radius:0 8px 8px 0; }

/* Table */
.table-card { background:#fff; border:1px solid var(--ct-border); border-radius:16px; overflow:hidden; box-shadow:var(--ct-shadow); margin-bottom:1.5rem; }
.table-card-header { display:flex; align-items:center; justify-content:space-between; padding:.9rem 1.25rem; border-bottom:1px solid #f1f5f9; flex-wrap:wrap; gap:.6rem; }
.table-card-title { font-size:.88rem; font-weight:700; color:#1e293b; display:flex; align-items:center; gap:.5rem; margin:0; }
.badge-count { background:#f5f3ff; color:#5b21b6; border:1px solid #ddd6fe; border-radius:20px; font-size:.66rem; font-weight:700; padding:2px 9px; }
.badge-done  { background:#f0fdf4; color:#065f46; border:1px solid #bbf7d0; border-radius:20px; font-size:.66rem; font-weight:700; padding:2px 9px; }
.badge-restore { background:#fffbeb; color:#92400e; border:1px solid #fde68a; border-radius:20px; font-size:.66rem; font-weight:700; padding:2px 9px; }

.ct-table { width:100%; border-collapse:collapse; font-size:.78rem; min-width:1020px; font-family:'Sora',sans-serif; }
.ct-table thead th { font-size:.64rem; font-weight:700; text-transform:uppercase; letter-spacing:.07em; color:#94a3b8; background:#f8fafc; padding:.6rem .9rem; border-bottom:2px solid #e8eaf0; white-space:nowrap; }
.ct-table tbody td { padding:.7rem .9rem; border-bottom:1px solid #f8fafc; color:#374151; vertical-align:middle; }
.ct-table tbody tr:last-child td { border-bottom:none; }
.ct-table tbody tr:hover td { background:#fafbff; }
.ct-table th:last-child,.ct-table td:last-child { position:sticky; right:0; z-index:2; background:#fff; box-shadow:-3px 0 10px rgba(0,0,0,.05); min-width:170px; }
.ct-table th:last-child { background:#f8fafc; z-index:3; }

/* Row states */
.row-pending    td { background:#faf5ff !important; border-bottom:1px solid #ede9fe !important; }
.row-pending:hover td { background:#f3e8ff !important; }
.row-pending td:last-child { background:#faf5ff !important; }
.row-restore-pending td { background:#fffbeb !important; border-bottom:1px solid #fde68a !important; }
.row-restore-pending:hover td { background:#fef3c7 !important; }
.row-restore-pending td:last-child { background:#fffbeb !important; }
.row-transferred td { background:#f0fdf4 !important; border-bottom:1px solid #dcfce7 !important; opacity:.82; }
.row-transferred:hover td { background:#dcfce7 !important; }
.row-transferred td:last-child { background:#f0fdf4 !important; }

.rec-code { font-family:'JetBrains Mono',monospace; font-size:.78rem; font-weight:700; color:#7c3aed; background:#f5f3ff; padding:2px 8px; border-radius:5px; display:inline-block; }
.row-transferred .rec-code { color:#059669 !important; background:#dcfce7 !important; }
.row-restore-pending .rec-code { color:#92400e !important; background:#fef3c7 !important; }
.loc-code { font-family:'JetBrains Mono',monospace; font-size:.7rem; font-weight:600; color:#0f766e; background:#f0fdfa; border-radius:5px; padding:2px 7px; }
.grave-pill { font-size:.63rem; font-weight:700; padding:2px 8px; border-radius:20px; background:#e0f2fe; color:#0369a1; }
.mode-pill  { font-size:.6rem; font-weight:700; padding:2px 7px; border-radius:20px; display:inline-block; }
.mode-niche  { background:#e0e7ff; color:#3730a3; }
.mode-annual { background:#fce7f3; color:#86198f; }

.status-pill { display:inline-flex; align-items:center; gap:5px; font-size:.67rem; font-weight:700; padding:3px 10px; border-radius:20px; white-space:nowrap; }
.pill-delinquent  { background:#0a0a0a; color:#fca5a5; border:1px solid #3f3f3f; }
.pill-transferred { background:#dcfce7; color:#065f46; border:1px solid #86efac; }
.pill-restore-pending { background:#fef9c3; color:#713f12; border:1px solid #fde68a; }

.reason-chip { display:inline-flex; align-items:center; gap:4px; background:#f5f3ff; border:1px solid #ddd6fe; border-radius:8px; padding:3px 9px; font-size:.67rem; font-weight:700; color:#5b21b6; max-width:220px; word-break:break-word; white-space:normal; line-height:1.35; }
.flagged-date { font-size:.66rem; color:#94a3b8; display:block; margin-top:3px; }

/* Action buttons */
.ap-act { display:flex; gap:5px; flex-wrap:wrap; }
.act-btn { display:inline-flex; align-items:center; gap:4px; padding:.35rem .8rem; border-radius:8px; font-size:.72rem; font-weight:700; cursor:pointer; border:none; transition:all .15s; white-space:nowrap; font-family:'Sora',sans-serif; }
.act-btn:hover { transform:translateY(-1px); }
.act-request { background:#fef9c3; color:#713f12; border:1px solid #fde68a; }
.act-request:hover { background:#ca8a04; color:#fff; border-color:#a16207; }
.act-view { background:#f0f4ff; color:#3730a3; border:1px solid #c7d2fe; }
.act-view:hover { background:#0d9488; color:#fff; border-color:#0f766e; }
.act-pending-badge { background:#fffbeb; color:#92400e; border:1px solid #fde68a; font-size:.68rem; }
.act-done { background:#dcfce7; color:#065f46; border:1px solid #86efac; font-size:.68rem; }

.no-action-note { font-size:.66rem; color:#94a3b8; font-style:italic; text-align:center; }

/* Flash */
.flash-alert   { display:flex; align-items:center; gap:10px; padding:11px 16px; border-radius:11px; font-size:.82rem; font-weight:500; margin-bottom:16px; border:1px solid transparent; }
.flash-success { background:#f0fdf4; color:#15803d; border-color:#bbf7d0; }
.flash-danger  { background:#fff1f2; color:#be123c; border-color:#fecdd3; }
.modal-content { border-radius:16px !important; border:none !important; }

/* Pagination */
.pagination-wrap { display:flex; justify-content:space-between; align-items:center; padding:.8rem 1.25rem; border-top:1px solid #f1f5f9; background:#fafbfc; flex-wrap:wrap; gap:.6rem; }
.pag-info { font-size:.77rem; color:#64748b; }
.pag-list { display:flex; gap:4px; list-style:none; margin:0; padding:0; }
.pag-list .pag-item a,.pag-list .pag-item span { display:flex; align-items:center; justify-content:center; min-width:30px; height:30px; border-radius:7px; font-size:.76rem; font-weight:600; border:1px solid #e2e8f0; background:#fff; color:#374151; text-decoration:none; padding:0 7px; transition:all .15s; }
.pag-list .pag-item a:hover { background:#f0fdfa; border-color:#99f6e4; color:#0f766e; }
.pag-list .pag-item.active span { background:#0d9488; border-color:#0d9488; color:#fff; }

/* Empty */
.empty-state { text-align:center; padding:60px 20px; }
.empty-state i { font-size:2.6rem; color:#cbd5e1; margin-bottom:14px; display:block; }
.empty-state h6 { color:#374151; font-weight:700; margin-bottom:4px; }
.empty-state p  { color:#94a3b8; font-size:.81rem; margin:0; }

@media(max-width:767px){ .ct-header{ padding:1rem 1.1rem; } }
</style>

<div class="ct-page">
<div class="container-fluid px-3 py-3">

<?php if ($flash = getFlashMessage()): ?>
<div class="flash-alert flash-<?= $flash['type'] ?>">
    <i class="bi bi-<?= $flash['type'] === 'success' ? 'check-circle-fill' : 'exclamation-octagon-fill' ?>"></i>
    <?= htmlspecialchars($flash['message']) ?>
</div>
<?php endif; ?>

<!-- PAGE HEADER -->
<div class="ct-header">
    <div>
        <h2>
            <i class="bi bi-building"></i>
            Columbarium Transfer
            <span style="background:rgba(255,255,255,.15);padding:.14rem .6rem;border-radius:8px;font-size:.82rem;">
                Staff · Delinquent Records
            </span>
        </h2>
        <p>LGU Cemetery — Records flagged Delinquent · No Penalty Ever</p>
    </div>
    <div class="ct-header-actions">
        <a href="records.php" class="ct-btn ct-btn-ghost">
            <i class="bi bi-arrow-left"></i> Back to Records
        </a>
        <a href="archive_record.php" class="ct-btn ct-btn-ghost">
            <i class="bi bi-archive"></i> Archived Records
        </a>
       
    </div>
</div>

<!-- STAFF PERMISSIONS NOTICE -->
<div class="staff-notice">
    <i class="bi bi-info-circle-fill" style="color:#0f766e;flex-shrink:0;"></i>
    <span>
        <strong>Staff role.</strong> You can view every record here and submit a <strong>Restore Request</strong> with a reason.
        <strong>Only an Admin can approve a restore or confirm the final Columbarium Transfer.</strong>
        Once you submit a request, it stays pending until an Admin reviews it.
    </span>
</div>

<!-- SUMMARY CARDS -->
<div class="summary-grid">
    <div class="summary-card sc-total">
        <span class="sc-num"><?= number_format((int)$summary['total_delinquent']) ?></span>
        <span class="sc-label">⚫ Total Delinquent</span>
    </div>
    <div class="summary-card sc-pending">
        <span class="sc-num"><?= number_format((int)$summary['total_pending']) ?></span>
        <span class="sc-label">🟣 Pending Transfer</span>
    </div>
    <div class="summary-card sc-restore">
        <span class="sc-num"><?= number_format((int)$summary['total_restore_pending']) ?></span>
        <span class="sc-label">🕓 Restore Requests Pending</span>
    </div>
    <div class="summary-card sc-done">
        <span class="sc-num"><?= number_format((int)$summary['total_transferred']) ?></span>
        <span class="sc-label">✅ Transferred</span>
    </div>
</div>

<!-- FILTER -->
<div class="filter-card">
    <form method="GET" class="d-flex gap-2 flex-wrap align-items-end">
        <div class="flex-grow-1" style="min-width:220px;">
            <label class="form-label">Search</label>
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search" style="font-size:.78rem;"></i></span>
                <input type="search" class="form-control" name="search"
                       value="<?= htmlspecialchars($search) ?>"
                       placeholder="Search name, record code, payer…">
            </div>
        </div>
        <div class="d-flex gap-2">
            <button type="submit" class="ct-btn" style="background:#0d9488;color:#fff;padding:.45rem 1.1rem;">
                <i class="bi bi-funnel-fill"></i> Filter
            </button>
            <?php if (!empty($search)): ?>
            <a href="columbarium_transfer.php" class="ct-btn ct-btn-outline"><i class="bi bi-x-lg"></i> Clear</a>
            <?php endif; ?>
        </div>
    </form>
</div>

<!-- ═══════════════════════════════════════════════════════════════
     MODAL: Request Restore (Staff → pending Admin approval)
═══════════════════════════════════════════════════════════════ -->
<div class="modal fade" id="requestRestoreModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header" style="background:linear-gradient(135deg,#92400e,#ca8a04);border:none;border-radius:16px 16px 0 0;padding:18px 22px;">
                <h6 class="modal-title" style="color:#fff;font-weight:700;margin:0;display:flex;align-items:center;gap:8px;">
                    <i class="bi bi-send-fill"></i> Request Restore to Active
                </h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <input type="hidden" name="action"    value="request_restore">
                <input type="hidden" name="record_id" id="reqRecordId">
                <div class="modal-body" style="padding:20px 22px;">

                    <div style="background:#fffbeb;border:1px solid #fde68a;border-radius:10px;padding:11px 15px;font-size:.8rem;color:#92400e;margin-bottom:16px;">
                        <i class="bi bi-info-circle-fill me-2"></i>
                        <strong>Staff Action.</strong> This sends a restore request to Admin for review. It does not
                        change the record yet — an Admin must approve it before the record returns to Active.
                    </div>

                    <div id="reqRecordInfo" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px 14px;font-size:.82rem;margin-bottom:14px;"></div>

                    <div>
                        <label style="font-size:.78rem;font-weight:700;color:#374151;display:block;margin-bottom:5px;">
                            Reason for Restore Request <span style="color:#dc2626;">*</span>
                        </label>
                        <textarea class="form-control" name="restore_request_note" rows="3" required
                                  style="font-size:.82rem;border-radius:8px;border:1.5px solid #e2e8f0;"
                                  placeholder="Explain why this record should be restored to active (e.g. Payment received, LGU decision, data correction)…"></textarea>
                    </div>
                </div>
                <div class="modal-footer" style="padding:14px 22px;gap:8px;">
                    <button type="submit" class="btn"
                            style="background:#ca8a04;color:#fff;border-radius:9px;font-weight:700;font-size:.82rem;padding:.45rem 1.2rem;">
                        <i class="bi bi-send-fill me-1"></i> Submit Restore Request
                    </button>
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal" style="border-radius:9px;font-size:.82rem;">Cancel</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════
     MODAL: Record Detail (view only)
═══════════════════════════════════════════════════════════════ -->
<div class="modal fade" id="detailModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header" style="background:linear-gradient(135deg,#0f766e,#0d9488);border:none;border-radius:16px 16px 0 0;padding:18px 22px;">
                <h6 class="modal-title" style="color:#fff;font-weight:700;display:flex;align-items:center;gap:8px;margin:0;">
                    <i class="bi bi-person-vcard"></i> Delinquent Record — Details
                </h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="detailBody" style="padding:20px 22px;"></div>
            <div class="modal-footer" style="border-top:1px solid #f1f5f9;padding:14px 22px;">
                <button class="btn btn-outline-secondary" data-bs-dismiss="modal" style="border-radius:9px;font-size:.82rem;">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- MAIN TABLE -->
<div class="table-card">
    <div class="table-card-header">
        <h6 class="table-card-title">
            <i class="bi bi-building" style="color:#0d9488;"></i>
            Columbarium Transfer Queue
            <span class="badge-count">⚫ <?= number_format($totalRecords) ?> total</span>
            <?php if ((int)$summary['total_restore_pending'] > 0): ?>
            <span class="badge-restore">🕓 <?= number_format((int)$summary['total_restore_pending']) ?> restore requested</span>
            <?php endif; ?>
            <?php if ((int)$summary['total_transferred'] > 0): ?>
            <span class="badge-done">✅ <?= number_format((int)$summary['total_transferred']) ?> transferred</span>
            <?php endif; ?>
        </h6>
        <span style="font-size:.75rem;color:#94a3b8;display:flex;align-items:center;gap:5px;">
            <i class="bi bi-lock-fill"></i> Admin required to restore or confirm transfer
        </span>
    </div>

    <div class="table-responsive">
        <table class="ct-table">
            <thead>
                <tr>
                    <th style="padding-left:18px;">Control #</th>
                    <th>Deceased Name</th>
                    <th>Payer / Client</th>
                    <th>Mode</th>
                    <th>Location</th>
                    <th>Delinquency Reason</th>
                    <th>Flagged Date</th>
                    <th>Status</th>
                    <th style="padding-right:18px;">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($records)): ?>
                    <?php foreach ($records as $r): ?>
                    <?php
                        $rowClass = $r['transferred'] ? 'row-transferred' : ($r['restore_requested'] ? 'row-restore-pending' : 'row-pending');
                        if ($r['transferred']) {
                            $statusPill = '<span class="status-pill pill-transferred"><span style="width:6px;height:6px;border-radius:50%;background:#059669;flex-shrink:0;"></span>Transferred</span>';
                        } elseif ($r['restore_requested']) {
                            $statusPill = '<span class="status-pill pill-restore-pending"><span style="width:6px;height:6px;border-radius:50%;background:#ca8a04;flex-shrink:0;"></span>Restore Requested</span>';
                        } else {
                            $statusPill = '<span class="status-pill pill-delinquent"><span style="width:6px;height:6px;border-radius:50%;background:#fca5a5;flex-shrink:0;"></span>Delinquent</span>';
                        }
                        $totalDue   = floatval($r['niche_due']) + floatval($r['maintenance_due']) + floatval($r['exhume_due']);
                        $totalPaid  = floatval($r['total_paid']);
                        $balance    = max(0, $totalDue - $totalPaid);
                    ?>
                    <tr class="<?= $rowClass ?>">

                        <td style="padding-left:18px;">
                            <span class="rec-code"><?= htmlspecialchars($r['record_code']) ?></span>
                        </td>

                        <td>
                            <span style="font-weight:600;color:#1e293b;"><?= htmlspecialchars($r['deceased_name']) ?></span>
                            <?php if (!empty($r['burial_date'])): ?>
                            <br><small style="font-size:.65rem;color:#94a3b8;">Buried: <?= date('M j, Y', strtotime($r['burial_date'])) ?></small>
                            <?php endif; ?>
                        </td>

                        <td>
                            <span style="font-size:.78rem;"><?= htmlspecialchars($r['payer_name'] ?: '—') ?></span>
                            <?php if (!empty($r['payer_contact'])): ?>
                            <br><small style="font-size:.65rem;color:#94a3b8;"><?= htmlspecialchars($r['payer_contact']) ?></small>
                            <?php endif; ?>
                        </td>

                        <td>
                            <?php if ($r['payment_mode'] === 'annual_3yr'): ?>
                            <span class="mode-pill mode-annual">🔗 Annual 3-Yr</span>
                            <?php else: ?>
                            <span class="mode-pill mode-niche">🆕 Niche 5-Yr</span>
                            <?php endif; ?>
                            <br><span class="grave-pill" style="margin-top:3px;display:inline-block;"><?= htmlspecialchars($r['grave_type']) ?></span>
                        </td>

                        <td><span class="loc-code"><?= htmlspecialchars($r['location']) ?></span></td>

                        <td>
                            <span class="reason-chip">
                                <i class="bi bi-flag-fill" style="font-size:.6rem;flex-shrink:0;"></i>
                                <?= htmlspecialchars($r['delinquent_reason'] ?: 'LGU Threshold Reached') ?>
                            </span>
                            <?php if (!empty($r['delinquent_notes'])): ?>
                            <br><small style="font-size:.64rem;color:#94a3b8;margin-top:3px;display:block;"><?= htmlspecialchars(mb_strimwidth($r['delinquent_notes'], 0, 60, '…')) ?></small>
                            <?php endif; ?>
                        </td>

                        <td>
                            <?php if (!empty($r['delinquent_flagged_at'])): ?>
                            <span style="font-size:.75rem;font-weight:600;color:#374151;">
                                <?= date('M j, Y', strtotime($r['delinquent_flagged_at'])) ?>
                            </span>
                            <br><small style="font-size:.64rem;color:#94a3b8;">
                                <?= date('g:i A', strtotime($r['delinquent_flagged_at'])) ?>
                            </small>
                            <?php else: ?>
                            <span style="color:#94a3b8;">—</span>
                            <?php endif; ?>
                        </td>

                        <td>
                            <?= $statusPill ?>
                            <?php if ($r['restore_requested'] && !empty($r['restore_requested_at'])): ?>
                            <br><small style="font-size:.63rem;color:#92400e;">Requested <?= date('M j, Y', strtotime($r['restore_requested_at'])) ?></small>
                            <?php endif; ?>
                        </td>

                        <!-- Actions -->
                        <td style="padding-right:18px;">
                            <div class="ap-act">
                                <!-- View detail always available -->
                                <button class="act-btn act-view"
                                    onclick='openDetail(<?= htmlspecialchars(json_encode([
                                        "record_code"     => $r["record_code"],
                                        "deceased_name"   => $r["deceased_name"],
                                        "payer_name"      => $r["payer_name"] ?? "",
                                        "payer_contact"   => $r["payer_contact"] ?? "",
                                        "email"           => $r["email"] ?? "",
                                        "address"         => $r["address"] ?? "",
                                        "location"        => $r["location"],
                                        "burial_date"     => $r["burial_date"] ?? "",
                                        "payment_mode"    => $r["payment_mode"],
                                        "annual_due_date" => $r["annual_due_date"] ?? "",
                                        "delinquent_reason" => $r["delinquent_reason"] ?? "",
                                        "delinquent_notes"  => $r["delinquent_notes"] ?? "",
                                        "delinquent_flagged_at" => $r["delinquent_flagged_at"] ?? "",
                                        "restore_requested" => (bool)$r["restore_requested"],
                                        "restore_requested_at" => $r["restore_requested_at"] ?? "",
                                        "restore_request_note" => $r["restore_request_note"] ?? "",
                                        "total_due"       => $totalDue,
                                        "total_paid"      => $totalPaid,
                                        "balance"         => $balance,
                                        "transferred"     => $r["transferred"],
                                        "lock_reason"     => $r["lock_reason"] ?? "",
                                    ])) ?>)'>
                                    <i class="bi bi-eye"></i> View
                                </button>

                                <?php if (!$r['transferred'] && !$r['restore_requested']): ?>
                                <!-- Staff: Request Restore -->
                                <button class="act-btn act-request"
                                    onclick='openRequestRestore(<?= (int)$r["id"] ?>, <?= json_encode($r["record_code"]) ?>, <?= json_encode($r["deceased_name"]) ?>)'>
                                    <i class="bi bi-send-fill"></i> Request Restore
                                </button>

                                <?php elseif (!$r['transferred'] && $r['restore_requested']): ?>
                                <span class="act-btn act-pending-badge">
                                    <i class="bi bi-hourglass-split"></i> Awaiting Admin
                                </span>

                                <?php elseif ($r['transferred']): ?>
                                <span class="act-btn act-done">
                                    <i class="bi bi-check-circle-fill"></i> Done
                                </span>
                                <?php endif; ?>
                            </div>
                        </td>

                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                <tr><td colspan="9">
                    <div class="empty-state">
                        <i class="bi bi-building"></i>
                        <h6><?= !empty($search) ? 'No records found matching your search.' : 'No delinquent records.' ?></h6>
                        <p>
                            <?= !empty($search)
                                ? 'Try a different search term.'
                                : 'Records flagged Delinquent from Records Management will appear here.' ?>
                        </p>
                        <?php if (!empty($search)): ?>
                        <a href="columbarium_transfer.php" class="ct-btn" style="background:#0d9488;color:#fff;font-size:.78rem;padding:7px 16px;margin-top:10px;display:inline-flex;">
                            <i class="bi bi-x-circle me-1"></i> Clear Search
                        </a>
                        <?php endif; ?>
                    </div>
                </td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($totalPages > 1): ?>
    <div class="pagination-wrap">
        <span class="pag-info">
            Showing <strong><?= min(($offset+1),$totalRecords) ?>–<?= min($offset+$limit,$totalRecords) ?></strong>
            of <strong><?= number_format($totalRecords) ?></strong> record<?= $totalRecords!==1?'s':'' ?>
        </span>
        <ul class="pag-list">
            <?php if ($page > 1): ?>
            <li class="pag-item"><a href="<?= htmlspecialchars(buildUrl($page-1,$search)) ?>"><i class="bi bi-chevron-left" style="font-size:.64rem;"></i></a></li>
            <?php endif; ?>
            <?php for ($i = max(1,$page-2); $i <= min($totalPages,$page+2); $i++): ?>
            <li class="pag-item <?= $i===$page?'active':'' ?>">
                <?php if ($i===$page): ?><span><?= $i ?></span>
                <?php else: ?><a href="<?= htmlspecialchars(buildUrl($i,$search)) ?>"><?= $i ?></a><?php endif; ?>
            </li>
            <?php endfor; ?>
            <?php if ($page < $totalPages): ?>
            <li class="pag-item"><a href="<?= htmlspecialchars(buildUrl($page+1,$search)) ?>"><i class="bi bi-chevron-right" style="font-size:.64rem;"></i></a></li>
            <?php endif; ?>
        </ul>
    </div>
    <?php endif; ?>
</div>

</div><!-- /container -->
</div><!-- /ct-page -->

<script>
// ── View Detail ──────────────────────────────────────────────────────
function openDetail(r) {
    const fmt   = v => '₱' + parseFloat(v||0).toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
    const dash  = v => v || '—';
    const fmtDt = v => {
        if (!v) return '—';
        const d = new Date(v.indexOf('T')===-1 ? v+'T00:00:00' : v);
        return isNaN(d) ? v : d.toLocaleDateString('en-PH',{year:'numeric',month:'short',day:'numeric'});
    };
    const modeLabel = r.payment_mode === 'annual_3yr'
        ? 'Rule 2 — Annual 3-Yr' : 'Rule 1 — Niche 5-Yr';
    let statusHtml;
    if (r.transferred) {
        statusHtml = '<span style="background:#dcfce7;color:#065f46;border:1px solid #86efac;font-size:.72rem;font-weight:700;padding:2px 10px;border-radius:20px;">✅ Transferred to Columbarium</span>';
    } else if (r.restore_requested) {
        statusHtml = '<span style="background:#fef9c3;color:#713f12;border:1px solid #fde68a;font-size:.72rem;font-weight:700;padding:2px 10px;border-radius:20px;">🕓 Restore Requested — Awaiting Admin</span>';
    } else {
        statusHtml = '<span style="background:#0a0a0a;color:#fca5a5;border:1px solid #3f3f3f;font-size:.72rem;font-weight:700;padding:2px 10px;border-radius:20px;">⚫ Delinquent — Pending Transfer</span>';
    }

    document.getElementById('detailBody').innerHTML = `
        <table class="table table-sm mb-0" style="font-size:.82rem;">
            <tr><td class="text-muted fw-bold" style="width:42%;">Record Code</td>
                <td><code style="color:#0f766e;font-weight:700;">${dash(r.record_code)}</code></td></tr>
            <tr><td class="text-muted fw-bold">Deceased</td><td><strong>${dash(r.deceased_name)}</strong></td></tr>
            <tr><td class="text-muted fw-bold">Payer</td><td>${dash(r.payer_name)}</td></tr>
            <tr><td class="text-muted fw-bold">Contact</td><td>${dash(r.payer_contact)}</td></tr>
            <tr><td class="text-muted fw-bold">Email</td><td>${dash(r.email)}</td></tr>
            <tr><td class="text-muted fw-bold">Address</td><td>${dash(r.address)}</td></tr>
            <tr><td class="text-muted fw-bold">Location</td><td>${dash(r.location)}</td></tr>
            <tr><td class="text-muted fw-bold">Burial Date</td><td>${fmtDt(r.burial_date)}</td></tr>
            <tr><td class="text-muted fw-bold">Payment Plan</td><td style="font-size:.76rem;">${modeLabel}</td></tr>
            ${r.annual_due_date ? `<tr><td class="text-muted fw-bold">Annual Due Date</td><td>${fmtDt(r.annual_due_date)}</td></tr>` : ''}
            <tr><td colspan="2" style="background:#fff8f2;padding:6px 12px;">
                <span style="font-size:.67rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#94a3b8;">Delinquency Info</span>
            </td></tr>
            <tr><td class="text-muted fw-bold">Reason</td>
                <td style="font-size:.78rem;color:#7c3aed;font-weight:600;">${dash(r.delinquent_reason)}</td></tr>
            <tr><td class="text-muted fw-bold">Flagged On</td><td>${fmtDt(r.delinquent_flagged_at)}</td></tr>
            ${r.delinquent_notes ? `<tr><td class="text-muted fw-bold">Notes</td><td style="font-size:.76rem;">${r.delinquent_notes}</td></tr>` : ''}
            ${r.restore_requested ? `
            <tr><td colspan="2" style="background:#fffbeb;padding:6px 12px;">
                <span style="font-size:.67rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#92400e;">Restore Request</span>
            </td></tr>
            <tr><td class="text-muted fw-bold">Requested On</td><td>${fmtDt(r.restore_requested_at)}</td></tr>
            <tr><td class="text-muted fw-bold">Reason Given</td><td style="font-size:.76rem;">${dash(r.restore_request_note)}</td></tr>
            ` : ''}
            <tr><td colspan="2" style="background:#f8fafc;padding:6px 12px;">
                <span style="font-size:.67rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#94a3b8;">Financial</span>
            </td></tr>
            <tr><td class="text-muted fw-bold">Total Due</td><td>${fmt(r.total_due)}</td></tr>
            <tr><td class="text-muted fw-bold">Total Paid</td><td style="color:#059669;font-weight:700;">${fmt(r.total_paid)}</td></tr>
            <tr><td class="text-muted fw-bold">Balance</td>
                <td style="font-weight:900;font-size:.9rem;${r.balance>0?'color:#dc2626':'color:#059669'}">${fmt(r.balance)}</td></tr>
            <tr><td class="text-muted fw-bold">Transfer Status</td><td>${statusHtml}</td></tr>
            <tr><td colspan="2" style="background:#fffbeb;padding:6px 12px;">
                <span style="font-size:.7rem;color:#92400e;font-weight:700;">ℹ️ No penalty applies — LGU policy</span>
            </td></tr>
        </table>`;
    new bootstrap.Modal(document.getElementById('detailModal')).show();
}

// ── Request Restore Modal ────────────────────────────────────────────
function openRequestRestore(id, code, name) {
    document.getElementById('reqRecordId').value = id;
    document.getElementById('reqRecordInfo').innerHTML =
        '<strong>Record:</strong> <code style="color:#ca8a04;font-weight:700;">' + code + '</code>' +
        ' &nbsp;·&nbsp; <strong>' + name + '</strong>';
    new bootstrap.Modal(document.getElementById('requestRestoreModal')).show();
}
</script>

<?php include '../templates/footer.php'; ?>