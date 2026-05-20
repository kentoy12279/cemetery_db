<?php
/**
 * Admin - Verify Payments
 * Cemetery Records & Payment Management System
 * Redesigned to match the dashboard UI/UX.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Verify Staff Payments';
global $db;

$error   = '';
$success = '';

// ── HANDLE VERIFICATION ──────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['verify_payment'])) {
    $paymentId = (int)($_POST['payment_id'] ?? 0);

    if ($paymentId <= 0) {
        $error = 'Invalid payment ID.';
    } else {
        try {
            $db->beginTransaction();

            $db->query("
                SELECT p.*, u.role, cr.deceased_name, cr.record_code
                FROM payments p
                JOIN cemetery_records cr ON p.record_id = cr.id
                LEFT JOIN users u ON p.created_by = u.id
                WHERE p.id = :id AND p.status = 'pending'
            ");
            $db->bind(':id', $paymentId);
            $payment = $db->single();

            if (!$payment) {
                throw new Exception('Payment not found or already processed.');
            }

            // Mark as confirmed
            $db->query("UPDATE payments SET status='confirmed', verified_by=:vby, verified_at=NOW() WHERE id=:id");
            $db->bind(':vby', getCurrentUserId());
            $db->bind(':id',  $paymentId);
            $db->execute();

            // Update record last payment date
            $db->query("UPDATE cemetery_records SET last_payment_date=:dp, last_payment_update=NOW() WHERE id=:rid");
            $db->bind(':dp',  $payment['date_paid'] ?? date('Y-m-d'));
            $db->bind(':rid', $payment['record_id']);
            $db->execute();

            // Update record status if helper functions exist
            if (function_exists('calculateYearsUnpaid')) {
                $yearsUnpaid = calculateYearsUnpaid($payment['record_id']);
                $newStatus   = match(true) {
                    $yearsUnpaid >= 5 => 'FOR_PULLOUT',
                    $yearsUnpaid >= 2 => 'DELINQUENT',
                    $yearsUnpaid >= 1 => 'DUE',
                    default           => 'ACTIVE',
                };
                $db->query("UPDATE cemetery_records SET status=:st WHERE id=:rid");
                $db->bind(':st',  $newStatus);
                $db->bind(':rid', $payment['record_id']);
                $db->execute();
            }

            if (function_exists('logAudit')) {
                logAudit(getCurrentUserId(), 'verify_payment',
                    "Verified payment ID:{$paymentId} OR#{$payment['or_number']} for {$payment['record_code']} (₱" .
                    number_format(floatval($payment['amount']), 2) . ")");
            }

            $db->commit();
            $success = "Payment <strong>{$payment['or_number']}</strong> verified for <strong>{$payment['record_code']}</strong> — {$payment['deceased_name']}.";

        } catch (Exception $e) {
            if (method_exists($db, 'rollback')) $db->rollback();
            error_log('Verify payment error: ' . $e->getMessage());
            $error = 'Failed to verify payment: ' . htmlspecialchars($e->getMessage());
        }
    }
}

// ── HANDLE REJECTION ─────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reject_payment'])) {
    $paymentId    = (int)($_POST['payment_id']    ?? 0);
    $rejectReason = sanitize($_POST['reject_reason'] ?? 'Rejected by admin');

    if ($paymentId <= 0) {
        $error = 'Invalid payment ID.';
    } else {
        try {
            $db->query("UPDATE payments SET status='rejected', remarks=CONCAT(COALESCE(remarks,''),' | Rejected: ',:reason) WHERE id=:id AND status='pending'");
            $db->bind(':reason', $rejectReason);
            $db->bind(':id',     $paymentId);
            $db->execute();

            if (function_exists('logAudit')) {
                logAudit(getCurrentUserId(), 'reject_payment', "Rejected payment ID:{$paymentId}. Reason: {$rejectReason}");
            }
            $success = "Payment ID#{$paymentId} has been rejected.";
        } catch (Exception $e) {
            $error = 'Failed to reject: ' . htmlspecialchars($e->getMessage());
        }
    }
}

// ── LOAD PENDING STAFF PAYMENTS ───────────────────────────────────────────────
// Fetches ALL pending payments (from staff OR admin-created pending ones)
// ── LOAD PENDING STAFF PAYMENTS ───────────────────────────────────────────────
// GROUP BY record_id + or_number to prevent showing duplicates
$db->query("
    SELECT
        p.id,
        p.record_id,
        p.or_number,
        p.payer_name,
        p.payer_contact,
        p.amount,
        p.date_paid,
        p.coverage_year,
        p.due_date,
        p.particulars,
        p.remarks,
        p.created_at,
        p.balance_before,
        p.balance_after,
        cr.record_code,
        cr.deceased_name,
        cr.block,
        cr.lot,
        cr.grave_type,
        u.email   AS submitted_by_email,
        u.role    AS submitted_by_role,
        u.id      AS submitted_by_id
    FROM payments p
    JOIN cemetery_records cr ON p.record_id = cr.id
    LEFT JOIN users u ON p.created_by = u.id
    WHERE p.status = 'pending'
      AND p.id = (
          SELECT MIN(p2.id)
          FROM payments p2
          WHERE p2.record_id = p.record_id
            AND p2.or_number = p.or_number
            AND p2.status = 'pending'
      )
    ORDER BY p.created_at ASC
");
$pendingPayments = $db->resultSet() ?: [];

// ── LOAD RECENTLY VERIFIED (last 20) ─────────────────────────────────────────
$db->query("
    SELECT
        p.or_number,
        p.amount,
        p.particulars,
        p.date_paid,
        p.coverage_year,
        p.verified_at,
        cr.record_code,
        cr.deceased_name,
        v.email  AS verified_by_email,
        s.email  AS submitted_by_email
    FROM payments p
    JOIN cemetery_records cr ON p.record_id = cr.id
    LEFT JOIN users v ON p.verified_by = v.id
    LEFT JOIN users s ON p.created_by  = s.id
    WHERE p.status = 'confirmed'
      AND p.verified_by IS NOT NULL
    ORDER BY p.verified_at DESC
    LIMIT 20
");
$recentlyVerified = $db->resultSet() ?: [];

include __DIR__ . '/../templates/header.php';
?>

<style>
/* ── PAGE WRAPPER ─────────────────────────────────────────── */
.page-wrapper {
    padding: 2rem;
    background: #f0f2f5;
    min-height: 100vh;
    font-family: 'Inter', 'Segoe UI', sans-serif;
    width: 100%;
    box-sizing: border-box;
    max-width: 100%;
    overflow-x: hidden;
}

