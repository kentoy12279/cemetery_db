<?php
/**
 * Admin - Payments History
 * Cemetery Records & Payment Management System
 *
 * ══════════════════════════════════════════════════════════════════════
 * LGU-COMPLIANT STATUS WORKFLOW — NO PENALTY, EVER
 * (Kept in sync with records.php and add_payment.php intentionally)
 * ──────────────────────────────────────────────────────────────────────
 * RULE 1 — payment_mode = niche_5yr  (new client's FIRST burial)
 *   • 5 YEARS from burial_date to make any confirmed payment.
 *   • ACTIVE for the full 5-year window.
 *   • ZERO confirmed payments by the 5-year mark → DELINQUENT
 *     → "Flag" button appears directly (no Review step on this page).
 *   • Niche paid in FULL within the 5 years → PAID, clock stops.
 *     Record only re-enters monitoring (Rule 2) once a NEW burial is
 *     added against it (payment_mode switched to annual_3yr).
 *     NOTE: When PAID, NO "New Burial" button is shown here.
 *           Admin must go to Records Management to add a new burial.
 *
 * RULE 2 — payment_mode = annual_3yr  (NEW burial on a fully-paid
 *          Rule-1 record)
 *   • Client must pay every year, for up to 3 years.
 *   • ACTIVE until annual_due_date.
 *   • Past annual_due_date and unpaid:
 *       0  – <1 yr  → NOTIFICATION  (Year 1 unpaid)
 *       1  – <2 yrs → WARNING        (Year 2 unpaid)
 *       2  – <3 yrs → OVERDUE        (Year 3 unpaid)
 *       ≥3 yrs      → DELINQUENT     → "Flag" button appears directly
 *
 * RULE 3 — No penalties / interest at any stage, ever.
 *
 * DELINQUENT FLOW ON THIS PAGE:
 *  • When monitoring_status === 'delinquent', a "⚫ Flag" button appears.
 *  • Admin clicks Flag → Flag Delinquent modal opens (reason + notes).
 *  • Admin confirms → POST action=flag_columbarium runs.
 *  • Record status = DELINQUENT, is_delinquent = 1.
 *  • Record disappears from this table → managed in columbarium_transfer.php.
 *  • NOTE: No "Review" step here — that is records.php only.
 *
 * AUTO-ARCHIVE ON PAID (NEW):
 *  • When monitoring_status === 'paid' (niche fully paid, Rule 1), the
 *    record is archived IMMEDIATELY on this page's load — same
 *    mechanism as archive_record.php's manual archive/lock action
 *    (is_locked = 1, lock_reason set, locked_at = NOW()).
 *  • This runs every time this page loads (admin-only; NOT mirrored on
 *    staff/payments_history.php on purpose — flagging/archiving stays
 *    an admin action, consistent with the Delinquent flag being
 *    admin-only too).
 *  • Consequence: to add a new burial (Rule 2 / annual_3yr) on a
 *    record that has already gone PAID, an admin must first Restore it
 *    from Archived Records, then use Records Management to add the
 *    burial. records.php should get the identical block if you want
 *    PAID records to disappear from there too on its own page loads.
 *
 * NAMING NOTE:
 *  • Underlying `payments.particulars` values are unchanged:
 *      'New Niche', 'Maintenance Fee', 'Exhume'
 *    (every other page — columbarium_transfer.php, verify_payments.php,
 *    all_payments.php, the LGU monitoring engine — reads these exact
 *    strings, so they are NOT renamed in the database).
 *  • The staff-facing DISPLAY labels are the walk-in Payment Type names
 *    used on add_payment.php:
 *      'New Niche'       → "5-Year Burial Payment"
 *      'Maintenance Fee' → "3-Year Annual Payment"
 *      'Exhume'          → "Exhume Payment"
 *    $TYPE_LABELS below is the single source of truth for that mapping
 *    on this page, kept identical to add_payment.php's $TYPE_LABELS.
 * ══════════════════════════════════════════════════════════════════════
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

// ── Underlying DB values — unchanged (do not rename; other pages depend
//    on these exact strings). ─────────────────────────────────────────
$paymentTypes = ['New Niche', 'Maintenance Fee', 'Exhume'];

// ── Display labels shown to staff — kept identical to add_payment.php's
//    $TYPE_LABELS so both pages always describe the same walk-in
//    Payment Type the same way. ──────────────────────────────────────
$TYPE_LABELS = [
    'New Niche'       => '5-Year Burial Payment',
    'Maintenance Fee' => '3-Year Annual Payment',
    'Exhume'          => 'Exhume Payment',
];
// Shorter labels for tight table cells (Particulars Paid column, tooltips)
$TYPE_LABELS_SHORT = [
    'New Niche'       => '5-Yr Burial',
    'Maintenance Fee' => '3-Yr Annual',
    'Exhume'          => 'Exhume',
];

// ══════════════════════════════════════════════════════════════════════
// LGU POLICY CONSTANTS
// ══════════════════════════════════════════════════════════════════════
if (!defined('LGU_NICHE_5YR_YEARS'))      define('LGU_NICHE_5YR_YEARS', 5);
if (!defined('LGU_ANNUAL_NOTIFY_YEARS'))  define('LGU_ANNUAL_NOTIFY_YEARS', 1);
if (!defined('LGU_ANNUAL_WARNING_YEARS')) define('LGU_ANNUAL_WARNING_YEARS', 2);
if (!defined('LGU_ANNUAL_OVERDUE_YEARS')) define('LGU_ANNUAL_OVERDUE_YEARS', 3);

// ══════════════════════════════════════════════════════════════════════
// SHARED MONITORING ENGINE (identical algorithm to records.php / add_payment.php)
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
            $anchor   = $rec['burial_date'] ?? null;
            $nicheDue = floatval($rec['niche_due'] ?? 0);
            $nichePaid= floatval($rec['total_paid'] ?? 0);

            $out['anchor_label'] = 'Burial Date';
            $out['anchor_date']  = $anchor;

            // If niche is fully paid (balance = 0 and due > 0 and paid >= due) → PAID, done.
            if ($nicheDue > 0 && $nichePaid >= $nicheDue) {
                $out['monitoring_status'] = 'paid';
                return $out;
            }

            // Has at least one confirmed payment but not fully paid yet → ACTIVE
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
// DB MIGRATION — Add tracking columns if missing (idempotent)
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

// ══════════════════════════════════════════════════════════════════════
// POST HANDLER
// ══════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'], $_POST['record_id'])) {
    $recordId = (int)$_POST['record_id'];
    $action   = sanitize($_POST['action']);

    // ── Flag for Columbarium Transfer (direct — no Review step on this page) ──
    if ($action === 'flag_columbarium' && $recordId > 0) {
        $flaggedBy = $_SESSION['user_name'] ?? $_SESSION['user_email'] ?? 'Staff';
        $reason    = sanitize($_POST['delinquent_reason'] ?? 'Threshold reached under LGU policy');
        $notes     = sanitize($_POST['delinquent_notes']  ?? '');

        $db->query("UPDATE cemetery_records SET
                        status                  = 'DELINQUENT',
                        is_delinquent           = 1,
                        delinquent_flagged_at   = NOW(),
                        delinquent_reason       = :reason,
                        delinquent_notes        = :notes
                    WHERE id = :id AND is_locked = 0");
        $db->bind(':reason', $reason);
        $db->bind(':notes',  $notes);
        $db->bind(':id',     $recordId);

        if ($db->execute()) {
            logAudit(getCurrentUserId(), 'flag_columbarium',
                "Record ID $recordId flagged DELINQUENT for Columbarium Transfer by $flaggedBy. Reason: $reason");
            setFlashMessage('success', '⚫ Record flagged Delinquent and queued for Columbarium Transfer.');
        } else {
            setFlashMessage('danger', 'Failed to flag record for Columbarium Transfer.');
        }
    }

    // ── Send Reminder (Rule 2 stages: notification | warning | overdue) ──
    elseif ($action === 'send_reminder' && $recordId > 0) {
        $db->query("SELECT id, deceased_name, record_code, email, payer_name, annual_due_date
                     FROM cemetery_records WHERE id = :id");
        $db->bind(':id', $recordId);
        $targetRec = $db->single();

        if ($targetRec) {
            $stage = sanitize($_POST['reminder_stage'] ?? 'notification');

            $db->query("UPDATE cemetery_records SET
                            reminder_sent_at  = NOW(),
                            reminder_count    = reminder_count + 1,
                            reminder_stage    = :stage
                        WHERE id = :id");
            $db->bind(':stage', $stage);
            $db->bind(':id',    $recordId);
            $db->execute();

            $stageMeta = [
                'notification' => [
                    'subject' => "Reminder: Annual Payment Due — {$targetRec['record_code']}",
                    'body'    => 'This is a friendly reminder that your annual payment is now due (Year 1 unpaid). No penalties or interest apply — please settle at your convenience at the LGU office.',
                ],
                'warning' => [
                    'subject' => "Warning: Annual Payment 2 Years Unpaid — {$targetRec['record_code']}",
                    'body'    => 'Your annual payment has now been unpaid for 2 years. Please settle it soon to keep this record in good standing. No penalties or interest apply, but continued non-payment may lead to the record becoming Delinquent.',
                ],
                'overdue' => [
                    'subject' => "URGENT: Annual Payment Overdue (Year 3) — {$targetRec['record_code']}",
                    'body'    => 'Your annual payment is now overdue for the 3rd year. This is the final reminder before the record is flagged Delinquent and queued for Columbarium Transfer. No penalties or interest apply — please settle as soon as possible at the LGU office.',
                ],
            ];
            $meta = $stageMeta[$stage] ?? $stageMeta['notification'];

            $emailed = false;
            if (!empty($targetRec['email']) && filter_var($targetRec['email'], FILTER_VALIDATE_EMAIL) && function_exists('sendEmail')) {
                $siteName = defined('SITE_NAME') ? SITE_NAME : 'Cemetery Records System';
                $emailBody = "<!DOCTYPE html><html><body style='font-family:Arial,sans-serif;'>"
                    . "<p>Dear " . htmlspecialchars($targetRec['payer_name'] ?: 'Valued Client') . ",</p>"
                    . "<p>{$meta['body']}</p>"
                    . "<p><strong>Record:</strong> " . htmlspecialchars($targetRec['record_code']) . " — " . htmlspecialchars($targetRec['deceased_name']) . "<br>"
                    . "<strong>Annual Due Date:</strong> " . htmlspecialchars($targetRec['annual_due_date'] ?? '—') . "</p>"
                    . "<p>&copy; " . date('Y') . " {$siteName}</p></body></html>";
                $emailed = sendEmail($targetRec['email'], $meta['subject'], $emailBody);
            }

            logAudit(getCurrentUserId(), 'send_reminder',
                "Reminder ($stage) sent for record ID $recordId" . ($emailed ? ' — emailed.' : ' — no email on file.'));
            setFlashMessage('success', $emailed
                ? '📧 Reminder emailed to payer successfully.'
                : '🔔 Reminder logged. No email on file — use Print Notice instead.');
        } else {
            setFlashMessage('danger', 'Record not found.');
        }
    }

    $q = http_build_query(array_filter([
        'search'     => $_GET['search']     ?? '',
        'status'     => $_GET['status']     ?? '',
        'type'       => $_GET['type']       ?? '',
        'date_start' => $_GET['date_start'] ?? '',
        'date_end'   => $_GET['date_end']   ?? '',
        'letter'     => $_GET['letter']     ?? '',
    ], fn($v) => $v !== ''));
    header("Location: payments_history.php" . ($q ? "?$q" : ''));
    exit;
}

// ── FILTERS ────────────────────────────────────────────────────────
$filters = [
    'search'     => sanitize($_GET['search']     ?? ''),
    'status'     => sanitize($_GET['status']     ?? ''),
    'type'       => sanitize($_GET['type']       ?? ''),
    'date_start' => sanitize($_GET['date_start'] ?? ''),
    'date_end'   => sanitize($_GET['date_end']   ?? ''),
    'letter'     => sanitize($_GET['letter']     ?? ''),
];
if ($filters['status'] === 'added') $filters['status'] = '';

$activeLetter = '';
if (!empty($filters['letter'])) {
    $l = strtoupper(trim($filters['letter']));
    if (strlen($l) === 1 && $l >= 'A' && $l <= 'Z') $activeLetter = $l;
}

// ── Delinquent count (for header link) ──────────────────────────
$db->query("SELECT COUNT(*) AS c FROM cemetery_records WHERE (is_delinquent = 1 OR UPPER(TRIM(status)) = 'DELINQUENT') AND is_locked = 0");
$delinquentCount = (int)($db->single()['c'] ?? 0);

// ── QUERY ──────────────────────────────────────────────────────────
$whereClauses = [
    "1=1",
    "cr.is_locked = 0",
    "cr.is_delinquent = 0",
    "UPPER(TRIM(cr.status)) <> 'DELINQUENT'",
];
$bindings = [];

if (!empty($filters['search'])) {
    $whereClauses[] = "(p_latest.payer_name LIKE :s1 OR cr.payer_name LIKE :s2 OR p_latest.or_number LIKE :s3)";
    $bindings[':s1'] = '%' . $filters['search'] . '%';
    $bindings[':s2'] = '%' . $filters['search'] . '%';
    $bindings[':s3'] = '%' . $filters['search'] . '%';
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

        cr.payment_mode,
        cr.linked_record_id,
        cr.annual_due_date,
        cr.annual_years_unpaid,

        COALESCE(cr.total_due,        0) AS niche_due,
        COALESCE(cr.maintenance_due,  0) AS maintenance_due,
        COALESCE(cr.exhume_due,       0) AS exhume_due,

        COALESCE(ps.niche_paid,       0) AS niche_paid,
        COALESCE(ps.maintenance_paid, 0) AS maintenance_paid,
        COALESCE(ps.exhume_paid,      0) AS exhume_paid,

        GREATEST(0, COALESCE(cr.total_due,       0) - COALESCE(ps.niche_paid,       0)) AS niche_balance,
        GREATEST(0, COALESCE(cr.maintenance_due, 0) - COALESCE(ps.maintenance_paid, 0)) AS maintenance_balance,
        GREATEST(0, COALESCE(cr.exhume_due,      0) - COALESCE(ps.exhume_paid,      0)) AS exhume_balance,

        COALESCE(NULLIF(TRIM(cr.payer_name), ''), p_latest.payer_name) AS payer_name,
        p_latest.or_number         AS latest_or,
        p_latest.latest_date       AS latest_date,
        p_latest.particulars       AS latest_type,
        p_latest.latest_id         AS latest_payment_id,
        p_latest.payer_contact     AS latest_payer_contact,
        p_latest.remarks           AS latest_remarks,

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
        COALESCE(pts.exhume_count,       0) AS exhume_count,

        niche_pay.last_niche_date,

        COALESCE((
            SELECT SUM(p.amount) FROM payments p
            WHERE p.record_id = cr.id AND LOWER(TRIM(p.status)) = 'confirmed'
        ), 0) AS total_paid

    FROM cemetery_records cr

    LEFT JOIN (
        SELECT record_id,
            COALESCE(SUM(CASE WHEN particulars='New Niche'       THEN amount ELSE 0 END),0) AS niche_paid,
            COALESCE(SUM(CASE WHEN particulars='Maintenance Fee' THEN amount ELSE 0 END),0) AS maintenance_paid,
            COALESCE(SUM(CASE WHEN particulars='Exhume'          THEN amount ELSE 0 END),0) AS exhume_paid
        FROM payments WHERE status='confirmed' GROUP BY record_id
    ) ps ON ps.record_id = cr.id

    LEFT JOIN (
        SELECT p1.record_id, p1.payer_name, p1.payer_contact, p1.remarks, p1.or_number, p1.particulars,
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
            MAX(CASE WHEN particulars='New Niche'       AND status='confirmed' THEN 1 ELSE 0 END) AS has_new_niche,
            MAX(CASE WHEN particulars='Maintenance Fee' AND status='confirmed' THEN 1 ELSE 0 END) AS has_maintenance,
            MAX(CASE WHEN particulars='Exhume'          AND status='confirmed' THEN 1 ELSE 0 END) AS has_exhume,
            SUM(CASE WHEN particulars='New Niche'       AND status='confirmed' THEN amount ELSE 0 END) AS new_niche_total,
            SUM(CASE WHEN particulars='Maintenance Fee' AND status='confirmed' THEN amount ELSE 0 END) AS maintenance_total,
            SUM(CASE WHEN particulars='Exhume'          AND status='confirmed' THEN amount ELSE 0 END) AS exhume_total,
            COUNT(CASE WHEN particulars='New Niche'       AND status='confirmed' THEN 1 END) AS new_niche_count,
            COUNT(CASE WHEN particulars='Maintenance Fee' AND status='confirmed' THEN 1 END) AS maintenance_count,
            COUNT(CASE WHEN particulars='Exhume'          AND status='confirmed' THEN 1 END) AS exhume_count
        FROM payments GROUP BY record_id
    ) pts ON pts.record_id = cr.id

    LEFT JOIN (
        SELECT record_id, MAX(date_paid) AS last_niche_date
        FROM payments
        WHERE LOWER(TRIM(particulars)) = 'new niche' AND LOWER(TRIM(status)) = 'confirmed'
        GROUP BY record_id
    ) niche_pay ON niche_pay.record_id = cr.id

    WHERE {$whereSQL}
    ORDER BY cr.deceased_name ASC
";

$db->query($sql);
foreach ($bindings as $k => $v) $db->bind($k, $v);
$records = $db->resultSet() ?: [];

// ══════════════════════════════════════════════════════════════════════
// MONITORING — Run LGU engine + build display data per record
// ══════════════════════════════════════════════════════════════════════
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

    // Niche is "locked" (fully paid) when due > 0 and paid >= due
    $r['niche_locked']   = ($nicheDue > 0 && $nicheBal <= 0);
    $r['last_niche_date_display'] = $r['last_niche_date'] ?? '';

    // Pass niche_due & total_paid so the engine can determine PAID correctly
    $r['total_paid'] = $nichePaid; // engine uses total_paid as niche-specific paid amount

    // Run the shared LGU engine
    $mon = lguComputeMonitoring($r);
    $r   = array_merge($r, $mon);

    // Restore full total_paid after engine run
    $r['total_paid'] = $totalPaid;

    // Exhume status
    $r['exhume_fee_paid'] = ($exhumeDue > 0 && $exhumePaid >= $exhumeDue);
    $r['exhume_locked']   = $r['exhume_fee_paid'];

    // Friendly label for the latest payment's particulars (walk-in Payment Type)
    $r['latest_type_label'] = !empty($r['latest_type'])
        ? ($TYPE_LABELS[$r['latest_type']] ?? $r['latest_type'])
        : '';

    // Build display values per monitoring_status
    switch ($r['monitoring_status']) {

        // ── DELINQUENT ──────────────────────────────────────────────
        case 'delinquent':
            $r['display_status'] = 'Delinquent — Columbarium';
            $r['status_class']   = 'status-delinquent';
            $r['row_class']      = 'row-delinquent';
            $r['row_monitor_badge']    = 'delinquent';
            $r['row_monitor_label']    = '⚫ DELINQUENT';
            $r['row_monitor_sublabel'] = $r['payment_mode'] === 'annual_3yr'
                ? '3 yrs annual payment unpaid'
                : '5 yrs no payment since burial';
            $r['monitoring_notify_msg'] = "⚫ Delinquent — Flag for Columbarium Transfer: {$r['deceased_name']} ({$r['record_code']}) — "
                . ($r['payment_mode'] === 'annual_3yr'
                    ? '3 years annual payment unpaid (Rule 2).'
                    : '5 years with zero confirmed payment since burial (Rule 1).')
                . ' Click the ⚫ Flag button to transfer to the Columbarium queue.';
            $monitoringAlerts[] = [
                'type'      => 'delinquent',
                'name'      => $r['deceased_name'],
                'code'      => $r['record_code'],
                'message'   => 'Threshold reached — flag for Columbarium Transfer.',
                'notify'    => $r['monitoring_notify_msg'],
                'record_id' => $r['id'],
            ];
            break;

        // ── OVERDUE ─────────────────────────────────────────────────
        case 'overdue':
            $r['display_status'] = 'Overdue (Yr 3 Unpaid)';
            $r['status_class']   = 'status-overdue';
            $r['row_class']      = 'row-overdue';
            $r['row_monitor_badge']    = 'overdue';
            $r['row_monitor_label']    = '🔴 OVERDUE';
            $r['row_monitor_sublabel'] = 'Year 3 unpaid';
            $r['monitoring_notify_msg'] = "🔴 Overdue (Year 3 Unpaid): {$r['deceased_name']} ({$r['record_code']}) — annual payment overdue for the 3rd year, due "
                . (!empty($r['threshold_date']) ? date('M j, Y', strtotime($r['threshold_date'])) : '—')
                . '. Final notice before Delinquent / Columbarium Transfer. No penalty applies.';
            $monitoringAlerts[] = [
                'type'      => 'overdue',
                'name'      => $r['deceased_name'],
                'code'      => $r['record_code'],
                'message'   => 'Year 3 unpaid — final notice before Delinquent.',
                'notify'    => $r['monitoring_notify_msg'],
                'record_id' => $r['id'],
            ];
            break;

        // ── WARNING ─────────────────────────────────────────────────
        case 'warning':
            $r['display_status'] = 'Warning (Yr 2 Unpaid)';
            $r['status_class']   = 'status-warning';
            $r['row_class']      = 'row-warning';
            $r['row_monitor_badge']    = 'warning';
            $r['row_monitor_label']    = '🟠 WARNING';
            $r['row_monitor_sublabel'] = 'Year 2 unpaid';
            $r['monitoring_notify_msg'] = "🟠 Warning (Year 2 Unpaid): {$r['deceased_name']} ({$r['record_code']}) — annual payment unpaid for 2 years, due "
                . (!empty($r['threshold_date']) ? date('M j, Y', strtotime($r['threshold_date'])) : '—')
                . '. Please settle soon to avoid Delinquent status. No penalty applies.';
            $monitoringAlerts[] = [
                'type'      => 'warning',
                'name'      => $r['deceased_name'],
                'code'      => $r['record_code'],
                'message'   => 'Year 2 unpaid — please settle soon.',
                'notify'    => $r['monitoring_notify_msg'],
                'record_id' => $r['id'],
            ];
            break;

        // ── NOTIFICATION ─────────────────────────────────────────────
        case 'notification':
            $r['display_status'] = 'Notification (Yr 1 Unpaid)';
            $r['status_class']   = 'status-notification';
            $r['row_class']      = 'row-notification';
            $r['row_monitor_badge']    = 'notification';
            $r['row_monitor_label']    = '🟡 NOTIFICATION';
            $r['row_monitor_sublabel'] = 'Year 1 unpaid';
            $r['monitoring_notify_msg'] = "🟡 Notification (Year 1 Unpaid): {$r['deceased_name']} ({$r['record_code']}) — annual payment now due, was due "
                . (!empty($r['threshold_date']) ? date('M j, Y', strtotime($r['threshold_date'])) : '—')
                . '. Friendly reminder — no penalty applies.';
            $monitoringAlerts[] = [
                'type'      => 'notification',
                'name'      => $r['deceased_name'],
                'code'      => $r['record_code'],
                'message'   => 'Year 1 unpaid — friendly reminder.',
                'notify'    => $r['monitoring_notify_msg'],
                'record_id' => $r['id'],
            ];
            break;

        // ── PAID ─────────────────────────────────────────────────────
        // Niche fully paid — no "New Burial" button, no further monitoring alerts.
        // NOTE: PAID records are auto-archived below (right after this loop),
        // so in practice this branch is transient — a record computes as
        // PAID here, then gets is_locked=1'd and stripped out of $records
        // before the table ever renders on this same page load.
        case 'paid':
            $r['display_status'] = 'Paid';
            $r['status_class']   = 'status-paid';
            $r['row_class']      = '';
            $r['row_monitor_badge']    = 'paid';
            $r['row_monitor_label']    = '🟢 PAID';
            $r['row_monitor_sublabel'] = 'Niche fully paid — no balance';
            $r['monitoring_notify_msg'] = '';
            break;

        // ── ACTIVE ───────────────────────────────────────────────────
        default:
            $r['display_status'] = $totalPaid > 0 ? 'Active' : 'Active — Unpaid';
            $r['status_class']   = 'status-active';
            $r['row_class']      = '';
            $r['row_monitor_badge']    = 'active';
            $r['row_monitor_label']    = '🟢 ACTIVE';
            $r['row_monitor_sublabel'] = $r['payment_mode'] === 'annual_3yr'
                ? ($r['days_to_threshold'] !== null ? $r['days_to_threshold'] . 'd to annual due date' : 'Up to date')
                : ($r['days_to_threshold'] !== null ? $r['days_to_threshold'] . 'd to 5-yr mark'       : 'Up to date');
            $r['monitoring_notify_msg'] = '';
    }
}
unset($r);

// ══════════════════════════════════════════════════════════════════════
// AUTO-ARCHIVE — PAID records (Rule 1, niche fully paid) are archived
// immediately on load, using the same is_locked/lock_reason/locked_at
// mechanism as archive_record.php's manual archive/lock action.
// Runs every page load. Admin-only page, so this stays admin-only —
// NOT mirrored on staff/payments_history.php on purpose (flagging /
// archiving records is intentionally kept an admin action there too).
//
// Consequence: to add a new burial (Rule 2 / annual_3yr) on a record
// that has already gone PAID, an admin must first Restore it from
// Archived Records (archive_record.php), then use Records Management
// to add the burial. If you want records.php to also stop showing
// PAID records the moment it loads, drop this identical block into
// records.php right after its own monitoring loop.
// ══════════════════════════════════════════════════════════════════════
$autoArchivedIds = [];
foreach ($records as $r) {
    if ($r['monitoring_status'] === 'paid') {
        $db->query("UPDATE cemetery_records SET
                        is_locked   = 1,
                        lock_reason = :reason,
                        locked_at   = NOW()
                    WHERE id = :id AND is_locked = 0");
        $db->bind(':reason', 'Auto-archived: Niche fully paid (Rule 1 — niche_5yr)');
        $db->bind(':id', $r['id']);
        if ($db->execute()) {
            $autoArchivedIds[] = $r['id'];
            logAudit(getCurrentUserId(), 'auto_archive_paid',
                "Record ID {$r['id']} ({$r['record_code']}) auto-archived on Payments History load — niche fully paid.");
        }
    }
}
if (!empty($autoArchivedIds)) {
    $records = array_values(array_filter($records, fn($r) => !in_array($r['id'], $autoArchivedIds, true)));
}
$autoArchiveNotice = !empty($autoArchivedIds)
    ? '📦 ' . count($autoArchivedIds) . ' record' . (count($autoArchivedIds) > 1 ? 's' : '') . ' auto-archived — niche fully paid. View in Archived Records.'
    : '';

// ── Apply status filter (on computed statuses) ─────────────────
if (!empty($filters['status'])) {
    $statusMap = [
        'Active'            => 'active',
        'Notification'      => 'notification',
        'Warning'           => 'warning',
        'Overdue'           => 'overdue',
        'Delinquent_Pending'=> 'delinquent',
        'Paid'              => 'paid',
    ];
    $filterVal = $statusMap[$filters['status']] ?? null;

    if ($filterVal === 'active') {
        $records = array_values(array_filter($records, fn($r) => in_array($r['monitoring_status'], ['active', 'paid'])));
    } elseif ($filterVal) {
        $records = array_values(array_filter($records, fn($r) => $r['monitoring_status'] === $filterVal));
    }
}

$total_records = count($records);

// ── Highlight record from payment ID ──────────────────────────
$highlightRecordId = 0;
if ($highlightPaymentId > 0) {
    $db->query("SELECT record_id FROM payments WHERE id = :id");
    $db->bind(':id', $highlightPaymentId);
    $res = $db->single();
    if ($res) $highlightRecordId = (int)$res['record_id'];
}

// ── Alert counts ──────────────────────────────────────────────
$alertCounts = [
    'notification'       => count(array_filter($records, fn($r) => $r['monitoring_status'] === 'notification')),
    'warning'            => count(array_filter($records, fn($r) => $r['monitoring_status'] === 'warning')),
    'overdue'            => count(array_filter($records, fn($r) => $r['monitoring_status'] === 'overdue')),
    'delinquent_pending' => count(array_filter($records, fn($r) => $r['monitoring_status'] === 'delinquent')),
    'active'             => count(array_filter($records, fn($r) => in_array($r['monitoring_status'], ['active', 'paid']))),
    'paid'               => count(array_filter($records, fn($r) => $r['monitoring_status'] === 'paid')),
];

// ── Quick-filter URLs ──────────────────────────────────────────
$qfBase = array_filter([
    'search'     => $filters['search'],
    'type'       => $filters['type'],
    'date_start' => $filters['date_start'],
    'date_end'   => $filters['date_end'],
    'letter'     => $activeLetter,
], fn($v) => $v !== '');

$qfAllUrl          = 'payments_history.php' . (!empty($qfBase) ? '?' . http_build_query($qfBase) : '');
$qfActiveUrl        = 'payments_history.php?' . http_build_query(array_merge($qfBase, ['status' => 'Active']));
$qfNotificationUrl  = 'payments_history.php?' . http_build_query(array_merge($qfBase, ['status' => 'Notification']));
$qfWarningUrl       = 'payments_history.php?' . http_build_query(array_merge($qfBase, ['status' => 'Warning']));
$qfOverdueUrl       = 'payments_history.php?' . http_build_query(array_merge($qfBase, ['status' => 'Overdue']));
$qfDelinqPendingUrl = 'payments_history.php?' . http_build_query(array_merge($qfBase, ['status' => 'Delinquent_Pending']));

$activeQF = $filters['status'];
?>
<?php include_once __DIR__ . '/../templates/header.php'; ?>

<link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;700&display=swap" rel="stylesheet">

<style>
/* ══════════════════════════════════════════════════════════════════════
   PAYMENTS HISTORY — LGU Niche 5-Yr (Rule 1) / Annual 3-Yr (Rule 2)
   DELINQUENT FLOW: computed → "Flag" button → POST → columbarium_transfer
   No Review step (that's records.php only). No Penalty, Ever.
   PAID: Niche locked+fully paid → auto-archived on load (see PHP above).
   ══════════════════════════════════════════════════════════════════════ */
