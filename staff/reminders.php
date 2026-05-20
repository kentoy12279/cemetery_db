<?php
/**
 * Staff - Payment Reminders
 * Cemetery Records & Payment Management System
 *
 * Detects upcoming and overdue payments and allows:
 *  - Send email reminder (per record)
 *  - Print reminder notice (per record)
 *  - View record details
 *
 * Pull-Out Detection follows LGU Policy EXACTLY:
 *   A) No New Niche payment ever + 5 years from burial_date → PULL-OUT
 *   B) Has New Niche payment + 3 years from last New Niche payment date → PULL-OUT
 *   Status = 'PAID' records are always excluded.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireStaff();

$pageTitle = 'Payment Reminders';
global $db;

$today       = new DateTime();
$todayStr    = $today->format('Y-m-d');
$currentYear = (int)date('Y');

// ── FILTERS ──────────────────────────────────────────────────────────────────
$filters = [
    'search'     => sanitize($_GET['search']     ?? ''),
    'urgency'    => sanitize($_GET['urgency']    ?? ''),   // overdue | due_soon | pullout | all
    'letter'     => sanitize($_GET['letter']     ?? ''),
    'date_start' => sanitize($_GET['date_start'] ?? ''),
    'date_end'   => sanitize($_GET['date_end']   ?? ''),
];

$activeLetter = '';
if (!empty($filters['letter'])) {
    $l = strtoupper(trim($filters['letter']));
    if (strlen($l) === 1 && $l >= 'A' && $l <= 'Z') $activeLetter = $l;
}

// ── QUERY: Active (non-locked) records with payment data ───────────────────
$whereClauses = ["1=1", "cr.is_locked = 0"];
$bindings = [];

if (!empty($filters['search'])) {
    $whereClauses[] = "(cr.payer_name LIKE :s1 OR p_latest.or_number LIKE :s2 OR cr.deceased_name LIKE :s3)";
    $bindings[':s1'] = '%' . $filters['search'] . '%';
    $bindings[':s2'] = '%' . $filters['search'] . '%';
    $bindings[':s3'] = '%' . $filters['search'] . '%';
}
if (!empty($activeLetter)) {
    $whereClauses[] = "cr.payer_name LIKE :alpha";
    $bindings[':alpha'] = $activeLetter . '%';
}
if (!empty($filters['date_start'])) {
    $whereClauses[] = "p_latest.latest_date >= :ds";
    $bindings[':ds'] = $filters['date_start'];
}
if (!empty($filters['date_end'])) {
    $whereClauses[] = "p_latest.latest_date <= :de";
    $bindings[':de'] = $filters['date_end'];
}

$whereSQL = implode(' AND ', $whereClauses);

$sql = "
    SELECT
        cr.id,
        cr.record_code,
        cr.deceased_name,
        cr.payer_name,
        cr.email,
        cr.block,
        cr.lot,
        cr.burial_date,
        cr.grave_type,
        cr.status AS record_status,

        COALESCE(cr.total_due,       0) AS niche_due,
        COALESCE(cr.maintenance_due, 0) AS maintenance_due,
        COALESCE(cr.exhume_due,      0) AS exhume_due,

        COALESCE(ps.niche_paid,       0) AS niche_paid,
        COALESCE(ps.maintenance_paid, 0) AS maintenance_paid,
        COALESCE(ps.exhume_paid,      0) AS exhume_paid,

        GREATEST(0, COALESCE(cr.total_due,       0) - COALESCE(ps.niche_paid,       0)) AS niche_balance,
        GREATEST(0, COALESCE(cr.maintenance_due, 0) - COALESCE(ps.maintenance_paid, 0)) AS maintenance_balance,
        GREATEST(0, COALESCE(cr.exhume_due,      0) - COALESCE(ps.exhume_paid,      0)) AS exhume_balance,

        p_latest.or_number   AS latest_or,
        p_latest.latest_date AS latest_date,
        p_latest.particulars AS latest_type,
        cr.last_payment_date

    FROM cemetery_records cr

    LEFT JOIN (
        SELECT record_id,
            COALESCE(SUM(CASE WHEN particulars='New Niche'       THEN amount ELSE 0 END),0) AS niche_paid,
            COALESCE(SUM(CASE WHEN particulars='Maintenance Fee' THEN amount ELSE 0 END),0) AS maintenance_paid,
            COALESCE(SUM(CASE WHEN particulars='Exhume'          THEN amount ELSE 0 END),0) AS exhume_paid
        FROM payments WHERE status='confirmed' GROUP BY record_id
    ) ps ON ps.record_id = cr.id

    LEFT JOIN (
        SELECT p1.record_id, p1.or_number, p1.particulars, p1.date_paid AS latest_date
        FROM payments p1
        INNER JOIN (
            SELECT record_id, MAX(id) AS max_id FROM payments WHERE status='confirmed' GROUP BY record_id
        ) p2 ON p1.id = p2.max_id
        WHERE p1.status='confirmed'
    ) p_latest ON p_latest.record_id = cr.id

    WHERE {$whereSQL}
    ORDER BY cr.payer_name ASC
";

$db->query($sql);
foreach ($bindings as $k => $v) $db->bind($k, $v);
$rawRecords = $db->resultSet() ?: [];

// ── CLASSIFY EACH RECORD BY UPCOMING / OVERDUE LOGIC ─────────────────────
$reminders = [];

foreach ($rawRecords as $r) {
    $nicheBal  = floatval($r['niche_balance']);
    $maintBal  = floatval($r['maintenance_balance']);
    $exhumeBal = floatval($r['exhume_balance']);
    $totalBal  = $nicheBal + $maintBal + $exhumeBal;

    $nichePaid  = floatval($r['niche_paid']);
    $maintPaid  = floatval($r['maintenance_paid']);
    $exhumePaid = floatval($r['exhume_paid']);
    $totalPaid  = $nichePaid + $maintPaid + $exhumePaid;

    $urgency         = null;
    $urgencyLabel    = '';
    $urgencyClass    = '';
    $urgencyIcon     = '';
    $daysLabel       = '';
    $dueDate         = null;
    $penaltyAmount   = 0;
    $penaltyApplies  = false;
    $noticeMsg       = '';
    $reminderType    = '';

    $safeParse = function(?string $d): ?DateTime {
        if (empty($d)) return null;
        try { return new DateTime($d); } catch (\Exception $e) { return null; }
    };

    // ── 1. PULL-OUT DETECTION (LGU Policy) ───────────────────────────────
    // Policy A: No New Niche payment ever + 5 years from burial_date → PULL-OUT
    // Policy B: Has New Niche payment   + 3 years from last New Niche payment → PULL-OUT
    // Records with status = 'PAID' are always excluded.
    $isPullout      = false;
    $anchorLabel    = '';
    $anchorYears    = 0;
    $refDatePullout = null;

    // Fetch last New Niche payment date for this record
    $db->query("
        SELECT MAX(date_paid) AS last_niche_date
        FROM payments
        WHERE record_id = :rid AND particulars = 'New Niche' AND status = 'confirmed'
    ");
    $db->bind(':rid', $r['id']);
    $nichePayRow     = $db->single();
    $lastNicheDate   = $nichePayRow['last_niche_date'] ?? null;
    $hasNichePayment = !empty($lastNicheDate);

    if (strtoupper($r['record_status']) !== 'PAID') {
        if ($hasNichePayment) {
            // Policy B: 3 years after last New Niche payment → pull-out
            $yearsElapsed = (time() - strtotime($lastNicheDate)) / (365.25 * 86400);
            if ($yearsElapsed >= 3) {
                $isPullout      = true;
                $anchorLabel    = 'last New Niche payment';
                $anchorYears    = (int)floor($yearsElapsed);
                $refDatePullout = $lastNicheDate;
            }
        } elseif (!empty($r['burial_date'])) {
            // Policy A: 5 years from burial date with no New Niche payment → pull-out
            $yearsElapsed = (time() - strtotime($r['burial_date'])) / (365.25 * 86400);
            if ($yearsElapsed >= 5) {
                $isPullout      = true;
                $anchorLabel    = 'burial date';
                $anchorYears    = (int)floor($yearsElapsed);
                $refDatePullout = $r['burial_date'];
            }
        }
    }

    if ($isPullout) {
        $urgency      = 'pullout';
        $urgencyLabel = 'FOR PULL-OUT';
        $urgencyClass = 'urg-pullout';
        $urgencyIcon  = '⚫';
        $reminderType = 'Pull-Out Notice';
        $daysLabel    = "{$anchorYears} year(s) since {$anchorLabel}";
        $noticeMsg    = "URGENT: The account for {$r['deceased_name']} ({$r['record_code']}) has had no renewal payment for {$anchorYears} year(s) since {$anchorLabel} on " . date('M j, Y', strtotime($refDatePullout)) . ". An outstanding balance of ₱" . number_format($totalBal, 2) . " remains. This account is now classified as FOR PULL-OUT. Immediate action is required.";
    }

    // ── 2. OVERDUE MAINTENANCE (burial date + 1 year passed) ─────────────
    elseif (!$isPullout && $maintBal > 0 && !empty($r['burial_date'])) {
        $dueDT      = new DateTime(date('Y-m-d', strtotime($r['burial_date'] . ' +1 year')));
        $dueDateStr = $dueDT->format('Y-m-d');
        $dueDate    = $dueDateStr;

        if ($todayStr > $dueDateStr) {
            $daysOverdue    = (int)$today->diff($dueDT)->days;
            $penaltyAmount  = round($maintBal * 0.25, 2);
            $penaltyApplies = true;
            $urgency        = 'overdue';
            $urgencyLabel   = 'OVERDUE';
            $urgencyClass   = 'urg-overdue';
            $urgencyIcon    = '🔴';
            $reminderType   = 'Overdue Maintenance';
            $daysLabel      = "{$daysOverdue} day(s) overdue";
            $totalPayable   = $maintBal + $penaltyAmount;
            $noticeMsg      = "OVERDUE NOTICE: Maintenance payment for {$r['deceased_name']} was due on " . date('M j, Y', strtotime($dueDateStr)) . ". A 25% penalty of ₱" . number_format($penaltyAmount, 2) . " has been applied. Total amount now payable: ₱" . number_format($totalPayable, 2) . ". Please settle immediately to avoid further charges.";
        } else {
            $daysUntilDue = (int)$today->diff($dueDT)->days;
            if ($daysUntilDue <= 30) {
                $urgency      = $daysUntilDue <= 7 ? 'due_critical' : 'due_soon';
                $urgencyLabel = $daysUntilDue <= 7 ? 'DUE VERY SOON' : 'DUE SOON';
                $urgencyClass = $daysUntilDue <= 7 ? 'urg-critical' : 'urg-soon';
                $urgencyIcon  = $daysUntilDue <= 7 ? '🟠' : '🟡';
                $reminderType = 'Upcoming Maintenance';
                $daysLabel    = "Due in {$daysUntilDue} day(s)";
                $noticeMsg    = "PAYMENT REMINDER: Maintenance fee for {$r['deceased_name']} is due on " . date('M j, Y', strtotime($dueDateStr)) . ". Amount due: ₱" . number_format($maintBal, 2) . ". Please settle before the due date to avoid a 25% late penalty.";
            }
        }
    }

    // ── 3. NICHE BALANCE UNPAID ───────────────────────────────────────────
    elseif (!$isPullout && $nicheBal > 0 && $urgency === null) {
        $urgency      = 'niche_unpaid';
        $urgencyLabel = 'NICHE BALANCE';
        $urgencyClass = 'urg-niche';
        $urgencyIcon  = '🏛';
        $reminderType = 'Niche Balance Due';
        $daysLabel    = 'Pending payment';
        $noticeMsg    = "PAYMENT REMINDER: There is an outstanding niche balance of ₱" . number_format($nicheBal, 2) . " for {$r['deceased_name']}. Please settle at the earliest opportunity.";
    }

    // ── 4. EXHUME FEE UNPAID ─────────────────────────────────────────────
    elseif (!$isPullout && $exhumeBal > 0 && $urgency === null) {
        $urgency      = 'exhume_unpaid';
        $urgencyLabel = 'EXHUME FEE';
        $urgencyClass = 'urg-exhume';
        $urgencyIcon  = '⚰';
        $reminderType = 'Exhume Fee Pending';
        $daysLabel    = 'Exhume fee outstanding';
        $noticeMsg    = "NOTICE: Exhumation fee of ₱" . number_format($exhumeBal, 2) . " for {$r['deceased_name']} remains unpaid. Please coordinate with the cemetery office immediately.";
    }

    // Skip if no reminder needed (all paid)
    if ($urgency === null) continue;

    $reminders[] = array_merge($r, [
        'urgency'        => $urgency,
        'urgency_label'  => $urgencyLabel,
        'urgency_class'  => $urgencyClass,
        'urgency_icon'   => $urgencyIcon,
        'reminder_type'  => $reminderType,
        'days_label'     => $daysLabel,
        'due_date'       => $dueDate,
        'penalty_amount' => $penaltyAmount,
        'penalty_applies'=> $penaltyApplies,
        'notice_msg'     => $noticeMsg,
        'total_bal'      => $totalBal,
        'total_paid'     => $totalPaid,
    ]);
}

// ── URGENCY FILTER ────────────────────────────────────────────────────────
if (!empty($filters['urgency']) && $filters['urgency'] !== 'all') {
    $urgMap = [
        'pullout'  => ['pullout'],
        'overdue'  => ['overdue'],
        'due_soon' => ['due_soon', 'due_critical'],
        'niche'    => ['niche_unpaid'],
        'exhume'   => ['exhume_unpaid'],
    ];
    $allowed   = $urgMap[$filters['urgency']] ?? [];
    $reminders = array_values(array_filter($reminders, fn($r) => in_array($r['urgency'], $allowed)));
}

// Sort: pullout → overdue → due_critical → due_soon → niche → exhume
$urgencyOrder = ['pullout'=>0,'overdue'=>1,'due_critical'=>2,'due_soon'=>3,'niche_unpaid'=>4,'exhume_unpaid'=>5];
usort($reminders, fn($a, $b) => ($urgencyOrder[$a['urgency']] ?? 9) <=> ($urgencyOrder[$b['urgency']] ?? 9));

$totalReminders = count($reminders);

// Summary counts
$counts = [
    'pullout'  => count(array_filter($reminders, fn($r) => $r['urgency'] === 'pullout')),
    'overdue'  => count(array_filter($reminders, fn($r) => $r['urgency'] === 'overdue')),
    'due_soon' => count(array_filter($reminders, fn($r) => in_array($r['urgency'], ['due_soon','due_critical']))),
    'niche'    => count(array_filter($reminders, fn($r) => $r['urgency'] === 'niche_unpaid')),
    'exhume'   => count(array_filter($reminders, fn($r) => $r['urgency'] === 'exhume_unpaid')),
];
?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;700&display=swap" rel="stylesheet">

<style>
/* ══════════════════════════════════════════════════════════
   STAFF REMINDERS.PHP — Cemetery Payment Reminders
   ══════════════════════════════════════════════════════════ */
