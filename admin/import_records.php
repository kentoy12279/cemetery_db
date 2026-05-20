<?php
/**
 * Import Records — Direct Excel Upload
 * Cemetery Records & Payment Management System
 *
 * Excel columns mapped:
 *   Control # | Name of Deceased | Address | Payor | Date of death/Year died
 *   Particulars | Amount (= total_paid / pay_amount) | OR # | Date Paid | Delinquent
 *
 * "Amount" in Excel → stored as payments.amount (amount paid for that payment row).
 * Supports multi-sheet workbooks (sheet per letter A–Z).
 * Upserts cemetery_records; inserts payments (skips duplicate OR numbers).
 * ALL string DB columns have '' fallbacks; ALL date NOT NULL cols have '1900-01-01' fallback.
 *
 * Requires: composer require phpoffice/phpspreadsheet
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Import Excel Records';
global $db;

// ── PhpSpreadsheet autoload ──────────────────────────────────────────────────
$spreadsheetAvailable = false;
foreach ([
    __DIR__ . '/../vendor/autoload.php',
    __DIR__ . '/../../vendor/autoload.php',
    dirname(__DIR__, 2) . '/vendor/autoload.php',
] as $path) {
    if (file_exists($path)) {
        require_once $path;
        $spreadsheetAvailable = class_exists('\PhpOffice\PhpSpreadsheet\IOFactory');
        break;
    }
}

// ══════════════════════════════════════════════════════════════════════════════
//  HELPERS
// ══════════════════════════════════════════════════════════════════════════════

/** Always returns a string — never null. Blank/nan → ''. */
function xstr($v): string
{
    if ($v === null) return '';
    $s = trim((string)$v);
    return (strtolower($s) === 'nan') ? '' : $s;
}

/** Returns null when blank — use only for truly nullable DB columns. */
function xnull($v): ?string
{
    $s = xstr($v);
    return $s === '' ? null : $s;
}

/**
 * Parse cell → YYYY-MM-DD.
 * $notNull=true  → returns '1900-01-01' when blank (for NOT NULL date cols).
 * $notNull=false → returns null when blank.
 */
function xdate($raw, bool $notNull = false): ?string
{
    $fallback = $notNull ? '1900-01-01' : null;

    if ($raw === null || $raw === '') return $fallback;

    // Excel serial date (not a plain year number)
    if (is_numeric($raw) && (int)$raw > 40000 && (int)$raw < 2958466) {
        return date('Y-m-d', ((int)$raw - 25569) * 86400);
    }

    $s = trim((string)$raw);
    if ($s === '' || strtolower($s) === 'nan') return $fallback;

    if (preg_match('/^\d{4}$/', $s))                                return $s . '-01-01';
    if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $s, $m))    return sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]);
    if (preg_match('#^(\d{1,2})-(\d{1,2})-(\d{4})$#', $s, $m))    return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    if (preg_match('/^\d{4}-\d{2}-\d{2}/', $s))                    return substr($s, 0, 10);

    $ts = strtotime($s);
    return ($ts !== false) ? date('Y-m-d', $ts) : $fallback;
}

/** Always returns float — 0.0 when blank. */
function xfloat($v): float
{
    if ($v === null || $v === '') return 0.0;
    $s = preg_replace('/[^\d.\-]/', '', (string)$v);
    return is_numeric($s) ? (float)$s : 0.0;
}

/** Excel Particulars text → system enum. Always returns a non-empty string. */
function mapParticulars($raw): string
{
    $s = strtolower(xstr($raw));
    if (str_contains($s, 'new'))   return 'New Niche';
    if (str_contains($s, 'exhum')) return 'Exhume';
    return 'Maintenance Fee';
}

/** Extract "(YYYY)" or "(YYYY-YYYY)" from OR# cell → coverage year string. */
function extractCoverageYear(string $orRaw): string
{
    if (preg_match('/\((\d{4}(?:-\d{4})?)\)/', $orRaw, $m)) return $m[1];
    return '';
}

/** Strip "(YYYY-YYYY)" suffix → bare OR number. Returns null if nothing left. */
function cleanOrNumber(string $orRaw): ?string
{
    $clean = trim(preg_replace('/\(\d{4}(?:-\d{4})?\)/', '', $orRaw));
    return $clean === '' ? null : $clean;
}

