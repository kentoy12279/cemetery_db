<?php
/**
 * Admin — Analytics Dashboard (FULLY ENHANCED)
 * Cemetery Records and Payment Management System
 * Sections: Overview, Burial, Revenue, Payment, Due/Overdue, Space, Expiring, Staff, Demographic, Notifications, Trends
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle       = 'Analytics Dashboard';
$pageDescription = 'Visual insights and statistical reports about cemetery operations and payments.';
global $db;

// ── Active section & filters ─────────────────────────────────────────────────
$section     = sanitize($_GET['section'] ?? 'overview');
$filterYear  = (int)($_GET['year']  ?? date('Y'));
$filterMonth = (int)($_GET['month'] ?? 0);

$validSections = ['overview','burial','revenue','payment','due_overdue','space','expiring','staff','demographic','notifications','trends'];
if (!in_array($section, $validSections)) $section = 'overview';

$currentYear  = (int)date('Y');
$yearOptions  = range($currentYear, max(2020, $currentYear - 6));
$monthLabels  = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];

$confirmedIn  = "('confirmed','paid')";
$excludedPart = "('New Niche','New Floor','New Layer')";

// ── AJAX handler ──────────────────────────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'chart_data') {
    header('Content-Type: application/json');
    $yr  = (int)($_GET['year'] ?? date('Y'));
    $sec = sanitize($_GET['section'] ?? 'overview');
    $out = [];

    // Monthly Burials
    $monthlyBurials = array_fill(0, 12, 0);
    $db->query("SELECT MONTH(date_of_burial) as m, COUNT(*) as c FROM cemetery_records WHERE YEAR(date_of_burial)=:yr GROUP BY MONTH(date_of_burial)");
    $db->bind(':yr', $yr);
    foreach ($db->resultSet() ?: [] as $r) $monthlyBurials[(int)$r['m']-1] = (int)$r['c'];
    $out['monthly_burials'] = $monthlyBurials;

    // Monthly Revenue
    $monthlyRevenue = array_fill(0, 12, 0);
    $db->query("SELECT MONTH(date_paid) as m, COALESCE(SUM(amount),0) as t FROM payments WHERE YEAR(date_paid)=:yr AND status IN {$confirmedIn} AND particulars NOT IN {$excludedPart} GROUP BY MONTH(date_paid)");
    $db->bind(':yr', $yr);
    foreach ($db->resultSet() ?: [] as $r) $monthlyRevenue[(int)$r['m']-1] = floatval($r['t']);
    $out['monthly_revenue'] = $monthlyRevenue;

    // Payment Status Pie
    $db->query("SELECT
        COUNT(CASE WHEN COALESCE(ps.paid,0)>0 AND GREATEST(0,COALESCE(cr.total_due,0)-COALESCE(ps.paid,0))=0 THEN 1 END) as confirmed,
        COUNT(CASE WHEN COALESCE(ps.paid,0)>0 AND GREATEST(0,COALESCE(cr.total_due,0)-COALESCE(ps.paid,0))>0 THEN 1 END) as partial,
        COUNT(CASE WHEN COALESCE(ps.paid,0)=0 THEN 1 END) as unpaid_c
        FROM cemetery_records cr LEFT JOIN (SELECT record_id, SUM(amount) as paid FROM payments WHERE status IN {$confirmedIn} GROUP BY record_id) ps ON cr.id=ps.record_id");
    $pieStat = $db->single() ?: [];
    $out['pie_paid']    = (int)($pieStat['confirmed'] ?? 0);
    $out['pie_partial'] = (int)($pieStat['partial']   ?? 0);
    $out['pie_unpaid']  = (int)($pieStat['unpaid_c']  ?? 0);

    // Revenue by Type
    $db->query("SELECT particulars, COALESCE(SUM(amount),0) as t FROM payments WHERE status IN {$confirmedIn} GROUP BY particulars ORDER BY t DESC LIMIT 10");
    $typeL=[]; $typeA=[];
    foreach ($db->resultSet() ?: [] as $r) { $typeL[]=$r['particulars']; $typeA[]=floatval($r['t']); }
    $out['type_labels']  = $typeL;
    $out['type_amounts'] = $typeA;

    // Cemetery Sections
    $db->query("SELECT section_name, COALESCE(total_slots,0) as total, COALESCE(used_slots,0) as used, GREATEST(0,COALESCE(total_slots,0)-COALESCE(used_slots,0)) as avail FROM cemetery_sections ORDER BY section_name");
    $sL=[]; $sU=[]; $sA=[];
    foreach ($db->resultSet() ?: [] as $r) { $sL[]=$r['section_name']; $sU[]=(int)$r['used']; $sA[]=(int)$r['avail']; }
    $out['section_labels'] = $sL; $out['section_used'] = $sU; $out['section_avail'] = $sA;

    // Burial by grave type
    $db->query("SELECT COALESCE(grave_type,'Unknown') as label, COUNT(*) as c FROM cemetery_records GROUP BY grave_type ORDER BY c DESC");
    $btL=[]; $btC=[];
    foreach ($db->resultSet() ?: [] as $r) { $btL[]=$r['label']; $btC[]=(int)$r['c']; }
    $out['burial_type_labels'] = $btL; $out['burial_type_counts'] = $btC;

    // Burial by block
    $db->query("SELECT COALESCE(block,'Unknown') as blk, COUNT(*) as c FROM cemetery_records GROUP BY block ORDER BY c DESC LIMIT 10");
    $blkL=[]; $blkC=[];
    foreach ($db->resultSet() ?: [] as $r) { $blkL[]=$r['blk']; $blkC[]=(int)$r['c']; }
    $out['burial_block_labels'] = $blkL; $out['burial_block_counts'] = $blkC;

    // Yearly burial trend
    $db->query("SELECT YEAR(date_of_burial) as yr, COUNT(*) as c FROM cemetery_records WHERE date_of_burial IS NOT NULL AND YEAR(date_of_burial)>=:sy GROUP BY yr ORDER BY yr");
    $db->bind(':sy', $currentYear-6);
    $byL=[]; $byC=[];
    foreach ($db->resultSet() ?: [] as $r) { $byL[]=$r['yr']; $byC[]=(int)$r['c']; }
    $out['burial_yearly_labels'] = $byL; $out['burial_yearly_counts'] = $byC;

    // Quarterly Revenue
    $quarterlyRevenue=[0,0,0,0];
    $db->query("SELECT QUARTER(date_paid) as q, COALESCE(SUM(amount),0) as t FROM payments WHERE YEAR(date_paid)=:yr AND status IN {$confirmedIn} AND particulars NOT IN {$excludedPart} GROUP BY QUARTER(date_paid)");
    $db->bind(':yr', $yr);
    foreach ($db->resultSet() ?: [] as $r) $quarterlyRevenue[(int)$r['q']-1]=floatval($r['t']);
    $out['quarterly_revenue'] = $quarterlyRevenue;

    // YoY Revenue
    $db->query("SELECT YEAR(date_paid) as yr, COALESCE(SUM(amount),0) as t FROM payments WHERE status IN {$confirmedIn} AND particulars NOT IN {$excludedPart} AND YEAR(date_paid)>=:sy GROUP BY yr ORDER BY yr");
    $db->bind(':sy', $currentYear-5);
    $yoyL=[]; $yoyA=[];
    foreach ($db->resultSet() ?: [] as $r) { $yoyL[]=$r['yr']; $yoyA[]=floatval($r['t']); }
    $out['yoy_labels'] = $yoyL; $out['yoy_amounts'] = $yoyA;

    // Payment by Day of Week
    $paymentByDay = array_fill(0,7,0);
    $db->query("SELECT DAYOFWEEK(date_paid) as dow, COUNT(*) as c FROM payments WHERE status IN {$confirmedIn} GROUP BY DAYOFWEEK(date_paid)");
    foreach ($db->resultSet() ?: [] as $r) $paymentByDay[((int)$r['dow']-1)%7]=(int)$r['c'];
    $out['payment_by_day'] = $paymentByDay;

    // Daily payment trend (last 30 days)
    $db->query("SELECT DATE(date_paid) as d, COALESCE(SUM(amount),0) as t, COUNT(*) as c FROM payments WHERE date_paid>=CURDATE()-INTERVAL 30 DAY AND status IN {$confirmedIn} GROUP BY DATE(date_paid) ORDER BY d");
    $ptD=[]; $ptT=[];
    foreach ($db->resultSet() ?: [] as $r) { $ptD[]=date('M j',strtotime($r['d'])); $ptT[]=floatval($r['t']); }
    $out['payment_trend_dates']  = $ptD;
    $out['payment_trend_totals'] = $ptT;

    // Avg payment
    $db->query("SELECT AVG(amount) as avg FROM payments WHERE status IN {$confirmedIn} AND particulars NOT IN {$excludedPart}");
    $out['avg_payment'] = floatval($db->single()['avg'] ?? 0);

    // Staff performance
    $db->query("SELECT u.email as name, COUNT(DISTINCT cr.id) as records_added, COUNT(DISTINCT p.id) as payments_processed, COALESCE(SUM(p.amount),0) as total_collected FROM users u LEFT JOIN cemetery_records cr ON cr.created_by=u.id AND YEAR(cr.created_at)=:yr LEFT JOIN payments p ON p.processed_by=u.id AND YEAR(p.date_paid)=:yr2 AND p.status IN {$confirmedIn} WHERE u.role='staff' AND u.status='approved' GROUP BY u.id,u.email ORDER BY total_collected DESC");
    $db->bind(':yr', $yr); $db->bind(':yr2', $yr);
    $staffNames=[]; $staffRec=[]; $staffRev=[];
    foreach ($db->resultSet() ?: [] as $s) { $staffNames[]=$s['name']; $staffRec[]=(int)$s['records_added']; $staffRev[]=floatval($s['total_collected']); }
    $out['staff_names']   = $staffNames;
    $out['staff_records'] = $staffRec;
    $out['staff_revenue'] = $staffRev;

    // Gender
    $out['gender_labels']=[]; $out['gender_counts']=[];
    try {
        $db->query("SELECT COALESCE(gender,'Unknown') as g, COUNT(*) as c FROM cemetery_records GROUP BY gender ORDER BY c DESC");
        foreach ($db->resultSet() ?: [] as $r) { $out['gender_labels'][]=$r['g']; $out['gender_counts'][]=(int)$r['c']; }
    } catch(Exception $e) {}

    // Overdue counts
    $db->query("SELECT COUNT(*) as c FROM cemetery_records cr LEFT JOIN (SELECT record_id,SUM(amount) as paid FROM payments WHERE status IN {$confirmedIn} GROUP BY record_id) ps ON cr.id=ps.record_id WHERE COALESCE(ps.paid,0)<COALESCE(cr.total_due,0) AND cr.date_of_burial < DATE_SUB(NOW(), INTERVAL 1 YEAR)");
    $out['overdue_count'] = (int)($db->single()['c'] ?? 0);

    // Due this month
    $db->query("SELECT COUNT(*) as c FROM payments WHERE status='pending' AND MONTH(date_paid)=MONTH(CURDATE()) AND YEAR(date_paid)=YEAR(CURDATE())");
    $out['due_this_month'] = (int)($db->single()['c'] ?? 0);

    // Notifications sent
    $db->query("SELECT COUNT(*) as c FROM notifications WHERE YEAR(created_at)=:yr");
    $db->bind(':yr', $yr);
    $out['notifications_sent'] = (int)($db->single()['c'] ?? 0);

    $db->query("SELECT COUNT(*) as c FROM notifications WHERE is_read=0");
    $out['unread_notifications'] = (int)($db->single()['c'] ?? 0);

    // KPI totals
    $db->query("SELECT COUNT(*) as c FROM cemetery_records");
    $out['total_burials'] = (int)($db->single()['c'] ?? 0);

    $db->query("SELECT COALESCE(SUM(amount),0) as t FROM payments WHERE status IN {$confirmedIn} AND particulars NOT IN {$excludedPart}");
    $out['total_revenue'] = floatval($db->single()['t'] ?? 0);

    // Total Excluded
    $db->query("SELECT COALESCE(SUM(amount),0) as excluded FROM payments WHERE status NOT IN ('pending','rejected','cancelled','failed') AND particulars IN ('New Niche','New Floor','New Layer')");
    $out['total_excluded'] = floatval($db->single()['excluded'] ?? 0);

    $db->query("SELECT COUNT(*) as c FROM cemetery_records cr LEFT JOIN (SELECT record_id,SUM(amount) as paid FROM payments WHERE status IN {$confirmedIn} GROUP BY record_id) ps ON cr.id=ps.record_id WHERE COALESCE(ps.paid,0)=0");
    $out['unpaid_clients'] = (int)($db->single()['c'] ?? 0);

    $db->query("SELECT COALESCE(SUM(total_slots),0) as ts, COALESCE(SUM(used_slots),0) as us FROM cemetery_sections");
    $sp=$db->single() ?: [];
    $out['available_slots'] = max(0,(int)($sp['ts']??0)-(int)($sp['us']??0));
    $out['total_slots']     = (int)($sp['ts']??0);
    $out['used_slots']      = (int)($sp['us']??0);

    echo json_encode($out); exit;
}

// ════════════════════════════════════════════════════════════
//  PAGE LOAD — KPI CARDS
// ════════════════════════════════════════════════════════════
$db->query("SELECT COUNT(*) as c FROM cemetery_records");
$totalBurials = (int)($db->single()['c'] ?? 0);

$db->query("SELECT COALESCE(SUM(amount),0) as t FROM payments WHERE status IN {$confirmedIn} AND particulars NOT IN {$excludedPart}");
$totalRevenue = floatval($db->single()['t'] ?? 0);

// Total Excluded (New Niche, New Floor, New Layer)
$db->query("SELECT COALESCE(SUM(amount),0) as excluded FROM payments WHERE status NOT IN ('pending','rejected','cancelled','failed') AND particulars IN ('New Niche','New Floor','New Layer')");
$totalExcluded = floatval($db->single()['excluded'] ?? 0);

$db->query("SELECT COUNT(*) as c FROM cemetery_records cr LEFT JOIN (SELECT record_id,SUM(amount) as paid FROM payments WHERE status IN {$confirmedIn} GROUP BY record_id) ps ON cr.id=ps.record_id WHERE COALESCE(ps.paid,0)=0");
$unpaidClients = (int)($db->single()['c'] ?? 0);

$db->query("SELECT COALESCE(SUM(total_slots),0) as ts, COALESCE(SUM(used_slots),0) as us FROM cemetery_sections");
$spaceRow = $db->single() ?: [];
$totalSlots     = (int)($spaceRow['ts'] ?? 0);
$usedSlots      = (int)($spaceRow['us'] ?? 0);
$availableSlots = max(0, $totalSlots - $usedSlots);

// Monthly Burials
$monthlyBurials = array_fill(0, 12, 0);
$db->query("SELECT MONTH(date_of_burial) as m, COUNT(*) as c FROM cemetery_records WHERE YEAR(date_of_burial)=:yr GROUP BY MONTH(date_of_burial)");
$db->bind(':yr', $filterYear);
foreach ($db->resultSet() ?: [] as $r) $monthlyBurials[(int)$r['m']-1] = (int)$r['c'];

// Monthly Revenue
$monthlyRevenue = array_fill(0, 12, 0);
$db->query("SELECT MONTH(date_paid) as m, COALESCE(SUM(amount),0) as t FROM payments WHERE YEAR(date_paid)=:yr AND status IN {$confirmedIn} AND particulars NOT IN {$excludedPart} GROUP BY MONTH(date_paid)");
$db->bind(':yr', $filterYear);
foreach ($db->resultSet() ?: [] as $r) $monthlyRevenue[(int)$r['m']-1] = floatval($r['t']);

// Payment Status Pie
$db->query("SELECT
    COUNT(CASE WHEN COALESCE(ps.paid,0)>0 AND GREATEST(0,COALESCE(cr.total_due,0)-COALESCE(ps.paid,0))=0 THEN 1 END) as confirmed,
    COUNT(CASE WHEN COALESCE(ps.paid,0)>0 AND GREATEST(0,COALESCE(cr.total_due,0)-COALESCE(ps.paid,0))>0 THEN 1 END) as partial,
    COUNT(CASE WHEN COALESCE(ps.paid,0)=0 THEN 1 END) as unpaid_c
    FROM cemetery_records cr LEFT JOIN (SELECT record_id,SUM(amount) as paid FROM payments WHERE status IN {$confirmedIn} GROUP BY record_id) ps ON cr.id=ps.record_id");
$pieStat    = $db->single() ?: [];
$piePaid    = (int)($pieStat['confirmed'] ?? 0);
$piePartial = (int)($pieStat['partial']   ?? 0);
$pieUnpaid  = (int)($pieStat['unpaid_c']  ?? 0);

// Revenue by Type
$db->query("SELECT particulars, COALESCE(SUM(amount),0) as t FROM payments WHERE status IN {$confirmedIn} GROUP BY particulars ORDER BY t DESC LIMIT 10");
$typeLabels=[]; $typeAmounts=[];
foreach ($db->resultSet() ?: [] as $r) { $typeLabels[]=$r['particulars']; $typeAmounts[]=floatval($r['t']); }

// Cemetery Sections
$db->query("SELECT section_name, COALESCE(total_slots,0) as total, COALESCE(used_slots,0) as used, GREATEST(0,COALESCE(total_slots,0)-COALESCE(used_slots,0)) as avail FROM cemetery_sections ORDER BY section_name");
$sectionLabels=[]; $sectionUsed=[]; $sectionAvail=[];
foreach ($db->resultSet() ?: [] as $r) { $sectionLabels[]=$r['section_name']; $sectionUsed[]=(int)$r['used']; $sectionAvail[]=(int)$r['avail']; }

// Top Unpaid
$db->query("SELECT cr.id, cr.record_code, cr.deceased_name, cr.payer_name, cr.block, cr.lot, cr.date_of_burial, COALESCE(cr.total_due,0) as total_due, COALESCE(ps.paid,0) as total_paid, GREATEST(0,COALESCE(cr.total_due,0)-COALESCE(ps.paid,0)) as balance FROM cemetery_records cr LEFT JOIN (SELECT record_id,SUM(amount) as paid FROM payments WHERE status IN {$confirmedIn} GROUP BY record_id) ps ON cr.id=ps.record_id HAVING balance>0 ORDER BY balance DESC LIMIT 15");
$topUnpaid = $db->resultSet() ?: [];

// Recent Payments
$db->query("SELECT p.id, p.or_number, p.payer_name, p.amount, p.particulars, p.date_paid, p.status, cr.record_code, cr.deceased_name, cr.block, cr.lot FROM payments p JOIN cemetery_records cr ON p.record_id=cr.id WHERE p.status IN {$confirmedIn} ORDER BY p.date_paid DESC,p.id DESC LIMIT 12");
$recentPayments = $db->resultSet() ?: [];

// Burial Analytics
$db->query("SELECT COALESCE(grave_type,'Unknown') as label, COUNT(*) as c FROM cemetery_records GROUP BY grave_type ORDER BY c DESC");
$burialByType = $db->resultSet() ?: [];
$db->query("SELECT YEAR(date_of_burial) as yr, COUNT(*) as c FROM cemetery_records WHERE date_of_burial IS NOT NULL AND YEAR(date_of_burial)>=:sy GROUP BY yr ORDER BY yr");
$db->bind(':sy', $currentYear-6);
$burialYearly = $db->resultSet() ?: [];
$db->query("SELECT COALESCE(block,'Unknown') as blk, COUNT(*) as c FROM cemetery_records GROUP BY block ORDER BY c DESC LIMIT 10");
$burialBySection = $db->resultSet() ?: [];
$db->query("SELECT MONTH(created_at) as m, COUNT(*) as c FROM cemetery_records WHERE YEAR(created_at)=:yr GROUP BY MONTH(created_at)");
$db->bind(':yr', $filterYear);
$monthlyRecords = array_fill(0,12,0);
foreach ($db->resultSet() ?: [] as $r) $monthlyRecords[(int)$r['m']-1]=(int)$r['c'];
$db->query("SELECT COUNT(*) as c FROM cemetery_records WHERE grave_type LIKE '%exhume%' OR grave_type LIKE '%exhumation%'");
$exhumeTotal = (int)($db->single()['c'] ?? 0);

// Revenue Analytics
$quarterlyRevenue=[0,0,0,0];
$db->query("SELECT QUARTER(date_paid) as q, COALESCE(SUM(amount),0) as t FROM payments WHERE YEAR(date_paid)=:yr AND status IN {$confirmedIn} AND particulars NOT IN {$excludedPart} GROUP BY QUARTER(date_paid)");
$db->bind(':yr', $filterYear);
foreach ($db->resultSet() ?: [] as $r) $quarterlyRevenue[(int)$r['q']-1]=floatval($r['t']);
$db->query("SELECT YEAR(date_paid) as yr, COALESCE(SUM(amount),0) as t FROM payments WHERE status IN {$confirmedIn} AND particulars NOT IN {$excludedPart} AND YEAR(date_paid)>=:sy GROUP BY yr ORDER BY yr");
$db->bind(':sy', $currentYear-5);
$revenueGrowth = $db->resultSet() ?: [];

// Monthly fee breakdown
$db->query("SELECT particulars, MONTH(date_paid) as m, COALESCE(SUM(amount),0) as t FROM payments WHERE YEAR(date_paid)=:yr AND status IN {$confirmedIn} GROUP BY particulars,MONTH(date_paid)");
$db->bind(':yr', $filterYear);
$feeBreakdown=[];
foreach ($db->resultSet() ?: [] as $r) $feeBreakdown[$r['particulars']][(int)$r['m']-1]=floatval($r['t']);

// Payment Analytics
$paymentByDay = array_fill(0,7,0);
$db->query("SELECT DAYOFWEEK(date_paid) as dow, COUNT(*) as c FROM payments WHERE status IN {$confirmedIn} GROUP BY DAYOFWEEK(date_paid)");
foreach ($db->resultSet() ?: [] as $r) $paymentByDay[((int)$r['dow']-1)%7]=(int)$r['c'];
$db->query("SELECT DATE(date_paid) as d, COALESCE(SUM(amount),0) as t, COUNT(*) as c FROM payments WHERE date_paid>=CURDATE()-INTERVAL 30 DAY AND status IN {$confirmedIn} GROUP BY DATE(date_paid) ORDER BY d");
$paymentTrend = $db->resultSet() ?: [];
$db->query("SELECT AVG(amount) as avg FROM payments WHERE status IN {$confirmedIn} AND particulars NOT IN {$excludedPart}");
$avgPayment = floatval($db->single()['avg'] ?? 0);

// Due / Overdue Analytics
$db->query("SELECT COUNT(*) as c FROM payments WHERE status='pending' AND MONTH(date_paid)=MONTH(CURDATE()) AND YEAR(date_paid)=YEAR(CURDATE())");
$dueThisMonth = (int)($db->single()['c'] ?? 0);
$db->query("SELECT COUNT(*) as c FROM payments WHERE status='pending' AND YEARWEEK(date_paid,1)=YEARWEEK(CURDATE(),1)");
$dueThisWeek = (int)($db->single()['c'] ?? 0);
$db->query("SELECT COUNT(*) as c FROM cemetery_records cr LEFT JOIN (SELECT record_id,SUM(amount) as paid FROM payments WHERE status IN {$confirmedIn} GROUP BY record_id) ps ON cr.id=ps.record_id WHERE COALESCE(ps.paid,0)<COALESCE(cr.total_due,0) AND cr.date_of_burial < DATE_SUB(NOW(), INTERVAL 1 YEAR)");
$overdueCount = (int)($db->single()['c'] ?? 0);
$db->query("SELECT AVG(DATEDIFF(CURDATE(),date_of_burial)) as avg FROM cemetery_records WHERE date_of_burial IS NOT NULL");
$avgDelayDays = (int)($db->single()['avg'] ?? 0);

// Frequent late payers
$db->query("SELECT payer_name, COUNT(*) as late_count, MAX(date_paid) as last_payment FROM payments WHERE status='pending' AND date_paid < CURDATE() GROUP BY payer_name ORDER BY late_count DESC LIMIT 8");
$latePayers = $db->resultSet() ?: [];

// Overdue by month
$db->query("SELECT MONTH(date_of_burial) as m, COUNT(*) as c FROM cemetery_records cr LEFT JOIN (SELECT record_id,SUM(amount) as paid FROM payments WHERE status IN {$confirmedIn} GROUP BY record_id) ps ON cr.id=ps.record_id WHERE YEAR(date_of_burial)=:yr AND COALESCE(ps.paid,0)<COALESCE(cr.total_due,0) GROUP BY MONTH(date_of_burial)");
$db->bind(':yr', $filterYear);
$overdueByMonth=array_fill(0,12,0);
foreach ($db->resultSet() ?: [] as $r) $overdueByMonth[(int)$r['m']-1]=(int)$r['c'];

// Staff Performance
$db->query("SELECT u.email as name, u.email, COUNT(DISTINCT cr.id) as records_added, COUNT(DISTINCT p.id) as payments_processed, COALESCE(SUM(p.amount),0) as total_collected FROM users u LEFT JOIN cemetery_records cr ON cr.created_by=u.id AND YEAR(cr.created_at)=:yr LEFT JOIN payments p ON p.processed_by=u.id AND YEAR(p.date_paid)=:yr2 AND p.status IN {$confirmedIn} WHERE u.role='staff' AND u.status='approved' GROUP BY u.id,u.email ORDER BY total_collected DESC");
$db->bind(':yr', $filterYear); $db->bind(':yr2', $filterYear);
$staffPerf = $db->resultSet() ?: [];

// Recent Activity Logs
$db->query("SELECT cr.record_code, cr.deceased_name, cr.created_at, u.email as added_by FROM cemetery_records cr LEFT JOIN users u ON cr.created_by=u.id ORDER BY cr.created_at DESC LIMIT 8");
$recentRecords = $db->resultSet() ?: [];
$db->query("SELECT p.or_number, p.payer_name, p.amount, p.particulars, p.date_paid, u.email as processed_by FROM payments p LEFT JOIN users u ON p.processed_by=u.id WHERE p.status IN {$confirmedIn} ORDER BY p.date_paid DESC LIMIT 8");
$recentPaidPayments = $db->resultSet() ?: [];

// Expiring Records
$db->query("SELECT cr.id, cr.record_code, cr.deceased_name, cr.payer_name, cr.payer_contact, cr.block, cr.lot, MAX(p.coverage_year) as last_coverage FROM cemetery_records cr LEFT JOIN payments p ON cr.id=p.record_id AND p.status IN {$confirmedIn} GROUP BY cr.id,cr.record_code,cr.deceased_name,cr.payer_name,cr.payer_contact,cr.block,cr.lot HAVING last_coverage IS NOT NULL AND last_coverage<=YEAR(CURDATE())+1 ORDER BY last_coverage ASC LIMIT 20");
$expiringRecords = $db->resultSet() ?: [];

// Notifications Analytics
$db->query("SELECT COUNT(*) as c FROM notifications WHERE YEAR(created_at)=:yr");
$db->bind(':yr', $filterYear);
$totalNotifSent = (int)($db->single()['c'] ?? 0);
$db->query("SELECT COUNT(*) as c FROM notifications WHERE is_read=0");
$unreadNotifs = (int)($db->single()['c'] ?? 0);
$db->query("SELECT COUNT(*) as c FROM notifications WHERE is_read=1 AND YEAR(created_at)=:yr");
$db->bind(':yr', $filterYear);
$readNotifs = (int)($db->single()['c'] ?? 0);
$responseRate = $totalNotifSent > 0 ? round(($readNotifs / $totalNotifSent) * 100, 1) : 0;
$db->query("SELECT MONTH(created_at) as m, COUNT(*) as c FROM notifications WHERE YEAR(created_at)=:yr GROUP BY MONTH(created_at)");
$db->bind(':yr', $filterYear);
$notifByMonth=array_fill(0,12,0);
foreach ($db->resultSet() ?: [] as $r) $notifByMonth[(int)$r['m']-1]=(int)$r['c'];
$db->query("SELECT type, COUNT(*) as c FROM notifications WHERE YEAR(created_at)=:yr GROUP BY type ORDER BY c DESC LIMIT 8");
$db->bind(':yr', $filterYear);
$notifByType = $db->resultSet() ?: [];

// Trends (multi-year comparisons)
$db->query("SELECT YEAR(date_of_burial) as yr, COUNT(*) as c FROM cemetery_records WHERE date_of_burial IS NOT NULL AND YEAR(date_of_burial)>=:sy GROUP BY yr ORDER BY yr");
$db->bind(':sy', $currentYear-5);
$trendBurials = $db->resultSet() ?: [];
$db->query("SELECT YEAR(date_paid) as yr, COALESCE(SUM(amount),0) as t FROM payments WHERE status IN {$confirmedIn} AND particulars NOT IN {$excludedPart} AND YEAR(date_paid)>=:sy GROUP BY yr ORDER BY yr");
$db->bind(':sy', $currentYear-5);
$trendRevenue = $db->resultSet() ?: [];
$query = "SELECT YEAR(created_at) AS year, COUNT(*) AS total 
          FROM cemetery_records 
          GROUP BY YEAR(created_at)
          ORDER BY year ASC";$trendUtilization = $db->resultSet() ?: [];

// Demographic
$byGender=[];
try {
    $db->query("SELECT COALESCE(gender,'Unknown') as g, COUNT(*) as c FROM cemetery_records GROUP BY gender ORDER BY c DESC");
    $byGender = $db->resultSet() ?: [];
} catch(Exception $e) {}

?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<style>
/* ── Base Typography & Colors ─────────────────────────── */
@import url('https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;600&display=swap');

