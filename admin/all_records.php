<?php
/**
 * Admin — All Records (Complete View)
 *
 * ══════════════════════════════════════════════════════════════════════
 * Shows ALL cemetery records regardless of status:
 *   • Active (niche_5yr / annual_3yr)
 *   • Archived / Locked
 *   • Delinquent (flagged for Columbarium Transfer)
 *   • Paid
 *
 * This is a READ-ONLY overview. For workflow actions (flag, archive,
 * send reminders) use records.php or payments_history.php.
 *
 * LGU MONITORING RULES (display only — no actions here):
 * RULE 1 — payment_mode = niche_5yr  → 5 yrs from burial_date
 * RULE 2 — payment_mode = annual_3yr → annual cycle, up to 3 yrs
 * RULE 3 — No penalties / interest, ever.
 * ══════════════════════════════════════════════════════════════════════
 */

require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/constants.php';

requireAdmin();

$pageTitle       = 'All Records';
$pageDescription = 'Complete view of every cemetery record across all statuses.';

global $db;

// ══════════════════════════════════════════════════════════════════════
// LGU POLICY CONSTANTS
// ══════════════════════════════════════════════════════════════════════
if (!defined('LGU_NICHE_5YR_YEARS'))      define('LGU_NICHE_5YR_YEARS', 5);
if (!defined('LGU_ANNUAL_NOTIFY_YEARS'))  define('LGU_ANNUAL_NOTIFY_YEARS', 1);
if (!defined('LGU_ANNUAL_WARNING_YEARS')) define('LGU_ANNUAL_WARNING_YEARS', 2);
if (!defined('LGU_ANNUAL_OVERDUE_YEARS')) define('LGU_ANNUAL_OVERDUE_YEARS', 3);

