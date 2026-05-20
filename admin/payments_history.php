<?php
/**
 * Admin - Payments History (IMPROVED v6 - A-Z Alphabetical Filter)
 * Cemetery Records & Payment Management System
 *
 * FIXES:
 *  - Search only targets payer_name and or_number (NOT deceased_name/record_code)
 *  - Letter (A-Z) filter is preserved when the search form is submitted
 *  - Search form preserves letter param via hidden input
 *  - Locked/archived records are HIDDEN from this table entirely
 *
 * PULL-OUT FIX:
 *  - Pull-out detection follows LGU policy EXACTLY:
 *    A) No New Niche payment ever + 5 years from burial_date → PULL-OUT
 *    B) Has New Niche payment + 3 years from last New Niche payment date → PULL-OUT
 *    Status = 'PAID' records are always excluded.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Payments History';
global $db;

$flashStatus = $_GET['status'] ?? '';
$emailNote   = ($_GET['email'] ?? '') === 'sent';

$successMessage = match($flashStatus) {
    'added'   => '✅ Payment added successfully!' . ($emailNote ? ' Receipt emailed to payer.' : ''),
    'updated' => '✅ Payment updated successfully!',
    default   => '',
};
$errorMessage = match($_GET['error'] ?? '') {
    'not_found' => 'Payment not found.',
    'locked'    => 'This record is locked.',
    default     => '',
};

$highlightPaymentId = (int)($_GET['highlight'] ?? 0);
$paymentTypes = ['New Niche', 'Maintenance Fee', 'Exhume'];

// ── FILTERS ────────────────────────────────────────────────────────────────
$filters = [
    'search'     => sanitize($_GET['search']     ?? ''),
    'status'     => sanitize($_GET['status']     ?? ''),
    'type'       => sanitize($_GET['type']       ?? ''),
    'date_start' => sanitize($_GET['date_start'] ?? ''),
    'date_end'   => sanitize($_GET['date_end']   ?? ''),
    'letter'     => sanitize($_GET['letter']     ?? ''),
];
if ($filters['status'] === 'added') $filters['status'] = '';
if ($filters['status'] === 'FOR_PULLOUT') $filters['status'] = 'FOR_PULLOUT';


// Validate letter filter (A-Z only)
$activeLetter = '';
if (!empty($filters['letter'])) {
    $l = strtoupper(trim($filters['letter']));
    if (strlen($l) === 1 && $l >= 'A' && $l <= 'Z') {
        $activeLetter = $l;
    }
}

// ── QUERY ──────────────────────────────────────────────────────────────────
$whereClauses = [
    "1=1",
    "cr.is_locked = 0"   // ← FIX: always exclude archived/locked records
];
$bindings     = [];

// FIX: Search ONLY payer_name and or_number
if (!empty($filters['search'])) {
    $whereClauses[] = "(p_latest.payer_name LIKE :s1 OR p_latest.or_number LIKE :s2)";
    $bindings[':s1'] = '%' . $filters['search'] . '%';
    $bindings[':s2'] = '%' . $filters['search'] . '%';
}
if (!empty($filters['type']) && in_array($filters['type'], $paymentTypes)) {
    $whereClauses[] = "EXISTS (SELECT 1 FROM payments px WHERE px.record_id = cr.id AND px.particulars = :ptype AND px.status = 'confirmed')";
    $bindings[':ptype'] = $filters['type'];
}
if (!empty($filters['date_start'])) {
    $whereClauses[] = "p_latest.latest_date >= :date_start";
    $bindings[':date_start'] = $filters['date_start'];
}
if (!empty($filters['date_end'])) {
    $whereClauses[] = "p_latest.latest_date <= :date_end";
    $bindings[':date_end'] = $filters['date_end'];
}
// A-Z letter filter on payer_name
if (!empty($activeLetter)) {
    $whereClauses[] = "cr.payer_name LIKE :alpha_letter";
    $bindings[':alpha_letter'] = $activeLetter . '%';
}

$whereSQL = implode(' AND ', $whereClauses);

$sql = "
    SELECT
        cr.id,
        cr.record_code,
        cr.deceased_name,
        cr.block,
        cr.lot,
        cr.burial_date,
        cr.date_of_death,
        cr.grave_type,
        cr.status AS record_status,

        COALESCE(cr.total_due,        0) AS niche_due,
        COALESCE(cr.maintenance_due,  0) AS maintenance_due,
        COALESCE(cr.exhume_due,       0) AS exhume_due,

        COALESCE(ps.niche_paid,       0) AS niche_paid,
        COALESCE(ps.maintenance_paid, 0) AS maintenance_paid,
        COALESCE(ps.exhume_paid,      0) AS exhume_paid,

        GREATEST(0, COALESCE(cr.total_due,       0) - COALESCE(ps.niche_paid,       0)) AS niche_balance,
        GREATEST(0, COALESCE(cr.maintenance_due, 0) - COALESCE(ps.maintenance_paid, 0)) AS maintenance_balance,
        GREATEST(0, COALESCE(cr.exhume_due,      0) - COALESCE(ps.exhume_paid,      0)) AS exhume_balance,

        p_latest.payer_name   AS payer_name,
        p_latest.or_number    AS latest_or,
        p_latest.latest_date  AS latest_date,
        p_latest.particulars  AS latest_type,
        p_latest.latest_id    AS latest_payment_id,

        COALESCE(pnd.pending_count, 0) AS pending_count,
        cr.last_payment_date,

        COALESCE(pts.has_new_niche,      0) AS has_new_niche,
        COALESCE(pts.has_maintenance,    0) AS has_maintenance,
        COALESCE(pts.has_exhume,         0) AS has_exhume,
        COALESCE(pts.new_niche_total,    0) AS new_niche_total,
        COALESCE(pts.maintenance_total,  0) AS maintenance_total,
        COALESCE(pts.exhume_total,       0) AS exhume_total,
        COALESCE(pts.new_niche_count,    0) AS new_niche_count,
        COALESCE(pts.maintenance_count,  0) AS maintenance_count,
        COALESCE(pts.exhume_count,       0) AS exhume_count

    FROM cemetery_records cr

    LEFT JOIN (
        SELECT record_id,
            COALESCE(SUM(CASE WHEN particulars='New Niche'       THEN amount ELSE 0 END),0) AS niche_paid,
            COALESCE(SUM(CASE WHEN particulars='Maintenance Fee' THEN amount ELSE 0 END),0) AS maintenance_paid,
            COALESCE(SUM(CASE WHEN particulars='Exhume'          THEN amount ELSE 0 END),0) AS exhume_paid
        FROM payments WHERE status='confirmed' GROUP BY record_id
    ) ps ON ps.record_id = cr.id

    LEFT JOIN (
        SELECT p1.record_id, p1.payer_name, p1.or_number, p1.particulars,
               p1.date_paid AS latest_date, p1.id AS latest_id
        FROM payments p1
        INNER JOIN (
            SELECT record_id, MAX(id) AS max_id
            FROM payments WHERE status='confirmed' GROUP BY record_id
        ) p2 ON p1.id = p2.max_id
        WHERE p1.status='confirmed'
    ) p_latest ON p_latest.record_id = cr.id

    LEFT JOIN (
        SELECT record_id, COUNT(*) AS pending_count
        FROM payments WHERE status='pending' GROUP BY record_id
    ) pnd ON pnd.record_id = cr.id

    LEFT JOIN (
        SELECT record_id,
            MAX(CASE WHEN particulars = 'New Niche'       AND status='confirmed' THEN 1 ELSE 0 END) AS has_new_niche,
            MAX(CASE WHEN particulars = 'Maintenance Fee' AND status='confirmed' THEN 1 ELSE 0 END) AS has_maintenance,
            MAX(CASE WHEN particulars = 'Exhume'          AND status='confirmed' THEN 1 ELSE 0 END) AS has_exhume,
            SUM(CASE WHEN particulars = 'New Niche'       AND status='confirmed' THEN amount ELSE 0 END) AS new_niche_total,
            SUM(CASE WHEN particulars = 'Maintenance Fee' AND status='confirmed' THEN amount ELSE 0 END) AS maintenance_total,
            SUM(CASE WHEN particulars = 'Exhume'          AND status='confirmed' THEN amount ELSE 0 END) AS exhume_total,
            COUNT(CASE WHEN particulars = 'New Niche'       AND status='confirmed' THEN 1 END) AS new_niche_count,
            COUNT(CASE WHEN particulars = 'Maintenance Fee' AND status='confirmed' THEN 1 END) AS maintenance_count,
            COUNT(CASE WHEN particulars = 'Exhume'          AND status='confirmed' THEN 1 END) AS exhume_count
        FROM payments GROUP BY record_id
    ) pts ON pts.record_id = cr.id

    WHERE {$whereSQL}
    ORDER BY cr.deceased_name ASC
";

$db->query($sql);
foreach ($bindings as $k => $v) $db->bind($k, $v);
$records = $db->resultSet() ?: [];

$currentYear = (int)date('Y');

// ── MONITORING NOTIFICATIONS ───────────────────────────────────────────────
$monitoringAlerts = [];

foreach ($records as &$r) {
    $nichePaid  = floatval($r['niche_paid']);
    $maintPaid  = floatval($r['maintenance_paid']);
    $exhumePaid = floatval($r['exhume_paid']);
    $nicheDue   = floatval($r['niche_due']);
    $maintDue   = floatval($r['maintenance_due']);
    $exhumeDue  = floatval($r['exhume_due']);

    $nicheBal   = floatval($r['niche_balance']);
    $maintBal   = floatval($r['maintenance_balance']);
    $exhumeBal  = floatval($r['exhume_balance']);

    $totalPaid = $nichePaid + $maintPaid + $exhumePaid;
    $totalBal  = $nicheBal + $maintBal + $exhumeBal;

    $r['total_paid_all'] = $totalPaid;
    $r['total_bal_all']  = $totalBal;
    $r['niche_locked']   = $nicheDue > 0 && $nicheBal <= 0;

    $r['monitoring_status']      = 'active';
    $r['penalty_amount']         = 0;
    $r['penalty_applicable']     = false;
    $r['days_overdue']           = 0;
    $r['days_until_due']         = null;
    $r['monitoring_due_date']    = null;
    $r['monitoring_notify_msg']  = '';

    $today    = new DateTime();
    $todayStr = $today->format('Y-m-d');

    $safeDateParse = function(?string $dateStr): ?DateTime {
        if (empty($dateStr)) return null;
        try {
            return new DateTime($dateStr);
        } catch (\Exception $e) {
            return null;
        }
    };

    // ── STEP 1: PULL-OUT DETECTION ─────────────────────────────────────────
    // LGU POLICY (per photo):
    //   A) If client has NEVER paid New Niche: pull-out after 5 years from burial_date
    //   B) If client HAS paid New Niche: pull-out after 3 years from last New Niche payment date
    //   status = 'PAID' records are always excluded from pull-out.
    $isPullout = false;

    // Fetch last New Niche payment date for this record
    $db->query("
        SELECT MAX(date_paid) AS last_niche_date
        FROM payments
        WHERE record_id = :rid AND particulars = 'New Niche' AND status = 'confirmed'
    ");
    $db->bind(':rid', $r['id']);
    $nichePayRow    = $db->single();
    $lastNicheDate  = $nichePayRow['last_niche_date'] ?? null;
    $hasNichePayment = !empty($lastNicheDate);

    if (strtoupper($r['record_status']) !== 'PAID') {
        if ($hasNichePayment) {
            // Policy B: 3 years after last New Niche payment → pull-out
            $yearsElapsed = (time() - strtotime($lastNicheDate)) / (365.25 * 86400);
            if ($yearsElapsed >= 3) {
                $isPullout    = true;
                $anchorLabel  = 'last New Niche payment';
                $anchorYears  = (int)floor($yearsElapsed);
                $refDate      = $lastNicheDate;
            }
        } elseif (!empty($r['burial_date'])) {
            // Policy A: 5 years from burial date without any New Niche payment → pull-out
            $yearsElapsed = (time() - strtotime($r['burial_date'])) / (365.25 * 86400);
            if ($yearsElapsed >= 5) {
                $isPullout    = true;
                $anchorLabel  = 'burial date';
                $anchorYears  = (int)floor($yearsElapsed);
                $refDate      = $r['burial_date'];
            }
        }
    }

    if ($isPullout) {
        $r['monitoring_status'] = 'pullout';

        $r['monitoring_notify_msg'] = "⚫ Critical Alert: Record for {$r['deceased_name']} ({$r['record_code']}) — no renewal payment for {$anchorYears} year(s) since {$anchorLabel} on " . date('M j, Y', strtotime($refDate)) . ". Status set to PULL-OUT. Immediate action required.";

        $monitoringAlerts[] = [
            'type'      => 'pullout',
            'name'      => $r['deceased_name'],
            'code'      => $r['record_code'],
            'message'   => ucfirst($anchorLabel) . " {$anchorYears} year(s) ago with no renewal. Status: PULL-OUT. Immediate action required.",
            'notify'    => $r['monitoring_notify_msg'],
            'record_id' => $r['id'],
        ];
    }

    // ── STEP 2: OVERDUE + PENALTY DETECTION ───────────────────────────────
    if (!$isPullout && $maintBal > 0 && !empty($r['burial_date'])) {
        $dueDate    = new DateTime(date('Y-m-d', strtotime($r['burial_date'] . ' +1 year')));
        $dueDateStr = $dueDate->format('Y-m-d');
        $r['monitoring_due_date'] = $dueDateStr;

        if ($todayStr > $dueDateStr) {
            $daysOverdue  = (int)$today->diff($dueDate)->days;
            $penalty      = round($maintBal * 0.25, 2);
            $totalPayable = $maintBal + $penalty;

            $r['days_overdue']       = $daysOverdue;
            $r['penalty_amount']     = $penalty;
            $r['penalty_applicable'] = true;
            $r['monitoring_status']  = 'overdue';
            $r['monitoring_notify_msg'] = "❌ Overdue Notice: Payment for {$r['deceased_name']} is overdue since " . date('M j, Y', strtotime($dueDateStr)) . ". 💰 Original Amount: ₱" . number_format($maintBal, 2) . " ⚠️ Penalty (25%): ₱" . number_format($penalty, 2) . " 💵 Total Payable: ₱" . number_format($totalPayable, 2);

            $monitoringAlerts[] = [
                'type'      => 'overdue',
                'name'      => $r['deceased_name'],
                'code'      => $r['record_code'],
                'message'   => "Overdue ₱" . number_format($maintBal, 2) . " + 25% penalty ₱" . number_format($penalty, 2) . " = Total ₱" . number_format($totalPayable, 2),
                'notify'    => $r['monitoring_notify_msg'],
                'record_id' => $r['id'],
                'days'      => $daysOverdue,
            ];
        } else {
            $daysUntilDue = (int)$today->diff($dueDate)->days;
            if ($daysUntilDue <= 7) {
                $r['days_until_due']     = $daysUntilDue;
                $r['monitoring_status']  = 'due_soon';
                $r['monitoring_notify_msg'] = "⚠️ Reminder: Payment for {$r['deceased_name']} is due on " . date('M j, Y', strtotime($dueDateStr)) . ". Please settle before the deadline to avoid penalties. Amount: ₱" . number_format($maintBal, 2);

                $monitoringAlerts[] = [
                    'type'      => 'due_soon',
                    'name'      => $r['deceased_name'],
                    'code'      => $r['record_code'],
                    'message'   => "Due in {$daysUntilDue} day(s) — ₱" . number_format($maintBal, 2) . ". Settle before " . date('M j, Y', strtotime($dueDateStr)) . " to avoid 25% penalty.",
                    'notify'    => $r['monitoring_notify_msg'],
                    'record_id' => $r['id'],
                    'days'      => $daysUntilDue,
                ];
            }
        }
    }

    // ── STEP 3: EXHUME NOTICE LOGIC ───────────────────────────────────────
    $qualifiesForExhumeNotice = false;
    $overdueMaintYears        = 0;
    $leaseExpiry              = null;

    if (!empty($r['burial_date'])) {
        $expiry      = date('Y-m-d', strtotime($r['burial_date'] . ' +5 years'));
        $leaseExpiry = $expiry;

        if ($expiry < date('Y-m-d')) {
            $expiryYear = (int)date('Y', strtotime($expiry));
            $db->query("SELECT DISTINCT coverage_year FROM payments
                        WHERE record_id = :id AND particulars = 'Maintenance Fee' AND status = 'confirmed'");
            $db->bind(':id', $r['id']);
            $paidYears = array_column($db->resultSet() ?: [], 'coverage_year');
            for ($y = $expiryYear; $y < $currentYear; $y++) {
                if (!in_array($y, $paidYears)) $overdueMaintYears++;
            }

            $yearsFromBurial = !empty($r['burial_date'])
                ? (time() - strtotime($r['burial_date'])) / (365.25 * 86400)
                : 0;
            if ($overdueMaintYears >= 3) $qualifiesForExhumeNotice = true;
            if ($yearsFromBurial >= 5 && $totalBal > 0) $qualifiesForExhumeNotice = true;
        }
    }

    if (($r['record_status'] ?? '') === 'FOR_PULLOUT') $qualifiesForExhumeNotice = true;
    if ($exhumeDue > 0) $qualifiesForExhumeNotice = true;

    $r['lease_expiry']        = $leaseExpiry;
    $r['overdue_maint_years'] = $overdueMaintYears;

    $exhumeFeePaid = ($exhumeDue > 0 && $exhumePaid >= $exhumeDue);
    $r['exhum_notice']    = $qualifiesForExhumeNotice && !$exhumeFeePaid;
    $r['pullout_and_exhume_unpaid'] = ($r['monitoring_status'] === 'pullout') && $qualifiesForExhumeNotice && !$exhumeFeePaid;
    $r['exhume_fee_paid'] = $exhumeFeePaid;
    $r['exhume_locked']   = $exhumeFeePaid;
    $r['exhume_auto_due'] = $qualifiesForExhumeNotice && !$exhumeFeePaid && $exhumeDue > 0;

    // ── STEP 4: DISPLAY STATUS ────────────────────────────────────────────
    if ($r['monitoring_status'] === 'pullout') {
        $r['display_status']      = 'Pull-Out';
        $r['status_class']        = 'status-pullout';
        $r['also_exhume_notice']  = $r['exhum_notice'];
    } elseif ($r['exhum_notice']) {
        $r['also_exhume_notice']  = false;
        $r['display_status'] = 'For Exhum. Notice';
        $r['status_class']   = 'status-notice';
    } elseif ($exhumeFeePaid) {
        $r['also_exhume_notice']  = false;
        $remainingBal = $nicheBal + $maintBal;
        if ($remainingBal <= 0 && $totalPaid > 0) {
            $r['display_status'] = 'Paid';
            $r['status_class']   = 'status-paid';
        } elseif ($totalPaid > 0) {
            $r['display_status'] = 'Partial';
            $r['status_class']   = 'status-partial';
        } else {
            $r['display_status'] = 'Unpaid';
            $r['status_class']   = 'status-overdue';
        }
    } elseif ($r['monitoring_status'] === 'overdue') {
        $r['also_exhume_notice']  = false;
        $r['display_status'] = 'Maint. Overdue';
        $r['status_class']   = 'status-overdue';
    } elseif ($r['monitoring_status'] === 'due_soon') {
        $r['also_exhume_notice']  = false;
        $r['display_status'] = 'Due Soon';
        $r['status_class']   = 'status-due-soon';
    } elseif ($overdueMaintYears > 0 && $totalBal > 0) {
        $r['also_exhume_notice']  = false;
        $r['display_status'] = 'Maint. Overdue';
        $r['status_class']   = 'status-overdue';
    } elseif ($totalBal <= 0 && $totalPaid > 0) {
        $r['also_exhume_notice']  = false;
        $r['display_status'] = 'Paid';
        $r['status_class']   = 'status-paid';
    } elseif ($totalPaid > 0) {
        $r['also_exhume_notice']  = false;
        $r['display_status'] = 'Partial';
        $r['status_class']   = 'status-partial';
    } else {
        $r['also_exhume_notice']  = false;
        $r['display_status'] = 'Unpaid';
        $r['status_class']   = 'status-overdue';
    }

    // ── STEP 5: ROW MONITORING BADGE ─────────────────────────────────────
    if ($r['monitoring_status'] === 'pullout') {
        $r['row_monitor_badge']    = 'pullout';
        $r['row_monitor_label']    = '⚫ PULL-OUT';
        $r['row_monitor_sublabel'] = ($r['also_exhume_notice'] ?? false)
            ? 'No renewal 3+ yrs / No payment 5+ yrs · ⚰ Exhume Notice'
            : 'No renewal 3+ yrs / No payment 5+ yrs';
    } elseif ($r['monitoring_status'] === 'overdue') {
        $r['row_monitor_badge']    = 'overdue';
        $r['row_monitor_label']    = '🔴 OVERDUE';
        $r['row_monitor_sublabel'] = '+₱' . number_format($r['penalty_amount'], 2) . ' penalty';
    } elseif ($r['monitoring_status'] === 'due_soon') {
        $r['row_monitor_badge']    = 'due_soon';
        $r['row_monitor_label']    = '🟡 DUE SOON';
        $r['row_monitor_sublabel'] = 'In ' . $r['days_until_due'] . ' day(s)';
    } elseif ($r['display_status'] === 'Paid') {
        $r['row_monitor_badge']    = 'paid';
        $r['row_monitor_label']    = '🟢 PAID';
        $r['row_monitor_sublabel'] = 'All settled';
    } else {
        $r['row_monitor_badge']    = 'active';
        $r['row_monitor_label']    = '🟢 ACTIVE';
        $r['row_monitor_sublabel'] = 'Up to date';
    }
}
unset($r);

// Apply status filter AFTER computing display_status
if (!empty($filters['status'])) {
    $statusMap = [
        'FOR_PULLOUT' => 'Pull-Out',
        'Pull-Out'    => 'Pull-Out',
        'Overdue'     => 'Overdue',
        'Exhum'       => 'Exhum',
        'Paid'        => 'Paid',
        'Partial'     => 'Partial',
        'Unpaid'      => 'Unpaid',
        'Due'         => 'Due',
    ];
    $filterVal = $statusMap[$filters['status']] ?? $filters['status'];
    $records = array_filter($records, fn($r) => stripos($r['display_status'], $filterVal) !== false
        || ($filterVal === 'Pull-Out' && $r['monitoring_status'] === 'pullout')
    );
    $records = array_values($records);
}

$total_records = count($records);

$highlightRecordId = 0;
if ($highlightPaymentId > 0) {
    $db->query("SELECT record_id FROM payments WHERE id = :id");
    $db->bind(':id', $highlightPaymentId);
    $res = $db->single();
    if ($res) $highlightRecordId = (int)$res['record_id'];
}

// Count alert types
$alertCounts = [
    'pullout'  => count(array_filter($records, fn($r) => $r['monitoring_status'] === 'pullout')),
    'overdue'  => count(array_filter($records, fn($r) => $r['monitoring_status'] === 'overdue')),
    'due_soon' => count(array_filter($records, fn($r) => $r['monitoring_status'] === 'due_soon')),
];
?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;700&display=swap" rel="stylesheet">

<style>
/* ══════════════════════════════════════════════════════════════════════════
   PAYMENTS HISTORY — v6 (A-Z Alphabetical Filter, No Monitoring Cards)
   ══════════════════════════════════════════════════════════════════════════ */
