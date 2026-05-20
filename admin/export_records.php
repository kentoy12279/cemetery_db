<?php
/**
 * Export Records with Payment History
 * Cemetery Records & Payment Management System
 *
 * Three export modes (all CSV, opens in Excel/Google Sheets):
 *   combined  — one row per payment, record columns repeated  ← recommended for import
 *   records   — one row per record, no payment detail
 *   payments  — one row per payment, linked by record_code
 *
 * Import counterpart: import_records.php
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Export Records';
global $db;

// ── FILTERS ─────────────────────────────────────────────────────────────────
$search       = sanitize($_GET['search']     ?? '');
$statusFilter = sanitize($_GET['status']     ?? '');
$graveFilter  = sanitize($_GET['grave_type'] ?? '');
$blockFilter  = sanitize($_GET['block']      ?? '');
$letterFilter = sanitize($_GET['letter']     ?? '');
$exportFormat = sanitize($_GET['format']     ?? 'combined');

if (!empty($letterFilter)) {
    $l = strtoupper(trim($letterFilter));
    $letterFilter = (strlen($l) === 1 && $l >= 'A' && $l <= 'Z') ? $l : '';
}

// ── WHERE ───────────────────────────────────────────────────────────────────
$whereClauses = ['cr.is_locked = 0'];
$params       = [];

if (!empty($search)) {
    $whereClauses[] = "(cr.deceased_name LIKE :s1 OR cr.record_code LIKE :s2 OR cr.payer_name LIKE :s3)";
    $params[':s1'] = "%$search%";
    $params[':s2'] = "%$search%";
    $params[':s3'] = "%$search%";
}
if (!empty($statusFilter)) {
    $whereClauses[] = "cr.status = :status";
    $params[':status'] = $statusFilter;
}
if (!empty($graveFilter)) {
    $whereClauses[] = "cr.grave_type = :grave_type";
    $params[':grave_type'] = $graveFilter;
}
if (!empty($blockFilter)) {
    $whereClauses[] = "cr.block = :block";
    $params[':block'] = $blockFilter;
}
if (!empty($letterFilter)) {
    $whereClauses[] = "cr.deceased_name LIKE :letter";
    $params[':letter'] = $letterFilter . '%';
}

$whereSQL = 'WHERE ' . implode(' AND ', $whereClauses);

// ── COUNT ────────────────────────────────────────────────────────────────────
$db->query("SELECT COUNT(*) AS total FROM cemetery_records cr $whereSQL");
foreach ($params as $k => $v) $db->bind($k, $v);
$totalRecords = (int)($db->single()['total'] ?? 0);

// ── BLOCKS for filter dropdown ───────────────────────────────────────────────
$db->query("SELECT DISTINCT block FROM cemetery_records WHERE block IS NOT NULL AND block != '' ORDER BY block");
$allBlocks = array_column($db->resultSet() ?: [], 'block');

// UTF-8 BOM so Excel auto-detects encoding
function csvBom(): string { return chr(0xEF).chr(0xBB).chr(0xBF); }

// ═══════════════════════════════════════════════════════════════
//  EXPORT — COMBINED CSV  (record cols + payment cols per row)
// ═══════════════════════════════════════════════════════════════
if (isset($_GET['do_export']) && $exportFormat === 'combined') {

    $db->query("SELECT * FROM cemetery_records cr $whereSQL ORDER BY cr.record_code ASC");
    foreach ($params as $k => $v) $db->bind($k, $v);
    $records = $db->resultSet() ?: [];

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="cemetery_export_combined_' . date('Y-m-d') . '.csv"');

    $out = fopen('php://output', 'w');
    fwrite($out, csvBom());

    fputcsv($out, [
        // Record
        'record_code','deceased_name','address','date_of_death','burial_date',
        'grave_type','block','lot','layer',
        'payer_name','payer_contact','email',
        'total_due','maintenance_due','exhume_due',
        'particulars','status','last_payment_date','created_at',
        // Payment (prefixed pay_)
        'pay_or_number','pay_payer_name','pay_payer_contact',
        'pay_amount','pay_balance_before','pay_balance_after',
        'pay_status','pay_particulars','pay_coverage_year',
        'pay_date_paid','pay_due_date','pay_remarks','pay_penalty_amount',
    ]);

    foreach ($records as $rec) {
        $db->query("SELECT * FROM payments WHERE record_id = :rid ORDER BY id ASC");
        $db->bind(':rid', $rec['id']);
        $pays = $db->resultSet() ?: [];

        $recCols = [
            $rec['record_code'],   $rec['deceased_name'],  $rec['address'],
            $rec['date_of_death'], $rec['burial_date'],    $rec['grave_type'],
            $rec['block'],         $rec['lot'],             $rec['layer'],
            $rec['payer_name'],    $rec['payer_contact'],   $rec['email'],
            $rec['total_due'],     $rec['maintenance_due'], $rec['exhume_due'],
            $rec['particulars'],   $rec['status'],          $rec['last_payment_date'],
            $rec['created_at'],
        ];

        if (empty($pays)) {
            fputcsv($out, array_merge($recCols, array_fill(0, 13, '')));
        } else {
            foreach ($pays as $p) {
                fputcsv($out, array_merge($recCols, [
                    $p['or_number'],      $p['payer_name'],    $p['payer_contact'],
                    $p['amount'],         $p['balance_before'], $p['balance_after'],
                    $p['status'],         $p['particulars'],   $p['coverage_year'],
                    $p['date_paid'],      $p['due_date'],      $p['remarks'],
                    $p['penalty_amount'] ?? 0,
                ]));
            }
        }
    }

    fclose($out);
    if (function_exists('logAudit'))
        logAudit(getCurrentUserId(), 'export_records', 'Exported '.count($records).' records — combined CSV');
    exit;
}

// ═══════════════════════════════════════════
//  EXPORT — RECORDS ONLY CSV
// ═══════════════════════════════════════════
if (isset($_GET['do_export']) && $exportFormat === 'records') {

    $db->query("SELECT * FROM cemetery_records cr $whereSQL ORDER BY cr.record_code ASC");
    foreach ($params as $k => $v) $db->bind($k, $v);
    $records = $db->resultSet() ?: [];

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="cemetery_records_' . date('Y-m-d') . '.csv"');

    $out = fopen('php://output', 'w');
    fwrite($out, csvBom());

    fputcsv($out, [
        'record_code','deceased_name','address','date_of_death','burial_date',
        'grave_type','block','lot','layer',
        'payer_name','payer_contact','email',
        'total_due','maintenance_due','exhume_due',
        'particulars','status','last_payment_date','created_at',
    ]);

    foreach ($records as $r) {
        fputcsv($out, [
            $r['record_code'],   $r['deceased_name'],  $r['address'],
            $r['date_of_death'], $r['burial_date'],    $r['grave_type'],
            $r['block'],         $r['lot'],             $r['layer'],
            $r['payer_name'],    $r['payer_contact'],   $r['email'],
            $r['total_due'],     $r['maintenance_due'], $r['exhume_due'],
            $r['particulars'],   $r['status'],          $r['last_payment_date'],
            $r['created_at'],
        ]);
    }

    fclose($out);
    if (function_exists('logAudit'))
        logAudit(getCurrentUserId(), 'export_records', 'Exported '.count($records).' records — records-only CSV');
    exit;
}

// ═══════════════════════════════════════════
//  EXPORT — PAYMENTS ONLY CSV
// ═══════════════════════════════════════════
if (isset($_GET['do_export']) && $exportFormat === 'payments') {

    $db->query("SELECT cr.id AS rid, cr.record_code, cr.deceased_name FROM cemetery_records cr $whereSQL ORDER BY cr.record_code ASC");
    foreach ($params as $k => $v) $db->bind($k, $v);
    $records = $db->resultSet() ?: [];

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="cemetery_payments_' . date('Y-m-d') . '.csv"');

    $out = fopen('php://output', 'w');
    fwrite($out, csvBom());

    fputcsv($out, [
        'record_code','deceased_name',
        'or_number','payer_name','payer_contact',
        'amount','balance_before','balance_after',
        'status','particulars','coverage_year',
        'date_paid','due_date','remarks','penalty_amount',
    ]);

    foreach ($records as $rec) {
        $db->query("SELECT * FROM payments WHERE record_id = :rid ORDER BY id ASC");
        $db->bind(':rid', $rec['rid']);
        $pays = $db->resultSet() ?: [];

        foreach ($pays as $p) {
            fputcsv($out, [
                $rec['record_code'], $rec['deceased_name'],
                $p['or_number'],     $p['payer_name'],    $p['payer_contact'],
                $p['amount'],        $p['balance_before'], $p['balance_after'],
                $p['status'],        $p['particulars'],   $p['coverage_year'],
                $p['date_paid'],     $p['due_date'],      $p['remarks'],
                $p['penalty_amount'] ?? 0,
            ]);
        }
    }

    fclose($out);
    if (function_exists('logAudit'))
        logAudit(getCurrentUserId(), 'export_records', 'Exported payments CSV — '.count($records).' records');
    exit;
}

// ════════════════════════════════════
//  PAGE UI
// ════════════════════════════════════
include __DIR__ . '/../templates/header.php';
?>
<style>
:root{--exp-blue:#2563eb;--exp-green:#059669;}
.exp-hero{
    background:linear-gradient(135deg,#0f172a 0%,#1e3a5f 55%,#1d4ed8 100%);
    border-radius:16px;padding:1.5rem 2rem;margin-bottom:1.5rem;color:#fff;
    display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:1rem;
    box-shadow:0 6px 24px rgba(15,23,42,.25);
}
.exp-hero h2{color:#fff;margin:0;font-size:1.4rem;font-weight:800;}
.exp-hero p {color:rgba(255,255,255,.7);margin:.25rem 0 0;font-size:.84rem;}

.exp-card{
    background:#fff;border-radius:14px;border:1px solid #e2e8f0;
    box-shadow:0 2px 12px rgba(0,0,0,.06);padding:1.5rem;margin-bottom:1.25rem;
}
.exp-card-title{
    font-size:.9rem;font-weight:800;color:#0f172a;margin-bottom:1.25rem;
    padding-bottom:.75rem;border-bottom:2px solid var(--exp-blue);
    display:flex;align-items:center;gap:.5rem;
}
.flbl{font-size:.74rem;font-weight:700;color:#374151;text-transform:uppercase;
       letter-spacing:.05em;margin-bottom:.3rem;display:block;}
.fctl,.fsel{
    font-size:.83rem;border:1.5px solid #e2e8f0;border-radius:8px;
    color:#1e293b!important;background:#f8fafc!important;padding:.4rem .75rem;width:100%;
}
.fctl:focus,.fsel:focus{border-color:var(--exp-blue);box-shadow:0 0 0 3px rgba(37,99,235,.1);outline:none;}

.fmt-card{
    border:2px solid #e2e8f0;border-radius:12px;padding:1.1rem 1.25rem;cursor:pointer;
    transition:all .2s;background:#fff;display:block;width:100%;text-align:left;
}
.fmt-card:hover{border-color:var(--exp-blue);background:#f0f7ff;}
.fmt-card.active{border-color:var(--exp-blue);background:#eff6ff;}
.fmt-icon{font-size:1.8rem;margin-bottom:.5rem;display:block;}
.fmt-title{font-weight:800;font-size:.88rem;color:#0f172a;margin-bottom:.2rem;}
.fmt-desc{font-size:.76rem;color:#64748b;line-height:1.5;}

.preview-stat{
    background:#f0f9ff;border:1px solid #bae6fd;border-radius:10px;
    padding:.9rem 1.25rem;display:flex;align-items:center;gap:.9rem;margin-bottom:1rem;
}
.ps-icon{font-size:1.4rem;}
.ps-val{font-size:1.5rem;font-weight:900;color:#0c4a6e;line-height:1;}
.ps-lbl{font-size:.72rem;font-weight:600;color:#0369a1;text-transform:uppercase;}

.btn-dl{
    background:linear-gradient(135deg,#059669,#047857);color:#fff;border:none;
    border-radius:10px;padding:.75rem 1.5rem;font-size:.93rem;font-weight:700;
    cursor:pointer;transition:all .2s;box-shadow:0 4px 14px rgba(5,150,105,.3);
    display:inline-flex;align-items:center;gap:.5rem;width:100%;justify-content:center;
}
.btn-dl:hover{transform:translateY(-1px);box-shadow:0 6px 20px rgba(5,150,105,.4);}
.btn-dl:disabled{opacity:.5;cursor:not-allowed;transform:none;}

.col-tag{display:inline-block;background:#dbeafe;color:#1e40af;border-radius:5px;
          padding:1px 6px;font-size:.67rem;font-weight:700;margin:1px;}
.col-tag-p{background:#d1fae5;color:#065f46;}
</style>

<div class="container-fluid px-4 py-3">

<div class="exp-hero mt-2">
    <div>
        <h2><i class="bi bi-box-arrow-up me-2"></i>Export Records</h2>
        <p>Download cemetery records with full payment history as CSV — opens directly in Excel or Google Sheets</p>
    </div>
    <a href="records.php" class="btn btn-light btn-sm fw-bold">
        <i class="bi bi-arrow-left me-1"></i>Back to Records
    </a>
</div>

<form method="GET" id="exportForm">
<input type="hidden" name="do_export" value="1">

<div class="row g-3">

    <!-- LEFT: Filters + Format -->
    <div class="col-lg-8">

        <!-- Filters -->
        <div class="exp-card">
            <div class="exp-card-title"><i class="bi bi-funnel-fill text-primary"></i> Filter Records to Export</div>
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="flbl">Search Name / Code / Payer</label>
                    <input type="text" name="search" class="fctl"
                        value="<?= htmlspecialchars($search) ?>" placeholder="e.g. Juan dela Cruz">
                </div>
                <div class="col-md-4">
                    <label class="flbl">Status</label>
                    <select name="status" class="fsel">
                        <option value="">All Statuses</option>
                        <option value="ACTIVE"      <?= $statusFilter==='ACTIVE'?'selected':'' ?>>🟢 Active</option>
                        <option value="DUE"         <?= $statusFilter==='DUE'?'selected':'' ?>>🟡 Due</option>
                        <option value="DELINQUENT"  <?= $statusFilter==='DELINQUENT'?'selected':'' ?>>🔴 Delinquent</option>
                        <option value="FOR_PULLOUT" <?= $statusFilter==='FOR_PULLOUT'?'selected':'' ?>>⚫ For Pull-Out</option>
                        <option value="PAID"        <?= $statusFilter==='PAID'?'selected':'' ?>>💙 Paid</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="flbl">Grave Type</label>
                    <select name="grave_type" class="fsel">
                        <option value="">All Types</option>
                        <option value="Floor" <?= $graveFilter==='Floor'?'selected':'' ?>>Floor</option>
                        <option value="Layer" <?= $graveFilter==='Layer'?'selected':'' ?>>Layer</option>
                        <option value="Niche" <?= $graveFilter==='Niche'?'selected':'' ?>>Niche</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="flbl">Block</label>
                    <select name="block" class="fsel">
                        <option value="">All Blocks</option>
                        <?php foreach ($allBlocks as $blk): ?>
                        <option value="<?= htmlspecialchars($blk) ?>" <?= $blockFilter===$blk?'selected':'' ?>>
                            Block <?= htmlspecialchars($blk) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="flbl">First Letter (Deceased Name)</label>
                    <select name="letter" class="fsel">
                        <option value="">All Letters</option>
                        <?php foreach (range('A','Z') as $ltr): ?>
                        <option value="<?= $ltr ?>" <?= $letterFilter===$ltr?'selected':'' ?>><?= $ltr ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4 d-flex align-items-end">
                    <a href="export_records.php?<?= http_build_query(array_filter([
                        'search'     => $search,
                        'status'     => $statusFilter,
                        'grave_type' => $graveFilter,
                        'block'      => $blockFilter,
                        'letter'     => $letterFilter,
                        'format'     => $exportFormat,
                    ])) ?>"
                       class="btn btn-outline-secondary w-100" style="border-radius:8px;font-size:.83rem;font-weight:600;">
                        <i class="bi bi-arrow-clockwise me-1"></i> Refresh Preview
                    </a>
                </div>
            </div>
        </div>

        <!-- Format chooser -->
        <div class="exp-card">
            <div class="exp-card-title"><i class="bi bi-file-earmark-spreadsheet-fill text-success"></i> Choose Export Format</div>
            <div class="row g-3 mb-3">

                <div class="col-md-4">
                    <label class="fmt-card <?= $exportFormat==='combined'?'active':'' ?>" onclick="setFmt('combined',this)">
                        <input type="radio" name="format" value="combined" id="fmtC" <?= $exportFormat==='combined'?'checked':'' ?> style="display:none;">
                        <span class="fmt-icon">📋</span>
                        <div class="fmt-title">
                            Combined CSV
                            <span class="badge bg-success ms-1" style="font-size:.6rem;">✓ Recommended</span>
                        </div>
                        <div class="fmt-desc">
                            One file, one row per payment.<br>
                            Record info repeated each row.<br>
                            <strong>Best for import.</strong>
                        </div>
                    </label>
                </div>

                <div class="col-md-4">
                    <label class="fmt-card <?= $exportFormat==='records'?'active':'' ?>" onclick="setFmt('records',this)">
                        <input type="radio" name="format" value="records" id="fmtR" <?= $exportFormat==='records'?'checked':'' ?> style="display:none;">
                        <span class="fmt-icon">📄</span>
                        <div class="fmt-title">Records Only CSV</div>
                        <div class="fmt-desc">
                            One row per record.<br>
                            No payment detail.<br>
                            Good for a roster backup.
                        </div>
                    </label>
                </div>

                <div class="col-md-4">
                    <label class="fmt-card <?= $exportFormat==='payments'?'active':'' ?>" onclick="setFmt('payments',this)">
                        <input type="radio" name="format" value="payments" id="fmtP" <?= $exportFormat==='payments'?'checked':'' ?> style="display:none;">
                        <span class="fmt-icon">💰</span>
                        <div class="fmt-title">Payments Only CSV</div>
                        <div class="fmt-desc">
                            One row per payment.<br>
                            Linked via record_code.<br>
                            Finance / audit use.
                        </div>
                    </label>
                </div>
            </div>

            <!-- Column info panels -->
            <div id="infoC" style="display:<?= $exportFormat==='combined'?'block':'none' ?>">
                <p style="font-size:.78rem;color:#374151;font-weight:600;margin-bottom:.5rem;">
                    <i class="bi bi-info-circle-fill text-info me-1"></i>
                    Columns exported (record info + pay_ payment info per row):
                </p>
                <div>
                    <?php
                    $recCols = ['record_code','deceased_name','address','date_of_death','burial_date',
                                'grave_type','block','lot','layer','payer_name','payer_contact','email',
                                'total_due','maintenance_due','exhume_due','particulars','status',
                                'last_payment_date','created_at'];
                    $payCols = ['pay_or_number','pay_payer_name','pay_payer_contact','pay_amount',
                                'pay_balance_before','pay_balance_after','pay_status','pay_particulars',
                                'pay_coverage_year','pay_date_paid','pay_due_date','pay_remarks','pay_penalty_amount'];
                    foreach ($recCols as $c) echo '<span class="col-tag">'.$c.'</span>';
                    foreach ($payCols as $c) echo '<span class="col-tag col-tag-p">'.$c.'</span>';
                    ?>
                </div>
                <div class="alert alert-info py-2 mt-2 mb-0" style="font-size:.76rem;border-radius:8px;">
                    Records with <strong>no payments</strong> get one row with empty pay_ columns — they are still imported correctly.
                </div>
            </div>

            <div id="infoR" style="display:<?= $exportFormat==='records'?'block':'none' ?>">
                <div class="alert alert-warning py-2 mb-0" style="font-size:.79rem;border-radius:8px;">
                    <i class="bi bi-exclamation-triangle me-1"></i>
                    Records-only CSV does <strong>not</strong> carry payment history.
                    If you import this file, only the record itself is restored — payments will not be recreated.
                    Use <strong>Combined CSV</strong> to preserve payment history.
                </div>
            </div>

            <div id="infoP" style="display:<?= $exportFormat==='payments'?'block':'none' ?>">
                <div class="alert alert-info py-2 mb-0" style="font-size:.79rem;border-radius:8px;">
                    <i class="bi bi-info-circle me-1"></i>
                    Payments-only CSV uses <strong>record_code</strong> as the link column.
                    On import, each payment row is matched back to its record using that code.
                    The matching record must already exist in the database.
                </div>
            </div>
        </div>

    </div>

    <!-- RIGHT: Preview + Download -->
    <div class="col-lg-4">

        <div class="exp-card">
            <div class="exp-card-title"><i class="bi bi-bar-chart-fill text-primary"></i> Export Preview</div>

            <div class="preview-stat">
                <span class="ps-icon">📦</span>
                <div>
                    <div class="ps-val"><?= number_format($totalRecords) ?></div>
                    <div class="ps-lbl">Records matched by filters</div>
                </div>
            </div>

            <?php if ($totalRecords > 0): ?>
            <div class="alert alert-success py-2 mb-3" style="border-radius:8px;font-size:.79rem;">
                <i class="bi bi-check-circle-fill me-1"></i>
                Ready. <?= number_format($totalRecords) ?> record(s) and all their payment
                history rows will be included in the Combined CSV.
            </div>
            <?php else: ?>
            <div class="alert alert-warning py-2 mb-3" style="border-radius:8px;font-size:.79rem;">
                <i class="bi bi-exclamation-triangle me-1"></i>
                No records match the current filters. Adjust and refresh.
            </div>
            <?php endif; ?>

            <button type="submit" class="btn-dl mb-2" <?= $totalRecords===0?'disabled':'' ?>>
                <i class="bi bi-download"></i> Download CSV
            </button>

            <p style="font-size:.71rem;color:#94a3b8;text-align:center;margin:0;">
                <i class="bi bi-shield-lock me-1"></i>Export logged in Audit Log &nbsp;·&nbsp;
                Opens in Excel, Google Sheets, LibreOffice
            </p>
        </div>

        <div class="exp-card" style="background:#f0fdf4;border-color:#86efac;">
            <div class="exp-card-title" style="border-color:#22c55e;font-size:.85rem;">
                <i class="bi bi-box-arrow-in-down text-success"></i> Have a file to import?
            </div>
            <p style="font-size:.79rem;color:#374151;margin-bottom:.9rem;">
                Upload a Combined CSV on the <strong>Import Records</strong> page to restore
                records and their full payment history.
            </p>
            <a href="import_records.php" class="btn btn-success w-100"
               style="border-radius:9px;font-weight:700;font-size:.83rem;">
                <i class="bi bi-file-earmark-arrow-up me-1"></i> Go to Import Records
            </a>
        </div>

    </div>
</div>

</form>
</div>

<script>
function setFmt(val, el) {
    ['fmtC','fmtR','fmtP'].forEach(id => document.getElementById(id).checked = false);
    document.getElementById(val === 'combined' ? 'fmtC' : val === 'records' ? 'fmtR' : 'fmtP').checked = true;
    ['infoC','infoR','infoP'].forEach(id => document.getElementById(id).style.display = 'none');
    document.getElementById(val === 'combined' ? 'infoC' : val === 'records' ? 'infoR' : 'infoP').style.display = 'block';
    document.querySelectorAll('.fmt-card').forEach(c => c.classList.remove('active'));
    el.classList.add('active');
}
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>