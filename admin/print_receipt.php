<?php
/**
 * Print Receipt — Official Receipt (Accountable Form No. 51 style)
 * Cemetery Records & Payment Management System
 * Bayan ng Oton, Lalawigan ng Iloilo
 *
 * Visually modeled after the physical LGU Treasurer's "Official Receipt"
 * (Accountable Form No. 51, Revised January 1992) booklet used by the
 * Province of Iloilo / Municipality of Oton Office of the Treasurer.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Print Receipt';
global $db;

$paymentId = (int)($_GET['payment_id'] ?? 0);
$recordId  = (int)($_GET['record_id']  ?? 0);
$autoPrint = (int)($_GET['autoprint']  ?? 0);

$payment = null;
$record  = null;

// ── Load payment ──────────────────────────────────────────────────────────────
if ($paymentId > 0) {
    $db->query("
        SELECT p.*, cr.record_code, cr.deceased_name, cr.block, cr.lot, cr.layer,
               cr.grave_type, cr.date_of_burial AS burial_date,
               cr.payer_name AS rec_payer, cr.payer_contact, cr.address, cr.email,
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

// ── Load record ───────────────────────────────────────────────────────────────
if ($recordId > 0) {
    $db->query("SELECT * FROM cemetery_records WHERE id = :id");
    $db->bind(':id', $recordId);
    $record = $db->single();

    if (!$payment && $record) {
        $db->query("
            SELECT p.*, cr.record_code, cr.deceased_name, cr.block, cr.lot, cr.layer,
                   cr.grave_type, cr.date_of_burial AS burial_date,
                   cr.payer_name AS rec_payer, cr.payer_contact, cr.address, cr.email,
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

    // Per-type totals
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
    echo '<div style="font-family:sans-serif;padding:2rem;color:#c00;">Receipt not found. <a href="payments_history.php">Go back</a>.</div>';
    exit;
}

// ── Pull every confirmed payment line sharing this OR# (Nature of Collection rows) ──
$lineItems = [];
$orNumber  = $payment['or_number'] ?? '';
if (!empty($orNumber)) {
    $db->query("
        SELECT particulars, amount, coverage_year
        FROM payments
        WHERE record_id = :rid AND or_number = :orno AND status = 'confirmed'
        ORDER BY id ASC
    ");
    $db->bind(':rid', $recordId);
    $db->bind(':orno', $orNumber);
    $lineItems = $db->resultSet() ?? [];
}
if (empty($lineItems)) {
    $lineItems = [[
        'particulars'   => $payment['particulars'] ?? '—',
        'amount'        => $payment['amount'] ?? 0,
        'coverage_year' => $payment['coverage_year'] ?? null,
    ]];
}
$grandTotal = array_sum(array_map(fn($l) => floatval($l['amount']), $lineItems));

// ── Amounts ───────────────────────────────────────────────────────────────────
$siteName   = defined('SITE_NAME') ? SITE_NAME : 'Cemetery Records Management System';
$province   = 'Iloilo';

$logoPath   = __DIR__ . '/../assets/oton.png';
$logoBase64 = file_exists($logoPath)
    ? 'data:image/png;base64,' . base64_encode(file_get_contents($logoPath))
    : '';
$sealPath   = __DIR__ . '/../assets/iloilo_seal.png';
$sealBase64 = file_exists($sealPath)
    ? 'data:image/png;base64,' . base64_encode(file_get_contents($sealPath))
    : '';

$nicheDue  = floatval($record['total_due'] ?? 0);
$maintDue  = floatval($record['maintenance_due'] ?? (defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500));
$exhumeDue = floatval($record['exhume_due'] ?? 0);

$nichePaid  = floatval($typePaid['niche_paid']  ?? 0);
$maintPaid  = floatval($typePaid['maint_paid']  ?? 0);
$exhumePaid = floatval($typePaid['exhume_paid'] ?? 0);

$nicheBalance  = max(0, $nicheDue  - $nichePaid);
$maintBalance  = max(0, $maintDue  - $maintPaid);
$exhumeBalance = max(0, $exhumeDue - $exhumePaid);

$isPartialMaint = in_array('Maintenance Fee', array_column($lineItems, 'particulars')) && $maintBalance > 0;

$payMethod = strtolower($payment['payment_method'] ?? 'cash');

// Number to words — pure PHP, no intl extension needed
function _n2w_chunk(int $n): string {
    static $ones = ['','ONE','TWO','THREE','FOUR','FIVE','SIX','SEVEN','EIGHT','NINE',
                    'TEN','ELEVEN','TWELVE','THIRTEEN','FOURTEEN','FIFTEEN','SIXTEEN',
                    'SEVENTEEN','EIGHTEEN','NINETEEN'];
    static $tens = ['','','TWENTY','THIRTY','FORTY','FIFTY','SIXTY','SEVENTY','EIGHTY','NINETY'];
    if ($n === 0) return '';
    if ($n < 20)  return $ones[$n];
    if ($n < 100) return $tens[(int)($n/10)] . ($n%10 ? ' '.$ones[$n%10] : '');
    return $ones[(int)($n/100)] . ' HUNDRED' . ($n%100 ? ' '._n2w_chunk($n%100) : '');
}
function amountInWords(float $amount): string {
    $p = (int)$amount;
    $c = (int)(round($amount - $p, 2) * 100);
    if ($p === 0) { $w = 'ZERO'; }
    else {
        $parts = [];
        $b = (int)($p/1000000000); $p %= 1000000000;
        $m = (int)($p/1000000);    $p %= 1000000;
        $t = (int)($p/1000);       $p %= 1000;
        if ($b) $parts[] = _n2w_chunk($b).' BILLION';
        if ($m) $parts[] = _n2w_chunk($m).' MILLION';
        if ($t) $parts[] = _n2w_chunk($t).' THOUSAND';
        if ($p) $parts[] = _n2w_chunk($p);
        $w = implode(' ', $parts);
    }
    return $w.' PESOS'.($c > 0 ? ' AND '.$c.'/100' : ' ONLY');
}
$amountWords = amountInWords((float)$grandTotal);
$datePaidFmt = !empty($payment['date_paid']) ? date('n/j/y', strtotime($payment['date_paid'])) : date('n/j/y');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Official Receipt — <?= htmlspecialchars($payment['or_number'] ?? 'Receipt') ?></title>
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

body {
    font-family: 'Helvetica Neue', Arial, sans-serif;
    background: #6b6b6b;
    color: #1a1a1a;
    font-size: 12px;
}

/* ── Screen toolbar ───────────────────────────────────────── */
.toolbar {
    background: #003366;
    color: #fff;
    padding: 10px 20px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    font-size: 13px;
}
.toolbar-btns { display: flex; gap: 8px; }
.btn {
    padding: 7px 18px; border-radius: 4px; border: none;
    cursor: pointer; font-size: 12px; font-weight: 700;
    text-decoration: none; display: inline-block;
}
.btn-print { background: #f5a623; color: #003366; }
.btn-back  { background: transparent; color: #fff; border: 1px solid rgba(255,255,255,.5); }

/* ── Page / sheet that holds the two stub copies stacked, like a booklet ── */
.sheet {
    width: 190mm;
    min-height: 277mm;
    margin: 20px auto;
    background: #6b6b6b;
    padding: 10mm 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 10mm;
}

/* ── Single receipt stub (clean white card, navy rule lines) ── */
.stub {
    width: 100%;
    background: #ffffff;
    border: 1.6px solid #16224a;
    border-radius: 10px;
    padding: 10px;
    position: relative;
}

.copy-tag {
    text-align: center;
    font-size: 9px;
    letter-spacing: 2px;
    text-transform: uppercase;
    color: #16224a;
    font-weight: 700;
    margin-bottom: 5px;
}

.stub-inner {
    border: 1.2px solid #16224a;
    border-radius: 6px;
    padding: 12px 16px 16px;
}

/* ── Header block ─────────────────────────────────────────── */
.hdr {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 10px;
    text-align: center;
    border-bottom: 1.3px solid #16224a;
    padding-bottom: 8px;
    margin-bottom: 7px;
}
.hdr .seal {
    width: 58px; height: 58px;
    flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    border-radius: 50%;
    border: 1.3px solid #16224a;
    background: #ffffff;
    font-size: 22px;
    overflow: hidden;
}
.hdr .seal img { width: 100%; height: 100%; object-fit: contain; }
.hdr .titles { flex: 1; }
.hdr .or-title {
    font-weight: 900; font-size: 22px; letter-spacing: 2.5px;
    text-transform: uppercase; color: #16224a;
}
.hdr .rep { font-size: 13px; color: #16224a; margin-top: 2px; }
.hdr .province { font-weight: 700; font-size: 15px; font-style: italic; color: #16224a; }
.hdr .office { font-weight: 900; font-size: 16px; letter-spacing: .4px; color: #16224a; margin-top: 2px; }
.hdr .muni {
    margin-top: 3px; font-size: 17px; color: #16224a; font-weight: 700;
    font-family: 'Brush Script MT', cursive; font-style: italic;
}

/* ── Form-no / Date / Duplicate / IP No grid ─────────────────── */
.meta-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    border: 1.3px solid #16224a;
    border-radius: 8px;
    margin-bottom: 7px;
    overflow: hidden;
}
.meta-grid .cell {
    padding: 6px 10px;
    border-right: 1px solid #16224a;
    border-bottom: 1px solid #16224a;
}
.meta-grid .cell:nth-child(2n) { border-right: none; }
.meta-grid .cell:nth-last-child(-n+2) { border-bottom: none; }
.meta-grid .lbl { font-size: 10px; color: #16224a; text-transform: uppercase; letter-spacing: .5px; }
.meta-grid .lbl-small { font-size: 9.5px; line-height: 1.3; color: #16224a; }
.meta-grid .val { font-size: 16px; font-weight: 700; color: #16224a; font-family: 'Courier New', monospace; }
.meta-grid .dup { font-weight: 900; font-size: 16px; letter-spacing: 1.5px; color: #16224a; }

/* ── Payor box ─────────────────────────────────────────────── */
.payor-box {
    border: 1.3px solid #16224a;
    border-radius: 8px;
    padding: 7px 10px;
    margin-bottom: 7px;
}
.payor-box .lbl { font-size: 10px; color: #16224a; text-transform: uppercase; letter-spacing: .5px; }
.payor-box .val { font-size: 16px; font-weight: 700; color: #16224a; line-height: 1.3; }
.payor-box .sub { font-size: 13px; color: #16224a; }

/* ── Nature of collection table ──────────────────────────── */
.noc {
    border: 1.3px solid #16224a;
    border-radius: 8px;
    margin-bottom: 7px;
    overflow: hidden;
}
.noc-head {
    display: grid;
    grid-template-columns: 1fr 50mm 35mm;
    border-bottom: 1.3px solid #16224a;
}
.noc-head div {
    font-size: 9.5px; text-transform: uppercase; letter-spacing: .4px;
    color: #16224a; padding: 5px 8px; border-right: 1px solid #16224a;
}
.noc-head div:last-child { border-right: none; text-align: right; }
.noc-body {
    display: grid;
    grid-template-columns: 1fr 50mm 35mm;
    min-height: 28mm;
}
.noc-col-1, .noc-col-2, .noc-col-3 {
    padding: 6px 8px;
    border-right: 1px solid #16224a;
    font-size: 14px;
    color: #16224a;
}
.noc-col-3 { border-right: none; text-align: right; font-family: 'Courier New', monospace; }
.noc-row { font-weight: 700; }
.noc-deceased { font-size: 12px; color: #16224a; margin-top: 4px; }
.noc-deceased .lbl { font-size: 9.5px; text-transform: uppercase; color: #16224a; display: block; }
.noc-total-row {
    display: grid;
    grid-template-columns: 1fr 50mm 35mm;
    border-top: 1.3px solid #16224a;
}
.noc-total-row .lbl-cell {
    grid-column: 1 / 3;
    padding: 6px 8px;
    text-align: right;
    font-size: 12px;
    font-weight: 800;
    text-transform: uppercase;
    color: #16224a;
    border-right: 1px solid #16224a;
}
.noc-total-row .amt-cell {
    padding: 6px 8px;
    text-align: right;
    font-weight: 900;
    font-size: 17px;
    font-family: 'Courier New', monospace;
    color: #16224a;
}

/* ── Amount in words ──────────────────────────────────────── */
.aiw-box {
    border: 1.3px solid #16224a;
    border-radius: 8px;
    padding: 7px 10px;
    margin-bottom: 7px;
}
.aiw-box .lbl { font-size: 10px; color: #16224a; text-transform: uppercase; letter-spacing: .5px; }
.aiw-box .val { font-size: 15px; font-weight: 700; color: #16224a; line-height: 1.35; }

/* ── Received via / payment method ───────────────────────── */
.recv-box {
    border: 1.3px solid #16224a;
    border-radius: 8px;
    padding: 7px 10px;
    margin-bottom: 7px;
    font-size: 12px;
}
.recv-row { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; margin-bottom: 4px; }
.recv-row .recv-lbl { font-weight: 800; color: #16224a; text-transform: uppercase; font-size: 11px; margin-right: 2px; }
.chk { display: inline-flex; align-items: center; gap: 3px; color: #16224a; }
.chk .box {
    width: 12px; height: 12px; border: 1.2px solid #16224a; display: inline-block; flex-shrink: 0;
    text-align: center; line-height: 11px; font-size: 10px; font-weight: 900;
}
.recv-line { font-size: 11px; color: #16224a; border-top: 1px dashed #16224a; padding-top: 4px; margin-top: 4px; }
.recv-line .lbl { text-transform: uppercase; color: #16224a; font-size: 9.5px; }

/* ── Status stamp ─────────────────────────────────────────── */
.stub-stamp {
    position: absolute;
    top: 20%; right: 22mm;
    font-size: 20px; font-weight: 900;
    letter-spacing: 4px;
    border: 3px solid;
    padding: 3px 10px;
    border-radius: 5px;
    transform: rotate(-16deg);
    opacity: .6;
    pointer-events: none;
}
.stamp-paid    { color: #0a6b2e; border-color: #0a6b2e; }
.stamp-partial { color: #b35a00; border-color: #b35a00; }

/* ── Signature line ───────────────────────────────────────── */
.sig-row {
    display: flex; justify-content: space-between; align-items: flex-end;
    margin-top: 9px; font-size: 11px; color: #16224a;
}
.sig-row .sig-cell { text-align: center; width: 46%; }
.sig-row .sig-line { border-top: 1px solid #16224a; margin-top: 20px; padding-top: 3px; }

.stub-footer {
    margin-top: 7px;
    text-align: center;
    font-size: 10px;
    color: #16224a;
    letter-spacing: .3px;
}

/* ── Perforation divider between the two stubs ──────────────── */
.perf-divider {
    width: 100%;
    border-top: 2px dashed #c9ccd6;
    position: relative;
}

/* ── Print styles ─────────────────────────────────────────── */
@media print {
    body { background: #fff; }
    .toolbar { display: none !important; }
    .sheet {
        margin: 0; background: #fff;
        width: 100%; min-height: auto; padding: 6mm 0; gap: 6mm;
    }
    @page { size: A4 portrait; margin: 8mm; }
}
</style>
</head>
<body>

<!-- ── Toolbar (screen only) ──────────────────────────────────────────────── -->
<div class="toolbar">
    <span>🖨️ &nbsp;Official Receipt — <?= htmlspecialchars($payment['or_number'] ?? 'Receipt') ?></span>
    <div class="toolbar-btns">
        <a href="javascript:history.back()" class="btn btn-back">← Back</a>
        <button class="btn btn-print" onclick="window.print()">🖨️ Print Receipt</button>
    </div>
</div>

<!-- ── Sheet holding ORIGINAL + DUPLICATE stub stacked vertically ────────────────── -->
<div class="sheet">
<?php
$copies = ['ORIGINAL', 'DUPLICATE'];
foreach ($copies as $i => $copyLabel):
    if ($i > 0): ?>
    <div class="perf-divider"></div>
    <?php endif; ?>
    <div class="stub">
        <div class="copy-tag"><?= $copyLabel ?> COPY</div>
        <div class="stub-inner">

            <div class="stub-stamp <?= $isPartialMaint ? 'stamp-partial' : 'stamp-paid' ?>">
                <?= $isPartialMaint ? 'PARTIAL' : 'PAID' ?>
            </div>

            <!-- Header -->
            <div class="hdr">
                <div class="seal">
                    <?= $logoBase64 ? '<img src="'.$logoBase64.'" alt="Oton Seal">' : '🛡' ?>
                </div>
                <div class="titles">
                    <div class="or-title">Official Receipt</div>
                    <div class="rep">Republic of the Philippines</div>
                    <div class="province">Province of <?= htmlspecialchars($province) ?></div>
                    <div class="office">OFFICE OF THE TREASURER</div>
                    <div class="muni">Oton</div>
                </div>
                <div class="seal">
                    <?= $sealBase64 ? '<img src="'.$sealBase64.'" alt="Province Seal">' : '🏛' ?>
                </div>
            </div>

            <!-- Form No / Date / Duplicate / IP No -->
            <div class="meta-grid">
                <div class="cell">
                    <div class="lbl-small">Accountable Form No. 51<br>Revised January, 1992</div>
                </div>
                <div class="cell" style="text-align:center;">
                    <div class="dup"><?= $copyLabel ?></div>
                </div>
                <div class="cell">
                    <div class="lbl">Date</div>
                    <div class="val"><?= htmlspecialchars($datePaidFmt) ?></div>
                </div>
                <div class="cell">
                    <div class="lbl">IP No.</div>
                    <div class="val"><?= htmlspecialchars($payment['or_number'] ?? 'N/A') ?></div>
                </div>
            </div>

            <!-- Payor -->
            <div class="payor-box">
                <div class="lbl">Payor</div>
                <div class="val"><?= htmlspecialchars($payment['payer_name'] ?? $record['payer_name'] ?? '—') ?></div>
                <?php if (!empty($record['address'])): ?>
                    <div class="sub"><?= htmlspecialchars($record['address']) ?></div>
                <?php endif; ?>
            </div>

            <!-- Nature of Collection -->
            <div class="noc">
                <div class="noc-head">
                    <div>Nature of Collection</div>
                    <div>Fund &amp; Account Code</div>
                    <div>Amount</div>
                </div>
                <div class="noc-body" style="display:block;">
                    <?php foreach ($lineItems as $li): ?>
                    <div class="noc-body" style="min-height:auto;">
                        <div class="noc-col-1 noc-row">
                            <?= htmlspecialchars($li['particulars']) ?>
                            <?php if (!empty($li['coverage_year'])): ?>
                                <span style="font-weight:400;color:#16224a;"> (<?= htmlspecialchars($li['coverage_year']) ?>)</span>
                            <?php endif; ?>
                        </div>
                        <div class="noc-col-2">&nbsp;</div>
                        <div class="noc-col-3">₱<?= number_format((float)$li['amount'], 2) ?></div>
                    </div>
                    <?php endforeach; ?>
                    <div class="noc-deceased" style="padding:5px 8px;">
                        <span class="lbl">Deceased</span>
                        <?= htmlspecialchars($payment['deceased_name'] ?? $record['deceased_name'] ?? '—') ?>
                        &nbsp;·&nbsp; Blk <?= htmlspecialchars($record['block'] ?? '—') ?> Lot <?= htmlspecialchars($record['lot'] ?? '—') ?>
                    </div>
                </div>
                <div class="noc-total-row">
                    <div class="lbl-cell">Total</div>
                    <div class="amt-cell">₱<?= number_format($grandTotal, 2) ?></div>
                </div>
            </div>

            <!-- Amount in words -->
            <div class="aiw-box">
                <div class="lbl">Amount in Words</div>
                <div class="val"><?= htmlspecialchars($amountWords) ?></div>
            </div>

            <!-- Received via -->
            <div class="recv-box">
                <div class="recv-row">
                    <span class="recv-lbl">Received:</span>
                    <span class="chk"><span class="box"><?= $payMethod === 'cash' ? '✓' : '' ?></span> Cash</span>
                    <span class="chk"><span class="box"><?= $payMethod === 'treasury warrant' ? '✓' : '' ?></span> Treasury Warrant</span>
                    <span class="chk"><span class="box"><?= $payMethod === 'check' ? '✓' : '' ?></span> Check</span>
                    <span class="chk"><span class="box"><?= $payMethod === 'money order' ? '✓' : '' ?></span> Money Order</span>
                </div>
                <div class="recv-line">
                    <span class="lbl">Treasury Warrant / Check / Money Order — Order No.:</span>
                    <?= htmlspecialchars($payment['reference_number'] ?? '') ?>
                </div>
                <div class="recv-line">
                    <span class="lbl">Date of Treasury Warrant / Check / Money Order:</span>
                    &nbsp;
                </div>
            </div>

            <!-- Signatures -->
            <div class="sig-row">
                <div class="sig-cell">
                    <div class="sig-line">Collecting Officer</div>
                </div>
                <div class="sig-cell">
                    <div class="sig-line">Payor's Signature</div>
                </div>
            </div>

            <div class="stub-footer">
                Municipality of Oton · Province of Iloilo · <?= htmlspecialchars($siteName) ?>
            </div>

        </div>
    </div>
<?php endforeach; ?>
</div>

<?php if ($autoPrint): ?>
<script>window.onload = function() { setTimeout(function() { window.print(); }, 800); };</script>
<?php endif; ?>

</body>
</html>