:root {
    --ph-bg:      #f5f6fa;
    --ph-surface: #ffffff;
    --ph-border:  #e8eaf0;
    --ph-navy:    #0d1b2a;
    --ph-ink:     #1c2536;
    --ph-sub:     #64748b;
    --ph-radius:  12px;
    --ph-shadow:  0 2px 12px rgba(13,27,42,.08);
}

.ph-page { font-family:'Sora',sans-serif; background:var(--ph-bg); min-height:100vh; }

/* PAGE HEADER */
.ph-header {
    background:linear-gradient(135deg,#0d1b2a 0%,#1e3a5f 50%,#0d2d4a 100%);
    border-radius:16px; padding:1.5rem 2rem; margin-bottom:1.5rem;
    display:flex; align-items:center; justify-content:space-between;
    flex-wrap:wrap; gap:1rem; box-shadow:0 6px 28px rgba(13,27,42,.3);
    position:relative; overflow:hidden;
}
.ph-header::before { content:''; position:absolute; top:-40px; right:-40px; width:200px; height:200px; border-radius:50%; background:rgba(37,99,235,.12); pointer-events:none; }
.ph-header h2 { margin:0; font-size:1.35rem; font-weight:800; color:#fff; display:flex; align-items:center; gap:.6rem; letter-spacing:-.02em; }
.ph-header p  { margin:.3rem 0 0; color:rgba(255,255,255,.6); font-size:.8rem; }
.ph-header-actions { display:flex; gap:.6rem; flex-wrap:wrap; align-items:center; }

.ph-btn { display:inline-flex; align-items:center; gap:.4rem; padding:.48rem 1.1rem; border-radius:9px; font-size:.78rem; font-weight:700; text-decoration:none; border:none; cursor:pointer; transition:all .2s; white-space:nowrap; font-family:'Sora',sans-serif; }
.ph-btn:hover { transform:translateY(-1px); text-decoration:none; }
.ph-btn-primary { background:#2563eb; color:#fff; box-shadow:0 2px 10px rgba(37,99,235,.35); }
.ph-btn-primary:hover { background:#1d4ed8; color:#fff; }
.ph-btn-warning { background:#d97706; color:#fff; box-shadow:0 2px 10px rgba(217,119,6,.35); }
.ph-btn-warning:hover { background:#b45309; color:#fff; }
.ph-btn-ghost { background:rgba(255,255,255,.12); color:#fff; border:1px solid rgba(255,255,255,.2); }
.ph-btn-ghost:hover { background:rgba(255,255,255,.2); color:#fff; }
.ph-btn-red { background:rgba(0,0,0,.35); color:#fca5a5; border:1px solid rgba(0,0,0,.5); }
.ph-btn-red:hover { background:rgba(0,0,0,.55); color:#fff; }

/* ══════════════════════════════
   QUICK-FILTER STATUS BAR
══════════════════════════════ */
.qf-bar {
    display:flex; gap:.55rem; flex-wrap:wrap; align-items:stretch;
    background:var(--ph-surface); border:1px solid var(--ph-border);
    border-radius:14px; padding:.75rem 1.1rem; margin-bottom:1.1rem;
    box-shadow:var(--ph-shadow);
}
.qf-bar-label { font-size:.68rem; font-weight:800; text-transform:uppercase; letter-spacing:.08em; color:var(--ph-sub); display:flex; align-items:center; gap:.35rem; white-space:nowrap; padding-right:.4rem; border-right:2px solid #e8eaf0; margin-right:.1rem; flex-shrink:0; align-self:center; }
.qf-btn { display:inline-flex; flex-direction:column; align-items:center; justify-content:center; gap:1px; padding:.55rem 1.05rem; border-radius:10px; font-size:.74rem; font-weight:700; text-decoration:none; border:2px solid transparent; cursor:pointer; transition:all .18s; white-space:nowrap; font-family:'Sora',sans-serif; min-width:88px; position:relative; line-height:1.2; }
.qf-btn:hover { transform:translateY(-2px); text-decoration:none; }
.qf-btn .qc { font-size:1.15rem; font-weight:900; line-height:1; font-family:'JetBrains Mono',monospace; }
.qf-btn .ql { font-size:.62rem; font-weight:700; text-transform:uppercase; letter-spacing:.06em; opacity:.85; }

.qf-all    { background:#f1f5f9; color:#334155; border-color:#e2e8f0; }
.qf-all:hover,.qf-all.qf-on { background:#0f172a; color:#fff; border-color:#0f172a; }
.qf-active { background:#f0fdf4; color:#065f46; border-color:#bbf7d0; }
.qf-active:hover,.qf-active.qf-on { background:#059669; color:#fff; border-color:#047857; box-shadow:0 3px 12px rgba(5,150,105,.3); }
.qf-notif  { background:#fefce8; color:#713f12; border-color:#fde68a; }
.qf-notif:hover,.qf-notif.qf-on { background:#ca8a04; color:#fff; border-color:#a16207; }
.qf-warn   { background:#fff7ed; color:#7c2d12; border-color:#fdba74; }
.qf-warn:hover,.qf-warn.qf-on { background:#ea580c; color:#fff; border-color:#c2410c; box-shadow:0 3px 12px rgba(234,88,12,.3); }
.qf-overdue { background:#fef2f2; color:#7f1d1d; border-color:#fca5a5; }
.qf-overdue:hover,.qf-overdue.qf-on { background:#dc2626; color:#fff; border-color:#b91c1c; box-shadow:0 3px 12px rgba(220,38,38,.35); }
.qf-delinq-pending { background:#f5f3ff; color:#5b21b6; border-color:#ddd6fe; }
.qf-delinq-pending:hover,.qf-delinq-pending.qf-on { background:#7c3aed; color:#fff; border-color:#6d28d9; box-shadow:0 3px 12px rgba(124,58,237,.3); }
.qf-delinq { background:#0a0a0a; color:#fca5a5; border-color:#3f3f3f; }
.qf-delinq:hover,.qf-delinq.qf-on { background:#000; color:#fff; border-color:#000; }

.qf-pulse        { display:inline-block; width:7px; height:7px; border-radius:50%; background:#dc2626; position:absolute; top:6px; right:7px; animation:blink 1s infinite; }
.qf-pulse-purple { display:inline-block; width:7px; height:7px; border-radius:50%; background:#7c3aed; position:absolute; top:6px; right:7px; animation:blink 1s infinite; }
@keyframes blink { 0%,100%{opacity:1} 50%{opacity:.2} }

/* A-Z FILTER */
.az-filter-wrap { background:var(--ph-surface); border-radius:var(--ph-radius); border:1px solid var(--ph-border); box-shadow:var(--ph-shadow); padding:.75rem 1.2rem; margin-bottom:1.1rem; display:flex; align-items:center; gap:.6rem; flex-wrap:wrap; }
.az-filter-label { font-size:.7rem; font-weight:700; text-transform:uppercase; letter-spacing:.07em; color:var(--ph-sub); white-space:nowrap; flex-shrink:0; }
.az-filter-letters { display:flex; flex-wrap:wrap; gap:.28rem; flex:1; }
.az-letter { display:inline-flex; align-items:center; justify-content:center; width:30px; height:30px; border-radius:7px; font-size:.74rem; font-weight:700; text-decoration:none; border:1.5px solid #e2e8f0; color:#475569; background:#f8fafc; transition:all .18s; font-family:'Sora',sans-serif; flex-shrink:0; }
.az-letter:hover { background:#2563eb; color:#fff; border-color:#2563eb; transform:translateY(-1px); text-decoration:none; }
.az-letter.active { background:#2563eb; color:#fff; border-color:#1d4ed8; box-shadow:0 3px 10px rgba(37,99,235,.35); }
.az-letter.az-all { width:auto; padding:0 .8rem; background:#f1f5f9; color:#334155; border-color:#cbd5e1; font-size:.7rem; }
.az-letter.az-all:hover,.az-letter.az-all.active { background:#0f172a; color:#fff; border-color:#0f172a; }
.az-active-badge { display:inline-flex; align-items:center; gap:.35rem; background:#eff6ff; border:1.5px solid #bfdbfe; border-radius:20px; padding:.22rem .75rem; font-size:.72rem; font-weight:700; color:#1d4ed8; white-space:nowrap; margin-left:auto; flex-shrink:0; }

/* DELINQUENT NOTICE */
.delinq-notice { display:flex; align-items:center; gap:10px; background:#0a0a0a; border:1px solid #3f3f3f; border-radius:12px; padding:10px 16px; margin-bottom:16px; font-size:.8rem; color:#fca5a5; }
.delinq-notice a { color:#fff; font-weight:700; text-decoration:none; }

/* NOTIFICATION PANEL */
.notif-panel { background:var(--ph-surface); border-radius:var(--ph-radius); border:1px solid var(--ph-border); box-shadow:var(--ph-shadow); margin-bottom:1.25rem; overflow:hidden; display:none; }
.notif-panel.show { display:block; animation:slideDown .25s ease; }
@keyframes slideDown { from{opacity:0;transform:translateY(-8px)} to{opacity:1;transform:translateY(0)} }
.notif-panel-header { background:#fef2f2; border-bottom:1px solid #fecaca; padding:.75rem 1.25rem; display:flex; align-items:center; justify-content:space-between; font-size:.82rem; font-weight:700; color:#991b1b; }
.notif-item { display:flex; align-items:flex-start; gap:.9rem; padding:.85rem 1.25rem; border-bottom:1px solid #f8fafc; font-size:.8rem; transition:background .15s; }
.notif-item:last-child { border-bottom:none; }
.notif-item:hover { background:#fafbff; }
.notif-lgu-msg { background:#f8fafc; border-left:3px solid #e2e8f0; border-radius:0 6px 6px 0; padding:.4rem .75rem; font-size:.72rem; color:#475569; margin-top:.4rem; font-style:italic; line-height:1.55; }
.notif-lgu-msg.msg-delinquent  { border-color:#7c3aed; background:#f5f3ff; color:#5b21b6; }
.notif-lgu-msg.msg-overdue     { border-color:#dc2626; background:#fee2e2; color:#7f1d1d; }
.notif-lgu-msg.msg-warning     { border-color:#f97316; background:#fff7ed; color:#7c2d12; }
.notif-lgu-msg.msg-notification{ border-color:#eab308; background:#fefce8; color:#713f12; }
.notif-dot { width:8px; height:8px; border-radius:50%; flex-shrink:0; margin-top:5px; }
.nd-delinquent { background:#7c3aed; animation:blink 1s infinite; }
.nd-overdue    { background:#dc2626; animation:blink 1s infinite; }
.nd-warning    { background:#f97316; }
.nd-notification { background:#eab308; }

/* FILTER BAR */
.ph-filter-bar { background:var(--ph-surface); border-radius:var(--ph-radius); border:1px solid var(--ph-border); box-shadow:var(--ph-shadow); padding:1.1rem 1.4rem; margin-bottom:1.25rem; }
.ph-filter-bar .form-label { font-size:.7rem; font-weight:700; text-transform:uppercase; letter-spacing:.05em; color:var(--ph-sub); margin-bottom:.3rem; display:block; }
.ph-filter-bar .form-control,
.ph-filter-bar .form-select { font-size:.82rem; color:#1c2536 !important; background:#f8fafc !important; border:1.5px solid #e2e8f0; border-radius:8px; padding:.42rem .75rem; font-family:'Sora',sans-serif; transition:border-color .2s,box-shadow .2s; }
.ph-filter-bar .form-control:focus,.ph-filter-bar .form-select:focus { border-color:#2563eb; box-shadow:0 0 0 3px rgba(37,99,235,.1); outline:none; }
.ph-filter-bar .form-select option { color:#1c2536 !important; background:#fff !important; }
.ph-filter-bar input::placeholder { color:#94a3b8 !important; }

/* LEGEND */
.ph-legend { background:var(--ph-surface); border-radius:var(--ph-radius); border:1px solid var(--ph-border); padding:.6rem 1.1rem; margin-bottom:1.1rem; display:flex; gap:.75rem; flex-wrap:wrap; align-items:center; font-size:.75rem; color:var(--ph-ink); }
.ph-legend strong { color:var(--ph-ink); font-weight:700; }

/* TABLE CARD */
.ph-table-card { background:var(--ph-surface); border-radius:16px; border:1px solid var(--ph-border); box-shadow:var(--ph-shadow); overflow:hidden; }
.ph-table-scroll { overflow-x:auto; -webkit-overflow-scrolling:touch; scrollbar-width:thin; scrollbar-color:#e2e8f0 transparent; }
.ph-table-scroll::-webkit-scrollbar { height:5px; }
.ph-table-scroll::-webkit-scrollbar-thumb { background:#e2e8f0; border-radius:3px; }
.ph-table { width:100%; border-collapse:collapse; font-size:.76rem; font-family:'Sora',sans-serif; min-width:1080px; }
.ph-table th { padding:.65rem .9rem; font-size:.65rem; font-weight:700; text-transform:uppercase; letter-spacing:.07em; color:#64748b; background:#f8fafc; border-bottom:2px solid #e8eaf0; white-space:nowrap; }
.ph-table td { padding:.6rem .9rem; vertical-align:middle; border-bottom:1px solid #f1f5f9; color:var(--ph-ink); }
.ph-table tbody tr:hover td { background:rgba(37,99,235,.03); }
.ph-table tbody tr:last-child td { border-bottom:none; }

/* Sticky actions col */
.ph-table th:last-child,.ph-table td:last-child { position:sticky; right:0; z-index:2; background:#fff; box-shadow:-4px 0 12px rgba(0,0,0,.06); min-width:160px; white-space:nowrap; }
.ph-table th:last-child { background:#f8fafc; z-index:3; }

/* STATUS BADGES */
.ph-badge { display:inline-flex; align-items:center; gap:4px; font-size:.64rem; font-weight:700; padding:.28rem .7rem; border-radius:20px; white-space:nowrap; letter-spacing:.03em; }
.status-paid         { background:#dbeafe; color:#1e40af; }
.status-active       { background:#dcfce7; color:#166534; }
.status-notification { background:#fef9c3; color:#713f12; border:1px solid #fde68a; }
.status-warning      { background:#fff3e6; color:#7c2d12; border:1px solid #fdba74; }
.status-overdue      { background:#fee2e2; color:#991b1b; border:1px solid #fca5a5; animation:pulse-badge 1.2s infinite; }
.status-delinquent   { background:#f5f3ff; color:#5b21b6; border:1px solid #ddd6fe; animation:pulse-badge .9s infinite; }
@keyframes pulse-badge { 0%,100%{opacity:1} 50%{opacity:.7} }

/* ROW MONITORING BADGES */
.row-monitor-badge { display:inline-flex; align-items:center; gap:3px; font-size:.62rem; font-weight:800; padding:.22rem .6rem; border-radius:20px; white-space:nowrap; letter-spacing:.04em; }
.rmb-delinquent  { background:#f5f3ff; color:#5b21b6; border:1px solid #ddd6fe; animation:blink-hard 1s infinite; }
.rmb-overdue     { background:#fee2e2; color:#991b1b; border:1px solid #fca5a5; }
.rmb-warning     { background:#fff3e6; color:#7c2d12; border:1px solid #fdba74; }
.rmb-notification{ background:#fef9c3; color:#713f12; border:1px solid #fde68a; }
.rmb-paid        { background:#dbeafe; color:#1e40af; border:1px solid #bfdbfe; }
.rmb-active      { background:#f0fdf4; color:#065f46; border:1px solid #bbf7d0; }
@keyframes blink-hard { 0%,100%{opacity:1;transform:scale(1)} 50%{opacity:.7;transform:scale(.97)} }

/* Tooltip */
.row-monitor-wrap { position:relative; display:inline-block; }
.row-monitor-tooltip { display:none; position:absolute; bottom:115%; left:50%; transform:translateX(-50%); background:#0d1b2a; color:#e2e8f0; padding:.65rem .9rem; border-radius:10px; font-size:.7rem; line-height:1.6; width:300px; z-index:1000; box-shadow:0 8px 24px rgba(0,0,0,.3); white-space:normal; pointer-events:none; font-family:'Sora',sans-serif; }
.row-monitor-tooltip::after { content:''; position:absolute; top:100%; left:50%; transform:translateX(-50%); border:6px solid transparent; border-top-color:#0d1b2a; }
.row-monitor-wrap:hover .row-monitor-tooltip { display:block; animation:fadeTooltip .15s ease; }
@keyframes fadeTooltip { from{opacity:0;transform:translateX(-50%) translateY(4px)} to{opacity:1;transform:translateX(-50%) translateY(0)} }

/* BALANCE PILLS */
.bal-pill { font-family:'JetBrains Mono',monospace; font-size:.72rem; font-weight:600; padding:.2rem .55rem; border-radius:5px; display:inline-block; white-space:nowrap; }
.bal-niche { background:#dbeafe; color:#1e40af; }
.bal-maint { background:#fef9c3; color:#854d0e; }
.bal-zero  { opacity:.45; }
.lock-chip { display:inline-flex; align-items:center; gap:3px; font-size:.62rem; font-weight:700; padding:2px 8px; border-radius:10px; background:#dcfce7; color:#166534; border:1px solid #86efac; white-space:nowrap; }
.paid-chip    { font-size:.65rem; background:#dcfce7; color:#166534; border-radius:8px; padding:2px 7px; font-weight:700; white-space:nowrap; }
.overdue-chip { font-size:.65rem; background:#fef3c7; color:#78350f; border-radius:8px; padding:2px 7px; font-weight:700; white-space:nowrap; }

/* MODE PILLS */
.mode-pill { font-size:.6rem; font-weight:700; padding:2px 7px; border-radius:20px; display:inline-block; white-space:nowrap; }
.mode-niche  { background:#e0e7ff; color:#3730a3; }
.mode-annual { background:#fce7f3; color:#86198f; }

/* ROW HIGHLIGHTS */
.row-delinquent td { background:#faf5ff !important; border-bottom:1px solid #ddd6fe !important; }
.row-delinquent td:last-child { background:#faf5ff !important; }
.row-delinquent:hover td { background:#f3e8ff !important; }
.row-overdue td { background:#fff8f8 !important; }
.row-overdue td:last-child { background:#fff8f8 !important; }
.row-warning td { background:#fff7ed !important; }
.row-warning td:last-child { background:#fff7ed !important; }
.row-notification td { background:#fefce8 !important; }
.row-notification td:last-child { background:#fefce8 !important; }
.row-highlight { background:#fefce8 !important; animation:hlrow 4s ease-out; }
@keyframes hlrow { 0%{background:#fef08a} 100%{background:#fefce8} }

/* Action buttons */
.ap-act { display:flex; gap:4px; flex-wrap:wrap; align-items:center; }
.aab { width:28px; height:28px; border-radius:7px; display:flex; align-items:center; justify-content:center; font-size:.76rem; text-decoration:none; border:none; cursor:pointer; transition:all .15s; }
.aab:hover { transform:scale(1.1); box-shadow:0 3px 10px rgba(0,0,0,.15); }
.aab-print { background:#d1fae5; color:#065f46; }
.aab-add   { background:#dcfce7; color:#166534; }
.aab-info  { background:#fef3c7; color:#92400e; }
.aab-txn   { background:#f5f3ff; color:#6d28d9; }

/* Flag button — direct, no review step */
.aab-flag { background:#7c3aed; color:#fff; border:none; border-radius:8px; width:auto; padding:0 10px; font-size:.7rem; font-weight:700; cursor:pointer; display:inline-flex; align-items:center; gap:4px; height:28px; white-space:nowrap; }
.aab-flag:hover { background:#6d28d9; transform:scale(1.04); box-shadow:0 3px 12px rgba(124,58,237,.4); }

.aab-remind-notif { background:#fef9c3; color:#713f12; border:1px solid #fde68a; width:auto; padding:0 8px; font-size:.68rem; font-weight:700; cursor:pointer; }
.aab-remind-warn  { background:#fff3e6; color:#7c2d12; border:1px solid #fdba74; width:auto; padding:0 8px; font-size:.68rem; font-weight:700; cursor:pointer; }
.aab-remind-over  { background:#fee2e2; color:#991b1b; border:1px solid #fca5a5; width:auto; padding:0 8px; font-size:.68rem; font-weight:700; cursor:pointer; }

/* Code chips */
.rec-code { font-family:'JetBrains Mono',monospace; font-size:.76rem; font-weight:700; color:#2563eb; background:#eff6ff; padding:2px 8px; border-radius:5px; display:inline-block; }
.row-delinquent .rec-code { color:#7c3aed !important; background:#f5f3ff !important; }
.or-code  { font-family:'JetBrains Mono',monospace; font-size:.7rem; color:#7c3aed; background:#f5f3ff; padding:2px 7px; border-radius:5px; display:inline-block; }

/* Table footer */
.ph-table-footer { padding:.75rem 1.25rem; background:#f8fafc; border-top:1px solid var(--ph-border); display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:.75rem; font-size:.78rem; color:var(--ph-sub); }

/* Pending dot */
.pend-dot { display:inline-block; width:6px; height:6px; background:#f59e0b; border-radius:50%; animation:blink 1.2s infinite; margin-right:2px; }

/* Particulars tags */
.part-tag { display:inline-flex; align-items:center; gap:3px; font-size:.62rem; font-weight:700; padding:.22rem .6rem; border-radius:20px; white-space:nowrap; letter-spacing:.03em; margin:1px; }
.part-new    { background:#eff6ff; color:#1e40af; border:1.5px solid #bfdbfe; }
.part-maint  { background:#fefce8; color:#854d0e; border:1.5px solid #fde68a; }
.part-exhume { background:#fdf2f8; color:#86198f; border:1.5px solid #f0abfc; }
.part-none   { color:#94a3b8; font-size:.72rem; }
.part-amount { font-family:'JetBrains Mono',monospace; font-size:.6rem; opacity:.75; display:block; margin-top:1px; }

/* Toast */
.ph-toast { position:fixed; bottom:24px; right:24px; z-index:9999; background:#fff; border-radius:12px; box-shadow:0 8px 28px rgba(0,0,0,.16); padding:.9rem 1.25rem; display:flex; align-items:center; gap:.75rem; font-size:.82rem; font-weight:600; color:#1c2536; border:1px solid #e8eaf0; transform:translateY(80px); opacity:0; transition:transform .3s cubic-bezier(.34,1.56,.64,1),opacity .22s ease; pointer-events:none; min-width:260px; max-width:420px; font-family:'Sora',sans-serif; }
.ph-toast.show { transform:translateY(0); opacity:1; pointer-events:auto; }
.ph-toast.toast-delinquent   { border-left:4px solid #7c3aed; }
.ph-toast.toast-overdue      { border-left:4px solid #dc2626; }
.ph-toast.toast-warning      { border-left:4px solid #f97316; }
.ph-toast.toast-notification { border-left:4px solid #eab308; }
.ph-toast.toast-active       { border-left:4px solid #059669; }

/* Modals */
.modal-content { border-radius:16px !important; border:none !important; }

@media (max-width:767px) {
    .ph-header { padding:1rem 1.2rem; }
    .qf-btn { min-width:72px; padding:.45rem .7rem; }
    .qf-btn .qc { font-size:.95rem; }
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
<?php if ($autoArchiveNotice): ?>
<div class="alert alert-info alert-dismissible fade show shadow-sm mb-3" style="border-radius:10px;border:none;background:#eff6ff;color:#1d4ed8;">
    <i class="bi bi-archive-fill me-2"></i><?= htmlspecialchars($autoArchiveNotice) ?>
    <a href="archive_record.php" style="color:#1d4ed8;font-weight:700;text-decoration:underline;margin-left:6px;">Open Archived Records →</a>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<!-- PAGE HEADER -->
<div class="ph-header">
    <div>
        <h2>
            <i class="bi bi-clock-history"></i>
            Payments History
            <span style="background:rgba(255,255,255,.15);padding:.15rem .6rem;border-radius:8px;font-size:.85rem;font-weight:600;">
                <?= $total_records ?> record<?= $total_records !== 1 ? 's' : '' ?>
            </span>
            <?php if (!empty($activeLetter)): ?>
            <span style="background:rgba(37,99,235,.35);padding:.15rem .6rem;border-radius:8px;font-size:.82rem;font-weight:700;">
                Letter <?= htmlspecialchars($activeLetter) ?>
            </span>
            <?php endif; ?>
        </h2>
        <p>LGU Monitoring — Niche 5-Yr (Rule 1) · Annual 3-Yr (Rule 2) · Notification → Warning → Overdue → Delinquent · No Penalty</p>
    </div>
    <div class="ph-header-actions">
        <?php $totalAlerts = $alertCounts['notification'] + $alertCounts['warning'] + $alertCounts['overdue'] + $alertCounts['delinquent_pending']; ?>
        <?php if ($totalAlerts > 0): ?>
        <button class="ph-btn ph-btn-ghost" onclick="toggleNotifPanel()">
            <i class="bi bi-bell-fill"></i>
            <?= $totalAlerts ?> Alert<?= $totalAlerts > 1 ? 's' : '' ?>
        </button>
        <?php endif; ?>
        <?php if ($delinquentCount > 0): ?>
        <a href="columbarium_transfer.php" class="ph-btn ph-btn-red">
            <i class="bi bi-exclamation-octagon-fill"></i> <?= $delinquentCount ?> For Columbarium Transfer
        </a>
        <?php endif; ?>
        <a href="records.php" class="ph-btn ph-btn-ghost">
            <i class="bi bi-table"></i> Records Management
        </a>
        <a href="archive_record.php" class="ph-btn ph-btn-ghost">
            <i class="bi bi-archive-fill"></i> Archived Records
        </a>
        <a href="all_payments.php" class="ph-btn ph-btn-ghost">
            <i class="bi bi-list-ul"></i> All Transactions
        </a>
        <a href="verify_payments.php" class="ph-btn ph-btn-warning">
            <i class="bi bi-shield-check"></i> Verify Staff Payments
        </a>
    </div>
</div>

<!-- DELINQUENT NOTICE -->
<?php if ($delinquentCount > 0): ?>
<div class="delinq-notice">
    <i class="bi bi-exclamation-octagon-fill" style="flex-shrink:0;"></i>
    <span>
        <strong><?= number_format($delinquentCount) ?> record<?= $delinquentCount !== 1 ? 's' : '' ?> flagged Delinquent</strong> hidden from this view.
        <a href="columbarium_transfer.php">Manage Columbarium Transfer queue →</a>
    </span>
</div>
<?php endif; ?>

<!-- QUICK-FILTER STATUS BAR -->
<div class="qf-bar">
    <span class="qf-bar-label"><i class="bi bi-lightning-fill"></i> Quick Filter</span>

    <a href="<?= htmlspecialchars($qfAllUrl) ?>" class="qf-btn qf-all <?= $activeQF === '' ? 'qf-on' : '' ?>">
        <span class="qc"><?= $total_records ?></span>
        <span class="ql">All Records</span>
    </a>

    <a href="<?= htmlspecialchars($qfActiveUrl) ?>" class="qf-btn qf-active <?= $activeQF === 'Active' ? 'qf-on' : '' ?>">
        <span class="qc"><?= $alertCounts['active'] ?></span>
        <span class="ql">🟢 Active</span>
    </a>

    <a href="<?= htmlspecialchars($qfNotificationUrl) ?>" class="qf-btn qf-notif <?= $activeQF === 'Notification' ? 'qf-on' : '' ?>">
        <span class="qc"><?= $alertCounts['notification'] ?></span>
        <span class="ql">🟡 Notification</span>
    </a>

    <a href="<?= htmlspecialchars($qfWarningUrl) ?>" class="qf-btn qf-warn <?= $activeQF === 'Warning' ? 'qf-on' : '' ?>" style="position:relative;">
        <?php if ($alertCounts['warning'] > 0): ?><span class="qf-pulse"></span><?php endif; ?>
        <span class="qc"><?= $alertCounts['warning'] ?></span>
        <span class="ql">🟠 Warning</span>
    </a>

    <a href="<?= htmlspecialchars($qfOverdueUrl) ?>" class="qf-btn qf-overdue <?= $activeQF === 'Overdue' ? 'qf-on' : '' ?>" style="position:relative;">
        <?php if ($alertCounts['overdue'] > 0): ?><span class="qf-pulse"></span><?php endif; ?>
        <span class="qc"><?= $alertCounts['overdue'] ?></span>
        <span class="ql">🔴 Overdue</span>
    </a>

    <?php if ($alertCounts['delinquent_pending'] > 0): ?>
    <a href="<?= htmlspecialchars($qfDelinqPendingUrl) ?>" class="qf-btn qf-delinq-pending <?= $activeQF === 'Delinquent_Pending' ? 'qf-on' : '' ?>" style="position:relative;">
        <span class="qf-pulse-purple"></span>
        <span class="qc"><?= $alertCounts['delinquent_pending'] ?></span>
        <span class="ql">🟣 Flag Ready</span>
    </a>
    <?php endif; ?>

    <?php if ($delinquentCount > 0): ?>
    <a href="columbarium_transfer.php" class="qf-btn qf-delinq" style="position:relative;">
        <span class="qf-pulse"></span>
        <span class="qc"><?= $delinquentCount ?></span>
        <span class="ql">⚫ Delinquent</span>
    </a>
    <?php endif; ?>
</div>

<!-- A-Z FILTER -->
<div class="az-filter-wrap">
    <span class="az-filter-label"><i class="bi bi-sort-alpha-down me-1"></i>Filter by Payer Name</span>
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
        <a href="<?= htmlspecialchars($allUrl) ?>" class="az-letter az-all <?= empty($activeLetter)?'active':'' ?>">All</a>
        <?php for ($c = ord('A'); $c <= ord('Z'); $c++):
            $letter = chr($c);
            $params = array_merge($baseParams, ['letter' => $letter]);
            $url    = 'payments_history.php?' . http_build_query($params);
        ?>
        <a href="<?= htmlspecialchars($url) ?>" class="az-letter <?= $activeLetter===$letter?'active':'' ?>"><?= $letter ?></a>
        <?php endfor; ?>
    </div>
    <?php if (!empty($activeLetter)): ?>
    <span class="az-active-badge">
        <i class="bi bi-funnel-fill"></i>
        "<?= htmlspecialchars($activeLetter) ?>…" · <?= $total_records ?> result<?= $total_records!==1?'s':'' ?>
    </span>
    <?php endif; ?>
</div>

<!-- NOTIFICATION PANEL -->
<?php if (!empty($monitoringAlerts)): ?>
<div class="notif-panel" id="notifPanel">
    <div class="notif-panel-header">
        <span><i class="bi bi-bell-fill me-2"></i><?= count($monitoringAlerts) ?> Active Alert<?= count($monitoringAlerts)>1?'s':'' ?> — LGU Monitoring</span>
        <button class="btn btn-sm" style="font-size:.72rem;padding:.2rem .6rem;border-radius:6px;background:#fecaca;border:none;color:#991b1b;font-weight:700;" onclick="toggleNotifPanel()">Dismiss</button>
    </div>
    <?php foreach (array_slice($monitoringAlerts, 0, 8) as $alert): ?>
    <div class="notif-item">
        <div class="notif-dot nd-<?= $alert['type'] ?>"></div>
        <div style="flex:1;">
            <div>
                <?php if ($alert['type'] === 'delinquent'): ?>
                <span style="font-weight:700;color:#5b21b6;">🟣 READY TO FLAG:</span>
                <?php elseif ($alert['type'] === 'overdue'): ?>
                <span style="font-weight:700;color:#dc2626;">🔴 OVERDUE (Yr 3):</span>
                <?php elseif ($alert['type'] === 'warning'): ?>
                <span style="font-weight:700;color:#ea580c;">🟠 WARNING (Yr 2):</span>
                <?php else: ?>
                <span style="font-weight:700;color:#ca8a04;">🟡 NOTIFICATION (Yr 1):</span>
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
        <a href="payments_history.php?status=Delinquent_Pending" style="font-size:.7rem;color:#7c3aed;white-space:nowrap;font-weight:700;margin-left:.5rem;<?= $alert['type'] !== 'delinquent' ? 'display:none;' : '' ?>">Flag →</a>
    </div>
    <?php endforeach; ?>
    <?php if (count($monitoringAlerts) > 8): ?>
    <div style="padding:.6rem 1.25rem;font-size:.75rem;color:#64748b;background:#f8fafc;text-align:center;">
        + <?= count($monitoringAlerts) - 8 ?> more alerts. Use the filter buttons above to see all.
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<!-- LEGEND -->
<div class="ph-legend">
    <strong>Legend:</strong>
    <span class="bal-pill bal-niche">🏛 <?= htmlspecialchars($TYPE_LABELS_SHORT['New Niche']) ?> Bal</span>
    <span class="bal-pill bal-maint">🔧 <?= htmlspecialchars($TYPE_LABELS_SHORT['Maintenance Fee']) ?> Bal</span>
    <span class="lock-chip"><i class="bi bi-lock-fill"></i> Locked = Fully Paid</span>
    <span style="font-size:.7rem;color:#64748b;"><span class="pend-dot"></span>Staff pending</span>
    <span class="row-monitor-badge rmb-notification">🟡 NOTIFICATION (Yr 1)</span>
    <span class="row-monitor-badge rmb-warning">🟠 WARNING (Yr 2)</span>
    <span class="row-monitor-badge rmb-overdue">🔴 OVERDUE (Yr 3)</span>
    <span class="row-monitor-badge rmb-delinquent">🟣 DELINQUENT — Flag Ready</span>
    <span class="row-monitor-badge rmb-paid">🟢 PAID (auto-archived)</span>
    <span class="row-monitor-badge rmb-active">🟢 ACTIVE</span>
    <span style="font-size:.68rem;color:#94a3b8;font-style:italic;">No penalty · LGU policy</span>
    <span style="font-size:.68rem;color:#94a3b8;">← Hover badge for LGU notice</span>
</div>

<!-- ═══════════════════════════════════════════════════════════════════
     FLAG DELINQUENT MODAL
════════════════════════════════════════════════════════════════════ -->
<div class="modal fade" id="flagDelinquentModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header" style="background:linear-gradient(135deg,#4c1d95,#7c3aed);border:none;border-radius:16px 16px 0 0;padding:18px 22px;">
                <h6 class="modal-title" style="color:#fff;font-weight:700;margin:0;display:flex;align-items:center;gap:8px;">
                    <i class="bi bi-exclamation-octagon-fill"></i> Flag for Columbarium Transfer
                </h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <input type="hidden" name="action"    value="flag_columbarium">
                <input type="hidden" name="record_id" id="flagRecordId">
                <div class="modal-body" style="padding:20px 22px;">
                    <div id="flagRecordInfo" style="margin-bottom:14px;padding:12px 14px;background:#f8fafc;border-radius:10px;border:1px solid #e2e8f0;font-size:.82rem;"></div>
                    <div style="background:#f5f3ff;border:1px solid #ddd6fe;border-radius:10px;padding:11px 14px;font-size:.8rem;color:#5b21b6;margin-bottom:14px;display:flex;gap:10px;align-items:flex-start;">
                        <i class="bi bi-info-circle-fill" style="flex-shrink:0;margin-top:1px;"></i>
                        <div>
                            <strong>LGU Policy:</strong> This record has reached the delinquency threshold.
                            Flagging will move it to the <strong>Columbarium Transfer queue</strong> and hide it from
                            active records. <em>No penalties or interest apply.</em>
                        </div>
                    </div>
                    <div id="flagFinancialSummary" style="margin-bottom:14px;padding:10px 14px;background:#faf5ff;border:1px solid #ddd6fe;border-radius:10px;font-size:.8rem;color:#5b21b6;display:none;"></div>
                    <div class="mb-3">
                        <label style="font-size:.78rem;font-weight:700;color:#374151;display:block;margin-bottom:5px;">
                            Reason <span style="color:#dc2626;">*</span>
                        </label>
                        <select class="form-select" name="delinquent_reason" id="flagReasonSelect" required
                                style="font-size:.82rem;border-radius:8px;border:1.5px solid #e2e8f0;padding:.42rem .75rem;">
                            <option value="">— Select reason —</option>
                            <option value="5 years no payment (Rule 1 — niche_5yr)">5 years no payment (Rule 1 — Niche 5-Yr)</option>
                            <option value="3 years annual payment unpaid (Rule 2 — annual_3yr)">3 years annual payment unpaid (Rule 2 — Annual 3-Yr)</option>
                        </select>
                    </div>
                    <div>
                        <label style="font-size:.78rem;font-weight:700;color:#374151;display:block;margin-bottom:5px;">Notes (optional)</label>
                        <textarea class="form-control" name="delinquent_notes" rows="2"
                                  style="font-size:.82rem;border-radius:8px;border:1.5px solid #e2e8f0;"
                                  placeholder="Additional context…"></textarea>
                    </div>
                    <div style="background:#0a0a0a;border:1px solid #3f3f3f;border-radius:10px;padding:11px 14px;font-size:.79rem;color:#fca5a5;margin-top:14px;">
                        <i class="bi bi-exclamation-octagon-fill me-2"></i>
                        <strong>Confirm:</strong> Flagging removes this record from the active list and queues it for Columbarium Transfer. Only Admin can restore it.
                    </div>
                </div>
                <div class="modal-footer" style="padding:14px 22px;gap:8px;">
                    <button type="submit" class="btn" style="background:#7c3aed;color:#fff;border-radius:9px;font-weight:700;font-size:.82rem;padding:.45rem 1.3rem;">
                        <i class="bi bi-exclamation-octagon-fill me-1"></i> Flag Delinquent
                    </button>
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal" style="border-radius:9px;font-size:.82rem;">Cancel</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- DETAIL MODAL -->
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
                <a href="#" id="phDetailPrint" target="_blank" class="btn btn-success btn-sm" style="border-radius:8px;font-weight:700;font-size:.8rem;">
                    <i class="bi bi-printer me-1"></i>Print Summary
                </a>
                <button class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal" style="border-radius:8px;font-size:.8rem;">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
// ── Payment Type display labels — kept identical to add_payment.php ──
const PH_TYPE_LABELS = {
    'New Niche':       '5-Year Burial Payment',
    'Maintenance Fee': '3-Year Annual Payment',
    'Exhume':          'Exhume Payment',
};

// ── Flag Delinquent Modal ────────────────────────────────────────────
function openFlagDelinquent(id, code, name, paymentMode, nicheDue, nichePaid, maintDue, maintPaid, exhumeDue, exhumePaid) {
    document.getElementById('flagRecordId').value = id;

    const modeLabel = paymentMode === 'annual_3yr' ? 'Rule 2 — Annual 3-Yr' : 'Rule 1 — Niche 5-Yr';
    document.getElementById('flagRecordInfo').innerHTML =
        '<strong>Record:</strong> <code style="color:#7c3aed;font-weight:700;">' + code + '</code>' +
        ' &nbsp;·&nbsp; <strong>' + name + '</strong>' +
        ' &nbsp;<span style="font-size:.72rem;background:#f5f3ff;color:#7c3aed;border:1px solid #ddd6fe;border-radius:12px;padding:1px 8px;font-weight:700;">' + modeLabel + '</span>';

    const fmt = v => '₱' + parseFloat(v||0).toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
    const totalDue  = parseFloat(nicheDue||0) + parseFloat(maintDue||0) + parseFloat(exhumeDue||0);
    const totalPaid = parseFloat(nichePaid||0) + parseFloat(maintPaid||0) + parseFloat(exhumePaid||0);
    const totalBal  = Math.max(0, totalDue - totalPaid);
    const finEl = document.getElementById('flagFinancialSummary');
    finEl.style.display = 'block';
    finEl.innerHTML =
        '<strong style="display:block;margin-bottom:5px;font-size:.73rem;opacity:.7;">💰 Financial Summary</strong>' +
        'Total Due: <strong>' + fmt(totalDue) + '</strong> &nbsp;·&nbsp; ' +
        'Total Paid: <strong style="color:#059669;">' + fmt(totalPaid) + '</strong> &nbsp;·&nbsp; ' +
        'Balance: <strong style="color:' + (totalBal > 0 ? '#dc2626' : '#059669') + ';">' + fmt(totalBal) + '</strong>';

    const sel = document.getElementById('flagReasonSelect');
    const autoReason = paymentMode === 'annual_3yr'
        ? '3 years annual payment unpaid (Rule 2 — annual_3yr)'
        : '5 years no payment (Rule 1 — niche_5yr)';
    for (let i = 0; i < sel.options.length; i++) {
        if (sel.options[i].value === autoReason) { sel.selectedIndex = i; break; }
    }

    new bootstrap.Modal(document.getElementById('flagDelinquentModal')).show();
}

// ── Detail Modal ─────────────────────────────────────────────────────
function showPHDetail(r) {
    const fmt   = v => '₱' + parseFloat(v||0).toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
    const dash  = v => v || '—';
    const fmtDt = v => {
        if (!v) return '—';
        const d = new Date(v.indexOf('T')===-1 ? v.replace(' ','T') : v);
        return isNaN(d) ? v : d.toLocaleDateString('en-PH',{year:'numeric',month:'short',day:'numeric'});
    };
    const totalBal   = parseFloat(r.total_bal_all||0);
    const balColor   = totalBal > 0 ? 'color:#dc2626;' : 'color:#059669;';

    const statusColors = {
        delinquent:    'background:#f5f3ff;color:#5b21b6;border:1px solid #ddd6fe;',
        overdue:       'background:#fee2e2;color:#991b1b;border:1px solid #fca5a5;',
        warning:       'background:#fff3e6;color:#7c2d12;border:1px solid #fdba74;',
        notification:  'background:#fef9c3;color:#713f12;border:1px solid #fde68a;',
        paid:          'background:#dbeafe;color:#1e40af;',
        active:        'background:#dcfce7;color:#166534;',
    };
    const monBg = statusColors[r.monitoring_status] || statusColors.active;

    const modeLabel = r.payment_mode === 'annual_3yr'
        ? 'Rule 2 — Annual 3-Yr (existing fully-paid client, new burial)'
        : 'Rule 1 — Niche 5-Yr (new client, first burial)';

    const policyRow = r.payment_mode === 'annual_3yr'
        ? `<tr><td class="text-muted fw-bold">LGU Rule</td>
           <td style="font-size:.75rem;">Rule 2 — pay every year, up to 3 yrs<br>
           <small style="color:#94a3b8;">Annual Due: ${fmtDt(r.annual_due_date)}</small></td></tr>`
        : `<tr><td class="text-muted fw-bold">LGU Rule</td>
           <td style="font-size:.75rem;">Rule 1 — 5 yrs from burial date to pay<br>
           <small style="color:#94a3b8;">Burial: ${fmtDt(r.burial_date)}</small></td></tr>`;

    const thresholdRow = r.threshold_date
        ? `<tr><td class="text-muted fw-bold">${r.payment_mode==='annual_3yr'?'Annual Due Date':'5-Yr Threshold'}</td>
           <td style="font-size:.78rem;">${fmtDt(r.threshold_date)}
           ${r.days_to_threshold !== null && r.days_to_threshold !== undefined
               ? ` <small style="color:${r.days_to_threshold <= 0 ? '#dc2626' : '#94a3b8'};">(${r.days_to_threshold <= 0 ? 'THRESHOLD PASSED' : r.days_to_threshold + 'd remaining'})</small>`
               : ''}</td></tr>` : '';

    const notifyRow = r.monitoring_notify_msg
        ? `<tr><td class="text-muted fw-bold" style="vertical-align:top;">LGU Notice</td>
           <td style="font-size:.72rem;color:#475569;font-style:italic;line-height:1.5;">${r.monitoring_notify_msg}</td></tr>`
        : '';

    // Payer Contact / Remarks — captured on add_payment.php, shown here for reference
    const contactRow = r.latest_payer_contact
        ? `<tr><td class="text-muted fw-bold">Payer Contact</td><td>${dash(r.latest_payer_contact)}</td></tr>`
        : '';
    const remarksRow = r.latest_remarks
        ? `<tr><td class="text-muted fw-bold" style="vertical-align:top;">Remarks (latest)</td>
           <td style="font-size:.78rem;color:#475569;">${dash(r.latest_remarks)}</td></tr>`
        : '';

    document.getElementById('phDetailBody').innerHTML = `
        <table class="table table-sm mb-0" style="font-size:.82rem;">
            <tr><td class="text-muted fw-bold" style="width:42%">Record Code</td>
                <td><code style="color:#2563eb;font-weight:700;">${dash(r.record_code)}</code></td></tr>
            <tr><td class="text-muted fw-bold">Deceased Name</td><td><strong>${dash(r.deceased_name)}</strong></td></tr>
            <tr><td class="text-muted fw-bold">Payer</td><td>${dash(r.payer_name)}</td></tr>
            ${contactRow}
            <tr><td class="text-muted fw-bold">Latest OR#</td>
                <td><code style="color:#7c3aed;">${dash(r.latest_or)}</code>
                ${r.latest_type ? `<small style="display:block;color:#94a3b8;font-size:.68rem;">${PH_TYPE_LABELS[r.latest_type] || r.latest_type}</small>` : ''}
                </td></tr>
            <tr><td class="text-muted fw-bold">Grave Type</td><td>${dash(r.grave_type)}</td></tr>
            <tr><td class="text-muted fw-bold">Location</td>
                <td>${[r.block?'Blk '+r.block:'',r.lot?'Lot '+r.lot:''].filter(Boolean).join(' · ')||'—'}</td></tr>
            <tr><td class="text-muted fw-bold">Burial Date</td><td>${fmtDt(r.burial_date)}</td></tr>
            <tr><td class="text-muted fw-bold">Payment Plan</td><td style="font-size:.75rem;">${modeLabel}</td></tr>
            ${policyRow}
            ${thresholdRow}
            <tr><td colspan="2" style="background:#f8fafc;padding:6px 12px;">
                <span style="font-size:.67rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#94a3b8;">Particulars Paid</span>
            </td></tr>
            <tr><td colspan="2" style="padding:6px 12px 10px;">
                ${r.has_new_niche
                    ? `<span style="display:inline-flex;align-items:center;gap:4px;font-size:.68rem;font-weight:700;padding:.22rem .65rem;border-radius:20px;margin:2px;background:#eff6ff;color:#1e40af;border:1.5px solid #bfdbfe;">🏛 ${PH_TYPE_LABELS['New Niche']} ×${r.new_niche_count} · ${fmt(r.new_niche_total)}</span>` : ''}
                ${r.has_maintenance
                    ? `<span style="display:inline-flex;align-items:center;gap:4px;font-size:.68rem;font-weight:700;padding:.22rem .65rem;border-radius:20px;margin:2px;background:#fefce8;color:#854d0e;border:1.5px solid #fde68a;">🔧 ${PH_TYPE_LABELS['Maintenance Fee']} ×${r.maintenance_count} · ${fmt(r.maintenance_total)}</span>` : ''}
                ${r.has_exhume
                    ? `<span style="display:inline-flex;align-items:center;gap:4px;font-size:.68rem;font-weight:700;padding:.22rem .65rem;border-radius:20px;margin:2px;background:#fdf2f8;color:#86198f;border:1.5px solid #f0abfc;">⚰ ${PH_TYPE_LABELS['Exhume']} ×${r.exhume_count} · ${fmt(r.exhume_total)}</span>` : ''}
                ${!r.has_new_niche && !r.has_maintenance && !r.has_exhume
                    ? '<span style="color:#94a3b8;font-size:.75rem;">— No confirmed payments yet</span>' : ''}
            </td></tr>
            <tr><td colspan="2" style="background:#f8fafc;padding:6px 12px;">
                <span style="font-size:.67rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#94a3b8;">Financial Summary</span>
            </td></tr>
            <tr><td class="text-muted fw-bold">🏛 ${PH_TYPE_LABELS['New Niche']}</td>
                <td>Due ${fmt(r.niche_due)} · Paid ${fmt(r.niche_paid)} · <strong>Bal ${fmt(r.niche_balance)}</strong></td></tr>
            <tr><td class="text-muted fw-bold">🔧 ${PH_TYPE_LABELS['Maintenance Fee']}</td>
                <td>Due ${fmt(r.maintenance_due)} · Paid ${fmt(r.maintenance_paid)} · <strong>Bal ${fmt(r.maintenance_balance)}</strong></td></tr>
            <tr><td class="text-muted fw-bold">⚰ ${PH_TYPE_LABELS['Exhume']}</td>
                <td>Due ${fmt(r.exhume_due)} · Paid ${fmt(r.exhume_paid)} · <strong>Bal ${fmt(r.exhume_balance)}</strong></td></tr>
            <tr><td class="text-muted fw-bold">Total Balance</td>
                <td style="font-weight:900;font-size:.9rem;${balColor}">${fmt(totalBal)}</td></tr>
            <tr><td colspan="2" style="background:#fffbeb;padding:6px 12px;border-radius:4px;">
                <span style="font-size:.7rem;color:#92400e;font-weight:700;">ℹ️ No penalty applies — LGU policy</span>
            </td></tr>
            <tr><td colspan="2" style="background:#f8fafc;padding:6px 12px;">
                <span style="font-size:.67rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#94a3b8;">Monitoring</span>
            </td></tr>
            <tr><td class="text-muted fw-bold">Status</td>
                <td><span style="font-size:.7rem;font-weight:700;padding:2px 9px;border-radius:20px;${monBg}">${r.display_status}</span></td></tr>
            ${notifyRow}
            <tr><td class="text-muted fw-bold">Last Payment</td><td>${fmtDt(r.latest_date)}</td></tr>
            ${remarksRow}
            ${r.pending_count > 0
                ? `<tr><td class="text-muted fw-bold">Pending</td><td style="color:#d97706;font-weight:700;">${r.pending_count} pending review</td></tr>`
                : ''}
        </table>`;
    document.getElementById('phDetailPrint').href = 'print_all_payments.php?record_id=' + r.id;
    new bootstrap.Modal(document.getElementById('phDetailModal')).show();
}
</script>

<!-- FILTER FORM -->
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
                <option value=""                  <?= $filters['status']===''?'selected':'' ?>>All Statuses</option>
                <option value="Active"            <?= $filters['status']==='Active'?'selected':'' ?>>🟢 Active</option>
                <option value="Notification"      <?= $filters['status']==='Notification'?'selected':'' ?>>🟡 Notification (Yr 1)</option>
                <option value="Warning"           <?= $filters['status']==='Warning'?'selected':'' ?>>🟠 Warning (Yr 2)</option>
                <option value="Overdue"           <?= $filters['status']==='Overdue'?'selected':'' ?>>🔴 Overdue (Yr 3)</option>
                <option value="Delinquent_Pending"<?= $filters['status']==='Delinquent_Pending'?'selected':'' ?>>🟣 Delinquent — Flag Ready</option>
                <option value="Paid"              <?= $filters['status']==='Paid'?'selected':'' ?>>✅ Paid</option>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label">Payment Type</label>
            <select class="form-select" name="type">
                <option value="">All Types</option>
                <?php foreach ($paymentTypes as $pt): ?>
                <option value="<?= htmlspecialchars($pt) ?>" <?= $filters['type']===$pt?'selected':'' ?>>
                    <?= htmlspecialchars($TYPE_LABELS[$pt] ?? $pt) ?>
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

<!-- MAIN TABLE -->
<div class="ph-table-card">
    <div class="ph-table-scroll">
        <table class="ph-table">
            <thead>
                <tr>
                    <th>Record Code</th>
                    <th>Payer</th>
                    <th>Mode</th>
                    <th>Particulars Paid</th>
                    <th>Latest OR#</th>
                    <th>🏛 <?= htmlspecialchars($TYPE_LABELS_SHORT['New Niche']) ?> Bal.</th>
                    <th>🔧 <?= htmlspecialchars($TYPE_LABELS_SHORT['Maintenance Fee']) ?> Bal.</th>
                    <th>⚰ <?= htmlspecialchars($TYPE_LABELS_SHORT['Exhume']) ?></th>
                    <th>Monitoring Status</th>
                    <th>Last Payment</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($records)): ?>
                    <?php foreach ($records as $r): ?>
                    <?php
                    $rowClass = $r['row_class'] ?? '';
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
                                <div class="row-monitor-tooltip">
                                    <?php if (!empty($r['monitoring_notify_msg'])): ?>
                                    <strong style="display:block;margin-bottom:.3rem;font-size:.72rem;opacity:.7;">📋 LGU Notification</strong>
                                    <?= htmlspecialchars($r['monitoring_notify_msg']) ?>
                                    <?php else: ?>
                                    <strong style="display:block;margin-bottom:.3rem;font-size:.72rem;opacity:.7;">✅ Status</strong>
                                    <?= htmlspecialchars($r['row_monitor_sublabel']) ?> — <?= htmlspecialchars($r['deceased_name']) ?>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </td>

                        <!-- Col 2: Payer + year indicator -->
                        <td style="font-weight:500;">
                            <?= htmlspecialchars($r['payer_name'] ?? '—') ?>
                            <?php if (!empty($r['latest_payer_contact'])): ?>
                            <br><small style="font-size:.63rem;color:#94a3b8;"><i class="bi bi-telephone"></i> <?= htmlspecialchars($r['latest_payer_contact']) ?></small>
                            <?php endif; ?>
                            <?php if ($r['monitoring_status'] === 'delinquent'): ?>
                            <br><small style="font-size:.63rem;color:#7c3aed;font-weight:700;">⚠ Threshold reached</small>
                            <?php elseif ($r['monitoring_status'] === 'overdue'): ?>
                            <br><small style="font-size:.63rem;color:#dc2626;font-weight:700;">⚠ Year 3 unpaid</small>
                            <?php elseif ($r['monitoring_status'] === 'warning'): ?>
                            <br><small style="font-size:.63rem;color:#ea580c;font-weight:700;">⚠ Year 2 unpaid</small>
                            <?php elseif ($r['monitoring_status'] === 'notification'): ?>
                            <br><small style="font-size:.63rem;color:#ca8a04;font-weight:700;">🕐 Year 1 unpaid</small>
                            <?php elseif ($r['monitoring_status'] === 'paid'): ?>
                            <br><small style="font-size:.63rem;color:#1e40af;font-weight:700;">✅ Fully settled</small>
                            <?php endif; ?>
                        </td>

                        <!-- Col 3: Payment Mode -->
                        <td>
                            <?php if ($r['payment_mode'] === 'annual_3yr'): ?>
                            <span class="mode-pill mode-annual">🔗 Annual 3-Yr</span>
                            <?php else: ?>
                            <span class="mode-pill mode-niche">🆕 Niche 5-Yr</span>
                            <?php endif; ?>
                        </td>

                        <!-- Col 4: Particulars -->
                        <td>
                            <?php $hasParts = false; ?>
                            <?php if ($r['has_new_niche']): $hasParts = true; ?>
                            <span class="part-tag part-new" title="<?= htmlspecialchars($TYPE_LABELS['New Niche']) ?>">🏛 <?= htmlspecialchars($TYPE_LABELS_SHORT['New Niche']) ?><?php if ($r['new_niche_count'] > 1): ?><sup style="font-size:.55rem;">×<?= (int)$r['new_niche_count'] ?></sup><?php endif; ?></span>
                            <span class="part-amount">₱<?= number_format(floatval($r['new_niche_total']), 2) ?></span>
                            <?php endif; ?>
                            <?php if ($r['has_maintenance']): $hasParts = true; ?>
                            <span class="part-tag part-maint" title="<?= htmlspecialchars($TYPE_LABELS['Maintenance Fee']) ?>">🔧 <?= htmlspecialchars($TYPE_LABELS_SHORT['Maintenance Fee']) ?><?php if ($r['maintenance_count'] > 1): ?><sup style="font-size:.55rem;">×<?= (int)$r['maintenance_count'] ?></sup><?php endif; ?></span>
                            <?php endif; ?>
                            <?php if ($r['has_exhume']): $hasParts = true; ?>
                            <span class="part-tag part-exhume" title="<?= htmlspecialchars($TYPE_LABELS['Exhume']) ?>">⚰ <?= htmlspecialchars($TYPE_LABELS_SHORT['Exhume']) ?><?php if ($r['exhume_count'] > 1): ?><sup style="font-size:.55rem;">×<?= (int)$r['exhume_count'] ?></sup><?php endif; ?></span>
                            <span class="part-amount">₱<?= number_format(floatval($r['exhume_total']), 2) ?></span>
                            <?php endif; ?>
                            <?php if (!$hasParts): ?><span class="part-none">— No payments yet</span><?php endif; ?>
                        </td>

                        <!-- Col 5: Latest OR# -->
                        <td>
                            <?php if (!empty($r['latest_or'])): ?>
                            <span class="or-code"><?= htmlspecialchars($r['latest_or']) ?></span>
                            <?php if (!empty($r['latest_type_label'])): ?>
                            <br><small style="font-size:.65rem;color:#94a3b8;"><?= htmlspecialchars($r['latest_type_label']) ?></small>
                            <?php endif; ?>
                            <?php else: ?><span style="color:#94a3b8;">—</span><?php endif; ?>
                        </td>

                        <!-- Col 6: Niche Balance -->
                        <td>
                            <?php $nd=$r['niche_due']; $np=$r['niche_paid']; $nb=$r['niche_balance']; ?>
                            <?php if (floatval($nd) > 0 || floatval($np) > 0): ?>
                                <?php if ($r['niche_locked']): ?>
                                <span class="lock-chip"><i class="bi bi-lock-fill"></i> LOCKED</span>
                                <br><small style="font-size:.63rem;color:#64748b;">Paid: ₱<?= number_format(floatval($np),2) ?></small>
                                <?php else: ?>
                                <span class="bal-pill bal-niche <?= floatval($nb)<=0?'bal-zero':'' ?>">₱<?= number_format(floatval($nd)>0?floatval($nb):0,2) ?></span>
                                <br><small style="font-size:.63rem;color:#64748b;">Paid: ₱<?= number_format(floatval($np),2) ?></small>
                                <?php endif; ?>
                            <?php else: ?><span style="color:#94a3b8;font-size:.75rem;">—</span><?php endif; ?>
                        </td>

                        <!-- Col 7: Maintenance Balance -->
                        <td>
                            <?php $md=floatval($r['maintenance_due']); $mb=floatval($r['maintenance_balance']); $mp=floatval($r['maintenance_paid']); ?>
                            <?php if ($md > 0 || $mp > 0): ?>
                            <span class="bal-pill bal-maint <?= $mb<=0?'bal-zero':'' ?>">₱<?= number_format($mb,2) ?></span>
                            <?php if (!empty($r['threshold_date']) && $r['monitoring_status'] === 'notification'): ?>
                            <br><small style="font-size:.62rem;color:#ca8a04;font-weight:600;">Due: <?= date('M j, Y', strtotime($r['threshold_date'])) ?></small>
                            <?php endif; ?>
                            <br><small style="font-size:.63rem;color:#94a3b8;">Paid: ₱<?= number_format($mp,2) ?></small>
                            <?php else: ?><span style="color:#94a3b8;font-size:.75rem;">—</span><?php endif; ?>
                        </td>

                        <!-- Col 8: Exhume -->
                        <td>
                            <?php if ($r['exhume_fee_paid']): ?>
                                <span class="paid-chip">⚰ Paid ✓</span>
                                <br><small style="color:#059669;font-weight:700;font-size:.63rem;">₱<?= number_format(floatval($r['exhume_paid']),2) ?></small>
                            <?php elseif (floatval($r['exhume_due']) > 0): ?>
                                <span class="overdue-chip">⚰ Due</span>
                                <br><small style="color:#92400e;font-size:.63rem;font-weight:700;">₱<?= number_format(floatval($r['exhume_balance']),2) ?></small>
                            <?php else: ?>
                                <span style="color:#94a3b8;font-size:.75rem;">—</span>
                            <?php endif; ?>
                        </td>

                        <!-- Col 9: Monitoring Status -->
                        <td>
                            <span class="ph-badge <?= $r['status_class'] ?>"><?= htmlspecialchars($r['display_status']) ?></span>
                            <?php if (!empty($r['threshold_date']) && $r['monitoring_status'] !== 'paid'): ?>
                            <br><small style="font-size:.62rem;color:#94a3b8;"><?= $r['payment_mode']==='annual_3yr' ? 'Due:' : 'Threshold:' ?> <?= date('M j, Y', strtotime($r['threshold_date'])) ?></small>
                            <?php endif; ?>
                            <?php if ($r['monitoring_status'] === 'active' && !is_null($r['days_to_threshold'])): ?>
                            <br><small style="font-size:.62rem;color:#16a34a;font-weight:600;"><?= $r['days_to_threshold'] ?>d remaining</small>
                            <?php endif; ?>
                            <?php if ($r['monitoring_status'] === 'paid'): ?>
                            <br><small style="font-size:.62rem;color:#1e40af;font-weight:600;">✅ Niche fully paid</small>
                            <?php endif; ?>
                        </td>

                        <!-- Col 10: Last Payment -->
                        <td>
                            <?php $ld = $r['latest_date'] ?? $r['last_payment_date'] ?? null; ?>
                            <span style="font-size:.76rem;">
                                <?= $ld ? date('M j, Y', strtotime($ld)) : '<span style="color:#94a3b8;">—</span>' ?>
                            </span>
                            <?php if ($r['pending_count'] > 0): ?>
                            <br><span class="pend-dot"></span><small style="font-size:.62rem;color:#d97706;font-weight:600;"><?= $r['pending_count'] ?> pending</small>
                            <?php endif; ?>
                        </td>

                        <!-- Col 11: Actions -->
                        <td>
                            <div class="ap-act">
                                <!-- Standard actions always shown -->
                                <a href="all_payments.php?record_id=<?= (int)$r['id'] ?>" class="aab aab-txn" title="View Transactions"><i class="bi bi-list-ul"></i></a>
                                <a href="add_payment.php?record_id=<?= (int)$r['id'] ?>&from=payments_history.php" class="aab aab-add" title="Add Payment"><i class="bi bi-plus-circle"></i></a>
                                <a href="print_all_payments.php?record_id=<?= (int)$r['id'] ?>" class="aab aab-print" title="Print Summary" target="_blank"><i class="bi bi-printer"></i></a>
                                <button class="aab aab-info" title="View Details"
                                    onclick='showPHDetail(<?= htmlspecialchars(json_encode([
                                        "id"                      => $r["id"],
                                        "record_code"             => $r["record_code"],
                                        "deceased_name"           => $r["deceased_name"],
                                        "payer_name"              => $r["payer_name"] ?? "",
                                        "latest_payer_contact"    => $r["latest_payer_contact"] ?? "",
                                        "latest_remarks"          => $r["latest_remarks"] ?? "",
                                        "latest_or"               => $r["latest_or"] ?? "",
                                        "latest_type"             => $r["latest_type"] ?? "",
                                        "grave_type"              => $r["grave_type"] ?? "",
                                        "block"                   => $r["block"] ?? "",
                                        "lot"                     => $r["lot"] ?? "",
                                        "burial_date"             => $r["burial_date"] ?? "",
                                        "payment_mode"            => $r["payment_mode"],
                                        "annual_due_date"         => $r["annual_due_date"] ?? "",
                                        "last_niche_date_display" => $r["last_niche_date_display"] ?? "",
                                        "threshold_date"          => $r["threshold_date"] ?? "",
                                        "days_to_threshold"       => $r["days_to_threshold"],
                                        "niche_due"               => floatval($r["niche_due"]),
                                        "niche_paid"              => floatval($r["niche_paid"]),
                                        "niche_balance"           => floatval($r["niche_balance"]),
                                        "maintenance_due"         => floatval($r["maintenance_due"]),
                                        "maintenance_paid"        => floatval($r["maintenance_paid"]),
                                        "maintenance_balance"     => floatval($r["maintenance_balance"]),
                                        "exhume_due"              => floatval($r["exhume_due"]),
                                        "exhume_paid"             => floatval($r["exhume_paid"]),
                                        "exhume_balance"          => floatval($r["exhume_balance"]),
                                        "total_bal_all"           => floatval($r["total_bal_all"]),
                                        "display_status"          => $r["display_status"],
                                        "monitoring_status"       => $r["monitoring_status"],
                                        "monitoring_notify_msg"   => $r["monitoring_notify_msg"] ?? "",
                                        "has_new_niche"           => intval($r["has_new_niche"]),
                                        "has_maintenance"         => intval($r["has_maintenance"]),
                                        "has_exhume"              => intval($r["has_exhume"]),
                                        "new_niche_total"         => floatval($r["new_niche_total"]),
                                        "maintenance_total"       => floatval($r["maintenance_total"]),
                                        "exhume_total"            => floatval($r["exhume_total"]),
                                        "new_niche_count"         => intval($r["new_niche_count"]),
                                        "maintenance_count"       => intval($r["maintenance_count"]),
                                        "exhume_count"            => intval($r["exhume_count"]),
                                        "latest_date"             => $r["latest_date"] ?? $r["last_payment_date"] ?? "",
                                        "pending_count"           => intval($r["pending_count"]),
                                    ])) ?>)'>
                                    <i class="bi bi-info-circle"></i>
                                </button>

                                <?php
                                // ── STATUS-SPECIFIC ACTION BUTTONS ──────────────────────────
                                // PAID (niche_locked): NO extra button — record is fully settled
                                //   and, as of the auto-archive block above, will already have
                                //   been moved out of this table before this loop even runs.
                                //   "New Burial" is intentionally removed; admin must Restore
                                //   from Archived Records, then use Records Management.
                                // DELINQUENT: Direct "Flag" button → opens Flag modal.
                                // OVERDUE:    "Final" reminder button (Year 3).
                                // WARNING:    "Warn" reminder button (Year 2).
                                // NOTIFICATION: "Notify" button (Year 1).
                                ?>
                               

                               

                        
                               
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                <tr>
                    <td colspan="11" class="text-center py-5" style="color:#64748b;">
                        <i class="bi bi-receipt fs-1 d-block mb-3 opacity-25"></i>
                        <?php if (!empty($activeLetter)): ?>
                        No records found with payer names starting with "<strong><?= htmlspecialchars($activeLetter) ?></strong>".
                        <?php elseif (!empty($filters['search'])): ?>
                        No records found for "<strong><?= htmlspecialchars($filters['search']) ?></strong>".
                        <?php elseif (!empty($filters['status'])): ?>
                        No records with status "<strong><?= htmlspecialchars($filters['status']) ?></strong>".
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
        <span>
            Showing <strong><?= $total_records ?></strong> active record<?= $total_records!==1?'s':'' ?>
            <?php if (!empty($activeLetter)): ?> · <span style="font-weight:700;color:#2563eb;">Letter <?= htmlspecialchars($activeLetter) ?></span><?php endif; ?>
            <?php if (!empty($filters['status'])): ?> · <span style="font-weight:700;color:#7c3aed;"><?= htmlspecialchars($filters['status']) ?></span><?php endif; ?>
        </span>
        <div class="d-flex gap-2 flex-wrap align-items-center">
            <?php
            $tnb        = array_sum(array_column($records, 'niche_balance'));
            $tmb        = array_sum(array_column($records, 'maintenance_balance'));
            $nlk        = count(array_filter($records, fn($r) => $r['niche_locked']));
            $notifCount = $alertCounts['notification'];
            $warnCount  = $alertCounts['warning'];
            $overCount  = $alertCounts['overdue'];
            $delinqReady= $alertCounts['delinquent_pending'];
            $paidCount  = $alertCounts['paid'];
            ?>
            <span class="bal-pill bal-niche">🏛 Outstanding: ₱<?= number_format($tnb,2) ?></span>
            <span class="bal-pill bal-maint">🔧 Outstanding: ₱<?= number_format($tmb,2) ?></span>
            <?php if ($nlk > 0): ?><span class="lock-chip"><i class="bi bi-lock-fill"></i> <?= $nlk ?> Locked</span><?php endif; ?>
            <?php if ($paidCount  > 0): ?><span class="row-monitor-badge rmb-paid">🟢 <?= $paidCount ?> Paid</span><?php endif; ?>
            <?php if ($notifCount > 0): ?><span class="row-monitor-badge rmb-notification">🟡 <?= $notifCount ?> Notification</span><?php endif; ?>
            <?php if ($warnCount  > 0): ?><span class="row-monitor-badge rmb-warning">🟠 <?= $warnCount ?> Warning</span><?php endif; ?>
            <?php if ($overCount  > 0): ?><span class="row-monitor-badge rmb-overdue">🔴 <?= $overCount ?> Overdue</span><?php endif; ?>
            <?php if ($delinqReady > 0): ?><span class="row-monitor-badge rmb-delinquent">🟣 <?= $delinqReady ?> Ready to Flag</span><?php endif; ?>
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
        <div id="phToastMsg"  style="font-weight:700;margin-bottom:.2rem;"></div>
        <div id="phToastSub"  style="font-size:.73rem;color:#64748b;font-weight:400;line-height:1.4;"></div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const highlightId = <?= $highlightRecordId ?>;
    if (highlightId > 0) {
        const row = document.getElementById('record-row-' + highlightId);
        if (row) row.scrollIntoView({ behavior:'smooth', block:'center' });
    }
});

function toggleNotifPanel() {
    const np = document.getElementById('notifPanel');
    if (np) np.classList.toggle('show');
}

let toastTimer;
function showPHToast(type, title, sub) {
    const toast = document.getElementById('phToast');
    const icons  = { delinquent:'🟣', overdue:'🔴', warning:'🟠', notification:'🟡', active:'🟢', paid:'🟢' };
    const cls    = ['delinquent','overdue','warning','notification'].includes(type) ? type : 'active';
    toast.className = 'ph-toast toast-' + cls;
    document.getElementById('phToastIcon').textContent = icons[type] || 'ℹ️';
    document.getElementById('phToastMsg').textContent  = title;
    document.getElementById('phToastSub').textContent  = sub || '';
    toast.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => toast.classList.remove('show'), 6000);
    toast.onclick = () => toast.classList.remove('show');
}

// Auto-refresh every 5 minutes
setInterval(() => location.reload(), 5 * 60 * 1000);
</script>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>