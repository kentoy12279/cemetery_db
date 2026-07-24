<?php
/**
 * ADMIN — Add New Cemetery Record
 *
 * LGU CEMETERY RECORDS & PAYMENT MANAGEMENT — BUSINESS RULES
 * ──────────────────────────────────────────────────────────────────────
 * RULE 1 — NEW NICHE (INITIAL 5-YEAR BURIAL)  (payment_mode = niche_5yr)
 *   • Total Amount Due IS shown/required/stored. This is the full fee for
 *     the initial 5-year burial period.
 *   • Client has 5 years from burial_date to make any confirmed payment.
 *   • Record stays ACTIVE for the full 5-year window.
 *   • Zero confirmed payments by the 5-year mark → DELINQUENT → Columbarium Transfer.
 *   • Any payment within 5 years keeps the record ACTIVE.
 *   • Niche paid IN FULL → PAID. Clock stops.
 *   • Remaining balance = total_due - SUM(confirmed payments). Tracked until fully paid.
 *
 * RULE 2 — ANNUAL MAINTENANCE (AFTER THE INITIAL 5-YEAR BURIAL)  (payment_mode = annual_3yr)
 *   • Created against an existing, fully-paid New Niche record (client already
 *     completed their 5-year Total Amount Due).
 *   • Total Amount Due is NOT shown, NOT required, and NOT stored for this mode.
 *   • Client may pay any amount the LGU accepts — no fixed total, no remaining
 *     balance is calculated or displayed.
 *   • Only Payment Amount, Payment Date, OR Number, and Payment Method are
 *     recorded per payment (via Add Payment — outside this form).
 *   • annual_due_date = 1 year from burial_date of the NEW burial, used purely
 *     to seed the monitoring clock described below.
 *   • Monitoring is driven by the LATEST payment date, not a fixed total:
 *       Year 1 unpaid past due date → NOTIFICATION
 *       Year 2 unpaid                → WARNING
 *       Year 3 unpaid                → OVERDUE
 *       3+ years unpaid              → DELINQUENT → Columbarium Transfer
 *
 * RULE 3 — NO PENALTIES
 *   No late fees, interest, or penalties apply at any stage, ever.
 *
 * RECORD SEARCH FOR RULE 2:
 *   • Searches BOTH active AND archived New Niche records that are fully paid
 *     (i.e. Total Amount Due fully settled).
 *   • Archived fully-paid records are included so admin can find older clients.
 *   • Clicking a result auto-fills: payer info, deceased info, location —
 *     admin edits what is different for the new burial.
 *
 * NOTE: This form creates the RECORD ONLY. Payments are recorded separately
 * via Add Payment on the record. No payment fields appear here.
 *
 * NOTE ON MONITORING: The Notification/Warning/Overdue/Delinquent status engine
 * for Annual Maintenance records (based on latest payment date) is a scheduled/
 * on-view recalculation that lives outside this form (e.g. a status-refresh
 * routine invoked from the records list or a cron job). This file only seeds
 * annual_due_date and payment_mode so that engine has what it needs.
 *
 * NOTE ON GRAVE REUSE (FIX):
 *   A grave location (block/lot/layer) becomes AVAILABLE again once the
 *   record occupying it is no longer "actively occupying" it — i.e. once it
 *   is fully paid, archived, or transferred to columbarium. Only records with
 *   status IN ('Active','Due','Delinquent','Payment Due','Overdue') are
 *   treated as currently occupying a grave (see UNIQUE LOCATION CHECK below).
 *   This used to be blocked by a hard DB-level UNIQUE(block,lot,layer)
 *   constraint ("unique_grave") that could not express that nuance and threw
 *   "Duplicate entry ... for key 'unique_grave'" even when the prior record
 *   was fully paid/archived/transferred. That constraint is now dropped by
 *   migration below — grave availability is governed entirely by the
 *   PHP-level status check, which already implements the correct rule.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle       = 'Add New Cemetery Record';
$pageDescription = 'LGU-compliant | Auto Control # | New Niche (5-Yr) / Annual Maintenance';

global $db;

// ══════════════════════════════════════════════════════════════════════
// DB MIGRATION — Add payment_mode / annual tracking columns if missing
// ══════════════════════════════════════════════════════════════════════
$migrationColumns = [
    'payment_mode'          => "ENUM('niche_5yr','annual_3yr') NOT NULL DEFAULT 'niche_5yr'",
    'linked_record_id'      => "INT NULL DEFAULT NULL",
    'annual_due_date'       => "DATE NULL DEFAULT NULL",
    'annual_years_unpaid'   => "TINYINT NOT NULL DEFAULT 0",
    'is_delinquent'         => "TINYINT(1) NOT NULL DEFAULT 0",
    'delinquent_flagged_at' => "DATETIME NULL DEFAULT NULL",
    'delinquent_reason'     => "VARCHAR(255) NULL DEFAULT NULL",
    'reminder_sent_at'      => "DATETIME NULL DEFAULT NULL",
    'reminder_count'        => "SMALLINT NOT NULL DEFAULT 0",
    'last_payment_date'     => "DATE NULL DEFAULT NULL",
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
try {
    $db->query("SHOW INDEX FROM cemetery_records WHERE Key_name = 'idx_linked_record_id'");
    if (!$db->single()) {
        $db->query("ALTER TABLE cemetery_records ADD INDEX idx_linked_record_id (linked_record_id)");
        $db->execute();
    }
} catch (\Throwable $e) { /* silently skip */ }

// ══════════════════════════════════════════════════════════════════════
// DB MIGRATION — FIX: Drop the hard "unique_grave" constraint.
//
// Grave/location reuse must follow business rules (available once the
// prior occupant record is fully paid, archived, or transferred to
// columbarium) — not a blanket DB-level uniqueness rule. A hard
// UNIQUE(block,lot,layer) index cannot express "unique only while
// actively occupied," so it incorrectly threw:
//   "Duplicate entry '2-2-1' for key 'unique_grave'"
// even when the previous record at that spot was already fully paid /
// archived / transferred to columbarium. The PHP-level "UNIQUE LOCATION
// CHECK" further below already implements the correct rule (it only
// blocks locations still tied to a record with status IN
// Active/Due/Delinquent/Payment Due/Overdue), so the DB constraint is
// redundant and overly strict — it is removed here.
// ══════════════════════════════════════════════════════════════════════
try {
    $db->query("SHOW INDEX FROM cemetery_records WHERE Key_name = 'unique_grave'");
    if ($db->single()) {
        $db->query("ALTER TABLE cemetery_records DROP INDEX unique_grave");
        $db->execute();
    }
} catch (\Throwable $e) { /* silently skip */ }

// Annual Maintenance records store NO Total Amount Due at all (per LGU policy).
// Widen total_due to allow NULL so it can be genuinely omitted rather than
// stored as a misleading 0.
try {
    $db->query("SHOW COLUMNS FROM cemetery_records LIKE 'total_due'");
    $col = $db->single();
    if ($col && stripos($col['Null'] ?? 'NO', 'YES') === false) {
        $db->query("ALTER TABLE cemetery_records MODIFY COLUMN `total_due` DECIMAL(12,2) NULL DEFAULT NULL");
        $db->execute();
    }
} catch (\Throwable $e) { /* silently skip */ }

$error   = '';
$success = '';

