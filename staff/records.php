<?php
/**
 * Staff Records View — Matches Admin Records Design
 * Cemetery Records — Read-Only Staff Interface
 *
 * Staff can:
 *  - View active (non-archived) records
 *  - Search by deceased name
 *  - Filter by A-Z letter
 *  - Filter by status
 *  - View record details modal
 *  - View transactions (read-only)
 *  - Add new records via staff_add_record.php
 *
 * Staff CANNOT:
 *  - Edit, archive, restore, import, or export records
 *  - Access archived records management
 */

require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/constants.php';

requireStaff(); // Staff-level auth gate

$pageTitle       = 'Cemetery Records';
$pageDescription = 'Browse and search active cemetery records.';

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

global $db;

// ── WHERE clauses ──────────────────────────────────────────────────────────
// Always exclude locked/archived records
$whereClauses = ["cr.is_locked = 0"];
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

// ── Main Query ─────────────────────────────────────────────────────────────
$mainSQL = "
    SELECT
        cr.id, cr.is_locked, cr.record_code, cr.deceased_name,
        cr.address, cr.date_of_death, cr.burial_date,
        cr.block, cr.lot, cr.layer,
        cr.payer_name, cr.payer_contact, cr.email, cr.status, cr.particulars,
        COALESCE(cr.total_due, 0)          AS niche_due,
        COALESCE(cr.maintenance_due, 0)    AS maintenance_due,
        COALESCE(cr.exhume_due, 0)         AS exhume_due,
        COALESCE((
            SELECT SUM(p.amount) FROM payments p
            WHERE p.record_id = cr.id AND p.status = 'confirmed'
        ), 0) AS total_paid,
        (SELECT p2.particulars FROM payments p2 WHERE p2.record_id = cr.id ORDER BY p2.created_at ASC LIMIT 1) AS initial_particulars,
        (SELECT p3.particulars FROM payments p3 WHERE p3.record_id = cr.id AND p3.status = 'confirmed' ORDER BY p3.created_at DESC LIMIT 1) AS latest_particulars
    FROM cemetery_records cr
    $whereSQL
    ORDER BY cr.record_code DESC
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

    // Pull-out detection
    $record['is_pullout'] = false;
    $nicheDue  = floatval($record['niche_due']  ?? $record['total_due'] ?? 0);
    $maintDue  = floatval($record['maintenance_due'] ?? 0);
    $exhumeDue = floatval($record['exhume_due'] ?? 0);
    $totalDue  = $nicheDue + $maintDue + $exhumeDue;
    $totalPaid = floatval($record['total_paid'] ?? 0);
    $totalBal  = max(0, $totalDue - $totalPaid);

    if (!empty($record['burial_date']) || !empty($record['date_of_death'])) {
        $anchor = $record['burial_date'] ?? $record['date_of_death'];
        try {
            $bd   = new DateTime($anchor);
            $diff = (int)(new DateTime())->diff($bd)->y;
            if ($diff >= 5 && $totalBal > 0) {
                $record['is_pullout']   = true;
                $record['pill_class']   = 'pill-status-pullout';
                $record['dot_color']    = '#1e293b';
                $record['status_label'] = 'Pull-Out';
            }
        } catch (\Exception $e) {}
    }
}
unset($record);