// ══════════════════════════════════════════════════════════════════════
// SHARED MONITORING ENGINE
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
                if ($yearsOverdue < LGU_ANNUAL_NOTIFY_YEARS)       $out['monitoring_status'] = 'notification';
                elseif ($yearsOverdue < LGU_ANNUAL_WARNING_YEARS)  $out['monitoring_status'] = 'warning';
                elseif ($yearsOverdue < LGU_ANNUAL_OVERDUE_YEARS)  $out['monitoring_status'] = 'overdue';
                else                                                 $out['monitoring_status'] = 'delinquent';
            }
        } else {
            $anchor = $rec['burial_date'] ?? null;
            $out['anchor_label'] = 'Burial Date';
            $out['anchor_date']  = $anchor;
            $hasPayment = floatval($rec['total_paid'] ?? 0) > 0;
            $nicheDue   = floatval($rec['niche_due'] ?? 0);
            if ($hasPayment) {
                $out['monitoring_status'] = ($nicheDue > 0 && floatval($rec['total_paid']) >= $nicheDue)
                    ? 'paid' : 'active';
            } elseif (empty($anchor)) {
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
// QUERY PARAMS
// ══════════════════════════════════════════════════════════════════════
$search        = sanitize($_GET['search']   ?? '');
$statusFilter  = sanitize($_GET['status']   ?? '');
$letterFilter  = sanitize($_GET['letter']   ?? '');
$typeFilter    = sanitize($_GET['type']     ?? ''); // all | active | archived | delinquent
$page          = max(1, (int)($_GET['page'] ?? 1));
$limit         = 30;
$offset        = ($page - 1) * $limit;

if (!empty($letterFilter)) {
    $l = strtoupper(trim($letterFilter));
    $letterFilter = (strlen($l) === 1 && $l >= 'A' && $l <= 'Z') ? $l : '';
}

// ══════════════════════════════════════════════════════════════════════
// SUMMARY COUNTS (all records, no filter)
// ══════════════════════════════════════════════════════════════════════
$db->query("SELECT
    COUNT(*)                                                          AS total_all,
    SUM(CASE WHEN is_locked = 0 AND is_delinquent = 0
             AND UPPER(TRIM(status)) <> 'DELINQUENT' THEN 1 ELSE 0 END) AS total_active,
    SUM(CASE WHEN is_locked = 1 THEN 1 ELSE 0 END)                   AS total_archived,
    SUM(CASE WHEN (is_delinquent = 1 OR UPPER(TRIM(status)) = 'DELINQUENT')
             AND is_locked = 0 THEN 1 ELSE 0 END)                    AS total_delinquent
FROM cemetery_records");
$counts = $db->single();
$totalAll        = (int)($counts['total_all']        ?? 0);
$totalActive     = (int)($counts['total_active']     ?? 0);
$totalArchived   = (int)($counts['total_archived']   ?? 0);
$totalDelinquent = (int)($counts['total_delinquent'] ?? 0);

// ══════════════════════════════════════════════════════════════════════
// WHERE CLAUSES — respects type filter
// ══════════════════════════════════════════════════════════════════════
$whereClauses = ['1=1'];
$params       = [];

// Type filter
switch ($typeFilter) {
    case 'active':
        $whereClauses[] = 'cr.is_locked = 0';
        $whereClauses[] = 'cr.is_delinquent = 0';
        $whereClauses[] = "UPPER(TRIM(cr.status)) <> 'DELINQUENT'";
        break;
    case 'archived':
        $whereClauses[] = 'cr.is_locked = 1';
        break;
    case 'delinquent':
        $whereClauses[] = "(cr.is_delinquent = 1 OR UPPER(TRIM(cr.status)) = 'DELINQUENT')";
        $whereClauses[] = 'cr.is_locked = 0';
        break;
    // default = all (no extra clause)
}

if (!empty($search)) {
    $whereClauses[] = '(cr.deceased_name LIKE :search OR cr.record_code LIKE :search2 OR cr.payer_name LIKE :search3)';
    $params[':search']  = "%$search%";
    $params[':search2'] = "%$search%";
    $params[':search3'] = "%$search%";
}
if (!empty($letterFilter)) {
    $whereClauses[] = 'cr.deceased_name LIKE :letter';
    $params[':letter'] = $letterFilter . '%';
}

$whereSQL = 'WHERE ' . implode(' AND ', $whereClauses);

// Total count for pagination
$db->query("SELECT COUNT(*) as total FROM cemetery_records cr $whereSQL");
foreach ($params as $k => $v) $db->bind($k, $v);
$totalFiltered = (int)($db->single()['total'] ?? 0);

// Main query
$db->query("
    SELECT
        cr.id, cr.record_code, cr.deceased_name, cr.address,
        cr.date_of_death, cr.burial_date,
        cr.block, cr.lot, cr.layer, cr.grave_type,
        cr.status, cr.particulars,
        cr.is_locked, cr.lock_reason, cr.locked_at,
        cr.is_delinquent, cr.delinquent_reason, cr.delinquent_flagged_at,
        cr.payment_mode, cr.linked_record_id, cr.annual_due_date,
        COALESCE(NULLIF(TRIM(cr.payer_name), ''), (
            SELECT p1.payer_name FROM payments p1
            WHERE p1.record_id = cr.id AND LOWER(TRIM(p1.status)) = 'confirmed'
            ORDER BY p1.id DESC LIMIT 1
        )) AS payer_name,
        cr.payer_contact, cr.email,
        COALESCE(cr.total_due,       0) AS niche_due,
        COALESCE(cr.maintenance_due, 0) AS maintenance_due,
        COALESCE(cr.exhume_due,      0) AS exhume_due,
        COALESCE((
            SELECT SUM(p.amount) FROM payments p
            WHERE p.record_id = cr.id AND LOWER(TRIM(p.status)) = 'confirmed'
        ), 0) AS total_paid,
        COALESCE((
            SELECT SUM(p.amount) FROM payments p
            WHERE p.record_id = cr.id AND LOWER(TRIM(p.status)) = 'pending'
        ), 0) AS total_pending,
        (SELECT p2.date_paid FROM payments p2
         WHERE p2.record_id = cr.id AND LOWER(TRIM(p2.status)) = 'confirmed'
         ORDER BY p2.id DESC LIMIT 1) AS last_payment_date,
        (SELECT COUNT(*) FROM payments p3
         WHERE p3.record_id = cr.id) AS payment_count,
        (SELECT p4.particulars FROM payments p4
         WHERE p4.record_id = cr.id
         ORDER BY p4.created_at ASC LIMIT 1) AS initial_particulars
    FROM cemetery_records cr
    $whereSQL
    ORDER BY cr.record_code DESC
    LIMIT :limit OFFSET :offset
");
foreach ($params as $k => $v) $db->bind($k, $v);
$db->bind(':limit',  $limit);
$db->bind(':offset', $offset);
$rawRecords = $db->resultSet() ?: [];

// ══════════════════════════════════════════════════════════════════════
// ENRICH RECORDS
// ══════════════════════════════════════════════════════════════════════
foreach ($rawRecords as &$rec) {
    // Grave type
    $rec['grave_type_display'] = (!empty($rec['layer']) && $rec['layer'] > 0) ? 'Layer' : 'Floor';

    // Location string
    $parts = [];
    if ($rec['block']) $parts[] = 'Blk ' . $rec['block'];
    if ($rec['lot'])   $parts[] = 'Lot ' . $rec['lot'];
    if ($rec['layer']) $parts[] = 'Lyr ' . $rec['layer'];
    $rec['location'] = implode(', ', $parts) ?: 'TBD';

    $rec['particulars'] = $rec['particulars'] ?: $rec['initial_particulars'] ?: 'Burial Fee';

    // Row type / record category
    if ($rec['is_locked']) {
        $rec['record_category']  = 'archived';
        $rec['category_label']   = '🗄 Archived';
        $rec['category_class']   = 'cat-archived';
        $rec['row_class']        = 'row-archived';
        // No LGU monitoring for archived records
        $rec['monitoring_status']   = 'archived';
        $rec['status_label']        = 'Archived';
        $rec['pill_class']          = 'pill-archived';
        $rec['dot_color']           = '#94a3b8';
        $rec['threshold_date']      = '';
        $rec['days_to_threshold']   = null;
        $rec['anchor_label']        = '';
        $rec['anchor_date']         = '';
    } elseif ($rec['is_delinquent'] || strtoupper(trim($rec['status'])) === 'DELINQUENT') {
        $rec['record_category']  = 'delinquent';
        $rec['category_label']   = '⚫ Delinquent';
        $rec['category_class']   = 'cat-delinquent';
        $rec['row_class']        = 'row-delinquent';
        $rec['monitoring_status']= 'flagged_delinquent';
        $rec['status_label']     = 'Delinquent — Columbarium';
        $rec['pill_class']       = 'pill-delinquent';
        $rec['dot_color']        = '#7c3aed';
        $rec['threshold_date']   = '';
        $rec['days_to_threshold']= null;
        $rec['anchor_label']     = '';
        $rec['anchor_date']      = '';
    } else {
        $rec['record_category'] = 'active';
        $rec['category_label']  = '🟢 Active';
        $rec['category_class']  = 'cat-active';

        // Run LGU engine
        $mon = lguComputeMonitoring($rec);
        $rec = array_merge($rec, $mon);

        switch ($rec['monitoring_status']) {
            case 'delinquent':
                $rec['status_label'] = 'Needs Review — Delinquent';
                $rec['pill_class']   = 'pill-delinquent-pending';
                $rec['dot_color']    = '#7c3aed';
                $rec['row_class']    = 'row-delinquent-pending';
                break;
            case 'overdue':
                $rec['status_label'] = 'Overdue (Yr 3 Unpaid)';
                $rec['pill_class']   = 'pill-overdue';
                $rec['dot_color']    = '#dc2626';
                $rec['row_class']    = 'row-overdue';
                break;
            case 'warning':
                $rec['status_label'] = 'Warning (Yr 2 Unpaid)';
                $rec['pill_class']   = 'pill-warning';
                $rec['dot_color']    = '#f97316';
                $rec['row_class']    = 'row-warning';
                break;
            case 'notification':
                $rec['status_label'] = 'Notification (Yr 1 Unpaid)';
                $rec['pill_class']   = 'pill-notification';
                $rec['dot_color']    = '#eab308';
                $rec['row_class']    = 'row-notification';
                break;
            case 'paid':
                $rec['status_label'] = 'Paid';
                $rec['pill_class']   = 'pill-paid';
                $rec['dot_color']    = '#3b82f6';
                $rec['row_class']    = '';
                break;
            default:
                $rec['status_label'] = 'Active';
                $rec['pill_class']   = 'pill-active';
                $rec['dot_color']    = '#10b981';
                $rec['row_class']    = '';
        }
    }

    // Financial
    $totalDue          = floatval($rec['niche_due']) + floatval($rec['maintenance_due']) + floatval($rec['exhume_due']);
    $rec['total_due']  = $totalDue;
    $rec['balance']    = max(0, $totalDue - floatval($rec['total_paid']));
}
unset($rec);

// Apply computed status filter
$computedStatuses = ['Active', 'Notification', 'Warning', 'Overdue', 'Delinquent_Pending', 'Paid'];
if (!empty($statusFilter) && in_array($statusFilter, $computedStatuses)) {
    $rawRecords = array_values(array_filter($rawRecords, function ($r) use ($statusFilter) {
        switch ($statusFilter) {
            case 'Active':            return in_array($r['monitoring_status'], ['active', 'paid']);
            case 'Notification':      return $r['monitoring_status'] === 'notification';
            case 'Warning':           return $r['monitoring_status'] === 'warning';
            case 'Overdue':           return $r['monitoring_status'] === 'overdue';
            case 'Delinquent_Pending':return $r['monitoring_status'] === 'delinquent';
            case 'Paid':              return $r['monitoring_status'] === 'paid';
        }
        return true;
    }));
}

$records    = $rawRecords;
$totalShown = count($records);
$totalPages = max(1, (int)ceil($totalFiltered / $limit));

function arBuildUrl(int $p, string $search, string $status, string $letter, string $type): string {
    return 'all_records.php?' . http_build_query(array_filter([
        'page' => $p, 'search' => $search, 'status' => $status,
        'letter' => $letter, 'type' => $type,
    ], fn($v) => $v !== '' && $v !== 0));
}
?>
<?php include '../templates/header.php'; ?>

<link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;700&display=swap" rel="stylesheet">

<style>
:root {
    --ar-bg:#f5f6fa; --ar-surface:#ffffff; --ar-border:#e8eaf0;
    --ar-navy:#0d1b2a; --ar-ink:#1c2536; --ar-sub:#64748b;
    --ar-radius:12px; --ar-shadow:0 2px 12px rgba(13,27,42,.07);
}
.ar-page { font-family:'Sora',sans-serif; background:var(--ar-bg); min-height:100vh; }

/* PAGE HEADER */
.ar-header {
    background:linear-gradient(135deg,#0d1b2a 0%,#1e3a5f 60%,#0d2d4a 100%);
    border-radius:16px; padding:1.4rem 2rem; margin-bottom:1.4rem;
    display:flex; align-items:center; justify-content:space-between;
    flex-wrap:wrap; gap:.9rem; box-shadow:0 6px 28px rgba(13,27,42,.28);
    position:relative; overflow:hidden;
}
.ar-header::before { content:''; position:absolute; top:-40px; right:-40px; width:200px; height:200px; border-radius:50%; background:rgba(37,99,235,.1); pointer-events:none; }
.ar-header h2 { margin:0; font-size:1.3rem; font-weight:800; color:#fff; display:flex; align-items:center; gap:.55rem; letter-spacing:-.02em; }
.ar-header p  { margin:.25rem 0 0; color:rgba(255,255,255,.55); font-size:.78rem; }
.ar-header-actions { display:flex; gap:.55rem; flex-wrap:wrap; align-items:center; }

.ar-btn { display:inline-flex; align-items:center; gap:.38rem; padding:.45rem 1rem; border-radius:9px; font-size:.77rem; font-weight:700; text-decoration:none; border:none; cursor:pointer; transition:all .18s; white-space:nowrap; font-family:'Sora',sans-serif; }
.ar-btn:hover { transform:translateY(-1px); text-decoration:none; }
.ar-btn-indigo  { background:#4f46e5; color:#fff; box-shadow:0 2px 10px rgba(79,70,229,.35); }
.ar-btn-indigo:hover { background:#4338ca; color:#fff; }
.ar-btn-ghost   { background:rgba(255,255,255,.12); color:#fff; border:1px solid rgba(255,255,255,.2); }
.ar-btn-ghost:hover { background:rgba(255,255,255,.22); color:#fff; }
.ar-btn-outline { background:#fff; color:#374151; border:1.5px solid var(--ar-border); }
.ar-btn-outline:hover { background:#f8fafc; color:#1e293b; }
.ar-btn-blue { background:rgba(59,130,246,.15); color:#bfdbfe; border:1px solid rgba(59,130,246,.3); }
.ar-btn-blue:hover { background:rgba(59,130,246,.3); color:#fff; }

/* SUMMARY STAT CARDS */
.ar-stats { display:grid; grid-template-columns:repeat(auto-fit, minmax(160px, 1fr)); gap:.85rem; margin-bottom:1.2rem; }
.ar-stat { background:var(--ar-surface); border:1px solid var(--ar-border); border-radius:14px; padding:1rem 1.2rem; box-shadow:var(--ar-shadow); cursor:pointer; transition:all .2s; text-decoration:none; display:block; }
.ar-stat:hover { transform:translateY(-2px); box-shadow:0 6px 20px rgba(0,0,0,.1); text-decoration:none; }
.ar-stat-num  { font-family:'JetBrains Mono',monospace; font-size:1.6rem; font-weight:900; line-height:1; margin-bottom:4px; }
.ar-stat-label { font-size:.68rem; font-weight:700; text-transform:uppercase; letter-spacing:.07em; color:var(--ar-sub); }
.ar-stat-icon { font-size:1.2rem; margin-bottom:.4rem; display:block; }
.stat-all        { border-top:3px solid #4f46e5; }
.stat-all .ar-stat-num  { color:#4f46e5; }
.stat-active     { border-top:3px solid #10b981; }
.stat-active .ar-stat-num  { color:#059669; }
.stat-archived   { border-top:3px solid #d97706; }
.stat-archived .ar-stat-num  { color:#d97706; }
.stat-delinquent { border-top:3px solid #7c3aed; }
.stat-delinquent .ar-stat-num  { color:#7c3aed; }

/* TYPE FILTER TABS */
.type-tabs { display:flex; gap:.5rem; flex-wrap:wrap; background:var(--ar-surface); border:1px solid var(--ar-border); border-radius:14px; padding:.7rem 1rem; margin-bottom:1rem; box-shadow:var(--ar-shadow); }
.type-tab { display:inline-flex; align-items:center; gap:.35rem; padding:.45rem 1.1rem; border-radius:10px; font-size:.77rem; font-weight:700; text-decoration:none; border:2px solid transparent; cursor:pointer; transition:all .17s; white-space:nowrap; font-family:'Sora',sans-serif; }
.type-tab:hover { transform:translateY(-1px); text-decoration:none; }
.tab-all      { background:#f1f5f9; color:#334155; border-color:#e2e8f0; }
.tab-all:hover, .tab-all.active { background:#0f172a; color:#fff; border-color:#0f172a; }
.tab-active   { background:#f0fdf4; color:#065f46; border-color:#bbf7d0; }
.tab-active:hover, .tab-active.active { background:#059669; color:#fff; border-color:#047857; }
.tab-archived { background:#fffbeb; color:#92400e; border-color:#fde68a; }
.tab-archived:hover, .tab-archived.active { background:#d97706; color:#fff; border-color:#b45309; }
.tab-delinquent { background:#f5f3ff; color:#5b21b6; border-color:#ddd6fe; }
.tab-delinquent:hover, .tab-delinquent.active { background:#7c3aed; color:#fff; border-color:#6d28d9; }

/* FILTER CARD */
.filter-card { background:#fff; border:1px solid var(--ar-border); border-radius:12px; padding:1rem 1.2rem; margin-bottom:1rem; box-shadow:var(--ar-shadow); }
.filter-card .form-label { font-size:.7rem; font-weight:700; color:var(--ar-sub); text-transform:uppercase; letter-spacing:.06em; margin-bottom:4px; display:block; }
.filter-card .form-control, .filter-card .form-select { font-size:.81rem; border:1.5px solid #e2e8f0; border-radius:8px; color:#1e293b !important; background:#f8fafc !important; padding:.42rem .75rem; }
.filter-card .form-control:focus, .filter-card .form-select:focus { border-color:#4f46e5; box-shadow:0 0 0 3px rgba(79,70,229,.12); }
.filter-card .input-group-text { background:#f8fafc; border:1.5px solid #e2e8f0; border-right:none; border-radius:8px 0 0 8px; color:#94a3b8; font-size:.82rem; }
.filter-card .input-group .form-control { border-left:none; border-radius:0 8px 8px 0; }

/* A-Z BAR */
.az-bar { background:#fff; border:1px solid var(--ar-border); border-radius:12px; padding:.65rem 1rem; margin-bottom:1rem; box-shadow:var(--ar-shadow); display:flex; align-items:center; gap:.45rem; flex-wrap:wrap; }
.az-bar-label { font-size:.68rem; font-weight:700; text-transform:uppercase; letter-spacing:.07em; color:var(--ar-sub); flex-shrink:0; }
.az-btn { display:inline-flex; align-items:center; justify-content:center; min-width:29px; height:29px; border-radius:7px; font-size:.72rem; font-weight:700; text-decoration:none; border:1.5px solid #e2e8f0; color:#475569; background:#f8fafc; transition:all .15s; flex-shrink:0; padding:0 5px; }
.az-btn:hover { background:#4f46e5; color:#fff; border-color:#4f46e5; transform:translateY(-1px); text-decoration:none; }
.az-btn.active { background:#4f46e5; color:#fff; border-color:#3730a3; }
.az-btn.az-all { background:#f1f5f9; color:#334155; border-color:#cbd5e1; font-size:.68rem; padding:0 9px; }
.az-btn.az-all:hover, .az-btn.az-all.active { background:#0f172a; color:#fff; border-color:#0f172a; }
.az-active-badge { display:inline-flex; align-items:center; gap:4px; background:#eff6ff; border:1.5px solid #bfdbfe; border-radius:20px; padding:3px 10px; font-size:.7rem; font-weight:700; color:#1d4ed8; white-space:nowrap; margin-left:auto; flex-shrink:0; }

/* TABLE */
.table-card { background:#fff; border:1px solid var(--ar-border); border-radius:16px; overflow:hidden; box-shadow:var(--ar-shadow); margin-bottom:1.5rem; }
.table-card-header { display:flex; align-items:center; justify-content:space-between; padding:.9rem 1.25rem; border-bottom:1px solid #f1f5f9; flex-wrap:wrap; gap:.6rem; }
.table-card-title { font-size:.88rem; font-weight:700; color:#1e293b; display:flex; align-items:center; gap:.5rem; margin:0; }

.ar-table { width:100%; border-collapse:collapse; font-size:.78rem; min-width:1100px; font-family:'Sora',sans-serif; }
.ar-table thead th { font-size:.64rem; font-weight:700; text-transform:uppercase; letter-spacing:.07em; color:#94a3b8; background:#f8fafc; padding:.6rem .9rem; border-bottom:2px solid #e8eaf0; white-space:nowrap; }
.ar-table tbody td { padding:.65rem .9rem; border-bottom:1px solid #f8fafc; color:#374151; vertical-align:middle; }
.ar-table tbody tr:last-child td { border-bottom:none; }
.ar-table tbody tr:hover td { background:#fafbff; }
.ar-table th:last-child, .ar-table td:last-child { position:sticky; right:0; z-index:2; background:#fff; box-shadow:-3px 0 10px rgba(0,0,0,.05); min-width:130px; }
.ar-table th:last-child { background:#f8fafc; z-index:3; }

/* Row tints */
.row-archived td { background:#fffbeb !important; border-bottom:1px solid #fef3c7 !important; }
.row-archived:hover td { background:#fef9c3 !important; }
.row-archived td:last-child { background:#fffbeb !important; }
.row-delinquent td { background:#faf5ff !important; border-bottom:1px solid #ddd6fe !important; }
.row-delinquent:hover td { background:#f3e8ff !important; }
.row-delinquent td:last-child { background:#faf5ff !important; }
.row-delinquent-pending td { background:#fdf4ff !important; border-bottom:1px solid #e9d5ff !important; }
.row-delinquent-pending td:last-child { background:#fdf4ff !important; }
.row-overdue td { background:#fff8f8 !important; border-bottom:1px solid #fee2e2 !important; }
.row-overdue td:last-child { background:#fff8f8 !important; }
.row-warning td { background:#fff7ed !important; border-bottom:1px solid #fed7aa !important; }
.row-warning td:last-child { background:#fff7ed !important; }
.row-notification td { background:#fefce8 !important; border-bottom:1px solid #fef08a !important; }
.row-notification td:last-child { background:#fefce8 !important; }

/* Pills & chips */
.rec-code { font-family:'JetBrains Mono',monospace; font-size:.78rem; font-weight:700; color:#4f46e5; background:#f0f4ff; padding:2px 8px; border-radius:5px; display:inline-block; }
.row-delinquent .rec-code, .row-delinquent-pending .rec-code { color:#7c3aed !important; background:#f5f3ff !important; }
.row-overdue .rec-code  { color:#dc2626 !important; background:#fff1f2 !important; }
.row-warning .rec-code  { color:#ea580c !important; background:#fff7ed !important; }
.row-archived .rec-code { color:#d97706 !important; background:#fffbeb !important; }
.loc-code { font-family:'JetBrains Mono',monospace; font-size:.7rem; font-weight:600; color:#4f46e5; background:#f0f4ff; border-radius:5px; padding:2px 7px; }
.mode-pill { font-size:.6rem; font-weight:700; padding:2px 7px; border-radius:20px; display:inline-block; }
.mode-niche  { background:#e0e7ff; color:#3730a3; }
.mode-annual { background:#fce7f3; color:#86198f; }
.cat-chip { font-size:.62rem; font-weight:700; padding:2px 8px; border-radius:20px; display:inline-block; white-space:nowrap; }
.cat-active     { background:#d1fae5; color:#065f46; }
.cat-archived   { background:#fef3c7; color:#92400e; }
.cat-delinquent { background:#f5f3ff; color:#5b21b6; }

.status-pill { display:inline-flex; align-items:center; gap:5px; font-size:.67rem; font-weight:700; padding:3px 10px; border-radius:20px; white-space:nowrap; }
.status-dot  { width:6px; height:6px; border-radius:50%; flex-shrink:0; }
.pill-active              { background:#d1fae5; color:#065f46; }
.pill-paid                { background:#dbeafe; color:#1e40af; }
.pill-notification        { background:#fef9c3; color:#713f12; border:1px solid #fde68a; }
.pill-warning             { background:#fff3e6; color:#7c2d12; border:1px solid #fdba74; }
.pill-overdue             { background:#fee2e2; color:#991b1b; border:1px solid #fca5a5; }
.pill-delinquent-pending  { background:#f5f3ff; color:#5b21b6; border:1px solid #ddd6fe; }
.pill-delinquent          { background:#0a0a0a; color:#fca5a5; border:1px solid #3f3f3f; }
.pill-archived            { background:#fef3c7; color:#92400e; border:1px solid #fde68a; }

.bal-pill { font-family:'JetBrains Mono',monospace; font-size:.72rem; font-weight:600; padding:.2rem .55rem; border-radius:5px; display:inline-block; white-space:nowrap; }
.bal-positive { background:#fee2e2; color:#991b1b; }
.bal-zero     { background:#dcfce7; color:#166534; opacity:.8; }

.count-badge { background:#f0f4ff; color:#4f46e5; border-radius:20px; font-size:.66rem; font-weight:700; padding:2px 9px; }

/* Actions */
.ap-act { display:flex; gap:4px; flex-wrap:wrap; }
.aab { width:29px; height:29px; border-radius:7px; display:flex; align-items:center; justify-content:center; font-size:.76rem; text-decoration:none; border:none; cursor:pointer; transition:all .15s; }
.aab:hover { transform:scale(1.09); box-shadow:0 3px 10px rgba(0,0,0,.14); }
.aab-info  { background:#fef3c7; color:#92400e; }
.aab-pay   { background:#f0fdf4; color:#166534; }
.aab-hist  { background:#f5f3ff; color:#6d28d9; }
.aab-print { background:#d1fae5; color:#065f46; }
.aab-muted { background:#f1f5f9; color:#64748b; cursor:default; }

/* Pagination */
.pagination-wrap { display:flex; justify-content:space-between; align-items:center; padding:.8rem 1.25rem; border-top:1px solid #f1f5f9; background:#fafbfc; flex-wrap:wrap; gap:.6rem; }
.pag-info { font-size:.77rem; color:#64748b; }
.pag-list { display:flex; gap:4px; list-style:none; margin:0; padding:0; }
.pag-list .pag-item a, .pag-list .pag-item span { display:flex; align-items:center; justify-content:center; min-width:30px; height:30px; border-radius:7px; font-size:.76rem; font-weight:600; border:1px solid #e2e8f0; background:#fff; color:#374151; text-decoration:none; padding:0 7px; transition:all .15s; }
.pag-list .pag-item a:hover { background:#f0f4ff; border-color:#c7d2fe; color:#4f46e5; }
.pag-list .pag-item.active span { background:#4f46e5; border-color:#4f46e5; color:#fff; }
.pag-list .pag-item.disabled span { color:#cbd5e1; cursor:not-allowed; }

/* Modal */
.modal-content { border-radius:16px !important; border:none !important; }

/* Empty state */
.empty-state { text-align:center; padding:55px 20px; }
.empty-state i { font-size:2.4rem; color:#cbd5e1; margin-bottom:12px; display:block; }
.empty-state h6 { color:#374151; font-weight:700; margin-bottom:4px; }
.empty-state p  { color:#94a3b8; font-size:.81rem; margin:0; }

@media (max-width:767px) {
    .ar-header { padding:1rem 1.1rem; }
    .ar-stats  { grid-template-columns:1fr 1fr; }
    .type-tabs { gap:.35rem; }
    .type-tab  { font-size:.72rem; padding:.38rem .8rem; }
}
</style>

<div class="ar-page">
<div class="container-fluid px-3 py-3">

<!-- PAGE HEADER -->
<div class="ar-header">
    <div>
        <h2>
            <i class="bi bi-archive-fill"></i>
            All Records
            <span style="background:rgba(255,255,255,.13);padding:.14rem .6rem;border-radius:8px;font-size:.82rem;">
                Complete View
            </span>
        </h2>
        <p>Every cemetery record — Active · Archived · Delinquent · All payment modes · Read-only overview</p>
    </div>
    <div class="ar-header-actions">
        <a href="records.php" class="ar-btn ar-btn-ghost">
            <i class="bi bi-table"></i> Records Management
        </a>
        <a href="payments_history.php" class="ar-btn ar-btn-blue">
            <i class="bi bi-clock-history"></i> Payments History
        </a>
        <a href="export_records.php?<?= http_build_query($_GET) ?>" class="ar-btn ar-btn-ghost">
            <i class="bi bi-download"></i> Export CSV
        </a>
        <a href="add_records.php" class="ar-btn ar-btn-indigo">
            <i class="bi bi-plus-circle-fill"></i> Add New Record
        </a>
    </div>
</div>

<!-- SUMMARY STAT CARDS -->
<div class="ar-stats">
    <?php
    $typeBase = array_filter(['search' => $search, 'status' => $statusFilter, 'letter' => $letterFilter], fn($v) => $v !== '');
    $mkTypeUrl = fn($t) => 'all_records.php?' . http_build_query(array_merge($typeBase, $t ? ['type' => $t] : []));
    ?>
    <a href="<?= htmlspecialchars($mkTypeUrl('')) ?>" class="ar-stat stat-all <?= $typeFilter===''?'ring-2 ring-indigo-500':'' ?>">
        <span class="ar-stat-icon">🗂</span>
        <div class="ar-stat-num"><?= number_format($totalAll) ?></div>
        <div class="ar-stat-label">Total Records</div>
    </a>
    <a href="<?= htmlspecialchars($mkTypeUrl('active')) ?>" class="ar-stat stat-active">
        <span class="ar-stat-icon">🟢</span>
        <div class="ar-stat-num"><?= number_format($totalActive) ?></div>
        <div class="ar-stat-label">Active Records</div>
    </a>
    <a href="<?= htmlspecialchars($mkTypeUrl('archived')) ?>" class="ar-stat stat-archived">
        <span class="ar-stat-icon">🗄</span>
        <div class="ar-stat-num"><?= number_format($totalArchived) ?></div>
        <div class="ar-stat-label">Archived</div>
    </a>
    <a href="<?= htmlspecialchars($mkTypeUrl('delinquent')) ?>" class="ar-stat stat-delinquent">
        <span class="ar-stat-icon">⚫</span>
        <div class="ar-stat-num"><?= number_format($totalDelinquent) ?></div>
        <div class="ar-stat-label">Delinquent</div>
    </a>
</div>

<!-- TYPE TABS -->
<div class="type-tabs">
    <span style="font-size:.67rem;font-weight:800;text-transform:uppercase;letter-spacing:.08em;color:var(--ar-sub);display:flex;align-items:center;gap:.3rem;flex-shrink:0;padding-right:.5rem;border-right:2px solid #e8eaf0;margin-right:.1rem;align-self:center;">
        <i class="bi bi-funnel-fill"></i> View
    </span>
    <a href="<?= htmlspecialchars($mkTypeUrl('')) ?>"
       class="type-tab tab-all <?= $typeFilter===''?'active':'' ?>">
        <i class="bi bi-grid"></i> All <?= number_format($totalAll) ?>
    </a>
    <a href="<?= htmlspecialchars($mkTypeUrl('active')) ?>"
       class="type-tab tab-active <?= $typeFilter==='active'?'active':'' ?>">
        🟢 Active <?= number_format($totalActive) ?>
    </a>
    <a href="<?= htmlspecialchars($mkTypeUrl('archived')) ?>"
       class="type-tab tab-archived <?= $typeFilter==='archived'?'active':'' ?>">
        🗄 Archived <?= number_format($totalArchived) ?>
    </a>
    <a href="<?= htmlspecialchars($mkTypeUrl('delinquent')) ?>"
       class="type-tab tab-delinquent <?= $typeFilter==='delinquent'?'active':'' ?>">
        ⚫ Delinquent <?= number_format($totalDelinquent) ?>
    </a>
</div>

<!-- FILTER FORM -->
<div class="filter-card">
    <form method="GET" class="d-flex gap-2 flex-wrap align-items-end">
        <?php if (!empty($letterFilter)): ?>
        <input type="hidden" name="letter" value="<?= htmlspecialchars($letterFilter) ?>">
        <?php endif; ?>
        <?php if (!empty($typeFilter)): ?>
        <input type="hidden" name="type" value="<?= htmlspecialchars($typeFilter) ?>">
        <?php endif; ?>
        <div class="flex-grow-1" style="min-width:200px;">
            <label class="form-label">Search Name / Code / Payer</label>
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search"></i></span>
                <input type="search" class="form-control" name="search"
                       value="<?= htmlspecialchars($search) ?>"
                       placeholder="Deceased name, record code, or payer…">
            </div>
        </div>
        <?php if ($typeFilter === 'active' || $typeFilter === ''): ?>
        <div style="min-width:210px;">
            <label class="form-label">Monitoring Status</label>
            <select class="form-select" name="status">
                <option value="">All Statuses</option>
                <option value="Active"              <?= $statusFilter==='Active'?'selected':'' ?>>🟢 Active</option>
                <option value="Notification"        <?= $statusFilter==='Notification'?'selected':'' ?>>🟡 Notification (Yr 1)</option>
                <option value="Warning"             <?= $statusFilter==='Warning'?'selected':'' ?>>🟠 Warning (Yr 2)</option>
                <option value="Overdue"             <?= $statusFilter==='Overdue'?'selected':'' ?>>🔴 Overdue (Yr 3)</option>
                <option value="Delinquent_Pending"  <?= $statusFilter==='Delinquent_Pending'?'selected':'' ?>>🟣 Needs Review</option>
                <option value="Paid"                <?= $statusFilter==='Paid'?'selected':'' ?>>✅ Paid</option>
            </select>
        </div>
        <?php endif; ?>
        <div class="d-flex gap-2">
            <button type="submit" class="ar-btn ar-btn-indigo" style="color:#fff;padding:.45rem 1.1rem;">
                <i class="bi bi-funnel-fill"></i> Filter
            </button>
            <?php if (!empty($search) || !empty($statusFilter) || !empty($letterFilter)): ?>
            <a href="all_records.php<?= !empty($typeFilter)?'?type='.urlencode($typeFilter):'' ?>"
               class="ar-btn ar-btn-outline"><i class="bi bi-x-lg"></i> Clear</a>
            <?php endif; ?>
        </div>
    </form>
</div>

<!-- A-Z BAR -->
<div class="az-bar">
    <span class="az-bar-label"><i class="bi bi-sort-alpha-down me-1"></i>Filter by Name</span>
    <?php
    $azBase = array_filter(['search' => $search, 'status' => $statusFilter, 'type' => $typeFilter], fn($v) => $v !== '');
    $allAzUrl = 'all_records.php' . (!empty($azBase) ? '?' . http_build_query($azBase) : '');
    ?>
    <a href="<?= htmlspecialchars($allAzUrl) ?>" class="az-btn az-all <?= empty($letterFilter)?'active':'' ?>">All</a>
    <?php foreach (range('A','Z') as $letter):
        $lUrl = 'all_records.php?' . http_build_query(array_merge($azBase, ['letter' => $letter]));
    ?>
    <a href="<?= htmlspecialchars($lUrl) ?>" class="az-btn <?= $letterFilter===$letter?'active':'' ?>"><?= $letter ?></a>
    <?php endforeach; ?>
    <?php if (!empty($letterFilter)): ?>
    <span class="az-active-badge">
        <i class="bi bi-funnel-fill"></i>
        "<?= htmlspecialchars($letterFilter) ?>…" · <?= number_format($totalShown) ?> result<?= $totalShown!==1?'s':'' ?>
    </span>
    <?php endif; ?>
</div>

<!-- DETAIL MODAL -->
<div class="modal fade" id="arDetailModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius:16px;border:none;box-shadow:0 20px 60px rgba(0,0,0,.2);">
            <div class="modal-header" style="background:linear-gradient(135deg,#0d1b2a,#1e3a5f);border:none;border-radius:16px 16px 0 0;padding:18px 22px;">
                <h6 class="modal-title" style="color:#fff;font-weight:700;display:flex;align-items:center;gap:8px;margin:0;">
                    <i class="bi bi-archive-fill"></i> Record Details
                </h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="arDetailBody" style="padding:20px 22px;"></div>
            <div class="modal-footer" style="border-top:1px solid #f1f5f9;padding:14px 22px;gap:8px;">
                <a href="#" id="arDetailEdit"  target="_blank" class="btn btn-warning btn-sm" style="border-radius:8px;font-weight:700;font-size:.8rem;"><i class="bi bi-pencil me-1"></i>Edit</a>
                <a href="#" id="arDetailPay"   class="btn btn-success btn-sm" style="border-radius:8px;font-weight:700;font-size:.8rem;"><i class="bi bi-plus-circle me-1"></i>Add Payment</a>
                <a href="#" id="arDetailPrint" target="_blank" class="btn btn-info btn-sm" style="border-radius:8px;font-weight:700;font-size:.8rem;color:#fff;"><i class="bi bi-printer me-1"></i>Print</a>
                <button class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal" style="border-radius:8px;font-size:.8rem;">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- MAIN TABLE -->
<div class="table-card">
    <div class="table-card-header">
        <h6 class="table-card-title">
            <i class="bi bi-archive" style="color:#4f46e5;"></i>
            All Cemetery Records
            <span class="count-badge"><?= number_format($totalShown) ?> shown</span>
            <?php if ($typeFilter): ?>
            <span style="font-size:.7rem;font-weight:700;padding:2px 9px;border-radius:20px;
                <?= $typeFilter==='archived'?'background:#fef3c7;color:#92400e;':($typeFilter==='delinquent'?'background:#f5f3ff;color:#5b21b6;':'background:#d1fae5;color:#065f46;') ?>">
                <?= ucfirst($typeFilter) ?> view
            </span>
            <?php endif; ?>
        </h6>
        <div class="d-flex gap-2 flex-wrap">
            <a href="records.php" class="ar-btn ar-btn-outline" style="font-size:.75rem;padding:.38rem .9rem;color:#4f46e5;border-color:#c7d2fe;">
                <i class="bi bi-activity"></i> Active Records
            </a>
            <a href="columbarium_transfer.php" class="ar-btn ar-btn-outline" style="font-size:.75rem;padding:.38rem .9rem;color:#7c3aed;border-color:#ddd6fe;">
                <i class="bi bi-box-arrow-right"></i> Columbarium Transfer
            </a>
            <a href="export_records.php?<?= http_build_query($_GET) ?>" class="ar-btn ar-btn-outline" style="font-size:.75rem;padding:.38rem .9rem;color:#059669;border-color:#bbf7d0;">
                <i class="bi bi-download"></i> Export CSV
            </a>
        </div>
    </div>

    <div class="table-responsive">
        <table class="ar-table">
            <thead>
                <tr>
                    <th style="padding-left:18px;">Control #</th>
                    <th>Deceased Name</th>
                    <th>Payer</th>
                    <th>Category</th>
                    <th>Mode</th>
                    <th>Location</th>
                    <th>Particulars</th>
                    <th>Balance</th>
                    <th>Monitoring Status</th>
                    <th>Last Payment</th>
                    <th style="padding-right:18px;">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($records)): ?>
                    <?php foreach ($records as $r): ?>
                    <tr class="<?= $r['row_class'] ?>" id="ar-record-row-<?= $r['id'] ?>">

                        <!-- Control # -->
                        <td style="padding-left:18px;">
                            <span class="rec-code"><?= htmlspecialchars($r['record_code']) ?></span>
                            <?php if ($r['record_category'] === 'archived'): ?>
                            <br><span style="font-size:.61rem;color:#d97706;font-weight:700;">🗄 Archived<?= !empty($r['locked_at']) ? ' ' . date('M j, Y', strtotime($r['locked_at'])) : '' ?></span>
                            <?php elseif ($r['record_category'] === 'delinquent'): ?>
                            <br><span style="font-size:.61rem;color:#7c3aed;font-weight:700;">⚫ Flagged<?= !empty($r['delinquent_flagged_at']) ? ' ' . date('M j, Y', strtotime($r['delinquent_flagged_at'])) : '' ?></span>
                            <?php elseif ($r['monitoring_status'] === 'delinquent'): ?>
                            <br><span style="font-size:.61rem;color:#7c3aed;font-weight:700;">🟣 Needs Review</span>
                            <?php elseif ($r['monitoring_status'] === 'overdue'): ?>
                            <br><span style="font-size:.61rem;color:#dc2626;font-weight:700;">🔴 Yr 3 unpaid</span>
                            <?php elseif ($r['monitoring_status'] === 'warning'): ?>
                            <br><span style="font-size:.61rem;color:#ea580c;font-weight:700;">🟠 Yr 2 unpaid</span>
                            <?php elseif ($r['monitoring_status'] === 'notification'): ?>
                            <br><span style="font-size:.61rem;color:#ca8a04;font-weight:700;">🟡 Yr 1 unpaid</span>
                            <?php endif; ?>
                        </td>

                        <td>
                            <span style="font-weight:600;color:#1e293b;"><?= htmlspecialchars($r['deceased_name']) ?></span>
                            <?php if (!empty($r['burial_date'])): ?>
                            <br><small style="color:#94a3b8;font-size:.64rem;">Buried: <?= date('M j, Y', strtotime($r['burial_date'])) ?></small>
                            <?php endif; ?>
                        </td>

                        <td>
                            <span style="font-size:.78rem;"><?= htmlspecialchars($r['payer_name'] ?? '—') ?></span>
                        </td>

                        <td>
                            <span class="cat-chip cat-<?= $r['record_category'] ?>"><?= $r['category_label'] ?></span>
                        </td>

                        <td>
                            <?php if ($r['payment_mode'] === 'annual_3yr'): ?>
                            <span class="mode-pill mode-annual">🔗 Annual 3-Yr</span>
                            <?php else: ?>
                            <span class="mode-pill mode-niche">🆕 Niche 5-Yr</span>
                            <?php endif; ?>
                        </td>

                        <td>
                            <span class="loc-code"><?= htmlspecialchars($r['location']) ?></span>
                            <br><small style="font-size:.63rem;color:#94a3b8;"><?= htmlspecialchars($r['grave_type_display']) ?></small>
                        </td>

                        <td>
                            <span style="font-size:.76rem;color:#374151;"><?= htmlspecialchars($r['particulars']) ?></span>
                        </td>

                        <!-- Balance -->
                        <td>
                            <?php $bal = floatval($r['balance']); ?>
                            <span class="bal-pill <?= $bal > 0 ? 'bal-positive' : 'bal-zero' ?>">
                                ₱<?= number_format($bal, 2) ?>
                            </span>
                            <br><small style="font-size:.63rem;color:#94a3b8;">Paid: ₱<?= number_format(floatval($r['total_paid']), 2) ?></small>
                        </td>

                        <!-- Monitoring Status -->
                        <td>
                            <?php if ($r['record_category'] === 'archived'): ?>
                            <span class="status-pill pill-archived">
                                <span class="status-dot" style="background:#d97706;"></span>
                                Archived
                            </span>
                            <?php if (!empty($r['lock_reason'])): ?>
                            <br><small style="font-size:.62rem;color:#94a3b8;"><?= htmlspecialchars($r['lock_reason']) ?></small>
                            <?php endif; ?>
                            <?php elseif ($r['record_category'] === 'delinquent'): ?>
                            <span class="status-pill pill-delinquent">
                                <span class="status-dot" style="background:#7c3aed;"></span>
                                Delinquent — Columbarium
                            </span>
                            <?php if (!empty($r['delinquent_reason'])): ?>
                            <br><small style="font-size:.62rem;color:#94a3b8;"><?= htmlspecialchars(mb_strimwidth($r['delinquent_reason'], 0, 40, '…')) ?></small>
                            <?php endif; ?>
                            <?php else: ?>
                            <span class="status-pill <?= $r['pill_class'] ?>">
                                <span class="status-dot" style="background:<?= $r['dot_color'] ?>;"></span>
                                <?= htmlspecialchars($r['status_label']) ?>
                            </span>
                            <?php if (!empty($r['threshold_date'])): ?>
                            <br><small style="font-size:.62rem;color:#94a3b8;"><?= $r['payment_mode']==='annual_3yr'?'Due:':'Threshold:' ?> <?= date('M j, Y', strtotime($r['threshold_date'])) ?></small>
                            <?php endif; ?>
                            <?php endif; ?>
                        </td>

                        <!-- Last Payment -->
                        <td>
                            <span style="font-size:.76rem;">
                                <?= !empty($r['last_payment_date'])
                                    ? date('M j, Y', strtotime($r['last_payment_date']))
                                    : '<span style="color:#94a3b8;">—</span>' ?>
                            </span>
                            <?php if ($r['payment_count'] > 0): ?>
                            <br><small style="font-size:.63rem;color:#64748b;"><?= (int)$r['payment_count'] ?> transaction<?= $r['payment_count']!=1?'s':'' ?></small>
                            <?php endif; ?>
                        </td>

                        <!-- Actions -->
                        <td style="padding-right:18px;">
                            <div class="ap-act">
                                <!-- View Details always available -->
                                <button class="aab aab-info" title="View Details"
                                    onclick='showARDetail(<?= htmlspecialchars(json_encode([
                                        "id"                 => $r["id"],
                                        "record_code"        => $r["record_code"],
                                        "deceased_name"      => $r["deceased_name"],
                                        "payer_name"         => $r["payer_name"] ?? "",
                                        "burial_date"        => $r["burial_date"] ?? "",
                                        "location"           => $r["location"],
                                        "particulars"        => $r["particulars"],
                                        "status_label"       => $r["status_label"],
                                        "monitoring_status"  => $r["monitoring_status"],
                                        "payment_mode"       => $r["payment_mode"],
                                        "record_category"    => $r["record_category"],
                                        "threshold_date"     => $r["threshold_date"] ?? "",
                                        "lock_reason"        => $r["lock_reason"] ?? "",
                                        "delinquent_reason"  => $r["delinquent_reason"] ?? "",
                                        "niche_due"          => floatval($r["niche_due"]),
                                        "maintenance_due"    => floatval($r["maintenance_due"]),
                                        "exhume_due"         => floatval($r["exhume_due"]),
                                        "total_due"          => floatval($r["total_due"]),
                                        "total_paid"         => floatval($r["total_paid"]),
                                        "balance"            => floatval($r["balance"]),
                                        "payment_count"      => (int)$r["payment_count"],
                                    ])) ?>)'>
                                    <i class="bi bi-info-circle"></i>
                                </button>

                                <?php if ($r['record_category'] === 'active'): ?>
                                <!-- Active: show payment + transaction history links -->
                                <a href="add_payment.php?record_id=<?= $r['id'] ?>&from=all_records.php"
                                   class="aab aab-pay" title="Add Payment">
                                    <i class="bi bi-plus-circle"></i>
                                </a>
                                <a href="all_payments.php?record_id=<?= $r['id'] ?>"
                                   class="aab aab-hist" title="Transaction History">
                                    <i class="bi bi-list-ul"></i>
                                </a>
                                <a href="print_all_payments.php?record_id=<?= $r['id'] ?>"
                                   class="aab aab-print" title="Print Summary" target="_blank">
                                    <i class="bi bi-printer"></i>
                                </a>
                                <?php elseif ($r['record_category'] === 'archived'): ?>
                                <a href="all_payments.php?record_id=<?= $r['id'] ?>"
                                   class="aab aab-hist" title="Transaction History">
                                    <i class="bi bi-list-ul"></i>
                                </a>
                                <a href="archive_record.php?restore=<?= $r['id'] ?>"
                                   class="aab" style="background:#dcfce7;color:#166534;" title="Restore from Archive">
                                    <i class="bi bi-arrow-counterclockwise"></i>
                                </a>
                                <?php elseif ($r['record_category'] === 'delinquent'): ?>
                                <a href="columbarium_transfer.php"
                                   class="aab" style="background:#f5f3ff;color:#7c3aed;" title="View in Columbarium Transfer">
                                    <i class="bi bi-box-arrow-right"></i>
                                </a>
                                <a href="all_payments.php?record_id=<?= $r['id'] ?>"
                                   class="aab aab-hist" title="Transaction History">
                                    <i class="bi bi-list-ul"></i>
                                </a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                <tr><td colspan="11">
                    <div class="empty-state">
                        <i class="bi bi-inbox"></i>
                        <h6>No records found</h6>
                        <p>
                            <?php if (!empty($search)): ?>
                            No records matching "<strong><?= htmlspecialchars($search) ?></strong>".
                            <?php elseif (!empty($typeFilter)): ?>
                            No <strong><?= htmlspecialchars($typeFilter) ?></strong> records found.
                            <?php else: ?>
                            No records available.
                            <?php endif; ?>
                        </p>
                        <a href="all_records.php" class="ar-btn ar-btn-indigo"
                           style="color:#fff;font-size:.78rem;padding:7px 16px;margin-top:10px;display:inline-flex;">
                            <i class="bi bi-x-circle me-1"></i> Clear Filters
                        </a>
                    </div>
                </td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($totalPages > 1): ?>
    <div class="pagination-wrap">
        <span class="pag-info">
            Page <strong><?= $page ?></strong> of <strong><?= $totalPages ?></strong>
            · <strong><?= number_format($totalFiltered) ?></strong> total record<?= $totalFiltered!==1?'s':'' ?>
        </span>
        <ul class="pag-list">
            <?php if ($page > 1): ?>
            <li class="pag-item">
                <a href="<?= htmlspecialchars(arBuildUrl($page-1,$search,$statusFilter,$letterFilter,$typeFilter)) ?>">
                    <i class="bi bi-chevron-left" style="font-size:.64rem;"></i>
                </a>
            </li>
            <?php endif; ?>
            <?php for ($i = max(1,$page-2); $i <= min($totalPages,$page+2); $i++): ?>
            <li class="pag-item <?= $i===$page?'active':'' ?>">
                <?php if ($i===$page): ?><span><?= $i ?></span>
                <?php else: ?><a href="<?= htmlspecialchars(arBuildUrl($i,$search,$statusFilter,$letterFilter,$typeFilter)) ?>"><?= $i ?></a><?php endif; ?>
            </li>
            <?php endfor; ?>
            <?php if ($page < $totalPages): ?>
            <li class="pag-item">
                <a href="<?= htmlspecialchars(arBuildUrl($page+1,$search,$statusFilter,$letterFilter,$typeFilter)) ?>">
                    <i class="bi bi-chevron-right" style="font-size:.64rem;"></i>
                </a>
            </li>
            <?php endif; ?>
        </ul>
    </div>
    <?php endif; ?>
</div>

</div><!-- /container -->
</div><!-- /ar-page -->

<script>
function showARDetail(r) {
    const fmt   = v => '₱' + parseFloat(v||0).toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
    const dash  = v => v || '—';
    const fmtDt = v => {
        if (!v) return '—';
        const d = new Date(v.indexOf('T')===-1 ? v+'T00:00:00' : v);
        return isNaN(d) ? v : d.toLocaleDateString('en-PH',{year:'numeric',month:'short',day:'numeric'});
    };

    const modeLabel = r.payment_mode==='annual_3yr'
        ? 'Rule 2 — Annual 3-Yr (existing fully-paid client, new burial)'
        : 'Rule 1 — Niche 5-Yr (new client)';

    const catColors = {
        active:     'background:#d1fae5;color:#065f46;',
        archived:   'background:#fef3c7;color:#92400e;',
        delinquent: 'background:#f5f3ff;color:#5b21b6;',
    };
    const catBg = catColors[r.record_category] || catColors.active;

    const threshRow = r.threshold_date
        ? `<tr><td class="text-muted fw-bold">${r.payment_mode==='annual_3yr'?'Annual Due Date':'5-Yr Threshold'}</td>
           <td>${fmtDt(r.threshold_date)}</td></tr>` : '';

    const extraRow = r.record_category === 'archived' && r.lock_reason
        ? `<tr><td class="text-muted fw-bold">Archive Reason</td><td style="color:#d97706;">${r.lock_reason}</td></tr>` : '';

    const delinqRow = r.record_category === 'delinquent' && r.delinquent_reason
        ? `<tr><td class="text-muted fw-bold">Delinquency Reason</td><td style="color:#7c3aed;">${r.delinquent_reason}</td></tr>` : '';

    document.getElementById('arDetailBody').innerHTML = `
        <table class="table table-sm mb-0" style="font-size:.82rem;">
            <tr><td class="text-muted fw-bold" style="width:42%;">Record Code</td>
                <td><code style="color:#4f46e5;font-weight:700;">${dash(r.record_code)}</code></td></tr>
            <tr><td class="text-muted fw-bold">Deceased</td><td><strong>${dash(r.deceased_name)}</strong></td></tr>
            <tr><td class="text-muted fw-bold">Payer</td><td>${dash(r.payer_name)}</td></tr>
            <tr><td class="text-muted fw-bold">Burial Date</td><td>${fmtDt(r.burial_date)}</td></tr>
            <tr><td class="text-muted fw-bold">Location</td><td>${dash(r.location)}</td></tr>
            <tr><td class="text-muted fw-bold">Particulars</td><td>${dash(r.particulars)}</td></tr>
            <tr><td class="text-muted fw-bold">Category</td>
                <td><span style="font-size:.72rem;font-weight:700;padding:2px 9px;border-radius:20px;${catBg}">${r.record_category.charAt(0).toUpperCase()+r.record_category.slice(1)}</span></td></tr>
            <tr><td class="text-muted fw-bold">Payment Plan</td><td style="font-size:.75rem;">${modeLabel}</td></tr>
            ${threshRow}${extraRow}${delinqRow}
            <tr><td colspan="2" style="background:#f8fafc;padding:6px 12px;">
                <span style="font-size:.67rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#94a3b8;">Financial</span>
            </td></tr>
            <tr><td class="text-muted fw-bold">Total Due</td><td>${fmt(r.total_due)}</td></tr>
            <tr><td class="text-muted fw-bold">Total Paid</td><td style="color:#059669;font-weight:700;">${fmt(r.total_paid)}</td></tr>
            <tr><td class="text-muted fw-bold">Balance</td>
                <td style="font-weight:900;font-size:.9rem;${r.balance>0?'color:#dc2626;':'color:#059669;'}">${fmt(r.balance)}</td></tr>
            <tr><td class="text-muted fw-bold">Transactions</td><td>${r.payment_count} payment${r.payment_count!==1?'s':''} on record</td></tr>
            <tr><td colspan="2" style="background:#fffbeb;padding:6px 12px;">
                <span style="font-size:.7rem;color:#92400e;font-weight:700;">ℹ️ No penalty applies — LGU policy</span>
            </td></tr>
        </table>`;

    document.getElementById('arDetailEdit').href  = 'edit_record.php?id=' + r.id;
    document.getElementById('arDetailPay').href   = 'add_payment.php?record_id=' + r.id + '&from=all_records.php';
    document.getElementById('arDetailPrint').href = 'print_all_payments.php?record_id=' + r.id;

    // Hide add payment for archived/delinquent
    document.getElementById('arDetailPay').style.display =
        (r.record_category === 'archived' || r.record_category === 'delinquent') ? 'none' : '';

    new bootstrap.Modal(document.getElementById('arDetailModal')).show();
}
</script>

<?php include '../templates/footer.php'; ?>