<?php
/**
 * Staff — Reports
 * Cemetery Records & Payment Management System
 *
 * Sections:
 *  1. Summary KPI cards   (read-only, staff-visible figures)
 *  2. Collections by Type (Bar)
 *  3. Monthly Collections — current year (Line)
 *  4. Monthly New Records — current year (Bar)
 *  5. Payment Status Breakdown (Doughnut)
 *  6. Collections by Year  (multi-year Bar)
 *  7. Pull-Out Records by Block (Horizontal Bar)
 *  8. Overdue Maintenance by Month (Line)
 *  9. Top Payers table
 * 10. Recent Payments (last 30 days)
 * 11. Daily Collections — last 14 days
 *
 * Place at: /cemetery_system/staff/reports.php
 *
 * NOTE: Staff can VIEW all report data but cannot modify anything.
 *       Export (CSV) is allowed for operational use.
 *       Admin-only actions (payment verification, staff approval, etc.) are excluded.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireStaff();

$pageTitle = 'Reports';
global $db;

$today        = new DateTime();
$currentYear  = (int)$today->format('Y');
$currentMonth = (int)$today->format('n');

// ── AJAX: Monthly Collections year-switch ─────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'monthly_coll') {
    header('Content-Type: application/json');
    $yr = (int)($_GET['yr'] ?? date('Y'));
    $yr = max(2015, min((int)date('Y'), $yr));
    $db->query("SELECT MONTH(date_paid) AS m, COALESCE(SUM(amount),0) AS total
                FROM payments
                WHERE YEAR(date_paid)=:yr AND status IN ('confirmed','paid')
                  AND particulars NOT IN ('New Niche','New Floor','New Layer')
                GROUP BY MONTH(date_paid)");
    $db->bind(':yr', $yr);
    $d = array_fill(0, 12, 0);
    foreach ($db->resultSet() ?: [] as $r) $d[(int)$r['m']-1] = floatval($r['total']);
    echo json_encode(['data' => array_values($d)]);
    exit;
}

// ── AJAX: CSV exports ─────────────────────────────────────────────────────────
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $type = $_GET['type'] ?? 'collections';
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="report_' . $type . '_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');

    if ($type === 'collections') {
        fputcsv($out, ['Month', 'Total Collected (₱)']);
        $db->query("SELECT MONTH(date_paid) AS m, SUM(amount) AS total
                    FROM payments
                    WHERE YEAR(date_paid)=:yr AND status IN ('confirmed','paid')
                      AND particulars NOT IN ('New Niche','New Floor','New Layer')
                    GROUP BY MONTH(date_paid) ORDER BY m ASC");
        $db->bind(':yr', $currentYear);
        foreach ($db->resultSet() ?: [] as $r) {
            fputcsv($out, [
                date('F', mktime(0,0,0,(int)$r['m'],1)),
                number_format(floatval($r['total']),2,'.',',')
            ]);
        }
    } elseif ($type === 'top_payers') {
        fputcsv($out, ['Payer Name','Record Code','Deceased','Total Paid (₱)','Last Payment']);
        $db->query("SELECT p.payer_name, cr.record_code, cr.deceased_name,
                           SUM(p.amount) AS total, MAX(p.date_paid) AS last
                    FROM payments p
                    JOIN cemetery_records cr ON p.record_id=cr.id
                    WHERE p.status='confirmed'
                    GROUP BY p.payer_name, p.record_id
                    ORDER BY total DESC LIMIT 20");
        foreach ($db->resultSet() ?: [] as $r) {
            fputcsv($out, [
                $r['payer_name'], $r['record_code'], $r['deceased_name'],
                number_format(floatval($r['total']),2,'.',','),
                $r['last'] ?? ''
            ]);
        }
    } elseif ($type === 'overdue') {
        fputcsv($out, ['Record Code','Deceased','Block','Lot','Burial Date',
                       'Maintenance Due (₱)','Maintenance Paid (₱)','Balance (₱)']);
        $db->query("SELECT cr.record_code, cr.deceased_name, cr.block, cr.lot, cr.burial_date,
                           cr.maintenance_due,
                           COALESCE(SUM(CASE WHEN p.status='confirmed' AND p.particulars='Maintenance Fee'
                               THEN p.amount ELSE 0 END),0) AS maint_paid
                    FROM cemetery_records cr
                    LEFT JOIN payments p ON cr.id=p.record_id
                    WHERE cr.maintenance_due>0 AND cr.burial_date IS NOT NULL
                      AND DATE_ADD(cr.burial_date, INTERVAL 1 YEAR)<CURDATE()
                    GROUP BY cr.id,cr.record_code,cr.deceased_name,cr.block,
                             cr.lot,cr.burial_date,cr.maintenance_due
                    HAVING maint_paid<cr.maintenance_due
                    ORDER BY cr.burial_date ASC");
        foreach ($db->resultSet() ?: [] as $r) {
            $bal = max(0, floatval($r['maintenance_due']) - floatval($r['maint_paid']));
            fputcsv($out, [
                $r['record_code'],$r['deceased_name'],$r['block'],$r['lot'],$r['burial_date'],
                number_format(floatval($r['maintenance_due']),2,'.',','),
                number_format(floatval($r['maint_paid']),2,'.',','),
                number_format($bal,2,'.',',')
            ]);
        }
    }
    fclose($out);
    exit;
}

// ══════════════════════════════════════════════════════════════════════════════
//  DATA QUERIES
// ══════════════════════════════════════════════════════════════════════════════

// ── 1. KPI Summary ────────────────────────────────────────────────────────────
$db->query("SELECT COUNT(*) AS c FROM cemetery_records WHERE is_locked=0");
$totalRecords = (int)($db->single()['c'] ?? 0);

$db->query("SELECT COALESCE(SUM(amount),0) AS c FROM payments
            WHERE particulars='New Niche' AND status IN ('confirmed','paid')");
$nicheTotal = floatval($db->single()['c'] ?? 0);

$db->query("SELECT COALESCE(SUM(amount),0) AS c FROM payments
            WHERE particulars='Maintenance Fee' AND status IN ('confirmed','paid')");
$maintenanceTotal = floatval($db->single()['c'] ?? 0);

$db->query("SELECT COALESCE(SUM(amount),0) AS c FROM payments
            WHERE particulars='Exhume' AND status IN ('confirmed','paid')");
$exhumeTotal = floatval($db->single()['c'] ?? 0);

$db->query("SELECT COALESCE(SUM(amount),0) AS c FROM payments
            WHERE YEAR(date_paid)=:yr AND status IN ('confirmed','paid')");
$db->bind(':yr', $currentYear);
$yearCollected = floatval($db->single()['c'] ?? 0);

$db->query("SELECT COALESCE(SUM(amount),0) AS c FROM payments
            WHERE MONTH(date_paid)=:m AND YEAR(date_paid)=:yr AND status IN ('confirmed','paid')");
$db->bind(':m', $currentMonth);
$db->bind(':yr', $currentYear);
$monthCollected = floatval($db->single()['c'] ?? 0);

// Staff CAN see pending count (for operational awareness) but cannot verify
$db->query("SELECT COUNT(*) AS c FROM payments WHERE status='pending'");
$pendingCount = (int)($db->single()['c'] ?? 0);

// Pull-out count
$db->query("
    SELECT COUNT(*) AS c FROM (
        SELECT cr.id FROM cemetery_records cr
        LEFT JOIN (
            SELECT record_id, MAX(date_paid) AS lp
            FROM payments WHERE status='confirmed' GROUP BY record_id
        ) lp ON cr.id=lp.record_id
        WHERE cr.is_locked=0
          AND (
            (lp.lp IS NULL AND cr.burial_date IS NOT NULL
             AND cr.burial_date <= DATE_SUB(CURDATE(), INTERVAL 5 YEAR))
            OR (lp.lp IS NOT NULL AND lp.lp <= DATE_SUB(CURDATE(), INTERVAL 5 YEAR))
          )
          AND (COALESCE(cr.total_due,0)+COALESCE(cr.maintenance_due,0)
               +COALESCE(cr.exhume_due,0)) > 0
    ) x
");
$pulloutCount = (int)($db->single()['c'] ?? 0);

// Overdue maintenance count
$db->query("
    SELECT COUNT(*) AS c FROM (
        SELECT cr.id FROM cemetery_records cr
        LEFT JOIN (
            SELECT record_id, SUM(amount) AS pd
            FROM payments WHERE particulars='Maintenance Fee' AND status='confirmed'
            GROUP BY record_id
        ) mp ON cr.id=mp.record_id
        WHERE cr.maintenance_due>0 AND COALESCE(mp.pd,0)<cr.maintenance_due
          AND cr.burial_date IS NOT NULL
          AND DATE_ADD(cr.burial_date, INTERVAL 1 YEAR)<CURDATE()
    ) x
");
$overdueCount = (int)($db->single()['c'] ?? 0);

// Total outstanding balance
$db->query("
    SELECT COALESCE(SUM(
        GREATEST(0, cr.total_due      - COALESCE(ps.niche_paid,0)) +
        GREATEST(0, cr.maintenance_due- COALESCE(ps.maint_paid,0)) +
        GREATEST(0, cr.exhume_due     - COALESCE(ps.exhume_paid,0))
    ),0) AS c
    FROM cemetery_records cr
    LEFT JOIN (
        SELECT record_id,
            SUM(CASE WHEN particulars='New Niche'      THEN amount ELSE 0 END) AS niche_paid,
            SUM(CASE WHEN particulars='Maintenance Fee' THEN amount ELSE 0 END) AS maint_paid,
            SUM(CASE WHEN particulars='Exhume'          THEN amount ELSE 0 END) AS exhume_paid
        FROM payments WHERE status='confirmed' GROUP BY record_id
    ) ps ON ps.record_id=cr.id
    WHERE cr.is_locked=0
");
$totalOutstanding = floatval($db->single()['c'] ?? 0);

// ── 2. Collections by Type ────────────────────────────────────────────────────
$db->query("
    SELECT
        CASE
            WHEN particulars LIKE '%Exhume%' OR particulars='Exhume' THEN 'Exhume Fee'
            WHEN particulars LIKE '%Maintenance%'                     THEN 'Maintenance Fee'
            WHEN particulars LIKE '%Penalty%'                         THEN 'Penalty (25%)'
            WHEN particulars='New Niche'                              THEN 'New Niche'
            ELSE particulars
        END AS type_label,
        COALESCE(SUM(amount),0) AS total
    FROM payments
    WHERE status IN ('confirmed','paid')
    GROUP BY type_label
    ORDER BY total DESC
");
$typeRows    = $db->resultSet() ?: [];
$typeLabels  = array_column($typeRows, 'type_label');
$typeAmounts = array_map(fn($r) => floatval($r['total']), $typeRows);

// ── 3. Monthly Collections — current year ─────────────────────────────────────
$db->query("
    SELECT MONTH(date_paid) AS m, COALESCE(SUM(amount),0) AS total
    FROM payments
    WHERE YEAR(date_paid)=:yr AND status IN ('confirmed','paid')
      AND particulars NOT IN ('New Niche','New Floor','New Layer')
    GROUP BY MONTH(date_paid)
");
$db->bind(':yr', $currentYear);
$monthlyColl = array_fill(0, 12, 0);
foreach ($db->resultSet() ?: [] as $r) $monthlyColl[(int)$r['m']-1] = floatval($r['total']);

// ── 4. Monthly New Records — current year ─────────────────────────────────────
$db->query("SELECT MONTH(created_at) AS m, COUNT(*) AS cnt
            FROM cemetery_records WHERE YEAR(created_at)=:yr GROUP BY MONTH(created_at)");
$db->bind(':yr', $currentYear);
$monthlyRecs = array_fill(0, 12, 0);
foreach ($db->resultSet() ?: [] as $r) $monthlyRecs[(int)$r['m']-1] = (int)$r['cnt'];

// ── 5. Payment Status Breakdown ───────────────────────────────────────────────
$db->query("
    SELECT cr.id,
        COALESCE(cr.total_due,0)+COALESCE(cr.maintenance_due,0)
            +COALESCE(cr.exhume_due,0) AS total_due,
        COALESCE(ps.niche_paid,0)+COALESCE(ps.maint_paid,0)
            +COALESCE(ps.exhume_paid,0) AS total_paid
    FROM cemetery_records cr
    LEFT JOIN (
        SELECT record_id,
            SUM(CASE WHEN particulars='New Niche'       THEN amount ELSE 0 END) AS niche_paid,
            SUM(CASE WHEN particulars='Maintenance Fee'  THEN amount ELSE 0 END) AS maint_paid,
            SUM(CASE WHEN particulars='Exhume'           THEN amount ELSE 0 END) AS exhume_paid
        FROM payments WHERE status='confirmed' GROUP BY record_id
    ) ps ON ps.record_id=cr.id
    WHERE cr.is_locked=0
");
$statusRows = $db->resultSet() ?: [];
$paidCnt=0; $partCnt=0; $unpaidCnt=0;
foreach ($statusRows as $r) {
    $bal  = max(0, floatval($r['total_due']) - floatval($r['total_paid']));
    $paid = floatval($r['total_paid']);
    if ($bal <= 0 && $paid > 0)    $paidCnt++;
    elseif ($paid > 0 && $bal > 0) $partCnt++;
    else                            $unpaidCnt++;
}

// ── 6. Multi-year Collections (last 5 years) ──────────────────────────────────
$multiYearData=[];  $multiYearLabels=[];
for ($y=$currentYear-4; $y<=$currentYear; $y++) {
    $db->query("SELECT COALESCE(SUM(amount),0) AS c FROM payments
                WHERE YEAR(date_paid)=:y AND status IN ('confirmed','paid')");
    $db->bind(':y', $y);
    $multiYearLabels[] = (string)$y;
    $multiYearData[]   = floatval($db->single()['c'] ?? 0);
}

// ── 7. Pull-out by Block ──────────────────────────────────────────────────────
$db->query("
    SELECT cr.block, COUNT(*) AS cnt
    FROM cemetery_records cr
    LEFT JOIN (
        SELECT record_id, MAX(date_paid) AS lp
        FROM payments WHERE status='confirmed' GROUP BY record_id
    ) lp ON cr.id=lp.record_id
    WHERE cr.is_locked=0 AND (
        (lp.lp IS NULL AND cr.burial_date IS NOT NULL
         AND cr.burial_date<=DATE_SUB(CURDATE(),INTERVAL 5 YEAR))
        OR (lp.lp IS NOT NULL AND lp.lp<=DATE_SUB(CURDATE(),INTERVAL 5 YEAR))
    )
    AND (COALESCE(cr.total_due,0)+COALESCE(cr.maintenance_due,0)
         +COALESCE(cr.exhume_due,0))>0
    GROUP BY cr.block ORDER BY cnt DESC LIMIT 10
");
$poBlock       = $db->resultSet() ?: [];
$poBlockLabels = array_map(fn($r) => 'Block '.($r['block']?:'N/A'), $poBlock);
$poBlockData   = array_map(fn($r) => (int)$r['cnt'], $poBlock);

// ── 8. Overdue Maintenance by Month ──────────────────────────────────────────
$db->query("
    SELECT MONTH(cr.burial_date) AS m, COUNT(*) AS cnt
    FROM cemetery_records cr
    LEFT JOIN (
        SELECT record_id, SUM(amount) AS pd
        FROM payments WHERE particulars='Maintenance Fee' AND status='confirmed'
        GROUP BY record_id
    ) mp ON cr.id=mp.record_id
    WHERE cr.maintenance_due>0 AND COALESCE(mp.pd,0)<cr.maintenance_due
      AND cr.burial_date IS NOT NULL
      AND DATE_ADD(cr.burial_date, INTERVAL 1 YEAR)<CURDATE()
      AND YEAR(cr.burial_date)=:yr
    GROUP BY MONTH(cr.burial_date)
");
$db->bind(':yr', $currentYear-1);
$overdueByMonth = array_fill(0, 12, 0);
foreach ($db->resultSet() ?: [] as $r) $overdueByMonth[(int)$r['m']-1] = (int)$r['cnt'];

// ── 9. Top Payers ─────────────────────────────────────────────────────────────
$db->query("
    SELECT p.payer_name, cr.record_code, cr.deceased_name, cr.block, cr.lot,
           SUM(p.amount) AS total_paid, MAX(p.date_paid) AS last_payment,
           COUNT(p.id) AS tx_count
    FROM payments p
    JOIN cemetery_records cr ON p.record_id=cr.id
    WHERE p.status='confirmed'
    GROUP BY p.payer_name, p.record_id
    ORDER BY total_paid DESC
    LIMIT 15
");
$topPayers = $db->resultSet() ?: [];

// ── 10. Recent Payments (last 30 days) ────────────────────────────────────────
$db->query("
    SELECT p.or_number, p.payer_name, p.amount, p.particulars, p.date_paid,
           cr.deceased_name, cr.record_code
    FROM payments p
    JOIN cemetery_records cr ON p.record_id=cr.id
    WHERE p.status='confirmed'
      AND p.date_paid >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
    ORDER BY p.date_paid DESC
    LIMIT 20
");
$recentPayments = $db->resultSet() ?: [];

// ── 11. Daily Collections — last 14 days ──────────────────────────────────────
$dailyMap=[];
$db->query("
    SELECT DATE(date_paid) AS d, COALESCE(SUM(amount),0) AS total
    FROM payments
    WHERE date_paid>=DATE_SUB(CURDATE(),INTERVAL 13 DAY) AND status IN ('confirmed','paid')
    GROUP BY DATE(date_paid) ORDER BY d ASC
");
foreach ($db->resultSet() ?: [] as $r) $dailyMap[$r['d']] = floatval($r['total']);
$dailyLabels=[]; $dailyData=[];
for ($i=13;$i>=0;$i--) {
    $dt=date('Y-m-d',strtotime("-{$i} days"));
    $dailyLabels[]=date('M j',strtotime($dt));
    $dailyData[]  =$dailyMap[$dt]??0;
}

// ── Month names ────────────────────────────────────────────────────────────────
$months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];

// ── Year-over-year growth ─────────────────────────────────────────────────────
$collectionGrowth = 0;
if (count($multiYearData) >= 2 && $multiYearData[count($multiYearData)-2] > 0) {
    $prev = $multiYearData[count($multiYearData)-2];
    $curr = $multiYearData[count($multiYearData)-1];
    $collectionGrowth = round((($curr - $prev) / $prev) * 100, 1);
}
?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">

<style>
/* ══════════════════════════════════════════════════════════
   REPORTS PAGE — Staff v1.0
   (same visual design as admin, staff-role paths)
   ══════════════════════════════════════════════════════════ */