:root {
    --ana-navy:   #0f2044;
    --ana-blue:   #1a56db;
    --ana-blue2:  #3b82f6;
    --ana-teal:   #0891b2;
    --ana-green:  #16a34a;
    --ana-amber:  #d97706;
    --ana-red:    #dc2626;
    --ana-purple: #7c3aed;
    --ana-pink:   #db2777;
    --ana-indigo: #4f46e5;
    --ana-bg:     #f1f5f9;
    --ana-card:   #ffffff;
    --ana-border: #e2e8f0;
    --ana-text:   #0f172a;
    --ana-muted:  #64748b;
    --ana-light:  #f8fafc;
    --ana-shadow: 0 1px 3px rgba(0,0,0,.06), 0 4px 16px rgba(0,0,0,.06);
    --ana-shadow-md: 0 4px 24px rgba(0,0,0,.10);
}

body { font-family: 'Plus Jakarta Sans', sans-serif !important; background: var(--ana-bg); }

/* ── Analytics Header ─────────────────────────────────── */
.ana-header {
    background: linear-gradient(135deg, #0f2044 0%, #1a3a6e 50%, #1a56db 100%);
    border-radius: 18px;
    padding: 1.5rem 2rem;
    margin-bottom: 1.5rem;
    position: relative;
    overflow: hidden;
}
.ana-header::before {
    content: '';
    position: absolute;
    top: -40px; right: -40px;
    width: 200px; height: 200px;
    border-radius: 50%;
    background: rgba(255,255,255,.05);
}
.ana-header::after {
    content: '';
    position: absolute;
    bottom: -60px; left: 30%;
    width: 280px; height: 280px;
    border-radius: 50%;
    background: rgba(255,255,255,.03);
}
.ana-header h2 { color: #fff; font-size: 1.5rem; font-weight: 800; margin: 0; }
.ana-header p  { color: rgba(255,255,255,.75); margin: .25rem 0 0; font-size: .84rem; }

/* ── Section Navigation ───────────────────────────────── */
.ana-nav {
    display: flex;
    flex-wrap: wrap;
    gap: .35rem;
    margin-bottom: 1.5rem;
    background: var(--ana-card);
    border-radius: 14px;
    padding: .6rem .75rem;
    box-shadow: var(--ana-shadow);
}
.ana-nav a {
    display: inline-flex; align-items: center; gap: .3rem;
    padding: .35rem .75rem;
    border-radius: 8px;
    font-size: .75rem; font-weight: 700;
    color: var(--ana-muted);
    background: transparent;
    border: none;
    text-decoration: none;
    transition: all .15s;
    letter-spacing: .02em;
}
.ana-nav a:hover   { background: #eff6ff; color: var(--ana-blue); }
.ana-nav a.active  { background: var(--ana-blue); color: #fff; }
.ana-nav a i       { font-size: .7rem; }

/* ── KPI Cards ────────────────────────────────────────── */
.kpi-card {
    border: none;
    border-radius: 16px;
    overflow: hidden;
    box-shadow: var(--ana-shadow);
    transition: transform .15s, box-shadow .15s;
    background: var(--ana-card);
}
.kpi-card:hover { transform: translateY(-3px); box-shadow: var(--ana-shadow-md); }
.kpi-icon {
    width: 52px; height: 52px; border-radius: 13px;
    display: flex; align-items: center; justify-content: center;
    font-size: 1.35rem; flex-shrink: 0;
}
.kpi-label { font-size: .7rem; font-weight: 700; color: var(--ana-muted); text-transform: uppercase; letter-spacing: .06em; }
.kpi-value { font-size: 1.75rem; font-weight: 800; color: var(--ana-text); line-height: 1.1; font-family: 'Plus Jakarta Sans', sans-serif; }
.kpi-sub   { font-size: .71rem; color: #94a3b8; }
.kpi-trend {
    display: inline-flex; align-items: center; gap: 3px;
    font-size: .7rem; font-weight: 700; padding: 2px 7px;
    border-radius: 20px;
}
.kpi-trend.up   { background: #dcfce7; color: #15803d; }
.kpi-trend.down { background: #fee2e2; color: #dc2626; }

/* ── Chart Cards ──────────────────────────────────────── */
.chart-card {
    border: none;
    border-radius: 16px;
    box-shadow: var(--ana-shadow);
    background: var(--ana-card);
    margin-bottom: 1.25rem;
    overflow: hidden;
}
.chart-card .card-header {
    background: var(--ana-card);
    border-bottom: 1px solid var(--ana-border);
    border-radius: 16px 16px 0 0 !important;
    font-weight: 700; font-size: .8rem; color: var(--ana-text);
    padding: .85rem 1.1rem;
}
.chart-card .card-body { padding: .9rem 1.1rem; }
.chart-wrap canvas { width: 100% !important; }

/* ── Section Title ────────────────────────────────────── */
.sec-title {
    font-size: 1.05rem; font-weight: 800; color: var(--ana-navy);
    border-left: 4px solid var(--ana-blue);
    padding-left: .65rem; margin-bottom: 1.1rem;
    display: flex; align-items: center; gap: .5rem;
}

/* ── Tables ───────────────────────────────────────────── */
.ana-table { width: 100%; border-collapse: collapse; font-size: .81rem; }
.ana-table thead th {
    background: var(--ana-light); font-size: .7rem; font-weight: 700;
    color: var(--ana-muted); text-transform: uppercase; letter-spacing: .05em;
    border-bottom: 2px solid var(--ana-border); white-space: nowrap;
    padding: .6rem .8rem;
}
.ana-table tbody td  { padding: .5rem .8rem; vertical-align: middle; border-bottom: 1px solid #f1f5f9; }
.ana-table tbody tr:hover { background: #f8fafc; }
.ana-table .mono { font-family: 'JetBrains Mono', monospace; }

/* ── Filter Bar ───────────────────────────────────────── */
.filter-bar {
    background: var(--ana-card);
    border-radius: 12px;
    padding: .7rem 1rem;
    margin-bottom: 1.25rem;
    display: flex; flex-wrap: wrap; gap: .65rem; align-items: center;
    box-shadow: var(--ana-shadow);
}
.filter-bar label { font-size: .78rem; font-weight: 700; color: var(--ana-text); margin: 0; }
.filter-bar .form-select, .filter-bar .form-control {
    font-size: .8rem; padding: .32rem .65rem; border-radius: 8px;
    border: 1.5px solid var(--ana-border); max-width: 140px;
}

/* ── Progress bars ────────────────────────────────────── */
.ana-progress { border-radius: 30px; height: 9px; background: #f1f5f9; overflow: hidden; }
.ana-progress-bar { height: 100%; border-radius: 30px; transition: width .6s ease; }

/* ── Badges ───────────────────────────────────────────── */
.live-badge {
    display: inline-flex; align-items: center; gap: 4px;
    background: #d1fae5; color: #065f46; font-size: .62rem; font-weight: 700;
    padding: 2px 9px; border-radius: 12px; border: 1px solid #a7f3d0;
}
.live-dot { width: 6px; height: 6px; border-radius: 50%; background: #10b981; animation: blink 1.8s infinite; }
@keyframes blink { 0%,100%{opacity:1}50%{opacity:.2} }

.stat-badge {
    display: inline-flex; align-items: center; gap: 3px;
    font-size: .65rem; font-weight: 700;
    padding: 2px 8px; border-radius: 20px;
}

/* ── Alert banners ───────────────────────────────────── */
.ana-alert {
    border-radius: 10px; padding: .6rem 1rem;
    font-size: .8rem; font-weight: 600;
    display: flex; align-items: center; gap: .5rem;
    margin-bottom: .75rem;
}

/* ── Empty State ─────────────────────────────────────── */
.chart-empty {
    display: flex; flex-direction: column; align-items: center; justify-content: center;
    height: 100%; min-height: 120px; color: #94a3b8;
}
.chart-empty i { font-size: 2rem; opacity: .25; margin-bottom: .5rem; }
.chart-empty p { font-size: .78rem; margin: 0; text-align: center; }

/* ── Notification pills ──────────────────────────────── */
.notif-type-pill {
    display: inline-block; font-size: .65rem; font-weight: 700;
    padding: 2px 8px; border-radius: 20px;
    background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe;
}

/* ── Responsive ──────────────────────────────────────── */
@media (max-width: 576px) {
    .kpi-value { font-size: 1.3rem; }
    .ana-nav a { font-size: .7rem; padding: .3rem .55rem; }
    .ana-header { padding: 1rem 1.1rem; }
    .ana-header h2 { font-size: 1.1rem; }
}
</style>

<!-- ══════════════════════════════════════════════════════════════
     ANALYTICS HEADER
══════════════════════════════════════════════════════════════ -->
<div class="ana-header d-flex flex-wrap justify-content-between align-items-center gap-3">
    <div>
        <h2><i class="fas fa-chart-mixed me-2"></i>Analytics Dashboard</h2>
        <p>Data-driven insights for cemetery operations, payments, and capacity — <?php echo date('F j, Y'); ?></p>
    </div>
    <div class="d-flex gap-2 align-items-center flex-wrap">
        <span class="live-badge"><span class="live-dot"></span>LIVE DATA</span>
        <button onclick="refreshAllCharts()" id="refreshBtn" class="btn btn-sm btn-light fw-bold" style="font-size:.78rem;border-radius:8px;">
            <i class="fas fa-sync-alt me-1"></i>Refresh
        </button>
        <a href="?section=<?php echo $section; ?>&year=<?php echo $filterYear; ?>&export=pdf" class="btn btn-sm btn-light fw-bold" style="font-size:.78rem;border-radius:8px;">
            <i class="fas fa-file-pdf me-1 text-danger"></i>PDF
        </a>
        <a href="?section=<?php echo $section; ?>&year=<?php echo $filterYear; ?>&export=csv" class="btn btn-sm btn-light fw-bold" style="font-size:.78rem;border-radius:8px;">
            <i class="fas fa-file-csv me-1 text-success"></i>CSV
        </a>
    </div>
</div>

<!-- ══════════════════════════════════════════════════════════════
     SECTION NAVIGATION
══════════════════════════════════════════════════════════════ -->
<div class="ana-nav">
    <?php
    $navItems = [
        'overview'      => ['icon' => 'fas fa-th-large',              'label' => 'Overview'],
        'burial'        => ['icon' => 'fas fa-cross',                  'label' => 'Burial'],
        'revenue'       => ['icon' => 'fas fa-peso-sign',              'label' => 'Revenue'],
        'payment'       => ['icon' => 'fas fa-credit-card',            'label' => 'Payments'],
        'due_overdue'   => ['icon' => 'fas fa-clock-rotate-left',      'label' => 'Due & Overdue'],
        'space'         => ['icon' => 'fas fa-map',                    'label' => 'Space'],
        'expiring'      => ['icon' => 'fas fa-hourglass-half',         'label' => 'Expiring'],
        'staff'         => ['icon' => 'fas fa-users-cog',              'label' => 'Staff'],
        'demographic'   => ['icon' => 'fas fa-people-group',           'label' => 'Demographics'],
        'notifications' => ['icon' => 'fas fa-bell',                   'label' => 'Notifications'],
        'trends'        => ['icon' => 'fas fa-arrow-trend-up',         'label' => 'Trends'],
    ];
    foreach ($navItems as $key => $nav): ?>
    <a href="?section=<?php echo $key; ?>&year=<?php echo $filterYear; ?>" class="<?php echo $section===$key?'active':''; ?>">
        <i class="<?php echo $nav['icon']; ?>"></i><?php echo $nav['label']; ?>
    </a>
    <?php endforeach; ?>
</div>

<!-- ══════════════════════════════════════════════════════════════
     YEAR FILTER
══════════════════════════════════════════════════════════════ -->
<div class="filter-bar">
    <label><i class="fas fa-calendar-days me-1"></i>Year:</label>
    <form method="GET" class="d-flex gap-2 align-items-center" id="filterForm">
        <input type="hidden" name="section" value="<?php echo $section; ?>">
        <select name="year" class="form-select" onchange="document.getElementById('filterForm').submit()">
            <?php foreach ($yearOptions as $y): ?>
            <option value="<?php echo $y; ?>" <?php echo $filterYear===$y?'selected':''; ?>><?php echo $y; ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="btn btn-sm btn-primary" style="font-size:.78rem;padding:.32rem .8rem;border-radius:8px;">
            <i class="fas fa-filter me-1"></i>Apply
        </button>
    </form>
    <span class="ms-auto text-muted" style="font-size:.73rem;">
        Showing: <strong><?php echo $filterYear; ?></strong>
        &nbsp;<span id="globalLastUpdated" style="color:#94a3b8;font-size:.68rem;"></span>
    </span>
</div>

<!-- ══════════════════════════════════════════════════════════════
     GLOBAL KPI CARDS (all sections)
══════════════════════════════════════════════════════════════ -->
<div class="row g-3 mb-4">
    <div class="col-6 col-sm-3">
        <div class="card kpi-card h-100">
            <div class="card-body d-flex align-items-center gap-3 py-3">
                <div class="kpi-icon" style="background:#eff6ff;"><i class="fas fa-cross" style="color:#1a56db;"></i></div>
                <div>
                    <div class="kpi-label">Total Burials</div>
                    <div class="kpi-value" id="kpiTotalBurials"><?php echo number_format($totalBurials); ?></div>
                    <div class="kpi-sub">All-time records</div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-sm-3">
        <div class="card kpi-card h-100" style="border-left:4px solid #8b5cf6;">
            <div class="card-body d-flex align-items-center gap-3 py-3">
                <div class="kpi-icon" style="background:#f5f3ff;"><i class="fas fa-ban" style="color:#8b5cf6;"></i></div>
                <div style="min-width:0;">
                    <div class="kpi-label">Total Excluded</div>
                    <div class="kpi-value" id="kpiTotalExcluded" style="color:#8b5cf6;font-size:1.45rem;">
                        ₱<?php
                            $excDisp = $totalExcluded;
                            echo $excDisp>=1000000?number_format($excDisp/1000000,1).'M':($excDisp>=1000?number_format($excDisp/1000,1).'k':number_format($excDisp,0));
                        ?>
                    </div>
                    <div class="kpi-sub" style="color:#7c3aed;">New Niche · Floor · Layer</div>
                    <?php if ($totalExcluded >= 50000): ?>
                    <span style="display:inline-block;margin-top:3px;font-size:.62rem;font-weight:700;background:#ede9fe;color:#7c3aed;padding:1px 7px;border-radius:10px;">
                        <i class="fas fa-circle-info me-1"></i>≥ ₱50,000 threshold
                    </span>
                    <?php endif; ?>
                    <a href="payments_history.php?filter=excluded" style="display:block;font-size:.72rem;font-weight:700;color:#8b5cf6;margin-top:4px;text-decoration:none;">View excluded →</a>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-sm-3">
        <div class="card kpi-card h-100">
            <div class="card-body d-flex align-items-center gap-3 py-3">
                <div class="kpi-icon" style="background:#fef2f2;"><i class="fas fa-user-xmark" style="color:#dc2626;"></i></div>
                <div>
                    <div class="kpi-label">Unpaid Clients</div>
                    <div class="kpi-value" id="kpiUnpaid"><?php echo number_format($unpaidClients); ?></div>
                    <div class="kpi-sub">No payment on record</div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-sm-3">
        <div class="card kpi-card h-100">
            <div class="card-body d-flex align-items-center gap-3 py-3">
                <div class="kpi-icon" style="background:#fefce8;"><i class="fas fa-map-pin" style="color:#d97706;"></i></div>
                <div>
                    <div class="kpi-label">Available Slots</div>
                    <div class="kpi-value" id="kpiSlots"><?php echo number_format($availableSlots); ?></div>
                    <div class="kpi-sub">of <?php echo number_format($totalSlots); ?> total</div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ══════════════════════════════════════════════════════════════
     OVERVIEW SECTION
══════════════════════════════════════════════════════════════ -->
<?php if ($section === 'overview'): ?>
<div class="sec-title"><i class="fas fa-th-large text-primary"></i>System Overview</div>
<div class="row g-3">
    <div class="col-lg-8">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-chart-line me-1 text-primary"></i>Monthly Burial Trend — <?php echo $filterYear; ?></span>
                <div class="d-flex gap-2 align-items-center">
                    <span class="stat-badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25" id="burialTrendTotal"><?php echo array_sum($monthlyBurials); ?> burials</span>
                    <span class="live-badge"><span class="live-dot"></span>LIVE</span>
                </div>
            </div>
            <div class="card-body">
                <div class="chart-wrap" style="height:210px;"><canvas id="burialTrendChart"></canvas></div>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-circle-half-stroke me-1 text-warning"></i>Payment Status</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body"><div class="chart-wrap" style="height:210px;"><canvas id="paymentStatusChart"></canvas></div></div>
        </div>
    </div>
    <div class="col-lg-8">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-chart-area me-1 text-success"></i>Monthly Revenue — <?php echo $filterYear; ?></span>
                <div class="d-flex gap-2 align-items-center">
                    <span class="stat-badge bg-success bg-opacity-10 text-success border border-success border-opacity-25" id="revenueTrendTotal">₱<?php echo number_format(array_sum($monthlyRevenue),2); ?></span>
                    <span class="live-badge"><span class="live-dot"></span>LIVE</span>
                </div>
            </div>
            <div class="card-body"><div class="chart-wrap" style="height:210px;"><canvas id="revenueTrendChart"></canvas></div></div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-tags me-1 text-info"></i>Revenue by Type</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body">
                <div class="chart-wrap" style="height:210px;">
                    <?php if (!empty($typeLabels)): ?><canvas id="revenueTypeChart"></canvas><?php else: ?>
                    <div class="chart-empty"><i class="fas fa-tags"></i><p>No payment type data.</p></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-map me-1 text-warning"></i>Cemetery Occupancy by Section</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body">
                <div class="chart-wrap" style="height:210px;">
                    <?php if (!empty($sectionLabels)): ?><canvas id="occupancyChart"></canvas><?php else: ?>
                    <div class="chart-empty"><i class="fas fa-map"></i><p>No section data.</p></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card chart-card">
            <div class="card-header"><i class="fas fa-bars-progress me-1 text-secondary"></i>Space Utilisation by Section</div>
            <div class="card-body">
                <?php if (!empty($sectionLabels)):
                    foreach ($sectionLabels as $i => $sLbl):
                        $tot=($sectionUsed[$i]??0)+($sectionAvail[$i]??0);
                        $pct=$tot>0?round(($sectionUsed[$i]/$tot)*100):0;
                        $clr=$pct>=90?'var(--ana-red)':($pct>=70?'var(--ana-amber)':'var(--ana-green)');
                ?>
                <div class="mb-2">
                    <div class="d-flex justify-content-between mb-1">
                        <span style="font-size:.77rem;font-weight:600;"><?php echo htmlspecialchars($sLbl); ?></span>
                        <span style="font-size:.71rem;color:var(--ana-muted);"><?php echo $sectionUsed[$i]; ?>/<?php echo $tot; ?> (<?php echo $pct; ?>%)</span>
                    </div>
                    <div class="ana-progress"><div class="ana-progress-bar" style="width:<?php echo $pct; ?>%;background:<?php echo $clr; ?>;"></div></div>
                </div>
                <?php endforeach; else: ?>
                <div class="chart-empty"><i class="fas fa-map"></i><p>No cemetery section data.</p></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-lg-7">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-triangle-exclamation me-1 text-danger"></i>Top Unpaid Clients</span>
                <a href="?section=payment" class="btn btn-sm btn-outline-danger" style="font-size:.72rem;padding:.25rem .65rem;border-radius:8px;">View All</a>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="ana-table">
                        <thead><tr><th>#</th><th>Record</th><th>Deceased</th><th>Payer</th><th class="text-end">Balance</th></tr></thead>
                        <tbody>
                        <?php if (!empty($topUnpaid)): foreach ($topUnpaid as $i => $r): ?>
                        <tr>
                            <td class="text-muted"><?php echo $i+1; ?></td>
                            <td><strong style="color:#4c1d95;font-size:.78rem;"><?php echo htmlspecialchars($r['record_code']); ?></strong></td>
                            <td><?php echo htmlspecialchars($r['deceased_name']); ?></td>
                            <td><?php echo htmlspecialchars($r['payer_name']??'—'); ?></td>
                            <td class="text-end fw-bold text-danger mono">₱<?php echo number_format(floatval($r['balance']),2); ?></td>
                        </tr>
                        <?php endforeach; else: ?>
                        <tr><td colspan="5" class="text-center py-4 text-muted">No unpaid clients found.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-receipt me-1 text-success"></i>Recent Payments</span>
                <a href="payments_history.php" class="btn btn-sm btn-outline-success" style="font-size:.72rem;padding:.25rem .65rem;border-radius:8px;">View All</a>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="ana-table">
                        <thead><tr><th>Payer</th><th>Type</th><th class="text-end">Amount</th><th>Date</th></tr></thead>
                        <tbody>
                        <?php if (!empty($recentPayments)): foreach ($recentPayments as $p): ?>
                        <tr>
                            <td style="font-size:.79rem;"><?php echo htmlspecialchars($p['payer_name']??'—'); ?></td>
                            <td><span class="badge bg-light text-dark border" style="font-size:.65rem;"><?php echo htmlspecialchars($p['particulars']??'—'); ?></span></td>
                            <td class="text-end fw-bold text-success mono" style="font-size:.79rem;">₱<?php echo number_format(floatval($p['amount']),2); ?></td>
                            <td style="font-size:.7rem;color:var(--ana-muted);"><?php echo !empty($p['date_paid'])?date('M j',strtotime($p['date_paid'])):'—'; ?></td>
                        </tr>
                        <?php endforeach; else: ?>
                        <tr><td colspan="4" class="text-center py-4 text-muted">No recent payments.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ══════════════════════════════════════════════════════════════
     BURIAL ANALYTICS
══════════════════════════════════════════════════════════════ -->
<?php if ($section === 'burial'): ?>
<div class="sec-title"><i class="fas fa-cross text-primary"></i>Burial Analytics</div>

<!-- Burial KPIs -->
<div class="row g-3 mb-3">
    <div class="col-6 col-md-3">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-blue);">
            <div class="card-body text-center py-3">
                <div class="kpi-label">Total Interments</div>
                <div class="kpi-value"><?php echo number_format($totalBurials); ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-green);">
            <div class="card-body text-center py-3">
                <div class="kpi-label">This Year</div>
                <div class="kpi-value text-success"><?php echo number_format(array_sum($monthlyBurials)); ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-amber);">
            <div class="card-body text-center py-3">
                <div class="kpi-label">New Records</div>
                <div class="kpi-value" style="color:var(--ana-amber);"><?php echo number_format(array_sum($monthlyRecords)); ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-red);">
            <div class="card-body text-center py-3">
                <div class="kpi-label">Exhumations</div>
                <div class="kpi-value text-danger"><?php echo number_format($exhumeTotal); ?></div>
            </div>
        </div>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-8">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-chart-bar me-1 text-primary"></i>Monthly Burials — <?php echo $filterYear; ?></span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body"><div class="chart-wrap" style="height:250px;"><canvas id="burialMonthlyChart"></canvas></div></div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-circle-nodes me-1 text-warning"></i>By Grave Type</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body">
                <div class="chart-wrap" style="height:250px;">
                    <?php if (!empty($burialByType)): ?><canvas id="burialTypeChart"></canvas><?php else: ?>
                    <div class="chart-empty"><i class="fas fa-cross"></i><p>No grave type data.</p></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-chart-line me-1 text-success"></i>Yearly Burial Trend</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body">
                <div class="chart-wrap" style="height:210px;">
                    <?php if (!empty($burialYearly)): ?><canvas id="burialYearlyChart"></canvas><?php else: ?>
                    <div class="chart-empty"><i class="fas fa-chart-line"></i><p>No yearly burial data.</p></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-map-marked me-1 text-danger"></i>Burials by Block</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body">
                <div class="chart-wrap" style="height:210px;">
                    <?php if (!empty($burialBySection)): ?><canvas id="burialBlockChart"></canvas><?php else: ?>
                    <div class="chart-empty"><i class="fas fa-map"></i><p>No block data.</p></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <div class="col-12">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-chart-bar me-1 text-indigo"></i>New Records Added vs Burials — <?php echo $filterYear; ?></span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body"><div class="chart-wrap" style="height:200px;"><canvas id="burialVsRecordsChart"></canvas></div></div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ══════════════════════════════════════════════════════════════
     REVENUE ANALYTICS
══════════════════════════════════════════════════════════════ -->
<?php if ($section === 'revenue'): ?>
<div class="sec-title"><i class="fas fa-peso-sign text-success"></i>Revenue Analytics</div>

<div class="row g-3 mb-3">
    <?php
    $yearRevenue = array_sum($monthlyRevenue);
    $lastMonthRev = $filterYear === $currentYear ? $monthlyRevenue[date('n')-2] ?? 0 : 0;
    $thisMonthRev = $filterYear === $currentYear ? $monthlyRevenue[date('n')-1] ?? 0 : 0;
    $topMonth = array_search(max($monthlyRevenue), $monthlyRevenue);
    ?>
    <div class="col-6 col-md-3">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-green);">
            <div class="card-body text-center py-3">
                <div class="kpi-label">Year Total</div>
                <div class="kpi-value text-success" style="font-size:1.3rem;">₱<?php echo $yearRevenue>=1000000?number_format($yearRevenue/1000000,2).'M':number_format($yearRevenue,0); ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-blue);">
            <div class="card-body text-center py-3">
                <div class="kpi-label">This Month</div>
                <div class="kpi-value" style="font-size:1.3rem;color:var(--ana-blue);">₱<?php echo number_format($thisMonthRev,0); ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-purple);">
            <div class="card-body text-center py-3">
                <div class="kpi-label">Avg. Payment</div>
                <div class="kpi-value" style="font-size:1.3rem;color:var(--ana-purple);">₱<?php echo number_format($avgPayment,0); ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-amber);">
            <div class="card-body text-center py-3">
                <div class="kpi-label">Peak Month</div>
                <div class="kpi-value" style="font-size:1.3rem;color:var(--ana-amber);"><?php echo $monthLabels[$topMonth]; ?></div>
            </div>
        </div>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-8">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-chart-area me-1 text-success"></i>Monthly Revenue — <?php echo $filterYear; ?></span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body"><div class="chart-wrap" style="height:250px;"><canvas id="revMonthlyChart"></canvas></div></div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-chart-pie me-1 text-info"></i>Quarterly Revenue</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body"><div class="chart-wrap" style="height:250px;"><canvas id="revQuarterlyChart"></canvas></div></div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-chart-line me-1 text-primary"></i>Year-over-Year Revenue</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body">
                <div class="chart-wrap" style="height:210px;">
                    <?php if (!empty($revenueGrowth)): ?><canvas id="revYoyChart"></canvas><?php else: ?>
                    <div class="chart-empty"><i class="fas fa-chart-line"></i><p>No multi-year data yet.</p></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-tags me-1 text-warning"></i>Revenue by Payment Type</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body">
                <div class="chart-wrap" style="height:210px;">
                    <?php if (!empty($typeLabels)): ?><canvas id="revTypeChart"></canvas><?php else: ?>
                    <div class="chart-empty"><i class="fas fa-tags"></i><p>No payment type data.</p></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <!-- Fee Breakdown Table -->
    <div class="col-12">
        <div class="card chart-card">
            <div class="card-header"><i class="fas fa-table me-1 text-secondary"></i>Fee Breakdown by Month — <?php echo $filterYear; ?></div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="ana-table">
                        <thead>
                            <tr>
                                <th>Fee Type</th>
                                <?php foreach ($monthLabels as $ml): ?><th class="text-end"><?php echo $ml; ?></th><?php endforeach; ?>
                                <th class="text-end">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!empty($feeBreakdown)): foreach ($feeBreakdown as $type => $byMonth):
                            $rowTotal = array_sum($byMonth); ?>
                        <tr>
                            <td style="font-weight:600;font-size:.79rem;"><?php echo htmlspecialchars($type); ?></td>
                            <?php for ($m=0; $m<12; $m++): $val=$byMonth[$m]??0; ?>
                            <td class="text-end mono" style="font-size:.75rem;<?php echo $val>0?'color:var(--ana-green);':'color:#cbd5e1;'; ?>">
                                <?php echo $val>0?'₱'.number_format($val,0):'—'; ?>
                            </td>
                            <?php endfor; ?>
                            <td class="text-end fw-bold mono" style="color:var(--ana-blue);">₱<?php echo number_format($rowTotal,0); ?></td>
                        </tr>
                        <?php endforeach; else: ?>
                        <tr><td colspan="14" class="text-center py-4 text-muted">No fee breakdown data.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ══════════════════════════════════════════════════════════════
     PAYMENT ANALYTICS
══════════════════════════════════════════════════════════════ -->
<?php if ($section === 'payment'): ?>
<div class="sec-title"><i class="fas fa-credit-card text-primary"></i>Payment Analytics</div>

<div class="row g-3 mb-3">
    <div class="col-6 col-md-3">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-green);">
            <div class="card-body text-center py-3"><div class="kpi-label">Confirmed</div><div class="kpi-value text-success"><?php echo number_format($piePaid); ?></div></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-amber);">
            <div class="card-body text-center py-3"><div class="kpi-label">Partial</div><div class="kpi-value" style="color:var(--ana-amber);"><?php echo number_format($piePartial); ?></div></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-red);">
            <div class="card-body text-center py-3"><div class="kpi-label">Unpaid</div><div class="kpi-value text-danger"><?php echo number_format($pieUnpaid); ?></div></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-indigo);">
            <div class="card-body text-center py-3"><div class="kpi-label">Avg. Payment</div><div class="kpi-value" style="color:var(--ana-indigo);font-size:1.2rem;">₱<?php echo number_format($avgPayment,0); ?></div></div>
        </div>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-5">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-circle-half-stroke me-1 text-warning"></i>Payment Status Distribution</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body"><div class="chart-wrap" style="height:240px;"><canvas id="pmtStatusChart"></canvas></div></div>
        </div>
    </div>
    <div class="col-lg-7">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-calendar-week me-1 text-primary"></i>Payments by Day of Week</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body"><div class="chart-wrap" style="height:240px;"><canvas id="pmtDowChart"></canvas></div></div>
        </div>
    </div>
    <div class="col-12">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-chart-line me-1 text-success"></i>Daily Payment Activity (Last 30 Days)</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body">
                <div class="chart-wrap" style="height:200px;">
                    <?php if (!empty($paymentTrend)): ?><canvas id="pmtDailyChart"></canvas><?php else: ?>
                    <div class="chart-empty"><i class="fas fa-chart-line"></i><p>No payment activity in the last 30 days.</p></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <!-- Unpaid clients full table -->
    <div class="col-12">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-triangle-exclamation me-1 text-danger"></i>Clients with Outstanding Balances</span>
                <span class="badge bg-danger"><?php echo count($topUnpaid); ?> shown</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="ana-table">
                        <thead><tr><th>#</th><th>Record</th><th>Deceased</th><th>Payer</th><th>Location</th><th class="text-end">Due</th><th class="text-end">Paid</th><th class="text-end">Balance</th><th>Action</th></tr></thead>
                        <tbody>
                        <?php if (!empty($topUnpaid)):
                            $grandBal = array_sum(array_column($topUnpaid,'balance'));
                            foreach ($topUnpaid as $i => $r): ?>
                        <tr>
                            <td class="text-muted"><?php echo $i+1; ?></td>
                            <td><strong style="color:#4c1d95;font-size:.77rem;"><?php echo htmlspecialchars($r['record_code']); ?></strong></td>
                            <td><?php echo htmlspecialchars($r['deceased_name']); ?></td>
                            <td><?php echo htmlspecialchars($r['payer_name']??'—'); ?></td>
                            <td style="font-size:.74rem;">Blk <?php echo htmlspecialchars($r['block']??'—'); ?> · Lot <?php echo htmlspecialchars($r['lot']??'—'); ?></td>
                            <td class="text-end mono">₱<?php echo number_format(floatval($r['total_due']??0),2); ?></td>
                            <td class="text-end text-success mono">₱<?php echo number_format(floatval($r['total_paid']??0),2); ?></td>
                            <td class="text-end fw-bold text-danger mono">₱<?php echo number_format(floatval($r['balance']),2); ?></td>
                            <td>
                                <a href="add_payment.php?record_id=<?php echo (int)$r['id']; ?>" class="btn btn-sm" style="background:#d1fae5;color:#065f46;font-size:.7rem;padding:2px 8px;border-radius:6px;">
                                    <i class="fas fa-plus-circle"></i> Pay
                                </a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <tr style="background:#fef2f2;">
                            <td colspan="7" class="text-end fw-bold text-danger">Total Outstanding:</td>
                            <td class="text-end fw-bold text-danger mono" style="font-size:1rem;">₱<?php echo number_format($grandBal,2); ?></td>
                            <td></td>
                        </tr>
                        <?php else: ?>
                        <tr><td colspan="9" class="text-center py-5 text-muted"><i class="fas fa-check-circle fa-2x mb-2 d-block text-success opacity-50"></i>No unpaid clients found!</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ══════════════════════════════════════════════════════════════
     DUE & OVERDUE MONITORING
