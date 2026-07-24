<?php
/**
 * admin Import Records — from Google Sheet (Sheet E, enhanced layout)
 *
 * ══════════════════════════════════════════════════════════════════════
 * SOURCE OF TRUTH FOR COLUMN MAPPING
 * ──────────────────────────────────────────────────────────────────────
 * Expects the header row produced by "Cemetery_Records_Sheet_E_Enhanced.xlsx"
 * (tab "E - Records"), exported as CSV — either uploaded directly, or pulled
 * from a Google Sheet published as CSV (File > Share > Publish to web > CSV).
 *
 * Two-step flow:
 *   1. action=preview  → parse + validate, nothing written to DB yet
 *   2. action=commit   → upsert into cemetery_records (+ a payments row
 *                        when Total Paid > 0), keyed on record_code
 *
 * "Review Status" = "Flagged - Columbarium" on the sheet imports as an
 * already-flagged DELINQUENT record (is_delinquent=1) so it lands straight
 * in columbarium_transfer.php, same as records.php's flag_columbarium action.
 * "Needs Review" imports as a normal active/overdue record — the computed
 * monitoring engine in records.php will surface it for Review on its own.
 * No penalties are ever applied on import, consistent with LGU Rule 3.
 * ══════════════════════════════════════════════════════════════════════
 */

require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/constants.php';

requireAdmin();

$pageTitle       = 'Import Records';
$pageDescription = 'Import cemetery records from the Google Sheet (Sheet E) CSV export.';

global $db;

// ══════════════════════════════════════════════════════════════════════
// COLUMN MAP — Sheet header (lowercased, trimmed) → internal key
// ══════════════════════════════════════════════════════════════════════
const SHEET_COLUMN_MAP = [
    'control #'                     => 'record_code',
    'name of deceased'              => 'deceased_name',
    'address'                       => 'address',
    'payor / client'                => 'payer_name',
    'payor contact'                 => 'payer_contact',
    'email'                         => 'email',
    'date of death'                 => 'date_of_death',
    'burial date'                   => 'burial_date',
    'block'                         => 'block',
    'lot'                           => 'lot',
    'layer'                         => 'layer',
    'particulars'                   => 'particulars',
    'or #'                          => 'or_number',
    'date paid'                     => 'date_paid',
    'total paid'                    => 'total_paid',
    'niche due (total)'             => 'niche_due',
    'maintenance due'               => 'maintenance_due',
    'exhume due'                    => 'exhume_due',
    'payment mode'                  => 'payment_mode',
    'annual due date'               => 'annual_due_date',
    'admin flagged delinquent?'     => 'admin_flagged',
    'review status'                 => 'review_status',
    'delinquent reason'             => 'delinquent_reason',
    'delinquent notes'              => 'delinquent_notes',
];

const REQUIRED_KEYS = ['record_code', 'deceased_name'];

// ══════════════════════════════════════════════════════════════════════
// HELPERS
// ══════════════════════════════════════════════════════════════════════
function irParseDate(?string $val): ?string {
    $val = trim((string)$val);
    if ($val === '') return null;
    $ts = strtotime($val);
    return $ts ? date('Y-m-d', $ts) : null;
}

function irParseMoney(?string $val): float {
    $val = trim((string)($val ?? ''));
    $val = preg_replace('/[^\d.\-]/', '', $val); // strip ₱, commas, spaces
    return $val === '' ? 0.0 : (float)$val;
}

function irParsePaymentMode(?string $val): string {
    $val = strtolower(trim((string)$val));
    return $val === 'annual_3yr' ? 'annual_3yr' : 'niche_5yr';
}

/** Normalizes a raw header cell into a lookup key: collapses embedded newlines/whitespace to single spaces. */
function irNormalizeHeaderKey(string $col): string {
    $col = str_replace(["\r\n", "\r", "\n"], ' ', $col);
    $col = preg_replace('/\s+/', ' ', $col);
    return strtolower(trim($col));
}

/** Sniffs whether the file uses comma or semicolon as its field delimiter (some regional exports use ';'). */
function irDetectDelimiter(string $csvContent): string {
    $firstLine = strtok($csvContent, "\r\n") ?: '';
    $commas     = substr_count($firstLine, ',');
    $semicolons = substr_count($firstLine, ';');
    return $semicolons > $commas ? ';' : ',';
}

