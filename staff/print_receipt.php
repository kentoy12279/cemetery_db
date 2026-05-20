<?php
/**
 * Print Receipt — STAFF VIEW
 * Cemetery Records & Payment Management System
 * Bayan ng Oton, Lalawigan ng Iloilo
 *
 * Staff version: read-only access, no admin privileges required.
 * Includes LGU logo, maintenance partial payment status, clean printable layout.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

// Staff auth check — adjust to match your auth system
requireStaff(); // or: requireLogin(); / requireRole('staff');

$pageTitle = 'Print Receipt (Staff)';
global $db;

$paymentId = (int)($_GET['payment_id'] ?? 0);
$recordId  = (int)($_GET['record_id']  ?? 0);
$autoPrint = (int)($_GET['autoprint']  ?? 0);

$payment = null;
$record  = null;

// Current staff user display name
$staffUser = '';
if (function_exists('getCurrentUsername')) {
    $staffUser = getCurrentUsername() ?? 'Staff';
} elseif (function_exists('getCurrentUserEmail')) {
    $staffUser = getCurrentUserEmail() ?? 'Staff';
} else {
    $staffUser = 'Staff';
}

// Load payment
if ($paymentId > 0) {
    $db->query("
        SELECT p.*, cr.record_code, cr.deceased_name, cr.block, cr.lot, cr.layer,
               cr.grave_type, cr.date_of_burial AS burial_date, cr.payer_name AS rec_payer,
               cr.payer_contact, cr.address, cr.email,
               u.email AS created_by_email
        FROM payments p
        JOIN cemetery_records cr ON p.record_id = cr.id
        LEFT JOIN users u ON p.created_by = u.id
        WHERE p.id = :pid
    ");
    $db->bind(':pid', $paymentId);
    $payment = $db->single();
    if ($payment) $recordId = (int)$payment['record_id'];
}

// Load record
if ($recordId > 0) {
    $db->query("SELECT * FROM cemetery_records WHERE id = :id");
    $db->bind(':id', $recordId);
    $record = $db->single();

    if (!$payment && $record) {
        $db->query("
            SELECT p.*, cr.record_code, cr.deceased_name, cr.block, cr.lot, cr.layer,
                   cr.grave_type, cr.date_of_burial AS burial_date, cr.payer_name AS rec_payer,
                   cr.payer_contact, cr.address, cr.email,
                   u.email AS created_by_email
            FROM payments p
            JOIN cemetery_records cr ON p.record_id = cr.id
            LEFT JOIN users u ON p.created_by = u.id
            WHERE p.record_id = :rid AND p.status = 'confirmed'
            ORDER BY p.date_paid DESC, p.id DESC LIMIT 1
        ");
        $db->bind(':rid', $recordId);
        $payment = $db->single();
    }

    // Per-type summary
    $db->query("
        SELECT
            COALESCE(SUM(CASE WHEN particulars='New Niche'       THEN amount ELSE 0 END),0) AS niche_paid,
            COALESCE(SUM(CASE WHEN particulars='Maintenance Fee' THEN amount ELSE 0 END),0) AS maint_paid,
            COALESCE(SUM(CASE WHEN particulars='Exhume'          THEN amount ELSE 0 END),0) AS exhume_paid
        FROM payments WHERE record_id=:rid AND status='confirmed'
    ");
    $db->bind(':rid', $recordId);
    $typePaid = $db->single();
}

if (!$payment || !$record) {
    echo '<div style="font-family:sans-serif;padding:2rem;color:red;">Receipt not found. <a href="payments_history.php">Go back</a>.</div>';
    exit;
}

$siteName   = defined('SITE_NAME') ? SITE_NAME : 'Cemetery Records Management System';
$lguName    = 'LGU Bayan ng Oton, Iloilo';
$logoPath   = __DIR__ . '/../assets/oton.png';
$logoBase64 = '';
if (file_exists($logoPath)) {
    $logoBase64 = 'data:image/png;base64,' . base64_encode(file_get_contents($logoPath));
}

$nicheDue  = floatval($record['total_due'] ?? 0);
$maintDue  = floatval($record['maintenance_due'] ?? (defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500));
$exhumeDue = floatval($record['exhume_due'] ?? 0);

$nichePaid  = floatval($typePaid['niche_paid']  ?? 0);
$maintPaid  = floatval($typePaid['maint_paid']  ?? 0);
$exhumePaid = floatval($typePaid['exhume_paid'] ?? 0);

$nicheBalance  = max(0, $nicheDue  - $nichePaid);
$maintBalance  = max(0, $maintDue  - $maintPaid);
$exhumeBalance = max(0, $exhumeDue - $exhumePaid);

$isPartialMaint = ($payment['particulars'] === 'Maintenance Fee') && $maintBalance > 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Official Receipt (Staff) — <?= htmlspecialchars($payment['or_number'] ?? 'Receipt') ?></title>
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: 'Segoe UI', Arial, sans-serif; background: #f0f0f0; color: #1e293b; font-size: 14px; }

/* ── SCREEN CONTROLS ── */
.screen-controls {
    background: #1a3a5c; color: #fff; padding: 12px 24px;
    display: flex; align-items: center; justify-content: space-between; gap: 12px;
}
.screen-controls h6 { margin: 0; font-size: .9rem; }
.btn-print { background: #10b981; color: #fff; border: none; padding: 8px 20px;
  border-radius: 8px; font-weight: 700; cursor: pointer; font-size: .85rem; }
