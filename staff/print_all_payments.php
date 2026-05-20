<?php
/**
 * Print All Payments Summary — STAFF VIEW
 * Prints all payment types (Niche, Maintenance Fee, Exhume) with amounts and balances
 * Staff version: read-only, no admin privileges required
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

// Staff auth check — adjust to match your auth system
requireStaff(); // or: requireLogin(); / requireRole('staff');

global $db;

$recordId = (int)($_GET['record_id'] ?? 0);
if ($recordId <= 0) {
    die('Invalid record ID.');
}

// ── Load cemetery record ───────────────────────────────────────────────────
$db->query("SELECT * FROM cemetery_records WHERE id = :id");
$db->bind(':id', $recordId);
$record = $db->single();
if (!$record) die('Record not found.');

// ── Load ALL confirmed payments for this record ────────────────────────────
$db->query("
    SELECT
        p.id,
        p.or_number,
        p.particulars,
        p.amount,
        p.balance_before,
        p.balance_after,
        p.date_paid,
        p.coverage_year,
        p.due_date,
        p.payer_name,
        p.payer_contact,
        p.remarks,
        p.created_at
    FROM payments p
    WHERE p.record_id = :id
      AND p.status = 'confirmed'
    ORDER BY p.date_paid ASC, p.id ASC
");
$db->bind(':id', $recordId);
$payments = $db->resultSet() ?: [];

// ── Per-type totals ────────────────────────────────────────────────────────
$db->query("
    SELECT
        COALESCE(SUM(CASE WHEN particulars = 'New Niche'       THEN amount ELSE 0 END), 0) AS niche_paid,
        COALESCE(SUM(CASE WHEN particulars = 'Maintenance Fee' THEN amount ELSE 0 END), 0) AS maintenance_paid,
        COALESCE(SUM(CASE WHEN particulars = 'Exhume'          THEN amount ELSE 0 END), 0) AS exhume_paid,
        COALESCE(SUM(CASE WHEN particulars = 'Penalty Fee (25%)' THEN amount ELSE 0 END), 0) AS penalty_paid,
        COUNT(*) AS total_count,
        SUM(amount) AS grand_total_paid
    FROM payments
    WHERE record_id = :id AND status = 'confirmed'
");
$db->bind(':id', $recordId);
$totals = $db->single();

$nicheDue   = floatval($record['total_due']       ?? 0);
$maintDue   = floatval($record['maintenance_due'] ?? 0);
$exhumeDue  = floatval($record['exhume_due']      ?? 0);

$nichePaid  = floatval($totals['niche_paid']       ?? 0);
$maintPaid  = floatval($totals['maintenance_paid'] ?? 0);
$exhumePaid = floatval($totals['exhume_paid']      ?? 0);
$penPaid    = floatval($totals['penalty_paid']     ?? 0);

$nicheBal  = max(0, $nicheDue  - $nichePaid);
$maintBal  = max(0, $maintDue  - $maintPaid);
$exhumeBal = max(0, $exhumeDue - $exhumePaid);

$grandDue     = $nicheDue + $maintDue + $exhumeDue;
$grandPaid    = floatval($totals['grand_total_paid'] ?? 0);
$grandBalance = max(0, ($nicheBal + $maintBal + $exhumeBal));

$siteName  = defined('SITE_NAME') ? SITE_NAME : 'LGU Cemetery Records Management System';
$printDate = date('F j, Y g:i A');

// Current staff user display name
$staffUser = '';
if (function_exists('getCurrentUsername')) {
    $staffUser = getCurrentUsername() ?? 'Staff';
} elseif (function_exists('getCurrentUserEmail')) {
    $staffUser = getCurrentUserEmail() ?? 'Staff';
} else {
    $staffUser = 'Staff';
}

// Location display
$locParts = [];
if (!empty($record['block']))      $locParts[] = 'Block ' . $record['block'];
if (!empty($record['lot']))        $locParts[] = 'Lot '   . $record['lot'];
if (!empty($record['grave_type'])) $locParts[] = $record['grave_type'];
$locationDisplay = implode(' • ', $locParts) ?: '—';

// Group payments by type for section display
$grouped = [];
foreach ($payments as $p) {
    $grouped[$p['particulars']][] = $p;
}

$typeOrder = ['New Niche', 'Maintenance Fee', 'Exhume', 'Penalty Fee (25%)'];
$typeColors = [
    'New Niche'         => ['bg' => '#eff6ff', 'border' => '#3b82f6', 'text' => '#1e40af', 'icon' => '🏛'],
    'Maintenance Fee'   => ['bg' => '#fffbeb', 'border' => '#f59e0b', 'text' => '#92400e', 'icon' => '🔧'],
    'Exhume'            => ['bg' => '#fff1f2', 'border' => '#ef4444', 'text' => '#991b1b', 'icon' => '⚰'],
    'Penalty Fee (25%)' => ['bg' => '#fff7ed', 'border' => '#f97316', 'text' => '#7c2d12', 'icon' => '⚠'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Payment Summary — <?= htmlspecialchars($record['record_code']) ?> | <?= htmlspecialchars($record['deceased_name']) ?></title>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600;700;800&family=DM+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<style>
/* ── RESET & BASE ── */
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
html { font-size: 13px; }
body {
    font-family: 'DM Sans', sans-serif;
    background: #f1f4f9;
    color: #1a2035;
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
}