:root{
    --rpt-ink:    #1c2536;
    --rpt-sub:    #64748b;
    --rpt-border: #e1e7ef;
    --rpt-bg:     #f0f4f8;
    --rpt-white:  #ffffff;
    --rpt-accent: #6366f1;
    --rpt-navy:   #0d1b2a;
    --rpt-radius: 14px;
    --rpt-shadow: 0 2px 14px rgba(13,27,42,.08);
}
.rpt-page{ font-family:'Sora',sans-serif; }

/* ── page header ── */
.rpt-header{
    background:linear-gradient(135deg,#0d1b2a 0%,#1b3a6e 55%,#0d2d4a 100%);
    border-radius:18px; padding:1.6rem 2rem; margin-bottom:1.6rem;
    display:flex; align-items:center; justify-content:space-between;
    flex-wrap:wrap; gap:1rem;
}
.rpt-header-left{ display:flex; align-items:center; gap:1rem; }
.rpt-header-icon{
    width:52px; height:52px; border-radius:14px;
    background:rgba(99,102,241,.25); border:1.5px solid rgba(99,102,241,.4);
    display:flex; align-items:center; justify-content:center;
    font-size:1.4rem; color:#a5b4fc; flex-shrink:0;
}
.rpt-header-title{ font-size:1.35rem; font-weight:800; color:#fff; line-height:1.2; }
.rpt-header-sub  { font-size:.75rem; color:rgba(255,255,255,.5); margin-top:3px; }
.rpt-header-actions{ display:flex; gap:.6rem; flex-wrap:wrap; }

/* ── staff read-only notice ── */
.rpt-staff-notice{
    background:linear-gradient(135deg,#eff6ff,#dbeafe);
    border:1.5px solid #93c5fd; border-radius:12px;
    padding:.75rem 1.1rem; margin-bottom:1.4rem;
    display:flex; align-items:center; gap:.65rem;
    font-size:.8rem; color:#1d4ed8; font-weight:600;
}
.rpt-staff-notice i{ font-size:1rem; flex-shrink:0; }

/* ── KPI grid ── */
.rpt-kpi-grid{
    display:grid;
    grid-template-columns:repeat(auto-fill,minmax(190px,1fr));
    gap:1rem; margin-bottom:1.6rem;
}
.rpt-kpi{
    background:var(--rpt-white); border:1.5px solid var(--rpt-border);
    border-radius:var(--rpt-radius); box-shadow:var(--rpt-shadow);
    padding:1.1rem 1.2rem; position:relative; overflow:hidden;
    transition:transform .15s, box-shadow .15s;
}
.rpt-kpi:hover{ transform:translateY(-2px); box-shadow:0 6px 22px rgba(13,27,42,.12); }
.rpt-kpi::before{
    content:''; position:absolute; top:0; left:0; right:0; height:3px;
    background:var(--kpi-color,#6366f1);
    border-radius:var(--rpt-radius) var(--rpt-radius) 0 0;
}
.rpt-kpi-icon{
    width:40px; height:40px; border-radius:11px;
    display:flex; align-items:center; justify-content:center;
    font-size:1rem; margin-bottom:.75rem;
    background:var(--kpi-icon-bg,#eef0ff); color:var(--kpi-color,#6366f1);
}
.rpt-kpi-val { font-size:1.45rem; font-weight:800; color:var(--rpt-ink); line-height:1.1; }
.rpt-kpi-lbl { font-size:.69rem; color:var(--rpt-sub); font-weight:600; margin-top:3px; text-transform:uppercase; letter-spacing:.04em; }
.rpt-kpi-trend{
    display:inline-flex; align-items:center; gap:3px;
    font-size:.68rem; font-weight:700; margin-top:.4rem;
    padding:2px 8px; border-radius:20px;
}
.kpi-trend-up  { background:#dcfce7; color:#16a34a; }
.kpi-trend-dn  { background:#fee2e2; color:#dc2626; }
.kpi-trend-neu { background:#f1f5f9; color:#64748b; }

/* ── section card ── */
.rpt-card{
    background:var(--rpt-white); border:1.5px solid var(--rpt-border);
    border-radius:var(--rpt-radius); box-shadow:var(--rpt-shadow);
    margin-bottom:1.4rem; overflow:hidden;
}
.rpt-card-head{
    padding:.9rem 1.3rem; border-bottom:1.5px solid var(--rpt-border);
    display:flex; align-items:center; justify-content:space-between;
    flex-wrap:wrap; gap:.6rem;
}
.rpt-card-title{
    font-size:.85rem; font-weight:700; color:var(--rpt-ink);
    display:flex; align-items:center; gap:.5rem;
}
.rpt-card-title i{ color:var(--rpt-accent); }
.rpt-card-body{ padding:1.2rem 1.3rem; }

/* ── chart wrapper ── */
.rpt-chart-wrap{ position:relative; width:100%; }

/* ── 2-col grid ── */
.rpt-two-col{
    display:grid; grid-template-columns:1fr 1fr;
    gap:1.4rem; margin-bottom:1.4rem;
}
@media(max-width:880px){ .rpt-two-col{ grid-template-columns:1fr; } }

/* ── table ── */
.rpt-table{ width:100%; border-collapse:collapse; font-size:.8rem; }
.rpt-table thead th{
    padding:.6rem .9rem; font-size:.65rem; font-weight:700;
    text-transform:uppercase; letter-spacing:.07em; color:var(--rpt-sub);
    background:#f8fafc; border-bottom:1.5px solid var(--rpt-border); white-space:nowrap;
}
.rpt-table tbody tr{ border-bottom:1px solid #f1f5f9; transition:background .12s; }
.rpt-table tbody tr:hover{ background:#f8faff; }
.rpt-table tbody tr:last-child{ border-bottom:none; }
.rpt-table td{ padding:.6rem .9rem; color:var(--rpt-ink); vertical-align:middle; }
.rpt-table .mono{ font-family:'JetBrains Mono',monospace; font-size:.75rem; }
.rpt-table .amount{ font-weight:700; color:#16a34a; }
.rpt-rank{
    width:24px; height:24px; border-radius:50%;
    display:inline-flex; align-items:center; justify-content:center;
    font-size:.65rem; font-weight:800; flex-shrink:0;
}
.rpt-rank-1{ background:#fef9c3; color:#a16207; }
.rpt-rank-2{ background:#f1f5f9; color:#374151; }
.rpt-rank-3{ background:#fff7ed; color:#c2410c; }
.rpt-rank-n{ background:#f8fafc; color:#94a3b8; }

/* ── export btn ── */
.rpt-export-btn{
    display:inline-flex; align-items:center; gap:5px;
    padding:6px 14px; border-radius:9px; font-size:.75rem; font-weight:600;
    border:1.5px solid; cursor:pointer; font-family:'Sora',sans-serif;
    transition:background .15s, transform .1s; text-decoration:none;
}
.rpt-export-btn:active{ transform:scale(.96); }
.rpt-export-green{ background:#f0fdf4; color:#16a34a; border-color:#86efac; }
.rpt-export-green:hover{ background:#dcfce7; color:#15803d; text-decoration:none; }
.rpt-export-blue{ background:#eff6ff; color:#1d4ed8; border-color:#93c5fd; }
.rpt-export-blue:hover{ background:#dbeafe; color:#1e40af; text-decoration:none; }
.rpt-export-ink{ background:#1e293b; color:#fff; border-color:#1e293b; }
.rpt-export-ink:hover{ background:#0f172a; text-decoration:none; }

/* ── year filter select ── */
.rpt-filter-select{
    padding:.45rem .9rem; border:1.5px solid var(--rpt-border); border-radius:9px;
    font-size:.78rem; font-family:'Sora',sans-serif; color:var(--rpt-ink);
    background:#f8fafc; outline:none; cursor:pointer;
    transition:border-color .15s, box-shadow .15s;
}
.rpt-filter-select:focus{
    border-color:#6366f1;
    box-shadow:0 0 0 3px rgba(99,102,241,.12);
    background:#fff;
}

/* ── toast ── */
.rpt-toast{
    position:fixed; bottom:26px; right:26px; z-index:9999;
    min-width:260px; background:#fff; border:1.5px solid #e1e7ef;
    border-radius:13px; box-shadow:0 8px 28px rgba(0,0,0,.13);
    padding:.85rem 1rem; display:flex; align-items:center; gap:.7rem;
    transform:translateY(20px); opacity:0;
    transition:transform .28s ease,opacity .28s ease; pointer-events:none;
}
.rpt-toast.show{ transform:translateY(0); opacity:1; pointer-events:auto; }
.rpt-toast.t-success{ border-left:4px solid #22c55e; }
.rpt-toast.t-error  { border-left:4px solid #ef4444; }

/* ── print ── */
@media print {
    #appSidebar,#appTopbar,.rpt-header-actions,.rpt-staff-notice{ display:none !important; }
    #appMain{ margin-left:0 !important; }
    .rpt-card{ break-inside:avoid; }
}
</style>

<div class="rpt-page">

<!-- ── Page header ── -->
<div class="rpt-header">
    <div class="rpt-header-left">
        <div class="rpt-header-icon"><i class="bi bi-bar-chart-line-fill"></i></div>
        <div>
            <div class="rpt-header-title">Reports &amp; Analytics</div>
            <div class="rpt-header-sub">
                Cemetery Records &amp; Payment Management System
                &nbsp;·&nbsp; <?= date('F j, Y') ?>
            </div>
        </div>
    </div>
    <div class="rpt-header-actions">
        <button class="rpt-export-btn rpt-export-ink" onclick="window.print()">
            <i class="bi bi-printer"></i> Print Report
        </button>
        <a class="rpt-export-btn rpt-export-green" href="?export=csv&type=collections">
            <i class="bi bi-download"></i> Collections CSV
        </a>
        <a class="rpt-export-btn rpt-export-green" href="?export=csv&type=top_payers">
            <i class="bi bi-people"></i> Top Payers CSV
        </a>
        <a class="rpt-export-btn rpt-export-green" href="?export=csv&type=overdue">
            <i class="bi bi-exclamation-triangle"></i> Overdue CSV
        </a>
    </div>
</div>

<!-- ── Staff read-only notice ── -->
<div class="rpt-staff-notice">
    <i class="bi bi-info-circle-fill"></i>
    You are viewing reports in <strong>read-only mode</strong>. Data is live from the system database.
    For payment verification or staff management, contact an administrator.
</div>

<!-- ── KPI Cards ── -->
<div class="rpt-kpi-grid">

    <div class="rpt-kpi" style="--kpi-color:#6366f1;--kpi-icon-bg:#eef0ff;">
        <div class="rpt-kpi-icon"><i class="bi bi-folder2-open"></i></div>
        <div class="rpt-kpi-val"><?= number_format($totalRecords) ?></div>
        <div class="rpt-kpi-lbl">Total Active Records</div>
        <span class="rpt-kpi-trend kpi-trend-neu"><i class="bi bi-database"></i> System-wide</span>
    </div>

    <div class="rpt-kpi" style="--kpi-color:#16a34a;--kpi-icon-bg:#dcfce7;">
        <div class="rpt-kpi-icon"><i class="bi bi-house-door-fill"></i></div>
        <div class="rpt-kpi-val">₱<?= number_format($nicheTotal,2) ?></div>
        <div class="rpt-kpi-lbl">Niche Total</div>
        <span class="rpt-kpi-trend kpi-trend-neu"><i class="bi bi-wallet2"></i> New Niche payments</span>
    </div>

    <div class="rpt-kpi" style="--kpi-color:#2563eb;--kpi-icon-bg:#dbeafe;">
        <div class="rpt-kpi-icon"><i class="bi bi-tools"></i></div>
        <div class="rpt-kpi-val">₱<?= number_format($maintenanceTotal,2) ?></div>
        <div class="rpt-kpi-lbl">Maintenance Total</div>
        <span class="rpt-kpi-trend kpi-trend-neu"><i class="bi bi-wrench"></i> Maintenance Fee payments</span>
    </div>

    <div class="rpt-kpi" style="--kpi-color:#dc2626;--kpi-icon-bg:#fff1f2;">
        <div class="rpt-kpi-icon"><i class="bi bi-box-arrow-up"></i></div>
        <div class="rpt-kpi-val">₱<?= number_format($exhumeTotal,2) ?></div>
        <div class="rpt-kpi-lbl">Exhume Total</div>
        <span class="rpt-kpi-trend kpi-trend-neu"><i class="bi bi-clipboard-check"></i> Exhume payments</span>
    </div>

    

   

    <div class="rpt-kpi" style="--kpi-color:#dc2626;--kpi-icon-bg:#fee2e2;">
        <div class="rpt-kpi-icon"><i class="bi bi-exclamation-triangle-fill"></i></div>
        <div class="rpt-kpi-val">₱<?= number_format($totalOutstanding,0) ?></div>
        <div class="rpt-kpi-lbl">Total Outstanding</div>
        <span class="rpt-kpi-trend kpi-trend-dn"><i class="bi bi-dash-circle"></i> Unpaid balance</span>
    </div>

    <div class="rpt-kpi" style="--kpi-color:#7c3aed;--kpi-icon-bg:#ede9fe;">
        <div class="rpt-kpi-icon"><i class="bi bi-hourglass-split"></i></div>
        <div class="rpt-kpi-val"><?= number_format($pendingCount) ?></div>
        <div class="rpt-kpi-lbl">Pending Payments</div>
        <span class="rpt-kpi-trend kpi-trend-neu"><i class="bi bi-clock-history"></i> Awaiting admin review</span>
    </div>

    <div class="rpt-kpi" style="--kpi-color:#1e293b;--kpi-icon-bg:#f1f5f9;">
        <div class="rpt-kpi-icon"><i class="bi bi-x-octagon-fill"></i></div>
        <div class="rpt-kpi-val"><?= number_format($pulloutCount) ?></div>
        <div class="rpt-kpi-lbl">For Pull-Out</div>
        <span class="rpt-kpi-trend kpi-trend-dn"><i class="bi bi-arrow-up-right"></i> Unpaid 5+ yrs</span>
    </div>

    <div class="rpt-kpi" style="--kpi-color:#ea580c;--kpi-icon-bg:#fff7ed;">
        <div class="rpt-kpi-icon"><i class="bi bi-flag-fill"></i></div>
        <div class="rpt-kpi-val"><?= number_format($overdueCount) ?></div>
        <div class="rpt-kpi-lbl">Overdue Maintenance</div>
        <span class="rpt-kpi-trend kpi-trend-dn"><i class="bi bi-exclamation-circle"></i> Past due date</span>
    </div>

</div>

<!-- ── Row 1: Monthly Collections + Payment Status ── -->
<div class="rpt-two-col">

    <div class="rpt-card">
        <div class="rpt-card-head">
            <div class="rpt-card-title">
                <i class="bi bi-graph-up-arrow"></i> Monthly Collections — <?= $currentYear ?>
            </div>
            <select class="rpt-filter-select" id="monthlyCorrYear" onchange="switchMonthlyYear(this.value)">
                <?php for($y=$currentYear;$y>=$currentYear-4;$y--): ?>
                <option value="<?=$y?>" <?=$y===$currentYear?'selected':''?>><?=$y?></option>
                <?php endfor; ?>
            </select>
        </div>
        <div class="rpt-card-body">
            <div class="rpt-chart-wrap" style="height:240px;">
                <canvas id="monthlyCollChart"></canvas>
            </div>
        </div>
    </div>

    <div class="rpt-card">
        <div class="rpt-card-head">
            <div class="rpt-card-title"><i class="bi bi-pie-chart-fill"></i> Payment Status Breakdown</div>
        </div>
        <div class="rpt-card-body" style="display:flex;align-items:center;gap:1.4rem;flex-wrap:wrap;">
            <div class="rpt-chart-wrap" style="height:220px;width:220px;flex-shrink:0;">
                <canvas id="statusDoughnut"></canvas>
            </div>
            <div style="flex:1;min-width:140px;">
                <?php
                $statusItems = [
                    ['Fully Paid',    $paidCnt,      '#16a34a','#dcfce7'],
                    ['Partial',       $partCnt,      '#d97706','#fef3c7'],
                    ['Unpaid',        $unpaidCnt,    '#dc2626','#fee2e2'],
                    ['Pull-Out',      $pulloutCount, '#1e293b','#f1f5f9'],
                    ['Overdue Maint.',$overdueCount, '#ea580c','#fff7ed'],
                ];
                $statusTotal = max(1, $paidCnt+$partCnt+$unpaidCnt);
                foreach ($statusItems as [$lbl,$cnt,$col,$bg]):
                    $pct = $statusTotal > 0 ? round($cnt/$statusTotal*100,1) : 0;
                ?>
                <div style="display:flex;align-items:center;justify-content:space-between;
                            padding:.38rem 0;border-bottom:1px solid #f1f5f9;">
                    <div style="display:flex;align-items:center;gap:.5rem;">
                        <div style="width:10px;height:10px;border-radius:3px;
                                    background:<?=$col?>;flex-shrink:0;"></div>
                        <span style="font-size:.75rem;font-weight:600;color:#374151;"><?=$lbl?></span>
                    </div>
                    <div style="text-align:right;">
                        <span style="font-size:.8rem;font-weight:800;color:<?=$col?>;">
                            <?=number_format($cnt)?>
                        </span>
                        <span style="font-size:.65rem;color:#94a3b8;margin-left:4px;"><?=$pct?>%</span>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

</div>

<!-- ── Row 2: Collections by Type + Multi-year ── -->
<div class="rpt-two-col">

    <div class="rpt-card">
        <div class="rpt-card-head">
            <div class="rpt-card-title">
                <i class="bi bi-bar-chart-fill"></i> Collections by Payment Type
            </div>
        </div>
        <div class="rpt-card-body">
            <div class="rpt-chart-wrap" style="height:240px;">
                <canvas id="typeBarChart"></canvas>
            </div>
        </div>
    </div>

    <div class="rpt-card">
        <div class="rpt-card-head">
            <div class="rpt-card-title">
                <i class="bi bi-calendar-range"></i> Year-over-Year Collections
            </div>
        </div>
        <div class="rpt-card-body">
            <div class="rpt-chart-wrap" style="height:240px;">
                <canvas id="multiYearChart"></canvas>
            </div>
        </div>
    </div>

</div>

<!-- ── Row 3: Monthly New Records + Daily Collections ── -->
<div class="rpt-two-col">

    <div class="rpt-card">
        <div class="rpt-card-head">
            <div class="rpt-card-title">
                <i class="bi bi-folder-plus"></i> Monthly New Records — <?= $currentYear ?>
            </div>
        </div>
        <div class="rpt-card-body">
            <div class="rpt-chart-wrap" style="height:220px;">
                <canvas id="monthlyRecsChart"></canvas>
            </div>
        </div>
    </div>

    <div class="rpt-card">
        <div class="rpt-card-head">
            <div class="rpt-card-title">
                <i class="bi bi-activity"></i> Daily Collections — Last 14 Days
            </div>
        </div>
        <div class="rpt-card-body">
            <div class="rpt-chart-wrap" style="height:220px;">
                <canvas id="dailyChart"></canvas>
            </div>
        </div>
    </div>

</div>

<!-- ── Row 4: Pull-Out by Block + Overdue by Month ── -->
<div class="rpt-two-col">

    <div class="rpt-card">
        <div class="rpt-card-head">
            <div class="rpt-card-title">
                <i class="bi bi-x-octagon-fill" style="color:#1e293b;"></i>
                Pull-Out Records by Block
            </div>
        </div>
        <div class="rpt-card-body">
            <?php if (empty($poBlockLabels)): ?>
            <div style="text-align:center;padding:2rem;color:#94a3b8;font-size:.8rem;">
                <i class="bi bi-check-circle-fill"
                   style="font-size:2rem;color:#22c55e;display:block;margin-bottom:.5rem;"></i>
                No pull-out records found.
            </div>
            <?php else: ?>
            <div class="rpt-chart-wrap" style="height:<?= max(200, count($poBlockLabels)*42) ?>px;">
                <canvas id="pulloutBlockChart"></canvas>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="rpt-card">
        <div class="rpt-card-head">
            <div class="rpt-card-title">
                <i class="bi bi-exclamation-triangle-fill" style="color:#ea580c;"></i>
                Overdue Maintenance — Monthly
            </div>
        </div>
        <div class="rpt-card-body">
            <div class="rpt-chart-wrap" style="height:240px;">
                <canvas id="overdueMonthChart"></canvas>
            </div>
        </div>
    </div>

</div>

<!-- ── Top Payers Table ── -->
<div class="rpt-card">
    <div class="rpt-card-head">
        <div class="rpt-card-title"><i class="bi bi-trophy-fill"></i> Top Payers</div>
        <a class="rpt-export-btn rpt-export-green" href="?export=csv&type=top_payers">
            <i class="bi bi-download"></i> Export CSV
        </a>
    </div>
    <div style="overflow-x:auto;">
    <table class="rpt-table">
        <thead>
            <tr>
                <th>#</th>
                <th>Payer Name</th>
                <th>Record Code</th>
                <th>Deceased</th>
                <th>Block / Lot</th>
                <th>Transactions</th>
                <th>Total Paid</th>
                <th>Last Payment</th>
            </tr>
        </thead>
        <tbody>
        <?php if (empty($topPayers)): ?>
        <tr>
            <td colspan="8" style="text-align:center;padding:2rem;color:#94a3b8;">
                No confirmed payments on record.
            </td>
        </tr>
        <?php else: ?>
        <?php foreach ($topPayers as $i => $p): $rank=$i+1; ?>
        <tr>
            <td>
                <span class="rpt-rank <?= $rank===1?'rpt-rank-1':($rank===2?'rpt-rank-2':($rank===3?'rpt-rank-3':'rpt-rank-n')) ?>">
                    <?= $rank<=3 ? ['🥇','🥈','🥉'][$rank-1] : $rank ?>
                </span>
            </td>
            <td style="font-weight:700;color:#1c2536;">
                <?= htmlspecialchars($p['payer_name'] ?? '—') ?>
            </td>
            <td>
                <span class="mono" style="color:#6366f1;">
                    <?= htmlspecialchars($p['record_code']) ?>
                </span>
            </td>
            <td><?= htmlspecialchars($p['deceased_name']) ?></td>
            <td style="color:#64748b;">
                Blk <?= htmlspecialchars($p['block']??'—') ?> /
                Lot <?= htmlspecialchars($p['lot']??'—') ?>
            </td>
            <td style="text-align:center;font-weight:700;color:#374151;">
                <?= number_format((int)$p['tx_count']) ?>
            </td>
            <td><span class="amount">₱<?= number_format(floatval($p['total_paid']),2) ?></span></td>
            <td style="color:#64748b;font-size:.75rem;">
                <?= !empty($p['last_payment'])
                    ? date('M j, Y', strtotime($p['last_payment'])) : '—' ?>
            </td>
        </tr>
        <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
    </table>
    </div>
</div>

<!-- ── Recent Payments Table ── -->
<div class="rpt-card">
    <div class="rpt-card-head">
        <div class="rpt-card-title">
            <i class="bi bi-clock-history"></i> Recent Payments
            <small style="font-weight:400;color:#94a3b8;margin-left:.4rem;">Last 30 days</small>
        </div>
        <a class="rpt-export-btn rpt-export-blue" href="payments_history.php">
            <i class="bi bi-arrow-right"></i> Full History
        </a>
    </div>
    <div style="overflow-x:auto;">
    <table class="rpt-table">
        <thead>
            <tr>
                <th>OR #</th>
                <th>Payer</th>
                <th>Deceased</th>
                <th>Record Code</th>
                <th>Type</th>
                <th>Amount</th>
                <th>Date Paid</th>
            </tr>
        </thead>
        <tbody>
        <?php if (empty($recentPayments)): ?>
        <tr>
            <td colspan="7" style="text-align:center;padding:2rem;color:#94a3b8;">
                No confirmed payments in the last 30 days.
            </td>
        </tr>
        <?php else: ?>
        <?php foreach ($recentPayments as $p): ?>
        <tr>
            <td>
                <span class="mono" style="color:#6366f1;">
                    <?= htmlspecialchars($p['or_number'] ?? '—') ?>
                </span>
            </td>
            <td style="font-weight:600;"><?= htmlspecialchars($p['payer_name'] ?? '—') ?></td>
            <td style="color:#64748b;"><?= htmlspecialchars($p['deceased_name']) ?></td>
            <td>
                <span class="mono" style="font-size:.72rem;color:#94a3b8;">
                    <?= htmlspecialchars($p['record_code']) ?>
                </span>
            </td>
            <td>
                <?php
                $typeCol = [
                    'New Niche'       => ['#eef0ff','#4338ca'],
                    'Maintenance Fee' => ['#dcfce7','#166534'],
                    'Exhume'          => ['#fff1f2','#be123c'],
                ];
                [$tbg,$tcol] = $typeCol[$p['particulars']] ?? ['#f1f5f9','#64748b'];
                ?>
                <span style="background:<?=$tbg?>;color:<?=$tcol?>;font-size:.65rem;
                             font-weight:700;padding:2px 8px;border-radius:20px;">
                    <?= htmlspecialchars($p['particulars'] ?? '—') ?>
                </span>
            </td>
            <td><span class="amount">₱<?= number_format(floatval($p['amount']),2) ?></span></td>
            <td style="color:#64748b;font-size:.75rem;">
                <?= !empty($p['date_paid'])
                    ? date('M j, Y', strtotime($p['date_paid'])) : '—' ?>
            </td>
        </tr>
        <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
    </table>
    </div>
</div>

</div><!-- /.rpt-page -->

<!-- Toast -->
<div class="rpt-toast" id="rptToast">
    <span id="rptToastIcon" style="font-size:1.1rem;"></span>
    <div style="font-size:.8rem;font-weight:700;" id="rptToastMsg"></div>
</div>

<!-- Chart.js -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>

<script>
/* ── PHP → JS data ── */
const MONTHS       = <?= json_encode($months) ?>;
const MONTHLY_COLL = <?= json_encode(array_values($monthlyColl)) ?>;
const MONTHLY_RECS = <?= json_encode(array_values($monthlyRecs)) ?>;
const TYPE_LABELS  = <?= json_encode($typeLabels) ?>;
const TYPE_AMOUNTS = <?= json_encode($typeAmounts) ?>;
const MULTI_LABELS = <?= json_encode($multiYearLabels) ?>;
const MULTI_DATA   = <?= json_encode($multiYearData) ?>;
const STATUS_DATA  = [<?= $paidCnt ?>, <?= $partCnt ?>, <?= $unpaidCnt ?>, <?= $pulloutCount ?>];
const PO_LABELS    = <?= json_encode($poBlockLabels) ?>;
const PO_DATA      = <?= json_encode($poBlockData) ?>;
const OD_DATA      = <?= json_encode(array_values($overdueByMonth)) ?>;
const DAILY_LABELS = <?= json_encode($dailyLabels) ?>;
const DAILY_DATA   = <?= json_encode($dailyData) ?>;
const CURRENT_YEAR = <?= $currentYear ?>;

/* ── Chart.js global defaults ── */
Chart.defaults.font.family = "'Sora','Inter',sans-serif";
Chart.defaults.font.size   = 11;
Chart.defaults.color       = '#64748b';
Chart.defaults.plugins.legend.labels.boxWidth = 10;
Chart.defaults.plugins.legend.labels.padding  = 14;

function pesos(v){
    return '₱' + Number(v).toLocaleString('en-PH', {minimumFractionDigits:2});
}

/* ── 1. Monthly Collections (Line) ── */
let monthlyCollChart = new Chart(document.getElementById('monthlyCollChart'), {
    type: 'line',
    data: {
        labels: MONTHS,
        datasets: [{
            label: 'Monthly Collections',
            data: MONTHLY_COLL,
            borderColor: '#6366f1',
            backgroundColor: 'rgba(99,102,241,.10)',
            borderWidth: 2.5,
            pointBackgroundColor: '#6366f1',
            pointRadius: 4, pointHoverRadius: 6,
            fill: true, tension: .38,
        }]
    },
    options: {
        responsive: true, maintainAspectRatio: false,
        plugins: {
            legend: { display: false },
            tooltip: { callbacks: { label: ctx => pesos(ctx.parsed.y) } }
        },
        scales: {
            x: { grid: { display: false }, ticks: { font: { size:10 } } },
            y: {
                grid: { color: '#f1f5f9' },
                ticks: { callback: v => '₱'+Number(v/1000).toFixed(0)+'k', font:{size:10} }
            }
        }
    }
});

/* Year-switch for Monthly Collections */
function switchMonthlyYear(yr) {
    fetch('?ajax=monthly_coll&yr=' + yr)
        .then(r => r.json())
        .then(d => {
            monthlyCollChart.data.datasets[0].data  = d.data || [];
            monthlyCollChart.data.datasets[0].label = 'Monthly Collections ' + yr;
            monthlyCollChart.update();
        })
        .catch(() => showRptToast('error', 'Could not load data for ' + yr));
}

/* ── 2. Payment Status Doughnut ── */
new Chart(document.getElementById('statusDoughnut'), {
    type: 'doughnut',
    data: {
        labels: ['Fully Paid','Partial','Unpaid','Pull-Out'],
        datasets: [{
            data: STATUS_DATA,
            backgroundColor: ['#16a34a','#d97706','#dc2626','#1e293b'],
            borderWidth: 2, borderColor: '#fff',
            hoverOffset: 6,
        }]
    },
    options: {
        responsive: true, maintainAspectRatio: false,
        cutout: '68%',
        plugins: {
            legend: { display: false },
            tooltip: { callbacks: { label: ctx => ctx.label + ': ' + ctx.parsed } }
        }
    }
});

/* ── 3. Collections by Type (Horizontal Bar) ── */
const typeColors = ['#6366f1','#16a34a','#d97706','#dc2626','#7c3aed','#0891b2','#ea580c'];
new Chart(document.getElementById('typeBarChart'), {
    type: 'bar',
    data: {
        labels: TYPE_LABELS,
        datasets: [{
            label: 'Total Collected',
            data: TYPE_AMOUNTS,
            backgroundColor: TYPE_LABELS.map((_,i) => typeColors[i % typeColors.length] + 'cc'),
            borderColor:     TYPE_LABELS.map((_,i) => typeColors[i % typeColors.length]),
            borderWidth: 1.5, borderRadius: 6,
        }]
    },
    options: {
        responsive: true, maintainAspectRatio: false,
        indexAxis: 'y',
        plugins: {
            legend: { display: false },
            tooltip: { callbacks: { label: ctx => pesos(ctx.parsed.x) } }
        },
        scales: {
            x: {
                grid: { color: '#f1f5f9' },
                ticks: { callback: v => '₱'+Number(v/1000).toFixed(0)+'k', font:{size:10} }
            },
            y: { grid: { display: false }, ticks: { font:{size:10} } }
        }
    }
});

/* ── 4. Multi-year Collections (Bar) ── */
new Chart(document.getElementById('multiYearChart'), {
    type: 'bar',
    data: {
        labels: MULTI_LABELS,
        datasets: [{
            label: 'Total Collected',
            data: MULTI_DATA,
            backgroundColor: MULTI_LABELS.map(y =>
                parseInt(y) === CURRENT_YEAR ? '#6366f1' : '#a5b4fc99'),
            borderColor: MULTI_LABELS.map(y =>
                parseInt(y) === CURRENT_YEAR ? '#4f46e5' : '#c7d2fe'),
            borderWidth: 1.5, borderRadius: 8,
        }]
    },
    options: {
        responsive: true, maintainAspectRatio: false,
        plugins: {
            legend: { display: false },
            tooltip: { callbacks: { label: ctx => pesos(ctx.parsed.y) } }
        },
        scales: {
            x: { grid: { display: false }, ticks: { font:{size:10} } },
            y: {
                grid: { color: '#f1f5f9' },
                ticks: { callback: v => '₱'+Number(v/1000).toFixed(0)+'k', font:{size:10} }
            }
        }
    }
});

/* ── 5. Monthly New Records (Bar) ── */
new Chart(document.getElementById('monthlyRecsChart'), {
    type: 'bar',
    data: {
        labels: MONTHS,
        datasets: [{
            label: 'New Records',
            data: MONTHLY_RECS,
            backgroundColor: '#dbeafe',
            borderColor: '#2563eb',
            borderWidth: 1.5, borderRadius: 7,
        }]
    },
    options: {
        responsive: true, maintainAspectRatio: false,
        plugins: {
            legend: { display: false },
            tooltip: { callbacks: { label: ctx => ctx.parsed.y + ' record(s)' } }
        },
        scales: {
            x: { grid: { display: false }, ticks: { font:{size:10} } },
            y: { grid: { color: '#f1f5f9' }, ticks: { stepSize:1, font:{size:10} } }
        }
    }
});

/* ── 6. Daily Collections (Line) ── */
new Chart(document.getElementById('dailyChart'), {
    type: 'line',
    data: {
        labels: DAILY_LABELS,
        datasets: [{
            label: 'Daily Collections',
            data: DAILY_DATA,
            borderColor: '#16a34a',
            backgroundColor: 'rgba(22,163,74,.10)',
            borderWidth: 2.5,
            pointBackgroundColor: '#16a34a',
            pointRadius: 3, pointHoverRadius: 5,
            fill: true, tension: .35,
        }]
    },
    options: {
        responsive: true, maintainAspectRatio: false,
        plugins: {
            legend: { display: false },
            tooltip: { callbacks: { label: ctx => pesos(ctx.parsed.y) } }
        },
        scales: {
            x: { grid:{display:false}, ticks:{font:{size:9}, maxRotation:45} },
            y: {
                grid: { color: '#f1f5f9' },
                ticks: { callback: v => '₱'+Number(v/1000).toFixed(0)+'k', font:{size:10} }
            }
        }
    }
});

/* ── 7. Pull-Out by Block (Horizontal Bar) ── */
<?php if (!empty($poBlockLabels)): ?>
new Chart(document.getElementById('pulloutBlockChart'), {
    type: 'bar',
    data: {
        labels: PO_LABELS,
        datasets: [{
            label: 'Pull-Out Records',
            data: PO_DATA,
            backgroundColor: '#1e293bcc',
            borderColor: '#0f172a',
            borderWidth: 1.5, borderRadius: 6,
        }]
    },
    options: {
        responsive: true, maintainAspectRatio: false,
        indexAxis: 'y',
        plugins: {
            legend: { display: false },
            tooltip: { callbacks: { label: ctx => ctx.parsed.x + ' record(s)' } }
        },
        scales: {
            x: { grid:{color:'#f1f5f9'}, ticks:{stepSize:1, font:{size:10}} },
            y: { grid:{display:false},   ticks:{font:{size:10}} }
        }
    }
});
<?php endif; ?>

/* ── 8. Overdue by Month (Line) ── */
new Chart(document.getElementById('overdueMonthChart'), {
    type: 'line',
    data: {
        labels: MONTHS,
        datasets: [{
            label: 'Overdue Records',
            data: OD_DATA,
            borderColor: '#ea580c',
            backgroundColor: 'rgba(234,88,12,.10)',
            borderWidth: 2.5,
            pointBackgroundColor: '#ea580c',
            pointRadius: 4, pointHoverRadius: 6,
            fill: true, tension: .35,
        }]
    },
    options: {
        responsive: true, maintainAspectRatio: false,
        plugins: {
            legend: { display: false },
            tooltip: { callbacks: { label: ctx => ctx.parsed.y + ' record(s)' } }
        },
        scales: {
            x: { grid:{display:false}, ticks:{font:{size:10}} },
            y: { grid:{color:'#f1f5f9'}, ticks:{stepSize:1, font:{size:10}} }
        }
    }
});

/* ── Toast helper ── */
let _rptToastTimer;
function showRptToast(type, msg) {
    const t     = document.getElementById('rptToast');
    const icons = { success:'✅', error:'❌', info:'ℹ️' };
    t.className = 'rpt-toast t-' + type;
    document.getElementById('rptToastIcon').textContent = icons[type] || 'ℹ️';
    document.getElementById('rptToastMsg').textContent  = msg;
    t.classList.add('show');
    clearTimeout(_rptToastTimer);
    _rptToastTimer = setTimeout(() => t.classList.remove('show'), 4500);
    t.onclick = () => t.classList.remove('show');
}
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>