══════════════════════════════════════════════════════════════ -->
<?php if ($section === 'due_overdue'): ?>
<div class="sec-title"><i class="fas fa-clock-rotate-left text-danger"></i>Due & Overdue Monitoring</div>

<div class="row g-3 mb-3">
    <div class="col-6 col-md-3">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-amber);">
            <div class="card-body text-center py-3">
                <div class="kpi-label">Due This Week</div>
                <div class="kpi-value" style="color:var(--ana-amber);"><?php echo number_format($dueThisWeek); ?></div>
                <div class="kpi-sub">pending payments</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-blue);">
            <div class="card-body text-center py-3">
                <div class="kpi-label">Due This Month</div>
                <div class="kpi-value" style="color:var(--ana-blue);"><?php echo number_format($dueThisMonth); ?></div>
                <div class="kpi-sub">pending payments</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-red);">
            <div class="card-body text-center py-3">
                <div class="kpi-label">Overdue Count</div>
                <div class="kpi-value text-danger"><?php echo number_format($overdueCount); ?></div>
                <div class="kpi-sub">with outstanding balance</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-purple);">
            <div class="card-body text-center py-3">
                <div class="kpi-label">Avg. Delay</div>
                <div class="kpi-value" style="color:var(--ana-purple);"><?php echo number_format($avgDelayDays); ?><small style="font-size:.7rem;font-weight:500;"> days</small></div>
                <div class="kpi-sub">from burial date</div>
            </div>
        </div>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-7">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-chart-bar me-1 text-danger"></i>Overdue Records by Month — <?php echo $filterYear; ?></span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body"><div class="chart-wrap" style="height:230px;"><canvas id="overdueMonthChart"></canvas></div></div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card chart-card">
            <div class="card-header"><i class="fas fa-trophy me-1 text-warning"></i>Frequent Late Payers</div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="ana-table">
                        <thead><tr><th>#</th><th>Payer Name</th><th class="text-center">Late Count</th><th>Last Payment</th></tr></thead>
                        <tbody>
                        <?php if (!empty($latePayers)): foreach ($latePayers as $i => $lp): ?>
                        <tr>
                            <td class="text-muted"><?php echo $i+1; ?></td>
                            <td><?php echo htmlspecialchars($lp['payer_name']??'—'); ?></td>
                            <td class="text-center"><span class="badge bg-danger bg-opacity-10 text-danger"><?php echo (int)$lp['late_count']; ?>x late</span></td>
                            <td style="font-size:.73rem;color:var(--ana-muted);"><?php echo !empty($lp['last_payment'])?date('M j, Y',strtotime($lp['last_payment'])):'—'; ?></td>
                        </tr>
                        <?php endforeach; else: ?>
                        <tr><td colspan="4" class="text-center py-4 text-muted"><i class="fas fa-check-circle text-success"></i> No frequent late payers.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <div class="col-12">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-chart-line me-1 text-warning"></i>Overdue vs Due vs Confirmed — <?php echo $filterYear; ?> Monthly</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body"><div class="chart-wrap" style="height:210px;"><canvas id="dueVsOverdueChart"></canvas></div></div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ══════════════════════════════════════════════════════════════
     SPACE AVAILABILITY