$is_existing_paid_record = $_POST['is_existing_paid_record'] ?? 'no';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCsrfToken();

    // ── SANITIZE INPUTS ────────────────────────────────────────────────────
    $deceased_name   = sanitize($_POST['deceased_name']   ?? '');
    $address         = sanitize($_POST['address']         ?? '');
    $date_of_death   = sanitize($_POST['date_of_death']   ?? '');
    $burial_date     = sanitize($_POST['burial_date']     ?? '');
    $grave_type      = sanitize($_POST['grave_type']      ?? '');
    $block           = sanitize($_POST['block']           ?? '');
    $lot             = sanitize($_POST['lot']             ?? '');
    $layer           = (int)($_POST['layer']              ?? 1);
    $payer_name      = sanitize($_POST['payer_name']      ?? '');
    $payer_contact   = sanitize($_POST['payer_contact']   ?? '');
    $email           = sanitize($_POST['email']           ?? '');

    $is_existing_paid_record = sanitize($_POST['is_existing_paid_record'] ?? 'no');
    $linked_record_id_input  = (int)($_POST['linked_record_id'] ?? 0);

    // Total Due only ever applies to New Niche (Rule 1). For Annual
    // Maintenance (Rule 2) it is never displayed, required, or stored.
    $total_due = ($is_existing_paid_record === 'yes')
        ? null
        : floatval($_POST['total_due'] ?? 0);

    $payment_mode     = 'niche_5yr';
    $linked_record_id = null;
    $annual_due_date  = null;

    $coverage_year_from  = (int)($_POST['coverage_year_from'] ?? date('Y'));
    $coverage_year_to    = (int)($_POST['coverage_year_to']   ?? (date('Y') + 4));
    $coverage_year_range = $coverage_year_from . '-' . $coverage_year_to;

    $particulars = ($is_existing_paid_record === 'yes')
        ? 'Annual Maintenance (' . $coverage_year_range . ')'
        : 'New ' . ucfirst($grave_type ?: 'Niche') . ' (' . $coverage_year_range . ')';

    // ── VALIDATION ─────────────────────────────────────────────────────────
    $validationErrors = [];

    if (empty($deceased_name))
        $validationErrors[] = 'Deceased name is required.';
    if (empty($address))
        $validationErrors[] = 'Address is required.';
    if (empty($date_of_death))
        $validationErrors[] = 'Date of death is required.';
    elseif (!DateTime::createFromFormat('Y-m-d', $date_of_death) || $date_of_death > date('Y-m-d'))
        $validationErrors[] = 'Date of death must be valid and not in the future.';
    if (!in_array($grave_type, ['Floor', 'Layer', 'Niche']))
        $validationErrors[] = 'Grave type must be Floor, Layer, or Niche.';
    if (empty($lot))
        $validationErrors[] = 'Lot is required.';
    if ($layer < 1 || $layer > 50)
        $validationErrors[] = 'Layer must be between 1 and 50.';
    if (empty($burial_date))
        $validationErrors[] = 'Burial date is required.';
    elseif (!DateTime::createFromFormat('Y-m-d', $burial_date))
        $validationErrors[] = 'Burial date is invalid.';

    // Total Due is required ONLY for New Niche (Rule 1). Annual Maintenance
    // (Rule 2) never has a Total Amount Due — the LGU accepts any amount.
    if ($is_existing_paid_record !== 'yes' && $total_due <= 0) {
        $validationErrors[] = 'Amount (Total Due) must be greater than 0 for a New Niche record.';
    }

    // ── RULE 2 VALIDATION ─────────────────────────────────────────────────
    if ($is_existing_paid_record === 'yes') {
        if ($linked_record_id_input <= 0) {
            $validationErrors[] = 'Please select the existing fully-paid New Niche record this Annual Maintenance belongs to.';
        } else {
            // Search both active AND archived fully-paid New Niche records
            $db->query("
                SELECT cr.id, cr.total_due,
                       COALESCE((SELECT SUM(p.amount) FROM payments p
                                 WHERE p.record_id = cr.id AND LOWER(TRIM(p.status)) = 'confirmed'), 0) AS total_paid,
                       cr.status, cr.is_locked, cr.payment_mode
                FROM cemetery_records cr
                WHERE cr.id = :id
            ");
            $db->bind(':id', $linked_record_id_input);
            $linkedRec = $db->single();

            if (!$linkedRec) {
                $validationErrors[] = 'Selected linked record was not found.';
            } else {
                $linkedPaid   = floatval($linkedRec['total_paid']);
                $linkedDue    = floatval($linkedRec['total_due']);
                $linkedStatus = strtoupper(trim($linkedRec['status'] ?? ''));
                $isFullyPaid  = ($linkedStatus === 'PAID') || ($linkedDue > 0 && $linkedPaid >= $linkedDue);

                if (!$isFullyPaid) {
                    $validationErrors[] = 'Selected linked record is not fully paid and cannot be used for an Annual Maintenance entry.';
                } else {
                    $linked_record_id = $linkedRec['id'];
                }
            }
        }

        if (empty($validationErrors) && !empty($burial_date)) {
            $payment_mode    = 'annual_3yr';
            $dueDt           = new DateTime($burial_date);
            $dueDt->modify('+1 year');
            $annual_due_date = $dueDt->format('Y-m-d');
            $total_due       = null; // Enforce: Annual Maintenance never stores a Total Due
        }
    } else {
        $payment_mode     = 'niche_5yr';
        $linked_record_id = null;
        $annual_due_date  = null;
    }

    // ── UNIQUE LOCATION CHECK ──────────────────────────────────────────────
    // A grave (block/lot/layer) is only "occupied" — and therefore blocked —
    // while its record is still in an active-owing status. Once a record is
    // fully paid, archived, or transferred to columbarium, that status will
    // no longer appear in this list, so the location becomes available again
    // for a brand-new burial/record (a different record, not the same one).
    if (empty($validationErrors)) {
        $db->query("
            SELECT id FROM cemetery_records
            WHERE block = :block AND lot = :lot AND layer = :layer
              AND status IN ('Active','Due','Delinquent','Payment Due','Overdue')
        ");
        $db->bind(':block', $block);
        $db->bind(':lot',   $lot);
        $db->bind(':layer', $layer);
        if ($db->single()) {
            $validationErrors[] = "Location (Block {$block}, Lot {$lot}, Layer {$layer}) already exists in an active record.";
        }
    }

    // ── PROCESS IF VALID ───────────────────────────────────────────────────
    if (empty($validationErrors)) {
        try {
            $db->beginTransaction();

            $record_code = function_exists('generateRecordCode')
                ? generateRecordCode()
                : ('CEM-' . date('Y') . '-' . str_pad(rand(1, 9999), 4, '0', STR_PAD_LEFT));

            $db->query("
                INSERT INTO cemetery_records (
                    record_code, deceased_name, address, date_of_death, burial_date,
                    grave_type, block, lot, layer,
                    status, payer_name, payer_contact, email,
                    total_due, particulars,
                    payment_mode, linked_record_id, annual_due_date,
                    annual_years_unpaid, is_delinquent, delinquent_flagged_at,
                    delinquent_reason, reminder_sent_at, reminder_count,
                    created_at
                ) VALUES (
                    :record_code, :deceased_name, :address, :date_of_death, :burial_date,
                    :grave_type, :block, :lot, :layer,
                    'Active', :payer_name, :payer_contact, :email,
                    :total_due, :particulars,
                    :payment_mode, :linked_record_id, :annual_due_date,
                    0, 0, NULL, NULL, NULL, 0,
                    NOW()
                )
            ");
            $db->bind(':record_code',      $record_code);
            $db->bind(':deceased_name',    $deceased_name);
            $db->bind(':address',          $address);
            $db->bind(':date_of_death',    $date_of_death);
            $db->bind(':burial_date',      $burial_date ?: null);
            $db->bind(':grave_type',       $grave_type);
            $db->bind(':block',            $block ?: null);
            $db->bind(':lot',              $lot);
            $db->bind(':layer',            $layer);
            $db->bind(':payer_name',       $payer_name    ?: null);
            $db->bind(':payer_contact',    $payer_contact ?: null);
            $db->bind(':email',            $email         ?: null);
            // Annual Maintenance (Rule 2): $total_due is null here, so NULL is stored —
            // no Total Amount Due is ever kept for these records.
            $db->bind(':total_due',        $total_due);
            $db->bind(':particulars',      $particulars);
            $db->bind(':payment_mode',     $payment_mode);
            $db->bind(':linked_record_id', $linked_record_id);
            $db->bind(':annual_due_date',  $annual_due_date);
            $db->execute();

            $record_id = $db->lastInsertId();
            $db->commit();

            // ── EMAIL CONFIRMATION ─────────────────────────────────────────
            if (!empty($email) && filter_var($email, FILTER_VALIDATE_EMAIL) && function_exists('sendEmail')) {
                $siteName  = defined('SITE_NAME') ? SITE_NAME : 'Cemetery Records System';
                $isAnnual  = ($payment_mode === 'annual_3yr');
                $modeLabel = $isAnnual ? 'Annual Maintenance' : 'New Niche (5-Year Plan)';
                $dueLine   = $isAnnual
                    ? "<tr><td style='padding:8px;color:#666;'>Monitoring Starts</td><td style='font-weight:700;'>" . htmlspecialchars($annual_due_date) . " (based on latest payment date)</td></tr>"
                    : "<tr><td style='padding:8px;color:#666;'>Niche Fee Payable Within</td><td style='font-weight:700;'>5 years from burial date</td></tr>";
                // Annual Maintenance has no fixed Total Amount Due — omit that row entirely.
                $amountRow = $isAnnual
                    ? "<tr><td style='padding:8px;color:#666;'>Payment Terms</td><td style='font-weight:700;color:#1a3c5e;'>Any amount accepted by the LGU, no fixed total</td></tr>"
                    : "<tr><td style='padding:8px;color:#666;'>Amount Due</td><td style='font-weight:700;color:#1a3c5e;'>&#8369;" . number_format((float)$total_due, 2) . "</td></tr>";

                $emailBody = "<!DOCTYPE html><html><head><meta charset='UTF-8'></head>
                <body style='font-family:Arial,sans-serif;background:#f4f4f4;margin:0;padding:0;'>
                <div style='max-width:600px;margin:30px auto;background:#fff;border-radius:10px;overflow:hidden;box-shadow:0 2px 12px rgba(0,0,0,.1);'>
                    <div style='background:#1a3c5e;color:#fff;padding:28px 32px;'>
                        <h1 style='margin:0;font-size:22px;'>🏛 Cemetery Record Created</h1>
                        <p style='margin:4px 0 0;opacity:.8;font-size:13px;'>{$siteName}</p>
                    </div>
                    <div style='padding:28px 32px;'>
                        <p>Dear <strong>" . htmlspecialchars($payer_name ?: 'Valued Client') . "</strong>,</p>
                        <p>A new cemetery record has been created. Payment must be settled separately at the LGU office. No penalties or interest apply.</p>
                        <table style='width:100%;border-collapse:collapse;font-size:14px;'>
                            <tr><td style='padding:8px;color:#666;'>Record Code</td><td style='font-weight:700;'>" . htmlspecialchars($record_code) . "</td></tr>
                            <tr><td style='padding:8px;color:#666;'>Deceased</td><td>" . htmlspecialchars($deceased_name) . "</td></tr>
                            <tr><td style='padding:8px;color:#666;'>Location</td><td>Block " . htmlspecialchars($block) . " &bull; Lot " . htmlspecialchars($lot) . " &bull; Layer {$layer}</td></tr>
                            <tr><td style='padding:8px;color:#666;'>Grave Type</td><td>" . htmlspecialchars($grave_type) . "</td></tr>
                            <tr><td style='padding:8px;color:#666;'>Payment Plan</td><td style='font-weight:700;'>{$modeLabel}</td></tr>
                            {$dueLine}
                            {$amountRow}
                        </table>
                    </div>
                    <div style='background:#f8fafc;padding:16px 32px;text-align:center;font-size:12px;color:#94a3b8;border-top:1px solid #e2e8f0;'>
                        &copy; " . date('Y') . " {$siteName}
                    </div>
                </div></body></html>";
                sendEmail($email, "Record Created — {$record_code} | {$siteName}", $emailBody);
            }

            if (function_exists('logAudit')) {
                logAudit(getCurrentUserId(), 'add_record',
                    "Created record {$record_code} for {$deceased_name} | Mode: {$payment_mode}"
                    . ($linked_record_id ? " | Linked to record ID {$linked_record_id}" : '')
                    . ($total_due !== null ? " | Total Due: ₱" . number_format((float)$total_due, 2) : " | Total Due: N/A (Annual Maintenance)"));
            }

            header('Location: all_records.php?success=1&new_record_id=' . $record_id);
            exit;

        } catch (Exception $e) {
            $db->rollback();
            error_log('Add record error: ' . $e->getMessage());
            $error = 'Database error: ' . $e->getMessage();
        }
    } else {
        $error = '<strong>Validation Errors:</strong><ul>' .
            implode('', array_map(fn($e) => '<li>' . htmlspecialchars($e) . '</li>', $validationErrors)) .
            '</ul>';
    }
}

// ══════════════════════════════════════════════════════════════════════
// FETCH FULLY-PAID NEW NICHE RECORDS (ACTIVE + ARCHIVED) for Rule 2 search
// Archived records are included because a client who was archived after
// full payment is still eligible to add a new Annual Maintenance entry.
// Only niche_5yr records with a Total Due qualify as the "fully paid"
// New Niche record an Annual Maintenance entry links back to.
//
// IMPORTANT: Annual Maintenance is ONE ongoing record per Niche (payments
// are added to it via Add Payment, not recreated every year). So a Niche
// record that already has an Annual Maintenance record linked to it (i.e.
// some other cemetery_records row has linked_record_id = this row's id)
// must be excluded here — otherwise staff could keep creating duplicate
// Annual Maintenance records for the same niche.
// ══════════════════════════════════════════════════════════════════════
$db->query("
    SELECT
        cr.id,
        cr.record_code,
        cr.deceased_name,
        cr.address,
        cr.date_of_death,
        cr.burial_date,
        cr.block,
        cr.lot,
        cr.layer,
        cr.grave_type,
        cr.payer_name,
        cr.payer_contact,
        cr.email,
        cr.total_due,
        cr.is_locked,
        cr.status,
        COALESCE((
            SELECT SUM(p.amount) FROM payments p
            WHERE p.record_id = cr.id AND LOWER(TRIM(p.status)) = 'confirmed'
        ), 0) AS total_paid
    FROM cemetery_records cr
    WHERE
        cr.payment_mode = 'niche_5yr'
        AND cr.total_due IS NOT NULL
        AND cr.total_due > 0
        AND (
            UPPER(TRIM(cr.status)) = 'PAID'
            OR COALESCE((
                SELECT SUM(p.amount) FROM payments p
                WHERE p.record_id = cr.id AND LOWER(TRIM(p.status)) = 'confirmed'
            ), 0) >= cr.total_due
        )
        AND NOT EXISTS (
            SELECT 1 FROM cemetery_records ar
            WHERE ar.linked_record_id = cr.id
        )
    ORDER BY cr.is_locked ASC, cr.deceased_name ASC
");
$fullyPaidRecordsRaw = $db->resultSet() ?: [];
$fullyPaidRecords    = [];
foreach ($fullyPaidRecordsRaw as $fp) {
    $fullyPaidRecords[] = [
        'id'            => (int)$fp['id'],
        'record_code'   => $fp['record_code'],
        'deceased_name' => $fp['deceased_name'],
        'address'       => $fp['address'] ?? '',
        'date_of_death' => $fp['date_of_death'] ?? '',
        'burial_date'   => $fp['burial_date'] ?? '',
        'block'         => $fp['block'] ?? '',
        'lot'           => $fp['lot'] ?? '',
        'layer'         => (int)($fp['layer'] ?? 1),
        'grave_type'    => $fp['grave_type'] ?? 'Niche',
        'payer_name'    => $fp['payer_name'] ?? '',
        'payer_contact' => $fp['payer_contact'] ?? '',
        'email'         => $fp['email'] ?? '',
        'total_due'     => floatval($fp['total_due']),
        'total_paid'    => floatval($fp['total_paid']),
        'is_locked'     => (int)$fp['is_locked'],
        'status'        => $fp['status'] ?? '',
        'location'      => trim(
            ($fp['block'] ? 'Blk ' . $fp['block'] . ' / ' : '') .
            ($fp['lot']   ? 'Lot ' . $fp['lot']   . ' / ' : '') .
            'Lyr ' . ($fp['layer'] ?? '—')
        ),
    ];
}
?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;700&display=swap" rel="stylesheet">

<style>
/* ════════════════════════════════════════════════════════════════════
   ADD RECORD — LGU Cemetery Records System
   Rule 1: New Niche (5-Yr, has Total Due) | Rule 2: Annual Maintenance (no Total Due)
   No penalty ever. Record only — payments via Add Payment.
════════════════════════════════════════════════════════════════════ */
:root {
    --ar-bg:      #f5f6fa;
    --ar-surface: #ffffff;
    --ar-border:  #e8eaf0;
    --ar-navy:    #0d1b2a;
    --ar-ink:     #1c2536;
    --ar-sub:     #64748b;
    --ar-radius:  12px;
    --ar-shadow:  0 2px 12px rgba(13,27,42,.07);
}
* { box-sizing: border-box; }
body, .ar-page { font-family: 'Sora', sans-serif; background: var(--ar-bg); }

/* PAGE HEADER */
.ar-header {
    background: linear-gradient(135deg, #0d1b2a 0%, #1e3a5f 55%, #0d2d4a 100%);
    border-radius: 16px;
    padding: 1.4rem 2rem;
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
.ar-header::before {
    content: '';
    position: absolute;
    top: -40px; right: -40px;
    width: 200px; height: 200px;
    border-radius: 50%;
    background: rgba(37,99,235,.1);
    pointer-events: none;
}
.ar-header h2 { margin: 0; font-size: 1.3rem; font-weight: 800; color: #fff; display: flex; align-items: center; gap: .5rem; }
.ar-header p  { margin: .25rem 0 0; color: rgba(255,255,255,.6); font-size: .8rem; }

.ar-btn { display: inline-flex; align-items: center; gap: .4rem; padding: .45rem 1.05rem; border-radius: 9px; font-size: .78rem; font-weight: 700; text-decoration: none; border: none; cursor: pointer; transition: all .18s; font-family: 'Sora', sans-serif; }
.ar-btn:hover { transform: translateY(-1px); text-decoration: none; }
.ar-btn-ghost  { background: rgba(255,255,255,.12); color: #fff; border: 1px solid rgba(255,255,255,.2); }
.ar-btn-ghost:hover { background: rgba(255,255,255,.22); color: #fff; }
.ar-btn-success { background: #16a34a; color: #fff; box-shadow: 0 2px 10px rgba(22,163,74,.35); }
.ar-btn-success:hover { background: #15803d; color: #fff; }

/* FORM SECTIONS */
.form-section {
    background: var(--ar-surface);
    border-radius: var(--ar-radius);
    border: 1px solid var(--ar-border);
    box-shadow: var(--ar-shadow);
    padding: 1.5rem 1.75rem;
    margin-bottom: 1.25rem;
}
.section-title {
    font-size: .92rem;
    font-weight: 800;
    color: var(--ar-ink);
    margin: 0 0 1.1rem;
    padding-bottom: .75rem;
    border-bottom: 3px solid #3b82f6;
    display: flex;
    align-items: center;
    gap: .5rem;
}

/* Force readable colors inside form sections */
.form-section label,
.form-section .form-text,
.form-section small { color: #374151 !important; }
.form-section .form-control,
.form-section .form-select {
    color: #111827 !important;
    background: #f8fafc !important;
    border: 1.5px solid #e2e8f0;
    border-radius: 8px;
    font-size: .84rem;
    padding: .45rem .8rem;
    font-family: 'Sora', sans-serif;
    transition: border-color .18s, box-shadow .18s;
}
.form-section .form-control:focus,
.form-section .form-select:focus {
    border-color: #2563eb;
    box-shadow: 0 0 0 3px rgba(37,99,235,.1);
    outline: none;
}
.form-section .form-select option { color: #111827 !important; background: #fff !important; }
.form-section .form-control::placeholder { color: #9ca3af !important; }
.form-section .input-group-text { background: #f1f5f9; border: 1.5px solid #e2e8f0; color: #64748b; font-weight: 700; }

/* ── MODE TOGGLE ─────────────────────────────────────────── */
.mode-section {
    background: linear-gradient(135deg, #fff7ed 0%, #fff 60%);
    border: 2px solid #fdba74;
    border-radius: var(--ar-radius);
    padding: 1.4rem 1.75rem;
    margin-bottom: 1.25rem;
}
.mode-section .section-title { border-bottom-color: #f97316; }

.mode-toggle-group { display: flex; gap: .75rem; margin-top: .75rem; }
.mode-toggle-btn {
    flex: 1;
    padding: 1rem 1.1rem;
    border-radius: 11px;
    border: 2px solid #e2e8f0;
    background: #fff;
    cursor: pointer;
    font-weight: 700;
    font-size: .84rem;
    color: #475569;
    transition: all .17s;
    user-select: none;
    text-align: center;
    font-family: 'Sora', sans-serif;
}
.mode-toggle-btn .mode-sub {
    display: block;
    font-size: .68rem;
    font-weight: 500;
    opacity: .7;
    margin-top: 4px;
    font-family: 'JetBrains Mono', monospace;
}
.mode-toggle-btn.active-no {
    border-color: #2563eb;
    background: #eff6ff;
    color: #1d4ed8;
    box-shadow: 0 3px 12px rgba(37,99,235,.18);
}
.mode-toggle-btn.active-yes {
    border-color: #16a34a;
    background: #f0fdf4;
    color: #166534;
    box-shadow: 0 3px 12px rgba(22,163,74,.18);
}

/* ── RULE 2 LINKED RECORD PANEL ──────────────────────────── */
.linked-panel {
    display: none;
    margin-top: 1.1rem;
    padding: 1.1rem 1.2rem;
    background: #f0fdf4;
    border: 1.5px solid #86efac;
    border-radius: 10px;
}
.linked-panel.show { display: block; }
.linked-panel label { color: #065f46 !important; font-weight: 700; font-size: .82rem; margin-bottom: .4rem; display: block; }

/* Searchable dropdown */
.sdd-wrap { position: relative; }
.sdd-input {
    width: 100%;
    padding: .5rem .9rem;
    border: 1.5px solid #86efac;
    border-radius: 8px;
    font-size: .84rem;
    font-family: 'Sora', sans-serif;
    background: #fff;
    color: #111827;
    outline: none;
    transition: border-color .18s, box-shadow .18s;
}
.sdd-input:focus { border-color: #16a34a; box-shadow: 0 0 0 3px rgba(22,163,74,.12); }
.sdd-input::placeholder { color: #94a3b8; }
.sdd-dropdown {
    display: none;
    position: absolute;
    top: calc(100% + 4px);
    left: 0; right: 0;
    z-index: 9999;
    background: #fff;
    border: 1.5px solid #d1fae5;
    border-radius: 10px;
    max-height: 320px;
    overflow-y: auto;
    box-shadow: 0 12px 36px rgba(0,0,0,.14);
}
.sdd-dropdown.show { display: block; }
.sdd-item {
    padding: .75rem 1rem;
    cursor: pointer;
    border-bottom: 1px solid #f0fdf4;
    transition: background .12s;
}
.sdd-item:last-child { border-bottom: none; }
.sdd-item:hover { background: #f0fdf4; }
.sdd-item-header { display: flex; align-items: center; gap: .5rem; margin-bottom: 2px; }
.sdd-item-name  { font-weight: 700; color: #0f172a; font-size: .85rem; }
.sdd-item-code  { font-family: 'JetBrains Mono', monospace; font-size: .72rem; color: #4f46e5; background: #eff6ff; padding: 1px 7px; border-radius: 4px; font-weight: 700; }
.sdd-item-badge { font-size: .6rem; font-weight: 700; padding: 1px 7px; border-radius: 10px; white-space: nowrap; }
.sdd-badge-archived { background: #fef9c3; color: #854d0e; border: 1px solid #fde68a; }
.sdd-badge-active   { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
.sdd-item-meta { font-size: .73rem; color: #64748b; }
.sdd-empty { padding: 1rem; text-align: center; color: #94a3b8; font-size: .8rem; }

/* Selected linked record card */
.linked-selected {
    display: none;
    margin-top: .75rem;
    padding: .85rem 1rem;
    background: #fff;
    border: 1.5px solid #16a34a;
    border-radius: 10px;
    align-items: flex-start;
    gap: .75rem;
}
.linked-selected.show { display: flex; }
.linked-selected-info { flex: 1; font-size: .82rem; color: #065f46; }
.linked-selected-info strong { color: #0f172a; }
.linked-clear-btn {
    background: #fff;
    border: 1.5px solid #fca5a5;
    color: #dc2626;
    border-radius: 7px;
    padding: .3rem .75rem;
    font-size: .72rem;
    font-weight: 700;
    cursor: pointer;
    white-space: nowrap;
    font-family: 'Sora', sans-serif;
    transition: all .15s;
    flex-shrink: 0;
}
.linked-clear-btn:hover { background: #fee2e2; }

/* Annual due preview */
.annual-due-preview {
    display: none;
    margin-top: .75rem;
    padding: .85rem 1rem;
    background: #fff7ed;
    border: 1.5px solid #fdba74;
    border-radius: 10px;
    font-size: .82rem;
    color: #7c2d12;
}
.annual-due-preview.show { display: block; }
.annual-due-preview strong { color: #92400e; }

/* Auto-fill notice */
.autofill-notice {
    display: none;
    padding: .6rem 1rem;
    background: #f0fdf4;
    border: 1.5px solid #86efac;
    border-radius: 8px;
    font-size: .78rem;
    color: #065f46;
    font-weight: 600;
    margin-bottom: .75rem;
    align-items: center;
    gap: .5rem;
}
.autofill-notice.show { display: flex; }

/* Location preview */
.location-preview {
    background: #e3f2fd;
    padding: .85rem 1.1rem;
    border-radius: 8px;
    border-left: 4px solid #2196f3;
    font-family: 'JetBrains Mono', monospace;
    font-weight: 600;
    color: #1565c0;
    font-size: .88rem;
    margin-top: .75rem;
}

/* Coverage year display */
.coverage-display {
    display: none;
    background: linear-gradient(135deg, #f0f9ff, #e0f2fe);
    border: 2px solid #38bdf8;
    border-radius: 9px;
    padding: .75rem 1rem;
    font-size: .88rem;
    font-weight: 700;
    color: #0369a1;
    text-align: center;
    margin-top: .6rem;
}
.yr-badge {
    display: inline-block;
    background: #0284c7;
    color: #fff !important;
    border-radius: 6px;
    padding: 1px 9px;
    font-size: .95rem;
    margin: 0 3px;
}

/* Amount section */
.amount-section {
    background: linear-gradient(135deg, #f0fdf4 0%, #fff 60%);
    border: 2px solid #86efac;
}
.amount-section .section-title { border-bottom-color: #22c55e; }
.amount-section.mode-annual {
    background: linear-gradient(135deg, #fdf4ff 0%, #fff 60%);
    border-color: #e9d5ff;
}
.amount-section.mode-annual .section-title { border-bottom-color: #a855f7; }

/* No-total-due notice (Annual Maintenance) */
.no-total-notice {
    display: none;
    background: #faf5ff;
    border: 1.5px solid #e9d5ff;
    border-radius: 8px;
    padding: .85rem 1.1rem;
    font-size: .82rem;
    color: #6b21a8;
}
.no-total-notice.show { display: block; }

/* Submit area */
.submit-area {
    background: var(--ar-surface);
    border-radius: var(--ar-radius);
    border: 1px solid var(--ar-border);
    box-shadow: var(--ar-shadow);
    padding: 1.25rem 1.75rem;
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: .75rem;
    flex-wrap: wrap;
    margin-bottom: 2rem;
}
.submit-btn {
    display: inline-flex;
    align-items: center;
    gap: .5rem;
    padding: .65rem 1.75rem;
    border-radius: 10px;
    font-size: .9rem;
    font-weight: 800;
    border: none;
    cursor: pointer;
    font-family: 'Sora', sans-serif;
    transition: all .18s;
}
.submit-btn:hover { transform: translateY(-2px); }
.submit-btn-primary { background: #16a34a; color: #fff; box-shadow: 0 4px 16px rgba(22,163,74,.35); }
.submit-btn-primary:hover { background: #15803d; }
.submit-btn-cancel { background: #f1f5f9; color: #475569; }
.submit-btn-cancel:hover { background: #e2e8f0; }

/* Rule info pills */
.rule-pill {
    display: inline-flex;
    align-items: center;
    gap: .35rem;
    font-size: .72rem;
    font-weight: 700;
    padding: .28rem .75rem;
    border-radius: 20px;
    white-space: nowrap;
}
.rule-1-pill { background: #eff6ff; color: #1d4ed8; border: 1.5px solid #bfdbfe; }
.rule-2-pill { background: #fce7f3; color: #86198f; border: 1.5px solid #f0abfc; }

@media (max-width: 768px) {
    .ar-header { padding: 1rem 1.2rem; }
    .form-section { padding: 1.1rem 1.1rem; }
    .mode-toggle-group { flex-direction: column; }
}
</style>

<div class="ar-page">
<div class="container-fluid px-4 py-3">

    <!-- PAGE HEADER -->
    <div class="ar-header">
        <div>
            <h2><i class="bi bi-plus-circle-fill"></i> Add New Cemetery Record</h2>
            <p>
                LGU-Compliant &nbsp;·&nbsp; Auto Control # &nbsp;·&nbsp;
                <span class="rule-1-pill">🆕 Rule 1: New Niche (5-Yr, Total Due)</span>
                &nbsp;
                <span class="rule-2-pill">🔗 Rule 2: Annual Maintenance (No Total Due)</span>
                &nbsp;·&nbsp; No Penalties &nbsp;·&nbsp; Record Only
            </p>
        </div>
        <a href="all_records.php" class="ar-btn ar-btn-ghost">
            <i class="bi bi-arrow-left"></i> Back to Records
        </a>
    </div>

    <?php if ($error): ?>
    <div class="alert alert-danger shadow-sm mb-3" style="border-radius:10px;border:none;">
        <i class="bi bi-exclamation-triangle-fill me-2"></i><?= $error ?>
    </div>
    <?php endif; ?>

    <form method="POST" novalidate class="needs-validation" id="addRecordForm">
        <?= csrfTokenField() ?>

        <!-- ══════════════════════════════════════════════════════════
             SECTION 0: RECORD TYPE — New Niche vs Annual Maintenance
        ══════════════════════════════════════════════════════════ -->
        <div class="mode-section">
            <div class="section-title" style="border-bottom-color:#f97316;">
                🔁 Record Type: New Niche, or Annual Maintenance on an existing fully-paid Niche?
            </div>
            <p style="font-size:.83rem;color:#92400e;margin-bottom:.5rem;">
                Choose <strong>Annual Maintenance</strong> if the client already has a fully-paid New Niche record (their 5-year Total Due is settled) and this is upkeep after that period. Their existing information will be loaded automatically — just update what's different.<br>
                Choose <strong>New Niche</strong> for a brand-new client with no prior record — this sets the Total Amount Due for the initial 5-year burial.
            </p>
            <div style="display:flex;gap:1rem;flex-wrap:wrap;font-size:.8rem;color:#7c2d12;margin-bottom:.5rem;">
                <span>🆕 <strong>New Niche (Rule 1):</strong> Total Amount Due is set and tracked; client may pay in full or in partial payments within 5 years.</span>
                <span>🔗 <strong>Annual Maintenance (Rule 2):</strong> No Total Amount Due — LGU accepts any amount. Monitoring is based on latest payment date: Year 1 = Notification · Year 2 = Warning · Year 3 = Overdue · 3+ yrs = Delinquent.</span>
            </div>

            <input type="hidden" name="is_existing_paid_record" id="isExistingPaidInput"
                   value="<?= htmlspecialchars($_POST['is_existing_paid_record'] ?? 'no') ?>">

            <div class="mode-toggle-group">
                <div class="mode-toggle-btn active-no" id="btnModeNo" data-mode="no">
                    🆕 New Niche — Initial 5-Year Burial
                    <span class="mode-sub">payment_mode: niche_5yr · has Total Due</span>
                </div>
                <div class="mode-toggle-btn" id="btnModeYes" data-mode="yes">
                    🔗 Annual Maintenance — After the 5-Year Period
                    <span class="mode-sub">payment_mode: annual_3yr · no Total Due</span>
                </div>
            </div>

            <!-- Rule 2: Linked record search panel -->
            <div class="linked-panel" id="linkedPanel">
                <label>
                    🔍 Search Existing Fully-Paid New Niche Record
                    <span style="color:#dc2626;">*</span>
                    <span style="font-size:.7rem;font-weight:500;color:#065f46;margin-left:.4rem;">(includes archived records)</span>
                </label>

                <div class="autofill-notice" id="autofillNotice">
                    <i class="bi bi-magic"></i>
                    Client info auto-filled from existing record. Update any details that are different for the new burial.
                </div>

                <div class="sdd-wrap">
                    <input type="text" class="sdd-input" id="linkedSearch"
                           placeholder="Type deceased name or record code (e.g. Santos, CEM-2019-0045)…"
                           autocomplete="off">
                    <div class="sdd-dropdown" id="linkedDropdown"></div>
                </div>

                <input type="hidden" name="linked_record_id" id="linkedRecordIdInput"
                       value="<?= htmlspecialchars($_POST['linked_record_id'] ?? '') ?>">

                <div class="linked-selected" id="linkedSelected">
                    <div class="linked-selected-info">
                        ✅ Linked to: <strong id="linkedSelectedLabel"></strong>
                        <div id="linkedSelectedMeta" style="font-size:.75rem;color:#64748b;margin-top:2px;"></div>
                    </div>
                    <button type="button" class="linked-clear-btn" id="linkedClear">
                        <i class="bi bi-x-lg me-1"></i> Clear
                    </button>
                </div>

                <div class="annual-due-preview" id="annualDuePreview">
                    📅 Monitoring clock starts <strong id="annualDueDateText">—</strong>
                    (1 year after the burial date entered below). No fixed Total Due — the LGU accepts any payment amount.<br>
                    <small style="opacity:.8;">No penalties ever apply. Non-payment triggers: Year 1 → Notification · Year 2 → Warning · Year 3 → Overdue · 3+ yrs → Delinquent → Columbarium Transfer.</small>
                </div>
            </div>
        </div>

        <!-- ══════════════════════════════════════════════════════════
             SECTION 1: DECEASED INFORMATION
        ══════════════════════════════════════════════════════════ -->
        <div class="form-section">
            <div class="section-title">👤 Deceased Information</div>
            <div class="row g-3">
                <div class="col-lg-8">
                    <label class="form-label fw-bold">Full Name of Deceased <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="deceased_name" id="f_deceased_name"
                           required maxlength="255"
                           value="<?= htmlspecialchars($_POST['deceased_name'] ?? '') ?>"
                           placeholder="Enter full name of deceased">
                    <div class="invalid-feedback">Deceased full name is required.</div>
                </div>
                <div class="col-lg-4">
                    <label class="form-label fw-bold">Date of Death <span class="text-danger">*</span></label>
                    <input type="date" class="form-control" name="date_of_death" id="f_date_of_death"
                           required max="<?= date('Y-m-d') ?>"
                           value="<?= htmlspecialchars($_POST['date_of_death'] ?? '') ?>">
                    <div class="invalid-feedback">Date of death is required.</div>
                </div>
                <div class="col-lg-4">
                    <label class="form-label fw-bold">Burial Date <span class="text-danger">*</span></label>
                    <input type="date" class="form-control" name="burial_date" id="f_burial_date"
                           required
                           value="<?= htmlspecialchars($_POST['burial_date'] ?? '') ?>">
                    <div class="form-text">
                        Required. Anchors the 5-year Total Due window (New Niche) or the monitoring clock (Annual Maintenance).
                    </div>
                    <div class="invalid-feedback">Burial date is required.</div>
                </div>
                <div class="col-lg-8">
                    <label class="form-label fw-bold">Address <span class="text-danger">*</span></label>
                    <textarea class="form-control" name="address" id="f_address"
                              rows="2" required maxlength="500"
                              placeholder="Complete residential address"><?= htmlspecialchars($_POST['address'] ?? '') ?></textarea>
                    <div class="invalid-feedback">Address is required.</div>
                </div>
            </div>
        </div>

        <!-- ══════════════════════════════════════════════════════════
             SECTION 2: GRAVE LOCATION
        ══════════════════════════════════════════════════════════ -->
        <div class="form-section">
            <div class="section-title">⚰️ Grave Location Details</div>
            <div class="row g-3">
                <div class="col-md-3">
                    <label class="form-label fw-bold">Grave Type <span class="text-danger">*</span></label>
                    <select class="form-select" name="grave_type" id="f_grave_type" required>
                        <option value="">— Select —</option>
                        <option value="Floor" <?= ($_POST['grave_type'] ?? '') === 'Floor' ? 'selected' : '' ?>>Floor</option>
                        <option value="Layer" <?= ($_POST['grave_type'] ?? '') === 'Layer' ? 'selected' : '' ?>>Layer</option>
                        <option value="Niche" <?= ($_POST['grave_type'] ?? '') === 'Niche' ? 'selected' : '' ?>>Niche</option>
                    </select>
                    <div class="invalid-feedback">Grave type is required.</div>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold">Block</label>
                    <input type="text" class="form-control" name="block" id="f_block"
                           maxlength="20"
                           value="<?= htmlspecialchars($_POST['block'] ?? '') ?>"
                           placeholder="e.g. 1">
                    <div class="form-text">Optional.</div>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold">Lot <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="lot" id="f_lot"
                           required maxlength="20"
                           value="<?= htmlspecialchars($_POST['lot'] ?? '') ?>"
                           placeholder="e.g. 15">
                    <div class="invalid-feedback">Lot is required.</div>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold">Layer <span class="text-danger">*</span></label>
                    <input type="number" class="form-control" name="layer" id="f_layer"
                           min="1" max="50" required
                           value="<?= htmlspecialchars($_POST['layer'] ?? '1') ?>">
                    <div class="invalid-feedback">Layer (1–50) is required.</div>
                </div>
            </div>

            <div class="location-preview" id="locationPreview">
                📍 Block [ ] · Lot [ ] · Layer [ ]
            </div>
        </div>

        <!-- ══════════════════════════════════════════════════════════
             SECTION 3: PAYER INFORMATION
        ══════════════════════════════════════════════════════════ -->
        <div class="form-section">
            <div class="section-title">🧾 Payer / Client Information</div>
            <div class="row g-3">
                <div class="col-lg-4">
                    <label class="form-label fw-bold">Payer Full Name</label>
                    <input type="text" class="form-control" name="payer_name" id="f_payer_name"
                           maxlength="255"
                           value="<?= htmlspecialchars($_POST['payer_name'] ?? '') ?>"
                           placeholder="Enter payer full name">
                </div>
                <div class="col-lg-4">
                    <label class="form-label fw-bold">Contact Number</label>
                    <input type="text" class="form-control" name="payer_contact" id="f_payer_contact"
                           maxlength="20"
                           value="<?= htmlspecialchars($_POST['payer_contact'] ?? '') ?>"
                           placeholder="09xxxxxxxxx">
                </div>
                <div class="col-lg-4">
                    <label class="form-label fw-bold">Email Address</label>
                    <input type="email" class="form-control" name="email" id="f_email"
                           maxlength="255"
                           value="<?= htmlspecialchars($_POST['email'] ?? '') ?>"
                           placeholder="example@domain.com">
                    <div class="form-text">Confirmation email will be sent on record creation.</div>
                </div>
            </div>
        </div>

        <!-- ══════════════════════════════════════════════════════════
             SECTION 4: PARTICULARS & AMOUNT DUE
             Total Amount Due only applies to New Niche (Rule 1). It is
             fully hidden and not required for Annual Maintenance (Rule 2).
        ══════════════════════════════════════════════════════════ -->
        <div class="form-section amount-section" id="amountSection">
            <div class="section-title" id="amountSectionTitle">💰 Record Particulars &amp; Amount Due</div>

            <div class="alert alert-info py-2 mb-3" style="font-size:.8rem;border-radius:8px;border:none;background:#eff6ff;color:#1d4ed8;" id="recordOnlyNotice">
                <i class="bi bi-info-circle-fill me-1"></i>
                <strong>Record Only:</strong> This sets the Total Amount Due on the record. No payment is recorded here.
                Use <strong>Add Payment</strong> on the record to enter actual payments.
                <strong>No penalties or interest ever apply (LGU policy).</strong>
            </div>

            <!-- Coverage Year Range -->
            <div class="row g-3 mb-3">
                <div class="col-12">
                    <label class="form-label fw-bold">
                        📅 Coverage Year Range
                        <span style="font-size:.7rem;font-weight:500;color:#64748b;margin-left:.35rem;">— for the particulars label only</span>
                    </label>
                </div>
                <div class="col-md-3">
                    <label class="form-label" style="font-size:.75rem;">From Year</label>
                    <input type="number" class="form-control fw-bold" name="coverage_year_from"
                           id="coverageFrom"
                           min="1900" max="<?= date('Y') + 50 ?>"
                           value="<?= htmlspecialchars($_POST['coverage_year_from'] ?? date('Y')) ?>"
                           required>
                </div>
                <div class="col-md-3">
                    <label class="form-label" style="font-size:.75rem;">To Year</label>
                    <input type="number" class="form-control fw-bold" name="coverage_year_to"
                           id="coverageTo"
                           min="1900" max="<?= date('Y') + 50 ?>"
                           value="<?= htmlspecialchars($_POST['coverage_year_to'] ?? (date('Y') + 4)) ?>"
                           required>
                </div>
                <div class="col-md-6 d-flex align-items-end">
                    <div class="coverage-display w-100" id="coverageDisplay">
                        Coverage: <span class="yr-badge" id="yrFrom"></span> –
                        <span class="yr-badge" id="yrTo"></span>
                        <div id="yrSpan" style="font-size:.72rem;margin-top:3px;color:#0369a1;"></div>
                    </div>
                </div>
            </div>

            <div class="row g-3">
                <div class="col-lg-6">
                    <label class="form-label fw-bold">Particulars (Auto-set from above)</label>
                    <input type="hidden" name="particulars" id="f_particulars" value="New Niche">
                    <input type="text" class="form-control" id="particularsDisplay" value="New Niche" readonly
                           style="background:#f1f5f9 !important;color:#374151 !important;cursor:default;">
                    <div class="form-text">Auto-assigned from grave type / record type and coverage years.</div>
                </div>
                <div class="col-lg-6" id="totalDueField">
                    <label class="form-label fw-bold">
                        Amount Due (Total Fee) <span class="text-danger" id="totalDueRequiredMark">*</span>
                    </label>
                    <div class="input-group">
                        <span class="input-group-text fw-bold">₱</span>
                        <input type="number" class="form-control" name="total_due" id="f_total_due"
                               step="0.01" min="0.01" required
                               value="<?= htmlspecialchars($_POST['total_due'] ?? '') ?>"
                               placeholder="0.00">
                        <button type="button" class="btn btn-outline-secondary" id="clearAmount"
                                style="border-radius:0 8px 8px 0;border:1.5px solid #e2e8f0;background:#f8fafc;color:#64748b;">
                            <i class="bi bi-x"></i>
                        </button>
                    </div>
                    <div class="form-text" id="amountHint">
                        New Niche plan: total niche fee payable within 5 years. Client may pay in full or in installments.
                    </div>
                </div>
                <div class="col-lg-6" id="noTotalDueField" style="display:none;">
                    <div class="no-total-notice" id="noTotalNotice">
                        <i class="bi bi-info-circle-fill me-1"></i>
                        <strong>No Total Amount Due for Annual Maintenance.</strong>
                        The LGU accepts any payment amount. No remaining balance is calculated or shown.
                        Record each payment's amount, date, OR number, and payment method via <strong>Add Payment</strong>
                        once this record is created.
                    </div>
                </div>
            </div>
        </div>

        <!-- SUBMIT -->
        <div class="submit-area">
            <a href="all_records.php" class="submit-btn submit-btn-cancel">
                <i class="bi bi-x-lg"></i> Cancel
            </a>
            <button type="button" class="submit-btn submit-btn-primary" id="btnCreate">
                <i class="bi bi-check-lg"></i> Create Record
            </button>
        </div>

    </form>
</div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {

    // ── Helpers ────────────────────────────────────────────────────────────
    const fmt   = v => '₱' + parseFloat(v || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const $      = id => document.getElementById(id);
    const qs     = sel => document.querySelector(sel);
    const fmtDt  = v => { if (!v) return '—'; const d = new Date(v.includes('T') ? v : v + 'T00:00:00'); return isNaN(d) ? v : d.toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' }); };

    // All fully-paid New Niche records (active + archived) from PHP
    const allPaidRecords = <?= json_encode($fullyPaidRecords) ?>;

    // ── DOM refs ───────────────────────────────────────────────────────────
    const isExistingInput  = $('isExistingPaidInput');
    const btnModeNo        = $('btnModeNo');
    const btnModeYes       = $('btnModeYes');
    const linkedPanel      = $('linkedPanel');
    const linkedSearch     = $('linkedSearch');
    const linkedDropdown   = $('linkedDropdown');
    const linkedIdInput    = $('linkedRecordIdInput');
    const linkedSelected   = $('linkedSelected');
    const linkedSelLabel   = $('linkedSelectedLabel');
    const linkedSelMeta    = $('linkedSelectedMeta');
    const linkedClear      = $('linkedClear');
    const annualDuePreview = $('annualDuePreview');
    const annualDueDateTxt = $('annualDueDateText');
    const autofillNotice   = $('autofillNotice');

    const fDeceased   = $('f_deceased_name');
    const fDOD        = $('f_date_of_death');
    const fBurial     = $('f_burial_date');
    const fAddress    = $('f_address');
    const fGraveType  = $('f_grave_type');
    const fBlock      = $('f_block');
    const fLot        = $('f_lot');
    const fLayer      = $('f_layer');
    const fPayerName  = $('f_payer_name');
    const fPayerContact = $('f_payer_contact');
    const fEmail      = $('f_email');
    const fTotalDue   = $('f_total_due');
    const coverageFrom = $('coverageFrom');
    const coverageTo   = $('coverageTo');
    const amountHint   = $('amountHint');
    const amountSection      = $('amountSection');
    const amountSectionTitle = $('amountSectionTitle');
    const recordOnlyNotice   = $('recordOnlyNotice');
    const totalDueField      = $('totalDueField');
    const noTotalDueField    = $('noTotalDueField');
    const totalDueRequiredMark = $('totalDueRequiredMark');

    // ── Mode Toggle ────────────────────────────────────────────────────────
    // Toggles whether Total Amount Due is shown/required (New Niche) or
    // fully hidden/not-required (Annual Maintenance).
    function setMode(mode) {
        isExistingInput.value = mode;
        if (mode === 'yes') {
            btnModeYes.classList.add('active-yes');
            btnModeNo.classList.remove('active-no');
            linkedPanel.classList.add('show');

            // Annual Maintenance: hide Total Due entirely, remove required/validation
            totalDueField.style.display = 'none';
            noTotalDueField.style.display = '';
            fTotalDue.removeAttribute('required');
            fTotalDue.value = '';
            fTotalDue.disabled = true;

            amountSection.classList.add('mode-annual');
            amountSectionTitle.textContent = '💰 Record Particulars (No Total Due — Annual Maintenance)';
            recordOnlyNotice.innerHTML = '<i class="bi bi-info-circle-fill me-1"></i>' +
                '<strong>Record Only:</strong> No Total Amount Due is stored for Annual Maintenance. ' +
                'The LGU accepts any amount. Record each payment via <strong>Add Payment</strong> after creating this record. ' +
                '<strong>No penalties or interest ever apply (LGU policy).</strong>';

            $('f_particulars').setAttribute('data-mode', 'annual');
        } else {
            btnModeNo.classList.add('active-no');
            btnModeYes.classList.remove('active-yes');
            linkedPanel.classList.remove('show');

            // New Niche: show Total Due, make it required again
            totalDueField.style.display = '';
            noTotalDueField.style.display = 'none';
            fTotalDue.setAttribute('required', 'required');
            fTotalDue.disabled = false;

            amountSection.classList.remove('mode-annual');
            amountSectionTitle.textContent = '💰 Record Particulars & Amount Due';
            recordOnlyNotice.innerHTML = '<i class="bi bi-info-circle-fill me-1"></i>' +
                '<strong>Record Only:</strong> This sets the Total Amount Due on the record. No payment is recorded here. ' +
                'Use <strong>Add Payment</strong> on the record to enter actual payments (in full or partial, within 5 years). ' +
                '<strong>No penalties or interest ever apply (LGU policy).</strong>';

            amountHint.textContent = 'New Niche plan: total niche fee payable within 5 years. Client may pay in full or in installments.';
            $('f_particulars').setAttribute('data-mode', 'niche');
            clearLinkedRecord();
        }
        updateAnnualDuePreview();
        updateParticulars();
    }

    btnModeNo.addEventListener('click',  () => setMode('no'));
    btnModeYes.addEventListener('click', () => setMode('yes'));

    // ── Searchable Dropdown ────────────────────────────────────────────────
    function renderDropdown(query) {
        const q = (query || '').trim().toLowerCase();
        let results = allPaidRecords;
        if (q.length > 0) {
            results = allPaidRecords.filter(r =>
                r.deceased_name.toLowerCase().includes(q) ||
                r.record_code.toLowerCase().includes(q) ||
                (r.payer_name || '').toLowerCase().includes(q)
            );
        }

        if (results.length === 0) {
            linkedDropdown.innerHTML = '<div class="sdd-empty">No fully-paid New Niche records found matching your search.</div>';
        } else {
            linkedDropdown.innerHTML = results.slice(0, 30).map(r => {
                const badge = r.is_locked
                    ? '<span class="sdd-item-badge sdd-badge-archived">📁 Archived</span>'
                    : '<span class="sdd-item-badge sdd-badge-active">✅ Active</span>';
                const paidInfo = fmt(r.total_paid) + ' / ' + fmt(r.total_due) + ' paid';
                return `
                <div class="sdd-item"
                     data-id="${r.id}"
                     data-deceased="${escHtml(r.deceased_name)}"
                     data-code="${escHtml(r.record_code)}"
                     data-address="${escHtml(r.address)}"
                     data-dod="${escHtml(r.date_of_death)}"
                     data-block="${escHtml(r.block)}"
                     data-lot="${escHtml(r.lot)}"
                     data-layer="${r.layer}"
                     data-grave="${escHtml(r.grave_type)}"
                     data-payer="${escHtml(r.payer_name)}"
                     data-contact="${escHtml(r.payer_contact)}"
                     data-email="${escHtml(r.email)}"
                     data-location="${escHtml(r.location)}">
                    <div class="sdd-item-header">
                        <span class="sdd-item-name">${escHtml(r.deceased_name)}</span>
                        <span class="sdd-item-code">${escHtml(r.record_code)}</span>
                        ${badge}
                    </div>
                    <div class="sdd-item-meta">
                        ${escHtml(r.location)} &bull; Payer: ${escHtml(r.payer_name || '—')} &bull; ${paidInfo}
                    </div>
                </div>`;
            }).join('');
        }
        linkedDropdown.classList.add('show');
    }

    function escHtml(s) {
        return (s || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

    linkedSearch.addEventListener('focus', () => renderDropdown(linkedSearch.value));
    linkedSearch.addEventListener('input', () => renderDropdown(linkedSearch.value));

    document.addEventListener('click', e => {
        if (!linkedDropdown.contains(e.target) && e.target !== linkedSearch) {
            linkedDropdown.classList.remove('show');
        }
    });

    linkedDropdown.addEventListener('click', e => {
        const item = e.target.closest('.sdd-item');
        if (!item) return;

        const id       = item.dataset.id;
        const deceased = item.dataset.deceased;
        const code     = item.dataset.code;
        const location = item.dataset.location;
        const payer    = item.dataset.payer;

        // Set hidden record ID
        linkedIdInput.value = id;

        // Show selected card
        linkedSelLabel.textContent = deceased + ' (' + code + ')';
        linkedSelMeta.textContent  = location + (payer ? ' · Payer: ' + payer : '');
        linkedSelected.classList.add('show');
        linkedSearch.value = deceased + ' — ' + code;
        linkedDropdown.classList.remove('show');

        // ── AUTO-FILL FORM FIELDS ─────────────────────────────────────────
        // Fill all fields from the existing record. Admin can then edit
        // anything that's different for the new burial.
        if (item.dataset.deceased)  fDeceased.value  = item.dataset.deceased;
        if (item.dataset.dod)       fDOD.value       = item.dataset.dod;
        if (item.dataset.address)   fAddress.value   = item.dataset.address;
        if (item.dataset.grave)     {
            fGraveType.value = item.dataset.grave;
            updateParticulars();
        }
        if (item.dataset.block)     fBlock.value     = item.dataset.block;
        if (item.dataset.lot)       fLot.value       = item.dataset.lot;
        if (item.dataset.layer)     fLayer.value     = item.dataset.layer;
        if (item.dataset.payer)     fPayerName.value = item.dataset.payer;
        if (item.dataset.contact)   fPayerContact.value = item.dataset.contact;
        if (item.dataset.email)     fEmail.value     = item.dataset.email;

        // Show autofill notice and scroll to it
        autofillNotice.classList.add('show');
        setTimeout(() => fDeceased.scrollIntoView({ behavior: 'smooth', block: 'center' }), 150);

        updateLocationPreview();
        updateAnnualDuePreview();
    });

    // Clear linked record
    function clearLinkedRecord() {
        linkedIdInput.value = '';
        linkedSelected.classList.remove('show');
        linkedSelLabel.textContent = '';
        linkedSelMeta.textContent  = '';
        linkedSearch.value = '';
        annualDuePreview.classList.remove('show');
        autofillNotice.classList.remove('show');
    }

    linkedClear.addEventListener('click', () => {
        clearLinkedRecord();
        linkedSearch.focus();
    });

    // ── Annual Due / Monitoring Clock Preview ──────────────────────────────
    function updateAnnualDuePreview() {
        if (isExistingInput.value === 'yes' && fBurial.value) {
            const d = new Date(fBurial.value + 'T00:00:00');
            d.setFullYear(d.getFullYear() + 1);
            annualDueDateTxt.textContent = d.toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' });
            annualDuePreview.classList.add('show');
        } else {
            annualDuePreview.classList.remove('show');
        }
    }
    fBurial.addEventListener('change', updateAnnualDuePreview);

    // ── Location Preview ───────────────────────────────────────────────────
    function updateLocationPreview() {
        const block = fBlock.value.trim();
        const lot   = fLot.value.trim();
        const layer = fLayer.value.trim();
        $('locationPreview').textContent =
            '📍 Block ' + (block || '[ ]') + ' · Lot ' + (lot || '[ ]') + ' · Layer ' + (layer || '[ ]');
    }
    [fBlock, fLot, fLayer].forEach(el => el.addEventListener('input', updateLocationPreview));

    // ── Coverage Year Display ──────────────────────────────────────────────
    function updateCoverageDisplay() {
        const from = parseInt(coverageFrom.value) || 0;
        const to   = parseInt(coverageTo.value)   || 0;
        if (from && to) {
            $('yrFrom').textContent = from;
            $('yrTo').textContent   = to;
            const span = (to - from) + 1;
            $('yrSpan').textContent = span + ' year' + (span !== 1 ? 's' : '') + ' of coverage';
            $('coverageDisplay').style.display = 'block';
        } else {
            $('coverageDisplay').style.display = 'none';
        }
        updateParticulars();
    }
    coverageFrom.addEventListener('input', updateCoverageDisplay);
    coverageTo.addEventListener('input',   updateCoverageDisplay);

    // ── Particulars ────────────────────────────────────────────────────────
    // Annual Maintenance never mentions a "Total Fee" in its particulars —
    // it's an upkeep label, not a Total Due description.
    function updateParticulars() {
        const from = coverageFrom.value || '—';
        const to   = coverageTo.value   || '—';
        let label;
        if (isExistingInput.value === 'yes') {
            label = 'Annual Maintenance (' + from + '-' + to + ')';
        } else {
            const gt = fGraveType.value || 'Niche';
            label = 'New ' + gt + ' (' + from + '-' + to + ')';
        }
        $('f_particulars').value      = label;
        $('particularsDisplay').value = label;
    }
    fGraveType.addEventListener('change', updateParticulars);

    $('clearAmount').addEventListener('click', () => { fTotalDue.value = ''; fTotalDue.focus(); });

    // ── Create Record Button ───────────────────────────────────────────────
    $('btnCreate').addEventListener('click', function () {
        const form = $('addRecordForm');

        // Validate Rule 2 link
        if (isExistingInput.value === 'yes' && !linkedIdInput.value) {
            if (typeof Swal !== 'undefined') {
                Swal.fire({ title: 'Linked Record Required', text: 'Please search and select the existing fully-paid New Niche record.', icon: 'warning' });
            } else {
                alert('Please search and select the existing fully-paid New Niche record.');
            }
            linkedSearch.focus();
            return;
        }

        if (!form.checkValidity()) {
            form.classList.add('was-validated');
            const first = form.querySelector(':invalid');
            if (first) { first.scrollIntoView({ behavior: 'smooth', block: 'center' }); first.focus(); }
            return;
        }

        const isAnnual  = isExistingInput.value === 'yes';
        const base      = isAnnual ? null : (parseFloat(fTotalDue.value) || 0);
        const deceased  = fDeceased.value || '—';
        const block     = fBlock.value || '—';
        const lot       = fLot.value || '—';
        const modeText  = isAnnual
            ? 'Annual Maintenance (no fixed Total Due — LGU accepts any amount)'
            : 'New Niche — 5-Yr Total Due (full or partial payments)';
        const amountLine = isAnnual
            ? 'Total Due: <strong style="color:#6b21a8;">N/A (Annual Maintenance)</strong>'
            : 'Total Due: <strong style="color:#1e40af;">' + fmt(base) + '</strong>';

        if (typeof Swal !== 'undefined') {
            Swal.fire({
                title: 'Create Cemetery Record?',
                html:
                    'Deceased: <strong>' + deceased + '</strong><br>' +
                    'Location: Block ' + block + ' · Lot ' + lot + '<br>' +
                    'Grave Type: <strong>' + (fGraveType.value || '—') + '</strong><br>' +
                    'Record Type: <strong style="color:#7c2d12;">' + modeText + '</strong><br>' +
                    amountLine + '<br>' +
                    '<hr><small class="text-muted">No payments recorded here. Use <strong>Add Payment</strong> on the record. No penalties ever apply.</small>',
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: '✅ Yes, Create Record',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#16a34a',
                cancelButtonColor: '#6c757d',
            }).then(result => {
                if (result.isConfirmed) {
                    Swal.fire({ title: 'Creating record…', text: 'Please wait.', allowOutsideClick: false, allowEscapeKey: false, didOpen: () => Swal.showLoading() });
                    form.submit();
                }
            });
        } else {
            if (confirm('Create this cemetery record?\n\nDeceased: ' + deceased + '\nRecord Type: ' + modeText)) {
                form.submit();
            }
        }
    });

    // ── Init ───────────────────────────────────────────────────────────────
    setMode(isExistingInput.value === 'yes' ? 'yes' : 'no');
    updateLocationPreview();
    updateCoverageDisplay();
});
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>