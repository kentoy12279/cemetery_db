<?php
/**
 * Staff — View Record (Read-Only)
 * Detail view: deceased info, location, financials,
 * payment history, and monitoring status. No edit controls.
 *
 * Linked from:
 *  - all_records.php → staff_view.php?id=X
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';
require_once __DIR__ . '/../config/constants.php';

requireStaff();

$pageTitle = 'View Record';

// ── Validate ID ────────────────────────────────────────────────────────────
$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    setFlashMessage('danger', 'Invalid record ID.');
    header('Location: all_records.php');
    exit;
}

// Back URL
$from      = sanitize($_GET['from'] ?? '');
$backUrl   = ($from === 'payments_history.php') ? 'payments_history.php' : 'all_records.php';
$backLabel = ($from === 'payments_history.php') ? 'Payments History' : 'All Records';

global $db;

// ── Fetch main record ──────────────────────────────────────────────────────
$db->query("
    SELECT
        cr.*,
        COALESCE(cr.total_due,        0) AS niche_due,
        COALESCE(cr.maintenance_due,  0) AS maintenance_due,
        COALESCE(cr.exhume_due,       0) AS exhume_due
    FROM cemetery_records cr
    WHERE cr.id = :id
    LIMIT 1
");
$db->bind(':id', $id);
$record = $db->single();

if (!$record) {
    setFlashMessage('danger', 'Record not found.');
    header('Location: all_records.php');
    exit;
}

// ── Fetch all payments for this record ────────────────────────────────────
$db->query("
    SELECT
        p.id, p.or_number, p.amount, p.particulars,
        p.date_paid, p.payer_name, p.payer_contact,
        p.status, p.coverage_year,
        '' AS notes,
        p.created_at, p.updated_at,
        p.created_by
    FROM payments p
    WHERE p.record_id = :id
    ORDER BY p.created_at DESC
");
$db->bind(':id', $id);
$payments = $db->resultSet() ?: [];

// ── Payment summaries ──────────────────────────────────────────────────────
$nichePaid      = 0;
$maintPaid      = 0;
$exhumePaid     = 0;
$pendingCount   = 0;
$confirmedCount = 0;

foreach ($payments as $p) {
    if ($p['status'] === 'confirmed') {
        $confirmedCount++;
        $amt  = floatval($p['amount']);
        $part = strtolower($p['particulars'] ?? '');
        if (str_contains($part, 'niche'))     $nichePaid  += $amt;
        elseif (str_contains($part, 'maint')) $maintPaid  += $amt;
        elseif (str_contains($part, 'exhum')) $exhumePaid += $amt;
        else                                  $nichePaid  += $amt;
    }
    if ($p['status'] === 'pending') $pendingCount++;
}

$nicheDue  = floatval($record['niche_due']);
$maintDue  = floatval($record['maintenance_due']);
$exhumeDue = floatval($record['exhume_due']);
$totalDue  = $nicheDue + $maintDue + $exhumeDue;
$totalPaid = $nichePaid + $maintPaid + $exhumePaid;

$nicheBal  = max(0, $nicheDue  - $nichePaid);
$maintBal  = max(0, $maintDue  - $maintPaid);
$exhumeBal = max(0, $exhumeDue - $exhumePaid);
$totalBal  = $nicheBal + $maintBal + $exhumeBal;

// ── Monitoring logic ───────────────────────────────────────────────────────
$monitorStatus   = 'active';
$monitorMsg      = '';
$isPullout       = false;
$penaltyAmount   = 0;
$penaltyApply    = false;
$daysOverdue     = 0;
$daysUntilDue    = null;
$dueDateStr      = null;
$leaseExpiry     = null;
$overdueMaintYrs = 0;
$exhumNotice     = false;

$today    = new DateTime();
$todayStr = $today->format('Y-m-d');

// Pull-out check
$anchorDate = $record['burial_date'] ?? $record['date_of_death'] ?? null;
if (!empty($anchorDate)) {
    try {
        $anchor    = new DateTime($anchorDate);
        $diffYears = (int)$today->diff($anchor)->y;
        if ($diffYears >= 5 && $totalBal > 0) {
            $isPullout     = true;
            $monitorStatus = 'pullout';
            $monitorMsg    = "⚫ Critical: Buried {$diffYears} year(s) ago with outstanding balance of ₱" . number_format($totalBal, 2) . ". Status: PULL-OUT.";
        }
    } catch (\Exception $e) {}
}

// Overdue + penalty check
if (!$isPullout && $maintBal > 0 && !empty($record['burial_date'])) {
    $dueDateStr = date('Y-m-d', strtotime($record['burial_date'] . ' +1 year'));
    if ($todayStr > $dueDateStr) {
        $daysOverdue   = (int)$today->diff(new DateTime($dueDateStr))->days;
        $penaltyAmount = round($maintBal * 0.25, 2);
        $penaltyApply  = true;
        $monitorStatus = 'overdue';
        $monitorMsg    = "❌ Maintenance overdue since " . date('M j, Y', strtotime($dueDateStr)) . ". +25% penalty applies.";
    } else {
        $daysUntilDue = (int)$today->diff(new DateTime($dueDateStr))->days;
        if ($daysUntilDue <= 7) {
            $monitorStatus = 'due_soon';
            $monitorMsg    = "⚠️ Maintenance payment due in {$daysUntilDue} day(s) on " . date('M j, Y', strtotime($dueDateStr)) . ".";
        }
    }
}

// Exhume notice
$currentYear = (int)date('Y');
if (!empty($record['burial_date'])) {
    $leaseExpiry = date('Y-m-d', strtotime($record['burial_date'] . ' +5 years'));
    if ($leaseExpiry < $todayStr) {
        $expiryYear = (int)date('Y', strtotime($leaseExpiry));
        $db->query("SELECT DISTINCT coverage_year FROM payments
                    WHERE record_id = :id AND particulars = 'Maintenance Fee' AND status = 'confirmed'");
        $db->bind(':id', $id);
        $paidYears = array_column($db->resultSet() ?: [], 'coverage_year');
        for ($y = $expiryYear; $y < $currentYear; $y++) {
            if (!in_array($y, $paidYears)) $overdueMaintYrs++;
        }
        if ($overdueMaintYrs >= 3 || $isPullout || $exhumeDue > 0) $exhumNotice = true;
    }
}
if (($record['status'] ?? '') === 'FOR_PULLOUT') $exhumNotice = true;

// Final display status
if ($isPullout) {
    $displayStatus = 'Pull-Out';
    $statusClass   = 'ds-pullout';
} elseif ($exhumNotice && $exhumeBal > 0) {
    $displayStatus = 'For Exhume Notice';
    $statusClass   = 'ds-exhume';
} elseif ($monitorStatus === 'overdue') {
    $displayStatus = 'Maint. Overdue';
    $statusClass   = 'ds-overdue';
} elseif ($monitorStatus === 'due_soon') {
    $displayStatus = 'Due Soon';
    $statusClass   = 'ds-due-soon';
} elseif ($totalBal <= 0 && $totalPaid > 0) {
    $displayStatus = 'Fully Paid';
    $statusClass   = 'ds-paid';
} elseif ($totalPaid > 0) {
    $displayStatus = 'Partial';
    $statusClass   = 'ds-partial';
} else {
    $displayStatus = 'Unpaid';
    $statusClass   = 'ds-unpaid';
}

// Location string
$locationParts = [];
if ($record['block']) $locationParts[] = 'Block ' . $record['block'];
if ($record['lot'])   $locationParts[] = 'Lot '   . $record['lot'];
if ($record['layer']) $locationParts[] = 'Layer '  . $record['layer'];
$locationStr = implode(', ', $locationParts) ?: 'TBD';
$graveType   = (!empty($record['layer']) && $record['layer'] > 0) ? 'Layer' : 'Floor';

$isArchived  = (bool)($record['is_locked'] ?? 0);

$progressPct = $totalDue > 0 ? min(100, round(($totalPaid / $totalDue) * 100)) : 0;
?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<style>
@import url('https://fonts.googleapis.com/css2?family=DM+Serif+Display&family=DM+Sans:wght@300;400;500;600;700&family=JetBrains+Mono:wght@400;600&display=swap');

:root {
    --vr-navy:    #0d1b2a;
    --vr-ink:     #1c2e40;
    --vr-steel:   #2e4a62;
    --vr-mid:     #5c7a94;
    --vr-sub:     #8fa8bc;
    --vr-border:  #dde6ed;
    --vr-bg:      #f0f4f8;
    --vr-surface: #ffffff;
    --vr-green:   #059669;
    --vr-red:     #dc2626;
    --vr-amber:   #d97706;
    --vr-blue:    #2563eb;
    --vr-violet:  #7c3aed;
    --vr-radius:  14px;
    --vr-shadow:  0 2px 16px rgba(13,27,42,.09);
}

*, *::before, *::after { box-sizing: border-box; }

.vr-wrap {
    font-family: 'DM Sans', sans-serif;
    background: var(--vr-bg);
    min-height: 100vh;
    padding-bottom: 60px;
}

/* ── BACK BAR ── */
.vr-topbar {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 22px;
    flex-wrap: wrap;
}
.vr-back {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    font-size: .82rem;
    font-weight: 600;
    color: var(--vr-steel);
    text-decoration: none;
    padding: 7px 14px;
    border-radius: 9px;
    border: 1px solid var(--vr-border);
    background: var(--vr-surface);
    transition: all .18s;
}
.vr-back:hover {
    background: var(--vr-navy);
    color: #fff;
    border-color: var(--vr-navy);
    text-decoration: none;
}