══════════════════════════════════════════════════════════════ -->
<?php if ($section === 'space'): ?>
<div class="sec-title"><i class="fas fa-map text-warning"></i>Cemetery Space Availability</div>
<?php $occPct = $totalSlots>0?round(($usedSlots/$totalSlots)*100,1):0; ?>
<?php if ($occPct >= 90): ?>
<div class="ana-alert bg-danger bg-opacity-10 text-danger border border-danger border-opacity-25">
    <i class="fas fa-triangle-exclamation"></i>
    <strong>Critical:</strong> Cemetery is <?php echo $occPct; ?>% occupied. Immediate planning required.
</div>
<?php elseif ($occPct >= 70): ?>
<div class="ana-alert bg-warning bg-opacity-10 text-warning border border-warning border-opacity-25">
    <i class="fas fa-exclamation-circle"></i>
    <strong>Warning:</strong> Cemetery is <?php echo $occPct; ?>% occupied. Consider expanding or planning new sections.
</div>
<?php endif; ?>

<div class="row g-3 mb-3">
    <div class="col-md-4">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-blue);">
            <div class="card-body text-center py-3"><div class="kpi-label">Total Slots</div><div class="kpi-value"><?php echo number_format($totalSlots); ?></div></div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-red);">
            <div class="card-body text-center py-3"><div class="kpi-label">Occupied</div><div class="kpi-value text-danger"><?php echo number_format($usedSlots); ?></div></div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-green);">
            <div class="card-body text-center py-3"><div class="kpi-label">Available</div><div class="kpi-value text-success"><?php echo number_format($availableSlots); ?></div></div>
        </div>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-7">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-chart-bar me-1 text-warning"></i>Slots by Section</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body">
                <div class="chart-wrap" style="height:280px;">
                    <?php if (!empty($sectionLabels)): ?><canvas id="spaceBarChart"></canvas><?php else: ?>
                    <div class="chart-empty"><i class="fas fa-map"></i><p>No section data.</p></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-circle me-1 text-info"></i>Overall Occupancy</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body">
                <div class="chart-wrap" style="height:180px;">
                    <?php if ($totalSlots>0): ?><canvas id="spaceDonutChart"></canvas><?php else: ?>
                    <div class="chart-empty"><i class="fas fa-circle"></i><p>No slot data.</p></div>
                    <?php endif; ?>
                </div>
                <div class="text-center mt-2">
                    <span class="fw-bold" style="font-size:1.4rem;"><?php echo $occPct; ?>%</span>
                    <span class="text-muted" style="font-size:.82rem;"> occupied</span>
                </div>
            </div>
        </div>
    </div>
    <?php if (!empty($sectionLabels)): ?>
    <div class="col-12">
        <div class="card chart-card">
            <div class="card-header"><i class="fas fa-exclamation-triangle me-1 text-danger"></i>Nearly Full Sections (≥70% occupied)</div>
            <div class="card-body">
                <?php
                $nearlyFull = [];
                foreach ($sectionLabels as $i => $sLbl) {
                    $tot=($sectionUsed[$i]??0)+($sectionAvail[$i]??0);
                    $pct=$tot>0?round(($sectionUsed[$i]/$tot)*100):0;
                    if ($pct >= 70) $nearlyFull[] = ['name'=>$sLbl,'used'=>$sectionUsed[$i],'total'=>$tot,'pct'=>$pct];
                }
                if (!empty($nearlyFull)): usort($nearlyFull,fn($a,$b)=>$b['pct']<=>$a['pct']);
                foreach ($nearlyFull as $sec):
                    $clr=$sec['pct']>=90?'danger':($sec['pct']>=80?'warning':'info'); ?>
                <div class="mb-2">
                    <div class="d-flex justify-content-between mb-1">
                        <span style="font-weight:700;font-size:.82rem;"><?php echo htmlspecialchars($sec['name']); ?></span>
                        <span class="badge bg-<?php echo $clr; ?>"><?php echo $sec['pct']; ?>% full · <?php echo $sec['used']; ?>/<?php echo $sec['total']; ?> slots</span>
                    </div>
                    <div class="ana-progress">
                        <div class="ana-progress-bar" style="width:<?php echo $sec['pct']; ?>%;background:var(--ana-<?php echo $sec['pct']>=90?'red':($sec['pct']>=80?'amber':'blue'); ?>);"></div>
                    </div>
                </div>
                <?php endforeach; else: ?>
                <div class="text-center py-3 text-success"><i class="fas fa-check-circle me-2"></i>No sections are nearly full — good capacity available.</div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<!-- ══════════════════════════════════════════════════════════════
     EXPIRING RECORDS