/* ── PRINT WRAPPER ── */
.print-wrapper {
    max-width: 900px;
    margin: 24px auto;
    background: #fff;
    border-radius: 16px;
    box-shadow: 0 4px 32px rgba(0,0,0,.12);
    overflow: hidden;
}

/* ── STAFF NOTICE BANNER ── */
.staff-notice {
    background: #fef3c7;
    border-bottom: 2px solid #f59e0b;
    padding: .45rem 2.5rem;
    display: flex;
    align-items: center;
    gap: .5rem;
    font-size: .72rem;
    font-weight: 600;
    color: #78350f;
}
.staff-notice .badge {
    background: #f59e0b;
    color: #fff;
    padding: 1px 8px;
    border-radius: 20px;
    font-size: .65rem;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: .06em;
}

/* ── HEADER BAND ── */
.doc-header {
    background: linear-gradient(135deg, #1a2e4a 0%, #234067 55%, #2c5f8a 100%);
    padding: 2rem 2.5rem 1.5rem;
    position: relative;
    overflow: hidden;
}
.doc-header::before {
    content: '';
    position: absolute;
    top: -60px; right: -60px;
    width: 220px; height: 220px;
    border-radius: 50%;
    background: rgba(255,255,255,.05);
    pointer-events: none;
}
.doc-header::after {
    content: '';
    position: absolute;
    bottom: -40px; left: 200px;
    width: 140px; height: 140px;
    border-radius: 50%;
    background: rgba(255,255,255,.04);
    pointer-events: none;
}
.org-name {
    font-size: .72rem;
    font-weight: 600;
    color: rgba(255,255,255,.6);
    text-transform: uppercase;
    letter-spacing: .1em;
    margin-bottom: .4rem;
}
.doc-title {
    font-size: 1.55rem;
    font-weight: 800;
    color: #fff;
    letter-spacing: -.02em;
    line-height: 1.15;
    margin-bottom: .3rem;
}
.doc-subtitle {
    font-size: .78rem;
    color: rgba(255,255,255,.6);
}
.print-meta {
    position: absolute;
    top: 1.5rem;
    right: 2rem;
    text-align: right;
    font-size: .68rem;
    color: rgba(255,255,255,.5);
    line-height: 1.7;
}
.official-badge {
    display: inline-block;
    background: rgba(255,255,255,.12);
    border: 1px solid rgba(255,255,255,.25);
    border-radius: 6px;
    padding: .2rem .7rem;
    font-size: .65rem;
    font-weight: 700;
    color: rgba(255,255,255,.85);
    text-transform: uppercase;
    letter-spacing: .08em;
    margin-top: .75rem;
}
/* Staff role indicator in header */
.staff-role-tag {
    display: inline-block;
    background: rgba(245,158,11,.25);
    border: 1px solid rgba(245,158,11,.5);
    border-radius: 6px;
    padding: .2rem .7rem;
    font-size: .65rem;
    font-weight: 700;
    color: #fcd34d;
    text-transform: uppercase;
    letter-spacing: .08em;
    margin-top: .75rem;
    margin-left: .5rem;
}

/* ── RECORD INFO PANEL ── */
.record-panel {
    background: #f8fafc;
    border-bottom: 2px solid #e2e8f0;
    padding: 1.25rem 2.5rem;
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: .75rem 1.5rem;
}
.info-cell .label {
    font-size: .62rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .07em;
    color: #94a3b8;
    margin-bottom: 2px;
}
.info-cell .value {
    font-size: .82rem;
    font-weight: 600;
    color: #1a2035;
}
.info-cell .value.code {
    font-family: 'DM Mono', monospace;
    color: #2563eb;
    font-size: .85rem;
}
.info-cell .value.status-badge {
    display: inline-block;
    padding: 2px 10px;
    border-radius: 20px;
    font-size: .72rem;
    font-weight: 700;
}

/* ── SUMMARY TILES ── */
.summary-strip {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 0;
    border-bottom: 2px solid #e2e8f0;
}
.sum-tile {
    padding: 1rem 1.25rem;
    border-right: 1px solid #e2e8f0;
    text-align: center;
}
.sum-tile:last-child { border-right: none; }
.sum-tile .sum-label {
    font-size: .6rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .08em;
    margin-bottom: .3rem;
}
.sum-tile .sum-amount {
    font-family: 'DM Mono', monospace;
    font-size: 1.05rem;
    font-weight: 700;
    line-height: 1.1;
}
.sum-tile .sum-sub {
    font-size: .6rem;
    margin-top: .2rem;
    opacity: .65;
}
.tile-niche  { background: #eff6ff; color: #1e40af; }
.tile-maint  { background: #fffbeb; color: #92400e; }
.tile-exhume { background: #fff1f2; color: #991b1b; }
.tile-total  { background: #f0fdf4; color: #065f46; }

/* ── BODY ── */
.doc-body { padding: 1.5rem 2.5rem 2rem; }

/* ── SECTION HEADERS ── */
.type-section { margin-bottom: 1.5rem; }
.type-header {
    display: flex;
    align-items: center;
    gap: .6rem;
    padding: .6rem 1rem;
    border-radius: 8px 8px 0 0;
    border: 1.5px solid;
    border-bottom: none;
    font-size: .78rem;
    font-weight: 700;
}
.type-header .type-icon { font-size: 1rem; }
.type-header .type-title { flex: 1; letter-spacing: .02em; }
.type-header .type-total {
    font-family: 'DM Mono', monospace;
    font-size: .85rem;
    font-weight: 700;
}

/* ── PAYMENTS TABLE ── */
.pay-table {
    width: 100%;
    border-collapse: collapse;
    border: 1.5px solid #e2e8f0;
    border-radius: 0 0 8px 8px;
    overflow: hidden;
    font-size: .74rem;
}
.pay-table th {
    padding: .45rem .75rem;
    font-size: .6rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .07em;
    color: #64748b;
    background: #f8fafc;
    border-bottom: 1.5px solid #e2e8f0;
    text-align: left;
    white-space: nowrap;
}
.pay-table th.num { text-align: right; }
.pay-table td {
    padding: .45rem .75rem;
    border-bottom: 1px solid #f1f5f9;
    vertical-align: middle;
    color: #1a2035;
}
.pay-table td.num { text-align: right; font-family: 'DM Mono', monospace; font-size: .73rem; }
.pay-table tbody tr:last-child td { border-bottom: none; }
.pay-table tbody tr:hover td { background: rgba(0,0,0,.018); }

.type-section[data-type="New Niche"] .pay-table { border-color: #93c5fd; }
.type-section[data-type="Maintenance Fee"] .pay-table { border-color: #fcd34d; }
.pay-table tfoot td {
    padding: .5rem .75rem;
    font-weight: 700;
    background: #f8fafc;
    border-top: 2px solid #e2e8f0;
    font-family: 'DM Mono', monospace;
    font-size: .78rem;
}

/* ── OR CHIP ── */
.or-chip {
    font-family: 'DM Mono', monospace;
    font-size: .7rem;
    font-weight: 600;
    background: #f5f3ff;
    color: #7c3aed;
    padding: 2px 7px;
    border-radius: 5px;
    display: inline-block;
}

/* ── BALANCE PILL ── */
.bal-zero { color: #10b981; font-weight: 700; }
.bal-due  { color: #dc2626; font-weight: 700; }

/* ── GRAND TOTAL BOX ── */
.grand-total-box {
    background: linear-gradient(135deg, #1a2e4a, #234067);
    border-radius: 12px;
    padding: 1.25rem 1.5rem;
    display: grid;
    grid-template-columns: repeat(3, 1fr) 1.4fr;
    gap: 1rem;
    margin-top: 1.5rem;
    color: #fff;
}
.gt-cell .gt-label {
    font-size: .6rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .1em;
    opacity: .6;
    margin-bottom: .3rem;
}
.gt-cell .gt-amount {
    font-family: 'DM Mono', monospace;
    font-size: 1rem;
    font-weight: 700;
    line-height: 1;
}
.gt-cell.gt-balance .gt-amount {
    font-size: 1.25rem;
    color: <?= $grandBalance <= 0 ? '#34d399' : '#f87171' ?>;
}

/* ── STATUS TAG ── */
.status-tag {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: .25rem .75rem;
    border-radius: 20px;
    font-size: .7rem;
    font-weight: 700;
}

/* ── SIGNATURE STRIP ── */
.sig-strip {
    display: grid;
    grid-template-columns: 1fr 1fr 1fr;
    gap: 1.5rem;
    margin-top: 1.75rem;
    padding-top: 1.25rem;
    border-top: 1.5px dashed #cbd5e1;
}
.sig-block { text-align: center; }
.sig-line {
    width: 80%;
    border-bottom: 1.5px solid #334155;
    margin: 2.5rem auto .5rem;
}
.sig-label {
    font-size: .62rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .07em;
    color: #64748b;
}
.sig-role {
    font-size: .6rem;
    color: #94a3b8;
    margin-top: 2px;
}

/* ── FOOTER ── */
.doc-footer {
    background: #f8fafc;
    border-top: 1.5px solid #e2e8f0;
    padding: .75rem 2.5rem;
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-size: .63rem;
    color: #94a3b8;
}

/* ── PRINT BUTTON (screen only) ── */
.print-controls {
    position: fixed;
    top: 16px;
    right: 16px;
    z-index: 999;
    display: flex;
    gap: .5rem;
}
.print-btn {
    display: inline-flex;
    align-items: center;
    gap: .4rem;
    padding: .55rem 1.2rem;
    border-radius: 10px;
    font-size: .82rem;
    font-weight: 700;
    border: none;
    cursor: pointer;
    text-decoration: none;
    font-family: 'DM Sans', sans-serif;
    transition: all .2s;
}
.btn-print   { background: #1a2e4a; color: #fff; box-shadow: 0 4px 14px rgba(26,46,74,.35); }
.btn-print:hover { background: #234067; transform: translateY(-1px); }
.btn-back    { background: #fff; color: #475569; border: 1.5px solid #e2e8f0; }
.btn-back:hover { background: #f8fafc; }

/* ── PRINT STYLES ── */
@media print {
    html { font-size: 11.5px; }
    body { background: #fff; }
    .print-wrapper { margin: 0; border-radius: 0; box-shadow: none; max-width: 100%; }
    .print-controls { display: none !important; }
    .staff-notice { display: none !important; }
    .type-section { page-break-inside: avoid; }
    .grand-total-box { page-break-inside: avoid; }
    .sig-strip { page-break-inside: avoid; }
}
</style>
</head>
<body>

<!-- Print controls (screen only) -->
<div class="print-controls">
    <a href="payments_history.php" class="print-btn btn-back">← Back</a>
    <button class="print-btn btn-print" onclick="window.print()">🖨 Print / Save PDF</button>
</div>

<div class="print-wrapper">

    <!-- ── STAFF NOTICE (screen only) ── -->
    <div class="staff-notice">
        <span class="badge">Staff View</span>
        This is a read-only payment summary. Contact an administrator for corrections.
    </div>

    <!-- ── DOCUMENT HEADER ── -->
    <div class="doc-header">
        <div class="print-meta">
            Printed: <?= $printDate ?><br>
            By: <?= htmlspecialchars($staffUser) ?><br>
            Page 1 of 1
        </div>
        <div class="org-name"><?= htmlspecialchars($siteName) ?></div>
        <div class="doc-title">Payment Summary Report</div>
        <div class="doc-subtitle">All confirmed payment transactions — all types — for this record</div>
        <div class="official-badge">🏛 Official Document</div>
        <div class="staff-role-tag">📋 Staff Copy</div>
    </div>

    <!-- ── RECORD INFO ── -->
    <div class="record-panel">
        <div class="info-cell">
            <div class="label">Record Code</div>
            <div class="value code"><?= htmlspecialchars($record['record_code']) ?></div>
        </div>
        <div class="info-cell">
            <div class="label">Deceased Name</div>
            <div class="value"><?= htmlspecialchars($record['deceased_name']) ?></div>
        </div>
        <div class="info-cell">
            <div class="label">Location</div>
            <div class="value"><?= htmlspecialchars($locationDisplay) ?></div>
        </div>
        <div class="info-cell">
            <div class="label">Burial Date</div>
            <div class="value"><?= $record['burial_date'] ? date('M j, Y', strtotime($record['burial_date'])) : '—' ?></div>
        </div>
        <div class="info-cell">
            <div class="label">Payer Name</div>
            <div class="value"><?= htmlspecialchars($record['payer_name'] ?? '—') ?></div>
        </div>
        <div class="info-cell">
            <div class="label">Contact</div>
            <div class="value"><?= htmlspecialchars($record['payer_contact'] ?? '—') ?></div>
        </div>
        <div class="info-cell">
            <div class="label">Record Status</div>
            <div class="value">
                <?php $rs = $record['status'] ?? 'ACTIVE'; ?>
                <span class="status-tag" style="background:<?= match($rs) {
                    'PAID' => '#dcfce7', 'ACTIVE' => '#f0fdf4', 'DUE' => '#fef3c7',
                    'DELINQUENT' => '#fee2e2', 'FOR_PULLOUT' => '#1a0000',
                    default => '#f1f5f9'
                } ?>;color:<?= match($rs) {
                    'PAID' => '#166534', 'ACTIVE' => '#065f46', 'DUE' => '#78350f',
                    'DELINQUENT' => '#991b1b', 'FOR_PULLOUT' => '#fca5a5',
                    default => '#475569'
                } ?>;">
                    <?= htmlspecialchars($rs) ?>
                </span>
            </div>
        </div>
        <div class="info-cell">
            <div class="label">Last Payment</div>
            <div class="value"><?= !empty($record['last_payment_date']) ? date('M j, Y', strtotime($record['last_payment_date'])) : '—' ?></div>
        </div>
    </div>

    <!-- ── SUMMARY TILES ── -->
    <div class="summary-strip">
        <div class="sum-tile tile-niche">
            <div class="sum-label">🏛 Niche Balance</div>
            <div class="sum-amount">₱<?= number_format($nicheBal, 2) ?></div>
            <div class="sum-sub">Due: ₱<?= number_format($nicheDue,2) ?> · Paid: ₱<?= number_format($nichePaid,2) ?></div>
        </div>
        <div class="sum-tile tile-maint">
            <div class="sum-label">🔧 Maintenance Balance</div>
            <div class="sum-amount">₱<?= number_format($maintBal, 2) ?></div>
            <div class="sum-sub">Due: ₱<?= number_format($maintDue,2) ?> · Paid: ₱<?= number_format($maintPaid,2) ?></div>
        </div>
        <div class="sum-tile tile-exhume">
            <div class="sum-label">⚰ Exhume Balance</div>
            <div class="sum-amount">₱<?= number_format($exhumeBal, 2) ?></div>
            <div class="sum-sub">Due: ₱<?= number_format($exhumeDue,2) ?> · Paid: ₱<?= number_format($exhumePaid,2) ?></div>
        </div>
        <div class="sum-tile tile-total">
            <div class="sum-label">💰 Total Outstanding</div>
            <div class="sum-amount" style="color:<?= $grandBalance<=0 ? '#059669' : '#dc2626' ?>;">₱<?= number_format($grandBalance, 2) ?></div>
            <div class="sum-sub">Grand Paid: ₱<?= number_format($grandPaid,2) ?> · <?= $totals['total_count'] ?> transaction(s)</div>
        </div>
    </div>

    <!-- ── PAYMENT DETAIL SECTIONS ── -->
    <div class="doc-body">

        <?php if (empty($payments)): ?>
        <div style="text-align:center;padding:3rem;color:#94a3b8;">
            <div style="font-size:2rem;opacity:.25;margin-bottom:.75rem;">📭</div>
            No confirmed payments found for this record.
        </div>
        <?php else: ?>

        <?php foreach ($typeOrder as $type): ?>
        <?php if (empty($grouped[$type])) continue; ?>
        <?php
            $tc = $typeColors[$type] ?? ['bg'=>'#f8fafc','border'=>'#e2e8f0','text'=>'#475569','icon'=>'💳'];
            $typeRows = $grouped[$type];
            $typeTotal = array_sum(array_column($typeRows, 'amount'));
        ?>
        <div class="type-section" data-type="<?= htmlspecialchars($type) ?>">
            <div class="type-header" style="background:<?= $tc['bg'] ?>;border-color:<?= $tc['border'] ?>;color:<?= $tc['text'] ?>;">
                <span class="type-icon"><?= $tc['icon'] ?></span>
                <span class="type-title"><?= htmlspecialchars($type) ?></span>
                <span style="font-size:.7rem;opacity:.75;"><?= count($typeRows) ?> transaction(s)</span>
                <span class="type-total">₱<?= number_format($typeTotal, 2) ?> paid</span>
            </div>
            <table class="pay-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>OR Number</th>
                        <th>Payer</th>
                        <th>Coverage Year</th>
                        <th>Date Paid</th>
                        <th class="num">Amount Paid</th>
                        <th class="num">Balance Before</th>
                        <th class="num">Balance After</th>
                        <th>Remarks</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($typeRows as $i => $p): ?>
                    <tr>
                        <td style="color:#94a3b8;"><?= $i + 1 ?></td>
                        <td><span class="or-chip"><?= htmlspecialchars($p['or_number']) ?></span></td>
                        <td style="font-weight:500;"><?= htmlspecialchars($p['payer_name']) ?></td>
                        <td>📅 <?= htmlspecialchars($p['coverage_year'] ?? '—') ?></td>
                        <td><?= !empty($p['date_paid']) ? date('M j, Y', strtotime($p['date_paid'])) : '—' ?></td>
                        <td class="num" style="color:#059669;font-weight:700;">₱<?= number_format(floatval($p['amount']),2) ?></td>
                        <td class="num" style="color:#475569;">₱<?= number_format(floatval($p['balance_before']),2) ?></td>
                        <td class="num <?= floatval($p['balance_after'])<=0 ? 'bal-zero' : 'bal-due' ?>">
                            ₱<?= number_format(floatval($p['balance_after']),2) ?>
                            <?= floatval($p['balance_after'])<=0 ? ' ✅' : '' ?>
                        </td>
                        <td style="color:#64748b;font-size:.7rem;"><?= htmlspecialchars($p['remarks'] ?? '—') ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="5" style="color:#64748b;font-size:.72rem;font-weight:600;">
                            <?= htmlspecialchars($type) ?> Subtotal
                        </td>
                        <td class="num" style="color:#059669;">₱<?= number_format($typeTotal,2) ?></td>
                        <td colspan="3"></td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <?php endforeach; ?>

        <?php endif; ?>

        <!-- ── GRAND TOTAL BOX ── -->
        <div class="grand-total-box">
            <div class="gt-cell">
                <div class="gt-label">🏛 Niche Paid</div>
                <div class="gt-amount">₱<?= number_format($nichePaid,2) ?></div>
            </div>
            <div class="gt-cell">
                <div class="gt-label">🔧 Maintenance Paid</div>
                <div class="gt-amount">₱<?= number_format($maintPaid,2) ?></div>
            </div>
            <div class="gt-cell">
                <div class="gt-label">⚰ Exhume + Penalty</div>
                <div class="gt-amount">₱<?= number_format($exhumePaid + $penPaid,2) ?></div>
            </div>
            <div class="gt-cell gt-balance">
                <div class="gt-label">💰 Total Outstanding Balance</div>
                <div class="gt-amount">₱<?= number_format($grandBalance,2) ?><?= $grandBalance<=0 ? ' ✅' : '' ?></div>
            </div>
        </div>

        <!-- ── SIGNATURE STRIP ── -->
        <div class="sig-strip">
            <div class="sig-block">
                <div class="sig-line"></div>
                <div class="sig-label">Prepared By</div>
                <div class="sig-role">Cemetery Records Staff</div>
            </div>
            <div class="sig-block">
                <div class="sig-line"></div>
                <div class="sig-label">Verified By</div>
                <div class="sig-role">Records Officer</div>
            </div>
            <div class="sig-block">
                <div class="sig-line"></div>
                <div class="sig-label">Approved By</div>
                <div class="sig-role">LGU Administrator</div>
            </div>
        </div>

    </div>

    <!-- ── DOCUMENT FOOTER ── -->
    <div class="doc-footer">
        <span><?= htmlspecialchars($siteName) ?> — Payment Summary (Staff Copy)</span>
        <span>Record: <strong><?= htmlspecialchars($record['record_code']) ?></strong> · <?= htmlspecialchars($record['deceased_name']) ?></span>
        <span>Printed: <?= $printDate ?></span>
    </div>

</div><!-- /print-wrapper -->

<script>
// Auto-print if ?autoprint=1 in URL
if (new URLSearchParams(location.search).get('autoprint') === '1') {
    window.addEventListener('load', () => setTimeout(() => window.print(), 400));
}
</script>
</body>
</html>