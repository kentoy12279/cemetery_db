<?php
/**
 * Admin - Archived Records Management
 * Cemetery Records & Payment System
 *
 * FEATURES:
 *  - Shows ONLY archived/locked records (is_locked = 1)
 *  - Search targets deceased_name only
 *  - A-Z letter filter on deceased_name
 *  - Status filter
 *  - Restore (unlock) action
 *  - Permanent delete action (with confirm)
 *  - View details modal
 *  - Pagination (25 per page)
 *  - Summary counts + export CSV link
 *  - ★ NEW: Staff restore request notifications panel
 *       → Admin can Approve (restores record) or Reject with optional note
 */

require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/constants.php';

requireAdmin();

$pageTitle       = 'Archived Records';
$pageDescription = 'View and manage all archived/locked cemetery records.';

global $db;

// ── Ensure restore_requests table exists ───────────────────────────────────
$db->query("
    CREATE TABLE IF NOT EXISTS restore_requests (
        id           INT AUTO_INCREMENT PRIMARY KEY,
        record_id    INT NOT NULL,
        requested_by INT NOT NULL,
        staff_name   VARCHAR(120) NOT NULL,
        reason       VARCHAR(500) DEFAULT NULL,
        status       ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
        admin_note   VARCHAR(500) DEFAULT NULL,
        created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        resolved_at  DATETIME DEFAULT NULL,
        INDEX (record_id),
        INDEX (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
");
$db->execute();

// ── Handle restore / permanent delete / approve request / reject request ───
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'], $_POST['record_id'])) {
    $recordId  = (int)$_POST['record_id'];
    $action    = sanitize($_POST['action']);
    $adminNote = sanitize($_POST['admin_note'] ?? '');

    if ($recordId > 0) {

        // ── Direct restore (admin-initiated) ──────────────────────────────
        if ($action === 'restore') {
            $db->query("UPDATE cemetery_records SET is_locked=0, lock_reason=NULL, locked_at=NULL WHERE id=:id AND is_locked=1");
            $db->bind(':id', $recordId);
            if ($db->execute()) {
                // Auto-close any pending requests for this record
                $db->query("UPDATE restore_requests SET status='approved', admin_note='Auto-approved via direct admin restore', resolved_at=NOW() WHERE record_id=:rid AND status='pending'");
                $db->bind(':rid', $recordId);
                $db->execute();
                logAudit(getCurrentUserId(), 'restore_record', "Record ID $recordId restored from archive");
                setFlashMessage('success', 'Record restored successfully. It is now visible in active records.');
            } else {
                setFlashMessage('danger', 'Restore failed. Please try again.');
            }

        // ── Permanent delete ───────────────────────────────────────────────
        } elseif ($action === 'delete_permanent') {
            $db->query("DELETE FROM cemetery_records WHERE id=:id AND is_locked=1");
            $db->bind(':id', $recordId);
            if ($db->execute()) {
                // Remove any pending requests for the deleted record
                $db->query("DELETE FROM restore_requests WHERE record_id=:rid");
                $db->bind(':rid', $recordId);
                $db->execute();
                logAudit(getCurrentUserId(), 'delete_record', "Record ID $recordId permanently deleted");
                setFlashMessage('success', 'Record permanently deleted.');
            } else {
                setFlashMessage('danger', 'Delete failed. Please try again.');
            }

        // ── Approve staff restore request ──────────────────────────────────
        } elseif ($action === 'approve_request') {
            $requestId = (int)($_POST['request_id'] ?? 0);

            // Restore the record first
            $db->query("UPDATE cemetery_records SET is_locked=0, lock_reason=NULL, locked_at=NULL WHERE id=:id AND is_locked=1");
            $db->bind(':id', $recordId);
            $restoreOk = $db->execute();

            if ($restoreOk) {
                // Mark this request approved
                $db->query("UPDATE restore_requests SET status='approved', admin_note=:note, resolved_at=NOW() WHERE id=:rid");
                $db->bind(':note', $adminNote ?: 'Approved by Admin');
                $db->bind(':rid',  $requestId);
                $db->execute();
                // Close any other pending requests for same record
                $db->query("UPDATE restore_requests SET status='approved', admin_note='Auto-closed: record restored', resolved_at=NOW() WHERE record_id=:recid AND status='pending' AND id != :rid");
                $db->bind(':recid', $recordId);
                $db->bind(':rid',   $requestId);
                $db->execute();
                logAudit(getCurrentUserId(), 'approve_restore_request', "Approved restore request ID $requestId for Record ID $recordId");
                setFlashMessage('success', 'Restore request approved. Record is now active.');
            } else {
                setFlashMessage('danger', 'Failed to restore record. It may already be active.');
            }

        // ── Reject staff restore request ───────────────────────────────────
        } elseif ($action === 'reject_request') {
            $requestId = (int)($_POST['request_id'] ?? 0);
            $db->query("UPDATE restore_requests SET status='rejected', admin_note=:note, resolved_at=NOW() WHERE id=:rid AND status='pending'");
            $db->bind(':note', $adminNote ?: 'Rejected by Admin');
            $db->bind(':rid',  $requestId);
            if ($db->execute()) {
                logAudit(getCurrentUserId(), 'reject_restore_request', "Rejected restore request ID $requestId for Record ID $recordId");
                setFlashMessage('success', 'Restore request rejected.');
            } else {
                setFlashMessage('danger', 'Failed to reject request.');
            }
        }
    }

    $query = http_build_query([
        'search' => $_GET['search'] ?? '',
        'status' => $_GET['status'] ?? '',
        'letter' => $_GET['letter'] ?? '',
        'page'   => $_GET['page']   ?? 1,
    ]);
    header("Location: archive_record.php?$query");
    exit;
}

// ── Query params ───────────────────────────────────────────────────────────
$search       = sanitize($_GET['search']  ?? '');
$statusFilter = sanitize($_GET['status']  ?? '');
$letterFilter = sanitize($_GET['letter']  ?? '');
$page         = max(1, (int)($_GET['page'] ?? 1));
$limit        = 25;
$offset       = ($page - 1) * $limit;

// Validate letter (A-Z only)
if (!empty($letterFilter)) {
    $l = strtoupper(trim($letterFilter));
    $letterFilter = (strlen($l) === 1 && $l >= 'A' && $l <= 'Z') ? $l : '';
}

// ── Pending Restore Requests (notification panel) ─────────────────────────
$db->query("
    SELECT
        rr.id           AS request_id,
        rr.record_id,
        rr.staff_name,
        rr.reason,
        rr.created_at   AS requested_at,
        cr.record_code,
        cr.deceased_name,
        cr.status       AS record_status,
        cr.locked_at,
        cr.lock_reason
    FROM restore_requests rr
    JOIN cemetery_records cr ON cr.id = rr.record_id
    WHERE rr.status = 'pending'
    ORDER BY rr.created_at ASC
");
$pendingRequests    = $db->resultSet() ?: [];
$pendingCount       = count($pendingRequests);

// ── WHERE clauses ──────────────────────────────────────────────────────────
$whereClauses = ["cr.is_locked = 1"];
$params       = [];

if (!empty($search)) {
    $whereClauses[] = "cr.deceased_name LIKE :search";
    $params[':search'] = "%$search%";
}
if (!empty($statusFilter)) {
    $whereClauses[] = "cr.status = :status";
    $params[':status'] = $statusFilter;
}
if (!empty($letterFilter)) {
    $whereClauses[] = "cr.deceased_name LIKE :letter";
    $params[':letter'] = $letterFilter . '%';
}

$whereSQL = 'WHERE ' . implode(' AND ', $whereClauses);

// ── Count ──────────────────────────────────────────────────────────────────
$db->query("SELECT COUNT(*) as total FROM cemetery_records cr $whereSQL");
foreach ($params as $k => $v) $db->bind($k, $v);
$totalRecords = (int)($db->single()['total'] ?? 0);
$totalPages   = max(1, (int)ceil($totalRecords / $limit));

// ── Active records count (for back-link badge) ─────────────────────────────
$db->query("SELECT COUNT(*) as total FROM cemetery_records WHERE is_locked = 0");
$activeCount = (int)($db->single()['total'] ?? 0);

// ── Main Query ─────────────────────────────────────────────────────────────
$mainSQL = "
    SELECT
        cr.id, cr.is_locked, cr.lock_reason, cr.locked_at,
        cr.record_code, cr.deceased_name,
        cr.address, cr.date_of_death, cr.burial_date,
        cr.block, cr.lot, cr.layer,
        cr.payer_name, cr.payer_contact, cr.email,
        cr.status, cr.particulars,
        COALESCE(cr.total_due,        0) AS niche_due,
        COALESCE(cr.maintenance_due,  0) AS maintenance_due,
        COALESCE(cr.exhume_due,       0) AS exhume_due,
        COALESCE((
            SELECT SUM(p.amount) FROM payments p
            WHERE p.record_id = cr.id AND p.status = 'confirmed'
        ), 0) AS total_paid,
        (SELECT p2.particulars FROM payments p2 WHERE p2.record_id = cr.id ORDER BY p2.created_at ASC LIMIT 1)  AS initial_particulars,
        (SELECT p3.particulars FROM payments p3 WHERE p3.record_id = cr.id AND p3.status = 'confirmed' ORDER BY p3.created_at DESC LIMIT 1) AS latest_particulars
    FROM cemetery_records cr
    $whereSQL
    ORDER BY cr.locked_at DESC, cr.record_code DESC
    LIMIT :limit OFFSET :offset
";

$db->query($mainSQL);
foreach ($params as $k => $v) $db->bind($k, $v);
$db->bind(':limit',  $limit);
$db->bind(':offset', $offset);
$records = $db->resultSet() ?: [];

// ── Computed fields ────────────────────────────────────────────────────────
foreach ($records as &$record) {
    $record['grave_type'] = (!empty($record['layer']) && $record['layer'] > 0) ? 'Layer' : 'Floor';
    $parts = [];
    if ($record['block'])  $parts[] = 'Blk ' . $record['block'];
    if ($record['lot'])    $parts[] = 'Lot '  . $record['lot'];
    if ($record['layer'])  $parts[] = 'Lyr '  . $record['layer'];
    $record['location']    = implode(', ', $parts) ?: 'TBD';
    $record['particulars'] = $record['particulars'] ?: $record['initial_particulars'] ?: $record['latest_particulars'] ?: 'Burial Fee';

    $nicheDue  = floatval($record['niche_due']);
    $maintDue  = floatval($record['maintenance_due']);
    $exhumeDue = floatval($record['exhume_due']);
    $totalDue  = $nicheDue + $maintDue + $exhumeDue;
    $totalPaid = floatval($record['total_paid']);
    $record['total_balance'] = max(0, $totalDue - $totalPaid);

    $statusVal = strtoupper($record['status'] ?? '');
    [$pillClass, $dotColor] = match($statusVal) {
        'ACTIVE'      => ['pill-status-active',   '#10b981'],
        'DUE'         => ['pill-status-due',       '#f59e0b'],
        'DELINQUENT'  => ['pill-status-delinquent','#ef4444'],
        'FOR_PULLOUT' => ['pill-status-pullout',   '#64748b'],
        'PAID'        => ['pill-status-paid',      '#3b82f6'],
        default       => ['pill-status-default',   '#94a3b8'],
    };
    $label = match($statusVal) {
        'FOR_PULLOUT' => 'For Pull-Out',
        default       => ucfirst(strtolower($record['status'] ?? 'Unknown')),
    };
    $record['pill_class']   = $pillClass;
    $record['dot_color']    = $dotColor;
    $record['status_label'] = $label;
}
unset($record);

// ── Helper: pagination URL ─────────────────────────────────────────────────
function buildArchiveUrl(int $pageNum, string $search, string $status, string $letter): string {
    return 'archive_record.php?' . http_build_query(array_filter([
        'page'   => $pageNum,
        'search' => $search,
        'status' => $status,
        'letter' => $letter,
    ], fn($v) => $v !== '' && $v !== 0));
}
?>
<?php include '../templates/header.php'; ?>

<style>
/* ═══════════════════════════════════════════
   ARCHIVE RECORDS PAGE  (Admin)
═══════════════════════════════════════════ */

/* ── Page banner ── */
.arc-banner {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 22px;
}
.arc-banner-title {
    font-size: 1.35rem;
    font-weight: 800;
    color: #1e293b;
    margin: 0;
    letter-spacing: -.02em;
    display: flex;
    align-items: center;
    gap: 10px;
}
.arc-banner-sub {
    font-size: .8rem;
    color: #64748b;
    margin: 3px 0 0;
}

/* ── Callout strip ── */
.arc-callout {
    display: flex;
    align-items: center;
    gap: 12px;
    background: #fff8f0;
    border: 1px solid #fed7aa;
    border-left: 4px solid #f97316;
    border-radius: 12px;
    padding: 12px 18px;
    margin-bottom: 20px;
    font-size: .82rem;
    color: #7c2d12;
}
.arc-callout i { font-size: 1.1rem; color: #f97316; flex-shrink: 0; }
.arc-callout a { color: #ea580c; font-weight: 700; text-decoration: none; }
.arc-callout a:hover { text-decoration: underline; }

/* ── ★ Staff Restore Requests Notification Panel ── */
.restore-notif-panel {
    background: #fff;
    border: 2px solid #fbbf24;
    border-radius: 16px;
    margin-bottom: 22px;
    overflow: hidden;
    box-shadow: 0 2px 12px rgba(251,191,36,.18);
}
.restore-notif-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 14px 20px;
    background: linear-gradient(135deg, #92400e, #b45309);
    flex-wrap: wrap;
    gap: 8px;
    cursor: pointer;
    user-select: none;
}
.restore-notif-header-left {
    display: flex;
    align-items: center;
    gap: 10px;
}
.restore-notif-title {
    color: #fff;
    font-size: .92rem;
    font-weight: 800;
    margin: 0;
    letter-spacing: -.01em;
}
.restore-notif-badge {
    background: #fbbf24;
    color: #78350f;
    border-radius: 20px;
    font-size: .7rem;
    font-weight: 800;
    padding: 2px 10px;
    border: 1.5px solid #f59e0b;
    display: inline-flex;
    align-items: center;
    gap: 4px;
    animation: pulse-badge 2s ease-in-out infinite;
}
@keyframes pulse-badge {
    0%, 100% { box-shadow: 0 0 0 0 rgba(251,191,36,.5); }
    50%       { box-shadow: 0 0 0 5px rgba(251,191,36,0); }
}
.restore-notif-chevron {
    color: rgba(255,255,255,.8);
    font-size: .9rem;
    transition: transform .25s;
}
.restore-notif-chevron.open { transform: rotate(180deg); }
.restore-notif-body { padding: 0 20px 16px; }
.restore-request-item {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 14px;
    padding: 14px 0;
    border-bottom: 1px solid #fef3c7;
    flex-wrap: wrap;
}
.restore-request-item:last-child { border-bottom: none; }
.rri-left { flex: 1; min-width: 220px; }
.rri-record-code {
    font-family: 'Courier New', monospace;
    font-weight: 800;
    color: #ea580c;
    font-size: .82rem;
}
.rri-name {
    font-weight: 700;
    color: #1e293b;
    font-size: .88rem;
    margin-bottom: 3px;
}
.rri-meta {
    font-size: .74rem;
    color: #64748b;
    margin-bottom: 5px;
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
}
.rri-meta strong { color: #374151; }
.rri-reason {
    font-size: .78rem;
    color: #374151;
    background: #fefce8;
    border: 1px solid #fde047;
    border-radius: 8px;
    padding: 6px 10px;
    margin-top: 4px;
    line-height: 1.5;
}
.rri-reason span { color: #92400e; font-weight: 600; }
.rri-actions { display: flex; gap: 6px; align-items: flex-start; flex-shrink: 0; }
.btn-approve {
    background: #10b981;
    color: #fff;
    border: none;
    font-weight: 700;
    font-size: .76rem;
    padding: 6px 14px;
    border-radius: 8px;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 4px;
    transition: background .15s, transform .15s;
}
.btn-approve:hover { background: #059669; transform: translateY(-1px); }
.btn-reject {
    background: #fee2e2;
    color: #be123c;
    border: none;
    font-weight: 700;
    font-size: .76rem;
    padding: 6px 14px;
    border-radius: 8px;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 4px;
    transition: background .15s, transform .15s;
}
.btn-reject:hover { background: #fecdd3; transform: translateY(-1px); }
.restore-empty {
    text-align: center;
    padding: 24px;
    color: #92400e;
    font-size: .82rem;
    opacity: .7;
}

/* ── Filter card ── */
.filter-card {
    background: #fff;
    border: 1px solid #e8ecf0;
    border-radius: 14px;
    padding: 16px 20px;
    margin-bottom: 20px;
    box-shadow: 0 1px 3px rgba(0,0,0,.05);
}
.filter-card .form-label {
    font-size: .72rem;
    font-weight: 700;
    color: #64748b;
    text-transform: uppercase;
    letter-spacing: .06em;
    margin-bottom: 5px;
}
.filter-card .form-control,
.filter-card .form-select {
    font-size: .82rem;
    border: 1px solid #e2e8f0;
    border-radius: 9px;
    color: #1e293b !important;
    background: #f8fafc !important;
    padding: 8px 12px;
    transition: border-color .15s, box-shadow .15s;
}
.filter-card .form-control:focus,
.filter-card .form-select:focus {
    border-color: #f97316;
    box-shadow: 0 0 0 3px rgba(249,115,22,.12);
    background: #fff !important;
}
.filter-card .form-select option { color: #1e293b !important; background: #fff !important; }
.filter-card .input-group-text {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 9px 0 0 9px;
    color: #94a3b8;
    border-right: none;
}
.filter-card .input-group .form-control { border-left: none; border-radius: 0 9px 9px 0; }

/* ── A-Z bar ── */
.az-bar {
    background: #fff;
    border: 1px solid #e8ecf0;
    border-radius: 14px;
    padding: 12px 18px;
    margin-bottom: 20px;
    box-shadow: 0 1px 3px rgba(0,0,0,.05);
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}
.az-bar-label {
    font-size: .7rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .07em;
    color: #64748b;
    white-space: nowrap;
    flex-shrink: 0;
    margin-right: 4px;
}
.az-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 32px;
    height: 32px;
    border-radius: 8px;
    font-size: .74rem;
    font-weight: 700;
    text-decoration: none;
    border: 1.5px solid #e2e8f0;
    color: #475569;
    background: #f8fafc;
    transition: all .18s;
    flex-shrink: 0;
    padding: 0 6px;
}
.az-btn:hover {
    background: #f97316;
    color: #fff;
    border-color: #f97316;
    transform: translateY(-1px);
    box-shadow: 0 3px 8px rgba(249,115,22,.3);
    text-decoration: none;
}
.az-btn.active {
    background: #f97316;
    color: #fff;
    border-color: #ea580c;
    box-shadow: 0 3px 10px rgba(249,115,22,.35);
    transform: translateY(-1px);
}
.az-btn.az-all {
    background: #f1f5f9;
    color: #334155;
    border-color: #cbd5e1;
    font-size: .7rem;
    letter-spacing: .03em;
    padding: 0 10px;
}
.az-btn.az-all:hover,
.az-btn.az-all.active {
    background: #0f172a;
    color: #fff;
    border-color: #0f172a;
}
.az-active-badge {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    background: #fff7ed;
    border: 1.5px solid #fed7aa;
    border-radius: 20px;
    padding: 3px 10px;
    font-size: .72rem;
    font-weight: 700;
    color: #c2410c;
    white-space: nowrap;
    margin-left: auto;
    flex-shrink: 0;
}

/* ── Stats row ── */
.arc-stats {
    display: flex;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 20px;
}
.arc-stat-card {
    background: #fff;
    border: 1px solid #e8ecf0;
    border-radius: 12px;
    padding: 14px 18px;
    min-width: 150px;
    box-shadow: 0 1px 3px rgba(0,0,0,.05);
    flex: 1;
}
.arc-stat-card .stat-value {
    font-size: 1.5rem;
    font-weight: 800;
    color: #1e293b;
    line-height: 1;
}
.arc-stat-card .stat-label {
    font-size: .72rem;
    font-weight: 600;
    color: #94a3b8;
    text-transform: uppercase;
    letter-spacing: .06em;
    margin-top: 4px;
}

/* ── Table card ── */
.table-card {
    background: #fff;
    border: 1px solid #e8ecf0;
    border-radius: 16px;
    overflow: hidden;
    box-shadow: 0 1px 3px rgba(0,0,0,.05), 0 4px 16px rgba(0,0,0,.04);
    margin-bottom: 24px;
}
.table-card-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 14px 20px;
    border-bottom: 1px solid #f1f5f9;
    background: #fffbf5;
    flex-wrap: wrap;
    gap: 10px;
}
.table-card-title {
    font-size: .88rem;
    font-weight: 700;
    color: #1e293b;
    display: flex;
    align-items: center;
    gap: 8px;
    margin: 0;
}
.table-card-title i { color: #f97316; }
.count-badge {
    background: #fff7ed;
    color: #f97316;
    border-radius: 20px;
    font-size: .68rem;
    font-weight: 700;
    padding: 2px 9px;
    border: 1px solid #fed7aa;
}

/* ── Table ── */
.arc-table {
    width: 100%;
    border-collapse: collapse;
    font-size: .8rem;
}
.arc-table thead th {
    font-size: .68rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .07em;
    color: #94a3b8;
    background: #fffbf5;
    padding: 11px 14px;
    border-bottom: 1px solid #fed7aa;
    white-space: nowrap;
}
.arc-table tbody td {
    padding: 12px 14px;
    border-bottom: 1px solid #f8fafc;
    vertical-align: middle;
    color: #374151;
}
.arc-table tbody tr:last-child td { border-bottom: none; }
.arc-table tbody tr:hover td { background: #fffbf5; }
.arc-table tbody tr.arc-row td { opacity: .88; }
.arc-table tbody tr.arc-row:hover td { opacity: 1; }

/* highlight rows with pending requests */
.arc-table tbody tr.has-request td { background: #fffbf0 !important; opacity: 1; }
.arc-table tbody tr.has-request:hover td { background: #fff7ed !important; }
.request-flag {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: .62rem;
    font-weight: 700;
    padding: 2px 6px;
    border-radius: 20px;
    background: #fef9c3;
    color: #854d0e;
    border: 1px solid #fde047;
    white-space: nowrap;
    margin-top: 2px;
}

.rec-code {
    font-weight: 700;
    color: #ea580c;
    font-size: .82rem;
    font-family: 'Courier New', monospace;
}
.dec-name { font-weight: 600; color: #1e293b; }
.loc-code {
    font-size: .72rem;
    font-weight: 600;
    color: #ea580c;
    background: #fff7ed;
    border-radius: 6px;
    padding: 2px 7px;
    font-family: 'Courier New', monospace;
}
.grave-pill {
    font-size: .65rem;
    font-weight: 700;
    padding: 2px 8px;
    border-radius: 20px;
    background: #fef3c7;
    color: #92400e;
}
.status-pill {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    font-size: .68rem;
    font-weight: 700;
    padding: 3px 10px;
    border-radius: 20px;
    white-space: nowrap;
}
.status-dot { width: 6px; height: 6px; border-radius: 50%; flex-shrink: 0; }
.pill-status-active      { background: #d1fae5; color: #065f46; }
.pill-status-due         { background: #fef3c7; color: #92400e; }
.pill-status-delinquent  { background: #fee2e2; color: #991b1b; }
.pill-status-pullout     { background: #f1f5f9; color: #475569; }
.pill-status-paid        { background: #dbeafe; color: #1e40af; }
.pill-status-default     { background: #f1f5f9; color: #64748b; }

.arc-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: .64rem;
    font-weight: 700;
    padding: 3px 8px;
    border-radius: 20px;
    background: #fff7ed;
    color: #c2410c;
    border: 1px solid #fed7aa;
    white-space: nowrap;
}
.lock-reason {
    font-size: .68rem;
    color: #94a3b8;
    max-width: 160px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    display: inline-block;
}

/* ── Button styles ── */
.btn-orange {
    background: #f97316;
    color: #fff;
    border: none;
    font-weight: 600;
    font-size: .8rem;
    padding: 8px 16px;
    border-radius: 9px;
    transition: background .15s, transform .15s;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    gap: 5px;
}
.btn-orange:hover { background: #ea580c; color: #fff; transform: translateY(-1px); }
.btn-indigo {
    background: #6366f1;
    color: #fff;
    border: none;
    font-weight: 600;
    font-size: .8rem;
    padding: 8px 16px;
    border-radius: 9px;
    transition: background .15s, transform .15s;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    gap: 5px;
}
.btn-indigo:hover { background: #4f46e5; color: #fff; transform: translateY(-1px); }
.btn-outline-light-border {
    background: #fff;
    color: #374151;
    border: 1px solid #e2e8f0;
    font-weight: 600;
    font-size: .8rem;
    padding: 8px 16px;
    border-radius: 9px;
    transition: all .15s;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    gap: 5px;
}
.btn-outline-light-border:hover { background: #f8fafc; color: #1e293b; }

/* ── aab action buttons ── */
.ap-act { display: flex; gap: 4px; }
.aab {
    width: 30px; height: 30px; border-radius: 8px;
    display: flex; align-items: center; justify-content: center;
    font-size: .78rem; text-decoration: none; border: none; cursor: pointer;
    transition: all .15s;
}
.aab:hover { transform: scale(1.08); box-shadow: 0 3px 10px rgba(0,0,0,.15); }
.aab-info    { background: #fef3c7; color: #92400e; }
.aab-restore { background: #d1fae5; color: #065f46; }
.aab-del     { background: #fee2e2; color: #be123c; }

/* ── Pagination ── */
.pagination-wrap {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 14px 20px;
    border-top: 1px solid #f1f5f9;
    flex-wrap: wrap;
    gap: 10px;
    background: #fffbf5;
}
.pag-info { font-size: .78rem; color: #64748b; }
.pag-list { display: flex; gap: 4px; list-style: none; margin: 0; padding: 0; }
.pag-list .pag-item a,
.pag-list .pag-item span {
    display: flex;
    align-items: center;
    justify-content: center;
    min-width: 32px;
    height: 32px;
    border-radius: 8px;
    font-size: .78rem;
    font-weight: 600;
    border: 1px solid #e2e8f0;
    background: #fff;
    color: #374151;
    text-decoration: none;
    padding: 0 8px;
    transition: all .15s;
}
.pag-list .pag-item a:hover { background: #fff7ed; border-color: #fed7aa; color: #f97316; }
.pag-list .pag-item.active span { background: #f97316; border-color: #f97316; color: #fff; }
.pag-list .pag-item.disabled span { color: #cbd5e1; cursor: not-allowed; }

/* ── Flash alert ── */
.flash-alert {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 12px 16px;
    border-radius: 12px;
    font-size: .83rem;
    font-weight: 500;
    margin-bottom: 20px;
    border: 1px solid transparent;
}
.flash-success { background: #f0fdf4; color: #15803d; border-color: #bbf7d0; }
.flash-danger  { background: #fff1f2; color: #be123c; border-color: #fecdd3; }
.flash-warning { background: #fefce8; color: #854d0e; border-color: #fde047; }

/* ── Empty state ── */
.empty-state { text-align: center; padding: 60px 20px; }
.empty-state i { font-size: 2.5rem; color: #fed7aa; margin-bottom: 12px; }
.empty-state h6 { color: #374151; font-weight: 700; margin-bottom: 4px; }
.empty-state p { color: #94a3b8; font-size: .82rem; margin: 0; }

/* ── Reject modal textarea ── */
#rejectNoteField {
    font-size: .82rem;
    border: 1px solid #e2e8f0;
    border-radius: 9px;
    padding: 10px 12px;
    width: 100%;
    resize: vertical;
}
#rejectNoteField:focus {
    outline: none;
    border-color: #f97316;
    box-shadow: 0 0 0 3px rgba(249,115,22,.12);
}
</style>

<div class="container-fluid px-0">

<?php if ($flash = getFlashMessage()): ?>
<div class="flash-alert flash-<?php echo $flash['type']; ?>">
    <i class="bi bi-<?php echo match($flash['type']) {
        'success' => 'check-circle-fill',
        'warning' => 'exclamation-circle-fill',
        default   => 'exclamation-triangle-fill'
    }; ?>"></i>
    <?php echo htmlspecialchars($flash['message']); ?>
</div>
<?php endif; ?>

<!-- Page Banner -->
<div class="arc-banner">
    <div>
        <h1 class="arc-banner-title">
            <i class="bi bi-archive-fill" style="color:#f97316;font-size:1.2rem;"></i>
            Archived Records
        </h1>
        <p class="arc-banner-sub">Locked / soft-deleted records — restore or permanently remove them here</p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="records.php" class="btn-outline-light-border">
            <i class="bi bi-arrow-left"></i> Back to Active Records
            <?php if ($activeCount > 0): ?>
            <span style="background:#e0e7ff;color:#4338ca;border-radius:20px;font-size:.65rem;padding:1px 7px;font-weight:700;"><?= number_format($activeCount) ?></span>
            <?php endif; ?>
        </a>
        <a href="export_records.php?archived=1&<?php echo http_build_query($_GET); ?>" class="btn-outline-light-border" style="color:#15803d;border-color:#bbf7d0;">
            <i class="bi bi-download"></i> Export CSV
        </a>
        <?php if ($pendingCount > 0): ?>
        <button onclick="scrollToRequests()" class="btn-orange" style="animation: pulse-badge 2s ease-in-out infinite;">
            <i class="bi bi-bell-fill"></i>
            <?= $pendingCount ?> Restore Request<?= $pendingCount > 1 ? 's' : '' ?>
        </button>
        <?php endif; ?>
    </div>
</div>

<!-- Callout -->
<div class="arc-callout">
    <i class="bi bi-info-circle-fill"></i>
    <div>
        <strong>These records are archived (locked).</strong>
        They are hidden from active views and payment history.
        Use <strong>Restore</strong> to move a record back to active, or
        <strong>Delete</strong> to permanently remove it (this cannot be undone).
        <a href="records.php" style="margin-left:6px;">← Active Records</a>
    </div>
</div>

<!-- ★ Staff Restore Requests Notification Panel ─────────────────────────── -->
<?php if ($pendingCount > 0): ?>
<div class="restore-notif-panel" id="restoreRequestsPanel">
    <div class="restore-notif-header" onclick="toggleRequestPanel()" role="button" aria-expanded="true">
        <div class="restore-notif-header-left">
            <i class="bi bi-bell-fill" style="color:#fbbf24;font-size:1.1rem;"></i>
            <h6 class="restore-notif-title">Staff Restore Requests</h6>
            <span class="restore-notif-badge">
                <i class="bi bi-hourglass-split" style="font-size:.65rem;"></i>
                <?= $pendingCount ?> Pending
            </span>
        </div>
        <i class="bi bi-chevron-down restore-notif-chevron open" id="requestPanelChevron"></i>
    </div>

    <div class="restore-notif-body" id="requestPanelBody">
        <?php if (empty($pendingRequests)): ?>
        <div class="restore-empty">
            <i class="bi bi-check-circle-fill me-2" style="color:#10b981;"></i>
            All caught up! No pending restore requests.
        </div>
        <?php else: ?>
            <?php foreach ($pendingRequests as $req): ?>
            <?php
                $reqDate    = !empty($req['requested_at']) ? date('M j, Y g:i A', strtotime($req['requested_at'])) : '—';
                $archivedOn = !empty($req['locked_at'])    ? date('M j, Y', strtotime($req['locked_at']))          : '—';
            ?>
            <div class="restore-request-item">
                <div class="rri-left">
                    <div class="rri-name">
                        <?= htmlspecialchars($req['deceased_name']) ?>
                    </div>
                    <div class="rri-meta">
                        <span class="rri-record-code"><?= htmlspecialchars($req['record_code']) ?></span>
                        <span>·</span>
                        <span>Archived: <strong><?= $archivedOn ?></strong></span>
                        <span>·</span>
                        <span>Requested by: <strong><?= htmlspecialchars($req['staff_name']) ?></strong></span>
                        <span>·</span>
                        <span style="color:#94a3b8;"><?= $reqDate ?></span>
                    </div>
                    <?php if (!empty($req['reason'])): ?>
                    <div class="rri-reason">
                        <span>Reason:</span> <?= htmlspecialchars($req['reason']) ?>
                    </div>
                    <?php endif; ?>
                    <?php if (!empty($req['lock_reason'])): ?>
                    <div style="font-size:.72rem;color:#94a3b8;margin-top:4px;">
                        <i class="bi bi-lock-fill me-1"></i>Lock note: <?= htmlspecialchars($req['lock_reason']) ?>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="rri-actions">
                    <!-- Approve -->
                    <form method="POST" onsubmit="return confirm('Approve this restore request?\n\nThis will immediately restore the record to active.');">
                        <input type="hidden" name="action"     value="approve_request">
                        <input type="hidden" name="record_id"  value="<?= $req['record_id'] ?>">
                        <input type="hidden" name="request_id" value="<?= $req['request_id'] ?>">
                        <input type="hidden" name="admin_note" value="Approved by Admin">
                        <button type="submit" class="btn-approve">
                            <i class="bi bi-check-lg"></i> Approve
                        </button>
                    </form>
                    <!-- Reject -->
                    <button class="btn-reject"
                            onclick="openRejectModal(<?= $req['request_id'] ?>, <?= $req['record_id'] ?>, '<?= addslashes(htmlspecialchars($req['deceased_name'])) ?>')">
                        <i class="bi bi-x-lg"></i> Reject
                    </button>
                </div>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>
<?php else: ?>
<!-- No pending requests — subtle info strip -->
<div style="display:flex;align-items:center;gap:8px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:12px;padding:10px 16px;margin-bottom:20px;font-size:.8rem;color:#15803d;">
    <i class="bi bi-check-circle-fill"></i>
    <span>No pending staff restore requests.</span>
</div>
<?php endif; ?>

<!-- Reject Modal -->
<div class="modal fade" id="rejectModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered" style="max-width:440px;">
        <div class="modal-content" style="border-radius:16px;border:none;box-shadow:0 20px 60px rgba(0,0,0,.2);">
            <div class="modal-header" style="background:linear-gradient(135deg,#7f1d1d,#be123c);border:none;border-radius:16px 16px 0 0;padding:16px 22px;">
                <h6 class="modal-title" style="color:#fff;font-weight:700;margin:0;display:flex;align-items:center;gap:8px;">
                    <i class="bi bi-x-circle-fill"></i> Reject Restore Request
                </h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" style="padding:20px 22px;">
                <div style="font-size:.82rem;color:#374151;margin-bottom:12px;">
                    Rejecting restore request for:<br>
                    <strong id="rejectModalName" style="color:#1e293b;font-size:.88rem;"></strong>
                </div>
                <form method="POST" id="rejectForm">
                    <input type="hidden" name="action"     value="reject_request">
                    <input type="hidden" name="record_id"  id="rejectRecordId"  value="">
                    <input type="hidden" name="request_id" id="rejectRequestId" value="">
                    <div class="mb-3">
                        <label style="font-size:.75rem;font-weight:700;color:#374151;text-transform:uppercase;letter-spacing:.05em;display:block;margin-bottom:4px;">
                            Reason for Rejection (optional)
                        </label>
                        <textarea id="rejectNoteField" name="admin_note" rows="3"
                                  placeholder="Briefly explain why the request is rejected…"
                                  maxlength="500"></textarea>
                        <div style="font-size:.7rem;color:#94a3b8;margin-top:3px;">Max 500 characters</div>
                    </div>
                    <div style="display:flex;gap:8px;justify-content:flex-end;">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"
                                style="border-radius:8px;font-size:.8rem;">Cancel</button>
                        <button type="submit" style="background:#be123c;color:#fff;border:none;font-weight:700;font-size:.8rem;padding:7px 18px;border-radius:8px;cursor:pointer;display:inline-flex;align-items:center;gap:4px;">
                            <i class="bi bi-x-circle-fill"></i> Confirm Reject
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Stats -->
<div class="arc-stats">
    <div class="arc-stat-card">
        <div class="stat-value" style="color:#f97316;"><?= number_format($totalRecords) ?></div>
        <div class="stat-label">Total Archived</div>
    </div>
    <?php
    $db->query("SELECT COUNT(*) as c FROM cemetery_records WHERE is_locked=1 AND status='Active'");
    $wasActive = (int)($db->single()['c'] ?? 0);
    $db->query("SELECT COUNT(*) as c FROM cemetery_records WHERE is_locked=1 AND status='Delinquent'");
    $wasDelinquent = (int)($db->single()['c'] ?? 0);
    $db->query("SELECT COALESCE(SUM(GREATEST(0, COALESCE(total_due,0)+COALESCE(maintenance_due,0)+COALESCE(exhume_due,0) - (SELECT COALESCE(SUM(amount),0) FROM payments p WHERE p.record_id=cr.id AND p.status='confirmed'))),0) as bal FROM cemetery_records cr WHERE is_locked=1");
    $archivedBal = floatval($db->single()['bal'] ?? 0);
    ?>
    <div class="arc-stat-card">
        <div class="stat-value" style="color:#10b981;"><?= number_format($wasActive) ?></div>
        <div class="stat-label">Were Active</div>
    </div>
    <div class="arc-stat-card">
        <div class="stat-value" style="color:#ef4444;"><?= number_format($wasDelinquent) ?></div>
        <div class="stat-label">Were Delinquent</div>
    </div>
    <div class="arc-stat-card">
        <div class="stat-value" style="color:#f59e0b;"><?= number_format($pendingCount) ?></div>
        <div class="stat-label">Pending Requests</div>
    </div>
    <div class="arc-stat-card">
        <div class="stat-value" style="color:#dc2626;font-size:1.1rem;">₱<?= number_format($archivedBal, 2) ?></div>
        <div class="stat-label">Outstanding Balance</div>
    </div>
</div>

<!-- Search / Status Filter -->
<div class="filter-card">
    <form method="GET" class="d-flex gap-3 flex-wrap align-items-end">
        <?php if (!empty($letterFilter)): ?>
        <input type="hidden" name="letter" value="<?= htmlspecialchars($letterFilter) ?>">
        <?php endif; ?>

        <div class="flex-grow-1" style="min-width:220px;">
            <label class="form-label">Search Deceased Name</label>
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search" style="font-size:.8rem;"></i></span>
                <input type="search"
                       class="form-control"
                       name="search"
                       value="<?= htmlspecialchars($search) ?>"
                       placeholder="Search deceased name…">
            </div>
        </div>
        <div style="min-width:170px;">
            <label class="form-label">Status (before archive)</label>
            <select class="form-select" name="status">
                <option value="">All Statuses</option>
                <option value="Active"       <?php echo $statusFilter==='Active'      ?'selected':''; ?>>🟢 Active</option>
                <option value="Due"          <?php echo $statusFilter==='Due'         ?'selected':''; ?>>🟡 Due</option>
                <option value="Delinquent"   <?php echo $statusFilter==='Delinquent'  ?'selected':''; ?>>🔴 Delinquent</option>
                <option value="For Pull-Out" <?php echo $statusFilter==='For Pull-Out'?'selected':''; ?>>⚫ For Pull-Out</option>
                <option value="PAID"         <?php echo $statusFilter==='PAID'        ?'selected':''; ?>>💙 Paid</option>
            </select>
        </div>
        <div class="d-flex gap-2">
            <button type="submit" class="btn-orange" style="padding:8px 20px;">
                <i class="bi bi-funnel-fill"></i> Filter
            </button>
            <?php if (!empty($search) || !empty($statusFilter) || !empty($letterFilter)): ?>
            <a href="archive_record.php" class="btn-outline-light-border" style="padding:8px 14px;">
                <i class="bi bi-x-lg"></i> Clear
            </a>
            <?php endif; ?>
        </div>
    </form>
</div>

<!-- A–Z Alphabet Filter -->
<div class="az-bar">
    <span class="az-bar-label"><i class="bi bi-sort-alpha-down me-1"></i>Filter by Name</span>

    <?php
    $azBase = array_filter([
        'search' => $search,
        'status' => $statusFilter,
    ], fn($v) => $v !== '');
    $allUrl = 'archive_record.php' . (!empty($azBase) ? '?' . http_build_query($azBase) : '');
    ?>

    <a href="<?= htmlspecialchars($allUrl) ?>"
       class="az-btn az-all <?= empty($letterFilter) ? 'active' : '' ?>">All</a>

    <?php foreach (range('A', 'Z') as $letter):
        $lParams  = array_merge($azBase, ['letter' => $letter]);
        $lUrl     = 'archive_record.php?' . http_build_query($lParams);
        $isActive = ($letterFilter === $letter);
    ?>
    <a href="<?= htmlspecialchars($lUrl) ?>"
       class="az-btn <?= $isActive ? 'active' : '' ?>"
       title="Names starting with <?= $letter ?>"><?= $letter ?></a>
    <?php endforeach; ?>

    <?php if (!empty($letterFilter)): ?>
    <span class="az-active-badge">
        <i class="bi bi-funnel-fill"></i>
        "<?= htmlspecialchars($letterFilter) ?>…" &nbsp;·&nbsp; <?= number_format($totalRecords) ?> result<?= $totalRecords !== 1 ? 's' : '' ?>
    </span>
    <?php endif; ?>
</div>

<!-- Record Detail Modal -->
<div class="modal fade" id="arcDetailModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius:16px;border:none;box-shadow:0 20px 60px rgba(0,0,0,.2);">
            <div class="modal-header" style="background:linear-gradient(135deg,#7c2d12,#ea580c);border:none;border-radius:16px 16px 0 0;padding:18px 22px;">
                <h6 class="modal-title" style="color:#fff;font-weight:700;display:flex;align-items:center;gap:8px;margin:0;">
                    <i class="bi bi-archive-fill"></i> Archived Record Details
                </h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="arcDetailBody" style="padding:20px 22px;"></div>
            <div class="modal-footer" style="border-top:1px solid #f1f5f9;padding:14px 22px;gap:8px;">
                <button class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"
                        style="border-radius:8px;font-size:.8rem;">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
/* ── Detail modal ── */
function showArcDetail(r) {
    const fmt   = v => '₱' + parseFloat(v||0).toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
    const dash  = v => v || '—';
    const fmtDt = v => v ? new Date(v).toLocaleDateString('en-PH',{year:'numeric',month:'short',day:'numeric'}) : '—';

    const totalBal = parseFloat(r.total_balance||0);
    const balColor = totalBal > 0 ? 'color:#dc2626;' : 'color:#059669;';

    document.getElementById('arcDetailBody').innerHTML = `
        <div style="background:#fff7ed;border:1px solid #fed7aa;border-radius:8px;padding:8px 12px;margin-bottom:12px;font-size:.75rem;color:#c2410c;font-weight:600;">
            <i class="bi bi-archive-fill me-1"></i> ARCHIVED — ${r.lock_reason || 'Admin archive'}
            ${r.locked_at ? `<small style="display:block;font-weight:400;margin-top:2px;">Archived on: ${fmtDt(r.locked_at)}</small>` : ''}
        </div>
        <table class="table table-sm mb-0" style="font-size:.82rem;">
            <tr><td class="text-muted fw-bold" style="width:42%">Record Code</td>
                <td><code style="color:#ea580c;font-weight:700;">${dash(r.record_code)}</code></td></tr>
            <tr><td class="text-muted fw-bold">Deceased Name</td>
                <td><strong>${dash(r.deceased_name)}</strong></td></tr>
            <tr><td class="text-muted fw-bold">Address</td>
                <td style="font-size:.78rem;">${dash(r.address)}</td></tr>
            <tr><td class="text-muted fw-bold">Date of Death</td><td>${fmtDt(r.date_of_death)}</td></tr>
            <tr><td class="text-muted fw-bold">Burial Date</td><td>${fmtDt(r.burial_date)}</td></tr>
            <tr><td class="text-muted fw-bold">Grave Type</td><td>${dash(r.grave_type)}</td></tr>
            <tr><td class="text-muted fw-bold">Location</td><td>${dash(r.location)}</td></tr>
            <tr><td class="text-muted fw-bold">Particulars</td><td>${dash(r.particulars)}</td></tr>
            <tr><td class="text-muted fw-bold">Payer Name</td><td><strong>${dash(r.payer_name)}</strong></td></tr>
            <tr><td class="text-muted fw-bold">Contact #</td><td>${dash(r.payer_contact)}</td></tr>
            <tr><td class="text-muted fw-bold">Email</td><td>${dash(r.email)}</td></tr>
            <tr><td class="text-muted fw-bold">Pre-Archive Status</td>
                <td><span style="font-size:.72rem;font-weight:700;padding:2px 9px;border-radius:20px;background:#f1f5f9;color:#374151;">${dash(r.status_label)}</span></td></tr>
            <tr><td colspan="2" style="background:#f8fafc;padding:6px 12px;">
                <span style="font-size:.67rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#94a3b8;">Financials</span>
            </td></tr>
            <tr><td class="text-muted fw-bold">Niche Due</td><td>${fmt(r.niche_due)}</td></tr>
            <tr><td class="text-muted fw-bold">Maintenance Due</td><td>${fmt(r.maintenance_due)}</td></tr>
            <tr><td class="text-muted fw-bold">Exhume Due</td><td>${fmt(r.exhume_due)}</td></tr>
            <tr><td class="text-muted fw-bold">Total Paid</td>
                <td style="color:#059669;font-weight:700;">${fmt(r.total_paid)}</td></tr>
            <tr><td class="text-muted fw-bold">Remaining Balance</td>
                <td style="font-weight:900;font-size:.9rem;${balColor}">${fmt(totalBal)}</td></tr>
        </table>`;

    new bootstrap.Modal(document.getElementById('arcDetailModal')).show();
}

/* ── Request panel collapse ── */
function toggleRequestPanel() {
    const body    = document.getElementById('requestPanelBody');
    const chevron = document.getElementById('requestPanelChevron');
    const open    = body.style.display !== 'none';
    body.style.display    = open ? 'none' : '';
    chevron.classList.toggle('open', !open);
}

function scrollToRequests() {
    const panel = document.getElementById('restoreRequestsPanel');
    if (panel) {
        panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
        // Expand if collapsed
        const body = document.getElementById('requestPanelBody');
        const chevron = document.getElementById('requestPanelChevron');
        if (body && body.style.display === 'none') {
            body.style.display = '';
            chevron && chevron.classList.add('open');
        }
    }
}

/* ── Reject modal ── */
function openRejectModal(requestId, recordId, deceasedName) {
    document.getElementById('rejectRequestId').value  = requestId;
    document.getElementById('rejectRecordId').value   = recordId;
    document.getElementById('rejectModalName').textContent = deceasedName;
    document.getElementById('rejectNoteField').value  = '';
    new bootstrap.Modal(document.getElementById('rejectModal')).show();
}
</script>

<!-- Table Card -->
<?php
// Build set of record IDs that have pending requests (for row highlighting)
$pendingRecordIds = array_column($pendingRequests, 'record_id');
?>
<div class="table-card">
    <div class="table-card-header">
        <h6 class="table-card-title">
            <i class="bi bi-archive-fill"></i>
            Archived Cemetery Records
            <span class="count-badge"><?= number_format($totalRecords) ?> total</span>
            <?php if (!empty($letterFilter)): ?>
            <span class="count-badge">Letter <?= htmlspecialchars($letterFilter) ?></span>
            <?php endif; ?>
            <?php if (!empty($search)): ?>
            <span class="count-badge" style="background:#fff7ed;color:#ea580c;border-color:#fed7aa;">
                "<?= htmlspecialchars($search) ?>"
            </span>
            <?php endif; ?>
            <?php if ($totalPages > 1): ?>
            <span class="count-badge" style="background:#f1f5f9;color:#64748b;border-color:#e2e8f0;">
                Page <?= $page ?>/<?= $totalPages ?>
            </span>
            <?php endif; ?>
        </h6>
        <div class="d-flex gap-2 flex-wrap">
            <a href="records.php" class="btn-indigo" style="font-size:.76rem;padding:6px 12px;">
                <i class="bi bi-table"></i> Active Records (<?= number_format($activeCount) ?>)
            </a>
            <a href="export_records.php?archived=1&<?= http_build_query($_GET) ?>" class="btn-outline-light-border" style="font-size:.76rem;padding:6px 12px;color:#15803d;border-color:#bbf7d0;">
                <i class="bi bi-download"></i> Export CSV
            </a>
        </div>
    </div>

    <div class="table-responsive" style="overflow-x:auto;">
        <table class="arc-table">
            <thead>
                <tr>
                    <th style="padding-left:20px;">Control #</th>
                    <th>Deceased Name</th>
                    <th>Address</th>
                    <th>Date of Death</th>
                    <th>Grave Type</th>
                    <th>Location</th>
                    <th>Lock Reason</th>
                    <th>Archived On</th>
                    <th>Pre-Archive Status</th>
                    <th>Balance</th>
                    <th style="width:100px;padding-right:20px;text-align:right;">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($records)): ?>
                    <?php foreach ($records as $r):
                        $hasPendingReq = in_array($r['id'], $pendingRecordIds);
                    ?>
                    <tr class="arc-row <?= $hasPendingReq ? 'has-request' : '' ?>">
                        <!-- Control # -->
                        <td style="padding-left:20px;">
                            <span class="rec-code"><?= htmlspecialchars($r['record_code']) ?></span>
                            <?php if ($hasPendingReq): ?>
                            <br><span class="request-flag"><i class="bi bi-bell-fill"></i> Restore Req.</span>
                            <?php endif; ?>
                        </td>

                        <!-- Deceased Name -->
                        <td>
                            <span class="dec-name"><?= htmlspecialchars($r['deceased_name']) ?></span>
                        </td>

                        <!-- Address -->
                        <td style="max-width:160px;">
                            <span style="font-size:.77rem;color:#64748b;">
                                <?= htmlspecialchars(mb_strimwidth($r['address'] ?? '', 0, 44, '…')) ?>
                            </span>
                        </td>

                        <!-- Date of Death -->
                        <td>
                            <span style="font-size:.77rem;">
                                <?php echo !empty($r['date_of_death'])
                                    ? date('M j, Y', strtotime($r['date_of_death']))
                                    : '<span style="color:#cbd5e1;">N/A</span>'; ?>
                            </span>
                        </td>

                        <!-- Grave Type -->
                        <td><span class="grave-pill"><?= htmlspecialchars($r['grave_type']) ?></span></td>

                        <!-- Location -->
                        <td><span class="loc-code"><?= htmlspecialchars($r['location']) ?></span></td>

                        <!-- Lock Reason -->
                        <td>
                            <span class="arc-badge"><i class="bi bi-lock-fill"></i> Archived</span>
                            <?php if (!empty($r['lock_reason'])): ?>
                            <br><span class="lock-reason" title="<?= htmlspecialchars($r['lock_reason']) ?>">
                                <?= htmlspecialchars($r['lock_reason']) ?>
                            </span>
                            <?php endif; ?>
                        </td>

                        <!-- Archived On -->
                        <td>
                            <span style="font-size:.77rem;color:#64748b;">
                                <?= !empty($r['locked_at'])
                                    ? date('M j, Y', strtotime($r['locked_at']))
                                    : '<span style="color:#cbd5e1;">—</span>' ?>
                            </span>
                        </td>

                        <!-- Pre-archive Status -->
                        <td>
                            <span class="status-pill <?= $r['pill_class'] ?>">
                                <span class="status-dot" style="background:<?= $r['dot_color'] ?>;"></span>
                                <?= htmlspecialchars($r['status_label']) ?>
                            </span>
                        </td>

                        <!-- Balance -->
                        <td>
                            <?php $bal = $r['total_balance']; ?>
                            <span style="font-weight:700;font-size:.8rem;color:<?= $bal > 0 ? '#dc2626' : '#059669' ?>;">
                                ₱<?= number_format($bal, 2) ?>
                            </span>
                            <?php if ($bal > 0): ?>
                            <br><span style="font-size:.65rem;color:#f97316;">Outstanding</span>
                            <?php else: ?>
                            <br><span style="font-size:.65rem;color:#10b981;">Fully Paid</span>
                            <?php endif; ?>
                        </td>

                        <!-- Actions -->
                        <td style="padding-right:20px;text-align:right;">
                            <div class="ap-act" style="justify-content:flex-end;">

                                <!-- View Details -->
                                <button class="aab aab-info" title="View Details"
                                    onclick='showArcDetail(<?= htmlspecialchars(json_encode([
                                        "id"              => $r["id"],
                                        "record_code"     => $r["record_code"],
                                        "deceased_name"   => $r["deceased_name"],
                                        "address"         => $r["address"] ?? "",
                                        "date_of_death"   => $r["date_of_death"] ?? "",
                                        "burial_date"     => $r["burial_date"] ?? "",
                                        "grave_type"      => $r["grave_type"] ?? "",
                                        "location"        => $r["location"] ?? "",
                                        "payer_name"      => $r["payer_name"] ?? "",
                                        "payer_contact"   => $r["payer_contact"] ?? "",
                                        "email"           => $r["email"] ?? "",
                                        "particulars"     => $r["particulars"] ?? "",
                                        "status"          => $r["status"] ?? "",
                                        "status_label"    => $r["status_label"] ?? "",
                                        "lock_reason"     => $r["lock_reason"] ?? "",
                                        "locked_at"       => $r["locked_at"] ?? "",
                                        "niche_due"       => floatval($r["niche_due"]),
                                        "maintenance_due" => floatval($r["maintenance_due"]),
                                        "exhume_due"      => floatval($r["exhume_due"]),
                                        "total_paid"      => floatval($r["total_paid"]),
                                        "total_balance"   => floatval($r["total_balance"]),
                                    ])) ?>)'>
                                    <i class="bi bi-info-circle"></i>
                                </button>

                                <!-- Restore -->
                                <form method="POST" class="d-inline"
                                      onsubmit="return confirm('Restore this record to active records?\n\nThis will make it visible again in Records Management and Payments History.');">
                                    <input type="hidden" name="action"    value="restore">
                                    <input type="hidden" name="record_id" value="<?= $r['id'] ?>">
                                    <button type="submit" class="aab aab-restore" title="Restore Record">
                                        <i class="bi bi-arrow-counterclockwise"></i>
                                    </button>
                                </form>

                                <!-- Permanent Delete -->
                                <form method="POST" class="d-inline"
                                      onsubmit="return confirm('⚠️ PERMANENTLY DELETE this record?\n\n\"<?= addslashes(htmlspecialchars($r['deceased_name'])) ?>\"\n\nThis CANNOT be undone. All payment history for this record will also be deleted.');">
                                    <input type="hidden" name="action"    value="delete_permanent">
                                    <input type="hidden" name="record_id" value="<?= $r['id'] ?>">
                                    <button type="submit" class="aab aab-del" title="Permanently Delete">
                                        <i class="bi bi-trash3-fill"></i>
                                    </button>
                                </form>

                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                <tr>
                    <td colspan="11">
                        <div class="empty-state">
                            <i class="bi bi-archive d-block"></i>
                            <h6>No archived records found</h6>
                            <p>
                                <?php if (!empty($search)): ?>
                                No archived records matching "<strong><?= htmlspecialchars($search) ?></strong>"
                                <?php elseif (!empty($letterFilter)): ?>
                                No archived records with names starting with "<strong><?= htmlspecialchars($letterFilter) ?></strong>"
                                <?php else: ?>
                                There are no archived records. Archive a record from the
                                <a href="records.php" style="color:#f97316;font-weight:600;">Records Management</a> page.
                                <?php endif; ?>
                            </p>
                            <?php if (!empty($search) || !empty($statusFilter) || !empty($letterFilter)): ?>
                            <a href="archive_record.php" class="btn-orange" style="font-size:.78rem;padding:7px 16px;margin-top:10px;display:inline-flex;">
                                <i class="bi bi-x-circle me-1"></i> Clear All Filters
                            </a>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- Pagination -->
    <?php if ($totalPages > 1): ?>
    <div class="pagination-wrap">
        <span class="pag-info">
            Showing <strong><?= min(($offset + 1), $totalRecords) ?>–<?= min($offset + $limit, $totalRecords) ?></strong>
            of <strong><?= number_format($totalRecords) ?></strong> archived records
            <?php if (!empty($letterFilter)): ?>
            &nbsp;·&nbsp; <span style="font-weight:700;color:#ea580c;">Letter <?= htmlspecialchars($letterFilter) ?></span>
            <?php endif; ?>
        </span>
        <ul class="pag-list">
            <?php if ($page > 1): ?>
            <li class="pag-item">
                <a href="<?= htmlspecialchars(buildArchiveUrl($page - 1, $search, $statusFilter, $letterFilter)) ?>">
                    <i class="bi bi-chevron-left" style="font-size:.65rem;"></i>
                </a>
            </li>
            <?php endif; ?>

            <?php
            $startPage = max(1, $page - 2);
            $endPage   = min($totalPages, $page + 2);
            for ($i = $startPage; $i <= $endPage; $i++): ?>
            <li class="pag-item <?= $i === $page ? 'active' : '' ?>">
                <?php if ($i === $page): ?>
                    <span><?= $i ?></span>
                <?php else: ?>
                    <a href="<?= htmlspecialchars(buildArchiveUrl($i, $search, $statusFilter, $letterFilter)) ?>"><?= $i ?></a>
                <?php endif; ?>
            </li>
            <?php endfor; ?>

            <?php if ($page < $totalPages): ?>
            <li class="pag-item">
                <a href="<?= htmlspecialchars(buildArchiveUrl($page + 1, $search, $statusFilter, $letterFilter)) ?>">
                    <i class="bi bi-chevron-right" style="font-size:.65rem;"></i>
                </a>
            </li>
            <?php endif; ?>
        </ul>
    </div>
    <?php endif; ?>
</div>

</div><!-- /container -->

<?php include '../templates/footer.php'; ?>