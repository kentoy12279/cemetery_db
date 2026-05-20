
<?php
/**
 * Admin - All Records
 * Cemetery Records & Payment Management System
 *
 * FEATURES:
 *  - All cemetery records displayed in a sortable, filterable table
 *  - Highlights newly added record via ?new_record_id=X
 *  - Links to add_payment, view_record, edit_record
 *  - Status color-coded per LGU rules (ACTIVE/DUE/DELINQUENT/FOR_PULLOUT/PAID)
 *  - CSV Export
 *  - Real-time search filter
 *  - Payment status auto-detection: DUE (≤7d), DELINQUENT (overdue+25% penalty), PULL-OUT (5+ years)
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'All Cemetery Records';
global $db;

// Flash messages
$newRecordId = (int)($_GET['new_record_id'] ?? 0);
$showSuccess = isset($_GET['success']) && $_GET['success'] == '1';

// ── FILTERS ──────────────────────────────────────────────────────────────────
$filters = [
    'search'     => sanitize($_GET['search']     ?? ''),
    'status'     => sanitize($_GET['status']      ?? ''),
    'grave_type' => sanitize($_GET['grave_type']  ?? ''),
    'block'      => sanitize($_GET['block']       ?? ''),
    'date_start' => sanitize($_GET['date_start']  ?? ''),
    'date_end'   => sanitize($_GET['date_end']    ?? ''),
];

// ── BUILD QUERY ───────────────────────────────────────────────────────────────
$where    = "WHERE 1=1";
$bindings = [];

if (!empty($filters['search'])) {
    $where .= " AND (
        cr.record_code    LIKE :search  OR
        cr.deceased_name  LIKE :search2 OR
        cr.payer_name     LIKE :search3 OR
        cr.block          LIKE :search4 OR
        cr.lot            LIKE :search5 OR
        cr.address        LIKE :search6
    )";
    $s = '%' . $filters['search'] . '%';
    $bindings[':search']  = $s;
    $bindings[':search2'] = $s;
    $bindings[':search3'] = $s;
    $bindings[':search4'] = $s;
    $bindings[':search5'] = $s;
    $bindings[':search6'] = $s;
}
if (!empty($filters['status'])) {
    $where .= " AND cr.status = :status";
    $bindings[':status'] = $filters['status'];
}
if (!empty($filters['grave_type'])) {
    $where .= " AND cr.grave_type = :grave_type";
    $bindings[':grave_type'] = $filters['grave_type'];
}
if (!empty($filters['block'])) {
    $where .= " AND cr.block = :block";
    $bindings[':block'] = $filters['block'];
}
if (!empty($filters['date_start'])) {
    $where .= " AND DATE(cr.created_at) >= :date_start";
    $bindings[':date_start'] = $filters['date_start'];
}
if (!empty($filters['date_end'])) {
    $where .= " AND DATE(cr.created_at) <= :date_end";
    $bindings[':date_end'] = $filters['date_end'];
}

// ── MAIN QUERY ────────────────────────────────────────────────────────────────
$sql = "
    SELECT
        cr.id, cr.record_code, cr.deceased_name, cr.address,
        cr.date_of_death, cr.burial_date, cr.grave_type,
        cr.block, cr.lot, cr.layer, cr.payer_name, cr.payer_contact, cr.email,
        cr.total_due, cr.maintenance_due, cr.exhume_due,
        cr.status, cr.is_locked, cr.last_payment_date, cr.created_at,
        COALESCE(ps.niche_paid, 0)       AS niche_paid,
        COALESCE(ps.maintenance_paid, 0) AS maintenance_paid,
        COALESCE(ps.exhume_paid, 0)      AS exhume_paid,
        COALESCE(p_latest.or_number, '')  AS latest_or,
        COALESCE(p_latest.date_paid, '')  AS latest_payment_date,
        COALESCE(pnd.pending_count, 0)   AS pending_count,
        COALESCE(due_p.days_until_due, NULL) AS nearest_due_days
    FROM cemetery_records cr
    LEFT JOIN (
        SELECT record_id,
            COALESCE(SUM(CASE WHEN particulars = 'New Niche'       THEN amount ELSE 0 END), 0) AS niche_paid,
            COALESCE(SUM(CASE WHEN particulars = 'Maintenance Fee' THEN amount ELSE 0 END), 0) AS maintenance_paid,
            COALESCE(SUM(CASE WHEN particulars = 'Exhume'          THEN amount ELSE 0 END), 0) AS exhume_paid
        FROM payments WHERE status = 'confirmed' GROUP BY record_id
    ) ps ON ps.record_id = cr.id
    LEFT JOIN (
        SELECT p1.record_id, p1.or_number, p1.date_paid
        FROM payments p1
        INNER JOIN (
            SELECT record_id, MAX(id) AS max_id FROM payments WHERE status = 'confirmed' GROUP BY record_id
        ) p2 ON p1.id = p2.max_id
    ) p_latest ON p_latest.record_id = cr.id
    LEFT JOIN (
        SELECT record_id, COUNT(*) AS pending_count FROM payments WHERE status = 'pending' GROUP BY record_id
    ) pnd ON pnd.record_id = cr.id
    LEFT JOIN (
        SELECT record_id, MIN(DATEDIFF(due_date, CURDATE())) AS days_until_due
        FROM payments WHERE status IN ('confirmed','partial','pending') AND due_date IS NOT NULL
        GROUP BY record_id
    ) due_p ON due_p.record_id = cr.id
    {$where}
    ORDER BY cr.created_at DESC
";

$db->query($sql);
foreach ($bindings as $k => $v) $db->bind($k, $v);
$records = $db->resultSet() ?: [];

// Compute derived fields
foreach ($records as &$r) {
    $nd = floatval($r['total_due']       ?? 0);
    $md = floatval($r['maintenance_due'] ?? 0);
    $ed = floatval($r['exhume_due']      ?? 0);
    $np = floatval($r['niche_paid']      ?? 0);
    $mp = floatval($r['maintenance_paid']?? 0);
    $ep = floatval($r['exhume_paid']     ?? 0);

    $r['niche_balance']       = max(0, $nd - $np);
    $r['maintenance_balance'] = max(0, $md - $mp);
    $r['exhume_balance']      = max(0, $ed - $ep);
    $r['total_balance']       = $r['niche_balance'] + $r['maintenance_balance'] + $r['exhume_balance'];

    // Lease expiry (5 years from burial)
    $r['lease_expiry'] = null;
    if (!empty($r['burial_date'])) {
        $r['lease_expiry'] = date('Y-m-d', strtotime($r['burial_date'] . ' +5 years'));
    }

    // Payment status badge per LGU rules
    $daysUntil = $r['nearest_due_days'] !== null ? (int)$r['nearest_due_days'] : null;
    $r['payment_alert'] = null;
    if ($daysUntil !== null) {
        if ($daysUntil < 0) {
            $r['payment_alert'] = ['type'=>'overdue', 'label'=>'🔴 Overdue ' . abs($daysUntil) . 'd', 'penalty'=>true];
        } elseif ($daysUntil <= 7) {
            $r['payment_alert'] = ['type'=>'due', 'label'=>'🟡 Due in ' . $daysUntil . 'd'];
        }
    }

    // Pull-out check (5+ years no payment)
 // Pull-out: 5+ years since last confirmed payment (or burial if no payments)
// ── PULL-OUT DETECTION — LGU Two-Period Policy ──
$r['is_pullout'] = false;

if (strtoupper($r['status'] ?? '') !== 'PAID') {

    // Get latest confirmed NEW NICHE payment
    $db->query("
        SELECT MAX(date_paid) AS last_niche_date
        FROM payments
        WHERE record_id = :rid
          AND particulars = 'New Niche'
          AND status = 'confirmed'
    ");

    $db->bind(':rid', $r['id']);

    $nicheRow = $db->single();

    $lastNicheDate = $nicheRow['last_niche_date'] ?? null;

    $hasNichePayment = !empty($lastNicheDate);

    if ($hasNichePayment) {

        // 3 years after last New Niche payment
        $yearsElapsed = (time() - strtotime($lastNicheDate)) / (365.25 * 86400);

        if ($yearsElapsed >= 3) {
            $r['is_pullout'] = true;
        }

    } elseif (!empty($r['burial_date'])) {

        // 5 years from burial if NO New Niche payment
        $yearsElapsed = (time() - strtotime($r['burial_date'])) / (365.25 * 86400);

        if ($yearsElapsed >= 5) {
            $r['is_pullout'] = true;
        }
    }
}

    // Overdue maintenance years
    $r['overdue_maint_years'] = 0;
    $r['exhum_notice']        = false;
    if ($r['lease_expiry'] && $r['lease_expiry'] < date('Y-m-d')) {
        $expiryYear  = (int)date('Y', strtotime($r['lease_expiry']));
        $currentYear = (int)date('Y');
        $db->query("SELECT DISTINCT coverage_year FROM payments WHERE record_id = :id AND particulars = 'Maintenance Fee' AND status = 'confirmed'");
        $db->bind(':id', $r['id']);
        $paidYears = array_column($db->resultSet() ?: [], 'coverage_year');
        $overdue = 0;
        for ($y = $expiryYear; $y < $currentYear; $y++) {
            if (!in_array($y, $paidYears)) $overdue++;
        }
        $r['overdue_maint_years'] = $overdue;
        if ($overdue >= 3) $r['exhum_notice'] = true;
    }
}
unset($r);

$totalRecords = count($records);

// Get distinct blocks for filter dropdown
$db->query("SELECT DISTINCT block FROM cemetery_records WHERE block IS NOT NULL AND block != '' ORDER BY block");
$allBlocks = array_column($db->resultSet() ?: [], 'block');

// CSV Export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="cemetery_records_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['ID','Record Code','Deceased Name','Date of Death','Burial Date','Grave Type',
                   'Block','Lot','Layer','Payer Name','Payer Contact','Email',
                   'Total Due (Niche)','Niche Paid','Niche Balance',
                   'Maintenance Due','Maintenance Paid','Maintenance Balance',
                   'Status','Lease Expiry','Last Payment','Created At']);
    foreach ($records as $r) {
        fputcsv($out, [
            $r['id'], $r['record_code'], $r['deceased_name'],
            $r['date_of_death'], $r['burial_date'], $r['grave_type'],
            $r['block'], $r['lot'], $r['layer'],
            $r['payer_name'], $r['payer_contact'], $r['email'],
            $r['total_due'], $r['niche_paid'], $r['niche_balance'],
            $r['maintenance_due'], $r['maintenance_paid'], $r['maintenance_balance'],
            $r['status'], $r['lease_expiry'] ?? '',
            $r['latest_payment_date'], $r['created_at'],
        ]);
    }
    fclose($out);
    exit;
}

function statusColor($status) {
    return match(strtoupper($status)) {
        'ACTIVE'      => 'status-active',
        'DUE'         => 'status-due',
        'DELINQUENT'  => 'status-delinquent',
        'FOR_PULLOUT' => 'status-pullout',
        'PAID'        => 'status-paid',
        default       => 'status-active',
    };
}


function statusLabel($status) {
    return match(strtoupper($status)) {
        'ACTIVE'      => '🟢 Active',
        'DUE'         => '🟡 Due',
        'DELINQUENT'  => '🔴 Delinquent',
        'FOR_PULLOUT' => '⚫ Pull-Out',
        'PAID'        => '💙 Paid',
        default       => ucfirst(strtolower($status)),
    };
}
?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<style>
/* ── Page Header ─────────────────────────────────────────────────────────────── */
.ar-page-header {
    background: linear-gradient(135deg, #0f2d5c 0%, #1a56db 60%, #1e40af 90%);
    border-radius: 16px; padding: 1.4rem 2rem; color: #fff; margin-bottom: 1.5rem;
    box-shadow: 0 4px 20px rgba(26,86,219,.25); position: relative; overflow: hidden;
}
.ar-page-header::before {
    content:''; position:absolute; inset:0;
    background:url("data:image/svg+xml,%3Csvg width='60' height='60' viewBox='0 0 60 60' xmlns='http://www.w3.org/2000/svg'%3E%3Cg fill='%23ffffff' fill-opacity='0.04'%3E%3Cpath d='M36 34v-4h-2v4h-4v2h4v4h2v-4h4v-2h-4zm0-30V0h-2v4h-4v2h4v4h2V6h4V4h-4zM6 34v-4H4v4H0v2h4v4h2v-4h4v-2H6zM6 4V0H4v4H0v2h4v4h2V6h4V4H6z'/%3E%3C/g%3E%3C/svg%3E");
    pointer-events: none;
}
.ar-page-header h2 { color: #fff; margin: 0; font-size: 1.45rem; font-weight: 800; position: relative; }
.ar-page-header p  { color: rgba(255,255,255,.78); margin: 0; font-size: .84rem; position: relative; }

/* ── Stats pills ─────────────────────────────────────────────────────────────── */
.ar-stat-pill {
    background: rgba(255,255,255,.15);
    border: 1px solid rgba(255,255,255,.25);
    border-radius: 10px; padding: .45rem 1.1rem;
    text-align: center; min-width: 80px;
}
.ar-stat-pill .val { font-size: 1.25rem; font-weight: 900; line-height: 1; }
.ar-stat-pill .lbl { font-size: .68rem; opacity: .85; letter-spacing: .03em; }

/* ── Filter bar ───────────────────────────────────────────────────────────── */
.ar-filter-bar {
    background: #fff; border-radius: 12px;
    padding: 1.1rem 1.4rem; margin-bottom: 1.4rem;
    border: 1px solid #e2e8f0; box-shadow: 0 2px 8px rgba(0,0,0,.05);
}
.ar-filter-bar .form-label { font-size:.72rem; font-weight:700; text-transform:uppercase; letter-spacing:.04em; color:#374151; margin-bottom:4px; }
.ar-filter-bar .form-control,
.ar-filter-bar .form-select { font-size:.83rem; border-radius:8px; border:1.5px solid #e2e8f0; color:#111827 !important; }
.ar-filter-bar .form-control:focus,
.ar-filter-bar .form-select:focus { border-color:#1a56db; box-shadow:0 0 0 3px rgba(26,86,219,.12); }

/* ── Table ───────────────────────────────────────────────────────────────────── */
.ar-table th {
    font-weight: 700; background: #f0f4ff; white-space: normal;
    text-align: center; vertical-align: middle; line-height: 1.2;
    font-size: .7rem; text-transform: uppercase; letter-spacing: .05em;
    color: #1e3a8a; border-bottom: 2px solid #c7d7fd;
}
.ar-table td { vertical-align: middle; font-size: .81rem; color: #1e293b; }
.ar-table tbody tr:hover { background: #f5f8ff; }

/* Highlight new record */
.ar-table tbody tr.new-record-row { background: #fefce8 !important; animation: new-record-hl 5s ease-out forwards; }
@keyframes new-record-hl { 0%{background:#fde68a;box-shadow:inset 0 0 0 2px #f59e0b;} 100%{background:#fefce8;box-shadow:none;} }

/* ── Status badges ─────────────────────────────────────────────────────────── */
.status-badge { font-size:.67rem; font-weight:700; padding:.3em .8em; border-radius:12px; white-space:nowrap; }
.status-active     { background:#d1fae5; color:#065f46; }
.status-due        { background:#fef3c7; color:#92400e; }
.status-delinquent { background:#fee2e2; color:#991b1b; }
.status-pullout    { background:#1e1b4b; color:#a5b4fc; }
.status-paid       { background:#e0f2fe; color:#075985; }

/* ── Balance mini tags ──────────────────────────────────────────────────── */
.bal-tag { font-family:'Courier New',monospace; font-size:.73rem; font-weight:700; padding:2px 7px; border-radius:5px; white-space:nowrap; display:inline-block; }
.bal-niche { background:#dbeafe; color:#1e40af; }
.bal-maint { background:#fef3c7; color:#92400e; }
.bal-zero  { opacity:.5; }
.exhum-tag { background:#dc2626; color:#fff; border-radius:8px; padding:1px 7px; font-size:.68rem; font-weight:700; animation:blink-red 1.5s infinite; }
@keyframes blink-red { 0%,100%{opacity:1}50%{opacity:.6} }

/* ── Payment alert badges ────────────────────────────────────────────────── */
.pay-alert-overdue { background:#fee2e2; color:#991b1b; border:1px solid #fecaca; border-radius:6px; padding:2px 6px; font-size:.67rem; font-weight:700; }
.pay-alert-due     { background:#fef3c7; color:#92400e; border:1px solid #fde68a; border-radius:6px; padding:2px 6px; font-size:.67rem; font-weight:700; }
.pay-alert-pullout { background:#1e1b4b; color:#a5b4fc; border-radius:6px; padding:2px 6px; font-size:.67rem; font-weight:700; }

/* ── Action buttons ──────────────────────────────────────────────────────── */
.act-btn {
    display:inline-flex; align-items:center; justify-content:center;
    width:30px; height:30px; border-radius:7px;
    text-decoration:none; font-size:.82rem; border:none; cursor:pointer;
    transition:transform .15s, box-shadow .15s;
}
.act-btn:hover { transform:scale(1.12); box-shadow:0 3px 10px rgba(0,0,0,.15); }
.act-view  { background:#dbeafe; color:#1e40af; }
.act-pay   { background:#d1fae5; color:#065f46; }
.act-print { background:#f0fdf4; color:#166534; border:1px solid #86efac; }
.act-edit  { background:#fef3c7; color:#92400e; }

/* ── Grave type badge ──────────────────────────────────────────────────── */
.grave-badge { font-size:.65rem; font-weight:700; padding:2px 7px; border-radius:8px; }
.grave-floor { background:#f3f4f6; color:#374151; }
.grave-layer { background:#ede9fe; color:#5b21b6; }
.grave-niche { background:#cffafe; color:#164e63; }

/* ── Pending dot ────────────────────────────────────────────────────────── */
.pend-dot { display:inline-block; width:7px; height:7px; background:#f59e0b; border-radius:50%; animation:dot-blink 1.2s infinite; margin-right:3px; }
@keyframes dot-blink { 0%,100%{opacity:1}50%{opacity:.2} }

/* ── Footer totals bar ──────────────────────────────────────────────────── */
.ar-footer-bar {
    background:#f0f4ff; border-top:2px solid #c7d7fd;
    padding:10px 18px; font-size:.82rem; border-radius:0 0 14px 14px;
}

/* ── Table scroll ─────────────────────────────────────────────────────── */
.table-responsive { min-height:250px; }
.table-responsive::-webkit-scrollbar { height:5px; }
.table-responsive::-webkit-scrollbar-track { background:#f1f5f9; }
.table-responsive::-webkit-scrollbar-thumb { background:#94a3b8; border-radius:3px; }

/* Global text fixes */
.container-fluid, .card, .card *, table td, table th, .text-muted { color:#1e293b; }
.ar-page-header h2, .ar-page-header p, .ar-stat-pill { color:#fff !important; }
.status-pullout { color:#a5b4fc !important; }
.navbar, .navbar * { color:#000 !important; }

/* ── aab action buttons (matching all_payments style) ── */
.ap-act { display: flex; gap: 4px; }
.aab {
    width: 30px; height: 30px; border-radius: 7px;
    display: flex; align-items: center; justify-content: center;
    font-size: .82rem; text-decoration: none; border: none; cursor: pointer;
    transition: all .15s;
}
.aab:hover { transform: scale(1.1); }
.aab-print { background: #d1fae5; color: #065f46; }
.aab-info  { background: #fef3c7; color: #92400e; }
</style>

<div class="container-fluid px-4">

    <!-- Page Header -->
    <div class="ar-page-header d-flex justify-content-between align-items-center flex-wrap gap-3 mt-3">
        <div>
            <h2><i class="bi bi-folder2-open me-2"></i>All Cemetery Records</h2>
            <p>Complete registry of all interments — LGU Bayan ng Oton, Iloilo</p>
        </div>
        <div class="d-flex gap-2 flex-wrap align-items-center">
            <div class="ar-stat-pill">
                <div class="val"><?= number_format($totalRecords) ?></div>
                <div class="lbl">Records</div>
            </div>
            <?php
            $paidCount   = count(array_filter($records, fn($r) => strtoupper($r['status']) === 'PAID'));
            $activeCount = count(array_filter($records, fn($r) => strtoupper($r['status']) === 'ACTIVE'));
            $dueCount    = count(array_filter($records, fn($r) => in_array(strtoupper($r['status']), ['DUE','DELINQUENT','FOR_PULLOUT'])));
            $pullCount   = count(array_filter($records, fn($r) => $r['is_pullout']));
            ?>
            <div class="ar-stat-pill">
                <div class="val" style="color:#6ee7b7;"><?= $paidCount ?></div>
                <div class="lbl">Paid</div>
            </div>
            <div class="ar-stat-pill">
                <div class="val" style="color:#fcd34d;"><?= $activeCount ?></div>
                <div class="lbl">Active</div>
            </div>
            <div class="ar-stat-pill">
                <div class="val" style="color:#fca5a5;"><?= $dueCount ?></div>
                <div class="lbl">Overdue</div>
            </div>
            <?php if ($pullCount > 0): ?>
            <div class="ar-stat-pill" style="background:rgba(99,102,241,.25);border-color:rgba(165,180,252,.4);">
                <div class="val" style="color:#a5b4fc;"><?= $pullCount ?></div>
                <div class="lbl">Pull-Out</div>
            </div>
            <?php endif; ?>
            <a href="add_records.php" class="btn btn-warning btn-sm fw-bold shadow-sm">
                <i class="bi bi-plus-circle me-1"></i>Add Record
            </a>
            <a href="?export=csv&<?= http_build_query($filters) ?>" class="btn btn-light btn-sm fw-bold">
                <i class="bi bi-download me-1"></i>CSV
            </a>
        </div>
    </div>

    <!-- Success flash -->
    <?php if ($showSuccess): ?>
    <div class="alert alert-success alert-dismissible fade show shadow-sm" style="border-radius:10px;border-left:5px solid #059669;">
        <i class="bi bi-check-circle-fill me-2"></i>
        <strong>Record created successfully!</strong>
        <?php if ($newRecordId > 0): ?>The new record has been highlighted below.<?php endif; ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php endif; ?>
    

    <!-- Filter Form -->
    <form method="GET" class="ar-filter-bar">
        <div class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label">🔍 Search</label>
                <input type="search" class="form-control" name="search"
                    value="<?= htmlspecialchars($filters['search']) ?>"
                    placeholder="Name, record code, payer, block…">
            </div>
            <div class="col-md-2">
                <label class="form-label">Status</label>
                <select class="form-select" name="status">
                    <option value="" <?= $filters['status']===''?'selected':'' ?>>All Statuses</option>
                    <option value="ACTIVE"      <?= $filters['status']==='ACTIVE'?'selected':'' ?>>🟢 Active</option>
                    <option value="DUE"         <?= $filters['status']==='DUE'?'selected':'' ?>>🟡 Due</option>
                    <option value="DELINQUENT"  <?= $filters['status']==='DELINQUENT'?'selected':'' ?>>🔴 Delinquent</option>
                    <option value="FOR_PULLOUT" <?= $filters['status']==='FOR_PULLOUT'?'selected':'' ?>>⚫ For Pull-Out</option>
                    <option value="PAID"        <?= $filters['status']==='PAID'?'selected':'' ?>>💙 Paid</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Grave Type</label>
                <select class="form-select" name="grave_type">
                    <option value="">All Types</option>
                    <option value="Floor"  <?= $filters['grave_type']==='Floor'?'selected':'' ?>>Floor</option>
                    <option value="Layer"  <?= $filters['grave_type']==='Layer'?'selected':'' ?>>Layer</option>
                    <option value="Niche"  <?= $filters['grave_type']==='Niche'?'selected':'' ?>>Niche</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Block</label>
                <select class="form-select" name="block">
                    <option value="">All Blocks</option>
                    <?php foreach ($allBlocks as $blk): ?>
                    <option value="<?= htmlspecialchars($blk) ?>" <?= $filters['block']===$blk?'selected':'' ?>>
                        Block <?= htmlspecialchars($blk) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-auto d-flex gap-1">
                <button type="submit" class="btn btn-primary" style="background:#1a56db;border-color:#1a56db;">
                    <i class="bi bi-funnel"></i> Filter
                </button>
                <a href="all_records.php" class="btn btn-outline-secondary"><i class="bi bi-x"></i></a>
            </div>
        </div>
    </form>

    <!-- Table Card -->
    <div class="card shadow-sm border-0" style="border-radius:14px;">
        <div class="table-responsive">
            <table class="table table-hover mb-0 ar-table" id="recordsTable">
                <thead>
                    <tr>
                        <th style="width:40px;">#</th>
                        <th>Record<br>Code</th>
                        <th>Deceased<br>Name</th>
                        <th>Grave<br>Type</th>
                        <th>Location</th>
                        <th>Payer</th>
                        <th class="text-end">🏛 Niche<br>Balance</th>
                        <th class="text-end">🔧 Maint.<br>Balance</th>
                        <th>Status</th>
                        <th>Payment<br>Alert</th>
                        <th>Lease<br>Expiry</th>
                        <th>Last<br>Payment</th>
                        <th style="width:72px;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($records)): ?>
                        <?php foreach ($records as $i => $r): ?>
                        <tr class="<?= $r['id'] === $newRecordId ? 'new-record-row' : '' ?>"
                            id="record-row-<?= $r['id'] ?>">

                            <td class="text-muted" style="font-size:.72rem;"><?= $i + 1 ?></td>

                            <!-- Record Code -->
                            <td>
                                <a href="view_record.php?id=<?= $r['id'] ?>&from=all_records.php"
                                   class="fw-bold text-primary text-decoration-none" style="font-size:.82rem;">
                                    <?= htmlspecialchars($r['record_code']) ?>
                                </a>
                                <?php if ($r['is_locked']): ?>
                                <i class="bi bi-lock-fill text-success ms-1" style="font-size:.75rem;" title="Locked"></i>
                                <?php endif; ?>
                                <?php if ($r['exhum_notice']): ?>
                                <br><span class="exhum-tag">⚰ Exhum. Notice</span>
                                <?php endif; ?>
                                <?php if ($r['id'] === $newRecordId): ?>
                                <br><span class="badge bg-warning text-dark" style="font-size:.65rem;">✨ NEW</span>
                                <?php endif; ?>
                            </td>

                            <!-- Deceased -->
                            <td>
                                <div class="fw-semibold" style="font-size:.83rem;"><?= htmlspecialchars($r['deceased_name']) ?></div>
                                <?php if (!empty($r['date_of_death'])): ?>
                                <div class="text-muted" style="font-size:.69rem;">Died: <?= date('M j, Y', strtotime($r['date_of_death'])) ?></div>
                                <?php endif; ?>
                                <?php if (!empty($r['burial_date'])): ?>
                                <div class="text-muted" style="font-size:.67rem;">Buried: <?= date('M j, Y', strtotime($r['burial_date'])) ?></div>
                                <?php endif; ?>
                            </td>

                            <!-- Grave Type -->
                            <td>
                                <?php $gt = $r['grave_type'] ?? ''; ?>
                                <span class="grave-badge grave-<?= strtolower($gt) ?>">
                                    <?= htmlspecialchars($gt ?: '—') ?>
                                </span>
                            </td>

                            <!-- Location -->
                            <td>
                                <?php
                                $parts = [];
                                if (!empty($r['block'])) $parts[] = 'Blk ' . $r['block'];
                                if (!empty($r['lot']))   $parts[] = 'Lot ' . $r['lot'];
                                if (!empty($r['layer'])) $parts[] = 'Lyr ' . $r['layer'];
                                echo implode(' · ', $parts) ?: '—';
                                ?>
                            </td>

                            <!-- Payer -->
                            <td>
                                <div class="fw-semibold" style="font-size:.8rem;"><?= htmlspecialchars($r['payer_name'] ?? '—') ?></div>
                                <?php if (!empty($r['payer_contact'])): ?>
                                <div class="text-muted" style="font-size:.69rem;"><?= htmlspecialchars($r['payer_contact']) ?></div>
                                <?php endif; ?>
                            </td>

                            <!-- Niche Balance -->
                            <td class="text-end">
                                <?php $nb = floatval($r['niche_balance'] ?? 0); $nd = floatval($r['total_due'] ?? 0); ?>
                                <?php if ($nd > 0): ?>
                                    <?php if ($nb <= 0): ?>
                                    <span class="bal-tag bal-niche bal-zero"><i class="bi bi-lock-fill"></i> Paid</span>
                                    <?php else: ?>
                                    <span class="bal-tag bal-niche">₱<?= number_format($nb, 2) ?></span>
                                    <?php endif; ?>
                                    <div class="text-muted" style="font-size:.67rem;">Paid: ₱<?= number_format(floatval($r['niche_paid']), 2) ?></div>
                                <?php else: ?><span class="text-muted small">—</span><?php endif; ?>
                            </td>

                            <!-- Maintenance Balance -->
                            <td class="text-end">
                                <?php $mb = floatval($r['maintenance_balance'] ?? 0); $md = floatval($r['maintenance_due'] ?? 0); ?>
                                <?php if ($md > 0 || $r['overdue_maint_years'] > 0): ?>
                                    <?php if ($mb <= 0 && $md > 0): ?>
                                    <span class="bal-tag bal-maint bal-zero">✓ Paid</span>
                                    <?php else: ?>
                                    <span class="bal-tag bal-maint">₱<?= number_format($mb, 2) ?></span>
                                    <?php endif; ?>
                                    <?php if ($r['overdue_maint_years'] > 0): ?>
                                    <div><span class="text-danger" style="font-size:.67rem;">⚠ <?= $r['overdue_maint_years'] ?> yr<?= $r['overdue_maint_years'] > 1 ? 's' : '' ?> overdue</span></div>
                                    <?php endif; ?>
                                <?php else: ?><span class="text-muted small">—</span><?php endif; ?>
                            </td>

                            <!-- Status -->
                           <!-- Status -->
<!-- Status -->
<td>
    <?php 
    $mon = computeMonitoringStatus($r);
    $showPullout = ($r['is_pullout'] ?? false) || ($mon['monitoring_status'] === 'pullout');
    ?>
    <span class="status-badge <?= $showPullout ? 'status-pullout' : statusColor($r['status']) ?>">
        <?= $showPullout ? '⚫ Pull-Out' : statusLabel($r['status']) ?>
    </span>
    <?php if ($showPullout): ?>
    <br>
    <span class="pay-alert-pullout" style="animation:blink-red 1.5s infinite;display:inline-block;margin-top:3px;">
        ⚫ FOR PULL-OUT
    </span>
    <br><small style="font-size:.63rem;color:#a5b4fc;font-weight:700;">5+ years unpaid</small>
    <?php elseif ($mon['monitoring_status'] === 'overdue'): ?>
    <br>
    <div title="<?= htmlspecialchars($mon['monitoring_notify_msg']) ?>" style="cursor:help;">
        <span class="pay-alert-overdue"><?= $mon['row_monitor_label'] ?></span>
    </div>
    <?php if ($mon['penalty_applicable']): ?>
    <div style="font-size:.65rem;color:#dc2626;font-weight:700;">+25% penalty ₱<?= number_format($mon['penalty_amount'],2) ?></div>
    <?php endif; ?>
    <?php elseif (!empty($mon['monitoring_notify_msg'])): ?>
    <br>
    <div title="<?= htmlspecialchars($mon['monitoring_notify_msg']) ?>" style="cursor:help;">
        <span class="pay-alert-due"><?= $mon['row_monitor_label'] ?></span>
    </div>
    <?php endif; ?>
</td>

                            <!-- Payment Alert -->
                            <td>
                                <?php if ($r['payment_alert']): ?>
                                <span class="pay-alert-<?= $r['payment_alert']['type'] ?>">
                                    <?= $r['payment_alert']['label'] ?>
                                </span>
                                <?php if (!empty($r['payment_alert']['penalty'])): ?>
                                <div style="font-size:.65rem;color:#dc2626;font-weight:700;">+25% penalty</div>
                                <?php endif; ?>
                                <?php else: ?>
                                <span class="text-muted" style="font-size:.75rem;">—</span>
                                <?php endif; ?>
                            </td>

                            <!-- Lease Expiry -->
                            <td style="white-space:nowrap;">
                                <?php if ($r['lease_expiry']): ?>
                                <span class="<?= $r['lease_expiry'] < date('Y-m-d') ? 'text-danger fw-bold' : 'text-muted' ?>"
                                      style="font-size:.75rem;">
                                    <?= $r['lease_expiry'] ?>
                                    <?php if ($r['lease_expiry'] < date('Y-m-d')): ?>
                                    <span class="badge bg-danger ms-1" style="font-size:.58rem;">Expired</span>
                                    <?php endif; ?>
                                </span>
                                <?php else: ?><span class="text-muted small">—</span><?php endif; ?>
                            </td>

                            <!-- Last Payment -->
                            <td style="font-size:.75rem;white-space:nowrap;">
                                <?php $lp = $r['latest_payment_date'] ?: ($r['last_payment_date'] ?? ''); ?>
                                <?= $lp ? date('M j, Y', strtotime($lp)) : '<span class="text-muted">—</span>' ?>
                                <?php if (!empty($r['latest_or'])): ?>
                                <div><code style="font-size:.65rem;color:#6366f1;"><?= htmlspecialchars($r['latest_or']) ?></code></div>
                                <?php endif; ?>
                            </td>

                            
                           <!-- Actions -->
                            <td>
                                <div class="ap-act">
                                    <a href="print_receipt.php?record_id=<?= (int)$r['id'] ?>"
                                       class="aab aab-print" title="Print Receipt" target="_blank">
                                        <i class="bi bi-printer"></i>
                                    </a>
                                    <button class="aab aab-info" title="Details"
                                        onclick='showRecordDetail(<?= htmlspecialchars(json_encode([
                                            "id"           => $r["id"],
                                            "record_code"  => $r["record_code"],
                                            "deceased_name"=> $r["deceased_name"],
                                            "payer_name"   => $r["payer_name"] ?? "",
                                            "payer_contact"=> $r["payer_contact"] ?? "",
                                            "grave_type"   => $r["grave_type"] ?? "",
                                            "block"        => $r["block"] ?? "",
                                            "lot"          => $r["lot"] ?? "",
                                            "layer"        => $r["layer"] ?? "",
                                            "burial_date"  => $r["burial_date"] ?? "",
                                            "date_of_death"=> $r["date_of_death"] ?? "",
                                            "status"       => $r["status"] ?? "",
                                            "niche_balance"=> $r["niche_balance"],
                                            "maintenance_balance" => $r["maintenance_balance"],
                                            "total_balance"=> $r["total_balance"],
                                            "lease_expiry" => $r["lease_expiry"] ?? "",
                                            "latest_or"    => $r["latest_or"] ?? "",
                                            "latest_payment_date" => $r["latest_payment_date"] ?? "",
                                        ])) ?>)'>
                                        <i class="bi bi-info-circle"></i>
                                    </button>
                                </div>
                            </td>
                        <?php endforeach; ?>
                    <?php else: ?>
                    <tr>
                        <td colspan="13" class="text-center py-5 text-muted">
                            <i class="bi bi-folder2-open fs-1 d-block mb-3 opacity-25"></i>
                            No records found.
                            <?php if (!empty(array_filter(array_values($filters)))): ?>
                            <br><a href="all_records.php" class="btn btn-sm btn-outline-secondary mt-2">Clear Filters</a>
                            <?php else: ?>
                            <br><a href="add_record.php" class="btn btn-sm btn-primary mt-2">
                                <i class="bi bi-plus-circle me-1"></i>Add First Record
                            </a>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Record Detail Modal -->
<div class="modal fade" id="recordDetailModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius:16px;border:none;box-shadow:0 20px 60px rgba(0,0,0,.2);">
            <div class="modal-header" style="background:linear-gradient(135deg,#1a56db,#1e40af);border:none;border-radius:16px 16px 0 0;padding:18px 22px;">
                <h6 class="modal-title" style="color:#fff;font-weight:700;display:flex;align-items:center;gap:8px;margin:0;">
                    <i class="bi bi-person-vcard"></i> Record Details
                </h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="recordDetailBody" style="padding:20px 22px;"></div>
            <div class="modal-footer" style="border-top:1px solid #f1f5f9;padding:14px 22px;">
                <a href="#" id="recordDetailPrint" target="_blank"
                   class="btn btn-success btn-sm" style="border-radius:8px;font-weight:700;font-size:.8rem;">
                    <i class="bi bi-printer me-1"></i>Print Receipt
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

    const totalBal = parseFloat(r.total_balance||0);
    const balColor = totalBal > 0 ? 'color:#dc2626;' : 'color:#059669;';

    document.getElementById('recordDetailBody').innerHTML = `
        <table class="table table-sm mb-0" style="font-size:.82rem;">
            <tr><td class="text-muted fw-bold" style="width:42%">Record Code</td>
                <td><code style="color:#6366f1;font-weight:700;">${dash(r.record_code)}</code></td></tr>
            <tr><td class="text-muted fw-bold">Deceased Name</td><td><strong>${dash(r.deceased_name)}</strong></td></tr>
            <tr><td class="text-muted fw-bold">Date of Death</td><td>${fmtDt(r.date_of_death)}</td></tr>
            <tr><td class="text-muted fw-bold">Burial Date</td><td>${fmtDt(r.burial_date)}</td></tr>
            <tr><td class="text-muted fw-bold">Lease Expiry</td><td>${fmtDt(r.lease_expiry)}</td></tr>
            <tr><td class="text-muted fw-bold">Grave Type</td><td>${dash(r.grave_type)}</td></tr>
            <tr><td class="text-muted fw-bold">Location</td>
                <td>${[r.block?'Blk '+r.block:'',r.lot?'Lot '+r.lot:'',r.layer?'Lyr '+r.layer:''].filter(Boolean).join(' · ')||'—'}</td></tr>
            <tr><td class="text-muted fw-bold">Payer</td><td>${dash(r.payer_name)}</td></tr>
            <tr><td class="text-muted fw-bold">Contact</td><td>${dash(r.payer_contact)}</td></tr>
            <tr><td class="text-muted fw-bold">Status</td>
                <td><span style="font-size:.72rem;font-weight:700;">${dash(r.status)}</span></td></tr>
            <tr><td class="text-muted fw-bold">Niche Balance</td>
                <td style="font-weight:700;">${fmt(r.niche_balance)}</td></tr>
            <tr><td class="text-muted fw-bold">Maint. Balance</td>
                <td style="font-weight:700;">${fmt(r.maintenance_balance)}</td></tr>
            <tr><td class="text-muted fw-bold">Total Balance</td>
                <td style="font-weight:900;${balColor}">${fmt(r.total_balance)}</td></tr>
            <tr><td class="text-muted fw-bold">Latest OR#</td>
                <td><code>${dash(r.latest_or)}</code></td></tr>
            <tr><td class="text-muted fw-bold">Last Payment</td><td>${fmtDt(r.latest_payment_date)}</td></tr>
        </table>`;

    document.getElementById('recordDetailPrint').href =
        'print_receipt.php?record_id=' + r.id;

    new bootstrap.Modal(document.getElementById('recordDetailModal')).show();
}
</script>

        <?php if (!empty($records)): ?>
        <div class="ar-footer-bar d-flex justify-content-between align-items-center flex-wrap gap-2">
            <span class="text-muted fw-semibold">
                Showing <strong><?= $totalRecords ?></strong> record<?= $totalRecords !== 1 ? 's' : '' ?>
            </span>
            <div class="d-flex gap-3 flex-wrap align-items-center">
                <?php
                $totalNicheOut = array_sum(array_column($records, 'niche_balance'));
                $totalMaintOut = array_sum(array_column($records, 'maintenance_balance'));
                $exhumNotices  = count(array_filter($records, fn($r) => $r['exhum_notice']));
                ?>
                <span class="bal-tag bal-niche">🏛 Outstanding: ₱<?= number_format($totalNicheOut, 2) ?></span>
                <span class="bal-tag bal-maint">🔧 Outstanding: ₱<?= number_format($totalMaintOut, 2) ?></span>
                <?php if ($exhumNotices > 0): ?>
                <span class="exhum-tag">⚰ <?= $exhumNotices ?> Exhum. Notice<?= $exhumNotices > 1 ? 's' : '' ?></span>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>

</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const newId = <?= $newRecordId ?>;
    if (newId > 0) {
        const row = document.getElementById('record-row-' + newId);
        if (row) setTimeout(() => row.scrollIntoView({ behavior:'smooth', block:'center' }), 300);
    }
});
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>