.btn-back  { background: rgba(255,255,255,.2); color: #fff; border: 1px solid rgba(255,255,255,.4);
  padding: 8px 16px; border-radius: 8px; font-weight: 600; cursor: pointer; font-size: .85rem;
  text-decoration: none; }

/* ── STAFF NOTICE BAR ── */
.staff-notice-bar {
    background: #fef3c7;
    border-bottom: 2px solid #f59e0b;
    padding: .4rem 24px;
    display: flex;
    align-items: center;
    gap: .5rem;
    font-size: .72rem;
    font-weight: 600;
    color: #78350f;
}
.staff-notice-bar .badge {
    background: #f59e0b;
    color: #fff;
    padding: 1px 8px;
    border-radius: 20px;
    font-size: .65rem;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: .06em;
}

/* ── WRAPPER ── */
.receipt-wrapper { max-width: 760px; margin: 24px auto; background: #fff;
  border-radius: 12px; overflow: hidden; box-shadow: 0 8px 32px rgba(0,0,0,.15); }

/* ── HEADER ── */
.receipt-header {
    background: #1a3a5c; color: #fff;
    padding: 24px 32px; display: flex; align-items: center; gap: 20px;
}
.lgu-logo { width: 70px; height: 70px; border-radius: 50%;
  border: 3px solid rgba(255,255,255,.4); object-fit: cover; flex-shrink: 0; }
.lgu-logo-placeholder { width: 70px; height: 70px; border-radius: 50%;
  background: rgba(255,255,255,.2); display: flex; align-items: center; justify-content: center;
  font-size: 1.8rem; flex-shrink: 0; }