/* ── PAGE TITLE ROW ──────────────────────────────────────── */
.vp-page-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 1rem;
    margin-bottom: 1.75rem;
}
.vp-page-title {
    font-size: 1.35rem;
    font-weight: 800;
    color: #1a2035;
    margin: 0;
    display: flex;
    align-items: center;
    gap: .6rem;
}
.vp-page-title i { color: #3b82f6; font-size: 1.25rem; }
.vp-page-sub {
    font-size: .82rem;
    color: #7b8a9a;
    margin: .15rem 0 0;
}
.btn-outline-dash {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    background: #fff;
    border: 1.5px solid #e2e8f0;
    color: #374151;
    border-radius: 10px;
    padding: .45rem 1rem;
    font-size: .82rem;
    font-weight: 700;
    text-decoration: none;
    transition: border-color .15s, background .15s;
    box-shadow: 0 1px 4px rgba(0,0,0,.05);
}
.btn-outline-dash:hover { background: #f8fafc; border-color: #cbd5e1; color: #1a2035; }

/* ── SUMMARY STATS ───────────────────────────────────────── */
.summary-strip {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 1.25rem;
    margin-bottom: 1.75rem;
}
.sum-card {
    background: #fff;
    border-radius: 16px;
    padding: 1.4rem 1.5rem;
    box-shadow: 0 2px 12px rgba(0,0,0,.06);
    border: 1px solid #e8edf3;
    display: flex;
    align-items: center;
    gap: 1.1rem;
    position: relative;
    overflow: hidden;
    transition: box-shadow .2s, transform .15s;
}
.sum-card:hover { box-shadow: 0 6px 24px rgba(0,0,0,.1); transform: translateY(-2px); }
.sum-icon {
    width: 52px; height: 52px;
    border-radius: 14px;
    display: flex; align-items: center; justify-content: center;
    font-size: 1.3rem; flex-shrink: 0;
}
.sum-val { font-size: 1.75rem; font-weight: 900; color: #1a2035; line-height: 1; }
.sum-lbl { font-size: .7rem; font-weight: 700; color: #8b95a2; text-transform: uppercase; letter-spacing: .05em; margin-top: 3px; }
.si-orange { background: #fff7ed; color: #ea7c1e; }
.si-red    { background: #fef2f2; color: #ef4444; }
.si-green  { background: #f0fdf4; color: #22c55e; }
.si-blue   { background: #eff6ff; color: #3b82f6; }
.sum-card-deco {
    position: absolute; right: 1rem; top: 50%;
    transform: translateY(-50%);
    font-size: 2.8rem; opacity: .06; color: #1a2035;
    pointer-events: none;
}

/* ── FLASH MESSAGES ──────────────────────────────────────── */
.flash-success {
    background: #f0fdf4; border: 1.5px solid #86efac; border-radius: 12px;
    padding: 1rem 1.25rem; margin-bottom: 1.5rem;
    display: flex; align-items: center; gap: .75rem;
    font-size: .86rem; font-weight: 600; color: #166534;
    box-shadow: 0 1px 4px rgba(34,197,94,.08);
}
.flash-error {
    background: #fef2f2; border: 1.5px solid #fca5a5; border-radius: 12px;
    padding: 1rem 1.25rem; margin-bottom: 1.5rem;
    display: flex; align-items: center; gap: .75rem;
    font-size: .86rem; font-weight: 600; color: #991b1b;
    box-shadow: 0 1px 4px rgba(239,68,68,.08);
}

/* ── SECTION TITLES ──────────────────────────────────────── */
.section-title {
    display: flex; align-items: center; gap: .6rem;
    font-size: .95rem; font-weight: 800; color: #1a2035; margin-bottom: 1rem;
}
.section-title-badge {
    font-size: .68rem; font-weight: 700; padding: .2em .7em; border-radius: 7px;
}

/* ── PENDING PAYMENT CARDS ───────────────────────────────── */
.pend-card {
    background: #fff;
    border-radius: 16px;
    border: 1px solid #e8edf3;
    box-shadow: 0 2px 12px rgba(0,0,0,.06);
    padding: 1.5rem;
    margin-bottom: 1.25rem;
    transition: box-shadow .2s, transform .15s;
}
.pend-card:hover { box-shadow: 0 8px 28px rgba(0,0,0,.1); transform: translateY(-2px); }
.pend-card-top {
    display: flex; align-items: flex-start;
    justify-content: space-between; flex-wrap: wrap; gap: .75rem; margin-bottom: .85rem;
}
.pend-badges { display: flex; align-items: center; gap: .5rem; flex-wrap: wrap; }

.or-badge    { font-family: 'Courier New', monospace; font-size: .78rem; font-weight: 800; background: #fffbeb; color: #92400e; padding: .3em .85em; border-radius: 8px; border: 1px solid #fde68a; }
.rec-badge   { font-family: 'Courier New', monospace; font-size: .76rem; font-weight: 800; background: #eff6ff; color: #1d4ed8; padding: .3em .85em; border-radius: 8px; border: 1px solid #bfdbfe; }
.type-badge-niche  { background: #f5f3ff; color: #6d28d9; font-size: .68rem; font-weight: 700; padding: .25em .75em; border-radius: 7px; border: 1px solid #ddd6fe; }
.type-badge-maint  { background: #f0fdf4; color: #166534; font-size: .68rem; font-weight: 700; padding: .25em .75em; border-radius: 7px; border: 1px solid #bbf7d0; }
.type-badge-exhume { background: #fef2f2; color: #991b1b; font-size: .68rem; font-weight: 700; padding: .25em .75em; border-radius: 7px; border: 1px solid #fecaca; }
.type-badge-other  { background: #f8fafc; color: #475569; font-size: .68rem; font-weight: 700; padding: .25em .75em; border-radius: 7px; border: 1px solid #e2e8f0; }
.staff-submitted-badge { background: #fdf4ff; color: #7c3aed; font-size: .66rem; font-weight: 700; padding: .2em .65em; border-radius: 6px; border: 1px solid #e9d5ff; }

.amount-big { font-family: 'Courier New', monospace; font-weight: 900; font-size: 1.5rem; color: #16a34a; }

.meta-strip { display: flex; flex-wrap: wrap; gap: .4rem .9rem; font-size: .77rem; color: #6b7280; margin-bottom: 1rem; }
.meta-strip i { color: #9ca3af; }

.info-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(148px, 1fr)); gap: .7rem; margin-bottom: 1rem; }
.info-cell { background: #f8fafc; border: 1px solid #e8edf3; border-radius: 10px; padding: .65rem .9rem; }
.info-cell .lbl { font-size: .63rem; font-weight: 700; color: #9ca3af; text-transform: uppercase; letter-spacing: .05em; }
.info-cell .val { font-size: .84rem; font-weight: 700; color: #1a2035; margin-top: 2px; }

.remarks-box {
    background: #fffbeb; border: 1px solid #fde68a; border-radius: 10px;
    padding: .65rem 1rem; margin-bottom: 1rem;
    font-size: .79rem; color: #78350f;
    display: flex; align-items: flex-start; gap: .5rem;
}

.pend-actions { display: flex; gap: .65rem; flex-wrap: wrap; align-items: center; padding-top: .85rem; border-top: 1px solid #f1f5f9; }
.btn-verify {
    display: inline-flex; align-items: center; gap: 6px;
    background: #22c55e; color: #fff; border: none; border-radius: 10px;
    padding: .55rem 1.4rem; font-weight: 800; font-size: .84rem;
    cursor: pointer; transition: background .15s, transform .1s;
    box-shadow: 0 3px 10px rgba(34,197,94,.25);
    font-family: 'Inter', sans-serif;
}
.btn-verify:hover { background: #16a34a; transform: translateY(-1px); }
.btn-reject-trigger {
    display: inline-flex; align-items: center; gap: 6px;
    background: #fff; color: #ef4444; border: 1.5px solid #fca5a5;
    border-radius: 10px; padding: .52rem 1.1rem; font-weight: 700; font-size: .84rem;
    cursor: pointer; transition: background .15s, border-color .15s;
    font-family: 'Inter', sans-serif;
}
.btn-reject-trigger:hover { background: #fef2f2; border-color: #f87171; }
.btn-view-rec {
    display: inline-flex; align-items: center; gap: 6px;
    background: #f8fafc; color: #64748b; border: 1.5px solid #e2e8f0;
    border-radius: 10px; padding: .52rem 1rem; font-size: .8rem; font-weight: 600;
    text-decoration: none; transition: background .15s;
}
.btn-view-rec:hover { background: #f1f5f9; color: #374151; }

/* ── EMPTY STATE ─────────────────────────────────────────── */
.empty-box { text-align: center; padding: 4.5rem 2rem; background: #fff; border-radius: 16px; border: 1px solid #e8edf3; box-shadow: 0 2px 12px rgba(0,0,0,.05); }
.empty-box .empty-icon-wrap { width: 80px; height: 80px; border-radius: 50%; background: #f0fdf4; display: flex; align-items: center; justify-content: center; margin: 0 auto 1.25rem; }
.empty-box .empty-icon-wrap i { font-size: 2.2rem; color: #22c55e; }
.empty-box h5 { font-weight: 800; color: #1a2035; margin-bottom: .4rem; font-size: 1.05rem; }
.empty-box p  { font-size: .84rem; color: #9ca3af; }

/* ── TABLE CARD ──────────────────────────────────────────── */
.table-card { background: #fff; border-radius: 16px; overflow: hidden; box-shadow: 0 2px 12px rgba(0,0,0,.06); border: 1px solid #e8edf3; width: 100%; }
.table-card-header { display: flex; align-items: center; justify-content: space-between; padding: 1.1rem 1.5rem; border-bottom: 1px solid #f1f5f9; background: #fff; }
.table-card-title  { font-size: .9rem; font-weight: 800; color: #1a2035; display: flex; align-items: center; gap: .5rem; }
.table-card-title i { color: #22c55e; }
.table-card-badge  { font-size: .68rem; font-weight: 700; padding: .2em .7em; border-radius: 7px; background: #f0fdf4; color: #166534; border: 1px solid #bbf7d0; }

.v-table { width: 100%; border-collapse: collapse; }
.v-table thead th { font-size: .68rem; font-weight: 800; text-transform: uppercase; letter-spacing: .06em; color: #6b7280; background: #f8fafc; padding: .75rem 1rem; border-bottom: 1px solid #e8edf3; white-space: nowrap; }
.v-table tbody td { font-size: .81rem; color: #1e293b; padding: .78rem 1rem; border-bottom: 1px solid #f8fafc; vertical-align: middle; }
.v-table tbody tr:hover { background: #f8fafc; }
.v-table tbody tr:last-child td { border-bottom: none; }

.verified-pill { font-size: .68rem; font-weight: 700; padding: .25em .7em; border-radius: 7px; background: #f0fdf4; color: #166534; border: 1px solid #bbf7d0; }
.or-code-sm  { font-family: 'Courier New', monospace; font-size: .72rem; background: #fffbeb; color: #92400e; padding: 2px 7px; border-radius: 6px; border: 1px solid #fde68a; }
.rec-code-sm { font-family: 'Courier New', monospace; font-size: .76rem; font-weight: 700; color: #1d4ed8; }

/* ── MODAL ───────────────────────────────────────────────── */
.modal-content { border-radius: 16px; border: 1px solid #e8edf3; overflow: hidden; box-shadow: 0 20px 60px rgba(0,0,0,.15); }
.modal-header  { background: #fff; border-bottom: 1px solid #fecaca; padding: 1.1rem 1.5rem; }
.modal-title   { color: #991b1b; font-weight: 800; font-size: 1rem; }
.modal-body    { padding: 1.5rem; background: #fff; }
.modal-footer  { padding: 1rem 1.5rem; border-top: 1px solid #fef2f2; background: #fef2f2; }
.btn-confirm-reject {
    background: #ef4444; color: #fff; border: none; border-radius: 10px;
    padding: .55rem 1.3rem; font-weight: 800; font-size: .84rem;
    display: inline-flex; align-items: center; gap: 6px; cursor: pointer;
    box-shadow: 0 2px 8px rgba(239,68,68,.25); transition: background .15s;
    font-family: 'Inter', sans-serif;
}
.btn-confirm-reject:hover { background: #dc2626; }
.modal-body .form-control { border-radius: 10px; border: 1.5px solid #e2e8f0; color: #111827 !important; }
.modal-body .form-control:focus { border-color: #ef4444; box-shadow: 0 0 0 3px rgba(239,68,68,.1); }

.pending-count-tag {
    background: #fff7ed; border: 1px solid #fed7aa; border-radius: 9px;
    padding: .35rem .9rem; font-size: .8rem; font-weight: 700; color: #c2410c;
    display: inline-flex; align-items: center; gap: 5px;
}

/* Pending notice for staff-submitted highlight */
.pend-card.staff-submitted { border-left: 4px solid #7c3aed; }

@media (max-width: 768px) {
    .page-wrapper { padding: 1rem; }
    .summary-strip { grid-template-columns: repeat(2, 1fr); }
    .info-grid { grid-template-columns: repeat(2, 1fr); }
    .vp-page-header { flex-direction: column; align-items: flex-start; }
}
</style>

<div class="page-wrapper">

<!-- ── PAGE HEADER ───────────────────────────────────────────────── -->
<div class="vp-page-header">
    <div>
        <h2 class="vp-page-title">
            <i class="bi bi-patch-check-fill"></i>
            Verify Staff Payments
        </h2>
        <p class="vp-page-sub">Review and confirm payment transactions submitted by staff</p>
    </div>
    <div class="d-flex gap-2 flex-wrap align-items-center">
        <span class="pending-count-tag">
            <i class="bi bi-hourglass-split"></i>
            <?= count($pendingPayments) ?> Pending
        </span>
        <a href="all_payments.php" class="btn-outline-dash">
            <i class="bi bi-list-ul"></i> All Transactions
        </a>
       
        </a>
    </div>
</div>

<!-- ── SUMMARY STRIP ─────────────────────────────────────────────── -->
<?php
$totalPending    = count($pendingPayments);
$totalPendingAmt = array_sum(array_column($pendingPayments, 'amount'));
$totalVerified   = count($recentlyVerified);
$totalVerifiedAmt = array_sum(array_column($recentlyVerified, 'amount'));
?>
<div class="summary-strip">
    <div class="sum-card">
        <div class="sum-icon si-orange"><i class="bi bi-hourglass-split"></i></div>
        <div>
            <div class="sum-val"><?= $totalPending ?></div>
            <div class="sum-lbl">Awaiting Verification</div>
        </div>
        <i class="bi bi-hourglass sum-card-deco"></i>
    </div>
    <div class="sum-card">
        <div class="sum-icon si-red"><i class="bi bi-currency-exchange"></i></div>
        <div>
            <div class="sum-val" style="font-size:1.2rem;">₱<?= number_format($totalPendingAmt, 0) ?></div>
            <div class="sum-lbl">Pending Amount</div>
        </div>
        <i class="bi bi-cash sum-card-deco"></i>
    </div>
    <div class="sum-card">
        <div class="sum-icon si-green"><i class="bi bi-check-circle-fill"></i></div>
        <div>
            <div class="sum-val"><?= $totalVerified ?></div>
            <div class="sum-lbl">Recently Verified</div>
        </div>
        <i class="bi bi-check2-all sum-card-deco"></i>
    </div>
    <div class="sum-card">
        <div class="sum-icon si-blue"><i class="bi bi-cash-stack"></i></div>
        <div>
            <div class="sum-val" style="font-size:1.2rem;">₱<?= number_format($totalVerifiedAmt, 0) ?></div>
            <div class="sum-lbl">Verified Amount</div>
        </div>
        <i class="bi bi-wallet2 sum-card-deco"></i>
    </div>
</div>

<!-- ── FLASH MESSAGES ─────────────────────────────────────────────── -->
<?php if ($success): ?>
<div class="flash-success">
    <i class="bi bi-check-circle-fill" style="font-size:1.1rem;"></i>
    <span><?= $success ?></span>
</div>
<?php endif; ?>
<?php if ($error): ?>
<div class="flash-error">
    <i class="bi bi-exclamation-triangle-fill" style="font-size:1.1rem;"></i>
    <span><?= $error ?></span>
</div>
<?php endif; ?>

<!-- ── PENDING PAYMENTS ───────────────────────────────────────────── -->
<div class="section-title">
    <i class="bi bi-hourglass-split" style="color:#f59e0b;"></i>
    Pending Payments
    <?php if (empty($pendingPayments)): ?>
    <span class="section-title-badge" style="background:#f0fdf4;color:#166534;border:1px solid #bbf7d0;">All Clear</span>
    <?php else: ?>
    <span class="section-title-badge" style="background:#fff7ed;color:#c2410c;border:1px solid #fed7aa;"><?= count($pendingPayments) ?> waiting</span>
    <?php endif; ?>
</div>

<?php if (empty($pendingPayments)): ?>
<div class="empty-box">
    <div class="empty-icon-wrap">
        <i class="bi bi-check-circle-fill"></i>
    </div>
    <h5>No pending payments to verify</h5>
    <p>All payments have been processed. Staff-submitted payments will appear here once submitted.</p>
</div>

<?php else: ?>
<?php foreach ($pendingPayments as $p):
    $particulars = $p['particulars'] ?? '';
    $typeBadge   = match(true) {
        str_contains($particulars, 'New Niche')   => 'type-badge-niche',
        str_contains($particulars, 'Maintenance') => 'type-badge-maint',
        str_contains($particulars, 'Exhume')      => 'type-badge-exhume',
        default => 'type-badge-other'
    };
    $isStaff = ($p['submitted_by_role'] ?? '') === 'staff';

    // Parse coverage_year for display — stored as "YYYY-YYYY" range
    $coverageDisplay = '—';
    if (!empty($p['coverage_year'])) {
        $coverageDisplay = htmlspecialchars($p['coverage_year']);
    }
?>
<div class="pend-card <?= $isStaff ? 'staff-submitted' : '' ?>">

    <!-- Top Row -->
    <div class="pend-card-top">
        <div class="pend-badges">
            <span class="or-badge"><?= htmlspecialchars($p['or_number'] ?? 'OR-PENDING') ?></span>
            <span class="rec-badge"><?= htmlspecialchars($p['record_code']) ?></span>
            <span class="<?= $typeBadge ?>"><?= htmlspecialchars($particulars ?: '—') ?></span>
            <?php if ($isStaff): ?>
            <span class="staff-submitted-badge"><i class="bi bi-person-badge me-1"></i>Staff Submitted</span>
            <?php endif; ?>
        </div>
        <div class="amount-big">₱<?= number_format(floatval($p['amount']), 2) ?></div>
    </div>

    <!-- Meta Row -->
    <div class="meta-strip">
        <span><i class="bi bi-person-fill me-1"></i><strong><?= htmlspecialchars($p['deceased_name']) ?></strong></span>
        <span><i class="bi bi-building me-1"></i><?= htmlspecialchars($p['record_code']) ?></span>
        <?php if (!empty($p['submitted_by_email'])): ?>
        <span><i class="bi bi-person-check me-1"></i>Submitted by: <strong><?= htmlspecialchars($p['submitted_by_email']) ?></strong> (<?= htmlspecialchars($p['submitted_by_role'] ?? 'unknown') ?>)</span>
        <?php endif; ?>
        <span><i class="bi bi-clock me-1"></i><?= date('M j, Y g:i A', strtotime($p['created_at'])) ?></span>
    </div>

    <!-- Info Grid -->
    <div class="info-grid">
        <div class="info-cell">
            <div class="lbl">Payer Name</div>
            <div class="val"><?= htmlspecialchars($p['payer_name'] ?? '—') ?></div>
        </div>
        <?php if (!empty($p['payer_contact'])): ?>
        <div class="info-cell">
            <div class="lbl">Payer Contact</div>
            <div class="val"><?= htmlspecialchars($p['payer_contact']) ?></div>
        </div>
        <?php endif; ?>
        <div class="info-cell">
            <div class="lbl">Payment Date</div>
            <div class="val"><?= $p['date_paid'] ? date('M j, Y', strtotime($p['date_paid'])) : '—' ?></div>
        </div>
        <div class="info-cell">
            <div class="lbl">Coverage Year</div>
            <div class="val"><?= $coverageDisplay ?></div>
        </div>
        <div class="info-cell">
            <div class="lbl">Location</div>
            <div class="val">
                <?php
                $locParts = [];
                if (!empty($p['block']))      $locParts[] = 'Blk ' . $p['block'];
                if (!empty($p['lot']))        $locParts[] = 'Lot ' . $p['lot'];
                if (!empty($p['grave_type'])) $locParts[] = $p['grave_type'];
                echo htmlspecialchars(implode(' · ', $locParts) ?: '—');
                ?>
            </div>
        </div>
        <div class="info-cell">
            <div class="lbl">Balance Before</div>
            <div class="val" style="color:#ef4444;">₱<?= number_format(floatval($p['balance_before'] ?? 0), 2) ?></div>
        </div>
        <div class="info-cell">
            <div class="lbl">Balance After</div>
            <div class="val" style="color:<?= floatval($p['balance_after'] ?? 0) <= 0 ? '#16a34a' : '#ef4444' ?>;">
                ₱<?= number_format(floatval($p['balance_after'] ?? 0), 2) ?>
                <?php if (floatval($p['balance_after'] ?? 0) <= 0): ?>
                <span style="font-size:.65rem;background:#dcfce7;color:#166534;padding:1px 6px;border-radius:5px;margin-left:3px;">SETTLED</span>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if (!empty($p['remarks'])): ?>
    <div class="remarks-box">
        <i class="bi bi-chat-text-fill"></i>
        <em><?= htmlspecialchars($p['remarks']) ?></em>
    </div>
    <?php endif; ?>

    <!-- Action Buttons -->
    <div class="pend-actions">
        <form method="POST" style="display:inline;"
              onsubmit="return confirm('Verify this payment?\n\nOR#: <?= htmlspecialchars(addslashes($p['or_number'] ?? '')) ?>\nAmount: ₱<?= number_format(floatval($p['amount']), 2) ?>\n\nThis will set status to CONFIRMED and update the record balance.');">
            <input type="hidden" name="payment_id" value="<?= (int)$p['id'] ?>">
            <button type="submit" name="verify_payment" class="btn-verify">
                <i class="bi bi-check-circle-fill"></i> Verify &amp; Confirm
            </button>
        </form>

        <button type="button" class="btn-reject-trigger"
            data-bs-toggle="modal" data-bs-target="#rejectModal<?= (int)$p['id'] ?>">
            <i class="bi bi-x-circle"></i> Reject
        </button>

        <a href="view.php?id=<?= (int)$p['record_id'] ?>" class="btn-view-rec" target="_blank">
            <i class="bi bi-eye"></i> View Record
        </a>
    </div>
</div>

<!-- Reject Modal -->
<div class="modal fade" id="rejectModal<?= (int)$p['id'] ?>" tabindex="-1" aria-labelledby="rejectLabel<?= (int)$p['id'] ?>" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="rejectLabel<?= (int)$p['id'] ?>">
                    <i class="bi bi-x-circle me-2"></i>Reject Payment
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST">
                <input type="hidden" name="payment_id" value="<?= (int)$p['id'] ?>">
                <div class="modal-body">
                    <p style="font-size:.86rem;color:#374151;">
                        Rejecting <strong class="or-badge"><?= htmlspecialchars($p['or_number'] ?? '') ?></strong>
                        — <span style="font-weight:700;color:#16a34a;">₱<?= number_format(floatval($p['amount']), 2) ?></span>
                        submitted by <strong><?= htmlspecialchars($p['submitted_by_email'] ?? 'staff') ?></strong>
                    </p>
                    <label class="form-label fw-bold" style="font-size:.82rem;color:#374151;">
                        Reason for Rejection <span class="text-danger">*</span>
                    </label>
                    <textarea class="form-control" name="reject_reason" rows="3" required
                        placeholder="Enter reason for rejection…"></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal" style="border-radius:9px;">Cancel</button>
                    <button type="submit" name="reject_payment" class="btn-confirm-reject">
                        <i class="bi bi-x-circle-fill"></i> Confirm Rejection
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endforeach; ?>
<?php endif; ?>

<!-- ── RECENTLY VERIFIED ──────────────────────────────────────────── -->
<?php if (!empty($recentlyVerified)): ?>
<div class="section-title mt-4">
    <i class="bi bi-check2-all" style="color:#22c55e;"></i>
    Recently Verified
    <span class="section-title-badge" style="background:#f0fdf4;color:#166534;border:1px solid #bbf7d0;">Last 20</span>
</div>

<div class="table-card">
    <div class="table-card-header">
        <div class="table-card-title">
            <i class="bi bi-check-circle-fill"></i>
            Confirmed Payments
        </div>
        <span class="table-card-badge"><?= count($recentlyVerified) ?> records</span>
    </div>
    <div class="table-responsive">
        <table class="v-table">
            <thead>
                <tr>
                    <th>OR #</th>
                    <th>Record</th>
                    <th>Deceased</th>
                    <th>Type</th>
                    <th>Coverage</th>
                    <th class="text-end">Amount</th>
                    <th>Date Paid</th>
                    <th>Submitted By</th>
                    <th>Verified By</th>
                    <th>Verified At</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($recentlyVerified as $rv): ?>
                <tr>
                    <td><span class="or-code-sm"><?= htmlspecialchars($rv['or_number']) ?></span></td>
                    <td><span class="rec-code-sm"><?= htmlspecialchars($rv['record_code']) ?></span></td>
                    <td style="font-size:.8rem;"><?= htmlspecialchars($rv['deceased_name']) ?></td>
                    <td><span class="verified-pill"><?= htmlspecialchars($rv['particulars']) ?></span></td>
                    <td style="font-size:.78rem;font-family:'Courier New',monospace;"><?= htmlspecialchars($rv['coverage_year'] ?? '—') ?></td>
                    <td class="text-end fw-bold" style="font-family:'Courier New',monospace;color:#16a34a;">
                        ₱<?= number_format(floatval($rv['amount']), 2) ?>
                    </td>
                    <td style="font-size:.78rem;"><?= $rv['date_paid'] ? date('M j, Y', strtotime($rv['date_paid'])) : '—' ?></td>
                    <td style="font-size:.76rem;color:#7c3aed;"><?= htmlspecialchars($rv['submitted_by_email'] ?? '—') ?></td>
                    <td style="font-size:.76rem;"><?= htmlspecialchars($rv['verified_by_email'] ?? '—') ?></td>
                    <td style="font-size:.75rem;white-space:nowrap;color:#6b7280;">
                        <?= $rv['verified_at'] ? date('M j, Y g:i A', strtotime($rv['verified_at'])) : '—' ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

</div><!-- /page-wrapper -->

<?php include __DIR__ . '/../templates/footer.php'; ?>