══════════════════════════════════════════════════════════════ -->
<?php if ($section === 'expiring'): ?>
<div class="sec-title"><i class="fas fa-hourglass-half text-warning"></i>Expiring Records</div>
<p class="text-muted mb-3" style="font-size:.83rem;">Records whose latest paid coverage year is at or before next year.</p>
<?php $expiredCount = count(array_filter($expiringRecords,fn($r)=>(int)($r['last_coverage']??0)<$currentYear));
$expiringCount = count($expiringRecords) - $expiredCount; ?>
<div class="row g-3 mb-3">
    <div class="col-md-4">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-red);">
            <div class="card-body text-center py-3"><div class="kpi-label">Expired</div><div class="kpi-value text-danger"><?php echo $expiredCount; ?></div><div class="kpi-sub">coverage year passed</div></div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-amber);">
            <div class="card-body text-center py-3"><div class="kpi-label">Expiring Soon</div><div class="kpi-value" style="color:var(--ana-amber);"><?php echo $expiringCount; ?></div><div class="kpi-sub">within next year</div></div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-blue);">
            <div class="card-body text-center py-3"><div class="kpi-label">Total Shown</div><div class="kpi-value" style="color:var(--ana-blue);"><?php echo count($expiringRecords); ?></div><div class="kpi-sub">records listed</div></div>
        </div>
    </div>