// ── Helper: build pagination/filter URL ───────────────────────────────────
function buildUrl(int $pageNum, string $search, string $status, string $letter): string {
    return 'records.php?' . http_build_query(array_filter([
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
   STAFF RECORDS PAGE — MATCHES ADMIN DESIGN
═══════════════════════════════════════════ */

.page-banner {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 22px;
}
.page-banner-title {
    font-size: 1.35rem;
    font-weight: 800;
    color: #1e293b;
    margin: 0;
    letter-spacing: -.02em;
}
.page-banner-sub {
    font-size: .8rem;
    color: #64748b;
    margin: 3px 0 0;
}

/* Staff read-only notice */
.staff-notice {
    display: flex;
    align-items: center;
    gap: 10px;
    background: #f0f9ff;
    border: 1px solid #bae6fd;
    border-radius: 12px;
    padding: 10px 16px;
    margin-bottom: 18px;
    font-size: .8rem;
    color: #0369a1;
}
.staff-notice i { flex-shrink: 0; color: #0284c7; }
.staff-notice strong { color: #0c4a6e; }

/* Filter card */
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
    border-color: #6366f1;
    box-shadow: 0 0 0 3px rgba(99,102,241,.12);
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

/* A-Z letter bar */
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
    background: #6366f1;
    color: #fff;
    border-color: #6366f1;
    transform: translateY(-1px);
    box-shadow: 0 3px 8px rgba(99,102,241,.3);
    text-decoration: none;
}
.az-btn.active {
    background: #6366f1;
    color: #fff;
    border-color: #4f46e5;
    box-shadow: 0 3px 10px rgba(99,102,241,.35);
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
    background: #eff6ff;
    border: 1.5px solid #bfdbfe;
    border-radius: 20px;
    padding: 3px 10px;
    font-size: .72rem;
    font-weight: 700;
    color: #1d4ed8;
    white-space: nowrap;
    margin-left: auto;
    flex-shrink: 0;
}

/* Table card */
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
    background: #fff;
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
.table-card-title i { color: #6366f1; }
.count-badge {
    background: #f0f4ff;
    color: #6366f1;
    border-radius: 20px;
    font-size: .68rem;
    font-weight: 700;
    padding: 2px 9px;
}

/* Table */
.rm-table {
    width: 100%;
    border-collapse: collapse;
    font-size: .8rem;
}
.rm-table thead th {
    font-size: .68rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .07em;
    color: #94a3b8;
    background: #f8fafc;
    padding: 11px 14px;
    border-bottom: 1px solid #f1f5f9;
    white-space: nowrap;
}
.rm-table tbody td {
    padding: 12px 14px;
    border-bottom: 1px solid #f8fafc;
    vertical-align: middle;
    color: #374151;
}
.rm-table tbody tr:last-child td { border-bottom: none; }
.rm-table tbody tr:hover td { background: #fafbff; }

.rec-code {
    font-weight: 700;
    color: #6366f1;
    font-size: .82rem;
    font-family: 'Courier New', monospace;
}
.dec-name { font-weight: 600; color: #1e293b; }
.loc-code {
    font-size: .72rem;
    font-weight: 600;
    color: #6366f1;
    background: #f0f4ff;
    border-radius: 6px;
    padding: 2px 7px;
    font-family: 'Courier New', monospace;
}
.grave-pill {
    font-size: .65rem;
    font-weight: 700;
    padding: 2px 8px;
    border-radius: 20px;
    background: #e0f2fe;
    color: #0369a1;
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

/* Top action buttons */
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

.btn-teal {
    background: linear-gradient(135deg, #134e4a, #0d9488);
    color: #fff;
    border: none;
    font-weight: 600;
    font-size: .8rem;
    padding: 8px 16px;
    border-radius: 9px;
    transition: opacity .15s, transform .15s;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    gap: 5px;
    box-shadow: 0 2px 8px rgba(13,148,136,.3);
}
.btn-teal:hover { opacity: .9; color: #fff; transform: translateY(-1px); text-decoration: none; }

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

/* Pagination */
.pagination-wrap {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 14px 20px;
    border-top: 1px solid #f1f5f9;
    flex-wrap: wrap;
    gap: 10px;
    background: #fafbfc;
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
.pag-list .pag-item a:hover { background: #f0f4ff; border-color: #c7d2fe; color: #6366f1; }
.pag-list .pag-item.active span { background: #6366f1; border-color: #6366f1; color: #fff; }
.pag-list .pag-item.disabled span { color: #cbd5e1; cursor: not-allowed; }

/* Flash alert */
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

/* Empty state */
.empty-state { text-align: center; padding: 60px 20px; }
.empty-state i { font-size: 2.5rem; color: #cbd5e1; margin-bottom: 12px; }
.empty-state h6 { color: #374151; font-weight: 700; margin-bottom: 4px; }
.empty-state p { color: #94a3b8; font-size: .82rem; margin: 0; }

.rm-table td, .rm-table th { color: #374151; }

/* ── Action buttons (staff: view details + view transactions only) ── */
.ap-act { display: flex; gap: 4px; }
.aab {
    width: 30px; height: 30px; border-radius: 8px;
    display: flex; align-items: center; justify-content: center;
    font-size: .78rem; text-decoration: none; border: none; cursor: pointer;
    transition: all .15s;
}
.aab:hover { transform: scale(1.08); box-shadow: 0 3px 10px rgba(0,0,0,.15); }
.aab-info    { background: #fef3c7; color: #92400e; }
.aab-txn     { background: #f5f3ff; color: #6d28d9; }

/* Staff role badge */
.staff-role-badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    background: #f0f9ff;
    border: 1.5px solid #bae6fd;
    border-radius: 20px;
    padding: 5px 13px;
    font-size: .75rem;
    font-weight: 700;
    color: #0369a1;
}

/* Success flash for newly added record */
.new-record-highlight td {
    background: #f0fdf4 !important;
    animation: fadeHighlight 3s ease forwards;
}
@keyframes fadeHighlight {
    0%   { background: #bbf7d0 !important; }
    100% { background: transparent !important; }
}
</style>

<div class="container-fluid px-0">

<?php if ($flash = getFlashMessage()): ?>
<div class="flash-alert flash-<?php echo $flash['type']; ?>">
    <i class="bi bi-<?php echo $flash['type'] === 'success' ? 'check-circle-fill' : 'exclamation-triangle-fill'; ?>"></i>
    <?php echo htmlspecialchars($flash['message']); ?>
</div>
<?php endif; ?>

<?php if (!empty($_GET['success']) && !empty($_GET['new_record_id'])): ?>
<div class="flash-alert flash-success">
    <i class="bi bi-check-circle-fill"></i>
    <span>
        <strong>Record created successfully!</strong>
        It is now visible in the records table and staff payments history.
    </span>
</div>
<?php endif; ?>

<!-- Page Banner -->
<div class="page-banner">
    <div>
        <h1 class="page-banner-title">
            <i class="bi bi-table me-2" style="color:#6366f1;font-size:1.2rem;"></i>Cemetery Records
        </h1>
        <p class="page-banner-sub">Active cemetery records — view, search, and add</p>
    </div>
    <div class="d-flex gap-2 flex-wrap align-items-center">
        <span class="staff-role-badge">
            <i class="bi bi-person-badge-fill"></i> Staff View
        </span>
        
        <!-- ── ADD RECORD BUTTON ── -->
       
    </div>
</div>

<!-- Staff Notice (updated: staff CAN add records) -->
<div class="staff-notice">
    <i class="bi bi-info-circle-fill"></i>
    <span>
        <strong>Staff access:</strong>
        You can view, search, and add new records. To edit, archive, or restore records, contact an administrator.
    </span>
</div>

<!-- Search / Status Filter -->
<div class="filter-card">
    <form method="GET" class="d-flex gap-3 flex-wrap align-items-end">
        <!-- Preserve active letter when filtering by search/status -->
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
            <label class="form-label">Status</label>
            <select class="form-select" name="status">
                <option value="">All Statuses</option>
                <option value="Active"       <?php echo $statusFilter==='Active'      ?'selected':''; ?>>🟢 Active</option>
                <option value="Due"          <?php echo $statusFilter==='Due'         ?'selected':''; ?>>🟡 Due</option>
                <option value="Delinquent"   <?php echo $statusFilter==='Delinquent'  ?'selected':''; ?>>🔴 Delinquent</option>
                <option value="For Pull-Out" <?php echo $statusFilter==='For Pull-Out'?'selected':''; ?>>⚫ For Pull-Out</option>
                <option value="PAID"         <?php echo $statusFilter==='PAID'        ?'selected':''; ?>>💙 Paid</option>
                <option value="PARTIAL"      <?php echo $statusFilter==='PARTIAL'     ?'selected':''; ?>>💵 Partial</option>
                <option value="UNPAID"       <?php echo $statusFilter==='UNPAID'      ?'selected':''; ?>>❌ Unpaid</option>
            </select>
        </div>
        <div class="d-flex gap-2">
            <button type="submit" class="btn-indigo" style="padding:8px 20px;">
                <i class="bi bi-funnel-fill"></i> Filter
            </button>
            <?php if (!empty($search) || !empty($statusFilter) || !empty($letterFilter)): ?>
            <a href="
            records.php" class="btn-outline-light-border" style="padding:8px 14px;">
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
    $allUrl = 'records.php' . (!empty($azBase) ? '?' . http_build_query($azBase) : '');
    ?>

    <a href="<?= htmlspecialchars($allUrl) ?>"
       class="az-btn az-all <?= empty($letterFilter) ? 'active' : '' ?>"
       title="Show all records">All</a>

    <?php foreach (range('A', 'Z') as $letter):
        $lParams  = array_merge($azBase, ['letter' => $letter]);
        $lUrl     = 'records.php?' . http_build_query($lParams);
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
<div class="modal fade" id="recordDetailModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius:16px;border:none;box-shadow:0 20px 60px rgba(0,0,0,.2);">
            <div class="modal-header" style="background:linear-gradient(135deg,#4f46e5,#6366f1);border:none;border-radius:16px 16px 0 0;padding:18px 22px;">
                <h6 class="modal-title" style="color:#fff;font-weight:700;display:flex;align-items:center;gap:8px;margin:0;">
                    <i class="bi bi-person-vcard"></i> Record Details
                </h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="recordDetailBody" style="padding:20px 22px;"></div>
            <div class="modal-footer" style="border-top:1px solid #f1f5f9;padding:14px 22px;gap:8px;">
                <a href="#" id="recordDetailTxn"
                   class="btn btn-primary btn-sm" style="border-radius:8px;font-weight:700;font-size:.8rem;background:#7c3aed;border-color:#7c3aed;">
                    <i class="bi bi-receipt me-1"></i>View Transactions
                </a>
                <button class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"
                        style="border-radius:8px;font-size:.8rem;">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
function showRecordDetail(r) {
    const fmt   = v => '₱' + parseFloat(v||0).toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
    const dash  = v => v || '—';
    const fmtDt = v => v ? new Date(v).toLocaleDateString('en-PH',{year:'numeric',month:'short',day:'numeric'}) : '—';

    const totalDue  = parseFloat(r.niche_due||0) + parseFloat(r.maintenance_due||0) + parseFloat(r.exhume_due||0);
    const totalBal  = Math.max(0, totalDue - parseFloat(r.total_paid||0));
    const balColor  = totalBal > 0 ? 'color:#dc2626;' : 'color:#059669;';

    const pulloutRow = r.is_pullout
        ? `<tr><td colspan="2" style="background:#1a0000;border-radius:6px;padding:6px 10px;">
               <span style="color:#fca5a5;font-weight:700;font-size:.75rem;">⚫ FOR PULL-OUT — 5+ years with outstanding balance</span>
           </td></tr>`
        : '';

    document.getElementById('recordDetailBody').innerHTML = `
        <table class="table table-sm mb-0" style="font-size:.82rem;">
            ${pulloutRow}
            <tr><td class="text-muted fw-bold" style="width:42%">Record Code</td>
                <td><code style="color:#6366f1;font-weight:700;">${dash(r.record_code)}</code></td></tr>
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
            <tr><td class="text-muted fw-bold">Status</td>
                <td><span style="font-size:.72rem;font-weight:700;padding:2px 9px;border-radius:20px;background:#f1f5f9;color:#374151;">${dash(r.status_label)}</span></td></tr>
            <tr><td colspan="2" style="background:#f8fafc;padding:6px 12px;">
                <span style="font-size:.67rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#94a3b8;">Financials</span>
            </td></tr>
            <tr><td class="text-muted fw-bold">Niche Due</td><td>${fmt(r.niche_due)}</td></tr>
            <tr><td class="text-muted fw-bold">Maintenance Due</td><td>${fmt(r.maintenance_due)}</td></tr>
            <tr><td class="text-muted fw-bold">Exhume Due</td><td>${fmt(r.exhume_due)}</td></tr>
            <tr><td class="text-muted fw-bold">Total Paid</td>
                <td style="color:#059669;font-weight:700;">${fmt(r.total_paid)}</td></tr>
            <tr><td class="text-muted fw-bold">Total Balance</td>
                <td style="font-weight:900;font-size:.9rem;${balColor}">${fmt(totalBal)}</td></tr>
        </table>`;

    document.getElementById('recordDetailTxn').href = 'all_records.php?record_id=' + r.id;

    new bootstrap.Modal(document.getElementById('recordDetailModal')).show();
}

// Highlight newly created record row
document.addEventListener('DOMContentLoaded', function () {
    const params = new URLSearchParams(window.location.search);
    const newId  = params.get('new_record_id');
    if (newId) {
        const row = document.querySelector('tr[data-record-id="' + newId + '"]');
        if (row) {
            row.classList.add('new-record-highlight');
            row.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    }
});
</script>

<!-- Table Card -->
<div class="table-card">
    <div class="table-card-header">
        <h6 class="table-card-title">
            <i class="bi bi-table"></i>
            Active Cemetery Records
            <span class="count-badge"><?php echo number_format($totalRecords); ?> total</span>
            <?php if (!empty($letterFilter)): ?>
            <span class="count-badge" style="background:#eff6ff;color:#1d4ed8;">Letter <?= htmlspecialchars($letterFilter) ?></span>
            <?php endif; ?>
            <?php if (!empty($search)): ?>
            <span class="count-badge" style="background:#f5f3ff;color:#6d28d9;">Search: "<?= htmlspecialchars($search) ?>"</span>
            <?php endif; ?>
            <?php if ($totalPages > 1): ?>
            <span class="count-badge" style="background:#f1f5f9;color:#64748b;">Page <?php echo $page; ?>/<?php echo $totalPages; ?></span>
            <?php endif; ?>
        </h6>
        <div class="d-flex gap-2 flex-wrap">
            <a href="all_records.php" class="btn-outline-light-border" style="font-size:.76rem;padding:6px 12px;">
                <i class="bi bi-list-ul"></i> All Transactions
            </a>
            <a href="
            add_record.php" class="btn-teal" style="font-size:.76rem;padding:6px 12px;">
                <i class="bi bi-plus-circle-fill"></i> Add Record
            </a>
        </div>
    </div>

    <div class="table-responsive" style="overflow-x:auto;">
        <table class="rm-table">
            <thead>
                <tr>
                    <th style="padding-left:20px;">Control #</th>
                    <th>Deceased Name</th>
                    <th>Address</th>
                    <th>Date of Death</th>
                    <th>Grave Type</th>
                    <th>Location</th>
                    <th>Particulars</th>
                    <th>Status</th>
                    <th style="width:70px;padding-right:20px;text-align:right;">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($records)): ?>
                    <?php
                    $newRecordId = (int)($_GET['new_record_id'] ?? 0);
                    foreach ($records as $r):
                    ?>
                    <tr data-record-id="<?= $r['id'] ?>"
                        <?= ($newRecordId && (int)$r['id'] === $newRecordId) ? 'class="new-record-highlight"' : '' ?>>

                        <!-- Control # -->
                        <td style="padding-left:20px;">
                            <span class="rec-code"><?php echo htmlspecialchars($r['record_code']); ?></span>
                        </td>

                        <!-- Deceased Name -->
                        <td>
                            <span class="dec-name"><?php echo htmlspecialchars($r['deceased_name']); ?></span>
                        </td>

                        <!-- Address -->
                        <td style="max-width:180px;">
                            <span style="font-size:.77rem;color:#64748b;">
                                <?php echo htmlspecialchars(mb_strimwidth($r['address'] ?? '', 0, 48, '…')); ?>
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
                        <td><span class="grave-pill"><?php echo htmlspecialchars($r['grave_type']); ?></span></td>

                        <!-- Location -->
                        <td><span class="loc-code"><?php echo htmlspecialchars($r['location']); ?></span></td>

                        <!-- Particulars -->
                        <td>
                            <span style="font-size:.77rem;color:#374151;"><?php echo htmlspecialchars($r['particulars']); ?></span>
                        </td>

                        <!-- Status -->
                        <td>
                            <span class="status-pill <?php echo $r['pill_class']; ?>">
                                <span class="status-dot" style="background:<?php echo $r['dot_color']; ?>;"></span>
                                <?php echo htmlspecialchars($r['status_label']); ?>
                            </span>

                            <?php if ($r['is_pullout'] ?? false): ?>
                            <br>
                            <span class="status-pill" style="background:#1e293b;color:#fca5a5;margin-top:3px;font-size:.62rem;border:1px solid #7f1d1d;">
                                ⚫ FOR PULL-OUT
                            </span>
                            <?php elseif (strtoupper($r['status'] ?? '') === 'FOR_PULLOUT'): ?>
                            <br>
                            <span class="status-pill" style="background:#1e293b;color:#fca5a5;margin-top:3px;font-size:.62rem;border:1px solid #7f1d1d;">
                                ⚫ FOR PULL-OUT
                            </span>
                            <?php endif; ?>
                        </td>

                        <!-- Actions (Staff: View Details + View Transactions only) -->
                        <td style="padding-right:20px;text-align:right;">
                            <div class="ap-act" style="justify-content:flex-end;">

                                <!-- 1. View Details modal -->
                                <button class="aab aab-info" title="View Details"
                                    onclick='showRecordDetail(<?= htmlspecialchars(json_encode([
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
                                        "is_pullout"      => (bool)($r["is_pullout"] ?? false),
                                        "niche_due"       => floatval($r["niche_due"] ?? 0),
                                        "maintenance_due" => floatval($r["maintenance_due"] ?? 0),
                                        "exhume_due"      => floatval($r["exhume_due"] ?? 0),
                                        "total_paid"      => floatval($r["total_paid"] ?? 0),
                                    ])) ?>)'>
                                    <i class="bi bi-info-circle"></i>
                                </button>

                                <!-- 2. View Transactions (read-only) -->
                                <a href="all_records.php?record_id=<?= $r['id'] ?>"
                                   class="aab aab-txn" title="View Transactions">
                                    <i class="bi bi-receipt"></i>
                                </a>

                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                <tr>
                    <td colspan="9">
                        <div class="empty-state">
                            <i class="bi bi-inbox d-block"></i>
                            <h6>No records found</h6>
                            <p>
                                <?php if (!empty($search)): ?>
                                No deceased records matching "<strong><?= htmlspecialchars($search) ?></strong>"
                                <?php elseif (!empty($letterFilter)): ?>
                                No records with names starting with "<strong><?= htmlspecialchars($letterFilter) ?></strong>"
                                <?php else: ?>
                                Try adjusting your search or filter criteria
                                <?php endif; ?>
                            </p>
                            <div class="d-flex gap-2 justify-content-center mt-3 flex-wrap">
                                <a href="records.php" class="btn-indigo" style="font-size:.78rem;padding:7px 16px;display:inline-flex;">
                                    <i class="bi bi-x-circle me-1"></i> Clear All Filters
                                </a>
                                <a href="add_record.php" class="btn-teal" style="font-size:.78rem;padding:7px 16px;display:inline-flex;">
                                    <i class="bi bi-plus-circle-fill me-1"></i> Add First Record
                                </a>
                            </div>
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
            Showing <strong><?php echo min(($offset + 1), $totalRecords); ?>–<?php echo min($offset + $limit, $totalRecords); ?></strong>
            of <strong><?php echo number_format($totalRecords); ?></strong> active records
            <?php if (!empty($letterFilter)): ?>
            &nbsp;·&nbsp; <span style="font-weight:700;color:#2563eb;">Letter <?= htmlspecialchars($letterFilter) ?></span>
            <?php endif; ?>
        </span>
        <ul class="pag-list">
            <?php if ($page > 1): ?>
            <li class="pag-item">
                <a href="<?= htmlspecialchars(buildUrl($page - 1, $search, $statusFilter, $letterFilter)) ?>">
                    <i class="bi bi-chevron-left" style="font-size:.65rem;"></i>
                </a>
            </li>
            <?php endif; ?>

            <?php
            $startPage = max(1, $page - 2);
            $endPage   = min($totalPages, $page + 2);
            for ($i = $startPage; $i <= $endPage; $i++): ?>
            <li class="pag-item <?php echo $i === $page ? 'active' : ''; ?>">
                <?php if ($i === $page): ?>
                    <span><?php echo $i; ?></span>
                <?php else: ?>
                    <a href="<?= htmlspecialchars(buildUrl($i, $search, $statusFilter, $letterFilter)) ?>"><?php echo $i; ?></a>
                <?php endif; ?>
            </li>
            <?php endfor; ?>

            <?php if ($page < $totalPages): ?>
            <li class="pag-item">
                <a href="<?= htmlspecialchars(buildUrl($page + 1, $search, $statusFilter, $letterFilter)) ?>">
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