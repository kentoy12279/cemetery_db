<?php
/**
 * Admin Dashboard
 * Cemetery Records and Payment Management System
 * PHP 8.0+ compatible.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Admin Dashboard';

/** @var object $db PDO-wrapper instance from database.php */
global $db;




// ── Handle AJAX requests ───────────────────────────────────────────────────
if (isset($_GET['ajax'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    $ajaxAction = $_GET['ajax'];

    if ($ajaxAction === 'mark_read' && isset($_GET['id'])) {
        $notifId = (int)$_GET['id'];
        $db->query("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE id = :id AND user_id = :uid");
        $db->bind(':id',  $notifId);
        $db->bind(':uid', getCurrentUserId());
        $db->execute();
        echo json_encode(['success' => true]);
        exit;
    }
    if ($ajaxAction === 'mark_all_read') {
        $db->query("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE user_id = :uid AND is_read = 0");
        $db->bind(':uid', getCurrentUserId());
        $db->execute();
        echo json_encode(['success' => true]);
        exit;
    }
    if ($ajaxAction === 'notif_count') {
        echo json_encode(['count' => getUnreadNotificationCount()]);
        exit;
    }

    // AJAX: Global search
    if ($ajaxAction === 'search' && isset($_GET['q'])) {
        $q = trim($_GET['q']);
        $results = [];
        if (strlen($q) >= 2) {
            $like = '%' . $q . '%';
            $db->query("
                SELECT id, record_code, deceased_name, lot, block
                FROM cemetery_records
                WHERE deceased_name LIKE :q OR record_code LIKE :q2 OR lot LIKE :q3
                LIMIT 8
            ");
            $db->bind(':q',  $like);
            $db->bind(':q2', $like);
            $db->bind(':q3', $like);
            $rows = $db->resultSet() ?: [];
            foreach ($rows as $r) {
                $results[] = [
                    'type'  => 'record',
                    'label' => htmlspecialchars($r['deceased_name']),
                    'sub'   => htmlspecialchars($r['record_code'] . ' · Lot ' . $r['lot'] . ', Block ' . $r['block']),
                    'url'   => 'records.php?id=' . (int)$r['id'],
                ];
            }
            $db->query("
                SELECT p.id, p.or_number, p.amount, cr.deceased_name, cr.record_code
                FROM payments p
                JOIN cemetery_records cr ON p.record_id = cr.id
                WHERE p.or_number LIKE :q
                LIMIT 4
            ");
            $db->bind(':q', $like);
            $prows = $db->resultSet() ?: [];
            foreach ($prows as $r) {
                $results[] = [
                    'type'  => 'payment',
                    'label' => 'OR# ' . htmlspecialchars($r['or_number']),
                    'sub'   => htmlspecialchars($r['deceased_name']) . ' · ₱' . number_format((float)$r['amount'], 2),
                    'url'   => 'payments_history.php?or=' . urlencode($r['or_number']),
                ];
            }
        }
        echo json_encode(['results' => $results]);
        exit;
    }

    // ── AJAX: Live Chart Data ─────────────────────────────────────────────
    if ($ajaxAction === 'live_chart_data') {
        $currentYear = (int)date('Y');

        // Monthly Payments
        $db->query("
            SELECT MONTH(date_paid) AS m, COALESCE(SUM(amount), 0) AS total
            FROM payments
            WHERE YEAR(date_paid) = :year
              AND status NOT IN ('pending','rejected','cancelled','failed')
              AND particulars NOT IN ('New Niche','New Floor','New Layer')
            GROUP BY MONTH(date_paid)
        ");
        $db->bind(':year', $currentYear);
        $mpData = array_fill(0, 12, 0);
        foreach ($db->resultSet() ?: [] as $row) {
            $mpData[(int)$row['m'] - 1] = floatval($row['total']);
        }

        // Monthly Records
        $db->query("
            SELECT MONTH(created_at) AS m, COUNT(*) AS cnt
            FROM cemetery_records
            WHERE YEAR(created_at) = :year
            GROUP BY MONTH(created_at)
        ");
        $db->bind(':year', $currentYear);
        $mrData = array_fill(0, 12, 0);
        foreach ($db->resultSet() ?: [] as $row) {
            $mrData[(int)$row['m'] - 1] = (int)$row['cnt'];
        }

        // ── FIXED: Payment Status Counts using same logic as payments_history.php ──
        $db->query("
            SELECT
                cr.id,
                COALESCE(cr.total_due, 0) AS niche_due,
                COALESCE(cr.maintenance_due, 0) AS maint_due,
                COALESCE(cr.exhume_due, 0) AS exhume_due,
                COALESCE(ps.niche_paid, 0) AS niche_paid,
                COALESCE(ps.maint_paid, 0) AS maint_paid,
                COALESCE(ps.exhume_paid, 0) AS exhume_paid,
                cr.burial_date,
                cr.status AS record_status,
                MAX(p2.date_paid) AS last_payment
            FROM cemetery_records cr
            LEFT JOIN (
                SELECT record_id,
                    COALESCE(SUM(CASE WHEN particulars='New Niche' THEN amount ELSE 0 END),0) AS niche_paid,
                    COALESCE(SUM(CASE WHEN particulars='Maintenance Fee' THEN amount ELSE 0 END),0) AS maint_paid,
                    COALESCE(SUM(CASE WHEN particulars='Exhume' THEN amount ELSE 0 END),0) AS exhume_paid
                FROM payments WHERE status='confirmed' GROUP BY record_id
            ) ps ON ps.record_id = cr.id
            LEFT JOIN payments p2 ON cr.id = p2.record_id AND p2.status='confirmed'
            GROUP BY cr.id, cr.total_due, cr.maintenance_due, cr.exhume_due,
                     ps.niche_paid, ps.maint_paid, ps.exhume_paid, cr.burial_date, cr.status
        ");
        $allRows = $db->resultSet() ?: [];

        $paidCount    = 0;
        $partialCount = 0;
        $unpaidCount  = 0;
        $pulloutCount = 0;
        $overdueCount = 0;
        $todayObj = new DateTime();
        $today        = new DateTime();

      foreach ($allRows as $row) {

    $nicheBal  = max(0, floatval($row['niche_due']) - floatval($row['niche_paid']));
    $maintBal  = max(0, floatval($row['maint_due']) - floatval($row['maint_paid']));
    $exhumeBal = max(0, floatval($row['exhume_due']) - floatval($row['exhume_paid']));

    $totalBal = $nicheBal + $maintBal + $exhumeBal;

    $totalPaid =
        floatval($row['niche_paid']) +
        floatval($row['maint_paid']) +
        floatval($row['exhume_paid']);

    $isPullout = false;

    $recordStatus = strtoupper(trim($row['record_status'] ?? ''));

    // Match payments_history.php EXACTLY
    $db->query("
        SELECT MAX(date_paid) AS last_niche_date
        FROM payments
        WHERE record_id=:rid
        AND particulars='New Niche'
        AND status='confirmed'
    ");

    $db->bind(':rid',$row['id']);
    $nicheData=$db->single();

    $lastNicheDate=$nicheData['last_niche_date'] ?? null;

    $hasNichePayment=!empty($lastNicheDate);

    if($recordStatus!=='PAID'){

        // Has New Niche payment
        if($hasNichePayment){

            $yearsElapsed=
            (time()-strtotime($lastNicheDate))
            /(365.25*86400);

            if($yearsElapsed>=3){
                $isPullout=true;
                $pulloutCount++;
            }

        }
        
// No New Niche payment


        // No New Niche payment
        elseif(!empty($row['burial_date'])){

            $yearsElapsed=
            (time()-strtotime($row['burial_date']))
            /(365.25*86400);

            if($yearsElapsed>=5){
                $isPullout=true;
                $pulloutCount++;
            }
        }
    }

    // Payment status count
    if($totalBal<=0 && $totalPaid>0){

        $paidCount++;

    } elseif($totalPaid>0 && $totalBal>0){

        $partialCount++;

    } else {

        $unpaidCount++;
    }

    // Overdue
    if(
        !$isPullout &&
        $maintBal>0 &&
        !empty($row['burial_date'])
    ){

        $dueDate=new DateTime(
            date(
                'Y-m-d',
                strtotime($row['burial_date'].' +1 year')
            )
        );

        if($today>$dueDate){
            $overdueCount++;
        }
    }
}

        $totalCount = count($allRows);
// Safe defaults (will be overwritten by actual queries below)
$exhumeDue         = 0;
$exhUnpaidCount    = 0;
$exhumeNoticeCount = 0;
        // Collections by Type
        $db->query("
            SELECT
                CASE
                    WHEN particulars LIKE '%Exhume%' OR particulars = 'Exhume' THEN 'Exhume'
                    WHEN particulars LIKE '%Maintenance%' THEN 'Maintenance Fee'
                    WHEN particulars LIKE '%Penalty%' THEN 'Penalty Fee (25%)'
                    WHEN particulars = 'New Niche' THEN 'New Niche'
                    ELSE particulars
                END AS type_label,
                COALESCE(SUM(amount), 0) AS total
            FROM payments
            WHERE status NOT IN ('pending','rejected','cancelled','failed')
              AND (
                  particulars IN ('New Niche','Maintenance Fee','Penalty Fee (25%)')
                  OR particulars LIKE '%Exhume%'
                  OR particulars = 'Exhume'
              )
            GROUP BY type_label
            ORDER BY total DESC
        ");
        $typeLabels  = [];
        $typeAmounts = [];
        foreach ($db->resultSet() ?: [] as $row) {
            $typeLabels[]  = $row['type_label'];
            $typeAmounts[] = floatval($row['total']);
        }

        // Daily collections last 14 days
        $db->query("
            SELECT DATE(date_paid) AS d, COALESCE(SUM(amount),0) AS total
            FROM payments
            WHERE date_paid >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)
              AND status NOT IN ('pending','rejected','cancelled','failed')
              AND particulars NOT IN ('New Niche','New Floor','New Layer')
            GROUP BY DATE(date_paid)
            ORDER BY d ASC
        ");
        $dailyRaw   = $db->resultSet() ?: [];
        $dailyMap   = [];
        foreach ($dailyRaw as $row) { $dailyMap[$row['d']] = floatval($row['total']); }
        $dailyLabels = [];
        $dailyData   = [];
        for ($i = 13; $i >= 0; $i--) {
            $dt = date('Y-m-d', strtotime("-{$i} days"));
            $dailyLabels[] = date('M j', strtotime($dt));
            $dailyData[]   = $dailyMap[$dt] ?? 0;
        }

        // Weekly records last 8 weeks
        $db->query("
            SELECT YEARWEEK(created_at,1) AS yw, COUNT(*) AS cnt
            FROM cemetery_records
            WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 8 WEEK)
            GROUP BY yw ORDER BY yw ASC
        ");
        $weeklyRaw    = $db->resultSet() ?: [];
        $weeklyLabels = [];
        $weeklyData   = [];
        foreach ($weeklyRaw as $row) {
            $weeklyLabels[] = 'Wk ' . substr($row['yw'], 4);
            $weeklyData[]   = (int)$row['cnt'];
        }

        // Pending count
        $db->query("SELECT COUNT(*) AS total FROM payments WHERE status = 'pending'");
        $pendingCount = (int)($db->single()['total'] ?? 0);

        // Exhume due count
     $db->query("
    SELECT COUNT(*) AS cnt
    FROM (
        SELECT 
            cr.id,
            COALESCE(cr.exhume_due,0) AS exhume_due,
            COALESCE(SUM(
                CASE 
                    WHEN p.status NOT IN ('pending','rejected','cancelled','failed')
                     AND (p.particulars LIKE '%Exhume%')
                    THEN p.amount
                    ELSE 0
                END
            ),0) AS exhume_paid
        FROM cemetery_records cr
        LEFT JOIN payments p
            ON cr.id = p.record_id
        WHERE cr.exhume_due > 0
        GROUP BY cr.id, cr.exhume_due
        HAVING exhume_paid < exhume_due
    ) x
");
$exhumeNoticeCount = (int)($db->single()['cnt'] ?? 0);

     $db->query("
    SELECT COUNT(*) AS cnt FROM (
        SELECT cr.id,
            COALESCE(cr.exhume_due, 0) AS exhume_due,
            COALESCE(SUM(
                CASE WHEN p.status IN ('confirmed','paid','approved','verified')
                      AND (p.particulars LIKE '%Exhume%' OR p.particulars = 'Exhume')
                THEN p.amount ELSE 0 END
            ), 0) AS exhume_paid
        FROM cemetery_records cr
        LEFT JOIN payments p ON cr.id = p.record_id
        WHERE cr.exhume_due > 0
           OR (cr.burial_date IS NOT NULL AND cr.burial_date <= DATE_SUB(CURDATE(), INTERVAL 5 YEAR))
        GROUP BY cr.id, cr.exhume_due
        HAVING NOT (exhume_due > 0 AND exhume_paid >= exhume_due)
    ) x
");
$exhNoticeCount = (int)($db->single()['cnt'] ?? 0);

        // Total collected
        $db->query("
            SELECT COALESCE(SUM(amount), 0) AS collected
            FROM payments
            WHERE status IN ('confirmed', 'paid')
              AND particulars NOT IN ('New Niche', 'New Floor', 'New Layer')
        ");
        $totalColl = floatval($db->single()['collected'] ?? 0);

        // ── Pull-out records detail for chart (last 6 months trend) ──
        $db->query("
            SELECT MONTH(cr.created_at) AS m, COUNT(*) AS cnt
            FROM cemetery_records cr
            WHERE YEAR(cr.created_at) = :year
            GROUP BY MONTH(cr.created_at)
        ");
        $db->bind(':year', $currentYear);

        // Pull-out by block (for chart) — matches page-load logic exactly
        $db->query("
SELECT block, COUNT(*) AS cnt
FROM (

    SELECT
        cr.id,
        cr.block,
        cr.burial_date,
        cr.status,

        MAX(
            CASE
            WHEN p.particulars='New Niche'
            AND p.status='confirmed'
            THEN p.date_paid
            END
        ) AS last_niche_date

    FROM cemetery_records cr
    LEFT JOIN payments p
    ON cr.id=p.record_id

    GROUP BY cr.id

)x

WHERE UPPER(status)!='PAID'

AND(

(
last_niche_date IS NOT NULL
AND TIMESTAMPDIFF(
YEAR,
last_niche_date,
CURDATE()
)>=3
)

OR

(
last_niche_date IS NULL
AND burial_date IS NOT NULL
AND TIMESTAMPDIFF(
YEAR,
burial_date,
CURDATE()
)>=5
)

)

GROUP BY block
ORDER BY cnt DESC
LIMIT 8
");
        $pulloutByBlock = $db->resultSet() ?: [];
        $pulloutBlockLabels = [];
        $pulloutBlockData   = [];
        foreach ($pulloutByBlock as $row) {
            $pulloutBlockLabels[] = 'Block ' . ($row['block'] ?: 'N/A');
            $pulloutBlockData[]   = (int)$row['cnt'];
        }

        // Overdue trend (monthly overdue maintenance payments last 6 months)
        $db->query("
            SELECT MONTH(cr.burial_date) AS m,
                   COUNT(*) AS cnt,
                   COALESCE(SUM(cr.maintenance_due), 0) AS total_due
            FROM cemetery_records cr
            LEFT JOIN (
                SELECT record_id, SUM(amount) AS paid
                FROM payments WHERE particulars='Maintenance Fee' AND status='confirmed'
                GROUP BY record_id
            ) mp ON cr.id = mp.record_id
            WHERE cr.maintenance_due > 0
              AND COALESCE(mp.paid, 0) < cr.maintenance_due
              AND cr.burial_date IS NOT NULL
              AND DATE_ADD(cr.burial_date, INTERVAL 1 YEAR) < CURDATE()
            GROUP BY MONTH(cr.burial_date)
            ORDER BY m
        ");
        $overdueByMonth = $db->resultSet() ?: [];
        $overdueMonthLabels = [];
        $overdueMonthData   = [];
        foreach ($overdueByMonth as $row) {
            $monthNames = ['','Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
            $overdueMonthLabels[] = $monthNames[(int)$row['m']] ?? ('M'.$row['m']);
            $overdueMonthData[]   = (int)$row['cnt'];
        }

        // Exhume fee unpaid count
$db->query("
    SELECT COUNT(*) AS cnt FROM (
        SELECT cr.id,
            COALESCE(cr.exhume_due, 0) AS exhume_due,
            COALESCE(SUM(
                CASE WHEN p.status NOT IN ('pending','rejected','cancelled','failed')
                      AND (p.particulars LIKE '%Exhume%')
                THEN p.amount ELSE 0 END
            ), 0) AS exhume_paid
        FROM cemetery_records cr
        LEFT JOIN payments p ON cr.id = p.record_id
        WHERE cr.exhume_due > 0
        GROUP BY cr.id, cr.exhume_due
        HAVING exhume_paid < exhume_due
    ) x
");
$exhUnpaidCount = (int)($db->single()['cnt'] ?? 0);

        echo json_encode([
            'monthly_payments'    => $mpData,
            'monthly_records'     => $mrData,
            'paid_count'          => $paidCount,
            'partial_count'       => $partialCount,
            'unpaid_count'        => $unpaidCount,
            'pullout_count'       => $pulloutCount,
            'overdue_count'       => $overdueCount,
            'total_clients'       => $totalCount,
            'type_labels'         => $typeLabels,
            'type_amounts'        => $typeAmounts,
            'daily_labels'        => $dailyLabels,
            'daily_data'          => $dailyData,
            'weekly_labels'       => $weeklyLabels,
            'weekly_data'         => $weeklyData,
            'pending_count'       => $pendingCount,
           'exhume_notice_count' => $exhNoticeCount,
            'exhume_unpaid_count' => $exhUnpaidCount,
            'total_collected'     => $totalColl,
            'pullout_block_labels'=> $pulloutBlockLabels,
            'pullout_block_data'  => $pulloutBlockData,
            'overdue_month_labels'=> $overdueMonthLabels,
            'overdue_month_data'  => $overdueMonthData,
        ]);
        exit;
    }

    // ── AJAX: Payment Monitoring Notifications ────────────────────────────
    if ($ajaxAction === 'payment_monitor') {
        $alerts = [];
        $today  = new DateTime();

        // DUE within 7 days
        $db->query("
            SELECT cr.id, cr.deceased_name, cr.record_code, cr.due_date,
                   cr.total_due, cr.maintenance_due, cr.exhume_due,
                   COALESCE(ps.total_paid,0) AS total_paid
            FROM cemetery_records cr
            LEFT JOIN (
                SELECT record_id, SUM(amount) AS total_paid
                FROM payments
                WHERE status NOT IN ('pending','rejected','cancelled','failed')
                GROUP BY record_id
            ) ps ON cr.id = ps.record_id
            WHERE cr.due_date IS NOT NULL
              AND cr.due_date > CURDATE()
              AND cr.due_date <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)
              AND COALESCE(ps.total_paid,0) < (
                    COALESCE(cr.total_due,0)
                  + COALESCE(cr.maintenance_due,0)
                  + COALESCE(cr.exhume_due,0)
              )
            ORDER BY cr.due_date ASC
            LIMIT 20
        ");
        foreach ($db->resultSet() ?: [] as $r) {
            $dueDate   = new DateTime($r['due_date']);
            $daysLeft  = (int)$today->diff($dueDate)->days;
            $totalDue  = floatval($r['total_due']) + floatval($r['maintenance_due']) + floatval($r['exhume_due']);
            $balance   = $totalDue - floatval($r['total_paid']);
            $alerts[]  = [
                'type'     => 'due',
                'severity' => 'warning',
                'record'   => htmlspecialchars($r['record_code']),
                'name'     => htmlspecialchars($r['deceased_name']),
                'due_date' => date('M j, Y', strtotime($r['due_date'])),
                'days'     => $daysLeft,
                'balance'  => $balance,
                'message'  => "⚠️ Reminder: Payment for {$r['deceased_name']} is due on " . date('M j, Y', strtotime($r['due_date'])) . ". Please settle before the deadline to avoid penalties.",
            ];
        }

        // OVERDUE
        $db->query("
            SELECT cr.id, cr.deceased_name, cr.record_code, cr.due_date,
                   cr.total_due, cr.maintenance_due, cr.exhume_due,
                   COALESCE(ps.total_paid,0) AS total_paid
            FROM cemetery_records cr
            LEFT JOIN (
                SELECT record_id, SUM(amount) AS total_paid
                FROM payments
                WHERE status NOT IN ('pending','rejected','cancelled','failed')
                GROUP BY record_id
            ) ps ON cr.id = ps.record_id
            WHERE cr.due_date IS NOT NULL
              AND cr.due_date < CURDATE()
              AND COALESCE(ps.total_paid,0) < (
                    COALESCE(cr.total_due,0)
                  + COALESCE(cr.maintenance_due,0)
                  + COALESCE(cr.exhume_due,0)
              )
            ORDER BY cr.due_date ASC
            LIMIT 20
        ");
        foreach ($db->resultSet() ?: [] as $r) {
            $totalDue = floatval($r['total_due']) + floatval($r['maintenance_due']) + floatval($r['exhume_due']);
            $balance  = $totalDue - floatval($r['total_paid']);
            $penalty  = $balance * 0.25;
            $total    = $balance + $penalty;
            $alerts[] = [
                'type'     => 'overdue',
                'severity' => 'danger',
                'record'   => htmlspecialchars($r['record_code']),
                'name'     => htmlspecialchars($r['deceased_name']),
                'due_date' => date('M j, Y', strtotime($r['due_date'])),
                'balance'  => $balance,
                'penalty'  => $penalty,
                'total'    => $total,
                'message'  => "❌ Overdue Notice: Payment for {$r['deceased_name']} is overdue since " . date('M j, Y', strtotime($r['due_date'])) . ".",
            ];
        }

        // PULL-OUT: No payment for 5+ years (same logic as all_records.php)
        $db->query("
            SELECT cr.id, cr.deceased_name, cr.record_code,
                   cr.burial_date,
                   MAX(p.date_paid) AS last_payment
            FROM cemetery_records cr
            LEFT JOIN payments p
                ON cr.id = p.record_id
               AND p.status NOT IN ('pending','rejected','cancelled','failed')
            GROUP BY cr.id, cr.deceased_name, cr.record_code, cr.burial_date
            HAVING (
                last_payment IS NULL AND cr.burial_date <= DATE_SUB(CURDATE(), INTERVAL 5 YEAR)
            ) OR (
                last_payment IS NOT NULL AND last_payment <= DATE_SUB(CURDATE(), INTERVAL 5 YEAR)
            )
            LIMIT 20
        ");
        foreach ($db->resultSet() ?: [] as $r) {
            $alerts[] = [
                'type'         => 'pullout',
                'severity'     => 'critical',
                'record'       => htmlspecialchars($r['record_code']),
                'name'         => htmlspecialchars($r['deceased_name']),
                'last_payment' => $r['last_payment'] ? date('M j, Y', strtotime($r['last_payment'])) : 'Never',
                'message'      => "⚫ Critical Alert: Record for {$r['deceased_name']} has been unpaid for over 5 years. Status set to PULL-OUT. Immediate action required.",
            ];
        }

        echo json_encode([
            'alerts'     => $alerts,
            'due_count'  => count(array_filter($alerts, fn($a) => $a['type'] === 'due')),
            'od_count'   => count(array_filter($alerts, fn($a) => $a['type'] === 'overdue')),
            'po_count'   => count(array_filter($alerts, fn($a) => $a['type'] === 'pullout')),
            'total'      => count($alerts),
            'timestamp'  => date('M j, Y g:i A'),
        ]);
        exit;
    }

    // ═══════════════════════════════════════════════════════════════════════
    // ── NOTIFICATION BELL AJAX HANDLERS ────────────────────────────────────
    // These mirror the header.php PHP block so that dashboard.php handles
    // nb_* actions without passing through to header.php (which runs too late).
    // ═══════════════════════════════════════════════════════════════════════

    $uid   = getCurrentUserId();
    $isAdm = isAdmin();

    // ── nb_mark_read ─────────────────────────────────────────────────────
    if ($ajaxAction === 'nb_mark_read' && isset($_GET['id'])) {
        $nid = (int)$_GET['id'];
        if ($nid > 0) {
            try {
                $db->query("UPDATE notifications SET is_read=1, read_at=NOW() WHERE id=:id AND user_id=:uid");
                $db->bind(':id', $nid);
                $db->bind(':uid', $uid);
                $db->execute();
            } catch (\Exception $e) {}
        }
        echo json_encode(['success' => true]);
        exit;
    }

    // ── nb_mark_all_read ─────────────────────────────────────────────────
    if ($ajaxAction === 'nb_mark_all_read') {
        try {
            $db->query("UPDATE notifications SET is_read=1, read_at=NOW() WHERE user_id=:uid AND is_read=0");
            $db->bind(':uid', $uid);
            $db->execute();
        } catch (\Exception $e) {}
        echo json_encode(['success' => true]);
        exit;
    }

    // ── nb_count — fast badge count ──────────────────────────────────────
    if ($ajaxAction === 'nb_count') {
        $count = 0;

        // pending payments
        try {
            $db->query("SELECT COUNT(*) AS c FROM payments WHERE status='pending'");
            $count += (int)($db->single()['c'] ?? 0);
        } catch (\Exception $e) {}

        // pending staff approvals
        try {
            $db->query("SELECT COUNT(*) AS c FROM users WHERE role='staff' AND (status='pending' OR status='inactive')");
            $count += (int)($db->single()['c'] ?? 0);
        } catch (\Exception $e) {}

        // pull-out records
        try {
            $db->query("
                SELECT COUNT(*) AS c FROM cemetery_records cr
                LEFT JOIN (
                    SELECT record_id, MAX(date_paid) AS lp
                    FROM payments WHERE status='confirmed' GROUP BY record_id
                ) lp ON cr.id=lp.record_id
                WHERE (
                    (lp.lp IS NULL AND cr.burial_date IS NOT NULL AND cr.burial_date <= DATE_SUB(CURDATE(), INTERVAL 5 YEAR))
                    OR (lp.lp IS NOT NULL AND lp.lp <= DATE_SUB(CURDATE(), INTERVAL 5 YEAR))
                )
                AND (COALESCE(cr.total_due,0)+COALESCE(cr.maintenance_due,0)+COALESCE(cr.exhume_due,0)) > 0
            ");
            $count += (int)($db->single()['c'] ?? 0);
        } catch (\Exception $e) {}

        // overdue maintenance
        try {
            $db->query("
                SELECT COUNT(*) AS c FROM cemetery_records cr
                LEFT JOIN (
                    SELECT record_id, SUM(amount) AS pd
                    FROM payments WHERE particulars='Maintenance Fee' AND status='confirmed' GROUP BY record_id
                ) mp ON cr.id=mp.record_id
                WHERE cr.maintenance_due > 0
                  AND COALESCE(mp.pd,0) < cr.maintenance_due
                  AND cr.burial_date IS NOT NULL
                  AND DATE_ADD(cr.burial_date, INTERVAL 1 YEAR) < CURDATE()
            ");
            $count += (int)($db->single()['c'] ?? 0);
        } catch (\Exception $e) {}

        // DB notifications unread
        try {
            $db->query("SELECT COUNT(*) AS c FROM notifications WHERE user_id=:uid AND is_read=0");
            $db->bind(':uid', $uid);
            $count += (int)($db->single()['c'] ?? 0);
        } catch (\Exception $e) {}

        // new records in last 24h
        try {
            $db->query("SELECT COUNT(*) AS c FROM cemetery_records WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)");
            $count += (int)($db->single()['c'] ?? 0);
        } catch (\Exception $e) {}

        echo json_encode(['count' => $count]);
        exit;
    }

    // ── nb_get — full notification list ──────────────────────────────────
    if ($ajaxAction === 'nb_get') {

        // Helper: human time-ago
        $timeAgo = function(?string $dt): string {
            if (!$dt) return '—';
            try {
                $diff = (new DateTime())->diff(new DateTime($dt));
                if ($diff->days === 0) {
                    if ($diff->h === 0) return $diff->i <= 1 ? 'Just now' : $diff->i . ' min ago';
                    return $diff->h . ' hr' . ($diff->h > 1 ? 's' : '') . ' ago';
                }
                if ($diff->days === 1) return 'Yesterday';
                if ($diff->days < 7)  return $diff->days . ' days ago';
                if ($diff->days < 30) return ceil($diff->days / 7) . ' wks ago';
                return date('M j, Y', strtotime($dt));
            } catch (\Exception $e) { return '—'; }
        };

        $items = [];

        // 1. PENDING PAYMENTS
        if ($isAdm) {
            try {
                $db->query("
                    SELECT p.id, p.amount, p.or_number, p.created_at, p.particulars,
                           cr.deceased_name, cr.record_code
                    FROM payments p
                    JOIN cemetery_records cr ON p.record_id=cr.id
                    WHERE p.status='pending'
                    ORDER BY p.created_at DESC LIMIT 15
                ");
                foreach ($db->resultSet() ?: [] as $r) {
                    $items[] = [
                        'id'       => 'pay_' . $r['id'],
                        'type'     => 'pending_payment',
                        'priority' => 1,
                        'title'    => 'Payment Awaiting Verification',
                        'message'  => htmlspecialchars($r['deceased_name']) . ' — ₱' . number_format(floatval($r['amount']), 2) . ' (' . htmlspecialchars($r['particulars'] ?? '') . ')',
                        'code'     => $r['record_code'],
                        'time_ago' => $timeAgo($r['created_at']),
                        'raw_time' => $r['created_at'],
                        'is_read'  => false,
                        'url'      => 'verify_payments.php',
                        'icon'     => 'bi-hourglass-split',
                        'color'    => 'nb-ic-amber',
                        'badge'    => 'Verify',
                        'tab'      => 'payment',
                    ];
                }
            } catch (\Exception $e) {}
        }

        // 2. PULL-OUT RECORDS
        if ($isAdm) {
            try {
                $db->query("
                    SELECT cr.id, cr.deceased_name, cr.record_code, cr.burial_date,
                           MAX(p.date_paid) AS last_paid,
                           COALESCE(cr.total_due,0)+COALESCE(cr.maintenance_due,0)+COALESCE(cr.exhume_due,0) AS total_due,
                           COALESCE(SUM(CASE WHEN p.status='confirmed' THEN p.amount ELSE 0 END),0) AS total_paid_s
                    FROM cemetery_records cr
                    LEFT JOIN payments p ON cr.id=p.record_id
                    GROUP BY cr.id, cr.deceased_name, cr.record_code, cr.burial_date,
                             cr.total_due, cr.maintenance_due, cr.exhume_due
                    HAVING (
                        (MAX(p.date_paid) IS NULL AND cr.burial_date IS NOT NULL AND cr.burial_date <= DATE_SUB(CURDATE(),INTERVAL 5 YEAR))
                        OR (MAX(p.date_paid) IS NOT NULL AND MAX(p.date_paid) <= DATE_SUB(CURDATE(),INTERVAL 5 YEAR))
                    )
                    AND (COALESCE(cr.total_due,0)+COALESCE(cr.maintenance_due,0)+COALESCE(cr.exhume_due,0)) > 0
                    ORDER BY cr.burial_date ASC LIMIT 10
                ");
                foreach ($db->resultSet() ?: [] as $r) {
                    $bal    = max(0, floatval($r['total_due']) - floatval($r['total_paid_s']));
                    $anchor = $r['last_paid'] ?? $r['burial_date'] ?? null;
                    $yrs    = $anchor ? (int)(new DateTime())->diff(new DateTime($anchor))->y : '5+';
                    $items[] = [
                        'id'       => 'po_' . $r['id'],
                        'type'     => 'pullout',
                        'priority' => 2,
                        'title'    => '⚫ Pull-Out Alert',
                        'message'  => htmlspecialchars($r['deceased_name']) . ' — Unpaid ' . $yrs . ' yrs · Bal ₱' . number_format($bal, 2),
                        'code'     => $r['record_code'],
                        'time_ago' => $anchor ? $timeAgo($anchor) : 'Long overdue',
                        'raw_time' => $anchor ?? date('Y-m-d'),
                        'is_read'  => false,
                        'url'      => 'payments_history.php?status=FOR_PULLOUT',
                        'icon'     => 'bi-x-octagon-fill',
                        'color'    => 'nb-ic-dark',
                        'badge'    => 'Pull-Out',
                        'tab'      => 'urgent',
                    ];
                }
            } catch (\Exception $e) {}
        }

        // 3. OVERDUE MAINTENANCE
        if ($isAdm) {
            try {
                $db->query("
                    SELECT cr.id, cr.deceased_name, cr.record_code, cr.burial_date, cr.maintenance_due,
                           COALESCE(SUM(CASE WHEN p.status='confirmed' AND p.particulars='Maintenance Fee' THEN p.amount ELSE 0 END),0) AS maint_paid
                    FROM cemetery_records cr
                    LEFT JOIN payments p ON cr.id=p.record_id
                    WHERE cr.maintenance_due > 0 AND cr.burial_date IS NOT NULL
                      AND DATE_ADD(cr.burial_date, INTERVAL 1 YEAR) < CURDATE()
                    GROUP BY cr.id, cr.deceased_name, cr.record_code, cr.burial_date, cr.maintenance_due
                    HAVING COALESCE(SUM(CASE WHEN p.status='confirmed' AND p.particulars='Maintenance Fee' THEN p.amount ELSE 0 END),0) < cr.maintenance_due
                    ORDER BY cr.burial_date ASC LIMIT 10
                ");
                foreach ($db->resultSet() ?: [] as $r) {
                    $dueDate = date('M j, Y', strtotime($r['burial_date'] . ' +1 year'));
                    $bal     = max(0, floatval($r['maintenance_due']) - floatval($r['maint_paid']));
                    $penalty = round($bal * 0.25, 2);
                    $items[] = [
                        'id'       => 'ov_' . $r['id'],
                        'type'     => 'overdue',
                        'priority' => 3,
                        'title'    => '🔴 Maintenance Overdue',
                        'message'  => htmlspecialchars($r['deceased_name']) . ' — ₱' . number_format($bal, 2) . ' + ₱' . number_format($penalty, 2) . ' penalty',
                        'code'     => $r['record_code'],
                        'time_ago' => 'Due was ' . $dueDate,
                        'raw_time' => date('Y-m-d', strtotime($r['burial_date'] . ' +1 year')),
                        'is_read'  => false,
                        'url'      => 'payments_history.php?status=Overdue',
                        'icon'     => 'bi-exclamation-triangle-fill',
                        'color'    => 'nb-ic-red',
                        'badge'    => 'Overdue',
                        'tab'      => 'urgent',
                    ];
                }
            } catch (\Exception $e) {}
        }

        // 4. DUE WITHIN 7 DAYS
        if ($isAdm) {
            try {
                $db->query("
                    SELECT cr.id, cr.deceased_name, cr.record_code, cr.burial_date, cr.maintenance_due,
                           COALESCE(SUM(CASE WHEN p.status='confirmed' AND p.particulars='Maintenance Fee' THEN p.amount ELSE 0 END),0) AS maint_paid
                    FROM cemetery_records cr
                    LEFT JOIN payments p ON cr.id=p.record_id
                    WHERE cr.maintenance_due > 0 AND cr.burial_date IS NOT NULL
                      AND DATE_ADD(cr.burial_date, INTERVAL 1 YEAR) >= CURDATE()
                      AND DATE_ADD(cr.burial_date, INTERVAL 1 YEAR) <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)
                    GROUP BY cr.id, cr.deceased_name, cr.record_code, cr.burial_date, cr.maintenance_due
                    HAVING COALESCE(SUM(CASE WHEN p.status='confirmed' AND p.particulars='Maintenance Fee' THEN p.amount ELSE 0 END),0) < cr.maintenance_due
                    ORDER BY cr.burial_date ASC LIMIT 10
                ");
                foreach ($db->resultSet() ?: [] as $r) {
                    $dueDate  = date('Y-m-d', strtotime($r['burial_date'] . ' +1 year'));
                    $daysLeft = (int)(new DateTime())->diff(new DateTime($dueDate))->days;
                    $bal      = max(0, floatval($r['maintenance_due']) - floatval($r['maint_paid']));
                    $items[] = [
                        'id'       => 'ds_' . $r['id'],
                        'type'     => 'due_soon',
                        'priority' => 4,
                        'title'    => '🟡 Payment Due Soon',
                        'message'  => htmlspecialchars($r['deceased_name']) . ' — ₱' . number_format($bal, 2) . ' due in ' . $daysLeft . ' day' . ($daysLeft !== 1 ? 's' : ''),
                        'code'     => $r['record_code'],
                        'time_ago' => 'In ' . $daysLeft . ' day' . ($daysLeft !== 1 ? 's' : ''),
                        'raw_time' => $dueDate,
                        'is_read'  => false,
                        'url'      => 'payments_history.php?status=Due',
                        'icon'     => 'bi-calendar-event',
                        'color'    => 'nb-ic-amber',
                        'badge'    => 'Due Soon',
                        'tab'      => 'payment',
                    ];
                }
            } catch (\Exception $e) {}
        }

        // 5. EXHUME NOTICES
        if ($isAdm) {
            try {
                $db->query("
                    SELECT cr.id, cr.deceased_name, cr.record_code, cr.burial_date, cr.exhume_due,
                           COALESCE(SUM(CASE WHEN p.status IN ('confirmed','paid','approved','verified')
                                            AND (p.particulars LIKE '%Exhume%')
                                       THEN p.amount ELSE 0 END), 0) AS exhume_paid
                    FROM cemetery_records cr
                    LEFT JOIN payments p ON cr.id=p.record_id
                    WHERE cr.exhume_due > 0
                       OR (cr.burial_date IS NOT NULL AND cr.burial_date <= DATE_SUB(CURDATE(), INTERVAL 5 YEAR))
                    GROUP BY cr.id, cr.deceased_name, cr.record_code, cr.burial_date, cr.exhume_due
                    HAVING NOT (cr.exhume_due > 0 AND exhume_paid >= cr.exhume_due)
                    ORDER BY cr.burial_date ASC LIMIT 8
                ");
                foreach ($db->resultSet() ?: [] as $r) {
                    $bal = max(0, floatval($r['exhume_due']) - floatval($r['exhume_paid'] ?? 0));
                    $items[] = [
                        'id'       => 'ex_' . $r['id'],
                        'type'     => 'exhume',
                        'priority' => 5,
                        'title'    => '⚰ Exhume Notice',
                        'message'  => htmlspecialchars($r['deceased_name']) . ($bal > 0 ? ' — Fee ₱' . number_format($bal, 2) . ' unpaid' : ' — Lease expired'),
                        'code'     => $r['record_code'],
                        'time_ago' => !empty($r['burial_date']) ? 'Buried: ' . date('M j, Y', strtotime($r['burial_date'])) : '—',
                        'raw_time' => $r['burial_date'] ?? date('Y-m-d'),
                        'is_read'  => false,
                        'url'      => 'payments_history.php?status=Exhum',
                        'icon'     => 'bi-exclamation-octagon-fill',
                        'color'    => 'nb-ic-rose',
                        'badge'    => 'Exhume',
                        'tab'      => 'urgent',
                    ];
                }
            } catch (\Exception $e) {}
        }

        // 6. PENDING STAFF APPROVALS
        if ($isAdm) {
            try {
                $db->query("SELECT id,name,email,created_at FROM users WHERE role='staff' AND (status='pending' OR status='inactive') ORDER BY created_at DESC LIMIT 5");
                foreach ($db->resultSet() ?: [] as $r) {
                    $items[] = [
                        'id'       => 'staff_' . $r['id'],
                        'type'     => 'staff_approval',
                        'priority' => 6,
                        'title'    => '👤 Staff Approval Needed',
                        'message'  => htmlspecialchars($r['name'] ?? $r['email']) . ' is awaiting approval',
                        'code'     => null,
                        'time_ago' => $timeAgo($r['created_at']),
                        'raw_time' => $r['created_at'],
                        'is_read'  => false,
                        'url'      => 'staff_approval.php',
                        'icon'     => 'bi-person-check-fill',
                        'color'    => 'nb-ic-blue',
                        'badge'    => 'Approve',
                        'tab'      => 'system',
                    ];
                }
            } catch (\Exception $e) {}
        }

        // 7. DELINQUENT RECORDS
        if ($isAdm) {
            try {
                $db->query("SELECT id,deceased_name,record_code,updated_at FROM cemetery_records WHERE status='Delinquent' AND is_locked=0 ORDER BY updated_at DESC LIMIT 5");
                foreach ($db->resultSet() ?: [] as $r) {
                    $items[] = [
                        'id'       => 'del_' . $r['id'],
                        'type'     => 'delinquent',
                        'priority' => 7,
                        'title'    => 'Delinquent Record',
                        'message'  => htmlspecialchars($r['deceased_name']) . ' — Marked delinquent',
                        'code'     => $r['record_code'],
                        'time_ago' => $timeAgo($r['updated_at'] ?? date('Y-m-d')),
                        'raw_time' => $r['updated_at'] ?? date('Y-m-d'),
                        'is_read'  => false,
                        'url'      => 'records.php',
                        'icon'     => 'bi-flag-fill',
                        'color'    => 'nb-ic-red',
                        'badge'    => 'Delinquent',
                        'tab'      => 'urgent',
                    ];
                }
            } catch (\Exception $e) {}
        }

        // 8. NEW RECORDS — last 24 hrs
        try {
            $db->query("SELECT id,deceased_name,record_code,created_at FROM cemetery_records WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) ORDER BY created_at DESC LIMIT 5");
            foreach ($db->resultSet() ?: [] as $r) {
                $items[] = [
                    'id'       => 'new_' . $r['id'],
                    'type'     => 'new_record',
                    'priority' => 8,
                    'title'    => 'New Record Added',
                    'message'  => htmlspecialchars($r['deceased_name']) . ' — Record created',
                    'code'     => $r['record_code'],
                    'time_ago' => $timeAgo($r['created_at']),
                    'raw_time' => $r['created_at'],
                    'is_read'  => false,
                    'url'      => 'records.php',
                    'icon'     => 'bi-folder-plus',
                    'color'    => 'nb-ic-green',
                    'badge'    => 'New',
                    'tab'      => 'system',
                ];
            }
        } catch (\Exception $e) {}

        // 9. NEWLY CONFIRMED PAYMENTS — last 24 hrs
        try {
            $db->query("
                SELECT p.id, p.amount, p.or_number, p.created_at, p.particulars,
                       cr.deceased_name, cr.record_code
                FROM payments p
                JOIN cemetery_records cr ON p.record_id=cr.id
                WHERE p.status IN ('confirmed','paid')
                  AND p.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
                ORDER BY p.created_at DESC LIMIT 5
            ");
            foreach ($db->resultSet() ?: [] as $r) {
                $items[] = [
                    'id'       => 'cpay_' . $r['id'],
                    'type'     => 'new_record',
                    'priority' => 9,
                    'title'    => '✅ Payment Confirmed',
                    'message'  => htmlspecialchars($r['deceased_name']) . ' — ₱' . number_format(floatval($r['amount']), 2) . ' ' . htmlspecialchars($r['particulars'] ?? ''),
                    'code'     => $r['record_code'],
                    'time_ago' => $timeAgo($r['created_at']),
                    'raw_time' => $r['created_at'],
                    'is_read'  => false,
                    'url'      => 'payments_history.php',
                    'icon'     => 'bi-check-circle-fill',
                    'color'    => 'nb-ic-green',
                    'badge'    => 'Confirmed',
                    'tab'      => 'payment',
                ];
            }
        } catch (\Exception $e) {}

        // 10. DB NOTIFICATIONS TABLE
        try {
            $db->query("SELECT id,title,message,type,is_read,created_at FROM notifications WHERE user_id=:uid ORDER BY is_read ASC, created_at DESC LIMIT 10");
            $db->bind(':uid', $uid);
            $iconMap = [
                'payment'  => ['bi-cash-coin',            'nb-ic-amber'],
                'success'  => ['bi-check-circle-fill',    'nb-ic-green'],
                'warning'  => ['bi-exclamation-triangle', 'nb-ic-amber'],
                'danger'   => ['bi-x-circle-fill',        'nb-ic-red'],
                'info'     => ['bi-info-circle-fill',      'nb-ic-blue'],
                'pullout'  => ['bi-x-octagon-fill',        'nb-ic-dark'],
                'staff'    => ['bi-person-check-fill',     'nb-ic-blue'],
                'reminder' => ['bi-bell-fill',             'nb-ic-purple'],
            ];
            foreach ($db->resultSet() ?: [] as $r) {
                $t = $r['type'] ?? 'info';
                [$ico, $col] = $iconMap[$t] ?? ['bi-bell', 'nb-ic-gray'];
                $items[] = [
                    'id'       => (int)$r['id'],
                    'type'     => $t,
                    'priority' => 10,
                    'title'    => htmlspecialchars($r['title'] ?? 'Notification'),
                    'message'  => htmlspecialchars($r['message'] ?? ''),
                    'code'     => null,
                    'time_ago' => $timeAgo($r['created_at']),
                    'raw_time' => $r['created_at'],
                    'is_read'  => (bool)(int)$r['is_read'],
                    'url'      => '#',
                    'icon'     => $ico,
                    'color'    => $col,
                    'badge'    => ucfirst($t),
                    'tab'      => 'system',
                ];
            }
        } catch (\Exception $e) {}

        // Sort: unread first → priority → newest raw_time
        usort($items, function($a, $b) {
            if ($a['is_read'] !== $b['is_read']) return $a['is_read'] ? 1 : -1;
            if ($a['priority'] !== $b['priority']) return $a['priority'] - $b['priority'];
            return strcmp($b['raw_time'] ?? '', $a['raw_time'] ?? '');
        });

        $items  = array_slice($items, 0, 35);
        $unread = count(array_filter($items, fn($n) => !$n['is_read']));

        echo json_encode([
            'notifications' => $items,
            'count'         => $unread,
            'total'         => count($items),
            'timestamp'     => date('M j, g:i A'),
        ]);
        exit;
    }
    // ═══════════════════════════════════════════════════════════════════════
    // ── END NOTIFICATION BELL AJAX HANDLERS ────────────────────────────────
    // ═══════════════════════════════════════════════════════════════════════

    echo json_encode(['error' => 'unknown action']);
    exit;
}

// ── Current Admin ──────────────────────────────────────────────────────────
$currentUserId = getCurrentUserId();
$currentUser   = getUserById($currentUserId);
$adminName     = $currentUser['name'] ?? ($currentUser['email'] ?? 'Admin');
$adminEmail    = $currentUser['email'] ?? '';
$adminRole     = $currentUser['role'] ?? 'admin';

$adminInitials = strtoupper(mb_substr($adminName, 0, 1));
if (strpos($adminName, ' ') !== false) {
    $adminInitials .= strtoupper(mb_substr(substr($adminName, strpos($adminName, ' ') + 1), 0, 1));
}

// ── Notifications ──────────────────────────────────────────────────────────
$unreadCount   = getUnreadNotificationCount($currentUserId);
$notifications = getUnreadNotifications($currentUserId, 8);

// ── Stats Queries ──────────────────────────────────────────────────────────
$db->query("SELECT COUNT(*) AS total FROM cemetery_records");
$totalRecords = (int)($db->single()['total'] ?? 0);

$db->query("SELECT COUNT(*) AS total FROM users WHERE role = 'staff'");
$totalStaff = (int)($db->single()['total'] ?? 0);

$db->query("
    SELECT COALESCE(SUM(amount), 0) AS collected
    FROM payments
    WHERE status IN ('confirmed', 'paid')
      AND particulars NOT IN ('New Niche', 'New Floor', 'New Layer')
");
$totalCollected = floatval($db->single()['collected'] ?? 0);

$db->query("SELECT COUNT(*) AS total FROM payments WHERE status = 'pending'");
$pendingPayments = (int)($db->single()['total'] ?? 0);

// ── FIXED: Payment status breakdown using same logic as payments_history.php ──
$db->query("
    SELECT
        cr.id,
        COALESCE(cr.total_due, 0) AS niche_due,
        COALESCE(cr.maintenance_due, 0) AS maint_due,
        COALESCE(cr.exhume_due, 0) AS exhume_due,
        COALESCE(ps.niche_paid, 0) AS niche_paid,
        COALESCE(ps.maint_paid, 0) AS maint_paid,
        COALESCE(ps.exhume_paid, 0) AS exhume_paid,
        cr.burial_date,
        cr.status AS record_status,
        MAX(p2.date_paid) AS last_payment
    FROM cemetery_records cr
    LEFT JOIN (
        SELECT record_id,
            COALESCE(SUM(CASE WHEN particulars='New Niche' THEN amount ELSE 0 END),0) AS niche_paid,
            COALESCE(SUM(CASE WHEN particulars='Maintenance Fee' THEN amount ELSE 0 END),0) AS maint_paid,
            COALESCE(SUM(CASE WHEN particulars='Exhume' THEN amount ELSE 0 END),0) AS exhume_paid
        FROM payments WHERE status='confirmed' GROUP BY record_id
    ) ps ON ps.record_id = cr.id
    LEFT JOIN payments p2 ON cr.id = p2.record_id AND p2.status='confirmed'
    GROUP BY cr.id, cr.total_due, cr.maintenance_due, cr.exhume_due,
             ps.niche_paid, ps.maint_paid, ps.exhume_paid, cr.burial_date, cr.status
");
$allRecordRows = $db->resultSet() ?: [];

$paidCount    = 0;
$partialCount = 0;
$unpaidCount  = 0;
$pulloutCount = 0;
$overdueCount = 0;
$todayObj     = new DateTime();

foreach ($allRecordRows as $row) {
    $nicheBal  = max(0, floatval($row['niche_due'])  - floatval($row['niche_paid']));
    $maintBal  = max(0, floatval($row['maint_due'])  - floatval($row['maint_paid']));
    $exhumeBal = max(0, floatval($row['exhume_due']) - floatval($row['exhume_paid']));
    $totalBal  = $nicheBal + $maintBal + $exhumeBal;
    $totalPaid = floatval($row['niche_paid']) + floatval($row['maint_paid']) + floatval($row['exhume_paid']);

    // Pull-Out detection: authoritative LGU policy
    // - If a confirmed 'New Niche' exists: pull-out after 3 years since that payment
    // - If no 'New Niche' exists: pull-out after 5 years since burial
    $isPullout = false;
    $recordStatus = strtoupper(trim($row['record_status'] ?? ''));

    // fetch last confirmed New Niche date for this record
    $db->query("SELECT MAX(date_paid) AS last_niche_date FROM payments WHERE record_id=:rid AND particulars='New Niche' AND status='confirmed'");
    $db->bind(':rid', $row['id']);
    $nicheData = $db->single();
    $lastNicheDate = $nicheData['last_niche_date'] ?? null;
    $hasNichePayment = !empty($lastNicheDate);

    if ($recordStatus !== 'PAID') {
        if ($hasNichePayment) {
            $yearsElapsed = (time() - strtotime($lastNicheDate)) / (365.25 * 86400);
            if ($yearsElapsed >= 3) {
                $isPullout = true;
                $pulloutCount++;
            }
        } elseif (!empty($row['burial_date'])) {
            $yearsElapsed = (time() - strtotime($row['burial_date'])) / (365.25 * 86400);
            if ($yearsElapsed >= 5) {
                $isPullout = true;
                $pulloutCount++;
            }
        }
    }

    if (!$isPullout) {
        // Overdue: maintenance balance + past annual due date
        if ($maintBal > 0 && !empty($row['burial_date'])) {
            $dueDate = new DateTime(date('Y-m-d', strtotime($row['burial_date'] . ' +1 year')));
            if ($todayObj > $dueDate) {
                $overdueCount++;
            }
        }
    } else {
        // PULL-OUT RECORD COUNTS — also count toward payment status
        if ($totalBal > 0 && $totalPaid <= 0) {
            $unpaidCount++;   // unpaid pull-out = unpaid
        } elseif ($totalPaid > 0 && $totalBal > 0) {
            $partialCount++;  // partial pull-out = partial
        }
        // Note: pull-out with zero balance would be paid — leave $paidCount untouched
    }
}
$totalClients = count($allRecordRows);

// Exhume Due Count
// ── FIXED: Exhume Due Count — only unsettled exhumes
// Exhume fee unpaid count (has fee set but not fully paid)
$db->query("
    SELECT COUNT(*) AS cnt FROM (
        SELECT cr.id,
            COALESCE(cr.exhume_due, 0) AS exhume_due,
            COALESCE(SUM(
                CASE WHEN p.status NOT IN ('pending','rejected','cancelled','failed')
                      AND (p.particulars LIKE '%Exhume%')
                THEN p.amount ELSE 0 END
            ), 0) AS exhume_paid
        FROM cemetery_records cr
        LEFT JOIN payments p ON cr.id = p.record_id
        WHERE cr.exhume_due > 0
        GROUP BY cr.id, cr.exhume_due
        HAVING exhume_paid < exhume_due
    ) x
");
$exhumeUnpaidCount = (int)($db->single()['cnt'] ?? 0);
$exhumeDue = $exhumeUnpaidCount; // alias for use in HTML stat card

// Exhume Notice Count: qualifies but NOT yet settled
// Matches payments_history.php logic exactly



$db->query("
    SELECT COUNT(*) AS cnt FROM (
        SELECT cr.id,
            COALESCE(cr.exhume_due, 0) AS exhume_due,
            COALESCE(SUM(
                CASE WHEN p.status IN ('confirmed','paid','approved','verified')
                      AND (p.particulars LIKE '%Exhume%' OR p.particulars = 'Exhume')
                THEN p.amount ELSE 0 END
            ), 0) AS exhume_paid
        FROM cemetery_records cr
        LEFT JOIN payments p ON cr.id = p.record_id
        WHERE cr.exhume_due > 0
           OR (cr.burial_date IS NOT NULL AND cr.burial_date <= DATE_SUB(CURDATE(), INTERVAL 5 YEAR))
        GROUP BY cr.id, cr.exhume_due
        HAVING NOT (exhume_due > 0 AND exhume_paid >= exhume_due)
    ) x
");
$exhumeNoticeCount = (int)($db->single()['cnt'] ?? 0);

// Pending staff approvals
$db->query("SELECT COUNT(*) AS total FROM users WHERE role = 'staff' AND status = 'pending'");
$pendingStaff = (int)($db->single()['total'] ?? 0);

// Total excluded
$db->query("
    SELECT COALESCE(SUM(amount), 0) AS excluded
    FROM payments
    WHERE status NOT IN ('pending','rejected','cancelled','failed')
      AND particulars IN ('New Niche', 'New Floor', 'New Layer')
");
$totalExcluded = floatval($db->single()['excluded'] ?? 0);

$stats = [
    'pending_payments' => $pendingPayments,
    'pending_staff'    => $pendingStaff,
];

// Live dashboard stats
$dashStats = getDashboardStats();
$chartMonthlyLabels  = json_encode(array_column($dashStats['monthly'], 'label'));
$chartMonthlyAmounts = json_encode(array_column($dashStats['monthly'], 'total'));
$chartTypeLabels     = json_encode(array_column($dashStats['byType'],  'particulars'));
$chartTypeAmounts    = json_encode(array_column($dashStats['byType'],  'total'));
$chartStatusLabels   = json_encode(array_column($dashStats['statuses'],'status'));
$chartStatusCounts   = json_encode(array_column($dashStats['statuses'],'cnt'));

// ── Chart Data ─────────────────────────────────────────────────────────────
$currentYear        = (int)date('Y');
$monthLabels        = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
$monthlyPaymentData = array_fill(0, 12, 0);

$db->query("
    SELECT MONTH(date_paid) AS m, COALESCE(SUM(amount), 0) AS total
    FROM payments
    WHERE YEAR(date_paid) = :year
      AND status NOT IN ('pending','rejected','cancelled','failed')
      AND particulars NOT IN ('New Niche','New Floor','New Layer')
    GROUP BY MONTH(date_paid)
");
$db->bind(':year', $currentYear);
foreach ($db->resultSet() ?: [] as $row) {
    $monthlyPaymentData[(int)$row['m'] - 1] = floatval($row['total']);
}

$monthlyRecordData = array_fill(0, 12, 0);
$db->query("
    SELECT MONTH(created_at) AS m, COUNT(*) AS cnt
    FROM cemetery_records
    WHERE YEAR(created_at) = :year
    GROUP BY MONTH(created_at)
");
$db->bind(':year', $currentYear);
foreach ($db->resultSet() ?: [] as $row) {
    $monthlyRecordData[(int)$row['m'] - 1] = (int)$row['cnt'];
}

// Collections by Type
$db->query("
    SELECT
        CASE
            WHEN particulars LIKE '%Exhume%' OR particulars = 'Exhume' THEN 'Exhume'
            WHEN particulars LIKE '%Maintenance%' THEN 'Maintenance Fee'
            WHEN particulars LIKE '%Penalty%' THEN 'Penalty Fee (25%)'
            WHEN particulars = 'New Niche' THEN 'New Niche'
            ELSE particulars
        END AS type_label,
        COALESCE(SUM(amount), 0) AS total
    FROM payments
    WHERE status NOT IN ('pending','rejected','cancelled','failed')
      AND (
          particulars IN ('New Niche','Maintenance Fee','Penalty Fee (25%)')
          OR particulars LIKE '%Exhume%'
          OR particulars = 'Exhume'
      )
    GROUP BY type_label
    ORDER BY total DESC
");
$typeLabels  = [];
$typeAmounts = [];
foreach ($db->resultSet() ?: [] as $row) {
    $typeLabels[]  = $row['type_label'];
    $typeAmounts[] = floatval($row['total']);
}

// Daily collections last 14 days
$db->query("
    SELECT DATE(date_paid) AS d, COALESCE(SUM(amount),0) AS total
    FROM payments
    WHERE date_paid >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)
      AND status NOT IN ('pending','rejected','cancelled','failed')
      AND particulars NOT IN ('New Niche','New Floor','New Layer')
    GROUP BY DATE(date_paid)
    ORDER BY d ASC
");
$dailyRaw    = $db->resultSet() ?: [];
$dailyMap    = [];
foreach ($dailyRaw as $row) { $dailyMap[$row['d']] = floatval($row['total']); }
$dailyLabels = [];
$dailyData   = [];
for ($i = 13; $i >= 0; $i--) {
    $dt = date('Y-m-d', strtotime("-{$i} days"));
    $dailyLabels[] = date('M j', strtotime($dt));
    $dailyData[]   = $dailyMap[$dt] ?? 0;
}

// Weekly records last 8 weeks
$db->query("
    SELECT YEARWEEK(created_at,1) AS yw, COUNT(*) AS cnt
    FROM cemetery_records
    WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 8 WEEK)
    GROUP BY yw ORDER BY yw ASC
");
$weeklyRaw    = $db->resultSet() ?: [];
$weeklyLabels = [];
$weeklyData   = [];
foreach ($weeklyRaw as $row) {
    $weeklyLabels[] = 'Wk ' . substr($row['yw'], 4);
    $weeklyData[]   = (int)$row['cnt'];
}

// ── Pull-Out by Block (for Pull-Out chart — matches all_records.php logic) ──
$db->query("
    SELECT cr.block, COUNT(*) AS cnt
    FROM cemetery_records cr
    LEFT JOIN (
        SELECT record_id, MAX(date_paid) AS last_paid
        FROM payments WHERE status = 'confirmed'
        GROUP BY record_id
    ) lp ON cr.id = lp.record_id
    WHERE (
        -- No payments ever AND burial date is 5+ years ago
        (lp.last_paid IS NULL AND cr.burial_date IS NOT NULL
         AND STR_TO_DATE(cr.burial_date, '%Y-%m-%d') <= DATE_SUB(CURDATE(), INTERVAL 5 YEAR))
        OR
        -- Last payment was 5+ years ago
        (lp.last_paid IS NOT NULL
         AND lp.last_paid <= DATE_SUB(CURDATE(), INTERVAL 5 YEAR))
        OR
        -- Fallback: no burial date but record is 5+ years old
        (lp.last_paid IS NULL AND cr.burial_date IS NULL
         AND cr.created_at <= DATE_SUB(CURDATE(), INTERVAL 5 YEAR))
    )
    AND (
        COALESCE(cr.total_due, 0) + COALESCE(cr.maintenance_due, 0) + COALESCE(cr.exhume_due, 0)
    ) > 0
    GROUP BY cr.block
    ORDER BY cnt DESC
    LIMIT 8
");
$pulloutByBlock = $db->resultSet() ?: [];
$pulloutBlockLabels = [];
$pulloutBlockData   = [];
foreach ($pulloutByBlock as $row) {
    $pulloutBlockLabels[] = 'Block ' . ($row['block'] ?: 'N/A');
    $pulloutBlockData[]   = (int)$row['cnt'];
}

// If no block data, show overall pull-out
if (empty($pulloutBlockLabels) && $pulloutCount > 0) {
    $pulloutBlockLabels = ['Pull-Out Records'];
    $pulloutBlockData   = [$pulloutCount];
}

// ── Overdue by burial month (overdue maintenance — matches payments_history.php logic) ──
$db->query("
    SELECT MONTH(cr.burial_date) AS m,
           COUNT(*) AS cnt
    FROM cemetery_records cr
    LEFT JOIN (
        SELECT record_id, SUM(amount) AS paid
        FROM payments WHERE particulars='Maintenance Fee' AND status='confirmed'
        GROUP BY record_id
    ) mp ON cr.id = mp.record_id
    WHERE cr.maintenance_due > 0
      AND COALESCE(mp.paid, 0) < cr.maintenance_due
      AND cr.burial_date IS NOT NULL
      AND DATE_ADD(cr.burial_date, INTERVAL 1 YEAR) < CURDATE()
    GROUP BY MONTH(cr.burial_date)
    ORDER BY m ASC
");
$overdueRows = $db->resultSet() ?: [];
$overdueLabels = [];
$overdueData   = [];
$mNames = ['','Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
foreach ($overdueRows as $row) {
    $overdueLabels[] = $mNames[(int)$row['m']] ?? ('M'.$row['m']);
    $overdueData[]   = (int)$row['cnt'];
}
// If no data but overdueCount > 0, show simple bar
if (empty($overdueLabels) && $overdueCount > 0) {
    $overdueLabels = ['Overdue'];
    $overdueData   = [$overdueCount];
}

// Recent Payments
$db->query("
    SELECT p.*, cr.deceased_name, cr.lot, cr.block, cr.record_code
    FROM payments p
    JOIN cemetery_records cr ON p.record_id = cr.id
    WHERE p.status NOT IN ('pending','rejected','cancelled','failed')
    ORDER BY p.created_at DESC
    LIMIT 8
");
$recentPayments = $db->resultSet() ?: [];

// Pending Verifications
$db->query("
    SELECT p.*, cr.deceased_name, cr.record_code
    FROM payments p
    JOIN cemetery_records cr ON p.record_id = cr.id
    WHERE p.status = 'pending'
    ORDER BY p.created_at DESC
    LIMIT 5
");
$pendingList = $db->resultSet() ?: [];

// Recent Activity
$db->query("
    SELECT * FROM notifications
    WHERE user_id = :uid
    ORDER BY created_at DESC
    LIMIT 6
");
$db->bind(':uid', $currentUserId);
$recentActivity = $db->resultSet() ?: [];

if (!function_exists('human_time_diff')) {
    function human_time_diff(int $from, ?int $to = null): string
    {
        $to   = $to ?? time();
        $diff = abs($to - $from);
        if ($diff < 60)    return $diff . 's';
        if ($diff < 3600)  return round($diff / 60) . ' min';
        if ($diff < 86400) return round($diff / 3600) . ' hr';
        return round($diff / 86400) . ' day';
    }
}
?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<style>
/* ══════════════════════════════════════════════════════════
   DASHBOARD PAGE STYLES
══════════════════════════════════════════════════════════ */

#searchOverlay {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(15,23,42,.55);
    z-index: 9000;
    backdrop-filter: blur(3px);
    align-items: flex-start;
    justify-content: center;
    padding-top: 80px;
}
#searchOverlay.show { display: flex; }
.search-modal {
    width: 100%;
    max-width: 580px;
    background: #fff;
    border-radius: 18px;
    box-shadow: 0 20px 60px rgba(0,0,0,.22);
    overflow: hidden;
    animation: searchSlideIn .18s ease;
}
@keyframes searchSlideIn {
    from { transform: translateY(-18px); opacity: 0; }
    to   { transform: translateY(0);     opacity: 1; }
}
.search-modal-input-wrap {
    display: flex;
    align-items: center;
    padding: 16px 18px;
    border-bottom: 1px solid #f1f5f9;
    gap: 12px;
}
.search-modal-input-wrap i { color: #6366f1; font-size: 1.1rem; flex-shrink: 0; }
.search-modal-input-wrap input {
    flex: 1;
    border: none;
    outline: none;
    font-size: 1rem;
    color: #0f172a;
    font-family: inherit;
    background: transparent;
}
.search-modal-input-wrap input::placeholder { color: #94a3b8; }
.search-modal-input-wrap .esc-kbd {
    font-size: .62rem;
    background: #f1f5f9;
    color: #64748b;
    border: 1px solid #e2e8f0;
    border-radius: 5px;
    padding: 2px 7px;
    font-family: monospace;
    cursor: pointer;
    flex-shrink: 0;
}
.search-results { max-height: 340px; overflow-y: auto; }
.search-result-item {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 11px 18px;
    border-bottom: 1px solid #f8fafc;
    text-decoration: none;
    color: #1e293b;
    transition: background .12s;
}
.search-result-item:hover, .search-result-item.active { background: #f0f4ff; color: #4338ca; }
.search-result-icon {
    width: 34px; height: 34px;
    border-radius: 9px;
    display: flex; align-items: center; justify-content: center;
    font-size: .85rem; flex-shrink: 0;
}
.search-result-label { font-size: .83rem; font-weight: 600; }
.search-result-sub   { font-size: .71rem; color: #64748b; }
.search-results-empty {
    padding: 28px;
    text-align: center;
    color: #94a3b8;
    font-size: .83rem;
}
.search-results-empty i { font-size: 1.8rem; display: block; margin-bottom: 8px; opacity: .25; }
.search-footer {
    padding: 10px 18px;
    background: #f8fafc;
    font-size: .7rem;
    color: #94a3b8;
    display: flex;
    gap: 14px;
    border-top: 1px solid #f1f5f9;
}
.search-footer span { display: flex; align-items: center; gap: 4px; }
.search-footer kbd {
    background: #e2e8f0; border: 1px solid #cbd5e1;
    border-radius: 4px; padding: 1px 5px; font-size: .65rem; color: #475569;
}

#supportModal .modal-content {
    border-radius: 18px;
    border: none;
    box-shadow: 0 20px 60px rgba(0,0,0,.18);
    overflow: hidden;
}
#supportModal .modal-header {
    background: linear-gradient(135deg, #0f172a, #1e1b4b 50%, #312e81);
    border: none;
    padding: 22px 24px 18px;
}
#supportModal .modal-title {
    color: #fff;
    font-weight: 700;
    font-size: .95rem;
    display: flex;
    align-items: center;
    gap: 9px;
}
#supportModal .modal-title i { font-size: 1.1rem; color: #a5b4fc; }
#supportModal .btn-close { filter: invert(1); opacity: .7; }
#supportModal .modal-body { padding: 22px 24px; }
#supportModal .modal-footer { border-top: 1px solid #f1f5f9; padding: 14px 24px; }
.support-contact-card {
    display: flex;
    align-items: center;
    gap: 13px;
    padding: 14px 16px;
    border-radius: 13px;
    border: 1.5px solid #e8ecf0;
    background: #f8fafc;
    margin-bottom: 10px;
    text-decoration: none;
    color: #1e293b;
    transition: background .15s, border-color .15s, box-shadow .15s;
}
.support-contact-card:hover {
    background: #f0f4ff;
    border-color: #c7d2fe;
    color: #4338ca;
    box-shadow: 0 4px 14px rgba(99,102,241,.1);
}
.support-contact-icon {
    width: 42px; height: 42px;
    border-radius: 11px;
    display: flex; align-items: center; justify-content: center;
    font-size: 1.1rem; flex-shrink: 0;
}
.support-contact-label { font-size: .82rem; font-weight: 700; }
.support-contact-sub   { font-size: .72rem; color: #64748b; }

#customizeModalBackdrop {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(15,23,42,.55);
    z-index: 8500;
    backdrop-filter: blur(3px);
    align-items: center;
    justify-content: center;
}
#customizeModalBackdrop.show { display: flex; }
.customize-modal {
    width: 100%;
    max-width: 500px;
    background: #fff;
    border-radius: 18px;
    box-shadow: 0 20px 60px rgba(0,0,0,.22);
    overflow: hidden;
    animation: searchSlideIn .18s ease;
    max-height: 90vh;
    display: flex;
    flex-direction: column;
}
.customize-modal-header {
    background: linear-gradient(135deg, #0f172a, #1e1b4b 50%, #312e81);
    padding: 20px 22px 16px;
    display: flex;
    align-items: center;
    justify-content: space-between;
}
.customize-modal-title {
    color: #fff;
    font-size: .92rem;
    font-weight: 700;
    display: flex;
    align-items: center;
    gap: 9px;
}
.customize-modal-title i { color: #a5b4fc; }
.customize-modal-close {
    width: 30px; height: 30px;
    border-radius: 8px;
    background: rgba(255,255,255,.12);
    border: none; cursor: pointer;
    color: rgba(255,255,255,.75);
    display: flex; align-items: center; justify-content: center;
    font-size: .8rem;
    transition: background .15s;
}
.customize-modal-close:hover { background: rgba(255,255,255,.22); color: #fff; }
.customize-modal-body { padding: 18px 20px; overflow-y: auto; flex: 1; }
.customize-modal-footer {
    padding: 14px 20px;
    border-top: 1px solid #f1f5f9;
    display: flex;
    gap: 8px;
    justify-content: flex-end;
}
.widget-toggle-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 11px 13px;
    border-radius: 11px;
    border: 1.5px solid #e8ecf0;
    margin-bottom: 7px;
    cursor: pointer;
    transition: background .15s, border-color .15s;
    user-select: none;
}
.widget-toggle-item:hover { background: #f8fafc; border-color: #c7d2fe; }
.widget-toggle-item.active { background: #f0f4ff; border-color: #c7d2fe; }
.widget-toggle-label {
    display: flex;
    align-items: center;
    gap: 9px;
    font-size: .8rem;
    font-weight: 600;
    color: #374151;
}
.widget-toggle-label i { color: #6366f1; font-size: .88rem; width: 16px; text-align: center; }
.toggle-switch {
    width: 38px; height: 20px;
    border-radius: 20px;
    background: #e2e8f0;
    position: relative;
    flex-shrink: 0;
    transition: background .2s;
}
.toggle-switch::after {
    content: '';
    width: 14px; height: 14px;
    border-radius: 50%;
    background: #fff;
    position: absolute;
    top: 3px; left: 3px;
    transition: transform .2s;
    box-shadow: 0 1px 4px rgba(0,0,0,.18);
}
.toggle-switch.on { background: #6366f1; }
.toggle-switch.on::after { transform: translateX(18px); }

.dash-toast {
    position: fixed;
    bottom: 24px;
    right: 24px;
    z-index: 10000;
    background: #fff;
    border-radius: 13px;
    box-shadow: 0 8px 32px rgba(0,0,0,.16);
    padding: 13px 18px;
    display: flex;
    align-items: center;
    gap: 10px;
    font-size: .82rem;
    font-weight: 600;
    color: #1e293b;
    border: 1px solid #e2e8f0;
    transform: translateY(80px);
    opacity: 0;
    transition: transform .28s cubic-bezier(.34,1.56,.64,1), opacity .22s ease;
    pointer-events: none;
    min-width: 220px;
    max-width: 340px;
}
.dash-toast.show { transform: translateY(0); opacity: 1; pointer-events: auto; }
.dash-toast .toast-icon { font-size: 1.1rem; flex-shrink: 0; }
.dash-toast.toast-success { border-left: 4px solid #10b981; }
.dash-toast.toast-error   { border-left: 4px solid #ef4444; }
.dash-toast.toast-info    { border-left: 4px solid #6366f1; }

.welcome-banner {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 22px;
    gap: 12px;
    flex-wrap: wrap;
}
.welcome-title {
    font-size: 1.42rem;
    font-weight: 800;
    color: #0f172a;
    margin: 0;
    letter-spacing: -.025em;
    line-height: 1.2;
}
.welcome-sub { font-size: .82rem; color: #64748b; margin: 4px 0 0; font-weight: 400; }
.welcome-actions { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }

.stat-card {
    background: #fff;
    border-radius: 16px;
    padding: 18px 20px 16px;
    box-shadow: 0 1px 3px rgba(0,0,0,.06), 0 4px 18px rgba(0,0,0,.05);
    border: 1px solid #f1f5f9;
    position: relative;
    overflow: hidden;
    transition: transform .2s ease, box-shadow .2s ease;
    height: 100%;
}
.stat-card:hover { transform: translateY(-3px); box-shadow: 0 8px 32px rgba(0,0,0,.1); }
.stat-card-top {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    margin-bottom: 12px;
}
.stat-card-icon {
    width: 46px; height: 46px;
    border-radius: 12px;
    display: flex; align-items: center; justify-content: center;
    font-size: 1.22rem; flex-shrink: 0;
}
.stat-card-corner-icon { font-size: 1.55rem; opacity: .12; color: currentColor; line-height: 1; }
.stat-card-label {
    font-size: .67rem; font-weight: 700; text-transform: uppercase;
    letter-spacing: .08em; color: #94a3b8; margin-bottom: 4px;
}
.stat-card-value {
    font-size: 1.9rem; font-weight: 900; color: #0f172a;
    line-height: 1; margin-bottom: 6px; letter-spacing: -.035em;
}
.stat-card-sub   { font-size: .73rem; color: #64748b; font-weight: 400; }
.stat-card-link  {
    font-size: .72rem; font-weight: 700; text-decoration: none;
    display: inline-flex; align-items: center; gap: 3px; margin-top: 2px;
}
.stat-card-mini-chart {
    position: absolute; bottom: 0; right: 0; width: 88px; height: 44px; opacity: .55;
}

.ic-blue   { background: #eff6ff; color: #3b82f6; }
.ic-green  { background: #ecfdf5; color: #10b981; }
.ic-amber  { background: #fffbeb; color: #f59e0b; }
.ic-red    { background: #fef2f2; color: #ef4444; }
.ic-purple { background: #f5f3ff; color: #8b5cf6; }
.ic-teal   { background: #f0fdfa; color: #14b8a6; }
.ic-indigo { background: #eef2ff; color: #6366f1; }
.ic-rose   { background: #fff1f2; color: #f43f5e; }
.ic-dark   { background: #1e293b; color: #f8fafc; }

.dash-card {
    background: #fff;
    border-radius: 16px;
    border: 1px solid #f1f5f9;
    box-shadow: 0 1px 3px rgba(0,0,0,.05), 0 3px 14px rgba(0,0,0,.04);
    overflow: hidden;
}
.dash-card-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 13px 18px;
    border-bottom: 1px solid #f1f5f9;
    gap: 8px;
}
.dash-card-title {
    font-size: .82rem; font-weight: 700; color: #0f172a;
    display: flex; align-items: center; gap: 7px; margin: 0; letter-spacing: -.01em;
}
.dash-card-title i { color: #6366f1; font-size: .88rem; }
.dash-card-body { padding: 16px 18px; }

.filter-badge {
    display: inline-flex; align-items: center; gap: 4px;
    background: #f0f4ff; color: #6366f1; font-size: .67rem; font-weight: 700;
    padding: 3px 10px; border-radius: 20px; border: none; cursor: pointer;
    white-space: nowrap; transition: background .15s;
}
.filter-badge:hover { background: #e0e7ff; }

.dash-table { width: 100%; border-collapse: collapse; }
.dash-table th {
    font-size: .67rem; font-weight: 700; text-transform: uppercase;
    letter-spacing: .07em; color: #94a3b8; padding: 10px 14px;
    background: #f8fafc; border-bottom: 1px solid #f1f5f9; white-space: nowrap;
}
.dash-table td {
    font-size: .8rem; color: #374151; padding: 10px 14px;
    border-bottom: 1px solid #f8fafc; vertical-align: middle;
}
.dash-table tr:last-child td { border-bottom: none; }
.dash-table tr:hover td { background: #fafbff; }
.dash-table .record-code {
    font-family: 'Courier New', monospace; font-size: .74rem;
    font-weight: 800; color: #6366f1; background: #f0f4ff;
    padding: 2px 8px; border-radius: 5px;
}
.dash-table .name-sub { font-size: .71rem; color: #94a3b8; margin-top: 2px; }

.status-pill {
    display: inline-flex; align-items: center; gap: 4px;
    padding: 3px 10px; border-radius: 20px; font-size: .64rem;
    font-weight: 700; text-transform: uppercase; letter-spacing: .04em; white-space: nowrap;
}
.pill-green  { background: #d1fae5; color: #065f46; }
.pill-blue   { background: #dbeafe; color: #1e40af; }
.pill-amber  { background: #fef3c7; color: #92400e; }
.pill-red    { background: #fee2e2; color: #991b1b; }
.pill-gray   { background: #f1f5f9; color: #475569; }
.pill-black  { background: #1e293b; color: #f8fafc; }

.quick-actions-list { display: flex; flex-direction: column; gap: 7px; }
.qa-btn {
    display: flex; align-items: center; gap: 11px; padding: 10px 13px;
    border-radius: 11px; border: 1.5px solid #e8ecf0; background: #fff;
    font-size: .79rem; font-weight: 600; color: #374151; text-decoration: none;
    transition: background .15s, border-color .15s, color .15s, transform .15s;
    cursor: pointer; letter-spacing: -.01em;
}
.qa-btn:hover {
    background: #f0f4ff; border-color: #c7d2fe; color: #4338ca;
    transform: translateX(2px);
}
.qa-btn .qa-icon {
    width: 33px; height: 33px; border-radius: 9px;
    display: flex; align-items: center; justify-content: center;
    font-size: .9rem; flex-shrink: 0;
}
.qa-btn span { flex: 1; }
.qa-btn .qa-arrow { color: #cbd5e1; font-size: .72rem; }
.qa-btn:hover .qa-arrow { color: #818cf8; }

.activity-list { display: flex; flex-direction: column; }
.activity-item {
    display: flex; align-items: flex-start; gap: 10px;
    padding: 9px 0; border-bottom: 1px solid #f1f5f9;
}
.activity-item:last-child { border-bottom: none; }
.activity-dot {
    width: 32px; height: 32px; border-radius: 50%;
    display: flex; align-items: center; justify-content: center;
    font-size: .76rem; flex-shrink: 0; margin-top: 1px;
}
.activity-text { font-size: .78rem; font-weight: 600; color: #1e293b; margin: 0; line-height: 1.4; }
.activity-time { font-size: .67rem; color: #94a3b8; margin: 2px 0 0; }

.shortcuts-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(92px, 1fr));
    gap: 11px;
}
.shortcut-btn {
    display: flex; flex-direction: column; align-items: center; justify-content: center;
    gap: 8px; padding: 15px 8px; border-radius: 13px; border: 1.5px solid #e8ecf0;
    background: #fff; font-size: .7rem; font-weight: 600; color: #374151;
    text-decoration: none; text-align: center;
    transition: background .15s, border-color .15s, transform .18s, box-shadow .18s;
    cursor: pointer; letter-spacing: -.01em;
}
.shortcut-btn:hover {
    background: #f0f4ff; border-color: #c7d2fe; color: #4338ca;
    transform: translateY(-3px); box-shadow: 0 6px 20px rgba(99,102,241,.12);
}
.shortcut-btn .sh-icon {
    width: 42px; height: 42px; border-radius: 11px;
    display: flex; align-items: center; justify-content: center; font-size: 1.18rem;
}

.donut-legend { list-style: none; padding: 0; margin: 0; }
.donut-legend li {
    display: flex; align-items: center; justify-content: space-between;
    gap: 8px; font-size: .77rem; color: #374151; padding: 5px 0;
    border-bottom: 1px solid #f8fafc; font-weight: 500;
}
.donut-legend li:last-child { border-bottom: none; }
.donut-legend .dot { width: 9px; height: 9px; border-radius: 50%; flex-shrink: 0; }
.donut-legend .dl-label { display: flex; align-items: center; gap: 7px; flex: 1; }
.donut-legend .dl-amount { font-weight: 700; color: #0f172a; font-size: .76rem; }
.donut-legend .dl-pct    { color: #94a3b8; font-size: .7rem; }

.table-wrap { overflow-x: auto; }
.table-wrap::-webkit-scrollbar { height: 3px; }
.table-wrap::-webkit-scrollbar-thumb { background: #e2e8f0; border-radius: 2px; }

.btn-xs { font-size: .7rem; padding: 4px 11px; border-radius: 8px; font-weight: 600; line-height: 1.4; }

.dash-footer {
    text-align: center; padding: 14px 0; font-size: .71rem; color: #94a3b8;
    border-top: 1px solid #e8ecf0; margin-top: 20px;
    display: flex; justify-content: space-between; align-items: center;
    flex-wrap: wrap; gap: 6px;
}
.online-dot {
    display: inline-block; width: 7px; height: 7px; background: #10b981;
    border-radius: 50%; margin-right: 4px; animation: blink 2.2s infinite;
}
@keyframes blink { 0%,100%{opacity:1} 50%{opacity:.25} }

.empty-state { text-align: center; padding: 22px 16px; color: #94a3b8; }
.empty-state i { font-size: 2rem; opacity: .18; display: block; margin-bottom: 8px; }
.empty-state p { font-size: .77rem; margin: 0; line-height: 1.5; }

/* Payment Monitoring Panel */
.monitor-panel {
    background: #fff;
    border-radius: 16px;
    border: 1px solid #f1f5f9;
    box-shadow: 0 1px 3px rgba(0,0,0,.05), 0 3px 14px rgba(0,0,0,.04);
    overflow: hidden;
    margin-bottom: 16px;
}
.monitor-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 13px 18px;
    background: linear-gradient(135deg, #0f172a 0%, #1e1b4b 50%, #312e81 100%);
    gap: 8px;
    flex-wrap: wrap;
}
.monitor-title {
    font-size: .84rem; font-weight: 700; color: #fff;
    display: flex; align-items: center; gap: 8px; margin: 0;
}
.monitor-title i { color: #a5b4fc; }
.monitor-meta { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
.monitor-badge {
    display: inline-flex; align-items: center; gap: 5px;
    padding: 3px 10px; border-radius: 20px; font-size: .65rem; font-weight: 700;
    text-transform: uppercase; letter-spacing: .04em;
}
.mbadge-warning  { background: #fef3c7; color: #92400e; }
.mbadge-danger   { background: #fee2e2; color: #991b1b; }
.mbadge-critical { background: #1e293b; color: #f8fafc; }
.monitor-refresh-btn {
    display: inline-flex; align-items: center; gap: 5px;
    padding: 4px 12px; border-radius: 8px;
    background: rgba(255,255,255,.12); border: 1px solid rgba(255,255,255,.18);
    color: rgba(255,255,255,.85); font-size: .7rem; font-weight: 600;
    cursor: pointer; transition: background .15s;
}
.monitor-refresh-btn:hover { background: rgba(255,255,255,.22); color: #fff; }
.monitor-refresh-btn.spinning i { animation: spin .7s linear infinite; }
.monitor-body { padding: 0; max-height: 460px; overflow-y: auto; }
.monitor-body::-webkit-scrollbar { width: 3px; }
.monitor-body::-webkit-scrollbar-thumb { background: #e2e8f0; border-radius: 2px; }
.monitor-alert-item {
    display: flex; align-items: flex-start; gap: 12px;
    padding: 13px 18px; border-bottom: 1px solid #f8fafc;
    transition: background .12s;
    animation: alertSlideIn .3s ease;
}
@keyframes alertSlideIn {
    from { opacity:0; transform:translateX(-8px); }
    to   { opacity:1; transform:translateX(0); }
}
.monitor-alert-item:last-child { border-bottom: none; }
.monitor-alert-item:hover { background: #fafbff; }
.monitor-alert-item.type-due     { border-left: 3px solid #f59e0b; }
.monitor-alert-item.type-overdue { border-left: 3px solid #ef4444; }
.monitor-alert-item.type-pullout { border-left: 3px solid #1e293b; }
.monitor-icon-box {
    width: 36px; height: 36px; border-radius: 10px;
    display: flex; align-items: center; justify-content: center;
    font-size: .9rem; flex-shrink: 0; margin-top: 1px;
}
.icon-due     { background: #fffbeb; color: #f59e0b; }
.icon-overdue { background: #fef2f2; color: #ef4444; }
.icon-pullout { background: #1e293b; color: #f8fafc; }
.monitor-alert-content { flex: 1; min-width: 0; }
.monitor-alert-name { font-size: .81rem; font-weight: 700; color: #0f172a; margin: 0 0 2px; }
.monitor-alert-code {
    font-family: 'Courier New', monospace; font-size: .68rem;
    background: #f0f4ff; color: #6366f1; padding: 1px 6px; border-radius: 4px;
    font-weight: 800; margin-right: 5px;
}
.monitor-alert-msg  { font-size: .74rem; color: #64748b; margin: 3px 0 0; line-height: 1.45; }
.monitor-alert-detail {
    display: flex; gap: 14px; margin-top: 5px; flex-wrap: wrap;
}
.monitor-detail-item {
    display: flex; align-items: center; gap: 4px;
    font-size: .68rem; font-weight: 600; color: #475569;
}
.monitor-detail-item i { font-size: .7rem; }
.monitor-detail-item.amt-danger { color: #dc2626; }
.monitor-detail-item.amt-penalty { color: #f59e0b; }
.monitor-detail-item.amt-total { color: #0f172a; }
.monitor-empty { text-align: center; padding: 32px 20px; color: #94a3b8; }
.monitor-empty i { font-size: 2.2rem; opacity: .15; display: block; margin-bottom: 10px; }
.monitor-empty p { font-size: .78rem; margin: 0; }
.monitor-footer {
    padding: 9px 18px; background: #f8fafc; border-top: 1px solid #f1f5f9;
    font-size: .68rem; color: #94a3b8; display: flex; justify-content: space-between; align-items: center;
}
.monitor-pulse {
    width: 7px; height: 7px; border-radius: 50%; background: #10b981;
    display: inline-block; animation: blink 1.8s infinite; margin-right: 4px;
}
.monitor-tabs {
    display: flex; gap: 4px; padding: 10px 18px; border-bottom: 1px solid #f1f5f9;
    background: #fafbff;
}
.monitor-tab {
    padding: 5px 12px; border-radius: 8px; font-size: .72rem; font-weight: 600;
    border: 1.5px solid transparent; cursor: pointer; transition: all .15s;
    color: #64748b; background: transparent;
}
.monitor-tab.active { background: #fff; border-color: #e2e8f0; color: #0f172a; }
.monitor-tab:hover:not(.active) { background: #f0f4ff; color: #6366f1; }
.monitor-tab .tab-badge {
    display: inline-flex; align-items: center; justify-content: center;
    width: 17px; height: 17px; border-radius: 50%; font-size: .62rem;
    font-weight: 700; margin-left: 4px;
}
.tab-badge-warn { background: #fef3c7; color: #92400e; }
.tab-badge-danger { background: #fee2e2; color: #991b1b; }
.tab-badge-dark { background: #1e293b; color: #f8fafc; }

.live-chip {
    display: inline-flex; align-items: center; gap: 5px;
    background: #d1fae5; color: #065f46; font-size: .64rem; font-weight: 700;
    padding: 2px 9px; border-radius: 20px; border: 1px solid #a7f3d0;
}
.live-chip-dot {
    width: 6px; height: 6px; border-radius: 50%; background: #10b981;
    animation: blink 1.8s infinite;
}
.chart-live-badge {
    display: inline-flex; align-items: center; gap: 4px;
    background: #ecfdf5; border: 1px solid #a7f3d0;
    color: #065f46; font-size: .63rem; font-weight: 700;
    padding: 2px 8px; border-radius: 12px;
}
.chart-live-badge-dot {
    width: 5px; height: 5px; border-radius: 50%;
    background: #10b981; animation: blink 1.8s infinite;
}
.chart-last-updated {
    font-size: .65rem; color: #94a3b8; margin-top: 5px; text-align: right;
}

.stat-card-exhume-notice {
    border: 2px solid #dc2626 !important;
    background: linear-gradient(135deg, #fff5f5 0%, #fff 100%) !important;
}

/* Pull-Out card special style */
.stat-card-pullout {
    border: 2px solid #1e293b !important;
    background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%) !important;
}
.stat-card-pullout .stat-card-label { color: #94a3b8 !important; }
.stat-card-pullout .stat-card-value { color: #f8fafc !important; }
.stat-card-pullout .stat-card-sub   { color: #94a3b8 !important; }
.stat-card-pullout .stat-card-link  { color: #a5b4fc !important; }

/* Overdue card */
.stat-card-overdue {
    border: 2px solid #ef4444 !important;
    background: linear-gradient(135deg, #fef2f2 0%, #fff 100%) !important;
}
</style>

<!-- GLOBAL SEARCH OVERLAY -->
<div id="searchOverlay" role="dialog" aria-modal="true" aria-label="Search">
    <div class="search-modal" id="searchModalBox">
        <div class="search-modal-input-wrap">
            <i class="bi bi-search"></i>
            <input type="text" id="searchModalInput" placeholder="Search records, clients, OR numbers..." autocomplete="off">
            <span class="esc-kbd" onclick="closeSearch()">ESC</span>
        </div>
        <div class="search-results" id="searchResults">
            <div class="search-results-empty">
                <i class="bi bi-search"></i>
                Start typing to search records and payments…
            </div>
        </div>
        <div class="search-footer">
            <span><kbd>↑</kbd><kbd>↓</kbd> Navigate</span>
            <span><kbd>Enter</kbd> Open</span>
            <span><kbd>Esc</kbd> Close</span>
        </div>
    </div>
</div>

<!-- CONTACT SUPPORT MODAL -->
<div class="modal fade" id="supportModal" tabindex="-1" aria-labelledby="supportModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="supportModalLabel">
                    <i class="bi bi-headset"></i> Contact Support
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p style="font-size:.82rem;color:#64748b;margin-bottom:16px;">
                    Need help? Reach out to the system administrator through any of the channels below.
                </p>
                <a href="mailto:admin@cemetery-system.gov.ph" class="support-contact-card">
                    <div class="support-contact-icon ic-blue"><i class="bi bi-envelope-fill"></i></div>
                    <div>
                        <div class="support-contact-label">Email Support</div>
                        <div class="support-contact-sub">admin@cemetery-system.gov.ph</div>
                    </div>
                    <i class="bi bi-arrow-right ms-auto" style="color:#94a3b8;font-size:.8rem;"></i>
                </a>
                <a href="tel:+63123456789" class="support-contact-card">
                    <div class="support-contact-icon ic-green"><i class="bi bi-telephone-fill"></i></div>
                    <div>
                        <div class="support-contact-label">Phone / Hotline</div>
                        <div class="support-contact-sub">+63 (123) 456-7890 · Mon–Fri 8AM–5PM</div>
                    </div>
                    <i class="bi bi-arrow-right ms-auto" style="color:#94a3b8;font-size:.8rem;"></i>
                </a>
                <a href="#" class="support-contact-card" onclick="return false;" style="cursor:default;opacity:.6;">
                    <div class="support-contact-icon ic-purple"><i class="bi bi-chat-dots-fill"></i></div>
                    <div>
                        <div class="support-contact-label">Live Chat</div>
                        <div class="support-contact-sub">Currently unavailable</div>
                    </div>
                    <span class="status-pill pill-gray ms-auto" style="white-space:nowrap;">Offline</span>
                </a>
                <hr style="border-color:#f1f5f9;margin:14px 0 10px;">
                <div style="background:#f0f4ff;border-radius:11px;padding:13px 15px;">
                    <div style="font-size:.78rem;font-weight:700;color:#4338ca;margin-bottom:4px;">
                        <i class="bi bi-info-circle me-1"></i> System Info
                    </div>
                    <div style="font-size:.73rem;color:#6366f1;line-height:1.7;">
                        Version: <strong>2.0.0</strong> &nbsp;·&nbsp;
                        PHP: <strong><?php echo PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION; ?></strong> &nbsp;·&nbsp;
                        Server: <strong><?php echo htmlspecialchars($_SERVER['SERVER_NAME'] ?? 'localhost'); ?></strong>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal" style="border-radius:9px;font-size:.78rem;">Close</button>
                <a href="mailto:admin@cemetery-system.gov.ph" class="btn btn-sm" style="background:#6366f1;color:#fff;border-radius:9px;font-size:.78rem;font-weight:600;">
                    <i class="bi bi-envelope me-1"></i> Send Email
                </a>
            </div>
        </div>
    </div>
</div>

<!-- CUSTOMIZE DASHBOARD MODAL -->
<div id="customizeModalBackdrop">
    <div class="customize-modal">
        <div class="customize-modal-header">
            <div class="customize-modal-title">
                <i class="bi bi-sliders"></i> Customize Dashboard
            </div>
            <button class="customize-modal-close" onclick="closeCustomizeModal()" aria-label="Close">
                <i class="bi bi-x-lg"></i>
            </button>
        </div>
        <div class="customize-modal-body">
            <p style="font-size:.78rem;color:#64748b;margin-bottom:14px;">
                Toggle widgets on or off to personalize your dashboard view.
            </p>
            <div id="widgetToggleList"></div>
        </div>
        <div class="customize-modal-footer">
            <button class="btn btn-sm btn-outline-secondary" onclick="closeCustomizeModal()" style="border-radius:9px;font-size:.78rem;">Cancel</button>
            <button class="btn btn-sm" onclick="resetCustomize()" style="background:#f1f5f9;color:#64748b;border-radius:9px;font-size:.78rem;font-weight:600;">
                <i class="bi bi-arrow-counterclockwise me-1"></i> Reset
            </button>
            <button class="btn btn-sm" onclick="saveCustomize()" style="background:#6366f1;color:#fff;border-radius:9px;font-size:.78rem;font-weight:600;">
                <i class="bi bi-check-lg me-1"></i> Save Changes
            </button>
        </div>
    </div>
</div>

<!-- TOAST -->
<div class="dash-toast" id="dashToast">
    <span class="toast-icon" id="toastIcon">✅</span>
    <span id="toastMsg">Saved!</span>
</div>

<!-- DASHBOARD CONTENT -->

<!-- Welcome Banner -->
<div class="welcome-banner">
    <div>
        <h1 class="welcome-title">
            Welcome back, <?php echo htmlspecialchars(explode(' ', $adminName)[0]); ?> 👋
        </h1>
        <p class="welcome-sub">Here's what's happening with your cemetery records today.</p>
    </div>
    <div class="welcome-actions">
        <button class="btn btn-sm btn-outline-secondary" type="button" onclick="location.reload()" style="font-size:.78rem;border-radius:9px;">
            <i class="bi bi-arrow-clockwise me-1"></i> Refresh
        </button>
        <a href="add_records.php" class="btn btn-sm" style="background:#6366f1;border-color:#6366f1;color:#fff;font-size:.78rem;border-radius:9px;font-weight:600;">
            <i class="bi bi-plus-circle me-1"></i> Add Record
        </a>
        <button class="btn btn-sm btn-outline-secondary" onclick="openCustomizeModal()" style="font-size:.78rem;border-radius:9px;">
            <i class="bi bi-gear me-1"></i> Customize Dashboard
        </button>
    </div>
</div>

<!-- Main 2-Column Layout -->
<div class="row g-3">

    <!-- LEFT + CENTER (col-xl-9) -->
    <div class="col-xl-9">

        <!-- Stat Cards Row 1 -->
        <div class="row g-3 mb-3" id="widgetStatRow1">

            <div class="col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="stat-card-top">
                        <div class="stat-card-icon ic-blue"><i class="bi bi-folder2-open"></i></div>
                        <i class="bi bi-folder2 stat-card-corner-icon" style="color:#3b82f6;opacity:.1;font-size:2rem;"></i>
                    </div>
                    <div class="stat-card-label">Total Records</div>
                    <div class="stat-card-value" id="liveStatTotalRecords"><?php echo number_format($totalRecords); ?></div>
                    <a href="records.php" class="stat-card-link text-primary">View all records →</a>
                    <canvas class="stat-card-mini-chart" id="miniChart1"></canvas>
                </div>
            </div>

            <div class="col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="stat-card-top">
                        <div class="stat-card-icon ic-green"><i class="bi bi-check-circle-fill"></i></div>
                        <i class="bi bi-check2-all stat-card-corner-icon" style="color:#10b981;opacity:.1;font-size:2rem;"></i>
                    </div>
                    <div class="stat-card-label">Paid Clients</div>
                    <div class="stat-card-value" id="liveStatPaid"><?php echo number_format($paidCount); ?></div>
                    <div class="stat-card-sub" id="liveStatPaidPct">
                        <?php echo $totalClients > 0 ? round(($paidCount / $totalClients) * 100, 1) : 0; ?>% of total
                    </div>
                    <canvas class="stat-card-mini-chart" id="miniChart2"></canvas>
                </div>
            </div>

            <div class="col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="stat-card-top">
                        <div class="stat-card-icon ic-amber"><i class="bi bi-dash-circle-fill"></i></div>
                        <i class="bi bi-dash-circle stat-card-corner-icon" style="color:#f59e0b;opacity:.1;font-size:2rem;"></i>
                    </div>
                    <div class="stat-card-label">Partial Payments</div>
                    <div class="stat-card-value" id="liveStatPartial"><?php echo number_format($partialCount); ?></div>
                    <div class="stat-card-sub" id="liveStatPartialPct">
                        <?php echo $totalClients > 0 ? round(($partialCount / $totalClients) * 100, 1) : 0; ?>% of total
                    </div>
                    <canvas class="stat-card-mini-chart" id="miniChart3"></canvas>
                </div>
            </div>

            <div class="col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="stat-card-top">
                        <div class="stat-card-icon ic-red"><i class="bi bi-x-circle-fill"></i></div>
                        <i class="bi bi-x-circle stat-card-corner-icon" style="color:#ef4444;opacity:.1;font-size:2rem;"></i>
                    </div>
                    <div class="stat-card-label">Unpaid Clients</div>
                    <div class="stat-card-value" id="liveStatUnpaid"><?php echo number_format($unpaidCount); ?></div>
                    <div class="stat-card-sub" id="liveStatUnpaidPct">
                        <?php echo $totalClients > 0 ? round(($unpaidCount / $totalClients) * 100, 1) : 0; ?>% of total
                    </div>
                    <canvas class="stat-card-mini-chart" id="miniChart4"></canvas>
                </div>
            </div>

        </div><!-- /stat row 1 -->

        <!-- Stat Cards Row 2 -->
        <div class="row g-3 mb-3" id="widgetStatRow2">

            <div class="col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="stat-card-top">
                        <div class="stat-card-icon ic-purple"><i class="bi bi-currency-dollar"></i></div>
                        <i class="bi bi-wallet2 stat-card-corner-icon" style="color:#8b5cf6;opacity:.1;font-size:2rem;"></i>
                    </div>
                    <div class="stat-card-label">Total Excluded</div>
                    <div class="stat-card-value" style="font-size:1.45rem;color:#8b5cf6;">
                        ₱<?php echo number_format($totalExcluded, 0); ?>
                    </div>
                    <a href="payments_history.php?filter=excluded" class="stat-card-link" style="color:#8b5cf6;">View excluded →</a>
                    <canvas class="stat-card-mini-chart" id="miniChart5"></canvas>
                </div>
            </div>

            <div class="col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="stat-card-top">
                        <div class="stat-card-icon ic-amber"><i class="bi bi-hourglass-split"></i></div>
                        <i class="bi bi-clock stat-card-corner-icon" style="color:#f59e0b;opacity:.1;font-size:2rem;"></i>
                    </div>
                    <div class="stat-card-label">Pending Verification</div>
                    <div class="stat-card-value" id="liveStatPending"><?php echo number_format($pendingPayments); ?></div>
                    <div class="stat-card-sub" id="liveStatPendingSub"><?php echo $pendingPayments > 0 ? 'Requires attention' : 'All clear'; ?></div>
                    <canvas class="stat-card-mini-chart" id="miniChart6"></canvas>
                </div>
            </div>

            <!-- Pull-Out Stat Card -->
            <div class="col-sm-6 col-xl-3">
                <div class="stat-card <?php echo $pulloutCount > 0 ? 'stat-card-pullout' : ''; ?>">
                    <div class="stat-card-top">
                        <div class="stat-card-icon ic-dark"><i class="bi bi-x-octagon-fill"></i></div>
                        <i class="bi bi-x-octagon stat-card-corner-icon" style="color:#f8fafc;opacity:.2;font-size:2rem;"></i>
                    </div>
                    <div class="stat-card-label">Pull-Out Records</div>
                    <div class="stat-card-value" id="liveStatPullout" style="<?php echo $pulloutCount > 0 ? 'color:#f8fafc;' : ''; ?>">
                        <?php echo number_format($pulloutCount); ?>
                    </div>
                    <div class="stat-card-sub" id="liveStatPulloutSub">
                        <?php echo $pulloutCount > 0 ? '⚫ 5+ years no payment' : 'No pull-outs'; ?>
                    </div>
                    <a href="payments_history.php?status=FOR_PULLOUT" class="stat-card-link" style="<?php echo $pulloutCount > 0 ? 'color:#a5b4fc;' : 'color:#6366f1;'; ?>">View pull-outs →</a>
                    <canvas class="stat-card-mini-chart" id="miniChart7"></canvas>
                </div>
            </div>

            <!-- Exhume Notice Stat Card -->
            <div class="col-sm-6 col-xl-3">
                <div class="stat-card <?php echo $exhumeNoticeCount > 0 ? 'stat-card-exhume-notice' : ''; ?>">
                    <div class="stat-card-top">
                        <div class="stat-card-icon ic-rose"><i class="bi bi-exclamation-octagon-fill"></i></div>
                        <i class="bi bi-exclamation-triangle stat-card-corner-icon" style="color:#f43f5e;opacity:.1;font-size:2rem;"></i>
                    </div>
                    <div class="stat-card-label">Exhume Notice / Due</div>
                    <div class="stat-card-value" id="liveStatExhume" style="<?php echo $exhumeNoticeCount > 0 ? 'color:#dc2626;' : ''; ?>">
                        <?php echo number_format($exhumeNoticeCount); ?>
                    </div>
                    <div class="stat-card-sub" id="liveStatExhumeSub">
    <?php if ($exhumeNoticeCount > 0): ?>
        <span style="color:#dc2626;font-weight:700;">⚰ <?php echo $exhumeDue; ?> with fee due</span>
        <?php if ($pulloutCount > 0): ?>
        <br><span style="color:#fff;background:#dc2626;font-size:.62rem;padding:1px 6px;border-radius:4px;font-weight:700;">UNPAID</span>
        <?php endif; ?>
    <?php else: ?>
        No notices
    <?php endif; ?>
</div>
                    <a href="payments_history.php?status=Exhum" class="stat-card-link" style="color:#f43f5e;">View notices →</a>
                    <canvas class="stat-card-mini-chart" id="miniChart8"></canvas>
                </div>
            </div>

        </div><!-- /stat row 2 -->

        <!-- Charts Row 1: Payment Overview + Records Overview -->
        <div class="row g-3 mb-3" id="widgetChartsRow1">

            <div class="col-xl-5 col-lg-6">
                <div class="dash-card h-100">
                    <div class="dash-card-header">
                        <h6 class="dash-card-title">
                            <i class="bi bi-pie-chart-fill"></i> Payment Overview
                        </h6>
                        <span class="chart-live-badge">
                            <span class="chart-live-badge-dot"></span> LIVE
                        </span>
                    </div>
                    <div class="dash-card-body">
                        <div class="d-flex align-items-center gap-4 flex-wrap">
                            <div style="width:155px;height:155px;flex-shrink:0;position:relative;margin:0 auto;">
                                <canvas id="paymentStatusChart"></canvas>
                                <div style="position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;pointer-events:none;">
                                    <div id="donutCenterPct" style="font-size:1.5rem;font-weight:900;color:#0f172a;line-height:1;"><?php echo $totalClients > 0 ? round(($paidCount / $totalClients) * 100) : 0; ?>%</div>
                                    <div style="font-size:.65rem;color:#94a3b8;font-weight:600;text-transform:uppercase;letter-spacing:.05em;">Paid</div>
                                </div>
                            </div>
                            <div style="flex:1;min-width:120px;">
                                <ul class="donut-legend" id="donutLegend">
                                    <li>
                                        <span class="dl-label"><span class="dot" style="background:#10b981;"></span> Paid</span>
                                        <span class="dl-pct" id="legendPaidPct"><?php echo $totalClients > 0 ? round(($paidCount / $totalClients) * 100) : 0; ?>%</span>
                                        <span class="dl-amount" id="legendPaidAmt">₱<?php echo number_format($totalCollected, 0); ?></span>
                                    </li>
                                    <li>
                                        <span class="dl-label"><span class="dot" style="background:#f59e0b;"></span> Partial</span>
                                        <span class="dl-pct" id="legendPartialPct"><?php echo $totalClients > 0 ? round(($partialCount / $totalClients) * 100) : 0; ?>%</span>
                                        <span class="dl-amount" id="legendPartialAmt"><?php echo number_format($partialCount); ?></span>
                                    </li>
                                    <li>
                                        <span class="dl-label"><span class="dot" style="background:#ef4444;"></span> Unpaid</span>
                                        <span class="dl-pct" id="legendUnpaidPct"><?php echo $totalClients > 0 ? round(($unpaidCount / $totalClients) * 100) : 0; ?>%</span>
                                        <span class="dl-amount" id="legendUnpaidAmt"><?php echo number_format($unpaidCount); ?></span>
                                    </li>
                                    <?php if ($pulloutCount > 0): ?>
                                    <li>
                                        <span class="dl-label"><span class="dot" style="background:#1e293b;"></span> Pull-Out</span>
                                        <span class="dl-pct" id="legendPulloutPct"><?php echo $totalClients > 0 ? round(($pulloutCount / $totalClients) * 100) : 0; ?>%</span>
                                        <span class="dl-amount" id="legendPulloutAmt" style="color:#1e293b;"><?php echo number_format($pulloutCount); ?></span>
                                    </li>
                                    <?php endif; ?>
                                    <?php if ($exhumeNoticeCount > 0): ?>
                                    <li>
                                        <span class="dl-label"><span class="dot" style="background:#dc2626;"></span> Exhume</span>
                                        <span class="dl-pct" id="legendExhumePct"><?php echo $totalClients > 0 ? round(($exhumeNoticeCount / $totalClients) * 100) : 0; ?>%</span>
                                        <span class="dl-amount" style="color:#dc2626;"><?php echo number_format($exhumeNoticeCount); ?></span>
                                    </li>
                                    <?php endif; ?>
                                </ul>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-xl-7 col-lg-6">
                <div class="dash-card h-100">
                    <div class="dash-card-header">
                        <h6 class="dash-card-title">
                            <i class="bi bi-graph-up-arrow"></i> Records Overview
                        </h6>
                        <span class="chart-live-badge">
                            <span class="chart-live-badge-dot"></span> LIVE · <?php echo $currentYear; ?>
                        </span>
                    </div>
                    <div class="dash-card-body">
                        <div style="height:168px;"><canvas id="monthlyRecordsChart"></canvas></div>
                    </div>
                </div>
            </div>

        </div><!-- /charts row 1 -->

        <!-- Charts Row 2: Monthly Payments + Collections by Type -->
        <div class="row g-3 mb-3" id="widgetChartsRow2">

            <div class="col-xl-7">
                <div class="dash-card h-100">
                    <div class="dash-card-header">
                        <h6 class="dash-card-title">
                            <i class="bi bi-graph-up"></i> Monthly Payments Collected
                        </h6>
                        <span class="chart-live-badge">
                            <span class="chart-live-badge-dot"></span> LIVE · <?php echo $currentYear; ?>
                        </span>
                    </div>
                    <div class="dash-card-body">
                        <div style="height:192px;"><canvas id="monthlyPaymentsChart"></canvas></div>
                    </div>
                </div>
            </div>

            <div class="col-xl-5">
                <div class="dash-card h-100">
                    <div class="dash-card-header">
                        <h6 class="dash-card-title">
                            <i class="bi bi-bar-chart-fill"></i> Collections by Type
                        </h6>
                        <span class="chart-live-badge">
                            <span class="chart-live-badge-dot"></span> LIVE
                        </span>
                    </div>
                    <div class="dash-card-body">
                        <div style="height:192px;"><canvas id="paymentTypeChart"></canvas></div>
                    </div>
                </div>
            </div>

        </div><!-- /charts row 2 -->

        <!-- Charts Row 3: Pull-Out Chart + Overdue Chart -->
        <div class="row g-3 mb-3" id="widgetPulloutOverdueCharts">

            <div class="col-xl-6">
                <div class="dash-card h-100">
                    <div class="dash-card-header">
                        <h6 class="dash-card-title" style="color:#0f172a;">
                            <i class="bi bi-x-octagon-fill" style="color:#1e293b;"></i> Pull-Out Records by Block
                        </h6>
                        <div class="d-flex align-items-center gap-2">
                            <span style="background:#1e293b;color:#a5b4fc;font-size:.63rem;font-weight:700;padding:2px 9px;border-radius:12px;border:1px solid #334155;">
                                ⚫ <?php echo $pulloutCount; ?> Total
                            </span>
                            <a href="all_records.php?status=FOR_PULLOUT" style="font-size:.7rem;color:#6366f1;font-weight:700;text-decoration:none;">View All →</a>
                        </div>
                    </div>
                    <div class="dash-card-body">
                        <?php if ($pulloutCount > 0): ?>
                        <div style="height:180px;"><canvas id="pulloutChart"></canvas></div>
                        <p class="chart-last-updated" id="pulloutChartUpdated">—</p>
                        <?php else: ?>
                        <div class="empty-state" style="padding:30px 16px;">
                            <i class="bi bi-shield-check" style="font-size:2.5rem;opacity:.2;color:#10b981;display:block;margin-bottom:10px;"></i>
                            <p style="font-size:.8rem;color:#64748b;font-weight:600;">No Pull-Out Records</p>
                            <p style="font-size:.72rem;color:#94a3b8;">All records have payments within 5 years.</p>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="col-xl-6">
                <div class="dash-card h-100">
                    <div class="dash-card-header">
                        <h6 class="dash-card-title" style="color:#0f172a;">
                            <i class="bi bi-exclamation-triangle-fill" style="color:#ef4444;"></i> Overdue Maintenance by Burial Month
                        </h6>
                        <div class="d-flex align-items-center gap-2">
                            <span style="background:#fee2e2;color:#991b1b;font-size:.63rem;font-weight:700;padding:2px 9px;border-radius:12px;border:1px solid #fca5a5;">
                                🔴 <?php echo $overdueCount; ?> Overdue
                            </span>
                            <a href="payments_history.php?status=Overdue" style="font-size:.7rem;color:#ef4444;font-weight:700;text-decoration:none;">View All →</a>
                        </div>
                    </div>
                    <div class="dash-card-body">
                        <?php if ($overdueCount > 0 || !empty($overdueData)): ?>
                        <div style="height:180px;"><canvas id="overdueChart"></canvas></div>
                        <p class="chart-last-updated" id="overdueChartUpdated">—</p>
                        <?php else: ?>
                        <div class="empty-state" style="padding:30px 16px;">
                            <i class="bi bi-calendar-check" style="font-size:2.5rem;opacity:.2;color:#10b981;display:block;margin-bottom:10px;"></i>
                            <p style="font-size:.8rem;color:#64748b;font-weight:600;">No Overdue Maintenance</p>
                            <p style="font-size:.72rem;color:#94a3b8;">All maintenance payments are up to date.</p>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

        </div><!-- /charts row 3 -->

        <!-- Charts Row 4: Daily Collections + Weekly Records -->
        <div class="row g-3 mb-3" id="widgetChartsRow3">

            <div class="col-xl-7">
                <div class="dash-card h-100">
                    <div class="dash-card-header">
                        <h6 class="dash-card-title">
                            <i class="bi bi-calendar-week-fill"></i> Daily Collections (Last 14 Days)
                        </h6>
                        <span class="chart-live-badge">
                            <span class="chart-live-badge-dot"></span> LIVE
                        </span>
                    </div>
                    <div class="dash-card-body">
                        <div style="height:168px;"><canvas id="dailyCollectionsChart"></canvas></div>
                        <p class="chart-last-updated" id="dailyChartUpdated">—</p>
                    </div>
                </div>
            </div>

            <div class="col-xl-5">
                <div class="dash-card h-100">
                    <div class="dash-card-header">
                        <h6 class="dash-card-title">
                            <i class="bi bi-bar-chart-steps"></i> Weekly Records Added
                        </h6>
                        <span class="chart-live-badge">
                            <span class="chart-live-badge-dot"></span> LIVE
                        </span>
                    </div>
                    <div class="dash-card-body">
                        <div style="height:168px;"><canvas id="weeklyRecordsChart"></canvas></div>
                        <p class="chart-last-updated" id="weeklyChartUpdated">—</p>
                    </div>
                </div>
            </div>

        </div><!-- /charts row 4 -->

        <!-- System Shortcuts -->
        <div class="dash-card mb-3" id="widgetShortcuts">
            <div class="dash-card-header">
                <h6 class="dash-card-title">
                    <i class="bi bi-lightning-charge-fill"></i> System Shortcuts
                </h6>
            </div>
            <div class="dash-card-body">
                <div class="shortcuts-grid">
                    <a href="add_records.php" class="shortcut-btn">
                        <div class="sh-icon ic-blue"><i class="bi bi-plus-circle-fill"></i></div>
                        Add Record
                    </a>
                    <a href="records.php" class="shortcut-btn">
                        <div class="sh-icon ic-indigo"><i class="bi bi-search"></i></div>
                        Search Records
                    </a>
                    <a href="payments_history.php" class="shortcut-btn">
                        <div class="sh-icon ic-green"><i class="bi bi-receipt"></i></div>
                        Payment History
                    </a>
                    <a href="manage_users.php" class="shortcut-btn">
                        <div class="sh-icon ic-purple"><i class="bi bi-people-fill"></i></div>
                        Staff Management
                    </a>
                    <a href="audit_logs.php" class="shortcut-btn">
                        <div class="sh-icon ic-amber"><i class="bi bi-journal-text"></i></div>
                        Audit Logs
                    </a>
                    <a href="settings.php" class="shortcut-btn">
                        <div class="sh-icon ic-teal"><i class="bi bi-gear-fill"></i></div>
                        System Settings
                    </a>
                </div>
            </div>
        </div>

        <!-- Recent Payments Table -->
        <div class="dash-card mb-3" id="widgetRecentPayments">
            <div class="dash-card-header">
                <h6 class="dash-card-title">
                    <i class="bi bi-clock-history"></i> Recent Payments
                </h6>
                <a href="payments_history.php" class="btn btn-xs btn-outline-primary">View All</a>
            </div>
            <div class="table-wrap">
                <table class="dash-table">
                    <thead>
                        <tr>
                            <th>Record</th>
                            <th>OR #</th>
                            <th>Type</th>
                            <th>Amount</th>
                            <th>Date</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!empty($recentPayments)) : ?>
                            <?php foreach ($recentPayments as $p) : ?>
                                <?php
                                $pStatus = strtolower($p['status'] ?? '');
                                $pillClass = match($pStatus) {
                                    'confirmed', 'paid' => 'pill-green',
                                    'verified'          => 'pill-blue',
                                    'approved'          => 'pill-blue',
                                    'pending'           => 'pill-amber',
                                    'rejected',
                                    'cancelled'         => 'pill-red',
                                    default             => 'pill-gray',
                                };
                                $pillLabel = match($pStatus) {
                                    'confirmed' => 'Confirmed',
                                    'paid'      => 'Paid',
                                    'verified'  => 'Verified',
                                    'approved'  => 'Approved',
                                    'pending'   => 'Pending',
                                    default     => ucfirst($p['status'] ?? 'Unknown'),
                                };
                                ?>
                                <tr>
                                    <td>
                                        <span class="record-code">
                                            <?php echo htmlspecialchars($p['record_code'] ?? ''); ?>
                                        </span>
                                        <div class="name-sub">
                                            <?php echo htmlspecialchars($p['deceased_name'] ?? ''); ?>
                                        </div>
                                    </td>
                                    <td>
                                        <code style="font-size:.72rem;color:#6366f1;background:#f0f4ff;padding:2px 7px;border-radius:5px;">
                                            <?php echo htmlspecialchars($p['or_number'] ?? '—'); ?>
                                        </code>
                                    </td>
                                    <td style="color:#111827;font-weight:500;">
                                        <?php echo htmlspecialchars($p['particulars'] ?? '—'); ?>
                                    </td>
                                    <td>
                                        <strong style="color:#059669;">
                                            ₱<?php echo number_format(floatval($p['amount'] ?? 0), 2); ?>
                                        </strong>
                                    </td>
                                    <td style="color:#64748b;">
                                        <?php echo !empty($p['date_paid'])
                                            ? date('M j, Y', strtotime($p['date_paid']))
                                            : '—'; ?>
                                    </td>
                                    <td>
                                        <span class="status-pill <?php echo $pillClass; ?>">
                                            <?php echo $pillLabel; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div style="display:flex;gap:4px;">
                                            <a href="payments_history.php?search=<?php echo urlencode($p['record_code'] ?? ''); ?>"
                                               class="btn btn-xs btn-outline-primary" title="View Record Payments"
                                               style="padding:3px 8px;font-size:.68rem;">
                                                <i class="bi bi-eye"></i>
                                            </a>
                                            <a href="add_payment.php?record_id=<?php echo (int)($p['record_id'] ?? 0); ?>"
                                               class="btn btn-xs btn-outline-success" title="Add Payment"
                                               style="padding:3px 8px;font-size:.68rem;">
                                                <i class="bi bi-plus-circle"></i>
                                            </a>
                                            <a href="print_receipt.php?record_id=<?php echo (int)($p['record_id'] ?? 0); ?>"
                                               class="btn btn-xs btn-outline-secondary" title="Print Receipt"
                                               target="_blank" style="padding:3px 8px;font-size:.68rem;">
                                                <i class="bi bi-printer"></i>
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else : ?>
                            <tr>
                                <td colspan="7" class="text-center py-4" style="color:#94a3b8;font-size:.8rem;">
                                    <i class="bi bi-inbox d-block mb-2 fs-3 opacity-25"></i>
                                    No payments yet
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div><!-- /recent payments -->

        <!-- Pending Verifications -->
        <?php if (!empty($pendingList)) : ?>
        <div class="dash-card mb-3" id="widgetPendingVerif">
            <div class="dash-card-header">
                <h6 class="dash-card-title" style="color:#b45309;">
                    <i class="bi bi-hourglass-split" style="color:#f59e0b;"></i>
                    Pending Verification
                    <span style="background:#fef3c7;color:#92400e;font-size:.65rem;font-weight:700;padding:2px 8px;border-radius:10px;">
                        <?php echo count($pendingList); ?>
                    </span>
                </h6>
                <a href="verify_payments.php" class="btn btn-xs btn-warning" style="font-weight:700;">Verify All</a>
            </div>
            <div class="table-wrap">
                <table class="dash-table">
                    <thead>
                        <tr>
                            <th>Record</th>
                            <th>OR #</th>
                            <th>Amount</th>
                            <th>Submitted</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pendingList as $p) : ?>
                            <tr>
                                <td>
                                    <span class="record-code">
                                        <?php echo htmlspecialchars($p['record_code'] ?? ''); ?>
                                    </span>
                                    <div class="name-sub">
                                        <?php echo htmlspecialchars($p['deceased_name'] ?? ''); ?>
                                    </div>
                                </td>
                                <td>
                                    <code style="font-size:.72rem;color:#64748b;">
                                        <?php echo htmlspecialchars($p['or_number'] ?? '—'); ?>
                                    </code>
                                </td>
                                <td>
                                    <strong style="color:#0f172a;">₱<?php echo number_format(floatval($p['amount'] ?? 0), 2); ?></strong>
                                </td>
                                <td style="color:#64748b;font-size:.75rem;">
                                    <?php echo !empty($p['created_at']) ? date('M j, Y', strtotime($p['created_at'])) : '—'; ?>
                                </td>
                                <td>
                                    <div style="display:flex;gap:4px;">
                                        <a href="verify_payments.php?id=<?php echo (int)$p['id']; ?>"
                                           class="btn btn-xs btn-warning" style="font-weight:700;">
                                            <i class="bi bi-patch-check me-1"></i>Verify
                                        </a>
                                        <a href="payments_history.php?search=<?php echo urlencode($p['record_code'] ?? ''); ?>"
                                           class="btn btn-xs btn-outline-primary" title="View Record">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

    </div><!-- /col-xl-9 -->

    <!-- RIGHT SIDEBAR (col-xl-3) -->
    <div class="col-xl-3">

        <!-- Quick Actions -->
        <div class="dash-card mb-3" id="widgetQuickActions">
            <div class="dash-card-header">
                <h6 class="dash-card-title"><i class="bi bi-lightning-fill"></i> Quick Actions</h6>
            </div>
            <div class="dash-card-body">
                <div class="quick-actions-list">
                    <a href="add_records.php" class="qa-btn">
                        <div class="qa-icon ic-blue"><i class="bi bi-plus-circle-fill"></i></div>
                        <span>Add New Record</span>
                        <i class="bi bi-chevron-right qa-arrow"></i>
                    </a>
                    <a href="verify_payments.php" class="qa-btn">
                        <div class="qa-icon ic-green"><i class="bi bi-patch-check-fill"></i></div>
                        <span>Verify Payment</span>
                        <i class="bi bi-chevron-right qa-arrow"></i>
                    </a>
                    <a href="payments_history.php?status=FOR_PULLOUT" class="qa-btn" style="<?php echo $pulloutCount > 0 ? 'border-color:#334155;background:#0f172a;color:#a5b4fc;' : ''; ?>">
                        <div class="qa-icon ic-dark"><i class="bi bi-x-octagon-fill"></i></div>
                        <span style="<?php echo $pulloutCount > 0 ? 'color:#a5b4fc;' : ''; ?>">
                            Pull-Out Records
                            <?php if ($pulloutCount > 0): ?>
                            <span style="background:#dc2626;color:#fff;font-size:.6rem;padding:1px 5px;border-radius:10px;margin-left:4px;"><?php echo $pulloutCount; ?></span>
                            <?php endif; ?>
                        </span>
                        <i class="bi bi-chevron-right qa-arrow"></i>
                    </a>
                    <a href="payments_history.php?status=Exhum" class="qa-btn" style="<?php echo $exhumeNoticeCount > 0 ? 'border-color:#fca5a5;background:#fff5f5;' : ''; ?>">
                        <div class="qa-icon ic-rose"><i class="bi bi-exclamation-octagon-fill"></i></div>
                        <span>Exhume Notices <?php if ($exhumeNoticeCount > 0): ?><span style="background:#dc2626;color:#fff;font-size:.6rem;padding:1px 5px;border-radius:10px;margin-left:4px;"><?php echo $exhumeNoticeCount; ?></span><?php endif; ?></span>
                        <i class="bi bi-chevron-right qa-arrow"></i>
                    </a>
                    <a href="reports.php" class="qa-btn">
                        <div class="qa-icon ic-indigo"><i class="bi bi-file-earmark-bar-graph-fill"></i></div>
                        <span>Generate Report</span>
                        <i class="bi bi-chevron-right qa-arrow"></i>
                    </a>
                    <a href="backup.php" class="qa-btn">
                        <div class="qa-icon ic-amber"><i class="bi bi-cloud-arrow-down-fill"></i></div>
                        <span>Backup Data</span>
                        <i class="bi bi-chevron-right qa-arrow"></i>
                    </a>
                    <a href="reminders.php" class="qa-btn">
                        <div class="qa-icon ic-rose"><i class="bi bi-bell-fill"></i></div>
                        <span>Send Reminder</span>
                        <i class="bi bi-chevron-right qa-arrow"></i>
                    </a>
                </div>
            </div>
        </div>

        <!-- Recent Activity -->
        <div class="dash-card mb-3" id="widgetActivity">
            <div class="dash-card-header">
                <h6 class="dash-card-title"><i class="bi bi-activity"></i> Recent Activity</h6>
                <a href="audit_logs.php" class="btn btn-xs btn-outline-secondary" style="font-size:.68rem;">View All</a>
            </div>
            <div class="dash-card-body" style="padding-top:6px;padding-bottom:6px;">
                <div class="activity-list">
                    <?php if (!empty($recentActivity)) : ?>
                        <?php foreach (array_slice($recentActivity, 0, 6) as $act) : ?>
                            <?php
                            $actType  = $act['type'] ?? 'info';
                            $dotClass = match($actType) {
                                'success' => 'ic-green',
                                'warning' => 'ic-amber',
                                'danger'  => 'ic-red',
                                default   => 'ic-indigo',
                            };
                            $dotIcon = match($actType) {
                                'success' => 'bi-check-circle-fill',
                                'warning' => 'bi-exclamation-triangle-fill',
                                'danger'  => 'bi-x-circle-fill',
                                default   => 'bi-info-circle-fill',
                            };
                            $actTime = !empty($act['created_at'])
                                ? human_time_diff(strtotime($act['created_at'])) . ' ago'
                                : '';
                            ?>
                            <div class="activity-item">
                                <div class="activity-dot <?php echo $dotClass; ?>">
                                    <i class="bi <?php echo $dotIcon; ?>" style="font-size:.68rem;"></i>
                                </div>
                                <div>
                                    <p class="activity-text">
                                        <?php echo htmlspecialchars($act['title'] ?? 'Activity'); ?>
                                    </p>
                                    <p class="activity-time"><?php echo $actTime; ?></p>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php else : ?>
                        <div class="activity-item">
                            <div class="activity-dot ic-indigo"><i class="bi bi-plus-circle-fill" style="font-size:.68rem;"></i></div>
                            <div><p class="activity-text">No recent activity</p><p class="activity-time">—</p></div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Upcoming Reminders -->
        <div class="dash-card" id="widgetReminders">
            <div class="dash-card-header">
                <h6 class="dash-card-title">
                    <i class="bi bi-calendar-check-fill"></i> Upcoming Reminders
                </h6>
                <a href="reminders.php" class="btn btn-xs btn-outline-secondary" style="font-size:.68rem;">View All</a>
            </div>
            <div class="dash-card-body">
                <div class="empty-state">
                    <i class="bi bi-calendar3"></i>
                    <p>No upcoming reminders<br><small style="color:#b0bec5;">You're all caught up!</small></p>
                </div>
            </div>
        </div>

    </div><!-- /col-xl-3 -->

</div><!-- /row -->

<!-- Page Footer -->
<div class="dash-footer">
    <span>© <?php echo date('Y'); ?> Cemetery Records Management System. All rights reserved.</span>
    <span>Version 2.0.0 &nbsp;<span class="online-dot"></span> Online</span>
</div>

<!-- SCRIPTS -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>

<script>
/* PHP → JS initial data */
const LABELS             = <?php echo json_encode($monthLabels,        JSON_THROW_ON_ERROR); ?>;
const DAILY_LABELS_INIT  = <?php echo json_encode($dailyLabels,        JSON_THROW_ON_ERROR); ?>;
const DAILY_DATA_INIT    = <?php echo json_encode($dailyData,          JSON_THROW_ON_ERROR); ?>;
const WEEKLY_LABELS_INIT = <?php echo json_encode($weeklyLabels,       JSON_THROW_ON_ERROR); ?>;
const WEEKLY_DATA_INIT   = <?php echo json_encode($weeklyData,         JSON_THROW_ON_ERROR); ?>;

const PULLOUT_BLOCK_LABELS_INIT = <?php echo json_encode($pulloutBlockLabels, JSON_THROW_ON_ERROR); ?>;
const PULLOUT_BLOCK_DATA_INIT   = <?php echo json_encode($pulloutBlockData,   JSON_THROW_ON_ERROR); ?>;

const OVERDUE_LABELS_INIT = <?php echo json_encode($overdueLabels, JSON_THROW_ON_ERROR); ?>;
const OVERDUE_DATA_INIT   = <?php echo json_encode($overdueData,   JSON_THROW_ON_ERROR); ?>;

let MONTHLY_PAYMENTS = <?php echo json_encode($monthlyPaymentData, JSON_THROW_ON_ERROR); ?>;
let MONTHLY_RECORDS  = <?php echo json_encode($monthlyRecordData,  JSON_THROW_ON_ERROR); ?>;
let TYPE_LABELS      = <?php echo json_encode($typeLabels,         JSON_THROW_ON_ERROR); ?>;
let TYPE_AMOUNTS     = <?php echo json_encode($typeAmounts,        JSON_THROW_ON_ERROR); ?>;
let PAID             = <?php echo (int)$paidCount; ?>;
let PARTIAL          = <?php echo (int)$partialCount; ?>;
let UNPAID           = <?php echo (int)$unpaidCount; ?>;
let PULLOUT          = <?php echo (int)$pulloutCount; ?>;
let OVERDUE_COUNT    = <?php echo (int)$overdueCount; ?>;
let EXHUME_NOTICE    = <?php echo (int)$exhumeNoticeCount; ?>;
let TOTAL_CLIENTS    = <?php echo (int)$totalClients; ?>;
let TOTAL_COLLECTED  = <?php echo floatval($totalCollected); ?>;

Chart.defaults.font.family = "'Inter', 'Plus Jakarta Sans', sans-serif";

/* Chart instances */
let chartPaymentStatus    = null;
let chartMonthlyPayments  = null;
let chartPaymentType      = null;
let chartMonthlyRecords   = null;
let chartDailyCollections = null;
let chartWeeklyRecords    = null;
let chartPullout          = null;
let chartOverdue          = null;

/* ── Donut: Payment Overview ── */
function initPaymentStatusChart() {
    const labels = ['Paid', 'Partial', 'Unpaid'];
    const data   = [PAID || 0.001, PARTIAL || 0.001, UNPAID || 0.001];
    const colors = ['#10b981', '#f59e0b', '#ef4444'];

    if (PULLOUT > 0) { labels.push('Pull-Out'); data.push(PULLOUT || 0.001); colors.push('#1e293b'); }
    if (EXHUME_NOTICE > 0) { labels.push('Exhume'); data.push(EXHUME_NOTICE || 0.001); colors.push('#dc2626'); }

    chartPaymentStatus = new Chart(document.getElementById('paymentStatusChart'), {
        type: 'doughnut',
        data: { labels, datasets: [{ data, backgroundColor: colors, borderWidth: 3, borderColor: '#fff', hoverBorderWidth: 3 }] },
        options: {
            responsive: true, maintainAspectRatio: false,
            plugins: { legend: { display: false }, tooltip: { callbacks: { label: ctx => ` ${ctx.label}: ${ctx.parsed} clients` } } },
            cutout: '70%'
        }
    });
}

/* ── Line: Monthly Payments ── */
function initMonthlyPaymentsChart() {
    chartMonthlyPayments = new Chart(document.getElementById('monthlyPaymentsChart'), {
        type: 'line',
        data: { labels: LABELS, datasets: [{ label: 'Payments Collected (₱)', data: MONTHLY_PAYMENTS, borderColor: '#6366f1', backgroundColor: 'rgba(99,102,241,.08)', fill: true, tension: 0.42, pointBackgroundColor: '#6366f1', pointBorderColor: '#fff', pointBorderWidth: 2, pointRadius: 4, pointHoverRadius: 6 }] },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, ticks: { callback: v => '₱'+(v>=1000?(v/1000).toFixed(0)+'k':v), font:{size:10}, color:'#94a3b8' }, grid: { color:'rgba(0,0,0,.04)', drawBorder:false } }, x: { ticks: { font:{size:10}, color:'#94a3b8' }, grid: { display:false } } } }
    });
}

/* ── Bar: Collections by Type ── */
function initPaymentTypeChart() {
    const typeColors = { 'Maintenance Fee':'#f59e0b', 'Exhume':'#dc2626', 'Penalty Fee (25%)':'#f97316', 'New Niche':'#6366f1' };
    const bgColors = TYPE_LABELS.length ? TYPE_LABELS.map(l => typeColors[l] || '#8b5cf6') : ['#6366f1'];
    chartPaymentType = new Chart(document.getElementById('paymentTypeChart'), {
        type: 'bar',
        data: { labels: TYPE_LABELS.length ? TYPE_LABELS : ['No Data'], datasets: [{ label: 'Amount (₱)', data: TYPE_AMOUNTS.length ? TYPE_AMOUNTS : [0], backgroundColor: bgColors, borderRadius: 8, borderSkipped: false }] },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false }, tooltip: { callbacks: { label: ctx => ` ₱${Number(ctx.parsed.y).toLocaleString('en-PH',{minimumFractionDigits:2})}` } } }, scales: { y: { beginAtZero: true, ticks: { callback: v => '₱'+(v>=1000?(v/1000).toFixed(0)+'k':v), font:{size:10}, color:'#94a3b8' }, grid: { color:'rgba(0,0,0,.04)', drawBorder:false } }, x: { ticks: { font:{size:10}, color:'#94a3b8' }, grid: { display:false } } } }
    });
}

/* ── Line: Monthly Records ── */
function initMonthlyRecordsChart() {
    chartMonthlyRecords = new Chart(document.getElementById('monthlyRecordsChart'), {
        type: 'line',
        data: { labels: LABELS, datasets: [{ label: 'Records Added', data: MONTHLY_RECORDS, borderColor: '#3b82f6', backgroundColor: 'rgba(59,130,246,.07)', fill: true, tension: 0.4, pointBackgroundColor: '#3b82f6', pointBorderColor: '#fff', pointBorderWidth: 2, pointRadius: 3.5, pointHoverRadius: 5.5 }] },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, ticks: { precision:0, font:{size:10}, color:'#94a3b8' }, grid: { color:'rgba(0,0,0,.04)', drawBorder:false } }, x: { ticks: { font:{size:10}, color:'#94a3b8' }, grid: { display:false } } } }
    });
}

/* ── Bar: Daily Collections ── */
function initDailyCollectionsChart() {
    chartDailyCollections = new Chart(document.getElementById('dailyCollectionsChart'), {
        type: 'bar',
        data: { labels: DAILY_LABELS_INIT, datasets: [{ label: 'Daily Collected (₱)', data: DAILY_DATA_INIT, backgroundColor: DAILY_DATA_INIT.map((v,i) => i===DAILY_DATA_INIT.length-1?'#6366f1':'rgba(99,102,241,.25)'), borderRadius: 6, borderSkipped: false, hoverBackgroundColor: '#6366f1' }] },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, ticks: { callback: v => '₱'+(v>=1000?(v/1000).toFixed(0)+'k':v), font:{size:10}, color:'#94a3b8' }, grid: { color:'rgba(0,0,0,.04)', drawBorder:false } }, x: { ticks: { font:{size:9.5}, color:'#94a3b8', maxRotation:45 }, grid: { display:false } } } }
    });
}

/* ── Bar: Weekly Records ── */
function initWeeklyRecordsChart() {
    chartWeeklyRecords = new Chart(document.getElementById('weeklyRecordsChart'), {
        type: 'bar',
        data: { labels: WEEKLY_LABELS_INIT.length?WEEKLY_LABELS_INIT:['No Data'], datasets: [{ label: 'Records Added', data: WEEKLY_DATA_INIT.length?WEEKLY_DATA_INIT:[0], backgroundColor: 'rgba(59,130,246,.28)', borderColor: '#3b82f6', borderWidth: 1.5, borderRadius: 6, borderSkipped: false, hoverBackgroundColor: '#3b82f6' }] },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, ticks: { precision:0, font:{size:10}, color:'#94a3b8' }, grid: { color:'rgba(0,0,0,.04)', drawBorder:false } }, x: { ticks: { font:{size:10}, color:'#94a3b8' }, grid: { display:false } } } }
    });
}

/* ── Bar: Pull-Out by Block ── */
function initPulloutChart() {
    const el = document.getElementById('pulloutChart');
    if (!el) return;
    let labels = PULLOUT_BLOCK_LABELS_INIT.length ? PULLOUT_BLOCK_LABELS_INIT : ['Pull-Out Records'];
    let data   = PULLOUT_BLOCK_DATA_INIT.length   ? PULLOUT_BLOCK_DATA_INIT   : [PULLOUT || 0];
    if (!labels.length || data.every(v => v === 0)) return;
    chartPullout = new Chart(el, {
        type: 'bar',
        data: { labels, datasets: [{ label: 'Pull-Out Records', data, backgroundColor: data.map(() => 'rgba(30,41,59,.85)'), borderColor: '#334155', borderWidth: 1, borderRadius: 7, borderSkipped: false, hoverBackgroundColor: '#0f172a' }] },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false }, tooltip: { callbacks: { label: ctx => ` ${ctx.parsed.y} pull-out record${ctx.parsed.y!==1?'s':''}`, title: ctx => ctx[0].label } } }, scales: { y: { beginAtZero: true, ticks: { precision:0, font:{size:10}, color:'#94a3b8' }, grid: { color:'rgba(0,0,0,.04)', drawBorder:false } }, x: { ticks: { font:{size:9.5}, color:'#94a3b8' }, grid: { display:false } } }, onClick: () => { window.location.href='payments_history.php?status=FOR_PULLOUT'; } }
    });
}

/* ── Bar: Overdue Maintenance ── */
function initOverdueChart() {
    const el = document.getElementById('overdueChart');
    if (!el || !OVERDUE_LABELS_INIT.length) return;
    chartOverdue = new Chart(el, {
        type: 'bar',
        data: { labels: OVERDUE_LABELS_INIT, datasets: [{ label: 'Overdue Records', data: OVERDUE_DATA_INIT, backgroundColor: OVERDUE_DATA_INIT.map((v,i) => i===OVERDUE_DATA_INIT.length-1?'#ef4444':'rgba(239,68,68,.3)'), borderColor: '#ef4444', borderWidth: 1, borderRadius: 7, borderSkipped: false, hoverBackgroundColor: '#dc2626' }] },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false }, tooltip: { callbacks: { label: ctx => ` ${ctx.parsed.y} overdue record${ctx.parsed.y!==1?'s':''}` } } }, scales: { y: { beginAtZero: true, ticks: { precision:0, font:{size:10}, color:'#94a3b8' }, grid: { color:'rgba(0,0,0,.04)', drawBorder:false } }, x: { ticks: { font:{size:10}, color:'#94a3b8' }, grid: { display:false } } }, onClick: () => { window.location.href='payments_history.php?status=Overdue'; } }
    });
}

/* Mini Sparklines */
function renderSparkline(id, color, data) {
    const el = document.getElementById(id);
    if (!el) return;
    new Chart(el, { type:'line', data:{ labels:new Array(data.length).fill(''), datasets:[{data, borderColor:color, backgroundColor:color+'22', fill:true, tension:0.4, pointRadius:0, borderWidth:1.8}] }, options:{ responsive:false, animation:false, plugins:{legend:{display:false},tooltip:{enabled:false}}, scales:{x:{display:false},y:{display:false,beginAtZero:true}} } });
}

renderSparkline('miniChart1','#3b82f6',[2,3,5,4,6,5,<?php echo (int)$totalRecords; ?>]);
renderSparkline('miniChart2','#10b981',[1,2,3,2,4,3,<?php echo (int)$paidCount; ?>]);
renderSparkline('miniChart3','#f59e0b',[0,1,0,2,1,0,<?php echo (int)$partialCount; ?>]);
renderSparkline('miniChart4','#ef4444',[3,2,1,2,1,0,<?php echo (int)$unpaidCount; ?>]);
renderSparkline('miniChart5','#8b5cf6',[0,1,2,1,3,2,<?php echo min(round($totalExcluded/1000),10); ?>]);
renderSparkline('miniChart6','#f59e0b',[1,0,2,1,0,1,<?php echo (int)$pendingPayments; ?>]);
renderSparkline('miniChart7','#1e293b',[0,0,1,0,1,1,<?php echo (int)$pulloutCount; ?>]);
renderSparkline('miniChart8','#dc2626',[0,1,0,1,0,1,<?php echo (int)$exhumeNoticeCount; ?>]);

initPaymentStatusChart();
initMonthlyPaymentsChart();
initPaymentTypeChart();
initMonthlyRecordsChart();
initDailyCollectionsChart();
initWeeklyRecordsChart();
initPulloutChart();
initOverdueChart();

/* ════════════════════════════════
   NOTIFICATION BELL — AJAX URL FIX
   Point liveNotif to dashboard.php so nb_* actions are handled
   by the dashboard AJAX block (which runs before output starts).
═════════════════════════════════ */
// Override the AJAX URL used by liveNotif (defined in header.php)
// This must run AFTER header.php's script block has defined liveNotif,
// so we patch it here by redefining the internal AJAX_URL via a 
// wrapper on DOMContentLoaded (header.php calls liveNotif.init() on DOMContentLoaded too).
// We simply ensure the notif bell uses THIS page (dashboard.php) as its endpoint.
document.addEventListener('DOMContentLoaded', function() {
    // Patch: redirect nb_* AJAX calls to dashboard.php
    // liveNotif._ajaxUrl is the internal var; we inject a global override
    window.__nbAjaxBase = window.location.pathname; // e.g. /admin/dashboard.php
});

/* ════════════════════════════════
   LIVE CHART DATA — polls every 60s
═════════════════════════════════ */
function liveUpdateCharts() {
    fetch('?ajax=live_chart_data')
        .then(r => r.json())
        .then(d => {
            const now = new Date().toLocaleTimeString('en-PH', {hour:'2-digit',minute:'2-digit'});

            if (chartMonthlyPayments) { chartMonthlyPayments.data.datasets[0].data = d.monthly_payments; chartMonthlyPayments.update('none'); }
            if (chartMonthlyRecords)  { chartMonthlyRecords.data.datasets[0].data  = d.monthly_records;  chartMonthlyRecords.update('none'); }

            if (chartPaymentStatus) {
                const labels = ['Paid','Partial','Unpaid'];
                const data   = [d.paid_count||0.001, d.partial_count||0.001, d.unpaid_count||0.001];
                const colors = ['#10b981','#f59e0b','#ef4444'];
                if ((d.pullout_count||0)>0) { labels.push('Pull-Out'); data.push(d.pullout_count||0.001); colors.push('#1e293b'); }
                if ((d.exhume_notice_count||0)>0) { labels.push('Exhume'); data.push(d.exhume_notice_count||0.001); colors.push('#dc2626'); }
                chartPaymentStatus.data.labels = labels;
                chartPaymentStatus.data.datasets[0].data = data;
                chartPaymentStatus.data.datasets[0].backgroundColor = colors;
                chartPaymentStatus.update('none');
            }

            const totalC    = d.total_clients||1;
            const paidPct   = Math.round((d.paid_count/totalC)*100);
            const partPct   = Math.round((d.partial_count/totalC)*100);
            const unpaidPct = Math.round((d.unpaid_count/totalC)*100);
            const pullPct   = Math.round(((d.pullout_count||0)/totalC)*100);

            const ctr = document.getElementById('donutCenterPct');
            if (ctr) ctr.textContent = paidPct+'%';
            const setEl = (id,val)=>{ const e=document.getElementById(id); if(e) e.textContent=val; };
            setEl('legendPaidPct',    paidPct+'%');
            setEl('legendPartialPct', partPct+'%');
            setEl('legendUnpaidPct',  unpaidPct+'%');
            setEl('legendPulloutPct', pullPct+'%');
            const lpamt=document.getElementById('legendPaidAmt'); if(lpamt) lpamt.textContent='₱'+Number(d.total_collected).toLocaleString('en-PH',{maximumFractionDigits:0});
            const partAmt=document.getElementById('legendPartialAmt'); if(partAmt) partAmt.textContent=(d.partial_count||0).toLocaleString();
            const unpaidAmt=document.getElementById('legendUnpaidAmt'); if(unpaidAmt) unpaidAmt.textContent=(d.unpaid_count||0).toLocaleString();

            if (chartPaymentType && d.type_labels && d.type_labels.length) {
                const tc={'Maintenance Fee':'#f59e0b','Exhume':'#dc2626','Penalty Fee (25%)':'#f97316','New Niche':'#6366f1'};
                chartPaymentType.data.labels = d.type_labels;
                chartPaymentType.data.datasets[0].data = d.type_amounts;
                chartPaymentType.data.datasets[0].backgroundColor = d.type_labels.map(l=>tc[l]||'#8b5cf6');
                chartPaymentType.update('none');
            }

            if (chartDailyCollections && d.daily_labels && d.daily_labels.length) {
                chartDailyCollections.data.labels = d.daily_labels;
                chartDailyCollections.data.datasets[0].data = d.daily_data;
                chartDailyCollections.data.datasets[0].backgroundColor = d.daily_data.map((v,i)=>i===d.daily_data.length-1?'#6366f1':'rgba(99,102,241,.25)');
                chartDailyCollections.update('none');
            }
            const dailyUpEl=document.getElementById('dailyChartUpdated'); if(dailyUpEl) dailyUpEl.textContent='Last updated: '+now;

            if (chartWeeklyRecords && d.weekly_labels && d.weekly_labels.length) {
                chartWeeklyRecords.data.labels = d.weekly_labels;
                chartWeeklyRecords.data.datasets[0].data = d.weekly_data;
                chartWeeklyRecords.update('none');
            }
            const weeklyUpEl=document.getElementById('weeklyChartUpdated'); if(weeklyUpEl) weeklyUpEl.textContent='Last updated: '+now;

            const pulloutLabels=(d.pullout_block_labels&&d.pullout_block_labels.length)?d.pullout_block_labels:((d.pullout_count||0)>0?['Pull-Out Records']:[]);
            const pulloutData=(d.pullout_block_data&&d.pullout_block_data.length)?d.pullout_block_data:((d.pullout_count||0)>0?[d.pullout_count]:[]);
            if (pulloutLabels.length) {
                if (chartPullout) { chartPullout.data.labels=pulloutLabels; chartPullout.data.datasets[0].data=pulloutData; chartPullout.data.datasets[0].backgroundColor=pulloutData.map(()=>'rgba(30,41,59,.85)'); chartPullout.update('none'); }
                const el=document.getElementById('pulloutChartUpdated'); if(el) el.textContent='Last updated: '+now;
            }

            if (d.overdue_month_labels && d.overdue_month_labels.length) {
                if (!chartOverdue) { OVERDUE_LABELS_INIT.splice(0); d.overdue_month_labels.forEach(l=>OVERDUE_LABELS_INIT.push(l)); OVERDUE_DATA_INIT.splice(0); d.overdue_month_data.forEach(v=>OVERDUE_DATA_INIT.push(v)); initOverdueChart(); }
                else { chartOverdue.data.labels=d.overdue_month_labels; chartOverdue.data.datasets[0].data=d.overdue_month_data; chartOverdue.data.datasets[0].backgroundColor=d.overdue_month_data.map((v,i)=>i===d.overdue_month_data.length-1?'#ef4444':'rgba(239,68,68,.3)'); chartOverdue.update('none'); }
                const overdueUpEl=document.getElementById('overdueChartUpdated'); if(overdueUpEl) overdueUpEl.textContent='Last updated: '+now;
            }

            const setEl2=(id,val)=>{ const e=document.getElementById(id); if(e) e.textContent=val; };
            setEl2('liveStatTotalRecords',(d.total_clients||0).toLocaleString());
            setEl2('liveStatPaid',        (d.paid_count||0).toLocaleString());
            setEl2('liveStatPartial',     (d.partial_count||0).toLocaleString());
            setEl2('liveStatUnpaid',      (d.unpaid_count||0).toLocaleString());
            setEl2('liveStatPaidPct',     paidPct+'% of total');
            setEl2('liveStatPartialPct',  partPct+'% of total');
            setEl2('liveStatUnpaidPct',   unpaidPct+'% of total');
            setEl2('liveStatPending',     (d.pending_count||0).toLocaleString());
            setEl2('liveStatPendingSub',  (d.pending_count||0)>0?'Requires attention':'All clear');
            setEl2('liveStatPullout',     (d.pullout_count||0).toLocaleString());
            setEl2('liveStatPulloutSub',  (d.pullout_count||0)>0?'⚫ 5+ years no payment':'No pull-outs');
            setEl2('liveStatExhume',      (d.exhume_notice_count||0).toLocaleString());
            const exhumeSub = document.getElementById('liveStatExhumeSub');
            if (exhumeSub) exhumeSub.innerHTML = (d.exhume_notice_count||0)>0
                ? `⚰ ${d.exhume_unpaid_count||0} with fee due${(d.exhume_unpaid_count||0)>0?' · <span style="color:#fff;background:#dc2626;font-size:.62rem;padding:1px 5px;border-radius:4px;font-weight:700;">UNPAID</span>':''}`
                : 'No notices';
        })
        .catch(console.error);
}

liveUpdateCharts();
setInterval(liveUpdateCharts, 60000);

/* ════════════════════════════════
   PAYMENT MONITORING SYSTEM
═════════════════════════════════ */
let monitorData   = [];
let monitorFilter = 'all';

function runPaymentMonitor() {
    const btn = document.getElementById('monRefreshBtn');
    if (btn) btn.classList.add('spinning');
    fetch('?ajax=payment_monitor')
        .then(r => r.json())
        .then(d => {
            monitorData = d.alerts || [];
            const setEl=(id,val)=>{const e=document.getElementById(id);if(e)e.textContent=val;};
            setEl('monDueCount',    d.due_count);
            setEl('monODCount',     d.od_count);
            setEl('monPOCount',     d.po_count);
            setEl('tabBadgeAll',    d.total);
            setEl('tabBadgeDue',    d.due_count);
            setEl('tabBadgeOverdue',d.od_count);
            setEl('tabBadgePullout',d.po_count);
            setEl('monLastUpdated', 'Updated: '+(d.timestamp||'—'));
            if(btn) btn.classList.remove('spinning');
        })
        .catch(()=>{ if(btn) btn.classList.remove('spinning'); });
}

runPaymentMonitor();
setInterval(runPaymentMonitor, 120000);

/* ════════════════════════════════
   GLOBAL SEARCH
═════════════════════════════════ */
let searchDebounce = null;
let searchActive   = -1;

function openSearch() {
    document.getElementById('searchOverlay').classList.add('show');
    setTimeout(()=>document.getElementById('searchModalInput').focus(), 80);
    document.body.style.overflow = 'hidden';
}

function closeSearch() {
    document.getElementById('searchOverlay').classList.remove('show');
    document.getElementById('searchModalInput').value = '';
    document.getElementById('searchResults').innerHTML = `<div class="search-results-empty"><i class="bi bi-search"></i>Start typing to search records and payments…</div>`;
    searchActive = -1;
    document.body.style.overflow = '';
}

document.addEventListener('keydown', function(e) {
    if ((e.ctrlKey||e.metaKey) && e.key==='k') { e.preventDefault(); openSearch(); }
    if (e.key==='Escape') {
        if (document.getElementById('searchOverlay').classList.contains('show')) closeSearch();
        if (document.getElementById('customizeModalBackdrop').classList.contains('show')) closeCustomizeModal();
    }
    if (document.getElementById('searchOverlay').classList.contains('show')) navigateSearchResults(e);
});

document.addEventListener('DOMContentLoaded', function() {
    const headerSearch = document.getElementById('globalSearch');
    if (headerSearch) {
        headerSearch.addEventListener('focus', function(e){ e.preventDefault(); this.blur(); openSearch(); });
        headerSearch.addEventListener('click', function(e){ e.preventDefault(); openSearch(); });
    }
});

document.getElementById('searchOverlay').addEventListener('click', function(e){ if(e.target===this) closeSearch(); });

document.getElementById('searchModalInput').addEventListener('input', function() {
    const q = this.value.trim();
    clearTimeout(searchDebounce);
    if (q.length < 2) {
        document.getElementById('searchResults').innerHTML = `<div class="search-results-empty"><i class="bi bi-search"></i>Start typing to search records and payments…</div>`;
        return;
    }
    document.getElementById('searchResults').innerHTML = `<div class="search-results-empty"><i class="bi bi-arrow-repeat" style="animation:spin .7s linear infinite;"></i>Searching…</div>`;
    searchDebounce = setTimeout(()=>doSearch(q), 280);
});

function doSearch(q) {
    fetch('?ajax=search&q='+encodeURIComponent(q))
        .then(r=>r.json())
        .then(data=>{
            const res=data.results||[];
            const el=document.getElementById('searchResults');
            if (!res.length) { el.innerHTML=`<div class="search-results-empty"><i class="bi bi-inbox"></i>No results found for "<strong>${escHtml(q)}</strong>"</div>`; return; }
            el.innerHTML=res.map((r,i)=>`<a href="${r.url}" class="search-result-item" data-index="${i}"><div class="search-result-icon ${r.type==='record'?'ic-indigo':'ic-green'}"><i class="bi ${r.type==='record'?'bi-folder2-open':'bi-receipt'}"></i></div><div><div class="search-result-label">${r.label}</div><div class="search-result-sub">${r.sub}</div></div></a>`).join('');
            searchActive=-1;
        })
        .catch(()=>{ document.getElementById('searchResults').innerHTML=`<div class="search-results-empty"><i class="bi bi-exclamation-triangle"></i>Search error. Please try again.</div>`; });
}

function navigateSearchResults(e) {
    const items=document.querySelectorAll('.search-result-item');
    if (!items.length) return;
    if (e.key==='ArrowDown') { e.preventDefault(); searchActive=Math.min(searchActive+1,items.length-1); }
    else if (e.key==='ArrowUp') { e.preventDefault(); searchActive=Math.max(searchActive-1,0); }
    else if (e.key==='Enter'&&searchActive>=0) { items[searchActive].click(); return; }
    items.forEach((el,i)=>el.classList.toggle('active',i===searchActive));
    if (searchActive>=0) items[searchActive].scrollIntoView({block:'nearest'});
}

function escHtml(s){ return s.replace(/[&<>"']/g,m=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m])); }

const spinStyle=document.createElement('style');
spinStyle.textContent='@keyframes spin{from{transform:rotate(0deg)}to{transform:rotate(360deg)}}';
document.head.appendChild(spinStyle);

/* ════════════════════════════════
   NOTIFICATION HELPERS (legacy)
═════════════════════════════════ */
function markRead(id, el) {
    fetch('?ajax=mark_read&id='+id).then(r=>r.json()).then(data=>{ if(data.success){ el.classList.remove('unread'); updateBadgeCount(-1); } }).catch(console.error);
}

function markAllRead() {
    fetch('?ajax=mark_all_read').then(r=>r.json()).then(data=>{ if(data.success){ document.querySelectorAll('.notif-dd-item.unread').forEach(el=>el.classList.remove('unread')); const badge=document.getElementById('notifBadge'); if(badge) badge.style.display='none'; } }).catch(console.error);
}

function updateBadgeCount(delta) {
    const badge=document.getElementById('notifBadge');
    if (!badge) return;
    let count=parseInt(badge.textContent,10)||0;
    count=Math.max(0,count+delta);
    if (count===0){badge.style.display='none';}
    else{badge.style.display='flex';badge.textContent=count>99?'99+':count;}
}

function refreshNotifications() {
    fetch('?ajax=notif_count').then(r=>r.json()).then(data=>{ const badge=document.getElementById('notifBadge'); if(badge){ if(data.count>0){badge.style.display='flex';badge.textContent=data.count>99?'99+':data.count;}else{badge.style.display='none';} } }).catch(console.error);
}

/* ════════════════════════════════
   CUSTOMIZE DASHBOARD
═════════════════════════════════ */
const WIDGETS=[
    {id:'widgetStatRow1',             label:'Stats Row 1 (Records / Paid / Partial / Unpaid)',      icon:'bi-grid-1x2-fill'},
    {id:'widgetStatRow2',             label:'Stats Row 2 (Excluded / Pending / Pull-Out / Exhume)', icon:'bi-grid-1x2'},
    {id:'widgetChartsRow1',           label:'Charts: Payment Overview & Records',                   icon:'bi-pie-chart-fill'},
    {id:'widgetChartsRow2',           label:'Charts: Monthly Payments & Collections by Type',       icon:'bi-graph-up'},
    {id:'widgetPulloutOverdueCharts', label:'Charts: Pull-Out & Overdue Monitoring',                icon:'bi-exclamation-triangle-fill'},
    {id:'widgetChartsRow3',           label:'Charts: Daily Collections & Weekly Records',           icon:'bi-calendar-week-fill'},
    {id:'widgetShortcuts',            label:'System Shortcuts',                                     icon:'bi-lightning-charge-fill'},
    {id:'widgetRecentPayments',       label:'Recent Payments Table',                                icon:'bi-clock-history'},
    {id:'widgetQuickActions',         label:'Quick Actions (Sidebar)',                              icon:'bi-lightning-fill'},
    {id:'widgetActivity',             label:'Recent Activity (Sidebar)',                            icon:'bi-activity'},
    {id:'widgetReminders',            label:'Upcoming Reminders (Sidebar)',                         icon:'bi-calendar-check-fill'},
];

function loadWidgetPrefs(){ try{return JSON.parse(localStorage.getItem('dashWidgets')||'{}')}catch{return{}} }
function applyWidgetPrefs(){ const prefs=loadWidgetPrefs(); WIDGETS.forEach(w=>{ const el=document.getElementById(w.id); if(!el)return; el.style.display=prefs[w.id]!==false?'':'none'; }); }
function renderCustomizeList(){ const prefs=loadWidgetPrefs(); const list=document.getElementById('widgetToggleList'); if(!list)return; list.innerHTML=WIDGETS.map(w=>{ const on=prefs[w.id]!==false; return `<div class="widget-toggle-item ${on?'active':''}" onclick="toggleWidget('${w.id}',this)"><span class="widget-toggle-label"><i class="bi ${w.icon}"></i>${w.label}</span><div class="toggle-switch ${on?'on':''}" id="ts_${w.id}"></div></div>`; }).join(''); }
function toggleWidget(id,itemEl){ const ts=document.getElementById('ts_'+id); const isOn=ts.classList.contains('on'); ts.classList.toggle('on',!isOn); itemEl.classList.toggle('active',!isOn); }
function saveCustomize(){ const prefs={}; WIDGETS.forEach(w=>{ const ts=document.getElementById('ts_'+w.id); prefs[w.id]=ts?ts.classList.contains('on'):true; }); localStorage.setItem('dashWidgets',JSON.stringify(prefs)); applyWidgetPrefs(); closeCustomizeModal(); showToast('Dashboard preferences saved!','success'); }
function resetCustomize(){ localStorage.removeItem('dashWidgets'); WIDGETS.forEach(w=>{ const ts=document.getElementById('ts_'+w.id); const item=ts?ts.closest('.widget-toggle-item'):null; if(ts)ts.classList.add('on'); if(item)item.classList.add('active'); }); }
function openCustomizeModal(){ renderCustomizeList(); document.getElementById('customizeModalBackdrop').classList.add('show'); document.body.style.overflow='hidden'; }
function closeCustomizeModal(){ document.getElementById('customizeModalBackdrop').classList.remove('show'); document.body.style.overflow=''; }

document.getElementById('customizeModalBackdrop').addEventListener('click',function(e){ if(e.target===this)closeCustomizeModal(); });
applyWidgetPrefs();

/* TOAST */
let toastTimer=null;
function showToast(msg,type='success'){ const toast=document.getElementById('dashToast'); const icon=document.getElementById('toastIcon'); const msgEl=document.getElementById('toastMsg'); const icons={success:'✅',error:'❌',info:'ℹ️'}; toast.className='dash-toast toast-'+type; icon.textContent=icons[type]||'✅'; msgEl.textContent=msg; toast.classList.add('show'); clearTimeout(toastTimer); toastTimer=setTimeout(()=>toast.classList.remove('show'),3200); }
</script>

<div id="sidebarOverlay" style="display:block !important;opacity:0;pointer-events:none;position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:999;transition:opacity .25s;"></div>
<style>#sidebarOverlay.show{opacity:1 !important;pointer-events:auto !important;}</style>

<?php include __DIR__ . '/../templates/footer.php'; ?>