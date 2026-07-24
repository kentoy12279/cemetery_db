<?php


require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle       = 'Add Payment to Record';
$pageDescription = 'LGU-compliant walk-in payment entry | Single OR# | Single payment type | No Penalty';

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
// (identical to payments_history.php / records.php — keep in sync)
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

$error    = '';
$success  = '';
$record   = null;
$recordId = (int)($_GET['record_id'] ?? 0);

// ─────────────────────────────────────────────────────────────────────────
// HELPER: lock record safely
// ─────────────────────────────────────────────────────────────────────────
if (!function_exists('lockRecord')) {
    function lockRecord(int $recordId, int $userId, string $reason = ''): void {
        global $db;
        $db->query("UPDATE cemetery_records SET is_locked = 1, locked_by = :uid, locked_at = NOW(), lock_reason = :reason WHERE id = :id");
        $db->bind(':uid',    $userId);
        $db->bind(':reason', $reason);
        $db->bind(':id',     $recordId);
        $db->execute();
    }
}

// ─────────────────────────────────────────────────────────────────────────
// 1. LOAD RECORD + COMPUTE PER-TYPE BALANCES + MONITORING STATUS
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

        // ── Total Due is ONLY the DB column — the system is the single
        //    source of truth for the contract amount. Staff never type
        //    a total due on this form. ──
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
        //    file (set up via Records Management). This form NEVER lets
        //    staff type one in. ──
        $record['niche_due_not_set'] = ($record['niche_due'] <= 0);

        // ── EXHUME / LEASE EXPIRY (informational only — kept for the
        //    banner text/years-overdue display) ──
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
                'msg'  => 'Niche fee is fully paid. To start a new burial under this client, use Records Management → Add New Record (Rule 2).',
            ],
            'notification' => [
                'icon' => '🟡', 'title' => 'NOTIFICATION — Year 1 Unpaid', 'class' => 'monitor-due',
                'msg'  => 'Annual payment is now due (Year 1 unpaid). No penalties apply — friendly reminder stage.',
            ],
            'warning' => [
                'icon' => '🟠', 'title' => 'WARNING — Year 2 Unpaid', 'class' => 'monitor-delinquent',
                'msg'  => 'Annual payment has been unpaid for 2 years. Please settle soon to avoid Delinquent status. No penalties apply.',
            ],
            'overdue' => [
                'icon' => '🔴', 'title' => 'OVERDUE — Year 3 Unpaid', 'class' => 'monitor-delinquent',
                'msg'  => 'Annual payment overdue for the 3rd year. Final notice before Delinquent / Columbarium Transfer. No penalties apply.',
            ],
            'delinquent' => [
                'icon' => '⚫', 'title' => 'DELINQUENT — Pending Admin Review', 'class' => 'monitor-pullout',
                'msg'  => $record['payment_mode'] === 'annual_3yr'
                    ? '3 years annual payment unpaid (Rule 2). This record needs Admin Review on Records Management before it can be sent to Columbarium Transfer.'
                    : '5 years with zero confirmed payment since burial (Rule 1). This record needs Admin Review on Records Management before it can be sent to Columbarium Transfer.',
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
        if (!$nicheFullyPaid) $allowedParticulars[] = 'New Niche'; // still listed even if disabled (due not set); JS/HTML handles disabled state
        $allowedParticulars[] = 'Maintenance Fee';
        if (!$record['exhume_fully_paid']) $allowedParticulars[] = 'Exhume';
        $record['allowed_particulars'] = $allowedParticulars;

        $locParts = [];
        if (!empty($record['block']))      $locParts[] = 'Block ' . $record['block'];
        if (!empty($record['lot']))        $locParts[] = 'Lot '   . $record['lot'];
        if (!empty($record['grave_type'])) $locParts[] = $record['grave_type'];
        $record['location_display'] = implode(' • ', $locParts) ?: '—';
    }
} else {
    $error = 'No record ID provided.';
}

