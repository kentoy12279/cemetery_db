<?php
/**
 * Staff — All Payments (Transaction Log)
 *
 * STAFF DIFFERENCES vs Admin:
 *  - requireStaff() auth
 *  - No confirm/reject payment actions (read + print only)
 *  - No "Add Payment" shortcut from this page (go through records)
 *  - Same filters, stat bar, legend, table, detail modal
 *  - Staff badge + read-only notice
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireStaff();

$pageTitle = 'All Payment Transactions';
global $db;

// ── FILTERS ──────────────────────────────────────────────────────────────────
$filters = [
    'search'     => sanitize($_GET['search']     ?? ''),
    'record_id'  => (int)($_GET['record_id']     ?? 0),
    'type'       => sanitize($_GET['type']       ?? ''),
    'status'     => sanitize($_GET['status']     ?? ''),
    'date_start' => sanitize($_GET['date_start'] ?? ''),
    'date_end'   => sanitize($_GET['date_end']   ?? ''),
];

$paymentTypes = [
    'New Niche', 'New Floor', 'New Layer',
    'Maintenance Fee', 'Exhume', 'Penalty Fee (25%)',
];

// ── BUILD WHERE ───────────────────────────────────────────────────────────────
$where    = "WHERE 1=1";
$bindings = [];

if (!empty($filters['search'])) {
    $where .= " AND (p.or_number LIKE :s1 OR cr.record_code LIKE :s2
                  OR p.payer_name LIKE :s3 OR cr.deceased_name LIKE :s4)";
    $s = '%' . $filters['search'] . '%';
    $bindings[':s1'] = $s; $bindings[':s2'] = $s;
    $bindings[':s3'] = $s; $bindings[':s4'] = $s;
}
if ($filters['record_id'] > 0) {
    $where .= " AND p.record_id = :record_id";
    $bindings[':record_id'] = $filters['record_id'];
}
if (!empty($filters['type'])) {
    $where .= " AND p.particulars LIKE :ptype";
    $bindings[':ptype'] = '%' . $filters['type'] . '%';
}
if (!empty($filters['status'])) {
    $where .= " AND p.status = :pstatus";
    $bindings[':pstatus'] = $filters['status'];
}
if (!empty($filters['date_start'])) {
    $where .= " AND p.date_paid >= :date_start";
    $bindings[':date_start'] = $filters['date_start'];
}
if (!empty($filters['date_end'])) {
    $where .= " AND p.date_paid <= :date_end";
    $bindings[':date_end'] = $filters['date_end'];
}

$filterRecord = null;
if ($filters['record_id'] > 0) {
    $db->query("SELECT record_code, deceased_name FROM cemetery_records WHERE id = :id");
    $db->bind(':id', $filters['record_id']);
    $filterRecord = $db->single();
}

// ── MAIN QUERY ────────────────────────────────────────────────────────────────
$db->query("
    SELECT p.id, p.record_id, p.or_number, p.payer_name, p.payer_contact,
           p.amount, p.particulars, p.coverage_year, p.date_paid, p.due_date,
           p.status, p.remarks, p.created_at,
           COALESCE(p.balance_before, 0) AS balance_before,
           COALESCE(p.balance_after,  0) AS balance_after,
           cr.record_code, cr.deceased_name, cr.block, cr.lot, cr.grave_type,
           u.email AS created_by_email
    FROM payments p
    JOIN cemetery_records cr ON p.record_id = cr.id
    LEFT JOIN users u ON p.created_by = u.id
    {$where}
    ORDER BY p.date_paid DESC, p.id DESC
");
foreach ($bindings as $k => $v) $db->bind($k, $v);
$payments = $db->resultSet() ?: [];

// ── HELPER FUNCTIONS ──────────────────────────────────────────────────────────
function isAddRecordSource(string $p): bool {
    return (bool) preg_match('/^New\s+\w+\s*\(\d{4}-\d{4}\)$/i', trim($p));
}
function resolveTypeLabel(string $p): string {
    if (preg_match('/^(New\s+\w+)\s*\(\d{4}-\d{4}\)$/i', trim($p), $m)) return trim($m[1]);
    return trim($p);
}
function isCounted(string $p, string $s): bool {
    $st = strtolower(trim($s));
    if ($st !== 'confirmed' && $st !== 'paid') return false;
    if (isAddRecordSource($p)) return false;
    return true;
}
function formatCoverageYear($v): string {
    if (empty($v) || $v == 0) return '—';
    $s = trim((string)$v);
    if (preg_match('/(\d{4})\s*[-]\s*(\d{4})/', $s, $m)) return $m[1] . '–' . $m[2];
    if (preg_match('/^\d{4}$/', $s)) { $y=(int)$s; return $y.'–'.($y+1); }
    return htmlspecialchars($s);
}
function typeColorClass(string $t): string {
    $l = strtolower(resolveTypeLabel($t));
    if (str_contains($l,'niche'))       return 'tc-niche';
    if (str_contains($l,'floor'))       return 'tc-floor';
    if (str_contains($l,'layer'))       return 'tc-layer';
    if (str_contains($l,'maintenance')) return 'tc-maint';
    if (str_contains($l,'exhume'))      return 'tc-exhume';
    if (str_contains($l,'penalty'))     return 'tc-penalty';
    return 'tc-other';
}

// ── TOTALS ────────────────────────────────────────────────────────────────────
$totalCollected = 0.0; $pendingTotal = 0.0; $notCountedTotal = 0.0;
$countByType = [];
foreach ($payments as $p) {
    $amt = floatval($p['amount'] ?? 0);
    $lbl = resolveTypeLabel($p['particulars'] ?? '');
    if (isCounted($p['particulars'] ?? '', $p['status'] ?? '')) {
        $totalCollected += $amt;
        $countByType[$lbl] = ($countByType[$lbl] ?? 0) + $amt;
    } elseif (strtolower(trim($p['status'] ?? '')) === 'pending') {
        $pendingTotal += $amt;
    } elseif (isAddRecordSource($p['particulars'] ?? '')) {
        $notCountedTotal += $amt;
    }
}

// ── CSV EXPORT ────────────────────────────────────────────────────────────────
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="payments_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, chr(0xEF).chr(0xBB).chr(0xBF));
    fputcsv($out, ['ID','OR#','Record','Deceased','Payer','Type','Coverage','Amount','Counted','Status','Bal Before','Bal After','Date Paid','Remarks','Source']);
    foreach ($payments as $p) {
        fputcsv($out, [
            $p['id'], $p['or_number'], $p['record_code'], $p['deceased_name'],
            $p['payer_name'], resolveTypeLabel($p['particulars']),
            formatCoverageYear($p['coverage_year']),
            number_format(floatval($p['amount']),2),
            isCounted($p['particulars']??'',$p['status']??'') ? 'YES' : 'NO',
            $p['status'],
            number_format(floatval($p['balance_before']),2),
            number_format(floatval($p['balance_after']),2),
            $p['date_paid'], $p['remarks'],
            isAddRecordSource($p['particulars']??'') ? 'Add Record' : 'Add Payment',
        ]);
    }
    fclose($out); exit;
}
?>
<?php include __DIR__ . '/../templates/header.php'; ?>
<style>
/* ═══════════════════════════════════════════════════
   STAFF ALL PAYMENTS — Same design as admin
═══════════════════════════════════════════════════ */

