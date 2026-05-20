<?php
/**
 * Generate Exhume Permit
 * Cemetery Records & Payment Management System
 *
 * Automatically triggered after Exhume payment is confirmed.
 * Generates an official, printable Exhume Permit with LGU header.
 *
 * FIX: Replaced undefined getCurrentUserName() with getCurrentUser()
 *      and extract name from the returned user array.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

global $db;

$recordId  = (int)($_GET['record_id']  ?? 0);
$paymentId = (int)($_GET['payment_id'] ?? 0);
$orNumber  = sanitize($_GET['or_number'] ?? '');

if (!$recordId || !$paymentId) {
    die('<div style="padding:2rem;color:#dc2626;font-family:Arial;">Invalid permit request. Missing record or payment ID.</div>');
}

// Load record
$db->query("SELECT * FROM cemetery_records WHERE id = :id");
$db->bind(':id', $recordId);
$record = $db->single();

if (!$record) {
    die('<div style="padding:2rem;color:#dc2626;font-family:Arial;">Record not found.</div>');
}

// Load exhume payment
$db->query("SELECT * FROM payments WHERE id = :id AND record_id = :rid AND particulars = 'Exhume' AND status = 'confirmed'");
$db->bind(':id',  $paymentId);
$db->bind(':rid', $recordId);
$payment = $db->single();

if (!$payment) {
    die('<div style="padding:2rem;color:#dc2626;font-family:Arial;">Exhume payment not found or not confirmed.</div>');
}

// Generate permit number
$permitNumber = 'EXH-' . date('Y') . '-' . str_pad($recordId, 5, '0', STR_PAD_LEFT) . '-' . str_pad($paymentId, 4, '0', STR_PAD_LEFT);

$siteName   = defined('SITE_NAME') ? SITE_NAME : 'Cemetery Records Management System';
$lguName    = defined('LGU_NAME')  ? LGU_NAME  : 'Bayan ng Oton, Iloilo';
$issuedDate = date('F j, Y');

// ── FIX: getCurrentUserName() does not exist — use getCurrentUser() instead ──
$currentUser = getCurrentUser();
$issuedBy    = 'Cemetery Administrator'; // safe default
if ($currentUser) {
    // Try common name column variations
    if (!empty($currentUser['full_name'])) {
        $issuedBy = $currentUser['full_name'];
    } elseif (!empty($currentUser['name'])) {
        $issuedBy = $currentUser['name'];
    } elseif (!empty($currentUser['first_name']) && !empty($currentUser['last_name'])) {
        $issuedBy = trim($currentUser['first_name'] . ' ' . $currentUser['last_name']);
    } elseif (!empty($currentUser['username'])) {
        $issuedBy = $currentUser['username'];
    } elseif (!empty($currentUser['email'])) {
        $issuedBy = $currentUser['email'];
    }
}
// ─────────────────────────────────────────────────────────────────────────────

// Location
$locParts = [];
if (!empty($record['block']))      $locParts[] = 'Block ' . $record['block'];
if (!empty($record['lot']))        $locParts[] = 'Lot '   . $record['lot'];
if (!empty($record['grave_type'])) $locParts[] = $record['grave_type'];
$location = implode(', ', $locParts) ?: '—';

// Log audit
logAudit(getCurrentUserId(), 'generate_exhume_permit', "Generated Exhume Permit #{$permitNumber} for record #{$recordId} OR#{$payment['or_number']}");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Exhume Permit — <?= htmlspecialchars($permitNumber) ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Times New Roman', Times, serif;
            background: #f4f4f4;
            min-height: 100vh;
            padding: 20px;
        }

        /* Screen toolbar */
        .screen-toolbar {
            background: #1a3c5e;
            color: #fff;
            padding: 12px 20px;
            border-radius: 10px;
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }
        .screen-toolbar h4 { margin: 0; font-size: 1rem; }
        .screen-toolbar .btn-group { display: flex; gap: 8px; }
        .btn-print-permit { background: #059669; color: #fff; border: none; padding: 8px 20px; border-radius: 8px; font-weight: 700; cursor: pointer; font-size: .9rem; }
        .btn-back { background: rgba(255,255,255,.2); color: #fff; border: none; padding: 8px 16px; border-radius: 8px; cursor: pointer; font-size: .85rem; text-decoration: none; }

        /* Permit page */
        .permit-page {
            background: #fff;
            max-width: 800px;
            margin: 0 auto;
            padding: 40px 50px;
            border: 3px double #1a3c5e;
            position: relative;
            min-height: 1050px;
        }

        /* Watermark */
        .permit-page::before {
            content: 'OFFICIAL';
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%) rotate(-45deg);
            font-size: 5rem;
            font-weight: 900;
            color: rgba(26, 60, 94, 0.06);
            letter-spacing: .5em;
            pointer-events: none;
            white-space: nowrap;
        }

        /* Header */
        .permit-header { text-align: center; margin-bottom: 30px; padding-bottom: 20px; border-bottom: 2px solid #1a3c5e; }
        .permit-header .lgu-seal { width: 80px; height: 80px; background: #1a3c5e; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 12px; color: #fff; font-size: 2rem; }
        .permit-header h1 { font-size: 1.1rem; font-weight: bold; color: #1a3c5e; text-transform: uppercase; letter-spacing: .08em; }
        .permit-header h2 { font-size: .9rem; color: #374151; margin-top: 2px; }
        .permit-header .dept { font-size: .85rem; color: #64748b; margin-top: 4px; }

        /* Title */
        .permit-title-block { text-align: center; margin: 24px 0; }
        .permit-title-block .doc-type { font-size: .75rem; letter-spacing: .2em; color: #64748b; text-transform: uppercase; }
        .permit-title-block h2 { font-size: 1.8rem; font-weight: bold; color: #7c2d12; text-transform: uppercase; letter-spacing: .05em; border: 3px solid #dc2626; display: inline-block; padding: 6px 30px; border-radius: 4px; margin: 6px 0; }
        .permit-title-block .permit-no { font-size: .85rem; color: #1a3c5e; font-weight: bold; margin-top: 4px; }

        /* Info table */
        .permit-info { width: 100%; border-collapse: collapse; margin: 20px 0; font-size: .9rem; }
        .permit-info tr td { padding: 8px 10px; }
        .permit-info tr td:first-child { width: 35%; color: #374151; font-weight: bold; border-right: 1px solid #e5e7eb; }
        .permit-info tr td:last-child { color: #111827; }
        .permit-info tr { border-bottom: 1px solid #f3f4f6; }
        .permit-info tr:nth-child(even) { background: #fafafa; }

        /* Authorization text */
        .auth-text { border: 2px solid #1a3c5e; border-radius: 6px; padding: 16px 20px; margin: 24px 0; background: #f0f4ff; font-size: .9rem; line-height: 1.7; color: #1e293b; }
        .auth-text strong { color: #1a3c5e; }

        /* Conditions */
        .conditions { margin: 20px 0; }
        .conditions h4 { font-size: .85rem; font-weight: bold; color: #7c2d12; text-transform: uppercase; letter-spacing: .05em; border-bottom: 1px solid #dc2626; padding-bottom: 4px; margin-bottom: 10px; }
        .conditions ol { padding-left: 20px; font-size: .82rem; color: #374151; line-height: 1.6; }
        .conditions ol li { margin-bottom: 5px; }

        /* Payment info box */
        .payment-box { background: #f0fdf4; border: 2px solid #10b981; border-radius: 8px; padding: 14px 18px; margin: 20px 0; display: flex; gap: 20px; flex-wrap: wrap; font-size: .85rem; }
        .payment-box .pb-item { flex: 1; min-width: 150px; }
        .payment-box .pb-label { color: #065f46; font-weight: 700; font-size: .72rem; text-transform: uppercase; }
        .payment-box .pb-value { font-size: 1rem; font-weight: 900; color: #111827; }

        /* Signature blocks */
        .signatures { display: flex; gap: 30px; margin-top: 40px; justify-content: space-between; }
        .sig-block { flex: 1; text-align: center; }
        .sig-line { border-top: 2px solid #374151; margin-top: 50px; padding-top: 6px; font-weight: bold; font-size: .85rem; color: #111827; }
        .sig-title { font-size: .75rem; color: #64748b; margin-top: 2px; }
        .sig-date  { font-size: .72rem; color: #94a3b8; margin-top: 4px; }

        /* Footer */
        .permit-footer { text-align: center; margin-top: 30px; padding-top: 16px; border-top: 1px solid #e5e7eb; font-size: .72rem; color: #94a3b8; }

        /* Valid stamp */
        .valid-stamp {
            position: absolute;
            bottom: 120px;
            right: 50px;
            border: 4px solid #dc2626;
            border-radius: 50%;
            width: 100px;
            height: 100px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            transform: rotate(-15deg);
            color: #dc2626;
            font-weight: 900;
            font-size: .65rem;
            text-transform: uppercase;
            letter-spacing: .05em;
            line-height: 1.4;
            text-align: center;
        }
        .valid-stamp .vs-main { font-size: 1.1rem; font-weight: 900; }

        @media print {
            body { background: #fff; padding: 0; }
            .screen-toolbar { display: none !important; }
            .permit-page { border: 3px double #1a3c5e; max-width: 100%; margin: 0; padding: 30px 40px; }
        }
    </style>
</head>
<body>

<!-- Screen Toolbar (hidden on print) -->
<div class="screen-toolbar">
    <h4>⚰ Exhume Permit — <?= htmlspecialchars($permitNumber) ?></h4>
    <div class="btn-group">
        <a href="view_record.php?id=<?= $recordId ?>" class="btn-back">← Back to Record</a>
        <a href="payments_history.php" class="btn-back">← Payments History</a>
        <button onclick="window.print()" class="btn-print-permit">🖨 Print Permit</button>
    </div>
</div>

<!-- Permit Document -->
<div class="permit-page">

    <!-- Valid Stamp -->
    <div class="valid-stamp">
        <div class="vs-main">PAID</div>
        <div>OR# <?= htmlspecialchars(substr($payment['or_number'] ?? '', -7)) ?></div>
    </div>

    <!-- LGU Header -->
    <div class="permit-header">
        <div class="lgu-seal">🏛</div>
        <h1>Republic of the Philippines</h1>
        <h2><?= htmlspecialchars($lguName) ?></h2>
        <div class="dept">Office of the Cemetery Administrator | Civil Registration &amp; Records Division</div>
    </div>

    <!-- Permit Title -->
    <div class="permit-title-block">
        <div class="doc-type">Official Document</div>
        <h2>Exhumation Permit</h2>
        <div class="permit-no">Permit No.: <?= htmlspecialchars($permitNumber) ?></div>
    </div>

    <!-- Authorization Text -->
    <div class="auth-text">
        This is to certify that permission is hereby granted to <strong><?= htmlspecialchars($payment['payer_name'] ?? $record['payer_name'] ?? '_______________') ?></strong>,
        as the authorized next of kin / representative, to proceed with the exhumation of the remains of
        <strong><?= htmlspecialchars($record['deceased_name']) ?></strong>,
        presently interred at <?= htmlspecialchars($location) ?>, <?= htmlspecialchars($lguName) ?> Municipal Cemetery,
        subject to the conditions stated below.
    </div>

    <!-- Record Details Table -->
    <table class="permit-info">
        <tr>
            <td>Record Code</td>
            <td><?= htmlspecialchars($record['record_code']) ?></td>
        </tr>
        <tr>
            <td>Deceased Name</td>
            <td><?= htmlspecialchars($record['deceased_name']) ?></td>
        </tr>
        <tr>
            <td>Date of Burial</td>
            <td><?= !empty($record['burial_date']) ? date('F j, Y', strtotime($record['burial_date'])) : '—' ?></td>
        </tr>
        <tr>
            <td>Niche Location</td>
            <td><?= htmlspecialchars($location) ?></td>
        </tr>
        <tr>
            <td>Grave Type</td>
            <td><?= htmlspecialchars($record['grave_type'] ?? '—') ?></td>
        </tr>
        <tr>
            <td>Reason for Exhumation</td>
            <td><?= htmlspecialchars($record['exhume_reason'] ?? ($payment['remarks'] ?? 'Non-payment of maintenance fees for 3+ consecutive years (LGU Ordinance)')) ?></td>
        </tr>
        <tr>
            <td>Authorized Representative</td>
            <td><?= htmlspecialchars($payment['payer_name'] ?? $record['payer_name'] ?? '—') ?></td>
        </tr>
        <tr>
            <td>Contact Number</td>
            <td><?= htmlspecialchars($payment['payer_contact'] ?? $record['payer_contact'] ?? '—') ?></td>
        </tr>
        <tr>
            <td>Permit Issued</td>
            <td><?= htmlspecialchars($issuedDate) ?></td>
        </tr>
        <tr>
            <td>Issued By</td>
            <td><?= htmlspecialchars($issuedBy) ?></td>
        </tr>
    </table>

    <!-- Payment Info -->
    <div class="payment-box">
        <div class="pb-item">
            <div class="pb-label">OR Number</div>
            <div class="pb-value"><?= htmlspecialchars($payment['or_number'] ?? '—') ?></div>
        </div>
        <div class="pb-item">
            <div class="pb-label">Exhume Fee Paid</div>
            <div class="pb-value">₱<?= number_format(floatval($payment['amount']), 2) ?></div>
        </div>
        <div class="pb-item">
            <div class="pb-label">Date of Payment</div>
            <div class="pb-value"><?= !empty($payment['date_paid']) ? date('F j, Y', strtotime($payment['date_paid'])) : '—' ?></div>
        </div>
        <div class="pb-item">
            <div class="pb-label">Coverage</div>
            <div class="pb-value"><?= htmlspecialchars($payment['coverage_year'] ?? '—') ?></div>
        </div>
    </div>

    <!-- Conditions -->
    <div class="conditions">
        <h4>⚠ Conditions &amp; Requirements</h4>
        <ol>
            <li>Exhumation must be carried out only by authorized cemetery personnel or a licensed funeral service in the presence of a cemetery administrator.</li>
            <li>The remains must be transferred to a new niche, columbary, or another authorized final resting place as specified by the family within <strong>30 days</strong> of permit issuance.</li>
            <li>All work must be done in compliance with local sanitation and health protocols.</li>
            <li>This permit is valid for <strong>60 days</strong> from the date of issuance and is non-transferable.</li>
            <li>Any damage to adjacent niches during the exhumation process shall be the full responsibility of the authorized representative.</li>
            <li>A copy of this permit must be presented to the cemetery caretaker before work commences.</li>
            <li>Failure to comply with these conditions may result in revocation of this permit.</li>
        </ol>
    </div>

    <!-- Signature Blocks -->
    <div class="signatures">
        <div class="sig-block">
            <div class="sig-line">AUTHORIZED REPRESENTATIVE</div>
            <div class="sig-title">(Signature over Printed Name)</div>
            <div class="sig-date">Date: ___________________</div>
        </div>
        <div class="sig-block">
            <div class="sig-line"><?= htmlspecialchars($issuedBy) ?></div>
            <div class="sig-title">Cemetery Administrator / Records Officer</div>
            <div class="sig-date">Issued: <?= htmlspecialchars($issuedDate) ?></div>
        </div>
        <div class="sig-block">
            <div class="sig-line">MUNICIPAL MAYOR / AUTHORIZED SIGNATORY</div>
            <div class="sig-title">Office of the Mayor</div>
            <div class="sig-date">Date: ___________________</div>
        </div>
    </div>

    <!-- Footer -->
    <div class="permit-footer">
        <strong><?= htmlspecialchars($siteName) ?></strong> | <?= htmlspecialchars($lguName) ?> Municipal Cemetery<br>
        Permit No.: <?= htmlspecialchars($permitNumber) ?> | OR#: <?= htmlspecialchars($payment['or_number'] ?? '—') ?> | Printed: <?= date('F j, Y g:i A') ?><br>
        <em>This is an official document. Alteration or falsification of this permit is punishable by law.</em>
    </div>

</div>

<script>
    // Auto-print on load
    window.addEventListener('load', function () {
        setTimeout(function () {
            if (confirm('Print the Exhume Permit now?')) {
                window.print();
            }
        }, 800);
    });
</script>

</body>
</html>