</div>
<div class="card chart-card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span>Records Expiring Soon — sorted by coverage year</span>
        <span class="badge bg-warning text-dark"><?php echo count($expiringRecords); ?> records</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="ana-table">
                <thead><tr><th>#</th><th>Record Code</th><th>Deceased</th><th>Payer</th><th>Contact</th><th>Location</th><th class="text-center">Last Coverage</th><th>Status</th><th>Action</th></tr></thead>
                <tbody>
                <?php if (!empty($expiringRecords)): foreach ($expiringRecords as $i => $r):
                    $coverage=(int)($r['last_coverage']??0);
                    $isExpired=$coverage<$currentYear;
                    $badge=$isExpired?'<span class="badge bg-danger">Expired</span>':'<span class="badge bg-warning text-dark">Expiring Soon</span>'; ?>
                <tr <?php echo $isExpired?'style="background:#fff1f2;"':''; ?>>
                    <td class="text-muted"><?php echo $i+1; ?></td>
                    <td><strong style="color:#4c1d95;font-size:.77rem;"><?php echo htmlspecialchars($r['record_code']); ?></strong></td>
                    <td><?php echo htmlspecialchars($r['deceased_name']); ?></td>
                    <td><?php echo htmlspecialchars($r['payer_name']??'—'); ?></td>
                    <td style="font-size:.74rem;"><?php echo htmlspecialchars($r['payer_contact']??'—'); ?></td>
                    <td style="font-size:.74rem;">Blk <?php echo htmlspecialchars($r['block']??'—'); ?> · Lot <?php echo htmlspecialchars($r['lot']??'—'); ?></td>
                    <td class="text-center fw-bold"><?php echo $coverage?:'—'; ?></td>
                    <td><?php echo $badge; ?></td>
                    <td>
                        <a href="reminders.php?record_id=<?php echo (int)$r['id']; ?>" class="btn btn-sm" style="background:#eff6ff;color:#1a56db;font-size:.7rem;padding:2px 8px;border-radius:6px;">
                            <i class="fas fa-bell"></i> Remind
                        </a>
                    </td>
                </tr>
                <?php endforeach; else: ?>
                <tr><td colspan="9" class="text-center py-5 text-muted"><i class="fas fa-check-circle fa-2x mb-2 d-block text-success opacity-50"></i>No expiring records found.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ══════════════════════════════════════════════════════════════
     STAFF PERFORMANCE
══════════════════════════════════════════════════════════════ -->
<?php if ($section === 'staff'): ?>
<div class="sec-title"><i class="fas fa-users-cog text-primary"></i>Staff Performance — <?php echo $filterYear; ?></div>
<div class="row g-3">
    <div class="col-lg-8">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-chart-bar me-1 text-primary"></i>Records Added &amp; Revenue Collected per Staff</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body">
                <div class="chart-wrap" style="height:260px;">
                    <?php if (!empty($staffPerf)): ?><canvas id="staffChart"></canvas><?php else: ?>
                    <div class="chart-empty"><i class="fas fa-users"></i><p>No staff data for <?php echo $filterYear; ?>.</p></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card chart-card">
            <div class="card-header"><i class="fas fa-trophy me-1 text-warning"></i>Top Performers</div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="ana-table">
                        <thead><tr><th>Staff</th><th class="text-end">Collected</th></tr></thead>
                        <tbody>
                        <?php if (!empty($staffPerf)): foreach (array_slice($staffPerf,0,5) as $i => $s): ?>
                        <tr>
                            <td>
                                <div style="font-size:.8rem;font-weight:700;"><?php echo htmlspecialchars($s['name']??$s['email']); ?></div>
                                <div style="font-size:.69rem;color:var(--ana-muted);"><?php echo (int)$s['records_added']; ?> records · <?php echo (int)$s['payments_processed']; ?> payments</div>
                            </td>
                            <td class="text-end fw-bold text-success mono" style="font-size:.8rem;">₱<?php echo number_format(floatval($s['total_collected']),0); ?></td>
                        </tr>
                        <?php endforeach; else: ?>
                        <tr><td colspan="2" class="text-center py-4 text-muted">No staff data.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <!-- Activity Logs -->
    <div class="col-lg-6">
        <div class="card chart-card">
            <div class="card-header"><i class="fas fa-clock-rotate-left me-1 text-info"></i>Recent Records Added</div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="ana-table">
                        <thead><tr><th>Record</th><th>Deceased</th><th>Added By</th><th>Date</th></tr></thead>
                        <tbody>
                        <?php if (!empty($recentRecords)): foreach ($recentRecords as $rr): ?>
                        <tr>
                            <td><strong style="color:#4c1d95;font-size:.76rem;"><?php echo htmlspecialchars($rr['record_code']); ?></strong></td>
                            <td style="font-size:.79rem;"><?php echo htmlspecialchars($rr['deceased_name']); ?></td>
                            <td style="font-size:.72rem;color:var(--ana-muted);"><?php echo htmlspecialchars($rr['added_by']??'—'); ?></td>
                            <td style="font-size:.7rem;color:var(--ana-muted);"><?php echo !empty($rr['created_at'])?date('M j',strtotime($rr['created_at'])):'—'; ?></td>
                        </tr>
                        <?php endforeach; else: ?>
                        <tr><td colspan="4" class="text-center py-3 text-muted">No records.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card chart-card">
            <div class="card-header"><i class="fas fa-receipt me-1 text-success"></i>Recent Payments Processed</div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="ana-table">
                        <thead><tr><th>OR#</th><th>Payer</th><th class="text-end">Amount</th><th>By</th></tr></thead>
                        <tbody>
                        <?php if (!empty($recentPaidPayments)): foreach ($recentPaidPayments as $pp): ?>
                        <tr>
                            <td style="font-size:.75rem;font-weight:700;color:var(--ana-blue);"><?php echo htmlspecialchars($pp['or_number']??'—'); ?></td>
                            <td style="font-size:.79rem;"><?php echo htmlspecialchars($pp['payer_name']??'—'); ?></td>
                            <td class="text-end text-success mono" style="font-size:.78rem;">₱<?php echo number_format(floatval($pp['amount']),2); ?></td>
                            <td style="font-size:.7rem;color:var(--ana-muted);"><?php echo htmlspecialchars($pp['processed_by']??'—'); ?></td>
                        </tr>
                        <?php endforeach; else: ?>
                        <tr><td colspan="4" class="text-center py-3 text-muted">No payments.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ══════════════════════════════════════════════════════════════
     DEMOGRAPHIC ANALYTICS
══════════════════════════════════════════════════════════════ -->
<?php if ($section === 'demographic'): ?>
<div class="sec-title"><i class="fas fa-people-group text-info"></i>Demographic Analytics</div>
<div class="row g-3">
    <div class="col-lg-4">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-venus-mars me-1 text-info"></i>By Gender</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body">
                <div class="chart-wrap" style="height:220px;">
                    <?php if (!empty($byGender)): ?><canvas id="genderChart"></canvas><?php else: ?>
                    <div class="chart-empty"><i class="fas fa-venus-mars"></i><p>Gender data unavailable.<br><small>Requires a <code>gender</code> column in <code>cemetery_records</code>.</small></p></div>
                    <?php endif; ?>
                </div>
                <?php if (!empty($byGender)): ?>
                <div class="mt-3">
                    <?php foreach ($byGender as $g): ?>
                    <div class="d-flex justify-content-between py-1 border-bottom">
                        <span style="font-size:.8rem;font-weight:600;"><?php echo htmlspecialchars($g['g']); ?></span>
                        <span class="badge bg-light text-dark border"><?php echo number_format((int)$g['c']); ?> records</span>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card chart-card">
            <div class="card-header"><i class="fas fa-birthday-cake me-1 text-warning"></i>By Age Group</div>
            <div class="card-body">
                <div class="chart-empty" style="min-height:220px;">
                    <i class="fas fa-birthday-cake"></i>
                    <p>Age data unavailable.<br><small>Requires <code>deceased_birth_date</code> &amp; <code>deceased_death_date</code> columns.</small></p>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card chart-card">
            <div class="card-header"><i class="fas fa-church me-1 text-secondary"></i>By Religion</div>
            <div class="card-body">
                <div class="chart-empty" style="min-height:220px;">
                    <i class="fas fa-church"></i>
                    <p>Religion data unavailable.<br><small>Requires a <code>religion</code> column in <code>cemetery_records</code>.</small></p>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-map-marker-alt me-1 text-danger"></i>Burials by Block</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body">
                <div class="chart-wrap" style="height:220px;">
                    <?php if (!empty($burialBySection)): ?><canvas id="demoBlockChart"></canvas><?php else: ?>
                    <div class="chart-empty"><i class="fas fa-map"></i><p>No block data.</p></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-layer-group me-1 text-purple"></i>By Grave Type</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body">
                <div class="chart-wrap" style="height:220px;">
                    <?php if (!empty($burialByType)): ?><canvas id="demoTypeChart"></canvas><?php else: ?>
                    <div class="chart-empty"><i class="fas fa-cross"></i><p>No grave type data.</p></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ══════════════════════════════════════════════════════════════
     NOTIFICATION ANALYTICS
══════════════════════════════════════════════════════════════ -->
<?php if ($section === 'notifications'): ?>
<div class="sec-title"><i class="fas fa-bell text-warning"></i>Notification Analytics — <?php echo $filterYear; ?></div>

<div class="row g-3 mb-3">
    <div class="col-6 col-md-3">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-blue);">
            <div class="card-body text-center py-3"><div class="kpi-label">Total Sent</div><div class="kpi-value" style="color:var(--ana-blue);"><?php echo number_format($totalNotifSent); ?></div><div class="kpi-sub"><?php echo $filterYear; ?> reminders</div></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-red);">
            <div class="card-body text-center py-3"><div class="kpi-label">Unread</div><div class="kpi-value text-danger"><?php echo number_format($unreadNotifs); ?></div><div class="kpi-sub">pending response</div></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-green);">
            <div class="card-body text-center py-3"><div class="kpi-label">Read</div><div class="kpi-value text-success"><?php echo number_format($readNotifs); ?></div><div class="kpi-sub">responded</div></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card kpi-card" style="border-top:3px solid var(--ana-purple);">
            <div class="card-body text-center py-3"><div class="kpi-label">Response Rate</div><div class="kpi-value" style="color:var(--ana-purple);"><?php echo $responseRate; ?>%</div><div class="kpi-sub">read / sent</div></div>
        </div>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-8">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-chart-bar me-1 text-primary"></i>Reminders Sent by Month — <?php echo $filterYear; ?></span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body"><div class="chart-wrap" style="height:230px;"><canvas id="notifMonthChart"></canvas></div></div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-circle-half-stroke me-1 text-success"></i>Read vs Unread</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body">
                <div class="chart-wrap" style="height:180px;"><canvas id="notifStatusChart"></canvas></div>
                <div class="text-center mt-2">
                    <span class="fw-bold" style="font-size:1.3rem;"><?php echo $responseRate; ?>%</span>
                    <span class="text-muted" style="font-size:.8rem;"> response rate</span>
                </div>
            </div>
        </div>
    </div>
    <?php if (!empty($notifByType)): ?>
    <div class="col-lg-6">
        <div class="card chart-card">
            <div class="card-header"><i class="fas fa-tags me-1 text-info"></i>Notifications by Type</div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="ana-table">
                        <thead><tr><th>Type</th><th class="text-end">Count</th><th>Share</th></tr></thead>
                        <tbody>
                        <?php $totalN=array_sum(array_column($notifByType,'c'));
                        foreach ($notifByType as $nt):
                            $share=$totalN>0?round(($nt['c']/$totalN)*100):0; ?>
                        <tr>
                            <td><span class="notif-type-pill"><?php echo htmlspecialchars($nt['type']??'General'); ?></span></td>
                            <td class="text-end fw-bold"><?php echo number_format((int)$nt['c']); ?></td>
                            <td>
                                <div class="d-flex align-items-center gap-2">
                                    <div class="ana-progress flex-grow-1"><div class="ana-progress-bar" style="width:<?php echo $share; ?>%;background:var(--ana-blue);"></div></div>
                                    <span style="font-size:.72rem;min-width:32px;"><?php echo $share; ?>%</span>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-chart-pie me-1 text-warning"></i>By Type — Visual</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body"><div class="chart-wrap" style="height:230px;"><canvas id="notifTypeChart"></canvas></div></div>
        </div>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<!-- ══════════════════════════════════════════════════════════════
     TREND ANALYSIS
