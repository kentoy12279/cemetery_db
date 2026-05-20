<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle       = 'Add Payment to Record';
$pageDescription = 'LGU-compliant payment entry | Auto OR# | Per-type balance | Email or Print Receipt';

$ALL_PARTICULARS = ['New Niche', 'Maintenance Fee', 'Exhume'];

define('LGU_EXHUME_FEE', 220.00);
$EXACT_EXHUME_FEE = 220.00;

$error    = '';
$success  = '';
$record   = null;
$recordId = (int)($_GET['record_id'] ?? 0);

// ─────────────────────────────────────────────────────────────────────────────
// HELPER: Calculate years unpaid for a record (inline, safe fallback)
// ─────────────────────────────────────────────────────────────────────────────
if (!function_exists('calculateYearsUnpaid')) {
    function calculateYearsUnpaid(int $recordId): int {
        global $db;
        $db->query("SELECT last_payment_date, burial_date FROM cemetery_records WHERE id = :id");
        $db->bind(':id', $recordId);
        $row = $db->single();
        if (!$row) return 0;

        $currentYear = (int)date('Y');

        if (!empty($row['last_payment_date'])) {
            $lastYear = (int)date('Y', strtotime($row['last_payment_date']));
            return max(0, $currentYear - $lastYear - 1);
        } elseif (!empty($row['burial_date'])) {
            $buryYear = (int)date('Y', strtotime($row['burial_date']));
            return max(0, $currentYear - $buryYear);
        }
        return 0;
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// HELPER: Get confirmed maintenance payment years for a record
// ─────────────────────────────────────────────────────────────────────────────
if (!function_exists('getRecordYearsPaid')) {
    function getRecordYearsPaid(int $recordId): array {
        global $db;
        $db->query("
            SELECT DISTINCT coverage_year
            FROM payments
            WHERE record_id = :id
              AND particulars = 'Maintenance Fee'
              AND status = 'confirmed'
        ");
        $db->bind(':id', $recordId);
        $rows = $db->resultSet() ?? [];
        $years = [];
        foreach ($rows as $row) {
            if (!empty($row['coverage_year'])) {
                $parts = explode('-', $row['coverage_year']);
                $yr = (int)$parts[0];
                if ($yr > 1900) $years[] = $yr;
            }
        }
        return $years;
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// HELPER: lock record safely
// ─────────────────────────────────────────────────────────────────────────────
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

// ─────────────────────────────────────────────────────────────────────────────
// 1. LOAD RECORD + COMPUTE PER-TYPE BALANCES
// ─────────────────────────────────────────────────────────────────────────────
if ($recordId > 0) {
    global $db;

    $db->query("SELECT * FROM cemetery_records WHERE id = :id");
    $db->bind(':id', $recordId);
    $record = $db->single();

    if (!$record) {
        $error = 'Record not found. Please select a valid record.';
    } else {

        // ── Per-type dues ──────────────────────────────────────────────────
        $record['niche_due']       = floatval($record['total_due']       ?? 0);
        $record['maintenance_due'] = floatval($record['maintenance_due'] ?? 0);
        $record['exhume_due']      = floatval($record['exhume_due']      ?? 0);

        // ── Per-type confirmed paid ────────────────────────────────────────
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

        // ── FIX: Reconstruct niche_due from payment history when DB column is 0 ──
        if ($record['niche_due'] <= 0 && $record['niche_paid'] > 0) {
            $db->query("
                SELECT COALESCE(MAX(balance_before + amount), 0) AS reconstructed_due
                FROM payments
                WHERE record_id = :id AND particulars = 'New Niche' AND status = 'confirmed'
            ");
            $db->bind(':id', $recordId);
            $recon = $db->single();
            $reconstructed = floatval($recon['reconstructed_due'] ?? 0);
            if ($reconstructed > 0) {
                $record['niche_due'] = $reconstructed;
                $db->query("UPDATE cemetery_records SET total_due = :due WHERE id = :id");
                $db->bind(':due', $record['niche_due']);
                $db->bind(':id',  $recordId);
                $db->execute();
            }
        }

        $record['niche_balance']       = max(0, $record['niche_due']       - $record['niche_paid']);
        $record['maintenance_balance'] = max(0, $record['maintenance_due'] - $record['maintenance_paid']);

        // ── EXHUME / LEASE EXPIRY LOGIC ────────────────────────────────────
        $exhumNotice       = false;
        $leaseExpiry       = null;
        $overdueMaintYears = 0;
        $burialDate        = $record['burial_date'] ?? null;

        if ($burialDate) {
            $leaseExpiry = date('Y-m-d', strtotime($burialDate . ' +5 years'));

            if ($leaseExpiry < date('Y-m-d')) {
                $expiryYear  = (int)date('Y', strtotime($leaseExpiry));
                $currentYear = (int)date('Y');

                $paidMaintYears = getRecordYearsPaid($recordId);

                for ($y = $expiryYear; $y < $currentYear; $y++) {
                    if (!in_array($y, $paidMaintYears)) $overdueMaintYears++;
                }

                if ($overdueMaintYears >= 3) $exhumNotice = true;
            }
        }

        if (($record['status'] ?? '') === 'FOR_PULLOUT') $exhumNotice = true;
        if (floatval($record['exhume_due']) > 0)         $exhumNotice = true;

        if ($exhumNotice) {
            if (floatval($record['exhume_due']) <= 0) {
                $record['exhume_due'] = 0;
            }
        }

        // ── EXHUME BALANCE: total_due minus already paid ──────────────────
        $record['exhume_balance'] = $exhumNotice
            ? max(0, floatval($record['exhume_due']) - $record['exhume_paid'])
            : 0;

        // ── EXHUME FULLY PAID FLAG ─────────────────────────────────────────
        $record['exhume_fully_paid'] = (
            $record['exhume_due'] > 0 &&
            $record['exhume_balance'] <= 0 &&
            $record['exhume_paid'] > 0
        );

        $nicheFullyPaid = ($record['niche_due'] > 0 && $record['niche_balance'] <= 0);

        $record['lease_expiry']        = $leaseExpiry;
        $record['overdue_maint_years'] = $overdueMaintYears;
        $record['exhum_notice']        = $exhumNotice;
        $record['show_exhume']         = $exhumNotice && !$record['exhume_fully_paid'];
        $record['niche_fully_paid']    = $nicheFullyPaid;

        // ─────────────────────────────────────────────────────────────────
        // PAYMENT MONITORING SYSTEM — LGU Pull-Out Policy
        // ─────────────────────────────────────────────────────────────────
        $monitorStatus       = 'ACTIVE';
        $monitorNotification = null;
        $today               = date('Y-m-d');

        $lastPaymentDate = $record['last_payment_date'] ?? null;

        // ── Fetch last New Niche payment date ──────────────────────────────
        $db->query("
            SELECT MAX(date_paid) AS last_niche_date
            FROM payments
            WHERE record_id = :rid AND particulars = 'New Niche' AND status = 'confirmed'
        ");
        $db->bind(':rid', $recordId);
        $nicheRow       = $db->single();
        $lastNicheDate  = $nicheRow['last_niche_date'] ?? null;
        $hasNichePayment = !empty($lastNicheDate);

        // ── Compute years elapsed for the correct anchor ───────────────────
        $yearsElapsed = 0;
        $coverageExpired = false;

        if ($hasNichePayment) {
            $yearsElapsed = (time() - strtotime($lastNicheDate)) / (365.25 * 86400);
            $coverageExpired = ($yearsElapsed >= 3);
        } elseif ($burialDate) {
            $yearsElapsed = (time() - strtotime($burialDate)) / (365.25 * 86400);
        }

        // Legacy yearsUnpaid
        $yearsUnpaid = 0;
        if (!empty($lastPaymentDate)) {
            $lastYear    = (int)date('Y', strtotime($lastPaymentDate));
            $currentYear = (int)date('Y');
            $yearsUnpaid = max(0, $currentYear - $lastYear - 1);
        } elseif (!empty($burialDate)) {
            $buryYear    = (int)date('Y', strtotime($burialDate));
            $currentYear = (int)date('Y');
            $yearsUnpaid = max(0, $currentYear - $buryYear);
        }

        $nextDueDate = null;
        if (!empty($lastPaymentDate)) {
            $nextDueDate = date('Y-m-d', strtotime($lastPaymentDate . ' +1 year'));
        } elseif (!empty($leaseExpiry)) {
            $nextDueDate = $leaseExpiry;
        }

        $daysUntilDue = ($nextDueDate !== null)
            ? (int)((strtotime($nextDueDate) - strtotime($today)) / 86400)
            : null;

        // ── Pull-Out detection ─────────────────────────────────────────────
        $isPullout = false;

        if ($hasNichePayment) {
            $isPullout = ($yearsElapsed >= 3);
        } elseif ($burialDate) {
            $isPullout = ($yearsElapsed >= 5);
        }
        if (($record['status'] ?? '') === 'FOR_PULLOUT') $isPullout = true;

        // ── Grace period detection ─────────────────────────────────────────
        $isGracePeriod = false;

        if ($hasNichePayment) {
            $isGracePeriod = (
                $coverageExpired &&
                $yearsElapsed >= 0 &&
                $yearsElapsed < 3
            );
        } elseif ($burialDate) {
            $isGracePeriod = (
                $yearsElapsed >= 4 &&
                $yearsElapsed < 5
            );
        }

        // ── Renewal due: next due date approaching (≤7 days) ──
        $isRenewalDueSoon = (!$isPullout && !$isGracePeriod && $daysUntilDue !== null && $daysUntilDue >= 0 && $daysUntilDue <= 7);

        // ── Pull-Out Notice ──
        if ($isPullout) {
            $anchorYears = (int)floor($yearsElapsed);
            $anchorLabel = $burialDate ? 'burial date ' . date('M j, Y', strtotime($burialDate)) : ($lastPaymentDate ? 'last payment on ' . date('M j, Y', strtotime($lastPaymentDate)) : 'record creation');
            $monitorStatus = 'FOR_PULLOUT';
            $monitorNotification = [
                'type'    => 'pullout',
                'icon'    => '⚫',
                'title'   => 'PULL-OUT NOTICE — CRITICAL ALERT',
                'message' => "Record for <strong>" . htmlspecialchars($record['deceased_name']) . "</strong> has had <strong>no renewal payment for {$anchorYears} years</strong> (since {$anchorLabel})."
                    . "<br>📋 <strong>LGU Policy:</strong> " . ($hasNichePayment ? "3-year renewal window exceeded since last New Niche payment." : "No New Niche payment received within 5 years of burial.") . " This niche is <strong>subject for Pull-Out</strong>."
                    . "<br>🔄 To reinstate, process a <strong>New Niche</strong> renewal payment. Immediate action required."
                    . ($record['exhum_notice'] ? "<br>⚰ <strong>Exhumation Notice</strong> is also active for this record." : ""),
                'class'   => 'monitor-pullout',
            ];
        }
        // ── Grace Period Warning ──
        elseif ($isGracePeriod) {
            $maintBal = $record['maintenance_balance'];

            if ($hasNichePayment) {
                $graceYearsUsed      = $yearsElapsed;
                $graceYearsRemaining = max(0, 3.0 - $graceYearsUsed);

                if ($graceYearsRemaining <= 1.0) {
                    $monitorStatus = 'DELINQUENT';
                    $monitorNotification = [
                        'type'    => 'delinquent',
                        'icon'    => '❌',
                        'title'   => 'OVERDUE ALERT — PULL-OUT IMMINENT',
                        'message' => "This record is <strong>" . number_format($graceYearsUsed, 1) . " year(s)</strong> since last New Niche payment. Only <strong>" . number_format($graceYearsRemaining, 1) . " year(s)</strong> remain before Pull-Out."
                            . "<br>🔄 Process a <strong>New Niche</strong> renewal to avoid Pull-Out."
                            . ($maintBal > 0 ? "<br>💰 Outstanding Balance: <strong>₱" . number_format($maintBal, 2) . "</strong>" : ""),
                        'class'   => 'monitor-delinquent',
                    ];
                } else {
                    $monitorStatus = 'DELINQUENT';
                    $monitorNotification = [
                        'type'    => 'delinquent',
                        'icon'    => '⚠️',
                        'title'   => 'WARNING — RENEWAL GRACE PERIOD ACTIVE',
                        'message' => "This record is in the <strong>renewal window</strong> since last New Niche payment. <br>📅 <strong>" . number_format($graceYearsRemaining, 1) . " year(s) remaining</strong> to renew before Pull-Out is triggered."
                            . "<br>🔄 To renew, process a <strong>New Niche</strong> payment (not Maintenance Fee)."
                            . ($maintBal > 0 ? "<br>💰 Outstanding Balance: <strong>₱" . number_format($maintBal, 2) . "</strong>" : ""),
                        'class'   => 'monitor-delinquent',
                    ];
                }

            } else {
                $graceYearsUsed      = $yearsElapsed;
                $graceYearsRemaining = max(0, 5.0 - $graceYearsUsed);

                if ($graceYearsRemaining <= 1.0) {
                    $monitorStatus = 'DELINQUENT';
                    $monitorNotification = [
                        'type'    => 'delinquent',
                        'icon'    => '❌',
                        'title'   => 'OVERDUE ALERT — PULL-OUT IMMINENT',
                        'message' => "No New Niche payment received. <strong>" . number_format($graceYearsUsed, 1) . " year(s)</strong> have passed since burial. Only <strong>" . number_format($graceYearsRemaining, 1) . " year(s)</strong> remain before Pull-Out."
                            . "<br>🔄 Process a <strong>New Niche</strong> payment to avoid Pull-Out."
                            . ($maintBal > 0 ? "<br>💰 Outstanding Balance: <strong>₱" . number_format($maintBal, 2) . "</strong>" : ""),
                        'class'   => 'monitor-delinquent',
                    ];
                } else {
                    $monitorStatus = 'DELINQUENT';
                    $monitorNotification = [
                        'type'    => 'delinquent',
                        'icon'    => '⚠️',
                        'title'   => 'WARNING — APPROACHING PULL-OUT',
                        'message' => "No New Niche payment received. <br>📅 <strong>" . number_format($graceYearsRemaining, 1) . " year(s) remaining</strong> before the 5-year pull-out trigger."
                            . "<br>🔄 To avoid Pull-Out, process a <strong>New Niche</strong> payment."
                            . ($maintBal > 0 ? "<br>💰 Outstanding Balance: <strong>₱" . number_format($maintBal, 2) . "</strong>" : ""),
                        'class'   => 'monitor-delinquent',
                    ];
                }
            }
        }
        // ── Legacy overdue ──
        elseif (
            $nextDueDate !== null &&
            $nextDueDate < $today &&
            ($overdueMaintYears >= 1 || $yearsUnpaid >= 1)
        ) {
            $monitorStatus = 'DELINQUENT';
            $maintBal      = $record['maintenance_balance'];
            $monitorNotification = [
                'type'    => 'delinquent',
                'icon'    => '❌',
                'title'   => 'OVERDUE PAYMENT NOTICE',
                'message' => "Payment for <strong>" . htmlspecialchars($record['deceased_name']) . "</strong> is overdue since <strong>"
                    . date('M j, Y', strtotime($nextDueDate)) . "</strong>.<br>"
                    . "💰 Outstanding Balance: <strong>₱" . number_format($maintBal, 2) . "</strong>",
                'class'   => 'monitor-delinquent',
            ];
        }
        // ── Due Soon ──
        elseif ($isRenewalDueSoon) {
            $monitorStatus = 'DUE';
            $monitorNotification = [
                'type'    => 'due',
                'icon'    => '⚠️',
                'title'   => 'UPCOMING PAYMENT DUE',
                'message' => "Reminder: Payment for <strong>" . htmlspecialchars($record['deceased_name']) . "</strong> is due on <strong>"
                    . date('M j, Y', strtotime($nextDueDate)) . "</strong> (<strong>{$daysUntilDue} day(s)</strong> remaining). "
                    . "Please settle before the deadline to avoid penalties.",
                'class'   => 'monitor-due',
            ];
        }

        $record['monitor_status']       = $monitorStatus;
        $record['monitor_notification'] = $monitorNotification;
        $record['years_unpaid']         = $yearsUnpaid;
        $record['next_due_date']        = $nextDueDate;
        $record['days_until_due']       = $daysUntilDue;

        $record['allow_new_niche_renewal'] = $isGracePeriod || $isPullout;

        // ── Build ALLOWED payment types ────────────────────────────────────
        $allowedParticulars = [];
        if (!$nicheFullyPaid || $record['allow_new_niche_renewal']) {
            $allowedParticulars[] = 'New Niche';
        }
        if (!$record['allow_new_niche_renewal']) {
            $allowedParticulars[] = 'Maintenance Fee';
        }
        if ($record['show_exhume']) $allowedParticulars[] = 'Exhume';
        $record['allowed_particulars'] = $allowedParticulars;

        $record['suggested_year_from'] = (int)date('Y');
        $record['suggested_year_to']   = (int)date('Y') + 4;

        $locParts = [];
        if (!empty($record['block']))      $locParts[] = 'Block ' . $record['block'];
        if (!empty($record['lot']))        $locParts[] = 'Lot '   . $record['lot'];
        if (!empty($record['grave_type'])) $locParts[] = $record['grave_type'];
        $record['location_display'] = implode(' • ', $locParts) ?: '—';

        $db->query("
            SELECT particulars, SUM(amount) AS total
            FROM payments
            WHERE record_id = :id AND status = 'confirmed'
            GROUP BY particulars
        ");
        $db->bind(':id', $recordId);
        $chartData = $db->resultSet() ?? [];
        $record['chart_labels']  = array_column($chartData, 'particulars');
        $record['chart_amounts'] = array_column($chartData, 'total');

        $db->query("
            SELECT DATE_FORMAT(date_paid, '%b %Y') AS month_label, SUM(amount) AS total
            FROM payments
            WHERE record_id = :id AND status = 'confirmed'
            GROUP BY DATE_FORMAT(date_paid, '%Y-%m')
            ORDER BY MIN(date_paid) DESC
            LIMIT 6
        ");
        $db->bind(':id', $recordId);
        $monthlyData = array_reverse($db->resultSet() ?? []);
        $record['monthly_labels']  = array_column($monthlyData, 'month_label');
        $record['monthly_amounts'] = array_column($monthlyData, 'total');
    }
} else {
    $error = 'No record ID provided.';
}

// ─────────────────────────────────────────────────────────────────────────────
// 2. PROCESS POST
// ─────────────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $record) {
    global $db;

    $particulars        = sanitize($_POST['particulars']       ?? '');
    $amount             = floatval($_POST['amount']            ?? 0);
    $total_due_input    = floatval($_POST['total_due']         ?? 0);
    $payer_name         = sanitize($_POST['payer_name']        ?? $record['payer_name'] ?? '');
    $payer_contact      = sanitize($_POST['payer_contact']     ?? $record['payer_contact'] ?? '');
    $payer_email        = sanitize($_POST['payer_email']       ?? '');
    $manual_or_number   = sanitize($_POST['manual_or_number']  ?? '');
    $date_paid          = sanitize($_POST['date_paid']         ?? date('Y-m-d'));
    $coverage_year_from = (int)($_POST['coverage_year_from']   ?? date('Y'));
    $coverage_year_to   = (int)($_POST['coverage_year_to']     ?? (date('Y') + 4));
    $remarks            = sanitize($_POST['remarks']           ?? '');
    $send_email         = isset($_POST['send_email_notification']);

    $coverage_year_range = $coverage_year_from . '-' . $coverage_year_to;

    $validationErrors = [];

    if (empty($payer_name))
        $validationErrors[] = 'Payer name is required.';

    if ($particulars === 'Exhume' && !$record['show_exhume'])
        $validationErrors[] = 'Exhume payment is not available for this record (no exhumation notice active or already fully paid).';

    if (!in_array($particulars, $record['allowed_particulars'] ?? $ALL_PARTICULARS))
        $validationErrors[] = 'Invalid or unavailable payment type for this record.';

    if ($particulars === 'New Niche' && $record['niche_fully_paid'] && empty($record['allow_new_niche_renewal']))
        $validationErrors[] = 'Niche payment is already fully settled for this record.';

    if ($amount <= 0)          $validationErrors[] = 'Amount must be greater than 0.';
    if ($total_due_input <= 0) $validationErrors[] = 'Total Due must be greater than 0.';

    // ── For Exhume: amount cannot exceed the REMAINING balance ──
    if ($particulars === 'Exhume' && empty($validationErrors)) {
        $exhume_already_paid  = $record['exhume_paid'];
        $exhume_true_balance  = max(0, $total_due_input - $exhume_already_paid);
        if ($amount > $exhume_true_balance && $exhume_true_balance > 0) {
            $validationErrors[] = 'Amount Paid Now (₱' . number_format($amount, 2) . ') cannot exceed the remaining Exhume balance (₱' . number_format($exhume_true_balance, 2) . ').';
        }
    }

    // ── For all types: amount must not exceed total due ────────────────────
    if ($particulars !== 'Exhume' && $amount > $total_due_input && $total_due_input > 0)
        $validationErrors[] = 'Amount Paid Now (₱' . number_format($amount, 2) . ') cannot exceed Total Due (₱' . number_format($total_due_input, 2) . ').';

    if (empty($date_paid) || !DateTime::createFromFormat('Y-m-d', $date_paid))
        $validationErrors[] = 'Invalid payment date.';
    elseif ($date_paid > date('Y-m-d'))
        $validationErrors[] = 'Payment date cannot be in the future.';

    if (!empty($payer_email) && !filter_var($payer_email, FILTER_VALIDATE_EMAIL))
        $validationErrors[] = 'Invalid payer email address.';

    if ($coverage_year_from < 1900 || $coverage_year_from > date('Y') + 50)
        $validationErrors[] = 'Coverage start year out of range.';
    if ($coverage_year_to < 1900 || $coverage_year_to > date('Y') + 50)
        $validationErrors[] = 'Coverage end year out of range.';
    if ($coverage_year_from > $coverage_year_to)
        $validationErrors[] = 'Coverage year "From" must not be later than "To".';

    if ($particulars === 'New Niche' && empty($validationErrors)) {
        $yearSpan = ($coverage_year_to - $coverage_year_from) + 1;
        if ($yearSpan < 5)
            $validationErrors[] = 'LGU Rule: Minimum 5-year coverage required. Your selection covers only ' . $yearSpan . ' year(s).';

        $annualFee   = floatval(defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 1500);
        $minRequired = $annualFee * 5;
        $alreadyPaid = $record['niche_paid'];
        $totalAfter  = $alreadyPaid + $amount;
        if ($totalAfter < $minRequired)
            $validationErrors[] = 'LGU Rule: Minimum 5-year payment required (₱' . number_format($minRequired, 2) . '). Still short by ₱' . number_format($minRequired - $totalAfter, 2) . '.';
    }

    if ($particulars === 'Maintenance Fee' && empty($validationErrors)) {
        $db->query("
            SELECT id FROM payments
            WHERE record_id = :rid
              AND particulars = 'Maintenance Fee'
              AND coverage_year = :yr
              AND status = 'confirmed'
            LIMIT 1
        ");
        $db->bind(':rid', $recordId);
        $db->bind(':yr',  $coverage_year_range);
        if ($db->single())
            $validationErrors[] = "Maintenance Fee for coverage {$coverage_year_range} has already been paid for this record.";
    }

    if (empty($validationErrors)) {
        try {
            $db->beginTransaction();

            if (!empty($manual_or_number) && preg_match('/^OR-\d{8}-\d{4}$/', $manual_or_number)) {
                $or_number = $manual_or_number;
            } else {
                $or_number = 'OR-' . date('Ymd', strtotime($date_paid)) . '-' . str_pad(rand(1000, 9999), 4, '0', STR_PAD_LEFT);
            }

            $db->query("SELECT id FROM payments WHERE or_number = :or_number AND record_id != :record_id");
            $db->bind(':or_number', $or_number);
            $db->bind(':record_id', $recordId);
            if ($db->single()) {
                $or_number = 'OR-' . date('Ymd', strtotime($date_paid)) . '-' . str_pad(rand(1000, 9999), 4, '0', STR_PAD_LEFT);
            }

            $due_date = date('Y-m-d', strtotime($date_paid . ' +1 year'));

            // ── Balance before/after — correctly account for already-paid amounts ──
            if ($particulars === 'Maintenance Fee') {
                $balance_before = $total_due_input;
                $balance_after  = max(0, $total_due_input - $amount);
            } elseif ($particulars === 'Exhume') {
                $balance_before = max(0, $total_due_input - $record['exhume_paid']);
                $balance_after  = max(0, $balance_before - $amount);
            } else {
                $balance_before = match($particulars) {
                    'New Niche' => $record['niche_balance'],
                    default     => 0,
                };
                $balance_after = max(0, $balance_before - $amount);
            }

            // ── Update dues on record ──────────────────────────────────────
            if ($particulars === 'New Niche' && $record['niche_due'] <= 0) {
                $db->query("UPDATE cemetery_records SET total_due = :due WHERE id = :id");
                $db->bind(':due', $total_due_input);
                $db->bind(':id',  $recordId);
                $db->execute();
            } elseif ($particulars === 'Maintenance Fee') {
                $db->query("UPDATE cemetery_records SET maintenance_due = :due WHERE id = :id");
                $db->bind(':due', $total_due_input);
                $db->bind(':id',  $recordId);
                $db->execute();
            } elseif ($particulars === 'Exhume') {
                $db->query("UPDATE cemetery_records SET exhume_due = :due WHERE id = :id");
                $db->bind(':due', $total_due_input);
                $db->bind(':id',  $recordId);
                $db->execute();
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
            $db->bind(':amount',         $amount);
            $db->bind(':balance_before', $balance_before);
            $db->bind(':balance_after',  $balance_after);
            $db->bind(':date_paid',      $date_paid);
            $db->bind(':coverage_year',  $coverage_year_range);
            $db->bind(':due_date',       $due_date);
            $db->bind(':particulars',    $particulars);
            $db->bind(':remarks',        $remarks ?: null);
            $db->bind(':user_id',        getCurrentUserId() ?: 1);
            $db->execute();
            $paymentId = $db->lastInsertId();

            $db->query("
                UPDATE cemetery_records
                SET last_payment_date = :date_paid, last_payment_update = NOW()
                WHERE id = :record_id
            ");
            $db->bind(':date_paid',  $date_paid);
            $db->bind(':record_id', $recordId);
            $db->execute();

            $db->query("
                SELECT
                    COALESCE(SUM(CASE WHEN particulars = 'New Niche'       THEN amount ELSE 0 END), 0) AS np,
                    COALESCE(SUM(CASE WHEN particulars = 'Maintenance Fee' THEN amount ELSE 0 END), 0) AS mp,
                    COALESCE(SUM(CASE WHEN particulars = 'Exhume'          THEN amount ELSE 0 END), 0) AS ep
                FROM payments
                WHERE record_id = :id AND status = 'confirmed'
            ");
            $db->bind(':id', $recordId);
            $newPaid = $db->single();

            $db->query("SELECT total_due, maintenance_due, exhume_due FROM cemetery_records WHERE id = :id");
            $db->bind(':id', $recordId);
            $dues = $db->single();

            $niche_bal = max(0, floatval($dues['total_due'])       - floatval($newPaid['np']));
            $maint_bal = max(0, floatval($dues['maintenance_due']) - floatval($newPaid['mp']));
            $exhum_bal = max(0, floatval($dues['exhume_due'])      - floatval($newPaid['ep']));

            $allPaid = true;
            if (floatval($dues['total_due'])       > 0 && $niche_bal > 0) $allPaid = false;
            if (floatval($dues['maintenance_due']) > 0 && $maint_bal > 0) $allPaid = false;
            if (floatval($dues['exhume_due'])      > 0 && $exhum_bal > 0) $allPaid = false;

            $newYearsUnpaid = calculateYearsUnpaid($recordId);

            $newPulloutAnchor = null;
            $db->query("SELECT last_payment_date, burial_date FROM cemetery_records WHERE id = :id");
            $db->bind(':id', $recordId);
            $newAnchorRow = $db->single();
            if ($newAnchorRow) {
                $newPulloutAnchor = !empty($newAnchorRow['last_payment_date'])
                    ? $newAnchorRow['last_payment_date']
                    : ($newAnchorRow['burial_date'] ?? null);
            }
            $newYearsElapsed = $newPulloutAnchor
                ? (time() - strtotime($newPulloutAnchor)) / (365.25 * 86400)
                : 0;

            $newStatus = match(true) {
                $allPaid               => 'PAID',
                $newYearsElapsed >= 8  => 'FOR_PULLOUT',
                $newYearsElapsed >= 5  => 'DELINQUENT',
                $newYearsUnpaid >= 1   => 'DUE',
                default                => 'ACTIVE',
            };

            $db->query("UPDATE cemetery_records SET status = :status WHERE id = :id");
            $db->bind(':status', $newStatus);
            $db->bind(':id',     $recordId);
            $db->execute();

            if ($allPaid) {
                lockRecord($recordId, (int)(getCurrentUserId() ?: 1), "Fully paid — all types cleared. OR#{$or_number}");
            }

            $db->commit();

            logAudit(
                getCurrentUserId(),
                'add_payment',
                "Added payment OR#{$or_number} to record #{$recordId} ({$particulars}, ₱" . number_format($amount, 2) . ")"
            );

            // Redirect: Exhume → Permit page only if fully paid (balance_after == 0)
            if ($particulars === 'Exhume' && $balance_after <= 0) {
                header('Location: generate_exhume_permit.php?record_id=' . $recordId . '&payment_id=' . $paymentId . '&or_number=' . urlencode($or_number));
                exit;
            }

            $emailSent        = false;
            $coverage_display = $coverage_year_range;

            if ($send_email && !empty($payer_email) && filter_var($payer_email, FILTER_VALIDATE_EMAIL)) {
                $subject   = "Payment Receipt — OR#{$or_number} | " . (defined('SITE_NAME') ? SITE_NAME : 'Cemetery Records System');
                $emailBody = buildEmailReceipt($record, $or_number, $particulars, $coverage_display, $date_paid, $amount, $balance_before, $balance_after, $remarks);
                if (sendEmail($payer_email, $subject, $emailBody)) {
                    $emailSent = true;
                    logAudit(getCurrentUserId(), 'payment_email_sent', "Email receipt sent to {$payer_email} for OR#{$or_number}");
                }
            }

            if (!$emailSent) {
                header('Location: print_receipt.php?record_id=' . $recordId . '&payment_id=' . $paymentId . '&autoprint=1');
                exit;
            } else {
                header('Location: payments_history.php?status=added&email=sent');
                exit;
            }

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

// ─────────────────────────────────────────────────────────────────────────────
// BUILD EMAIL RECEIPT HTML
// ─────────────────────────────────────────────────────────────────────────────
function buildEmailReceipt($record, $or_number, $particulars, $coverage_display, $date_paid, $amount, $balance_before, $balance_after, $remarks) {
    $siteName   = defined('SITE_NAME') ? SITE_NAME : 'Cemetery Records Management System';
    $remarksRow = !empty($remarks)
        ? "<tr><td>Remarks</td><td>" . htmlspecialchars($remarks) . "</td></tr>"
        : '';

    return "<!DOCTYPE html><html><head><meta charset='UTF-8'></head>
    <body style='font-family:Arial,sans-serif;background:#f4f4f4;'>
    <div style='max-width:600px;margin:30px auto;background:#fff;border-radius:10px;overflow:hidden;box-shadow:0 2px 12px rgba(0,0,0,.1);'>
        <div style='background:#1a3c5e;color:#fff;padding:28px 32px;'>
            <h1 style='margin:0;font-size:22px;'>🏛 Payment Receipt</h1>
            <p style='margin:4px 0 0;opacity:.8;font-size:13px;'>{$siteName}</p>
        </div>
        <div style='padding:28px 32px;'>
            <table style='width:100%;border-collapse:collapse;font-size:14px;'>
                <tr><td style='padding:8px;color:#666;'>OR Number</td><td style='font-weight:700;'>" . htmlspecialchars($or_number) . "</td></tr>
                <tr><td style='padding:8px;color:#666;'>Deceased</td><td>" . htmlspecialchars($record['deceased_name']) . "</td></tr>
                <tr><td style='padding:8px;color:#666;'>Payment Type</td><td>" . htmlspecialchars($particulars) . "</td></tr>
                <tr><td style='padding:8px;color:#666;'>Coverage Year</td><td>📅 " . htmlspecialchars($coverage_display) . "</td></tr>
                <tr><td style='padding:8px;color:#666;'>Date Paid</td><td>" . date('F j, Y', strtotime($date_paid)) . "</td></tr>
                <tr style='background:#f0fdf4;'><td style='padding:8px;color:#666;'>Amount Paid</td>
                    <td style='color:#15803d;font-weight:700;font-size:16px;'>₱" . number_format($amount, 2) . "</td></tr>
                <tr><td style='padding:8px;color:#666;'>Previous Balance</td><td>₱" . number_format($balance_before, 2) . "</td></tr>
                <tr><td style='padding:8px;color:#666;'>Remaining Balance</td>
                    <td style='color:" . ($balance_after <= 0 ? '#15803d' : '#dc2626') . ";font-weight:700;'>
                        ₱" . number_format($balance_after, 2) . ($balance_after <= 0 ? ' ✅' : '') . "
                    </td></tr>
                {$remarksRow}
            </table>
        </div>
        <div style='background:#f8fafc;padding:16px 32px;text-align:center;font-size:12px;color:#94a3b8;border-top:1px solid #e2e8f0;'>
            &copy; " . date('Y') . " {$siteName} | Processed " . date('F j, Y g:i A') . "
        </div>
    </div></body></html>";
}
?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600;700;800&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<style>
:root {
    --clr-bg:      #f0f2f7;
    --clr-surface: #ffffff;
    --clr-border:  #e4e8f0;
    --clr-text:    #1a1f36;
    --clr-sub:     #5a6072;
    --clr-blue:    #2563eb;
    --clr-green:   #059669;
    --clr-amber:   #d97706;
    --clr-red:     #dc2626;
    --clr-purple:  #7c3aed;
    --clr-navy:    #0f172a;
    --radius-lg:   16px;
    --radius-md:   10px;
    --shadow-sm:   0 1px 4px rgba(0,0,0,.06);
    --shadow-md:   0 4px 18px rgba(0,0,0,.08);
    --shadow-lg:   0 8px 32px rgba(0,0,0,.12);
}

* { box-sizing: border-box; }
body { font-family: 'DM Sans', sans-serif; background: var(--clr-bg); color: var(--clr-text); }

/* ── PAGE HEADER ── */
.ap-header {
    background: linear-gradient(135deg, #0f172a 0%, #1e3a5f 50%, #1d4ed8 100%);
    border-radius: var(--radius-lg);
    padding: 1.5rem 2rem;
    margin-bottom: 1.5rem;
    color: #fff;
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 1rem;
    box-shadow: 0 4px 24px rgba(15,23,42,.25);
}
.ap-header h2 { margin: 0; font-size: 1.5rem; font-weight: 800; color: #fff; letter-spacing: -.025em; }
.ap-header h2 small { font-size: .85rem; opacity: .75; font-weight: 400; }
.ap-header .record-badge {
    background: rgba(255,255,255,.12);
    border: 1px solid rgba(255,255,255,.2);
    border-radius: 8px;
    padding: .35rem .9rem;
    font-size: .8rem;
    font-weight: 600;
    letter-spacing: .03em;
}

/* ── MONITOR BANNERS ── */
.monitor-banner {
    border-radius: var(--radius-md);
    padding: 1rem 1.25rem;
    margin-bottom: 1.25rem;
    display: flex;
    align-items: flex-start;
    gap: 1rem;
}
.monitor-banner .mb-icon  { font-size: 1.8rem; flex-shrink: 0; line-height: 1; }
.monitor-banner .mb-title { font-weight: 800; font-size: .95rem; margin-bottom: .25rem; }
.monitor-banner .mb-msg   { font-size: .85rem; line-height: 1.6; }

.monitor-active     { background: #ecfdf5; border: 1.5px solid #6ee7b7; color: #065f46; }
.monitor-due        { background: #fffbeb; border: 1.5px solid #fcd34d; color: #78350f; }
.monitor-delinquent { background: #fef2f2; border: 1.5px solid #fca5a5; color: #7f1d1d; }
.monitor-pullout    { background: #0f172a; border: 1.5px solid #334155; color: #f1f5f9; animation: pulse-dark 2s infinite; }
@keyframes pulse-dark { 0%,100%{ border-color:#334155 } 50%{ border-color:#ef4444 } }

.monitor-exhume {
    background: linear-gradient(135deg, #450a0a, #7f1d1d);
    border-radius: var(--radius-md);
    padding: 1rem 1.25rem;
    color: #fff;
    margin-bottom: 1.25rem;
    display: flex;
    align-items: flex-start;
    gap: 1rem;
}

/* ── RECORD INFO CARD ── */
.record-card {
    background: var(--clr-surface);
    border-radius: var(--radius-lg);
    border: 1px solid var(--clr-border);
    box-shadow: var(--shadow-md);
    margin-bottom: 1.5rem;
    overflow: hidden;
}
.record-card-header {
    background: linear-gradient(90deg, #0f172a, #1e3a5f);
    padding: .9rem 1.5rem;
    color: #fff;
    display: flex;
    align-items: center;
    gap: .75rem;
}
.record-card-header h5 { margin: 0; font-size: 1rem; font-weight: 700; }
.record-card-body { padding: 1.25rem 1.5rem; }

.detail-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: .5rem 1.5rem; margin-bottom: 1.25rem; }
.detail-label { font-size: .7rem; text-transform: uppercase; letter-spacing: .06em; color: var(--clr-sub); font-weight: 600; margin-bottom: 2px; }
.detail-value { font-size: .88rem; font-weight: 600; color: var(--clr-text); }

/* ── BALANCE CARDS ── */
.balance-row { display: grid; grid-template-columns: repeat(3, 1fr); gap: .75rem; }
@media (max-width: 576px) { .balance-row { grid-template-columns: 1fr; } }

.bal-tile {
    border-radius: var(--radius-md);
    padding: 1rem;
    border: 2px solid;
    transition: transform .2s, box-shadow .2s;
    position: relative;
    overflow: hidden;
    cursor: default;
}
.bal-tile:hover        { transform: translateY(-2px); box-shadow: var(--shadow-lg); }
.bal-tile.active-type  { transform: scale(1.04); }
.bal-tile-niche        { background: #eff6ff; border-color: #93c5fd; }
.bal-tile-maint        { background: #fffbeb; border-color: #fcd34d; }
.bal-tile-exhum        { background: #fff1f2; border-color: #fca5a5; }
.bal-tile-disabled     { opacity: .3; filter: grayscale(1); pointer-events: none; }

.bal-tile-icon   { font-size: 1.4rem; margin-bottom: .4rem; }
.bal-tile-label  { font-size: .68rem; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; margin-bottom: .35rem; }
.bal-tile-amount { font-family: 'DM Mono', monospace; font-size: 1.25rem; font-weight: 700; line-height: 1; }
.bal-tile-sub    { font-size: .68rem; margin-top: .3rem; opacity: .75; }

.paid-badge {
    position: absolute; top: -6px; right: -6px;
    background: #10b981; color: #fff;
    font-size: .58rem; font-weight: 800;
    padding: 2px 8px; border-radius: 10px;
}
.notice-badge {
    position: absolute; top: -6px; right: -6px;
    background: #dc2626; color: #fff;
    font-size: .58rem; font-weight: 800;
    padding: 2px 8px; border-radius: 10px;
    animation: pulse 1.5s infinite;
}
@keyframes pulse { 0%,100%{ opacity:1 } 50%{ opacity:.6 } }

/* ── FORM SECTIONS ── */
.form-section {
    background: var(--clr-surface);
    border-radius: var(--radius-lg);
    border: 1px solid var(--clr-border);
    box-shadow: var(--shadow-sm);
    padding: 1.5rem;
    margin-bottom: 1.25rem;
}
.section-title {
    font-size: .88rem;
    font-weight: 700;
    color: var(--clr-text);
    margin-bottom: 1.25rem;
    padding-bottom: .75rem;
    border-bottom: 2px solid var(--clr-blue);
    display: flex;
    align-items: center;
    gap: .5rem;
}
.form-label { font-size: .8rem; font-weight: 600; color: var(--clr-text) !important; margin-bottom: .35rem; }
.form-control, .form-select {
    font-size: .88rem;
    border-radius: 8px;
    border-color: var(--clr-border);
    color: var(--clr-text) !important;
    background: #fff !important;
    transition: border-color .2s, box-shadow .2s;
}
.form-control:focus, .form-select:focus {
    border-color: var(--clr-blue);
    box-shadow: 0 0 0 3px rgba(37,99,235,.1);
    outline: none;
}
.form-select option { color: #111 !important; background: #fff; }
input[readonly] { background: #f8fafc !important; color: #94a3b8 !important; cursor: not-allowed !important; }

/* ── TYPE INDICATOR ── */
.type-bar {
    border-radius: 8px;
    padding: .75rem 1rem;
    font-size: .82rem;
    display: none;
    margin-top: .5rem;
    border: 2px solid;
}
.type-bar.type-niche       { background: #eff6ff; border-color: #3b82f6; color: #1e40af; }
.type-bar.type-maintenance { background: #fffbeb; border-color: #f59e0b; color: #78350f; }
.type-bar.type-exhume      { background: #fff1f2; border-color: #ef4444; color: #991b1b; }

/* ── AMOUNT PREVIEW ── */
.amount-preview {
    background: #f0fdf4;
    border: 1px solid #86efac;
    border-radius: 8px;
    padding: .5rem .75rem;
    margin-top: .5rem;
    font-weight: 700;
    color: #15803d;
    font-size: .82rem;
    display: none;
}

/* ── PARTIAL PAYMENT BALANCE BOX ── */
.partial-balance-box {
    border-radius: 10px;
    padding: 1rem 1.25rem;
    margin-top: .75rem;
    display: none;
    border: 2px solid;
}
.partial-balance-box.has-balance {
    background: linear-gradient(135deg, #fffbeb, #fef3c7);
    border-color: #f59e0b;
}
.partial-balance-box.fully-paid {
    background: linear-gradient(135deg, #f0fdf4, #dcfce7);
    border-color: #22c55e;
}
.partial-balance-box.exhume-partial {
    background: linear-gradient(135deg, #fff1f2, #ffe4e6);
    border-color: #ef4444;
}
.partial-balance-box.exhume-paid {
    background: linear-gradient(135deg, #f0fdf4, #dcfce7);
    border-color: #22c55e;
}
.pbb-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: .3rem 0;
    font-size: .85rem;
}
.pbb-row + .pbb-row {
    border-top: 1px dashed rgba(0,0,0,.08);
}
.pbb-label { color: #6b7280; font-weight: 500; }
.pbb-value { font-family: 'DM Mono', monospace; font-weight: 700; }
.pbb-total-row {
    background: rgba(0,0,0,.04);
    border-radius: 6px;
    padding: .45rem .6rem;
    margin-top: .5rem;
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.pbb-total-label { font-size: .8rem; font-weight: 800; text-transform: uppercase; letter-spacing: .04em; }
.pbb-total-value { font-family: 'DM Mono', monospace; font-size: 1.1rem; font-weight: 800; }
.pbb-status-pill {
    display: inline-flex;
    align-items: center;
    gap: .35rem;
    padding: .2rem .7rem;
    border-radius: 20px;
    font-size: .7rem;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: .05em;
    margin-top: .5rem;
}
.pbb-partial-pill { background: #fef3c7; color: #92400e; border: 1px solid #f59e0b; }
.pbb-paid-pill    { background: #d1fae5; color: #065f46; border: 1px solid #34d399; }
.pbb-exhume-partial-pill { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }

/* ── NEW NICHE BALANCE BREAKDOWN BOX ── */
.niche-balance-box {
    border-radius: 10px;
    padding: 1rem 1.25rem;
    margin-top: .75rem;
    display: none;
    border: 2px solid;
}
.niche-balance-box.niche-has-balance {
    background: linear-gradient(135deg, #eff6ff, #dbeafe);
    border-color: #3b82f6;
}
.niche-balance-box.niche-fully-paid {
    background: linear-gradient(135deg, #f0fdf4, #dcfce7);
    border-color: #22c55e;
}
.nbb-header {
    font-size: .78rem;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: .05em;
    color: #1e40af;
    margin-bottom: .6rem;
    display: flex;
    align-items: center;
    justify-content: space-between;
}
.nbb-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: .28rem 0;
    font-size: .84rem;
    border-bottom: 1px dashed rgba(37,99,235,.12);
}
.nbb-row:last-of-type { border-bottom: none; }
.nbb-label { color: #4b5563; font-weight: 500; }
.nbb-value { font-family: 'DM Mono', monospace; font-weight: 700; }
.nbb-separator {
    height: 1px;
    background: rgba(37,99,235,.15);
    margin: .4rem 0;
}
.nbb-final-row {
    background: rgba(37,99,235,.08);
    border-radius: 7px;
    padding: .5rem .75rem;
    margin-top: .5rem;
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.nbb-final-label { font-size: .8rem; font-weight: 800; text-transform: uppercase; letter-spacing: .04em; color: #1e3a8a; }
.nbb-final-value { font-family: 'DM Mono', monospace; font-size: 1.15rem; font-weight: 800; }
.nbb-status-pill {
    display: inline-flex;
    align-items: center;
    gap: .35rem;
    padding: .2rem .7rem;
    border-radius: 20px;
    font-size: .7rem;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: .05em;
    margin-top: .5rem;
}
.nbb-balance-pill  { background: #dbeafe; color: #1e40af; border: 1px solid #93c5fd; }
.nbb-settled-pill  { background: #d1fae5; color: #065f46; border: 1px solid #34d399; }
.nbb-warning-pill  { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }

/* ── COVERAGE DISPLAY ── */
.coverage-display {
    background: linear-gradient(135deg, #f0f9ff, #e0f2fe);
    border: 2px solid #38bdf8;
    border-radius: 10px;
    padding: .75rem 1rem;
    font-weight: 700;
    color: #0369a1 !important;
    text-align: center;
    display: none;
    font-size: .88rem;
}
.yr-badge {
    display: inline-block;
    background: #0284c7;
    color: #fff !important;
    border-radius: 6px;
    padding: 2px 10px;
    margin: 0 4px;
}

/* ── RECEIPT TOGGLE ── */
.receipt-toggle { background: #f0f9ff; border: 2px solid #0ea5e9; border-radius: var(--radius-md); padding: 1rem 1.25rem; }
.method-option {
    border: 2px solid var(--clr-border);
    border-radius: 8px;
    padding: .75rem 1rem;
    cursor: pointer;
    transition: all .2s;
    background: #fff;
}
.method-option:hover    { border-color: #0ea5e9; }
.method-option.selected { border-color: #0ea5e9; background: #e0f2fe; }

/* ── SUBMIT BUTTON ── */
#btnAddPayment {
    background: linear-gradient(135deg, #059669, #047857);
    border: none;
    border-radius: 10px;
    padding: .85rem 2.5rem;
    font-size: 1rem;
    font-weight: 700;
    color: #fff;
    transition: all .2s;
    box-shadow: 0 4px 14px rgba(5,150,105,.3);
    cursor: pointer;
}
#btnAddPayment:hover { transform: translateY(-1px); box-shadow: 0 6px 20px rgba(5,150,105,.4); }

/* ── STATUS INDICATOR ── */
.status-indicator {
    display: inline-flex;
    align-items: center;
    gap: .4rem;
    padding: .3rem .85rem;
    border-radius: 20px;
    font-size: .72rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .05em;
}
.si-active     { background: #d1fae5; color: #065f46; }
.si-due        { background: #fef3c7; color: #92400e; }
.si-delinquent { background: #fee2e2; color: #991b1b; }
.si-pullout    { background: #1e293b; color: #f1f5f9; }
.si-paid       { background: #dbeafe; color: #1e40af; }

/* ── CHARTS ── */
.chart-card {
    background: var(--clr-surface);
    border-radius: var(--radius-lg);
    border: 1px solid var(--clr-border);
    box-shadow: var(--shadow-sm);
    padding: 1.25rem;
    height: 100%;
}
.chart-title { font-size: .82rem; font-weight: 700; color: var(--clr-text); margin-bottom: 1rem; display: flex; align-items: center; gap: .4rem; }

/* ── LGU COVERAGE WARNING ── */
#lguCoverageWarning { display: none; }

/* ── EXHUME PERMIT NOTICE ── */
.exhume-permit-notice {
    background: #fdf4ff;
    border: 2px solid #a855f7;
    border-radius: 8px;
    padding: .75rem 1rem;
    font-size: .82rem;
    color: #6b21a8;
    margin-top: .5rem;
    display: none;
}

/* ── EXHUME PARTIAL INFO BOX ── */
.exhume-partial-info {
    background: linear-gradient(135deg, #fff7ed, #ffedd5);
    border: 2px solid #fb923c;
    border-radius: 8px;
    padding: .75rem 1rem;
    font-size: .82rem;
    color: #9a3412;
    margin-top: .5rem;
    display: none;
}

/* ── EXHUME BALANCE HINT ── */
.exhume-balance-hint {
    background: linear-gradient(135deg, #fff1f2, #ffe4e6);
    border: 2px solid #fca5a5;
    border-radius: 8px;
    padding: .6rem .9rem;
    font-size: .8rem;
    color: #991b1b;
    margin-top: .5rem;
    display: none;
}
</style>

<div class="container-fluid px-4 py-3">

    <!-- Page Header -->
    <div class="ap-header mt-2">
        <div>
            <h2>
                <i class="bi bi-plus-circle-fill me-2"></i>
                Add Payment
                <?php if ($record): ?>
                    <small> — <?= htmlspecialchars($record['deceased_name']) ?></small>
                <?php endif; ?>
            </h2>
        </div>
        <div class="d-flex gap-2 align-items-center flex-wrap">
            <?php if ($record): ?>
            <span class="record-badge"><?= htmlspecialchars($record['record_code']) ?></span>
            <?php if (isset($record['monitor_status'])): ?>
            <?php $ms = $record['monitor_status']; ?>
            <span class="status-indicator si-<?= strtolower($ms) ?>">
                <?= match($ms) {
                    'ACTIVE'     => '🟢',
                    'DUE'        => '🟡',
                    'DELINQUENT' => '🔴',
                    'FOR_PULLOUT'=> '⚫',
                    default      => '🟢'
                } ?>
                <?= $ms ?>
            </span>
            <?php endif; ?>
            <?php endif; ?>
            <a href="payments_history.php" class="btn btn-sm btn-light fw-bold">
                <i class="bi bi-arrow-left me-1"></i>Back
            </a>
        </div>
    </div>

    <?php if ($error): ?>
    <div class="alert alert-danger border-0 shadow-sm" style="border-radius:10px;">
        <i class="bi bi-exclamation-triangle-fill me-2"></i><?= $error ?>
    </div>
    <?php endif; ?>

    <?php if (!$record): ?>
    <div class="alert alert-warning" style="border-radius:10px;">
        No record selected. <a href="payments_history.php">Go back to payments</a>.
    </div>
    <?php else: ?>

    <!-- ── MONITORING NOTIFICATIONS ──────────────────────────────────────── -->

    <?php if ($record['monitor_notification']): ?>
    <?php $notif = $record['monitor_notification']; ?>
    <div class="monitor-banner <?= $notif['class'] ?>">
        <div class="mb-icon"><?= $notif['icon'] ?></div>
        <div>
            <div class="mb-title"><?= $notif['title'] ?></div>
            <div class="mb-msg"><?= $notif['message'] ?></div>
        </div>
    </div>
    <?php else: ?>
    <div class="monitor-banner monitor-active">
        <div class="mb-icon">🟢</div>
        <div>
            <div class="mb-title">ACTIVE — Payments Up To Date</div>
            <div class="mb-msg">This record has no overdue balances. All payments are current. No action required.</div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Exhume Notice Banner -->
    <?php if ($record['exhum_notice'] && !$record['exhume_fully_paid']): ?>
    <div class="monitor-exhume">
        <div class="mb-icon">⚰</div>
        <div>
            <strong style="font-size:1rem;">EXHUMATION NOTICE ACTIVE</strong>
            <p class="mb-1 mt-1" style="opacity:.9;font-size:.88rem;">
                This record has <strong><?= $record['overdue_maint_years'] ?> unpaid maintenance year(s)</strong>
                since lease expiry (<?= htmlspecialchars($record['lease_expiry'] ?? '—') ?>).
                <strong>"Exhume"</strong> has been added to the payment type dropdown.
                Partial payments are accepted — enter the total due and the amount being paid now.
            </p>
            <?php if (floatval($record['exhume_due']) > 0): ?>
            <span class="badge" style="background:rgba(255,255,255,.2);font-size:.75rem;">
                📋 Total Exhume Due: <strong>₱<?= number_format($record['exhume_due'], 2) ?></strong>
                <?php if ($record['exhume_paid'] > 0): ?>
                | Already Paid: <strong>₱<?= number_format($record['exhume_paid'], 2) ?></strong>
                | Remaining: <strong>₱<?= number_format($record['exhume_balance'], 2) ?></strong>
                <?php endif; ?>
            </span>
            <?php else: ?>
            <span class="badge" style="background:rgba(255,255,255,.2);font-size:.75rem;">
                ⚠ Enter the Total Due and Amount Paid in the form below
            </span>
            <?php endif; ?>
        </div>
    </div>
    <?php elseif ($record['exhume_fully_paid']): ?>
    <div class="monitor-banner monitor-active">
        <div class="mb-icon">✅</div>
        <div>
            <div class="mb-title">EXHUME PAYMENT FULLY SETTLED</div>
            <div class="mb-msg">"Exhume" removed from dropdown — this type is already fully paid (₱<?= number_format($record['exhume_paid'], 2) ?> paid).</div>
        </div>
    </div>
    <?php elseif ($record['overdue_maint_years'] > 0): ?>
    <div class="monitor-banner monitor-due">
        <div class="mb-icon">🕐</div>
        <div>
            <div class="mb-title">OVERDUE MAINTENANCE NOTICE</div>
            <div class="mb-msg">
                This record has <strong><?= $record['overdue_maint_years'] ?> unpaid maintenance year(s)</strong>
                since lease expiry (<?= htmlspecialchars($record['lease_expiry'] ?? '—') ?>).
                <?php $remaining = 3 - $record['overdue_maint_years']; ?>
                <?php if ($remaining > 0): ?>
                <strong><?= $remaining ?> more year(s)</strong> will trigger an Exhumation Notice.
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($record['niche_fully_paid']): ?>
    <div class="monitor-banner monitor-active">
        <div class="mb-icon">✅</div>
        <div>
            <div class="mb-title">NICHE PAYMENT FULLY SETTLED</div>
            <div class="mb-msg">"New Niche" removed from dropdown — this type is already fully paid.</div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ── RECORD INFO + CHARTS ─────────────────────────────────────────── -->
    <div class="row g-3 mb-3">
        <div class="col-lg-7">
            <div class="record-card">
                <div class="record-card-header">
                    <span style="font-size:1.3rem;">🏛</span>
                    <h5>Record Information</h5>
                </div>
                <div class="record-card-body">
                    <div class="detail-grid">
                        <div class="detail-item">
                            <div class="detail-label">Record Code</div>
                            <div class="detail-value text-primary"><?= htmlspecialchars($record['record_code']) ?></div>
                        </div>
                        <div class="detail-item">
                            <div class="detail-label">Deceased</div>
                            <div class="detail-value"><?= htmlspecialchars($record['deceased_name']) ?></div>
                        </div>
                        <div class="detail-item">
                            <div class="detail-label">Location</div>
                            <div class="detail-value"><?= htmlspecialchars($record['location_display']) ?></div>
                        </div>
                        <div class="detail-item">
                            <div class="detail-label">Burial Date</div>
                            <div class="detail-value"><?= $record['burial_date'] ? htmlspecialchars($record['burial_date']) : '—' ?></div>
                        </div>
                        <div class="detail-item">
                            <div class="detail-label">Lease Expiry</div>
                            <div class="detail-value <?= ($record['lease_expiry'] && $record['lease_expiry'] < date('Y-m-d')) ? 'text-danger' : '' ?>">
                                <?= $record['lease_expiry'] ? htmlspecialchars($record['lease_expiry']) : '—' ?>
                                <?php if ($record['lease_expiry'] && $record['lease_expiry'] < date('Y-m-d')): ?>
                                <span class="badge bg-danger ms-1" style="font-size:.62rem;">Expired</span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="detail-item">
                            <div class="detail-label">Record Status</div>
                            <div class="detail-value">
                                <span class="badge bg-<?= match($record['status'] ?? '') {
                                    'ACTIVE'      => 'success',
                                    'PAID'        => 'primary',
                                    'DUE'         => 'warning',
                                    'DELINQUENT'  => 'danger',
                                    'FOR_PULLOUT' => 'dark',
                                    default       => 'secondary'
                                } ?>">
                                    <?= htmlspecialchars($record['status'] ?? 'Unknown') ?>
                                </span>
                            </div>
                        </div>
                        <?php if (!empty($record['next_due_date'])): ?>
                        <div class="detail-item">
                            <div class="detail-label">Next Due Date</div>
                            <div class="detail-value <?= ($record['days_until_due'] !== null && $record['days_until_due'] <= 7) ? 'text-danger' : '' ?>">
                                <?= htmlspecialchars($record['next_due_date']) ?>
                                <?php if ($record['days_until_due'] !== null && $record['days_until_due'] <= 7): ?>
                                <span class="badge bg-warning text-dark ms-1" style="font-size:.62rem;"><?= $record['days_until_due'] ?>d</span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endif; ?>
                        <?php if (isset($record['years_unpaid']) && $record['years_unpaid'] > 0): ?>
                        <div class="detail-item">
                            <div class="detail-label">Years Unpaid</div>
                            <div class="detail-value text-danger"><?= $record['years_unpaid'] ?> year(s)</div>
                        </div>
                        <?php endif; ?>
                    </div>

                    <!-- Balance Tiles -->
                    <div class="small fw-bold text-secondary mb-2" style="font-size:.73rem;">
                        <i class="bi bi-info-circle-fill text-info me-1"></i>
                        Balances are independent — paying one type does NOT affect others.
                    </div>
                    <div class="balance-row">

                        <!-- Niche -->
                        <div class="bal-tile bal-tile-niche <?= $record['niche_fully_paid'] ? 'bal-tile-disabled' : '' ?>" id="nicheBalCard">
                            <?php if ($record['niche_fully_paid']): ?>
                            <span class="paid-badge">✓ PAID</span>
                            <?php endif; ?>
                            <div class="bal-tile-icon">🏛</div>
                            <div class="bal-tile-label" style="color:#1e40af;">Niche Balance</div>
                            <div class="bal-tile-amount" style="color:#1d4ed8;">₱<?= number_format($record['niche_balance'], 2) ?></div>
                            <div class="bal-tile-sub" style="color:#3b82f6;">
                                Due: ₱<?= number_format($record['niche_due'], 2) ?><br>
                                Paid: ₱<?= number_format($record['niche_paid'], 2) ?>
                            </div>
                        </div>

                        <!-- Maintenance -->
                        <div class="bal-tile bal-tile-maint" id="maintBalCard">
                            <div class="bal-tile-icon">🔧</div>
                            <div class="bal-tile-label" style="color:#92400e;">Maintenance Balance</div>
                            <div class="bal-tile-amount" style="color:#d97706;">₱<?= number_format($record['maintenance_balance'], 2) ?></div>
                            <div class="bal-tile-sub" style="color:#b45309;">
                                Due: ₱<?= number_format($record['maintenance_due'], 2) ?><br>
                                Paid: ₱<?= number_format($record['maintenance_paid'], 2) ?>
                            </div>
                        </div>

                        <!-- Exhume -->
                        <div class="bal-tile bal-tile-exhum <?= (!$record['show_exhume'] && !$record['exhume_fully_paid']) ? 'bal-tile-disabled' : ($record['exhume_fully_paid'] ? 'bal-tile-disabled' : '') ?>" id="exhumeBalCard">
                            <?php if ($record['exhume_fully_paid']): ?>
                            <span class="paid-badge">✓ PAID</span>
                            <?php elseif ($record['show_exhume'] && $record['exhume_balance'] > 0): ?>
                            <span class="notice-badge">⚰ DUE</span>
                            <?php elseif ($record['show_exhume'] && $record['exhume_due'] <= 0): ?>
                            <span class="notice-badge" style="background:#f97316;">⚰ ENTER</span>
                            <?php endif; ?>
                            <div class="bal-tile-icon">⚰</div>
                            <div class="bal-tile-label" style="color:#991b1b;">Exhume Balance</div>
                            <?php if ($record['exhume_fully_paid']): ?>
                                <div class="bal-tile-amount" style="color:#059669;">₱0.00</div>
                                <div class="bal-tile-sub" style="color:#059669;">
                                    Total Paid: ₱<?= number_format($record['exhume_paid'], 2) ?>
                                </div>
                            <?php elseif ($record['show_exhume']): ?>
                                <?php if (floatval($record['exhume_due']) > 0): ?>
                                <div class="bal-tile-amount" style="color:#dc2626;">₱<?= number_format($record['exhume_balance'], 2) ?></div>
                                <div class="bal-tile-sub" style="color:#ef4444;">
                                    Total Due: ₱<?= number_format($record['exhume_due'], 2) ?><br>
                                    Paid: ₱<?= number_format($record['exhume_paid'], 2) ?>
                                </div>
                                <?php else: ?>
                                <div class="bal-tile-amount" style="color:#f97316;">Pending</div>
                                <div class="bal-tile-sub" style="color:#ef4444;">Enter amount in form</div>
                                <?php endif; ?>
                            <?php else: ?>
                            <div class="bal-tile-amount" style="color:#94a3b8;">N/A</div>
                            <div class="bal-tile-sub">No exhume notice</div>
                            <?php endif; ?>
                        </div>

                    </div><!-- /balance-row -->
                </div>
            </div>
        </div>

        <!-- Charts Column -->
        <div class="col-lg-5" style="display:none;">
            <div class="row g-3 h-100">
                <div class="col-12">
                    <div class="chart-card">
                        <div class="chart-title"><i class="bi bi-pie-chart-fill text-primary"></i> Payment Breakdown</div>
                        <div style="height:160px;position:relative;">
                            <canvas id="breakdownChart"></canvas>
                        </div>
                    </div>
                </div>
                <div class="col-12">
                    <div class="chart-card">
                        <div class="chart-title"><i class="bi bi-bar-chart-fill text-success"></i> Payment History</div>
                        <div style="height:140px;">
                            <canvas id="historyChart"></canvas>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ── PAYMENT FORM ─────────────────────────────────────────────────── -->
    <form method="POST" novalidate class="needs-validation" id="addPaymentForm">

        <div class="form-section">
            <div class="section-title">💰 Payment Details</div>
            <div class="row g-3">

                <!-- Payment Type -->
                <div class="col-md-4">
                    <label class="form-label fw-bold">Payment Type <span class="text-danger">*</span></label>
                    <select class="form-select" name="particulars" id="particularsSelect" required>
                        <option value="">— Select Payment Type —</option>
                        <?php foreach ($record['allowed_particulars'] as $pt): ?>
                        <option value="<?= htmlspecialchars($pt) ?>"
                            <?= ($_POST['particulars'] ?? '') === $pt ? 'selected' : '' ?>>
                            <?= htmlspecialchars($pt) ?><?= $pt === 'Exhume' ? ' ⚰' : '' ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="invalid-feedback">Select a payment type.</div>

                    <?php if (!$record['show_exhume'] && !$record['exhume_fully_paid'] && $record['exhum_notice']): ?>
                    <div class="form-text" style="color:#6b7280 !important;">
                        <i class="bi bi-info-circle me-1"></i>Exhume hidden — no exhumation notice.
                        <?php if ($record['overdue_maint_years'] > 0): ?>
                        (<?= 3 - $record['overdue_maint_years'] ?> more overdue year(s) needed.)
                        <?php endif; ?>
                    </div>
                    <?php elseif ($record['exhume_fully_paid']): ?>
                    <div class="form-text" style="color:#059669 !important;">
                        <i class="bi bi-check-circle-fill me-1"></i>Exhume hidden — already fully paid (₱<?= number_format($record['exhume_paid'], 2) ?>).
                    </div>
                    <?php elseif (!$record['show_exhume']): ?>
                    <div class="form-text" style="color:#6b7280 !important;">
                        <i class="bi bi-info-circle me-1"></i>Exhume hidden — no exhumation notice.
                        <?php if ($record['overdue_maint_years'] > 0): ?>
                        (<?= 3 - $record['overdue_maint_years'] ?> more overdue year(s) needed.)
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <div id="exhumePermitNotice" class="exhume-permit-notice">
                        <i class="bi bi-file-earmark-text-fill me-2"></i>
                        <strong>Exhume Payment:</strong> An official Exhume Permit will be generated after the <strong>full amount</strong> is settled. Partial payments are also accepted.
                    </div>
                    <div class="type-bar" id="selectedTypeBar"></div>
                </div>

                <!-- Total Due -->
                <div class="col-md-4">
                    <label class="form-label fw-bold">Total Due (this type) <span class="text-danger">*</span></label>
                    <div class="input-group">
                        <span class="input-group-text fw-bold">₱</span>
                        <input type="number" class="form-control" name="total_due" id="totalDueInput"
                            step="0.01" min="0.01"
                            value="<?= htmlspecialchars($_POST['total_due'] ?? '') ?>"
                            placeholder="0.00" required>
                    </div>
                    <div class="form-text" id="totalDueHint" style="color:#6b7280 !important;">Charge amount for the selected type.</div>
                    <div class="exhume-balance-hint" id="exhumeBalanceHint">
                        <i class="bi bi-calculator me-1"></i>
                        <span id="exhumeBalanceHintText"></span>
                    </div>
                </div>

                <!-- Amount Paid -->
                <div class="col-md-4">
                    <label class="form-label fw-bold">Amount Paid Now <span class="text-danger">*</span></label>
                    <div class="input-group">
                        <span class="input-group-text fw-bold">₱</span>
                        <input type="number" class="form-control" name="amount" id="amountInput"
                            step="0.01" min="0.01"
                            value="<?= htmlspecialchars($_POST['amount'] ?? '') ?>"
                            placeholder="0.00" required>
                    </div>
                    <div class="exhume-partial-info" id="exhumePartialInfo">
                        <i class="bi bi-info-circle-fill me-1"></i>
                        <strong>Exhume — Partial Payment Allowed.</strong>
                        Enter the total exhume fee and the amount paying now.
                        Remaining balance will be tracked. Permit generates only when fully paid.
                    </div>
                    <div class="amount-preview" id="amountPreview">
                        Paying: <span id="amountPreviewVal"></span> · New Balance: <span id="newBalPreviewVal"></span>
                    </div>
                    <div class="invalid-feedback">Amount must be greater than 0.</div>
                </div>

                <!-- ── NEW NICHE BALANCE BREAKDOWN BOX ── -->
                <div class="col-12" id="nicheBalanceWrapper">
                    <div class="niche-balance-box" id="nicheBalanceBox">
                        <div class="nbb-header">
                            <span>🏛 New Niche — Payment Breakdown</span>
                            <span class="nbb-status-pill nbb-balance-pill" id="nbbStatusPill">⏳ Pending</span>
                        </div>
                        <div class="nbb-row">
                            <span class="nbb-label">Total Due Entered</span>
                            <span class="nbb-value" id="nbbTotalDue" style="color:#1e3a8a;">₱0.00</span>
                        </div>
                        <div class="nbb-row">
                            <span class="nbb-label">Already Paid (confirmed)</span>
                            <span class="nbb-value" id="nbbAlreadyPaid" style="color:#059669;">₱0.00</span>
                        </div>
                        <div class="nbb-separator"></div>
                        <div class="nbb-row" id="nbbAfterDeductRow">
                            <span class="nbb-label">Balance After Deduction</span>
                            <span class="nbb-value" id="nbbAfterDeduct" style="color:#1e40af;">₱0.00</span>
                        </div>
                        <div class="nbb-final-row">
                            <span class="nbb-final-label" id="nbbFinalLabel">Remaining Balance</span>
                            <span class="nbb-final-value" id="nbbFinalValue" style="color:#1d4ed8;">₱0.00</span>
                        </div>
                        <div style="margin-top:.4rem;font-size:.75rem;color:#4b5563;">
                            <i class="bi bi-info-circle me-1"></i>
                            <span id="nbbHelpText">Enter Total Due above to see the full payment breakdown.</span>
                        </div>
                    </div>
                </div>

                <!-- ── PARTIAL PAYMENT BALANCE BOX ── -->
                <div class="col-12" id="partialBalanceWrapper">
                    <div class="partial-balance-box" id="partialBalanceBox">
                        <div class="d-flex align-items-center justify-content-between mb-2">
                            <span style="font-size:.78rem;font-weight:800;text-transform:uppercase;letter-spacing:.05em;" id="pbbTitle">
                                🔧 Maintenance Fee — Partial Payment Breakdown
                            </span>
                            <span class="pbb-status-pill pbb-partial-pill" id="pbbStatusPill">⏳ Partial</span>
                        </div>
                        <div class="pbb-row" id="pbbAlreadyPaidRow" style="display:none;">
                            <span class="pbb-label">Previously Paid</span>
                            <span class="pbb-value" id="pbbAlreadyPaid" style="color:#059669;">₱0.00</span>
                        </div>
                        <div class="pbb-row">
                            <span class="pbb-label" id="pbbTotalDueLabel">Total Due</span>
                            <span class="pbb-value" id="pbbTotalDue" style="color:#1e293b;">₱0.00</span>
                        </div>
                        <div class="pbb-row">
                            <span class="pbb-label">Amount Paying Now</span>
                            <span class="pbb-value" id="pbbAmountPaying" style="color:#2563eb;">₱0.00</span>
                        </div>
                        <div class="pbb-total-row" id="pbbRemainRow">
                            <span class="pbb-total-label" id="pbbRemainLabel">Remaining Balance</span>
                            <span class="pbb-total-value" id="pbbRemainValue" style="color:#d97706;">₱0.00</span>
                        </div>
                    </div>
                </div>

                <!-- Payer Name -->
                <div class="col-md-4">
                    <label class="form-label fw-bold">Payer Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="payer_name"
                        value="<?= htmlspecialchars($_POST['payer_name'] ?? $record['payer_name'] ?? '') ?>"
                        required maxlength="255">
                    <div class="invalid-feedback">Payer name is required.</div>
                </div>

                <!-- Payer Contact -->
                <div class="col-md-4">
                    <label class="form-label">Payer Contact</label>
                    <input type="text" class="form-control" name="payer_contact"
                        value="<?= htmlspecialchars($_POST['payer_contact'] ?? $record['payer_contact'] ?? '') ?>"
                        placeholder="09xxxxxxxxx" maxlength="20">
                </div>

                <!-- OR Number -->
                <div class="col-md-4">
                    <label class="form-label">OR Number <small style="color:#6b7280;">(blank = auto)</small></label>
                    <input type="text" class="form-control" name="manual_or_number"
                        placeholder="OR-YYYYMMDD-XXXX" maxlength="50"
                        value="<?= htmlspecialchars($_POST['manual_or_number'] ?? '') ?>">
                </div>

                <!-- Date Paid -->
                <div class="col-md-4">
                    <label class="form-label fw-bold">Date Paid <span class="text-danger">*</span></label>
                    <input type="date" class="form-control" name="date_paid" id="datePaidInput"
                        value="<?= htmlspecialchars($_POST['date_paid'] ?? date('Y-m-d')) ?>"
                        required max="<?= date('Y-m-d') ?>">
                    <div class="invalid-feedback">Date paid is required.</div>
                </div>

                <!-- Coverage Year -->
                <div class="col-12">
                    <label class="form-label fw-bold">
                        📅 Coverage Year Range <span class="text-danger">*</span>
                        <span class="badge bg-info text-dark ms-1" style="font-size:.68rem;">Min 5 years for New Niche</span>
                    </label>
                </div>
                <div class="col-md-3">
                    <label class="form-label small" style="color:#6b7280 !important;">From Year</label>
                    <input type="number" class="form-control fw-bold" name="coverage_year_from" id="coverageFrom"
                        min="2000" max="<?= date('Y') + 50 ?>"
                        value="<?= htmlspecialchars($_POST['coverage_year_from'] ?? $record['suggested_year_from']) ?>"
                        required>
                </div>
                <div class="col-md-3">
                    <label class="form-label small" style="color:#6b7280 !important;">To Year</label>
                    <input type="number" class="form-control fw-bold" name="coverage_year_to" id="coverageTo"
                        min="2000" max="<?= date('Y') + 50 ?>"
                        value="<?= htmlspecialchars($_POST['coverage_year_to'] ?? $record['suggested_year_to']) ?>"
                        required>
                </div>
                <div class="col-md-6 d-flex align-items-end">
                    <div id="coverageRangeDisplay" class="coverage-display w-100">
                        Coverage: <span class="yr-badge" id="yrFromBadge"></span> – <span class="yr-badge" id="yrToBadge"></span>
                        <div style="font-size:.72rem;color:#0369a1 !important;margin-top:3px;" id="yrSpanText"></div>
                    </div>
                </div>
                <div class="col-12">
                    <div id="lguCoverageWarning" class="alert alert-danger py-2 small">
                        <i class="bi bi-exclamation-triangle-fill me-1"></i>
                        <strong>LGU Rule (New Niche):</strong> Minimum 5-year coverage required.
                        Extend "To Year" to at least <strong id="minToYearSpan"></strong>.
                    </div>
                </div>

                <!-- Remarks -->
                <div class="col-12">
                    <label class="form-label">Remarks <small style="color:#6b7280;">(optional)</small></label>
                    <textarea class="form-control" name="remarks" rows="2" maxlength="500"
                        placeholder="Payment notes, reference numbers…"><?= htmlspecialchars($_POST['remarks'] ?? '') ?></textarea>
                </div>

            </div>
        </div>

        <!-- Receipt Delivery -->
        <div class="form-section">
            <div class="section-title">🧾 Receipt Delivery</div>
            <div class="receipt-toggle">
                <p class="mb-3 fw-semibold small" style="color:#475569;">How to deliver the receipt after saving:</p>
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="method-option d-flex align-items-start gap-2" id="optionEmailLabel">
                            <input type="radio" name="receipt_method" value="email" id="receiptEmail">
                            <div>
                                <div class="fw-bold" style="color:#1e293b;"><i class="bi bi-envelope-fill text-primary me-1"></i> Send Email Receipt</div>
                                <div class="small" style="color:#6b7280;">Auto-send a styled HTML receipt to the payer's email.</div>
                            </div>
                        </label>
                    </div>
                    <div class="col-md-6">
                        <label class="method-option selected d-flex align-items-start gap-2" id="optionPrintLabel">
                            <input type="radio" name="receipt_method" value="print" id="receiptPrint" checked>
                            <div>
                                <div class="fw-bold" style="color:#1e293b;"><i class="bi bi-printer-fill text-success me-1"></i> Print Receipt</div>
                                <div class="small" style="color:#6b7280;">Open print receipt page after saving.</div>
                            </div>
                        </label>
                    </div>
                </div>
                <div id="emailFieldsWrapper" style="display:none;">
                    <div class="row g-3 align-items-end">
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Payer Email <span class="text-danger">*</span></label>
                            <input type="email" class="form-control" name="payer_email" id="payerEmailInput"
                                value="<?= htmlspecialchars($_POST['payer_email'] ?? $record['email'] ?? '') ?>"
                                placeholder="payer@example.com" maxlength="255">
                        </div>
                        <div class="col-md-6">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="send_email_notification" id="sendEmailCheck" checked>
                                <label class="form-check-label fw-bold" for="sendEmailCheck" style="color:#1e293b;">
                                    Confirm: Send Email Receipt
                                </label>
                            </div>
                        </div>
                    </div>
                </div>
                <div id="printInfoWrapper">
                    <div class="alert alert-success mb-0 py-2 small">
                        <i class="bi bi-printer me-1"></i>After saving, you'll be redirected to the print receipt page automatically.
                    </div>
                </div>
            </div>
        </div>

        <!-- Submit -->
        <div class="d-flex justify-content-end gap-2 mb-4">
            <a href="payments_history.php" class="btn btn-secondary btn-lg">
                <i class="bi bi-arrow-left me-2"></i>Cancel
            </a>
            <button type="button" id="btnAddPayment">
                <i class="bi bi-check-circle me-2"></i>
                <strong id="submitBtnText">Add Payment &amp; Update Record</strong>
            </button>
        </div>

    </form>
    <?php endif; ?>
</div><!-- /container -->

<script>
document.addEventListener('DOMContentLoaded', function () {

    // ── PHP → JS constants ────────────────────────────────────────────────
    const SHOW_EXHUME       = <?= json_encode((bool)($record['show_exhume']       ?? false)) ?>;
    const EXHUME_FULLY_PAID = <?= json_encode((bool)($record['exhume_fully_paid'] ?? false)) ?>;

    const TYPE_BALANCES = {
        'New Niche':       <?= json_encode((float)($record['niche_balance']       ?? 0)) ?>,
        'Maintenance Fee': <?= json_encode((float)($record['maintenance_balance'] ?? 0)) ?>,
        'Exhume':          <?= json_encode((float)($record['exhume_balance']      ?? 0)) ?>,
    };
    const TYPE_DUE = {
        'New Niche':       <?= json_encode((float)($record['niche_due']       ?? 0)) ?>,
        'Maintenance Fee': <?= json_encode((float)($record['maintenance_due'] ?? 0)) ?>,
        'Exhume':          <?= json_encode((float)($record['exhume_due']      ?? 0)) ?>,
    };
    const TYPE_PAID = {
        'New Niche':       <?= json_encode((float)($record['niche_paid']       ?? 0)) ?>,
        'Maintenance Fee': <?= json_encode((float)($record['maintenance_paid'] ?? 0)) ?>,
        'Exhume':          <?= json_encode((float)($record['exhume_paid']      ?? 0)) ?>,
    };

    const BALANCE_CARDS = {
        'New Niche':       document.getElementById('nicheBalCard'),
        'Maintenance Fee': document.getElementById('maintBalCard'),
        'Exhume':          document.getElementById('exhumeBalCard'),
    };

    const fmt = v => '₱' + parseFloat(v || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    // ── DOM refs ──────────────────────────────────────────────────────────
    const particularsSelect   = document.getElementById('particularsSelect');
    const amountInput         = document.getElementById('amountInput');
    const totalDueInput       = document.getElementById('totalDueInput');
    const totalDueHint        = document.getElementById('totalDueHint');
    const coverageFrom        = document.getElementById('coverageFrom');
    const coverageTo          = document.getElementById('coverageTo');
    const coverageRangeDisp   = document.getElementById('coverageRangeDisplay');
    const yrFromBadge         = document.getElementById('yrFromBadge');
    const yrToBadge           = document.getElementById('yrToBadge');
    const yrSpanText          = document.getElementById('yrSpanText');
    const lguCoverageWarning  = document.getElementById('lguCoverageWarning');
    const minToYearSpan       = document.getElementById('minToYearSpan');
    const selectedTypeBar     = document.getElementById('selectedTypeBar');
    const amountPreview       = document.getElementById('amountPreview');
    const amountPreviewVal    = document.getElementById('amountPreviewVal');
    const newBalPreviewVal    = document.getElementById('newBalPreviewVal');
    const exhumePermitNotice  = document.getElementById('exhumePermitNotice');
    const exhumePartialInfo   = document.getElementById('exhumePartialInfo');
    const exhumeBalanceHint   = document.getElementById('exhumeBalanceHint');
    const exhumeBalanceHintTx = document.getElementById('exhumeBalanceHintText');
    const submitBtnText       = document.getElementById('submitBtnText');

    // ── Partial Balance Box DOM refs ──────────────────────────────────────
    const partialBalanceBox   = document.getElementById('partialBalanceBox');
    const pbbTitle            = document.getElementById('pbbTitle');
    const pbbAlreadyPaidRow   = document.getElementById('pbbAlreadyPaidRow');
    const pbbAlreadyPaid      = document.getElementById('pbbAlreadyPaid');
    const pbbTotalDue         = document.getElementById('pbbTotalDue');
    const pbbTotalDueLabel    = document.getElementById('pbbTotalDueLabel');
    const pbbAmountPaying     = document.getElementById('pbbAmountPaying');
    const pbbRemainValue      = document.getElementById('pbbRemainValue');
    const pbbRemainLabel      = document.getElementById('pbbRemainLabel');
    const pbbRemainRow        = document.getElementById('pbbRemainRow');
    const pbbStatusPill       = document.getElementById('pbbStatusPill');

    // ── NEW NICHE Balance Box DOM refs ────────────────────────────────────
    const nicheBalanceBox     = document.getElementById('nicheBalanceBox');
    const nbbStatusPill       = document.getElementById('nbbStatusPill');
    const nbbTotalDue         = document.getElementById('nbbTotalDue');
    const nbbAlreadyPaid      = document.getElementById('nbbAlreadyPaid');
    const nbbAfterDeduct      = document.getElementById('nbbAfterDeduct');
    const nbbAfterDeductRow   = document.getElementById('nbbAfterDeductRow');
    const nbbFinalLabel       = document.getElementById('nbbFinalLabel');
    const nbbFinalValue       = document.getElementById('nbbFinalValue');
    const nbbHelpText         = document.getElementById('nbbHelpText');

    // ── Charts ────────────────────────────────────────────────────────────
    const chartLabels  = <?= json_encode($record['chart_labels']    ?? []) ?>;
    const chartAmounts = <?= json_encode($record['chart_amounts']   ?? []) ?>;
    const monthLabels  = <?= json_encode($record['monthly_labels']  ?? []) ?>;
    const monthAmounts = <?= json_encode($record['monthly_amounts'] ?? []) ?>;

    const breakdownCtx = document.getElementById('breakdownChart').getContext('2d');
    if (chartLabels.length > 0) {
        new Chart(breakdownCtx, {
            type: 'doughnut',
            data: {
                labels: chartLabels,
                datasets: [{ data: chartAmounts, backgroundColor: ['#3b82f6','#f59e0b','#ef4444','#8b5cf6','#10b981'], borderWidth: 3, borderColor: '#fff' }]
            },
            options: {
                responsive: true, maintainAspectRatio: false,
                plugins: {
                    legend: { position: 'right', labels: { font: { size: 10 }, color: '#374151', padding: 8 } },
                    tooltip: { callbacks: { label: ctx => ` ${ctx.label}: ₱${parseFloat(ctx.parsed).toLocaleString('en-PH',{minimumFractionDigits:2})}` } }
                },
                cutout: '65%'
            }
        });
    } else {
        breakdownCtx.canvas.parentElement.innerHTML = '<div style="display:flex;align-items:center;justify-content:center;height:100%;color:#94a3b8;font-size:.8rem;flex-direction:column;gap:6px;"><i class="bi bi-pie-chart" style="font-size:2rem;opacity:.2;"></i>No payment data yet</div>';
    }

    const historyCtx = document.getElementById('historyChart').getContext('2d');
    if (monthLabels.length > 0) {
        new Chart(historyCtx, {
            type: 'bar',
            data: { labels: monthLabels, datasets: [{ label: 'Amount (₱)', data: monthAmounts, backgroundColor: '#6366f1', borderRadius: 6, borderSkipped: false }] },
            options: {
                responsive: true, maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: {
                    y: { beginAtZero: true, ticks: { callback: v => '₱' + (v >= 1000 ? (v/1000).toFixed(0)+'k' : v), font:{size:9}, color:'#94a3b8' }, grid: { color:'rgba(0,0,0,.04)' } },
                    x: { ticks: { font:{size:9}, color:'#94a3b8' }, grid: { display:false } }
                }
            }
        });
    } else {
        historyCtx.canvas.parentElement.innerHTML = '<div style="display:flex;align-items:center;justify-content:center;height:100%;color:#94a3b8;font-size:.8rem;flex-direction:column;gap:6px;"><i class="bi bi-bar-chart" style="font-size:2rem;opacity:.2;"></i>No history yet</div>';
    }

    // ── Coverage Year Display ──────────────────────────────────────────────
    function updateCoverageDisplay() {
        const fromVal = parseInt(coverageFrom.value) || 0;
        const toVal   = parseInt(coverageTo.value)   || 0;
        const type    = particularsSelect.value;

        if (fromVal && toVal) {
            yrFromBadge.textContent = fromVal;
            yrToBadge.textContent   = toVal;
            coverageRangeDisp.style.display = 'block';
            const span = (toVal - fromVal) + 1;
            yrSpanText.textContent = span + ' year' + (span !== 1 ? 's' : '') + ' of coverage';
            yrSpanText.style.color = span >= 5 ? '#065f46' : '#92400e';

            if (type === 'New Niche' && span < 5 && fromVal <= toVal) {
                lguCoverageWarning.style.display = 'block';
                minToYearSpan.textContent = fromVal + 4;
            } else {
                lguCoverageWarning.style.display = 'none';
            }
        } else {
            coverageRangeDisp.style.display = 'none';
            lguCoverageWarning.style.display = 'none';
        }
    }
    coverageFrom.addEventListener('input', updateCoverageDisplay);
    coverageTo.addEventListener('input',   updateCoverageDisplay);
    particularsSelect.addEventListener('change', updateCoverageDisplay);
    updateCoverageDisplay();

    // ── Highlight active balance card ─────────────────────────────────────
    function highlightCard(type) {
        Object.values(BALANCE_CARDS).forEach(c => c && c.classList.remove('active-type'));
        if (type && BALANCE_CARDS[type]) BALANCE_CARDS[type].classList.add('active-type');
    }

    // ── UPDATE NEW NICHE BALANCE BREAKDOWN BOX ────────────────────────────
    function updateNicheBalanceBox() {
        const type = particularsSelect.value;
        if (type !== 'New Niche') {
            nicheBalanceBox.style.display = 'none';
            return;
        }

        const totalDueEntered = parseFloat(totalDueInput.value) || 0;
        const alreadyPaid     = TYPE_PAID['New Niche'];

        if (totalDueEntered <= 0) {
            nicheBalanceBox.style.display = 'none';
            return;
        }

        // Deduct already paid from total due entered
        const balanceAfterDeduct = Math.max(0, totalDueEntered - alreadyPaid);
        const amountPaying       = parseFloat(amountInput.value) || 0;
        const remaining          = Math.max(0, balanceAfterDeduct - amountPaying);
        const isOverpay          = amountPaying > balanceAfterDeduct && balanceAfterDeduct > 0;
        const isFullyPaid        = amountPaying >= balanceAfterDeduct && balanceAfterDeduct > 0;

        nbbTotalDue.textContent    = fmt(totalDueEntered);
        nbbAlreadyPaid.textContent = fmt(alreadyPaid);

        if (alreadyPaid > 0) {
            nbbAfterDeductRow.style.display = 'flex';
            nbbAfterDeduct.textContent = fmt(balanceAfterDeduct);
            nbbAfterDeduct.style.color = balanceAfterDeduct > 0 ? '#1e40af' : '#059669';
        } else {
            nbbAfterDeductRow.style.display = 'none';
        }

        if (amountPaying > 0) {
            if (isOverpay) {
                nbbFinalLabel.textContent   = '⚠ Overpayment';
                nbbFinalValue.textContent   = fmt(amountPaying - balanceAfterDeduct) + ' over';
                nbbFinalValue.style.color   = '#dc2626';
                nbbStatusPill.textContent   = '⚠ Overpay';
                nbbStatusPill.className     = 'nbb-status-pill nbb-warning-pill';
                nbbHelpText.textContent     = 'Amount paying exceeds the balance due. Please reduce the amount.';
            } else if (isFullyPaid) {
                nbbFinalLabel.textContent   = 'Remaining Balance';
                nbbFinalValue.textContent   = '₱0.00 ✅';
                nbbFinalValue.style.color   = '#059669';
                nbbStatusPill.textContent   = '✅ Fully Settled';
                nbbStatusPill.className     = 'nbb-status-pill nbb-settled-pill';
                nbbHelpText.textContent     = 'This payment will fully settle the New Niche balance.';
            } else {
                nbbFinalLabel.textContent   = 'Remaining Balance';
                nbbFinalValue.textContent   = fmt(remaining);
                nbbFinalValue.style.color   = '#1d4ed8';
                nbbStatusPill.textContent   = '⏳ Partial';
                nbbStatusPill.className     = 'nbb-status-pill nbb-balance-pill';
                nbbHelpText.textContent     = 'Remaining balance after this payment.';
            }
        } else {
            nbbFinalLabel.textContent   = 'Balance to Settle';
            nbbFinalValue.textContent   = fmt(balanceAfterDeduct);
            nbbFinalValue.style.color   = balanceAfterDeduct > 0 ? '#1d4ed8' : '#059669';
            nbbStatusPill.textContent   = balanceAfterDeduct > 0 ? '⏳ Pending' : '✅ No Balance';
            nbbStatusPill.className     = 'nbb-status-pill ' + (balanceAfterDeduct > 0 ? 'nbb-balance-pill' : 'nbb-settled-pill');
            nbbHelpText.textContent     = 'Enter the Amount Paid Now to see remaining balance.';
        }

        nicheBalanceBox.className = 'niche-balance-box ' + (isFullyPaid ? 'niche-fully-paid' : 'niche-has-balance');
        nicheBalanceBox.style.display = 'block';
    }

    // ── Exhume: always free input, never locked ───────────────────────────
    function applyExhumeUI(isExhume) {
        totalDueInput.readOnly = false;
        amountInput.readOnly   = false;

        if (isExhume) {
            exhumePartialInfo.style.display = 'block';
            totalDueHint.innerHTML = '<span style="color:#9a3412;"><i class="bi bi-info-circle me-1"></i>Enter the total exhume fee charged to this record.</span>';

            const alreadyPaid = TYPE_PAID['Exhume'];
            const totalDue    = TYPE_DUE['Exhume'];
            const trueBalance = TYPE_BALANCES['Exhume'];

            if (totalDue > 0) {
                exhumeBalanceHint.style.display = 'block';
                if (alreadyPaid > 0) {
                    exhumeBalanceHintTx.innerHTML =
                        'Total Due: <strong>' + fmt(totalDue) + '</strong> | ' +
                        'Already Paid: <strong style="color:#059669;">' + fmt(alreadyPaid) + '</strong> | ' +
                        'True Remaining: <strong style="color:#dc2626;">' + fmt(trueBalance) + '</strong>';
                } else {
                    exhumeBalanceHintTx.innerHTML = 'Total Due: <strong>' + fmt(totalDue) + '</strong> — no payments yet.';
                }
            } else {
                exhumeBalanceHint.style.display = 'none';
            }
        } else {
            exhumePartialInfo.style.display  = 'none';
            exhumeBalanceHint.style.display  = 'none';
            totalDueHint.textContent = 'Charge amount for the selected type.';
        }
    }

    // Remove Exhume option from dropdown if not eligible OR if already fully paid
    if (!SHOW_EXHUME || EXHUME_FULLY_PAID) {
        const exhumeOpt = particularsSelect.querySelector('option[value="Exhume"]');
        if (exhumeOpt) exhumeOpt.remove();
    }

    // ── PARTIAL PAYMENT BALANCE BOX (Maintenance / Exhume) ───────────────
    function updatePartialBalanceBox() {
        const type       = particularsSelect.value;
        const totalDue   = parseFloat(totalDueInput.value)  || 0;
        const amountPay  = parseFloat(amountInput.value)    || 0;
        const isExhume   = (type === 'Exhume');
        const isMaint    = (type === 'Maintenance Fee');

        if ((!isMaint && !isExhume) || totalDue <= 0 || amountPay <= 0) {
            partialBalanceBox.style.display = 'none';
            return;
        }

        const alreadyPaid = isExhume ? TYPE_PAID['Exhume'] : 0;
        const trueBalanceBefore = Math.max(0, totalDue - alreadyPaid);
        const remaining   = Math.max(0, trueBalanceBefore - amountPay);
        const isFullyPaid = remaining <= 0;
        const isOverpay   = amountPay > trueBalanceBefore;

        pbbTitle.innerHTML = isExhume
            ? '⚰ Exhume — Partial Payment Breakdown'
            : '🔧 Maintenance Fee — Partial Payment Breakdown';

        if (isExhume && alreadyPaid > 0) {
            pbbAlreadyPaidRow.style.display = 'flex';
            pbbAlreadyPaid.textContent = fmt(alreadyPaid);
            pbbTotalDueLabel.textContent  = 'Total Due (full fee)';
        } else {
            pbbAlreadyPaidRow.style.display = 'none';
            pbbTotalDueLabel.textContent  = 'Total Due';
        }

        pbbTotalDue.textContent     = fmt(totalDue);
        pbbAmountPaying.textContent = fmt(amountPay);

        if (isOverpay) {
            pbbRemainLabel.textContent        = '⚠ Amount Exceeds Remaining Balance';
            pbbRemainValue.textContent        = fmt(amountPay - trueBalanceBefore) + ' over';
            pbbRemainValue.style.color        = '#dc2626';
            pbbRemainRow.style.background     = 'rgba(220,38,38,.08)';
            pbbStatusPill.textContent         = '⚠ Overpayment';
            pbbStatusPill.className           = 'pbb-status-pill';
            pbbStatusPill.style.cssText       = 'background:#fee2e2;color:#991b1b;border:1px solid #fca5a5;';
        } else if (isFullyPaid) {
            pbbRemainLabel.textContent        = 'Remaining Balance';
            pbbRemainValue.textContent        = isExhume ? '₱0.00 ✅ Fully Settled — Permit Ready!' : '₱0.00 ✅ Fully Settled';
            pbbRemainValue.style.color        = '#059669';
            pbbRemainRow.style.background     = 'rgba(5,150,105,.08)';
            pbbStatusPill.textContent         = isExhume ? '✅ Fully Paid — Permit Will Generate' : '✅ Fully Paid';
            pbbStatusPill.className           = 'pbb-status-pill pbb-paid-pill';
            pbbStatusPill.style.cssText       = '';
        } else {
            pbbRemainLabel.textContent        = 'Remaining Balance';
            pbbRemainValue.textContent        = fmt(remaining);
            pbbRemainValue.style.color        = isExhume ? '#dc2626' : '#d97706';
            pbbRemainRow.style.background     = isExhume ? 'rgba(220,38,38,.06)' : 'rgba(217,119,6,.06)';
            pbbStatusPill.textContent         = isExhume ? '⚰ Partial — Permit Pending' : '⏳ Partial Payment';
            pbbStatusPill.className           = isExhume
                ? 'pbb-status-pill pbb-exhume-partial-pill'
                : 'pbb-status-pill pbb-partial-pill';
            pbbStatusPill.style.cssText       = '';
        }

        if (isExhume) {
            partialBalanceBox.className = isFullyPaid ? 'partial-balance-box exhume-paid' : 'partial-balance-box exhume-partial';
        } else {
            partialBalanceBox.className = isFullyPaid ? 'partial-balance-box fully-paid' : 'partial-balance-box has-balance';
        }
        partialBalanceBox.style.display = 'block';
    }

    // ── Type hint bar ──────────────────────────────────────────────────────
    function updateTypeHint() {
        const type     = particularsSelect.value;
        const isExhume = (type === 'Exhume') && SHOW_EXHUME && !EXHUME_FULLY_PAID;
        const isMaint  = (type === 'Maintenance Fee');
        const isNiche  = (type === 'New Niche');

        selectedTypeBar.className     = 'type-bar';
        selectedTypeBar.style.display = 'none';
        exhumePermitNotice.style.display = 'none';

        if (!isNiche) {
            nicheBalanceBox.style.display = 'none';
        }

        highlightCard(type);
        applyExhumeUI(isExhume);

        submitBtnText.innerHTML = isExhume
            ? '⚰ Pay Exhume Fee &amp; Update Record'
            : 'Add Payment &amp; Update Record';

        if (isExhume) exhumePermitNotice.style.display = 'block';

        if (type !== 'Maintenance Fee' && type !== 'Exhume') {
            partialBalanceBox.style.display = 'none';
        }

        if (type && TYPE_BALANCES[type] !== undefined) {
            const bal      = TYPE_BALANCES[type];
            const due      = TYPE_DUE[type];
            const paid     = TYPE_PAID[type];
            const typeClass = { 'New Niche':'type-niche', 'Maintenance Fee':'type-maintenance', 'Exhume':'type-exhume' };

            selectedTypeBar.classList.add(typeClass[type] || '');
            selectedTypeBar.style.display = 'block';

            if (isExhume) {
                selectedTypeBar.innerHTML =
                    '<strong>⚰ Exhume</strong> — ' +
                    (due > 0
                        ? 'Total Charged: ' + fmt(due) + ' | Paid: ' + fmt(paid) + ' | <strong style="color:#dc2626;">Remaining: ' + fmt(bal) + '</strong>'
                        : '<span style="color:#9a3412;">No exhume fee set yet — enter Total Due and Amount Paid below.</span>'
                    ) +
                    '<div class="small mt-1" style="color:#991b1b;"><i class="bi bi-info-circle me-1"></i>Partial payments accepted. Exhume Permit generates only when fully paid.</div>';

                if (due > 0 && !totalDueInput.value) totalDueInput.value = due.toFixed(2);
                if (bal > 0 && !amountInput.value)   amountInput.value   = bal.toFixed(2);

            } else if (isNiche) {
                let nicheHtml = '<strong>🏛 New Niche</strong> — ';

                if (paid > 0) {
                    nicheHtml += 'Previously Paid: <strong style="color:#059669;">' + fmt(paid) + '</strong>';
                    if (due > 0) {
                        nicheHtml += ' | Original Due: ' + fmt(due) + ' | Remaining: <strong style="color:' + (bal > 0 ? '#dc2626' : '#059669') + '">' + fmt(bal) + '</strong>';
                    }
                } else {
                    nicheHtml += '<span style="color:#64748b;">No payments yet — enter Total Due below.</span>';
                }

                selectedTypeBar.innerHTML = nicheHtml;

            } else {
                selectedTypeBar.innerHTML =
                    '<strong>' + type + '</strong> — ' +
                    'Due: ' + fmt(due) + ' | Paid: ' + fmt(paid) + ' | ' +
                    'Remaining: <strong style="color:' + (bal > 0 ? '#dc2626' : '#059669') + '">' + fmt(bal) + '</strong>' +
                    (isMaint ? '<div class="small mt-1" style="color:#78350f;"><i class="bi bi-info-circle me-1"></i>Partial payments accepted — enter Total Due and Amount Paid to see remaining balance.</div>' : '');

                if (!isExhume && due > 0 && !totalDueInput.value) {
                    totalDueInput.value = due.toFixed(2);
                }
            }
        }

        updateAmountPreview();
        updatePartialBalanceBox();
        updateNicheBalanceBox();
        updateCoverageDisplay();
    }
    particularsSelect.addEventListener('change', updateTypeHint);
    if (particularsSelect.value) updateTypeHint();

    // ── Live balance preview ──────────────────────────────────────────────
    function updateAmountPreview() {
        const type   = particularsSelect.value;
        const amount = parseFloat(amountInput.value) || 0;
        const bal    = TYPE_BALANCES[type] !== undefined ? TYPE_BALANCES[type] : 0;

        if (type === 'Exhume' || type === 'Maintenance Fee' || type === 'New Niche') {
            amountPreview.style.display = 'none';
            return;
        }

        if (amount > 0 && type) {
            const newBal = Math.max(0, bal - amount);
            amountPreviewVal.textContent  = fmt(amount);
            newBalPreviewVal.textContent  = fmt(newBal);
            newBalPreviewVal.style.color  = newBal <= 0 ? '#059669' : '#dc2626';
            newBalPreviewVal.style.fontWeight = '700';
            amountPreview.style.display   = 'block';
        } else {
            amountPreview.style.display = 'none';
        }
    }

    amountInput.addEventListener('input', () => {
        updateAmountPreview();
        updatePartialBalanceBox();
        updateNicheBalanceBox();
    });
    totalDueInput.addEventListener('input', () => {
        updatePartialBalanceBox();
        updateNicheBalanceBox();
    });

    // ── Receipt method toggle ──────────────────────────────────────────────
    const receiptEmailRadio  = document.getElementById('receiptEmail');
    const receiptPrintRadio  = document.getElementById('receiptPrint');
    const emailFieldsWrapper = document.getElementById('emailFieldsWrapper');
    const printInfoWrapper   = document.getElementById('printInfoWrapper');
    const optionEmailLabel   = document.getElementById('optionEmailLabel');
    const optionPrintLabel   = document.getElementById('optionPrintLabel');

    function updateReceiptMethodUI() {
        const isEmail = receiptEmailRadio.checked;
        emailFieldsWrapper.style.display = isEmail ? 'block' : 'none';
        printInfoWrapper.style.display   = isEmail ? 'none'  : 'block';
        optionEmailLabel.classList.toggle('selected',  isEmail);
        optionPrintLabel.classList.toggle('selected', !isEmail);
    }
    receiptEmailRadio.addEventListener('change', updateReceiptMethodUI);
    receiptPrintRadio.addEventListener('change', updateReceiptMethodUI);
    updateReceiptMethodUI();

    // ── SweetAlert confirm ─────────────────────────────────────────────────
    document.getElementById('btnAddPayment').addEventListener('click', function () {
        const form            = document.getElementById('addPaymentForm');
        const payerEmailInput = document.getElementById('payerEmailInput');
        const sendEmailCheck  = document.getElementById('sendEmailCheck');
        const type            = particularsSelect.value;
        const isExhume        = (type === 'Exhume') && SHOW_EXHUME && !EXHUME_FULLY_PAID;
        const isMaint         = (type === 'Maintenance Fee');
        const isNiche         = (type === 'New Niche');
        const isPartialType   = isMaint || isExhume;

        if (type === 'Exhume' && (!SHOW_EXHUME || EXHUME_FULLY_PAID)) {
            Swal.fire({ icon: 'error', title: 'Not Allowed', text: EXHUME_FULLY_PAID ? 'Exhume payment is already fully settled for this record.' : 'Exhume payment is not available — no exhumation notice on this record.' });
            return;
        }

        if (receiptEmailRadio.checked && sendEmailCheck && sendEmailCheck.checked) {
            if (!payerEmailInput || !payerEmailInput.value.trim()) {
                Swal.fire({ icon: 'warning', title: 'Email Required', text: "Enter the payer's email or switch to Print Receipt." });
                return;
            }
        }

        if (!form.checkValidity()) {
            form.classList.add('was-validated');
            const first = form.querySelector(':invalid');
            if (first) { first.scrollIntoView({ behavior: 'smooth', block: 'center' }); first.focus(); }
            return;
        }

        const amount        = parseFloat(amountInput.value)   || 0;
        const totalDueVal   = parseFloat(totalDueInput.value) || 0;
        const fromVal       = parseInt(coverageFrom.value) || 0;
        const toVal         = parseInt(coverageTo.value)   || 0;
        const span          = (toVal - fromVal) + 1;
        const coverage      = (fromVal && toVal) ? fromVal + ' – ' + toVal : '—';

        const alreadyPaidNiche    = TYPE_PAID['New Niche'];
        const balAfterDeductNiche = isNiche ? Math.max(0, totalDueVal - alreadyPaidNiche) : 0;

        const alreadyPaid       = isExhume ? TYPE_PAID['Exhume'] : 0;
        const trueBalanceBefore = isExhume ? Math.max(0, totalDueVal - alreadyPaid) : totalDueVal;
        const remaining         = isPartialType ? Math.max(0, trueBalanceBefore - amount) : 0;
        const isFullyPaidNow    = isPartialType ? (remaining <= 0) : false;

        const nicheRemaining = isNiche ? Math.max(0, balAfterDeductNiche - amount) : 0;
        const nicheFullyNow  = isNiche && amount >= balAfterDeductNiche && balAfterDeductNiche > 0;

        const bal    = TYPE_BALANCES[type] !== undefined ? TYPE_BALANCES[type] : 0;
        const newBal = isPartialType ? remaining : (isNiche ? nicheRemaining : Math.max(0, bal - amount));

        const method = receiptEmailRadio.checked
            ? '📧 Email receipt'
            : (isExhume && isFullyPaidNow ? '📋 Exhume Permit' : '🖨 Print receipt');

        // LGU 5-year rule guard
        if (type === 'New Niche' && span < 5) {
            Swal.fire({ title: 'LGU Rule Violation', text: 'Minimum 5-year coverage required for New Niche. Extend To Year to at least ' + (fromVal + 4) + '.', icon: 'error' });
            return;
        }

        // Guard: amount cannot exceed true remaining balance for Exhume
        if (isExhume && amount > trueBalanceBefore && trueBalanceBefore > 0) {
            Swal.fire({
                title: 'Amount Exceeds Remaining Balance',
                text: 'Amount Paid Now (' + fmt(amount) + ') cannot exceed the remaining Exhume balance (' + fmt(trueBalanceBefore) + ').',
                icon: 'error'
            });
            return;
        }
        if (isMaint && amount > totalDueVal) {
            Swal.fire({
                title: 'Amount Exceeds Total Due',
                text: 'Amount Paid Now (' + fmt(amount) + ') cannot exceed Total Due (' + fmt(totalDueVal) + ').',
                icon: 'error'
            });
            return;
        }

        let confirmTitle = '✅ Confirm Payment';
        if (isExhume && isFullyPaidNow)       confirmTitle = '⚰ Confirm Full Exhume Payment — Permit Ready';
        else if (isExhume)                     confirmTitle = '⚰ Confirm Partial Exhume Payment';
        else if (isMaint && !isFullyPaidNow)   confirmTitle = '⏳ Confirm Partial Payment';

        const alreadyPaidRow = (isExhume && alreadyPaid > 0)
            ? '<tr style="background:#f0fdf4"><td style="padding:5px 10px;color:#6b7280;">Previously Paid:</td><td style="color:#059669;font-weight:700;">' + fmt(alreadyPaid) + '</td></tr>'
            : (isNiche && alreadyPaidNiche > 0)
            ? '<tr style="background:#f0fdf4"><td style="padding:5px 10px;color:#6b7280;">Previously Paid:</td><td style="color:#059669;font-weight:700;">' + fmt(alreadyPaidNiche) + '</td></tr>'
            : '';

        const exhumePermitRow = (isExhume && isFullyPaidNow)
            ? '<tr style="background:#f5f3ff"><td colspan="2" style="padding:7px 10px;font-weight:700;color:#6d28d9;">⚰ Exhume Permit will be generated after saving!</td></tr>'
            : (isExhume && !isFullyPaidNow)
            ? '<tr style="background:#fff7ed"><td colspan="2" style="padding:7px 10px;font-weight:700;color:#9a3412;">⚰ Partial — Permit pending full settlement.</td></tr>'
            : '';

        const nicheDeductRow = (isNiche && alreadyPaidNiche > 0)
            ? '<tr style="background:#eff6ff"><td style="padding:5px 10px;color:#1e40af;font-weight:700;">Balance After Deduction:</td><td style="color:#1d4ed8;font-weight:700;">' + fmt(balAfterDeductNiche) + '</td></tr>'
            : '';

        const remainLabel  = isExhume ? 'Remaining (after this payment):' : (isNiche ? 'Remaining Balance:' : 'Remaining Balance:');
        const finalRemain  = isNiche ? nicheRemaining : remaining;
        const finalFullyPaid = isNiche ? nicheFullyNow : isFullyPaidNow;
        const remainColor  = finalFullyPaid ? '#059669' : (isExhume ? '#dc2626' : (isNiche ? '#1d4ed8' : '#d97706'));
        const remainText   = fmt(finalRemain) + (finalFullyPaid ? ' ✅' : (isExhume ? ' ⚰ Partial' : ''));

        const partialNote = (isPartialType || isNiche)
            ? '<tr style="background:' + (isExhume ? '#fff1f2' : (isNiche ? '#eff6ff' : '#fffbeb')) + '"><td style="padding:5px 10px;">' + remainLabel + '</td><td style="color:' + remainColor + ';font-weight:700;">' + remainText + '</td></tr>'
            : '';

        Swal.fire({
            title: confirmTitle,
            html: '<table style="width:100%;text-align:left;font-size:.88rem;border-collapse:collapse;">'
                + '<tr style="background:#f0f4ff"><td colspan="2" style="padding:8px 10px;font-weight:700;">▶ ' + type + ' Payment</td></tr>'
                + exhumePermitRow
                + '<tr><td style="padding:5px 10px;">Coverage:</td><td>📅 ' + coverage + ' (' + span + ' yr' + (span !== 1 ? 's' : '') + ')</td></tr>'
                + '<tr><td style="padding:5px 10px;">Total Due Entered:</td><td>' + fmt(totalDueVal) + '</td></tr>'
                + alreadyPaidRow
                + nicheDeductRow
                + '<tr><td style="padding:5px 10px;">Amount Paid Now:</td><td><strong>' + fmt(amount) + '</strong></td></tr>'
                + partialNote
                + (!isPartialType && !isNiche ? '<tr><td style="padding:5px 10px;">New Balance:</td><td style="color:' + (newBal <= 0 ? '#059669' : '#dc2626') + ';font-weight:700;">' + fmt(newBal) + (newBal <= 0 ? ' ✅' : '') + '</td></tr>' : '')
                + '<tr><td style="padding:5px 10px;">After Save:</td><td>' + method + '</td></tr>'
                + '</table>',
            icon: (isExhume && isFullyPaidNow) ? 'warning' : (isExhume ? 'info' : (isMaint && !isFullyPaidNow ? 'info' : 'question')),
            showCancelButton: true,
            confirmButtonText: isExhume && isFullyPaidNow
                ? '⚰ Yes, Pay & Generate Permit'
                : isExhume
                ? '⚰ Yes, Record Partial Exhume Payment'
                : isMaint && !isFullyPaidNow
                ? '⏳ Yes, Record Partial Payment'
                : 'Yes, Record Payment',
            cancelButtonText: 'Cancel',
            confirmButtonColor: isExhume ? '#dc2626' : (!isFullyPaidNow && isMaint ? '#d97706' : '#059669'),
            cancelButtonColor: '#6c757d',
        }).then(r => { if (r.isConfirmed) form.submit(); });
    });

});
</script>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>