// ─────────────────────────────────────────────────────────────────────────
// 2. PROCESS POST — SINGLE PAYMENT TYPE, SINGLE SHARED OR#, SYSTEM-COMPUTED DUES
// ─────────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $record) {
    validateCsrfToken();

    // Exactly one payment type is selected per walk-in transaction:
    // payment_type = 'New Niche' | 'Maintenance Fee' | 'Exhume'
    $paymentType  = sanitize($_POST['payment_type'] ?? '');
    $checkedTypes = in_array($paymentType, $ALL_PARTICULARS, true) ? [$paymentType] : [];

    $payer_name       = sanitize($_POST['payer_name']      ?? $record['payer_name'] ?? '');
    $payer_contact    = sanitize($_POST['payer_contact']   ?? $record['payer_contact'] ?? '');
    $payer_email      = sanitize($_POST['payer_email']     ?? '');
    $manual_or_number = sanitize($_POST['manual_or_number'] ?? '');
    $date_paid        = sanitize($_POST['date_paid']       ?? date('Y-m-d'));
    $remarks          = sanitize($_POST['remarks']         ?? '');
    $receipt_method   = sanitize($_POST['receipt_method']  ?? 'print');
    $send_email       = ($receipt_method === 'email') && isset($_POST['send_email_notification']);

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
            $validationErrors[] = '5-Year Burial Payment: contract amount is not set up on this record yet. Set it up in Records Management first.';
        } elseif ($record['niche_fully_paid']) {
            $validationErrors[] = '5-Year Burial Payment is already fully settled for this record.';
        }
    }

    if (empty($date_paid) || !DateTime::createFromFormat('Y-m-d', $date_paid)) {
        $validationErrors[] = 'Invalid payment date.';
    } elseif ($date_paid > date('Y-m-d')) {
        $validationErrors[] = 'Payment date cannot be in the future.';
    }
    if (!empty($payer_email) && !filter_var($payer_email, FILTER_VALIDATE_EMAIL)) {
        $validationErrors[] = 'Invalid payer email address.';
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
                // System-computed contract amount — staff never types this.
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

                // Coverage window is fixed to the LGU-mandated 5-year term —
                // no manual entry needed.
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
                // 3-Year Annual Payment: client may pay ANY amount. There is
                // no fixed due to validate against — this simply records the
                // payment, and the annual due date is advanced afterward.
                $coverageFrom = $currentYear;
                $coverageTo   = $currentYear;

                $db->query("
                    SELECT id FROM payments
                    WHERE record_id = :rid AND particulars = 'Maintenance Fee'
                      AND coverage_year = :yr AND status = 'confirmed' LIMIT 1
                ");
                $db->bind(':rid', $recordId);
                $db->bind(':yr',  $coverageFrom . '-' . $coverageTo);
                if ($db->single()) {
                    $validationErrors[] = "3-Year Annual Payment for {$coverageFrom} has already been recorded for this record.";
                    continue;
                }

                $lineItems[] = [
                    'type'           => $type,
                    'amount'         => $amount,
                    'balance_before' => $record['maintenance_balance'], // informational only
                    'balance_after'  => 0, // any-amount payments always settle their own period
                    'coverage_range' => $coverageFrom . '-' . $coverageTo,
                ];

            } elseif ($type === 'Exhume') {
                // Independent transaction — never touches New Niche /
                // Maintenance Fee balances. If a fixed exhume fee is already
                // on file, pay down against that; otherwise this payment
                // establishes and settles the fee.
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

            $due_date  = date('Y-m-d', strtotime($date_paid . ' +1 year'));
            $userId    = getCurrentUserId() ?: 1;
            $paymentIds = [];
            $grandTotal = 0;

            foreach ($lineItems as $li) {
                // Exhume Payment: if the record didn't have a fixed exhume
                // fee on file yet, this first payment establishes it —
                // this NEVER touches New Niche or Maintenance Fee columns.
                if ($li['type'] === 'Exhume' && floatval($record['exhume_due'] ?? 0) <= 0) {
                    $db->query("UPDATE cemetery_records SET exhume_due = :due WHERE id = :id");
                    $db->bind(':due', $li['amount']); $db->bind(':id', $recordId); $db->execute();
                }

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
                        'confirmed', :particulars, :remarks,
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

                // 3-Year Annual Payment: recording it advances the next
                // annual due date by 1 year and clears the monitoring clock,
                // for BOTH payment modes (Rule 1 upkeep and Rule 2 renewal).
                if ($li['type'] === 'Maintenance Fee') {
                    $newAnnualDue = date('Y-m-d', strtotime($date_paid . ' +1 year'));
                    $db->query("UPDATE cemetery_records SET annual_due_date = :d WHERE id = :id");
                    $db->bind(':d', $newAnnualDue);
                    $db->bind(':id', $recordId);
                    $db->execute();
                }
            }

            $db->query("UPDATE cemetery_records SET last_payment_date = :d, last_payment_update = NOW() WHERE id = :id");
            $db->bind(':d', $date_paid); $db->bind(':id', $recordId); $db->execute();

            // ── Re-evaluate status via shared engine after payments ────
            $db->query("
                SELECT COALESCE(SUM(CASE WHEN particulars = 'New Niche' THEN amount ELSE 0 END),0) AS np
                FROM payments WHERE record_id = :id AND status = 'confirmed'
            ");
            $db->bind(':id', $recordId);
            $npRow = $db->single();
            $db->query("SELECT total_due, payment_mode, annual_due_date, burial_date FROM cemetery_records WHERE id = :id");
            $db->bind(':id', $recordId);
            $freshRec = $db->single();

            $engineRec = [
                'payment_mode'    => $freshRec['payment_mode'] ?? 'niche_5yr',
                'annual_due_date' => $freshRec['annual_due_date'] ?? null,
                'burial_date'     => $freshRec['burial_date'] ?? null,
                'niche_due'       => floatval($freshRec['total_due'] ?? 0),
                'total_paid'      => floatval($npRow['np'] ?? 0),
            ];
            $freshMon = lguComputeMonitoring($engineRec);

            $newStatusMap = [
                'paid'         => 'PAID',
                'delinquent'   => 'DELINQUENT',
                'overdue'      => 'Active',   // still "Active" record-wise; monitoring badge shows Overdue
                'warning'      => 'Active',
                'notification' => 'Active',
                'active'       => 'Active',
            ];
            $newStatus = $newStatusMap[$freshMon['monitoring_status']] ?? 'Active';

            $db->query("UPDATE cemetery_records SET status = :s WHERE id = :id");
            $db->bind(':s', $newStatus); $db->bind(':id', $recordId); $db->execute();

            if ($freshMon['monitoring_status'] === 'paid') {
                lockRecord($recordId, $userId, "Niche fully paid — OR#{$or_number}");
            }

            $db->commit();

            $typesLabel = implode(', ', array_map(fn($li) => $TYPE_LABELS[$li['type']] ?? $li['type'], $lineItems));
            logAudit($userId, 'add_payment',
                "Added payment OR#{$or_number} to record #{$recordId} ({$typesLabel}) — Grand Total ₱" . number_format($grandTotal, 2));

            // Exhume → permit page if the Exhume line fully settled it
            foreach ($lineItems as $idx => $li) {
                if ($li['type'] === 'Exhume' && $li['balance_after'] <= 0) {
                    header('Location: generate_exhume_permit.php?record_id=' . $recordId
                        . '&payment_id=' . $paymentIds[$idx] . '&or_number=' . urlencode($or_number));
                    exit;
                }
            }

            if ($receipt_method === 'print') {
                header('Location: print_receipt.php?record_id=' . $recordId . '&or_number=' . urlencode($or_number) . '&autoprint=1');
                exit;
            }

            $emailSent = false;
            if ($send_email && !empty($payer_email) && filter_var($payer_email, FILTER_VALIDATE_EMAIL)) {
                $subject   = "Payment Receipt - OR#{$or_number} | " . (defined('SITE_NAME') ? SITE_NAME : 'Cemetery Records Management System');
                $emailBody = buildEmailReceiptMulti($record, $or_number, $lineItems, $date_paid, $remarks, $payer_name, $grandTotal, $TYPE_LABELS);
                if (sendEmail($payer_email, $subject, $emailBody)) {
                    $emailSent = true;
                    logAudit($userId, 'payment_email_sent', "Email receipt sent to {$payer_email} for OR#{$or_number}");
                }
            }

            header('Location: ' . ($emailSent
                ? 'payments_history.php?status=added&email=sent'
                : 'print_receipt.php?record_id=' . $recordId . '&or_number=' . urlencode($or_number) . '&autoprint=1'));
            exit;

        } catch (Exception $e) {
            $db->rollback();
            $error = 'Database error: ' . $e->getMessage();
            error_log('Add payment error: ' . $e->getMessage());
        }
    } else {
        $error = '<strong>Validation Errors:</strong><ul>'
            . implode('', array_map(fn($e) => '<li>' . htmlspecialchars($e) . '</li>', $validationErrors))
            . '</ul>';
    }
}