/**
 * Reads a CSV string (already fetched) into an array of associative rows keyed by
 * SHEET_COLUMN_MAP values. Uses a real stream-based CSV parser (fgetcsv) rather than
 * splitting on newlines first — a naive split breaks on any quoted field that itself
 * contains a line break, such as the wrapped "Admin Flagged / Delinquent?" header cell
 * exported from Google Sheets/Excel, which otherwise misaligns every column.
 *
 * Also returns 'raw_header' + 'mapped_header' so the UI can show a diagnostic table
 * when nothing matches, instead of a dead-end "no rows found" message.
 */
function irParseCsv(string $csvContent): array {
    // Strip a leading UTF-8 BOM, which Google Sheets/Excel CSV exports commonly include
    // and which would otherwise corrupt matching on the very first header ("Control #").
    $csvContent = preg_replace('/^\xEF\xBB\xBF/', '', $csvContent);
    $delimiter  = irDetectDelimiter($csvContent);

    $stream = fopen('php://temp', 'r+');
    fwrite($stream, $csvContent);
    rewind($stream);

    $rawHeader = fgetcsv($stream, 0, $delimiter);
    if ($rawHeader === false || $rawHeader === null) {
        fclose($stream);
        return ['header' => [], 'rows' => [], 'raw_header' => [], 'delimiter' => $delimiter];
    }

    $header = [];
    foreach ($rawHeader as $col) {
        $key = irNormalizeHeaderKey((string)$col);
        $header[] = SHEET_COLUMN_MAP[$key] ?? null; // null = unmapped/ignored column
    }

    $rows = [];
    while (($cells = fgetcsv($stream, 0, $delimiter)) !== false) {
        if ($cells === null) continue;
        if (count($cells) === 1 && trim((string)($cells[0] ?? '')) === '') continue; // blank line

        $row = [];
        foreach ($header as $i => $key) {
            if ($key === null) continue;
            $row[$key] = $cells[$i] ?? '';
        }
        if (!empty(array_filter($row, fn($v) => trim((string)$v) !== ''))) {
            $rows[] = $row;
        }
    }
    fclose($stream);
    return ['header' => $header, 'rows' => $rows, 'raw_header' => $rawHeader, 'delimiter' => $delimiter];
}

/** Normalizes + validates one parsed row. Returns ['data' => [...], 'errors' => [...]] */
function irNormalizeRow(array $row): array {
    $errors = [];
    foreach (REQUIRED_KEYS as $k) {
        if (empty(trim((string)($row[$k] ?? '')))) {
            $errors[] = "Missing required field: $k";
        }
    }

    $paymentMode = irParsePaymentMode($row['payment_mode'] ?? 'niche_5yr');
    $totalPaid   = irParseMoney($row['total_paid']   ?? 0);
    $nicheDue    = irParseMoney($row['niche_due']     ?? 0);
    $maintDue    = irParseMoney($row['maintenance_due'] ?? 0);
    $exhumeDue   = irParseMoney($row['exhume_due']    ?? 0);

    $reviewStatus  = trim((string)($row['review_status']  ?? ''));
    $adminFlagged  = strtolower(trim((string)($row['admin_flagged'] ?? '')));
    $isColumbarium = ($reviewStatus === 'Flagged - Columbarium') || ($adminFlagged === 'yes');

    if ($paymentMode === 'annual_3yr' && empty(trim((string)($row['annual_due_date'] ?? '')))) {
        $errors[] = 'annual_3yr record missing Annual Due Date';
    }

    $data = [
        'record_code'       => trim((string)($row['record_code'] ?? '')),
        'deceased_name'     => trim((string)($row['deceased_name'] ?? '')),
        'address'           => trim((string)($row['address'] ?? '')),
        'payer_name'        => trim((string)($row['payer_name'] ?? '')),
        'payer_contact'     => trim((string)($row['payer_contact'] ?? '')),
        'email'             => trim((string)($row['email'] ?? '')),
        'date_of_death'     => irParseDate($row['date_of_death'] ?? null),
        'burial_date'       => irParseDate($row['burial_date'] ?? null),
        'block'             => trim((string)($row['block'] ?? '')),
        'lot'               => trim((string)($row['lot'] ?? '')),
        'layer'             => (int)($row['layer'] ?? 0),
        'particulars'       => trim((string)($row['particulars'] ?? '')) ?: 'Burial Fee',
        'or_number'         => trim((string)($row['or_number'] ?? '')),
        'date_paid'         => irParseDate($row['date_paid'] ?? null),
        'total_paid'        => $totalPaid,
        'niche_due'         => $nicheDue,
        'maintenance_due'   => $maintDue,
        'exhume_due'        => $exhumeDue,
        'payment_mode'      => $paymentMode,
        'annual_due_date'   => irParseDate($row['annual_due_date'] ?? null),
        'is_delinquent'     => $isColumbarium ? 1 : 0,
        'status'            => $isColumbarium ? 'DELINQUENT' : 'ACTIVE',
        'delinquent_reason' => trim((string)($row['delinquent_reason'] ?? '')),
        'delinquent_notes'  => trim((string)($row['delinquent_notes'] ?? '')),
    ];

    return ['data' => $data, 'errors' => $errors];
}

