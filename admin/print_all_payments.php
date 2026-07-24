<?php
/**
 * Print All Payments (Combined Receipt)
 * Cemetery Records & Payment Management System
 *
 * Used right after add_payment.php saves a multi-type checkout sharing ONE
 * OR#. Renders that OR#'s line items as a single Accountable Form No. 51
 * style official receipt (same visual language as print_receipt.php).
 *
 * If no ?or_number= is supplied, falls back to a full payment-history
 * report for the record (legacy behavior), grouped by type.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

global $db;

$recordId  = (int)($_GET['record_id'] ?? 0);
$orNumber  = trim($_GET['or_number'] ?? '');
$autoPrint = (int)($_GET['autoprint'] ?? 0);

if ($recordId <= 0) {
    die('Invalid record ID.');
}

// ── Load cemetery record ───────────────────────────────────────────────────
$db->query("SELECT * FROM cemetery_records WHERE id = :id");
$db->bind(':id', $recordId);
$record = $db->single();
if (!$record) die('Record not found.');

// ── Per-type running totals (account balances, independent of this OR#) ────
$db->query("
    SELECT
        COALESCE(SUM(CASE WHEN particulars = 'New Niche'       THEN amount ELSE 0 END), 0) AS niche_paid,
        COALESCE(SUM(CASE WHEN particulars = 'Maintenance Fee' THEN amount ELSE 0 END), 0) AS maintenance_paid,
        COALESCE(SUM(CASE WHEN particulars = 'Exhume'          THEN amount ELSE 0 END), 0) AS exhume_paid
    FROM payments
    WHERE record_id = :id AND status = 'confirmed'
");
$db->bind(':id', $recordId);
$totals = $db->single();

$nicheDue   = floatval($record['total_due']       ?? 0);
$maintDue   = floatval($record['maintenance_due'] ?? 0);
$exhumeDue  = floatval($record['exhume_due']      ?? 0);

$nichePaid  = floatval($totals['niche_paid']       ?? 0);
$maintPaid  = floatval($totals['maintenance_paid'] ?? 0);
$exhumePaid = floatval($totals['exhume_paid']      ?? 0);

$nicheBal  = max(0, $nicheDue  - $nichePaid);
$maintBal  = max(0, $maintDue  - $maintPaid);
$exhumeBal = max(0, $exhumeDue - $exhumePaid);

$siteName = defined('SITE_NAME') ? SITE_NAME : 'Cemetery Records Management System';
$province = 'Iloilo';

$logoPath   = __DIR__ . '/../assets/oton.png';
$logoBase64 = file_exists($logoPath)
    ? 'data:image/png;base64,' . base64_encode(file_get_contents($logoPath))
    : '';
$sealPath   = __DIR__ . '/../assets/iloilo_seal.png';
$sealBase64 = file_exists($sealPath)
    ? 'data:image/png;base64,' . base64_encode(file_get_contents($sealPath))
    : '';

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

// ═══════════════════════════════════════════════════════════════════════
// MODE A — a specific OR# was passed: render it as ONE official receipt
// (this is what add_payment.php links to right after a checkout)
// ═══════════════════════════════════════════════════════════════════════
if ($orNumber !== '') {

    $db->query("
        SELECT * FROM payments
        WHERE record_id = :id AND or_number = :orno AND status = 'confirmed'
        ORDER BY id ASC
    ");
    $db->bind(':id', $recordId);
    $db->bind(':orno', $orNumber);
    $lineItems = $db->resultSet() ?: [];

    if (empty($lineItems)) {
        die('No payments found for OR#' . htmlspecialchars($orNumber) . '.');
    }

    $first       = $lineItems[0];
    $grandTotal  = array_sum(array_column($lineItems, 'amount'));
    $amountWords = amountInWords((float)$grandTotal);
    $datePaidFmt = !empty($first['date_paid']) ? date('n/j/y', strtotime($first['date_paid'])) : date('n/j/y');
    $payMethod   = strtolower($first['payment_method'] ?? 'cash');
    $hasMaintLine = in_array('Maintenance Fee', array_column($lineItems, 'particulars'));
    $isPartialMaint = $hasMaintLine && $maintBal > 0;
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Official Receipt — <?= htmlspecialchars($orNumber) ?></title>
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: 'Helvetica Neue', Arial, sans-serif; background: #6b6b6b; color: #1a1a1a; font-size: 12px; }

.toolbar { background:#003366; color:#fff; padding:10px 20px; display:flex; align-items:center; justify-content:space-between; font-size:13px; }
.toolbar-btns { display:flex; gap:8px; }
.btn { padding:7px 18px; border-radius:4px; border:none; cursor:pointer; font-size:12px; font-weight:700; text-decoration:none; display:inline-block; }
.btn-print { background:#f5a623; color:#003366; }
.btn-back { background:transparent; color:#fff; border:1px solid rgba(255,255,255,.5); }

.sheet { width:190mm; min-height:277mm; margin:20px auto; background:#6b6b6b; padding:10mm 0; display:flex; flex-direction:column; align-items:center; gap:10mm; }

.stub { width:100%; background:#ffffff; border:1.6px solid #16224a; border-radius:10px; padding:10px; position:relative; }
.copy-tag { text-align:center; font-size:9px; letter-spacing:2px; text-transform:uppercase; color:#16224a; font-weight:700; margin-bottom:5px; }
.stub-inner { border:1.2px solid #16224a; border-radius:6px; padding:12px 16px 16px; }

.hdr { display:flex; align-items:flex-start; justify-content:space-between; gap:10px; text-align:center; border-bottom:1.3px solid #16224a; padding-bottom:8px; margin-bottom:7px; }
.hdr .seal { width:58px; height:58px; flex-shrink:0; display:flex; align-items:center; justify-content:center; border-radius:50%; border:1.3px solid #16224a; background:#ffffff; font-size:22px; overflow:hidden; }
.hdr .seal img { width:100%; height:100%; object-fit:contain; }
.hdr .titles { flex:1; }
.hdr .or-title { font-weight:900; font-size:22px; letter-spacing:2.5px; text-transform:uppercase; color:#16224a; }
.hdr .rep { font-size:13px; color:#16224a; margin-top:2px; }
.hdr .province { font-weight:700; font-size:15px; font-style:italic; color:#16224a; }
.hdr .office { font-weight:900; font-size:16px; letter-spacing:.4px; color:#16224a; margin-top:2px; }
.hdr .muni { margin-top:3px; font-size:17px; color:#16224a; font-weight:700; font-family:'Brush Script MT', cursive; font-style:italic; }

.meta-grid { display:grid; grid-template-columns:1fr 1fr; border:1.3px solid #16224a; border-radius:8px; margin-bottom:7px; overflow:hidden; }
.meta-grid .cell { padding:6px 10px; border-right:1px solid #16224a; border-bottom:1px solid #16224a; }
.meta-grid .cell:nth-child(2n) { border-right:none; }
.meta-grid .cell:nth-last-child(-n+2) { border-bottom:none; }
.meta-grid .lbl { font-size:10px; color:#16224a; text-transform:uppercase; letter-spacing:.5px; }
.meta-grid .lbl-small { font-size:9.5px; line-height:1.3; color:#16224a; }
.meta-grid .val { font-size:16px; font-weight:700; color:#16224a; font-family:'Courier New', monospace; }
.meta-grid .dup { font-weight:900; font-size:16px; letter-spacing:1.5px; color:#16224a; }

.payor-box { border:1.3px solid #16224a; border-radius:8px; padding:7px 10px; margin-bottom:7px; }
.payor-box .lbl { font-size:10px; color:#16224a; text-transform:uppercase; letter-spacing:.5px; }
.payor-box .val { font-size:16px; font-weight:700; color:#16224a; line-height:1.3; }
.payor-box .sub { font-size:13px; color:#16224a; }

.noc { border:1.3px solid #16224a; border-radius:8px; margin-bottom:7px; overflow:hidden; }
.noc-head { display:grid; grid-template-columns:1fr 50mm 35mm; border-bottom:1.3px solid #16224a; }
.noc-head div { font-size:9.5px; text-transform:uppercase; letter-spacing:.4px; color:#16224a; padding:5px 8px; border-right:1px solid #16224a; }
.noc-head div:last-child { border-right:none; text-align:right; }
.noc-line { display:grid; grid-template-columns:1fr 50mm 35mm; }
.noc-col-1, .noc-col-2, .noc-col-3 { padding:6px 8px; border-right:1px solid #16224a; font-size:14px; color:#16224a; }
.noc-col-3 { border-right:none; text-align:right; font-family:'Courier New', monospace; }
.noc-row { font-weight:700; }
.noc-deceased { font-size:12px; color:#16224a; padding:5px 8px; }
.noc-deceased .lbl { font-size:9.5px; text-transform:uppercase; color:#16224a; display:block; }
.noc-total-row { display:grid; grid-template-columns:1fr 50mm 35mm; border-top:1.3px solid #16224a; }
.noc-total-row .lbl-cell { grid-column:1/3; padding:6px 8px; text-align:right; font-size:12px; font-weight:800; text-transform:uppercase; color:#16224a; border-right:1px solid #16224a; }
.noc-total-row .amt-cell { padding:6px 8px; text-align:right; font-weight:900; font-size:17px; font-family:'Courier New', monospace; color:#16224a; }

.aiw-box { border:1.3px solid #16224a; border-radius:8px; padding:7px 10px; margin-bottom:7px; }
.aiw-box .lbl { font-size:10px; color:#16224a; text-transform:uppercase; letter-spacing:.5px; }
.aiw-box .val { font-size:15px; font-weight:700; color:#16224a; line-height:1.35; }

.recv-box { border:1.3px solid #16224a; border-radius:8px; padding:7px 10px; margin-bottom:7px; font-size:12px; }
.recv-row { display:flex; align-items:center; gap:6px; flex-wrap:wrap; margin-bottom:4px; }
.recv-row .recv-lbl { font-weight:800; color:#16224a; text-transform:uppercase; font-size:11px; margin-right:2px; }
.chk { display:inline-flex; align-items:center; gap:3px; color:#16224a; }
.chk .box { width:12px; height:12px; border:1.2px solid #16224a; display:inline-block; flex-shrink:0; text-align:center; line-height:11px; font-size:10px; font-weight:900; }
.recv-line { font-size:11px; color:#16224a; border-top:1px dashed #16224a; padding-top:4px; margin-top:4px; }
.recv-line .lbl { text-transform:uppercase; color:#16224a; font-size:9.5px; }

.stub-stamp { position:absolute; top:20%; right:22mm; font-size:20px; font-weight:900; letter-spacing:4px; border:3px solid; padding:3px 10px; border-radius:5px; transform:rotate(-16deg); opacity:.6; pointer-events:none; }
.stamp-paid { color:#0a6b2e; border-color:#0a6b2e; }
.stamp-partial { color:#b35a00; border-color:#b35a00; }

.sig-row { display:flex; justify-content:space-between; align-items:flex-end; margin-top:9px; font-size:11px; color:#16224a; }
.sig-row .sig-cell { text-align:center; width:46%; }
.sig-row .sig-line { border-top:1px solid #16224a; margin-top:20px; padding-top:3px; }

.stub-footer { margin-top:7px; text-align:center; font-size:10px; color:#16224a; letter-spacing:.3px; }

.perf-divider { width:100%; border-top:2px dashed #c9ccd6; position:relative; }

@media print {
    body { background:#fff; }
    .toolbar { display:none !important; }
    .sheet { margin:0; background:#fff; width:100%; min-height:auto; padding:6mm 0; gap:6mm; }
    @page { size: A4 portrait; margin:8mm; }
}
</style>
</head>
<body>

<div class="toolbar">
    <span>🖨️ &nbsp;Official Receipt — <?= htmlspecialchars($orNumber) ?></span>
    <div class="toolbar-btns">
        <a href="payments_history.php" class="btn btn-back">← Back</a>
        <button class="btn btn-print" onclick="window.print()">🖨️ Print Receipt</button>
    </div>
</div>

<div class="sheet">
<?php foreach (['ORIGINAL', 'DUPLICATE'] as $i => $copyLabel):
    if ($i > 0): ?>
    <div class="perf-divider"></div>
    <?php endif; ?>
    <div class="stub">
        <div class="copy-tag"><?= $copyLabel ?> COPY</div>
        <div class="stub-inner">

            <div class="stub-stamp <?= $isPartialMaint ? 'stamp-partial' : 'stamp-paid' ?>">
                <?= $isPartialMaint ? 'PARTIAL' : 'PAID' ?>
            </div>

            <div class="hdr">
                <div class="seal"><?= $logoBase64 ? '<img src="'.$logoBase64.'" alt="Oton Seal">' : '🛡' ?></div>
                <div class="titles">
                    <div class="or-title">Official Receipt</div>
                    <div class="rep">Republic of the Philippines</div>
                    <div class="province">Province of <?= htmlspecialchars($province) ?></div>
                    <div class="office">OFFICE OF THE TREASURER</div>
                    <div class="muni">Oton</div>
                </div>
                <div class="seal"><?= $sealBase64 ? '<img src="'.$sealBase64.'" alt="Province Seal">' : '🏛' ?></div>
            </div>

            <div class="meta-grid">
                <div class="cell"><div class="lbl-small">Accountable Form No. 51<br>Revised January, 1992</div></div>
                <div class="cell" style="text-align:center;"><div class="dup"><?= $copyLabel ?></div></div>
                <div class="cell"><div class="lbl">Date</div><div class="val"><?= htmlspecialchars($datePaidFmt) ?></div></div>
                <div class="cell"><div class="lbl">IP No.</div><div class="val"><?= htmlspecialchars($orNumber) ?></div></div>
            </div>

            <div class="payor-box">
                <div class="lbl">Payor</div>
                <div class="val"><?= htmlspecialchars($first['payer_name'] ?? $record['payer_name'] ?? '—') ?></div>
                <?php if (!empty($record['address'])): ?><div class="sub"><?= htmlspecialchars($record['address']) ?></div><?php endif; ?>
            </div>

            <div class="noc">
                <div class="noc-head">
                    <div>Nature of Collection</div>
                    <div>Fund &amp; Account Code</div>
                    <div>Amount</div>
                </div>
                <?php foreach ($lineItems as $li): ?>
                <div class="noc-line">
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
                <div class="noc-deceased">
                    <span class="lbl">Deceased</span>
                    <?= htmlspecialchars($record['deceased_name'] ?? '—') ?>
                    &nbsp;·&nbsp; Blk <?= htmlspecialchars($record['block'] ?? '—') ?> Lot <?= htmlspecialchars($record['lot'] ?? '—') ?>
                </div>
                <div class="noc-total-row">
                    <div class="lbl-cell">Total</div>
                    <div class="amt-cell">₱<?= number_format($grandTotal, 2) ?></div>
                </div>
            </div>

            <div class="aiw-box">
                <div class="lbl">Amount in Words</div>
                <div class="val"><?= htmlspecialchars($amountWords) ?></div>
            </div>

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
                    <?= htmlspecialchars($first['reference_number'] ?? '') ?>
                </div>
                <div class="recv-line">
                    <span class="lbl">Date of Treasury Warrant / Check / Money Order:</span> &nbsp;
                </div>
            </div>

            <div class="sig-row">
                <div class="sig-cell"><div class="sig-line">Collecting Officer</div></div>
                <div class="sig-cell"><div class="sig-line">Payor's Signature</div></div>
            </div>

            <div class="stub-footer">Municipality of Oton · Province of Iloilo · <?= htmlspecialchars($siteName) ?></div>

        </div>
    </div>
<?php endforeach; ?>
</div>

<?php if ($autoPrint): ?>
<script>window.onload = function() { setTimeout(function() { window.print(); }, 800); };</script>
<?php endif; ?>

</body>
</html>
<?php
    exit;
}

// ═══════════════════════════════════════════════════════════════════════
// MODE B — no OR# given: legacy full payment-history report (all OR#s)
// ═══════════════════════════════════════════════════════════════════════
$db->query("
    SELECT
        p.id, p.or_number, p.particulars, p.amount, p.balance_before, p.balance_after,
        p.date_paid, p.coverage_year, p.due_date, p.payer_name, p.payer_contact,
        p.remarks, p.created_at
    FROM payments p
    WHERE p.record_id = :id AND p.status = 'confirmed'
    ORDER BY p.date_paid ASC, p.id ASC
");
$db->bind(':id', $recordId);
$payments = $db->resultSet() ?: [];

$db->query("
    SELECT
        COUNT(*) AS total_count,
        SUM(amount) AS grand_total_paid,
        COALESCE(SUM(CASE WHEN particulars = 'Penalty Fee (25%)' THEN amount ELSE 0 END), 0) AS penalty_paid
    FROM payments WHERE record_id = :id AND status = 'confirmed'
");
$db->bind(':id', $recordId);
$extraTotals = $db->single();
$penPaid     = floatval($extraTotals['penalty_paid'] ?? 0);
$grandPaid   = floatval($extraTotals['grand_total_paid'] ?? 0);
$grandBalance = max(0, $nicheBal + $maintBal + $exhumeBal);

$printDate = date('F j, Y g:i A');
$locParts = [];
if (!empty($record['block']))      $locParts[] = 'Block ' . $record['block'];
if (!empty($record['lot']))        $locParts[] = 'Lot '   . $record['lot'];
if (!empty($record['grave_type'])) $locParts[] = $record['grave_type'];
$locationDisplay = implode(' • ', $locParts) ?: '—';

$grouped = [];
foreach ($payments as $p) {
    $grouped[$p['particulars']][] = $p;
}
$typeOrder = ['New Niche', 'Maintenance Fee', 'Exhume', 'Penalty Fee (25%)'];
$typeColors = [
    'New Niche'         => ['bg' => '#eff6ff', 'border' => '#3b82f6', 'text' => '#1e40af', 'icon' => '🏛'],
    'Maintenance Fee'   => ['bg' => '#fffbeb', 'border' => '#f59e0b', 'text' => '#92400e', 'icon' => '🔧'],
    'Exhume'            => ['bg' => '#fff1f2', 'border' => '#ef4444', 'text' => '#991b1b', 'icon' => '⚰'],
    'Penalty Fee (25%)' => ['bg' => '#fff7ed', 'border' => '#f97316', 'text' => '#7c2d12', 'icon' => '⚠'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Payment Summary — <?= htmlspecialchars($record['record_code']) ?> | <?= htmlspecialchars($record['deceased_name']) ?></title>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600;700;800&family=DM+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
html { font-size: 13px; }
body { font-family: 'DM Sans', sans-serif; background: #f1f4f9; color: #1a2035; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
.print-wrapper { max-width: 900px; margin: 24px auto; background: #fff; border-radius: 16px; box-shadow: 0 4px 32px rgba(0,0,0,.12); overflow: hidden; }
.doc-header { background: linear-gradient(135deg, #0f172a 0%, #1e3a5f 55%, #1d4ed8 100%); padding: 2rem 2.5rem 1.5rem; position: relative; overflow: hidden; }
.doc-header::before { content: ''; position: absolute; top: -60px; right: -60px; width: 220px; height: 220px; border-radius: 50%; background: rgba(255,255,255,.05); pointer-events: none; }
.doc-header::after { content: ''; position: absolute; bottom: -40px; left: 200px; width: 140px; height: 140px; border-radius: 50%; background: rgba(255,255,255,.04); pointer-events: none; }
.org-name { font-size: .72rem; font-weight: 600; color: rgba(255,255,255,.6); text-transform: uppercase; letter-spacing: .1em; margin-bottom: .4rem; }
.doc-title { font-size: 1.55rem; font-weight: 800; color: #fff; letter-spacing: -.02em; line-height: 1.15; margin-bottom: .3rem; }
.doc-subtitle { font-size: .78rem; color: rgba(255,255,255,.6); }
.print-meta { position: absolute; top: 1.5rem; right: 2rem; text-align: right; font-size: .68rem; color: rgba(255,255,255,.5); line-height: 1.7; }
.official-badge { display: inline-block; background: rgba(255,255,255,.12); border: 1px solid rgba(255,255,255,.25); border-radius: 6px; padding: .2rem .7rem; font-size: .65rem; font-weight: 700; color: rgba(255,255,255,.85); text-transform: uppercase; letter-spacing: .08em; margin-top: .75rem; }
.record-panel { background: #f8fafc; border-bottom: 2px solid #e2e8f0; padding: 1.25rem 2.5rem; display: grid; grid-template-columns: repeat(4, 1fr); gap: .75rem 1.5rem; }
.info-cell .label { font-size: .62rem; font-weight: 700; text-transform: uppercase; letter-spacing: .07em; color: #94a3b8; margin-bottom: 2px; }
.info-cell .value { font-size: .82rem; font-weight: 600; color: #1a2035; }
.info-cell .value.code { font-family: 'DM Mono', monospace; color: #2563eb; font-size: .85rem; }
.summary-strip { display: grid; grid-template-columns: repeat(4, 1fr); gap: 0; border-bottom: 2px solid #e2e8f0; }
.sum-tile { padding: 1rem 1.25rem; border-right: 1px solid #e2e8f0; text-align: center; }
.sum-tile:last-child { border-right: none; }
.sum-tile .sum-label { font-size: .6rem; font-weight: 700; text-transform: uppercase; letter-spacing: .08em; margin-bottom: .3rem; }
.sum-tile .sum-amount { font-family: 'DM Mono', monospace; font-size: 1.05rem; font-weight: 700; line-height: 1.1; }
.sum-tile .sum-sub { font-size: .6rem; margin-top: .2rem; opacity: .65; }
.tile-niche { background: #eff6ff; color: #1e40af; }
.tile-maint { background: #fffbeb; color: #92400e; }
.tile-exhume { background: #fff1f2; color: #991b1b; }
.tile-total { background: #f0fdf4; color: #065f46; }
.doc-body { padding: 1.5rem 2.5rem 2rem; }
.type-section { margin-bottom: 1.5rem; }
.type-header { display: flex; align-items: center; gap: .6rem; padding: .6rem 1rem; border-radius: 8px 8px 0 0; border: 1.5px solid; border-bottom: none; font-size: .78rem; font-weight: 700; }
.type-header .type-icon { font-size: 1rem; }
.type-header .type-title { flex: 1; letter-spacing: .02em; }
.type-header .type-total { font-family: 'DM Mono', monospace; font-size: .85rem; font-weight: 700; }
.pay-table { width: 100%; border-collapse: collapse; border: 1.5px solid #e2e8f0; border-radius: 0 0 8px 8px; overflow: hidden; font-size: .74rem; }
.pay-table th { padding: .45rem .75rem; font-size: .6rem; font-weight: 700; text-transform: uppercase; letter-spacing: .07em; color: #64748b; background: #f8fafc; border-bottom: 1.5px solid #e2e8f0; text-align: left; white-space: nowrap; }
.pay-table th.num { text-align: right; }
.pay-table td { padding: .45rem .75rem; border-bottom: 1px solid #f1f5f9; vertical-align: middle; color: #1a2035; }
.pay-table td.num { text-align: right; font-family: 'DM Mono', monospace; font-size: .73rem; }
.pay-table tbody tr:last-child td { border-bottom: none; }
.pay-table tfoot td { padding: .5rem .75rem; font-weight: 700; background: #f8fafc; border-top: 2px solid #e2e8f0; font-family: 'DM Mono', monospace; font-size: .78rem; }
.or-chip { font-family: 'DM Mono', monospace; font-size: .7rem; font-weight: 600; background: #f5f3ff; color: #7c3aed; padding: 2px 7px; border-radius: 5px; display: inline-block; }
.bal-zero { color: #10b981; font-weight: 700; }
.bal-due { color: #dc2626; font-weight: 700; }
.grand-total-box { background: linear-gradient(135deg, #0f172a, #1e3a5f); border-radius: 12px; padding: 1.25rem 1.5rem; display: grid; grid-template-columns: repeat(3, 1fr) 1.4fr; gap: 1rem; margin-top: 1.5rem; color: #fff; }
.gt-cell .gt-label { font-size: .6rem; font-weight: 700; text-transform: uppercase; letter-spacing: .1em; opacity: .6; margin-bottom: .3rem; }
.gt-cell .gt-amount { font-family: 'DM Mono', monospace; font-size: 1rem; font-weight: 700; line-height: 1; }
.gt-cell.gt-balance .gt-amount { font-size: 1.25rem; color: <?= $grandBalance <= 0 ? '#34d399' : '#f87171' ?>; }
.status-tag { display: inline-flex; align-items: center; gap: 5px; padding: .25rem .75rem; border-radius: 20px; font-size: .7rem; font-weight: 700; }
.sig-strip { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 1.5rem; margin-top: 1.75rem; padding-top: 1.25rem; border-top: 1.5px dashed #cbd5e1; }
.sig-block { text-align: center; }
.sig-line { width: 80%; border-bottom: 1.5px solid #334155; margin: 2.5rem auto .5rem; }
.sig-label { font-size: .62rem; font-weight: 700; text-transform: uppercase; letter-spacing: .07em; color: #64748b; }
.sig-role { font-size: .6rem; color: #94a3b8; margin-top: 2px; }
.doc-footer { background: #f8fafc; border-top: 1.5px solid #e2e8f0; padding: .75rem 2.5rem; display: flex; justify-content: space-between; align-items: center; font-size: .63rem; color: #94a3b8; }
.print-controls { position: fixed; top: 16px; right: 16px; z-index: 999; display: flex; gap: .5rem; }
.print-btn { display: inline-flex; align-items: center; gap: .4rem; padding: .55rem 1.2rem; border-radius: 10px; font-size: .82rem; font-weight: 700; border: none; cursor: pointer; text-decoration: none; font-family: 'DM Sans', sans-serif; transition: all .2s; }
.btn-print { background: #0f172a; color: #fff; box-shadow: 0 4px 14px rgba(15,23,42,.35); }
.btn-print:hover { background: #1e3a5f; transform: translateY(-1px); }
.btn-back { background: #fff; color: #475569; border: 1.5px solid #e2e8f0; }
.btn-back:hover { background: #f8fafc; }
@media print {
    html { font-size: 11.5px; }
    body { background: #fff; }
    .print-wrapper { margin: 0; border-radius: 0; box-shadow: none; max-width: 100%; }
    .print-controls { display: none !important; }
    .type-section { page-break-inside: avoid; }
    .grand-total-box { page-break-inside: avoid; }
    .sig-strip { page-break-inside: avoid; }
}
</style>
</head>
<body>

<div class="print-controls">
    <a href="payments_history.php" class="print-btn btn-back">← Back</a>
    <button class="print-btn btn-print" onclick="window.print()">🖨 Print / Save PDF</button>
</div>

<div class="print-wrapper">

    <div class="doc-header">
        <div class="print-meta">
            Printed: <?= $printDate ?><br>
           By: <?= htmlspecialchars(function_exists('getCurrentUsername') ? (getCurrentUsername() ?? 'Admin') : 'Admin') ?><br>
            Page 1 of 1
        </div>
        <div class="org-name"><?= htmlspecialchars($siteName) ?></div>
        <div class="doc-title">Payment Summary Report</div>
        <div class="doc-subtitle">All confirmed payment transactions — all types — for this record</div>
        <div class="official-badge">🏛 Official Document</div>
    </div>

    <div class="record-panel">
        <div class="info-cell"><div class="label">Record Code</div><div class="value code"><?= htmlspecialchars($record['record_code']) ?></div></div>
        <div class="info-cell"><div class="label">Deceased Name</div><div class="value"><?= htmlspecialchars($record['deceased_name']) ?></div></div>
        <div class="info-cell"><div class="label">Location</div><div class="value"><?= htmlspecialchars($locationDisplay) ?></div></div>
        <div class="info-cell"><div class="label">Burial Date</div><div class="value"><?= $record['burial_date'] ? date('M j, Y', strtotime($record['burial_date'])) : '—' ?></div></div>
        <div class="info-cell"><div class="label">Payer Name</div><div class="value"><?= htmlspecialchars($record['payer_name'] ?? '—') ?></div></div>
        <div class="info-cell"><div class="label">Contact</div><div class="value"><?= htmlspecialchars($record['payer_contact'] ?? '—') ?></div></div>
        <div class="info-cell">
            <div class="label">Record Status</div>
            <div class="value">
                <?php $rs = $record['status'] ?? 'ACTIVE'; ?>
                <span class="status-tag" style="background:<?= match($rs) {
                    'PAID' => '#dcfce7', 'ACTIVE' => '#f0fdf4', 'DUE' => '#fef3c7',
                    'DELINQUENT' => '#fee2e2', 'FOR_PULLOUT' => '#1a0000', default => '#f1f5f9'
                } ?>;color:<?= match($rs) {
                    'PAID' => '#166534', 'ACTIVE' => '#065f46', 'DUE' => '#78350f',
                    'DELINQUENT' => '#991b1b', 'FOR_PULLOUT' => '#fca5a5', default => '#475569'
                } ?>;"><?= htmlspecialchars($rs) ?></span>
            </div>
        </div>
        <div class="info-cell"><div class="label">Last Payment</div><div class="value"><?= !empty($record['last_payment_date']) ? date('M j, Y', strtotime($record['last_payment_date'])) : '—' ?></div></div>
    </div>

    <div class="summary-strip">
        <div class="sum-tile tile-niche">
            <div class="sum-label">🏛 Niche Balance</div>
            <div class="sum-amount">₱<?= number_format($nicheBal, 2) ?></div>
            <div class="sum-sub">Due: ₱<?= number_format($nicheDue,2) ?> · Paid: ₱<?= number_format($nichePaid,2) ?></div>
        </div>
        <div class="sum-tile tile-maint">
            <div class="sum-label">🔧 Maintenance Balance</div>
            <div class="sum-amount">₱<?= number_format($maintBal, 2) ?></div>
            <div class="sum-sub">Due: ₱<?= number_format($maintDue,2) ?> · Paid: ₱<?= number_format($maintPaid,2) ?></div>
        </div>
        <div class="sum-tile tile-exhume">
            <div class="sum-label">⚰ Exhume Balance</div>
            <div class="sum-amount">₱<?= number_format($exhumeBal, 2) ?></div>
            <div class="sum-sub">Due: ₱<?= number_format($exhumeDue,2) ?> · Paid: ₱<?= number_format($exhumePaid,2) ?></div>
        </div>
        <div class="sum-tile tile-total">
            <div class="sum-label">💰 Total Outstanding</div>
            <div class="sum-amount" style="color:<?= $grandBalance<=0 ? '#059669' : '#dc2626' ?>;">₱<?= number_format($grandBalance, 2) ?></div>
            <div class="sum-sub">Grand Paid: ₱<?= number_format($grandPaid,2) ?> · <?= $extraTotals['total_count'] ?> transaction(s)</div>
        </div>
    </div>

    <div class="doc-body">
        <?php if (empty($payments)): ?>
        <div style="text-align:center;padding:3rem;color:#94a3b8;">
            <div style="font-size:2rem;opacity:.25;margin-bottom:.75rem;">📭</div>
            No confirmed payments found for this record.
        </div>
        <?php else: ?>
        <?php foreach ($typeOrder as $type): ?>
        <?php if (empty($grouped[$type])) continue; ?>
        <?php
            $tc = $typeColors[$type] ?? ['bg'=>'#f8fafc','border'=>'#e2e8f0','text'=>'#475569','icon'=>'💳'];
            $typeRows = $grouped[$type];
            $typeTotal = array_sum(array_column($typeRows, 'amount'));
        ?>
        <div class="type-section" data-type="<?= htmlspecialchars($type) ?>">
            <div class="type-header" style="background:<?= $tc['bg'] ?>;border-color:<?= $tc['border'] ?>;color:<?= $tc['text'] ?>;">
                <span class="type-icon"><?= $tc['icon'] ?></span>
                <span class="type-title"><?= htmlspecialchars($type) ?></span>
                <span style="font-size:.7rem;opacity:.75;"><?= count($typeRows) ?> transaction(s)</span>
                <span class="type-total">₱<?= number_format($typeTotal, 2) ?> paid</span>
            </div>
            <table class="pay-table">
                <thead>
                    <tr>
                        <th>#</th><th>OR Number</th><th>Payer</th><th>Coverage Year</th><th>Date Paid</th>
                        <th class="num">Amount Paid</th><th class="num">Balance Before</th><th class="num">Balance After</th><th>Remarks</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($typeRows as $i => $p): ?>
                    <tr>
                        <td style="color:#94a3b8;"><?= $i + 1 ?></td>
                        <td><span class="or-chip"><?= htmlspecialchars($p['or_number']) ?></span></td>
                        <td style="font-weight:500;"><?= htmlspecialchars($p['payer_name']) ?></td>
                        <td>📅 <?= htmlspecialchars($p['coverage_year'] ?? '—') ?></td>
                        <td><?= !empty($p['date_paid']) ? date('M j, Y', strtotime($p['date_paid'])) : '—' ?></td>
                        <td class="num" style="color:#059669;font-weight:700;">₱<?= number_format(floatval($p['amount']),2) ?></td>
                        <td class="num" style="color:#475569;">₱<?= number_format(floatval($p['balance_before']),2) ?></td>
                        <td class="num <?= floatval($p['balance_after'])<=0 ? 'bal-zero' : 'bal-due' ?>">
                            ₱<?= number_format(floatval($p['balance_after']),2) ?><?= floatval($p['balance_after'])<=0 ? ' ✅' : '' ?>
                        </td>
                        <td style="color:#64748b;font-size:.7rem;"><?= htmlspecialchars($p['remarks'] ?? '—') ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="5" style="color:#64748b;font-size:.72rem;font-weight:600;"><?= htmlspecialchars($type) ?> Subtotal</td>
                        <td class="num" style="color:#059669;">₱<?= number_format($typeTotal,2) ?></td>
                        <td colspan="3"></td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>

        <div class="grand-total-box">
            <div class="gt-cell"><div class="gt-label">🏛 Niche Paid</div><div class="gt-amount">₱<?= number_format($nichePaid,2) ?></div></div>
            <div class="gt-cell"><div class="gt-label">🔧 Maintenance Paid</div><div class="gt-amount">₱<?= number_format($maintPaid,2) ?></div></div>
            <div class="gt-cell"><div class="gt-label">⚰ Exhume + Penalty</div><div class="gt-amount">₱<?= number_format($exhumePaid + $penPaid,2) ?></div></div>
            <div class="gt-cell gt-balance"><div class="gt-label">💰 Total Outstanding Balance</div><div class="gt-amount">₱<?= number_format($grandBalance,2) ?><?= $grandBalance<=0 ? ' ✅' : '' ?></div></div>
        </div>

        <div class="sig-strip">
            <div class="sig-block"><div class="sig-line"></div><div class="sig-label">Prepared By</div><div class="sig-role">Cemetery Records Staff</div></div>
            <div class="sig-block"><div class="sig-line"></div><div class="sig-label">Verified By</div><div class="sig-role">Records Officer</div></div>
            <div class="sig-block"><div class="sig-line"></div><div class="sig-label">Approved By</div><div class="sig-role">LGU Administrator</div></div>
        </div>
    </div>

    <div class="doc-footer">
        <span><?= htmlspecialchars($siteName) ?> — Official Payment Summary</span>
        <span>Record: <strong><?= htmlspecialchars($record['record_code']) ?></strong> · <?= htmlspecialchars($record['deceased_name']) ?></span>
        <span>Printed: <?= $printDate ?></span>
    </div>

</div>

<script>
if (new URLSearchParams(location.search).get('autoprint') === '1') {
    window.addEventListener('load', () => setTimeout(() => window.print(), 400));
}
</script>
</body>
</html>