<?php
/**
 * Staff - Payment Reminders (LGU-Compliant, No Penalty)
 * Cemetery Records & Payment Management System
 *
 * ══════════════════════════════════════════════════════════════════════
 * NOTE: This is the STAFF-facing counterpart to admin/reminders.php.
 * It shares the exact same monitoring engine, tabs, layout, and email/
 * print reminder workflow as the admin version. The ONLY functional
 * difference is the access-control check below (requireStaff() instead
 * of requireAdmin()). Keep the LGU monitoring engine, migration columns,
 * and query logic identical to admin/reminders.php and payments_history.php
 * so all pages agree on delinquency status.
 * ──────────────────────────────────────────────────────────────────────
 * RULE 1 — payment_mode = niche_5yr  (new client's FIRST burial)
 *   • 5 YEARS from burial_date to make any confirmed New Niche payment.
 *   • ACTIVE for years 0–4 (no payment yet).
 *   • 4-YEAR UNPAID NOTICE — new pre-cliff stage: once 4 years have passed
 *     since burial_date with ZERO confirmed payment, the record enters a
 *     "4-Year Unpaid Notice" stage (Rule 1 ONLY). This is a final courtesy
 *     warning before the 5-year cliff.
 *   • Zero payment by the 5-yr mark → DELINQUENT (ready to be flagged).
 *   • Fully paid within the window → PAID (excluded from this page).
 *
 * RULE 2 — payment_mode = annual_3yr (NEW burial added on a fully-paid
 *          Rule-1 record)
 *   • Must pay every year, for up to 3 years, from annual_due_date.
 *       0  – <1 yr overdue → NOTIFICATION (Year 1 unpaid)
 *       1  – <2 yrs        → WARNING       (Year 2 unpaid)
 *       2  – <3 yrs        → OVERDUE       (Year 3 unpaid)
 *       ≥3 yrs              → DELINQUENT   (ready to be flagged)
 *
 * RULE 3 — No penalties / interest, ever.
 *
 * THIS PAGE'S JOB: send/print courtesy reminders only. It never flags a
 * record Delinquent — that action lives in records.php / payments_history.php
 * (Review → Flag Delinquent → Columbarium Transfer). Records already
 * flagged (is_delinquent = 1) are excluded here.
 *
 * Tabs: [ Due Soon ] [ Notification ] [ Warning ] [ Overdue ] [ 4-Yr Notice ] [ For Pull-Out Review ]
 *
 * Each active record row has exactly TWO action buttons:
 *   1) Send Reminder Email  -> opens Email Modal -> POST send_reminder_email.php
 *   2) Print Reminder Letter -> opens Print Modal (Oton municipal letterhead) -> window.print()
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireStaff();

$pageTitle = 'Payment Reminders';
global $db;

// ══════════════════════════════════════════════════════════════════════
// LGU POLICY CONSTANTS (kept identical to records.php / payments_history.php
// PLUS the new Rule-1-only 4-Year Unpaid Notice constant)
// ══════════════════════════════════════════════════════════════════════
if (!defined('LGU_NICHE_5YR_YEARS'))      define('LGU_NICHE_5YR_YEARS', 5);
if (!defined('LGU_NICHE_WARNING_YEARS'))  define('LGU_NICHE_WARNING_YEARS', 4); // Rule 1 ONLY — pre-cliff notice
if (!defined('LGU_ANNUAL_NOTIFY_YEARS'))  define('LGU_ANNUAL_NOTIFY_YEARS', 1);
if (!defined('LGU_ANNUAL_WARNING_YEARS')) define('LGU_ANNUAL_WARNING_YEARS', 2);
if (!defined('LGU_ANNUAL_OVERDUE_YEARS')) define('LGU_ANNUAL_OVERDUE_YEARS', 3);
if (!defined('DUE_SOON_WINDOW_DAYS'))     define('DUE_SOON_WINDOW_DAYS', 30); // pre-due courtesy window

// ══════════════════════════════════════════════════════════════════════
// SHARED MONITORING ENGINE — must stay in sync with admin/reminders.php,
// records.php and payments_history.php so all pages agree. NOTE: the
// Rule-1 "4-Year Unpaid Notice" stage added here is specific to the
// reminder workflow — mirror this change in the other files if you want
// them to also recognize the 'niche_warning' status.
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
            $nichePaid = floatval($rec['total_paid'] ?? 0); // engine expects niche-specific paid here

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
                $burialTs      = strtotime($anchor);
                $fourYearTs    = strtotime('+' . LGU_NICHE_WARNING_YEARS . ' years', $burialTs);
                $thresholdTs   = strtotime('+' . LGU_NICHE_5YR_YEARS . ' years', $burialTs);
                $now           = time();
                $daysRemaining = (int)ceil(($thresholdTs - $now) / 86400);
                $out['threshold_date']    = date('Y-m-d', $thresholdTs);
                $out['days_to_threshold'] = $daysRemaining;

                if ($daysRemaining <= 0) {
                    // 5 years reached with zero payment → cliff
                    $out['monitoring_status'] = 'delinquent';
                } elseif ($now >= $fourYearTs) {
                    // 4 years reached, still within the 5th year — pre-cliff notice (Rule 1 ONLY)
                    // NOTE: floor (not round) to 1 decimal so this can never display as "5.0 yrs"
                    // while the record is still active/pre-cliff (days_to_threshold > 0) — rounding
                    // up would visually contradict the "4-Yr Notice" stage it's actually in.
                    $out['monitoring_status'] = 'niche_warning';
                    $out['years_overdue']     = floor((($now - $burialTs) / (365.25 * 86400)) * 10) / 10;
                } else {
                    $out['monitoring_status'] = 'active';
                }
            }
        }
        return $out;
    }
}

// ══════════════════════════════════════════════════════════════════════
// DB MIGRATION — idempotent, same columns as records.php / payments_history.php
// ══════════════════════════════════════════════════════════════════════
$migrationColumns = [
    'payment_mode'          => "ENUM('niche_5yr','annual_3yr') NOT NULL DEFAULT 'niche_5yr'",
    'linked_record_id'      => "INT NULL DEFAULT NULL",
    'annual_due_date'       => "DATE NULL DEFAULT NULL",
    'annual_years_unpaid'   => "TINYINT NOT NULL DEFAULT 0",
    'is_delinquent'         => "TINYINT(1) NOT NULL DEFAULT 0",
    'delinquent_flagged_at' => "DATETIME NULL DEFAULT NULL",
    'delinquent_reason'     => "VARCHAR(255) NULL DEFAULT NULL",
    'delinquent_notes'      => "TEXT NULL DEFAULT NULL",
    'reminder_sent_at'      => "DATETIME NULL DEFAULT NULL",
    'reminder_count'        => "SMALLINT NOT NULL DEFAULT 0",
    'reminder_stage'        => "VARCHAR(20) NULL DEFAULT NULL",
];
foreach ($migrationColumns as $colName => $colDef) {
    try {
        $db->query("SHOW COLUMNS FROM cemetery_records LIKE '$colName'");
        $exists = $db->single();
        if (!$exists) {
            $db->query("ALTER TABLE cemetery_records ADD COLUMN `$colName` $colDef");
            $db->execute();
        }
    } catch (\Throwable $e) { /* silently skip */ }
}

// ── FILTERS ──────────────────────────────────────────────────────────────────
$filters = [
    'search' => sanitize($_GET['search'] ?? ''),
    'tab'    => sanitize($_GET['tab']    ?? 'due_soon'),
    'letter' => sanitize($_GET['letter'] ?? ''),
];

$validTabs = ['due_soon', 'notification', 'warning', 'overdue', 'niche4yr', 'pullout'];
$activeTab = in_array($filters['tab'], $validTabs) ? $filters['tab'] : 'due_soon';

$activeLetter = '';
if (!empty($filters['letter'])) {
    $l = strtoupper(trim($filters['letter']));
    if (strlen($l) === 1 && $l >= 'A' && $l <= 'Z') $activeLetter = $l;
}

// ── MAIN QUERY (same shape as payments_history.php's active-record query) ────
$whereClauses = [
    "cr.is_locked = 0",
    "cr.is_delinquent = 0",
    "UPPER(TRIM(cr.status)) NOT IN ('APPROVED_PULLOUT','FOR_PULLOUT_REVIEW','PULLED_OUT','EXHUMED','DELINQUENT')",
];
$bindings = [];

if (!empty($filters['search'])) {
    $s = '%' . $filters['search'] . '%';
    $whereClauses[] = "(cr.deceased_name LIKE :s1 OR cr.payer_name LIKE :s2 OR cr.record_code LIKE :s3)";
    $bindings[':s1'] = $s;
    $bindings[':s2'] = $s;
    $bindings[':s3'] = $s;
}
if (!empty($activeLetter)) {
    $whereClauses[] = "cr.payer_name LIKE :alpha";
    $bindings[':alpha'] = $activeLetter . '%';
}

$whereSQL = 'WHERE ' . implode(' AND ', $whereClauses);

$sql = "
    SELECT
        cr.id,
        cr.record_code,
        cr.deceased_name,
        cr.address,
        cr.date_of_death,
        cr.burial_date,
        cr.grave_type,
        cr.block,
        cr.lot,
        cr.layer,
        cr.payer_name,
        cr.payer_contact,
        cr.email,
        cr.particulars,
        cr.status         AS record_status,
        cr.created_at,
        cr.payment_mode,
        cr.annual_due_date,
        COALESCE(cr.total_due,       0) AS niche_due,
        COALESCE(cr.maintenance_due, 0) AS maintenance_due,
        COALESCE(cr.exhume_due,      0) AS exhume_due,
        COALESCE(ps.niche_paid,       0) AS niche_paid,
        COALESCE(ps.maintenance_paid, 0) AS maintenance_paid,
        COALESCE(ps.exhume_paid,      0) AS exhume_paid,
        GREATEST(0, COALESCE(cr.total_due,       0) - COALESCE(ps.niche_paid,       0)) AS niche_balance,
        GREATEST(0, COALESCE(cr.maintenance_due, 0) - COALESCE(ps.maintenance_paid, 0)) AS maint_balance,
        GREATEST(0, COALESCE(cr.exhume_due,      0) - COALESCE(ps.exhume_paid,      0)) AS exhume_balance,
        COALESCE(ps.total_paid, 0)  AS total_paid_all,
        COALESCE(ps.pay_count,  0)  AS pay_count,
        p_last.latest_date          AS last_payment_date,
        p_last.or_number            AS last_or
    FROM cemetery_records cr
    LEFT JOIN (
        SELECT record_id,
            SUM(CASE WHEN particulars='New Niche'       THEN amount ELSE 0 END) AS niche_paid,
            SUM(CASE WHEN particulars='Maintenance Fee' THEN amount ELSE 0 END) AS maintenance_paid,
            SUM(CASE WHEN particulars='Exhume'          THEN amount ELSE 0 END) AS exhume_paid,
            SUM(amount)    AS total_paid,
            COUNT(*)       AS pay_count
        FROM payments WHERE status='confirmed' GROUP BY record_id
    ) ps ON ps.record_id = cr.id
    LEFT JOIN (
        SELECT p1.record_id, p1.date_paid AS latest_date, p1.or_number
        FROM payments p1
        INNER JOIN (SELECT record_id, MAX(id) AS max_id FROM payments WHERE status='confirmed' GROUP BY record_id) p2
            ON p1.id = p2.max_id
        WHERE p1.status='confirmed'
    ) p_last ON p_last.record_id = cr.id
    {$whereSQL}
    ORDER BY cr.deceased_name ASC
";

$db->query($sql);
foreach ($bindings as $k => $v) $db->bind($k, $v);
$rawRecords = $db->resultSet() ?: [];

// ── COMPUTE MONITORING STATUS (shared engine) + BUCKET INTO TABS ──────────────
$dueSoonRecords = $notificationRecords = $warningRecords = $overdueRecords = $niche4yrRecords = $pulloutRecords = [];

foreach ($rawRecords as &$r) {
    $nichePaid  = floatval($r['niche_paid']);
    $maintPaid  = floatval($r['maintenance_paid']);
    $exhumePaid = floatval($r['exhume_paid']);
    $nicheDue   = floatval($r['niche_due']);
    $maintDue   = floatval($r['maintenance_due']);
    $exhumeDue  = floatval($r['exhume_due']);

    $r['total_due_all']  = $nicheDue + $maintDue + $exhumeDue;
    $r['total_paid_all'] = $nichePaid + $maintPaid + $exhumePaid;
    $r['total_balance']  = max(0, floatval($r['niche_balance']) + floatval($r['maint_balance']) + floatval($r['exhume_balance']));

    // Location string
    $locParts = [];
    if (!empty($r['block'])) $locParts[] = 'Block ' . $r['block'];
    if (!empty($r['lot']))   $locParts[] = 'Lot '   . $r['lot'];
    if (!empty($r['layer'])) $locParts[] = 'Layer '  . $r['layer'];
    $r['location_str'] = implode(' • ', $locParts) ?: '—';

    // Run the shared LGU engine (feed niche-specific paid as 'total_paid', like payments_history.php does)
    $engineInput = $r;
    $engineInput['total_paid'] = $nichePaid;
    $mon = lguComputeMonitoring($engineInput);
    $r   = array_merge($r, $mon);

    if ($r['monitoring_status'] === 'paid') continue; // fully settled — nothing to remind about

    // Bucket
    if ($r['monitoring_status'] === 'active') {
        if ($r['days_to_threshold'] !== null && $r['days_to_threshold'] <= DUE_SOON_WINDOW_DAYS && $r['days_to_threshold'] > 0) {
            $r['reminder_status'] = 'DUE_SOON';
            $dueSoonRecords[] = $r;
        }
        // active & not yet within the due-soon window → nothing to do yet, skip
    } elseif ($r['monitoring_status'] === 'notification') {
        $r['reminder_status'] = 'NOTIFICATION';
        $notificationRecords[] = $r;
    } elseif ($r['monitoring_status'] === 'warning') {
        $r['reminder_status'] = 'WARNING';
        $warningRecords[] = $r;
    } elseif ($r['monitoring_status'] === 'overdue') {
        $r['reminder_status'] = 'OVERDUE';
        $overdueRecords[] = $r;
    } elseif ($r['monitoring_status'] === 'niche_warning') {
        // Rule 1 ONLY — 4 years unpaid, one year left before the 5-year cliff
        $r['reminder_status'] = 'NICHE_4YR_NOTICE';
        $niche4yrRecords[] = $r;
    } elseif ($r['monitoring_status'] === 'delinquent') {
        $r['reminder_status'] = 'FOR_PULLOUT_REVIEW';
        $pulloutRecords[] = $r;
    }
}
unset($r);

// Sort: due-soon by nearest first; staged reminders by most-overdue first
usort($dueSoonRecords,     fn($a, $b) => ($a['days_to_threshold'] ?? 9999) <=> ($b['days_to_threshold'] ?? 9999));
usort($notificationRecords,fn($a, $b) => ($b['years_overdue'] ?? 0) <=> ($a['years_overdue'] ?? 0));
usort($warningRecords,     fn($a, $b) => ($b['years_overdue'] ?? 0) <=> ($a['years_overdue'] ?? 0));
usort($overdueRecords,     fn($a, $b) => ($b['years_overdue'] ?? 0) <=> ($a['years_overdue'] ?? 0));
usort($niche4yrRecords,    fn($a, $b) => ($b['years_overdue'] ?? 0) <=> ($a['years_overdue'] ?? 0));
usort($pulloutRecords,     fn($a, $b) => ($b['years_overdue'] ?? 0) <=> ($a['years_overdue'] ?? 0));

