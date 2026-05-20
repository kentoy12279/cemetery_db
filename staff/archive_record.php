<?php
/**
 * Staff - Archived Records Management
 * Cemetery Records & Payment System
 *
 * FEATURES:
 *  - Shows ONLY archived/locked records (is_locked = 1)
 *  - Search targets deceased_name only
 *  - A-Z letter filter on deceased_name
 *  - Status filter
 *  - Request Restore action (sends notification to Admin — does NOT restore directly)
 *  - View details modal
 *  - Pagination (25 per page)
 *  - Summary counts
 *
 * NOTE: Staff cannot permanently delete or directly restore records.
 *       They submit a restore request that appears as a notification in Admin's archive page.
 *
 * FIXES (v2):
 *  - Session-based flash message fallback (works even if setFlashMessage/getFlashMessage
 *    are not in your functions.php — define them inline if missing)
 *  - Safe getCurrentUserId() / getCurrentUserName() / logAudit() fallbacks
 *  - container-fluid padding fixed (px-3 → consistent with page)
 *  - Minor layout / empty-state colspan corrected (11 cols)
 */

require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/constants.php';

requireStaff();

// ── Safe helper fallbacks ─────────────────────────────────────────────────
// These are used if your functions.php doesn't define them.

if (!function_exists('getCurrentUserId')) {
    function getCurrentUserId(): int {
        return (int)($_SESSION['user_id'] ?? $_SESSION['id'] ?? 0);
    }
}
if (!function_exists('getCurrentUserName')) {
    function getCurrentUserName(): string {
        return $_SESSION['full_name']
            ?? $_SESSION['name']
            ?? $_SESSION['username']
            ?? 'Staff';
    }
}
if (!function_exists('logAudit')) {
    function logAudit(int $userId, string $action, string $detail = ''): void {
        // No-op fallback — implement in functions.php if needed
    }
}

// ── Session-based flash message helpers ───────────────────────────────────
// These will override nothing if your functions.php already defines them.
if (!function_exists('setFlashMessage')) {
    function setFlashMessage(string $type, string $message): void {
        if (!isset($_SESSION)) session_start();
        $_SESSION['_flash'] = ['type' => $type, 'message' => $message];
    }
}
if (!function_exists('getFlashMessage')) {
    function getFlashMessage(): ?array {
        if (!isset($_SESSION)) session_start();
        if (!empty($_SESSION['_flash'])) {
            $flash = $_SESSION['_flash'];
            unset($_SESSION['_flash']);
            return $flash;
        }
        return null;
    }
}

$pageTitle       = 'Archived Records';
$pageDescription = 'View archived/locked cemetery records and request restoration.';

global $db;

// ── Ensure restore_requests table exists ──────────────────────────────────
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