/** Build record_code: CEM-{LETTER}-{0001} */
function buildRecordCode(string $letter, $ctrl): string
{
    $n = str_pad(preg_replace('/\D/', '', (string)$ctrl) ?: '0', 4, '0', STR_PAD_LEFT);
    return 'CEM-' . strtoupper($letter) . '-' . $n;
}

/** Detect which 0-based column index holds each field. -1 = not found. */
function detectHeaderMap(array $headers): array
{
    $map = array_fill_keys(
        ['control','deceased','address','payor','year_died','particulars','amount','or_number','date_paid','delinquent'],
        -1
    );
    foreach ($headers as $i => $raw) {
        $h = strtolower(trim((string)$raw));
        if ($h === '') continue;
        if      (str_contains($h, 'control'))                                         $map['control']     = $i;
        elseif  (str_contains($h, 'deceased') || str_contains($h, 'name of'))        $map['deceased']    = $i;
        elseif  (str_contains($h, 'address'))                                         $map['address']     = $i;
        elseif  (str_contains($h, 'payor') || str_contains($h, 'payer'))             $map['payor']       = $i;
        elseif  (str_contains($h, 'year') || str_contains($h, 'date of death')
               || str_contains($h, 'year died'))                                      $map['year_died']   = $i;
        elseif  (str_contains($h, 'particular'))                                      $map['particulars'] = $i;
        elseif  (str_contains($h, 'amount'))                                          $map['amount']      = $i;
        elseif  (str_contains($h, 'or') && (str_contains($h, '#')
               || str_contains($h, 'num') || str_contains($h, 'receipt')))           $map['or_number']   = $i;
        elseif  (str_contains($h, 'date paid') || str_contains($h, 'datepaid'))      $map['date_paid']   = $i;
        elseif  (str_contains($h, 'delinq'))                                          $map['delinquent']  = $i;
    }
    return $map;
}

function cv(array $row, int $idx) { return ($idx >= 0 && isset($row[$idx])) ? $row[$idx] : null; }

