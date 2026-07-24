<?php
/**
 * Admin - Edit Record
 * Cemetery Records & Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

global $db;

$pageTitle = 'Edit Record';
$recordId  = (int)($_GET['id'] ?? $_POST['record_id'] ?? 0);
$error     = '';
$success   = '';

if (!$recordId) {
    header('Location: records.php?error=no_id');
    exit;
}

// Load record
$db->query("SELECT * FROM cemetery_records WHERE id = :id");
$db->bind(':id', $recordId);
$record = $db->single();

if (!$record) {
    header('Location: records.php?error=not_found');
    exit;
}

$graveTypes    = defined('GRAVE_TYPES') ? GRAVE_TYPES : ['Niche', 'Floor', 'Layer'];
$statusOptions = ['ACTIVE', 'PAID', 'DUE', 'DELINQUENT', 'FOR_PULLOUT'];

// ── PROCESS POST ──────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCsrfToken();

    $fields = [
        'deceased_name'   => sanitize($_POST['deceased_name']   ?? ''),
        'date_of_death'   => sanitize($_POST['date_of_death']   ?? ''),
        'burial_date'     => sanitize($_POST['burial_date']     ?? ''),
        'address'         => sanitize($_POST['address']         ?? ''),
        'grave_type'      => sanitize($_POST['grave_type']      ?? ''),
        'block'           => sanitize($_POST['block']           ?? ''),
        'lot'             => sanitize($_POST['lot']             ?? ''),
        'layer'           => (int)($_POST['layer']              ?? 1),
        'payer_name'      => sanitize($_POST['payer_name']      ?? ''),
        'payer_contact'   => sanitize($_POST['payer_contact']   ?? ''),
        'email'           => sanitize($_POST['email']           ?? ''),
        'total_due'       => floatval($_POST['total_due']       ?? 0),
        'maintenance_due' => floatval($_POST['maintenance_due'] ?? 0),
        'exhume_due'      => floatval($_POST['exhume_due']      ?? 0),
        'status'          => sanitize($_POST['status']          ?? 'ACTIVE'),
        'remarks'         => sanitize($_POST['remarks']         ?? ''),
    ];

    $validationErrors = [];

    if (empty($fields['deceased_name']))
        $validationErrors[] = 'Deceased name is required.';

    if (empty($fields['payer_name']))
        $validationErrors[] = 'Payer / representative name is required.';

    if (!empty($fields['email']) && !filter_var($fields['email'], FILTER_VALIDATE_EMAIL))
        $validationErrors[] = 'Invalid email address.';

    if (!empty($fields['date_of_death']) && !DateTime::createFromFormat('Y-m-d', $fields['date_of_death']))
        $validationErrors[] = 'Invalid date of death format.';

    if (!empty($fields['burial_date']) && !DateTime::createFromFormat('Y-m-d', $fields['burial_date']))
        $validationErrors[] = 'Invalid burial date format.';

    if (!in_array($fields['status'], $statusOptions))
        $validationErrors[] = 'Invalid status selected.';

    if ($fields['layer'] < 1 || $fields['layer'] > 50)
        $validationErrors[] = 'Layer must be between 1 and 50.';

    if (empty($validationErrors)) {
        try {
            $db->query("
                UPDATE cemetery_records SET
                    deceased_name   = :deceased_name,
                    date_of_death   = :date_of_death,
                    burial_date     = :burial_date,
                    address         = :address,
                    grave_type      = :grave_type,
                    block           = :block,
                    lot             = :lot,
                    layer           = :layer,
                    payer_name      = :payer_name,
                    payer_contact   = :payer_contact,
                    email           = :email,
                    total_due       = :total_due,
                    maintenance_due = :maintenance_due,
                    exhume_due      = :exhume_due,
                    status          = :status,
                    remarks         = :remarks,
                    updated_at      = NOW()
                WHERE id = :id
            ");
            $db->bind(':deceased_name',   $fields['deceased_name']);
            $db->bind(':date_of_death',   $fields['date_of_death'] ?: null);
            $db->bind(':burial_date',     $fields['burial_date']   ?: null);
            $db->bind(':address',         $fields['address']       ?: null);
            $db->bind(':grave_type',      $fields['grave_type']);
            $db->bind(':block',           $fields['block']);
            $db->bind(':lot',             $fields['lot']);
            $db->bind(':layer',           $fields['layer']);
            $db->bind(':payer_name',      $fields['payer_name']);
            $db->bind(':payer_contact',   $fields['payer_contact']);
            $db->bind(':email',           $fields['email']         ?: null);
            $db->bind(':total_due',       $fields['total_due']);
            $db->bind(':maintenance_due', $fields['maintenance_due']);
            $db->bind(':exhume_due',      $fields['exhume_due']    ?: null);
            $db->bind(':status',          $fields['status']);
            $db->bind(':remarks',         $fields['remarks']       ?: null);
            $db->bind(':id',              $recordId);
            $db->execute();

            logAudit(getCurrentUserId(), 'edit_record', "Edited record #{$recordId} ({$fields['deceased_name']})");

            header('Location: records.php?success=updated&id=' . $recordId);
            exit;

        } catch (Exception $e) {
            error_log('Edit record error: ' . $e->getMessage());
            $error = 'Database error: ' . $e->getMessage();
        }
    } else {
        $error  = '<strong>Please fix the following errors:</strong><ul>'
                . implode('', array_map(fn($e) => '<li>' . htmlspecialchars($e) . '</li>', $validationErrors))
                . '</ul>';
        $record = array_merge($record, $fields);
    }
}

$pageTitle = 'Edit Record — ' . ($record['record_code'] ?? '#' . $recordId);
?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<style>
/* ═══════════════════════════════════════════════════════════
   EDIT RECORD — matches records.php / add_records.php style
═══════════════════════════════════════════════════════════ */