/* Staff-only quick-action buttons in topbar */
.vr-action-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: .82rem;
    font-weight: 600;
    padding: 7px 14px;
    border-radius: 9px;
    border: none;
    text-decoration: none;
    transition: all .18s;
    cursor: pointer;
}
.vr-action-btn:hover { filter: brightness(.9); text-decoration: none; }
.vr-btn-pay   { background: #d1fae5; color: #065f46; }
.vr-btn-print { background: #fef3c7; color: #92400e; }

/* Staff read-only notice */
.vr-staff-notice {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: .75rem;
    font-weight: 600;
    color: #7c3aed;
    background: #f5f3ff;
    border: 1px solid #c4b5fd;
    padding: 5px 12px;
    border-radius: 8px;
    margin-left: auto;
}

/* ── HERO HEADER ── */
.vr-hero {
    background: linear-gradient(135deg, #0d1b2a 0%, #1a3550 55%, #0d2640 100%);
    border-radius: 18px;
    padding: 28px 32px;
    margin-bottom: 24px;
    position: relative;
    overflow: hidden;
    box-shadow: 0 8px 32px rgba(13,27,42,.28);
}
.vr-hero::before {
    content: '';
    position: absolute;
    top: -60px; right: -60px;
    width: 260px; height: 260px;
    border-radius: 50%;
    background: rgba(124,58,237,.12);
    pointer-events: none;
}
.vr-hero::after {
    content: '';
    position: absolute;
    bottom: -40px; left: 40%;
    width: 180px; height: 180px;
    border-radius: 50%;
    background: rgba(124,58,237,.07);
    pointer-events: none;
}
.vr-hero-inner {
    position: relative;
    z-index: 1;
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 20px;
}
.vr-hero-icon {
    width: 52px; height: 52px;
    background: rgba(255,255,255,.1);
    border-radius: 14px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.5rem;
    margin-bottom: 14px;
    border: 1px solid rgba(255,255,255,.15);
}
.vr-hero-name {
    font-family: 'DM Serif Display', serif;
    font-size: 2rem;
    color: #fff;
    margin: 0 0 6px;
    line-height: 1.15;
    letter-spacing: -.01em;
}
.vr-hero-code {
    font-family: 'JetBrains Mono', monospace;
    font-size: .85rem;
    color: rgba(255,255,255,.6);
    background: rgba(255,255,255,.08);
    padding: 4px 12px;
    border-radius: 6px;
    display: inline-block;
    margin-bottom: 14px;
    border: 1px solid rgba(255,255,255,.12);
}
.vr-hero-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-top: 4px;
}
.vr-hero-chip {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    font-size: .75rem;
    font-weight: 500;
    color: rgba(255,255,255,.75);
    background: rgba(255,255,255,.09);
    border: 1px solid rgba(255,255,255,.14);
    padding: 4px 12px;
    border-radius: 20px;
}
.vr-hero-right {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 10px;
}
.vr-archived-banner {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    background: rgba(251,191,36,.18);
    border: 1.5px solid rgba(251,191,36,.4);
    color: #fbbf24;
    font-size: .78rem;
    font-weight: 700;
    padding: 7px 16px;
    border-radius: 10px;
    letter-spacing: .04em;
}

/* ── STATUS BADGES ── */
.ds-badge {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    font-size: .8rem;
    font-weight: 700;
    padding: 6px 16px;
    border-radius: 20px;
    letter-spacing: .03em;
}
.ds-paid     { background: #dcfce7; color: #166534; }
.ds-partial  { background: #fef9c3; color: #92400e; }
.ds-overdue  { background: #fee2e2; color: #991b1b; }
.ds-exhume   { background: #dc2626; color: #fff; }
.ds-pullout  { background: #1a0000; color: #fca5a5; border: 1px solid #7f1d1d; }
.ds-due-soon { background: #fef3c7; color: #78350f; }
.ds-unpaid   { background: #f1f5f9; color: #475569; }

/* ── MONITOR ALERT BOX ── */
.vr-monitor-alert {
    border-radius: 12px;
    padding: 12px 18px;
    font-size: .82rem;
    font-weight: 500;
    margin-bottom: 20px;
    display: flex;
    align-items: flex-start;
    gap: 10px;
    border: 1.5px solid transparent;
}
.ma-pullout  { background: #1a0000; color: #fca5a5; border-color: #7f1d1d; }
.ma-overdue  { background: #fff7ed; color: #7c2d12; border-color: #fed7aa; }
.ma-due_soon { background: #fefce8; color: #713f12; border-color: #fde68a; }
.ma-exhume   { background: #fff1f2; color: #881337; border-color: #fecdd3; }

/* ── GRID LAYOUT ── */
.vr-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 20px;
    margin-bottom: 20px;
}
@media (max-width: 900px) { .vr-grid { grid-template-columns: 1fr; } }

/* ── CARDS ── */
.vr-card {
    background: var(--vr-surface);
    border-radius: var(--vr-radius);
    border: 1px solid var(--vr-border);
    box-shadow: var(--vr-shadow);
    overflow: hidden;
}
.vr-card-head {
    display: flex;
    align-items: center;
    gap: 9px;
    padding: 14px 20px;
    border-bottom: 1px solid #f0f4f8;
    background: #fafbfc;
}
.vr-card-head-icon {
    width: 30px; height: 30px;
    border-radius: 8px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: .9rem;
    flex-shrink: 0;
}
.icon-blue   { background: #dbeafe; color: #1d4ed8; }
.icon-green  { background: #dcfce7; color: #166534; }
.icon-amber  { background: #fef3c7; color: #92400e; }
.icon-violet { background: #f5f3ff; color: #6d28d9; }
.icon-navy   { background: #e0e7ff; color: #3730a3; }
.vr-card-title {
    font-size: .85rem;
    font-weight: 700;
    color: var(--vr-ink);
    margin: 0;
}
.vr-card-body { padding: 20px; }

/* ── INFO ROWS ── */
.info-row {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 12px;
    padding: 9px 0;
    border-bottom: 1px solid #f4f6f9;
}
.info-row:last-child { border-bottom: none; padding-bottom: 0; }
.info-label {
    font-size: .72rem;
    font-weight: 700;
    color: var(--vr-sub);
    text-transform: uppercase;
    letter-spacing: .06em;
    white-space: nowrap;
    flex-shrink: 0;
    min-width: 120px;
}
.info-value {
    font-size: .83rem;
    font-weight: 500;
    color: var(--vr-ink);
    text-align: right;
    word-break: break-word;
}
.info-value.mono   { font-family: 'JetBrains Mono', monospace; font-size: .8rem; }
.info-value.strong { font-weight: 700; color: var(--vr-navy); }
.info-na { color: #cbd5e1; font-style: italic; }

/* ── LOCATION VISUAL ── */
.location-card {
    background: linear-gradient(135deg, #1e3a5f, #0d2640);
    border-radius: 12px;
    padding: 20px;
    text-align: center;
    color: #fff;
    position: relative;
    overflow: hidden;
}
.location-card::before {
    content: '🏛';
    position: absolute;
    top: 10px; right: 14px;
    font-size: 2.5rem;
    opacity: .12;
}
.location-block-label {
    font-size: .65rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .1em;
    color: rgba(255,255,255,.5);
    margin-bottom: 6px;
}
.location-block-value {
    font-family: 'JetBrains Mono', monospace;
    font-size: 1.6rem;
    font-weight: 700;
    color: #fff;
    line-height: 1;
    margin-bottom: 14px;
}
.location-grid {
    display: grid;
    grid-template-columns: 1fr 1fr 1fr;
    gap: 10px;
    margin-top: 10px;
}
.loc-cell {
    background: rgba(255,255,255,.1);
    border-radius: 9px;
    padding: 8px 6px;
    border: 1px solid rgba(255,255,255,.15);
}
.loc-cell-label {
    font-size: .6rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .08em;
    color: rgba(255,255,255,.5);
    margin-bottom: 4px;
}
.loc-cell-value {
    font-family: 'JetBrains Mono', monospace;
    font-size: 1.1rem;
    font-weight: 700;
    color: #fff;
}

/* ── FINANCIAL SUMMARY ── */
.fin-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 12px;
    margin-bottom: 16px;
}
@media (max-width: 600px) { .fin-grid { grid-template-columns: 1fr 1fr; } }
.fin-cell {
    background: #f8fafc;
    border-radius: 10px;
    padding: 14px 12px;
    border: 1.5px solid var(--vr-border);
    text-align: center;
}
.fin-cell-label {
    font-size: .67rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .07em;
    color: var(--vr-sub);
    margin-bottom: 6px;
}
.fin-cell-amount {
    font-family: 'JetBrains Mono', monospace;
    font-size: 1.05rem;
    font-weight: 700;
    color: var(--vr-navy);
    white-space: nowrap;
}
.fin-cell-amount.positive { color: var(--vr-green); }
.fin-cell-amount.negative { color: var(--vr-red); }
.fin-cell-amount.zero     { color: #94a3b8; }
.fin-cell-sub { font-size: .65rem; color: var(--vr-sub); margin-top: 4px; }

/* Progress bar */
.fin-progress-wrap { margin-top: 4px; }
.fin-progress-label {
    display: flex;
    justify-content: space-between;
    font-size: .72rem;
    font-weight: 600;
    color: var(--vr-mid);
    margin-bottom: 6px;
}
.fin-progress-track {
    height: 8px;
    background: #e2e8f0;
    border-radius: 20px;
    overflow: hidden;
}
.fin-progress-bar {
    height: 100%;
    border-radius: 20px;
    transition: width .6s ease;
}
.fin-progress-bar.full { background: linear-gradient(90deg, #059669, #10b981); }
.fin-progress-bar.warn { background: linear-gradient(90deg, #d97706, #f59e0b); }
.fin-progress-bar.crit { background: linear-gradient(90deg, #dc2626, #ef4444); }

/* Penalty box */
.penalty-box {
    background: #fff7ed;
    border: 1.5px solid #fed7aa;
    border-radius: 10px;
    padding: 12px 16px;
    margin-top: 14px;
    display: flex;
    align-items: center;
    gap: 10px;
    font-size: .8rem;
}
.penalty-box .penalty-icon   { font-size: 1.2rem; flex-shrink: 0; }
.penalty-box .penalty-details { flex: 1; }
.penalty-box .penalty-total {
    font-family: 'JetBrains Mono', monospace;
    font-size: 1rem;
    font-weight: 700;
    color: #c2410c;
}

/* ── PAYMENTS TABLE ── */
.pay-table {
    width: 100%;
    border-collapse: collapse;
    font-size: .78rem;
}
.pay-table thead th {
    font-size: .64rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .07em;
    color: #94a3b8;
    background: #f8fafc;
    padding: 10px 14px;
    border-bottom: 2px solid #e8eaf0;
    white-space: nowrap;
}
.pay-table tbody td {
    padding: 10px 14px;
    border-bottom: 1px solid #f1f5f9;
    vertical-align: middle;
    color: #374151;
}
.pay-table tbody tr:last-child td { border-bottom: none; }
.pay-table tbody tr:hover td { background: #fafbff; }

.or-chip {
    font-family: 'JetBrains Mono', monospace;
    font-size: .72rem;
    font-weight: 600;
    color: #7c3aed;
    background: #f5f3ff;
    padding: 2px 8px;
    border-radius: 5px;
}
.amount-chip {
    font-family: 'JetBrains Mono', monospace;
    font-size: .82rem;
    font-weight: 700;
    color: var(--vr-navy);
}
.pay-status-chip {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: .65rem;
    font-weight: 700;
    padding: 2px 9px;
    border-radius: 20px;
    white-space: nowrap;
}
.psc-confirmed { background: #dcfce7; color: #166534; }
.psc-pending   { background: #fef3c7; color: #92400e; }
.psc-rejected  { background: #fee2e2; color: #991b1b; }
.psc-cancelled { background: #f1f5f9; color: #64748b; }
.part-chip {
    font-size: .68rem;
    font-weight: 600;
    padding: 2px 8px;
    border-radius: 6px;
    background: #dbeafe;
    color: #1e40af;
    white-space: nowrap;
}
.pay-empty {
    text-align: center;
    padding: 40px 20px;
    color: #94a3b8;
}
.pay-empty i { font-size: 2rem; display: block; margin-bottom: 8px; opacity: .4; }

/* ── RESPONSIVE ── */
@media (max-width: 768px) {
    .vr-hero       { padding: 20px 18px; }
    .vr-hero-name  { font-size: 1.45rem; }
    .fin-grid      { grid-template-columns: 1fr 1fr; }
    .location-grid { grid-template-columns: 1fr 1fr; }
    .info-label    { min-width: 90px; }
    .vr-staff-notice { margin-left: 0; }
}
</style>

<div class="vr-wrap">
<div class="container-fluid px-3 px-md-4 pt-3">

<!-- Top Bar: Back + Quick Actions + Staff Notice -->
<div class="vr-topbar">
    <a href="<?= htmlspecialchars($backUrl) ?>" class="vr-back">
        <i class="bi bi-arrow-left"></i> Back to <?= htmlspecialchars($backLabel) ?>
    </a>
    <?php if (!$isArchived): ?>
    <a href="add_payment.php?record_id=<?= (int)$id ?>" class="vr-action-btn vr-btn-pay">
        <i class="bi bi-plus-circle-fill"></i> Add Payment
    </a>
    <a href="print_receipt.php?record_id=<?= (int)$id ?>" class="vr-action-btn vr-btn-print" target="_blank">
        <i class="bi bi-printer-fill"></i> Print Receipt
    </a>
    <?php endif; ?>
    <div class="vr-staff-notice">
        <i class="bi bi-eye-fill"></i> View Only — Contact Admin to edit this record
    </div>
</div>

<!-- Monitor Alert -->
<?php if (!empty($monitorMsg)): ?>
<div class="vr-monitor-alert ma-<?= htmlspecialchars($monitorStatus) ?>">
    <i class="bi bi-exclamation-triangle-fill" style="font-size:1.1rem;flex-shrink:0;margin-top:1px;"></i>
    <div>
        <strong>LGU Monitoring Alert:</strong> <?= htmlspecialchars($monitorMsg) ?>
        <?php if ($penaltyApply): ?>
        <br><span style="font-size:.75rem;margin-top:3px;display:inline-block;">
            💰 Base: ₱<?= number_format($maintBal, 2) ?> &nbsp;+&nbsp;
            ⚠ Penalty: ₱<?= number_format($penaltyAmount, 2) ?> &nbsp;=&nbsp;
            <strong>Total Payable: ₱<?= number_format($maintBal + $penaltyAmount, 2) ?></strong>
        </span>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<!-- Hero Header -->
<div class="vr-hero">
    <div class="vr-hero-inner">
        <div class="vr-hero-left">
            <div class="vr-hero-icon">⚰</div>
            <h1 class="vr-hero-name"><?= htmlspecialchars($record['deceased_name']) ?></h1>
            <div class="vr-hero-code"><?= htmlspecialchars($record['record_code']) ?></div>
            <div class="vr-hero-meta">
                <?php if (!empty($record['date_of_death'])): ?>
                <span class="vr-hero-chip">
                    <i class="bi bi-calendar3"></i>
                    Died <?= date('M j, Y', strtotime($record['date_of_death'])) ?>
                </span>
                <?php endif; ?>
                <?php if (!empty($record['burial_date'])): ?>
                <span class="vr-hero-chip">
                    <i class="bi bi-geo-alt"></i>
                    Buried <?= date('M j, Y', strtotime($record['burial_date'])) ?>
                </span>
                <?php endif; ?>
                <span class="vr-hero-chip">
                    <i class="bi bi-grid-3x3"></i>
                    <?= htmlspecialchars($locationStr) ?>
                </span>
                <span class="vr-hero-chip">
                    <i class="bi bi-layers"></i>
                    <?= htmlspecialchars($graveType) ?>
                </span>
            </div>
        </div>
        <div class="vr-hero-right">
            <?php if ($isArchived): ?>
            <div class="vr-archived-banner">
                <i class="bi bi-lock-fill"></i> ARCHIVED RECORD
            </div>
            <?php endif; ?>
            <span class="ds-badge <?= $statusClass ?>">
                <?php
                $statusIcon = match($statusClass) {
                    'ds-paid'     => '🟢',
                    'ds-partial'  => '🟡',
                    'ds-overdue'  => '🔴',
                    'ds-exhume'   => '⚰',
                    'ds-pullout'  => '⚫',
                    'ds-due-soon' => '⚠️',
                    default       => '⬜',
                };
                echo $statusIcon . ' ' . htmlspecialchars($displayStatus);
                ?>
            </span>
            <div style="text-align:right;margin-top:6px;">
                <div style="font-size:.7rem;color:rgba(255,255,255,.45);margin-bottom:3px;">Total Balance</div>
                <div style="font-family:'JetBrains Mono',monospace;font-size:1.6rem;font-weight:700;
                            color:<?= $totalBal > 0 ? '#fca5a5' : '#6ee7b7' ?>;">
                    ₱<?= number_format($totalBal, 2) ?>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ── ROW 1: Deceased Info + Grave Location ── -->
<div class="vr-grid">

    <!-- Deceased Information -->
    <div class="vr-card">
        <div class="vr-card-head">
            <div class="vr-card-head-icon icon-blue"><i class="bi bi-person-fill"></i></div>
            <h6 class="vr-card-title">Deceased Information</h6>
        </div>
        <div class="vr-card-body">
            <div class="info-row">
                <span class="info-label">Full Name</span>
                <span class="info-value strong"><?= htmlspecialchars($record['deceased_name']) ?></span>
            </div>
            <div class="info-row">
                <span class="info-label">Address</span>
                <span class="info-value"><?= !empty($record['address']) ? htmlspecialchars($record['address']) : '<span class="info-na">Not provided</span>' ?></span>
            </div>
            <div class="info-row">
                <span class="info-label">Date of Death</span>
                <span class="info-value">
                    <?= !empty($record['date_of_death'])
                        ? date('F j, Y', strtotime($record['date_of_death']))
                        : '<span class="info-na">Not recorded</span>' ?>
                </span>
            </div>
            <div class="info-row">
                <span class="info-label">Burial Date</span>
                <span class="info-value">
                    <?= !empty($record['burial_date'])
                        ? date('F j, Y', strtotime($record['burial_date']))
                        : '<span class="info-na">Not recorded</span>' ?>
                </span>
            </div>
            <?php if (!empty($leaseExpiry)): ?>
            <div class="info-row">
                <span class="info-label">Lease Expiry</span>
                <span class="info-value" style="<?= $leaseExpiry < $todayStr ? 'color:#dc2626;font-weight:700;' : '' ?>">
                    <?= date('F j, Y', strtotime($leaseExpiry)) ?>
                    <?= $leaseExpiry < $todayStr ? ' <small style="font-size:.68rem;">(Expired)</small>' : '' ?>
                </span>
            </div>
            <?php endif; ?>
            <div class="info-row">
                <span class="info-label">Particulars</span>
                <span class="info-value"><?= !empty($record['particulars']) ? htmlspecialchars($record['particulars']) : '<span class="info-na">Burial Fee</span>' ?></span>
            </div>
            <div class="info-row">
                <span class="info-label">Record Status</span>
                <span class="info-value">
                    <?php
                    $rs = strtoupper($record['status'] ?? '');
                    $rsLabel = match($rs) {
                        'ACTIVE'      => ['🟢', 'Active',       '#d1fae5', '#065f46'],
                        'DUE'         => ['🟡', 'Due',          '#fef3c7', '#92400e'],
                        'DELINQUENT'  => ['🔴', 'Delinquent',   '#fee2e2', '#991b1b'],
                        'FOR_PULLOUT' => ['⚫', 'For Pull-Out', '#f1f5f9', '#475569'],
                        'PAID'        => ['💙', 'Paid',         '#dbeafe', '#1e40af'],
                        default       => ['⬜', ucfirst(strtolower($record['status'] ?? 'Unknown')), '#f1f5f9', '#64748b'],
                    };
                    ?>
                    <span style="display:inline-flex;align-items:center;gap:5px;font-size:.72rem;font-weight:700;
                                 background:<?= $rsLabel[2] ?>;color:<?= $rsLabel[3] ?>;
                                 padding:3px 10px;border-radius:20px;">
                        <?= $rsLabel[0] ?> <?= $rsLabel[1] ?>
                    </span>
                </span>
            </div>
        </div>
    </div>

    <!-- Grave Location -->
    <div class="vr-card">
        <div class="vr-card-head">
            <div class="vr-card-head-icon icon-navy"><i class="bi bi-geo-alt-fill"></i></div>
            <h6 class="vr-card-title">Grave Location</h6>
        </div>
        <div class="vr-card-body">
            <div class="location-card">
                <div class="location-block-label">Cemetery Plot</div>
                <div class="location-block-value"><?= htmlspecialchars($locationStr) ?></div>
                <div class="location-grid">
                    <div class="loc-cell">
                        <div class="loc-cell-label">Block</div>
                        <div class="loc-cell-value"><?= !empty($record['block']) ? htmlspecialchars($record['block']) : '—' ?></div>
                    </div>
                    <div class="loc-cell">
                        <div class="loc-cell-label">Lot</div>
                        <div class="loc-cell-value"><?= !empty($record['lot']) ? htmlspecialchars($record['lot']) : '—' ?></div>
                    </div>
                    <div class="loc-cell">
                        <div class="loc-cell-label">Layer</div>
                        <div class="loc-cell-value"><?= !empty($record['layer']) ? htmlspecialchars($record['layer']) : '—' ?></div>
                    </div>
                </div>
            </div>
            <div style="margin-top:16px;">
                <div class="info-row">
                    <span class="info-label">Grave Type</span>
                    <span class="info-value">
                        <span style="background:#e0f2fe;color:#0369a1;font-size:.72rem;font-weight:700;
                                     padding:2px 10px;border-radius:20px;">
                            <?= htmlspecialchars($graveType) ?>
                        </span>
                    </span>
                </div>
                <?php if ($isArchived && !empty($record['lock_reason'])): ?>
                <div class="info-row">
                    <span class="info-label">Archive Reason</span>
                    <span class="info-value" style="color:#92400e;"><?= htmlspecialchars($record['lock_reason']) ?></span>
                </div>
                <?php endif; ?>
                <?php if ($isArchived && !empty($record['locked_at'])): ?>
                <div class="info-row">
                    <span class="info-label">Archived At</span>
                    <span class="info-value mono"><?= date('M j, Y g:i A', strtotime($record['locked_at'])) ?></span>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- ── ROW 2: Payer Info + Financial Summary ── -->
<div class="vr-grid">

    <!-- Payer / Contact -->
    <div class="vr-card">
        <div class="vr-card-head">
            <div class="vr-card-head-icon icon-violet"><i class="bi bi-person-badge-fill"></i></div>
            <h6 class="vr-card-title">Payer / Responsible Party</h6>
        </div>
        <div class="vr-card-body">
            <div class="info-row">
                <span class="info-label">Payer Name</span>
                <span class="info-value strong"><?= !empty($record['payer_name']) ? htmlspecialchars($record['payer_name']) : '<span class="info-na">Not set</span>' ?></span>
            </div>
            <div class="info-row">
                <span class="info-label">Contact #</span>
                <span class="info-value mono">
                    <?= !empty($record['payer_contact'])
                        ? htmlspecialchars($record['payer_contact'])
                        : '<span class="info-na">Not provided</span>' ?>
                </span>
            </div>
            <div class="info-row">
                <span class="info-label">Email</span>
                <span class="info-value">
                    <?php if (!empty($record['email'])): ?>
                    <a href="mailto:<?= htmlspecialchars($record['email']) ?>" style="color:#2563eb;font-size:.82rem;">
                        <?= htmlspecialchars($record['email']) ?>
                    </a>
                    <?php else: ?>
                    <span class="info-na">Not provided</span>
                    <?php endif; ?>
                </span>
            </div>
            <div class="info-row">
                <span class="info-label">Confirmed Pmts</span>
                <span class="info-value">
                    <span style="background:#dbeafe;color:#1e40af;font-size:.72rem;font-weight:700;
                                 padding:2px 9px;border-radius:20px;">
                        <?= $confirmedCount ?> payment<?= $confirmedCount !== 1 ? 's' : '' ?>
                    </span>
                </span>
            </div>
            <?php if ($pendingCount > 0): ?>
            <div class="info-row">
                <span class="info-label">Pending</span>
                <span class="info-value">
                    <span style="background:#fef3c7;color:#92400e;font-size:.72rem;font-weight:700;
                                 padding:2px 9px;border-radius:20px;display:inline-flex;align-items:center;gap:4px;">
                        <span style="display:inline-block;width:6px;height:6px;background:#f59e0b;border-radius:50%;"></span>
                        <?= $pendingCount ?> pending review
                    </span>
                </span>
            </div>
            <?php endif; ?>
            <?php if (!empty($record['last_payment_date'])): ?>
            <div class="info-row">
                <span class="info-label">Last Payment</span>
                <span class="info-value mono"><?= date('M j, Y', strtotime($record['last_payment_date'])) ?></span>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Financial Summary -->
    <div class="vr-card">
        <div class="vr-card-head">
            <div class="vr-card-head-icon icon-green"><i class="bi bi-cash-coin"></i></div>
            <h6 class="vr-card-title">Financial Summary</h6>
        </div>
        <div class="vr-card-body">
            <div class="fin-grid">
                <div class="fin-cell">
                    <div class="fin-cell-label">🏛 Niche</div>
                    <div class="fin-cell-amount <?= $nicheBal <= 0 ? 'positive' : '' ?>">
                        ₱<?= number_format($nicheBal, 2) ?>
                    </div>
                    <div class="fin-cell-sub">Balance</div>
                    <div class="fin-cell-sub" style="margin-top:2px;">
                        Due ₱<?= number_format($nicheDue, 2) ?> · Paid ₱<?= number_format($nichePaid, 2) ?>
                    </div>
                </div>
                <div class="fin-cell">
                    <div class="fin-cell-label">🔧 Maint.</div>
                    <div class="fin-cell-amount <?= $maintBal <= 0 ? 'positive' : ($penaltyApply ? 'negative' : '') ?>">
                        ₱<?= number_format($maintBal, 2) ?>
                    </div>
                    <div class="fin-cell-sub">Balance</div>
                    <div class="fin-cell-sub" style="margin-top:2px;">
                        Due ₱<?= number_format($maintDue, 2) ?> · Paid ₱<?= number_format($maintPaid, 2) ?>
                    </div>
                </div>
                <div class="fin-cell">
                    <div class="fin-cell-label">⚰ Exhume</div>
                    <?php if ($exhumeDue > 0): ?>
                    <div class="fin-cell-amount <?= $exhumeBal <= 0 ? 'positive' : 'negative' ?>">
                        ₱<?= number_format($exhumeBal, 2) ?>
                    </div>
                    <div class="fin-cell-sub">Balance</div>
                    <div class="fin-cell-sub" style="margin-top:2px;">
                        Due ₱<?= number_format($exhumeDue, 2) ?> · Paid ₱<?= number_format($exhumePaid, 2) ?>
                    </div>
                    <?php elseif ($exhumNotice): ?>
                    <div class="fin-cell-amount negative" style="font-size:.8rem;">Notice</div>
                    <div class="fin-cell-sub">Fee not set</div>
                    <?php else: ?>
                    <div class="fin-cell-amount zero">—</div>
                    <div class="fin-cell-sub">Not applicable</div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="fin-progress-wrap">
                <div class="fin-progress-label">
                    <span>Payment Progress</span>
                    <span><?= $progressPct ?>%</span>
                </div>
                <div class="fin-progress-track">
                    <?php
                    $barClass = 'full';
                    if ($progressPct < 50)      $barClass = 'crit';
                    elseif ($progressPct < 100) $barClass = 'warn';
                    ?>
                    <div class="fin-progress-bar <?= $barClass ?>" style="width:<?= $progressPct ?>%;"></div>
                </div>
                <div style="display:flex;justify-content:space-between;font-size:.68rem;color:#94a3b8;margin-top:5px;">
                    <span>Total Paid: ₱<?= number_format($totalPaid, 2) ?></span>
                    <span>Total Due: ₱<?= number_format($totalDue, 2) ?></span>
                </div>
            </div>

            <?php if ($penaltyApply && $penaltyAmount > 0): ?>
            <div class="penalty-box">
                <span class="penalty-icon">⚠️</span>
                <div class="penalty-details">
                    <div style="font-size:.73rem;font-weight:700;color:#c2410c;margin-bottom:4px;">25% Late Penalty Applicable</div>
                    <div style="font-size:.72rem;color:#7c2d12;">
                        Maintenance Balance ₱<?= number_format($maintBal, 2) ?> + Penalty ₱<?= number_format($penaltyAmount, 2) ?>
                    </div>
                </div>
                <div class="penalty-total">₱<?= number_format($maintBal + $penaltyAmount, 2) ?></div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- ── ROW 3: Payment History ── -->
<div class="vr-card" style="margin-bottom:20px;">
    <div class="vr-card-head">
        <div class="vr-card-head-icon icon-green"><i class="bi bi-receipt"></i></div>
        <h6 class="vr-card-title">
            Payment History
            <span style="background:#f0f4ff;color:#6366f1;font-size:.65rem;font-weight:700;
                         padding:2px 9px;border-radius:20px;margin-left:6px;">
                <?= count($payments) ?> record<?= count($payments) !== 1 ? 's' : '' ?>
            </span>
            <?php if ($pendingCount > 0): ?>
            <span style="background:#fef3c7;color:#92400e;font-size:.65rem;font-weight:700;
                         padding:2px 9px;border-radius:20px;margin-left:4px;">
                <?= $pendingCount ?> pending
            </span>
            <?php endif; ?>
        </h6>
    </div>

    <div style="overflow-x:auto;">
        <table class="pay-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>OR Number</th>
                    <th>Date Paid</th>
                    <th>Amount</th>
                    <th>Type</th>
                    <th>Payer</th>
                    <th>Coverage Yr</th>
                    <th>Status</th>
                    <th>Recorded</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($payments)): ?>
                    <?php foreach ($payments as $i => $p): ?>
                    <tr style="<?= $p['status'] === 'pending' ? 'background:#fffdf0;' : '' ?>
                                <?= in_array($p['status'], ['rejected','cancelled']) ? 'opacity:.55;' : '' ?>">
                        <td style="color:#94a3b8;font-size:.72rem;"><?= $i + 1 ?></td>
                        <td>
                            <?php if (!empty($p['or_number'])): ?>
                            <span class="or-chip"><?= htmlspecialchars($p['or_number']) ?></span>
                            <?php else: ?>
                            <span style="color:#cbd5e1;font-size:.72rem;">—</span>
                            <?php endif; ?>
                        </td>
                        <td style="font-size:.77rem;white-space:nowrap;">
                            <?= !empty($p['date_paid'])
                                ? date('M j, Y', strtotime($p['date_paid']))
                                : '<span style="color:#cbd5e1;">—</span>' ?>
                        </td>
                        <td>
                            <span class="amount-chip">₱<?= number_format(floatval($p['amount']), 2) ?></span>
                        </td>
                        <td>
                            <span class="part-chip"><?= htmlspecialchars($p['particulars'] ?? 'Burial Fee') ?></span>
                        </td>
                        <td style="font-size:.77rem;font-weight:500;color:#374151;">
                            <?= htmlspecialchars($p['payer_name'] ?? '—') ?>
                            <?php if (!empty($p['payer_contact'])): ?>
                            <br><small style="color:#94a3b8;"><?= htmlspecialchars($p['payer_contact']) ?></small>
                            <?php endif; ?>
                        </td>
                        <td style="font-size:.75rem;text-align:center;color:#475569;">
                            <?= !empty($p['coverage_year']) ? htmlspecialchars($p['coverage_year']) : '<span style="color:#cbd5e1;">—</span>' ?>
                        </td>
                        <td>
                            <?php
                            $ps      = strtolower($p['status'] ?? 'pending');
                            $psClass = match($ps) {
                                'confirmed' => 'psc-confirmed',
                                'pending'   => 'psc-pending',
                                'rejected'  => 'psc-rejected',
                                'cancelled' => 'psc-cancelled',
                                default     => 'psc-pending',
                            };
                            $psIcon = match($ps) {
                                'confirmed' => '✓',
                                'pending'   => '⏳',
                                'rejected'  => '✗',
                                'cancelled' => '⊘',
                                default     => '?',
                            };
                            ?>
                            <span class="pay-status-chip <?= $psClass ?>">
                                <?= $psIcon ?> <?= ucfirst($ps) ?>
                            </span>
                        </td>
                        <td style="font-size:.7rem;color:#94a3b8;white-space:nowrap;">
                            <?= !empty($p['created_at'])
                                ? date('M j, Y', strtotime($p['created_at']))
                                : '—' ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                <tr>
                    <td colspan="9">
                        <div class="pay-empty">
                            <i class="bi bi-receipt d-block"></i>
                            No payment records found for this entry.
                        </div>
                    </td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if (!empty($payments)): ?>
    <div style="padding:12px 20px;background:#f8fafc;border-top:1px solid #e8eaf0;
                display:flex;gap:14px;flex-wrap:wrap;align-items:center;font-size:.78rem;">
        <span style="font-weight:700;color:#1e293b;">Totals:</span>
        <span style="background:#dbeafe;color:#1e40af;padding:2px 10px;border-radius:20px;font-weight:700;
                     font-family:'JetBrains Mono',monospace;font-size:.74rem;">
            🏛 Niche Paid: ₱<?= number_format($nichePaid, 2) ?>
        </span>
        <span style="background:#fef9c3;color:#92400e;padding:2px 10px;border-radius:20px;font-weight:700;
                     font-family:'JetBrains Mono',monospace;font-size:.74rem;">
            🔧 Maint. Paid: ₱<?= number_format($maintPaid, 2) ?>
        </span>
        <?php if ($exhumePaid > 0): ?>
        <span style="background:#dcfce7;color:#166534;padding:2px 10px;border-radius:20px;font-weight:700;
                     font-family:'JetBrains Mono',monospace;font-size:.74rem;">
            ⚰ Exhume Paid: ₱<?= number_format($exhumePaid, 2) ?>
        </span>
        <?php endif; ?>
        <span style="margin-left:auto;font-family:'JetBrains Mono',monospace;font-weight:700;
                     font-size:.85rem;color:<?= $totalBal > 0 ? '#dc2626' : '#059669' ?>;">
            <?= $totalBal > 0 ? 'Balance: ₱' . number_format($totalBal, 2) : '✓ Fully Paid' ?>
        </span>
    </div>
    <?php endif; ?>
</div>

<!-- ── ROW 4: Record Metadata ── -->
<div class="vr-card" style="margin-bottom:20px;">
    <div class="vr-card-head">
        <div class="vr-card-head-icon icon-amber"><i class="bi bi-info-circle-fill"></i></div>
        <h6 class="vr-card-title">Record Metadata</h6>
    </div>
    <div class="vr-card-body">
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:0;">
            <div class="info-row">
                <span class="info-label">Record Code</span>
                <span class="info-value mono"><?= htmlspecialchars($record['record_code']) ?></span>
            </div>
            <div class="info-row">
                <span class="info-label">DB ID</span>
                <span class="info-value mono" style="color:#94a3b8;">#<?= $record['id'] ?></span>
            </div>
            <?php if (!empty($record['created_at'])): ?>
            <div class="info-row">
                <span class="info-label">Date Created</span>
                <span class="info-value mono"><?= date('M j, Y g:i A', strtotime($record['created_at'])) ?></span>
            </div>
            <?php endif; ?>
            <?php if (!empty($record['updated_at'])): ?>
            <div class="info-row">
                <span class="info-label">Last Updated</span>
                <span class="info-value mono"><?= date('M j, Y g:i A', strtotime($record['updated_at'])) ?></span>
            </div>
            <?php endif; ?>
            <div class="info-row">
                <span class="info-label">Archive Status</span>
                <span class="info-value">
                    <?php if ($isArchived): ?>
                    <span style="background:#fef3c7;color:#92400e;font-size:.72rem;font-weight:700;
                                 padding:2px 10px;border-radius:20px;display:inline-flex;align-items:center;gap:4px;">
                        <i class="bi bi-lock-fill" style="font-size:.6rem;"></i> Archived
                    </span>
                    <?php else: ?>
                    <span style="background:#dcfce7;color:#166534;font-size:.72rem;font-weight:700;
                                 padding:2px 10px;border-radius:20px;display:inline-flex;align-items:center;gap:4px;">
                        <i class="bi bi-unlock-fill" style="font-size:.6rem;"></i> Active
                    </span>
                    <?php endif; ?>
                </span>
            </div>
            <?php if ($overdueMaintYrs > 0): ?>
            <div class="info-row">
                <span class="info-label">Overdue Maint.</span>
                <span class="info-value" style="color:#dc2626;font-weight:700;">
                    <?= $overdueMaintYrs ?> year<?= $overdueMaintYrs > 1 ? 's' : '' ?> unpaid
                </span>
            </div>
            <?php endif; ?>
            <?php if (!empty($dueDateStr)): ?>
            <div class="info-row">
                <span class="info-label">Maint. Due Date</span>
                <span class="info-value mono"
                      style="<?= $todayStr > $dueDateStr ? 'color:#dc2626;font-weight:700;' : '' ?>">
                    <?= date('M j, Y', strtotime($dueDateStr)) ?>
                    <?= $todayStr > $dueDateStr
                        ? ' <small>(Overdue ' . $daysOverdue . 'd)</small>'
                        : ($daysUntilDue !== null ? ' <small>(In ' . $daysUntilDue . 'd)</small>' : '') ?>
                </span>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Bottom back link -->
<div style="padding:8px 0 16px;">
    <a href="<?= htmlspecialchars($backUrl) ?>"
       style="display:inline-flex;align-items:center;gap:7px;font-size:.82rem;font-weight:600;
              color:#2e4a62;text-decoration:none;padding:7px 14px;border-radius:9px;
              border:1px solid #dde6ed;background:#fff;transition:all .18s;"
       onmouseover="this.style.background='#0d1b2a';this.style.color='#fff';"
       onmouseout="this.style.background='#fff';this.style.color='#2e4a62';">
        <i class="bi bi-arrow-left"></i> Back to <?= htmlspecialchars($backLabel) ?>
    </a>
</div>

</div><!-- /container -->
</div><!-- /vr-wrap -->

<?php include __DIR__ . '/../templates/footer.php'; ?>