$countDueSoon      = count($dueSoonRecords);
$countNotification = count($notificationRecords);
$countWarning      = count($warningRecords);
$countOverdue      = count($overdueRecords);
$countNiche4yr     = count($niche4yrRecords);
$countPullout      = count($pulloutRecords);
$totalAll          = $countDueSoon + $countNotification + $countWarning + $countOverdue + $countNiche4yr + $countPullout;

// Active tab data
$activeRecords = match($activeTab) {
    'notification' => $notificationRecords,
    'warning'      => $warningRecords,
    'overdue'      => $overdueRecords,
    'niche4yr'     => $niche4yrRecords,
    'pullout'      => $pulloutRecords,
    default        => $dueSoonRecords,
};

// ── REMINDER LOG ──────────────────────────────────────────────────────────────
$logStatus = [];
if (!empty($rawRecords)) {
    $ids = array_unique(array_column($rawRecords, 'id'));
    if (!empty($ids)) {
        $inList = implode(',', array_map('intval', $ids));
        try {
            $db->query("
                SELECT record_id,
                    MAX(CASE WHEN action_type='email' THEN sent_at END) AS last_email_at,
                    MAX(CASE WHEN action_type='print' THEN sent_at END) AS last_print_at,
                    COUNT(*) AS total_sent
                FROM reminder_logs WHERE record_id IN ({$inList}) GROUP BY record_id
            ");
            foreach (($db->resultSet() ?: []) as $lg) $logStatus[$lg['record_id']] = $lg;
        } catch (\Throwable $e) { /* table may not exist yet */ }
    }
}

// ── LGU / MUNICIPAL LETTERHEAD SETTINGS ────────────────────────────────────────
if (!defined('LGU_COUNTRY'))      define('LGU_COUNTRY', 'REPUBLIC OF THE PHILIPPINES');
if (!defined('LGU_MUNICIPALITY')) define('LGU_MUNICIPALITY', 'MUNICIPALITY OF OTON');
if (!defined('LGU_PROVINCE'))     define('LGU_PROVINCE', 'PROVINCE OF ILOILO');
if (!defined('LGU_OFFICE_NAME'))  define('LGU_OFFICE_NAME', 'MUNICIPAL CEMETERY OFFICE');
if (!defined('LGU_OFFICE_PHONE')) define('LGU_OFFICE_PHONE', '(033) 335-3530 | +63 917 410 2117');
if (!defined('LGU_OFFICE_EMAIL')) define('LGU_OFFICE_EMAIL', 'meedooton.lgu@gmail.com');
if (!defined('LGU_OFFICE_WEB'))   define('LGU_OFFICE_WEB', 'https://www.oton.gov.ph');
// Official Bayan ng Oton seal/logo, embedded directly as base64 so the print
// notice always renders the real seal regardless of server file paths. If you
// would rather serve it from a file instead, just replace the data-URI string
// below with a normal path, e.g. '../assets/img/oton-seal.png'.
if (!defined('LGU_SEAL_URL'))     define('LGU_SEAL_URL', 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAANwAAADcCAYAAAAbWs+BAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAgAElEQVR4nOydd5xU1d3/91umAV8yQEQ='); // NOTE: replace with the full seal PNG base64 from admin/reminders.php, or point to a shared image file such as '../assets/img/oton-seal.png'.
?>
<?php include_once __DIR__ . '/../templates/header.php'; ?>

<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=JetBrains+Mono:wght@400;500;700&display=swap" rel="stylesheet">

<style>
/* ══════════════════════════════════════════════════════════════════
   REMINDERS — LGU Cemetery · Compact Dense Layout (6-stage engine)
   ══════════════════════════════════════════════════════════════════ */
:root {
    --bg:      #f1f5f9;
    --surface: #ffffff;
    --border:  #e2e8f0;
    --navy:    #0d1b2a;
    --ink:     #1e293b;
    --sub:     #64748b;
    --muted:   #94a3b8;
    --accent:  #2563eb;
    --radius:  10px;
    --shadow:  0 1px 8px rgba(13,27,42,.07);
}

*, *::before, *::after { box-sizing: border-box; }
.rm-page { font-family: 'Inter', sans-serif; background: var(--bg); min-height: 100vh; color: var(--ink); font-size: 13px; }

/* ── PAGE HEADER ── */
.rm-hdr {
    background: linear-gradient(135deg, #0d1b2a 0%, #1a3a60 55%, #0d2540 100%);
    border-radius: var(--radius);
    padding: 1rem 1.4rem;
    margin-bottom: 1rem;
    display: flex; align-items: center; justify-content: space-between;
    flex-wrap: wrap; gap: .75rem;
    box-shadow: 0 4px 20px rgba(13,27,42,.22);
}
.rm-hdr h1 { margin: 0; font-size: 1.1rem; font-weight: 700; color: #fff; display: flex; align-items: center; gap: .5rem; letter-spacing: -.015em; }
.rm-hdr p  { margin: .2rem 0 0; color: rgba(255,255,255,.45); font-size: .7rem; }
.rm-hdr-right { display: flex; gap: .4rem; flex-wrap: wrap; align-items: center; }

.rm-btn { display: inline-flex; align-items: center; gap: .3rem; padding: .35rem .85rem; border-radius: 7px; font-size: .72rem; font-weight: 600; text-decoration: none; border: none; cursor: pointer; transition: all .15s; white-space: nowrap; font-family: 'Inter', sans-serif; }
.rm-btn:hover { transform: translateY(-1px); text-decoration: none; }
.rm-btn-ghost   { background: rgba(255,255,255,.1); color: #fff; border: 1px solid rgba(255,255,255,.18); }
.rm-btn-ghost:hover { background: rgba(255,255,255,.2); color: #fff; }
.rm-btn-primary { background: var(--accent); color: #fff; }
.rm-btn-primary:hover { background: #1d4ed8; color: #fff; }
.rm-btn-danger  { background: #dc2626; color: #fff; }
.rm-btn-danger:hover  { background: #b91c1c; color: #fff; }
.rm-btn-purple  { background: #7c3aed; color: #fff; }
.rm-btn-purple:hover  { background: #6d28d9; color: #fff; }

/* ── COMPACT STAT CARDS (6 columns) ── */
.rm-counters {
    display: grid;
    grid-template-columns: repeat(6, 1fr);
    gap: .6rem;
    margin-bottom: .9rem;
}
@media (max-width: 1300px) { .rm-counters { grid-template-columns: repeat(3, 1fr); } }
@media (max-width: 767px)  { .rm-counters { grid-template-columns: 1fr 1fr; } }

.rm-counter {
    background: var(--surface);
    border: 1.5px solid var(--border);
    border-radius: var(--radius);
    padding: .75rem .85rem;
    cursor: pointer; text-decoration: none; color: var(--ink);
    transition: all .18s;
    display: flex; align-items: center; gap: .6rem;
    position: relative; overflow: hidden;
    box-shadow: var(--shadow);
}
.rm-counter::before {
    content: ''; position: absolute; left: 0; top: 0; bottom: 0; width: 3px; border-radius: 10px 0 0 10px;
}
.rm-counter:hover { transform: translateY(-2px); box-shadow: 0 4px 16px rgba(13,27,42,.1); text-decoration: none; color: var(--ink); }
.rm-counter.active { border-color: transparent; }
.rm-counter-icon { width: 32px; height: 32px; border-radius: 8px; display: flex; align-items: center; justify-content: center; font-size: .9rem; flex-shrink: 0; }
.rm-counter-num  { font-family: 'JetBrains Mono', monospace; font-size: 1.4rem; font-weight: 700; line-height: 1; }
.rm-counter-lbl  { font-size: .66rem; font-weight: 600; color: var(--sub); }
.rm-counter-sub  { font-size: .58rem; color: var(--muted); }

.rm-cnt-due::before      { background: #f59e0b; }
.rm-cnt-due .rm-counter-icon  { background: #fef3c7; color: #b45309; }
.rm-cnt-due .rm-counter-num   { color: #b45309; }
.rm-cnt-due.active             { border-color: #f59e0b; box-shadow: 0 0 0 2px rgba(245,158,11,.15); }

.rm-cnt-notif::before      { background: #eab308; }
.rm-cnt-notif .rm-counter-icon  { background: #fef9c3; color: #713f12; }
.rm-cnt-notif .rm-counter-num   { color: #713f12; }
.rm-cnt-notif.active             { border-color: #eab308; box-shadow: 0 0 0 2px rgba(234,179,8,.15); }

.rm-cnt-warn::before      { background: #ea580c; }
.rm-cnt-warn .rm-counter-icon  { background: #ffedd5; color: #c2410c; }
.rm-cnt-warn .rm-counter-num   { color: #c2410c; animation: pulse-num 2s infinite; }
@keyframes pulse-num { 0%,100%{opacity:1} 50%{opacity:.65} }
.rm-cnt-warn.active             { border-color: #ea580c; box-shadow: 0 0 0 2px rgba(234,88,12,.15); }

.rm-cnt-over::before      { background: #dc2626; }
.rm-cnt-over .rm-counter-icon  { background: #fee2e2; color: #dc2626; }
.rm-cnt-over .rm-counter-num   { color: #dc2626; animation: pulse-num 1.2s infinite; }
.rm-cnt-over.active             { border-color: #dc2626; box-shadow: 0 0 0 2px rgba(220,38,38,.18); }

.rm-cnt-niche4yr::before      { background: #0f766e; }
.rm-cnt-niche4yr .rm-counter-icon  { background: #ccfbf1; color: #0f766e; }
.rm-cnt-niche4yr .rm-counter-num   { color: #0f766e; animation: pulse-num 1.6s infinite; }
.rm-cnt-niche4yr.active             { border-color: #0f766e; box-shadow: 0 0 0 2px rgba(15,118,110,.15); }

.rm-cnt-pullout::before      { background: #7c3aed; }
.rm-cnt-pullout .rm-counter-icon  { background: #f5f3ff; color: #6d28d9; }
.rm-cnt-pullout .rm-counter-num   { color: #6d28d9; animation: blink-num 1s infinite; }
@keyframes blink-num { 0%,100%{opacity:1} 50%{opacity:.5} }
.rm-cnt-pullout.active             { border-color: #7c3aed; box-shadow: 0 0 0 2px rgba(124,58,237,.2); }

/* ── LGU POLICY STRIP ── */
.lgu-strip {
    background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 8px;
    padding: .5rem .9rem; margin-bottom: .8rem;
    display: flex; align-items: center; gap: .6rem; flex-wrap: wrap;
    font-size: .68rem; color: #1e40af;
}
.lgu-tag {
    display: inline-flex; align-items: center; gap: .22rem;
    background: #dbeafe; border: 1px solid #93c5fd; border-radius: 20px;
    padding: .14rem .55rem; font-size: .63rem; font-weight: 600; color: #1d4ed8;
    white-space: nowrap;
}
.lgu-tag-green  { background: #dcfce7; border-color: #86efac; color: #166534; }
.lgu-tag-teal   { background: #ccfbf1; border-color: #5eead4; color: #0f766e; }
.lgu-tag-purple { background: #f5f3ff; border-color: #ddd6fe; color: #5b21b6; }
.lgu-tag-red    { background: #fee2e2; border-color: #fca5a5; color: #991b1b; }

/* ── SEARCH + FILTER BAR ── */
.rm-filter-bar {
    background: var(--surface); border: 1px solid var(--border);
    border-radius: var(--radius); padding: .65rem 1rem;
    margin-bottom: .65rem; box-shadow: var(--shadow);
}
.rm-filter-bar .form-label { font-size: .63rem; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; color: var(--sub); margin-bottom: .2rem; display: block; }
.rm-filter-bar .form-control { font-size: .8rem; color: var(--ink) !important; background: #f8fafc !important; border: 1.5px solid var(--border); border-radius: 7px; padding: .38rem .75rem; font-family: 'Inter', sans-serif; transition: border-color .15s; }
.rm-filter-bar .form-control:focus { border-color: var(--accent); box-shadow: 0 0 0 3px rgba(37,99,235,.08); outline: none; }
.rm-filter-bar .form-control::placeholder { color: var(--muted) !important; }

/* ── A-Z BAR ── */
.rm-az-bar {
    background: var(--surface); border: 1px solid var(--border);
    border-radius: 8px; padding: .5rem .9rem;
    margin-bottom: .65rem; box-shadow: var(--shadow);
    display: flex; align-items: center; gap: .4rem; flex-wrap: wrap;
}
.rm-az-bar-label { font-size: .62rem; font-weight: 600; text-transform: uppercase; letter-spacing: .06em; color: var(--muted); flex-shrink: 0; }
.rm-az-letters   { display: flex; flex-wrap: wrap; gap: .2rem; flex: 1; }
.rm-az-letter {
    display: inline-flex; align-items: center; justify-content: center;
    width: 24px; height: 24px; border-radius: 5px; font-size: .67rem; font-weight: 600;
    text-decoration: none; border: 1px solid var(--border); color: var(--sub);
    background: #f8fafc; transition: all .15s; font-family: 'Inter', sans-serif; flex-shrink: 0;
}
.rm-az-letter:hover { background: var(--accent); color: #fff; border-color: var(--accent); text-decoration: none; }
.rm-az-letter.active { background: var(--accent); color: #fff; border-color: #1d4ed8; }
.rm-az-all { width: auto; padding: 0 .6rem; background: #f1f5f9; color: #334155; border-color: #cbd5e1; font-size: .63rem; }
.rm-az-all.active { background: #0f172a; color: #fff; border-color: #0f172a; }
.rm-az-badge {
    display: inline-flex; align-items: center; gap: .3rem;
    background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 20px;
    padding: .18rem .65rem; font-size: .65rem; font-weight: 600; color: #1d4ed8;
    white-space: nowrap; margin-left: auto; flex-shrink: 0;
}

/* ── TABS ── */
.rm-tabs-bar {
    display: flex; gap: .4rem; flex-wrap: wrap;
    background: var(--surface); border: 1px solid var(--border);
    border-radius: var(--radius); padding: .55rem .8rem;
    margin-bottom: .9rem; box-shadow: var(--shadow);
    align-items: center;
}
.rm-tab {
    display: inline-flex; align-items: center; gap: .38rem;
    padding: .4rem .85rem; border-radius: 7px; font-size: .72rem; font-weight: 600;
    text-decoration: none; border: 1.5px solid transparent; cursor: pointer;
    transition: all .15s; white-space: nowrap; font-family: 'Inter', sans-serif;
    color: var(--sub); background: #f8fafc; border-color: var(--border);
}
.rm-tab:hover { transform: translateY(-1px); text-decoration: none; }
.rm-tab .tab-cnt { font-family: 'JetBrains Mono', monospace; font-size: .8rem; font-weight: 700; }

.rm-tab-due:hover     { background: #fef9c3; color: #92400e; border-color: #fcd34d; }
.rm-tab-due.tab-on    { background: #fef3c7; color: #92400e; border-color: #fcd34d; box-shadow: 0 2px 8px rgba(245,158,11,.15); }
.rm-tab-notif:hover   { background: #fefce8; color: #713f12; border-color: #fde68a; }
.rm-tab-notif.tab-on  { background: #fefce8; color: #713f12; border-color: #fde68a; box-shadow: 0 2px 8px rgba(234,179,8,.15); }
.rm-tab-warn:hover    { background: #fff7ed; color: #7c2d12; border-color: #fb923c; }
.rm-tab-warn.tab-on   { background: #fff7ed; color: #7c2d12; border-color: #fb923c; box-shadow: 0 2px 8px rgba(234,88,12,.15); }
.rm-tab-over:hover    { background: #fef2f2; color: #991b1b; border-color: #fca5a5; }
.rm-tab-over.tab-on   { background: #fef2f2; color: #991b1b; border-color: #fca5a5; box-shadow: 0 2px 8px rgba(220,38,38,.15); }
.rm-tab-niche4yr:hover    { background: #ccfbf1; color: #0f766e; border-color: #5eead4; }
.rm-tab-niche4yr.tab-on   { background: #ccfbf1; color: #0f766e; border-color: #5eead4; box-shadow: 0 2px 8px rgba(15,118,110,.18); }
.rm-tab-pullout:hover  { background: #180000; color: #fca5a5; border-color: #7f1d1d; }
.rm-tab-pullout.tab-on { background: #180000; color: #fca5a5; border-color: #7f1d1d; box-shadow: 0 3px 10px rgba(220,38,38,.3); }
.rm-tab-pullout.tab-on .tab-cnt { animation: blink-cnt 1.2s infinite; }
@keyframes blink-cnt { 0%,100%{opacity:1} 50%{opacity:.45} }
.rm-tab-pulse { display: inline-block; width: 6px; height: 6px; border-radius: 50%; background: #dc2626; animation: blink-dot 1s infinite; flex-shrink: 0; }
@keyframes blink-dot { 0%,100%{opacity:1} 50%{opacity:.1} }

/* ══════════════════════════════════════════════════════
   COMPACT RECORD ROWS
══════════════════════════════════════════════════════ */
.rm-table-wrap {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: var(--radius);
    box-shadow: var(--shadow);
    overflow: hidden;
}

.rm-col-header {
    display: grid;
    grid-template-columns: 130px 1fr 90px 110px 90px 100px 110px 110px 90px;
    gap: 0;
    background: #f8fafc;
    border-bottom: 1.5px solid var(--border);
    padding: .38rem .9rem;
    font-size: .6rem; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; color: var(--muted);
}
.rm-col-header span { padding: 0 .3rem; }

.rm-row {
    border-bottom: 1px solid var(--border);
    transition: background .12s;
}
.rm-row:last-child { border-bottom: none; }
.rm-row:hover { background: #f8fafc; }

.rm-row-pullout { background: #0a0000 !important; border-bottom-color: #2d0000 !important; }
.rm-row-pullout:hover { background: #100000 !important; }

.rm-row-main {
    display: grid;
    grid-template-columns: 130px 1fr 90px 110px 90px 100px 110px 110px 90px;
    gap: 0;
    align-items: center;
    padding: .5rem .9rem;
    cursor: default;
    min-height: 48px;
}
.rm-row-cell { padding: 0 .3rem; overflow: hidden; }

.cell-code { font-family: 'JetBrains Mono', monospace; font-size: .69rem; font-weight: 700; color: var(--accent); }
.rm-row-pullout .cell-code { color: #fca5a5; }
.cell-name-main { font-size: .78rem; font-weight: 600; color: var(--ink); line-height: 1.3; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.rm-row-pullout .cell-name-main { color: #fca5a5; }
.cell-name-sub  { font-size: .62rem; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.rm-row-pullout .cell-name-sub { color: #6b3333; }
.cell-loc { font-size: .67rem; color: var(--sub); }
.rm-row-pullout .cell-loc { color: #7f4040; }
.cell-thresh { font-size: .7rem; font-weight: 600; }
.cell-days { font-family: 'JetBrains Mono', monospace; font-size: .7rem; font-weight: 700; }
.cell-bal { font-family: 'JetBrains Mono', monospace; font-size: .72rem; font-weight: 700; color: #dc2626; }
.rm-row-pullout .cell-bal { color: #fca5a5; }
.cell-paid { font-family: 'JetBrains Mono', monospace; font-size: .7rem; color: #16a34a; }
.rm-row-pullout .cell-paid { color: #4ade80; }

.chip {
    display: inline-flex; align-items: center; gap: .2rem;
    font-size: .6rem; font-weight: 700; padding: .15rem .5rem; border-radius: 20px;
    white-space: nowrap; letter-spacing: .03em;
}
.chip-mode-a { background: #e0e7ff; color: #3730a3; border: 1px solid #c7d2fe; }
.chip-mode-b { background: #fce7f3; color: #86198f; border: 1px solid #f5d0fe; }
.chip-due     { background: #fef3c7; color: #92400e; border: 1px solid #fde68a; }
.chip-notif   { background: #fefce8; color: #713f12; border: 1px solid #fde68a; }
.chip-warn    { background: #fff7ed; color: #7c2d12; border: 1px solid #fed7aa; animation: pulse-badge 1.4s infinite; }
.chip-over    { background: #fef2f2; color: #991b1b; border: 1px solid #fca5a5; animation: pulse-badge 1s infinite; }
.chip-niche4yr{ background: #ccfbf1; color: #0f766e; border: 1px solid #5eead4; animation: pulse-badge 1.6s infinite; }
.chip-pullout { background: #1a0000; color: #fca5a5; border: 1px solid #7f1d1d; animation: blink-badge .8s infinite; }
@keyframes pulse-badge { 0%,100%{opacity:1} 50%{opacity:.65} }
@keyframes blink-badge { 0%,100%{opacity:1} 50%{opacity:.55} }
.chip-days-due    { background: #fef9c3; color: #78350f; }
.chip-days-notif  { background: #fefce8; color: #713f12; }
.chip-days-warn   { background: #fff3e6; color: #9a3412; }
.chip-days-over   { background: #fee2e2; color: #991b1b; }
.chip-days-niche4yr{ background: #ccfbf1; color: #0f766e; }
.chip-days-pullout{ background: #1a0000; color: #fca5a5; }

.rm-row-actions {
    display: flex; align-items: center; gap: .3rem; flex-wrap: wrap;
    padding: .35rem .9rem .45rem;
    border-top: 1px dashed #f1f5f9;
    background: #fcfcfd;
}
.rm-row-pullout .rm-row-actions { border-top-color: #200000; background: #0d0000; }

.act-btn {
    display: inline-flex; align-items: center; gap: .25rem;
    padding: .28rem .7rem; border-radius: 6px; font-size: .67rem; font-weight: 600;
    border: 1px solid; cursor: pointer; transition: all .14s;
    text-decoration: none; font-family: 'Inter', sans-serif; white-space: nowrap; background: transparent;
}
.act-btn:hover { transform: translateY(-1px); text-decoration: none; }
.act-email    { color: #0369a1; border-color: #7dd3fc; background: #f0f9ff; }
.act-email:hover { background: #0369a1; color: #fff; }
.act-print    { color: #15803d; border-color: #86efac; background: #f0fdf4; }
.act-print:hover { background: #15803d; color: #fff; }
.act-review   { color: #6d28d9; border-color: #ddd6fe; background: #f5f3ff; }
.act-review:hover { background: #6d28d9; color: #fff; }
.act-expand   { color: var(--sub); border-color: var(--border); background: var(--surface); margin-left: auto; }
.act-expand:hover { color: var(--ink); background: #f1f5f9; }

.sent-badge { display: inline-flex; align-items: center; gap: .22rem; font-size: .58rem; font-weight: 700; padding: 1px 5px; border-radius: 8px; background: #dcfce7; color: #166534; border: 1px solid #86efac; }

/* ── EXPAND PANEL ── */
.rm-detail-panel {
    border-top: 1px dashed #e2e8f0;
    padding: .75rem .9rem;
    display: none;
    background: #fafbfc;
}
.rm-row-pullout .rm-detail-panel { background: #080000; border-top-color: #2d0000; }
.rm-detail-panel.open { display: block; animation: slideDown .18s ease; }
@keyframes slideDown { from { opacity:0; transform:translateY(-4px); } to { opacity:1; transform:translateY(0); } }

.rm-detail-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: .75rem; }

.rm-detail-section { }
.rm-detail-sec-title {
    font-size: .58rem; font-weight: 700; text-transform: uppercase; letter-spacing: .08em;
    color: var(--muted); margin-bottom: .4rem; padding-bottom: .25rem;
    border-bottom: 1px solid var(--border);
    display: flex; align-items: center; gap: .3rem;
}
.rm-row-pullout .rm-detail-sec-title { border-bottom-color: #2d0000; color: #6b3333; }

.rm-detail-row { margin-bottom: .38rem; }
.rm-detail-lbl { font-size: .57rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--muted); }
.rm-detail-val { font-size: .74rem; font-weight: 500; color: var(--ink); line-height: 1.35; }
.rm-row-pullout .rm-detail-val { color: #e0c0c0; }
.rm-detail-val.code-val { font-family: 'JetBrains Mono', monospace; font-size: .7rem; color: var(--accent); background: #eff6ff; padding: 1px 5px; border-radius: 4px; display: inline-block; }
.rm-row-pullout .rm-detail-val.code-val { color: #fca5a5; background: #2d0000; }

.rm-pay-mini { background: var(--surface); border: 1px solid var(--border); border-radius: 7px; padding: .5rem .7rem; }
.rm-row-pullout .rm-pay-mini { background: #100000; border-color: #2d0000; }
.rm-pay-mini-row { display: flex; justify-content: space-between; font-size: .7rem; padding: .18rem 0; border-bottom: 1px solid #f1f5f9; }
.rm-row-pullout .rm-pay-mini-row { border-bottom-color: #2d0000; }
.rm-pay-mini-row:last-child { border-bottom: none; }
.rm-pay-mini-lbl { color: var(--sub); font-size: .67rem; }
.rm-row-pullout .rm-pay-mini-lbl { color: #6b3333; }
.rm-pay-mini-val { font-family: 'JetBrains Mono', monospace; font-weight: 600; font-size: .7rem; }
.rm-pay-mini-val.green { color: #16a34a; }
.rm-row-pullout .rm-pay-mini-val.green { color: #4ade80; }
.rm-pay-mini-val.red { color: #dc2626; }
.rm-row-pullout .rm-pay-mini-val.red { color: #fca5a5; }

.rm-thresh-mini { background: var(--surface); border: 1px solid #fde68a; border-radius: 7px; padding: .5rem .7rem; margin-top: .4rem; }
.rm-thresh-mini.t-warn    { border-color: #fb923c; }
.rm-thresh-mini.t-over    { border-color: #dc2626; }
.rm-thresh-mini.t-niche4yr{ border-color: #5eead4; background: #f0fdfa; }
.rm-thresh-mini.t-pullout { border-color: #7c3aed; background: #100000; }
.rm-thresh-mini-row { display: flex; justify-content: space-between; font-size: .7rem; padding: .16rem 0; }
.rm-thresh-mini-lbl { color: var(--sub); font-size: .67rem; }
.rm-row-pullout .rm-thresh-mini-lbl { color: #6b3333; }
.rm-thresh-mini-val { font-weight: 600; font-size: .7rem; color: var(--ink); }
.rm-row-pullout .rm-thresh-mini-val { color: #e0c0c0; }

.rm-mini-progress { height: 3px; background: #e2e8f0; border-radius: 2px; margin-top: .45rem; overflow: hidden; }
.rm-mini-bar { height: 100%; background: #16a34a; border-radius: 2px; transition: width .7s ease; }

/* ── EMPTY STATE ── */
.rm-empty { text-align: center; padding: 2.5rem 1.5rem; }
.rm-empty i { font-size: 2rem; color: #cbd5e1; display: block; margin-bottom: .75rem; }
.rm-empty h5 { color: var(--sub); font-weight: 600; margin-bottom: .3rem; font-size: .88rem; }
.rm-empty p  { color: var(--muted); font-size: .76rem; }

/* ── FOOTER SUMMARY ── */
.rm-footer-summary {
    background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius);
    padding: .55rem 1rem; margin-top: .85rem;
    display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: .6rem;
    font-size: .72rem; color: var(--sub); box-shadow: var(--shadow);
}

/* ── TOAST ── */
.rm-toast {
    position: fixed; bottom: 18px; right: 18px; z-index: 9999;
    background: #fff; border: 1px solid #e2e8f0; border-radius: 10px;
    box-shadow: 0 6px 22px rgba(0,0,0,.13); padding: .7rem 1rem;
    display: flex; align-items: center; gap: .55rem;
    font-size: .76rem; font-weight: 600; color: var(--ink);
    min-width: 220px; max-width: 380px;
    transform: translateY(70px); opacity: 0;
    transition: transform .28s cubic-bezier(.34,1.56,.64,1), opacity .2s;
    pointer-events: none; font-family: 'Inter', sans-serif;
}
.rm-toast.show { transform: translateY(0); opacity: 1; pointer-events: auto; }
.rm-toast.t-ok  { border-left: 3px solid #16a34a; }
.rm-toast.t-err { border-left: 3px solid #dc2626; }
.rm-toast.t-inf { border-left: 3px solid var(--accent); }

/* ── MODAL ── */
.rm-modal .modal-content { border-radius: 12px; border: none; box-shadow: 0 20px 60px rgba(0,0,0,.18); font-family: 'Inter', sans-serif; }
.rm-modal-hdr {
    background: linear-gradient(135deg, #0d1b2a, #1a3a60);
    border-radius: 12px 12px 0 0;
    padding: .8rem 1.2rem;
    display: flex; align-items: center; justify-content: space-between;
}
.rm-modal-hdr h6 { color: #fff; font-weight: 600; font-size: .85rem; margin: 0; display: flex; align-items: center; gap: .4rem; }

/* Email modal record card */
.em-card { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; overflow: hidden; margin-bottom: 12px; }
.em-card-hdr { background: linear-gradient(90deg,#0d1b2a,#1a3a60); padding: 9px 14px; display: flex; align-items: center; justify-content: space-between; }
.em-card-code { font-family: 'JetBrains Mono', monospace; font-size: .72rem; font-weight: 700; color: #93c5fd; }
.em-card-name { font-size: .72rem; font-weight: 600; color: #fff; margin-left: 10px; }
.em-badge { display: inline-flex; align-items: center; gap: .2rem; font-size: .62rem; font-weight: 700; padding: .12rem .5rem; border-radius: 20px; border: 1px solid; }
.em-badge-due     { background: #fef3c7; color: #92400e; border-color: #fde68a; }
.em-badge-notif   { background: #fefce8; color: #713f12; border-color: #fde68a; }
.em-badge-warn    { background: #fff7ed; color: #7c2d12; border-color: #fed7aa; }
.em-badge-over    { background: #fee2e2; color: #991b1b; border-color: #fca5a5; }
.em-badge-niche4yr{ background: #ccfbf1; color: #0f766e; border-color: #5eead4; }
.em-badge-pullout { background: #f5f3ff; color: #5b21b6; border-color: #ddd6fe; }
.em-card-body { padding: 10px 14px; }

.em-section { margin-bottom: 10px; }
.em-section:last-child { margin-bottom: 0; }
.em-section-title { font-size: .6rem; font-weight: 700; text-transform: uppercase; letter-spacing: .07em; color: var(--muted); margin-bottom: .4rem; display: flex; align-items: center; gap: .3rem; padding-bottom: .25rem; border-bottom: 1px solid #f1f5f9; }
.em-row { display: flex; justify-content: space-between; align-items: flex-start; padding: .24rem 0; border-bottom: 1px solid #f8fafc; font-size: .76rem; }
.em-row:last-child { border-bottom: none; }
.em-lbl { color: var(--sub); font-size: .72rem; min-width: 130px; flex-shrink: 0; }
.em-val { color: var(--ink); font-weight: 500; text-align: right; word-break: break-word; }
.em-val.code  { font-family: 'JetBrains Mono', monospace; color: var(--accent); font-weight: 700; }
.em-val.red   { color: #dc2626; font-weight: 700; font-family: 'JetBrains Mono', monospace; }
.em-val.green { color: #16a34a; font-weight: 600; font-family: 'JetBrains Mono', monospace; }
.em-val.bold  { font-weight: 700; color: var(--ink); }
.em-val.mono  { font-family: 'JetBrains Mono', monospace; }

/* Input style */
.rm-input {
    width: 100%; background: #f8fafc; border: 1.5px solid var(--border);
    border-radius: 7px; font-size: .8rem; padding: .4rem .75rem;
    font-family: 'Inter', sans-serif; outline: none; color: var(--ink);
    transition: border-color .14s;
}
.rm-input:focus { border-color: var(--accent); box-shadow: 0 0 0 3px rgba(37,99,235,.08); }

/* ── PRINT ── */
@media print {
    .rm-hdr, .rm-counters, .lgu-strip, .rm-filter-bar, .rm-az-bar, .rm-tabs-bar,
    .rm-row-actions, .modal, .rm-footer-summary { display: none !important; }
    .rm-detail-panel { display: block !important; }
    .rm-page { background: #fff !important; }
}

/* ── RESPONSIVE ── */
@media (max-width: 1200px) {
    .rm-col-header, .rm-row-main { grid-template-columns: 110px 1fr 90px 90px 90px; }
    .rm-col-header span:nth-child(n+6), .rm-row-cell:nth-child(n+6) { display: none; }
}
@media (max-width: 768px) {
    .rm-col-header { display: none; }
    .rm-row-main { grid-template-columns: 1fr 1fr; gap: .4rem; }
    .rm-row-cell:nth-child(n+4) { display: none; }
}

/* ══════════════════════════════════════════════════════
   OFFICIAL LETTERHEAD — matches Municipality of Oton
   Seal + text block on top, full-width diamond-pattern
   office banner (name + contact info) below — like the
   physical Office Order letterhead.
══════════════════════════════════════════════════════ */
.official-letterhead {
    padding: 4px 0 16px;
    border-bottom: 3px solid #0d1b2a;
    margin-bottom: 16px;
}
.official-letterhead .lh-top-row {
    display: flex;
    align-items: flex-start;
    gap: 14px;
}
.official-letterhead .seal-wrap {
    width: 82px; height: 82px; flex-shrink: 0;
    border-radius: 50%;
    display: flex; align-items: center; justify-content: center;
    overflow: hidden;
    background: #fff;
}
.official-letterhead .seal-wrap img { width: 100%; height: 100%; object-fit: contain; }
.official-letterhead .seal-fallback {
    width: 82px; height: 82px; border-radius: 50%;
    background: radial-gradient(circle at 35% 30%, #2563eb, #0d1b2a 78%);
    display: flex; align-items: center; justify-content: center;
    color: #fff; font-weight: 800; font-size: 1.4rem; font-family: 'Inter', sans-serif;
    flex-shrink: 0;
}
.official-letterhead .lh-title { flex: 1; min-width: 0; padding-top: 3px; }
.official-letterhead .lh-country {
    font-size: .72rem; font-weight: 600; letter-spacing: .04em; color: #334155;
    margin: 0; text-transform: uppercase;
}
.official-letterhead .lh-muni {
    font-size: 1.55rem; font-weight: 800; color: #0d1b2a; letter-spacing: -.01em;
    margin: 1px 0; line-height: 1.12; text-transform: uppercase;
}
.official-letterhead .lh-province {
    font-size: .8rem; font-weight: 500; color: #475569; margin: 0;
}
.lh-ref-block {
    text-align: right; flex-shrink: 0; padding-top: 6px;
    font-size: .66rem; color: #64748b; line-height: 1.7;
}
.lh-ref-block strong { color: #0d1b2a; }

/* Full-width diamond-pattern office banner (name + contact stacked inside it) */
.official-letterhead .lh-office-banner {
    margin-top: 10px;
    position: relative;
    overflow: hidden;
    background: #12325c;
    background-image:
        repeating-linear-gradient(135deg, rgba(255,255,255,.08) 0 10px, transparent 10px 20px),
        linear-gradient(90deg, #0d1b2a, #16406e 55%, #1d4ed8);
    color: #fff;
    border-radius: 4px;
    padding: 9px 18px 8px;
    text-align: center;
}
.official-letterhead .lh-office-name {
    font-size: 1.02rem; font-weight: 800; letter-spacing: .015em; text-transform: uppercase;
    line-height: 1.25;
}
.official-letterhead .lh-contact {
    margin-top: 3px;
    font-size: .65rem; color: rgba(255,255,255,.88);
    display: flex; gap: 16px; justify-content: center; flex-wrap: wrap;
}
.official-letterhead .lh-contact span { display: inline-flex; align-items: center; gap: 4px; white-space: nowrap; }
.lh-ref-block {
    text-align: right; flex-shrink: 0; padding-top: 4px;
    font-size: .66rem; color: #64748b; line-height: 1.7;
}
.lh-ref-block strong { color: #0d1b2a; }
</style>

<div class="rm-page">
<div class="container-fluid px-3 py-3">

<!-- PAGE HEADER -->
<div class="rm-hdr">
    <div>
        <h1>
            <i class="bi bi-bell-fill"></i>
            Payment Reminders
            <?php if ($totalAll > 0): ?>
            <span style="background:rgba(255,255,255,.12);padding:.12rem .55rem;border-radius:6px;font-size:.75rem;font-weight:500;">
                <?= $totalAll ?> active
            </span>
            <?php endif; ?>
        </h1>
        <p>LGU Cemetery · Due Soon · Notification · Warning · Overdue · 4-Yr Notice (Rule 1) · For Pull-Out Review · <strong style="color:rgba(255,255,255,.65);"><?= date('F j, Y') ?></strong></p>
    </div>
    <div class="rm-hdr-right">
        <?php if ($countPullout > 0): ?>
        <a href="reminders.php?tab=pullout" class="rm-btn rm-btn-purple">
            <i class="bi bi-exclamation-circle-fill"></i> <?= $countPullout ?> Ready for Review
        </a>
        <?php endif; ?>
        <a href="records.php" class="rm-btn rm-btn-ghost">
            <i class="bi bi-table"></i> Records Management
        </a>
        <a href="payments_history.php" class="rm-btn rm-btn-ghost">
            <i class="bi bi-clock-history"></i> History
        </a>

    </div>
</div>

<!-- COUNTER CARDS -->
<div class="rm-counters">
    <a href="reminders.php?tab=due_soon<?= !empty($filters['search']) ? '&search='.urlencode($filters['search']) : '' ?>"
       class="rm-counter rm-cnt-due <?= $activeTab==='due_soon'?'active':'' ?>">
        <div class="rm-counter-icon"><i class="bi bi-calendar-event-fill"></i></div>
        <div>
            <div class="rm-counter-num"><?= $countDueSoon ?></div>
            <div class="rm-counter-lbl">Due Soon</div>
            <div class="rm-counter-sub">≤30 days to due date</div>
        </div>
    </a>
    <a href="reminders.php?tab=notification<?= !empty($filters['search']) ? '&search='.urlencode($filters['search']) : '' ?>"
       class="rm-counter rm-cnt-notif <?= $activeTab==='notification'?'active':'' ?>">
        <div class="rm-counter-icon"><i class="bi bi-bell-fill"></i></div>
        <div>
            <div class="rm-counter-num"><?= $countNotification ?></div>
            <div class="rm-counter-lbl">Notification</div>
            <div class="rm-counter-sub">Year 1 unpaid (Rule 2)</div>
        </div>
    </a>
    <a href="reminders.php?tab=warning<?= !empty($filters['search']) ? '&search='.urlencode($filters['search']) : '' ?>"
       class="rm-counter rm-cnt-warn <?= $activeTab==='warning'?'active':'' ?>">
        <div class="rm-counter-icon"><i class="bi bi-exclamation-triangle-fill"></i></div>
        <div>
            <div class="rm-counter-num"><?= $countWarning ?></div>
            <div class="rm-counter-lbl">Warning</div>
            <div class="rm-counter-sub">Year 2 unpaid (Rule 2)</div>
        </div>
    </a>
    <a href="reminders.php?tab=overdue<?= !empty($filters['search']) ? '&search='.urlencode($filters['search']) : '' ?>"
       class="rm-counter rm-cnt-over <?= $activeTab==='overdue'?'active':'' ?>">
        <div class="rm-counter-icon"><i class="bi bi-exclamation-circle-fill"></i></div>
        <div>
            <div class="rm-counter-num"><?= $countOverdue ?></div>
            <div class="rm-counter-lbl">Overdue</div>
            <div class="rm-counter-sub">Year 3 unpaid (Rule 2)</div>
        </div>
    </a>
    <a href="reminders.php?tab=niche4yr<?= !empty($filters['search']) ? '&search='.urlencode($filters['search']) : '' ?>"
       class="rm-counter rm-cnt-niche4yr <?= $activeTab==='niche4yr'?'active':'' ?>">
        <div class="rm-counter-icon"><i class="bi bi-hourglass-split"></i></div>
        <div>
            <div class="rm-counter-num"><?= $countNiche4yr ?></div>
            <div class="rm-counter-lbl">4-Yr Notice</div>
            <div class="rm-counter-sub">Rule 1 only · 4 yrs unpaid</div>
        </div>
    </a>
    <a href="reminders.php?tab=pullout<?= !empty($filters['search']) ? '&search='.urlencode($filters['search']) : '' ?>"
       class="rm-counter rm-cnt-pullout <?= $activeTab==='pullout'?'active':'' ?>">
        <div class="rm-counter-icon"><i class="bi bi-slash-circle-fill"></i></div>
        <div>
            <div class="rm-counter-num"><?= $countPullout ?></div>
            <div class="rm-counter-lbl">For Pull-Out Review</div>
            <div class="rm-counter-sub">Threshold reached</div>
        </div>
    </a>
</div>

<!-- LGU POLICY STRIP -->
<div class="lgu-strip">
    <i class="bi bi-shield-check-fill" style="flex-shrink:0;"></i>
    <strong>LGU Policy:</strong>
    <span class="lgu-tag">🆕 Rule 1 — Niche 5-Yr: no payment ever → 5 yrs from burial date</span>
    <span class="lgu-tag lgu-tag-teal">⏳ Rule 1 — 4-Yr Notice: no payment for 4 yrs → final courtesy warning, 1 yr left</span>
    <span class="lgu-tag lgu-tag-green">🔗 Rule 2 — Annual 3-Yr: pay yearly for up to 3 yrs from due date</span>
    <span class="lgu-tag lgu-tag-purple">🟣 Delinquent records are reviewed &amp; flagged in Records Management, not here</span>
    <span class="lgu-tag lgu-tag-red">🚫 No penalty · No interest</span>
    <span style="margin-left:auto;font-size:.63rem;color:#3b82f6;">A record appears in exactly one reminder category at a time.</span>
</div>

<!-- SEARCH BAR -->
<form method="GET" class="rm-filter-bar">
    <input type="hidden" name="tab" value="<?= htmlspecialchars($activeTab) ?>">
    <?php if (!empty($activeLetter)): ?>
    <input type="hidden" name="letter" value="<?= htmlspecialchars($activeLetter) ?>">
    <?php endif; ?>
    <div class="row g-2 align-items-end">
        <div class="col-md-5">
            <label class="form-label"><i class="bi bi-search me-1"></i> Search</label>
            <input type="search" class="form-control" name="search"
                   value="<?= htmlspecialchars($filters['search']) ?>"
                   placeholder="Deceased name, payer name, or record code…">
        </div>
        <div class="col-auto d-flex gap-2">
            <button type="submit" class="rm-btn rm-btn-primary" style="color:#fff;">
                <i class="bi bi-funnel-fill"></i> Filter
            </button>
            <?php if (!empty($filters['search']) || !empty($activeLetter)): ?>
            <a href="reminders.php?tab=<?= htmlspecialchars($activeTab) ?>" class="rm-btn" style="background:#f1f5f9;color:#475569;border:1px solid #e2e8f0;">
                <i class="bi bi-x-lg"></i> Clear
            </a>
            <?php endif; ?>
        </div>
        <?php if (!empty($filters['search']) || !empty($activeLetter)): ?>
        <div class="col-auto">
            <span style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:20px;padding:.2rem .75rem;font-size:.68rem;font-weight:600;color:#1d4ed8;">
                <?= count($activeRecords) ?> result<?= count($activeRecords)!==1?'s':'' ?> shown
            </span>
        </div>
        <?php endif; ?>
    </div>
</form>

<!-- A–Z FILTER -->
<div class="rm-az-bar">
    <span class="rm-az-bar-label"><i class="bi bi-sort-alpha-down me-1"></i> Payer</span>
    <div class="rm-az-letters">
        <?php
        $azBase = array_filter(['tab' => $activeTab, 'search' => $filters['search']], fn($v) => $v !== '');
        $allAzUrl = 'reminders.php' . (!empty($azBase) ? '?' . http_build_query($azBase) : '');
        ?>
        <a href="<?= htmlspecialchars($allAzUrl) ?>" class="rm-az-letter rm-az-all <?= empty($activeLetter)?'active':'' ?>">All</a>
        <?php for ($c = ord('A'); $c <= ord('Z'); $c++):
            $letter = chr($c);
            $url    = 'reminders.php?' . http_build_query(array_merge($azBase, ['letter' => $letter]));
        ?>
        <a href="<?= htmlspecialchars($url) ?>" class="rm-az-letter <?= $activeLetter===$letter?'active':'' ?>"><?= $letter ?></a>
        <?php endfor; ?>
    </div>
    <?php if (!empty($activeLetter)): ?>
    <span class="rm-az-badge"><i class="bi bi-funnel-fill"></i> "<?= htmlspecialchars($activeLetter) ?>…" · <?= count($activeRecords) ?> result<?= count($activeRecords)!==1?'s':'' ?></span>
    <?php endif; ?>
</div>

<!-- TAB BAR -->
<div class="rm-tabs-bar">
    <?php
    function buildTabUrl(string $tab, array $filters, string $letter): string {
        $p = array_filter(['tab'=>$tab,'search'=>$filters['search'],'letter'=>$letter], fn($v)=>$v!=='');
        return 'reminders.php?' . http_build_query($p);
    }
    ?>
    <a href="<?= htmlspecialchars(buildTabUrl('due_soon', $filters, $activeLetter)) ?>"
       class="rm-tab rm-tab-due <?= $activeTab==='due_soon'?'tab-on':'' ?>">
        <i class="bi bi-calendar-event-fill"></i>
        Due Soon <span class="tab-cnt"><?= $countDueSoon ?></span>
    </a>
    <a href="<?= htmlspecialchars(buildTabUrl('notification', $filters, $activeLetter)) ?>"
       class="rm-tab rm-tab-notif <?= $activeTab==='notification'?'tab-on':'' ?>">
        <i class="bi bi-bell-fill"></i>
        Notification <span class="tab-cnt"><?= $countNotification ?></span>
    </a>
    <a href="<?= htmlspecialchars(buildTabUrl('warning', $filters, $activeLetter)) ?>"
       class="rm-tab rm-tab-warn <?= $activeTab==='warning'?'tab-on':'' ?>">
        <?php if ($countWarning > 0): ?><span class="rm-tab-pulse"></span><?php endif; ?>
        <i class="bi bi-exclamation-triangle-fill"></i>
        Warning <span class="tab-cnt"><?= $countWarning ?></span>
    </a>
    <a href="<?= htmlspecialchars(buildTabUrl('overdue', $filters, $activeLetter)) ?>"
       class="rm-tab rm-tab-over <?= $activeTab==='overdue'?'tab-on':'' ?>">
        <?php if ($countOverdue > 0): ?><span class="rm-tab-pulse"></span><?php endif; ?>
        <i class="bi bi-exclamation-circle-fill"></i>
        Overdue <span class="tab-cnt"><?= $countOverdue ?></span>
    </a>
    <a href="<?= htmlspecialchars(buildTabUrl('niche4yr', $filters, $activeLetter)) ?>"
       class="rm-tab rm-tab-niche4yr <?= $activeTab==='niche4yr'?'tab-on':'' ?>">
        <?php if ($countNiche4yr > 0): ?><span class="rm-tab-pulse" style="background:#0f766e;"></span><?php endif; ?>
        <i class="bi bi-hourglass-split"></i>
        4-Yr Notice <span class="tab-cnt"><?= $countNiche4yr ?></span>
    </a>
    <a href="<?= htmlspecialchars(buildTabUrl('pullout', $filters, $activeLetter)) ?>"
       class="rm-tab rm-tab-pullout <?= $activeTab==='pullout'?'tab-on':'' ?>">
        <?php if ($countPullout > 0): ?><span class="rm-tab-pulse"></span><?php endif; ?>
        <i class="bi bi-slash-circle-fill"></i>
        For Pull-Out Review <span class="tab-cnt"><?= $countPullout ?></span>
    </a>
    <div style="margin-left:auto;font-size:.67rem;color:var(--muted);display:flex;align-items:center;gap:.35rem;">
        <i class="bi bi-info-circle"></i> Records appear in exactly one category
    </div>
</div>

<!-- TAB HEADING -->
<?php
$tabConfig = [
    'due_soon' => [
        'title'    => 'Due Soon',
        'sub'      => 'Threshold or annual due date is within 30 days. Send a standard courtesy reminder.',
        'icon'     => 'bi-calendar-event-fill',
        'color'    => '#b45309',
        'bg'       => '#fef3c7',
        'row_cls'  => '',
        'badge_cls'=> 'chip-due',
        'badge_txt'=> 'DUE SOON',
        'days_cls' => 'chip-days-due',
    ],
    'notification' => [
        'title'    => 'Notification',
        'sub'      => 'Annual payment is now due — Year 1 unpaid (Rule 2). Friendly first reminder.',
        'icon'     => 'bi-bell-fill',
        'color'    => '#713f12',
        'bg'       => '#fefce8',
        'row_cls'  => '',
        'badge_cls'=> 'chip-notif',
        'badge_txt'=> 'NOTIFICATION',
        'days_cls' => 'chip-days-notif',
    ],
    'warning' => [
        'title'    => 'Warning',
        'sub'      => 'Annual payment unpaid for 2 years (Rule 2). Send a firmer follow-up.',
        'icon'     => 'bi-exclamation-triangle-fill',
        'color'    => '#c2410c',
        'bg'       => '#fff7ed',
        'row_cls'  => '',
        'badge_cls'=> 'chip-warn',
        'badge_txt'=> 'WARNING',
        'days_cls' => 'chip-days-warn',
    ],
    'overdue' => [
        'title'    => 'Overdue',
        'sub'      => 'Annual payment unpaid for 3 years (Rule 2). Final notice before Delinquent review.',
        'icon'     => 'bi-exclamation-circle-fill',
        'color'    => '#991b1b',
        'bg'       => '#fee2e2',
        'row_cls'  => '',
        'badge_cls'=> 'chip-over',
        'badge_txt'=> 'OVERDUE — FINAL NOTICE',
        'days_cls' => 'chip-days-over',
    ],
    'niche4yr' => [
        'title'    => '4-Yr Notice (Rule 1)',
        'sub'      => 'Niche 5-Yr record — zero confirmed payment for 4+ years since burial. Final courtesy warning; only 1 year remains before the 5-year Delinquent cliff.',
        'icon'     => 'bi-hourglass-split',
        'color'    => '#0f766e',
        'bg'       => '#ccfbf1',
        'row_cls'  => '',
        'badge_cls'=> 'chip-niche4yr',
        'badge_txt'=> '4-YEAR UNPAID NOTICE',
        'days_cls' => 'chip-days-niche4yr',
    ],
    'pullout' => [
        'title'    => 'For Pull-Out Review',
        'sub'      => 'Threshold has been reached. Send/print the final notice, then flag in Records Management.',
        'icon'     => 'bi-slash-circle-fill',
        'color'    => '#5b21b6',
        'bg'       => '#f5f3ff',
        'row_cls'  => 'rm-row-pullout',
        'badge_cls'=> 'chip-pullout',
        'badge_txt'=> 'FOR PULL-OUT REVIEW',
        'days_cls' => 'chip-days-pullout',
    ],
];
$tc = $tabConfig[$activeTab];
?>

<div style="display:flex;align-items:center;gap:.6rem;margin-bottom:.65rem;flex-wrap:wrap;">
    <div style="width:30px;height:30px;border-radius:8px;background:<?= $tc['bg'] ?>;display:flex;align-items:center;justify-content:center;font-size:.9rem;color:<?= $tc['color'] ?>;flex-shrink:0;">
        <i class="bi <?= $tc['icon'] ?>"></i>
    </div>
    <div>
        <div style="font-weight:700;font-size:.85rem;color:var(--ink);"><?= $tc['title'] ?> <span style="font-family:'JetBrains Mono',monospace;color:<?= $tc['color'] ?>;">(<?= count($activeRecords) ?>)</span></div>
        <div style="font-size:.67rem;color:var(--muted);"><?= $tc['sub'] ?></div>
    </div>
    <?php if ($activeTab === 'pullout'): ?>
    <a href="records.php?status=Delinquent_Pending" class="rm-btn rm-btn-purple" style="margin-left:auto;">
        <i class="bi bi-clipboard2-pulse-fill"></i> Go Review &amp; Flag in Records Management
    </a>
    <?php endif; ?>
</div>

<!-- RECORD TABLE -->
<div class="rm-table-wrap">

    <?php if (!empty($activeRecords)): ?>

    <div class="rm-col-header">
        <span>Record Code</span>
        <span>Deceased / Payer</span>
        <span>Mode</span>
        <span>Location</span>
        <span>Rule</span>
        <span>Threshold</span>
        <span>Status</span>
        <span>Balance</span>
        <span>Paid</span>
    </div>

    <?php foreach ($activeRecords as $idx => $r):
        $totalDue  = $r['total_due_all'];
        $totalPaid = $r['total_paid_all'];
        $totalBal  = $r['total_balance'];
        $payPct    = $totalDue > 0 ? min(100, round($totalPaid / $totalDue * 100)) : 0;

        $log         = $logStatus[$r['id']] ?? null;
        $emailSentAt = $log['last_email_at'] ?? null;
        $printSentAt = $log['last_print_at'] ?? null;

        $daysRem  = $r['days_to_threshold'] ?? null;
        $threshDt = $r['threshold_date']    ?? '';
        $yrsOver  = $r['years_overdue']     ?? 0;

        // Rule 2 (annual_3yr) has three FIXED year-stages — Notification/Warning/Overdue map
        // 1:1 onto "Year 1/2/3 unpaid". Showing the raw decimal years-overdue here (e.g. "0.0 yr
        // overdue" the moment a record crosses the due date) contradicts that stage language, so
        // these three tabs always show the fixed stage label instead of the literal float.
        $stageLabel = null;
        if ($activeTab === 'notification') $stageLabel = 'Year 1 Unpaid';
        elseif ($activeTab === 'warning')   $stageLabel = 'Year 2 Unpaid';
        elseif ($activeTab === 'overdue')   $stageLabel = 'Year 3 Unpaid';

        if ($activeTab === 'due_soon' && $daysRem !== null) {
            $daysLabel = $daysRem <= 0 ? 'Due today' : ($daysRem === 1 ? '1 day left' : $daysRem . ' days left');
        } elseif ($stageLabel !== null) {
            $daysLabel = $stageLabel;
        } elseif ($activeTab === 'pullout') {
            $daysLabel = number_format($yrsOver, 1) . ' yr overdue';
        } elseif ($activeTab === 'niche4yr') {
            $daysLabel = number_format($yrsOver, 1) . ' yr unpaid';
        } else {
            $daysLabel = '—';
        }

        $modeCls = ($r['payment_mode'] === 'annual_3yr') ? 'chip-mode-b' : 'chip-mode-a';
        $modeTxt = ($r['payment_mode'] === 'annual_3yr') ? '🔗 Annual 3-Yr' : '🆕 Niche 5-Yr';
        $ruleTxt = ($r['payment_mode'] === 'annual_3yr') ? 'Rule 2' : 'Rule 1';

        $locParts = [];
        if (!empty($r['block'])) $locParts[] = 'Blk ' . $r['block'];
        if (!empty($r['lot']))   $locParts[] = 'Lot ' . $r['lot'];
        if (!empty($r['layer'])) $locParts[] = 'Lyr ' . $r['layer'];
        $locationStr = implode(' · ', $locParts) ?: '—';

        $detailId = 'detail-' . (int)$r['id'];
        $hasEmail = !empty($r['email']) && str_contains($r['email'], '@');

        // Build full data payload — used by both email and print modals
        $rowData = [
            'id'                => (int)$r['id'],
            'record_code'       => $r['record_code'],
            'deceased'          => $r['deceased_name'],
            'address'           => $r['address'] ?? '',
            'date_of_death'     => $r['date_of_death'] ?? '',
            'burial_date'       => $r['burial_date'] ?? '',
            'payer'             => $r['payer_name'] ?? '',
            'contact'           => $r['payer_contact'] ?? '',
            'email'             => $r['email'] ?? '',
            'grave_type'        => $r['grave_type'] ?? '',
            'block'             => $r['block'] ?? '',
            'lot'               => $r['lot'] ?? '',
            'layer'             => $r['layer'] ?? '',
            'particulars'       => $r['particulars'] ?? '',
            'payment_mode'      => $r['payment_mode'],
            'rule_label'        => $ruleTxt,
            'mode_label'        => $modeTxt,
            'total_due'         => number_format($totalDue, 2),
            'total_paid'        => number_format($totalPaid, 2),
            'total_bal'         => number_format($totalBal, 2),
            'niche_bal'         => number_format(floatval($r['niche_balance']), 2),
            'maint_bal'         => number_format(floatval($r['maint_balance']), 2),
            'exhume_bal'        => number_format(floatval($r['exhume_balance']), 2),
            'last_pay_date'     => $r['last_payment_date'] ?? '',
            'pay_count'         => (int)$r['pay_count'],
            'threshold_date'    => $threshDt,
            'days_to_threshold' => $daysRem,
            'years_overdue'     => round($yrsOver, 2),
            'stage_label'       => $stageLabel, // e.g. "Year 1 Unpaid" for notification/warning/overdue, null otherwise
            'reminder_status'   => $tc['badge_txt'],
            'anchor_label'      => $r['anchor_label'],
            'anchor_date'       => $r['anchor_date'],
            'tab'               => $activeTab,
            'already_sent'      => $emailSentAt ? date('M j, Y', strtotime($emailSentAt)) : null,
        ];
        $rowDataJson = htmlspecialchars(json_encode($rowData), ENT_QUOTES, 'UTF-8');
    ?>

    <div class="rm-row <?= $tc['row_cls'] ?>" id="card-<?= (int)$r['id'] ?>">

        <!-- Main data row -->
        <div class="rm-row-main">
            <div class="rm-row-cell">
                <div class="cell-code"><?= htmlspecialchars($r['record_code']) ?></div>
                <span class="chip <?= $tc['badge_cls'] ?>" style="margin-top:3px;"><?= $tc['badge_txt'] ?></span>
            </div>
            <div class="rm-row-cell">
                <div class="cell-name-main"><?= htmlspecialchars($r['deceased_name']) ?></div>
                <div class="cell-name-sub"><i class="bi bi-person me-1"></i><?= htmlspecialchars($r['payer_name'] ?: '—') ?></div>
            </div>
            <div class="rm-row-cell">
                <span class="chip <?= $modeCls ?>"><?= $modeTxt ?></span>
            </div>
            <div class="rm-row-cell">
                <div class="cell-loc"><?= htmlspecialchars($r['grave_type'] ?: '—') ?></div>
                <div class="cell-loc" style="font-size:.62rem;"><?= htmlspecialchars($locationStr) ?></div>
            </div>
            <div class="rm-row-cell">
                <span class="chip <?= $modeCls ?>"><?= $ruleTxt ?></span>
            </div>
            <div class="rm-row-cell">
                <div class="cell-thresh" style="color:<?= $tc['color'] ?>;">
                    <?= !empty($threshDt) ? date('M j, Y', strtotime($threshDt)) : '—' ?>
                </div>
            </div>
            <div class="rm-row-cell">
                <span class="chip <?= $tc['days_cls'] ?>"><?= htmlspecialchars($daysLabel) ?></span>
            </div>
            <div class="rm-row-cell">
                <div class="cell-bal">₱<?= number_format($totalBal, 2) ?></div>
                <div class="rm-mini-progress" style="width:70px;"><div class="rm-mini-bar" style="width:<?= $payPct ?>%;"></div></div>
            </div>
            <div class="rm-row-cell">
                <div class="cell-paid">₱<?= number_format($totalPaid, 2) ?></div>
                <div style="font-size:.6rem;color:var(--muted);"><?= (int)$r['pay_count'] ?> payment<?= $r['pay_count']!=1?'s':'' ?></div>
            </div>
        </div>

        <!-- Action buttons -->
        <div class="rm-row-actions">
            <button class="act-btn act-email" onclick='openEmailModal(<?= $rowDataJson ?>)'>
                <i class="bi bi-envelope-fill"></i>
                <?php
                    echo match($activeTab) {
                        'pullout'      => 'Send Final Pull-Out Notice',
                        'overdue'      => 'Send Final Reminder',
                        'warning'      => 'Send Warning Email',
                        'notification' => 'Send Notification Email',
                        'niche4yr'     => 'Send 4-Year Notice',
                        default        => 'Send Reminder Email',
                    };
                ?>
                <?php if ($emailSentAt): ?><span class="sent-badge"><i class="bi bi-check"></i> Sent</span><?php endif; ?>
                <?php if (!$hasEmail): ?><span style="font-size:.58rem;opacity:.7;font-weight:500;">(no email)</span><?php endif; ?>
            </button>

            <button class="act-btn act-print" onclick='openPrintModal(<?= $rowDataJson ?>)'>
                <i class="bi bi-file-earmark-text-fill"></i>
                <?php
                    echo match($activeTab) {
                        'pullout'      => 'Print Pull-Out Notice',
                        'overdue'      => 'Print Final Notice',
                        'niche4yr'     => 'Print 4-Year Notice',
                        default        => 'Print Reminder Letter',
                    };
                ?>
                <?php if ($printSentAt): ?><span class="sent-badge"><i class="bi bi-check"></i> Printed</span><?php endif; ?>
            </button>

            <?php if ($activeTab === 'pullout'): ?>
            <a href="records.php?status=Delinquent_Pending" class="act-btn act-review">
                <i class="bi bi-clipboard2-pulse"></i> Review &amp; Flag
            </a>
            <?php endif; ?>

            <button class="act-btn act-expand" onclick="toggleDetail('<?= $detailId ?>', this)">
                <i class="bi bi-chevron-down" id="icon-<?= $detailId ?>"></i> Details
            </button>
        </div>

        <!-- EXPANDABLE DETAIL PANEL -->
        <div class="rm-detail-panel" id="<?= $detailId ?>">
            <div class="rm-detail-grid">

                <div class="rm-detail-section">
                    <div class="rm-detail-sec-title"><i class="bi bi-file-earmark-text"></i> Record</div>
                    <div class="rm-detail-row"><div class="rm-detail-lbl">Record ID</div><div class="rm-detail-val">#<?= (int)$r['id'] ?></div></div>
                    <div class="rm-detail-row"><div class="rm-detail-lbl">Code</div><div class="rm-detail-val"><span class="rm-detail-val code-val"><?= htmlspecialchars($r['record_code']) ?></span></div></div>
                    <div class="rm-detail-row"><div class="rm-detail-lbl">Created</div><div class="rm-detail-val"><?= !empty($r['created_at']) ? date('M j, Y', strtotime($r['created_at'])) : '—' ?></div></div>
                    <div class="rm-detail-row"><div class="rm-detail-lbl">Status</div><div class="rm-detail-val"><?= htmlspecialchars(ucfirst(strtolower($r['record_status'] ?? 'Active'))) ?></div></div>
                    <div class="rm-detail-row"><div class="rm-detail-lbl">Particulars</div><div class="rm-detail-val"><?= htmlspecialchars($r['particulars'] ?: '—') ?></div></div>
                </div>

                <div class="rm-detail-section">
                    <div class="rm-detail-sec-title"><i class="bi bi-person-fill"></i> Deceased</div>
                    <div class="rm-detail-row"><div class="rm-detail-lbl">Full Name</div><div class="rm-detail-val" style="font-weight:600;"><?= htmlspecialchars($r['deceased_name']) ?></div></div>
                    <div class="rm-detail-row"><div class="rm-detail-lbl">Address</div><div class="rm-detail-val" style="font-size:.7rem;"><?= htmlspecialchars($r['address'] ?: '—') ?></div></div>
                    <div class="rm-detail-row"><div class="rm-detail-lbl">Date of Death</div><div class="rm-detail-val"><?= !empty($r['date_of_death']) ? date('M j, Y', strtotime($r['date_of_death'])) : '—' ?></div></div>
                    <div class="rm-detail-row"><div class="rm-detail-lbl">Burial Date</div><div class="rm-detail-val"><?= !empty($r['burial_date']) ? date('M j, Y', strtotime($r['burial_date'])) : '—' ?></div></div>
                </div>

                <div class="rm-detail-section">
                    <div class="rm-detail-sec-title"><i class="bi bi-person-badge-fill"></i> Owner / Payer</div>
                    <div class="rm-detail-row"><div class="rm-detail-lbl">Name</div><div class="rm-detail-val" style="font-weight:600;"><?= htmlspecialchars($r['payer_name'] ?: '—') ?></div></div>
                    <div class="rm-detail-row"><div class="rm-detail-lbl">Contact</div><div class="rm-detail-val"><?= htmlspecialchars($r['payer_contact'] ?: '—') ?></div></div>
                    <div class="rm-detail-row"><div class="rm-detail-lbl">Email</div><div class="rm-detail-val" style="font-size:.7rem;"><?= htmlspecialchars($r['email'] ?: '—') ?></div></div>
                    <div class="rm-detail-row"><div class="rm-detail-lbl">Grave Type</div><div class="rm-detail-val"><?= htmlspecialchars($r['grave_type'] ?: '—') ?></div></div>
                    <div class="rm-detail-row"><div class="rm-detail-lbl">Location</div><div class="rm-detail-val" style="font-family:'JetBrains Mono',monospace;font-size:.7rem;color:var(--accent);"><?= htmlspecialchars($locationStr) ?></div></div>
                </div>

                <div class="rm-detail-section">
                    <div class="rm-detail-sec-title"><i class="bi bi-cash-stack"></i> Payment</div>
                    <div class="rm-pay-mini">
                        <div class="rm-pay-mini-row"><span class="rm-pay-mini-lbl">Total Due</span><span class="rm-pay-mini-val">₱<?= number_format($totalDue, 2) ?></span></div>
                        <div class="rm-pay-mini-row"><span class="rm-pay-mini-lbl">Total Paid</span><span class="rm-pay-mini-val green">₱<?= number_format($totalPaid, 2) ?></span></div>
                        <?php if (floatval($r['niche_balance']) > 0): ?>
                        <div class="rm-pay-mini-row"><span class="rm-pay-mini-lbl" style="padding-left:.6rem;">→ Niche</span><span class="rm-pay-mini-val" style="color:#1e40af;font-size:.67rem;">₱<?= number_format(floatval($r['niche_balance']),2) ?></span></div>
                        <?php endif; ?>
                        <?php if (floatval($r['maint_balance']) > 0): ?>
                        <div class="rm-pay-mini-row"><span class="rm-pay-mini-lbl" style="padding-left:.6rem;">→ Maintenance</span><span class="rm-pay-mini-val" style="color:#854d0e;font-size:.67rem;">₱<?= number_format(floatval($r['maint_balance']),2) ?></span></div>
                        <?php endif; ?>
                        <?php if (floatval($r['exhume_balance']) > 0): ?>
                        <div class="rm-pay-mini-row"><span class="rm-pay-mini-lbl" style="padding-left:.6rem;">→ Exhume</span><span class="rm-pay-mini-val" style="color:#6d28d9;font-size:.67rem;">₱<?= number_format(floatval($r['exhume_balance']),2) ?></span></div>
                        <?php endif; ?>
                        <div class="rm-pay-mini-row" style="border-top:1.5px solid #e2e8f0;margin-top:.2rem;padding-top:.3rem;">
                            <span class="rm-pay-mini-lbl"><strong>Balance</strong></span>
                            <span class="rm-pay-mini-val red" style="font-size:.78rem;">₱<?= number_format($totalBal, 2) ?></span>
                        </div>
                        <div class="rm-pay-mini-row"><span class="rm-pay-mini-lbl">Last Payment</span><span class="rm-pay-mini-val" style="font-size:.67rem;"><?= !empty($r['last_payment_date']) ? date('M j, Y', strtotime($r['last_payment_date'])) : '—' ?></span></div>
                        <div class="rm-pay-mini-row"><span class="rm-pay-mini-lbl">No. of Payments</span><span class="rm-pay-mini-val"><?= (int)$r['pay_count'] ?></span></div>
                    </div>
                    <div style="font-size:.58rem;color:var(--muted);margin-top:.35rem;font-style:italic;">ℹ️ No penalty per LGU policy</div>
                </div>

                <div class="rm-detail-section">
                    <div class="rm-detail-sec-title"><i class="bi bi-alarm-fill"></i> Threshold</div>
                    <div class="rm-thresh-mini <?= $activeTab==='pullout'?'t-pullout':($activeTab==='overdue'?'t-over':($activeTab==='niche4yr'?'t-niche4yr':($activeTab==='warning'?'t-warn':''))) ?>">
                        <div class="rm-thresh-mini-row"><span class="rm-thresh-mini-lbl"><?= $r['payment_mode']==='annual_3yr' ? 'Annual Due Date' : '5-Yr Threshold' ?></span><span class="rm-thresh-mini-val" style="color:<?= $tc['color'] ?>;"><?= !empty($threshDt) ? date('M j, Y', strtotime($threshDt)) : '—' ?></span></div>
                        <?php if ($activeTab === 'due_soon'): ?>
                        <div class="rm-thresh-mini-row"><span class="rm-thresh-mini-lbl">Days Remaining</span><span class="rm-thresh-mini-val" style="color:<?= $tc['color'] ?>;"><?= $daysRem !== null ? $daysRem . ' day' . ($daysRem!==1?'s':'') : '—' ?></span></div>
                        <?php else: ?>
                        <div class="rm-thresh-mini-row"><span class="rm-thresh-mini-lbl"><?= $activeTab === 'niche4yr' ? 'Years Unpaid (Since Burial)' : ($stageLabel !== null ? 'Overdue Stage' : 'Years Overdue') ?></span><span class="rm-thresh-mini-val" style="color:<?= $tc['color'] ?>;"><?= $stageLabel !== null ? htmlspecialchars($stageLabel) . ' (' . number_format($yrsOver, 2) . ' yrs)' : number_format($yrsOver, 2) . ' yrs' ?></span></div>
                        <?php endif; ?>
                        <?php if ($activeTab === 'niche4yr'): ?>
                        <div class="rm-thresh-mini-row"><span class="rm-thresh-mini-lbl">Days to 5-Yr Cliff</span><span class="rm-thresh-mini-val" style="color:#0f766e;"><?= $daysRem !== null ? $daysRem . ' day' . ($daysRem!==1?'s':'') : '—' ?></span></div>
                        <?php endif; ?>
                        <div class="rm-thresh-mini-row"><span class="rm-thresh-mini-lbl">Payment Plan</span><span class="rm-thresh-mini-val"><?= $modeTxt ?></span></div>
                        <div class="rm-thresh-mini-row"><span class="rm-thresh-mini-lbl">Reference Date</span><span class="rm-thresh-mini-val"><?= !empty($r['anchor_date']) ? date('M j, Y', strtotime($r['anchor_date'])) : '—' ?></span></div>
                        <div class="rm-thresh-mini-row"><span class="rm-thresh-mini-lbl">Based On</span><span class="rm-thresh-mini-val"><?= htmlspecialchars(ucfirst($r['anchor_label'] ?: '—')) ?></span></div>
                    </div>
                </div>

            </div>
        </div>

    </div><!-- /rm-row -->
    <?php endforeach; ?>

    <?php else: ?>
    <div class="rm-empty">
        <i class="bi bi-bell-slash"></i>
        <h5>No <?= $tc['title'] ?> Records</h5>
        <p>
            <?php if (!empty($filters['search'])): ?>
                No results for "<strong><?= htmlspecialchars($filters['search']) ?></strong>".
                <br><a href="reminders.php?tab=<?= $activeTab ?>">Clear search</a>
            <?php elseif (!empty($activeLetter)): ?>
                No records with payer names starting with "<strong><?= htmlspecialchars($activeLetter) ?></strong>".
                <br><a href="reminders.php?tab=<?= $activeTab ?>">Clear filter</a>
            <?php else: ?>
                🎉 All records are up to date in this category!
            <?php endif; ?>
        </p>
    </div>
    <?php endif; ?>

</div><!-- /rm-table-wrap -->

<?php if ($totalAll > 0): ?>
<div class="rm-footer-summary">
    <span>Showing <strong><?= count($activeRecords) ?></strong> <?= strtolower($tc['title']) ?> record<?= count($activeRecords)!==1?'s':'' ?> of <strong><?= $totalAll ?></strong> total. No penalty per LGU policy.</span>
    <div style="display:flex;gap:.4rem;align-items:center;flex-wrap:wrap;">
        <?php if ($countDueSoon > 0): ?><span style="background:#fef3c7;color:#b45309;border:1px solid #fcd34d;border-radius:20px;padding:.15rem .6rem;font-size:.63rem;font-weight:600;">🟡 <?= $countDueSoon ?> Due Soon</span><?php endif; ?>
        <?php if ($countNotification > 0): ?><span style="background:#fefce8;color:#713f12;border:1px solid #fde68a;border-radius:20px;padding:.15rem .6rem;font-size:.63rem;font-weight:600;">🟡 <?= $countNotification ?> Notification</span><?php endif; ?>
        <?php if ($countWarning > 0): ?><span style="background:#fff7ed;color:#7c2d12;border:1px solid #fb923c;border-radius:20px;padding:.15rem .6rem;font-size:.63rem;font-weight:600;">🟠 <?= $countWarning ?> Warning</span><?php endif; ?>
        <?php if ($countOverdue > 0): ?><span style="background:#fee2e2;color:#991b1b;border:1px solid #fca5a5;border-radius:20px;padding:.15rem .6rem;font-size:.63rem;font-weight:600;">🔴 <?= $countOverdue ?> Overdue</span><?php endif; ?>
        <?php if ($countNiche4yr > 0): ?><span style="background:#ccfbf1;color:#0f766e;border:1px solid #5eead4;border-radius:20px;padding:.15rem .6rem;font-size:.63rem;font-weight:600;">⏳ <?= $countNiche4yr ?> 4-Yr Notice</span><?php endif; ?>
        <?php if ($countPullout > 0): ?><span style="background:#f5f3ff;color:#5b21b6;border:1px solid #ddd6fe;border-radius:20px;padding:.15rem .6rem;font-size:.63rem;font-weight:600;">🟣 <?= $countPullout ?> Pull-Out Review</span><?php endif; ?>
    </div>
</div>
<?php endif; ?>

</div><!-- /container -->
</div><!-- /rm-page -->

<!-- ════════════════════════════════════════
     EMAIL MODAL
════════════════════════════════════════ -->
<div class="modal fade rm-modal" id="emailModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered" style="max-width:520px;">
        <div class="modal-content">
            <div class="rm-modal-hdr">
                <h6><i class="bi bi-envelope-fill"></i> Send Reminder Email</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="emailModalBody" style="padding:1rem 1.25rem;max-height:72vh;overflow-y:auto;"></div>
            <div class="modal-footer" style="padding:.7rem 1.25rem;border-top:1px solid #f1f5f9;background:#f8fafc;border-radius:0 0 12px 12px;gap:.4rem;">
                <button class="rm-btn rm-btn-primary" id="emailSendBtn" style="color:#fff;">
                    <i class="bi bi-send-fill"></i> Send Email
                </button>
                <button class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal" style="border-radius:6px;font-size:.75rem;">Cancel</button>
            </div>
        </div>
    </div>
</div>

<!-- ════════════════════════════════════════
     PRINT MODAL
════════════════════════════════════════ -->
<div class="modal fade rm-modal" id="printModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="rm-modal-hdr">
                <h6><i class="bi bi-file-earmark-text-fill"></i> Reminder Letter Preview</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="printModalBody" style="padding:1.25rem;max-height:74vh;overflow-y:auto;"></div>
            <div class="modal-footer" style="padding:.7rem 1.25rem;border-top:1px solid #f1f5f9;background:#f8fafc;border-radius:0 0 12px 12px;gap:.4rem;">
                <button class="rm-btn rm-btn-primary" onclick="doPrint()" style="color:#fff;">
                    <i class="bi bi-printer-fill"></i> Print Now
                </button>
                <button class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal" style="border-radius:6px;font-size:.75rem;">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- TOAST -->
<div class="rm-toast" id="rmToast">
    <span id="rmToastIcon"></span>
    <div>
        <div id="rmToastMsg" style="font-weight:700;margin-bottom:.1rem;"></div>
        <div id="rmToastSub" style="font-size:.68rem;opacity:.7;line-height:1.4;"></div>
    </div>
</div>

<script>
'use strict';

// PHP-provided letterhead settings (single source of truth — edit at the top of this file)
const LGU_LETTERHEAD = {
    country:      <?= json_encode(LGU_COUNTRY) ?>,
    municipality: <?= json_encode(LGU_MUNICIPALITY) ?>,
    province:     <?= json_encode(LGU_PROVINCE) ?>,
    office:       <?= json_encode(LGU_OFFICE_NAME) ?>,
    phone:        <?= json_encode(LGU_OFFICE_PHONE) ?>,
    email:        <?= json_encode(LGU_OFFICE_EMAIL) ?>,
    web:          <?= json_encode(LGU_OFFICE_WEB) ?>,
    sealUrl:      <?= json_encode(LGU_SEAL_URL) ?>,
};

// ── DETAIL PANEL TOGGLE ──────────────────────────────────────────────────────
function toggleDetail(id, btn) {
    const panel = document.getElementById(id);
    const icon  = document.getElementById('icon-' + id);
    const isOpen = panel.classList.contains('open');
    panel.classList.toggle('open', !isOpen);
    if (icon) icon.className = isOpen ? 'bi bi-chevron-down' : 'bi bi-chevron-up';
    btn.innerHTML = isOpen
        ? '<i class="bi bi-chevron-down"></i> Details'
        : '<i class="bi bi-chevron-up"></i> Hide';
}

// ── HELPERS ──────────────────────────────────────────────────────────────────
function fmtDate(v) {
    if (!v || v === 'null' || v === '') return '—';
    const s = v.length === 10 ? v + 'T00:00:00' : v;
    const d = new Date(s);
    if (isNaN(d)) return v;
    return d.toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' });
}

function statusColor(tab) {
    if (tab === 'pullout') return '#5b21b6';
    if (tab === 'overdue') return '#991b1b';
    if (tab === 'warning') return '#c2410c';
    if (tab === 'notification') return '#713f12';
    if (tab === 'niche4yr') return '#0f766e';
    return '#b45309';
}

// Builds the shared official municipal letterhead markup
// (Republic / Municipality / Province + seal + diamond-pattern office banner + contact + reference block)
// Builds the shared official municipal letterhead markup — seal + text on top,
// full-width diamond-pattern office banner (name + contact) below, matching
// the physical Office Order letterhead used by the Municipality of Oton.
function buildLetterhead(r) {
    const lh = LGU_LETTERHEAD;
    const initials = (lh.municipality.match(/\b[A-Z]/g) || ['M']).slice(0, 2).join('');
    const today = new Date().toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' });
    const refNo = (r && r.record_code) ? r.record_code : '';
    return `
    <div class="official-letterhead" style="padding:4px 0 16px;border-bottom:3px solid #0d1b2a;margin-bottom:16px;">
        <div class="lh-top-row" style="display:flex;align-items:flex-start;gap:14px;">
            <div class="seal-wrap" style="width:82px;height:82px;flex-shrink:0;border-radius:50%;overflow:hidden;display:flex;align-items:center;justify-content:center;background:#fff;">
                <img src="${lh.sealUrl}" alt="Seal"
                     onerror="this.parentElement.outerHTML='<div class=&quot;seal-fallback&quot; style=&quot;width:82px;height:82px;border-radius:50%;background:radial-gradient(circle at 35% 30%,#2563eb,#0d1b2a 78%);display:flex;align-items:center;justify-content:center;color:#fff;font-weight:800;font-size:1.3rem;flex-shrink:0;&quot;>${initials}</div>'"
                     style="width:100%;height:100%;object-fit:contain;">
            </div>
            <div class="lh-title" style="flex:1;min-width:0;padding-top:3px;">
                <p class="lh-country" style="font-size:.72rem;font-weight:600;letter-spacing:.04em;color:#334155;margin:0;text-transform:uppercase;">${lh.country}</p>
                <p class="lh-muni" style="font-size:1.55rem;font-weight:800;color:#0d1b2a;letter-spacing:-.01em;margin:1px 0;line-height:1.12;text-transform:uppercase;">${lh.municipality}</p>
                <p class="lh-province" style="font-size:.8rem;font-weight:500;color:#475569;margin:0;">${lh.province}</p>
            </div>
            <div class="lh-ref-block" style="text-align:right;flex-shrink:0;padding-top:6px;font-size:.66rem;color:#64748b;line-height:1.7;">
                <div>Date: <strong style="color:#0d1b2a;">${today}</strong></div>
                <div>Notice Ref. No.: <strong style="color:#2563eb;font-family:'JetBrains Mono',monospace;">${refNo}</strong></div>
            </div>
        </div>

        <div class="lh-office-banner" style="margin-top:10px;position:relative;overflow:hidden;background:#12325c;background-image:repeating-linear-gradient(135deg, rgba(255,255,255,.08) 0 10px, transparent 10px 20px), linear-gradient(90deg,#0d1b2a,#16406e 55%,#1d4ed8);color:#fff;border-radius:4px;padding:9px 18px 8px;text-align:center;">
            <div class="lh-office-name" style="font-size:1.02rem;font-weight:800;letter-spacing:.015em;text-transform:uppercase;line-height:1.25;">${lh.office}</div>
            <div class="lh-contact" style="margin-top:3px;font-size:.65rem;color:rgba(255,255,255,.88);display:flex;gap:16px;justify-content:center;flex-wrap:wrap;">
                <span>☎ ${lh.phone}</span>
                <span>✉ ${lh.email}</span>
                <span>🌐 ${lh.web}</span>
            </div>
        </div>
    </div>`;
}

// ── EMAIL MODAL ──────────────────────────────────────────────────────────────
let _emailData = null;

function openEmailModal(r) {
    _emailData = r;
    const hasEmail = r.email && r.email.includes('@');
    const sc       = statusColor(r.tab);
    const badgeCls = { due_soon:'em-badge-due', notification:'em-badge-notif', warning:'em-badge-warn', overdue:'em-badge-over', niche4yr:'em-badge-niche4yr', pullout:'em-badge-pullout' }[r.tab] || 'em-badge-due';
    const ruleDesc = r.payment_mode === 'annual_3yr'
        ? 'Rule 2 — Annual 3-Yr (pay every year, up to 3 yrs from due date)'
        : 'Rule 1 — Niche 5-Yr (5 yrs from burial date to make any payment)';
    const locParts = [r.block?'Block '+r.block:'', r.lot?'Lot '+r.lot:'', r.layer?'Layer '+r.layer:''].filter(Boolean);
    const locStr   = locParts.join(' • ') || '—';
    const overdueLabel = r.tab === 'niche4yr' ? 'Years Unpaid (Since Burial)' : 'Overdue Stage';
    const overdueLine = r.stage_label
        ? `<div class="em-row"><span class="em-lbl">${overdueLabel}</span><span class="em-val red">${r.stage_label}</span></div>`
        : ((r.tab !== 'due_soon' && r.years_overdue) ? `<div class="em-row"><span class="em-lbl">${overdueLabel}</span><span class="em-val red">${r.years_overdue} yrs</span></div>` : '');

    document.getElementById('emailModalBody').innerHTML = `
    <div style="font-family:'Inter',sans-serif;font-size:.8rem;">

        ${r.already_sent ? `<div style="background:#f0fdf4;border:1px solid #86efac;border-radius:7px;padding:8px 12px;margin-bottom:10px;font-size:.72rem;color:#166534;display:flex;align-items:center;gap:7px;"><i class="bi bi-check-circle-fill"></i><span>Already sent on <strong>${r.already_sent}</strong> — resending will create a new log entry.</span></div>` : ''}
        ${!hasEmail ? `<div style="background:#fffbeb;border:1px solid #fde68a;border-radius:7px;padding:8px 12px;margin-bottom:10px;font-size:.72rem;color:#92400e;"><i class="bi bi-exclamation-triangle-fill me-1"></i><strong>No email on file.</strong> Enter one below to proceed.</div>` : ''}

        <div class="em-card">
            <div class="em-card-hdr">
                <div>
                    <span class="em-card-code">${r.record_code}</span>
                    <span class="em-card-name">${r.deceased}</span>
                </div>
                <span class="em-badge ${badgeCls}">${r.reminder_status}</span>
            </div>
            <div class="em-card-body">

                <div class="em-section">
                    <div class="em-section-title"><i class="bi bi-person-fill"></i> Payer / Owner</div>
                    <div class="em-row"><span class="em-lbl">Payer Name</span><span class="em-val bold">${r.payer || '—'}</span></div>
                    <div class="em-row"><span class="em-lbl">Contact</span><span class="em-val">${r.contact || '—'}</span></div>
                    <div class="em-row"><span class="em-lbl">Grave Type</span><span class="em-val">${r.grave_type || '—'}</span></div>
                    <div class="em-row"><span class="em-lbl">Location</span><span class="em-val">${locStr}</span></div>
                    <div class="em-row"><span class="em-lbl">Coverage</span><span class="em-val">${r.particulars || '—'}</span></div>
                </div>

                <div class="em-section">
                    <div class="em-section-title"><i class="bi bi-cash-stack"></i> Payment Summary</div>
                    <div class="em-row"><span class="em-lbl">Total Due</span><span class="em-val mono">₱${r.total_due}</span></div>
                    <div class="em-row"><span class="em-lbl">Total Paid</span><span class="em-val green">₱${r.total_paid}</span></div>
                    <div class="em-row" style="border-top:1.5px solid #e2e8f0;padding-top:.3rem;margin-top:.2rem;">
                        <span class="em-lbl"><strong>Remaining Balance</strong></span>
                        <span class="em-val red" style="font-size:.82rem;">₱${r.total_bal}</span>
                    </div>
                </div>

                <div class="em-section" style="margin-bottom:0;">
                    <div class="em-section-title"><i class="bi bi-alarm-fill"></i> Threshold</div>
                    <div class="em-row"><span class="em-lbl">Payment Plan</span><span class="em-val" style="color:#1d4ed8;font-weight:600;font-size:.71rem;">${ruleDesc}</span></div>
                    <div class="em-row"><span class="em-lbl">Reference Date</span><span class="em-val">${fmtDate(r.anchor_date)} <small style="color:#94a3b8;">(${r.anchor_label || '—'})</small></span></div>
                    <div class="em-row"><span class="em-lbl">${r.payment_mode === 'annual_3yr' ? 'Annual Due Date' : 'Threshold Date'}</span><span class="em-val" style="color:${sc};font-weight:700;">${fmtDate(r.threshold_date)}</span></div>
                    ${overdueLine}
                    <div class="em-row" style="border-bottom:none;"><span class="em-lbl">Reminder Status</span><span class="em-val" style="color:${sc};font-weight:700;">${r.reminder_status}</span></div>
                </div>

            </div>
        </div>

        <div style="margin-bottom:10px;">
            <label style="font-size:.62rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#64748b;display:block;margin-bottom:.28rem;">
                Send To <span style="color:#dc2626;">*</span>
            </label>
            <input type="email" id="emailToInput" class="rm-input" value="${r.email || ''}" placeholder="payer@email.com">
        </div>

        <div style="background:#fffbeb;border:1px solid #fde68a;border-radius:7px;padding:7px 10px;font-size:.67rem;color:#1e40af;font-weight:500;display:flex;align-items:center;gap:.4rem;">
            <i class="bi bi-info-circle-fill" style="color:#3b82f6;flex-shrink:0;"></i>
            No penalty applies per LGU policy — this is a courtesy reminder only.
        </div>
    </div>`;

    document.getElementById('emailSendBtn').onclick = () => doSendEmail(r);
    new bootstrap.Modal(document.getElementById('emailModal')).show();
}

function doSendEmail(r) {
    const emailTo = (document.getElementById('emailToInput')?.value || '').trim();
    if (!emailTo || !emailTo.includes('@')) {
        showToast('err', 'Invalid Email', 'Please enter a valid email address.');
        return;
    }

    const btn = document.getElementById('emailSendBtn');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" style="width:13px;height:13px;border-width:2px;"></span> Sending…';

    const payload = {
        record_id:       r.id,
        email_to:        emailTo,
        payer:           r.payer        || 'Valued Client',
        deceased:        r.deceased     || '',
        record_code:     r.record_code  || '',
        payment_mode:    r.payment_mode || '',
        urgency:         r.reminder_status || '',
        reminder_type:   r.reminder_status || '',
        reminder_status: r.reminder_status || '',
        total_bal:       r.total_bal    || '0.00',
        threshold_date:  r.threshold_date || '',
        due_date:        r.threshold_date || '',
        years_overdue:   r.years_overdue || 0,
        penalty:         '',
        subject:         'Payment Reminder — ' + LGU_LETTERHEAD.office + ' (' + (r.record_code || '') + ')',
        message:         '',
    };

    fetch('send_reminder_email.php', {
        method:  'POST',
        headers: { 'Content-Type': 'application/json' },
        body:    JSON.stringify(payload),
    })
    .then(res => {
        if (!res.ok) throw new Error('HTTP ' + res.status);
        return res.json();
    })
    .then(data => {
        bootstrap.Modal.getInstance(document.getElementById('emailModal')).hide();
        if (data.success) {
            logReminder({ record_id: r.id, action_type: 'email', reminder_type: r.reminder_status, recipient_email: emailTo });
            showToast('ok', 'Email Sent', 'Reminder delivered to ' + emailTo);
            const card = document.getElementById('card-' + r.id);
            if (card) {
                const emailBtn = card.querySelector('.act-email');
                if (emailBtn && !emailBtn.querySelector('.sent-badge')) {
                    emailBtn.insertAdjacentHTML('beforeend', '<span class="sent-badge"><i class="bi bi-check"></i> Sent</span>');
                }
            }
        } else {
            showToast('err', 'Send Failed', data.message || 'Could not send email. Check SMTP settings.');
        }
    })
    .catch(err => {
        bootstrap.Modal.getInstance(document.getElementById('emailModal'))?.hide();
        showToast('err', 'Network Error', 'Could not reach send_reminder_email.php — ' + err.message);
    })
    .finally(() => {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-send-fill"></i> Send Email';
    });
}

// ── PRINT MODAL ──────────────────────────────────────────────────────────────
let _printData = null;

function openPrintModal(r) {
    _printData = r;
    const isPullout  = r.tab === 'pullout';
    const isOverdue  = r.tab === 'overdue';
    const isWarning  = r.tab === 'warning';
    const isNotif    = r.tab === 'notification';
    const isNiche4yr = r.tab === 'niche4yr';
    const sc         = statusColor(r.tab);
    const ruleDesc   = r.payment_mode === 'annual_3yr'
        ? 'Rule 2 — Annual 3-Yr (pay every year, up to 3 yrs from due date)'
        : 'Rule 1 — Niche 5-Yr (5 yrs from burial date to make any payment)';
    const locParts   = [r.block?'Block '+r.block:'', r.lot?'Lot '+r.lot:'', r.layer?'Layer '+r.layer:''].filter(Boolean);
    const locStr     = locParts.join(' • ') || '—';
    const bgLight    = isPullout ? '#f5f3ff' : (isOverdue ? '#fef2f2' : (isWarning ? '#fff7ed' : (isNotif ? '#fefce8' : (isNiche4yr ? '#ccfbf1' : '#fffbeb'))));

    const urgencyLabel = {
        pullout:      'FOR PULL-OUT REVIEW',
        overdue:      'OVERDUE — FINAL NOTICE (YEAR 3)',
        warning:      'WARNING NOTICE (YEAR 2 UNPAID)',
        notification: 'NOTIFICATION (YEAR 1 UNPAID)',
        niche4yr:     'FINAL NOTICE — 4 YEARS UNPAID (RULE 1)',
        due_soon:     'STANDARD PAYMENT REMINDER',
    }[r.tab] || 'STANDARD PAYMENT REMINDER';

    const salutation = {
        pullout: `This is an official notice from the ${LGU_LETTERHEAD.office} informing you that the tenure period for the niche assignment under your name has <strong>reached its expiration threshold</strong>. In accordance with LGU Cemetery Management Policy, this record is now <strong>pending administrative review for pull-out</strong>. We respectfully request your immediate attention to settle any outstanding balance or to coordinate with our office regarding the renewal or disposition of the said niche.`,
        overdue: `This is a <strong>final reminder</strong> from the ${LGU_LETTERHEAD.office}. Your annual payment has now been unpaid for <strong>3 years</strong>. This is the last notice before this record is escalated for Delinquent review and Columbarium Transfer. We strongly encourage you to visit our office at the soonest possible time to settle your outstanding balance.`,
        warning: `This is a <strong>warning notice</strong> from the ${LGU_LETTERHEAD.office}. Your annual payment has been unpaid for <strong>2 years</strong>. Please settle your balance soon to keep this record in good standing and to avoid escalation to Overdue status.`,
        notification: `This is a courtesy reminder from the ${LGU_LETTERHEAD.office} informing you that your <strong>annual payment is now due</strong> (Year 1 unpaid). We kindly request you to settle your outstanding balance at your earliest convenience.`,
        niche4yr: `This is a <strong>final courtesy notice</strong> from the ${LGU_LETTERHEAD.office}. Under the Niche 5-Year plan (Rule 1), our records show <strong>no confirmed payment for 4 years</strong> since burial. You have <strong>approximately one (1) year remaining</strong> before this record automatically reaches the 5-year no-payment threshold and becomes eligible for Delinquent review and Columbarium Transfer. We strongly encourage you to settle your balance or coordinate with our office as soon as possible.`,
        due_soon: `This is a courtesy reminder from the ${LGU_LETTERHEAD.office} informing you that the tenure period / annual due date for the niche assignment under your name will occur within the next <strong>30 days</strong>. We kindly request you to settle your outstanding balance at your earliest convenience to maintain the continuity of the niche assignment.`,
    }[r.tab];

    const noticeFooter = isPullout
        ? 'Failure to act within the prescribed period may result in this record being formally flagged Delinquent and queued for Columbarium Transfer in accordance with the LGU Cemetery Management Ordinance. Please coordinate with our office immediately.'
        : (isOverdue
            ? 'Failure to settle this balance may result in this record being escalated to Delinquent status. No penalty or interest applies — please settle at your earliest convenience.'
            : (isNiche4yr
                ? 'This record is now in its final year before automatically reaching the 5-year no-payment threshold under Rule 1. Please settle any balance or coordinate with our office immediately to avoid Delinquent status and Columbarium Transfer review. No penalty or interest applies.'
                : 'For inquiries and payment transactions, please visit the Cemetery Office during regular business hours, Monday to Friday, 8:00 AM – 5:00 PM. Please bring this notice as your reference when making payment.'));

    const overdueLabel = isNiche4yr ? 'Years Unpaid (Since Burial)' : 'Overdue Stage';
    const overdueRow = r.stage_label
        ? `<tr style="background:#f8fafc;"><td style="padding:6px 12px;color:#64748b;border-bottom:1px solid #e2e8f0;">${overdueLabel}</td><td style="padding:6px 12px;font-weight:800;color:${sc};border-bottom:1px solid #e2e8f0;">${r.stage_label}</td></tr>`
        : ((r.tab !== 'due_soon' && r.years_overdue)
            ? `<tr style="background:#f8fafc;"><td style="padding:6px 12px;color:#64748b;border-bottom:1px solid #e2e8f0;">${overdueLabel}</td><td style="padding:6px 12px;font-weight:800;color:${sc};border-bottom:1px solid #e2e8f0;">${r.years_overdue} yrs</td></tr>`
            : '');

    document.getElementById('printModalBody').innerHTML = `
<div id="print-letter" style="font-family:'Inter',sans-serif;max-width:680px;margin:0 auto;color:#1c2536;padding:0 4px;">

    ${buildLetterhead(r)}

    <div style="background:${bgLight};border:1.5px solid ${sc};border-radius:6px;padding:7px 14px;margin-bottom:16px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px;">
        <div style="font-size:.68rem;font-weight:800;text-transform:uppercase;letter-spacing:.1em;color:${sc};">${urgencyLabel}</div>
        <div style="font-size:.67rem;color:#64748b;">Ref: <strong style="font-family:monospace;color:#2563eb;">${r.record_code}</strong></div>
    </div>

    <div style="margin-bottom:14px;">
        <div style="font-size:.58rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:#94a3b8;margin-bottom:4px;">Addressed To:</div>
        <div style="font-size:1rem;font-weight:700;color:#0d1b2a;">${r.payer || '—'}</div>
        ${r.address ? `<div style="font-size:.75rem;color:#475569;margin-top:1px;">${r.address}</div>` : ''}
        <div style="font-size:.72rem;color:#64748b;margin-top:1px;">Contact: ${r.contact || '—'} &nbsp;|&nbsp; Email: ${r.email || '—'}</div>
    </div>

    <div style="font-size:.75rem;line-height:1.8;color:#374151;margin-bottom:14px;">
        <strong>Dear ${r.payer || 'Valued Client'},</strong><br><br>
        ${salutation}
    </div>

    <table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin-bottom:14px;font-size:.73rem;">
        <thead><tr style="background:#0d1b2a;">
            <th colspan="2" style="padding:7px 12px;color:#fff;font-size:.63rem;text-transform:uppercase;letter-spacing:.08em;font-weight:600;text-align:left;">Record &amp; Niche Details</th>
        </tr></thead>
        <tbody>
            <tr style="background:#f8fafc;"><td style="padding:6px 12px;color:#64748b;width:38%;border-bottom:1px solid #e2e8f0;">Record Code</td><td style="padding:6px 12px;font-weight:700;color:#2563eb;font-family:monospace;border-bottom:1px solid #e2e8f0;">${r.record_code}</td></tr>
            <tr><td style="padding:6px 12px;color:#64748b;border-bottom:1px solid #e2e8f0;">Deceased Name</td><td style="padding:6px 12px;font-weight:700;color:#0d1b2a;border-bottom:1px solid #e2e8f0;">${r.deceased}</td></tr>
            <tr style="background:#f8fafc;"><td style="padding:6px 12px;color:#64748b;border-bottom:1px solid #e2e8f0;">Date of Death</td><td style="padding:6px 12px;border-bottom:1px solid #e2e8f0;">${fmtDate(r.date_of_death)}</td></tr>
            <tr><td style="padding:6px 12px;color:#64748b;border-bottom:1px solid #e2e8f0;">Burial Date</td><td style="padding:6px 12px;border-bottom:1px solid #e2e8f0;">${fmtDate(r.burial_date)}</td></tr>
            <tr style="background:#f8fafc;"><td style="padding:6px 12px;color:#64748b;border-bottom:1px solid #e2e8f0;">Address</td><td style="padding:6px 12px;border-bottom:1px solid #e2e8f0;">${r.address || '—'}</td></tr>
            <tr style="background:#f8fafc;"><td style="padding:6px 12px;color:#64748b;border-bottom:1px solid #e2e8f0;">Grave Type</td><td style="padding:6px 12px;border-bottom:1px solid #e2e8f0;">${r.grave_type || '—'}</td></tr>
            <tr><td style="padding:6px 12px;color:#64748b;border-bottom:1px solid #e2e8f0;">Location</td><td style="padding:6px 12px;font-weight:600;border-bottom:1px solid #e2e8f0;">${locStr}</td></tr>
            <tr style="background:#f8fafc;"><td style="padding:6px 12px;color:#64748b;border-bottom:1px solid #e2e8f0;">Particulars / Coverage</td><td style="padding:6px 12px;border-bottom:1px solid #e2e8f0;">${r.particulars || '—'}</td></tr>
        </tbody>
    </table>

    <table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin-bottom:14px;font-size:.73rem;">
        <thead><tr style="background:#0d1b2a;">
            <th colspan="2" style="padding:7px 12px;color:#fff;font-size:.63rem;text-transform:uppercase;letter-spacing:.08em;font-weight:600;text-align:left;">Payment &amp; Threshold Summary</th>
        </tr></thead>
        <tbody>
            <tr style="background:#f8fafc;"><td style="padding:6px 12px;color:#64748b;width:38%;border-bottom:1px solid #e2e8f0;">Total Due</td><td style="padding:6px 12px;font-family:monospace;border-bottom:1px solid #e2e8f0;">₱${r.total_due}</td></tr>
            <tr><td style="padding:6px 12px;color:#64748b;border-bottom:1px solid #e2e8f0;">Total Paid</td><td style="padding:6px 12px;font-family:monospace;color:#16a34a;font-weight:700;border-bottom:1px solid #e2e8f0;">₱${r.total_paid}</td></tr>
            <tr style="background:#f8fafc;"><td style="padding:6px 12px;color:#64748b;border-bottom:1px solid #e2e8f0;">Remaining Balance</td><td style="padding:6px 12px;font-family:monospace;color:#dc2626;font-weight:800;border-bottom:1px solid #e2e8f0;">₱${r.total_bal}</td></tr>
            <tr><td style="padding:6px 12px;color:#64748b;border-bottom:1px solid #e2e8f0;">Payment Plan</td><td style="padding:6px 12px;color:#1d4ed8;font-weight:600;border-bottom:1px solid #e2e8f0;">${ruleDesc}</td></tr>
            <tr style="background:#f8fafc;"><td style="padding:6px 12px;color:#64748b;border-bottom:1px solid #e2e8f0;">${r.payment_mode === 'annual_3yr' ? 'Annual Due Date' : 'Threshold Date'}</td><td style="padding:6px 12px;font-weight:800;color:${sc};border-bottom:1px solid #e2e8f0;">${fmtDate(r.threshold_date)}</td></tr>
            ${overdueRow}
        </tbody>
    </table>

    <div style="background:${bgLight};border-left:3px solid ${sc};padding:10px 14px;margin-bottom:16px;border-radius:0 6px 6px 0;font-size:.73rem;color:#374151;line-height:1.75;">
        <div style="font-size:.6rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:${sc};margin-bottom:5px;">⚠ Important Notice</div>
        ${noticeFooter}
    </div>



    <div style="display:flex;justify-content:space-between;align-items:flex-end;padding-top:14px;border-top:2px solid #0d1b2a;flex-wrap:wrap;gap:14px;">
        <div style="font-size:.67rem;color:#64748b;max-width:240px;line-height:1.6;">
            This document is an official notice issued by the<br>
            <strong style="color:#0d1b2a;">${LGU_LETTERHEAD.office}</strong><br>
            Please bring this letter when visiting our office.
        </div>
        <div style="text-align:center;min-width:210px;">
            <div style="height:34px;"></div>
            <div style="border-top:1.5px solid #0d1b2a;padding-top:5px;">
                <div style="font-size:.78rem;font-weight:800;color:#0d1b2a;letter-spacing:.02em;">CEMETERY ADMINISTRATOR</div>
                <div style="font-size:.64rem;color:#64748b;">${LGU_LETTERHEAD.office}</div>
            </div>
        </div>
    </div>

    <div style="text-align:center;margin-top:14px;padding-top:10px;border-top:1px solid #e2e8f0;font-size:.58rem;color:#cbd5e1;">
        Generated: ${new Date().toLocaleDateString('en-PH',{year:'numeric',month:'long',day:'numeric'})} &nbsp;·&nbsp; ${LGU_LETTERHEAD.municipality} Cemetery Management System &nbsp;·&nbsp; Document Reference: ${r.record_code}
    </div>
</div>`;

    new bootstrap.Modal(document.getElementById('printModal')).show();
}

function doPrint() {
    const content = document.getElementById('print-letter')?.innerHTML;
    if (!content) return;
    const w = window.open('', '', 'width=820,height=1000');
    w.document.write(`<!DOCTYPE html><html><head><title>Reminder Letter — ${_printData?.record_code || ''}</title>
        <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
        <style>*{box-sizing:border-box;}body{font-family:'Inter',sans-serif;margin:0;padding:28px 36px;color:#1c2536;background:#fff;}@page{margin:18mm 16mm;}@media print{body{padding:0;}}</style>
        </head><body>${content}<script>window.onload=()=>{window.print();window.close();};<\/script></body></html>`);
    w.document.close();
    if (_printData) {
        logReminder({ record_id: _printData.id, action_type: 'print', reminder_type: _printData.reminder_status });
        const card = document.getElementById('card-' + _printData.id);
        if (card) {
            const printBtn = card.querySelector('.act-print');
            if (printBtn && !printBtn.querySelector('.sent-badge')) {
                printBtn.insertAdjacentHTML('beforeend', '<span class="sent-badge"><i class="bi bi-check"></i> Printed</span>');
            }
        }
    }
}

// ── LOG REMINDER ─────────────────────────────────────────────────────────────
function logReminder(payload) {
    return fetch('log_reminder.php', {
        method:  'POST',
        headers: { 'Content-Type': 'application/json' },
        body:    JSON.stringify(payload),
    }).catch(() => {});
}

// ── TOAST ────────────────────────────────────────────────────────────────────
let _toastTimer;
function showToast(type, msg, sub) {
    const el = document.getElementById('rmToast');
    el.className = 'rm-toast t-' + type;
    document.getElementById('rmToastIcon').textContent = type === 'ok' ? '✅' : (type === 'err' ? '❌' : 'ℹ️');
    document.getElementById('rmToastMsg').textContent  = msg;
    document.getElementById('rmToastSub').textContent  = sub || '';
    el.classList.add('show');
    clearTimeout(_toastTimer);
    _toastTimer = setTimeout(() => el.classList.remove('show'), 5500);
    el.onclick  = () => el.classList.remove('show');
}

// ── AUTO REFRESH (5 min) ──────────────────────────────────────────────────────
let _refreshSecs = 300;
setInterval(() => { if (--_refreshSecs <= 0) location.reload(); }, 1000);
</script>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>