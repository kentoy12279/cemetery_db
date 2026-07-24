<?php


require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/constants.php';

requireAdmin();

$pageTitle       = 'Analytics';
$pageDescription = 'Cemetery Management System — Revenue & Compliance Analytics';

global $db;

// ══════════════════════════════════════════════════════════════════════
// LGU POLICY CONSTANTS (identical to dashboard.php / records.php)
// ══════════════════════════════════════════════════════════════════════
if (!defined('LGU_NICHE_5YR_YEARS'))      define('LGU_NICHE_5YR_YEARS', 5);
if (!defined('LGU_ANNUAL_NOTIFY_YEARS'))  define('LGU_ANNUAL_NOTIFY_YEARS', 1);
if (!defined('LGU_ANNUAL_WARNING_YEARS')) define('LGU_ANNUAL_WARNING_YEARS', 2);
if (!defined('LGU_ANNUAL_OVERDUE_YEARS')) define('LGU_ANNUAL_OVERDUE_YEARS', 3);

// Selectable reporting window for the trend charts (defaults to 12 months)
$rangeMonths = isset($_GET['range']) ? max(3, min(36, (int)$_GET['range'])) : 12;

// ══════════════════════════════════════════════════════════════════════
// SHARED MONITORING ENGINE (identical algorithm to dashboard.php)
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
            $anchor    = $rec['burial_date'] ?? null;
            $nicheDue  = floatval($rec['niche_due'] ?? 0);
            $nichePaid = floatval($rec['total_paid'] ?? 0);

            $out['anchor_label'] = 'Burial Date';
            $out['anchor_date']  = $anchor;

            if ($nicheDue > 0 && $nichePaid >= $nicheDue) {
                $out['monitoring_status'] = 'paid';
                return $out;
            }
            if ($nichePaid > 0) {
                $out['monitoring_status'] = 'active';
                return $out;
            }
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
// ADMIN USER INFO
// ══════════════════════════════════════════════════════════════════════
$adminName  = $_SESSION['user_name']  ?? $_SESSION['user_email'] ?? 'Administrator';
$adminFirst = explode(' ', $adminName)[0];