.receipt-header-text h1 { font-size: 1.1rem; font-weight: 800; color: #fff; margin: 0; }
.receipt-header-text p  { font-size: .8rem; color: rgba(255,255,255,.8); margin: 2px 0 0; }
/* Staff copy tag inside header */
.staff-copy-tag {
    margin-left: auto;
    flex-shrink: 0;
    background: rgba(245,158,11,.25);
    border: 1px solid rgba(245,158,11,.6);
    border-radius: 8px;
    padding: 6px 14px;
    text-align: center;
}
.staff-copy-tag span { display: block; }
.staff-copy-tag .tag-label { font-size: .6rem; font-weight: 800; text-transform: uppercase; letter-spacing: .1em; color: #fcd34d; }
.staff-copy-tag .tag-user  { font-size: .7rem; color: rgba(255,255,255,.8); margin-top: 2px; }

.official-receipt-bar {
    background: linear-gradient(90deg, #10b981, #059669);
    padding: 10px 32px;
    display: flex; align-items: center; justify-content: space-between;
}
.official-receipt-bar .title { color: #fff; font-size: 1rem; font-weight: 800; letter-spacing: .5px; text-transform: uppercase; }
.official-receipt-bar .or-num { color: #fff; font-family: 'Courier New', monospace; font-size: .9rem; font-weight: 700; }

/* ── BODY ── */
.receipt-body { padding: 28px 32px; }

.info-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 24px; }
.info-section h4 { font-size: .72rem; font-weight: 700; text-transform: uppercase; letter-spacing: .08em;
  color: #94a3b8; margin-bottom: 10px; }
.info-row { display: flex; justify-content: space-between; padding: 5px 0; border-bottom: 1px solid #f1f5f9; font-size: .84rem; }
.info-row:last-child { border-bottom: none; }
.info-label { color: #64748b; }
.info-value { font-weight: 600; color: #1e293b; text-align: right; max-width: 60%; }

.payment-detail { background: #f8fafc; border-radius: 10px; padding: 18px 22px; margin-bottom: 20px; border: 1px solid #e2e8f0; }
.payment-detail h4 { font-size: .72rem; font-weight: 700; text-transform: uppercase; letter-spacing: .08em; color: #94a3b8; margin-bottom: 12px; }
.amount-row { display: flex; justify-content: space-between; align-items: center; padding: 7px 0; border-bottom: 1px solid #e2e8f0; }
.amount-row:last-child { border-bottom: none; }
.amount-row.total { border-top: 2px solid #1a3a5c; margin-top: 6px; padding-top: 10px; }
.amount-row.total .amount-label { font-weight: 800; color: #1e293b; font-size: .95rem; }
.amount-row.total .amount-value { font-weight: 900; color: #10b981; font-size: 1.2rem; font-family: 'Courier New', monospace; }
.amount-label { color: #475569; font-size: .84rem; }
.amount-value { font-weight: 700; font-size: .88rem; font-family: 'Courier New', monospace; }

.partial-notice { background: #fef9c3; border: 1.5px solid #f59e0b; border-radius: 8px;
  padding: 10px 14px; font-size: .8rem; color: #92400e; margin-bottom: 16px; }

.balance-summary { display: grid; grid-template-columns: repeat(3,1fr); gap: 10px; margin-bottom: 20px; }
.bal-card { background: #f0fdf4; border-radius: 8px; padding: 10px 14px; text-align: center;
  border: 1px solid #bbf7d0; }
.bal-card.has-balance { background: #fef2f2; border-color: #fca5a5; }
.bal-card .bal-label { font-size: .68rem; text-transform: uppercase; color: #64748b; letter-spacing: .06em; }
.bal-card .bal-value { font-size: 1rem; font-weight: 900; color: #15803d; font-family: monospace; }
.bal-card.has-balance .bal-value { color: #dc2626; }

/* ── SIGNATURES ── */
.signatures { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 20px; margin-top: 28px; }
.sig-box { text-align: center; }
.sig-line { border-bottom: 1.5px solid #94a3b8; margin-bottom: 6px; height: 40px; }
.sig-label { font-size: .72rem; color: #64748b; }
.sig-name  { font-size: .78rem; font-weight: 700; color: #1e293b; }

/* ── FOOTER ── */
.receipt-footer { background: #f8fafc; border-top: 1px solid #e2e8f0;
  padding: 14px 32px; text-align: center; font-size: .72rem; color: #94a3b8; }

/* ── STATUS STAMP ── */
.status-stamp {
    position: absolute; top: 40px; right: 40px;
    border: 3px solid #10b981; color: #10b981;
    border-radius: 6px; padding: 4px 12px; font-size: 1rem; font-weight: 900;
    letter-spacing: 2px; transform: rotate(-15deg); opacity: .8; pointer-events: none;
}
.status-stamp.partial { border-color: #f59e0b; color: #f59e0b; }
.receipt-page { position: relative; }

/* ── PRINT STYLES ── */
@media print {
    body { background: #fff; }
    .screen-controls { display: none !important; }
    .staff-notice-bar { display: none !important; }
    .receipt-wrapper { box-shadow: none; border-radius: 0; margin: 0; }
    .receipt-page { page-break-inside: avoid; }
}
</style>
</head>
<body>

<!-- Screen Controls -->
<div class="screen-controls">
    <h6>🖨️ Print Receipt (Staff) — <?= htmlspecialchars($payment['or_number'] ?? 'Receipt') ?></h6>
    <div style="display:flex;gap:10px;">
        <a href="javascript:history.back()" class="btn-back">← Back</a>
        <button class="btn-print" onclick="window.print()">🖨️ Print</button>
    </div>
</div>

<!-- Staff Notice (screen only) -->
<div class="staff-notice-bar">
    <span class="badge">Staff View</span>
    This is a read-only receipt. Contact an administrator for corrections or voids.
</div>

<!-- Receipt -->
<div class="receipt-wrapper">
<div class="receipt-page">

    <?php if ($isPartialMaint): ?>
    <div class="status-stamp partial">PARTIAL</div>
    <?php else: ?>
    <div class="status-stamp">PAID</div>
    <?php endif; ?>

    <!-- Header -->
    <div class="receipt-header">
        <?php if ($logoBase64): ?>
        <img src="<?= $logoBase64 ?>" alt="Oton LGU Seal" class="lgu-logo">
        <?php else: ?>
        <div class="lgu-logo-placeholder">🏛</div>
        <?php endif; ?>
        <div class="receipt-header-text">
            <h1><?= htmlspecialchars($siteName) ?></h1>
            <p><?= htmlspecialchars($lguName) ?></p>
            <?php if (!empty($record['address'])): ?>
            <p style="font-size:.75rem;"><?= htmlspecialchars($record['address']) ?></p>
            <?php endif; ?>
        </div>
        <!-- Staff copy indicator -->
        <div class="staff-copy-tag">
            <span class="tag-label">📋 Staff Copy</span>
            <span class="tag-user"><?= htmlspecialchars($staffUser) ?></span>
        </div>
    </div>

    <!-- OR Bar -->
    <div class="official-receipt-bar">
        <div class="title"><i>📄</i> Official Receipt</div>
        <div class="or-num">OR# <?= htmlspecialchars($payment['or_number'] ?? 'N/A') ?></div>
    </div>

    <div class="receipt-body">

        <!-- Partial Notice -->
        <?php if ($isPartialMaint): ?>
        <div class="partial-notice">
            <strong>⚠️ Partial Maintenance Payment.</strong>
            Remaining maintenance balance: <strong>₱<?= number_format($maintBalance,2) ?></strong>.
            Please continue payments until fully settled.
        </div>
        <?php endif; ?>

        <!-- Info Grid -->
        <div class="info-grid">
            <!-- Record Info -->
            <div class="info-section">
                <h4>Cemetery Record</h4>
                <div class="info-row">
                    <span class="info-label">Record Code</span>
                    <span class="info-value"><?= htmlspecialchars($payment['record_code']) ?></span>
                </div>
                <div class="info-row">
                    <span class="info-label">Deceased Name</span>
                    <span class="info-value"><?= htmlspecialchars($payment['deceased_name']) ?></span>
                </div>
                <div class="info-row">
                    <span class="info-label">Block / Lot</span>
                    <span class="info-value">Blk <?= htmlspecialchars($record['block']??'—') ?> · Lot <?= htmlspecialchars($record['lot']??'—') ?></span>
                </div>
                <?php if (!empty($record['layer'])): ?>
                <div class="info-row">
                    <span class="info-label">Layer</span>
                    <span class="info-value"><?= htmlspecialchars($record['layer']) ?></span>
                </div>
                <?php endif; ?>
                <?php if (!empty($record['date_of_burial'])): ?>
                <div class="info-row">
                    <span class="info-label">Date of Burial</span>
                    <span class="info-value"><?= date('M j, Y', strtotime($record['date_of_burial'])) ?></span>
                </div>
                <?php endif; ?>
            </div>

            <!-- Payer Info -->
            <div class="info-section">
                <h4>Payer Information</h4>
                <div class="info-row">
                    <span class="info-label">Payer Name</span>
                    <span class="info-value"><?= htmlspecialchars($payment['payer_name'] ?? $record['payer_name'] ?? '—') ?></span>
                </div>
                <?php if (!empty($record['payer_contact'])): ?>
                <div class="info-row">
                    <span class="info-label">Contact</span>
                    <span class="info-value"><?= htmlspecialchars($record['payer_contact']) ?></span>
                </div>
                <?php endif; ?>
                <?php if (!empty($record['address'])): ?>
                <div class="info-row">
                    <span class="info-label">Address</span>
                    <span class="info-value"><?= htmlspecialchars($record['address']) ?></span>
                </div>
                <?php endif; ?>
                <div class="info-row">
                    <span class="info-label">Date of Payment</span>
                    <span class="info-value"><?= !empty($payment['date_paid']) ? date('M j, Y', strtotime($payment['date_paid'])) : date('M j, Y') ?></span>
                </div>
                <div class="info-row">
                    <span class="info-label">Coverage Year</span>
                    <span class="info-value"><?= htmlspecialchars($payment['coverage_year'] ?? date('Y')) ?></span>
                </div>
            </div>
        </div>

        <!-- Payment Details -->
        <div class="payment-detail">
            <h4>Payment Details</h4>
            <div class="amount-row">
                <span class="amount-label">Payment Type</span>
                <span class="amount-value"><?= htmlspecialchars($payment['particulars'] ?? '—') ?></span>
            </div>
            <div class="amount-row">
                <span class="amount-label">Balance Before Payment</span>
                <span class="amount-value">₱<?= number_format(floatval($payment['balance_before']??0),2) ?></span>
            </div>
            <div class="amount-row">
                <span class="amount-label">Amount Paid (This Receipt)</span>
                <span class="amount-value" style="color:#059669;">₱<?= number_format(floatval($payment['amount']),2) ?></span>
            </div>
            <div class="amount-row">
                <span class="amount-label">Remaining Balance After</span>
                <span class="amount-value" style="color:<?= floatval($payment['balance_after']??0)<=0?'#059669':'#dc2626' ?>;">
                    ₱<?= number_format(floatval($payment['balance_after']??0),2) ?>
                    <?= floatval($payment['balance_after']??0)<=0 ? ' ✓' : '' ?>
                </span>
            </div>
            <div class="amount-row total">
                <span class="amount-label">AMOUNT PAID</span>
                <span class="amount-value">₱<?= number_format(floatval($payment['amount']),2) ?></span>
            </div>
            <?php if (!empty($payment['remarks'])): ?>
            <div class="amount-row" style="border-top:1px dashed #e2e8f0;margin-top:8px;">
                <span class="amount-label">Remarks</span>
                <span class="amount-value" style="font-family:inherit;font-weight:400;color:#64748b;">
                    <?= htmlspecialchars($payment['remarks']) ?>
                </span>
            </div>
            <?php endif; ?>
        </div>

        <!-- Balance Summary per Type -->
        <h4 style="font-size:.72rem;text-transform:uppercase;letter-spacing:.08em;color:#94a3b8;margin-bottom:10px;">Account Balance Summary</h4>
        <div class="balance-summary">
            <div class="bal-card <?= $nicheBalance > 0 ? 'has-balance' : '' ?>">
                <div class="bal-label">New Niche</div>
                <div class="bal-value">₱<?= number_format($nicheBalance,2) ?></div>
                <div style="font-size:.68rem;color:#94a3b8;">Balance</div>
            </div>
            <div class="bal-card <?= $maintBalance > 0 ? 'has-balance' : '' ?>">
                <div class="bal-label">Maintenance</div>
                <div class="bal-value">₱<?= number_format($maintBalance,2) ?></div>
                <div style="font-size:.68rem;color:#94a3b8;">Balance</div>
            </div>
            <div class="bal-card <?= $exhumeBalance > 0 ? 'has-balance' : '' ?>">
                <div class="bal-label">Exhume</div>
                <div class="bal-value">₱<?= number_format($exhumeBalance,2) ?></div>
                <div style="font-size:.68rem;color:#94a3b8;">Balance</div>
            </div>
        </div>

        <!-- Signatures -->
        <div class="signatures">
            <div class="sig-box">
                <div class="sig-line"></div>
                <div class="sig-name"><?= htmlspecialchars($record['payer_name'] ?? '—') ?></div>
                <div class="sig-label">Payer Signature / Date</div>
            </div>
            <div class="sig-box">
                <div class="sig-line"></div>
                <div class="sig-name">Cashier / Collector</div>
                <div class="sig-label">Received By</div>
            </div>
            <div class="sig-box">
                <div class="sig-line"></div>
                <div class="sig-name">Cemetery Administrator</div>
                <div class="sig-label">Approved By</div>
            </div>
        </div>

    </div><!-- /receipt-body -->

    <div class="receipt-footer">
        <p><?= htmlspecialchars($siteName) ?> — <?= htmlspecialchars($lguName) ?></p>
        <p>
            Receipt generated: <?= date('F j, Y g:i A') ?> by <?= htmlspecialchars($staffUser) ?>
            · This is an official document. Keep for your records.
        </p>
        <?php if (!empty($payment['created_by_email'])): ?>
        <p>Processed by: <?= htmlspecialchars($payment['created_by_email']) ?></p>
        <?php endif; ?>
    </div>

</div><!-- /receipt-page -->
</div><!-- /receipt-wrapper -->

<?php if ($autoPrint): ?>
<script>window.onload = function() { setTimeout(function() { window.print(); }, 800); };</script>
<?php endif; ?>

</body>
</html>