// ══════════════════════════════════════════════════════════════════════
// STEP 1 — FETCH SOURCE (upload or published Google Sheet CSV URL)
// ══════════════════════════════════════════════════════════════════════
$csvContent = null;
$fetchError = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'preview') {
    if (!empty($_FILES['csv_file']['tmp_name']) && is_uploaded_file($_FILES['csv_file']['tmp_name'])) {
        $csvContent = file_get_contents($_FILES['csv_file']['tmp_name']);
    } elseif (!empty($_POST['sheet_url'])) {
        $url = sanitize($_POST['sheet_url']);
        // Convert a normal Google Sheet URL to its CSV export endpoint when possible.
        if (preg_match('#/spreadsheets/d/([a-zA-Z0-9_-]+)#', $url, $m)) {
            $gid = 0;
            if (preg_match('/[?&#]gid=(\d+)/', $url, $gm)) $gid = (int)$gm[1];
            $url = "https://docs.google.com/spreadsheets/d/{$m[1]}/export?format=csv&gid={$gid}";
        }
        $ctx = stream_context_create(['http' => ['timeout' => 15]]);
        $csvContent = @file_get_contents($url, false, $ctx);
        if ($csvContent === false) {
            $fetchError = 'Could not fetch that Google Sheet URL. Make sure it is published/shared as "Anyone with the link — Viewer", then try again.';
        }
    } else {
        $fetchError = 'Upload a CSV file or paste a published Google Sheet URL.';
    }
}

// ══════════════════════════════════════════════════════════════════════
// STEP 2 — PREVIEW (parse + validate, no DB writes)
// ══════════════════════════════════════════════════════════════════════
$previewRows  = [];
$headerDebug  = null;
if ($csvContent !== null && $fetchError === null) {
    $parsed = irParseCsv($csvContent);
    if (empty($parsed['rows'])) {
        $fetchError  = 'No data rows found — see the header check below to find out why.';
        $headerDebug = [];
        foreach ($parsed['raw_header'] as $i => $col) {
            $headerDebug[] = [
                'index'    => $i + 1,
                'raw'      => $col,
                'mapped'   => $parsed['header'][$i] ?? null,
            ];
        }
    } else {
        foreach ($parsed['rows'] as $row) {
            $norm = irNormalizeRow($row);
            $previewRows[] = $norm;
        }
        $_SESSION['import_preview'] = $previewRows;
    }
}