/* Page header */
.ap-page-header {
    display: flex; align-items: center; justify-content: space-between;
    flex-wrap: wrap; gap: 12px; margin-bottom: 22px;
}
.ap-page-title {
    font-size: 1.35rem; font-weight: 800; color: #0f172a;
    margin: 0; display: flex; align-items: center; gap: 10px;
}
.ap-page-title i { color: #6366f1; }
.ap-page-sub { font-size: .8rem; color: #64748b; margin: 3px 0 0; }

/* Staff badge */
.staff-badge-title {
    background: rgba(251,191,36,.15);
    border: 1px solid rgba(251,191,36,.4);
    border-radius: 7px; padding: 3px 10px;
    font-size: .68rem; font-weight: 700; color: #92400e;
    letter-spacing: .04em; text-transform: uppercase;
    vertical-align: middle;
}

/* Staff notice banner */
.staff-notice {
    background: linear-gradient(90deg, #fefce8, #fffbeb);
    border: 1px solid #fde68a; border-left: 4px solid #f59e0b;
    border-radius: 10px; padding: 9px 16px;
    font-size: .8rem; color: #78350f; font-weight: 500;
    margin-bottom: 1.1rem; display: flex; align-items: center; gap: 8px;
}
.staff-notice i { color: #d97706; font-size: 1rem; flex-shrink: 0; }

/* Summary stat bar */
.ap-stat-bar {
    display: flex; flex-wrap: wrap; gap: 12px;
    margin-bottom: 20px;
}
.ap-stat {
    background: #fff; border: 1px solid #f1f5f9; border-radius: 14px;
    padding: 14px 18px; display: flex; align-items: center; gap: 12px;
    box-shadow: 0 1px 4px rgba(0,0,0,.05); flex: 1; min-width: 160px;
}
.ap-stat-icon {
    width: 42px; height: 42px; border-radius: 11px;
    display: flex; align-items: center; justify-content: center; font-size: 1.1rem;
}
.ap-stat-val { font-size: 1.25rem; font-weight: 900; color: #0f172a; line-height: 1; }
.ap-stat-lbl { font-size: .67rem; font-weight: 700; text-transform: uppercase;
               letter-spacing: .06em; color: #94a3b8; margin-top: 2px; }
.ic-indigo { background: #eef2ff; color: #6366f1; }
.ic-green  { background: #ecfdf5; color: #10b981; }
.ic-amber  { background: #fffbeb; color: #f59e0b; }
.ic-slate  { background: #f1f5f9; color: #64748b; }

/* Legend strip */
.ap-legend {
    display: flex; flex-wrap: wrap; gap: 8px; align-items: center;
    background: #fafbff; border: 1px solid #e8ecf0; border-radius: 11px;
    padding: 10px 16px; margin-bottom: 18px; font-size: .73rem;
}
.ap-legend-title { font-weight: 700; color: #374151; margin-right: 4px; }
.leg-dot { width: 8px; height: 8px; border-radius: 50%; display: inline-block; margin-right: 3px; }
.leg-item { display: flex; align-items: center; gap: 3px; color: #64748b; font-weight: 600; }

/* Filter card */
.ap-filter {
    background: #fff; border: 1px solid #e8ecf0; border-radius: 14px;
    padding: 16px 20px; margin-bottom: 20px;
    box-shadow: 0 1px 4px rgba(0,0,0,.05);
}
.ap-filter .form-label {
    font-size: .68rem; font-weight: 700; text-transform: uppercase;
    letter-spacing: .06em; color: #64748b; margin-bottom: 5px;
}
.ap-filter .form-control,
.ap-filter .form-select {
    font-size: .82rem; border: 1.5px solid #e2e8f0; border-radius: 9px;
    color: #1e293b !important; background: #f8fafc !important; padding: 8px 12px;
    transition: border-color .15s, box-shadow .15s;
}
.ap-filter .form-control:focus,
.ap-filter .form-select:focus {
    border-color: #6366f1 !important;
    box-shadow: 0 0 0 3px rgba(99,102,241,.1) !important;
    background: #fff !important; color: #0f172a !important;
}
.ap-filter input[type="date"] { color: #1e293b !important; }

/* Table card */
.ap-card {
    background: #fff; border: 1px solid #e8ecf0; border-radius: 16px;
    overflow: hidden; box-shadow: 0 1px 4px rgba(0,0,0,.05), 0 4px 20px rgba(0,0,0,.04);
    margin-bottom: 24px;
}
.ap-card-header {
    display: flex; align-items: center; justify-content: space-between;
    padding: 14px 20px; border-bottom: 1px solid #f1f5f9; flex-wrap: wrap; gap: 10px;
}
.ap-card-title {
    font-size: .88rem; font-weight: 700; color: #0f172a;
    display: flex; align-items: center; gap: 8px; margin: 0;
}
.ap-card-title i { color: #6366f1; }
.ap-count { background: #eef2ff; color: #6366f1; border-radius: 20px;
            font-size: .68rem; font-weight: 700; padding: 2px 10px; }

/* Main table */
.ap-tbl { width: 100%; border-collapse: collapse; }
.ap-tbl thead th {
    font-size: .67rem; font-weight: 700; text-transform: uppercase; letter-spacing: .07em;
    color: #94a3b8; background: #f8fafc; padding: 11px 14px;
    border-bottom: 1px solid #f1f5f9; white-space: nowrap;
}
.ap-tbl tbody td {
    font-size: .8rem; color: #374151; padding: 11px 14px;
    border-bottom: 1px solid #f8fafc; vertical-align: middle;
}
.ap-tbl tbody tr:last-child td { border-bottom: none; }
.ap-tbl tbody tr:hover td { background: #fafbff; }

/* Row stripe by source */
.ap-tbl tbody tr.row-record td:first-child  { border-left: 3px solid #a5b4fc; }
.ap-tbl tbody tr.row-payment td:first-child { border-left: 3px solid #34d399; }

/* OR number */
.or-code {
    font-family: 'Courier New', monospace; font-size: .76rem;
    background: #f0f4ff; color: #4338ca; padding: 2px 8px;
    border-radius: 5px; border: 1px solid #e0e7ff; font-weight: 700;
}

/* Source pills */
.src-pill {
    display: inline-block; font-size: .6rem; font-weight: 700;
    padding: 1px 7px; border-radius: 6px; margin-top: 3px;
}
.sp-record  { background: #ede9fe; color: #5b21b6; }
.sp-payment { background: #d1fae5; color: #065f46; }

/* Type badges */
.tc-badge {
    display: inline-block; font-size: .7rem; font-weight: 700;
    padding: 3px 9px; border-radius: 10px; white-space: nowrap;
}
.tc-niche   { background: #dbeafe; color: #1e40af; }
.tc-floor   { background: #e0f2fe; color: #0c4a6e; }
.tc-layer   { background: #d1fae5; color: #065f46; }
.tc-maint   { background: #fef9c3; color: #854d0e; }
.tc-exhume  { background: #fee2e2; color: #991b1b; }
.tc-penalty { background: #fdf4ff; color: #701a75; }
.tc-other   { background: #f3e8ff; color: #6d28d9; }

/* Counted badge */
.counted-yes { background: #d1fae5; color: #065f46; font-size: .6rem; font-weight: 700; padding: 1px 7px; border-radius: 6px; display: inline-block; margin-top: 2px; }
.counted-no  { background: #f1f5f9; color: #94a3b8; font-size: .6rem; font-weight: 700; padding: 1px 7px; border-radius: 6px; display: inline-block; margin-top: 2px; }

/* Amount */
.amt-pos  { font-weight: 700; color: #059669; font-family: 'Courier New', monospace; }
.amt-gray { font-weight: 700; color: #94a3b8; font-family: 'Courier New', monospace; }

/* Balance */
.bal-ok  { color: #059669; font-weight: 700; font-size: .76rem; }
.bal-due { color: #dc2626; font-weight: 700; font-size: .76rem; }
.bal-lbl { font-size: .64rem; color: #94a3b8; margin-top: 1px; }

/* Status pills */
.st-pill {
    display: inline-flex; align-items: center; gap: 4px;
    font-size: .67rem; font-weight: 700; padding: 3px 9px;
    border-radius: 20px; white-space: nowrap;
}
.st-confirmed, .st-paid { background: #d1fae5; color: #065f46; }
.st-pending    { background: #fef3c7; color: #92400e; }
.st-rejected   { background: #fee2e2; color: #991b1b; }
.st-other      { background: #f1f5f9; color: #475569; }

/* Year badge */
.yr-badge { background: #e0e7ff; color: #3730a3; border-radius: 6px; padding: 1px 7px; font-size: .71rem; font-weight: 700; }

/* Action buttons */
.ap-act { display: flex; gap: 4px; }
.aab {
    width: 28px; height: 28px; border-radius: 7px;
    display: flex; align-items: center; justify-content: center;
    font-size: .76rem; text-decoration: none; border: none; cursor: pointer;
    transition: all .15s;
}
.aab:hover { transform: scale(1.1); }
.aab-print { background: #d1fae5; color: #065f46; }
.aab-info  { background: #fef3c7; color: #92400e; }
.aab-pay   { background: #dbeafe; color: #1e40af; }

/* Totals footer bar */
.ap-totals {
    display: flex; justify-content: space-between; align-items: center;
    flex-wrap: wrap; gap: 10px; padding: 12px 20px;
    background: #f8fafc; border-top: 1px solid #f1f5f9;
    font-size: .8rem;
}
.ap-totals-left  { color: #64748b; }
.ap-totals-right { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.type-pill {
    font-size: .72rem; font-weight: 700; background: #eef2ff; color: #4338ca;
    border-radius: 8px; padding: 2px 10px;
}
.grand-total {
    font-size: .95rem; font-weight: 900; color: #059669;
    font-family: 'Courier New', monospace;
}

/* Empty state */
.ap-empty { text-align: center; padding: 56px 24px; }
.ap-empty i { font-size: 2.5rem; color: #cbd5e1; display: block; margin-bottom: 12px; }
.ap-empty h6 { color: #374151; font-weight: 700; }
.ap-empty p  { color: #94a3b8; font-size: .8rem; }

/* Buttons */
.btn-primary-sm {
    background: #6366f1; color: #fff; border: none; border-radius: 9px;
    padding: 8px 18px; font-size: .8rem; font-weight: 700; cursor: pointer;
    transition: background .15s; display: inline-flex; align-items: center; gap: 5px;
}
.btn-primary-sm:hover { background: #4f46e5; }
.btn-ghost-sm {
    background: #fff; color: #374151; border: 1.5px solid #e2e8f0; border-radius: 9px;
    padding: 8px 14px; font-size: .8rem; font-weight: 600; cursor: pointer;
    transition: background .15s; text-decoration: none;
    display: inline-flex; align-items: center; gap: 5px;
}
.btn-ghost-sm:hover { background: #f8fafc; color: #1e293b; }
.btn-export-sm {
    background: #ecfdf5; color: #059669; border: 1.5px solid #bbf7d0; border-radius: 9px;
    padding: 8px 14px; font-size: .8rem; font-weight: 700;
    display: inline-flex; align-items: center; gap: 5px; text-decoration: none;
    transition: background .15s;
}
.btn-export-sm:hover { background: #d1fae5; color: #047857; }

/* Pending — staff info tooltip */
.pending-note {
    font-size: .63rem; color: #92400e; background: #fef3c7;
    border-radius: 5px; padding: 1px 6px; display: inline-block; margin-top: 2px;
    font-weight: 700;
}
</style>

<div class="container-fluid px-0">

    <!-- Page Header -->
    <div class="ap-page-header">
        <div>
            <h1 class="ap-page-title">
                <i class="bi bi-receipt-cutoff"></i>
                All Payment Transactions
                <span class="staff-badge-title">Staff View</span>
            </h1>
            <p class="ap-page-sub">
                Complete transaction log — Add Payment rows counted in totals, Add Record rows shown for reference only
            </p>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <a href="payments_history.php" class="btn-ghost-sm">
                <i class="bi bi-arrow-left"></i> Back
            </a>
            <a href="?<?= http_build_query(array_merge($filters, ['export'=>'csv'])) ?>"
               class="btn-export-sm">
                <i class="bi bi-download"></i> Export CSV
            </a>
        </div>
    </div>

    <!-- Staff read-only notice -->
    <div class="staff-notice">
        <i class="bi bi-shield-lock-fill"></i>
        <span>
            <strong>Staff Access:</strong> You can view and print transaction records.
            Confirming or rejecting pending payments is restricted to administrators.
            To record a new payment, go to the record's page.
        </span>
    </div>

    <!-- Stat Bar -->
    <div class="ap-stat-bar">
        <div class="ap-stat">
            <div class="ap-stat-icon ic-indigo"><i class="bi bi-receipt"></i></div>
            <div>
                <div class="ap-stat-val"><?= number_format(count($payments)) ?></div>
                <div class="ap-stat-lbl">Transactions</div>
            </div>
        </div>
        <div class="ap-stat">
            <div class="ap-stat-icon ic-green"><i class="bi bi-check-circle-fill"></i></div>
            <div>
                <div class="ap-stat-val">₱<?= number_format($totalCollected, 0) ?></div>
                <div class="ap-stat-lbl">Total Collected</div>
            </div>
        </div>
        <?php if ($pendingTotal > 0): ?>
        <div class="ap-stat">
            <div class="ap-stat-icon ic-amber"><i class="bi bi-hourglass-split"></i></div>
            <div>
                <div class="ap-stat-val">₱<?= number_format($pendingTotal, 0) ?></div>
                <div class="ap-stat-lbl">Pending</div>
            </div>
        </div>
        <?php endif; ?>
        <?php if ($notCountedTotal > 0): ?>
        <div class="ap-stat">
            <div class="ap-stat-icon ic-slate"><i class="bi bi-dash-circle"></i></div>
            <div>
                <div class="ap-stat-val">₱<?= number_format($notCountedTotal, 0) ?></div>
                <div class="ap-stat-lbl">New Records (ref only)</div>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- Legend -->
    <div class="ap-legend">
        <span class="ap-legend-title">Legend:</span>
        <span class="leg-item"><span class="leg-dot" style="background:#34d399;"></span> Add Payment (counted in total)</span>
        <span class="leg-item"><span class="leg-dot" style="background:#a5b4fc;"></span> Add Record (reference only — no cash collected)</span>
        <span class="leg-item"><span class="leg-dot" style="background:#f59e0b;"></span> Pending (awaiting admin confirmation)</span>
    </div>

    <?php if ($filterRecord): ?>
    <div style="background:#f0f4ff;border:1px solid #c7d2fe;border-radius:11px;padding:11px 16px;margin-bottom:16px;font-size:.83rem;display:flex;align-items:center;gap:10px;">
        <i class="bi bi-filter-circle-fill" style="color:#6366f1;"></i>
        Filtered by record:
        <strong><?= htmlspecialchars($filterRecord['record_code']) ?></strong>
        — <?= htmlspecialchars($filterRecord['deceased_name']) ?>
        <a href="all_payments.php" class="btn btn-sm btn-outline-secondary ms-auto py-0 px-2" style="font-size:.75rem;">Clear</a>
    </div>
    <?php endif; ?>

    <!-- Filter Card -->
    <div class="ap-filter">
        <form method="GET">
            <div class="row g-2 align-items-end">
                <div class="col-md-3">
                    <label class="form-label">Search</label>
                    <input type="search" class="form-control" name="search"
                        value="<?= htmlspecialchars($filters['search']) ?>"
                        placeholder="OR#, record code, payer…">
                </div>
                <div class="col-md-2">
                    <label class="form-label">Payment Type</label>
                    <select class="form-select" name="type">
                        <option value="">All Types</option>
                        <?php foreach ($paymentTypes as $pt): ?>
                        <option value="<?= htmlspecialchars($pt) ?>" <?= $filters['type']===$pt?'selected':'' ?>>
                            <?= htmlspecialchars($pt) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Status</label>
                    <select class="form-select" name="status">
                        <option value="">All Statuses</option>
                        <option value="confirmed" <?= $filters['status']==='confirmed'?'selected':'' ?>>✅ Confirmed</option>
                        <option value="pending"   <?= $filters['status']==='pending'?'selected':'' ?>>⏳ Pending</option>
                        <option value="rejected"  <?= $filters['status']==='rejected'?'selected':'' ?>>❌ Rejected</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Date From</label>
                    <input type="date" class="form-control" name="date_start"
                        value="<?= htmlspecialchars($filters['date_start']) ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label">Date To</label>
                    <input type="date" class="form-control" name="date_end"
                        value="<?= htmlspecialchars($filters['date_end']) ?>">
                </div>
                <div class="col-md-1 d-flex gap-1">
                    <button type="submit" class="btn-primary-sm flex-fill">
                        <i class="bi bi-funnel-fill"></i>
                    </button>
                    <a href="all_payments.php" class="btn-ghost-sm px-2">
                        <i class="bi bi-x"></i>
                    </a>
                </div>
            </div>
        </form>
    </div>

    <!-- Table Card -->
    <div class="ap-card">
        <div class="ap-card-header">
            <h6 class="ap-card-title">
                <i class="bi bi-table"></i> Transactions
                <span class="ap-count"><?= number_format(count($payments)) ?></span>
            </h6>
            <div class="d-flex gap-2">
                <a href="?<?= http_build_query(array_merge($filters, ['export'=>'csv'])) ?>"
                   class="btn-export-sm" style="font-size:.76rem;padding:6px 12px;">
                    <i class="bi bi-download"></i> CSV
                </a>
            </div>
        </div>

        <div class="table-responsive" style="overflow-x:auto;">
            <table class="ap-tbl">
                <thead>
                    <tr>
                        <th style="width:36px;text-align:center;">#</th>
                        <th>OR Number</th>
                        <th>Record / Deceased</th>
                        <th>Payer</th>
                        <th>Type</th>
                        <th>Coverage</th>
                        <th class="text-end">Amount</th>
                        <th class="text-end">Balance</th>
                        <th>Status</th>
                        <th>Date Paid</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!empty($payments)): ?>
                    <?php foreach ($payments as $i => $p):

                        $isRec    = isAddRecordSource($p['particulars'] ?? '');
                        $counted  = isCounted($p['particulars'] ?? '', $p['status'] ?? '');
                        $typeLabel= resolveTypeLabel($p['particulars'] ?? '');
                        $ba       = floatval($p['balance_after']  ?? 0);
                        $bb       = floatval($p['balance_before'] ?? 0);
                        $st       = strtolower(trim($p['status'] ?? ''));
                        $stClass  = match($st) {
                            'confirmed','paid' => 'st-confirmed',
                            'pending'          => 'st-pending',
                            'rejected'         => 'st-rejected',
                            default            => 'st-other',
                        };

                        /* MONITORING BLOCK */
                        $db->query("SELECT cr.*,
                            COALESCE((SELECT SUM(p2.amount)
                                FROM payments p2
                                WHERE p2.record_id=cr.id
                                AND p2.status='confirmed'
                                AND p2.particulars='Maintenance Fee'
                            ),0) AS maintenance_paid,
                            COALESCE(cr.maintenance_due,0) AS maintenance_due_val
                        FROM cemetery_records cr
                        WHERE cr.id = :rid");
                        $db->bind(':rid', $p['record_id']);
                        $recRow = $db->single();
                        $mon = null;
                        if ($recRow) {
                            $recRow['maintenance_balance'] =
                                max(0, floatval($recRow['maintenance_due_val']) - floatval($recRow['maintenance_paid']));
                            $recRow['total_bal_all'] = $recRow['maintenance_balance'];
                            $mon = computeMonitoringStatus($recRow);
                        }
                    ?>
                    <tr class="<?= $isRec ? 'row-record' : 'row-payment' ?>">

                        <!-- # -->
                        <td style="text-align:center;color:#94a3b8;font-size:.72rem;"><?= $i+1 ?></td>

                        <!-- OR Number -->
                        <td>
                            <span class="or-code"><?= htmlspecialchars($p['or_number'] ?? '—') ?></span>
                            <br>
                            <span class="src-pill <?= $isRec ? 'sp-record' : 'sp-payment' ?>">
                                <?= $isRec ? '● Add Record' : '● Add Payment' ?>
                            </span>
                        </td>

                        <!-- Record -->
                        <td>
                            <?php
                            // Staff: record code is plain text (no edit link), but can open view_record
                            ?>
                            <a href="view_record.php?id=<?= (int)$p['record_id'] ?>"
                               style="font-weight:700;color:#6366f1;text-decoration:none;font-size:.8rem;">
                                <?= htmlspecialchars($p['record_code']) ?>
                            </a>
                            <div style="font-size:.73rem;color:#64748b;margin-top:1px;">
                                <?= htmlspecialchars($p['deceased_name']) ?>
                            </div>

                            <?php if (!empty($mon['monitoring_notify_msg'])): ?>
                            <div style="margin-top:4px;">
                                <span style="font-size:.62rem;font-weight:700;padding:1px 6px;border-radius:5px;
                                    background:<?= $mon['monitoring_status']==='pullout'
                                        ?'#1e293b'
                                        :($mon['monitoring_status']==='overdue'?'#fee2e2':'#fef3c7') ?>;
                                    color:<?= $mon['monitoring_status']==='pullout'
                                        ?'#a5b4fc'
                                        :($mon['monitoring_status']==='overdue'?'#991b1b':'#92400e') ?>;"
                                    title="<?= htmlspecialchars($mon['monitoring_notify_msg']) ?>">
                                    <?= $mon['row_monitor_label'] ?>
                                </span>
                            </div>
                            <?php endif; ?>

                            <?php if (!empty($p['block'])): ?>
                            <div style="font-size:.68rem;color:#94a3b8;">
                                Blk <?= htmlspecialchars($p['block']) ?> · Lot <?= htmlspecialchars($p['lot'] ?? '—') ?>
                            </div>
                            <?php endif; ?>
                        </td>

                        <!-- Payer -->
                        <td>
                            <div style="font-weight:600;font-size:.8rem;">
                                <?= htmlspecialchars($p['payer_name'] ?? '—') ?>
                            </div>
                            <?php if (!empty($p['payer_contact'])): ?>
                            <div style="font-size:.7rem;color:#64748b;">
                                <?= htmlspecialchars($p['payer_contact']) ?>
                            </div>
                            <?php endif; ?>
                        </td>

                        <!-- Type -->
                        <td>
                            <span class="tc-badge <?= typeColorClass($p['particulars'] ?? '') ?>"
                                  title="<?= htmlspecialchars($p['particulars'] ?? '') ?>">
                                <?= htmlspecialchars($typeLabel) ?>
                            </span>
                        </td>

                        <!-- Coverage -->
                        <td>
                            <?php $cy = formatCoverageYear($p['coverage_year']); ?>
                            <?php if ($cy !== '—'): ?>
                                <span class="yr-badge"><?= $cy ?></span>
                            <?php else: ?>
                                <span style="color:#cbd5e1;">—</span>
                            <?php endif; ?>
                        </td>

                        <!-- Amount -->
                        <td class="text-end">
                            <div>
                                <span class="<?= $counted ? 'amt-pos' : 'amt-gray' ?>">
                                    ₱<?= number_format(floatval($p['amount']??0), 2) ?>
                                </span>
                            </div>
                            <?php if ($counted): ?>
                                <span class="counted-yes">✓ counted</span>
                            <?php else: ?>
                                <span class="counted-no">not counted</span>
                            <?php endif; ?>
                        </td>

                        <!-- Balance -->
                        <td class="text-end">
                            <div class="<?= $ba <= 0 ? 'bal-ok' : 'bal-due' ?>">
                                ₱<?= number_format($ba, 2) ?>
                                <?= ($ba <= 0 && ($st==='confirmed'||$st==='paid')) ? ' ✓' : '' ?>
                            </div>
                            <div class="bal-lbl">remaining</div>
                        </td>

                        <!-- Status -->
                        <td>
                            <span class="st-pill <?= $stClass ?>">
                                <?= ucfirst(htmlspecialchars($p['status'] ?? '—')) ?>
                            </span>
                            <?php if ($st === 'pending'): ?>
                            <div class="pending-note">⏳ Awaiting admin</div>
                            <?php endif; ?>
                        </td>

                        <!-- Date -->
                        <td style="white-space:nowrap;">
                            <div style="font-size:.78rem;font-weight:600;">
                                <?= !empty($p['date_paid']) ? date('M j, Y', strtotime($p['date_paid'])) : '—' ?>
                            </div>
                            <?php if (!empty($p['created_at'])): ?>
                            <div style="font-size:.67rem;color:#94a3b8;">
                                <?= date('g:i A', strtotime($p['created_at'])) ?>
                            </div>
                            <?php endif; ?>
                        </td>

                        <!-- Actions: Staff — Print + Details only (no confirm/reject) -->
                        <td>
                            <div class="ap-act">
                                <a href="print_receipt.php?record_id=<?= (int)$p['record_id'] ?>&payment_id=<?= (int)$p['id'] ?>"
                                   class="aab aab-print" title="Print Receipt" target="_blank">
                                    <i class="bi bi-printer"></i>
                                </a>
                                <button class="aab aab-info" title="Details"
                                    onclick='showDetail(<?= htmlspecialchars(json_encode([
                                        "id"           => $p["id"],
                                        "record_id"    => $p["record_id"],
                                        "or_number"    => $p["or_number"],
                                        "record_code"  => $p["record_code"],
                                        "deceased_name"=> $p["deceased_name"],
                                        "payer_name"   => $p["payer_name"],
                                        "payer_contact"=> $p["payer_contact"] ?? "",
                                        "particulars"  => $p["particulars"],
                                        "type_label"   => $typeLabel,
                                        "is_record"    => $isRec,
                                        "counted"      => $counted,
                                        "coverage"     => formatCoverageYear($p["coverage_year"]),
                                        "amount"       => floatval($p["amount"]??0),
                                        "balance_before"=> $bb,
                                        "balance_after" => $ba,
                                        "date_paid"    => $p["date_paid"],
                                        "status"       => $p["status"],
                                        "remarks"      => $p["remarks"],
                                        "block"        => $p["block"] ?? "",
                                        "lot"          => $p["lot"] ?? "",
                                        "grave_type"   => $p["grave_type"] ?? "",
                                    ])) ?>)'>
                                    <i class="bi bi-info-circle"></i>
                                </button>
                                <!-- Staff: Add Payment link per row, directs to record page -->
                                <?php if ($st !== 'confirmed' && $st !== 'paid'): ?>
                                <a href="add_payment.php?record_id=<?= (int)$p['record_id'] ?>"
                                   class="aab aab-pay" title="Add Payment for this Record">
                                    <i class="bi bi-cash-coin"></i>
                                </a>
                                <?php endif; ?>
                            </div>
                        </td>

                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                <tr>
                    <td colspan="11">
                        <div class="ap-empty">
                            <i class="bi bi-inbox"></i>
                            <h6>No transactions found</h6>
                            <p>Try adjusting your filters</p>
                            <?php if (!empty(array_filter(array_values($filters)))): ?>
                            <a href="all_payments.php" class="btn btn-sm btn-outline-secondary mt-2">Clear Filters</a>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Totals Footer -->
        <?php if (!empty($payments)): ?>
        <div class="ap-totals">
            <div class="ap-totals-left">
                <?= number_format(count($payments)) ?> transaction<?= count($payments)!==1?'s':'' ?>
                <?php if ($notCountedTotal > 0): ?>
                 · <span style="color:#94a3b8;">New Records: ₱<?= number_format($notCountedTotal,2) ?> (excluded)</span>
                <?php endif; ?>
                <?php if ($pendingTotal > 0): ?>
                 · <span style="color:#92400e;">Pending: ₱<?= number_format($pendingTotal,2) ?> (awaiting admin)</span>
                <?php endif; ?>
            </div>
            <div class="ap-totals-right">
                <?php foreach ($countByType as $tn => $ta): ?>
                <span class="type-pill"><?= htmlspecialchars($tn) ?>: ₱<?= number_format($ta,2) ?></span>
                <?php endforeach; ?>
                <span class="grand-total">✓ ₱<?= number_format($totalCollected,2) ?></span>
            </div>
        </div>
        <?php endif; ?>

    </div><!-- /.ap-card -->

</div><!-- /container -->

<!-- Detail Modal -->
<div class="modal fade" id="detailModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius:16px;border:none;box-shadow:0 20px 60px rgba(0,0,0,.2);">
            <div class="modal-header" style="background:linear-gradient(135deg,#4f46e5,#6366f1);border:none;border-radius:16px 16px 0 0;padding:18px 22px;">
                <h6 class="modal-title" style="color:#fff;font-weight:700;display:flex;align-items:center;gap:8px;margin:0;">
                    <i class="bi bi-receipt"></i> Payment Detail
                </h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="detailBody" style="padding:20px 22px;"></div>
            <div class="modal-footer" style="border-top:1px solid #f1f5f9;padding:14px 22px;">
                <a href="#" id="detailPrint" target="_blank"
                   class="btn btn-success btn-sm" style="border-radius:8px;font-weight:700;font-size:.8rem;">
                    <i class="bi bi-printer me-1"></i>Print Receipt
                </a>
                <a href="#" id="detailAddPay"
                   class="btn btn-primary btn-sm" style="border-radius:8px;font-weight:700;font-size:.8rem;">
                    <i class="bi bi-cash-coin me-1"></i>Add Payment
                </a>
                <button class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"
                        style="border-radius:8px;font-size:.8rem;">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
function showDetail(p) {
    const fmt   = v => '₱' + parseFloat(v||0).toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
    const dash  = v => (v !== null && v !== undefined && v !== '') ? v : '—';
    const ba    = parseFloat(p.balance_after||0);
    const isConf = (p.status==='confirmed'||p.status==='paid');

    // Pending note for staff
    const pendingNote = p.status === 'pending'
        ? `<div style="margin-top:6px;background:#fef3c7;border:1px solid #fde68a;border-radius:7px;padding:7px 11px;font-size:.75rem;color:#78350f;">
               <i class="bi bi-hourglass-split"></i>
               <strong>Pending:</strong> This payment is awaiting confirmation by an administrator.
           </div>`
        : '';

    const locationParts = [
        p.block    ? 'Blk ' + p.block : '',
        p.lot      ? 'Lot ' + p.lot   : '',
        p.grave_type ? p.grave_type   : '',
    ].filter(Boolean).join(' · ') || '—';

    document.getElementById('detailBody').innerHTML = `
        <table class="table table-sm mb-0" style="font-size:.82rem;">
            <tr><td class="text-muted fw-bold" style="width:40%">OR Number</td>
                <td><code>${dash(p.or_number)}</code></td></tr>
            <tr><td class="text-muted fw-bold">Source</td>
                <td><span class="src-pill ${p.is_record?'sp-record':'sp-payment'}">
                    ${p.is_record?'● Add Record':'● Add Payment'}</span></td></tr>
            <tr><td class="text-muted fw-bold">Counted?</td>
                <td>${p.counted
                    ? '<span class="counted-yes">✓ Counted in Total Collected</span>'
                    : '<span class="counted-no">✗ Not Counted</span>'}</td></tr>
            <tr><td class="text-muted fw-bold">Record</td><td>${dash(p.record_code)}</td></tr>
            <tr><td class="text-muted fw-bold">Deceased</td><td>${dash(p.deceased_name)}</td></tr>
            <tr><td class="text-muted fw-bold">Location</td><td>${locationParts}</td></tr>
            <tr><td class="text-muted fw-bold">Payer</td><td>${dash(p.payer_name)}</td></tr>
            <tr><td class="text-muted fw-bold">Contact</td><td>${dash(p.payer_contact)}</td></tr>
            <tr><td class="text-muted fw-bold">Type</td><td>${dash(p.type_label || p.particulars)}</td></tr>
            <tr><td class="text-muted fw-bold">Coverage</td><td>${dash(p.coverage)}</td></tr>
            <tr><td class="text-muted fw-bold">Amount</td>
                <td class="${p.counted?'text-success':'text-secondary'} fw-bold">${fmt(p.amount)}</td></tr>
            <tr><td class="text-muted fw-bold">Balance Before</td><td>${fmt(p.balance_before)}</td></tr>
            <tr><td class="text-muted fw-bold">Balance After</td>
                <td class="${ba<=0?'text-success':'text-danger'} fw-bold">
                    ${fmt(ba)}${ba<=0&&isConf?' ✓ Fully Paid':''}</td></tr>
            <tr><td class="text-muted fw-bold">Date Paid</td><td>${dash(p.date_paid)}</td></tr>
            <tr><td class="text-muted fw-bold">Status</td>
                <td><span class="st-pill st-${p.status}">${p.status}</span></td></tr>
            <tr><td class="text-muted fw-bold">Remarks</td><td>${dash(p.remarks)}</td></tr>
        </table>
        ${pendingNote}`;

    // Footer buttons
    document.getElementById('detailPrint').href =
        'print_receipt.php?record_id=' + p.record_id + '&payment_id=' + p.id;

    const payBtn = document.getElementById('detailAddPay');
    payBtn.href = 'add_payment.php?record_id=' + p.record_id;
    if (p.status === 'confirmed' || p.status === 'paid') {
        payBtn.classList.add('disabled');
        payBtn.style.opacity = '.5';
        payBtn.title = 'Already confirmed/paid';
    } else {
        payBtn.classList.remove('disabled');
        payBtn.style.opacity = '1';
        payBtn.title = '';
    }

    new bootstrap.Modal(document.getElementById('detailModal')).show();
}
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>