.er-header {
    background: linear-gradient(135deg, #1e3a5f 0%, #d97706 100%);
    border-radius: 14px;
    padding: 1.25rem 1.75rem;
    margin-bottom: 1.5rem;
    color: #fff;
}
.er-header h2 {
    color: #fff;
    margin: 0;
    font-size: 1.35rem;
    font-weight: 800;
}
.er-header p { margin: 0; color: rgba(255,255,255,.8); font-size: .84rem; }

.form-section {
    background: #fff;
    border-radius: 12px;
    padding: 25px;
    margin-bottom: 25px;
    border: 1px solid #e2e8f0;
    box-shadow: 0 2px 10px rgba(0,0,0,.05);
}
.section-title {
    color: #1e293b;
    margin-bottom: 20px;
    padding-bottom: 12px;
    border-bottom: 3px solid #6366f1;
    font-weight: 700;
    font-size: .95rem;
}

/* Force form text to black */
.form-section h5,
.form-section label,
.form-section p,
.form-section span,
.form-section small,
.form-section div,
.form-section input,
.form-section textarea,
.form-section select { color: #000 !important; }
.form-control,
.form-select,
.form-control:focus,
.form-select:focus { color: #000 !important; background-color: #fff !important; }
.form-select option { color: #000 !important; background: #fff !important; }

/* Location preview */
.location-preview {
    background: #e3f2fd;
    padding: 12px;
    border-radius: 8px;
    font-family: 'Courier New', monospace;
    font-weight: 600;
    color: #1976d2 !important;
    border-left: 5px solid #2196f3;
}

/* Indigo action buttons */
.btn-indigo {
    background: #6366f1;
    color: #fff !important;
    border: none;
    font-weight: 600;
    font-size: .8rem;
    padding: 8px 16px;
    border-radius: 9px;
    transition: background .15s, transform .15s;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    gap: 5px;
}
.btn-indigo:hover { background: #4f46e5; transform: translateY(-1px); }

.btn-outline-light-border {
    background: #fff;
    color: #374151 !important;
    border: 1px solid #e2e8f0;
    font-weight: 600;
    font-size: .8rem;
    padding: 8px 16px;
    border-radius: 9px;
    transition: all .15s;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    gap: 5px;
}
.btn-outline-light-border:hover { background: #f8fafc; color: #1e293b !important; }

.alert-danger  { border-radius: 10px; }
.alert-success { border-radius: 10px; }

.caution-box {
    background: #fffbeb;
    border: 1px solid #fde68a;
    border-radius: 8px;
    padding: 10px 14px;
    font-size: .82rem;
    color: #92400e !important;
    margin-bottom: 16px;
}
</style>

<div class="container-fluid px-4 mt-3">

    <!-- ── Page Banner ─────────────────────────────────────────────────── -->
    <div class="er-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <h2><i class="bi bi-pencil-fill me-2"></i>Edit Record — <?= htmlspecialchars($record['record_code'] ?? '#' . $recordId) ?></h2>
            <p><?= htmlspecialchars($record['deceased_name'] ?? '') ?></p>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <a href="records.php" class="btn-outline-light-border">
                <i class="bi bi-arrow-left"></i> Back to Records
            </a>
        </div>
    </div>

    <!-- ── Alerts ──────────────────────────────────────────────────────── -->
    <?php if ($error): ?>
    <div class="alert alert-danger shadow-sm">
        <i class="bi bi-exclamation-triangle-fill me-2"></i><?= $error ?>
    </div>
    <?php endif; ?>

    <?php if ($success): ?>
    <div class="alert alert-success shadow-sm">
        <i class="bi bi-check-circle-fill me-2"></i>
        <?= htmlspecialchars($success) ?>
        <a href="view_record.php?id=<?= $recordId ?>" class="alert-link ms-2">View Record →</a>
    </div>
    <?php endif; ?>

    <form method="POST" novalidate class="needs-validation" id="editRecordForm">
        <?= csrfTokenField() ?>
        <input type="hidden" name="record_id" value="<?= $recordId ?>">

        <!-- ── SECTION 1: Deceased Information ────────────────────────── -->
        <div class="form-section">
            <h5 class="section-title">👤 Deceased Information</h5>
            <div class="row g-3">
                <div class="col-lg-8">
                    <label class="form-label fw-bold">Full Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="deceased_name" required maxlength="255"
                        value="<?= htmlspecialchars($record['deceased_name'] ?? '') ?>"
                        placeholder="Enter full name of deceased">
                    <div class="invalid-feedback">Deceased full name is required.</div>
                </div>
                <div class="col-lg-4">
                    <label class="form-label fw-bold">Date of Death</label>
                    <input type="date" class="form-control" name="date_of_death"
                        value="<?= htmlspecialchars($record['date_of_death'] ?? '') ?>"
                        max="<?= date('Y-m-d') ?>">
                </div>
                <div class="col-lg-6">
                    <label class="form-label fw-bold">Date of Burial</label>
                    <input type="date" class="form-control" name="burial_date"
                        value="<?= htmlspecialchars($record['burial_date'] ?? '') ?>"
                        max="<?= date('Y-m-d') ?>">
                </div>
                <div class="col-12">
                    <label class="form-label fw-bold">Address</label>
                    <textarea class="form-control" name="address" rows="2" maxlength="500"
                        placeholder="Complete residential address"><?= htmlspecialchars($record['address'] ?? '') ?></textarea>
                </div>
            </div>
        </div>

        <!-- ── SECTION 2: Grave Location ──────────────────────────────── -->
        <div class="form-section">
            <h5 class="section-title">⚰️ Grave Location Details</h5>
            <div class="row g-3">
                <div class="col-md-3">
                    <label class="form-label fw-bold">Grave Type</label>
                    <select class="form-select" name="grave_type" id="graveTypeSelect">
                        <option value="">— Select —</option>
                        <?php foreach ($graveTypes as $gt): ?>
                        <option value="<?= htmlspecialchars($gt) ?>"
                            <?= ($record['grave_type'] ?? '') === $gt ? 'selected' : '' ?>>
                            <?= htmlspecialchars($gt) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold">Block</label>
                    <input type="text" class="form-control" name="block" maxlength="20"
                        value="<?= htmlspecialchars($record['block'] ?? '') ?>" placeholder="e.g. 1">
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold">Lot</label>
                    <input type="text" class="form-control" name="lot" maxlength="20"
                        value="<?= htmlspecialchars($record['lot'] ?? '') ?>" placeholder="e.g. 15">
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold">Layer</label>
                    <input type="number" class="form-control" name="layer" min="1" max="50"
                        value="<?= htmlspecialchars($record['layer'] ?? '1') ?>">
                    <div class="form-text">1–50</div>
                </div>
            </div>

            <!-- Live location preview -->
            <div class="mt-4 p-3 bg-light rounded-3 location-preview border shadow-sm">
                <div class="d-flex justify-content-between align-items-center">
                    <strong style="color:#1976d2 !important;">📍 Location Preview:</strong>
                    <span id="locationStatus" class="badge bg-secondary">Enter details</span>
                </div>
                <code id="locationPreview" class="d-block mt-2 fs-6" style="color:#1976d2;">Block [ ] Lot [ ] Layer [ ]</code>
            </div>
        </div>

        <!-- ── SECTION 3: Payer / Representative ──────────────────────── -->
        <div class="form-section">
            <h5 class="section-title">🤝 Payer / Representative</h5>
            <div class="row g-3">
                <div class="col-lg-4">
                    <label class="form-label fw-bold">Payer Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="payer_name" required maxlength="255"
                        value="<?= htmlspecialchars($record['payer_name'] ?? '') ?>"
                        placeholder="Enter payer full name">
                    <div class="invalid-feedback">Payer name is required.</div>
                </div>
                <div class="col-lg-4">
                    <label class="form-label fw-bold">Contact Number</label>
                    <input type="text" class="form-control" name="payer_contact" maxlength="20"
                        placeholder="09xxxxxxxxx"
                        value="<?= htmlspecialchars($record['payer_contact'] ?? '') ?>">
                </div>
                <div class="col-lg-4">
                    <label class="form-label fw-bold">Email Address</label>
                    <input type="email" class="form-control" name="email" maxlength="255"
                        value="<?= htmlspecialchars($record['email'] ?? '') ?>"
                        placeholder="example@domain.com">
                </div>
            </div>
        </div>

        <!-- ── SECTION 4: Financial Settings & Status ─────────────────── -->
        <div class="form-section">
            <h5 class="section-title">💰 Financial Settings &amp; Status</h5>

            <div class="caution-box">
                <i class="bi bi-exclamation-triangle-fill me-1"></i>
                <strong>Caution:</strong> Changing "Due" amounts affects balance calculations.
                Only edit if correcting a data entry error. Changes are audit-logged.
            </div>

            <div class="row g-3">
                <!-- Niche Total Due -->
                <div class="col-md-4">
                    <label class="form-label fw-bold">🏛 Niche Total Due</label>
                    <div class="input-group">
                        <span class="input-group-text fw-bold">₱</span>
                        <input type="number" class="form-control" name="total_due"
                            step="0.01" min="0"
                            value="<?= htmlspecialchars($record['total_due'] ?? '0') ?>">
                    </div>
                </div>

                <!-- Maintenance Due -->
                <div class="col-md-4">
                    <label class="form-label fw-bold">🔧 Maintenance Total Due</label>
                    <div class="input-group">
                        <span class="input-group-text fw-bold">₱</span>
                        <input type="number" class="form-control" name="maintenance_due"
                            step="0.01" min="0"
                            value="<?= htmlspecialchars($record['maintenance_due'] ?? '0') ?>">
                    </div>
                </div>

                <!-- Exhume Due -->
                <div class="col-md-4">
                    <label class="form-label fw-bold">⚰ Exhume Total Due</label>
                    <div class="input-group">
                        <span class="input-group-text fw-bold">₱</span>
                        <input type="number" class="form-control" name="exhume_due"
                            step="0.01" min="0"
                            value="<?= htmlspecialchars($record['exhume_due'] ?? '0') ?>">
                    </div>
                    <div class="form-text" style="color:#dc2626 !important;">Set &gt; 0 to activate exhume fee.</div>
                </div>

                <!-- Status -->
                <div class="col-md-4">
                    <label class="form-label fw-bold">Record Status</label>
                    <select class="form-select" name="status">
                        <?php foreach ($statusOptions as $st): ?>
                        <option value="<?= $st ?>"
                            <?= ($record['status'] ?? 'ACTIVE') === $st ? 'selected' : '' ?>>
                            <?= match($st) {
                                'ACTIVE'      => '🟢 Active',
                                'PAID'        => '💙 Paid',
                                'DUE'         => '🟡 Due',
                                'DELINQUENT'  => '🔴 Delinquent',
                                'FOR_PULLOUT' => '⚫ For Pull-Out',
                                default       => $st,
                            } ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- Remarks -->
                <div class="col-12">
                    <label class="form-label fw-bold">Internal Remarks</label>
                    <textarea class="form-control" name="remarks" rows="2" maxlength="500"
                        placeholder="Internal notes about this record…"><?= htmlspecialchars($record['remarks'] ?? '') ?></textarea>
                </div>
            </div>
        </div>

        <!-- ── Submit ──────────────────────────────────────────────────── -->
        <div class="d-flex justify-content-end gap-2 mb-5">
            <button type="button" class="btn btn-warning btn-lg px-5 shadow fw-bold" id="btnSaveRecord"
                style="border-radius:10px;font-size:.9rem;">
                <i class="bi bi-check-circle me-2"></i>Save Changes
            </button>
        </div>
    </form>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {

    const fmt = v => '₱' + parseFloat(v || 0).toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2});

    // ── Location Preview ─────────────────────────────────────────────────
    function updateLocationPreview() {
        const block  = document.querySelector('input[name="block"]').value.trim();
        const lot    = document.querySelector('input[name="lot"]').value.trim();
        const layer  = document.querySelector('input[name="layer"]').value.trim();
        const prev   = document.getElementById('locationPreview');
        const status = document.getElementById('locationStatus');

        if (block && lot && layer) {
            prev.textContent   = 'Block ' + block + ' • Lot ' + lot + ' • Layer ' + layer;
            status.textContent = '✅ Valid';
            status.className   = 'badge bg-success';
        } else {
            prev.textContent   = 'Block [ ] Lot [ ] Layer [ ]';
            status.textContent = '⚠️ Incomplete';
            status.className   = 'badge bg-warning text-dark';
        }
    }

    ['block', 'lot', 'layer'].forEach(f => {
        const el = document.querySelector('input[name="' + f + '"]');
        if (el) el.addEventListener('input', updateLocationPreview);
    });

    // ── Save Confirmation (SweetAlert2) ───────────────────────────────────
    document.getElementById('btnSaveRecord').addEventListener('click', function () {
        const form = document.getElementById('editRecordForm');
        if (!form.checkValidity()) {
            form.classList.add('was-validated');
            const first = form.querySelector(':invalid');
            if (first) { first.scrollIntoView({behavior:'smooth', block:'center'}); first.focus(); }
            return;
        }

        const name   = document.querySelector('[name="deceased_name"]').value || '—';
        const block  = document.querySelector('[name="block"]').value  || '—';
        const lot    = document.querySelector('[name="lot"]').value    || '—';
        const layer  = document.querySelector('[name="layer"]').value  || '—';
        const gt     = document.getElementById('graveTypeSelect').value || '—';
        const due    = parseFloat(document.querySelector('[name="total_due"]').value) || 0;
        const status = document.querySelector('[name="status"]').value || '—';

        Swal.fire({
            title: 'Save Changes?',
            html:
                'Deceased: <strong>' + name + '</strong><br>' +
                'Location: Block ' + block + ' • Lot ' + lot + ' • Layer ' + layer + '<br>' +
                'Grave Type: <strong>' + gt + '</strong><br>' +
                'Niche Due: <strong>' + fmt(due) + '</strong><br>' +
                'Status: <strong>' + status + '</strong><br>' +
                '<hr><small class="text-muted">This action will be recorded in the audit log.</small>',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: '✅ Yes, Save Changes',
            cancelButtonText:  'Cancel',
            confirmButtonColor: '#d97706',
            cancelButtonColor:  '#6c757d',
        }).then(r => {
            if (r.isConfirmed) {
                Swal.fire({
                    title: 'Saving…',
                    text: 'Please wait.',
                    allowOutsideClick: false,
                    allowEscapeKey: false,
                    didOpen: () => Swal.showLoading()
                });
                form.submit();
            }
        });
    });

    // ── Init ─────────────────────────────────────────────────────────────
    updateLocationPreview();
});
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>