// ══════════════════════════════════════════════════════════════════════════════
//  IMPORT PROCESSING
// ══════════════════════════════════════════════════════════════════════════════
$importResult = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['excel_file'])) {

    if (!$spreadsheetAvailable) {
        $importResult = ['error' => 'PhpSpreadsheet not installed. Run: <code>composer require phpoffice/phpspreadsheet</code>'];
        goto RENDER_PAGE;
    }

    $file = $_FILES['excel_file'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $importResult = ['error' => 'Upload error code ' . $file['error']];
        goto RENDER_PAGE;
    }

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['xlsx','xls','csv'])) {
        $importResult = ['error' => 'Only .xlsx, .xls, or .csv files accepted.'];
        goto RENDER_PAGE;
    }

    $chosenSheets    = $_POST['chosen_sheets'] ?? [];
    $importAllSheets = empty($chosenSheets);

    $stats = [
        'records_inserted'  => 0,
        'records_updated'   => 0,
        'payments_inserted' => 0,
        'payments_skipped'  => 0,
        'rows_skipped'      => 0,
        'sheets_processed'  => 0,
        'errors'            => [],
    ];

    try {
        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($file['tmp_name']);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($file['tmp_name']);

        $seenCodes = []; // record_code → id

        foreach ($spreadsheet->getSheetNames() as $sheetName) {

            if (!$importAllSheets && !in_array($sheetName, $chosenSheets)) continue;

            $ws   = $spreadsheet->getSheetByName($sheetName);
            $rows = $ws->toArray(null, true, true, false);
            if (count($rows) < 2) continue;

            // Find header row
            $hRow = -1; $hMap = [];
            for ($r = 0; $r < min(10, count($rows)); $r++) {
                $candidate = detectHeaderMap($rows[$r]);
                if ($candidate['deceased'] >= 0 || $candidate['control'] >= 0) {
                    $hRow = $r; $hMap = $candidate; break;
                }
            }
            if ($hRow < 0) {
                $stats['errors'][] = "Sheet \"{$sheetName}\": header not found — skipped.";
                continue;
            }

            $letter = strtoupper(preg_replace('/[^A-Za-z]/', '', $sheetName)[0] ?? 'X');
            $stats['sheets_processed']++;

            for ($r = $hRow + 1; $r < count($rows); $r++) {
                $row = $rows[$r];

                // ── Read cells ───────────────────────────────────────────────
                $deceasedName = xstr(cv($row, $hMap['deceased']));
                if ($deceasedName === '') { $stats['rows_skipped']++; continue; }

                $address      = xstr(cv($row, $hMap['address']));
                $payorName    = xstr(cv($row, $hMap['payor']));
                $rawYear      = cv($row, $hMap['year_died']);
                $rawPart      = cv($row, $hMap['particulars']);
                $rawAmount    = cv($row, $hMap['amount']);
                $rawOr        = xstr(cv($row, $hMap['or_number']));
                $rawDatePaid  = cv($row, $hMap['date_paid']);

                // ── Typed / safe values ──────────────────────────────────────

                // NOT NULL string columns → use fallback if blank
                $address    = ($address   !== '') ? $address   : 'N/A';
                $payorName  = ($payorName !== '') ? $payorName : 'Unknown';

                // Date of death — NOT NULL in DB
                $dateOfDeath = xdate($rawYear, true);   // '1900-01-01' if blank

                // Particulars — NOT NULL
                $particulars = mapParticulars($rawPart);

                // Amount from Excel = total amount PAID in this payment
                $amountPaid  = xfloat($rawAmount);      // float, 0.0 if blank

                // OR number & coverage year
                $orNumber    = ($rawOr !== '') ? cleanOrNumber($rawOr) : null;
                $coverageYear = extractCoverageYear($rawOr);

                // Date paid — nullable
              $datePaid = xdate($rawDatePaid, false);

if (empty($datePaid)) {
    $datePaid = date('Y-m-d'); // fallback if CSV has empty date
}

                $recordCode  = buildRecordCode($letter, cv($row, $hMap['control']));

                // ── UPSERT cemetery_records ──────────────────────────────────
                if (!isset($seenCodes[$recordCode])) {

                    $db->query("SELECT id FROM cemetery_records WHERE record_code = :rc LIMIT 1");
                    $db->bind(':rc', $recordCode);
                    $existing = $db->single();

                    if ($existing) {
                        // UPDATE — preserve block/lot/layer/email; only fill blanks
                        $db->query("
                            UPDATE cemetery_records SET
                                deceased_name     = :deceased_name,
                                address           = CASE WHEN :addr <> 'N/A'     THEN :addr2     ELSE address      END,
                                payer_name        = CASE WHEN :payer <> 'Unknown' THEN :payer2    ELSE payer_name   END,
                                date_of_death     = CASE WHEN :dod <> '1900-01-01' THEN :dod2    ELSE date_of_death END,
                                particulars       = COALESCE(particulars, :particulars),
                                last_payment_date = CASE
                                    WHEN :lpd IS NOT NULL
                                     AND (last_payment_date IS NULL OR :lpd2 > last_payment_date)
                                    THEN :lpd3 ELSE last_payment_date END
                            WHERE record_code = :rc
                        ");
                        $db->bind(':deceased_name', $deceasedName);
                        $db->bind(':addr',          $address);
                        $db->bind(':addr2',         $address);
                        $db->bind(':payer',         $payorName);
                        $db->bind(':payer2',        $payorName);
                        $db->bind(':dod',           $dateOfDeath);
                        $db->bind(':dod2',          $dateOfDeath);
                        $db->bind(':particulars',   $particulars);
                        $db->bind(':lpd',           $datePaid);
                        $db->bind(':lpd2',          $datePaid);
                        $db->bind(':lpd3',          $datePaid);
                        $db->bind(':rc',            $recordCode);
                        $db->execute();

                        $seenCodes[$recordCode] = (int)$existing['id'];
                        $stats['records_updated']++;

                    } else {
                        // INSERT new record
                        $db->query("
                            INSERT INTO cemetery_records
                                (record_code, deceased_name, address, date_of_death,
                                 payer_name, particulars, status,
                                 last_payment_date, created_at)
                            VALUES
                                (:record_code, :deceased_name, :address, :date_of_death,
                                 :payer_name, :particulars, 'Active',
                                 :last_payment_date, NOW())
                        ");
                        $db->bind(':record_code',       $recordCode);
                        $db->bind(':deceased_name',     $deceasedName);
                        $db->bind(':address',           $address);
                        $db->bind(':date_of_death',     $dateOfDeath);
                        $db->bind(':payer_name',        $payorName);
                        $db->bind(':particulars',       $particulars);
                        $db->bind(':last_payment_date', $datePaid);
                        $db->execute();

                        $db->query("SELECT id FROM cemetery_records WHERE record_code = :rc LIMIT 1");
                        $db->bind(':rc', $recordCode);
                        $newRow = $db->single();

                        $seenCodes[$recordCode] = (int)($newRow['id'] ?? 0);
                        $stats['records_inserted']++;
                    }
                }

                $recordId = $seenCodes[$recordCode];

                // ── INSERT payment row ───────────────────────────────────────
                // Amount column = amount paid for this payment (total_paid)
                if ($orNumber !== null && $recordId > 0) {

                    $db->query("SELECT id FROM payments WHERE or_number = :orn AND record_id = :rid LIMIT 1");
                    $db->bind(':orn', $orNumber);
                    $db->bind(':rid', $recordId);
                    $existingPay = $db->single();

                    if ($existingPay) {
                        $stats['payments_skipped']++;
                    } else {
                        $db->query("
                            INSERT INTO payments
                                (record_id, or_number, payer_name,
                                 amount, balance_before, balance_after,
                                 status, particulars, coverage_year,
                                 date_paid, penalty_amount, created_at)
                            VALUES
                                (:record_id, :or_number, :payer_name,
                                 :amount, :balance_before, 0,
                                 'confirmed', :particulars, :coverage_year,
                                 :date_paid, 0, NOW())
                        ");
                        $db->bind(':record_id',      $recordId);
                        $db->bind(':or_number',      $orNumber);
                        $db->bind(':payer_name',     $payorName);
                        $db->bind(':amount',         $amountPaid);        // ← Excel Amount = amount paid
                        $db->bind(':balance_before', $amountPaid);        // balance before = same as paid
                        $db->bind(':particulars',    $particulars);
                        $db->bind(':coverage_year',  $coverageYear);
                        $db->bind(':date_paid',      $datePaid);
                        $db->execute();

                        $stats['payments_inserted']++;
                    }

                } elseif ($orNumber === null && $amountPaid > 0) {
                    // Has amount but no OR number — log as warning, still skip insert
                    $stats['errors'][] = "Row " . ($r + 1) . " ({$deceasedName}): amount ₱{$amountPaid} has no OR# — payment not inserted.";
                }

            } // end row loop
        } // end sheet loop

        $importResult = ['stats' => $stats];

        if (function_exists('logAudit')) {
            $total = $stats['records_inserted'] + $stats['records_updated'];
            logAudit(getCurrentUserId(), 'import_excel',
                "Excel import — {$total} records ({$stats['records_inserted']} new, " .
                "{$stats['records_updated']} updated), {$stats['payments_inserted']} payments, " .
                "{$stats['sheets_processed']} sheet(s)");
        }

    } catch (\Exception $e) {
        $importResult = ['error' => 'Could not read file: ' . htmlspecialchars($e->getMessage())];
    }
}

RENDER_PAGE:
include __DIR__ . '/../templates/header.php';
?>

<style>
.xli-hero{
    background:linear-gradient(135deg,#064e3b 0%,#065f46 50%,#047857 100%);
    border-radius:16px;padding:1.4rem 2rem;margin-bottom:1.5rem;
    color:#fff;display:flex;align-items:center;justify-content:space-between;
    flex-wrap:wrap;gap:1rem;box-shadow:0 6px 24px rgba(4,120,87,.3);
}
.xli-hero h2{color:#fff;margin:0;font-size:1.4rem;font-weight:800;}
.xli-hero p {color:rgba(255,255,255,.75);margin:.2rem 0 0;font-size:.83rem;}

.xli-card{
    background:#fff;border-radius:14px;border:1px solid #e2e8f0;
    box-shadow:0 2px 12px rgba(0,0,0,.06);padding:1.5rem;margin-bottom:1.25rem;
}
.xli-card-title{
    font-size:.9rem;font-weight:800;color:#065f46;margin-bottom:1.1rem;
    padding-bottom:.65rem;border-bottom:2px solid #059669;
    display:flex;align-items:center;gap:.5rem;
}

.drop-zone{
    border:2.5px dashed #6ee7b7;border-radius:12px;padding:2.5rem 1.5rem;
    text-align:center;background:#f0fdf4;cursor:pointer;transition:all .2s;
}
.drop-zone:hover,.drop-zone.dragover{border-color:#059669;background:#d1fae5;}
.drop-zone input[type=file]{display:none;}
.dz-icon{font-size:2.6rem;margin-bottom:.5rem;display:block;}
.dz-label{font-size:.9rem;font-weight:700;color:#065f46;margin-bottom:.2rem;}
.dz-sub{font-size:.76rem;color:#6b7280;}
#fileNameDisplay{font-size:.82rem;color:#1e293b;margin-top:.65rem;font-weight:600;}

#sheetSelectWrap{display:none;margin-top:1rem;}
.sheet-chips{display:flex;flex-wrap:wrap;gap:.4rem;margin-bottom:.9rem;}
.sheet-chip{
    display:inline-flex;align-items:center;gap:.35rem;cursor:pointer;
    border:1.5px solid #d1fae5;border-radius:8px;padding:.3rem .75rem;
    font-size:.8rem;font-weight:600;color:#065f46;background:#f0fdf4;
    transition:all .15s;user-select:none;
}
.sheet-chip input{accent-color:#059669;}
.sheet-chip:hover{border-color:#059669;background:#d1fae5;}

.btn-xli{
    background:linear-gradient(135deg,#059669,#047857);color:#fff;border:none;
    border-radius:10px;padding:.75rem 1.5rem;font-size:.93rem;font-weight:700;
    cursor:pointer;transition:all .2s;box-shadow:0 4px 14px rgba(5,150,105,.3);
    display:inline-flex;align-items:center;gap:.5rem;width:100%;justify-content:center;
}
.btn-xli:hover{transform:translateY(-1px);box-shadow:0 6px 20px rgba(5,150,105,.4);}
.btn-xli:disabled{opacity:.5;cursor:not-allowed;transform:none;}

.stat-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:.6rem;margin-bottom:1rem;}
.stat-box{border-radius:10px;padding:.85rem 1rem;display:flex;align-items:center;gap:.7rem;}
.stat-box.green {background:#f0fdf4;border:1px solid #86efac;}
.stat-box.blue  {background:#eff6ff;border:1px solid #93c5fd;}
.stat-box.yellow{background:#fefce8;border:1px solid #fde047;}
.stat-box.slate {background:#f8fafc;border:1px solid #cbd5e1;}
.sb-icon{font-size:1.25rem;}
.sb-val {font-size:1.35rem;font-weight:900;line-height:1;}
.sb-lbl {font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em;margin-top:2px;}
.green .sb-val,.green .sb-lbl{color:#166534;}
.blue  .sb-val,.blue  .sb-lbl{color:#1e40af;}
.yellow.sb-val,.yellow.sb-lbl{color:#854d0e;}
.slate .sb-val,.slate .sb-lbl{color:#334155;}

.err-list{
    max-height:160px;overflow-y:auto;background:#fef2f2;border:1px solid #fca5a5;
    border-radius:8px;padding:.75rem 1rem;font-size:.74rem;color:#7f1d1d;
    font-family:monospace;line-height:1.9;
}

.col-map{width:100%;border-collapse:collapse;font-size:.78rem;}
.col-map th{background:#f0fdf4;color:#065f46;font-weight:700;padding:.45rem .75rem;border:1px solid #d1fae5;}
.col-map td{padding:.4rem .75rem;border:1px solid #e2e8f0;vertical-align:top;}
.col-map tr:nth-child(even) td{background:#f8fffe;}
.bx{display:inline-block;border-radius:4px;padding:1px 7px;font-size:.7rem;font-weight:700;}
.bx-e{background:#dbeafe;color:#1e40af;}
.bx-s{background:#d1fae5;color:#065f46;}
.bx-p{background:#fef9c3;color:#713f12;}

.install-warn{background:#fef3c7;border:1.5px solid #f59e0b;border-radius:12px;padding:1.1rem 1.25rem;margin-bottom:1.25rem;}
.install-warn code{display:block;background:#1e293b;color:#fbbf24;border-radius:8px;padding:.6rem 1rem;font-size:.85rem;margin:.6rem 0 0;}
</style>

<div class="container-fluid px-4 py-3">

<div class="xli-hero mt-2">
    <div>
        <h2><i class="bi bi-file-earmark-excel me-2"></i>Import Excel Cemetery Records</h2>
        <p>Upload your LGU Excel workbook — all sheets processed automatically · Amount column = amount paid per payment</p>
    </div>
    <a href="records.php" class="btn btn-light btn-sm fw-bold">
        <i class="bi bi-arrow-left me-1"></i>Back to Records
    </a>
</div>

<div class="row g-3">

<!-- LEFT: Upload + Results -->
<div class="col-lg-8">

    <?php if (!$spreadsheetAvailable): ?>
    <div class="install-warn">
        <strong><i class="bi bi-exclamation-triangle-fill text-warning me-1"></i>PhpSpreadsheet not installed</strong><br>
        <small>Run this in your project root then refresh:</small>
        <code>composer require phpoffice/phpspreadsheet</code>
    </div>
    <?php endif; ?>

    <?php if ($importResult && isset($importResult['error'])): ?>
    <div class="alert alert-danger d-flex align-items-start gap-2 mb-3" style="border-radius:10px;">
        <i class="bi bi-x-octagon-fill fs-5 mt-1 flex-shrink-0"></i>
        <div><?= $importResult['error'] ?></div>
    </div>
    <?php endif; ?>

    <?php if ($importResult && isset($importResult['stats'])): ?>
    <?php $s = $importResult['stats']; $hasErr = !empty($s['errors']); ?>
    <div class="xli-card" style="border-color:<?= $hasErr ? '#fca5a5' : '#86efac' ?>;background:<?= $hasErr ? '#fff' : '#f0fdf4' ?>;">
        <div class="xli-card-title" style="border-color:<?= $hasErr ? '#f87171' : '#22c55e' ?>;">
            <i class="bi bi-<?= $hasErr ? 'exclamation-triangle-fill text-warning' : 'check-circle-fill text-success' ?>"></i>
            Import <?= $hasErr ? 'Completed with Warnings' : 'Successful' ?>
        </div>
        <div class="stat-grid">
            <div class="stat-box green"><span class="sb-icon">📄</span><div><div class="sb-val"><?= $s['records_inserted'] ?></div><div class="sb-lbl">Records Added</div></div></div>
            <div class="stat-box blue"> <span class="sb-icon">🔄</span><div><div class="sb-val"><?= $s['records_updated'] ?></div><div class="sb-lbl">Records Updated</div></div></div>
            <div class="stat-box green"><span class="sb-icon">💰</span><div><div class="sb-val"><?= $s['payments_inserted'] ?></div><div class="sb-lbl">Payments Added</div></div></div>
            <div class="stat-box yellow"><span class="sb-icon">⏭️</span><div><div class="sb-val"><?= $s['payments_skipped'] + $s['rows_skipped'] ?></div><div class="sb-lbl">Rows Skipped</div></div></div>
            <div class="stat-box slate"><span class="sb-icon">📋</span><div><div class="sb-val"><?= $s['sheets_processed'] ?></div><div class="sb-lbl">Sheets Done</div></div></div>
        </div>
        <?php if ($hasErr): ?>
        <p style="font-size:.78rem;font-weight:700;color:#7f1d1d;margin-bottom:.4rem;"><i class="bi bi-exclamation-triangle-fill me-1"></i><?= count($s['errors']) ?> warning(s):</p>
        <div class="err-list"><?php foreach ($s['errors'] as $e): ?><div>• <?= htmlspecialchars($e) ?></div><?php endforeach; ?></div>
        <?php else: ?>
        <div class="alert alert-success py-2 mb-0 mt-1" style="border-radius:8px;font-size:.79rem;">
            <i class="bi bi-check-circle-fill me-1"></i>All rows processed successfully. Import logged in Audit.
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- Upload form -->
    <div class="xli-card">
        <div class="xli-card-title"><i class="bi bi-file-earmark-excel-fill text-success"></i>Upload Excel Workbook</div>
        <form method="POST" enctype="multipart/form-data" id="importForm">
            <div class="drop-zone mb-3" id="dropZone" onclick="document.getElementById('excelFile').click()">
                <input type="file" name="excel_file" id="excelFile" accept=".xlsx,.xls,.csv">
                <span class="dz-icon">📊</span>
                <div class="dz-label">Click to browse or drag &amp; drop your Excel file here</div>
                <div class="dz-sub">Accepts .xlsx · .xls · .csv — multi-sheet workbooks supported</div>
                <div id="fileNameDisplay"></div>
            </div>

            <div id="sheetSelectWrap">
                <p style="font-size:.82rem;font-weight:700;color:#065f46;margin-bottom:.4rem;">
                    <i class="bi bi-layout-three-columns me-1"></i>Select sheets to import:
                </p>
                <div class="sheet-chips" id="sheetChips"></div>
                <label style="font-size:.75rem;color:#6b7280;cursor:pointer;">
                    <input type="checkbox" id="checkAll" checked style="accent-color:#059669;">
                    &nbsp;Select / deselect all
                </label>
            </div>

            <div class="mt-3">
                <button type="submit" class="btn-xli" id="importBtn" disabled>
                    <i class="bi bi-box-arrow-in-down"></i> Import Records
                </button>
            </div>
            <p style="font-size:.7rem;color:#94a3b8;text-align:center;margin:.55rem 0 0;">
                <i class="bi bi-shield-lock me-1"></i>Safe to re-run · Duplicate OR numbers skipped · Import logged in Audit
            </p>
        </form>
    </div>

</div><!-- /col-lg-8 -->

<!-- RIGHT: Guide -->
<div class="col-lg-4">

    <div class="xli-card" style="background:#fffbeb;border-color:#fde047;">
        <div class="xli-card-title" style="border-color:#f59e0b;color:#78350f;font-size:.85rem;">
            <i class="bi bi-lightbulb-fill text-warning"></i> Before You Import
        </div>
        <ul style="font-size:.79rem;color:#374151;padding-left:1.1rem;margin:0;line-height:2.1;">
            <li>Use the <strong>original LGU Excel workbook</strong> — no reformatting needed.</li>
            <li>Each sheet (A, B … Z) is processed automatically.</li>
            <li>You can <strong>choose which sheets</strong> to import after selecting the file.</li>
            <li><strong>Safe to re-run</strong> — existing records updated, duplicate OR# skipped.</li>
            <li><code>block</code>, <code>lot</code>, <code>email</code> stay blank — fill via Edit Record after import.</li>
        </ul>
    </div>

    <div class="xli-card">
        <div class="xli-card-title"><i class="bi bi-arrow-left-right text-success"></i>Column Mapping</div>
        <table class="col-map">
            <thead><tr><th>Excel Column</th><th>Stored In</th></tr></thead>
            <tbody>
                <tr><td><span class="bx bx-e">Control #</span></td>           <td><span class="bx bx-s">record_code</span></td></tr>
                <tr><td><span class="bx bx-e">Name of Deceased</span></td>    <td><span class="bx bx-s">deceased_name</span></td></tr>
                <tr><td><span class="bx bx-e">Address</span></td>             <td><span class="bx bx-s">address</span></td></tr>
                <tr><td><span class="bx bx-e">Payor</span></td>               <td><span class="bx bx-s">payer_name</span></td></tr>
                <tr><td><span class="bx bx-e">Date of death / Year died</span></td><td><span class="bx bx-s">date_of_death</span></td></tr>
                <tr><td><span class="bx bx-e">Particulars</span></td>         <td><span class="bx bx-s">particulars</span></td></tr>
                <tr><td><span class="bx bx-e">Amount</span></td>              <td><span class="bx bx-p">payments.amount</span> <small>(amount paid)</small></td></tr>
                <tr><td><span class="bx bx-e">OR #</span></td>                <td><span class="bx bx-p">payments.or_number</span> + coverage year</td></tr>
                <tr><td><span class="bx bx-e">Date Paid</span></td>           <td><span class="bx bx-p">payments.date_paid</span></td></tr>
                <tr><td><span class="bx bx-e">Delinquent</span></td>          <td><em style="font-size:.72rem;color:#6b7280;">reference only — not stored</em></td></tr>
            </tbody>
        </table>
    </div>

    <div class="xli-card" style="background:#f0fdf4;border-color:#86efac;">
        <div class="xli-card-title" style="border-color:#22c55e;font-size:.85rem;">
            <i class="bi bi-tags-fill text-success"></i>Particulars Auto-detection
        </div>
        <div style="font-size:.79rem;color:#065f46;line-height:1.9;">
            <div>Contains <strong>"New"</strong> → <em>New Niche</em></div>
            <div>Contains <strong>"Exhume"</strong> → <em>Exhume</em></div>
            <div>Anything else → <em>Maintenance Fee</em></div>
            <div style="margin-top:.5rem;font-size:.74rem;">
                Coverage year extracted from OR# brackets:<br>
                <code>5862646(2019-2023)</code> → <code>2019-2023</code>
            </div>
        </div>
    </div>

</div><!-- /col-lg-4 -->
</div><!-- /row -->
</div><!-- /container -->

<script>
const excelFile  = document.getElementById('excelFile');
const importBtn  = document.getElementById('importBtn');
const fileDisp   = document.getElementById('fileNameDisplay');
const dropZone   = document.getElementById('dropZone');
const sheetWrap  = document.getElementById('sheetSelectWrap');
const sheetChips = document.getElementById('sheetChips');
const checkAll   = document.getElementById('checkAll');

function esc(s){ return s.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

function handleFile(file) {
    if (!file) return;
    const ext = file.name.split('.').pop().toLowerCase();
    if (!['xlsx','xls','csv'].includes(ext)) { alert('Please select an .xlsx, .xls, or .csv file.'); return; }
    fileDisp.textContent = '📄 ' + file.name;
    importBtn.disabled = false;
    if (ext === 'xlsx' || ext === 'xls') {
        const reader = new FileReader();
        reader.onload = e => {
            try {
                const wb = XLSX.read(e.target.result, {type:'array', bookSheets:true});
                buildChips(wb.SheetNames);
            } catch(e) { sheetWrap.style.display='none'; }
        };
        reader.readAsArrayBuffer(file);
    } else { sheetWrap.style.display='none'; }
}

function buildChips(names) {
    sheetChips.innerHTML = '';
    names.forEach(n => {
        const lbl = document.createElement('label');
        lbl.className = 'sheet-chip';
        lbl.innerHTML = `<input type="checkbox" name="chosen_sheets[]" value="${esc(n)}" checked> ${esc(n)}`;
        sheetChips.appendChild(lbl);
    });
    sheetWrap.style.display = names.length > 1 ? 'block' : 'none';
}

checkAll.addEventListener('change', function(){ sheetChips.querySelectorAll('input').forEach(cb => cb.checked = this.checked); });
excelFile.addEventListener('change', () => handleFile(excelFile.files[0]));
dropZone.addEventListener('dragover', e => { e.preventDefault(); dropZone.classList.add('dragover'); });
dropZone.addEventListener('dragleave', () => dropZone.classList.remove('dragover'));
dropZone.addEventListener('drop', e => {
    e.preventDefault(); dropZone.classList.remove('dragover');
    const f = e.dataTransfer.files[0];
    if (f) { const dt = new DataTransfer(); dt.items.add(f); excelFile.files = dt.files; handleFile(f); }
});
document.getElementById('importForm').addEventListener('submit', () => {
    importBtn.disabled = true;
    importBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Importing…';
});
</script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js"></script>
<?php include __DIR__ . '/../templates/footer.php'; ?>