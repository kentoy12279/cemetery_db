<?php
/**
 * Staff Dashboard
 * Cemetery Records & Payment Management System
 *
 * ══════════════════════════════════════════════════════════════════════
 * LGU-COMPLIANT STATUS WORKFLOW — NO PENALTY, EVER
 * (Kept in sync with records.php / payments_history.php intentionally)
 * ──────────────────────────────────────────────────────────────────────
 * RULE 1 — payment_mode = niche_5yr  (new client's FIRST burial)
 *   • 5 YEARS from burial_date to make any confirmed payment.
 *   • Niche paid in FULL within the 5 years → PAID, clock stops.
 *   • ZERO confirmed payments by the 5-year mark → DELINQUENT (pending).
 *
 * RULE 2 — payment_mode = annual_3yr (NEW burial on a fully-paid
 *          Rule-1 record)
 *   • Client must pay every year, for up to 3 years.
 *   • Past annual_due_date and unpaid:
 *       0  – <1 yr  → NOTIFICATION  (Year 1 unpaid)
 *       1  – <2 yrs → WARNING        (Year 2 unpaid)
 *       2  – <3 yrs → OVERDUE        (Year 3 unpaid)
 *       ≥3 yrs      → DELINQUENT     (pending review/flag)
 *
 * RULE 3 — No penalties / interest at any stage, ever.
 *
 * ──────────────────────────────────────────────────────────────────────
 * STAFF ROLE SCOPE (this page)
 *   • Full read access to monitoring, payments, and collection analytics.
 *   • May send Notification / Warning / Overdue reminders (on records.php
 *     and payments_history.php — those pages enforce the same
 *     requireStaff() guard and allow action=send_reminder for staff).
 *   • May NOT flag a record Delinquent (action=flag_columbarium) — that
 *     stays an Admin-only action enforced by requireAdmin() on the
 *     target pages. This dashboard never posts that action directly;
 *     it only links out for review.
 *   • May NOT restore a record from columbarium_transfer.php — Admin only.
 * ══════════════════════════════════════════════════════════════════════
 */

require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/constants.php';

requireStaff();

// ── FORCE PASSWORD CHANGE GUARD ─────────────────────────────────────────
// If this staff account still has force_password_change = 1, bounce them
// to the OTP-protected change-password page before they can see anything else.
enforcePasswordChangeIfNeeded();

$pageTitle       = 'Staff Dashboard';
$pageDescription = 'Cemetery Management System — Staff Overview & Monitoring';

global $db;

// ══════════════════════════════════════════════════════════════════════
// LGU POLICY CONSTANTS (identical to records.php / payments_history.php)
// ══════════════════════════════════════════════════════════════════════
if (!defined('LGU_NICHE_5YR_YEARS'))      define('LGU_NICHE_5YR_YEARS', 5);
if (!defined('LGU_ANNUAL_NOTIFY_YEARS'))  define('LGU_ANNUAL_NOTIFY_YEARS', 1);
if (!defined('LGU_ANNUAL_WARNING_YEARS')) define('LGU_ANNUAL_WARNING_YEARS', 2);
if (!defined('LGU_ANNUAL_OVERDUE_YEARS')) define('LGU_ANNUAL_OVERDUE_YEARS', 3);
$dueSoonDays = 60; // "upcoming threshold" lookahead window for the dashboard widget

// ══════════════════════════════════════════════════════════════════════
// SHARED MONITORING ENGINE (same algorithm as records.php / payments_history.php)
// ══════════════════════════════════════════════════════════════════════
if (!function_exists('lguComputeMonitoring')) {
    function lguComputeMonitoring(array $rec): array {
        $mode = $rec['payment_mode'] ?? 'niche_5yr';
        $out = [
            'monitoring_status' => 'active',
            'payment_mode'       => $mode,
            'anchor_label'       => '',
            'anchor_date'        => '',
            'threshold_date'     => '',
            'days_to_threshold'  => null,
            'years_overdue'      => 0.0,
        ];

        if ($mode === 'annual_3yr') {
            // ── RULE 2 ──
            $anchor = $rec['annual_due_date'] ?? null;
            $out['anchor_label'] = 'Annual Due Date';
            $out['anchor_date']  = $anchor;
            if (empty($anchor)) { $out['monitoring_status'] = 'active'; return $out; }

            $dueTs = strtotime($anchor);
            $now   = time();
            $out['threshold_date'] = date('Y-m-d', $dueTs);

            if ($now < $dueTs) {
                $out['monitoring_status'] = 'active';
                $out['days_to_threshold'] = (int)ceil(($dueTs - $now) / 86400);
            } else {
                $daysOverdue  = (int)floor(($now - $dueTs) / 86400);
                $yearsOverdue = $daysOverdue / 365.25;
                $out['years_overdue'] = $yearsOverdue;

                if ($yearsOverdue < LGU_ANNUAL_NOTIFY_YEARS)      $out['monitoring_status'] = 'notification';
                elseif ($yearsOverdue < LGU_ANNUAL_WARNING_YEARS) $out['monitoring_status'] = 'warning';
                elseif ($yearsOverdue < LGU_ANNUAL_OVERDUE_YEARS) $out['monitoring_status'] = 'overdue';
                else                                                $out['monitoring_status'] = 'delinquent';
            }
        } else {
            // ── RULE 1 ──
            $anchor    = $rec['burial_date'] ?? null;
            $nicheDue  = floatval($rec['niche_due'] ?? 0);
            $nichePaid = floatval($rec['total_paid'] ?? 0);

            $out['anchor_label'] = 'Burial Date';
            $out['anchor_date']  = $anchor;

            // Niche fully paid (balance = 0, due > 0, paid >= due) → PAID, clock stops.
            if ($nicheDue > 0 && $nichePaid >= $nicheDue) {
                $out['monitoring_status'] = 'paid';
                return $out;
            }

            // At least one confirmed payment but not fully paid yet → ACTIVE
            if ($nichePaid > 0) {
                $out['monitoring_status'] = 'active';
                return $out;
            }

            // Zero payments — check 5-yr threshold
            if (empty($anchor)) {
                $out['monitoring_status'] = 'active';
            } else {
                $thresholdTs   = strtotime('+' . LGU_NICHE_5YR_YEARS . ' years', strtotime($anchor));
                $now           = time();
                $daysRemaining = (int)ceil(($thresholdTs - $now) / 86400);
                $out['threshold_date']    = date('Y-m-d', $thresholdTs);
                $out['days_to_threshold'] = $daysRemaining;
                $out['monitoring_status'] = $daysRemaining > 0 ? 'active' : 'delinquent';
            }
        }
        return $out;
    }
}

// ══════════════════════════════════════════════════════════════════════
// HELPER FUNCTIONS
// ══════════════════════════════════════════════════════════════════════
function safeQuery($db, string $sql, array $binds = []): array {
    try {
        $db->query($sql);
        foreach ($binds as $k => $v) $db->bind($k, $v);
        return $db->resultSet() ?: [];
    } catch (\Throwable $e) { return []; }
}

function safeScalar($db, string $sql, array $binds = [], $default = 0) {
    try {
        $db->query($sql);
        foreach ($binds as $k => $v) $db->bind($k, $v);
        $r = $db->single();
        return $r ? array_values($r)[0] : $default;
    } catch (\Throwable $e) { return $default; }
}

// ══════════════════════════════════════════════════════════════════════
// STAFF USER INFO
// ══════════════════════════════════════════════════════════════════════
$staffName  = $_SESSION['user_name']  ?? $_SESSION['user_email'] ?? 'Staff Member';
$staffEmail = $_SESSION['user_email'] ?? '';
$staffFirst = explode(' ', $staffName)[0];
$nameParts  = array_filter(explode(' ', trim($staffName)));
$initials   = count($nameParts) >= 2
    ? strtoupper(substr($nameParts[0],0,1) . substr(end($nameParts),0,1))
    : strtoupper(substr($staffName,0,2));

// ══════════════════════════════════════════════════════════════════════
// LIVE SEARCH (AJAX handler)
// ══════════════════════════════════════════════════════════════════════
if (isset($_GET['ajax_search'])) {
    $q = trim($_GET['q'] ?? '');
    header('Content-Type: application/json');
    if (strlen($q) < 2) { echo json_encode([]); exit; }
    $results = safeQuery($db,
        "SELECT id, record_code, deceased_name, burial_date,
                COALESCE(payer_name,'') AS payer_name,
                UPPER(TRIM(status)) AS status
         FROM cemetery_records
         WHERE is_locked = 0
           AND (deceased_name LIKE :q1 OR record_code LIKE :q2 OR payer_name LIKE :q3)
         ORDER BY deceased_name ASC LIMIT 8",
        [':q1' => "%$q%", ':q2' => "%$q%", ':q3' => "%$q%"]
    );
    echo json_encode($results);
    exit;
}