// ─────────────────────────────────────────────────────────────────────────
// BUILD EMAIL RECEIPT (one OR#, one payment type)
// ─────────────────────────────────────────────────────────────────────────
function buildEmailReceiptMulti($record, $or_number, $lineItems, $date_paid, $remarks, $payer_name, $grandTotal, $typeLabels = []) {
    $siteName   = defined('SITE_NAME') ? SITE_NAME : 'Cemetery Records Management System';
    $lguName    = 'Local Government Unit of Oton';
    $lguAddress = 'Oton, Iloilo, Philippines';
    $logoHtml   = "<img src='https://i.ibb.co/Xk6TZhpL/oton.png' alt='LGU Oton' width='72' height='72' style='display:block;border-radius:50%;border:3px solid rgba(255,255,255,0.3);'>";

    $rowsHtml = '';
    foreach ($lineItems as $li) {
        $typeColor = match($li['type']) {
            'New Niche'       => '#1e40af',
            'Maintenance Fee' => '#92400e',
            'Exhume'          => '#991b1b',
            default           => '#374151',
        };
        $label = $typeLabels[$li['type']] ?? $li['type'];
        $isFully = $li['balance_after'] <= 0;
        $rowsHtml .= "<tr>
            <td style='padding:8px 12px;border-bottom:1px solid #f1f5f9;font-size:12px;color:{$typeColor};font-weight:700;'>" . htmlspecialchars($label) . "</td>
            <td style='padding:8px 12px;border-bottom:1px solid #f1f5f9;font-size:12px;color:#374151;text-align:right;'>₱" . number_format($li['amount'], 2) . "</td>
            <td style='padding:8px 12px;border-bottom:1px solid #f1f5f9;font-size:12px;text-align:right;color:" . ($isFully ? '#059669' : '#92400e') . ";font-weight:700;'>" . ($isFully ? '✅ Settled' : '₱' . number_format($li['balance_after'], 2) . ' left') . "</td>
        </tr>";
    }

    $remarksRow = !empty($remarks)
        ? "<tr><td style='padding:10px 16px;color:#6b7280;font-size:13px;border-bottom:1px solid #f1f5f9;width:45%;'>Remarks</td><td style='padding:10px 16px;font-size:13px;border-bottom:1px solid #f1f5f9;color:#374151;'>" . htmlspecialchars($remarks) . "</td></tr>"
        : '';

    return "<!DOCTYPE html><html><head><meta charset='UTF-8'></head>
<body style='margin:0;padding:0;background-color:#f1f5f9;font-family:Arial,Helvetica,sans-serif;'>
<table width='100%' cellpadding='0' cellspacing='0'><tr><td align='center' style='padding:32px 16px;'>
<table width='620' cellpadding='0' cellspacing='0' style='max-width:620px;width:100%;background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 4px 24px rgba(0,0,0,.1);'>
    <tr><td style='background:#0f172a;padding:10px 32px;text-align:center;'><p style='margin:0;color:rgba(255,255,255,.7);font-size:11px;letter-spacing:2px;text-transform:uppercase;'>Republic of the Philippines</p></td></tr>
    <tr><td style='background:#1e3a5f;padding:24px 32px 20px;text-align:center;background-image:linear-gradient(135deg,#0f172a 0,#1e3a5f 60%,#1d4ed8 100%);'>
        <table cellpadding='0' cellspacing='0' align='center'><tr>
            <td style='vertical-align:middle;padding-right:20px;'>{$logoHtml}</td>
            <td style='vertical-align:middle;text-align:left;'>
                <h1 style='margin:0 0 2px;font-size:20px;font-weight:800;color:#fff;'>{$lguName}</h1>
                <p style='margin:0 0 4px;color:rgba(255,255,255,.65);font-size:12px;'>{$lguAddress}</p>
                <p style='margin:0;color:rgba(255,255,255,.5);font-size:11px;'>{$siteName}</p>
            </td>
        </tr></table>
    </td></tr>
    <tr><td style='background:#0a1628;padding:12px 32px;text-align:center;'><h2 style='margin:0;font-size:15px;font-weight:700;color:#fff;letter-spacing:2px;text-transform:uppercase;'>Official Payment Receipt</h2></td></tr>

    <tr><td style='padding:16px 32px 0;'>
        <p style='margin:0 0 4px;font-size:10px;color:#94a3b8;letter-spacing:1px;text-transform:uppercase;'>OR Number</p>
        <p style='margin:0;font-size:18px;font-weight:800;color:#0f172a;font-family:Courier New,monospace;'>{$or_number}</p>
    </td></tr>

    <tr><td style='padding:16px 32px 6px;'>
        <table width='100%' cellpadding='0' cellspacing='0' style='font-size:13px;'>
            <tr><td style='padding:10px 16px;color:#6b7280;width:45%;border-bottom:1px solid #f1f5f9;'>Record Code</td><td style='padding:10px 16px;font-weight:700;color:#2563eb;border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($record['record_code']) . "</td></tr>
            <tr><td style='padding:10px 16px;color:#6b7280;border-bottom:1px solid #f1f5f9;'>Payer Name</td><td style='padding:10px 16px;font-weight:700;color:#1e293b;border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($payer_name) . "</td></tr>
            <tr><td style='padding:10px 16px;color:#6b7280;border-bottom:1px solid #f1f5f9;'>Deceased Name</td><td style='padding:10px 16px;font-weight:700;color:#1e293b;border-bottom:1px solid #f1f5f9;'>" . htmlspecialchars($record['deceased_name']) . "</td></tr>
            <tr><td style='padding:10px 16px;color:#6b7280;border-bottom:1px solid #f1f5f9;'>Date Paid</td><td style='padding:10px 16px;color:#374151;border-bottom:1px solid #f1f5f9;'>" . date('F j, Y', strtotime($date_paid)) . "</td></tr>
            {$remarksRow}
        </table>
    </td></tr>

    <tr><td style='padding:8px 32px 24px;'>
        <table width='100%' cellpadding='0' cellspacing='0' style='border:1px solid #e2e8f0;border-radius:8px;overflow:hidden;'>
            <thead><tr style='background:#f8fafc;'>
                <th style='padding:10px 12px;text-align:left;font-size:11px;color:#64748b;text-transform:uppercase;letter-spacing:1px;border-bottom:2px solid #e2e8f0;'>Type</th>
                <th style='padding:10px 12px;text-align:right;font-size:11px;color:#64748b;text-transform:uppercase;letter-spacing:1px;border-bottom:2px solid #e2e8f0;'>Amount Paid</th>
                <th style='padding:10px 12px;text-align:right;font-size:11px;color:#64748b;text-transform:uppercase;letter-spacing:1px;border-bottom:2px solid #e2e8f0;'>Status</th>
            </tr></thead>
            <tbody>{$rowsHtml}</tbody>
        </table>
    </td></tr>

    <tr><td style='padding:0 32px 28px;'>
        <table width='100%' cellpadding='0' cellspacing='0' style='background:#0f172a;border-radius:10px;overflow:hidden;'>
            <tr><td style='padding:20px 24px;'>
                <p style='margin:0 0 4px;font-size:11px;color:rgba(255,255,255,.5);letter-spacing:1.5px;text-transform:uppercase;'>Total Paid (this OR#)</p>
                <p style='margin:0;font-size:32px;font-weight:800;color:#4ade80;'>PHP " . number_format($grandTotal, 2) . "</p>
            </td></tr>
        </table>
    </td></tr>

    <tr><td style='padding:0 32px 28px;'>
        <table width='100%' cellpadding='0' cellspacing='0' style='background:#f8fafc;border:1px solid #e2e8f0;border-left:4px solid #2563eb;border-radius:0 8px 8px 0;'>
            <tr><td style='padding:12px 16px;'><p style='margin:0;font-size:12px;color:#475569;line-height:1.6;'><strong style='color:#1e293b;'>Official Notice:</strong> This is an official receipt issued by the {$lguName}. No penalties or interest apply under LGU policy. Please keep this for your records.</p></td></tr>
        </table>
    </td></tr>

    <tr><td style='background:#f8fafc;border-top:2px solid #e2e8f0;padding:16px 32px;text-align:center;'>
        <p style='margin:0;font-size:10px;color:#cbd5e1;'>&copy; " . date('Y') . " {$siteName} &mdash; Powered by LGU Oton Cemetery Records System</p>
    </td></tr>
</table>
</td></tr></table>
</body></html>";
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

.ap-header { background:linear-gradient(135deg,#0f172a 0,#1e3a5f 50%,#1d4ed8 100%); border-radius:var(--radius-lg); padding:1.5rem 2rem; margin-bottom:1.5rem; color:#fff; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:1rem; box-shadow:0 4px 24px rgba(15,23,42,.25); }
.ap-header h2 { margin:0; font-size:1.5rem; font-weight:800; color:#fff; }
.ap-header h2 small { font-size:.85rem; opacity:.75; font-weight:400; }
.ap-header .record-badge { background:rgba(255,255,255,.12); border:1px solid rgba(255,255,255,.2); border-radius:8px; padding:.35rem .9rem; font-size:.8rem; font-weight:600; }

.monitor-banner { border-radius:var(--radius-md); padding:1rem 1.25rem; margin-bottom:1.25rem; display:flex; align-items:flex-start; gap:1rem; }
.monitor-banner .mb-icon { font-size:1.8rem; flex-shrink:0; line-height:1; }
.monitor-banner .mb-title { font-weight:800; font-size:.95rem; margin-bottom:.25rem; }
.monitor-banner .mb-msg { font-size:.85rem; line-height:1.6; }
.monitor-active { background:#ecfdf5; border:1.5px solid #6ee7b7; color:#065f46; }
.monitor-due { background:#fffbeb; border:1.5px solid #fcd34d; color:#78350f; }
.monitor-delinquent { background:#fef2f2; border:1.5px solid #fca5a5; color:#7f1d1d; }
.monitor-pullout { background:#0f172a; border:1.5px solid #334155; color:#f1f5f9; animation:pulse-dark 2s infinite; }
@keyframes pulse-dark { 0%,100%{border-color:#334155} 50%{border-color:#ef4444} }

.record-card { background:var(--clr-surface); border-radius:var(--radius-lg); border:1px solid var(--clr-border); box-shadow:var(--shadow-md); margin-bottom:1.5rem; overflow:hidden; }
.record-card-header { background:linear-gradient(90deg,#0f172a,#1e3a5f); padding:.9rem 1.5rem; color:#fff; display:flex; align-items:center; gap:.75rem; }
.record-card-header h5 { margin:0; font-size:1rem; font-weight:700; }
.record-card-body { padding:1.25rem 1.5rem; }
.detail-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(180px,1fr)); gap:.5rem 1.5rem; margin-bottom:1.25rem; }
.detail-label { font-size:.7rem; text-transform:uppercase; letter-spacing:.06em; color:var(--clr-sub); font-weight:600; margin-bottom:2px; }
.detail-value { font-size:.88rem; font-weight:600; color:var(--clr-text); }

.balance-row { display:grid; grid-template-columns:repeat(3,1fr); gap:.75rem; }
@media (max-width:576px) { .balance-row { grid-template-columns:1fr; } }
.bal-tile { border-radius:var(--radius-md); padding:1rem; border:2px solid; transition:transform .2s,box-shadow .2s; position:relative; overflow:hidden; }
.bal-tile:hover { transform:translateY(-2px); box-shadow:var(--shadow-lg); }
.bal-tile.active-type { transform:scale(1.04); box-shadow:0 0 0 3px rgba(37,99,235,.25); }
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

.grand-total-bar { background:linear-gradient(135deg,#0f172a,#1e3a5f); border-radius:14px; padding:1.1rem 1.5rem; margin:1.25rem 0; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:.75rem; color:#fff; }
.grand-total-bar .gt-label { font-size:.72rem; text-transform:uppercase; letter-spacing:.08em; opacity:.65; }
.grand-total-bar .gt-value { font-family:'DM Mono',monospace; font-size:1.7rem; font-weight:800; color:#4ade80; }
.grand-total-bar .gt-types { font-size:.78rem; opacity:.8; }

.form-section { background:var(--clr-surface); border-radius:var(--radius-lg); border:1px solid var(--clr-border); box-shadow:var(--shadow-sm); padding:1.5rem; margin-bottom:1.25rem; }
.section-title { font-size:.88rem; font-weight:700; color:var(--clr-text); margin-bottom:1.25rem; padding-bottom:.75rem; border-bottom:2px solid var(--clr-blue); display:flex; align-items:center; gap:.5rem; }
.form-label { font-size:.8rem; font-weight:600; color:var(--clr-text) !important; margin-bottom:.35rem; }
.form-control, .form-select { font-size:.88rem; border-radius:8px; border-color:var(--clr-border); color:var(--clr-text) !important; background:#fff !important; }
.form-control:focus, .form-select:focus { border-color:var(--clr-blue); box-shadow:0 0 0 3px rgba(37,99,235,.1); outline:none; }

.receipt-toggle { background:#f0f9ff; border:2px solid #0ea5e9; border-radius:var(--radius-md); padding:1rem 1.25rem; }
.method-option { border:2px solid var(--clr-border); border-radius:8px; padding:.75rem 1rem; cursor:pointer; transition:all .2s; background:#fff; }
.method-option:hover { border-color:#0ea5e9; }
.method-option.selected { border-color:#0ea5e9; background:#e0f2fe; }

#btnAddPayment { background:linear-gradient(135deg,#059669,#047857); border:none; border-radius:10px; padding:.85rem 2.5rem; font-size:1rem; font-weight:700; color:#fff; transition:all .2s; box-shadow:0 4px 14px rgba(5,150,105,.3); cursor:pointer; }
#btnAddPayment:hover { transform:translateY(-1px); box-shadow:0 6px 20px rgba(5,150,105,.4); }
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
                <i class="bi bi-plus-circle-fill me-2"></i>
                Add Payment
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
            <a href="payments_history.php" class="btn btn-sm btn-light fw-bold"><i class="bi bi-arrow-left me-1"></i>Back</a>
        </div>
    </div>

    <?php if ($error): ?>
    <div class="alert alert-danger border-0 shadow-sm" style="border-radius:10px;"><i class="bi bi-exclamation-triangle-fill me-2"></i><?= $error ?></div>
    <?php endif; ?>

    <?php if (!$record): ?>
    <div class="alert alert-warning" style="border-radius:10px;">No record selected. <a href="payments_history.php">Go back to payments</a>.</div>
    <?php else: ?>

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
            <div class="mb-msg">This record has no contract amount on file, so 5-Year Burial Payment can't be recorded here. Set it up in Records Management first, then return to this form.</div>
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
                        <i class="bi bi-info-circle-fill text-info me-1"></i>Balances shown below are computed automatically by the system — this is reference information only, not editable fields.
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
                            <div class="bal-tile-sub" style="color:#b45309;">Last paid: ₱<?= number_format($record['maintenance_paid'], 2) ?> total to date</div>
                        </div>
                        <div class="bal-tile bal-tile-exhum <?= $record['exhume_fully_paid'] ? 'bal-tile-disabled' : '' ?>" id="exhumeBalCard">
                            <?php if ($record['exhume_fully_paid']): ?><span class="paid-badge">✓ PAID</span><?php endif; ?>
                            <div class="bal-tile-icon">⚰</div>
                            <div class="bal-tile-label" style="color:#991b1b;">Exhume Balance</div>
                            <div class="bal-tile-amount" style="color:#dc2626;"><?= $record['exhume_due'] > 0 ? '₱' . number_format($record['exhume_balance'], 2) : 'Not yet set' ?></div>
                            <div class="bal-tile-sub" style="color:#ef4444;"><?= $record['exhume_due'] > 0 ? 'Fee: ₱' . number_format($record['exhume_due'], 2) . ' · Paid: ₱' . number_format($record['exhume_paid'], 2) : 'First payment establishes the fee' ?></div>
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
                <label class="type-check-card tc-niche <?= $record['niche_due_not_set'] ? 'tc-disabled' : '' ?>" data-type="New Niche" title="<?= $record['niche_due_not_set'] ? 'Contract amount not set up — use Records Management first' : '' ?>">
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
                    <i class="bi bi-info-circle me-1"></i> Any amount is accepted. Recording this payment advances the annual due date by 1 year and clears Notification/Warning/Overdue status.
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
                <div class="small mt-2" style="color:#991b1b;"><i class="bi bi-info-circle me-1"></i>Recorded as its own transaction — never affects 5-Year Burial or 3-Year Annual balances. Permit generates automatically once fully paid.</div>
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
            <div class="section-title">🧾 Payer &amp; Receipt Details</div>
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
            <div class="section-title">📨 Receipt Delivery</div>
            <div class="receipt-toggle">
                <p class="mb-3 fw-semibold small" style="color:#475569;">How to deliver the receipt after saving:</p>
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="method-option d-flex align-items-start gap-2" id="optionEmailLabel">
                            <input type="radio" name="receipt_method" value="email" id="receiptEmail">
                            <div><div class="fw-bold" style="color:#1e293b;"><i class="bi bi-envelope-fill text-primary me-1"></i> Send Email Receipt</div>
                            <div class="small" style="color:#6b7280;">One email with the payment recorded under one OR#.</div></div>
                        </label>
                    </div>
                    <div class="col-md-6">
                        <label class="method-option selected d-flex align-items-start gap-2" id="optionPrintLabel">
                            <input type="radio" name="receipt_method" value="print" id="receiptPrint" checked>
                            <div><div class="fw-bold" style="color:#1e293b;"><i class="bi bi-printer-fill text-success me-1"></i> Print Receipt</div>
                            <div class="small" style="color:#6b7280;">Open the receipt to print after saving.</div></div>
                        </label>
                    </div>
                </div>
                <div id="emailFieldsWrapper" style="display:none;">
                    <div class="row g-3 align-items-end">
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Payer Email <span class="text-danger">*</span></label>
                            <input type="email" class="form-control" name="payer_email" id="payerEmailInput"
                                   value="<?= htmlspecialchars($record['email'] ?? '') ?>" placeholder="payer@example.com">
                        </div>
                        <div class="col-md-6">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="send_email_notification" id="sendEmailCheck" checked>
                                <label class="form-check-label fw-bold" for="sendEmailCheck" style="color:#1e293b;">Confirm: Send Email Receipt</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div id="printInfoWrapper">
                    <div class="alert alert-success mb-0 py-2 small"><i class="bi bi-printer me-1"></i>After saving, you'll be redirected to the receipt automatically.</div>
                </div>
            </div>
        </div>

        <div class="d-flex justify-content-end gap-2 mb-4">
            <a href="payments_history.php" class="btn btn-secondary btn-lg"><i class="bi bi-arrow-left me-2"></i>Cancel</a>
            <button type="button" id="btnAddPayment" disabled>
                <i class="bi bi-check-circle me-2"></i><strong>Add Payment &amp; Update Record</strong>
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
            // No fixed total — just show a running total.
            if (amount <= 0) { box.classList.remove('show'); return; }
            box.innerHTML = `
                <div class="bm-row"><span>Previously Paid (all-time)</span><span style="font-weight:700;color:#059669;">${fmt(alreadyPaid)}</span></div>
                <div class="bm-row bm-final"><span>Paying Now</span><span style="color:#2563eb;">${fmt(amount)}</span></div>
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
            ${alreadyPaid > 0 ? `<div class="bm-row"><span>Previously Paid</span><span style="font-weight:700;color:#059669;">${fmt(alreadyPaid)}</span></div>` : ''}
            <div class="bm-row"><span>Balance Before This Payment</span><span style="font-weight:700;">${fmt(trueBalance)}</span></div>
            <div class="bm-row"><span>Amount Paying Now</span><span style="font-weight:700;color:#2563eb;">${fmt(amount)}</span></div>
            <div class="bm-row bm-final"><span>Remaining After</span><span>${isFullyPaid ? '₱0.00 ✅ Fully Settled' : fmt(remaining)}</span></div>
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
            // Only one payment type may be selected — reset every card/block,
            // then show the one that was just picked.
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

    // Receipt method toggle
    const receiptEmailRadio = document.getElementById('receiptEmail');
    const receiptPrintRadio = document.getElementById('receiptPrint');
    const emailFieldsWrapper = document.getElementById('emailFieldsWrapper');
    const printInfoWrapper = document.getElementById('printInfoWrapper');
    const optionEmailLabel = document.getElementById('optionEmailLabel');
    const optionPrintLabel = document.getElementById('optionPrintLabel');
    function updateReceiptUI() {
        const isEmail = receiptEmailRadio.checked;
        emailFieldsWrapper.style.display = isEmail ? 'block' : 'none';
        printInfoWrapper.style.display = isEmail ? 'none' : 'block';
        optionEmailLabel.classList.toggle('selected', isEmail);
        optionPrintLabel.classList.toggle('selected', !isEmail);
    }
    receiptEmailRadio.addEventListener('change', updateReceiptUI);
    receiptPrintRadio.addEventListener('change', updateReceiptUI);
    updateReceiptUI();

    // Submit confirm
    document.getElementById('btnAddPayment').addEventListener('click', function () {
        const form = document.getElementById('addPaymentForm');
        if (!form.checkValidity()) {
            form.reportValidity();
            return;
        }
        Swal.fire({
            title: 'Confirm Payment',
            html: gtTypes.textContent + '<br><br><strong>Amount: ' + gtValue.textContent + '</strong><br><small class="text-muted">This will be recorded under ONE OR# receipt.</small>',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Yes, Record Payment',
            confirmButtonColor: '#059669',
        }).then(r => { if (r.isConfirmed) form.submit(); });
    });
});
</script>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>