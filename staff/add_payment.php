<?php


require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

// ── STAFF ACCESS ONLY ──────────────────────────────────────────────────
// Mirrors requireAdmin() in the admin version of this page. If your
// functions.php uses a different name (e.g. requireRole('staff')),
// swap the line below accordingly.
requireStaff();

$pageTitle       = 'Submit Payment for Verification';
$pageDescription = 'Staff walk-in payment entry | Single OR# | Single payment type | Requires admin verification';

global $db;

$ALL_PARTICULARS = ['New Niche', 'Maintenance Fee', 'Exhume'];

// Display labels shown to staff (internal DB values are unchanged)
$TYPE_LABELS = [
    'New Niche'       => '5-Year Burial Payment',
    'Maintenance Fee' => '3-Year Annual Payment',
    'Exhume'          => 'Exhume Payment',
];

// ══════════════════════════════════════════════════════════════════════
// LGU POLICY CONSTANTS + SHARED MONITORING ENGINE
// (identical to add_payment.php / payments_history.php / records.php —
// keep in sync)
// ══════════════════════════════════════════════════════════════════════
if (!defined('LGU_NICHE_5YR_YEARS'))      define('LGU_NICHE_5YR_YEARS', 5);
if (!defined('LGU_ANNUAL_NOTIFY_YEARS'))  define('LGU_ANNUAL_NOTIFY_YEARS', 1);
if (!defined('LGU_ANNUAL_WARNING_YEARS')) define('LGU_ANNUAL_WARNING_YEARS', 2);
if (!defined('LGU_ANNUAL_OVERDUE_YEARS')) define('LGU_ANNUAL_OVERDUE_YEARS', 3);