// ══════════════════════════════════════════════════════════════════════
// STAT COUNTS
// ══════════════════════════════════════════════════════════════════════
// "Active" management scope = not archived, not flagged delinquent yet
// (mirrors the WHERE clauses used by records.php / payments_history.php)
$totalActive = (int)safeScalar($db,
    "SELECT COUNT(*) FROM cemetery_records
     WHERE is_locked = 0 AND is_delinquent = 0 AND UPPER(TRIM(status)) <> 'DELINQUENT'");

$totalArchived = (int)safeScalar($db,
    "SELECT COUNT(*) FROM cemetery_records WHERE is_locked = 1");

// Already admin-flagged Delinquent → sitting in the Columbarium Transfer queue
$delinquentCount = (int)safeScalar($db,
    "SELECT COUNT(*) FROM cemetery_records
     WHERE (is_delinquent = 1 OR UPPER(TRIM(status)) = 'DELINQUENT') AND is_locked = 0");

$totalRecords = (int)safeScalar($db, "SELECT COUNT(*) FROM cemetery_records");

$pendingPayments = (int)safeScalar($db,
    "SELECT COUNT(*) FROM payments WHERE LOWER(TRIM(status)) = 'pending'");

$todayPayments = (int)safeScalar($db,
    "SELECT COUNT(*) FROM payments WHERE LOWER(TRIM(status))='confirmed' AND DATE(created_at)=CURDATE()");

$todayRevenue = (float)safeScalar($db,
    "SELECT COALESCE(SUM(amount),0) FROM payments WHERE LOWER(TRIM(status))='confirmed' AND DATE(created_at)=CURDATE()", [], 0);

$totalRevenue = (float)safeScalar($db,
    "SELECT COALESCE(SUM(amount),0) FROM payments WHERE LOWER(TRIM(status))='confirmed'", [], 0);

// Total Due now covers Niche + Maintenance + Exhume, scoped to active (non-archived,
// non-delinquent-flagged) records — same fee buckets tracked in payments_history.php
$totalDue  = (float)safeScalar($db,
    "SELECT COALESCE(SUM(COALESCE(total_due,0) + COALESCE(maintenance_due,0) + COALESCE(exhume_due,0)),0)
     FROM cemetery_records
     WHERE is_locked = 0 AND is_delinquent = 0 AND UPPER(TRIM(status)) <> 'DELINQUENT'", [], 0);
$totalPaid = (float)safeScalar($db,
    "SELECT COALESCE(SUM(p.amount),0) FROM payments p
     JOIN cemetery_records cr ON cr.id = p.record_id
     WHERE LOWER(TRIM(p.status))='confirmed'
       AND cr.is_locked = 0 AND cr.is_delinquent = 0 AND UPPER(TRIM(cr.status)) <> 'DELINQUENT'", [], 0);
$totalOutstanding = max(0, $totalDue - $totalPaid);

// ══════════════════════════════════════════════════════════════════════
// MONITORING STATUS COUNTS — same engine + same scope as records.php
// ══════════════════════════════════════════════════════════════════════
$allForMonitoring = safeQuery($db,
    "SELECT cr.id, cr.payment_mode, cr.burial_date, cr.annual_due_date,
            COALESCE(cr.total_due, 0) AS niche_due,
            COALESCE((
                SELECT SUM(p.amount) FROM payments p
                WHERE p.record_id = cr.id AND LOWER(TRIM(p.particulars)) = 'new niche'
                  AND LOWER(TRIM(p.status)) = 'confirmed'
            ), 0) AS total_paid
     FROM cemetery_records cr
     WHERE cr.is_locked = 0 AND cr.is_delinquent = 0 AND UPPER(TRIM(cr.status)) <> 'DELINQUENT'");

$monCounts = ['active' => 0, 'notification' => 0, 'warning' => 0, 'overdue' => 0, 'delinquent_pending' => 0];
foreach ($allForMonitoring as $row) {
    $m = lguComputeMonitoring($row);
    switch ($m['monitoring_status']) {
        case 'notification': $monCounts['notification']++; break;
        case 'warning':       $monCounts['warning']++; break;
        case 'overdue':       $monCounts['overdue']++; break;
        case 'delinquent':    $monCounts['delinquent_pending']++; break;
        default:              $monCounts['active']++; // active or paid
    }
}

// ══════════════════════════════════════════════════════════════════════
// CHART DATA: Monthly Revenue (last 12 months)
// ══════════════════════════════════════════════════════════════════════
$monthlyRevenue = safeQuery($db,
    "SELECT DATE_FORMAT(date_paid, '%Y-%m') AS mon,
            SUM(amount) AS total
     FROM payments
     WHERE LOWER(TRIM(status))='confirmed'
       AND date_paid >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)
     GROUP BY mon ORDER BY mon ASC");

$chartMonths  = [];
$chartRevenue = [];
for ($i = 11; $i >= 0; $i--) {
    $key = date('Y-m', strtotime("-$i months"));
    $chartMonths[]    = date('M Y', strtotime("-$i months"));
    $chartRevenue[$key] = 0;
}
foreach ($monthlyRevenue as $row) {
    if (isset($chartRevenue[$row['mon']])) {
        $chartRevenue[$row['mon']] = floatval($row['total']);
    }
}
$chartRevenueValues = array_values($chartRevenue);

// ══════════════════════════════════════════════════════════════════════
// CHART DATA: Total Collection Per Year (last 5 years)
// ══════════════════════════════════════════════════════════════════════
$yearlyCollectionRaw = safeQuery($db,
    "SELECT YEAR(date_paid) AS yr, COALESCE(SUM(amount),0) AS total
     FROM payments
     WHERE LOWER(TRIM(status))='confirmed'
       AND YEAR(date_paid) >= YEAR(CURDATE()) - 4
     GROUP BY yr ORDER BY yr ASC");

$yearlyLabels = [];
$yearlyValues = [];
for ($i = 4; $i >= 0; $i--) {
    $yr = (int)date('Y') - $i;
    $yearlyLabels[] = (string)$yr;
    $yearlyValues[$yr] = 0;
}
foreach ($yearlyCollectionRaw as $row) {
    if (isset($yearlyValues[(int)$row['yr']])) {
        $yearlyValues[(int)$row['yr']] = floatval($row['total']);
    }
}
$yearlyCollectionValues = array_values($yearlyValues);

// ══════════════════════════════════════════════════════════════════════
// CHART DATA: Revenue by Particulars (pie)
// ══════════════════════════════════════════════════════════════════════
$revenueByType = safeQuery($db,
    "SELECT particulars, COALESCE(SUM(amount),0) AS total
     FROM payments WHERE LOWER(TRIM(status))='confirmed'
     GROUP BY particulars ORDER BY total DESC");

// ══════════════════════════════════════════════════════════════════════
// CHART DATA: Records added per month (last 12 months)
// ══════════════════════════════════════════════════════════════════════
$recordsPerMonth = safeQuery($db,
    "SELECT DATE_FORMAT(created_at, '%Y-%m') AS mon, COUNT(*) AS cnt
     FROM cemetery_records
     WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)
     GROUP BY mon ORDER BY mon ASC");

$chartRecordMap    = [];
foreach ($recordsPerMonth as $row) $chartRecordMap[$row['mon']] = (int)$row['cnt'];
$chartRecordValues = [];
foreach (array_keys($chartRevenue) as $key) {
    $chartRecordValues[] = $chartRecordMap[$key] ?? 0;
}

// ══════════════════════════════════════════════════════════════════════
// CHART DATA: Grave Type breakdown
// ══════════════════════════════════════════════════════════════════════
$graveTypes = safeQuery($db,
    "SELECT
        CASE WHEN (layer IS NOT NULL AND layer > 0) THEN 'Layer' ELSE 'Floor' END AS grave_type,
        COUNT(*) AS cnt
     FROM cemetery_records WHERE is_locked=0
     GROUP BY grave_type");

// ══════════════════════════════════════════════════════════════════════
// CHART DATA: Payments by type trend
// ══════════════════════════════════════════════════════════════════════
$paymentTypeTrend = [];
$typesForTrend    = ['New Niche', 'Maintenance Fee', 'Exhume'];
foreach ($typesForTrend as $ptype) {
    $rows = safeQuery($db,
        "SELECT DATE_FORMAT(date_paid, '%Y-%m') AS mon, COALESCE(SUM(amount),0) AS total
         FROM payments
         WHERE LOWER(TRIM(status))='confirmed' AND particulars=:pt
           AND date_paid >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)
         GROUP BY mon ORDER BY mon ASC",
        [':pt' => $ptype]);
    $map    = array_column($rows, 'total', 'mon');
    $values = [];
    foreach (array_keys($chartRevenue) as $key) {
        $values[] = floatval($map[$key] ?? 0);
    }
    $paymentTypeTrend[$ptype] = $values;
}

// ══════════════════════════════════════════════════════════════════════
// COLLECTION PROGRESS DATA
// ══════════════════════════════════════════════════════════════════════
$nicheTotalDue   = (float)safeScalar($db, "SELECT COALESCE(SUM(total_due),0) FROM cemetery_records WHERE is_locked=0 AND is_delinquent=0 AND UPPER(TRIM(status))<>'DELINQUENT'");
$nicheTotalPaid  = (float)safeScalar($db, "SELECT COALESCE(SUM(p.amount),0) FROM payments p JOIN cemetery_records cr ON cr.id=p.record_id WHERE LOWER(TRIM(p.status))='confirmed' AND LOWER(TRIM(p.particulars))='new niche' AND cr.is_locked=0 AND cr.is_delinquent=0 AND UPPER(TRIM(cr.status))<>'DELINQUENT'");
$maintTotalDue   = (float)safeScalar($db, "SELECT COALESCE(SUM(maintenance_due),0) FROM cemetery_records WHERE is_locked=0 AND is_delinquent=0 AND UPPER(TRIM(status))<>'DELINQUENT'");
$maintTotalPaid  = (float)safeScalar($db, "SELECT COALESCE(SUM(p.amount),0) FROM payments p JOIN cemetery_records cr ON cr.id=p.record_id WHERE LOWER(TRIM(p.status))='confirmed' AND LOWER(TRIM(p.particulars))='maintenance fee' AND cr.is_locked=0 AND cr.is_delinquent=0 AND UPPER(TRIM(cr.status))<>'DELINQUENT'");
$exhumeTotalDue  = (float)safeScalar($db, "SELECT COALESCE(SUM(exhume_due),0) FROM cemetery_records WHERE is_locked=0 AND is_delinquent=0 AND UPPER(TRIM(status))<>'DELINQUENT'");
$exhumeTotalPaid = (float)safeScalar($db, "SELECT COALESCE(SUM(p.amount),0) FROM payments p JOIN cemetery_records cr ON cr.id=p.record_id WHERE LOWER(TRIM(p.status))='confirmed' AND LOWER(TRIM(p.particulars))='exhume' AND cr.is_locked=0 AND cr.is_delinquent=0 AND UPPER(TRIM(cr.status))<>'DELINQUENT'");
$nicheBalPct     = $nicheTotalDue  > 0 ? round(($nicheTotalPaid  / $nicheTotalDue)  * 100) : 0;
$maintBalPct     = $maintTotalDue  > 0 ? round(($maintTotalPaid  / $maintTotalDue)  * 100) : 0;
$exhumeBalPct    = $exhumeTotalDue > 0 ? round(($exhumeTotalPaid / $exhumeTotalDue) * 100) : 0;

// ══════════════════════════════════════════════════════════════════════
// COLLECTION SUMMARY
// ══════════════════════════════════════════════════════════════════════
$thisMonthRevenue = (float)safeScalar($db,
    "SELECT COALESCE(SUM(amount),0) FROM payments
     WHERE LOWER(TRIM(status))='confirmed'
       AND YEAR(date_paid)=YEAR(CURDATE()) AND MONTH(date_paid)=MONTH(CURDATE())", [], 0);

$lastMonthRevenue = (float)safeScalar($db,
    "SELECT COALESCE(SUM(amount),0) FROM payments
     WHERE LOWER(TRIM(status))='confirmed'
       AND YEAR(date_paid)=YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH))
       AND MONTH(date_paid)=MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH))", [], 0);

$revenueGrowth = $lastMonthRevenue > 0
    ? round((($thisMonthRevenue - $lastMonthRevenue) / $lastMonthRevenue) * 100, 1)
    : ($thisMonthRevenue > 0 ? 100 : 0);

$newRecordsThisMonth = (int)safeScalar($db,
    "SELECT COUNT(*) FROM cemetery_records
     WHERE YEAR(created_at)=YEAR(CURDATE()) AND MONTH(created_at)=MONTH(CURDATE())", [], 0);

// ══════════════════════════════════════════════════════════════════════
// RECENT PAYMENTS (last 10)
// ══════════════════════════════════════════════════════════════════════
$recentPayments = safeQuery($db,
    "SELECT p.id, p.or_number, p.payer_name, p.amount, p.particulars,
            p.date_paid, p.created_at,
            cr.deceased_name, cr.record_code
     FROM payments p
     JOIN cemetery_records cr ON cr.id = p.record_id
     WHERE LOWER(TRIM(p.status))='confirmed'
     ORDER BY p.created_at DESC LIMIT 10");

// ══════════════════════════════════════════════════════════════════════
// UPCOMING THRESHOLDS (next $dueSoonDays days) — records still ACTIVE
// but approaching their Rule 1 (niche 5-yr) or Rule 2 (annual) deadline
// ══════════════════════════════════════════════════════════════════════
$upcomingRaw = safeQuery($db,
    "SELECT cr.id, cr.record_code, cr.deceased_name, cr.burial_date,
            cr.payment_mode, cr.annual_due_date,
            COALESCE(cr.total_due, 0) AS niche_due,
            COALESCE((
                SELECT SUM(p.amount) FROM payments p
                WHERE p.record_id = cr.id AND LOWER(TRIM(p.particulars)) = 'new niche'
                  AND LOWER(TRIM(p.status)) = 'confirmed'
            ), 0) AS total_paid
     FROM cemetery_records cr
     WHERE cr.is_locked = 0 AND cr.is_delinquent = 0 AND UPPER(TRIM(cr.status)) <> 'DELINQUENT'
     ORDER BY cr.record_code DESC");

$upcomingThresholds = [];
foreach ($upcomingRaw as $row) {
    $m = lguComputeMonitoring($row);
    if ($m['monitoring_status'] !== 'active') continue;
    if ($m['days_to_threshold'] === null) continue;
    $days = (int)$m['days_to_threshold'];
    if ($days > 0 && $days <= $dueSoonDays) {
        $upcomingThresholds[] = [
            'id'             => $row['id'],
            'record_code'    => $row['record_code'],
            'deceased_name'  => $row['deceased_name'],
            'days'           => $days,
            'payment_mode'   => $row['payment_mode'] ?? 'niche_5yr',
            'threshold_date' => !empty($m['threshold_date']) ? date('M j, Y', strtotime($m['threshold_date'])) : '—',
        ];
    }
}
usort($upcomingThresholds, fn($a, $b) => $a['days'] - $b['days']);
$upcomingThresholds = array_slice($upcomingThresholds, 0, 8);

// ══════════════════════════════════════════════════════════════════════
// READY TO FLAG — DELINQUENT (PENDING REVIEW) LIST (top 6)
// Computed monitoring_status === 'delinquent' but NOT YET admin-flagged.
// Mirrors records.php's "Delinquent_Pending" quick filter.
// ══════════════════════════════════════════════════════════════════════
$delinquentPendingList = [];
foreach ($allForMonitoring as $row) {
    $m = lguComputeMonitoring($row);
    if ($m['monitoring_status'] === 'delinquent') {
        $delinquentPendingList[] = [
            'id'           => $row['id'],
            'payment_mode' => $row['payment_mode'] ?? 'niche_5yr',
        ];
        if (count($delinquentPendingList) >= 6) break;
    }
}
$pulloutDetails = [];
if (!empty($delinquentPendingList)) {
    $ids = implode(',', array_map('intval', array_column($delinquentPendingList, 'id')));
    $pulloutDetails = safeQuery($db,
        "SELECT id, record_code, deceased_name, burial_date, annual_due_date FROM cemetery_records WHERE id IN ($ids)");
    $modeMap = array_column($delinquentPendingList, 'payment_mode', 'id');
    foreach ($pulloutDetails as &$pd) {
        $pd['payment_mode'] = $modeMap[$pd['id']] ?? 'niche_5yr';
    }
    unset($pd);
}

// ══════════════════════════════════════════════════════════════════════
// PENDING PAYMENTS LIST
// ══════════════════════════════════════════════════════════════════════
$pendingList = safeQuery($db,
    "SELECT p.id, p.or_number, p.payer_name, p.amount, p.particulars, p.date_paid, p.created_at,
            cr.deceased_name, cr.record_code
     FROM payments p
     JOIN cemetery_records cr ON cr.id = p.record_id
     WHERE LOWER(TRIM(p.status))='pending'
     ORDER BY p.created_at DESC LIMIT 8");

// Greet based on time
$hour     = (int)date('H');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');

// Yearly best year calc
$bestYear  = 0;
$bestTotal = 0;
foreach ($yearlyValues as $yr => $val) {
    if ($val > $bestTotal) { $bestTotal = $val; $bestYear = $yr; }
}
$currentYearTotal = $yearlyValues[(int)date('Y')] ?? 0;
$prevYearTotal    = $yearlyValues[(int)date('Y') - 1] ?? 0;
$yoyGrowth = $prevYearTotal > 0
    ? round((($currentYearTotal - $prevYearTotal) / $prevYearTotal) * 100, 1)
    : ($currentYearTotal > 0 ? 100 : 0);
$collPct = $totalDue > 0 ? round(($totalPaid / $totalDue) * 100) : 0;
?>
<?php include_once __DIR__ . '/../templates/header.php'; ?>

<link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;700&display=swap" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>

<style>
/* ═══════════════════════════════════════════════
   DASHBOARD — LGU Cemetery Management (Staff)
   Full fixed layout, no horizontal overflow
═══════════════════════════════════════════════ */
:root {
    --db-bg:        #f0f2f8;
    --db-surface:   #ffffff;
    --db-border:    #e2e8f0;
    --db-navy:      #0d1b2a;
    --db-ink:       #1c2536;
    --db-sub:       #64748b;
    --db-radius:    14px;
    --db-shadow:    0 2px 14px rgba(13,27,42,.07);
    --db-shadow-md: 0 4px 20px rgba(13,27,42,.10);
}
*, *::before, *::after { box-sizing: border-box; }
.db-page { font-family: 'Sora', sans-serif; background: var(--db-bg); min-height: 100vh; }
.db-wrap { padding: 1.25rem 1.5rem; max-width: 100%; overflow-x: hidden; }

/* ── WELCOME BAR ─────────────────────────────── */
.welcome-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: .75rem;
    margin-bottom: 1.25rem;
    background: var(--db-surface);
    border: 1px solid var(--db-border);
    border-radius: var(--db-radius);
    padding: .9rem 1.25rem;
    box-shadow: var(--db-shadow);
}
.welcome-left { display: flex; align-items: center; gap: .9rem; flex-shrink: 0; }
.welcome-avatar {
    width: 48px; height: 48px; border-radius: 12px; flex-shrink: 0;
    background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%);
    display: flex; align-items: center; justify-content: center;
    font-size: 1rem; font-weight: 800; color: #fff; letter-spacing: -.02em;
    box-shadow: 0 4px 12px rgba(79,70,229,.35);
}
.welcome-text h2 {
    margin: 0; font-size: 1.1rem; font-weight: 800; color: var(--db-ink);
    letter-spacing: -.025em; line-height: 1.2;
}
.welcome-text h2 .wave { display: inline-block; animation: wave-anim 2.4s ease-in-out infinite; transform-origin: 70% 70%; }
@keyframes wave-anim {
    0%,60%,100%{transform:rotate(0)} 10%,30%{transform:rotate(18deg)} 20%{transform:rotate(-6deg)} 40%{transform:rotate(10deg)} 50%{transform:rotate(0)}
}
.welcome-text p { margin: .15rem 0 0; font-size: .75rem; color: var(--db-sub); }
.welcome-right { display: flex; align-items: center; gap: .5rem; flex-wrap: wrap; }
.welcome-date-chip {
    display: flex; align-items: center; gap: .35rem;
    background: #f8fafc; border: 1px solid var(--db-border); border-radius: 8px;
    padding: .35rem .8rem; font-size: .72rem; font-weight: 600; color: var(--db-sub);
    font-family: 'JetBrains Mono', monospace; white-space: nowrap;
}
.wb-btn {
    display: inline-flex; align-items: center; gap: .35rem;
    padding: .4rem .9rem; border-radius: 8px; font-size: .74rem; font-weight: 700;
    text-decoration: none; border: none; cursor: pointer; white-space: nowrap;
    transition: all .17s; font-family: 'Sora', sans-serif;
}
.wb-btn:hover { transform: translateY(-1px); text-decoration: none; }
.wb-refresh { background: #f8fafc; color: var(--db-sub); border: 1px solid var(--db-border); }
.wb-refresh:hover { background: #f1f5f9; color: var(--db-ink); }
.wb-add    { background: #4f46e5; color: #fff; box-shadow: 0 2px 8px rgba(79,70,229,.3); }
.wb-add:hover { background: #4338ca; color: #fff; }
.wb-ghost  { background: rgba(79,70,229,.07); color: #4f46e5; border: 1px solid rgba(79,70,229,.18); }
.wb-ghost:hover { background: rgba(79,70,229,.14); color: #4338ca; }
.wb-red    { background: rgba(220,38,38,.07); color: #dc2626; border: 1px solid rgba(220,38,38,.18); }
.wb-red:hover { background: rgba(220,38,38,.14); color: #b91c1c; }

/* ── SEARCH ──────────────────────────────────── */
.db-search-wrap { position: relative; width: 280px; flex-shrink: 0; }
.db-search-input {
    width: 100%; padding: .42rem 2.4rem .42rem 2.2rem;
    border: 1.5px solid var(--db-border); border-radius: 9px;
    font-size: .8rem; font-family: 'Sora', sans-serif; color: var(--db-ink);
    background: #f8fafc; outline: none; transition: border-color .2s, box-shadow .2s;
}
.db-search-input:focus { border-color: #4f46e5; background: #fff; box-shadow: 0 0 0 3px rgba(79,70,229,.1); }
.db-search-icon { position: absolute; left: .7rem; top: 50%; transform: translateY(-50%); color: #94a3b8; font-size: .8rem; pointer-events: none; }
.db-search-results {
    position: absolute; top: calc(100% + 5px); left: 0; right: 0;
    background: #fff; border: 1.5px solid var(--db-border); border-radius: 11px;
    box-shadow: 0 8px 28px rgba(13,27,42,.13); z-index: 9999;
    display: none; max-height: 340px; overflow-y: auto;
}
.db-search-results.show { display: block; animation: srIn .14s ease; }
@keyframes srIn { from{opacity:0;transform:translateY(-4px)} to{opacity:1;transform:translateY(0)} }
.sr-item {
    display: flex; align-items: center; gap: .65rem; padding: .65rem 1rem;
    border-bottom: 1px solid #f8fafc; text-decoration: none; color: var(--db-ink);
    transition: background .11s; font-size: .78rem;
}
.sr-item:last-child { border-bottom: none; }
.sr-item:hover { background: #f5f7ff; text-decoration: none; }
.sr-item-icon { width: 30px; height: 30px; border-radius: 8px; background: #f0f4ff; color: #4f46e5; display: flex; align-items: center; justify-content: center; font-size: .75rem; flex-shrink: 0; }
.sr-item-name { font-weight: 700; font-size: .78rem; }
.sr-item-meta { font-size: .67rem; color: var(--db-sub); margin-top: 1px; }
.sr-item-code { font-family: 'JetBrains Mono', monospace; font-size: .68rem; font-weight: 700; color: #4f46e5; background: #f0f4ff; padding: 1px 6px; border-radius: 5px; margin-left: auto; flex-shrink: 0; }
.sr-empty { padding: 1.1rem 1rem; text-align: center; color: #94a3b8; font-size: .78rem; }
.sr-header { padding: .4rem 1rem; background: #f8fafc; border-bottom: 1px solid #f1f5f9; font-size: .65rem; font-weight: 700; text-transform: uppercase; letter-spacing: .07em; color: #94a3b8; }
.search-loading { display: none; position: absolute; right: .7rem; top: 50%; transform: translateY(-50%); }
.search-loading.show { display: block; }
.search-spinner { width: 13px; height: 13px; border: 2px solid #e2e8f0; border-top-color: #4f46e5; border-radius: 50%; animation: spin .6s linear infinite; }
@keyframes spin { to { transform: rotate(360deg); } }

/* ── ALERT BANNERS ───────────────────────────── */
.alert-banner { display: flex; align-items: center; gap: .65rem; padding: .75rem 1.1rem; border-radius: 11px; margin-bottom: .6rem; font-size: .8rem; font-weight: 600; }
.ab-pullout { background: #1a0000; color: #fca5a5; border: 1px solid #7f1d1d; animation: abBlink .9s infinite; }
.ab-urgent  { background: #fff3e6; color: #7c2d12; border: 1px solid #fdba74; }
.ab-review  { background: #fef3c7; color: #78350f; border: 1px solid #fde68a; }
@keyframes abBlink { 0%,100%{opacity:1} 50%{opacity:.85} }

/* ── MONITORING BAR ──────────────────────────── */
.mon-bar {
    background: var(--db-surface); border-radius: var(--db-radius); border: 1px solid var(--db-border);
    box-shadow: var(--db-shadow); padding: .7rem 1.1rem; margin-bottom: 1.25rem;
    display: flex; flex-wrap: wrap; gap: .6rem; align-items: center;
}
.mon-bar-label { font-size: .65rem; font-weight: 800; text-transform: uppercase; letter-spacing: .08em; color: var(--db-sub); padding-right: .7rem; border-right: 2px solid #e2e8f0; flex-shrink: 0; white-space: nowrap; }
.mon-item { display: flex; align-items: center; gap: .4rem; padding: .4rem .85rem; border-radius: 9px; font-size: .74rem; font-weight: 700; border: 1.5px solid transparent; text-decoration: none; transition: all .17s; white-space: nowrap; }
.mon-item:hover { transform: translateY(-1px); text-decoration: none; }
.mon-active  { background: #f0fdf4; color: #065f46; border-color: #bbf7d0; }
.mon-active:hover  { background: #059669; color: #fff; border-color: #047857; }
.mon-due     { background: #fefce8; color: #713f12; border-color: #fde68a; }
.mon-due:hover  { background: #ca8a04; color: #fff; border-color: #a16207; }
.mon-urgent  { background: #fff7ed; color: #7c2d12; border-color: #fdba74; }
.mon-urgent:hover  { background: #ea580c; color: #fff; border-color: #c2410c; }
.mon-pullout { background: #1a0000; color: #fca5a5; border-color: #7f1d1d; }
.mon-pullout:hover { background: #dc2626; color: #fff; border-color: #b91c1c; }
.mon-count { font-family: 'JetBrains Mono', monospace; font-size: .9rem; font-weight: 900; }
.mon-pulse { width: 6px; height: 6px; border-radius: 50%; background: #dc2626; display: inline-block; animation: mpulse 1s infinite; flex-shrink: 0; }
@keyframes mpulse { 0%,100%{opacity:1} 50%{opacity:.2} }
.mon-policy-note { margin-left: auto; font-size: .66rem; color: var(--db-sub); font-style: italic; white-space: nowrap; align-self: center; }

/* ── STAT CARDS ──────────────────────────────── */
.stat-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: .9rem;
    margin-bottom: 1.25rem;
}
.stat-card {
    background: var(--db-surface); border-radius: var(--db-radius); padding: 1.1rem 1.2rem;
    border: 1px solid var(--db-border); box-shadow: var(--db-shadow);
    display: flex; align-items: flex-start; gap: .85rem;
    transition: box-shadow .2s, transform .2s; text-decoration: none; color: inherit;
    min-width: 0;
}
.stat-card:hover { box-shadow: var(--db-shadow-md); transform: translateY(-2px); text-decoration: none; color: inherit; }
.stat-icon { width: 42px; height: 42px; border-radius: 11px; display: flex; align-items: center; justify-content: center; font-size: 1.1rem; flex-shrink: 0; }
.stat-body { flex: 1; min-width: 0; }
.stat-label { font-size: .64rem; font-weight: 700; text-transform: uppercase; letter-spacing: .07em; color: var(--db-sub); margin-bottom: .25rem; }
.stat-value { font-size: 1.45rem; font-weight: 900; color: var(--db-ink); line-height: 1; font-family: 'JetBrains Mono', monospace; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.stat-sub   { font-size: .66rem; color: var(--db-sub); margin-top: .28rem; display: flex; align-items: center; gap: .28rem; flex-wrap: wrap; }
.stat-badge { display: inline-flex; align-items: center; gap: 2px; font-size: .6rem; font-weight: 700; padding: 1px 6px; border-radius: 9px; white-space: nowrap; }
.sb-green  { background: #dcfce7; color: #166534; }
.sb-red    { background: #fee2e2; color: #991b1b; }
.sb-amber  { background: #fef9c3; color: #854d0e; }
.sb-blue   { background: #dbeafe; color: #1e40af; }
.sb-gray   { background: #f1f5f9; color: #475569; }
.si-blue   { background: #eff6ff;  color: #2563eb; }
.si-green  { background: #f0fdf4;  color: #059669; }
.si-amber  { background: #fffbeb;  color: #d97706; }
.si-red    { background: #fff1f2;  color: #dc2626; }
.si-purple { background: #f5f3ff;  color: #7c3aed; }
.si-teal   { background: #f0fdfa;  color: #0d9488; }
.si-rose   { background: #fff1f2;  color: #e11d48; }
.si-indigo { background: #eef2ff;  color: #4f46e5; }
.prog-bar-wrap { background: #f1f5f9; border-radius: 20px; height: 6px; overflow: hidden; margin-top: 6px; }
.prog-bar-fill { height: 100%; border-radius: 20px; transition: width .6s ease; }
.pb-green  { background: linear-gradient(90deg,#34d399,#059669); }
.pb-amber  { background: linear-gradient(90deg,#fbbf24,#d97706); }
.pb-red    { background: linear-gradient(90deg,#f87171,#dc2626); }
.pb-blue   { background: linear-gradient(90deg,#60a5fa,#2563eb); }

/* ── YEARLY BANNER ───────────────────────────── */
.yearly-banner {
    background: linear-gradient(135deg, #0d1b2a 0%, #1e3a5f 55%, #0d2d4a 100%);
    border-radius: var(--db-radius); padding: 1.25rem 1.5rem; margin-bottom: 1.25rem;
    box-shadow: 0 6px 28px rgba(13,27,42,.25); position: relative; overflow: hidden;
}
.yearly-banner::before {
    content: ''; position: absolute; top: -50px; right: -50px;
    width: 180px; height: 180px; border-radius: 50%;
    background: rgba(37,99,235,.1); pointer-events: none;
}
.yearly-banner-header {
    display: flex; align-items: flex-start; justify-content: space-between;
    margin-bottom: 1rem; flex-wrap: wrap; gap: .75rem; position: relative; z-index: 1;
}
.yearly-banner-title { font-size: .88rem; font-weight: 800; color: #fff; display: flex; align-items: center; gap: .5rem; margin: 0; }
.yearly-banner-subtitle { font-size: .72rem; color: rgba(255,255,255,.5); margin: .15rem 0 0; }
.yearly-kpis { display: flex; gap: 1.25rem; flex-wrap: wrap; align-items: center; }
.yearly-kpi { text-align: center; }
.yearly-kpi-val { font-family: 'JetBrains Mono', monospace; font-size: 1rem; font-weight: 900; color: #fff; line-height: 1; }
.yearly-kpi-lbl { font-size: .6rem; font-weight: 700; color: rgba(255,255,255,.5); text-transform: uppercase; letter-spacing: .06em; margin-top: 3px; }
.yearly-chart-wrap { position: relative; z-index: 1; height: 210px; }
.yearly-best-badge { display: inline-flex; align-items: center; gap: .3rem; background: rgba(16,185,129,.2); border: 1px solid rgba(16,185,129,.4); color: #6ee7b7; border-radius: 20px; padding: .25rem .8rem; font-size: .7rem; font-weight: 700; }

/* ── GRID LAYOUTS ────────────────────────────── */
.db-grid-2   { display: grid; grid-template-columns: 1fr 1fr; gap: 1.1rem; margin-bottom: 1.1rem; }
.db-grid-3   { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 1.1rem; margin-bottom: 1.1rem; }
.db-grid-3-1 { display: grid; grid-template-columns: 2fr 1fr; gap: 1.1rem; margin-bottom: 1.1rem; }

/* ── CARDS ───────────────────────────────────── */
.db-card { background: var(--db-surface); border-radius: var(--db-radius); border: 1px solid var(--db-border); box-shadow: var(--db-shadow); overflow: hidden; }
.db-card-header { display: flex; align-items: center; justify-content: space-between; padding: .8rem 1.1rem; border-bottom: 1px solid #f1f5f9; }
.db-card-title  { font-size: .82rem; font-weight: 700; color: #1e293b; display: flex; align-items: center; gap: .45rem; margin: 0; }
.db-card-link   { font-size: .7rem; color: #4f46e5; font-weight: 700; text-decoration: none; white-space: nowrap; }
.db-card-link:hover { text-decoration: underline; }
.db-card-body   { padding: 1rem 1.1rem; }

/* ── TABLES ──────────────────────────────────── */
.db-mini-table { width: 100%; border-collapse: collapse; font-size: .75rem; font-family: 'Sora', sans-serif; }
.db-mini-table th { font-size: .62rem; font-weight: 700; text-transform: uppercase; letter-spacing: .07em; color: #94a3b8; background: #f8fafc; padding: .48rem .8rem; border-bottom: 1.5px solid #e8eaf0; white-space: nowrap; }
.db-mini-table td { padding: .52rem .8rem; border-bottom: 1px solid #f8fafc; color: #374151; vertical-align: middle; }
.db-mini-table tbody tr:last-child td { border-bottom: none; }
.db-mini-table tbody tr:hover td { background: #fafbff; }
.table-scroll { overflow-y: auto; max-height: 300px; }
.table-scroll::-webkit-scrollbar { width: 4px; }
.table-scroll::-webkit-scrollbar-thumb { background: #e2e8f0; border-radius: 3px; }
.rec-code { font-family: 'JetBrains Mono', monospace; font-size: .72rem; font-weight: 700; color: #4f46e5; background: #f0f4ff; padding: 2px 7px; border-radius: 5px; display: inline-block; }
.or-code  { font-family: 'JetBrains Mono', monospace; font-size: .68rem; font-weight: 700; color: #7c3aed; background: #f5f3ff; padding: 1px 6px; border-radius: 5px; display: inline-block; }
.s-pill { display: inline-flex; align-items: center; gap: 3px; font-size: .61rem; font-weight: 700; padding: .2rem .65rem; border-radius: 20px; white-space: nowrap; }
.sp-active { background: #d1fae5; color: #065f46; }
.sp-paid   { background: #dbeafe; color: #1e40af; }
.pt { display: inline-flex; align-items: center; font-size: .6rem; font-weight: 700; padding: 1px 7px; border-radius: 20px; white-space: nowrap; }
.pt-niche  { background: #eff6ff; color: #1e40af; border: 1px solid #bfdbfe; }
.pt-maint  { background: #fefce8; color: #854d0e; border: 1px solid #fde68a; }
.pt-exhume { background: #fdf2f8; color: #86198f; border: 1px solid #f0abfc; }
.cc { display: inline-flex; align-items: center; gap: 2px; font-size: .6rem; font-weight: 700; padding: 1px 6px; border-radius: 7px; white-space: nowrap; }
.cc-red    { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
.cc-amber  { background: #fef9c3; color: #713f12; border: 1px solid #fde68a; }
.cc-orange { background: #fff3e6; color: #7c2d12; border: 1px solid #fdba74; }
.summary-row { display: flex; gap: .65rem; flex-wrap: wrap; padding: .75rem 1.1rem; background: #f8fafc; border-top: 1px solid var(--db-border); font-size: .73rem; color: var(--db-sub); }
.summary-row .sr-item { display: flex; align-items: center; gap: .3rem; }
.summary-row .sr-item strong { color: var(--db-ink); }
.db-empty { text-align: center; padding: 24px 14px; color: #94a3b8; font-size: .78rem; }
.db-empty i { font-size: 1.8rem; display: block; margin-bottom: .5rem; opacity: .35; }
.kpi-row { display: grid; grid-template-columns: repeat(3,1fr); gap: .65rem; padding: .7rem 1.1rem; border-top: 1px solid #f1f5f9; }
.kpi-item { text-align: center; }
.kpi-value { font-family: 'JetBrains Mono', monospace; font-size: .92rem; font-weight: 800; color: var(--db-ink); }
.kpi-label { font-size: .58rem; font-weight: 700; color: var(--db-sub); text-transform: uppercase; letter-spacing: .06em; margin-top: 2px; }
.donut-center { position: absolute; top: 50%; left: 50%; transform: translate(-50%,-50%); text-align: center; pointer-events: none; }
.donut-center .dv { font-family: 'JetBrains Mono', monospace; font-size: 1.05rem; font-weight: 900; color: #1e293b; }
.donut-center .dl { font-size: .6rem; font-weight: 700; color: #94a3b8; text-transform: uppercase; letter-spacing: .06em; }
.pullout-row-dark td { background: #1a0000 !important; color: #fecaca !important; }
.pullout-row-dark .rec-code { background: #3b0000 !important; color: #fca5a5 !important; }

/* ── QUICK NAV ───────────────────────────────── */
.qnav-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(148px, 1fr)); gap: .7rem; padding: 1rem 1.1rem; }
.qnav-item {
    display: flex; flex-direction: column; align-items: flex-start; gap: .35rem;
    padding: .85rem .95rem; border-radius: 11px; text-decoration: none;
    transition: transform .17s, box-shadow .17s;
}
.qnav-item:hover { transform: translateY(-2px); box-shadow: 0 4px 14px rgba(0,0,0,.1); text-decoration: none; }
.qnav-item-label { font-size: .76rem; font-weight: 700; }
.qnav-item-sub   { font-size: .64rem; opacity: .7; margin-top: 1px; }

/* ── RESPONSIVE ──────────────────────────────── */
@media (max-width: 1280px) {
    .stat-grid { grid-template-columns: repeat(4, 1fr); }
}
@media (max-width: 1100px) {
    .stat-grid { grid-template-columns: repeat(2, 1fr); }
    .db-grid-3, .db-grid-3-1 { grid-template-columns: 1fr; }
    .db-grid-2 { grid-template-columns: 1fr; }
    .mon-policy-note { display: none; }
}
@media (max-width: 768px) {
    .stat-grid { grid-template-columns: repeat(2, 1fr); }
    .db-search-wrap { width: 100%; }
    .welcome-bar { padding: .75rem 1rem; }
}
@media (max-width: 480px) {
    .stat-grid { grid-template-columns: 1fr; }
    .db-wrap { padding: .75rem; }
}
</style>

<div class="db-page">
<div class="db-wrap">

<!-- ═══════════════════════════════════════
     WELCOME BAR
═══════════════════════════════════════ -->
<div class="welcome-bar">
    <div class="welcome-left">
        <div class="welcome-avatar"><?= htmlspecialchars($initials) ?></div>
        <div class="welcome-text">
            <h2><?= htmlspecialchars($greeting) ?>, <?= htmlspecialchars($staffFirst) ?>! <span class="wave">👋</span></h2>
            <p>Here's what's happening with your cemetery records today.</p>
        </div>
    </div>
    <div class="welcome-right">

        <div class="db-search-wrap">
            <i class="bi bi-search db-search-icon"></i>
            <input type="text" id="dbGlobalSearch" class="db-search-input"
                   placeholder="Search records, clients…" autocomplete="off" spellcheck="false">
            <div class="search-loading" id="searchLoading"><div class="search-spinner"></div></div>
            <div class="db-search-results" id="dbSearchResults"></div>
        </div>

        <span class="welcome-date-chip">
            <i class="bi bi-calendar3"></i><?= date('D, M j, Y') ?>
        </span>

        <?php if ($monCounts['delinquent_pending'] > 0): ?>
        <a href="records.php?status=Delinquent_Pending" class="wb-btn wb-red">
            <i class="bi bi-hourglass-split"></i> <?= $monCounts['delinquent_pending'] ?> Pending Review
        </a>
        <?php endif; ?>

        <button class="wb-btn wb-refresh" onclick="location.reload()">
            <i class="bi bi-arrow-clockwise"></i> Refresh
        </button>
        <a href="add_records.php" class="wb-btn wb-add">
            <i class="bi bi-plus-circle-fill"></i> Add Record
        </a>
        <a href="records.php" class="wb-btn wb-ghost">
            <i class="bi bi-table"></i> Records
        </a>
    </div>
</div>



<!-- ═══════════════════════════════════════
     MONITORING BAR
═══════════════════════════════════════ -->
<div class="mon-bar">
    <span class="mon-bar-label"><i class="bi bi-activity me-1"></i>Monitoring</span>
    <a href="records.php?status=Active" class="mon-item mon-active">
        <span class="mon-count"><?= number_format($monCounts['active']) ?></span>
        <span>🟢 Active</span>
    </a>
    <a href="records.php?status=Notification" class="mon-item mon-due">
        <span class="mon-count"><?= number_format($monCounts['notification']) ?></span>
        <span>🟡 Notification (Yr 1)</span>
    </a>
    <a href="records.php?status=Warning" class="mon-item mon-urgent">
        <?php if ($monCounts['warning'] > 0): ?><span class="mon-pulse"></span><?php endif; ?>
        <span class="mon-count"><?= number_format($monCounts['warning']) ?></span>
        <span>🟠 Warning (Yr 2)</span>
    </a>
    <a href="records.php?status=Overdue" class="mon-item" style="background:#fef2f2;color:#7f1d1d;border-color:#fca5a5;">
        <?php if ($monCounts['overdue'] > 0): ?><span class="mon-pulse"></span><?php endif; ?>
        <span class="mon-count"><?= number_format($monCounts['overdue']) ?></span>
        <span>🔴 Overdue (Yr 3)</span>
    </a>
    <a href="records.php?status=Delinquent_Pending" class="mon-item mon-pullout">
        <?php if ($monCounts['delinquent_pending'] > 0): ?><span class="mon-pulse"></span><?php endif; ?>
        <span class="mon-count"><?= number_format($monCounts['delinquent_pending']) ?></span>
        <span>🟣 Pending Review</span>
    </a>
    <?php if ($delinquentCount > 0): ?>
    <a href="columbarium_transfer.php" class="mon-item" style="background:#0a0a0a;color:#fca5a5;border-color:#3f3f3f;text-decoration:none;">
        <span class="mon-pulse"></span>
        <span class="mon-count"><?= $delinquentCount ?></span>
        <span>⚫ Columbarium Queue</span>
    </a>
    <?php endif; ?>
    <div class="mon-policy-note">
        <i class="bi bi-info-circle me-1"></i>No penalty · No interest · LGU policy
    </div>
</div>

<!-- ═══════════════════════════════════════
     STAT CARDS (4-column)
═══════════════════════════════════════ -->
<div class="stat-grid">

    <a href="records.php" class="stat-card">
        <div class="stat-icon si-blue"><i class="bi bi-table"></i></div>
        <div class="stat-body">
            <div class="stat-label">Active Records</div>
            <div class="stat-value"><?= number_format($totalActive) ?></div>
            <div class="stat-sub">
                <span class="stat-badge sb-green">+<?= $newRecordsThisMonth ?> this month</span>
                <?php if ($totalArchived > 0): ?><span class="stat-badge sb-gray"><?= $totalArchived ?> archived</span><?php endif; ?>
            </div>
        </div>
    </a>

    <a href="payments_history.php" class="stat-card">
        <div class="stat-icon si-green"><i class="bi bi-cash-coin"></i></div>
        <div class="stat-body">
            <div class="stat-label">Total Revenue</div>
            <div class="stat-value" style="font-size:1.2rem;">₱<?= number_format($totalRevenue, 0) ?></div>
            <div class="stat-sub">
                <span class="stat-badge <?= $revenueGrowth >= 0 ? 'sb-green' : 'sb-red' ?>">
                    <?= $revenueGrowth >= 0 ? '▲' : '▼' ?> <?= abs($revenueGrowth) ?>% vs last month
                </span>
            </div>
            <div class="prog-bar-wrap"><div class="prog-bar-fill pb-green" style="width:<?= min(100,round(($thisMonthRevenue/max(1,$lastMonthRevenue))*100)) ?>%;"></div></div>
        </div>
    </a>

    <div class="stat-card">
        <div class="stat-icon si-teal"><i class="bi bi-calendar-check"></i></div>
        <div class="stat-body">
            <div class="stat-label">This Month</div>
            <div class="stat-value" style="font-size:1.2rem;">₱<?= number_format($thisMonthRevenue, 0) ?></div>
            <div class="stat-sub">
                <span class="stat-badge sb-blue"><?= $todayPayments ?> today</span>
                <span>₱<?= number_format($todayRevenue, 0) ?> today</span>
            </div>
        </div>
    </div>

    <div class="stat-card">
        <div class="stat-icon si-amber"><i class="bi bi-exclamation-circle"></i></div>
        <div class="stat-body">
            <div class="stat-label">Outstanding</div>
            <div class="stat-value" style="font-size:1.2rem;color:#d97706;">₱<?= number_format($totalOutstanding, 0) ?></div>
            <div class="stat-sub">
                <span class="stat-badge sb-amber"><?= $collPct ?>% collected</span>
            </div>
            <div class="prog-bar-wrap">
                <div class="prog-bar-fill <?= $collPct >= 80 ? 'pb-green' : ($collPct >= 50 ? 'pb-amber' : 'pb-red') ?>" style="width:<?= $collPct ?>%;"></div>
            </div>
        </div>
    </div>

    <a href="records.php?status=Delinquent_Pending" class="stat-card" style="<?= $monCounts['delinquent_pending'] > 0 ? 'border-color:#ddd6fe;background:#fbfaff;' : '' ?>">
        <div class="stat-icon si-red"><i class="bi bi-eye"></i></div>
        <div class="stat-body">
            <div class="stat-label">Pending Review</div>
            <div class="stat-value" style="<?= $monCounts['delinquent_pending'] > 0 ? 'color:#7c3aed;' : '' ?>"><?= number_format($monCounts['delinquent_pending']) ?></div>
            <div class="stat-sub">
                <span class="stat-badge <?= $monCounts['delinquent_pending'] > 0 ? 'sb-red' : 'sb-green' ?>">
                    <?= $monCounts['delinquent_pending'] > 0 ? 'Pending review' : 'All good' ?>
                </span>
                <?php if ($delinquentCount > 0): ?><span class="stat-badge sb-gray"><?= $delinquentCount ?> in columbarium queue</span><?php endif; ?>
            </div>
        </div>
    </a>

    <a href="verify_payments.php" class="stat-card" style="<?= $pendingPayments > 0 ? 'border-color:#fde68a;background:#fffdf0;' : '' ?>">
        <div class="stat-icon si-purple"><i class="bi bi-hourglass-split"></i></div>
        <div class="stat-body">
            <div class="stat-label">Pending Payments</div>
            <div class="stat-value" style="<?= $pendingPayments > 0 ? 'color:#d97706;' : '' ?>"><?= number_format($pendingPayments) ?></div>
            <div class="stat-sub">
                <span class="stat-badge <?= $pendingPayments > 0 ? 'sb-amber' : 'sb-green' ?>">
                    <?= $pendingPayments > 0 ? 'Awaiting verification' : 'All verified' ?>
                </span>
            </div>
        </div>
    </a>

    <a href="records.php?status=Overdue" class="stat-card" style="<?= $monCounts['overdue'] > 0 ? 'border-color:#fdba74;background:#fff7ed;' : '' ?>">
        <div class="stat-icon si-rose"><i class="bi bi-alarm"></i></div>
        <div class="stat-body">
            <div class="stat-label">Overdue (Yr 3 Unpaid)</div>
            <div class="stat-value" style="<?= $monCounts['overdue'] > 0 ? 'color:#ea580c;' : '' ?>"><?= number_format($monCounts['overdue']) ?></div>
            <div class="stat-sub">
                <span class="stat-badge <?= $monCounts['overdue'] > 0 ? 'sb-red' : 'sb-green' ?>">Final reminder stage</span>
                <?php if ($monCounts['warning'] > 0): ?><span class="stat-badge sb-amber"><?= $monCounts['warning'] ?> warning</span><?php endif; ?>
            </div>
        </div>
    </a>

    <a href="records.php" class="stat-card">
        <div class="stat-icon si-indigo"><i class="bi bi-archive"></i></div>
        <div class="stat-body">
            <div class="stat-label">Total Records</div>
            <div class="stat-value"><?= number_format($totalRecords) ?></div>
            <div class="stat-sub">
                <span class="stat-badge sb-gray"><?= $totalArchived ?> archived</span>
                <span class="stat-badge <?= $delinquentCount > 0 ? 'sb-red' : 'sb-gray' ?>"><?= $delinquentCount ?> delinquent</span>
            </div>
        </div>
    </a>

</div><!-- /stat-grid -->

<!-- ═══════════════════════════════════════
     YEARLY COLLECTION CHART
═══════════════════════════════════════ -->
<div class="yearly-banner">
    <div class="yearly-banner-header">
        <div>
            <h6 class="yearly-banner-title"><i class="bi bi-bar-chart-steps"></i> Total Collection — Per Year</h6>
            <p class="yearly-banner-subtitle">Confirmed payments · Last 5 years</p>
        </div>
        <div style="display:flex;align-items:center;gap:1rem;flex-wrap:wrap;">
            <?php if ($bestYear > 0 && $bestTotal > 0): ?>
            <span class="yearly-best-badge"><i class="bi bi-trophy-fill"></i> Best: <?= $bestYear ?> · ₱<?= number_format($bestTotal, 0) ?></span>
            <?php endif; ?>
            <div class="yearly-kpis">
                <div class="yearly-kpi">
                    <div class="yearly-kpi-val">₱<?= number_format($currentYearTotal/1000, 1) ?>K</div>
                    <div class="yearly-kpi-lbl"><?= date('Y') ?></div>
                </div>
                <div class="yearly-kpi">
                    <div class="yearly-kpi-val">₱<?= number_format($prevYearTotal/1000, 1) ?>K</div>
                    <div class="yearly-kpi-lbl"><?= date('Y') - 1 ?></div>
                </div>
                <div class="yearly-kpi">
                    <div class="yearly-kpi-val" style="color:<?= $yoyGrowth >= 0 ? '#6ee7b7' : '#fca5a5' ?>;">
                        <?= $yoyGrowth >= 0 ? '+' : '' ?><?= $yoyGrowth ?>%
                    </div>
                    <div class="yearly-kpi-lbl">YoY Growth</div>
                </div>
            </div>
        </div>
    </div>
    <div class="yearly-chart-wrap">
        <canvas id="yearlyCollectionChart"></canvas>
    </div>
</div>

<!-- ═══════════════════════════════════════
     ROW 1: MONTHLY REVENUE + STATUS DONUT
═══════════════════════════════════════ -->
<div class="db-grid-3-1">
    <div class="db-card">
        <div class="db-card-header">
            <h6 class="db-card-title"><i class="bi bi-bar-chart-fill" style="color:#2563eb;"></i> Monthly Revenue (Last 12 Months)</h6>
            <a href="payments_history.php" class="db-card-link">View All →</a>
        </div>
        <div class="db-card-body">
            <div style="position:relative;height:230px;"><canvas id="monthlyRevenueChart"></canvas></div>
        </div>
        <div class="kpi-row">
            <div class="kpi-item">
                <div class="kpi-value">₱<?= number_format($thisMonthRevenue/1000,1) ?>K</div>
                <div class="kpi-label">This Month</div>
            </div>
            <div class="kpi-item">
                <div class="kpi-value">₱<?= number_format($lastMonthRevenue/1000,1) ?>K</div>
                <div class="kpi-label">Last Month</div>
            </div>
            <div class="kpi-item">
                <div class="kpi-value" style="color:<?= $revenueGrowth >= 0 ? '#059669' : '#dc2626' ?>;">
                    <?= $revenueGrowth >= 0 ? '+' : '' ?><?= $revenueGrowth ?>%
                </div>
                <div class="kpi-label">Growth</div>
            </div>
        </div>
    </div>

    <div class="db-card">
        <div class="db-card-header">
            <h6 class="db-card-title"><i class="bi bi-pie-chart-fill" style="color:#7c3aed;"></i> Status Breakdown</h6>
        </div>
        <div class="db-card-body">
            <div style="position:relative;height:175px;"><canvas id="statusDonutChart"></canvas>
                <div class="donut-center"><div class="dv"><?= number_format($totalActive) ?></div><div class="dl">Active</div></div>
            </div>
        </div>
        <div style="padding:.5rem 1.1rem 1rem;">
            <?php
            $donutRows = [
                ['🟢 Active',        $monCounts['active'], '#10b981'],
                ['🟡 Notification',  $monCounts['notification'], '#eab308'],
                ['🟠 Warning',       $monCounts['warning'], '#f97316'],
                ['🔴 Overdue',       $monCounts['overdue'], '#dc2626'],
                ['🟣 Pending Review', $monCounts['delinquent_pending'], '#7c3aed'],
            ];
            foreach ($donutRows as [$lbl, $cnt, $clr]):
            ?>
            <div style="display:flex;justify-content:space-between;align-items:center;font-size:.71rem;margin-bottom:.3rem;">
                <span><span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:<?= $clr ?>;margin-right:5px;"></span><?= $lbl ?></span>
                <strong><?= number_format($cnt) ?></strong>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════
     ROW 2: RECORDS TREND + REV BY TYPE + GRAVE TYPE
═══════════════════════════════════════ -->
<div class="db-grid-3">
    <div class="db-card">
        <div class="db-card-header">
            <h6 class="db-card-title"><i class="bi bi-graph-up" style="color:#059669;"></i> Records Added / Month</h6>
            <a href="records.php" class="db-card-link">All →</a>
        </div>
        <div class="db-card-body"><div style="height:170px;"><canvas id="recordsTrendChart"></canvas></div></div>
        <div class="summary-row">
            <div class="sr-item"><i class="bi bi-plus-circle-fill" style="color:#059669;"></i> <strong>+<?= $newRecordsThisMonth ?></strong> this month</div>
            <div class="sr-item"><i class="bi bi-archive" style="color:#94a3b8;"></i> <strong><?= $totalRecords ?></strong> total</div>
        </div>
    </div>

    <div class="db-card">
        <div class="db-card-header">
            <h6 class="db-card-title"><i class="bi bi-pie-chart" style="color:#d97706;"></i> Revenue by Type</h6>
        </div>
        <div class="db-card-body">
            <div style="position:relative;height:170px;"><canvas id="revenueTypeChart"></canvas></div>
        </div>
        <div style="padding:.45rem 1.1rem 1rem;">
            <?php foreach ($revenueByType as $rt): ?>
            <div style="display:flex;justify-content:space-between;font-size:.71rem;margin-bottom:.28rem;">
                <span><?= match($rt['particulars']) { 'New Niche'=>'🏛', 'Maintenance Fee'=>'🔧', 'Exhume'=>'⚰', default=>'💰' } ?> <?= htmlspecialchars($rt['particulars'] ?? 'Other') ?></span>
                <strong>₱<?= number_format(floatval($rt['total']), 0) ?></strong>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="db-card">
        <div class="db-card-header">
            <h6 class="db-card-title"><i class="bi bi-bar-chart" style="color:#0d9488;"></i> Grave Type</h6>
        </div>
        <div class="db-card-body"><div style="height:170px;"><canvas id="graveTypeChart"></canvas></div></div>
        <div style="padding:.45rem 1.1rem 1rem;">
            <?php foreach ($graveTypes as $gt): ?>
            <div style="display:flex;justify-content:space-between;align-items:center;font-size:.71rem;margin-bottom:.28rem;">
                <span><?= htmlspecialchars($gt['grave_type']) ?></span>
                <div style="display:flex;align-items:center;gap:.45rem;">
                    <div class="prog-bar-wrap" style="width:70px;margin-top:0;"><div class="prog-bar-fill pb-blue" style="width:<?= $totalActive > 0 ? round(($gt['cnt']/$totalActive)*100) : 0 ?>%;"></div></div>
                    <strong style="font-family:'JetBrains Mono',monospace;"><?= number_format($gt['cnt']) ?></strong>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════
     ROW 3: COLLECTION PROGRESS + PAYMENT TYPE TREND
═══════════════════════════════════════ -->
<div class="db-grid-2">
    <div class="db-card">
        <div class="db-card-header">
            <h6 class="db-card-title"><i class="bi bi-currency-dollar" style="color:#059669;"></i> Collection Progress</h6>
            <a href="payments_history.php" class="db-card-link">Details →</a>
        </div>
        <div class="db-card-body"><div style="height:190px;"><canvas id="collectionChart"></canvas></div></div>
        <div style="padding:.65rem 1.1rem 1rem;display:flex;flex-direction:column;gap:.6rem;">
            <?php
            $progRows = [
                ['🏛 New Niche',    $nicheBalPct,   $nicheTotalPaid,   $nicheTotalDue,   '#2563eb', 'pb-blue'],
                ['🔧 Maintenance',  $maintBalPct,   $maintTotalPaid,   $maintTotalDue,   '#d97706', 'pb-amber'],
                ['⚰ Exhume',        $exhumeBalPct,  $exhumeTotalPaid,  $exhumeTotalDue,  '#7c3aed', 'pb-blue'],
            ];
            foreach ($progRows as [$lbl, $pct, $paid, $due, $clr, $pbCls]):
            ?>
            <div>
                <div style="display:flex;justify-content:space-between;font-size:.71rem;margin-bottom:3px;">
                    <span><?= $lbl ?></span>
                    <span><strong style="color:<?= $clr ?>;"><?= $pct ?>%</strong> · ₱<?= number_format($paid,0) ?> / ₱<?= number_format($due,0) ?></span>
                </div>
                <div class="prog-bar-wrap"><div class="prog-bar-fill <?= $pbCls ?>" style="<?= $lbl==='⚰ Exhume'?'background:linear-gradient(90deg,#c084fc,#7c3aed);':'' ?>width:<?= $pct ?>%;"></div></div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="db-card">
        <div class="db-card-header">
            <h6 class="db-card-title"><i class="bi bi-graph-up-arrow" style="color:#4f46e5;"></i> Payment Type Trend (12 Months)</h6>
        </div>
        <div class="db-card-body"><div style="height:280px;"><canvas id="paymentTypeTrendChart"></canvas></div></div>
    </div>
</div>

<!-- ═══════════════════════════════════════
     ROW 4: RECENT PAYMENTS + UPCOMING THRESHOLDS
═══════════════════════════════════════ -->
<div class="db-grid-2">
    <div class="db-card">
        <div class="db-card-header">
            <h6 class="db-card-title"><i class="bi bi-receipt" style="color:#059669;"></i> Recent Confirmed Payments</h6>
            <a href="all_payments.php" class="db-card-link">All Transactions →</a>
        </div>
        <div class="table-scroll">
            <table class="db-mini-table">
                <thead>
                    <tr><th>Record</th><th>Payer</th><th>Type</th><th>Amount</th><th>Date</th></tr>
                </thead>
                <tbody>
                <?php if (!empty($recentPayments)): ?>
                    <?php foreach ($recentPayments as $rp): ?>
                    <tr>
                        <td>
                            <span class="rec-code"><?= htmlspecialchars($rp['record_code']) ?></span>
                            <br><small style="font-size:.62rem;color:#94a3b8;"><?= htmlspecialchars(mb_strimwidth($rp['deceased_name'], 0, 18, '…')) ?></small>
                        </td>
                        <td style="font-size:.72rem;max-width:100px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">
                            <?= htmlspecialchars($rp['payer_name'] ?? '—') ?>
                            <?php if (!empty($rp['or_number'])): ?><br><span class="or-code"><?= htmlspecialchars($rp['or_number']) ?></span><?php endif; ?>
                        </td>
                        <td><?php
                            $p = $rp['particulars'] ?? '';
                            echo '<span class="pt ' . match($p) { 'New Niche'=>'pt-niche','Maintenance Fee'=>'pt-maint','Exhume'=>'pt-exhume',default=>'pt-niche' } . '">';
                            echo match($p) { 'New Niche'=>'🏛','Maintenance Fee'=>'🔧','Exhume'=>'⚰',default=>'💰' };
                            echo ' ' . htmlspecialchars($p) . '</span>';
                        ?></td>
                        <td style="font-family:'JetBrains Mono',monospace;font-size:.74rem;font-weight:700;color:#059669;">₱<?= number_format(floatval($rp['amount']), 2) ?></td>
                        <td style="font-size:.7rem;color:#64748b;white-space:nowrap;"><?= !empty($rp['date_paid']) ? date('M j, Y', strtotime($rp['date_paid'])) : '—' ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="5"><div class="db-empty"><i class="bi bi-receipt"></i>No confirmed payments yet.</div></td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if (!empty($recentPayments)): ?>
        <div class="summary-row">
            <div class="sr-item"><i class="bi bi-check-circle-fill" style="color:#059669;"></i> <strong><?= $todayPayments ?></strong> today</div>
            <div class="sr-item"><i class="bi bi-cash" style="color:#059669;"></i> <strong>₱<?= number_format($todayRevenue, 0) ?></strong> today</div>
        </div>
        <?php endif; ?>
    </div>

    <div class="db-card">
        <div class="db-card-header">
            <h6 class="db-card-title"><i class="bi bi-calendar-x" style="color:#dc2626;"></i> Upcoming Thresholds (≤<?= $dueSoonDays ?> days)</h6>
            <a href="records.php?status=Notification" class="db-card-link">View All →</a>
        </div>
        <div class="table-scroll">
            <table class="db-mini-table">
                <thead>
                    <tr><th>Record</th><th>Deceased</th><th>Plan</th><th>Days</th><th>Threshold</th></tr>
                </thead>
                <tbody>
                <?php if (!empty($upcomingThresholds)): ?>
                    <?php foreach ($upcomingThresholds as $ut): ?>
                    <tr>
                        <td><span class="rec-code"><?= htmlspecialchars($ut['record_code']) ?></span></td>
                        <td style="font-size:.73rem;font-weight:600;max-width:110px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= htmlspecialchars($ut['deceased_name']) ?></td>
                        <td><span class="s-pill <?= $ut['payment_mode']==='annual_3yr'?'sp-active':'sp-paid' ?>"><?= $ut['payment_mode']==='annual_3yr'?'Annual 3yr':'Niche 5yr' ?></span></td>
                        <td><?php $d = $ut['days']; ?><span class="cc <?= $d<=15?'cc-red':($d<=30?'cc-orange':'cc-amber') ?>"><?= $d ?>d</span></td>
                        <td style="font-size:.7rem;color:#64748b;white-space:nowrap;"><?= $ut['threshold_date'] ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="5"><div class="db-empty"><i class="bi bi-calendar-check"></i>No upcoming thresholds in <?= $dueSoonDays ?> days.</div></td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if (!empty($upcomingThresholds)): ?>
        <div class="summary-row">
            <div class="sr-item"><i class="bi bi-exclamation-circle" style="color:#dc2626;"></i> <strong><?= count(array_filter($upcomingThresholds, fn($t) => $t['days'] <= 15)) ?></strong> critical (≤15d)</div>
            <div class="sr-item"><i class="bi bi-clock" style="color:#d97706;"></i> <strong><?= count($upcomingThresholds) ?></strong> upcoming</div>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- ═══════════════════════════════════════
     ROW 5: DELINQUENT (READY TO FLAG) + PENDING PAYMENTS
═══════════════════════════════════════ -->
<div class="db-grid-2">
    <div class="db-card" style="<?= $monCounts['delinquent_pending'] > 0 ? 'border-color:#ddd6fe;' : '' ?>">
        <div class="db-card-header" style="<?= $monCounts['delinquent_pending'] > 0 ? 'background:#1a0a2e;' : '' ?>">
            <h6 class="db-card-title" style="<?= $monCounts['delinquent_pending'] > 0 ? 'color:#e9d5ff;' : '' ?>">
                <i class="bi bi-eye-fill" style="color:#7c3aed;"></i>
                Delinquent — Pending Review
                <?php if ($monCounts['delinquent_pending'] > 0): ?>
                <span style="background:#7c3aed;color:#fff;font-size:.6rem;padding:1px 7px;border-radius:20px;font-weight:700;"><?= $monCounts['delinquent_pending'] ?></span>
                <?php endif; ?>
            </h6>
            <a href="records.php?status=Delinquent_Pending" class="db-card-link" style="<?= $monCounts['delinquent_pending'] > 0 ? 'color:#e9d5ff;' : '' ?>">View All →</a>
        </div>
        <?php if (!empty($pulloutDetails)): ?>
        <div class="table-scroll">
            <table class="db-mini-table">
                <thead><tr><th>Record</th><th>Deceased</th><th>Anchor Date</th><th>Plan</th><th>Action</th></tr></thead>
                <tbody>
                <?php foreach ($pulloutDetails as $pd):
                    $isAnnual  = ($pd['payment_mode'] ?? 'niche_5yr') === 'annual_3yr';
                    $anchorVal = $isAnnual ? ($pd['annual_due_date'] ?? null) : ($pd['burial_date'] ?? null);
                ?>
                <tr class="pullout-row-dark">
                    <td><span class="rec-code"><?= htmlspecialchars($pd['record_code']) ?></span></td>
                    <td style="color:#fecaca;font-weight:600;font-size:.73rem;max-width:120px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= htmlspecialchars($pd['deceased_name']) ?></td>
                    <td style="font-size:.7rem;color:#fca5a5;white-space:nowrap;"><?= !empty($anchorVal) ? date('M j, Y', strtotime($anchorVal)) : '—' ?></td>
                    <td><span style="background:#3b0000;color:#fca5a5;font-size:.6rem;font-weight:700;padding:2px 7px;border-radius:20px;border:1px solid #7f1d1d;"><?= $isAnnual ? 'Annual 3yr' : 'Niche 5yr' ?></span></td>
                    <td><a href="records.php?search=<?= urlencode($pd['record_code']) ?>" style="font-size:.67rem;color:#fca5a5;font-weight:700;text-decoration:underline;">Review →</a></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <div class="db-empty">
            <i class="bi bi-check-circle-fill" style="color:#059669;opacity:1;font-size:1.6rem;"></i>
            No records pending delinquent review.<br>
            <small style="color:#64748b;">All records are within LGU policy thresholds.</small>
        </div>
        <?php endif; ?>
        <div class="summary-row" style="<?= $monCounts['delinquent_pending'] > 0 ? 'background:#1a0a2e;border-color:#4c1d95;color:#e9d5ff;' : '' ?>">
            <div class="sr-item"><i class="bi bi-info-circle"></i> Rule 1: 5yr from burial (zero payment) · Rule 2: 3yr annual unpaid</div>
            <div class="sr-item" style="margin-left:auto;"><i class="bi bi-shield-lock"></i> Flagging Delinquent is Admin-only — staff may review &amp; send reminders</div>
        </div>
    </div>

    <div class="db-card" style="<?= $pendingPayments > 0 ? 'border-color:#fde68a;' : '' ?>">
        <div class="db-card-header">
            <h6 class="db-card-title">
                <i class="bi bi-shield-check" style="color:#d97706;"></i>
                Pending Payment Verification
                <?php if ($pendingPayments > 0): ?>
                <span style="background:#d97706;color:#fff;font-size:.6rem;padding:1px 7px;border-radius:20px;font-weight:700;"><?= $pendingPayments ?></span>
                <?php endif; ?>
            </h6>
            <a href="verify_payments.php" class="db-card-link">Verify All →</a>
        </div>
        <?php if (!empty($pendingList)): ?>
        <div class="table-scroll">
            <table class="db-mini-table">
                <thead><tr><th>Record</th><th>Payer</th><th>Type</th><th>Amount</th><th>Date</th></tr></thead>
                <tbody>
                <?php foreach ($pendingList as $pl): ?>
                <tr>
                    <td>
                        <span class="rec-code"><?= htmlspecialchars($pl['record_code']) ?></span>
                        <br><small style="font-size:.62rem;color:#94a3b8;"><?= htmlspecialchars(mb_strimwidth($pl['deceased_name'], 0, 18, '…')) ?></small>
                    </td>
                    <td style="font-size:.72rem;max-width:95px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= htmlspecialchars($pl['payer_name'] ?? '—') ?></td>
                    <td><?php $p2 = $pl['particulars'] ?? ''; echo '<span class="pt ' . match($p2) { 'New Niche'=>'pt-niche','Maintenance Fee'=>'pt-maint','Exhume'=>'pt-exhume',default=>'pt-niche' } . '">' . match($p2) { 'New Niche'=>'🏛','Maintenance Fee'=>'🔧','Exhume'=>'⚰',default=>'💰' } . ' ' . htmlspecialchars($p2) . '</span>'; ?></td>
                    <td style="font-family:'JetBrains Mono',monospace;font-size:.74rem;font-weight:700;color:#d97706;">₱<?= number_format(floatval($pl['amount']), 2) ?></td>
                    <td style="font-size:.7rem;color:#64748b;white-space:nowrap;"><?= !empty($pl['created_at']) ? date('M j', strtotime($pl['created_at'])) : '—' ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="summary-row">
            <div class="sr-item"><i class="bi bi-hourglass-split" style="color:#d97706;"></i> <strong><?= $pendingPayments ?></strong> awaiting verification</div>
            <a href="verify_payments.php" style="font-size:.7rem;color:#d97706;font-weight:700;text-decoration:none;margin-left:auto;">Verify Now →</a>
        </div>
        <?php else: ?>
        <div class="db-empty">
            <i class="bi bi-check2-all" style="color:#059669;opacity:1;font-size:1.6rem;"></i>
            No pending payments.<br>
            <small style="color:#64748b;">All payments have been verified.</small>
        </div>
        <?php endif; ?>
    </div>
</div>


<!-- ═══════════════════════════════════════
     CHARTS + SEARCH JS
═══════════════════════════════════════ -->
<script>
const CHART_MONTHS  = <?= json_encode($chartMonths) ?>;
const CHART_REVENUE = <?= json_encode($chartRevenueValues) ?>;
const CHART_RECORDS = <?= json_encode($chartRecordValues) ?>;
const YEARLY_LABELS = <?= json_encode($yearlyLabels) ?>;
const YEARLY_VALUES = <?= json_encode($yearlyCollectionValues) ?>;
const MON_ACTIVE    = <?= (int)$monCounts['active'] ?>;
const MON_NOTIF     = <?= (int)$monCounts['notification'] ?>;
const MON_WARN      = <?= (int)$monCounts['warning'] ?>;
const MON_OVERDUE   = <?= (int)$monCounts['overdue'] ?>;
const MON_DELINQ    = <?= (int)$monCounts['delinquent_pending'] ?>;
const REV_TYPES     = <?= json_encode(array_column($revenueByType, 'particulars')) ?>;
const REV_TOTALS    = <?= json_encode(array_map(fn($r) => floatval($r['total']), $revenueByType)) ?>;
const GRAVE_LABELS  = <?= json_encode(array_column($graveTypes, 'grave_type')) ?>;
const GRAVE_COUNTS  = <?= json_encode(array_column($graveTypes, 'cnt')) ?>;
const PT_NICHE      = <?= json_encode($paymentTypeTrend['New Niche']       ?? []) ?>;
const PT_MAINT      = <?= json_encode($paymentTypeTrend['Maintenance Fee'] ?? []) ?>;
const PT_EXHUME     = <?= json_encode($paymentTypeTrend['Exhume']          ?? []) ?>;
const COLL_NICHE_PAID = <?= $nicheTotalPaid ?>;
const COLL_NICHE_BAL  = <?= max(0, $nicheTotalDue - $nicheTotalPaid) ?>;
const COLL_MAINT_PAID = <?= $maintTotalPaid ?>;
const COLL_MAINT_BAL  = <?= max(0, $maintTotalDue - $maintTotalPaid) ?>;

Chart.defaults.font.family = "'Sora', sans-serif";
Chart.defaults.font.size   = 11;
Chart.defaults.color       = '#64748b';
const gridColor = 'rgba(226,232,240,.7)';

// 0. Yearly Collection
const yearlyMaxVal = Math.max(...YEARLY_VALUES, 1);
new Chart(document.getElementById('yearlyCollectionChart'), {
    type: 'bar',
    data: {
        labels: YEARLY_LABELS,
        datasets: [{
            label: 'Total Collection (₱)',
            data: YEARLY_VALUES,
            backgroundColor: YEARLY_VALUES.map((v,i) =>
                v === yearlyMaxVal && yearlyMaxVal > 0 ? 'rgba(16,185,129,.85)' :
                i === YEARLY_VALUES.length-1 ? 'rgba(99,102,241,.85)' : 'rgba(255,255,255,.18)'),
            borderColor: YEARLY_VALUES.map((v,i) =>
                v === yearlyMaxVal && yearlyMaxVal > 0 ? '#10b981' :
                i === YEARLY_VALUES.length-1 ? '#6366f1' : 'rgba(255,255,255,.4)'),
            borderWidth: 2, borderRadius: 8, borderSkipped: false,
        }]
    },
    options: {
        responsive: true, maintainAspectRatio: false,
        plugins: {
            legend: { display: false },
            tooltip: { backgroundColor:'rgba(13,27,42,.92)', titleColor:'#e2e8f0', bodyColor:'#94a3b8', cornerRadius:10, padding:12,
                callbacks: { label: ctx => '  ₱' + ctx.parsed.y.toLocaleString('en-PH',{minimumFractionDigits:0}) } }
        },
        scales: {
            x: { grid:{display:false}, ticks:{color:'rgba(255,255,255,.55)',font:{size:12,weight:'700'}}, border:{color:'transparent'} },
            y: { grid:{color:'rgba(255,255,255,.07)'}, ticks:{color:'rgba(255,255,255,.4)',font:{size:10},
                callback: v => '₱'+(v>=1000000?(v/1000000).toFixed(1)+'M':v>=1000?(v/1000).toFixed(0)+'K':v)}, border:{color:'transparent'} }
        },
        animation: { duration:900, easing:'easeOutQuart' }
    }
});

// 1. Monthly Revenue
new Chart(document.getElementById('monthlyRevenueChart'), {
    type: 'bar',
    data: { labels: CHART_MONTHS, datasets: [{
        label: 'Revenue (₱)', data: CHART_REVENUE,
        backgroundColor: CHART_REVENUE.map((_,i)=>i===CHART_REVENUE.length-1?'#2563eb':'rgba(37,99,235,.35)'),
        borderColor: CHART_REVENUE.map((_,i)=>i===CHART_REVENUE.length-1?'#1d4ed8':'rgba(37,99,235,.6)'),
        borderWidth: 1.5, borderRadius: 5, borderSkipped: false,
    }]},
    options: { responsive:true, maintainAspectRatio:false,
        plugins:{ legend:{display:false}, tooltip:{callbacks:{label:ctx=>' ₱'+ctx.parsed.y.toLocaleString('en-PH',{minimumFractionDigits:0})}}},
        scales:{ x:{grid:{display:false},ticks:{maxRotation:45,font:{size:9}}}, y:{grid:{color:gridColor},ticks:{callback:v=>'₱'+(v>=1000?(v/1000).toFixed(0)+'K':v)}} } }
});

// 2. Status Donut
new Chart(document.getElementById('statusDonutChart'), {
    type: 'doughnut',
    data: { labels:['🟢 Active','🟡 Notification','🟠 Warning','🔴 Overdue','🟣 Pending Review'],
        datasets:[{data:[MON_ACTIVE,MON_NOTIF,MON_WARN,MON_OVERDUE,MON_DELINQ],
            backgroundColor:['#10b981','#eab308','#f97316','#dc2626','#7c3aed'],borderColor:'#fff',borderWidth:2}]},
    options: { responsive:true, maintainAspectRatio:false, cutout:'68%',
        plugins:{ legend:{display:false}, tooltip:{callbacks:{label:ctx=>' '+ctx.label+': '+ctx.parsed}} } }
});

// 3. Records Trend
new Chart(document.getElementById('recordsTrendChart'), {
    type: 'line',
    data: { labels:CHART_MONTHS, datasets:[{
        label:'Records Added', data:CHART_RECORDS, fill:true,
        backgroundColor:'rgba(5,150,105,.1)', borderColor:'#059669', borderWidth:2,
        pointBackgroundColor:'#059669', pointRadius:3, tension:.35,
    }]},
    options: { responsive:true, maintainAspectRatio:false,
        plugins:{legend:{display:false}},
        scales:{ x:{grid:{display:false},ticks:{maxRotation:45,font:{size:9}}}, y:{grid:{color:gridColor},ticks:{precision:0}} } }
});

// 4. Revenue by Type Donut
const typeColors = {'New Niche':'#2563eb','Maintenance Fee':'#d97706','Exhume':'#7c3aed'};
new Chart(document.getElementById('revenueTypeChart'), {
    type: 'doughnut',
    data: { labels:REV_TYPES, datasets:[{data:REV_TOTALS,
        backgroundColor:REV_TYPES.map(t=>typeColors[t]||'#94a3b8'),borderColor:'#fff',borderWidth:2}]},
    options: { responsive:true, maintainAspectRatio:false, cutout:'55%',
        plugins:{ legend:{display:false}, tooltip:{callbacks:{label:ctx=>' ₱'+ctx.parsed.toLocaleString('en-PH',{minimumFractionDigits:0})}} } }
});

// 5. Grave Type Bar
new Chart(document.getElementById('graveTypeChart'), {
    type: 'bar',
    data: { labels:GRAVE_LABELS, datasets:[{
        label:'Records', data:GRAVE_COUNTS,
        backgroundColor:['rgba(13,148,136,.4)','rgba(37,99,235,.4)','rgba(124,58,237,.4)'],
        borderColor:['#0d9488','#2563eb','#7c3aed'], borderWidth:2, borderRadius:6,
    }]},
    options: { responsive:true, maintainAspectRatio:false,
        plugins:{legend:{display:false}},
        scales:{ x:{grid:{display:false}}, y:{grid:{color:gridColor},ticks:{precision:0}} } }
});

// 6. Collection Donut
new Chart(document.getElementById('collectionChart'), {
    type: 'doughnut',
    data: { labels:['🏛 Niche Paid','🏛 Niche Balance','🔧 Maint Paid','🔧 Maint Balance'],
        datasets:[{data:[COLL_NICHE_PAID,COLL_NICHE_BAL,COLL_MAINT_PAID,COLL_MAINT_BAL],
            backgroundColor:['#2563eb','rgba(37,99,235,.2)','#d97706','rgba(217,119,6,.2)'],
            borderColor:'#fff', borderWidth:2}]},
    options: { responsive:true, maintainAspectRatio:false, cutout:'55%',
        plugins:{ legend:{position:'bottom',labels:{boxWidth:10,font:{size:10}}},
            tooltip:{callbacks:{label:ctx=>' ₱'+ctx.parsed.toLocaleString('en-PH',{minimumFractionDigits:0})}} } }
});

// 7. Payment Type Trend
new Chart(document.getElementById('paymentTypeTrendChart'), {
    type: 'line',
    data: { labels:CHART_MONTHS, datasets:[
        {label:'🏛 New Niche',   data:PT_NICHE,  borderColor:'#2563eb',backgroundColor:'rgba(37,99,235,.08)',  borderWidth:2,tension:.3,fill:true,pointRadius:3,pointBackgroundColor:'#2563eb'},
        {label:'🔧 Maintenance', data:PT_MAINT,  borderColor:'#d97706',backgroundColor:'rgba(217,119,6,.06)', borderWidth:2,tension:.3,fill:true,pointRadius:3,pointBackgroundColor:'#d97706'},
        {label:'⚰ Exhume',       data:PT_EXHUME, borderColor:'#7c3aed',backgroundColor:'rgba(124,58,237,.05)',borderWidth:2,tension:.3,fill:true,pointRadius:3,pointBackgroundColor:'#7c3aed'},
    ]},
    options: { responsive:true, maintainAspectRatio:false,
        plugins:{ legend:{position:'top',labels:{boxWidth:12,font:{size:10}}},
            tooltip:{callbacks:{label:ctx=>' '+ctx.dataset.label+': ₱'+ctx.parsed.y.toLocaleString('en-PH',{minimumFractionDigits:0})}} },
        scales:{ x:{grid:{display:false},ticks:{maxRotation:45,font:{size:9}}},
            y:{grid:{color:gridColor},ticks:{callback:v=>'₱'+(v>=1000?(v/1000).toFixed(0)+'K':v)}} } }
});

// ══ GLOBAL SEARCH ════════════════════════════════
(function(){
    const input   = document.getElementById('dbGlobalSearch');
    const results = document.getElementById('dbSearchResults');
    const loading = document.getElementById('searchLoading');
    let debounce;

    function fmtDate(v) {
        if (!v) return '';
        try { return new Date((v.includes('T')?v:v+'T00:00:00')).toLocaleDateString('en-PH',{year:'numeric',month:'short',day:'numeric'}); }
        catch { return v; }
    }
    function statusBadge(s) {
        const map = {
            'ACTIVE':['🟢','#065f46','#d1fae5'], 'PAID':['✅','#1e40af','#dbeafe'],
            'DELINQUENT':['⚫','#fca5a5','#0a0a0a'],
        };
        const c = map[s]||['·','#475569','#f1f5f9'];
        return `<span style="display:inline-flex;align-items:center;gap:3px;font-size:.59rem;font-weight:700;padding:1px 6px;border-radius:9px;background:${c[2]};color:${c[1]};">${c[0]} ${(s||'').replace(/_/g,' ')}</span>`;
    }
    function esc(s){ return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

    function renderResults(data) {
        if (!data||data.length===0) {
            results.innerHTML='<div class="sr-empty"><i class="bi bi-search" style="font-size:1.1rem;display:block;margin-bottom:.35rem;opacity:.3;"></i>No matching records.</div>';
        } else {
            let html=`<div class="sr-header"><i class="bi bi-table me-1"></i>${data.length} Result${data.length!==1?'s':''}</div>`;
            data.forEach(r=>{
                html+=`<a href="records.php?search=${encodeURIComponent(r.record_code)}" class="sr-item">
                    <div class="sr-item-icon"><i class="bi bi-person-fill"></i></div>
                    <div style="flex:1;min-width:0;">
                        <div class="sr-item-name">${esc(r.deceased_name)}</div>
                        <div class="sr-item-meta">${r.burial_date?'Buried: '+fmtDate(r.burial_date):''}${r.payer_name?' · '+esc(r.payer_name):''}</div>
                        <div style="margin-top:3px;">${statusBadge(r.status)}</div>
                    </div>
                    <span class="sr-item-code">${esc(r.record_code)}</span>
                </a>`;
            });
            results.innerHTML=html;
        }
        results.classList.add('show');
    }

    async function doSearch(q) {
        loading.classList.add('show');
        try {
            const res  = await fetch(`dashboard.php?ajax_search=1&q=${encodeURIComponent(q)}`);
            const data = await res.json();
            renderResults(data);
        } catch {
            results.innerHTML='<div class="sr-empty">Search error — please try again.</div>';
            results.classList.add('show');
        } finally { loading.classList.remove('show'); }
    }

    input.addEventListener('input',()=>{
        const q=input.value.trim(); clearTimeout(debounce);
        if(q.length<2){results.classList.remove('show');loading.classList.remove('show');return;}
        debounce=setTimeout(()=>doSearch(q),300);
    });
    input.addEventListener('keydown',e=>{
        if(e.key==='Enter'&&input.value.trim()) window.location.href=`records.php?search=${encodeURIComponent(input.value.trim())}`;
        if(e.key==='Escape'){results.classList.remove('show');input.blur();}
    });
    document.addEventListener('click',e=>{ if(!input.closest('.db-search-wrap').contains(e.target)) results.classList.remove('show'); });
    input.addEventListener('focus',()=>{ if(input.value.trim().length>=2) results.classList.add('show'); });
})();

// Auto-reload every 10 min
setTimeout(()=>location.reload(), 10*60*1000);
</script>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>