// ── Handle restore request POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'], $_POST['record_id'])) {
    $recordId  = (int)$_POST['record_id'];
    $action    = sanitize($_POST['action']);
    $reason    = sanitize($_POST['reason'] ?? '');
    $staffId   = getCurrentUserId();
    $staffName = getCurrentUserName();

    if ($recordId > 0 && $action === 'request_restore') {

        // Check for existing pending request from this staff for this record
        $db->query("SELECT id FROM restore_requests
                    WHERE record_id = :rid AND requested_by = :uid AND status = 'pending'
                    LIMIT 1");
        $db->bind(':rid', $recordId);
        $db->bind(':uid', $staffId);
        $existing = $db->single();

        if ($existing) {
            setFlashMessage('warning', 'You already have a pending restore request for this record. Please wait for Admin approval.');
        } else {
            $db->query("INSERT INTO restore_requests (record_id, requested_by, staff_name, reason, status, created_at)
                        VALUES (:rid, :uid, :sname, :reason, 'pending', NOW())");
            $db->bind(':rid',    $recordId);
            $db->bind(':uid',    $staffId);
            $db->bind(':sname',  $staffName);
            $db->bind(':reason', $reason);

            if ($db->execute()) {
                logAudit($staffId, 'request_restore', "Staff requested restore for Record ID $recordId. Reason: $reason");
                setFlashMessage('success', 'Restore request submitted successfully. An Admin will review and approve it.');
            } else {
                setFlashMessage('danger', 'Failed to submit restore request. Please try again.');
            }
        }
    }

    $redirectQuery = http_build_query(array_filter([
        'search' => $_GET['search'] ?? '',
        'status' => $_GET['status'] ?? '',
        'letter' => $_GET['letter'] ?? '',
        'page'   => $_GET['page']   ?? '',
    ], fn($v) => $v !== ''));

    header('Location: archive_record.php' . ($redirectQuery ? "?$redirectQuery" : ''));
    exit;
}

// ── Query params ──────────────────────────────────────────────────────────
$search       = sanitize($_GET['search']  ?? '');
$statusFilter = sanitize($_GET['status']  ?? '');
$letterFilter = sanitize($_GET['letter']  ?? '');
$page         = max(1, (int)($_GET['page'] ?? 1));
$limit        = 25;
$offset       = ($page - 1) * $limit;
$staffId      = getCurrentUserId();

// Validate letter (A-Z only)
if (!empty($letterFilter)) {
    $l = strtoupper(trim($letterFilter));
    $letterFilter = (strlen($l) === 1 && $l >= 'A' && $l <= 'Z') ? $l : '';
}

// ── WHERE clauses ─────────────────────────────────────────────────────────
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

// ── Count ─────────────────────────────────────────────────────────────────
$db->query("SELECT COUNT(*) AS total FROM cemetery_records cr $whereSQL");
foreach ($params as $k => $v) $db->bind($k, $v);
$totalRecords = (int)($db->single()['total'] ?? 0);
$totalPages   = max(1, (int)ceil($totalRecords / $limit));
$page         = min($page, $totalPages); // clamp page

// ── Active records count (for back-link badge) ────────────────────────────
$db->query("SELECT COUNT(*) AS total FROM cemetery_records WHERE is_locked = 0");
$activeCount = (int)($db->single()['total'] ?? 0);

// ── My pending restore requests (to disable button) ───────────────────────
$myPendingRecordIds = [];
if ($staffId > 0) {
    $db->query("SELECT record_id FROM restore_requests WHERE requested_by = :uid AND status = 'pending'");
    $db->bind(':uid', $staffId);
    $pendingRows        = $db->resultSet() ?: [];
    $myPendingRecordIds = array_column($pendingRows, 'record_id');
}

// ── Summary stat helpers ──────────────────────────────────────────────────
$db->query("SELECT COUNT(*) AS c FROM cemetery_records WHERE is_locked = 1 AND status = 'Active'");
$wasActive = (int)($db->single()['c'] ?? 0);

$db->query("SELECT COUNT(*) AS c FROM cemetery_records WHERE is_locked = 1 AND status = 'Delinquent'");
$wasDelinquent = (int)($db->single()['c'] ?? 0);

$myPendingCount = 0;
if ($staffId > 0) {
    $db->query("SELECT COUNT(*) AS c FROM restore_requests WHERE requested_by = :uid AND status = 'pending'");
    $db->bind(':uid', $staffId);
    $myPendingCount = (int)($db->single()['c'] ?? 0);
}

// ── Main Query ────────────────────────────────────────────────────────────
$mainSQL = "
    SELECT
        cr.id,
        cr.is_locked,
        cr.lock_reason,
        cr.locked_at,
        cr.record_code,
        cr.deceased_name,
        cr.address,
        cr.date_of_death,
        cr.burial_date,
        cr.block,
        cr.lot,
        cr.layer,
        cr.payer_name,
        cr.payer_contact,
        cr.email,
        cr.status,
        cr.particulars,
        COALESCE(cr.total_due,        0) AS niche_due,
        COALESCE(cr.maintenance_due,  0) AS maintenance_due,
        COALESCE(cr.exhume_due,       0) AS exhume_due,
        COALESCE((
            SELECT SUM(p.amount)
            FROM payments p
            WHERE p.record_id = cr.id AND p.status = 'confirmed'
        ), 0) AS total_paid,
        (
            SELECT p2.particulars
            FROM payments p2
            WHERE p2.record_id = cr.id
            ORDER BY p2.created_at ASC
            LIMIT 1
        ) AS initial_particulars,
        (
            SELECT p3.particulars
            FROM payments p3
            WHERE p3.record_id = cr.id AND p3.status = 'confirmed'
            ORDER BY p3.created_at DESC
            LIMIT 1
        ) AS latest_particulars
    FROM cemetery_records cr
    {$whereSQL}
    ORDER BY cr.locked_at DESC, cr.record_code DESC
    LIMIT :lim OFFSET :off
";

$db->query($mainSQL);
foreach ($params as $k => $v) $db->bind($k, $v);
$db->bind(':lim',  $limit,  PDO::PARAM_INT);
$db->bind(':off',  $offset, PDO::PARAM_INT);
$records = $db->resultSet() ?: [];

// ── Computed fields ───────────────────────────────────────────────────────
foreach ($records as &$record) {
    $record['grave_type'] = (!empty($record['layer']) && $record['layer'] > 0) ? 'Layer' : 'Floor';

    $parts = [];
    if (!empty($record['block']))  $parts[] = 'Blk ' . $record['block'];
    if (!empty($record['lot']))    $parts[] = 'Lot '  . $record['lot'];
    if (!empty($record['layer']))  $parts[] = 'Lyr '  . $record['layer'];
    $record['location'] = implode(', ', $parts) ?: 'TBD';

    $record['particulars'] = $record['particulars']
        ?: $record['initial_particulars']
        ?: $record['latest_particulars']
        ?: 'Burial Fee';

    $nicheDue  = floatval($record['niche_due']);
    $maintDue  = floatval($record['maintenance_due']);
    $exhumeDue = floatval($record['exhume_due']);
    $totalDue  = $nicheDue + $maintDue + $exhumeDue;
    $totalPaid = floatval($record['total_paid']);
    $record['total_balance'] = max(0, $totalDue - $totalPaid);

    $record['has_pending_request'] = in_array((string)$record['id'], array_map('strval', $myPendingRecordIds));

    $statusVal = strtoupper($record['status'] ?? '');
    [$pillClass, $dotColor, $label] = match($statusVal) {
        'ACTIVE'      => ['pill-status-active',      '#10b981', 'Active'],
        'DUE'         => ['pill-status-due',          '#f59e0b', 'Due'],
        'DELINQUENT'  => ['pill-status-delinquent',   '#ef4444', 'Delinquent'],
        'FOR_PULLOUT' => ['pill-status-pullout',       '#64748b', 'For Pull-Out'],
        'PAID'        => ['pill-status-paid',          '#3b82f6', 'Paid'],
        default       => ['pill-status-default',       '#94a3b8', ucfirst(strtolower($record['status'] ?? 'Unknown'))],
    };
    $record['pill_class']   = $pillClass;
    $record['dot_color']    = $dotColor;
    $record['status_label'] = $label;
}
unset($record);

// ── Pagination URL builder ─────────────────────────────────────────────────
function buildStaffArchiveUrl(int $pg, string $search, string $status, string $letter): string {
    return 'archive_record.php?' . http_build_query(array_filter([
        'page'   => $pg,
        'search' => $search,
        'status' => $status,
        'letter' => $letter,
    ], fn($v) => $v !== '' && $v !== 0 && $v !== 1 || ($v === $pg)));
}
?>
<?php include '../templates/header.php'; ?>

<style>
/* ═══════════════════════════════════════════════
   STAFF ARCHIVE RECORDS PAGE — v2 (fixed)
═══════════════════════════════════════════════ */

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

/* ── Info callout ── */
.arc-callout {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    background: #f0f9ff;
    border: 1px solid #bae6fd;
    border-left: 4px solid #0ea5e9;
    border-radius: 12px;
    padding: 12px 18px;
    margin-bottom: 16px;
    font-size: .82rem;
    color: #0c4a6e;
    line-height: 1.55;
}
.arc-callout i { font-size: 1.1rem; color: #0ea5e9; flex-shrink: 0; margin-top: 1px; }
.arc-callout a { color: #0369a1; font-weight: 700; text-decoration: none; }
.arc-callout a:hover { text-decoration: underline; }

/* ── Staff permission notice ── */
.staff-perm-notice {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    background: #fefce8;
    border: 1px solid #fde047;
    border-left: 4px solid #eab308;
    border-radius: 12px;
    padding: 10px 16px;
    margin-bottom: 20px;
    font-size: .8rem;
    color: #713f12;
    line-height: 1.5;
}
.staff-perm-notice i { color: #ca8a04; font-size: 1rem; flex-shrink: 0; margin-top: 1px; }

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
    display: block;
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
    border-color: #0ea5e9;
    box-shadow: 0 0 0 3px rgba(14,165,233,.12);
    background: #fff !important;
    outline: none;
}
.filter-card .form-select option { color: #1e293b !important; background: #fff !important; }
.filter-card .input-group-text {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 9px 0 0 9px;
    color: #94a3b8;
    border-right: none;
    font-size: .85rem;
}
.filter-card .input-group .form-control {
    border-left: none;
    border-radius: 0 9px 9px 0;
}
.filter-card input::placeholder { color: #94a3b8 !important; }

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
}
.az-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 30px;
    height: 30px;
    border-radius: 7px;
    font-size: .74rem;
    font-weight: 700;
    text-decoration: none;
    border: 1.5px solid #e2e8f0;
    color: #475569;
    background: #f8fafc;
    transition: all .18s;
    flex-shrink: 0;
    padding: 0 5px;
}
.az-btn:hover {
    background: #0ea5e9;
    color: #fff;
    border-color: #0ea5e9;
    transform: translateY(-1px);
    box-shadow: 0 3px 8px rgba(14,165,233,.3);
    text-decoration: none;
}
.az-btn.active {
    background: #0ea5e9;
    color: #fff;
    border-color: #0284c7;
    box-shadow: 0 3px 10px rgba(14,165,233,.35);
    transform: translateY(-1px);
}
.az-btn.az-all {
    background: #f1f5f9;
    color: #334155;
    border-color: #cbd5e1;
    font-size: .7rem;
    padding: 0 10px;
}
.az-btn.az-all:hover,
.az-btn.az-all.active {
    background: #0f172a;
    color: #fff;
    border-color: #0f172a;
    text-decoration: none;
}
.az-active-badge {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    background: #f0f9ff;
    border: 1.5px solid #bae6fd;
    border-radius: 20px;
    padding: 3px 10px;
    font-size: .72rem;
    font-weight: 700;
    color: #0369a1;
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
    min-width: 140px;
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
    background: #f8fbff;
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
.table-card-title i { color: #0ea5e9; }
.count-badge {
    background: #f0f9ff;
    color: #0ea5e9;
    border-radius: 20px;
    font-size: .68rem;
    font-weight: 700;
    padding: 2px 9px;
    border: 1px solid #bae6fd;
}

/* ── Table ── */
.arc-table {
    width: 100%;
    border-collapse: collapse;
    font-size: .8rem;
    min-width: 1060px;
}
.arc-table thead th {
    font-size: .68rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .07em;
    color: #94a3b8;
    background: #f8fbff;
    padding: 11px 14px;
    border-bottom: 1px solid #bae6fd;
    white-space: nowrap;
}
.arc-table tbody td {
    padding: 12px 14px;
    border-bottom: 1px solid #f8fafc;
    vertical-align: middle;
    color: #374151;
}
.arc-table tbody tr:last-child td { border-bottom: none; }
.arc-table tbody tr:hover td { background: #f8fbff; }

/* ── Sticky actions column ── */
.arc-table th:last-child,
.arc-table td:last-child {
    position: sticky;
    right: 0;
    z-index: 2;
    background: #fff;
    box-shadow: -4px 0 10px rgba(0,0,0,.06);
    min-width: 80px;
    text-align: right;
}
.arc-table th:last-child { background: #f8fbff; z-index: 3; }
.arc-table tr:hover td:last-child { background: #f8fbff; }

.rec-code {
    font-weight: 700;
    color: #0369a1;
    font-size: .82rem;
    font-family: 'Courier New', monospace;
}
.dec-name { font-weight: 600; color: #1e293b; }
.loc-code {
    font-size: .72rem;
    font-weight: 600;
    color: #0369a1;
    background: #f0f9ff;
    border-radius: 6px;
    padding: 2px 7px;
    font-family: 'Courier New', monospace;
    white-space: nowrap;
}
.grave-pill {
    font-size: .65rem;
    font-weight: 700;
    padding: 2px 8px;
    border-radius: 20px;
    background: #fef3c7;
    color: #92400e;
}

/* ── Status pill ── */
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
.pill-status-active     { background: #d1fae5; color: #065f46; }
.pill-status-due        { background: #fef3c7; color: #92400e; }
.pill-status-delinquent { background: #fee2e2; color: #991b1b; }
.pill-status-pullout    { background: #f1f5f9; color: #475569; }
.pill-status-paid       { background: #dbeafe; color: #1e40af; }
.pill-status-default    { background: #f1f5f9; color: #64748b; }

/* ── Archive badge ── */
.arc-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: .64rem;
    font-weight: 700;
    padding: 3px 8px;
    border-radius: 20px;
    background: #f0f9ff;
    color: #0369a1;
    border: 1px solid #bae6fd;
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

/* ── Buttons ── */
.btn-sky {
    background: #0ea5e9;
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
    cursor: pointer;
}
.btn-sky:hover { background: #0284c7; color: #fff; transform: translateY(-1px); text-decoration: none; }

.btn-outline-lb {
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
.btn-outline-lb:hover { background: #f8fafc; color: #1e293b; text-decoration: none; }

/* ── Action icon buttons ── */
.ap-act {
    display: flex;
    gap: 4px;
    justify-content: flex-end;
    flex-wrap: nowrap;
}
.aab {
    width: 30px;
    height: 30px;
    border-radius: 8px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: .8rem;
    text-decoration: none;
    border: none;
    cursor: pointer;
    transition: all .17s cubic-bezier(.34,1.56,.64,1);
    flex-shrink: 0;
}
.aab:hover { transform: translateY(-2px) scale(1.1); box-shadow: 0 4px 12px rgba(0,0,0,.18); text-decoration: none; }
.aab:disabled { opacity: .45; cursor: not-allowed; transform: none !important; box-shadow: none !important; }
.aab-info    { background: #fef3c7; color: #92400e; }
.aab-info:hover { background: #fde68a; color: #78350f; }
.aab-request { background: #d1fae5; color: #065f46; }
.aab-request:hover { background: #a7f3d0; color: #064e3b; }
.aab-pending { background: #fef9c3; color: #854d0e; cursor: not-allowed; opacity: .7; }

/* Tooltip wrapper */
.aab-wrap {
    position: relative;
    display: inline-flex;
}
.aab-wrap .aab-tip {
    display: none;
    position: absolute;
    bottom: calc(100% + 6px);
    right: 0;
    background: #0d1b2a;
    color: #e2e8f0;
    font-size: .65rem;
    font-weight: 700;
    white-space: nowrap;
    padding: 3px 8px;
    border-radius: 6px;
    pointer-events: none;
    z-index: 1000;
}
.aab-wrap .aab-tip::after {
    content: '';
    position: absolute;
    top: 100%;
    right: 10px;
    border: 4px solid transparent;
    border-top-color: #0d1b2a;
}
.aab-wrap:hover .aab-tip { display: block; }

/* ── Pending restore badge ── */
.pending-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: .64rem;
    font-weight: 700;
    padding: 2px 7px;
    border-radius: 20px;
    background: #fef9c3;
    color: #854d0e;
    border: 1px solid #fde047;
    white-space: nowrap;
    margin-top: 4px;
}

/* ── Pagination ── */
.pagination-wrap {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 14px 20px;
    border-top: 1px solid #f1f5f9;
    flex-wrap: wrap;
    gap: 10px;
    background: #f8fbff;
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
.pag-list .pag-item a:hover { background: #f0f9ff; border-color: #bae6fd; color: #0ea5e9; text-decoration: none; }
.pag-list .pag-item.active span { background: #0ea5e9; border-color: #0ea5e9; color: #fff; }
.pag-list .pag-item.disabled span { color: #cbd5e1; cursor: not-allowed; }

/* ── Flash alerts ── */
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
.empty-state i { font-size: 2.5rem; color: #bae6fd; margin-bottom: 12px; display: block; }
.empty-state h6 { color: #374151; font-weight: 700; margin-bottom: 4px; }
.empty-state p { color: #94a3b8; font-size: .82rem; margin: 0; }

/* ── Restore modal header ── */
.restore-modal-hdr {
    background: linear-gradient(135deg, #0c4a6e, #0369a1);
    border: none;
    border-radius: 16px 16px 0 0;
    padding: 18px 22px;
}

/* ── Table responsive wrapper ── */
.table-scroll { overflow-x: auto; -webkit-overflow-scrolling: touch; scrollbar-width: thin; scrollbar-color: #e2e8f0 transparent; }
.table-scroll::-webkit-scrollbar { height: 5px; }
.table-scroll::-webkit-scrollbar-thumb { background: #e2e8f0; border-radius: 3px; }

@media (max-width: 768px) {
    .arc-stats { gap: 8px; }
    .arc-stat-card { min-width: 120px; padding: 10px 14px; }
    .arc-stat-card .stat-value { font-size: 1.2rem; }
    .az-btn { min-width: 28px; height: 28px; font-size: .68rem; }
}
</style>

<div class="container-fluid px-3 py-3">

<?php
// Render flash message
$flash = getFlashMessage();
if ($flash):
    $flashIcon = match($flash['type']) {
        'success' => 'check-circle-fill',
        'warning' => 'exclamation-circle-fill',
        default   => 'exclamation-triangle-fill',
    };
?>
<div class="flash-alert flash-<?= htmlspecialchars($flash['type']) ?>">
    <i class="bi bi-<?= $flashIcon ?>"></i>
    <?= htmlspecialchars($flash['message']) ?>
</div>
<?php endif; ?>

<!-- Page Banner -->
<div class="arc-banner">
    <div>
        <h1 class="arc-banner-title">
            <i class="bi bi-archive-fill" style="color:#0ea5e9;font-size:1.2rem;"></i>
            Archived Records
        </h1>
        <p class="arc-banner-sub">View archived/locked cemetery records — request restoration from Admin</p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="records.php" class="btn-outline-lb">
            <i class="bi bi-arrow-left"></i>
            Back to Active Records
            <?php if ($activeCount > 0): ?>
            <span style="background:#e0e7ff;color:#4338ca;border-radius:20px;font-size:.65rem;padding:1px 7px;font-weight:700;margin-left:2px;">
                <?= number_format($activeCount) ?>
            </span>
            <?php endif; ?>
        </a>
    </div>
</div>

<!-- Info callout -->
<div class="arc-callout">
    <i class="bi bi-info-circle-fill"></i>
    <div>
        <strong>These records are archived (locked).</strong>
        They are hidden from active views and payment history.
        As a staff member, you can <strong>Request Restore</strong> for any record —
        an Admin will review and approve or reject the request.
        You cannot permanently delete records or restore them directly.
        <a href="records.php" style="margin-left:6px;">← Active Records</a>
    </div>
</div>

<!-- Permission notice -->
<div class="staff-perm-notice">
    <i class="bi bi-shield-lock-fill"></i>
    <div>
        <strong>Staff Access:</strong> You can view records and submit restore requests.
        Requests are sent to an Admin for approval — direct restore and permanent deletion are restricted to Admins only.
    </div>
</div>

<!-- Stats -->
<div class="arc-stats">
    <div class="arc-stat-card">
        <div class="stat-value" style="color:#0ea5e9;"><?= number_format($totalRecords) ?></div>
        <div class="stat-label">Total Archived</div>
    </div>
    <div class="arc-stat-card">
        <div class="stat-value" style="color:#10b981;"><?= number_format($wasActive) ?></div>
        <div class="stat-label">Were Active</div>
    </div>
    <div class="arc-stat-card">
        <div class="stat-value" style="color:#ef4444;"><?= number_format($wasDelinquent) ?></div>
        <div class="stat-label">Were Delinquent</div>
    </div>
    <div class="arc-stat-card">
        <div class="stat-value" style="color:#f59e0b;"><?= number_format($myPendingCount) ?></div>
        <div class="stat-label">My Pending Requests</div>
    </div>
</div>

<!-- Search / Status Filter -->
<div class="filter-card">
    <form method="GET" class="row g-3 align-items-end">
        <?php if (!empty($letterFilter)): ?>
        <input type="hidden" name="letter" value="<?= htmlspecialchars($letterFilter) ?>">
        <?php endif; ?>

        <div class="col-md-5 col-sm-12">
            <label class="form-label">Search Deceased Name</label>
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search"></i></span>
                <input type="search"
                       class="form-control"
                       name="search"
                       value="<?= htmlspecialchars($search) ?>"
                       placeholder="Search deceased name…">
            </div>
        </div>
        <div class="col-md-3 col-sm-6">
            <label class="form-label">Status (before archive)</label>
            <select class="form-select" name="status">
                <option value="">All Statuses</option>
                <option value="Active"       <?= $statusFilter === 'Active'       ? 'selected' : '' ?>>🟢 Active</option>
                <option value="Due"          <?= $statusFilter === 'Due'          ? 'selected' : '' ?>>🟡 Due</option>
                <option value="Delinquent"   <?= $statusFilter === 'Delinquent'   ? 'selected' : '' ?>>🔴 Delinquent</option>
                <option value="For Pull-Out" <?= $statusFilter === 'For Pull-Out' ? 'selected' : '' ?>>⚫ For Pull-Out</option>
                <option value="PAID"         <?= $statusFilter === 'PAID'         ? 'selected' : '' ?>>💙 Paid</option>
            </select>
        </div>
        <div class="col-md-4 col-sm-6 d-flex gap-2 align-items-end">
            <button type="submit" class="btn-sky flex-shrink-0" style="padding:8px 20px;">
                <i class="bi bi-funnel-fill"></i> Filter
            </button>
            <?php if (!empty($search) || !empty($statusFilter) || !empty($letterFilter)): ?>
            <a href="archive_record.php" class="btn-outline-lb flex-shrink-0" style="padding:8px 14px;">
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
        "<?= htmlspecialchars($letterFilter) ?>…" &nbsp;·&nbsp;
        <?= number_format($totalRecords) ?> result<?= $totalRecords !== 1 ? 's' : '' ?>
    </span>
    <?php endif; ?>
</div>

<!-- ── Record Detail Modal ── -->
<div class="modal fade" id="arcDetailModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius:16px;border:none;box-shadow:0 20px 60px rgba(0,0,0,.2);">
            <div class="modal-header restore-modal-hdr">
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

<!-- ── Request Restore Modal ── -->
<div class="modal fade" id="requestRestoreModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius:16px;border:none;box-shadow:0 20px 60px rgba(0,0,0,.2);">
            <div class="modal-header restore-modal-hdr">
                <h6 class="modal-title" style="color:#fff;font-weight:700;display:flex;align-items:center;gap:8px;margin:0;">
                    <i class="bi bi-arrow-counterclockwise"></i> Request Record Restoration
                </h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" style="padding:20px 22px;">

                <div style="background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;padding:10px 14px;margin-bottom:16px;font-size:.8rem;color:#0c4a6e;line-height:1.5;">
                    <i class="bi bi-info-circle-fill me-1"></i>
                    Your request will be sent to an <strong>Admin</strong> for review.
                    The record will only be restored after Admin approval.
                </div>

                <form method="POST" id="restoreRequestForm">
                    <input type="hidden" name="action"    value="request_restore">
                    <input type="hidden" name="record_id" id="restoreRecordId" value="">

                    <div class="mb-3">
                        <label style="font-size:.75rem;font-weight:700;color:#374151;text-transform:uppercase;letter-spacing:.05em;display:block;margin-bottom:4px;">
                            Record
                        </label>
                        <div id="restoreRecordName"
                             style="font-weight:700;color:#1e293b;font-size:.9rem;padding:8px 12px;background:#f8fafc;border-radius:8px;border:1px solid #e2e8f0;"></div>
                    </div>

                    <div class="mb-3">
                        <label for="restoreReason" style="font-size:.75rem;font-weight:700;color:#374151;text-transform:uppercase;letter-spacing:.05em;display:block;margin-bottom:4px;">
                            Reason for Restore Request <span style="color:#ef4444;">*</span>
                        </label>
                        <textarea class="form-control"
                                  id="restoreReason"
                                  name="reason"
                                  rows="3"
                                  maxlength="500"
                                  placeholder="Briefly explain why this record should be restored…"
                                  required
                                  style="font-size:.82rem;border:1px solid #e2e8f0;border-radius:9px;padding:10px 12px;resize:vertical;width:100%;"></textarea>
                        <div style="font-size:.7rem;color:#94a3b8;margin-top:3px;">Max 500 characters</div>
                    </div>

                    <div style="display:flex;gap:8px;justify-content:flex-end;flex-wrap:wrap;">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"
                                style="border-radius:8px;font-size:.8rem;">Cancel</button>
                        <button type="submit" class="btn-sky" style="font-size:.8rem;padding:7px 20px;">
                            <i class="bi bi-send-fill"></i> Submit Request
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
function showArcDetail(r) {
    const fmt   = v => '₱' + parseFloat(v||0).toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
    const dash  = v => (v !== null && v !== undefined && v !== '') ? v : '—';
    const fmtDt = v => {
        if (!v) return '—';
        try { return new Date(v).toLocaleDateString('en-PH',{year:'numeric',month:'short',day:'numeric'}); }
        catch(e) { return v; }
    };

    const totalBal = parseFloat(r.total_balance || 0);
    const balColor = totalBal > 0 ? 'color:#dc2626;' : 'color:#059669;';

    document.getElementById('arcDetailBody').innerHTML = `
        <div style="background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;padding:8px 12px;margin-bottom:12px;font-size:.75rem;color:#0369a1;font-weight:600;">
            <i class="bi bi-archive-fill me-1"></i> ARCHIVED — ${dash(r.lock_reason) === '—' ? 'Admin archive' : dash(r.lock_reason)}
            ${r.locked_at ? `<small style="display:block;font-weight:400;margin-top:2px;">Archived on: ${fmtDt(r.locked_at)}</small>` : ''}
        </div>
        <table class="table table-sm mb-0" style="font-size:.82rem;">
            <tr><td class="text-muted fw-bold" style="width:42%">Record Code</td>
                <td><code style="color:#0369a1;font-weight:700;">${dash(r.record_code)}</code></td></tr>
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

function openRestoreRequest(recordId, deceasedName, recordCode) {
    document.getElementById('restoreRecordId').value     = recordId;
    document.getElementById('restoreRecordName').textContent = recordCode + ' — ' + deceasedName;
    document.getElementById('restoreReason').value       = '';
    new bootstrap.Modal(document.getElementById('requestRestoreModal')).show();
}
</script>

<!-- ── Table Card ── -->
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
            <span class="count-badge" style="background:#f0f9ff;color:#0369a1;border-color:#bae6fd;">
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
            <a href="records.php" class="btn-sky" style="font-size:.76rem;padding:6px 14px;">
                <i class="bi bi-table"></i>
                Active Records
                <?php if ($activeCount > 0): ?>
                <span style="background:rgba(255,255,255,.25);border-radius:20px;padding:0 6px;font-size:.65rem;">
                    <?= number_format($activeCount) ?>
                </span>
                <?php endif; ?>
            </a>
        </div>
    </div>

    <div class="table-scroll">
        <table class="arc-table">
            <thead>
                <tr>
                    <th style="padding-left:18px;">Control #</th>
                    <th>Deceased Name</th>
                    <th>Address</th>
                    <th>Date of Death</th>
                    <th>Grave Type</th>
                    <th>Location</th>
                    <th>Lock Reason</th>
                    <th>Archived On</th>
                    <th>Pre-Archive Status</th>
                    <th>Balance</th>
                    <th style="padding-right:18px;">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($records)): ?>
                    <?php foreach ($records as $r): ?>
                    <tr>
                        <td style="padding-left:18px;">
                            <span class="rec-code"><?= htmlspecialchars($r['record_code']) ?></span>
                        </td>
                        <td>
                            <span class="dec-name"><?= htmlspecialchars($r['deceased_name']) ?></span>
                        </td>
                        <td style="max-width:160px;">
                            <span style="font-size:.77rem;color:#64748b;display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:155px;"
                                  title="<?= htmlspecialchars($r['address'] ?? '') ?>">
                                <?= htmlspecialchars(mb_strimwidth($r['address'] ?? '', 0, 44, '…')) ?>
                            </span>
                        </td>
                        <td>
                            <span style="font-size:.77rem;">
                                <?= !empty($r['date_of_death'])
                                    ? date('M j, Y', strtotime($r['date_of_death']))
                                    : '<span style="color:#cbd5e1;">N/A</span>' ?>
                            </span>
                        </td>
                        <td><span class="grave-pill"><?= htmlspecialchars($r['grave_type']) ?></span></td>
                        <td><span class="loc-code"><?= htmlspecialchars($r['location']) ?></span></td>
                        <td>
                            <span class="arc-badge"><i class="bi bi-lock-fill"></i> Archived</span>
                            <?php if (!empty($r['lock_reason'])): ?>
                            <br><span class="lock-reason" title="<?= htmlspecialchars($r['lock_reason']) ?>">
                                <?= htmlspecialchars($r['lock_reason']) ?>
                            </span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span style="font-size:.77rem;color:#64748b;">
                                <?= !empty($r['locked_at'])
                                    ? date('M j, Y', strtotime($r['locked_at']))
                                    : '<span style="color:#cbd5e1;">—</span>' ?>
                            </span>
                        </td>
                        <td>
                            <span class="status-pill <?= $r['pill_class'] ?>">
                                <span class="status-dot" style="background:<?= $r['dot_color'] ?>;"></span>
                                <?= htmlspecialchars($r['status_label']) ?>
                            </span>
                        </td>
                        <td>
                            <?php $bal = floatval($r['total_balance']); ?>
                            <span style="font-weight:700;font-size:.8rem;color:<?= $bal > 0 ? '#dc2626' : '#059669' ?>;">
                                ₱<?= number_format($bal, 2) ?>
                            </span>
                            <br>
                            <span style="font-size:.65rem;color:<?= $bal > 0 ? '#f97316' : '#10b981' ?>;">
                                <?= $bal > 0 ? 'Outstanding' : 'Fully Paid' ?>
                            </span>
                        </td>
                        <td style="padding-right:18px;">
                            <div class="ap-act">

                                <!-- View Details -->
                                <div class="aab-wrap">
                                    <button class="aab aab-info" aria-label="View Details"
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
                                    <span class="aab-tip">View Details</span>
                                </div>

                                <!-- Request Restore OR Pending indicator -->
                                <?php if ($r['has_pending_request']): ?>
                                <div class="aab-wrap">
                                    <button class="aab aab-pending" disabled aria-label="Pending approval">
                                        <i class="bi bi-hourglass-split"></i>
                                    </button>
                                    <span class="aab-tip">Pending Admin Review</span>
                                </div>
                                <?php else: ?>
                                <div class="aab-wrap">
                                    <button class="aab aab-request" aria-label="Request Restore"
                                        onclick="openRestoreRequest(
                                            '<?= (int)$r['id'] ?>',
                                            '<?= addslashes(htmlspecialchars($r['deceased_name'])) ?>',
                                            '<?= addslashes(htmlspecialchars($r['record_code'])) ?>'
                                        )">
                                        <i class="bi bi-arrow-counterclockwise"></i>
                                    </button>
                                    <span class="aab-tip">Request Restore</span>
                                </div>
                                <?php endif; ?>

                            </div>
                            <?php if ($r['has_pending_request']): ?>
                            <div style="margin-top:5px;display:flex;justify-content:flex-end;">
                                <span class="pending-badge">
                                    <i class="bi bi-hourglass-split"></i> Pending
                                </span>
                            </div>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                <tr>
                    <td colspan="11">
                        <div class="empty-state">
                            <i class="bi bi-archive"></i>
                            <h6>No archived records found</h6>
                            <p>
                                <?php if (!empty($search)): ?>
                                    No archived records matching "<strong><?= htmlspecialchars($search) ?></strong>"
                                <?php elseif (!empty($letterFilter)): ?>
                                    No archived records with names starting with "<strong><?= htmlspecialchars($letterFilter) ?></strong>"
                                <?php elseif (!empty($statusFilter)): ?>
                                    No archived records with status "<strong><?= htmlspecialchars($statusFilter) ?></strong>"
                                <?php else: ?>
                                    There are currently no archived records.
                                <?php endif; ?>
                            </p>
                            <?php if (!empty($search) || !empty($statusFilter) || !empty($letterFilter)): ?>
                            <a href="archive_record.php" class="btn-sky" style="font-size:.78rem;padding:7px 16px;margin-top:10px;display:inline-flex;">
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
            Showing
            <strong><?= number_format(min($offset + 1, $totalRecords)) ?>–<?= number_format(min($offset + $limit, $totalRecords)) ?></strong>
            of <strong><?= number_format($totalRecords) ?></strong> archived records
            <?php if (!empty($letterFilter)): ?>
            &nbsp;·&nbsp; <span style="font-weight:700;color:#0369a1;">Letter <?= htmlspecialchars($letterFilter) ?></span>
            <?php endif; ?>
        </span>
        <ul class="pag-list">

            <!-- Prev -->
            <?php if ($page > 1): ?>
            <li class="pag-item">
                <a href="<?= htmlspecialchars('archive_record.php?' . http_build_query(array_filter([
                    'page' => $page - 1, 'search' => $search, 'status' => $statusFilter, 'letter' => $letterFilter,
                ], fn($v) => $v !== '' && $v !== 0))) ?>">
                    <i class="bi bi-chevron-left" style="font-size:.65rem;"></i>
                </a>
            </li>
            <?php else: ?>
            <li class="pag-item disabled"><span><i class="bi bi-chevron-left" style="font-size:.65rem;"></i></span></li>
            <?php endif; ?>

            <!-- Page numbers -->
            <?php
            $startPage = max(1, $page - 2);
            $endPage   = min($totalPages, $page + 2);
            if ($startPage > 1): ?>
            <li class="pag-item">
                <a href="<?= htmlspecialchars('archive_record.php?' . http_build_query(array_filter([
                    'page' => 1, 'search' => $search, 'status' => $statusFilter, 'letter' => $letterFilter,
                ], fn($v) => $v !== '' && $v !== 0))) ?>">1</a>
            </li>
            <?php if ($startPage > 2): ?>
            <li class="pag-item disabled"><span>…</span></li>
            <?php endif; ?>
            <?php endif; ?>

            <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
            <li class="pag-item <?= $i === $page ? 'active' : '' ?>">
                <?php if ($i === $page): ?>
                    <span><?= $i ?></span>
                <?php else: ?>
                    <a href="<?= htmlspecialchars('archive_record.php?' . http_build_query(array_filter([
                        'page' => $i, 'search' => $search, 'status' => $statusFilter, 'letter' => $letterFilter,
                    ], fn($v) => $v !== '' && $v !== 0))) ?>"><?= $i ?></a>
                <?php endif; ?>
            </li>
            <?php endfor; ?>

            <?php if ($endPage < $totalPages): ?>
            <?php if ($endPage < $totalPages - 1): ?>
            <li class="pag-item disabled"><span>…</span></li>
            <?php endif; ?>
            <li class="pag-item">
                <a href="<?= htmlspecialchars('archive_record.php?' . http_build_query(array_filter([
                    'page' => $totalPages, 'search' => $search, 'status' => $statusFilter, 'letter' => $letterFilter,
                ], fn($v) => $v !== '' && $v !== 0))) ?>"><?= $totalPages ?></a>
            </li>
            <?php endif; ?>

            <!-- Next -->
            <?php if ($page < $totalPages): ?>
            <li class="pag-item">
                <a href="<?= htmlspecialchars('archive_record.php?' . http_build_query(array_filter([
                    'page' => $page + 1, 'search' => $search, 'status' => $statusFilter, 'letter' => $letterFilter,
                ], fn($v) => $v !== '' && $v !== 0))) ?>">
                    <i class="bi bi-chevron-right" style="font-size:.65rem;"></i>
                </a>
            </li>
            <?php else: ?>
            <li class="pag-item disabled"><span><i class="bi bi-chevron-right" style="font-size:.65rem;"></i></span></li>
            <?php endif; ?>

        </ul>
    </div>
    <?php endif; ?>
</div><!-- /table-card -->

</div><!-- /container -->

<?php include '../templates/footer.php'; ?>