══════════════════════════════════════════════════════════════ -->
<?php if ($section === 'trends'): ?>
<div class="sec-title"><i class="fas fa-arrow-trend-up text-green"></i>Trend Analysis</div>
<p class="text-muted mb-3" style="font-size:.83rem;">Multi-year trends in burials, revenue, and cemetery utilization.</p>

<div class="row g-3">
    <div class="col-12">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-chart-line me-1 text-primary"></i>Monthly Burial Trend — <?php echo $filterYear; ?></span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body"><div class="chart-wrap" style="height:220px;"><canvas id="trendBurialMonthly"></canvas></div></div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-chart-bar me-1 text-success"></i>Yearly Burial Growth</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body">
                <div class="chart-wrap" style="height:210px;">
                    <?php if (!empty($trendBurials)): ?><canvas id="trendBurialYearly"></canvas><?php else: ?>
                    <div class="chart-empty"><i class="fas fa-chart-bar"></i><p>No multi-year burial data.</p></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-chart-area me-1 text-green"></i>Revenue Growth (Year-over-Year)</span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body">
                <div class="chart-wrap" style="height:210px;">
                    <?php if (!empty($trendRevenue)): ?><canvas id="trendRevenueYearly"></canvas><?php else: ?>
                    <div class="chart-empty"><i class="fas fa-chart-area"></i><p>No multi-year revenue data.</p></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <div class="col-12">
        <div class="card chart-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fas fa-chart-line me-1 text-purple"></i>Monthly Revenue vs Burials — Dual Axis — <?php echo $filterYear; ?></span>
                <span class="live-badge"><span class="live-dot"></span>LIVE</span>
            </div>
            <div class="card-body"><div class="chart-wrap" style="height:230px;"><canvas id="trendDualAxis"></canvas></div></div>
        </div>
    </div>
    <!-- Summary Table -->
    <div class="col-12">
        <div class="card chart-card">
            <div class="card-header"><i class="fas fa-table me-1 text-secondary"></i>Year-over-Year Summary</div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="ana-table">
                        <thead><tr><th>Year</th><th class="text-end">Burials</th><th class="text-end">Revenue</th><th class="text-end">YoY Burial Δ</th><th class="text-end">YoY Revenue Δ</th></tr></thead>
                        <tbody>
                        <?php
                        $burialMap=array_column($trendBurials,'c','yr');
                        $revenueMap=array_column($trendRevenue,'t','yr');
                        $allYears=array_unique(array_merge(array_keys($burialMap),array_keys($revenueMap)));
                        sort($allYears);
                        foreach ($allYears as $idx=>$yr):
                            $b=(int)($burialMap[$yr]??0);
                            $r=floatval($revenueMap[$yr]??0);
                            $prevYr=$allYears[$idx-1]??null;
                            $prevB=$prevYr?(int)($burialMap[$prevYr]??0):null;
                            $prevR=$prevYr?floatval($revenueMap[$prevYr]??0):null;
                            $bDelta=$prevB!==null&&$prevB>0?round((($b-$prevB)/$prevB)*100,1):null;
                            $rDelta=$prevR!==null&&$prevR>0?round((($r-$prevR)/$prevR)*100,1):null;
                        ?>
                        <tr <?php echo $yr==$filterYear?'style="background:#eff6ff;font-weight:700;"':''; ?>>
                            <td><strong><?php echo $yr; ?><?php echo $yr==$filterYear?' <span class="badge bg-primary" style="font-size:.6rem;">Current</span>':''; ?></strong></td>
                            <td class="text-end mono"><?php echo number_format($b); ?></td>
                            <td class="text-end mono text-success">₱<?php echo number_format($r,0); ?></td>
                            <td class="text-end">
                                <?php if ($bDelta!==null): ?>
                                <span class="kpi-trend <?php echo $bDelta>=0?'up':'down'; ?>"><?php echo $bDelta>=0?'+':''; ?><?php echo $bDelta; ?>%</span>
                                <?php else: echo '<span class="text-muted">—</span>'; endif; ?>
                            </td>
                            <td class="text-end">
                                <?php if ($rDelta!==null): ?>
                                <span class="kpi-trend <?php echo $rDelta>=0?'up':'down'; ?>"><?php echo $rDelta>=0?'+':''; ?><?php echo $rDelta; ?>%</span>
                                <?php else: echo '<span class="text-muted">—</span>'; endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ══════════════════════════════════════════════════════════════
     CHART.JS + ALL CHART INITIALIZATION
══════════════════════════════════════════════════════════════ -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
// ── Global palette ────────────────────────────────────────────────────────────
const PAL = {
    blue:    '#1a56db', blueA:    'rgba(26,86,219,.13)',
    green:   '#16a34a', greenA:   'rgba(22,163,74,.13)',
    red:     '#dc2626', redA:     'rgba(220,38,38,.13)',
    yellow:  '#d97706', yellowA:  'rgba(217,119,6,.13)',
    purple:  '#7c3aed', purpleA:  'rgba(124,58,237,.13)',
    teal:    '#0891b2', tealA:    'rgba(8,145,178,.13)',
    pink:    '#db2777', pinkA:    'rgba(219,39,119,.13)',
    indigo:  '#4f46e5', indigoA:  'rgba(79,70,229,.13)',
    multi: ['#1a56db','#16a34a','#d97706','#dc2626','#7c3aed','#0891b2','#db2777','#4f46e5','#65a30d','#d946ef','#f97316','#06b6d4'],
};
const MONTH_LABELS  = <?php echo json_encode($monthLabels); ?>;
const CURRENT_YEAR  = <?php echo $filterYear; ?>;

Chart.defaults.font.family = "'Plus Jakarta Sans', sans-serif";
Chart.defaults.font.size   = 11;
Chart.defaults.color       = '#64748b';

const CHARTS = {};

function makeChart(id, config) {
    if (CHARTS[id]) { CHARTS[id].destroy(); delete CHARTS[id]; }
    const ctx = document.getElementById(id);
    if (!ctx) return null;
    CHARTS[id] = new Chart(ctx, config);
    return CHARTS[id];
}

function lineChart(id, labels, data, label, color, colorA, isMoney=false) {
    return makeChart(id, {
        type: 'line',
        data: { labels, datasets: [{ label, data, borderColor:color, backgroundColor:colorA, fill:true, tension:0.4, pointBackgroundColor:color, pointRadius:4, pointHoverRadius:6 }] },
        options: {
            responsive:true, maintainAspectRatio:false,
            plugins:{ legend:{display:false} },
            scales:{
                y:{ beginAtZero:true, grid:{color:'rgba(0,0,0,.04)'}, ticks:{callback:v=>isMoney?'₱'+(v>=1000?(v/1000).toFixed(0)+'k':v):v} },
                x:{ grid:{display:false} }
            }
        }
    });
}

function barChart(id, labels, datasets, isMoney=false, stacked=false) {
    return makeChart(id, {
        type:'bar',
        data:{labels, datasets},
        options:{
            responsive:true, maintainAspectRatio:false,
            plugins:{legend:{position:'top',labels:{boxWidth:12,padding:10}}},
            scales:{
                x:{stacked, grid:{display:false}},
                y:{stacked, beginAtZero:true, grid:{color:'rgba(0,0,0,.04)'}, ticks:{callback:v=>isMoney?'₱'+(v>=1000?(v/1000).toFixed(0)+'k':v):v}}
            }
        }
    });
}

function donutChart(id, labels, data, colors, cutout='60%') {
    if (data.every(v=>v===0)) {
        const ctx=document.getElementById(id);
        if(ctx){ ctx.style.display='none'; ctx.insertAdjacentHTML('afterend','<div class="chart-empty"><i class="fas fa-circle-notch"></i><p>No data yet.</p></div>'); }
        return null;
    }
    return makeChart(id, {
        type:'doughnut',
        data:{labels, datasets:[{data, backgroundColor:colors, borderWidth:2, borderColor:'#fff'}]},
        options:{responsive:true, maintainAspectRatio:false, cutout, plugins:{legend:{position:'bottom',labels:{font:{size:11},padding:10,boxWidth:12}}}}
    });
}

// ── Render all charts ─────────────────────────────────────────────────────────

// OVERVIEW
lineChart('burialTrendChart',   MONTH_LABELS, <?php echo json_encode($monthlyBurials); ?>, 'Burials',     PAL.blue,  PAL.blueA);
lineChart('revenueTrendChart',  MONTH_LABELS, <?php echo json_encode($monthlyRevenue); ?>, 'Revenue (₱)', PAL.green, PAL.greenA, true);
donutChart('paymentStatusChart',['Confirmed','Partial','Unpaid'],[<?php echo $piePaid; ?>,<?php echo $piePartial; ?>,<?php echo $pieUnpaid; ?>],[PAL.green,PAL.yellow,PAL.red]);
(function(){const tl=<?php echo json_encode($typeLabels); ?>,ta=<?php echo json_encode($typeAmounts); ?>;if(tl.length)barChart('revenueTypeChart',tl,[{label:'Amount (₱)',data:ta,backgroundColor:PAL.multi,borderRadius:6}],true);})();
(function(){const sL=<?php echo json_encode($sectionLabels); ?>,sU=<?php echo json_encode($sectionUsed); ?>,sA=<?php echo json_encode($sectionAvail); ?>;if(sL.length)barChart('occupancyChart',sL,[{label:'Occupied',data:sU,backgroundColor:PAL.red,borderRadius:0},{label:'Available',data:sA,backgroundColor:PAL.green,borderRadius:6}],false,true);})();

// BURIAL
(function(){
    barChart('burialMonthlyChart', MONTH_LABELS, [{label:'Burials',data:<?php echo json_encode($monthlyBurials); ?>,backgroundColor:'rgba(26,86,219,.65)',borderColor:PAL.blue,borderWidth:1,borderRadius:6}]);
    const btL=<?php echo json_encode(array_column($burialByType,'label')); ?>,btC=<?php echo json_encode(array_map(fn($r)=>(int)$r['c'],$burialByType)); ?>;
    if(btL.length)donutChart('burialTypeChart',btL,btC,PAL.multi);
    const byYrs=<?php echo json_encode(array_column($burialYearly,'yr')); ?>,byCnt=<?php echo json_encode(array_map(fn($r)=>(int)$r['c'],$burialYearly)); ?>;
    if(byYrs.length)lineChart('burialYearlyChart',byYrs,byCnt,'Burials',PAL.purple,PAL.purpleA);
    const blkL=<?php echo json_encode(array_column($burialBySection,'blk')); ?>,blkC=<?php echo json_encode(array_map(fn($r)=>(int)$r['c'],$burialBySection)); ?>;
    if(blkL.length)barChart('burialBlockChart',blkL,[{label:'Burials',data:blkC,backgroundColor:PAL.multi,borderRadius:6}]);
    // Records vs Burials
    makeChart('burialVsRecordsChart',{
        type:'bar',
        data:{labels:MONTH_LABELS,datasets:[
            {label:'New Records',data:<?php echo json_encode($monthlyRecords); ?>,backgroundColor:PAL.indigo,borderRadius:6,yAxisID:'y'},
            {label:'Burials',data:<?php echo json_encode($monthlyBurials); ?>,type:'line',borderColor:PAL.red,backgroundColor:PAL.redA,fill:true,tension:0.4,pointRadius:4,yAxisID:'y'}
        ]},
        options:{responsive:true,maintainAspectRatio:false,plugins:{legend:{position:'top',labels:{boxWidth:12}}},scales:{x:{grid:{display:false}},y:{beginAtZero:true,grid:{color:'rgba(0,0,0,.04)'}}}}
    });
})();

// REVENUE
(function(){
    lineChart('revMonthlyChart',MONTH_LABELS,<?php echo json_encode($monthlyRevenue); ?>,'Revenue (₱)',PAL.green,PAL.greenA,true);
    donutChart('revQuarterlyChart',['Q1 Jan–Mar','Q2 Apr–Jun','Q3 Jul–Sep','Q4 Oct–Dec'],<?php echo json_encode($quarterlyRevenue); ?>,[PAL.blue,PAL.green,PAL.yellow,PAL.purple]);
    const yoyYrs=<?php echo json_encode(array_column($revenueGrowth,'yr')); ?>,yoyAmt=<?php echo json_encode(array_map(fn($r)=>floatval($r['t']),$revenueGrowth)); ?>;
    if(yoyYrs.length)barChart('revYoyChart',yoyYrs,[{label:'Revenue (₱)',data:yoyAmt,backgroundColor:PAL.multi,borderRadius:8}],true);
    const tl=<?php echo json_encode($typeLabels); ?>,ta=<?php echo json_encode($typeAmounts); ?>;
    if(tl.length)barChart('revTypeChart',tl,[{label:'Amount (₱)',data:ta,backgroundColor:PAL.multi,borderRadius:6}],true);
})();