if (!function_exists('lguComputeMonitoring')) {
    function lguComputeMonitoring(array $rec): array {
        $mode = $rec['payment_mode'] ?? 'niche_5yr';
        $out = [
            'monitoring_status' => 'active',
            'payment_mode'      => $mode,
            'anchor_label'      => '',
            'anchor_date'       => '',
            'threshold_date'    => '',
            'days_to_threshold' => null,
            'years_overdue'     => 0.0,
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
                else                                              $out['monitoring_status'] = 'delinquent';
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

$error     = '';
$success   = '';
$record    = null;
$recordId  = (int)($_GET['record_id'] ?? 0);
$submitted = isset($_GET['submitted']) && $_GET['submitted'] === '1';
$submittedOr = sanitize($_GET['or'] ?? '');

// ─────────────────────────────────────────────────────────────────────────
// 1. LOAD RECORD + COMPUTE PER-TYPE BALANCES + MONITORING STATUS
//    (balances are computed strictly from CONFIRMED payments — pending
//    submissions, whether from this staff account or others, never move
//    the balance until an admin verifies them)
// ─────────────────────────────────────────────────────────────────────────
if ($recordId > 0) {
    $db->query("SELECT * FROM cemetery_records WHERE id = :id");
    $db->bind(':id', $recordId);
    $record = $db->single();

    if (!$record) {
        $error = 'Record not found. Please select a valid record.';
    } else {

        $db->query("
            SELECT
                COALESCE(SUM(CASE WHEN particulars = 'New Niche'       THEN amount ELSE 0 END), 0) AS niche_paid,
                COALESCE(SUM(CASE WHEN particulars = 'Maintenance Fee' THEN amount ELSE 0 END), 0) AS maintenance_paid,
                COALESCE(SUM(CASE WHEN particulars = 'Exhume'          THEN amount ELSE 0 END), 0) AS exhume_paid
            FROM payments
            WHERE record_id = :id AND status = 'confirmed'
        ");
        $db->bind(':id', $recordId);
        $typePaid = $db->single();

        $record['niche_paid']       = floatval($typePaid['niche_paid']       ?? 0);
        $record['maintenance_paid'] = floatval($typePaid['maintenance_paid'] ?? 0);
        $record['exhume_paid']      = floatval($typePaid['exhume_paid']      ?? 0);

        // ── Total Due is ONLY the DB column — staff never type a total
        //    due on this form. ──
        $record['niche_due']       = floatval($record['total_due']       ?? 0);
        $record['maintenance_due'] = floatval($record['maintenance_due'] ?? 0);
        $record['exhume_due']      = floatval($record['exhume_due']      ?? 0);

        $record['niche_balance']       = ($record['niche_due'] > 0)
            ? max(0, $record['niche_due']       - $record['niche_paid'])       : 0;
        $record['maintenance_balance'] = ($record['maintenance_due'] > 0)
            ? max(0, $record['maintenance_due'] - $record['maintenance_paid']) : 0;
        $record['exhume_balance']      = ($record['exhume_due'] > 0)
            ? max(0, $record['exhume_due']      - $record['exhume_paid'])      : 0;

        // ── 5-Year Burial Payment requires a contract amount already on
        //    file (set up via Records Management). Staff never type one
        //    in here. ──
        $record['niche_due_not_set'] = ($record['niche_due'] <= 0);

        // ── EXHUME / LEASE EXPIRY (informational only) ──
        $exhumNotice = false;
        $leaseExpiry = null;
        $overdueMaintYears = 0;
        $burialDate = $record['burial_date'] ?? null;

        if ($burialDate && ($record['payment_mode'] ?? 'niche_5yr') === 'niche_5yr') {
            $leaseExpiry = date('Y-m-d', strtotime($burialDate . ' +5 years'));
            if ($leaseExpiry < date('Y-m-d')) {
                $expiryYear  = (int)date('Y', strtotime($leaseExpiry));
                $currentYear = (int)date('Y');
                $db->query("
                    SELECT DISTINCT coverage_year FROM payments
                    WHERE record_id = :id AND particulars = 'Maintenance Fee' AND status = 'confirmed'
                ");
                $db->bind(':id', $recordId);
                $rows = $db->resultSet() ?? [];
                $paidMaintYears = [];
                foreach ($rows as $row) {
                    if (!empty($row['coverage_year'])) {
                        $yr = (int)explode('-', $row['coverage_year'])[0];
                        if ($yr > 1900) $paidMaintYears[] = $yr;
                    }
                }
                for ($y = $expiryYear; $y < $currentYear; $y++) {
                    if (!in_array($y, $paidMaintYears)) $overdueMaintYears++;
                }
                if ($overdueMaintYears >= 3) $exhumNotice = true;
            }
        }
        if (($record['status'] ?? '') === 'FOR_PULLOUT') $exhumNotice = true;
        if ($record['exhume_due'] > 0)                   $exhumNotice = true;

        $record['exhume_fully_paid'] = (
            $record['exhume_due'] > 0 &&
            $record['exhume_balance'] <= 0 &&
            $record['exhume_paid'] > 0
        );

        $record['lease_expiry']        = $leaseExpiry;
        $record['overdue_maint_years'] = $overdueMaintYears;
        $record['exhum_notice']        = $exhumNotice;

        // Exhume is always available/checkable — only hidden once fully paid.
        $record['show_exhume'] = !$record['exhume_fully_paid'];

        $nicheFullyPaid = ($record['niche_due'] > 0 && $record['niche_balance'] <= 0);
        $record['niche_fully_paid'] = $nicheFullyPaid;

        // New Niche checkbox is enabled only when a contract amount exists
        // AND it isn't already fully paid.
        $record['allow_new_niche_renewal'] = !$nicheFullyPaid && !$record['niche_due_not_set'];

        // ─────────────────────────────────────────────────────────────
        // SHARED LGU MONITORING ENGINE
        // ─────────────────────────────────────────────────────────────
        $monRecForEngine = [
            'payment_mode'    => $record['payment_mode'] ?? 'niche_5yr',
            'annual_due_date' => $record['annual_due_date'] ?? null,
            'burial_date'     => $burialDate,
            'niche_due'       => $record['niche_due'],
            'total_paid'      => $record['niche_paid'],
        ];
        $mon = lguComputeMonitoring($monRecForEngine);
        $record['monitoring_status'] = $mon['monitoring_status'];
        $record['anchor_label']      = $mon['anchor_label'];
        $record['anchor_date']       = $mon['anchor_date'];
        $record['threshold_date']    = $mon['threshold_date'];
        $record['days_to_threshold'] = $mon['days_to_threshold'];
        $record['years_overdue']     = $mon['years_overdue'];

        $monitorMeta = [
            'active' => [
                'icon' => '🟢', 'title' => 'ACTIVE — Payments Up To Date', 'class' => 'monitor-active',
                'msg'  => 'This record has no overdue balances. All payments are current. No action required.',
            ],
            'paid' => [
                'icon' => '✅', 'title' => 'NICHE FULLY SETTLED', 'class' => 'monitor-active',
                'msg'  => 'Niche fee is fully paid. To start a new burial under this client, coordinate with an admin via Records Management.',
            ],
            'notification' => [
                'icon' => '🟡', 'title' => 'NOTIFICATION — Year 1 Unpaid', 'class' => 'monitor-due',
                'msg'  => 'Annual payment is now due (Year 1 unpaid). No penalties apply — friendly reminder stage.',
            ],
            'warning' => [
                'icon' => '🟠', 'title' => 'WARNING — Year 2 Unpaid', 'class' => 'monitor-delinquent',
                'msg'  => 'Annual payment has been unpaid for 2 years. Please advise the client to settle soon. No penalties apply.',
            ],
            'overdue' => [
                'icon' => '🔴', 'title' => 'OVERDUE — Year 3 Unpaid', 'class' => 'monitor-delinquent',
                'msg'  => 'Annual payment overdue for the 3rd year. Final notice before Delinquent status. No penalties apply.',
            ],
            'delinquent' => [
                'icon' => '⚫', 'title' => 'DELINQUENT — Pending Admin Review', 'class' => 'monitor-pullout',
                'msg'  => $record['payment_mode'] === 'annual_3yr'
                    ? '3 years annual payment unpaid (Rule 2). This record needs Admin Review before further action.'
                    : '5 years with zero confirmed payment since burial (Rule 1). This record needs Admin Review before further action.',
            ],
        ];
        $mm = $monitorMeta[$record['monitoring_status']] ?? $monitorMeta['active'];
        $record['monitor_notification'] = ($record['monitoring_status'] === 'active') ? null : [
            'type'    => $record['monitoring_status'],
            'icon'    => $mm['icon'],
            'title'   => $mm['title'],
            'message' => $mm['msg'],
            'class'   => $mm['class'],
        ];
        $record['monitor_status'] = strtoupper($record['monitoring_status']);

        // ── Build ALLOWED payment types for the radio options ─────────
        $allowedParticulars = [];
        if (!$nicheFullyPaid) $allowedParticulars[] = 'New Niche';
        $allowedParticulars[] = 'Maintenance Fee';
        if (!$record['exhume_fully_paid']) $allowedParticulars[] = 'Exhume';
        $record['allowed_particulars'] = $allowedParticulars;

        $locParts = [];
        if (!empty($record['block']))      $locParts[] = 'Block ' . $record['block'];
        if (!empty($record['lot']))        $locParts[] = 'Lot '   . $record['lot'];
        if (!empty($record['grave_type'])) $locParts[] = $record['grave_type'];
        $record['location_display'] = implode(' • ', $locParts) ?: '—';

        // ── Pending submissions already on file for this record ────────
        // (own or other staff) — shown so staff don't duplicate a
        // submission while it's awaiting admin verification.
        $db->query("
            SELECT or_number, particulars, amount, coverage_year, created_at
            FROM payments
            WHERE record_id = :id AND status = 'pending'
            ORDER BY created_at DESC
        ");
        $db->bind(':id', $recordId);
        $record['pending_submissions'] = $db->resultSet() ?: [];
    }
} else {
    $error = 'No record ID provided.';
}

// ─────────────────────────────────────────────────────────────────────────
// 2. PROCESS POST — SINGLE PAYMENT TYPE, SINGLE SHARED OR#, SYSTEM-COMPUTED
//    DUES. Inserted as status = 'pending' — an admin must verify it on
//    Verify Payments before it counts toward the record's balance or
//    triggers any downstream effects (annual due date advance, exhume fee
//    setup, record locking, status changes, receipts).
// ─────────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $record) {
    validateCsrfToken();

    $paymentType  = sanitize($_POST['payment_type'] ?? '');
    $checkedTypes = in_array($paymentType, $ALL_PARTICULARS, true) ? [$paymentType] : [];

    $payer_name       = sanitize($_POST['payer_name']      ?? $record['payer_name'] ?? '');
    $payer_contact    = sanitize($_POST['payer_contact']   ?? $record['payer_contact'] ?? '');
    $manual_or_number = sanitize($_POST['manual_or_number'] ?? '');
    $date_paid        = sanitize($_POST['date_paid']       ?? date('Y-m-d'));
    $remarks          = sanitize($_POST['remarks']         ?? '');

    // Amount is the ONLY figure staff enters for the payment. Total Due /
    // balances are always computed server-side from record data.
    $amountByType = $_POST['amount'] ?? [];

    $validationErrors = [];

    if (empty($payer_name)) $validationErrors[] = 'Payer name is required.';
    if (empty($checkedTypes)) $validationErrors[] = 'Please select a payment type.';

    foreach ($checkedTypes as $t) {
        if (!in_array($t, $record['allowed_particulars'] ?? $ALL_PARTICULARS)) {
            $validationErrors[] = "{$TYPE_LABELS[$t]} is not available for this record.";
        }
    }
    if ($record['exhume_fully_paid'] && in_array('Exhume', $checkedTypes)) {
        $validationErrors[] = 'Exhume Payment is not available for this record (already fully paid).';
    }
    if (in_array('New Niche', $checkedTypes)) {
        if ($record['niche_due_not_set']) {
            $validationErrors[] = '5-Year Burial Payment: contract amount is not set up on this record yet. Ask an admin to set it up in Records Management first.';
        } elseif ($record['niche_fully_paid']) {
            $validationErrors[] = '5-Year Burial Payment is already fully settled for this record.';
        }
    }

    if (empty($date_paid) || !DateTime::createFromFormat('Y-m-d', $date_paid)) {
        $validationErrors[] = 'Invalid payment date.';
    } elseif ($date_paid > date('Y-m-d')) {
        $validationErrors[] = 'Payment date cannot be in the future.';
    }

    // ── OR Number is REQUIRED and MANUAL — no auto-generation ──────
    if (empty($manual_or_number)) {
        $validationErrors[] = 'OR Number is required. Please enter the official receipt number manually.';
    } elseif (!preg_match('/^OR-\d{8}-\d{4}$/', $manual_or_number)) {
        $validationErrors[] = 'OR Number must follow the format OR-YYYYMMDD-XXXX (e.g. OR-20260701-1234).';
    }

    // Per-type validated payload — total_due/coverage are all computed here,
    // never taken from client input.
    $lineItems = [];
    $currentYear = (int)date('Y');

    if (empty($validationErrors)) {
        foreach ($checkedTypes as $type) {
            $amount = floatval($amountByType[$type] ?? 0);

            if ($amount <= 0) { $validationErrors[] = "{$TYPE_LABELS[$type]}: Amount Paying Now must be greater than 0."; continue; }

            if ($type === 'New Niche') {
                $totalDue    = floatval($record['niche_due'] ?? 0);
                $alreadyPaid = $record['niche_paid'];
                $trueBalance = max(0, $totalDue - $alreadyPaid);

                if ($totalDue <= 0) {
                    $validationErrors[] = '5-Year Burial Payment: contract amount is not set up on this record.';
                    continue;
                }
                if ($trueBalance <= 0) {
                    $validationErrors[] = '5-Year Burial Payment is already fully settled for this record.';
                    continue;
                }
                if (($amount - $trueBalance) > 0.005) {
                    $validationErrors[] = '5-Year Burial Payment: Amount Paying Now (₱' . number_format($amount, 2)
                        . ') cannot exceed the remaining balance (₱' . number_format($trueBalance, 2) . ').';
                    continue;
                }

                $coverageFrom = $currentYear;
                $coverageTo   = $currentYear + (LGU_NICHE_5YR_YEARS - 1);

                $lineItems[] = [
                    'type'           => $type,
                    'amount'         => $amount,
                    'balance_before' => $trueBalance,
                    'balance_after'  => max(0, $trueBalance - $amount),
                    'coverage_range' => $coverageFrom . '-' . $coverageTo,
                ];

            } elseif ($type === 'Maintenance Fee') {
                $coverageFrom = $currentYear;
                $coverageTo   = $currentYear;

                // Block duplicates against BOTH confirmed and pending, so
                // staff can't queue two submissions for the same year.
                $db->query("
                    SELECT id FROM payments
                    WHERE record_id = :rid AND particulars = 'Maintenance Fee'
                      AND coverage_year = :yr AND status IN ('confirmed','pending') LIMIT 1
                ");
                $db->bind(':rid', $recordId);
                $db->bind(':yr',  $coverageFrom . '-' . $coverageTo);
                if ($db->single()) {
                    $validationErrors[] = "3-Year Annual Payment for {$coverageFrom} has already been recorded or is pending verification for this record.";
                    continue;
                }

                $lineItems[] = [
                    'type'           => $type,
                    'amount'         => $amount,
                    'balance_before' => $record['maintenance_balance'],
                    'balance_after'  => 0,
                    'coverage_range' => $coverageFrom . '-' . $coverageTo,
                ];

            } elseif ($type === 'Exhume') {
                $existingDue = floatval($record['exhume_due'] ?? 0);
                $alreadyPaid = $record['exhume_paid'];
                $coverageFrom = $currentYear;
                $coverageTo   = $currentYear;

                if ($existingDue > 0) {
                    $trueBalance = max(0, $existingDue - $alreadyPaid);
                    if ($trueBalance <= 0) {
                        $validationErrors[] = 'Exhume Payment is already fully paid for this record.';
                        continue;
                    }
                    if (($amount - $trueBalance) > 0.005) {
                        $validationErrors[] = 'Exhume Payment: Amount Paying Now (₱' . number_format($amount, 2)
                            . ') cannot exceed the remaining balance (₱' . number_format($trueBalance, 2) . ').';
                        continue;
                    }
                    $lineItems[] = [
                        'type'           => $type,
                        'amount'         => $amount,
                        'balance_before' => $trueBalance,
                        'balance_after'  => max(0, $trueBalance - $amount),
                        'coverage_range' => $coverageFrom . '-' . $coverageTo,
                    ];
                } else {
                    // No fixed fee on file yet — this submission proposes
                    // one. The exhume_due column itself is only set by the
                    // admin's verification step, never here.
                    $lineItems[] = [
                        'type'           => $type,
                        'amount'         => $amount,
                        'balance_before' => $amount,
                        'balance_after'  => 0,
                        'coverage_range' => $coverageFrom . '-' . $coverageTo,
                    ];
                }
            }
        }
    }

    if (empty($validationErrors) && empty($lineItems)) {
        $validationErrors[] = 'No valid payment line to record.';
    }

    if (empty($validationErrors)) {
        try {
            $db->beginTransaction();

            // ── ONE shared, MANUALLY ENTERED OR# for this whole submission ──
            $or_number = $manual_or_number;

            $db->query("SELECT id FROM payments WHERE or_number = :or_number AND record_id != :record_id");
            $db->bind(':or_number', $or_number);
            $db->bind(':record_id', $recordId);
            if ($db->single()) {
                throw new Exception("OR Number {$or_number} is already used on another record. Please enter a different OR Number.");
            }

            $due_date = date('Y-m-d', strtotime($date_paid . ' +1 year'));
            $userId   = getCurrentUserId() ?: 1;
            $paymentIds = [];
            $grandTotal = 0;

            foreach ($lineItems as $li) {
                // Status is 'pending' — nothing here touches
                // cemetery_records (balances, due dates, locks, exhume_due,
                // status) until an admin verifies it on Verify Payments.
                $db->query("
                    INSERT INTO payments (
                        record_id, or_number, payer_name, payer_contact,
                        amount, balance_before, balance_after,
                        date_paid, coverage_year, due_date,
                        status, particulars, remarks,
                        created_by, created_at
                    ) VALUES (
                        :record_id, :or_number, :payer_name, :payer_contact,
                        :amount, :balance_before, :balance_after,
                        :date_paid, :coverage_year, :due_date,
                        'pending', :particulars, :remarks,
                        :user_id, NOW()
                    )
                ");
                $db->bind(':record_id',      $recordId);
                $db->bind(':or_number',      $or_number);
                $db->bind(':payer_name',     $payer_name);
                $db->bind(':payer_contact',  $payer_contact ?: null);
                $db->bind(':amount',         $li['amount']);
                $db->bind(':balance_before', $li['balance_before']);
                $db->bind(':balance_after',  $li['balance_after']);
                $db->bind(':date_paid',      $date_paid);
                $db->bind(':coverage_year',  $li['coverage_range']);
                $db->bind(':due_date',       $due_date);
                $db->bind(':particulars',    $li['type']);
                $db->bind(':remarks',        $remarks ?: null);
                $db->bind(':user_id',        $userId);
                $db->execute();
                $paymentIds[] = $db->lastInsertId();
                $grandTotal  += $li['amount'];
            }

            $db->commit();

            $typesLabel = implode(', ', array_map(fn($li) => $TYPE_LABELS[$li['type']] ?? $li['type'], $lineItems));
            if (function_exists('logAudit')) {
                logAudit($userId, 'submit_payment_pending',
                    "Submitted payment OR#{$or_number} for record #{$recordId} ({$typesLabel}) — Total ₱"
                    . number_format($grandTotal, 2) . " — awaiting admin verification");
            }

            header('Location: ../staff/add_payment.php?record_id=' . $recordId . '&submitted=1&or=' . urlencode($or_number));
            exit;

        } catch (Exception $e) {
            $db->rollback();
            $error = 'Database error: ' . $e->getMessage();
            error_log('Staff submit payment error: ' . $e->getMessage());
        }
    } else {
        $error = '<strong>Validation Errors:</strong><ul>'
            . implode('', array_map(fn($e) => '<li>' . htmlspecialchars($e) . '</li>', $validationErrors))
            . '</ul>';
    }
}
?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600;700;800&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<style>
:root {
    --clr-bg:#f0f2f7; --clr-surface:#fff; --clr-border:#e4e8f0; --clr-text:#1a1f36; --clr-sub:#5a6072;
    --clr-blue:#2563eb; --clr-green:#059669; --clr-amber:#d97706; --clr-red:#dc2626; --clr-purple:#7c3aed; --clr-navy:#0f172a;
    --radius-lg:16px; --radius-md:10px; --shadow-sm:0 1px 4px rgba(0,0,0,.06); --shadow-md:0 4px 18px rgba(0,0,0,.08); --shadow-lg:0 8px 32px rgba(0,0,0,.12);
}
* { box-sizing:border-box; }
body { font-family:'DM Sans',sans-serif; background:var(--clr-bg); color:var(--clr-text); }

.ap-header { background:linear-gradient(135deg,#0f172a 0,#3b2f6e 50%,#7c3aed 100%); border-radius:var(--radius-lg); padding:1.5rem 2rem; margin-bottom:1.5rem; color:#fff; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:1rem; box-shadow:0 4px 24px rgba(76,29,149,.25); }
.ap-header h2 { margin:0; font-size:1.5rem; font-weight:800; color:#fff; }
.ap-header h2 small { font-size:.85rem; opacity:.75; font-weight:400; }
.ap-header .record-badge { background:rgba(255,255,255,.12); border:1px solid rgba(255,255,255,.2); border-radius:8px; padding:.35rem .9rem; font-size:.8rem; font-weight:600; }

.pending-flow-banner { background:#faf5ff; border:1.5px solid #d8b4fe; border-radius:var(--radius-md); padding:1rem 1.25rem; margin-bottom:1.25rem; display:flex; align-items:flex-start; gap:1rem; color:#581c87; }
.pending-flow-banner .mb-icon { font-size:1.6rem; flex-shrink:0; line-height:1; }
.pending-flow-banner .mb-title { font-weight:800; font-size:.9rem; margin-bottom:.25rem; }
.pending-flow-banner .mb-msg { font-size:.83rem; line-height:1.6; }

.monitor-banner { border-radius:var(--radius-md); padding:1rem 1.25rem; margin-bottom:1.25rem; display:flex; align-items:flex-start; gap:1rem; }
.monitor-banner .mb-icon { font-size:1.8rem; flex-shrink:0; line-height:1; }
.monitor-banner .mb-title { font-weight:800; font-size:.95rem; margin-bottom:.25rem; }
.monitor-banner .mb-msg { font-size:.85rem; line-height:1.6; }
.monitor-active { background:#ecfdf5; border:1.5px solid #6ee7b7; color:#065f46; }
.monitor-due { background:#fffbeb; border:1.5px solid #fcd34d; color:#78350f; }
.monitor-delinquent { background:#fef2f2; border:1.5px solid #fca5a5; color:#7f1d1d; }
.monitor-pullout { background:#0f172a; border:1.5px solid #334155; color:#f1f5f9; animation:pulse-dark 2s infinite; }
@keyframes pulse-dark { 0%,100%{border-color:#334155} 50%{border-color:#ef4444} }

.success-banner { background:#f0fdf4; border:1.5px solid #86efac; border-radius:var(--radius-md); padding:1.1rem 1.25rem; margin-bottom:1.25rem; display:flex; align-items:flex-start; gap:1rem; color:#14532d; }
.success-banner .mb-icon { font-size:1.8rem; }
.success-banner .mb-title { font-weight:800; font-size:.95rem; margin-bottom:.25rem; }
.success-banner .mb-msg { font-size:.85rem; line-height:1.6; }

.pending-list-box { background:#fffaf0; border:1.5px solid #fde68a; border-radius:var(--radius-md); padding:1rem 1.25rem; margin-bottom:1.25rem; }
.pending-list-box .plb-title { font-weight:800; font-size:.85rem; color:#92400e; margin-bottom:.6rem; display:flex; align-items:center; gap:.5rem; }
.plb-row { display:flex; align-items:center; justify-content:space-between; padding:.4rem 0; border-bottom:1px dashed #fde68a; font-size:.8rem; color:#78350f; }
.plb-row:last-child { border-bottom:none; }
.plb-or { font-family:'DM Mono',monospace; font-weight:700; }
.plb-pill { background:#fef3c7; color:#92400e; font-size:.65rem; font-weight:700; padding:.15em .6em; border-radius:6px; }

.record-card { background:var(--clr-surface); border-radius:var(--radius-lg); border:1px solid var(--clr-border); box-shadow:var(--shadow-md); margin-bottom:1.5rem; overflow:hidden; }
.record-card-header { background:linear-gradient(90deg,#0f172a,#3b2f6e); padding:.9rem 1.5rem; color:#fff; display:flex; align-items:center; gap:.75rem; }
.record-card-header h5 { margin:0; font-size:1rem; font-weight:700; }
.record-card-body { padding:1.25rem 1.5rem; }
.detail-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(180px,1fr)); gap:.5rem 1.5rem; margin-bottom:1.25rem; }
.detail-label { font-size:.7rem; text-transform:uppercase; letter-spacing:.06em; color:var(--clr-sub); font-weight:600; margin-bottom:2px; }
.detail-value { font-size:.88rem; font-weight:600; color:var(--clr-text); }

.balance-row { display:grid; grid-template-columns:repeat(3,1fr); gap:.75rem; }
@media (max-width:576px) { .balance-row { grid-template-columns:1fr; } }
.bal-tile { border-radius:var(--radius-md); padding:1rem; border:2px solid; transition:transform .2s,box-shadow .2s; position:relative; overflow:hidden; }
.bal-tile:hover { transform:translateY(-2px); box-shadow:var(--shadow-lg); }
.bal-tile-niche { background:#eff6ff; border-color:#93c5fd; }
.bal-tile-maint { background:#fffbeb; border-color:#fcd34d; }
.bal-tile-exhum { background:#fff1f2; border-color:#fca5a5; }
.bal-tile-disabled { opacity:.3; filter:grayscale(1); pointer-events:none; }
.bal-tile-icon { font-size:1.4rem; margin-bottom:.4rem; }
.bal-tile-label { font-size:.68rem; font-weight:700; text-transform:uppercase; letter-spacing:.06em; margin-bottom:.35rem; }
.bal-tile-amount { font-family:'DM Mono',monospace; font-size:1.25rem; font-weight:700; line-height:1; }
.bal-tile-sub { font-size:.68rem; margin-top:.3rem; opacity:.75; }
.paid-badge { position:absolute; top:-6px; right:-6px; background:#10b981; color:#fff; font-size:.58rem; font-weight:800; padding:2px 8px; border-radius:10px; }
.setup-badge { position:absolute; top:-6px; right:-6px; background:#f59e0b; color:#fff; font-size:.58rem; font-weight:800; padding:2px 8px; border-radius:10px; }

/* ── SINGLE-SELECT PAYMENT TYPE (RADIO) CARDS ── */
.type-radio-grid { display:flex; flex-wrap:wrap; gap:.5rem; margin-bottom:.5rem; }
.type-check-card {
    position:relative; display:flex; align-items:center; gap:.5rem;
    border:1.5px solid #e2e8f0; border-radius:8px; padding:.5rem .75rem .5rem .6rem;
    cursor:pointer; transition:all .15s; background:#fff; min-width:190px;
}
.type-check-card:hover { border-color:#93c5fd; }
.type-check-card.checked.tc-niche { border-color:#3b82f6; background:#eff6ff; }
.type-check-card.checked.tc-maint { border-color:#f59e0b; background:#fffbeb; }
.type-check-card.checked.tc-exhume { border-color:#ef4444; background:#fff1f2; }
.type-check-card input[type=radio] { width:16px; height:16px; cursor:pointer; flex-shrink:0; margin:0; }
.type-check-card .tc-icon { font-size:1rem; flex-shrink:0; }
.type-check-card .tc-title { font-weight:700; font-size:.8rem; color:#1e293b; line-height:1.1; }
.type-check-card .tc-sub { font-size:.65rem; color:#64748b; line-height:1.1; }
.type-check-card.tc-disabled { opacity:.45; pointer-events:none; filter:grayscale(.6); }

.type-detail-block { display:none; border:1.5px solid #e2e8f0; border-radius:12px; padding:1.1rem 1.25rem; margin-bottom:1rem; background:#fafbfc; }
.type-detail-block.show { display:block; animation:slideIn .2s ease; }
@keyframes slideIn { from{opacity:0;transform:translateY(-6px)} to{opacity:1;transform:translateY(0)} }
.type-detail-block .tdb-title { font-size:.85rem; font-weight:800; margin-bottom:.85rem; display:flex; align-items:center; gap:.5rem; }
.tdb-niche .tdb-title { color:#1e40af; }
.tdb-maint .tdb-title { color:#92400e; }
.tdb-exhume .tdb-title { color:#991b1b; }

.balance-mini-box { border-radius:9px; padding:.75rem 1rem; margin-top:.65rem; font-size:.8rem; border:1.5px solid; display:none; }
.balance-mini-box.show { display:block; }
.balance-mini-box.has-balance { background:#fffbeb; border-color:#f59e0b; color:#78350f; }
.balance-mini-box.fully-paid { background:#f0fdf4; border-color:#22c55e; color:#065f46; }
.balance-mini-box.info-box { background:#eff6ff; border-color:#3b82f6; color:#1e40af; }
.balance-mini-box .bm-row { display:flex; justify-content:space-between; padding:2px 0; }
.balance-mini-box .bm-final { font-weight:800; border-top:1px dashed rgba(0,0,0,.15); margin-top:4px; padding-top:5px; }

.grand-total-bar { background:linear-gradient(135deg,#0f172a,#3b2f6e); border-radius:14px; padding:1.1rem 1.5rem; margin:1.25rem 0; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:.75rem; color:#fff; }
.grand-total-bar .gt-label { font-size:.72rem; text-transform:uppercase; letter-spacing:.08em; opacity:.65; }
.grand-total-bar .gt-value { font-family:'DM Mono',monospace; font-size:1.7rem; font-weight:800; color:#c4b5fd; }
.grand-total-bar .gt-types { font-size:.78rem; opacity:.8; }

.form-section { background:var(--clr-surface); border-radius:var(--radius-lg); border:1px solid var(--clr-border); box-shadow:var(--shadow-sm); padding:1.5rem; margin-bottom:1.25rem; }
.section-title { font-size:.88rem; font-weight:700; color:var(--clr-text); margin-bottom:1.25rem; padding-bottom:.75rem; border-bottom:2px solid var(--clr-purple); display:flex; align-items:center; gap:.5rem; }
.form-label { font-size:.8rem; font-weight:600; color:var(--clr-text) !important; margin-bottom:.35rem; }
.form-control, .form-select { font-size:.88rem; border-radius:8px; border-color:var(--clr-border); color:var(--clr-text) !important; background:#fff !important; }
.form-control:focus, .form-select:focus { border-color:var(--clr-purple); box-shadow:0 0 0 3px rgba(124,58,237,.1); outline:none; }

.verify-note { background:#faf5ff; border:2px solid #d8b4fe; border-radius:var(--radius-md); padding:.9rem 1.1rem; font-size:.82rem; color:#581c87; display:flex; align-items:flex-start; gap:.6rem; }

#btnAddPayment { background:linear-gradient(135deg,#7c3aed,#5b21b6); border:none; border-radius:10px; padding:.85rem 2.5rem; font-size:1rem; font-weight:700; color:#fff; transition:all .2s; box-shadow:0 4px 14px rgba(124,58,237,.3); cursor:pointer; }
#btnAddPayment:hover { transform:translateY(-1px); box-shadow:0 6px 20px rgba(124,58,237,.4); }
#btnAddPayment:disabled { opacity:.5; cursor:not-allowed; transform:none; }

.status-indicator { display:inline-flex; align-items:center; gap:.4rem; padding:.3rem .85rem; border-radius:20px; font-size:.72rem; font-weight:700; text-transform:uppercase; letter-spacing:.05em; }
.si-active { background:#d1fae5; color:#065f46; }
.si-notification { background:#fef9c3; color:#713f12; }
.si-warning { background:#fff3e6; color:#7c2d12; }
.si-overdue { background:#fee2e2; color:#991b1b; }
.si-delinquent { background:#1e293b; color:#f1f5f9; }
.si-paid { background:#dbeafe; color:#1e40af; }
</style>

<div class="container-fluid px-4 py-3">

    <div class="ap-header mt-2">
        <div>
            <h2>
                <i class="bi bi-send-plus-fill me-2"></i>
                Submit Payment
                <?php if ($record): ?><small> — <?= htmlspecialchars($record['deceased_name']) ?></small><?php endif; ?>
            </h2>
        </div>
        <div class="d-flex gap-2 align-items-center flex-wrap">
            <?php if ($record): ?>
            <span class="record-badge"><?= htmlspecialchars($record['record_code']) ?></span>
            <?php $ms = strtolower($record['monitoring_status'] ?? 'active'); ?>
            <span class="status-indicator si-<?= $ms ?>">
                <?= match($ms) {
                    'active' => '🟢', 'notification' => '🟡', 'warning' => '🟠',
                    'overdue' => '🔴', 'delinquent' => '⚫', 'paid' => '✅', default => '🟢'
                } ?>
                <?= htmlspecialchars($record['monitor_status']) ?>
            </span>
            <?php endif; ?>
            <a href="../staff/payments_history.php" class="btn btn-sm btn-light fw-bold"><i class="bi bi-arrow-left me-1"></i>Back</a>
        </div>
    </div>

    <div class="pending-flow-banner">
        <div class="mb-icon">🕓</div>
        <div>
            <div class="mb-title">This submission requires admin verification</div>
            <div class="mb-msg">Staff-entered payments are saved as <strong>Pending</strong>. They appear on Admin → Verify Payments and only count toward the record's balance, due dates, and receipts once an admin reviews and confirms them.</div>
        </div>
    </div>

    <?php if ($submitted): ?>
    <div class="success-banner">
        <div class="mb-icon">✅</div>
        <div>
            <div class="mb-title">Payment submitted successfully</div>
            <div class="mb-msg">OR# <strong><?= htmlspecialchars($submittedOr) ?></strong> has been recorded as <strong>Pending</strong> and sent for admin verification. You can submit another payment for this record below, or head back to your dashboard.</div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($error): ?>
    <div class="alert alert-danger border-0 shadow-sm" style="border-radius:10px;"><i class="bi bi-exclamation-triangle-fill me-2"></i><?= $error ?></div>
    <?php endif; ?>

    <?php if (!$record): ?>
    <div class="alert alert-warning" style="border-radius:10px;">No record selected. <a href="staff_dashboard.php">Go back</a>.</div>
    <?php else: ?>

    <?php if (!empty($record['pending_submissions'])): ?>
    <div class="pending-list-box">
        <div class="plb-title"><i class="bi bi-hourglass-split"></i> Already submitted &amp; awaiting verification for this record</div>
        <?php foreach ($record['pending_submissions'] as $ps): ?>
        <div class="plb-row">
            <span><span class="plb-or"><?= htmlspecialchars($ps['or_number']) ?></span> — <?= htmlspecialchars($TYPE_LABELS[$ps['particulars']] ?? $ps['particulars']) ?> · ₱<?= number_format((float)$ps['amount'], 2) ?></span>
            <span class="plb-pill">PENDING</span>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($record['monitor_notification']): ?>
    <?php $notif = $record['monitor_notification']; ?>
    <div class="monitor-banner <?= $notif['class'] ?>">
        <div class="mb-icon"><?= $notif['icon'] ?></div>
        <div><div class="mb-title"><?= htmlspecialchars($notif['title']) ?></div><div class="mb-msg"><?= htmlspecialchars($notif['message']) ?></div></div>
    </div>
    <?php else: ?>
    <div class="monitor-banner monitor-active">
        <div class="mb-icon">🟢</div>
        <div><div class="mb-title">ACTIVE — Payments Up To Date</div><div class="mb-msg">This record has no overdue balances. No action required.</div></div>
    </div>
    <?php endif; ?>

    <?php if ($record['niche_due_not_set']): ?>
    <div class="monitor-banner monitor-due">
        <div class="mb-icon">⚠️</div>
        <div>
            <div class="mb-title">5-YEAR BURIAL CONTRACT AMOUNT NOT SET UP</div>
            <div class="mb-msg">This record has no contract amount on file, so 5-Year Burial Payment can't be recorded here. Ask an admin to set it up in Records Management first.</div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($record['exhum_notice'] && !$record['exhume_fully_paid']): ?>
    <div class="monitor-banner" style="background:linear-gradient(135deg,#450a0a,#7f1d1d);color:#fff;">
        <div class="mb-icon">⚰</div>
        <div>
            <div class="mb-title">EXHUMATION NOTICE ACTIVE</div>
            <div class="mb-msg" style="opacity:.9;">
                <?= $record['overdue_maint_years'] ?> unpaid annual payment year(s) since lease expiry (<?= htmlspecialchars($record['lease_expiry'] ?? '—') ?>).
                Exhume Payment option is available below. Partial payments accepted.
            </div>
        </div>
    </div>
    <?php elseif ($record['exhume_fully_paid']): ?>
    <div class="monitor-banner monitor-active">
        <div class="mb-icon">✅</div>
        <div><div class="mb-title">EXHUME PAYMENT FULLY SETTLED</div><div class="mb-msg">Exhume Payment option hidden — already fully paid (₱<?= number_format($record['exhume_paid'], 2) ?>).</div></div>
    </div>
    <?php endif; ?>

    <!-- RECORD INFO -->
    <div class="row g-3 mb-3">
        <div class="col-12">
            <div class="record-card">
                <div class="record-card-header"><span style="font-size:1.3rem;">🏛</span><h5>Record Information</h5></div>
                <div class="record-card-body">
                    <div class="detail-grid">
                        <div><div class="detail-label">Record Code</div><div class="detail-value text-primary"><?= htmlspecialchars($record['record_code']) ?></div></div>
                        <div><div class="detail-label">Deceased</div><div class="detail-value"><?= htmlspecialchars($record['deceased_name']) ?></div></div>
                        <div><div class="detail-label">Location</div><div class="detail-value"><?= htmlspecialchars($record['location_display']) ?></div></div>
                        <div><div class="detail-label">Payment Plan</div><div class="detail-value"><?= $record['payment_mode'] === 'annual_3yr' ? 'Rule 2 — Annual 3-Yr' : 'Rule 1 — Niche 5-Yr' ?></div></div>
                        <?php if (!empty($record['threshold_date'])): ?>
                        <div><div class="detail-label"><?= $record['payment_mode']==='annual_3yr' ? 'Annual Due Date' : '5-Yr Threshold' ?></div><div class="detail-value"><?= htmlspecialchars($record['threshold_date']) ?></div></div>
                        <?php endif; ?>
                    </div>

                    <div class="small fw-bold text-secondary mb-2" style="font-size:.73rem;">
                        <i class="bi bi-info-circle-fill text-info me-1"></i>Balances shown below reflect only <strong>confirmed</strong> payments — this is reference information only, not editable fields.
                    </div>
                    <div class="balance-row">
                        <div class="bal-tile bal-tile-niche <?= $record['niche_fully_paid'] ? 'bal-tile-disabled' : '' ?>" id="nicheBalCard">
                            <?php if ($record['niche_fully_paid']): ?><span class="paid-badge">✓ PAID</span>
                            <?php elseif ($record['niche_due_not_set']): ?><span class="setup-badge">SETUP NEEDED</span><?php endif; ?>
                            <div class="bal-tile-icon">🏛</div>
                            <div class="bal-tile-label" style="color:#1e40af;">5-Year Burial Balance</div>
                            <div class="bal-tile-amount" style="color:#1d4ed8;"><?= $record['niche_due_not_set'] ? '—' : '₱' . number_format($record['niche_balance'], 2) ?></div>
                            <div class="bal-tile-sub" style="color:#3b82f6;">Contract: ₱<?= number_format($record['niche_due'], 2) ?> · Paid: ₱<?= number_format($record['niche_paid'], 2) ?></div>
                        </div>
                        <div class="bal-tile bal-tile-maint" id="maintBalCard">
                            <div class="bal-tile-icon">🔧</div>
                            <div class="bal-tile-label" style="color:#92400e;">3-Year Annual Payment</div>
                            <div class="bal-tile-amount" style="color:#d97706;">Any amount</div>
                            <div class="bal-tile-sub" style="color:#b45309;">Confirmed to date: ₱<?= number_format($record['maintenance_paid'], 2) ?></div>
                        </div>
                        <div class="bal-tile bal-tile-exhum <?= $record['exhume_fully_paid'] ? 'bal-tile-disabled' : '' ?>" id="exhumeBalCard">
                            <?php if ($record['exhume_fully_paid']): ?><span class="paid-badge">✓ PAID</span><?php endif; ?>
                            <div class="bal-tile-icon">⚰</div>
                            <div class="bal-tile-label" style="color:#991b1b;">Exhume Balance</div>
                            <div class="bal-tile-amount" style="color:#dc2626;"><?= $record['exhume_due'] > 0 ? '₱' . number_format($record['exhume_balance'], 2) : 'Not yet set' ?></div>
                            <div class="bal-tile-sub" style="color:#ef4444;"><?= $record['exhume_due'] > 0 ? 'Fee: ₱' . number_format($record['exhume_due'], 2) . ' · Paid: ₱' . number_format($record['exhume_paid'], 2) : 'First confirmed payment establishes the fee' ?></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ── PAYMENT FORM ── -->
    <form method="POST" novalidate id="addPaymentForm">
        <?= csrfTokenField() ?>

        <div class="form-section">
            <div class="section-title">💰 Payment Type — select one</div>

            <div class="type-radio-grid">
                <?php if (in_array('New Niche', $record['allowed_particulars'])): ?>
                <label class="type-check-card tc-niche <?= $record['niche_due_not_set'] ? 'tc-disabled' : '' ?>" data-type="New Niche" title="<?= $record['niche_due_not_set'] ? 'Contract amount not set up — ask an admin' : '' ?>">
                    <input type="radio" name="payment_type" value="New Niche" class="type-radio" <?= $record['niche_due_not_set'] ? 'disabled' : '' ?> required>
                    <span class="tc-icon">🏛</span>
                    <span>
                        <div class="tc-title">5-Year Burial Payment</div>
                        <div class="tc-sub"><?= $record['niche_due_not_set'] ? 'Contract not set up yet' : 'Balance computed automatically' ?></div>
                    </span>
                </label>
                <?php endif; ?>

                <label class="type-check-card tc-maint" data-type="Maintenance Fee">
                    <input type="radio" name="payment_type" value="Maintenance Fee" class="type-radio" required>
                    <span class="tc-icon">🔧</span>
                    <span>
                        <div class="tc-title">3-Year Annual Payment</div>
                        <div class="tc-sub">Any amount accepted</div>
                    </span>
                </label>

                <?php if (in_array('Exhume', $record['allowed_particulars'])): ?>
                <label class="type-check-card tc-exhume" data-type="Exhume">
                    <input type="radio" name="payment_type" value="Exhume" class="type-radio" required>
                    <span class="tc-icon">⚰</span>
                    <span>
                        <div class="tc-title">Exhume Payment</div>
                        <div class="tc-sub">Separate transaction</div>
                    </span>
                </label>
                <?php endif; ?>
            </div>

            <!-- New Niche (5-Year Burial Payment) detail block -->
            <div class="type-detail-block tdb-niche" id="block-New-Niche">
                <div class="tdb-title">🏛 5-Year Burial Payment</div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Amount Paying Now <span class="text-danger">*</span></label>
                        <div class="input-group"><span class="input-group-text fw-bold">₱</span>
                            <input type="number" class="form-control type-amount" name="amount[New Niche]" step="0.01" min="0.01" placeholder="0.00">
                        </div>
                    </div>
                </div>
                <div class="balance-mini-box" data-balbox="New Niche"></div>
            </div>

            <!-- Maintenance Fee (3-Year Annual Payment) detail block -->
            <div class="type-detail-block tdb-maint" id="block-Maintenance-Fee">
                <div class="tdb-title">🔧 3-Year Annual Payment</div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Amount Paying Now <span class="text-danger">*</span></label>
                        <div class="input-group"><span class="input-group-text fw-bold">₱</span>
                            <input type="number" class="form-control type-amount" name="amount[Maintenance Fee]" step="0.01" min="0.01" placeholder="0.00">
                        </div>
                    </div>
                </div>
                <div class="balance-mini-box show info-box">
                    <i class="bi bi-info-circle me-1"></i> Any amount is accepted. Once an admin verifies this, the annual due date advances by 1 year and Notification/Warning/Overdue status is cleared.
                </div>
                <div class="balance-mini-box" data-balbox="Maintenance Fee"></div>
            </div>

            <!-- Exhume (Exhume Payment) detail block -->
            <div class="type-detail-block tdb-exhume" id="block-Exhume">
                <div class="tdb-title">⚰ Exhume Payment</div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Amount Paying Now <span class="text-danger">*</span></label>
                        <div class="input-group"><span class="input-group-text fw-bold">₱</span>
                            <input type="number" class="form-control type-amount" name="amount[Exhume]" step="0.01" min="0.01" placeholder="0.00">
                        </div>
                    </div>
                </div>
                <div class="small mt-2" style="color:#991b1b;"><i class="bi bi-info-circle me-1"></i>Recorded as its own transaction — never affects 5-Year Burial or 3-Year Annual balances. The permit is generated automatically once an admin verifies full payment.</div>
                <div class="balance-mini-box" data-balbox="Exhume"></div>
            </div>

            <!-- TOTAL BAR -->
            <div class="grand-total-bar" id="grandTotalBar" style="display:none;">
                <div>
                    <div class="gt-label">Amount Paying Now</div>
                    <div class="gt-value" id="gtValue">₱0.00</div>
                </div>
                <div class="gt-types" id="gtTypes"></div>
            </div>
        </div>

        <div class="form-section">
            <div class="section-title">🧾 Payer &amp; Transaction Details</div>
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label fw-bold">Payer Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="payer_name" required maxlength="255"
                           value="<?= htmlspecialchars($record['payer_name'] ?? '') ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label">Payer Contact</label>
                    <input type="text" class="form-control" name="payer_contact" maxlength="20" placeholder="09xxxxxxxxx"
                           value="<?= htmlspecialchars($record['payer_contact'] ?? '') ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-bold">OR Number <span class="text-danger">*</span> <small style="color:#6b7280;">(manual entry)</small></label>
                    <input type="text" class="form-control" name="manual_or_number" placeholder="OR-YYYYMMDD-XXXX" maxlength="50" pattern="OR-\d{8}-\d{4}" title="Format: OR-YYYYMMDD-XXXX (e.g. OR-20260701-1234)" required>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-bold">Date Paid <span class="text-danger">*</span></label>
                    <input type="date" class="form-control" name="date_paid" value="<?= date('Y-m-d') ?>" required max="<?= date('Y-m-d') ?>">
                </div>
                <div class="col-md-8">
                    <label class="form-label">Remarks <small style="color:#6b7280;">(optional)</small></label>
                    <input type="text" class="form-control" name="remarks" maxlength="500" placeholder="Payment notes, reference numbers…">
                </div>
            </div>
        </div>

        <div class="form-section">
            <div class="verify-note">
                <i class="bi bi-shield-check" style="font-size:1.2rem;flex-shrink:0;"></i>
                <div>Receipts (print or email) are issued automatically once this payment is <strong>verified and confirmed by an admin</strong> on Verify Payments — not at the time of this submission.</div>
            </div>
        </div>

        <div class="d-flex justify-content-end gap-2 mb-4">
            <a href="staff_dashboard.php" class="btn btn-secondary btn-lg"><i class="bi bi-arrow-left me-2"></i>Cancel</a>
            <button type="button" id="btnAddPayment" disabled>
                <i class="bi bi-send-check-fill me-2"></i><strong>Submit for Verification</strong>
            </button>
        </div>
    </form>
    <?php endif; ?>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const fmt = v => '₱' + parseFloat(v || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    // System-computed figures — read-only reference for the client-side
    // preview. The server ALWAYS recomputes these independently on submit;
    // nothing here is trusted as the source of truth.
    const TYPE_LABELS = {
        'New Niche':       '5-Year Burial Payment',
        'Maintenance Fee': '3-Year Annual Payment',
        'Exhume':          'Exhume Payment',
    };
    const TYPE_PAID = {
        'New Niche':       <?= json_encode((float)($record['niche_paid']       ?? 0)) ?>,
        'Maintenance Fee': <?= json_encode((float)($record['maintenance_paid'] ?? 0)) ?>,
        'Exhume':          <?= json_encode((float)($record['exhume_paid']      ?? 0)) ?>,
    };
    // Fixed total due only applies to New Niche (contract amount) and, if
    // already established, Exhume. Maintenance Fee has no fixed total.
    const TYPE_TOTAL_DUE = {
        'New Niche': <?= json_encode((float)($record['niche_due'] ?? 0)) ?>,
        'Exhume':    <?= json_encode((float)($record['exhume_due'] ?? 0)) ?>,
    };

    const radios = document.querySelectorAll('.type-radio');
    const grandTotalBar = document.getElementById('grandTotalBar');
    const gtValue = document.getElementById('gtValue');
    const gtTypes = document.getElementById('gtTypes');
    const btnAdd = document.getElementById('btnAddPayment');

    function blockIdFor(type) { return 'block-' + type.replace(/ /g, '-'); }

    function updateBalanceBox(type) {
        const block = document.getElementById(blockIdFor(type));
        if (!block) return;
        const amount = parseFloat(block.querySelector('.type-amount')?.value) || 0;
        const box = block.querySelector('[data-balbox="' + type + '"]');
        if (!box) return;

        const alreadyPaid = TYPE_PAID[type] || 0;
        const totalDue = TYPE_TOTAL_DUE[type];

        if (type === 'Maintenance Fee') {
            if (amount <= 0) { box.classList.remove('show'); return; }
            box.innerHTML = `
                <div class="bm-row"><span>Previously Confirmed (all-time)</span><span style="font-weight:700;color:#059669;">${fmt(alreadyPaid)}</span></div>
                <div class="bm-row bm-final"><span>Paying Now (pending)</span><span style="color:#7c3aed;">${fmt(amount)}</span></div>
            `;
            box.className = 'balance-mini-box show fully-paid';
            return;
        }

        if (!totalDue || totalDue <= 0) { box.classList.remove('show'); return; }
        if (amount <= 0) { box.classList.remove('show'); return; }

        const trueBalance = Math.max(0, totalDue - alreadyPaid);
        const remaining   = Math.max(0, trueBalance - amount);
        const isFullyPaid = amount > 0 && remaining <= 0;

        box.innerHTML = `
            ${alreadyPaid > 0 ? `<div class="bm-row"><span>Previously Confirmed</span><span style="font-weight:700;color:#059669;">${fmt(alreadyPaid)}</span></div>` : ''}
            <div class="bm-row"><span>Balance Before This Payment</span><span style="font-weight:700;">${fmt(trueBalance)}</span></div>
            <div class="bm-row"><span>Amount Paying Now</span><span style="font-weight:700;color:#7c3aed;">${fmt(amount)}</span></div>
            <div class="bm-row bm-final"><span>Remaining After (once verified)</span><span>${isFullyPaid ? '₱0.00 ✅ Would Be Fully Settled' : fmt(remaining)}</span></div>
        `;
        box.className = 'balance-mini-box show ' + (isFullyPaid ? 'fully-paid' : 'has-balance');
    }

    function getSelectedType() {
        const checked = Array.from(radios).find(r => r.checked);
        return checked ? checked.value : null;
    }

    function updateTotal() {
        const type = getSelectedType();
        let total = 0;
        if (type) {
            const block = document.getElementById(blockIdFor(type));
            total = parseFloat(block?.querySelector('.type-amount')?.value) || 0;
        }
        if (type && total > 0) {
            grandTotalBar.style.display = 'flex';
            gtValue.textContent = fmt(total);
            gtTypes.textContent = TYPE_LABELS[type] || type;
        } else {
            grandTotalBar.style.display = 'none';
        }
        btnAdd.disabled = !(type && total > 0);
    }

    radios.forEach(radio => {
        radio.addEventListener('change', function () {
            document.querySelectorAll('.type-check-card').forEach(c => c.classList.remove('checked'));
            document.querySelectorAll('.type-detail-block').forEach(b => {
                b.classList.remove('show');
                b.querySelectorAll('.type-amount').forEach(inp => { inp.required = false; });
            });

            const card = this.closest('.type-check-card');
            const block = document.getElementById(blockIdFor(this.value));
            card.classList.add('checked');
            if (block) {
                block.classList.add('show');
                block.querySelectorAll('.type-amount').forEach(inp => { inp.required = true; });
            }
            updateTotal();
        });
    });

    document.querySelectorAll('.type-amount').forEach(inp => {
        inp.addEventListener('input', function () {
            const type = this.closest('.type-detail-block').id.replace('block-', '').replace(/-/g, ' ');
            updateBalanceBox(type);
            updateTotal();
        });
    });

    // Submit confirm
    document.getElementById('btnAddPayment').addEventListener('click', function () {
        const form = document.getElementById('addPaymentForm');
        if (!form.checkValidity()) {
            form.reportValidity();
            return;
        }
        Swal.fire({
            title: 'Submit Payment for Verification?',
            html: gtTypes.textContent + '<br><br><strong>Amount: ' + gtValue.textContent + '</strong><br><small class="text-muted">This will be saved as PENDING under ONE OR# and sent to an admin for verification. It will not affect the record until confirmed.</small>',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Yes, Submit',
            confirmButtonColor: '#7c3aed',
        }).then(r => { if (r.isConfirmed) form.submit(); });
    });
});
</script>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>