:root {
    --rm-bg:       #f0f4f8;
    --rm-surface:  #ffffff;
    --rm-border:   #e1e7ef;
    --rm-navy:     #0d1b2a;
    --rm-ink:      #1c2536;
    --rm-sub:      #64748b;
    --rm-radius:   12px;
    --rm-shadow:   0 2px 12px rgba(13,27,42,.08);
}

.rm-page { font-family: 'Sora', sans-serif; background: var(--rm-bg); min-height: 100vh; }

/* ── HEADER (teal/green — distinct from admin dark-navy) ── */
.rm-header {
    background: linear-gradient(135deg, #134e4a 0%, #0f766e 50%, #0d5c55 100%);
    border-radius: 16px;
    padding: 1.5rem 2rem;
    margin-bottom: 1.5rem;
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 1rem;
    box-shadow: 0 8px 32px rgba(13,78,74,.28);
    position: relative;
    overflow: hidden;
}
.rm-header::before {
    content: '';
    position: absolute;
    top: -50px; right: -50px;
    width: 220px; height: 220px;
    border-radius: 50%;
    background: rgba(255,255,255,.04);
    pointer-events: none;
}
.rm-header::after {
    content: '';
    position: absolute;
    bottom: -30px; left: 30%;
    width: 160px; height: 160px;
    border-radius: 50%;
    background: rgba(20,184,166,.1);
    pointer-events: none;
}
.rm-header-left h2 {
    margin: 0;
    font-size: 1.4rem;
    font-weight: 800;
    color: #fff;
    display: flex;
    align-items: center;
    gap: .65rem;
    letter-spacing: -.02em;
}
.rm-header-left p { margin: .4rem 0 0; color: rgba(255,255,255,.55); font-size: .8rem; }

/* Staff badge in header */
.staff-badge {
    display: inline-flex;
    align-items: center;
    gap: .3rem;
    background: rgba(255,255,255,.15);
    color: #fff;
    font-size: .65rem;
    font-weight: 700;
    padding: .2rem .65rem;
    border-radius: 20px;
    border: 1px solid rgba(255,255,255,.25);
    letter-spacing: .05em;
    text-transform: uppercase;
    vertical-align: middle;
    margin-left: .4rem;
}

.rm-badge-count {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    background: #ef4444;
    color: #fff;
    font-size: .72rem;
    font-weight: 800;
    padding: .18rem .65rem;
    border-radius: 20px;
    animation: pulse-count 2s infinite;
    vertical-align: middle;
}
@keyframes pulse-count { 0%,100%{transform:scale(1)} 50%{transform:scale(1.08)} }

.rm-btn {
    display: inline-flex;
    align-items: center;
    gap: .4rem;
    padding: .48rem 1.1rem;
    border-radius: 9px;
    font-size: .78rem;
    font-weight: 700;
    text-decoration: none;
    border: none;
    cursor: pointer;
    transition: all .2s;
    white-space: nowrap;
    font-family: 'Sora', sans-serif;
}
.rm-btn-ghost  { background: rgba(255,255,255,.12); color: #fff; border: 1px solid rgba(255,255,255,.2); }
.rm-btn-ghost:hover { background: rgba(255,255,255,.22); color: #fff; }
.rm-btn-danger { background: #dc2626; color: #fff; box-shadow: 0 2px 10px rgba(220,38,38,.35); }
.rm-btn-danger:hover { background: #b91c1c; transform: translateY(-1px); color: #fff; }

/* ── SUMMARY CARDS ── */
.rm-summary-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
    gap: .75rem;
    margin-bottom: 1.25rem;
}
.rm-sum-card {
    background: var(--rm-surface);
    border-radius: var(--rm-radius);
    border: 1.5px solid var(--rm-border);
    padding: .9rem 1.1rem;
    box-shadow: var(--rm-shadow);
    display: flex;
    flex-direction: column;
    gap: .25rem;
    cursor: pointer;
    transition: all .2s;
    text-decoration: none;
    position: relative;
    overflow: hidden;
}
.rm-sum-card::before {
    content: '';
    position: absolute;
    top: 0; left: 0; right: 0;
    height: 3px;
    border-radius: 12px 12px 0 0;
}
.rm-sum-card:hover { transform: translateY(-2px); box-shadow: 0 8px 24px rgba(13,27,42,.12); text-decoration: none; }
.rm-sum-card.sc-pullout::before  { background: #dc2626; }
.rm-sum-card.sc-overdue::before  { background: #f97316; }
.rm-sum-card.sc-soon::before     { background: #eab308; }
.rm-sum-card.sc-niche::before    { background: #3b82f6; }
.rm-sum-card.sc-exhume::before   { background: #8b5cf6; }
.rm-sum-card.sc-all::before      { background: #0d9488; }
.rm-sum-count { font-size: 2rem; font-weight: 800; line-height: 1; color: var(--rm-ink); font-family: 'JetBrains Mono', monospace; }
.rm-sum-label { font-size: .68rem; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; color: var(--rm-sub); }
.rm-sum-icon  { font-size: 1.3rem; margin-bottom: .15rem; }
.rm-sum-card.active-filter { border-color: #0d9488; background: #f0fdfa; box-shadow: 0 0 0 3px rgba(13,148,136,.1); }

/* ── A-Z FILTER ── */
.az-bar {
    background: var(--rm-surface);
    border-radius: var(--rm-radius);
    border: 1px solid var(--rm-border);
    padding: .7rem 1.1rem;
    margin-bottom: 1.1rem;
    display: flex;
    align-items: center;
    gap: .6rem;
    flex-wrap: wrap;
    box-shadow: var(--rm-shadow);
}
.az-label { font-size: .68rem; font-weight: 700; text-transform: uppercase; letter-spacing: .07em; color: var(--rm-sub); white-space: nowrap; }
.az-letters { display: flex; flex-wrap: wrap; gap: .26rem; flex: 1; }
.az-l {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 28px; height: 28px;
    border-radius: 6px;
    font-size: .72rem;
    font-weight: 700;
    text-decoration: none;
    border: 1.5px solid #e2e8f0;
    color: #475569;
    background: #f8fafc;
    transition: all .15s;
}
.az-l:hover { background: #0d9488; color: #fff; border-color: #0d9488; transform: translateY(-1px); text-decoration: none; }
.az-l.active { background: #0d9488; color: #fff; border-color: #0f766e; }
.az-all-btn {
    width: auto; padding: 0 .75rem;
    background: #f1f5f9; color: #334155; border-color: #cbd5e1; font-size: .68rem;
}
.az-all-btn:hover, .az-all-btn.active { background: #0f172a; color: #fff; border-color: #0f172a; }

/* ── FILTER BAR ── */
.rm-filter-bar {
    background: var(--rm-surface);
    border-radius: var(--rm-radius);
    border: 1px solid var(--rm-border);
    padding: 1rem 1.4rem;
    margin-bottom: 1.25rem;
    box-shadow: var(--rm-shadow);
}
.rm-filter-bar .form-label { font-size: .68rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--rm-sub); margin-bottom: .28rem; display: block; }
.rm-filter-bar .form-control, .rm-filter-bar .form-select {
    font-size: .82rem;
    color: #1c2536 !important;
    background: #f8fafc !important;
    border: 1.5px solid #e2e8f0;
    border-radius: 8px;
    padding: .42rem .75rem;
    font-family: 'Sora', sans-serif;
}
.rm-filter-bar .form-control:focus, .rm-filter-bar .form-select:focus {
    border-color: #0d9488;
    box-shadow: 0 0 0 3px rgba(13,148,136,.1);
    outline: none;
}
.rm-filter-bar input::placeholder { color: #94a3b8 !important; }

/* ── TABLE CARD ── */
.rm-table-card {
    background: var(--rm-surface);
    border-radius: 16px;
    border: 1px solid var(--rm-border);
    box-shadow: var(--rm-shadow);
    overflow: hidden;
}
.rm-table-scroll {
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    scrollbar-width: thin;
    scrollbar-color: #e2e8f0 transparent;
}
.rm-table-scroll::-webkit-scrollbar { height: 5px; }
.rm-table-scroll::-webkit-scrollbar-thumb { background: #e2e8f0; border-radius: 3px; }

.rm-table {
    width: 100%;
    border-collapse: collapse;
    font-size: .76rem;
    font-family: 'Sora', sans-serif;
    min-width: 1100px;
}
.rm-table th {
    padding: .65rem .9rem;
    font-size: .64rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .07em;
    color: #64748b;
    background: #f8fafc;
    border-bottom: 2px solid #e8eaf0;
    white-space: nowrap;
}
.rm-table td {
    padding: .62rem .9rem;
    vertical-align: middle;
    border-bottom: 1px solid #f1f5f9;
    color: var(--rm-ink);
}
.rm-table tbody tr:hover td { background: rgba(13,148,136,.03); }
.rm-table tbody tr:last-child td { border-bottom: none; }

/* Sticky actions */
.rm-table th:last-child,
.rm-table td:last-child {
    position: sticky;
    right: 0;
    z-index: 2;
    background: #fff;
    box-shadow: -4px 0 12px rgba(0,0,0,.06);
    min-width: 90px;
}
.rm-table th:last-child { background: #f8fafc; z-index: 3; }

/* ── ROW URGENCY HIGHLIGHTS ── */
.row-pullout   { background: linear-gradient(to right, #1a0000, #1c0505) !important; }
.row-pullout td { color: #fecaca !important; border-bottom-color: #3b0000 !important; }
.row-overdue   { background: #fff8f8 !important; }
.row-overdue td { border-bottom-color: #fee2e2 !important; }
.row-critical  { background: #fff9f0 !important; }
.row-critical td { border-bottom-color: #fed7aa !important; }
.row-soon      { background: #fffdf0 !important; }
.row-niche     { background: #eff8ff !important; }
.row-exhume    { background: #fdf4ff !important; }

/* ── URGENCY BADGES ── */
.urg-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: .63rem;
    font-weight: 800;
    padding: .26rem .7rem;
    border-radius: 20px;
    white-space: nowrap;
    letter-spacing: .04em;
    font-family: 'Sora', sans-serif;
}
.urg-pullout  { background: #1a0000; color: #fca5a5; border: 1px solid #7f1d1d; animation: blink-badge 1s infinite; }
.urg-overdue  { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
.urg-critical { background: #fff7ed; color: #7c2d12; border: 1px solid #fed7aa; }
.urg-soon     { background: #fefce8; color: #713f12; border: 1px solid #fde68a; }
.urg-niche    { background: #dbeafe; color: #1e40af; border: 1px solid #93c5fd; }
.urg-exhume   { background: #f5f3ff; color: #4c1d95; border: 1px solid #c4b5fd; }
@keyframes blink-badge { 0%,100%{opacity:1} 50%{opacity:.65} }

/* ── CHIPS ── */
.rec-code { font-family: 'JetBrains Mono', monospace; font-size: .76rem; font-weight: 700; color: #0f766e; background: #f0fdfa; padding: 2px 8px; border-radius: 5px; display: inline-block; }
.bal-pill  { font-family: 'JetBrains Mono', monospace; font-size: .72rem; font-weight: 600; padding: .2rem .55rem; border-radius: 5px; display: inline-block; white-space: nowrap; }
.bp-maint  { background: #fef9c3; color: #854d0e; }
.bp-niche  { background: #dbeafe; color: #1e40af; }
.bp-exhume { background: #f5f3ff; color: #6d28d9; }
.bp-total  { background: #fee2e2; color: #991b1b; font-weight: 800; }
.penalty-chip { font-size: .63rem; font-weight: 700; padding: 2px 8px; border-radius: 8px; background: #fff7ed; color: #c2410c; border: 1px solid #fed7aa; white-space: nowrap; display: inline-block; margin-top: 2px; }
.due-chip     { font-size: .63rem; font-weight: 700; padding: 2px 8px; border-radius: 8px; background: #fef3c7; color: #92400e; white-space: nowrap; display: inline-block; margin-top: 2px; }

/* ── ACTION BUTTONS ── */
.aab-wrap { display: flex; gap: 5px; align-items: center; }
.aab {
    width: 30px; height: 30px;
    border-radius: 8px;
    display: flex; align-items: center; justify-content: center;
    font-size: .78rem;
    text-decoration: none;
    border: none;
    cursor: pointer;
    transition: all .15s;
    position: relative;
}
.aab:hover { transform: scale(1.12); box-shadow: 0 4px 12px rgba(0,0,0,.15); }
.aab-email  { background: #dbeafe; color: #1e40af; }
.aab-print  { background: #d1fae5; color: #065f46; }
.aab-view   { background: #fef3c7; color: #92400e; }

/* Tooltip */
.aab[title]:hover::after {
    content: attr(title);
    position: absolute;
    bottom: 108%;
    left: 50%;
    transform: translateX(-50%);
    background: #0d1b2a;
    color: #e2e8f0;
    padding: .3rem .6rem;
    border-radius: 6px;
    font-size: .65rem;
    white-space: nowrap;
    z-index: 100;
    pointer-events: none;
    font-family: 'Sora', sans-serif;
}

/* ── TABLE FOOTER ── */
.rm-footer {
    padding: .75rem 1.25rem;
    background: #f8fafc;
    border-top: 1px solid var(--rm-border);
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: .75rem;
    font-size: .78rem;
    color: var(--rm-sub);
}

/* ── EMPTY STATE ── */
.rm-empty {
    padding: 3.5rem 1rem;
    text-align: center;
    color: #94a3b8;
}
.rm-empty i { font-size: 3rem; opacity: .25; display: block; margin-bottom: 1rem; }

/* ── TOAST ── */
.rm-toast {
    position: fixed; bottom: 24px; right: 24px; z-index: 9999;
    background: #fff; border-radius: 12px;
    box-shadow: 0 8px 28px rgba(0,0,0,.16);
    padding: .9rem 1.25rem;
    display: flex; align-items: center; gap: .75rem;
    font-size: .82rem; font-weight: 600; color: #1c2536;
    border: 1px solid #e8eaf0;
    transform: translateY(80px); opacity: 0;
    transition: transform .3s cubic-bezier(.34,1.56,.64,1), opacity .22s;
    pointer-events: none;
    min-width: 260px; max-width: 380px;
    font-family: 'Sora', sans-serif;
}
.rm-toast.show { transform: translateY(0); opacity: 1; pointer-events: auto; }
.rm-toast.t-success { border-left: 4px solid #059669; }
.rm-toast.t-error   { border-left: 4px solid #dc2626; }
.rm-toast.t-info    { border-left: 4px solid #0d9488; }

/* ── PRINT NOTICE MODAL ── */
.rm-modal-header {
    background: linear-gradient(135deg, #134e4a, #0f766e);
    border: none;
    border-radius: 16px 16px 0 0;
    padding: 18px 22px;
}
.rm-modal-title { color: #fff; font-weight: 800; font-size: .95rem; margin: 0; display: flex; align-items: center; gap: 8px; }
.rm-modal-content { border-radius: 16px; border: none; box-shadow: 0 20px 60px rgba(0,0,0,.2); }

/* ── PRINT STYLES ── */
@media print {
    .rm-page .rm-header,
    .rm-page .rm-summary-grid,
    .rm-page .az-bar,
    .rm-page .rm-filter-bar,
    .rm-page .rm-footer,
    .aab-wrap,
    .modal-footer { display: none !important; }
    .rm-table-card { box-shadow: none; border: none; }
    .rm-table { font-size: .8rem; }
}

@media (max-width: 767px) {
    .rm-header { padding: 1rem 1.2rem; }
    .rm-summary-grid { grid-template-columns: repeat(3, 1fr); }
    .az-l { width: 24px; height: 24px; font-size: .66rem; }
}
</style>

<div class="rm-page">
<div class="container-fluid px-4 py-3">

<!-- ── PAGE HEADER ── -->
<div class="rm-header">
    <div class="rm-header-left">
        <h2>
            <i class="bi bi-bell-fill"></i>
            Payment Reminders
            <span class="staff-badge"><i class="bi bi-person-badge"></i> Staff View</span>
            <?php if ($totalReminders > 0): ?>
            <span class="rm-badge-count"><?= $totalReminders ?></span>
            <?php endif; ?>
        </h2>
        <p>LGU Cemetery — Upcoming, overdue &amp; critical payment alerts · Active records only</p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="payments_history.php" class="rm-btn rm-btn-ghost">
            <i class="bi bi-clock-history"></i> Payments History
        </a>
        <?php if ($totalReminders > 0): ?>
        <button class="rm-btn rm-btn-danger" onclick="printAllReminders()">
            <i class="bi bi-printer-fill"></i> Print All
        </button>
        <?php endif; ?>
    </div>
</div>

<!-- ── SUMMARY CARDS ── -->
<div class="rm-summary-grid">
    <?php
    $basePQ    = array_filter(['search'=>$filters['search'],'letter'=>$activeLetter,'date_start'=>$filters['date_start'],'date_end'=>$filters['date_end']], fn($v)=>$v!=='');
    $allActive = empty($filters['urgency']) || $filters['urgency']==='all';
    ?>
    <a href="reminders.php?<?= http_build_query(array_merge($basePQ,['urgency'=>'all'])) ?>" class="rm-sum-card sc-all <?= $allActive?'active-filter':'' ?>">
        <div class="rm-sum-icon">🔔</div>
        <div class="rm-sum-count"><?= $totalReminders ?></div>
        <div class="rm-sum-label">All Reminders</div>
    </a>
    <a href="reminders.php?<?= http_build_query(array_merge($basePQ,['urgency'=>'pullout'])) ?>" class="rm-sum-card sc-pullout <?= $filters['urgency']==='pullout'?'active-filter':'' ?>">
        <div class="rm-sum-icon">⚫</div>
        <div class="rm-sum-count"><?= $counts['pullout'] ?></div>
        <div class="rm-sum-label">Pull-Out (5+ yrs)</div>
    </a>
    <a href="reminders.php?<?= http_build_query(array_merge($basePQ,['urgency'=>'overdue'])) ?>" class="rm-sum-card sc-overdue <?= $filters['urgency']==='overdue'?'active-filter':'' ?>">
        <div class="rm-sum-icon">🔴</div>
        <div class="rm-sum-count"><?= $counts['overdue'] ?></div>
        <div class="rm-sum-label">Overdue Maint.</div>
    </a>
    <a href="reminders.php?<?= http_build_query(array_merge($basePQ,['urgency'=>'due_soon'])) ?>" class="rm-sum-card sc-soon <?= $filters['urgency']==='due_soon'?'active-filter':'' ?>">
        <div class="rm-sum-icon">🟡</div>
        <div class="rm-sum-count"><?= $counts['due_soon'] ?></div>
        <div class="rm-sum-label">Due Soon (30d)</div>
    </a>
    <a href="reminders.php?<?= http_build_query(array_merge($basePQ,['urgency'=>'niche'])) ?>" class="rm-sum-card sc-niche <?= $filters['urgency']==='niche'?'active-filter':'' ?>">
        <div class="rm-sum-icon">🏛</div>
        <div class="rm-sum-count"><?= $counts['niche'] ?></div>
        <div class="rm-sum-label">Niche Balance</div>
    </a>
    <a href="reminders.php?<?= http_build_query(array_merge($basePQ,['urgency'=>'exhume'])) ?>" class="rm-sum-card sc-exhume <?= $filters['urgency']==='exhume'?'active-filter':'' ?>">
        <div class="rm-sum-icon">⚰</div>
        <div class="rm-sum-count"><?= $counts['exhume'] ?></div>
        <div class="rm-sum-label">Exhume Fee</div>
    </a>
</div>

<!-- ── A-Z FILTER ── -->
<div class="az-bar">
    <span class="az-label"><i class="bi bi-sort-alpha-down me-1"></i>Payer</span>
    <div class="az-letters">
        <?php
        $azBase = array_filter(['search'=>$filters['search'],'urgency'=>$filters['urgency'],'date_start'=>$filters['date_start'],'date_end'=>$filters['date_end']],fn($v)=>$v!=='');
        ?>
        <a href="reminders.php?<?= http_build_query($azBase) ?>" class="az-l az-all-btn <?= empty($activeLetter)?'active':'' ?>">All</a>
        <?php for ($c = ord('A'); $c <= ord('Z'); $c++):
            $l = chr($c);
            $p = array_merge($azBase, ['letter'=>$l]);
        ?>
        <a href="reminders.php?<?= http_build_query($p) ?>" class="az-l <?= $activeLetter===$l?'active':'' ?>"><?= $l ?></a>
        <?php endfor; ?>
    </div>
    <?php if (!empty($activeLetter)): ?>
    <span style="font-size:.7rem;font-weight:700;color:#0f766e;background:#f0fdfa;padding:.22rem .75rem;border-radius:20px;border:1.5px solid #99f6e4;white-space:nowrap;">
        <i class="bi bi-funnel-fill me-1"></i>"<?= htmlspecialchars($activeLetter) ?>…" · <?= $totalReminders ?> result<?= $totalReminders!==1?'s':'' ?>
    </span>
    <?php endif; ?>
</div>

<!-- ── FILTER FORM ── -->
<form method="GET" class="rm-filter-bar mb-3">
    <?php if (!empty($activeLetter)): ?>
    <input type="hidden" name="letter" value="<?= htmlspecialchars($activeLetter) ?>">
    <?php endif; ?>
    <?php if (!empty($filters['urgency'])): ?>
    <input type="hidden" name="urgency" value="<?= htmlspecialchars($filters['urgency']) ?>">
    <?php endif; ?>
    <div class="row g-2 align-items-end">
        <div class="col-md-4">
            <label class="form-label">Search Payer / Deceased / OR#</label>
            <input type="search" class="form-control" name="search"
                value="<?= htmlspecialchars($filters['search']) ?>"
                placeholder="Payer name, deceased, or OR number…">
        </div>
        <div class="col-md-2">
            <label class="form-label">Date From</label>
            <input type="date" class="form-control" name="date_start" value="<?= htmlspecialchars($filters['date_start']) ?>">
        </div>
        <div class="col-md-2">
            <label class="form-label">Date To</label>
            <input type="date" class="form-control" name="date_end" value="<?= htmlspecialchars($filters['date_end']) ?>">
        </div>
        <div class="col-md-2 d-flex gap-1 align-items-end">
            <button type="submit" class="btn btn-primary flex-fill" style="border-radius:8px;font-size:.82rem;padding:.42rem;background:#0d9488;border-color:#0d9488;">
                <i class="bi bi-funnel"></i> Filter
            </button>
            <a href="reminders.php" class="btn btn-outline-secondary" style="border-radius:8px;padding:.42rem .65rem;" title="Clear all filters">
                <i class="bi bi-x-circle"></i>
            </a>
        </div>
    </div>
</form>

<!-- ── PRINT NOTICE MODAL ── -->
<div class="modal fade" id="printModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content rm-modal-content">
            <div class="rm-modal-header">
                <span class="rm-modal-title"><i class="bi bi-file-text"></i> Payment Reminder Notice</span>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="printModalBody" style="padding:24px;"></div>
            <div class="modal-footer" style="border-top:1px solid #f1f5f9;padding:14px 22px;gap:.6rem;">
                <button class="btn btn-primary btn-sm" onclick="triggerPrint()" style="border-radius:8px;font-size:.8rem;font-weight:700;background:#0d9488;border-color:#0d9488;">
                    <i class="bi bi-printer me-1"></i>Print Notice
                </button>
                <button class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal" style="border-radius:8px;font-size:.8rem;">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- ── EMAIL CONFIRM MODAL ── -->
<div class="modal fade" id="emailModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content rm-modal-content">
            <div class="rm-modal-header">
                <span class="rm-modal-title"><i class="bi bi-envelope-fill"></i> Send Email Reminder</span>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="emailModalBody" style="padding:22px;font-size:.85rem;"></div>
            <div class="modal-footer" style="border-top:1px solid #f1f5f9;padding:14px 22px;gap:.6rem;">
                <button class="btn btn-primary btn-sm" id="emailSendBtn" style="border-radius:8px;font-size:.8rem;font-weight:700;background:#0d9488;border-color:#0d9488;">
                    <i class="bi bi-send me-1"></i>Send Reminder Email
                </button>
                <button class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal" style="border-radius:8px;font-size:.8rem;">Cancel</button>
            </div>
        </div>
    </div>
</div>

<!-- ── MAIN TABLE ── -->
<div class="rm-table-card">
    <div class="rm-table-scroll">
        <table class="rm-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Record Code</th>
                    <th>Deceased Name</th>
                    <th>Payer</th>
                    <th>Urgency</th>
                    <th>Reminder Type</th>
                    <th>Days / Due Date</th>
                    <th>Outstanding Balance</th>
                    <th>Penalty (25%)</th>
                    <th>Last Payment</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reminders)): ?>
                    <?php foreach ($reminders as $i => $r): ?>
                    <?php
                        $rowCls = match($r['urgency']) {
                            'pullout'       => 'row-pullout',
                            'overdue'       => 'row-overdue',
                            'due_critical'  => 'row-critical',
                            'due_soon'      => 'row-soon',
                            'niche_unpaid'  => 'row-niche',
                            'exhume_unpaid' => 'row-exhume',
                            default         => '',
                        };
                    ?>
                    <tr class="<?= $rowCls ?>">
                        <td style="font-family:'JetBrains Mono',monospace;font-size:.7rem;color:#94a3b8;font-weight:700;"><?= $i + 1 ?></td>
                        <td><span class="rec-code"><?= htmlspecialchars($r['record_code']) ?></span></td>
                        <td style="font-weight:600;<?= $r['urgency']==='pullout'?'color:#fecaca;':'' ?>">
                            <?= htmlspecialchars($r['deceased_name']) ?>
                            <?php if (!empty($r['grave_type'])): ?>
                            <br><span class="badge bg-info text-dark" style="font-size:.58rem;"><?= htmlspecialchars($r['grave_type']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td style="<?= $r['urgency']==='pullout'?'color:#fca5a5;':'' ?>font-weight:500;">
                            <?= htmlspecialchars($r['payer_name'] ?? '—') ?>
                            <?php if (!empty($r['email'])): ?>
                            <br><small style="font-size:.62rem;color:<?= $r['urgency']==='pullout'?'#f87171':'#94a3b8' ?>;"><?= htmlspecialchars($r['email']) ?></small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="urg-badge <?= $r['urgency_class'] ?>">
                                <?= $r['urgency_icon'] ?> <?= htmlspecialchars($r['urgency_label']) ?>
                            </span>
                        </td>
                        <td style="font-size:.76rem;font-weight:500;color:#475569;">
                            <?= htmlspecialchars($r['reminder_type']) ?>
                        </td>
                        <td>
                            <span style="font-size:.76rem;font-weight:700;<?= in_array($r['urgency'],['pullout','overdue','due_critical'])?'color:#dc2626;':($r['urgency']==='due_soon'?'color:#d97706;':'color:#475569;') ?>">
                                <?= htmlspecialchars($r['days_label']) ?>
                            </span>
                            <?php if (!empty($r['due_date'])): ?>
                            <br><span class="due-chip">Due: <?= date('M j, Y', strtotime($r['due_date'])) ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (floatval($r['maintenance_balance']) > 0): ?>
                            <span class="bal-pill bp-maint">🔧 ₱<?= number_format($r['maintenance_balance'],2) ?></span><br>
                            <?php endif; ?>
                            <?php if (floatval($r['niche_balance']) > 0): ?>
                            <span class="bal-pill bp-niche">🏛 ₱<?= number_format($r['niche_balance'],2) ?></span><br>
                            <?php endif; ?>
                            <?php if (floatval($r['exhume_balance']) > 0): ?>
                            <span class="bal-pill bp-exhume">⚰ ₱<?= number_format($r['exhume_balance'],2) ?></span><br>
                            <?php endif; ?>
                            <span class="bal-pill bp-total mt-1">Total: ₱<?= number_format($r['total_bal'],2) ?></span>
                        </td>
                        <td>
                            <?php if ($r['penalty_applies'] && $r['penalty_amount'] > 0): ?>
                            <span class="penalty-chip">⚠ +₱<?= number_format($r['penalty_amount'],2) ?></span>
                            <br><small style="font-size:.62rem;color:#c2410c;font-weight:700;">
                                Total: ₱<?= number_format(floatval($r['maintenance_balance']) + $r['penalty_amount'],2) ?>
                            </small>
                            <?php else: ?>
                            <span style="color:#94a3b8;font-size:.75rem;">—</span>
                            <?php endif; ?>
                        </td>
                        <td style="font-size:.76rem;">
                            <?php $ld = $r['latest_date'] ?? $r['last_payment_date'] ?? null; ?>
                            <?= $ld ? date('M j, Y', strtotime($ld)) : '<span style="color:#94a3b8;">No record</span>' ?>
                        </td>
                        <td>
                            <div class="aab-wrap">
                                <!-- EMAIL -->
                                <button class="aab aab-email"
                                    title="Send Email Reminder"
                                    onclick='openEmailModal(<?= htmlspecialchars(json_encode([
                                        "id"           => $r["id"],
                                        "record_code"  => $r["record_code"],
                                        "deceased"     => $r["deceased_name"],
                                        "payer"        => $r["payer_name"] ?? "",
                                        "email"        => $r["email"] ?? "",
                                        "notice"       => $r["notice_msg"],
                                        "urgency"      => $r["urgency_label"],
                                        "type"         => $r["reminder_type"],
                                        "total_bal"    => number_format($r["total_bal"],2),
                                        "due_date"     => $r["due_date"] ?? "",
                                        "penalty"      => $r["penalty_applies"] ? number_format($r["penalty_amount"],2) : "",
                                    ])) ?>)'>
                                    <i class="bi bi-envelope-fill"></i>
                                </button>
                                <!-- PRINT -->
                                <button class="aab aab-print"
                                    title="Print Reminder Notice"
                                    onclick='openPrintModal(<?= htmlspecialchars(json_encode([
                                        "id"           => $r["id"],
                                        "record_code"  => $r["record_code"],
                                        "deceased"     => $r["deceased_name"],
                                        "payer"        => $r["payer_name"] ?? "",
                                        "email"        => $r["email"] ?? "",
                                        "block"        => $r["block"] ?? "",
                                        "lot"          => $r["lot"] ?? "",
                                        "grave_type"   => $r["grave_type"] ?? "",
                                        "burial_date"  => $r["burial_date"] ?? "",
                                        "notice"       => $r["notice_msg"],
                                        "urgency"      => $r["urgency_label"],
                                        "urgency_icon" => $r["urgency_icon"],
                                        "type"         => $r["reminder_type"],
                                        "total_bal"    => number_format($r["total_bal"],2),
                                        "maint_bal"    => number_format($r["maintenance_balance"],2),
                                        "niche_bal"    => number_format($r["niche_balance"],2),
                                        "exhume_bal"   => number_format($r["exhume_balance"],2),
                                        "due_date"     => $r["due_date"] ?? "",
                                        "penalty"      => $r["penalty_applies"] ? number_format($r["penalty_amount"],2) : "",
                                        "days_label"   => $r["days_label"],
                                    ])) ?>)'>
                                    <i class="bi bi-printer-fill"></i>
                                </button>
                                <!-- VIEW RECORD -->
                                <a href="view.php?id=<?= (int)$r['id'] ?>"
                                   class="aab aab-view" title="View Record">
                                    <i class="bi bi-arrow-right-circle"></i>
                                </a>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                <tr>
                    <td colspan="11">
                        <div class="rm-empty">
                            <i class="bi bi-bell-slash"></i>
                            <?php if (!empty($filters['search']) || !empty($activeLetter)): ?>
                            No reminders found matching your filters.
                            <?php else: ?>
                            🎉 No pending payment reminders. All records are up to date!
                            <?php endif; ?>
                            <br>
                            <a href="reminders.php" class="btn btn-sm btn-outline-secondary mt-2">
                                <i class="bi bi-x-circle me-1"></i>Clear Filters
                            </a>
                        </div>
                    </td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if (!empty($reminders)): ?>
    <div class="rm-footer">
        <span>
            Showing <strong><?= $totalReminders ?></strong> reminder<?= $totalReminders!==1?'s':'' ?>
            <?php if (!empty($activeLetter)): ?>&nbsp;·&nbsp; <strong style="color:#0f766e;">Letter <?= htmlspecialchars($activeLetter) ?></strong><?php endif; ?>
            <?php if (!empty($filters['urgency']) && $filters['urgency']!=='all'): ?>&nbsp;·&nbsp; <strong style="color:#dc2626;"><?= htmlspecialchars(ucwords(str_replace('_',' ',$filters['urgency']))) ?></strong> filter active<?php endif; ?>
        </span>
        <div class="d-flex gap-2 flex-wrap align-items-center">
            <?php if ($counts['pullout'] > 0): ?>
            <span class="urg-badge urg-pullout">⚫ <?= $counts['pullout'] ?> Pull-Out</span>
            <?php endif; ?>
            <?php if ($counts['overdue'] > 0): ?>
            <span class="urg-badge urg-overdue">🔴 <?= $counts['overdue'] ?> Overdue</span>
            <?php endif; ?>
            <?php if ($counts['due_soon'] > 0): ?>
            <span class="urg-badge urg-soon">🟡 <?= $counts['due_soon'] ?> Due Soon</span>
            <?php endif; ?>
            <span style="font-size:.75rem;color:#94a3b8;">Auto-refresh in <span id="refreshCountdown">5:00</span></span>
        </div>
    </div>
    <?php endif; ?>
</div>

</div><!-- /container -->
</div><!-- /rm-page -->

<!-- Toast -->
<div class="rm-toast" id="rmToast">
    <span id="rmToastIcon" style="font-size:1.1rem;"></span>
    <div>
        <div id="rmToastMsg" style="font-weight:700;margin-bottom:.18rem;"></div>
        <div id="rmToastSub" style="font-size:.72rem;color:#64748b;font-weight:400;line-height:1.4;"></div>
    </div>
</div>

<script>
// ── PRINT MODAL ─────────────────────────────────────────────────────────────
function openPrintModal(r) {
    const today = new Date().toLocaleDateString('en-PH',{year:'numeric',month:'long',day:'numeric'});
    const hasNiche   = parseFloat(r.niche_bal.replace(/,/g,'')) > 0;
    const hasMaint   = parseFloat(r.maint_bal.replace(/,/g,'')) > 0;
    const hasExhume  = parseFloat(r.exhume_bal.replace(/,/g,'')) > 0;
    const hasPenalty = r.penalty && r.penalty.length > 0;

    const urgColors = {
        'FOR PULL-OUT'   : '#dc2626',
        'OVERDUE'        : '#f97316',
        'DUE VERY SOON'  : '#ea580c',
        'DUE SOON'       : '#d97706',
        'NICHE BALANCE'  : '#2563eb',
        'EXHUME FEE'     : '#7c3aed',
    };
    const urgColor = urgColors[r.urgency] || '#0d1b2a';

    document.getElementById('printModalBody').innerHTML = `
    <div id="printable-notice" style="font-family:'Sora',sans-serif;max-width:680px;margin:0 auto;">
        <!-- Header -->
        <div style="text-align:center;padding:24px 0 16px;border-bottom:3px solid #0d1b2a;margin-bottom:20px;">
            <div style="font-size:.7rem;font-weight:700;text-transform:uppercase;letter-spacing:.12em;color:#64748b;margin-bottom:6px;">Republic of the Philippines · Local Government Unit</div>
            <div style="font-size:1.5rem;font-weight:800;color:#0d1b2a;letter-spacing:-.02em;">CEMETERY OFFICE</div>
            <div style="font-size:.85rem;font-weight:600;color:#475569;margin-top:4px;">Official Payment Reminder Notice</div>
            <div style="margin-top:14px;">
                <span style="background:${urgColor};color:#fff;padding:6px 20px;border-radius:20px;font-size:.8rem;font-weight:800;letter-spacing:.05em;">
                    ${r.urgency_icon} ${r.urgency} NOTICE
                </span>
            </div>
        </div>

        <!-- Notice meta -->
        <div style="display:flex;justify-content:space-between;margin-bottom:20px;font-size:.78rem;color:#64748b;">
            <div><strong style="color:#1c2536;">Notice Date:</strong> ${today}</div>
            <div><strong style="color:#1c2536;">Record Code:</strong> <code style="color:#2563eb;font-weight:700;">${r.record_code}</code></div>
            <div><strong style="color:#1c2536;">Type:</strong> ${r.type}</div>
        </div>

        <!-- Recipient -->
        <div style="background:#f8fafc;border-radius:10px;padding:16px 20px;margin-bottom:18px;border-left:4px solid #0d1b2a;">
            <div style="font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:#94a3b8;margin-bottom:8px;">Addressed To</div>
            <div style="font-size:1rem;font-weight:800;color:#0d1b2a;">${r.payer || '—'}</div>
            ${r.email ? `<div style="font-size:.78rem;color:#64748b;margin-top:3px;">${r.email}</div>` : ''}
        </div>

        <!-- Deceased info -->
        <div style="background:#f8fafc;border-radius:10px;padding:14px 20px;margin-bottom:18px;">
            <div style="font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:#94a3b8;margin-bottom:8px;">Deceased Information</div>
            <table style="width:100%;font-size:.8rem;">
                <tr><td style="color:#64748b;padding:3px 0;width:40%;">Name of Deceased:</td><td style="font-weight:700;color:#0d1b2a;">${r.deceased}</td></tr>
                <tr><td style="color:#64748b;padding:3px 0;">Grave Type:</td><td style="font-weight:600;">${r.grave_type || '—'}</td></tr>
                <tr><td style="color:#64748b;padding:3px 0;">Location:</td><td style="font-weight:600;">${[r.block?'Block '+r.block:'',r.lot?'Lot '+r.lot:''].filter(Boolean).join(', ')||'—'}</td></tr>
                <tr><td style="color:#64748b;padding:3px 0;">Burial Date:</td><td style="font-weight:600;">${r.burial_date ? new Date(r.burial_date).toLocaleDateString('en-PH',{year:'numeric',month:'long',day:'numeric'}) : '—'}</td></tr>
            </table>
        </div>

        <!-- Financial summary -->
        <div style="background:#fff9f9;border:1.5px solid #fecaca;border-radius:10px;padding:16px 20px;margin-bottom:18px;">
            <div style="font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:#94a3b8;margin-bottom:10px;">Outstanding Balance Summary</div>
            ${hasMaint  ? `<div style="display:flex;justify-content:space-between;padding:5px 0;border-bottom:1px solid #f1f5f9;font-size:.82rem;"><span>🔧 Maintenance Fee</span><strong style="color:#854d0e;">₱${r.maint_bal}</strong></div>` : ''}
            ${hasNiche  ? `<div style="display:flex;justify-content:space-between;padding:5px 0;border-bottom:1px solid #f1f5f9;font-size:.82rem;"><span>🏛 Niche Balance</span><strong style="color:#1e40af;">₱${r.niche_bal}</strong></div>` : ''}
            ${hasExhume ? `<div style="display:flex;justify-content:space-between;padding:5px 0;border-bottom:1px solid #f1f5f9;font-size:.82rem;"><span>⚰ Exhume Fee</span><strong style="color:#6d28d9;">₱${r.exhume_bal}</strong></div>` : ''}
            ${hasPenalty ? `<div style="display:flex;justify-content:space-between;padding:5px 0;border-bottom:1px solid #fed7aa;font-size:.82rem;background:#fff7ed;margin:4px -8px;padding-left:8px;padding-right:8px;border-radius:6px;"><span style="color:#c2410c;font-weight:700;">⚠ Late Penalty (25%)</span><strong style="color:#c2410c;">+₱${r.penalty}</strong></div>` : ''}
            <div style="display:flex;justify-content:space-between;padding:8px 0 2px;font-size:.95rem;border-top:2px solid #dc2626;margin-top:6px;">
                <strong>TOTAL AMOUNT DUE</strong>
                <strong style="color:#dc2626;font-size:1.05rem;">₱${r.total_bal}</strong>
            </div>
            ${r.due_date ? `<div style="font-size:.72rem;color:#dc2626;font-weight:600;margin-top:4px;">⚠ Payment deadline: ${new Date(r.due_date).toLocaleDateString('en-PH',{year:'numeric',month:'long',day:'numeric'})}</div>` : ''}
        </div>

        <!-- LGU Notice -->
        <div style="background:#fff3cd;border-left:4px solid #d97706;border-radius:0 10px 10px 0;padding:14px 18px;margin-bottom:20px;">
            <div style="font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:#92400e;margin-bottom:6px;">📋 Official Notice</div>
            <div style="font-size:.8rem;color:#78350f;line-height:1.65;">${r.notice}</div>
        </div>

        <!-- Footer -->
        <div style="display:flex;justify-content:space-between;align-items:flex-end;margin-top:28px;padding-top:18px;border-top:2px solid #e2e8f0;">
            <div style="font-size:.7rem;color:#94a3b8;max-width:280px;line-height:1.5;">
                This is an official notice from the LGU Cemetery Office.<br>
                Please present this document when making payment.
            </div>
            <div style="text-align:center;">
                <div style="border-top:1.5px solid #0d1b2a;width:180px;margin-bottom:5px;"></div>
                <div style="font-size:.72rem;font-weight:700;color:#0d1b2a;">Cemetery Administrator</div>
                <div style="font-size:.65rem;color:#94a3b8;">Authorized Signature</div>
            </div>
        </div>

        <div style="text-align:center;margin-top:20px;font-size:.65rem;color:#cbd5e1;">
            Generated ${today} · LGU Cemetery Management System
        </div>
    </div>`;

    new bootstrap.Modal(document.getElementById('printModal')).show();
}

function triggerPrint() {
    const content = document.getElementById('printable-notice').innerHTML;
    const w = window.open('', '', 'width=800,height=900');
    w.document.write(`
        <!DOCTYPE html><html><head>
        <title>Payment Reminder Notice</title>
        <link href="https://fonts.googleapis.com/css2?family=Sora:wght@400;600;700;800&display=swap" rel="stylesheet">
        <style>body{font-family:'Sora',sans-serif;margin:32px;color:#1c2536;} @page{margin:20mm;}</style>
        </head><body>${content}<script>window.onload=()=>{window.print();window.close();}<\/script></body></html>
    `);
    w.document.close();
}

// ── EMAIL MODAL ─────────────────────────────────────────────────────────────
let currentEmailData = null;

function openEmailModal(r) {
    currentEmailData = r;
    const hasEmail = r.email && r.email.length > 3;

    document.getElementById('emailModalBody').innerHTML = `
    <div style="font-family:'Sora',sans-serif;">
        ${!hasEmail ? `<div class="alert" style="background:#fff7ed;border:1.5px solid #fed7aa;border-radius:10px;color:#92400e;font-size:.8rem;padding:12px 16px;margin-bottom:16px;">
            <i class="bi bi-exclamation-triangle-fill me-1"></i>
            <strong>No email on record</strong> for this payer. You can enter one below or update the record.
        </div>` : ''}
        <table style="width:100%;font-size:.82rem;margin-bottom:16px;">
            <tr><td style="color:#64748b;padding:5px 0;width:38%;">Payer:</td><td style="font-weight:700;">${r.payer||'—'}</td></tr>
            <tr><td style="color:#64748b;padding:5px 0;">Deceased:</td><td>${r.deceased}</td></tr>
            <tr><td style="color:#64748b;padding:5px 0;">Reminder Type:</td><td><strong style="color:#dc2626;">${r.urgency} — ${r.type}</strong></td></tr>
            <tr><td style="color:#64748b;padding:5px 0;">Total Balance:</td><td><strong style="color:#dc2626;font-size:.95rem;">₱${r.total_bal}</strong></td></tr>
            ${r.penalty ? `<tr><td style="color:#64748b;padding:5px 0;">Penalty (25%):</td><td style="color:#c2410c;font-weight:700;">+₱${r.penalty}</td></tr>` : ''}
            ${r.due_date ? `<tr><td style="color:#64748b;padding:5px 0;">Due Date:</td><td style="color:#dc2626;font-weight:700;">${r.due_date}</td></tr>` : ''}
        </table>

        <div style="margin-bottom:14px;">
            <label style="font-size:.7rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#64748b;display:block;margin-bottom:.3rem;">Send To (Email Address)</label>
            <input type="email" id="emailTo" class="form-control" style="border-radius:8px;font-size:.85rem;"
                value="${r.email||''}" placeholder="payer@email.com">
        </div>

        <div style="background:#f8fafc;border-radius:10px;padding:14px;font-size:.78rem;color:#475569;line-height:1.65;border-left:3px solid #0d9488;">
            <strong style="color:#1c2536;display:block;margin-bottom:6px;">📧 Email Preview</strong>
            <strong>Subject:</strong> Payment Reminder — ${r.type} · ${r.deceased}<br><br>
            ${r.notice}
            <br><br>
            Please visit the LGU Cemetery Office or contact us to settle your account at your earliest convenience.
        </div>
    </div>`;

    document.getElementById('emailSendBtn').onclick = () => sendReminderEmail(r);
    new bootstrap.Modal(document.getElementById('emailModal')).show();
}

function sendReminderEmail(r) {
    const emailTo = document.getElementById('emailTo').value.trim();
    if (!emailTo || !emailTo.includes('@')) {
        showRMToast('error', 'Invalid Email', 'Please enter a valid email address.');
        return;
    }

    // Submit to server via AJAX
    const btn = document.getElementById('emailSendBtn');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Sending…';

    fetch('send_reminder_email.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            record_id: r.id,
            email_to:  emailTo,
            subject:   `Payment Reminder — ${r.type} · ${r.deceased}`,
            message:   r.notice,
            payer:     r.payer,
            deceased:  r.deceased,
            urgency:   r.urgency,
            total_bal: r.total_bal,
            due_date:  r.due_date,
            penalty:   r.penalty,
        })
    })
    .then(res => res.json())
    .then(data => {
        bootstrap.Modal.getInstance(document.getElementById('emailModal')).hide();
        if (data.success) {
            showRMToast('success', 'Reminder Sent!', `Email delivered to ${emailTo}`);
        } else {
            showRMToast('error', 'Send Failed', data.message || 'Could not send email. Please try again.');
        }
    })
    .catch(() => {
        bootstrap.Modal.getInstance(document.getElementById('emailModal')).hide();
        showRMToast('error', 'Network Error', 'Could not reach the server. Check connection.');
    })
    .finally(() => {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-send me-1"></i>Send Reminder Email';
    });
}

// ── PRINT ALL ─────────────────────────────────────────────────────────────
function printAllReminders() {
    window.print();
}

// ── TOAST ─────────────────────────────────────────────────────────────────
let toastTimer;
function showRMToast(type, msg, sub) {
    const toast = document.getElementById('rmToast');
    const icons = { success:'✅', error:'❌', info:'ℹ️' };
    toast.className = 'rm-toast t-' + type;
    document.getElementById('rmToastIcon').textContent = icons[type] || 'ℹ️';
    document.getElementById('rmToastMsg').textContent  = msg;
    document.getElementById('rmToastSub').textContent  = sub || '';
    toast.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => toast.classList.remove('show'), 5500);
    toast.onclick = () => toast.classList.remove('show');
}

// ── AUTO-REFRESH COUNTDOWN ────────────────────────────────────────────────
let refreshSecs = 5 * 60;
setInterval(() => {
    refreshSecs--;
    if (refreshSecs <= 0) location.reload();
    const m = Math.floor(refreshSecs / 60);
    const s = refreshSecs % 60;
    const el = document.getElementById('refreshCountdown');
    if (el) el.textContent = m + ':' + String(s).padStart(2,'0');
}, 1000);
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>