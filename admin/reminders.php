<?php
/**
 * Admin - Payment Reminders (LGU-Compliant, No Penalty)
 * Cemetery Records & Payment Management System
 *
 * ══════════════════════════════════════════════════════════════════════
 * NOW SHARES THE SAME MONITORING ENGINE AS records.php / payments_history.php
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

requireAdmin();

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
// SHARED MONITORING ENGINE — must stay in sync with records.php and
// payments_history.php so all three pages agree. NOTE: the new Rule-1
// "4-Year Unpaid Notice" stage added here is specific to this page's
// reminder workflow — mirror this change in the other two files if you
// want them to also recognize the 'niche_warning' status.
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
if (!defined('LGU_SEAL_URL'))     define('LGU_SEAL_URL', 'data:image/png;base64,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');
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