:root {
    --ph-bg:        #f5f6fa;
    --ph-surface:   #ffffff;
    --ph-border:    #e8eaf0;
    --ph-navy:      #0d1b2a;
    --ph-ink:       #1c2536;
    --ph-sub:       #64748b;
    --ph-emerald:   #059669;
    --ph-crimson:   #dc2626;
    --ph-amber:     #d97706;
    --ph-blue:      #2563eb;
    --ph-violet:    #7c3aed;
    --ph-teal:      #0d9488;
    --ph-radius:    12px;
    --ph-shadow:    0 2px 12px rgba(13,27,42,.08);
    --ph-shadow-lg: 0 8px 32px rgba(13,27,42,.12);
}

.ph-page { font-family: 'Sora', sans-serif; background: var(--ph-bg); min-height: 100vh; }

/* PAGE HEADER */
.ph-header {
    background: linear-gradient(135deg, #0d1b2a 0%, #1e3a5f 50%, #0d2d4a 100%);
    border-radius: 16px;
    padding: 1.5rem 2rem;
    margin-bottom: 1.5rem;
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 1rem;
    box-shadow: 0 6px 28px rgba(13,27,42,.3);
    position: relative;
    overflow: hidden;
}
.ph-header::before {
    content: '';
    position: absolute;
    top: -40px; right: -40px;
    width: 200px; height: 200px;
    border-radius: 50%;
    background: rgba(37,99,235,.12);
    pointer-events: none;
}
.ph-header h2 {
    margin: 0;
    font-size: 1.35rem;
    font-weight: 800;
    color: #fff;
    display: flex;
    align-items: center;
    gap: .6rem;
    letter-spacing: -.02em;
}
.ph-header p { margin: .3rem 0 0; color: rgba(255,255,255,.6); font-size: .8rem; }

.ph-header-actions { display: flex; gap: .6rem; flex-wrap: wrap; align-items: center; }
.ph-btn {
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
.ph-btn-primary   { background: #2563eb; color: #fff; box-shadow: 0 2px 10px rgba(37,99,235,.35); }
.ph-btn-primary:hover { background: #1d4ed8; transform: translateY(-1px); color: #fff; }
.ph-btn-warning   { background: #d97706; color: #fff; box-shadow: 0 2px 10px rgba(217,119,6,.35); }
.ph-btn-warning:hover { background: #b45309; transform: translateY(-1px); color: #fff; }
.ph-btn-success   { background: #059669; color: #fff; box-shadow: 0 2px 10px rgba(5,150,105,.35); }
.ph-btn-success:hover { background: #047857; transform: translateY(-1px); color: #fff; }
.ph-btn-ghost     { background: rgba(255,255,255,.12); color: #fff; border: 1px solid rgba(255,255,255,.2); }
.ph-btn-ghost:hover { background: rgba(255,255,255,.2); color: #fff; }

/* A–Z FILTER BAR */
.az-filter-wrap {
    background: var(--ph-surface);
    border-radius: var(--ph-radius);
    border: 1px solid var(--ph-border);
    box-shadow: var(--ph-shadow);
    padding: .75rem 1.2rem;
    margin-bottom: 1.1rem;
    display: flex;
    align-items: center;
    gap: .6rem;
    flex-wrap: wrap;
}
.az-filter-label {
    font-size: .7rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .07em;
    color: var(--ph-sub);
    white-space: nowrap;
    flex-shrink: 0;
}
.az-filter-letters {
    display: flex;
    flex-wrap: wrap;
    gap: .28rem;
    flex: 1;
}
.az-letter {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 30px;
    height: 30px;
    border-radius: 7px;
    font-size: .74rem;
    font-weight: 700;
    text-decoration: none;
    border: 1.5px solid #e2e8f0;
    color: #475569;
    background: #f8fafc;
    transition: all .18s;
    font-family: 'Sora', sans-serif;
    flex-shrink: 0;
}
.az-letter:hover {
    background: #2563eb;
    color: #fff;
    border-color: #2563eb;
    transform: translateY(-1px);
    box-shadow: 0 3px 8px rgba(37,99,235,.3);
    text-decoration: none;
}
.az-letter.active {
    background: #2563eb;
    color: #fff;
    border-color: #1d4ed8;
    box-shadow: 0 3px 10px rgba(37,99,235,.35);
    transform: translateY(-1px);
}
.az-letter.az-all {
    width: auto;
    padding: 0 .8rem;
    background: #f1f5f9;
    color: #334155;
    border-color: #cbd5e1;
    font-size: .7rem;
    letter-spacing: .03em;
}
.az-letter.az-all:hover,
.az-letter.az-all.active {
    background: #0f172a;
    color: #fff;
    border-color: #0f172a;
}
.az-active-badge {
    display: inline-flex;
    align-items: center;
    gap: .35rem;
    background: #eff6ff;
    border: 1.5px solid #bfdbfe;
    border-radius: 20px;
    padding: .22rem .75rem;
    font-size: .72rem;
    font-weight: 700;
    color: #1d4ed8;
    white-space: nowrap;
    margin-left: auto;
    flex-shrink: 0;
}

/* NOTIFICATION PANEL */
.notif-panel {
    background: var(--ph-surface);
    border-radius: var(--ph-radius);
    border: 1px solid var(--ph-border);
    box-shadow: var(--ph-shadow);
    margin-bottom: 1.25rem;
    overflow: hidden;
    display: none;
}
.notif-panel.show { display: block; animation: slideDown .25s ease; }
@keyframes slideDown { from { opacity:0; transform:translateY(-8px); } to { opacity:1; transform:translateY(0); } }
.notif-panel-header {
    background: #fef2f2;
    border-bottom: 1px solid #fecaca;
    padding: .75rem 1.25rem;
    display: flex;
    align-items: center;
    justify-content: space-between;
    font-size: .82rem;
    font-weight: 700;
    color: #991b1b;
}
.notif-item {
    display: flex;
    align-items: flex-start;
    gap: .9rem;
    padding: .85rem 1.25rem;
    border-bottom: 1px solid #f8fafc;
    font-size: .8rem;
    transition: background .15s;
}
.notif-item:last-child { border-bottom: none; }
.notif-item:hover { background: #fafbff; }
.notif-lgu-msg {
    background: #f8fafc;
    border-left: 3px solid #e2e8f0;
    border-radius: 0 6px 6px 0;
    padding: .4rem .75rem;
    font-size: .72rem;
    color: #475569;
    margin-top: .4rem;
    font-style: italic;
    line-height: 1.55;
}
.notif-lgu-msg.msg-pullout  { border-color: #dc2626; background: #1a0000; color: #fca5a5; }
.notif-lgu-msg.msg-overdue  { border-color: #f97316; background: #fff7ed; color: #7c2d12; }
.notif-lgu-msg.msg-due_soon { border-color: #eab308; background: #fefce8; color: #713f12; }
.notif-dot { width: 8px; height: 8px; border-radius: 50%; flex-shrink: 0; margin-top: 5px; }
.nd-pullout { background: #dc2626; animation: blink 1s infinite; }
.nd-overdue { background: #f97316; }
.nd-due     { background: #eab308; }
@keyframes blink { 0%,100%{opacity:1} 50%{opacity:.2} }

/* FILTER BAR */
.ph-filter-bar {
    background: var(--ph-surface);
    border-radius: var(--ph-radius);
    border: 1px solid var(--ph-border);
    box-shadow: var(--ph-shadow);
    padding: 1.1rem 1.4rem;
    margin-bottom: 1.25rem;
}
.ph-filter-bar .form-label  { font-size: .7rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--ph-sub); margin-bottom: .3rem; display: block; }
.ph-filter-bar .form-control,
.ph-filter-bar .form-select {
    font-size: .82rem;
    color: #1c2536 !important;
    background: #f8fafc !important;
    border: 1.5px solid #e2e8f0;
    border-radius: 8px;
    padding: .42rem .75rem;
    font-family: 'Sora', sans-serif;
    transition: border-color .2s, box-shadow .2s;
}
.ph-filter-bar .form-control:focus,
.ph-filter-bar .form-select:focus {
    border-color: #2563eb;
    box-shadow: 0 0 0 3px rgba(37,99,235,.1);
    outline: none;
}
.ph-filter-bar .form-select option { color: #1c2536 !important; background: #fff !important; }
.ph-filter-bar input::placeholder { color: #94a3b8 !important; }

/* LEGEND BAR */
.ph-legend {
    background: var(--ph-surface);
    border-radius: var(--ph-radius);
    border: 1px solid var(--ph-border);
    padding: .6rem 1.1rem;
    margin-bottom: 1.1rem;
    display: flex;
    gap: .75rem;
    flex-wrap: wrap;
    align-items: center;
    font-size: .75rem;
    color: var(--ph-ink);
}
.ph-legend strong { color: var(--ph-ink); font-weight: 700; }

/* TABLE CARD */
.ph-table-card {
    background: var(--ph-surface);
    border-radius: 16px;
    border: 1px solid var(--ph-border);
    box-shadow: var(--ph-shadow);
    overflow: hidden;
}
.ph-table-scroll {
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    scrollbar-width: thin;
    scrollbar-color: #e2e8f0 transparent;
}
.ph-table-scroll::-webkit-scrollbar { height: 5px; }
.ph-table-scroll::-webkit-scrollbar-thumb { background: #e2e8f0; border-radius: 3px; }

/* TABLE */
.ph-table {
    width: 100%;
    border-collapse: collapse;
    font-size: .76rem;
    font-family: 'Sora', sans-serif;
    min-width: 1050px;
}
.ph-table th {
    padding: .65rem .9rem;
    font-size: .65rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .07em;
    color: #64748b;
    background: #f8fafc;
    border-bottom: 2px solid #e8eaf0;
    white-space: nowrap;
}
.ph-table td {
    padding: .6rem .9rem;
    vertical-align: middle;
    border-bottom: 1px solid #f1f5f9;
    color: var(--ph-ink);
}
.ph-table tbody tr:hover td { background: rgba(37,99,235,.03); }
.ph-table tbody tr:last-child td { border-bottom: none; }

/* Hide col 2 (Deceased/Location) */
.ph-table th:nth-child(2),
.ph-table td:nth-child(2) { display: none; }
/* New Particulars column */
.ph-table th:nth-child(4),
.ph-table td:nth-child(4) { min-width: 145px; }

/* Sticky actions */
.ph-table th:last-child,
.ph-table td:last-child {
    position: sticky;
    right: 0;
    z-index: 2;
    background: #fff;
    box-shadow: -4px 0 12px rgba(0,0,0,.06);
    min-width: 105px;
    white-space: nowrap;
}
.ph-table th:last-child { background: #f8fafc; z-index: 3; }
.ph-table tr.row-pullout  td:last-child { background: #1a0000 !important; }
.ph-table tr.row-exhume   td:last-child { background: #fff5f5 !important; }
.ph-table tr.row-highlight td:last-child { background: #fefce8 !important; }

/* STATUS BADGES */
.ph-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: .64rem;
    font-weight: 700;
    padding: .28rem .7rem;
    border-radius: 20px;
    white-space: nowrap;
    letter-spacing: .03em;
}
.status-paid      { background: #dcfce7; color: #166534; }
.status-partial   { background: #fef9c3; color: #854d0e; }
.status-overdue   { background: #fee2e2; color: #991b1b; }
.status-notice    { background: #dc2626; color: #fff; animation: pulse-badge 2s infinite; }
.status-pullout   { background: #1a0000; color: #fca5a5; animation: pulse-badge 1.5s infinite; border: 1px solid #7f1d1d; }
.status-due-soon  { background: #fef3c7; color: #78350f; }
.status-also-exhume {
    background: #dc2626;
    color: #fff;
    font-size: .6rem;
    padding: .18rem .55rem;
    border-radius: 20px;
    font-weight: 700;
    display: inline-flex;
    align-items: center;
    gap: 3px;
    margin-top: 4px;
    animation: pulse-badge 2s infinite;
    border: 1px solid #7f1d1d;
}
@keyframes pulse-badge { 0%,100%{opacity:1} 50%{opacity:.7} }

/* ROW MONITORING BADGES */
.row-monitor-badge {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    font-size: .62rem;
    font-weight: 800;
    padding: .22rem .6rem;
    border-radius: 20px;
    white-space: nowrap;
    letter-spacing: .04em;
    font-family: 'Sora', sans-serif;
}
.rmb-pullout  { background: #1a0000; color: #fca5a5; border: 1px solid #7f1d1d; animation: blink-hard 1s infinite; }
.rmb-overdue  { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
.rmb-due_soon { background: #fef3c7; color: #78350f; border: 1px solid #fcd34d; }
.rmb-paid     { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
.rmb-active   { background: #f0fdf4; color: #065f46; border: 1px solid #bbf7d0; }
@keyframes blink-hard { 0%,100%{opacity:1;transform:scale(1)} 50%{opacity:.7;transform:scale(.97)} }

/* Tooltip */
.row-monitor-wrap { position: relative; display: inline-block; }
.row-monitor-tooltip {
    display: none;
    position: absolute;
    bottom: 115%;
    left: 50%;
    transform: translateX(-50%);
    background: #0d1b2a;
    color: #e2e8f0;
    padding: .65rem .9rem;
    border-radius: 10px;
    font-size: .7rem;
    line-height: 1.6;
    width: 300px;
    z-index: 1000;
    box-shadow: 0 8px 24px rgba(0,0,0,.3);
    white-space: normal;
    pointer-events: none;
    font-family: 'Sora', sans-serif;
}
.row-monitor-tooltip::after {
    content: '';
    position: absolute;
    top: 100%; left: 50%;
    transform: translateX(-50%);
    border: 6px solid transparent;
    border-top-color: #0d1b2a;
}
.row-monitor-wrap:hover .row-monitor-tooltip { display: block; animation: fadeIn .15s ease; }
@keyframes fadeIn { from{opacity:0;transform:translateX(-50%) translateY(4px)} to{opacity:1;transform:translateX(-50%) translateY(0)} }

/* BALANCE PILLS */
.bal-pill {
    font-family: 'JetBrains Mono', monospace;
    font-size: .72rem;
    font-weight: 600;
    padding: .2rem .55rem;
    border-radius: 5px;
    display: inline-block;
    white-space: nowrap;
}
.bal-niche  { background: #dbeafe; color: #1e40af; }
.bal-maint  { background: #fef9c3; color: #854d0e; }
.bal-zero   { opacity: .45; }
.lock-chip  { display: inline-flex; align-items: center; gap: 3px; font-size: .62rem; font-weight: 700; padding: 2px 8px; border-radius: 10px; background: #dcfce7; color: #166534; border: 1px solid #86efac; white-space: nowrap; }
.overdue-chip { font-size: .65rem; background: #fef3c7; color: #78350f; border-radius: 8px; padding: 2px 7px; font-weight: 700; white-space: nowrap; }
.notice-chip  { font-size: .65rem; background: #dc2626; color: #fff; border-radius: 8px; padding: 2px 7px; font-weight: 700; white-space: nowrap; }
.paid-chip    { font-size: .65rem; background: #dcfce7; color: #166534; border-radius: 8px; padding: 2px 7px; font-weight: 700; white-space: nowrap; }
.penalty-flag { display: inline-flex; align-items: center; gap: 3px; font-size: .62rem; font-weight: 700; padding: 2px 7px; border-radius: 8px; background: #fff7ed; color: #c2410c; border: 1px solid #fed7aa; white-space: nowrap; }

/* ROW HIGHLIGHTS */
.row-pullout  { background: linear-gradient(to right, #1a0000 0%, #1c0505 100%) !important; }
.row-pullout td { color: #fecaca !important; }
.row-pullout .rec-code { background: #3b0000 !important; color: #fca5a5 !important; }
.row-overdue  { background: #fff8f8 !important; }
.row-overdue td { border-bottom-color: #fee2e2 !important; }
.row-due-soon { background: #fffdf0 !important; }
.row-due-soon td { border-bottom-color: #fef3c7 !important; }
.row-exhume   { background: #fff5f5 !important; }
.row-exhume-paid { background: #f0fdf4 !important; }
.row-highlight { background: #fefce8 !important; animation: hlrow 4s ease-out; }
@keyframes hlrow { 0%{background:#fef08a} 100%{background:#fefce8} }

/* aab action buttons */
.ap-act { display: flex; gap: 4px; }
.aab {
    width: 28px; height: 28px; border-radius: 7px;
    display: flex; align-items: center; justify-content: center;
    font-size: .76rem; text-decoration: none; border: none; cursor: pointer;
    transition: all .15s;
}
.aab:hover { transform: scale(1.1); box-shadow: 0 3px 10px rgba(0,0,0,.15); }
.aab-print { background: #d1fae5; color: #065f46; }
.aab-add   { background: #dcfce7; color: #166534; }
.aab-info  { background: #fef3c7; color: #92400e; }
.aab-txn   { background: #f5f3ff; color: #6d28d9; }

/* CODE CHIP */
.rec-code { font-family: 'JetBrains Mono', monospace; font-size: .76rem; font-weight: 700; color: #2563eb; background: #eff6ff; padding: 2px 8px; border-radius: 5px; display: inline-block; }
.or-code  { font-family: 'JetBrains Mono', monospace; font-size: .7rem; color: #7c3aed; background: #f5f3ff; padding: 2px 7px; border-radius: 5px; display: inline-block; }

/* CARD FOOTER */
.ph-table-footer {
    padding: .75rem 1.25rem;
    background: #f8fafc;
    border-top: 1px solid var(--ph-border);
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: .75rem;
    font-size: .78rem;
    color: var(--ph-sub);
}

/* PENDING DOT */
.pend-dot { display:inline-block; width:6px; height:6px; background:#f59e0b; border-radius:50%; animation:blink 1.2s infinite; margin-right:2px; }

/* TOAST */
.ph-toast {
    position: fixed; bottom: 24px; right: 24px; z-index: 9999;
    background: #fff; border-radius: 12px;
    box-shadow: 0 8px 28px rgba(0,0,0,.16);
    padding: .9rem 1.25rem; display: flex; align-items: center; gap: .75rem;
    font-size: .82rem; font-weight: 600; color: #1c2536;
    border: 1px solid #e8eaf0;
    transform: translateY(80px); opacity: 0;
    transition: transform .3s cubic-bezier(.34,1.56,.64,1), opacity .22s ease;
    pointer-events: none; min-width: 260px; max-width: 420px;
    font-family: 'Sora', sans-serif;
}
.ph-toast.show { transform: translateY(0); opacity: 1; pointer-events: auto; }
.ph-toast.toast-pullout  { border-left: 4px solid #dc2626; }
.ph-toast.toast-overdue  { border-left: 4px solid #f97316; }
.ph-toast.toast-due      { border-left: 4px solid #eab308; }
.ph-toast.toast-active   { border-left: 4px solid #059669; }

/* PARTICULARS PAID TAGS */
.part-tag {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    font-size: .62rem;
    font-weight: 700;
    padding: .22rem .6rem;
    border-radius: 20px;
    white-space: nowrap;
    letter-spacing: .03em;
    margin: 1px 1px;
}
.part-new      { background: #eff6ff; color: #1e40af; border: 1.5px solid #bfdbfe; }
.part-maint    { background: #fefce8; color: #854d0e; border: 1.5px solid #fde68a; }
.part-exhume   { background: #fdf2f8; color: #86198f; border: 1.5px solid #f0abfc; }
.part-none     { color: #94a3b8; font-size: .72rem; }
.part-amount   { font-family: 'JetBrains Mono', monospace; font-size: .6rem; opacity: .75; display: block; margin-top: 1px; }

@media (max-width: 767px) {
    .ph-header { padding: 1rem 1.2rem; }
    .ph-header h2 { font-size: 1.1rem; }
    .az-letter { width: 26px; height: 26px; font-size: .68rem; }
    .ph-table th:nth-child(9), .ph-table td:nth-child(9) { display: none; }
}
@media (max-width: 575px) {
    .ph-table th:nth-child(11), .ph-table td:nth-child(11) { display: none; }
    .ph-table th:nth-child(12), .ph-table td:nth-child(12) { display: none; }
}
</style>

<div class="ph-page">
<div class="container-fluid px-4 py-3">

<?php if ($successMessage): ?>
<div class="alert alert-success alert-dismissible fade show shadow-sm mb-3" style="border-radius:10px;border:none;background:#dcfce7;color:#166534;">
    <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($successMessage) ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>
<?php if ($errorMessage): ?>
<div class="alert alert-danger alert-dismissible fade show shadow-sm mb-3" style="border-radius:10px;border:none;">
    <i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($errorMessage) ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<!-- Page Header -->
<div class="ph-header">
    <div>
        <h2>
            <i class="bi bi-clock-history"></i>
            Payments History
            <span style="background:rgba(255,255,255,.15);padding:.15rem .6rem;border-radius:8px;font-size:.85rem;font-weight:600;">
                <?= $total_records ?> record<?= $total_records !== 1 ? 's' : '' ?>
            </span>
            <?php if (!empty($activeLetter)): ?>
            <span style="background:rgba(37,99,235,.35);padding:.15rem .6rem;border-radius:8px;font-size:.82rem;font-weight:700;letter-spacing:.05em;">
                Letter <?= htmlspecialchars($activeLetter) ?>
            </span>
            <?php endif; ?>
        </h2>
        <p>LGU Cemetery Payment Monitoring — Active records only · Archived records are hidden</p>
    </div>
    <div class="ph-header-actions">
        <?php if (array_sum($alertCounts) > 0): ?>
        <button class="ph-btn ph-btn-ghost" onclick="toggleNotifPanel()">
            <i class="bi bi-bell-fill"></i>
            <?= array_sum($alertCounts) ?> Alert<?= array_sum($alertCounts) > 1 ? 's' : '' ?>
        </button>
        <?php endif; ?>
        <a href="all_payments.php" class="ph-btn ph-btn-ghost">
            <i class="bi bi-list-ul"></i> All Transactions
        </a>
        <a href="verify_payments.php" class="ph-btn ph-btn-warning">
            <i class="bi bi-shield-check"></i> Verify Staff Payments
        </a>
        <a href="?<?= http_build_query(array_merge($filters, ['export' => 'csv'])) ?>" class="ph-btn ph-btn-success">
            <i class="bi bi-download"></i> Export CSV
        </a>
    </div>
</div>

<!-- A–Z ALPHABETICAL FILTER -->
<div class="az-filter-wrap">
    <span class="az-filter-label"><i class="bi bi-sort-alpha-down me-1"></i>Filter by Payer name</span>
    <div class="az-filter-letters">
        <?php
        $baseParams = array_filter([
            'search'     => $filters['search'],
            'status'     => $filters['status'],
            'type'       => $filters['type'],
            'date_start' => $filters['date_start'],
            'date_end'   => $filters['date_end'],
        ], fn($v) => $v !== '');

        $allUrl = 'payments_history.php' . (!empty($baseParams) ? '?' . http_build_query($baseParams) : '');
        ?>
        <a href="<?= htmlspecialchars($allUrl) ?>"
           class="az-letter az-all <?= empty($activeLetter) ? 'active' : '' ?>"
           title="Show all records">All</a>
        <?php for ($c = ord('A'); $c <= ord('Z'); $c++):
            $letter  = chr($c);
            $params  = array_merge($baseParams, ['letter' => $letter]);
            $url     = 'payments_history.php?' . http_build_query($params);
            $isActive = ($activeLetter === $letter);
        ?>
        <a href="<?= htmlspecialchars($url) ?>"
           class="az-letter <?= $isActive ? 'active' : '' ?>"
           title="Payer names starting with <?= $letter ?>"><?= $letter ?></a>
        <?php endfor; ?>
    </div>
    <?php if (!empty($activeLetter)): ?>
    <span class="az-active-badge">
        <i class="bi bi-funnel-fill"></i>
        Showing: "<?= htmlspecialchars($activeLetter) ?>…" &nbsp;·&nbsp; <?= $total_records ?> result<?= $total_records !== 1 ? 's' : '' ?>
    </span>
    <?php endif; ?>
</div>

<!-- Notification Panel -->
<?php if (!empty($monitoringAlerts)): ?>
<div class="notif-panel" id="notifPanel">
    <div class="notif-panel-header">
        <span><i class="bi bi-bell-fill me-2"></i><?= count($monitoringAlerts) ?> Active Payment Alert<?= count($monitoringAlerts) > 1 ? 's' : '' ?> — LGU Monitoring System</span>
        <button class="btn btn-sm" style="font-size:.72rem;padding:.2rem .6rem;border-radius:6px;background:#fecaca;border:none;color:#991b1b;font-weight:700;" onclick="toggleNotifPanel()">
            Dismiss
        </button>
    </div>
    <?php foreach (array_slice($monitoringAlerts, 0, 8) as $alert): ?>
    <div class="notif-item">
        <div class="notif-dot nd-<?= $alert['type'] === 'pullout' ? 'pullout' : ($alert['type'] === 'overdue' ? 'overdue' : 'due') ?>"></div>
        <div style="flex:1;">
            <div>
                <?php if ($alert['type'] === 'pullout'): ?>
                <span style="font-weight:700;color:#dc2626;">⚫ PULL-OUT:</span>
                <?php elseif ($alert['type'] === 'overdue'): ?>
                <span style="font-weight:700;color:#dc2626;">🔴 OVERDUE:</span>
                <?php else: ?>
                <span style="font-weight:700;color:#d97706;">🟡 DUE SOON:</span>
                <?php endif; ?>
                <strong style="color:#1c2536;"><?= htmlspecialchars($alert['name']) ?></strong>
                <span class="or-code ms-1"><?= htmlspecialchars($alert['code']) ?></span>
                — <span style="color:#475569;font-size:.78rem;"><?= htmlspecialchars($alert['message']) ?></span>
            </div>
            <?php if (!empty($alert['notify'])): ?>
            <div class="notif-lgu-msg msg-<?= $alert['type'] ?>">
                📋 <strong>LGU Notice:</strong> <?= htmlspecialchars($alert['notify']) ?>
            </div>
            <?php endif; ?>
        </div>
        <a href="view_record.php?id=<?= (int)$alert['record_id'] ?>" style="font-size:.7rem;color:#2563eb;white-space:nowrap;font-weight:600;margin-left:.5rem;">View →</a>
    </div>
    <?php endforeach; ?>
    <?php if (count($monitoringAlerts) > 8): ?>
    <div style="padding:.6rem 1.25rem;font-size:.75rem;color:#64748b;background:#f8fafc;text-align:center;">
        + <?= count($monitoringAlerts) - 8 ?> more alerts. Filter by status to see all.
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<!-- Legend -->
<div class="ph-legend">
    <strong>Legend:</strong>
    <span class="bal-pill bal-niche">🏛 Niche Bal</span>
    <span class="bal-pill bal-maint">🔧 Maint Bal</span>
    <span class="lock-chip"><i class="bi bi-lock-fill"></i> Locked = Fully Paid</span>
    <span class="notice-chip">⚰ Exhum. Notice</span>
    <span class="paid-chip">⚰ Exhume Paid</span>
    <span class="penalty-flag">⚠ 25% Penalty Applicable</span>
    <span style="font-size:.7rem;color:#64748b;"><span class="pend-dot"></span>Staff pending</span>
    <span class="row-monitor-badge rmb-pullout">⚫ PULL-OUT</span>
    <span class="status-also-exhume">⚰ For Exhume Notice</span>
    <span class="row-monitor-badge rmb-overdue">🔴 OVERDUE</span>
    <span class="row-monitor-badge rmb-due_soon">🟡 DUE SOON</span>
    <span class="row-monitor-badge rmb-active">🟢 ACTIVE</span>
    <span style="font-size:.68rem;color:#94a3b8;">← Hover badge for LGU notice</span>
</div>

<!-- PH Detail Modal -->
<div class="modal fade" id="phDetailModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius:16px;border:none;box-shadow:0 20px 60px rgba(0,0,0,.2);">
            <div class="modal-header" style="background:linear-gradient(135deg,#0d1b2a,#1e3a5f);border:none;border-radius:16px 16px 0 0;padding:18px 22px;">
                <h6 class="modal-title" style="color:#fff;font-weight:700;display:flex;align-items:center;gap:8px;margin:0;">
                    <i class="bi bi-clock-history"></i> Record Payment Details
                </h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="phDetailBody" style="padding:20px 22px;"></div>
            <div class="modal-footer" style="border-top:1px solid #f1f5f9;padding:14px 22px;">
                <a href="#" id="phDetailPrint" target="_blank"
                   class="btn btn-success btn-sm" style="border-radius:8px;font-weight:700;font-size:.8rem;">
                    <i class="bi bi-printer me-1"></i>Print Summary
                </a>
                <button class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"
                        style="border-radius:8px;font-size:.8rem;">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
function showPHDetail(r) {
    const fmt   = v => '₱' + parseFloat(v||0).toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
    const dash  = v => v || '—';
    const fmtDt = v => v ? new Date(v).toLocaleDateString('en-PH',{year:'numeric',month:'short',day:'numeric'}) : '—';

    const totalBal  = parseFloat(r.total_bal_all || 0);
    const balColor  = totalBal > 0 ? 'color:#dc2626;' : 'color:#059669;';

    const monBg = r.monitoring_status === 'pullout'
        ? 'background:#1a0000;color:#fca5a5;border:1px solid #7f1d1d;'
        : r.monitoring_status === 'overdue'
            ? 'background:#fee2e2;color:#991b1b;'
            : r.monitoring_status === 'due_soon'
                ? 'background:#fef3c7;color:#78350f;'
                : 'background:#dcfce7;color:#166534;';

    const penaltyRow = r.penalty_applicable
        ? `<tr><td class="text-muted fw-bold">Penalty (25%)</td>
           <td style="color:#c2410c;font-weight:700;">+${fmt(r.penalty_amount)}
           <small style="display:block;font-size:.68rem;color:#92400e;">Total payable: ${fmt(parseFloat(r.maintenance_balance||0)+parseFloat(r.penalty_amount||0))}</small>
           </td></tr>`
        : '';

    const notifyRow = r.monitoring_notify_msg
        ? `<tr><td class="text-muted fw-bold" style="vertical-align:top;">LGU Notice</td>
           <td style="font-size:.72rem;color:#475569;font-style:italic;line-height:1.5;">${r.monitoring_notify_msg}</td></tr>`
        : '';

    document.getElementById('phDetailBody').innerHTML = `
        <table class="table table-sm mb-0" style="font-size:.82rem;">
            <tr><td class="text-muted fw-bold" style="width:42%">Record Code</td>
                <td><code style="color:#2563eb;font-weight:700;">${dash(r.record_code)}</code></td></tr>
            <tr><td class="text-muted fw-bold">Deceased Name</td>
                <td><strong>${dash(r.deceased_name)}</strong></td></tr>
            <tr><td class="text-muted fw-bold">Payer</td><td>${dash(r.payer_name)}</td></tr>
            <tr><td class="text-muted fw-bold">Latest OR#</td>
                <td><code style="color:#7c3aed;">${dash(r.latest_or)}</code>
                ${r.latest_type ? `<small style="display:block;color:#94a3b8;font-size:.68rem;">${r.latest_type}</small>` : ''}
                </td></tr>
            <tr><td class="text-muted fw-bold">Grave Type</td><td>${dash(r.grave_type)}</td></tr>
            <tr><td class="text-muted fw-bold">Location</td>
                <td>${[r.block?'Blk '+r.block:'',r.lot?'Lot '+r.lot:''].filter(Boolean).join(' · ')||'—'}</td></tr>
            <tr><td class="text-muted fw-bold">Burial Date</td><td>${fmtDt(r.burial_date)}</td></tr>
            <tr><td class="text-muted fw-bold">Lease Expiry</td><td>${fmtDt(r.lease_expiry)}</td></tr>
            <tr><td colspan="2" style="background:#f8fafc;padding:6px 12px;">
                <span style="font-size:.67rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#94a3b8;">Particulars Paid</span>
            </td></tr>
            <tr><td colspan="2" style="padding:6px 12px 10px;">
                ${r.has_new_niche
                    ? `<span style="display:inline-flex;align-items:center;gap:4px;font-size:.68rem;font-weight:700;padding:.22rem .65rem;border-radius:20px;margin:2px;background:#eff6ff;color:#1e40af;border:1.5px solid #bfdbfe;">
                        🏛 New Niche
                        <span style="font-family:monospace;font-size:.6rem;">×${r.new_niche_count} · ${fmt(r.new_niche_total)}</span>
                       </span>` : ''}
                ${r.has_maintenance
                    ? `<span style="display:inline-flex;align-items:center;gap:4px;font-size:.68rem;font-weight:700;padding:.22rem .65rem;border-radius:20px;margin:2px;background:#fefce8;color:#854d0e;border:1.5px solid #fde68a;">
                        🔧 Maintenance Fee
                        <span style="font-family:monospace;font-size:.6rem;">×${r.maintenance_count} · ${fmt(r.maintenance_total)}</span>
                       </span>` : ''}
                ${r.has_exhume
                    ? `<span style="display:inline-flex;align-items:center;gap:4px;font-size:.68rem;font-weight:700;padding:.22rem .65rem;border-radius:20px;margin:2px;background:#fdf2f8;color:#86198f;border:1.5px solid #f0abfc;">
                        ⚰ Exhume
                        <span style="font-family:monospace;font-size:.6rem;">×${r.exhume_count} · ${fmt(r.exhume_total)}</span>
                       </span>` : ''}
                ${!r.has_new_niche && !r.has_maintenance && !r.has_exhume
                    ? '<span style="color:#94a3b8;font-size:.75rem;">— No confirmed payments yet</span>' : ''}
            </td></tr>
            <tr><td colspan="2" style="background:#f8fafc;padding:6px 12px;">
                <span style="font-size:.67rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#94a3b8;">Financial Summary</span>
            </td></tr>
            <tr><td class="text-muted fw-bold">🏛 Niche</td>
                <td>Due ${fmt(r.niche_due)} · Paid ${fmt(r.niche_paid)} · <strong>Bal ${fmt(r.niche_balance)}</strong></td></tr>
            <tr><td class="text-muted fw-bold">🔧 Maintenance</td>
                <td>Due ${fmt(r.maintenance_due)} · Paid ${fmt(r.maintenance_paid)} · <strong>Bal ${fmt(r.maintenance_balance)}</strong></td></tr>
            <tr><td class="text-muted fw-bold">⚰ Exhume</td>
                <td>Due ${fmt(r.exhume_due)} · Paid ${fmt(r.exhume_paid)} · <strong>Bal ${fmt(r.exhume_balance)}</strong></td></tr>
            ${penaltyRow}
            <tr><td class="text-muted fw-bold">Total Balance</td>
                <td style="font-weight:900;font-size:.9rem;${balColor}">${fmt(totalBal)}</td></tr>
            <tr><td colspan="2" style="background:#f8fafc;padding:6px 12px;">
                <span style="font-size:.67rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#94a3b8;">Monitoring</span>
            </td></tr>
            <tr><td class="text-muted fw-bold">Status</td>
                <td><span style="font-size:.7rem;font-weight:700;padding:2px 9px;border-radius:20px;${monBg}">${r.display_status}</span></td></tr>
            ${notifyRow}
            <tr><td class="text-muted fw-bold">Last Payment</td><td>${fmtDt(r.latest_date)}</td></tr>
            ${r.pending_count > 0
                ? `<tr><td class="text-muted fw-bold">Pending</td>
                   <td style="color:#d97706;font-weight:700;">${r.pending_count} pending review</td></tr>`
                : ''}
        </table>`;

    document.getElementById('phDetailPrint').href = 'print_all_payments.php?record_id=' + r.id;
    new bootstrap.Modal(document.getElementById('phDetailModal')).show();
}
</script>

<!-- Filter Form -->
<form method="GET" class="ph-filter-bar mb-3">
    <?php if (!empty($activeLetter)): ?>
    <input type="hidden" name="letter" value="<?= htmlspecialchars($activeLetter) ?>">
    <?php endif; ?>
    <div class="row g-2 align-items-end">
        <div class="col-md-3">
            <label class="form-label">Search Payer Name / OR#</label>
            <input type="search" class="form-control" name="search"
                value="<?= htmlspecialchars($filters['search']) ?>"
                placeholder="Payer name or OR number…">
        </div>
        <div class="col-md-2">
            <label class="form-label">Status</label>
            <select class="form-select" name="status">
                <option value=""        <?= $filters['status']===''?'selected':'' ?>>All Statuses</option>
                <option value="Paid"    <?= $filters['status']==='Paid'?'selected':'' ?>>Paid</option>
                <option value="Partial" <?= $filters['status']==='Partial'?'selected':'' ?>>Partial</option>
                <option value="Unpaid"  <?= $filters['status']==='Unpaid'?'selected':'' ?>>Unpaid</option>
                <option value="Overdue" <?= $filters['status']==='Overdue'?'selected':'' ?>>Maint. Overdue</option>
                <option value="Exhum"   <?= $filters['status']==='Exhum'?'selected':'' ?>>For Exhum. Notice</option>
                <option value="FOR_PULLOUT"<?= $filters['status']==='FOR_PULLOUT'?'selected':'' ?>>⚫ Pull-Out (5 yrs no payment / 3 yrs no renewal)</option>
                <option value="Due"     <?= $filters['status']==='Due'?'selected':'' ?>>Due Soon</option>
            </select>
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
            <label class="form-label">Date From</label>
            <input type="date" class="form-control" name="date_start" value="<?= htmlspecialchars($filters['date_start']) ?>">
        </div>
        <div class="col-md-2">
            <label class="form-label">Date To</label>
            <input type="date" class="form-control" name="date_end" value="<?= htmlspecialchars($filters['date_end']) ?>">
        </div>
        <div class="col-md-1 d-flex gap-1">
            <button type="submit" class="btn btn-primary flex-fill" style="border-radius:8px;font-size:.82rem;padding:.42rem;">
                <i class="bi bi-funnel"></i>
            </button>
            <a href="payments_history.php" class="btn btn-outline-secondary" style="border-radius:8px;padding:.42rem .65rem;">
                <i class="bi bi-x"></i>
            </a>
        </div>
    </div>
</form>

<!-- Main Table -->
<div class="ph-table-card">
    <div class="ph-table-scroll">
        <table class="ph-table">
            <thead>
                <tr>
                    <th>Record Code</th>
                    <th>Deceased / Location</th>
                    <th>Payer</th>
                    <th>Particulars Paid</th>
                    <th>Latest OR#</th>
                    <th>🏛 Niche Bal.</th>
                    <th>🔧 Maint. Bal.</th>
                    <th>⚰ Exhume</th>
                    <th>Maint. Overdue</th>
                    <th>Monitor Status</th>
                    <th>Last Payment</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($records)): ?>
                    <?php foreach ($records as $r): ?>
                    <?php
                        $rowClass = '';
                        if ($r['monitoring_status'] === 'pullout') {
                            $rowClass = 'row-pullout';
                        } elseif ($r['monitoring_status'] === 'overdue') {
                            $rowClass = 'row-overdue';
                        } elseif ($r['monitoring_status'] === 'due_soon') {
                            $rowClass = 'row-due-soon';
                        } elseif ($r['exhum_notice']) {
                            $rowClass = 'row-exhume';
                        } elseif ($r['exhume_fee_paid']) {
                            $rowClass = 'row-exhume-paid';
                        }
                        if ($r['id'] === $highlightRecordId) $rowClass .= ' row-highlight';
                    ?>
                    <tr class="<?= trim($rowClass) ?>" id="record-row-<?= $r['id'] ?>">

                        <!-- Col 1: Record Code + Monitoring Badge -->
                        <td>
                            <span class="rec-code"><?= htmlspecialchars($r['record_code']) ?></span>
                            <?php if (!empty($r['grave_type'])): ?>
                            <br><span class="badge bg-info text-dark mt-1" style="font-size:.58rem;"><?= htmlspecialchars($r['grave_type']) ?></span>
                            <?php endif; ?>
                            <br>
                            <div class="row-monitor-wrap mt-1">
                                <span class="row-monitor-badge rmb-<?= $r['row_monitor_badge'] ?>">
                                    <?= $r['row_monitor_label'] ?>
                                </span>
                                <?php if (!empty($r['monitoring_notify_msg'])): ?>
                                <div class="row-monitor-tooltip">
                                    <strong style="display:block;margin-bottom:.3rem;font-size:.72rem;opacity:.7;">📋 LGU Notification</strong>
                                    <?= htmlspecialchars($r['monitoring_notify_msg']) ?>
                                </div>
                                <?php else: ?>
                                <div class="row-monitor-tooltip">
                                    <strong style="display:block;margin-bottom:.3rem;font-size:.72rem;opacity:.7;">✅ Payment Status</strong>
                                    <?= htmlspecialchars($r['row_monitor_sublabel']) ?> — <?= htmlspecialchars($r['deceased_name']) ?>
                                </div>
                                <?php endif; ?>
                            </div>
                        </td>

                        <!-- Col 2: Hidden -->
                        <td><?= htmlspecialchars($r['deceased_name']) ?></td>

                        <!-- Col 3: Payer -->
                        <td style="<?= $r['monitoring_status']==='pullout' ? 'color:#fca5a5;' : 'color:#1c2536;' ?>font-weight:500;">
                            <?= htmlspecialchars($r['payer_name'] ?? '—') ?>
                            <?php if ($r['monitoring_status'] === 'pullout'): ?>
                            <br><small style="font-size:.62rem;color:#f87171;">⚫ No renewal/payment past threshold</small>
                            <?php endif; ?>
                        </td>

                        <!-- Col 4: Particulars Paid (NEW) -->
                        <td>
                            <?php
                            $hasParts = false;
                            if ($r['has_new_niche']): $hasParts = true; ?>
                            <span class="part-tag part-new">
                                🏛 New Niche
                                <?php if ($r['new_niche_count'] > 1): ?>
                                <sup style="font-size:.55rem;">×<?= (int)$r['new_niche_count'] ?></sup>
                                <?php endif; ?>
                            </span>
                            <span class="part-amount">₱<?= number_format(floatval($r['new_niche_total']), 2) ?></span>
                            <?php endif; ?>
                            <?php if ($r['has_maintenance']): $hasParts = true; ?>
                            <span class="part-tag part-maint">
                                🔧 Maintenance
                                <?php if ($r['maintenance_count'] > 1): ?>
                                <sup style="font-size:.55rem;">×<?= (int)$r['maintenance_count'] ?></sup>
                                <?php endif; ?>
                            </span>
                            <span class="part-amount">₱<?= number_format(floatval($r['maintenance_total']), 2) ?></span>
                            <?php endif; ?>
                            <?php if ($r['has_exhume']): $hasParts = true; ?>
                            <span class="part-tag part-exhume">
                                ⚰ Exhume
                                <?php if ($r['exhume_count'] > 1): ?>
                                <sup style="font-size:.55rem;">×<?= (int)$r['exhume_count'] ?></sup>
                                <?php endif; ?>
                            </span>
                            <span class="part-amount">₱<?= number_format(floatval($r['exhume_total']), 2) ?></span>
                            <?php endif; ?>
                            <?php if (!$hasParts): ?>
                            <span class="part-none">— No payments yet</span>
                            <?php endif; ?>
                        </td>

                        <!-- Col 5: Latest OR# -->
                        <td>
                            <?php if (!empty($r['latest_or'])): ?>
                            <span class="or-code"><?= htmlspecialchars($r['latest_or']) ?></span>
                            <?php if (!empty($r['latest_type'])): ?>
                            <br><small style="font-size:.65rem;color:#94a3b8;"><?= htmlspecialchars($r['latest_type']) ?></small>
                            <?php endif; ?>
                            <?php else: ?><span style="color:#94a3b8;">—</span><?php endif; ?>
                        </td>

                        <!-- Col 6: Niche Balance -->
                        <td>
                            <?php $nd = floatval($r['niche_due']); $nb = floatval($r['niche_balance']); ?>
                            <?php if ($nd > 0): ?>
                                <?php if ($r['niche_locked']): ?>
                                <span class="lock-chip"><i class="bi bi-lock-fill"></i> LOCKED</span>
                                <br><small style="font-size:.63rem;color:#64748b;">₱<?= number_format(floatval($r['niche_paid']),2) ?></small>
                                <?php else: ?>
                                <span class="bal-pill bal-niche">₱<?= number_format($nb,2) ?></span>
                                <br><small style="font-size:.63rem;color:#64748b;">Paid: ₱<?= number_format(floatval($r['niche_paid']),2) ?></small>
                                <?php endif; ?>
                            <?php else: ?><span style="color:#94a3b8;font-size:.75rem;">—</span><?php endif; ?>
                        </td>

                        <!-- Col 7: Maintenance Balance + Penalty -->
                        <td>
                            <?php $md = floatval($r['maintenance_due']); $mb = floatval($r['maintenance_balance']); ?>
                            <?php if ($md > 0): ?>
                            <span class="bal-pill bal-maint <?= $mb<=0?'bal-zero':'' ?>">₱<?= number_format($mb,2) ?></span>
                            <?php if ($r['penalty_applicable'] && $mb > 0): ?>
                            <br><span class="penalty-flag mt-1">⚠ +₱<?= number_format($r['penalty_amount'],2) ?> (25%)</span>
                            <br><small style="font-size:.62rem;color:#c2410c;font-weight:700;">Total: ₱<?= number_format($mb + $r['penalty_amount'], 2) ?></small>
                            <?php endif; ?>
                            <?php if ($r['monitoring_status'] === 'due_soon' && !empty($r['monitoring_due_date'])): ?>
                            <br><small style="font-size:.62rem;color:#d97706;font-weight:600;">Due: <?= date('M j, Y', strtotime($r['monitoring_due_date'])) ?></small>
                            <?php endif; ?>
                            <br><small style="font-size:.63rem;color:#94a3b8;">Paid: ₱<?= number_format(floatval($r['maintenance_paid']),2) ?></small>
                            <?php else: ?><span style="color:#94a3b8;font-size:.75rem;">—</span><?php endif; ?>
                        </td>

                        <!-- Col 8: Exhume -->
                        <td>
                            <?php if ($r['exhum_notice']): ?>
                                <span class="notice-chip">⚰ Notice</span>
                                <?php if (floatval($r['exhume_due']) > 0): ?>
                                <br><small style="color:#dc2626;font-weight:700;font-size:.63rem;">Due: ₱<?= number_format(floatval($r['exhume_balance']),2) ?></small>
                                <?php endif; ?>
                            <?php elseif ($r['exhume_fee_paid']): ?>
                                <span class="paid-chip">⚰ Paid ✓</span>
                                <br><small style="color:#059669;font-weight:700;font-size:.63rem;">₱<?= number_format(floatval($r['exhume_paid']),2) ?></small>
                            <?php elseif ($r['exhume_auto_due'] && floatval($r['exhume_due']) > 0): ?>
                                <span class="overdue-chip">⚰ Due</span>
                                <br><small style="color:#92400e;font-size:.63rem;font-weight:700;">₱<?= number_format(floatval($r['exhume_balance']),2) ?></small>
                            <?php else: ?>
                                <span style="color:#94a3b8;font-size:.75rem;">—</span>
                            <?php endif; ?>
                        </td>

                        <!-- Col 9: Overdue Maint Years -->
                        <td>
                            <?php if ($r['monitoring_status'] === 'pullout'): ?>
                                <span style="font-size:.65rem;background:#1a0000;color:#fca5a5;padding:2px 7px;border-radius:8px;font-weight:700;border:1px solid #7f1d1d;">⚫ PULL-OUT</span>
                            <?php elseif ($r['exhum_notice']): ?>
                                <span class="notice-chip">⚰ <?= $r['overdue_maint_years'] ?> yr<?= $r['overdue_maint_years']>1?'s':'' ?></span>
                            <?php elseif ($r['exhume_fee_paid'] && $r['overdue_maint_years'] > 0): ?>
                                <span class="overdue-chip" style="background:#e2e8f0;color:#64748b;"><?= $r['overdue_maint_years'] ?> yr(s) <small>(resolved)</small></span>
                            <?php elseif ($r['overdue_maint_years'] > 0): ?>
                                <span class="overdue-chip">⚠ <?= $r['overdue_maint_years'] ?> yr<?= $r['overdue_maint_years']>1?'s':'' ?></span>
                            <?php elseif ($r['days_overdue'] > 0): ?>
                                <span class="overdue-chip">⚠ <?= $r['days_overdue'] ?>d overdue</span>
                            <?php else: ?>
                                <span style="color:#94a3b8;font-size:.75rem;">—</span>
                            <?php endif; ?>
                            <?php if (!empty($r['lease_expiry'])): ?>
                            <br><small style="font-size:.62rem;color:#94a3b8;">Exp: <?= htmlspecialchars($r['lease_expiry']) ?></small>
                            <?php endif; ?>
                        </td>

                        <!-- Col 10: Monitor + Display Status -->
                        <td>
                            <?php if ($r['monitoring_status'] === 'pullout'): ?>
                                <span class="ph-badge status-pullout" style="font-size:.72rem;letter-spacing:.04em;">
                                    ⚫ FOR PULL-OUT
                                </span>
                                <br><small style="font-size:.62rem;color:#fca5a5;font-weight:700;background:#1a0000;padding:1px 6px;border-radius:6px;border:1px solid #7f1d1d;display:inline-block;margin-top:3px;">
                                    No renewal 3+ yrs / No payment 5+ yrs
                                </small>
                                <?php if ($r['also_exhume_notice'] ?? false): ?>
                                <br><span class="status-also-exhume">⚰ For Exhume Notice</span>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="ph-badge <?= $r['status_class'] ?>"><?= htmlspecialchars($r['display_status']) ?></span>
                            <?php endif; ?>
                            <?php if ($r['penalty_applicable']): ?>
                            <br><small style="font-size:.62rem;color:#c2410c;font-weight:600;">+25% penalty</small>
                            <?php endif; ?>
                            <?php if ($r['monitoring_status'] === 'due_soon' && $r['days_until_due'] !== null): ?>
                            <br><small style="font-size:.62rem;color:#d97706;font-weight:600;">⚠ <?= $r['days_until_due'] ?>d to due</small>
                            <?php endif; ?>
                            <?php if ($r['exhume_fee_paid']): ?>
                            <br><small style="color:#059669;font-size:.62rem;">⚰ Exhume settled</small>
                            <?php endif; ?>
                        </td>

                        <!-- Col 11: Last Payment Date -->
                        <td>
                            <?php $ld = $r['latest_date'] ?? $r['last_payment_date'] ?? null; ?>
                            <span style="font-size:.76rem;color:<?= $r['monitoring_status']==='pullout'?'#fca5a5':'#1c2536' ?>;">
                                <?= $ld ? date('M j, Y', strtotime($ld)) : '<span style="color:#94a3b8;">—</span>' ?>
                            </span>
                            <?php if ($r['pending_count'] > 0): ?>
                            <br><span class="pend-dot"></span><small style="font-size:.62rem;color:#d97706;font-weight:600;"><?= $r['pending_count'] ?> pending</small>
                            <?php endif; ?>
                        </td>

                        <!-- Col 12: Actions -->
                        <td>
                            <div class="ap-act">
                                <a href="all_payments.php?record_id=<?= (int)$r['id'] ?>"
                                   class="aab aab-txn" title="View Transactions">
                                    <i class="bi bi-list-ul"></i>
                                </a>
                                <a href="add_payment.php?record_id=<?= (int)$r['id'] ?>&from=payments_history.php"
                                   class="aab aab-add" title="Add Payment">
                                    <i class="bi bi-plus-circle"></i>
                                </a>
                                <a href="print_all_payments.php?record_id=<?= (int)$r['id'] ?>"
                                   class="aab aab-print" title="Print All Payments Summary" target="_blank">
                                    <i class="bi bi-printer"></i>
                                </a>
                                <button class="aab aab-info" title="View Details"
                                    onclick='showPHDetail(<?= htmlspecialchars(json_encode([
                                        "id"                  => $r["id"],
                                        "record_code"         => $r["record_code"],
                                        "deceased_name"       => $r["deceased_name"],
                                        "payer_name"          => $r["payer_name"] ?? "",
                                        "latest_or"           => $r["latest_or"] ?? "",
                                        "latest_type"         => $r["latest_type"] ?? "",
                                        "grave_type"          => $r["grave_type"] ?? "",
                                        "block"               => $r["block"] ?? "",
                                        "lot"                 => $r["lot"] ?? "",
                                        "burial_date"         => $r["burial_date"] ?? "",
                                        "niche_due"           => floatval($r["niche_due"]),
                                        "niche_paid"          => floatval($r["niche_paid"]),
                                        "niche_balance"       => floatval($r["niche_balance"]),
                                        "maintenance_due"     => floatval($r["maintenance_due"]),
                                        "maintenance_paid"    => floatval($r["maintenance_paid"]),
                                        "maintenance_balance" => floatval($r["maintenance_balance"]),
                                        "exhume_due"          => floatval($r["exhume_due"]),
                                        "exhume_paid"         => floatval($r["exhume_paid"]),
                                        "exhume_balance"      => floatval($r["exhume_balance"]),
                                        "total_bal_all"       => floatval($r["total_bal_all"]),
                                        "display_status"      => $r["display_status"],
                                        "monitoring_status"   => $r["monitoring_status"],
                                        "monitoring_notify_msg" => $r["monitoring_notify_msg"] ?? "",
                                        "penalty_applicable"  => $r["penalty_applicable"],
                                        "penalty_amount"      => floatval($r["penalty_amount"]),
                                        "lease_expiry"        => $r["lease_expiry"] ?? "",
                                        "latest_date"         => $r["latest_date"] ?? $r["last_payment_date"] ?? "",
                                        "pending_count"       => intval($r["pending_count"]),
                                        "has_new_niche"       => intval($r["has_new_niche"]),
                                        "has_maintenance"     => intval($r["has_maintenance"]),
                                        "has_exhume"          => intval($r["has_exhume"]),
                                        "new_niche_total"     => floatval($r["new_niche_total"]),
                                        "maintenance_total"   => floatval($r["maintenance_total"]),
                                        "exhume_total"        => floatval($r["exhume_total"]),
                                        "new_niche_count"     => intval($r["new_niche_count"]),
                                        "maintenance_count"   => intval($r["maintenance_count"]),
                                        "exhume_count"        => intval($r["exhume_count"]),
                                    ])) ?>)'>
                                    <i class="bi bi-info-circle"></i>
                                </button>
                            </div>
                        </td>

                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                <tr>
                    <td colspan="12" class="text-center py-5" style="color:#64748b;">
                        <i class="bi bi-receipt fs-1 d-block mb-3 opacity-25"></i>
                        <?php if (!empty($activeLetter)): ?>
                        No records found with payer names starting with "<strong><?= htmlspecialchars($activeLetter) ?></strong>".
                        <?php elseif (!empty($filters['search'])): ?>
                        No records found for payer "<strong><?= htmlspecialchars($filters['search']) ?></strong>".
                        <?php else: ?>
                        No active records matching your filters.
                        <?php endif; ?>
                        <br>
                        <a href="payments_history.php" class="btn btn-sm btn-outline-secondary mt-2">
                            <i class="bi bi-x-circle me-1"></i>Clear All Filters
                        </a>
                    </td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if (!empty($records)): ?>
    <div class="ph-table-footer">
        <span>Showing <strong><?= $total_records ?></strong> active record<?= $total_records!==1?'s':'' ?>
        <?php if (!empty($activeLetter)): ?>
        &nbsp;·&nbsp; <span style="font-weight:700;color:#2563eb;">Letter <?= htmlspecialchars($activeLetter) ?></span>
        <?php endif; ?>
        <?php if (!empty($filters['search'])): ?>
        &nbsp;·&nbsp; <span style="font-weight:700;color:#7c3aed;">Payer: "<?= htmlspecialchars($filters['search']) ?>"</span>
        <?php endif; ?>
        </span>
        <div class="d-flex gap-2 flex-wrap align-items-center">
            <?php
            $tnb  = array_sum(array_column($records, 'niche_balance'));
            $tmb  = array_sum(array_column($records, 'maintenance_balance'));
            $exc  = count(array_filter($records, fn($r) => $r['exhum_notice']));
            $exps = count(array_filter($records, fn($r) => $r['exhume_fee_paid']));
            $nlk  = count(array_filter($records, fn($r) => $r['niche_locked']));
            $totalPenalty = array_sum(array_column($records, 'penalty_amount'));
            $pulloutCount = $alertCounts['pullout'];
            $overdueCount = $alertCounts['overdue'];
            $dueSoonCount = $alertCounts['due_soon'];
            ?>
            <span class="bal-pill bal-niche">🏛 Outstanding: ₱<?= number_format($tnb,2) ?></span>
            <span class="bal-pill bal-maint">🔧 Outstanding: ₱<?= number_format($tmb,2) ?></span>
            <?php if ($totalPenalty > 0): ?>
            <span class="penalty-flag">⚠ Total Penalties: ₱<?= number_format($totalPenalty,2) ?></span>
            <?php endif; ?>
            <?php if ($nlk > 0): ?><span class="lock-chip"><i class="bi bi-lock-fill"></i> <?= $nlk ?> Locked</span><?php endif; ?>
            <?php if ($exc > 0): ?><span class="notice-chip">⚰ <?= $exc ?> Notice<?= $exc>1?'s':'' ?></span><?php endif; ?>
            <?php if ($exps > 0): ?><span class="paid-chip">⚰ <?= $exps ?> Settled</span><?php endif; ?>
            <?php if ($pulloutCount > 0): ?><span class="row-monitor-badge rmb-pullout">⚫ <?= $pulloutCount ?> Pull-Out</span><?php endif; ?>
            <?php if ($overdueCount > 0): ?><span class="row-monitor-badge rmb-overdue">🔴 <?= $overdueCount ?> Overdue</span><?php endif; ?>
            <?php if ($dueSoonCount > 0): ?><span class="row-monitor-badge rmb-due_soon">🟡 <?= $dueSoonCount ?> Due Soon</span><?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
</div>

</div><!-- /container -->
</div><!-- /ph-page -->

<!-- Toast -->
<div class="ph-toast" id="phToast">
    <span id="phToastIcon" style="font-size:1.1rem;"></span>
    <div>
        <div id="phToastMsg" style="font-weight:700;margin-bottom:.2rem;"></div>
        <div id="phToastSub" style="font-size:.73rem;color:#64748b;font-weight:400;line-height:1.4;"></div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const highlightId = <?= $highlightRecordId ?>;
    if (highlightId > 0) {
        const row = document.getElementById('record-row-' + highlightId);
        if (row) row.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }

    <?php if (count($monitoringAlerts) > 0): ?>
    const np = document.getElementById('notifPanel');
    if (np) np.classList.add('show');

    const alerts = <?= json_encode(array_slice($monitoringAlerts, 0, 3)) ?>;
    alerts.forEach((a, i) => {
        setTimeout(() => {
            showPHToast(a.type, a.name + ' [' + a.code + ']', a.message);
        }, i * 3200);
    });
    <?php endif; ?>
});

function toggleNotifPanel() {
    const np = document.getElementById('notifPanel');
    if (np) np.classList.toggle('show');
}

let toastTimer;
function showPHToast(type, title, sub) {
    const toast = document.getElementById('phToast');
    const icon  = document.getElementById('phToastIcon');
    const msgEl = document.getElementById('phToastMsg');
    const subEl = document.getElementById('phToastSub');
    const icons = { pullout: '⚫', overdue: '🔴', due_soon: '🟡', active: '🟢', paid: '🟢' };
    toast.className = 'ph-toast toast-' + (type === 'due_soon' ? 'due' : (type === 'paid' || type === 'active' ? 'active' : type));
    icon.textContent  = icons[type] || 'ℹ️';
    msgEl.textContent = title;
    subEl.textContent = sub || '';
    toast.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => toast.classList.remove('show'), 6000);
    toast.onclick = () => toast.classList.remove('show');
}

setInterval(() => location.reload(), 5 * 60 * 1000);
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>