// PAYMENT
(function(){
    donutChart('pmtStatusChart',['Confirmed','Partial','Unpaid'],[<?php echo $piePaid; ?>,<?php echo $piePartial; ?>,<?php echo $pieUnpaid; ?>],[PAL.green,PAL.yellow,PAL.red]);
    barChart('pmtDowChart',['Sun','Mon','Tue','Wed','Thu','Fri','Sat'],[{label:'Payments',data:<?php echo json_encode(array_values($paymentByDay)); ?>,backgroundColor:PAL.multi,borderRadius:6}]);
    const ptD=<?php echo json_encode(array_column($paymentTrend,'d')); ?>,ptT=<?php echo json_encode(array_map(fn($r)=>floatval($r['t']),$paymentTrend)); ?>;
    if(ptD.length)lineChart('pmtDailyChart',ptD.map(d=>{const dt=new Date(d);return(dt.getMonth()+1)+'/'+dt.getDate();}),ptT,'Revenue (₱)',PAL.teal,PAL.tealA,true);
})();

// DUE & OVERDUE
(function(){
    barChart('overdueMonthChart',MONTH_LABELS,[{label:'Overdue Records',data:<?php echo json_encode(array_values($overdueByMonth)); ?>,backgroundColor:PAL.redA,borderColor:PAL.red,borderWidth:1.5,borderRadius:6}]);
    // Due vs Overdue vs Confirmed stacked comparison
    makeChart('dueVsOverdueChart',{
        type:'bar',
        data:{labels:MONTH_LABELS,datasets:[
            {label:'Overdue',data:<?php echo json_encode(array_values($overdueByMonth)); ?>,backgroundColor:PAL.red,borderRadius:6},
            {label:'Confirmed',data:<?php echo json_encode($monthlyBurials); ?>,backgroundColor:PAL.green,borderRadius:6},
        ]},
        options:{responsive:true,maintainAspectRatio:false,plugins:{legend:{position:'top',labels:{boxWidth:12}}},scales:{x:{grid:{display:false}},y:{beginAtZero:true,grid:{color:'rgba(0,0,0,.04)'}}}}
    });
})();

// SPACE
(function(){
    const sL=<?php echo json_encode($sectionLabels); ?>,sU=<?php echo json_encode($sectionUsed); ?>,sA=<?php echo json_encode($sectionAvail); ?>;
    if(sL.length){
        barChart('spaceBarChart',sL,[{label:'Occupied',data:sU,backgroundColor:PAL.red,borderRadius:0},{label:'Available',data:sA,backgroundColor:PAL.green,borderRadius:6}],false,true);
        donutChart('spaceDonutChart',['Occupied','Available'],[<?php echo $usedSlots; ?>,<?php echo $availableSlots; ?>],[PAL.red,PAL.green]);
    }
})();

// STAFF
(function(){
    const sN=<?php echo json_encode(array_map(fn($s)=>$s['name']??$s['email'],$staffPerf)); ?>,sR=<?php echo json_encode(array_map(fn($s)=>(int)$s['records_added'],$staffPerf)); ?>,sRev=<?php echo json_encode(array_map(fn($s)=>floatval($s['total_collected']),$staffPerf)); ?>;
    if(!document.getElementById('staffChart')||!sN.length)return;
    makeChart('staffChart',{
        type:'bar',
        data:{labels:sN,datasets:[
            {label:'Records Added',data:sR,backgroundColor:PAL.blue,borderRadius:4,yAxisID:'y1'},
            {label:'Revenue Collected',data:sRev,backgroundColor:PAL.green,borderRadius:4,yAxisID:'y2',type:'line',borderColor:PAL.green,fill:false,tension:0.3,pointRadius:5},
        ]},
        options:{responsive:true,maintainAspectRatio:false,plugins:{legend:{position:'top',labels:{boxWidth:12}}},scales:{x:{grid:{display:false}},y1:{beginAtZero:true,position:'left',ticks:{precision:0},grid:{color:'rgba(0,0,0,.04)'},title:{display:true,text:'Records'}},y2:{beginAtZero:true,position:'right',grid:{drawOnChartArea:false},ticks:{callback:v=>'₱'+(v>=1000?(v/1000).toFixed(0)+'k':v)},title:{display:true,text:'Revenue'}}}}
    });
})();

// DEMOGRAPHIC
(function(){
    const gL=<?php echo json_encode(array_column($byGender,'g')); ?>,gC=<?php echo json_encode(array_map(fn($r)=>(int)$r['c'],$byGender)); ?>;
    if(gL.length)donutChart('genderChart',gL,gC,[PAL.blue,PAL.pink,PAL.teal,'#9ca3af']);
    const blkL=<?php echo json_encode(array_column($burialBySection,'blk')); ?>,blkC=<?php echo json_encode(array_map(fn($r)=>(int)$r['c'],$burialBySection)); ?>;
    if(blkL.length)barChart('demoBlockChart',blkL,[{label:'Burials',data:blkC,backgroundColor:PAL.multi,borderRadius:6}]);
    const btL=<?php echo json_encode(array_column($burialByType,'label')); ?>,btC=<?php echo json_encode(array_map(fn($r)=>(int)$r['c'],$burialByType)); ?>;
    if(btL.length)donutChart('demoTypeChart',btL,btC,PAL.multi);
})();

// NOTIFICATIONS
(function(){
    barChart('notifMonthChart',MONTH_LABELS,[{label:'Reminders Sent',data:<?php echo json_encode(array_values($notifByMonth)); ?>,backgroundColor:'rgba(26,86,219,.65)',borderColor:PAL.blue,borderWidth:1,borderRadius:6}]);
    donutChart('notifStatusChart',['Read','Unread'],[<?php echo $readNotifs; ?>,<?php echo $unreadNotifs; ?>],[PAL.green,PAL.red]);
    const ntL=<?php echo json_encode(array_column($notifByType,'type')); ?>,ntC=<?php echo json_encode(array_map(fn($r)=>(int)$r['c'],$notifByType)); ?>;
    if(ntL.length)donutChart('notifTypeChart',ntL,ntC,PAL.multi);
})();

// TRENDS
(function(){
    lineChart('trendBurialMonthly',MONTH_LABELS,<?php echo json_encode($monthlyBurials); ?>,'Burials',PAL.blue,PAL.blueA);
    const tbYrs=<?php echo json_encode(array_column($trendBurials,'yr')); ?>,tbC=<?php echo json_encode(array_map(fn($r)=>(int)$r['c'],$trendBurials)); ?>;
    if(tbYrs.length)barChart('trendBurialYearly',tbYrs,[{label:'Total Burials',data:tbC,backgroundColor:PAL.multi,borderRadius:8}]);
    const trYrs=<?php echo json_encode(array_column($trendRevenue,'yr')); ?>,trA=<?php echo json_encode(array_map(fn($r)=>floatval($r['t']),$trendRevenue)); ?>;
    if(trYrs.length)lineChart('trendRevenueYearly',trYrs,trA,'Revenue (₱)',PAL.green,PAL.greenA,true);
    // Dual-axis
    makeChart('trendDualAxis',{
        type:'bar',
        data:{labels:MONTH_LABELS,datasets:[
            {label:'Revenue (₱)',data:<?php echo json_encode($monthlyRevenue); ?>,backgroundColor:PAL.greenA,borderColor:PAL.green,borderWidth:1.5,borderRadius:6,yAxisID:'yRev'},
            {label:'Burials',data:<?php echo json_encode($monthlyBurials); ?>,type:'line',borderColor:PAL.blue,backgroundColor:'transparent',tension:0.4,pointRadius:5,pointBackgroundColor:PAL.blue,yAxisID:'yBur'},
        ]},
        options:{
            responsive:true,maintainAspectRatio:false,
            plugins:{legend:{position:'top',labels:{boxWidth:12}}},
            scales:{
                x:{grid:{display:false}},
                yRev:{beginAtZero:true,position:'left',ticks:{callback:v=>'₱'+(v>=1000?(v/1000).toFixed(0)+'k':v)},grid:{color:'rgba(0,0,0,.04)'},title:{display:true,text:'Revenue'}},
                yBur:{beginAtZero:true,position:'right',grid:{drawOnChartArea:false},title:{display:true,text:'Burials'}},
            }
        }
    });
})();

// ── AJAX Live Refresh ─────────────────────────────────────────────────────────
function nowStr() { return new Date().toLocaleTimeString('en-PH',{hour:'2-digit',minute:'2-digit',second:'2-digit'}); }
function setEl(id,v){ const e=document.getElementById(id); if(e) e.textContent=v; }

function refreshAllCharts() {
    const btn=document.getElementById('refreshBtn');
    if(btn){btn.disabled=true;btn.innerHTML='<i class="fas fa-sync-alt fa-spin me-1"></i>Refreshing…';}
    fetch('?ajax=chart_data&year='+CURRENT_YEAR+'&section=<?php echo $section; ?>')
        .then(r=>r.json())
        .then(d=>{
            setEl('kpiTotalBurials',Number(d.total_burials||0).toLocaleString());
            setEl('kpiUnpaid',Number(d.unpaid_clients||0).toLocaleString());
            setEl('kpiSlots',Number(d.available_slots||0).toLocaleString());
            const excl=d.total_excluded||0;
            setEl('kpiTotalExcluded','₱'+(excl>=1000000?(excl/1000000).toFixed(1)+'M':(excl>=1000?(excl/1000).toFixed(1)+'k':Math.round(excl).toLocaleString())));
            function upd(chartId, newData, datasetIdx=0, labelsData=null) {
                if(!CHARTS[chartId]) return;
                if(labelsData) CHARTS[chartId].data.labels = labelsData;
                CHARTS[chartId].data.datasets[datasetIdx].data = newData;
                CHARTS[chartId].update('active');
            }
            upd('burialTrendChart',d.monthly_burials);
            if(d.monthly_burials){const tot=(d.monthly_burials||[]).reduce((a,b)=>a+b,0);setEl('burialTrendTotal',tot+' burials');}
            upd('revenueTrendChart',d.monthly_revenue);
            if(d.monthly_revenue){const tot=(d.monthly_revenue||[]).reduce((a,b)=>a+b,0);setEl('revenueTrendTotal','₱'+tot.toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2}));}
            ['paymentStatusChart','pmtStatusChart'].forEach(id=>{if(CHARTS[id]){CHARTS[id].data.datasets[0].data=[d.pie_paid||0,d.pie_partial||0,d.pie_unpaid||0];CHARTS[id].update('active');}});
            if(d.type_labels&&d.type_labels.length){upd('revenueTypeChart',d.type_amounts,0,d.type_labels);upd('revTypeChart',d.type_amounts,0,d.type_labels);}
            if(d.section_labels&&d.section_labels.length){
                ['occupancyChart','spaceBarChart'].forEach(id=>{if(CHARTS[id]){CHARTS[id].data.labels=d.section_labels;CHARTS[id].data.datasets[0].data=d.section_used;CHARTS[id].data.datasets[1].data=d.section_avail;CHARTS[id].update('active');}});
                if(CHARTS['spaceDonutChart']){CHARTS['spaceDonutChart'].data.datasets[0].data=[d.used_slots||0,d.available_slots||0];CHARTS['spaceDonutChart'].update('active');}
            }
            upd('burialMonthlyChart',d.monthly_burials);
            if(d.burial_type_labels)upd('burialTypeChart',d.burial_type_counts,0,d.burial_type_labels);
            if(d.burial_block_labels){upd('burialBlockChart',d.burial_block_counts,0,d.burial_block_labels);upd('demoBlockChart',d.burial_block_counts,0,d.burial_block_labels);}
            upd('revMonthlyChart',d.monthly_revenue);
            if(CHARTS['revQuarterlyChart']){CHARTS['revQuarterlyChart'].data.datasets[0].data=d.quarterly_revenue;CHARTS['revQuarterlyChart'].update('active');}
            if(d.yoy_labels)upd('revYoyChart',d.yoy_amounts,0,d.yoy_labels);
            if(d.payment_by_day)upd('pmtDowChart',d.payment_by_day);
            if(d.payment_trend_dates&&d.payment_trend_dates.length)upd('pmtDailyChart',d.payment_trend_totals,0,d.payment_trend_dates);
            if(d.staff_names&&d.staff_names.length&&CHARTS['staffChart']){
                CHARTS['staffChart'].data.labels=d.staff_names;
                CHARTS['staffChart'].data.datasets[0].data=d.staff_records;
                CHARTS['staffChart'].data.datasets[1].data=d.staff_revenue;
                CHARTS['staffChart'].update('active');
            }
            if(d.gender_labels&&d.gender_labels.length)upd('genderChart',d.gender_counts,0,d.gender_labels);
            upd('trendBurialMonthly',d.monthly_burials);
            if(d.burial_yearly_labels)upd('trendBurialYearly',d.burial_yearly_counts,0,d.burial_yearly_labels);
            if(d.yoy_labels)upd('trendRevenueYearly',d.yoy_amounts,0,d.yoy_labels);
            setEl('globalLastUpdated','Updated: '+nowStr());
            if(btn){btn.disabled=false;btn.innerHTML='<i class="fas fa-sync-alt me-1"></i>Refresh';}
        })
        .catch(err=>{
            console.error('Chart refresh error:',err);
            if(btn){btn.disabled=false;btn.innerHTML='<i class="fas fa-sync-alt me-1"></i>Refresh';}
        });
}

setInterval(refreshAllCharts, 60000);
document.getElementById('globalLastUpdated')&&(document.getElementById('globalLastUpdated').textContent='Loaded: '+nowStr());
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>