// ══════════════════════════════════════════════════════════════════════
// CORE SCOPE COUNTS (mirrors dashboard.php)
// ══════════════════════════════════════════════════════════════════════
$totalActive = (int)safeScalar($db,
    "SELECT COUNT(*) FROM cemetery_records
     WHERE is_locked = 0 AND is_delinquent = 0 AND UPPER(TRIM(status)) <> 'DELINQUENT'");

$totalArchived = (int)safeScalar($db, "SELECT COUNT(*) FROM cemetery_records WHERE is_locked = 1");

$delinquentCount = (int)safeScalar($db,
    "SELECT COUNT(*) FROM cemetery_records
     WHERE (is_delinquent = 1 OR UPPER(TRIM(status)) = 'DELINQUENT') AND is_locked = 0");

$totalRecords = (int)safeScalar($db, "SELECT COUNT(*) FROM cemetery_records");

$totalRevenue = (float)safeScalar($db,
    "SELECT COALESCE(SUM(amount),0) FROM payments WHERE LOWER(TRIM(status))='confirmed'", [], 0);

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
$collPct = $totalDue > 0 ? round(($totalPaid / $totalDue) * 100) : 0;

// ══════════════════════════════════════════════════════════════════════
// MONITORING STATUS COUNTS — same engine + same scope as dashboard.php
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
// CHART DATA: Monthly Revenue (selectable range, default 12 months)
// ══════════════════════════════════════════════════════════════════════
$monthlyRevenue = safeQuery($db,
    "SELECT DATE_FORMAT(date_paid, '%Y-%m') AS mon, SUM(amount) AS total
     FROM payments
     WHERE LOWER(TRIM(status))='confirmed'
       AND date_paid >= DATE_SUB(CURDATE(), INTERVAL :rng MONTH)
     GROUP BY mon ORDER BY mon ASC", [':rng' => $rangeMonths]);

$chartMonths  = [];
$chartRevenue = [];
for ($i = $rangeMonths - 1; $i >= 0; $i--) {
    $key = date('Y-m', strtotime("-$i months"));
    $chartMonths[]      = date('M Y', strtotime("-$i months"));
    $chartRevenue[$key] = 0;
}
foreach ($monthlyRevenue as $row) {
    if (isset($chartRevenue[$row['mon']])) $chartRevenue[$row['mon']] = floatval($row['total']);
}
$chartRevenueValues = array_values($chartRevenue);

// ══════════════════════════════════════════════════════════════════════
// CHART DATA: Total Collection Per Year (range derived from actual
// records — starts at the earliest confirmed payment year, padded to a
// minimum of 5 years and capped at 15 so the chart stays readable)
// ══════════════════════════════════════════════════════════════════════
$earliestPaymentYear = (int)safeScalar($db,
    "SELECT MIN(YEAR(date_paid)) FROM payments WHERE LOWER(TRIM(status))='confirmed'", [], 0);
$currentYearNow = (int)date('Y');
if ($earliestPaymentYear <= 0) $earliestPaymentYear = $currentYearNow;

$yearSpan = $currentYearNow - $earliestPaymentYear + 1;
if ($yearSpan < 5)  { $earliestPaymentYear = $currentYearNow - 4;  }
if ($yearSpan > 15) { $earliestPaymentYear = $currentYearNow - 14; }

$yearlyCollectionRaw = safeQuery($db,
    "SELECT YEAR(date_paid) AS yr, COALESCE(SUM(amount),0) AS total
     FROM payments
     WHERE LOWER(TRIM(status))='confirmed'
       AND YEAR(date_paid) >= :startYear
     GROUP BY yr ORDER BY yr ASC", [':startYear' => $earliestPaymentYear]);

$yearlyLabels = [];
$yearlyValues = [];
for ($yr = $earliestPaymentYear; $yr <= $currentYearNow; $yr++) {
    $yearlyLabels[] = (string)$yr;
    $yearlyValues[$yr] = 0;
}
foreach ($yearlyCollectionRaw as $row) {
    if (isset($yearlyValues[(int)$row['yr']])) $yearlyValues[(int)$row['yr']] = floatval($row['total']);
}
$yearlyCollectionValues = array_values($yearlyValues);

$currentYearTotal = $yearlyValues[$currentYearNow] ?? 0;
$prevYearTotal    = $yearlyValues[$currentYearNow - 1] ?? 0;
$yoyGrowth = $prevYearTotal > 0
    ? round((($currentYearTotal - $prevYearTotal) / $prevYearTotal) * 100, 1)
    : ($currentYearTotal > 0 ? 100 : 0);

$bestYear  = 0;
$bestYearTotal = 0;
foreach ($yearlyValues as $yr => $val) {
    if ($val > $bestYearTotal) { $bestYearTotal = $val; $bestYear = $yr; }
}

// ══════════════════════════════════════════════════════════════════════
// CHART DATA: Revenue by Particulars (pie)
// ══════════════════════════════════════════════════════════════════════
$revenueByType = safeQuery($db,
    "SELECT particulars, COALESCE(SUM(amount),0) AS total
     FROM payments WHERE LOWER(TRIM(status))='confirmed'
     GROUP BY particulars ORDER BY total DESC");

// ══════════════════════════════════════════════════════════════════════
// CHART DATA: Records added per month (selectable range)
// ══════════════════════════════════════════════════════════════════════
$recordsPerMonth = safeQuery($db,
    "SELECT DATE_FORMAT(created_at, '%Y-%m') AS mon, COUNT(*) AS cnt
     FROM cemetery_records
     WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL :rng MONTH)
     GROUP BY mon ORDER BY mon ASC", [':rng' => $rangeMonths]);

$chartRecordMap = [];
foreach ($recordsPerMonth as $row) $chartRecordMap[$row['mon']] = (int)$row['cnt'];
$chartRecordValues = [];
foreach (array_keys($chartRevenue) as $key) $chartRecordValues[] = $chartRecordMap[$key] ?? 0;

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
           AND date_paid >= DATE_SUB(CURDATE(), INTERVAL :rng MONTH)
         GROUP BY mon ORDER BY mon ASC",
        [':pt' => $ptype, ':rng' => $rangeMonths]);
    $map    = array_column($rows, 'total', 'mon');
    $values = [];
    foreach (array_keys($chartRevenue) as $key) $values[] = floatval($map[$key] ?? 0);
    $paymentTypeTrend[$ptype] = $values;
}

// ══════════════════════════════════════════════════════════════════════
// COLLECTION PROGRESS DATA (Niche / Maintenance / Exhume)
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
// COLLECTION SUMMARY (month-over-month, year-over-year)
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

$avgPaymentValue = (float)safeScalar($db,
    "SELECT COALESCE(AVG(amount),0) FROM payments WHERE LOWER(TRIM(status))='confirmed'", [], 0);

$totalConfirmedPayments = (int)safeScalar($db,
    "SELECT COUNT(*) FROM payments WHERE LOWER(TRIM(status))='confirmed'", [], 0);

// Best month within the selected reporting window (drives the banner's trophy badge)
$bestMonthIdx   = 0;
$bestMonthTotal = 0;
foreach ($chartRevenueValues as $i => $val) {
    if ($val > $bestMonthTotal) { $bestMonthTotal = $val; $bestMonthIdx = $i; }
}
$bestMonthLabel = $chartMonths[$bestMonthIdx] ?? '';

// ══════════════════════════════════════════════════════════════════════
// DELINQUENCY TREND — monthly count of records flagged Delinquent
// (delinquent_flagged_at is set the moment an admin flags a record via
// action=flag_columbarium on records.php / payments_history.php)
// ══════════════════════════════════════════════════════════════════════
$delinquencyTrendRaw = safeQuery($db,
    "SELECT DATE_FORMAT(delinquent_flagged_at, '%Y-%m') AS mon, COUNT(*) AS cnt
     FROM cemetery_records
     WHERE delinquent_flagged_at IS NOT NULL
       AND delinquent_flagged_at >= DATE_SUB(CURDATE(), INTERVAL :rng MONTH)
     GROUP BY mon ORDER BY mon ASC", [':rng' => $rangeMonths]);

$delinqTrendMap = array_column($delinquencyTrendRaw, 'cnt', 'mon');
$delinqNewFlags = [];
foreach (array_keys($chartRevenue) as $key) $delinqNewFlags[] = (int)($delinqTrendMap[$key] ?? 0);

// Cumulative total flagged as of the start of the reporting window, so the
// running-total line starts from an accurate baseline rather than zero.
$flaggedBeforeWindow = (int)safeScalar($db,
    "SELECT COUNT(*) FROM cemetery_records
     WHERE delinquent_flagged_at IS NOT NULL
       AND delinquent_flagged_at < DATE_SUB(CURDATE(), INTERVAL :rng MONTH)", [':rng' => $rangeMonths], 0);

$delinqCumulative = [];
$running = $flaggedBeforeWindow;
foreach ($delinqNewFlags as $n) { $running += $n; $delinqCumulative[] = $running; }

$totalFlaggedAllTime = (int)safeScalar($db,
    "SELECT COUNT(*) FROM cemetery_records WHERE delinquent_flagged_at IS NOT NULL", [], 0);
$flaggedThisWindow    = array_sum($delinqNewFlags);
$avgFlaggedPerMonth    = $rangeMonths > 0 ? round($flaggedThisWindow / $rangeMonths, 1) : 0;

// Trend direction: compare 2nd half of window vs 1st half (simple signal)
$halfIdx      = (int)floor(count($delinqNewFlags) / 2);
$firstHalfSum = array_sum(array_slice($delinqNewFlags, 0, $halfIdx));
$secondHalfSum= array_sum(array_slice($delinqNewFlags, $halfIdx));
$delinqTrendDirection = $secondHalfSum > $firstHalfSum ? 'up' : ($secondHalfSum < $firstHalfSum ? 'down' : 'flat');

// ══════════════════════════════════════════════════════════════════════
// AGING / COHORT ANALYSIS — how much runway is left across the active
// book before records hit their next LGU threshold (5-yr niche or
// annual due date). Reuses $allForMonitoring (already scoped to
// active, non-locked, non-flagged records) computed above.
// ══════════════════════════════════════════════════════════════════════
$agingBuckets = ['0–90 days' => 0, '91–180 days' => 0, '181–365 days' => 0, '1–2 years' => 0, '2+ years' => 0];
foreach ($allForMonitoring as $row) {
    $m = lguComputeMonitoring($row);
    if ($m['monitoring_status'] === 'active' && $m['days_to_threshold'] !== null) {
        $d = (int)$m['days_to_threshold'];
        if     ($d <= 90)  $agingBuckets['0–90 days']++;
        elseif ($d <= 180) $agingBuckets['91–180 days']++;
        elseif ($d <= 365) $agingBuckets['181–365 days']++;
        elseif ($d <= 730) $agingBuckets['1–2 years']++;
        else               $agingBuckets['2+ years']++;
    }
}
$agingTotal = array_sum($agingBuckets);

// ══════════════════════════════════════════════════════════════════════
// REMINDER EFFECTIVENESS — how many notices have gone out per stage
// (reminder_stage / reminder_count are set by the "send_reminder"
// action on records.php / payments_history.php)
// ══════════════════════════════════════════════════════════════════════
$reminderStatsRaw = safeQuery($db,
    "SELECT reminder_stage, COUNT(*) AS records_reminded, COALESCE(SUM(reminder_count),0) AS total_sent
     FROM cemetery_records
     WHERE reminder_count > 0 AND reminder_stage IS NOT NULL
     GROUP BY reminder_stage");
$reminderStats = ['notification' => 0, 'warning' => 0, 'overdue' => 0];
$reminderRecordCounts = ['notification' => 0, 'warning' => 0, 'overdue' => 0];
foreach ($reminderStatsRaw as $row) {
    $stage = $row['reminder_stage'];
    if (isset($reminderStats[$stage])) {
        $reminderStats[$stage] = (int)$row['total_sent'];
        $reminderRecordCounts[$stage] = (int)$row['records_reminded'];
    }
}
$totalRemindersSent = array_sum($reminderStats);

$hour     = (int)date('H');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
?>
<?php include_once __DIR__ . '/../templates/header.php'; ?>

<link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;700&display=swap" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.8.2/jspdf.plugin.autotable.min.js"></script>

<style>
/* ═══════════════════════════════════════════════
   ANALYTICS — LGU Cemetery Management (Admin)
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
    display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: .75rem;
    margin-bottom: 1.25rem; background: var(--db-surface); border: 1px solid var(--db-border);
    border-radius: var(--db-radius); padding: .9rem 1.25rem; box-shadow: var(--db-shadow);
}
.welcome-left { display: flex; align-items: center; gap: .9rem; flex-shrink: 0; }
.welcome-avatar {
    width: 48px; height: 48px; border-radius: 12px; flex-shrink: 0;
    background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%);
    display: flex; align-items: center; justify-content: center;
    font-size: 1.2rem; color: #fff; box-shadow: 0 4px 12px rgba(79,70,229,.35);
}
.welcome-text h2 { margin: 0; font-size: 1.1rem; font-weight: 800; color: var(--db-ink); letter-spacing: -.025em; line-height: 1.2; }
.welcome-text p { margin: .15rem 0 0; font-size: .75rem; color: var(--db-sub); }
.welcome-right { display: flex; align-items: center; gap: .5rem; flex-wrap: wrap; }
.range-select {
    padding: .4rem .8rem; border-radius: 9px; border: 1.5px solid var(--db-border);
    background: #f8fafc; font-size: .74rem; font-weight: 700; color: var(--db-ink);
    font-family: 'Sora', sans-serif; cursor: pointer; outline: none;
}
.range-select:focus { border-color: #4f46e5; }
.wb-btn {
    display: inline-flex; align-items: center; gap: .35rem; padding: .4rem .9rem; border-radius: 8px;
    font-size: .74rem; font-weight: 700; text-decoration: none; border: none; cursor: pointer;
    white-space: nowrap; transition: all .17s; font-family: 'Sora', sans-serif;
}
.wb-btn:hover { transform: translateY(-1px); text-decoration: none; }
.wb-refresh { background: #f8fafc; color: var(--db-sub); border: 1px solid var(--db-border); }
.wb-refresh:hover { background: #f1f5f9; color: var(--db-ink); }
.wb-ghost  { background: rgba(79,70,229,.07); color: #4f46e5; border: 1px solid rgba(79,70,229,.18); }
.wb-ghost:hover { background: rgba(79,70,229,.14); color: #4338ca; }
.wb-print  { background: #4f46e5; color: #fff; box-shadow: 0 2px 8px rgba(79,70,229,.3); }
.wb-print:hover { background: #4338ca; color: #fff; }

/* ── EXPORT DROPDOWN ─────────────────────────── */
.export-dropdown { position: relative; }
.export-menu {
    position: absolute; top: calc(100% + 6px); right: 0; z-index: 40; min-width: 190px;
    background: #fff; border: 1px solid var(--db-border); border-radius: 10px;
    box-shadow: var(--db-shadow-md); padding: .4rem; display: none; flex-direction: column; gap: .15rem;
}
.export-menu.open { display: flex; }
.export-menu button {
    display: flex; align-items: center; gap: .55rem; width: 100%; text-align: left;
    padding: .55rem .65rem; border: none; background: transparent; border-radius: 7px;
    font-family: 'Sora', sans-serif; font-size: .76rem; font-weight: 600; color: var(--db-ink);
    cursor: pointer; transition: background .15s;
}
.export-menu button:hover { background: #f1f5f9; }
.export-menu button i { font-size: .95rem; width: 18px; text-align: center; }
.export-menu button.em-pdf i { color: #dc2626; }
.export-menu button.em-csv i { color: #059669; }
.export-toast {
    position: fixed; bottom: 22px; right: 22px; z-index: 999; background: #0d1b2a; color: #fff;
    padding: .65rem 1.1rem; border-radius: 10px; font-family: 'Sora', sans-serif; font-size: .78rem;
    font-weight: 600; box-shadow: 0 6px 20px rgba(0,0,0,.25); display: flex; align-items: center; gap: .5rem;
    opacity: 0; transform: translateY(8px); transition: all .25s ease; pointer-events: none;
}
.export-toast.show { opacity: 1; transform: translateY(0); }
.export-toast i { color: #34d399; }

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
.mon-due     { background: #fefce8; color: #713f12; border-color: #fde68a; }
.mon-urgent  { background: #fff7ed; color: #7c2d12; border-color: #fdba74; }
.mon-pullout { background: #1a0000; color: #fca5a5; border-color: #7f1d1d; }
.mon-count { font-family: 'JetBrains Mono', monospace; font-size: .9rem; font-weight: 900; }
.mon-pulse { width: 6px; height: 6px; border-radius: 50%; background: #dc2626; display: inline-block; animation: mpulse 1s infinite; flex-shrink: 0; }
@keyframes mpulse { 0%,100%{opacity:1} 50%{opacity:.2} }
.mon-policy-note { margin-left: auto; font-size: .66rem; color: var(--db-sub); font-style: italic; white-space: nowrap; align-self: center; }

/* ── STAT CARDS ──────────────────────────────── */
.stat-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: .9rem; margin-bottom: 1.25rem; }
.stat-card {
    background: var(--db-surface); border-radius: var(--db-radius); padding: 1.1rem 1.2rem;
    border: 1px solid var(--db-border); box-shadow: var(--db-shadow);
    display: flex; align-items: flex-start; gap: .85rem; min-width: 0;
}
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
.si-purple { background: #f5f3ff;  color: #7c3aed; }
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
    content: ''; position: absolute; top: -50px; right: -50px; width: 180px; height: 180px;
    border-radius: 50%; background: rgba(37,99,235,.1); pointer-events: none;
}
.yearly-banner-header { display: flex; align-items: flex-start; justify-content: space-between; margin-bottom: 1rem; flex-wrap: wrap; gap: .75rem; position: relative; z-index: 1; }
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
.kpi-row { display: grid; grid-template-columns: repeat(3,1fr); gap: .65rem; padding: .7rem 1.1rem; border-top: 1px solid #f1f5f9; }
.kpi-item { text-align: center; }
.kpi-value { font-family: 'JetBrains Mono', monospace; font-size: .92rem; font-weight: 800; color: var(--db-ink); }
.kpi-label { font-size: .58rem; font-weight: 700; color: var(--db-sub); text-transform: uppercase; letter-spacing: .06em; margin-top: 2px; }
.donut-center { position: absolute; top: 50%; left: 50%; transform: translate(-50%,-50%); text-align: center; pointer-events: none; }
.donut-center .dv { font-family: 'JetBrains Mono', monospace; font-size: 1.05rem; font-weight: 900; color: #1e293b; }
.donut-center .dl { font-size: .6rem; font-weight: 700; color: #94a3b8; text-transform: uppercase; letter-spacing: .06em; }
.summary-row { display: flex; gap: .65rem; flex-wrap: wrap; padding: .75rem 1.1rem; background: #f8fafc; border-top: 1px solid var(--db-border); font-size: .73rem; color: var(--db-sub); }
.summary-row .sr-item { display: flex; align-items: center; gap: .3rem; }
.summary-row .sr-item strong { color: var(--db-ink); }

/* ── RESPONSIVE ──────────────────────────────── */
@media (max-width: 1280px) { .stat-grid { grid-template-columns: repeat(4, 1fr); } }
@media (max-width: 1100px) {
    .stat-grid { grid-template-columns: repeat(2, 1fr); }
    .db-grid-3, .db-grid-3-1, .db-grid-2 { grid-template-columns: 1fr; }
    .mon-policy-note { display: none; }
}
@media (max-width: 768px) { .stat-grid { grid-template-columns: repeat(2, 1fr); } .welcome-bar { padding: .75rem 1rem; } }
@media (max-width: 480px) { .stat-grid { grid-template-columns: 1fr; } .db-wrap { padding: .75rem; } }

@media print {
    .welcome-right, .mon-item, .db-card-link { display: none !important; }
    .db-page { background: #fff; }
}

/* ── DELINQUENCY TREND / AGING / REMINDERS ───────────────────── */
.trend-flag {
    display: inline-flex; align-items: center; gap: 4px; font-size: .68rem; font-weight: 800;
    padding: .22rem .7rem; border-radius: 20px; white-space: nowrap;
}
.trend-up   { background: #fee2e2; color: #991b1b; }
.trend-down { background: #dcfce7; color: #166534; }
.trend-flat { background: #f1f5f9; color: #475569; }
.aging-row { display: flex; align-items: center; gap: .6rem; font-size: .73rem; margin-bottom: .55rem; }
.aging-label { width: 92px; flex-shrink: 0; color: var(--db-ink); font-weight: 600; }
.aging-bar-wrap { flex: 1; background: #f1f5f9; border-radius: 20px; height: 14px; overflow: hidden; position: relative; }
.aging-bar-fill { height: 100%; border-radius: 20px; transition: width .6s ease; }
.aging-count { width: 34px; text-align: right; flex-shrink: 0; font-family: 'JetBrains Mono', monospace; font-weight: 800; color: var(--db-ink); font-size: .74rem; }
.reminder-stage-card {
    display: flex; align-items: center; justify-content: space-between; padding: .6rem .8rem;
    border-radius: 10px; margin-bottom: .5rem; font-size: .74rem;
}
.rs-notification { background: #fefce8; border: 1px solid #fde68a; }
.rs-warning       { background: #fff7ed; border: 1px solid #fdba74; }
.rs-overdue        { background: #fef2f2; border: 1px solid #fca5a5; }
.rs-val  { font-family: 'JetBrains Mono', monospace; font-weight: 900; font-size: .95rem; }
.rs-sub  { font-size: .63rem; color: var(--db-sub); margin-top: 1px; }
</style>

<div class="db-page">
<div class="db-wrap">

<!-- ═══════════════════════════════════════
     WELCOME BAR
═══════════════════════════════════════ -->
<div class="welcome-bar">
    <div class="welcome-left">
        <div class="welcome-avatar"><i class="bi bi-graph-up-arrow"></i></div>
        <div class="welcome-text">
            <h2>Analytics</h2>
            <p><?= htmlspecialchars($greeting) ?>, <?= htmlspecialchars($adminFirst) ?> — revenue, collection & compliance trends.</p>
        </div>
    </div>
    <div class="welcome-right">
        <form method="get" style="margin:0;">
            <select name="range" class="range-select" onchange="this.form.submit()">
                <option value="3"  <?= $rangeMonths===3  ? 'selected':'' ?>>Last 3 months</option>
                <option value="6"  <?= $rangeMonths===6  ? 'selected':'' ?>>Last 6 months</option>
                <option value="12" <?= $rangeMonths===12 ? 'selected':'' ?>>Last 12 months</option>
                <option value="24" <?= $rangeMonths===24 ? 'selected':'' ?>>Last 24 months</option>
                <option value="36" <?= $rangeMonths===36 ? 'selected':'' ?>>Last 36 months</option>
            </select>
        </form>
        <button class="wb-btn wb-refresh" onclick="location.reload()"><i class="bi bi-arrow-clockwise"></i> Refresh</button>
        <div class="export-dropdown">
            <button class="wb-btn wb-print" id="exportToggleBtn" onclick="toggleExportMenu(event)">
                <i class="bi bi-download"></i> Export <i class="bi bi-caret-down-fill" style="font-size:.55rem;"></i>
            </button>
            <div class="export-menu" id="exportMenu">
               
                <button class="em-csv" onclick="exportAnalyticsCSV()"><i class="bi bi-file-earmark-spreadsheet-fill"></i> Export as CSV</button>
            </div>
        </div>
        <a href="dashboard.php" class="wb-btn wb-ghost"><i class="bi bi-speedometer2"></i> Dashboard</a>
    </div>
</div>

<!-- ═══════════════════════════════════════
     MONITORING BAR
═══════════════════════════════════════ -->
<div class="mon-bar">
    <span class="mon-bar-label"><i class="bi bi-activity me-1"></i>Compliance Snapshot</span>
    <a href="records.php?status=Active" class="mon-item mon-active">
        <span class="mon-count"><?= number_format($monCounts['active']) ?></span><span>🟢 Active</span>
    </a>
    <a href="records.php?status=Notification" class="mon-item mon-due">
        <span class="mon-count"><?= number_format($monCounts['notification']) ?></span><span>🟡 Notification (Yr 1)</span>
    </a>
    <a href="records.php?status=Warning" class="mon-item mon-urgent">
        <?php if ($monCounts['warning'] > 0): ?><span class="mon-pulse"></span><?php endif; ?>
        <span class="mon-count"><?= number_format($monCounts['warning']) ?></span><span>🟠 Warning (Yr 2)</span>
    </a>
    <a href="records.php?status=Overdue" class="mon-item" style="background:#fef2f2;color:#7f1d1d;border-color:#fca5a5;">
        <?php if ($monCounts['overdue'] > 0): ?><span class="mon-pulse"></span><?php endif; ?>
        <span class="mon-count"><?= number_format($monCounts['overdue']) ?></span><span>🔴 Overdue (Yr 3)</span>
    </a>
    <a href="records.php?status=Delinquent_Pending" class="mon-item mon-pullout">
        <?php if ($monCounts['delinquent_pending'] > 0): ?><span class="mon-pulse"></span><?php endif; ?>
        <span class="mon-count"><?= number_format($monCounts['delinquent_pending']) ?></span><span>🟣 Ready to Flag</span>
    </a>
    <?php if ($delinquentCount > 0): ?>
    <a href="columbarium_transfer.php" class="mon-item" style="background:#0a0a0a;color:#fca5a5;border-color:#3f3f3f;">
        <span class="mon-pulse"></span><span class="mon-count"><?= $delinquentCount ?></span><span>⚫ Columbarium Queue</span>
    </a>
    <?php endif; ?>
    <div class="mon-policy-note"><i class="bi bi-info-circle me-1"></i>No penalty · No interest · LGU policy</div>
</div>

<!-- ═══════════════════════════════════════
     STAT CARDS
═══════════════════════════════════════ -->
<div class="stat-grid">
    <div class="stat-card">
        <div class="stat-icon si-green"><i class="bi bi-cash-coin"></i></div>
        <div class="stat-body">
            <div class="stat-label">Total Revenue</div>
            <div class="stat-value" style="font-size:1.2rem;">₱<?= number_format($totalRevenue, 0) ?></div>
            <div class="stat-sub">
                <span class="stat-badge <?= $revenueGrowth >= 0 ? 'sb-green' : 'sb-red' ?>">
                    <?= $revenueGrowth >= 0 ? '▲' : '▼' ?> <?= abs($revenueGrowth) ?>% vs last month
                </span>
            </div>
        </div>
    </div>

    <div class="stat-card">
        <div class="stat-icon si-amber"><i class="bi bi-exclamation-circle"></i></div>
        <div class="stat-body">
            <div class="stat-label">Outstanding Balance</div>
            <div class="stat-value" style="font-size:1.2rem;color:#d97706;">₱<?= number_format($totalOutstanding, 0) ?></div>
            <div class="stat-sub"><span class="stat-badge sb-amber"><?= $collPct ?>% collected</span></div>
            <div class="prog-bar-wrap"><div class="prog-bar-fill <?= $collPct >= 80 ? 'pb-green' : ($collPct >= 50 ? 'pb-amber' : 'pb-red') ?>" style="width:<?= $collPct ?>%;"></div></div>
        </div>
    </div>

    <div class="stat-card">
        <div class="stat-icon si-blue"><i class="bi bi-receipt-cutoff"></i></div>
        <div class="stat-body">
            <div class="stat-label">Avg. Payment Value</div>
            <div class="stat-value" style="font-size:1.2rem;">₱<?= number_format($avgPaymentValue, 0) ?></div>
            <div class="stat-sub"><span class="stat-badge sb-blue"><?= number_format($totalConfirmedPayments) ?> confirmed txns</span></div>
        </div>
    </div>

    <div class="stat-card">
        <div class="stat-icon si-purple"><i class="bi bi-archive"></i></div>
        <div class="stat-body">
            <div class="stat-label">Total Records</div>
            <div class="stat-value"><?= number_format($totalRecords) ?></div>
            <div class="stat-sub">
                <span class="stat-badge sb-green">+<?= $newRecordsThisMonth ?> this month</span>
                <span class="stat-badge sb-gray"><?= $totalArchived ?> archived</span>
            </div>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════
     TOTAL COLLECTION — PER MONTH
═══════════════════════════════════════ -->
<div class="yearly-banner">
    <div class="yearly-banner-header">
        <div>
            <h6 class="yearly-banner-title"><i class="bi bi-bar-chart-steps"></i> Total Collection — Per Month</h6>
            <p class="yearly-banner-subtitle">Confirmed payments · Last <?= $rangeMonths ?> months</p>
        </div>
        <div style="display:flex;align-items:center;gap:1rem;flex-wrap:wrap;">
            <?php if ($bestMonthTotal > 0): ?>
            <span class="yearly-best-badge"><i class="bi bi-trophy-fill"></i> Best: <?= htmlspecialchars($bestMonthLabel) ?> · ₱<?= number_format($bestMonthTotal, 0) ?></span>
            <?php endif; ?>
            <div class="yearly-kpis">
                <div class="yearly-kpi">
                    <div class="yearly-kpi-val">₱<?= number_format($thisMonthRevenue/1000, 1) ?>K</div>
                    <div class="yearly-kpi-lbl">This Month</div>
                </div>
                <div class="yearly-kpi">
                    <div class="yearly-kpi-val">₱<?= number_format($lastMonthRevenue/1000, 1) ?>K</div>
                    <div class="yearly-kpi-lbl">Last Month</div>
                </div>
                <div class="yearly-kpi">
                    <div class="yearly-kpi-val" style="color:<?= $revenueGrowth >= 0 ? '#6ee7b7' : '#fca5a5' ?>;">
                        <?= $revenueGrowth >= 0 ? '+' : '' ?><?= $revenueGrowth ?>%
                    </div>
                    <div class="yearly-kpi-lbl">MoM Growth</div>
                </div>
            </div>
        </div>
    </div>
    <div class="yearly-chart-wrap"><canvas id="totalCollectionChart"></canvas></div>
</div>

<!-- ═══════════════════════════════════════
     TOTAL COLLECTION — PER YEAR
     (grouped by the actual year each confirmed payment was recorded)
═══════════════════════════════════════ -->
<div class="yearly-banner">
    <div class="yearly-banner-header">
        <div>
            <h6 class="yearly-banner-title"><i class="bi bi-calendar3-range"></i> Total Collection — Per Year</h6>
            <p class="yearly-banner-subtitle">Confirmed payments · <?= $earliestPaymentYear ?>–<?= $currentYearNow ?> (grouped by payment record year)</p>
        </div>
        <div style="display:flex;align-items:center;gap:1rem;flex-wrap:wrap;">
            <?php if ($bestYearTotal > 0): ?>
            <span class="yearly-best-badge"><i class="bi bi-trophy-fill"></i> Best: <?= $bestYear ?: '—' ?> · ₱<?= number_format($bestYearTotal, 0) ?></span>
            <?php endif; ?>
            <div class="yearly-kpis">
                <div class="yearly-kpi">
                    <div class="yearly-kpi-val">₱<?= number_format($currentYearTotal/1000, 1) ?>K</div>
                    <div class="yearly-kpi-lbl"><?= $currentYearNow ?></div>
                </div>
                <div class="yearly-kpi">
                    <div class="yearly-kpi-val">₱<?= number_format($prevYearTotal/1000, 1) ?>K</div>
                    <div class="yearly-kpi-lbl"><?= $currentYearNow - 1 ?></div>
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
    <div class="yearly-chart-wrap"><canvas id="totalCollectionYearChart"></canvas></div>
</div>

<!-- ═══════════════════════════════════════
     ROW 1: MONTHLY REVENUE + STATUS DONUT
═══════════════════════════════════════ -->
<div class="db-grid-3-1">
    <div class="db-card">
        <div class="db-card-header">
            <h6 class="db-card-title"><i class="bi bi-bar-chart-fill" style="color:#2563eb;"></i> Total Collection — Per Year</h6>
            <a href="payments_history.php" class="db-card-link">View Payments →</a>
        </div>
        <div class="db-card-body"><div style="position:relative;height:230px;"><canvas id="yearlyRevenueChart"></canvas></div></div>
        <div class="kpi-row">
            <div class="kpi-item"><div class="kpi-value">₱<?= number_format($currentYearTotal/1000,1) ?>K</div><div class="kpi-label"><?= $currentYearNow ?></div></div>
            <div class="kpi-item"><div class="kpi-value">₱<?= number_format($prevYearTotal/1000,1) ?>K</div><div class="kpi-label"><?= $currentYearNow - 1 ?></div></div>
            <div class="kpi-item">
                <div class="kpi-value" style="color:<?= $yoyGrowth >= 0 ? '#059669' : '#dc2626' ?>;"><?= $yoyGrowth >= 0 ? '+' : '' ?><?= $yoyGrowth ?>%</div>
                <div class="kpi-label">YoY Growth</div>
            </div>
        </div>
    </div>

    <div class="db-card">
        <div class="db-card-header"><h6 class="db-card-title"><i class="bi bi-pie-chart-fill" style="color:#7c3aed;"></i> Status Breakdown</h6></div>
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
                ['🟣 Ready to Flag', $monCounts['delinquent_pending'], '#7c3aed'],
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
        <div class="db-card-header"><h6 class="db-card-title"><i class="bi bi-pie-chart" style="color:#d97706;"></i> Revenue by Type</h6></div>
        <div class="db-card-body"><div style="position:relative;height:170px;"><canvas id="revenueTypeChart"></canvas></div></div>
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
        <div class="db-card-header"><h6 class="db-card-title"><i class="bi bi-bar-chart" style="color:#0d9488;"></i> Grave Type</h6></div>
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
        <div class="db-card-header"><h6 class="db-card-title"><i class="bi bi-graph-up-arrow" style="color:#4f46e5;"></i> Payment Type Trend (<?= $rangeMonths ?> Months)</h6></div>
        <div class="db-card-body"><div style="height:280px;"><canvas id="paymentTypeTrendChart"></canvas></div></div>
    </div>
</div>

<!-- ═══════════════════════════════════════
     ROW 4: DELINQUENCY TREND + AGING / COHORT + REMINDER EFFECTIVENESS
═══════════════════════════════════════ -->
<div class="db-grid-3-1">
    <div class="db-card">
        <div class="db-card-header">
            <h6 class="db-card-title"><i class="bi bi-graph-up-arrow" style="color:#7c3aed;"></i> Delinquency Trend — Records Flagged / Month</h6>
            <a href="columbarium_transfer.php" class="db-card-link">Columbarium Queue →</a>
        </div>
        <div class="db-card-body"><div style="position:relative;height:220px;"><canvas id="delinquencyTrendChart"></canvas></div></div>
        <div class="kpi-row" style="grid-template-columns:repeat(4,1fr);">
            <div class="kpi-item"><div class="kpi-value"><?= $totalFlaggedAllTime ?></div><div class="kpi-label">All-Time Flagged</div></div>
            <div class="kpi-item"><div class="kpi-value"><?= $flaggedThisWindow ?></div><div class="kpi-label">Last <?= $rangeMonths ?>mo</div></div>
            <div class="kpi-item"><div class="kpi-value"><?= $avgFlaggedPerMonth ?></div><div class="kpi-label">Avg / Month</div></div>
            <div class="kpi-item">
                <div class="kpi-value">
                    <span class="trend-flag trend-<?= $delinqTrendDirection ?>">
                        <?= $delinqTrendDirection === 'up' ? '▲ Rising' : ($delinqTrendDirection === 'down' ? '▼ Falling' : '— Flat') ?>
                    </span>
                </div>
                <div class="kpi-label">Recent Trend</div>
            </div>
        </div>
    </div>

    <div class="db-card">
        <div class="db-card-header"><h6 class="db-card-title"><i class="bi bi-hourglass-split" style="color:#2563eb;"></i> Aging — Runway to Threshold</h6></div>
        <div class="db-card-body">
            <?php
            $agingColors = ['0–90 days' => '#dc2626', '91–180 days' => '#ea580c', '181–365 days' => '#eab308', '1–2 years' => '#2563eb', '2+ years' => '#059669'];
            foreach ($agingBuckets as $label => $cnt):
                $pct = $agingTotal > 0 ? round(($cnt / $agingTotal) * 100) : 0;
                $clr = $agingColors[$label];
            ?>
            <div class="aging-row">
                <span class="aging-label"><?= htmlspecialchars($label) ?></span>
                <div class="aging-bar-wrap"><div class="aging-bar-fill" style="width:<?= $pct ?>%;background:<?= $clr ?>;"></div></div>
                <span class="aging-count"><?= $cnt ?></span>
            </div>
            <?php endforeach; ?>
            <div style="margin-top:.6rem;font-size:.68rem;color:#94a3b8;">
                <?= $agingTotal ?> active record<?= $agingTotal !== 1 ? 's' : '' ?> counting down to a 5-yr niche or annual due-date threshold.
            </div>
        </div>
    </div>
</div>

<div class="db-grid-2">
    <div class="db-card">
        <div class="db-card-header"><h6 class="db-card-title"><i class="bi bi-bell-fill" style="color:#d97706;"></i> Reminder Effectiveness</h6></div>
        <div class="db-card-body">
            <?php if ($totalRemindersSent > 0): ?>
            <div class="reminder-stage-card rs-notification">
                <span>🟡 Notification (Yr 1)</span>
                <div style="text-align:right;">
                    <div class="rs-val" style="color:#713f12;"><?= $reminderStats['notification'] ?></div>
                    <div class="rs-sub"><?= $reminderRecordCounts['notification'] ?> record<?= $reminderRecordCounts['notification'] !== 1 ? 's' : '' ?> reminded</div>
                </div>
            </div>
            <div class="reminder-stage-card rs-warning">
                <span>🟠 Warning (Yr 2)</span>
                <div style="text-align:right;">
                    <div class="rs-val" style="color:#7c2d12;"><?= $reminderStats['warning'] ?></div>
                    <div class="rs-sub"><?= $reminderRecordCounts['warning'] ?> record<?= $reminderRecordCounts['warning'] !== 1 ? 's' : '' ?> reminded</div>
                </div>
            </div>
            <div class="reminder-stage-card rs-overdue">
                <span>🔴 Overdue (Yr 3)</span>
                <div style="text-align:right;">
                    <div class="rs-val" style="color:#991b1b;"><?= $reminderStats['overdue'] ?></div>
                    <div class="rs-sub"><?= $reminderRecordCounts['overdue'] ?> record<?= $reminderRecordCounts['overdue'] !== 1 ? 's' : '' ?> reminded</div>
                </div>
            </div>
            <div style="margin-top:.5rem;font-size:.68rem;color:#94a3b8;">
                <?= $totalRemindersSent ?> total reminder<?= $totalRemindersSent !== 1 ? 's' : '' ?> sent across all annual_3yr stages · No penalty applies to any stage.
            </div>
            <?php else: ?>
            <div style="text-align:center;padding:24px 14px;color:#94a3b8;font-size:.78rem;">
                <i class="bi bi-bell-slash" style="font-size:1.8rem;display:block;margin-bottom:.5rem;opacity:.35;"></i>
                No reminders sent yet. Reminders can be sent from Records Management or Payments History for Notification / Warning / Overdue records.
            </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="db-card">
        <div class="db-card-header"><h6 class="db-card-title"><i class="bi bi-clipboard2-pulse-fill" style="color:#7c3aed;"></i> Compliance Funnel</h6></div>
        <div class="db-card-body"><div style="position:relative;height:230px;"><canvas id="complianceFunnelChart"></canvas></div></div>
        <div class="summary-row">
            <div class="sr-item"><i class="bi bi-info-circle"></i> How the active book distributes across the LGU notification stages — a wide base of Active with a small Delinquent tip is the healthy shape.</div>
        </div>
    </div>
</div>

</div><!-- /db-wrap -->
</div><!-- /db-page -->

<!-- ═══════════════════════════════════════
     EXPORT TOAST (feedback for PDF/CSV generation)
═══════════════════════════════════════ -->
<div class="export-toast" id="exportToast"><i class="bi bi-check-circle-fill"></i><span id="exportToastText">Done</span></div>

<!-- ═══════════════════════════════════════
     CHARTS JS
═══════════════════════════════════════ -->
<script>
const CHART_MONTHS  = <?= json_encode($chartMonths) ?>;
const CHART_REVENUE = <?= json_encode($chartRevenueValues) ?>;
const CHART_RECORDS = <?= json_encode($chartRecordValues) ?>;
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
const DELINQ_NEW        = <?= json_encode($delinqNewFlags) ?>;
const DELINQ_CUMULATIVE = <?= json_encode($delinqCumulative) ?>;
const CHART_YEARS          = <?= json_encode($yearlyLabels) ?>;
const CHART_YEARLY_REVENUE = <?= json_encode($yearlyCollectionValues) ?>;

// ── Data exposed purely for the Export (PDF/CSV) feature ──────────────
const AGING_LABELS          = <?= json_encode(array_keys($agingBuckets)) ?>;
const AGING_COUNTS          = <?= json_encode(array_values($agingBuckets)) ?>;
const REMINDER_STATS        = <?= json_encode($reminderStats) ?>;
const REMINDER_RECORD_CNTS  = <?= json_encode($reminderRecordCounts) ?>;
const EXPORT_SUMMARY = {
    generatedAt: <?= json_encode(date('F j, Y g:i A')) ?>,
    preparedBy: <?= json_encode($adminName) ?>,
    rangeMonths: <?= (int)$rangeMonths ?>,
    totalRevenue: <?= (float)$totalRevenue ?>,
    totalOutstanding: <?= (float)$totalOutstanding ?>,
    collPct: <?= (int)$collPct ?>,
    avgPaymentValue: <?= (float)$avgPaymentValue ?>,
    totalConfirmedPayments: <?= (int)$totalConfirmedPayments ?>,
    totalRecords: <?= (int)$totalRecords ?>,
    totalArchived: <?= (int)$totalArchived ?>,
    newRecordsThisMonth: <?= (int)$newRecordsThisMonth ?>,
    revenueGrowth: <?= (float)$revenueGrowth ?>,
    yoyGrowth: <?= (float)$yoyGrowth ?>,
    currentYearTotal: <?= (float)$currentYearTotal ?>,
    prevYearTotal: <?= (float)$prevYearTotal ?>,
    bestYear: <?= json_encode((string)$bestYear) ?>,
    bestYearTotal: <?= (float)$bestYearTotal ?>,
    bestMonthLabel: <?= json_encode($bestMonthLabel) ?>,
    bestMonthTotal: <?= (float)$bestMonthTotal ?>,
    totalFlaggedAllTime: <?= (int)$totalFlaggedAllTime ?>,
    flaggedThisWindow: <?= (int)$flaggedThisWindow ?>,
    avgFlaggedPerMonth: <?= json_encode($avgFlaggedPerMonth) ?>,
    delinqTrendDirection: <?= json_encode($delinqTrendDirection) ?>
};

Chart.defaults.font.family = "'Sora', sans-serif";
Chart.defaults.font.size   = 11;
Chart.defaults.color       = '#64748b';
const gridColor = 'rgba(226,232,240,.7)';

// Registry of chart instances, kept so the PDF exporter can grab chart
// snapshots via chart.toBase64Image() without re-querying the DOM.
const chartRegistry = {};

// 0. Total Collection — Per Month
const monthlyMaxVal = Math.max(...CHART_REVENUE, 1);
chartRegistry.totalCollectionChart = new Chart(document.getElementById('totalCollectionChart'), {
    type: 'bar',
    data: {
        labels: CHART_MONTHS,
        datasets: [{
            label: 'Total Collection (₱)', data: CHART_REVENUE,
            backgroundColor: CHART_REVENUE.map((v,i) =>
                v === monthlyMaxVal && monthlyMaxVal > 0 ? 'rgba(16,185,129,.85)' :
                i === CHART_REVENUE.length-1 ? 'rgba(99,102,241,.85)' : 'rgba(255,255,255,.18)'),
            borderColor: CHART_REVENUE.map((v,i) =>
                v === monthlyMaxVal && monthlyMaxVal > 0 ? '#10b981' :
                i === CHART_REVENUE.length-1 ? '#6366f1' : 'rgba(255,255,255,.4)'),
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
            x: { grid:{display:false}, ticks:{color:'rgba(255,255,255,.55)',font:{size:11,weight:'700'},maxRotation:CHART_MONTHS.length>12?45:0}, border:{color:'transparent'} },
            y: { grid:{color:'rgba(255,255,255,.07)'}, ticks:{color:'rgba(255,255,255,.4)',font:{size:10},
                callback: v => '₱'+(v>=1000000?(v/1000000).toFixed(1)+'M':v>=1000?(v/1000).toFixed(0)+'K':v)}, border:{color:'transparent'} }
        },
        animation: { duration:900, easing:'easeOutQuart' }
    }
});

// 0b. Total Collection — Per Year (banner)
const yearlyMaxVal = Math.max(...CHART_YEARLY_REVENUE, 1);
chartRegistry.totalCollectionYearChart = new Chart(document.getElementById('totalCollectionYearChart'), {
    type: 'bar',
    data: {
        labels: CHART_YEARS,
        datasets: [{
            label: 'Total Collection (₱)', data: CHART_YEARLY_REVENUE,
            backgroundColor: CHART_YEARLY_REVENUE.map((v,i) =>
                v === yearlyMaxVal && yearlyMaxVal > 0 ? 'rgba(16,185,129,.85)' :
                i === CHART_YEARLY_REVENUE.length-1 ? 'rgba(99,102,241,.85)' : 'rgba(255,255,255,.18)'),
            borderColor: CHART_YEARLY_REVENUE.map((v,i) =>
                v === yearlyMaxVal && yearlyMaxVal > 0 ? '#10b981' :
                i === CHART_YEARLY_REVENUE.length-1 ? '#6366f1' : 'rgba(255,255,255,.4)'),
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
            x: { grid:{display:false}, ticks:{color:'rgba(255,255,255,.55)',font:{size:11,weight:'700'}}, border:{color:'transparent'} },
            y: { grid:{color:'rgba(255,255,255,.07)'}, ticks:{color:'rgba(255,255,255,.4)',font:{size:10},
                callback: v => '₱'+(v>=1000000?(v/1000000).toFixed(1)+'M':v>=1000?(v/1000).toFixed(0)+'K':v)}, border:{color:'transparent'} }
        },
        animation: { duration:900, easing:'easeOutQuart' }
    }
});

// 1b. Yearly Revenue (small card, Row 1) — was previously missing its Chart.js init
chartRegistry.yearlyRevenueChart = new Chart(document.getElementById('yearlyRevenueChart'), {
    type: 'bar',
    data: { labels: CHART_YEARS, datasets: [{
        label: 'Collection (₱)', data: CHART_YEARLY_REVENUE,
        backgroundColor: CHART_YEARLY_REVENUE.map((_,i)=>i===CHART_YEARLY_REVENUE.length-1?'#2563eb':'rgba(37,99,235,.35)'),
        borderColor: CHART_YEARLY_REVENUE.map((_,i)=>i===CHART_YEARLY_REVENUE.length-1?'#1d4ed8':'rgba(37,99,235,.6)'),
        borderWidth: 1.5, borderRadius: 6, borderSkipped: false,
    }]},
    options: { responsive:true, maintainAspectRatio:false,
        plugins:{ legend:{display:false}, tooltip:{callbacks:{label:ctx=>' ₱'+ctx.parsed.y.toLocaleString('en-PH',{minimumFractionDigits:0})}}},
        scales:{ x:{grid:{display:false},ticks:{font:{size:9}}}, y:{grid:{color:gridColor},ticks:{callback:v=>'₱'+(v>=1000?(v/1000).toFixed(0)+'K':v)}} } }
});

// 2. Status Donut
chartRegistry.statusDonutChart = new Chart(document.getElementById('statusDonutChart'), {
    type: 'doughnut',
    data: { labels:['🟢 Active','🟡 Notification','🟠 Warning','🔴 Overdue','🟣 Ready to Flag'],
        datasets:[{data:[MON_ACTIVE,MON_NOTIF,MON_WARN,MON_OVERDUE,MON_DELINQ],
            backgroundColor:['#10b981','#eab308','#f97316','#dc2626','#7c3aed'],borderColor:'#fff',borderWidth:2}]},
    options: { responsive:true, maintainAspectRatio:false, cutout:'68%',
        plugins:{ legend:{display:false}, tooltip:{callbacks:{label:ctx=>' '+ctx.label+': '+ctx.parsed}} } }
});

// 3. Records Trend
chartRegistry.recordsTrendChart = new Chart(document.getElementById('recordsTrendChart'), {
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
chartRegistry.revenueTypeChart = new Chart(document.getElementById('revenueTypeChart'), {
    type: 'doughnut',
    data: { labels:REV_TYPES, datasets:[{data:REV_TOTALS,
        backgroundColor:REV_TYPES.map(t=>typeColors[t]||'#94a3b8'),borderColor:'#fff',borderWidth:2}]},
    options: { responsive:true, maintainAspectRatio:false, cutout:'55%',
        plugins:{ legend:{display:false}, tooltip:{callbacks:{label:ctx=>' ₱'+ctx.parsed.toLocaleString('en-PH',{minimumFractionDigits:0})}} } }
});

// 5. Grave Type Bar
chartRegistry.graveTypeChart = new Chart(document.getElementById('graveTypeChart'), {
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
chartRegistry.collectionChart = new Chart(document.getElementById('collectionChart'), {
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
chartRegistry.paymentTypeTrendChart = new Chart(document.getElementById('paymentTypeTrendChart'), {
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

// 8. Delinquency Trend (new flags per month + cumulative line)
chartRegistry.delinquencyTrendChart = new Chart(document.getElementById('delinquencyTrendChart'), {
    data: {
        labels: CHART_MONTHS,
        datasets: [
            {
                type: 'bar', label: 'New Flags', data: DELINQ_NEW,
                backgroundColor: DELINQ_NEW.map((_,i)=>i===DELINQ_NEW.length-1?'#7c3aed':'rgba(124,58,237,.35)'),
                borderColor: '#6d28d9', borderWidth: 1, borderRadius: 5, borderSkipped: false,
                order: 2, yAxisID: 'y',
            },
            {
                type: 'line', label: 'Cumulative Flagged', data: DELINQ_CUMULATIVE,
                borderColor: '#0d1b2a', backgroundColor: 'rgba(13,27,42,.06)', borderWidth: 2,
                tension: .3, pointRadius: 2.5, pointBackgroundColor: '#0d1b2a', fill: true,
                order: 1, yAxisID: 'y1',
            },
        ]
    },
    options: {
        responsive: true, maintainAspectRatio: false,
        plugins: {
            legend: { position:'top', labels:{ boxWidth:12, font:{size:10} } },
            tooltip: { callbacks: { label: ctx => ' ' + ctx.dataset.label + ': ' + ctx.parsed.y } }
        },
        scales: {
            x: { grid:{display:false}, ticks:{maxRotation:45,font:{size:9}} },
            y:  { position:'left',  grid:{color:gridColor}, ticks:{precision:0}, title:{display:true,text:'New / Month',font:{size:9}} },
            y1: { position:'right', grid:{display:false},   ticks:{precision:0}, title:{display:true,text:'Cumulative',font:{size:9}} },
        }
    }
});

// 9. Compliance Funnel (horizontal bar — Active → Notification → Warning → Overdue → Ready to Flag)
chartRegistry.complianceFunnelChart = new Chart(document.getElementById('complianceFunnelChart'), {
    type: 'bar',
    data: {
        labels: ['🟢 Active', '🟡 Notification', '🟠 Warning', '🔴 Overdue', '🟣 Ready to Flag'],
        datasets: [{
            data: [MON_ACTIVE, MON_NOTIF, MON_WARN, MON_OVERDUE, MON_DELINQ],
            backgroundColor: ['#10b981', '#eab308', '#f97316', '#dc2626', '#7c3aed'],
            borderRadius: 6, borderSkipped: false,
        }]
    },
    options: {
        indexAxis: 'y',
        responsive: true, maintainAspectRatio: false,
        plugins: { legend: { display:false }, tooltip: { callbacks:{ label: ctx => ' ' + ctx.parsed.x + ' records' } } },
        scales: { x: { grid:{color:gridColor}, ticks:{precision:0} }, y: { grid:{display:false} } }
    }
});

// ═══════════════════════════════════════════════════════════════════
// EXPORT — dropdown toggle, PDF (jsPDF + autoTable + chart snapshots),
// and CSV (multi-section raw data) generation
// ═══════════════════════════════════════════════════════════════════
function toggleExportMenu(e) {
    e.stopPropagation();
    document.getElementById('exportMenu').classList.toggle('open');
}
document.addEventListener('click', function (e) {
    const menu = document.getElementById('exportMenu');
    const btn  = document.getElementById('exportToggleBtn');
    if (menu && menu.classList.contains('open') && !menu.contains(e.target) && e.target !== btn && !btn.contains(e.target)) {
        menu.classList.remove('open');
    }
});

function showExportToast(text) {
    const toast = document.getElementById('exportToast');
    document.getElementById('exportToastText').textContent = text;
    toast.classList.add('show');
    clearTimeout(window.__exportToastTimer);
    window.__exportToastTimer = setTimeout(() => toast.classList.remove('show'), 3200);
}

function peso(n) {
    return '₱' + Number(n || 0).toLocaleString('en-PH', { minimumFractionDigits: 0, maximumFractionDigits: 0 });
}

function closeExportMenu() {
    document.getElementById('exportMenu').classList.remove('open');
}

function downloadBlob(content, filename, mime) {
    const blob = new Blob([content], { type: mime });
    const url  = URL.createObjectURL(blob);
    const a    = document.createElement('a');
    a.href = url; a.download = filename;
    document.body.appendChild(a); a.click(); document.body.removeChild(a);
    URL.revokeObjectURL(url);
}

// ── CSV EXPORT ──────────────────────────────────────────────────────
function exportAnalyticsCSV() {
    closeExportMenu();
    const rows = [];
    const esc = v => {
        v = (v === null || v === undefined) ? '' : String(v);
        return /[",\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v;
    };
    const addRow = arr => rows.push(arr.map(esc).join(','));
    const blank  = () => rows.push('');
    const section = title => { blank(); addRow([title]); };

    addRow(['Cemetery Management System — Analytics Export']);
    addRow(['Generated', EXPORT_SUMMARY.generatedAt]);
    addRow(['Prepared By', EXPORT_SUMMARY.preparedBy]);
    addRow(['Reporting Window', 'Last ' + EXPORT_SUMMARY.rangeMonths + ' months']);

    section('SUMMARY KPIs');
    addRow(['Metric', 'Value']);
    addRow(['Total Revenue', EXPORT_SUMMARY.totalRevenue]);
    addRow(['Outstanding Balance', EXPORT_SUMMARY.totalOutstanding]);
    addRow(['Collection %', EXPORT_SUMMARY.collPct]);
    addRow(['Average Payment Value', EXPORT_SUMMARY.avgPaymentValue]);
    addRow(['Total Confirmed Payments', EXPORT_SUMMARY.totalConfirmedPayments]);
    addRow(['Total Records', EXPORT_SUMMARY.totalRecords]);
    addRow(['Archived Records', EXPORT_SUMMARY.totalArchived]);
    addRow(['New Records This Month', EXPORT_SUMMARY.newRecordsThisMonth]);
    addRow(['Revenue Growth (MoM %)', EXPORT_SUMMARY.revenueGrowth]);
    addRow(['Revenue Growth (YoY %)', EXPORT_SUMMARY.yoyGrowth]);
    addRow(['Best Month', EXPORT_SUMMARY.bestMonthLabel + ' — ' + peso(EXPORT_SUMMARY.bestMonthTotal)]);
    addRow(['Best Year', EXPORT_SUMMARY.bestYear + ' — ' + peso(EXPORT_SUMMARY.bestYearTotal)]);

    section('MONITORING / COMPLIANCE SNAPSHOT');
    addRow(['Status', 'Record Count']);
    addRow(['Active', MON_ACTIVE]);
    addRow(['Notification (Yr 1)', MON_NOTIF]);
    addRow(['Warning (Yr 2)', MON_WARN]);
    addRow(['Overdue (Yr 3)', MON_OVERDUE]);
    addRow(['Ready to Flag', MON_DELINQ]);

    section('TOTAL COLLECTION — PER MONTH (' + EXPORT_SUMMARY.rangeMonths + ' mo)');
    addRow(['Month', 'Revenue (PHP)']);
    CHART_MONTHS.forEach((m, i) => addRow([m, CHART_REVENUE[i]]));

    section('TOTAL COLLECTION — PER YEAR');
    addRow(['Year', 'Revenue (PHP)']);
    CHART_YEARS.forEach((y, i) => addRow([y, CHART_YEARLY_REVENUE[i]]));

    section('REVENUE BY TYPE (ALL TIME)');
    addRow(['Particulars', 'Total (PHP)']);
    REV_TYPES.forEach((t, i) => addRow([t, REV_TOTALS[i]]));

    section('RECORDS ADDED — PER MONTH (' + EXPORT_SUMMARY.rangeMonths + ' mo)');
    addRow(['Month', 'Records Added']);
    CHART_MONTHS.forEach((m, i) => addRow([m, CHART_RECORDS[i]]));

    section('GRAVE TYPE BREAKDOWN');
    addRow(['Type', 'Count']);
    GRAVE_LABELS.forEach((g, i) => addRow([g, GRAVE_COUNTS[i]]));

    section('PAYMENT TYPE TREND — PER MONTH (' + EXPORT_SUMMARY.rangeMonths + ' mo)');
    addRow(['Month', 'New Niche', 'Maintenance Fee', 'Exhume']);
    CHART_MONTHS.forEach((m, i) => addRow([m, PT_NICHE[i] || 0, PT_MAINT[i] || 0, PT_EXHUME[i] || 0]));

    section('COLLECTION PROGRESS (ACTIVE BOOK)');
    addRow(['Category', 'Paid (PHP)', 'Balance (PHP)']);
    addRow(['New Niche', COLL_NICHE_PAID, COLL_NICHE_BAL]);
    addRow(['Maintenance', COLL_MAINT_PAID, COLL_MAINT_BAL]);

    section('DELINQUENCY TREND — PER MONTH (' + EXPORT_SUMMARY.rangeMonths + ' mo)');
    addRow(['Month', 'New Flags', 'Cumulative Flagged']);
    CHART_MONTHS.forEach((m, i) => addRow([m, DELINQ_NEW[i], DELINQ_CUMULATIVE[i]]));
    addRow(['All-Time Flagged', EXPORT_SUMMARY.totalFlaggedAllTime]);
    addRow(['Avg Flagged / Month', EXPORT_SUMMARY.avgFlaggedPerMonth]);
    addRow(['Recent Trend Direction', EXPORT_SUMMARY.delinqTrendDirection]);

    section('AGING — RUNWAY TO NEXT THRESHOLD');
    addRow(['Bucket', 'Active Records']);
    AGING_LABELS.forEach((l, i) => addRow([l, AGING_COUNTS[i]]));

    section('REMINDER EFFECTIVENESS');
    addRow(['Stage', 'Reminders Sent', 'Records Reminded']);
    addRow(['Notification (Yr 1)', REMINDER_STATS.notification, REMINDER_RECORD_CNTS.notification]);
    addRow(['Warning (Yr 2)', REMINDER_STATS.warning, REMINDER_RECORD_CNTS.warning]);
    addRow(['Overdue (Yr 3)', REMINDER_STATS.overdue, REMINDER_RECORD_CNTS.overdue]);

    const csvContent = '\uFEFF' + rows.join('\n'); // BOM so Excel opens ₱/UTF-8 correctly
    const stamp = new Date().toISOString().slice(0,10);
    downloadBlob(csvContent, `cemetery-analytics-${stamp}.csv`, 'text/csv;charset=utf-8;');
    showExportToast('CSV exported successfully');
}

// ── PDF EXPORT ──────────────────────────────────────────────────────
async function exportAnalyticsPDF() {
    closeExportMenu();
    if (!window.jspdf || !window.jspdf.jsPDF) {
        showExportToast('PDF library failed to load — check your connection');
        return;
    }
    showExportToast('Building PDF…');

    const { jsPDF } = window.jspdf;
    const doc = new jsPDF({ orientation: 'p', unit: 'pt', format: 'a4' });
    const pageW = doc.internal.pageSize.getWidth();
    const margin = 40;
    let y = 0;

    // Header
    doc.setFillColor(13, 27, 42);
    doc.rect(0, 0, pageW, 70, 'F');
    doc.setTextColor(255,255,255);
    doc.setFont('helvetica', 'bold'); doc.setFontSize(16);
    doc.text('Cemetery Management System', margin, 30);
    doc.setFont('helvetica', 'normal'); doc.setFontSize(10);
    doc.text('Analytics Report — Revenue & Compliance', margin, 47);
    doc.setFontSize(9);
    doc.text(`Generated ${EXPORT_SUMMARY.generatedAt}  ·  Prepared by ${EXPORT_SUMMARY.preparedBy}  ·  Window: last ${EXPORT_SUMMARY.rangeMonths} months`, margin, 61);
    y = 92;
    doc.setTextColor(30,30,30);

    // Summary KPI table
    doc.autoTable({
        startY: y,
        margin: { left: margin, right: margin },
        head: [['Metric', 'Value']],
        body: [
            ['Total Revenue', peso(EXPORT_SUMMARY.totalRevenue)],
            ['Outstanding Balance', peso(EXPORT_SUMMARY.totalOutstanding) + ` (${EXPORT_SUMMARY.collPct}% collected)`],
            ['Average Payment Value', peso(EXPORT_SUMMARY.avgPaymentValue)],
            ['Confirmed Payments', EXPORT_SUMMARY.totalConfirmedPayments],
            ['Total Records', EXPORT_SUMMARY.totalRecords + ` (+${EXPORT_SUMMARY.newRecordsThisMonth} this month, ${EXPORT_SUMMARY.totalArchived} archived)`],
            ['Revenue Growth (MoM)', EXPORT_SUMMARY.revenueGrowth + '%'],
            ['Revenue Growth (YoY)', EXPORT_SUMMARY.yoyGrowth + '%'],
            ['Best Month', `${EXPORT_SUMMARY.bestMonthLabel} — ${peso(EXPORT_SUMMARY.bestMonthTotal)}`],
            ['Best Year', `${EXPORT_SUMMARY.bestYear} — ${peso(EXPORT_SUMMARY.bestYearTotal)}`],
        ],
        theme: 'grid', headStyles: { fillColor: [79,70,229] }, styles: { fontSize: 9, cellPadding: 5 },
    });
    y = doc.lastAutoTable.finalY + 16;

    // Compliance snapshot table
    doc.autoTable({
        startY: y,
        margin: { left: margin, right: margin },
        head: [['Compliance Status', 'Records']],
        body: [
            ['🟢 Active', MON_ACTIVE],
            ['🟡 Notification (Yr 1)', MON_NOTIF],
            ['🟠 Warning (Yr 2)', MON_WARN],
            ['🔴 Overdue (Yr 3)', MON_OVERDUE],
            ['🟣 Ready to Flag', MON_DELINQ],
        ],
        theme: 'grid', headStyles: { fillColor: [124,58,237] }, styles: { fontSize: 9, cellPadding: 5 },
    });
    y = doc.lastAutoTable.finalY + 16;

    // Chart snapshots — two per row
    const chartsToEmbed = [
        ['totalCollectionChart', 'Total Collection — Per Month'],
        ['totalCollectionYearChart', 'Total Collection — Per Year'],
        ['statusDonutChart', 'Status Breakdown'],
        ['recordsTrendChart', 'Records Added / Month'],
        ['revenueTypeChart', 'Revenue by Type'],
        ['delinquencyTrendChart', 'Delinquency Trend'],
        ['complianceFunnelChart', 'Compliance Funnel'],
        ['paymentTypeTrendChart', 'Payment Type Trend'],
    ];
    const imgW = (pageW - margin * 2 - 12) / 2;
    const imgH = imgW * 0.58;
    let col = 0;
    for (const [id, label] of chartsToEmbed) {
        const chart = chartRegistry[id];
        if (!chart) continue;
        if (y + imgH + 24 > doc.internal.pageSize.getHeight() - margin) {
            doc.addPage(); y = margin; col = 0;
        }
        const x = margin + col * (imgW + 12);
        doc.setFontSize(9); doc.setFont('helvetica', 'bold'); doc.setTextColor(30,30,30);
        doc.text(label, x, y + 10);
        try {
            const imgData = chart.toBase64Image('image/png', 1);
            doc.addImage(imgData, 'PNG', x, y + 14, imgW, imgH);
        } catch (err) { /* chart not ready — skip silently */ }
        col++;
        if (col === 2) { col = 0; y += imgH + 30; }
    }
    if (col === 1) y += imgH + 30;

    // Aging + reminder tables on a fresh page for readability
    doc.addPage(); y = margin;
    doc.setFontSize(13); doc.setFont('helvetica', 'bold');
    doc.text('Aging & Reminder Detail', margin, y); y += 14;

    doc.autoTable({
        startY: y,
        margin: { left: margin, right: margin },
        head: [['Runway to Threshold', 'Active Records']],
        body: AGING_LABELS.map((l, i) => [l, AGING_COUNTS[i]]),
        theme: 'grid', headStyles: { fillColor: [37,99,235] }, styles: { fontSize: 9, cellPadding: 5 },
    });
    y = doc.lastAutoTable.finalY + 16;

    doc.autoTable({
        startY: y,
        margin: { left: margin, right: margin },
        head: [['Reminder Stage', 'Reminders Sent', 'Records Reminded']],
        body: [
            ['Notification (Yr 1)', REMINDER_STATS.notification, REMINDER_RECORD_CNTS.notification],
            ['Warning (Yr 2)', REMINDER_STATS.warning, REMINDER_RECORD_CNTS.warning],
            ['Overdue (Yr 3)', REMINDER_STATS.overdue, REMINDER_RECORD_CNTS.overdue],
        ],
        theme: 'grid', headStyles: { fillColor: [217,119,6] }, styles: { fontSize: 9, cellPadding: 5 },
    });
    y = doc.lastAutoTable.finalY + 16;

    doc.autoTable({
        startY: y,
        margin: { left: margin, right: margin },
        head: [['Revenue by Type', 'Total (PHP)']],
        body: REV_TYPES.map((t, i) => [t, peso(REV_TOTALS[i])]),
        theme: 'grid', headStyles: { fillColor: [5,150,105] }, styles: { fontSize: 9, cellPadding: 5 },
    });

    // Footer page numbers
    const pageCount = doc.internal.getNumberOfPages();
    for (let p = 1; p <= pageCount; p++) {
        doc.setPage(p);
        doc.setFontSize(8); doc.setTextColor(140,140,140);
        doc.text(`Page ${p} of ${pageCount}`, pageW - margin, doc.internal.pageSize.getHeight() - 16, { align: 'right' });
        doc.text('No penalty · No interest · LGU policy', margin, doc.internal.pageSize.getHeight() - 16);
    }

    const stamp = new Date().toISOString().slice(0,10);
    doc.save(`cemetery-analytics-${stamp}.pdf`);
    showExportToast('PDF exported successfully');
}
</script>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>