// ══════════════════════════════════════════════════════════════════════
// STEP 3 — COMMIT (actual upsert)
// ══════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'commit') {
    $rows = $_SESSION['import_preview'] ?? [];
    $imported = 0;
    $skipped  = 0;

    foreach ($rows as $r) {
        if (!empty($r['errors'])) { $skipped++; continue; }
        $d = $r['data'];

        // Upsert cemetery_records by record_code
        $db->query("
            INSERT INTO cemetery_records
                (record_code, deceased_name, address, payer_name, payer_contact, email,
                 date_of_death, burial_date, block, lot, layer, particulars,
                 total_due, maintenance_due, exhume_due,
                 payment_mode, annual_due_date, is_delinquent, status,
                 delinquent_reason, delinquent_notes, delinquent_flagged_at)
            VALUES
                (:record_code, :deceased_name, :address, :payer_name, :payer_contact, :email,
                 :date_of_death, :burial_date, :block, :lot, :layer, :particulars,
                 :niche_due, :maintenance_due, :exhume_due,
                 :payment_mode, :annual_due_date, :is_delinquent, :status,
                 :delinquent_reason, :delinquent_notes,
                 IF(:is_delinquent2 = 1, NOW(), NULL))
            ON DUPLICATE KEY UPDATE
                deceased_name      = VALUES(deceased_name),
                address            = VALUES(address),
                payer_name         = VALUES(payer_name),
                payer_contact      = VALUES(payer_contact),
                email              = VALUES(email),
                date_of_death      = VALUES(date_of_death),
                burial_date        = VALUES(burial_date),
                block              = VALUES(block),
                lot                = VALUES(lot),
                layer              = VALUES(layer),
                particulars        = VALUES(particulars),
                total_due          = VALUES(total_due),
                maintenance_due    = VALUES(maintenance_due),
                exhume_due         = VALUES(exhume_due),
                payment_mode       = VALUES(payment_mode),
                annual_due_date    = VALUES(annual_due_date),
                is_delinquent      = VALUES(is_delinquent),
                status             = VALUES(status),
                delinquent_reason  = VALUES(delinquent_reason),
                delinquent_notes   = VALUES(delinquent_notes)
        ");
        $db->bind(':record_code',       $d['record_code']);
        $db->bind(':deceased_name',     $d['deceased_name']);
        $db->bind(':address',           $d['address']);
        $db->bind(':payer_name',        $d['payer_name']);
        $db->bind(':payer_contact',     $d['payer_contact']);
        $db->bind(':email',             $d['email']);
        $db->bind(':date_of_death',     $d['date_of_death']);
        $db->bind(':burial_date',       $d['burial_date']);
        $db->bind(':block',             $d['block']);
        $db->bind(':lot',               $d['lot']);
        $db->bind(':layer',             $d['layer']);
        $db->bind(':particulars',       $d['particulars']);
        $db->bind(':niche_due',         $d['niche_due']);
        $db->bind(':maintenance_due',   $d['maintenance_due']);
        $db->bind(':exhume_due',        $d['exhume_due']);
        $db->bind(':payment_mode',      $d['payment_mode']);
        $db->bind(':annual_due_date',   $d['annual_due_date']);
        $db->bind(':is_delinquent',     $d['is_delinquent']);
        $db->bind(':is_delinquent2',    $d['is_delinquent']);
        $db->bind(':status',            $d['status']);
        $db->bind(':delinquent_reason', $d['delinquent_reason']);
        $db->bind(':delinquent_notes',  $d['delinquent_notes']);

        if ($db->execute()) {
            $imported++;

            // Record the ledger's paid amount as a confirmed payment, if any
            if ($d['total_paid'] > 0) {
                $db->query("SELECT id FROM cemetery_records WHERE record_code = :rc");
                $db->bind(':rc', $d['record_code']);
                $recId = $db->single()['id'] ?? null;

                if ($recId) {
                    $db->query("
                        INSERT INTO payments (record_id, payer_name, amount, or_number, particulars, status, created_at)
                        VALUES (:rid, :payer, :amt, :orn, :part, 'confirmed', :dt)
                        ON DUPLICATE KEY UPDATE amount = VALUES(amount)
                    ");
                    $db->bind(':rid',  $recId);
                    $db->bind(':payer', $d['payer_name']);
                    $db->bind(':amt',   $d['total_paid']);
                    $db->bind(':orn',   $d['or_number']);
                    $db->bind(':part',  $d['particulars']);
                    $db->bind(':dt',    $d['date_paid'] ?? date('Y-m-d'));
                    $db->execute();
                }
            }
        } else {
            $skipped++;
        }
    }

    logAudit(getCurrentUserId(), 'import_records', "Imported $imported record(s) from Google Sheet CSV, skipped $skipped.");
    setFlashMessage($skipped > 0 ? 'danger' : 'success',
        "Import complete: $imported record(s) imported/updated" . ($skipped > 0 ? ", $skipped skipped (see errors)." : "."));
    unset($_SESSION['import_preview']);
    header('Location: import_records.php');
    exit;
}
?>
<?php include '../templates/header.php'; ?>

<style>
:root { --ir-navy:#0d1b2a; --ir-border:#e8eaf0; --ir-radius:12px; }
.ir-page { font-family:'Sora',sans-serif; background:#f5f6fa; min-height:100vh; }
.ir-header { background:linear-gradient(135deg,#0d1b2a 0%,#1e3a5f 60%,#0d2d4a 100%); border-radius:16px; padding:1.4rem 2rem; margin-bottom:1.4rem; }
.ir-header h2 { margin:0; font-size:1.3rem; font-weight:800; color:#fff; }
.ir-header p  { margin:.25rem 0 0; color:rgba(255,255,255,.6); font-size:.8rem; }
.ir-card { background:#fff; border:1px solid var(--ir-border); border-radius:var(--ir-radius); padding:1.2rem 1.4rem; margin-bottom:1.2rem; box-shadow:0 2px 12px rgba(13,27,42,.07); }
.ir-card h6 { font-weight:700; margin-bottom:.8rem; }
.ir-table { width:100%; font-size:.78rem; border-collapse:collapse; }
.ir-table th { background:#f8fafc; font-size:.66rem; text-transform:uppercase; letter-spacing:.05em; color:#94a3b8; padding:.5rem .7rem; border-bottom:2px solid #e8eaf0; white-space:nowrap; }
.ir-table td { padding:.5rem .7rem; border-bottom:1px solid #f1f5f9; }
.ir-row-error td { background:#fff1f2; }
.ir-row-columbarium td { background:#faf5ff; }
.ir-badge { font-size:.65rem; font-weight:700; padding:2px 8px; border-radius:20px; }
.ir-badge-ok    { background:#d1fae5; color:#065f46; }
.ir-badge-err   { background:#fee2e2; color:#991b1b; }
.ir-badge-cb    { background:#0a0a0a; color:#fca5a5; }
.ir-badge-review{ background:#f5f3ff; color:#5b21b6; }
</style>

<div class="ir-page">
<div class="container-fluid px-3 py-3">

<?php if ($flash = getFlashMessage()): ?>
<div class="flash-alert flash-<?= $flash['type'] ?>" style="border-radius:11px;padding:11px 16px;margin-bottom:16px;">
    <?= $flash['message'] ?>
</div>
<?php endif; ?>

<div class="ir-header">
    <h2><i class="bi bi-cloud-arrow-down-fill"></i> Import Records</h2>
    <p>Pull records from the Google Sheet (Sheet E, enhanced layout) into Records Management. No penalties are ever applied on import.</p>
</div>

<div class="ir-card">
    <h6><i class="bi bi-upload"></i> Step 1 — Source</h6>
    <form method="POST" enctype="multipart/form-data" class="d-flex gap-3 flex-wrap align-items-end">
        <input type="hidden" name="action" value="preview">
        <div style="min-width:260px;">
            <label class="form-label small fw-bold">Upload CSV export</label>
            <input type="file" name="csv_file" accept=".csv" class="form-control form-control-sm">
        </div>
        <div class="text-muted small">— or —</div>
        <div class="flex-grow-1" style="min-width:280px;">
            <label class="form-label small fw-bold">Published Google Sheet URL</label>
            <input type="url" name="sheet_url" class="form-control form-control-sm"
                   placeholder="https://docs.google.com/spreadsheets/d/…">
        </div>
        <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-search"></i> Preview Import</button>
    </form>
    <?php if ($fetchError): ?>
        <div class="alert alert-danger mt-3 mb-0 py-2 small"><?= htmlspecialchars($fetchError) ?></div>
    <?php endif; ?>

    <?php if ($headerDebug !== null): ?>
    <div class="mt-3">
        <div class="small fw-bold mb-1">Header check — first row of your file, column by column:</div>
        <div class="table-responsive">
            <table class="ir-table">
                <thead><tr><th>#</th><th>Text found in your CSV</th><th>Recognized as</th></tr></thead>
                <tbody>
                <?php foreach ($headerDebug as $h): ?>
                    <tr class="<?= $h['mapped'] === null ? 'ir-row-error' : '' ?>">
                        <td><?= $h['index'] ?></td>
                        <td><code><?= htmlspecialchars($h['raw']) ?></code></td>
                        <td>
                            <?php if ($h['mapped'] !== null): ?>
                                <span class="ir-badge ir-badge-ok"><?= htmlspecialchars($h['mapped']) ?></span>
                            <?php else: ?>
                                <span class="ir-badge ir-badge-err">Not recognized — ignored</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="small text-muted mt-2 mb-0">
            If every column shows "Not recognized," the file's header text doesn't match the
            "E - Records" tab exactly (extra spaces, renamed columns, or a different export/tab).
            Re-export straight from that tab, or rename your columns to match the sheet's headers.
        </p>
    </div>
    <?php endif; ?>
</div>

<?php if (!empty($previewRows)):
    $errCount = count(array_filter($previewRows, fn($r) => !empty($r['errors'])));
    $cbCount  = count(array_filter($previewRows, fn($r) => empty($r['errors']) && $r['data']['is_delinquent'] === 1));
    $okCount  = count($previewRows) - $errCount;
?>
<div class="ir-card">
    <h6><i class="bi bi-eye"></i> Step 2 — Preview
        <span class="ir-badge ir-badge-ok"><?= $okCount ?> ready</span>
        <?php if ($errCount): ?><span class="ir-badge ir-badge-err"><?= $errCount ?> with errors</span><?php endif; ?>
        <?php if ($cbCount): ?><span class="ir-badge ir-badge-cb"><?= $cbCount ?> → Columbarium Transfer</span><?php endif; ?>
    </h6>
    <div class="table-responsive">
        <table class="ir-table">
            <thead><tr>
                <th>Control #</th><th>Deceased</th><th>Payer</th><th>Mode</th>
                <th>Burial Date</th><th>Total Paid</th><th>Due</th><th>Status</th><th>Notes</th>
            </tr></thead>
            <tbody>
            <?php foreach ($previewRows as $r):
                $d = $r['data'];
                $rowClass = !empty($r['errors']) ? 'ir-row-error' : ($d['is_delinquent'] ? 'ir-row-columbarium' : '');
            ?>
                <tr class="<?= $rowClass ?>">
                    <td><code><?= htmlspecialchars($d['record_code']) ?></code></td>
                    <td><?= htmlspecialchars($d['deceased_name']) ?></td>
                    <td><?= htmlspecialchars($d['payer_name']) ?></td>
                    <td><?= $d['payment_mode'] === 'annual_3yr' ? '🔗 Annual 3-Yr' : '🆕 Niche 5-Yr' ?></td>
                    <td><?= htmlspecialchars($d['burial_date'] ?? '—') ?></td>
                    <td>₱<?= number_format($d['total_paid'], 2) ?></td>
                    <td>₱<?= number_format($d['niche_due'] + $d['maintenance_due'] + $d['exhume_due'], 2) ?></td>
                    <td>
                        <?php if (!empty($r['errors'])): ?>
                            <span class="ir-badge ir-badge-err">Error</span>
                        <?php elseif ($d['is_delinquent']): ?>
                            <span class="ir-badge ir-badge-cb">⚫ Columbarium</span>
                        <?php else: ?>
                            <span class="ir-badge ir-badge-ok">OK</span>
                        <?php endif; ?>
                    </td>
                    <td class="small text-danger"><?= htmlspecialchars(implode('; ', $r['errors'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <form method="POST" class="mt-3">
        <input type="hidden" name="action" value="commit">
        <button type="submit" class="btn btn-success btn-sm" <?= $okCount === 0 ? 'disabled' : '' ?>
                onclick="return confirm('Import <?= $okCount ?> record(s) into Records Management? Rows with errors will be skipped.');">
            <i class="bi bi-check-circle-fill"></i> Confirm Import (<?= $okCount ?> record<?= $okCount!==1?'s':'' ?>)
        </button>
    </form>
</div>
<?php endif; ?>

</div>
</div>

<?php include '../templates/footer.php'; ?>