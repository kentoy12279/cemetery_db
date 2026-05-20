<?php
/**
 * Admin - Edit Payment
 * Cemetery Records & Payment Management System
 *
 * Allows admin to correct payment data: amount, date, OR#, particulars,
 * coverage year, remarks. Recalculates balances after edit.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

global $db;

$paymentId = (int)($_GET['id'] ?? $_POST['payment_id'] ?? 0);
$error     = '';
$success   = '';

if (!$paymentId) {
    header('Location: all_payments.php?error=no_id');
    exit;
}

// Load payment with record info
$db->query("
    SELECT p.*, cr.record_code, cr.deceased_name, cr.block, cr.lot, cr.grave_type,
           cr.total_due, cr.maintenance_due, cr.exhume_due
    FROM payments p
    JOIN cemetery_records cr ON p.record_id = cr.id
    WHERE p.id = :id
");
$db->bind(':id', $paymentId);
$payment = $db->single();

if (!$payment) {
    header('Location: all_payments.php?error=not_found');
    exit;
}

$recordId = $payment['record_id'];
$ALL_PARTICULARS = ['New Niche', 'Maintenance Fee', 'Exhume', 'Penalty Fee (25%)'];
$statusOptions   = ['confirmed', 'pending', 'rejected'];

// ── PROCESS POST ──────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $fields = [
        'or_number'     => sanitize($_POST['or_number']     ?? ''),
        'particulars'   => sanitize($_POST['particulars']   ?? ''),
        'amount'        => floatval($_POST['amount']        ?? 0),
        'payer_name'    => sanitize($_POST['payer_name']    ?? ''),
        'payer_contact' => sanitize($_POST['payer_contact'] ?? ''),
        'date_paid'     => sanitize($_POST['date_paid']     ?? ''),
        'coverage_year' => sanitize($_POST['coverage_year'] ?? ''),
        'status'        => sanitize($_POST['status']        ?? 'confirmed'),
        'remarks'       => sanitize($_POST['remarks']       ?? ''),
    ];

    $validationErrors = [];

    if (empty($fields['or_number']))
        $validationErrors[] = 'OR Number is required.';

    if (!in_array($fields['particulars'], $ALL_PARTICULARS))
        $validationErrors[] = 'Invalid payment type.';

    if ($fields['amount'] <= 0)
        $validationErrors[] = 'Amount must be greater than 0.';

    if (empty($fields['payer_name']))
        $validationErrors[] = 'Payer name is required.';

    if (empty($fields['date_paid']) || !DateTime::createFromFormat('Y-m-d', $fields['date_paid']))
        $validationErrors[] = 'Invalid payment date.';

    if (!in_array($fields['status'], $statusOptions))
        $validationErrors[] = 'Invalid status.';

    // Check OR# uniqueness (exclude self)
    if (!empty($fields['or_number'])) {
        $db->query("SELECT id FROM payments WHERE or_number = :or_number AND id != :id");
        $db->bind(':or_number', $fields['or_number']);
        $db->bind(':id',        $paymentId);
        if ($db->single()) {
            $validationErrors[] = 'OR Number "' . $fields['or_number'] . '" is already used by another payment.';
        }
    }

    if (empty($validationErrors)) {
        try {
            $db->beginTransaction();

            // Recalculate balance_before and balance_after based on confirmed payments of same type
            // (excluding this payment) for the record
            $db->query("
                SELECT COALESCE(SUM(amount), 0) AS paid_so_far
                FROM payments
                WHERE record_id = :rid
                  AND particulars = :type
                  AND status = 'confirmed'
                  AND id != :pid
            ");
            $db->bind(':rid',  $recordId);
            $db->bind(':type', $fields['particulars']);
            $db->bind(':pid',  $paymentId);
            $paidSoFar = floatval($db->single()['paid_so_far'] ?? 0);

            $dueAmount = match($fields['particulars']) {
                'New Niche'       => floatval($payment['total_due']       ?? 0),
                'Maintenance Fee' => floatval($payment['maintenance_due'] ?? 0),
                'Exhume'          => floatval($payment['exhume_due']      ?? 0),
                default           => 0,
            };

            $balance_before = max(0, $dueAmount - $paidSoFar);
            $balance_after  = max(0, $balance_before - $fields['amount']);
            $due_date       = date('Y-m-d', strtotime($fields['date_paid'] . ' +1 year'));

            $db->query("
                UPDATE payments SET
                    or_number      = :or_number,
                    particulars    = :particulars,
                    amount         = :amount,
                    balance_before = :balance_before,
                    balance_after  = :balance_after,
                    payer_name     = :payer_name,
                    payer_contact  = :payer_contact,
                    date_paid      = :date_paid,
                    coverage_year  = :coverage_year,
                    due_date       = :due_date,
                    status         = :status,
                    remarks        = :remarks,
                    updated_at     = NOW()
                WHERE id = :id
            ");
            $db->bind(':or_number',      $fields['or_number']);
            $db->bind(':particulars',    $fields['particulars']);
            $db->bind(':amount',         $fields['amount']);
            $db->bind(':balance_before', $balance_before);
            $db->bind(':balance_after',  $balance_after);
            $db->bind(':payer_name',     $fields['payer_name']);
            $db->bind(':payer_contact',  $fields['payer_contact'] ?: null);
            $db->bind(':date_paid',      $fields['date_paid']);
            $db->bind(':coverage_year',  $fields['coverage_year']);
            $db->bind(':due_date',       $due_date);
            $db->bind(':status',         $fields['status']);
            $db->bind(':remarks',        $fields['remarks'] ?: null);
            $db->bind(':id',             $paymentId);
            $db->execute();

            // Update last_payment_date on record
            $db->query("UPDATE cemetery_records SET last_payment_date = :date_paid, last_payment_update = NOW() WHERE id = :rid");
            $db->bind(':date_paid', $fields['date_paid']);
            $db->bind(':rid', $recordId);
            $db->execute();

            $db->commit();

            logAudit(getCurrentUserId(), 'edit_payment',
                "Edited payment #{$paymentId} OR#{$fields['or_number']} for record #{$recordId} ({$fields['particulars']}, ₱" . number_format($fields['amount'], 2) . ")");

            // Reload payment
            $db->query("SELECT p.*, cr.record_code, cr.deceased_name, cr.block, cr.lot, cr.grave_type, cr.total_due, cr.maintenance_due, cr.exhume_due FROM payments p JOIN cemetery_records cr ON p.record_id = cr.id WHERE p.id = :id");
            $db->bind(':id', $paymentId);
            $payment = $db->single();

            $success = 'Payment updated successfully. Balances have been recalculated.';

        } catch (Exception $e) {
            $db->rollback();
            error_log('Edit payment error: ' . $e->getMessage());
            $error = 'Database error: ' . $e->getMessage();
        }
    } else {
        $error = '<strong>Please fix the following errors:</strong><ul>' . implode('', array_map(fn($e) => '<li>' . htmlspecialchars($e) . '</li>', $validationErrors)) . '</ul>';
        $payment = array_merge($payment, $fields);
    }
}

$pageTitle = 'Edit Payment — ' . ($payment['or_number'] ?? '#' . $paymentId);
?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<style>
.ep-header { background:linear-gradient(135deg,#d97706,#92400e); border-radius:14px; padding:1.25rem 1.75rem; margin-bottom:1.5rem; color:#fff; }
.ep-header h2 { color:#fff; margin:0; font-size:1.35rem; font-weight:800; }
.form-section { background:#fff; border-radius:12px; padding:1.5rem; margin-bottom:1.25rem; border:1px solid #e2e8f0; box-shadow:0 1px 6px rgba(0,0,0,.04); }
.section-title { color:#1e293b; margin-bottom:1.25rem; padding-bottom:10px; border-bottom:3px solid #f59e0b; font-weight:700; font-size:.95rem; }
.recalc-note { background:#f0f9ff; border:1px solid #38bdf8; border-radius:8px; padding:10px 14px; font-size:.82rem; color:#0369a1; margin-top:8px; }
.balance-preview { background:#f0fdf4; border:1px solid #86efac; border-radius:8px; padding:10px 14px; margin-top:10px; font-size:.85rem; display:none; }
</style>

<div class="container-fluid px-4 mt-3">

    <div class="ep-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <h2><i class="bi bi-pencil-fill me-2"></i>Edit Payment — <?= htmlspecialchars($payment['or_number'] ?? '#' . $paymentId) ?></h2>
            <div style="color:rgba(255,255,255,.8);font-size:.84rem;">
                Record: <?= htmlspecialchars($payment['record_code'] ?? '') ?> — <?= htmlspecialchars($payment['deceased_name'] ?? '') ?>
            </div>
        </div>
        <div class="d-flex gap-2">
            <a href="view_payment.php?id=<?= $paymentId ?>" class="btn btn-light btn-sm fw-bold">
                <i class="bi bi-eye me-1"></i>View Payment
            </a>
            <a href="view_record.php?id=<?= $recordId ?>" class="btn btn-light btn-sm fw-bold">
                <i class="bi bi-folder2-open me-1"></i>View Record
            </a>
        </div>
    </div>

    <?php if ($error): ?>
    <div class="alert alert-danger shadow-sm" style="border-radius:10px;"><i class="bi bi-exclamation-triangle-fill me-2"></i><?= $error ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
    <div class="alert alert-success shadow-sm" style="border-radius:10px;">
        <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($success) ?>
        <a href="view_payment.php?id=<?= $paymentId ?>" class="alert-link ms-2">View Payment →</a>
    </div>
    <?php endif; ?>

    <div class="alert alert-warning py-2 small" style="border-radius:10px;">
        <i class="bi bi-exclamation-triangle-fill me-1"></i>
        <strong>Caution:</strong> Editing a payment will automatically recalculate the balance_before and balance_after based on all confirmed payments of the same type for this record.
    </div>

    <form method="POST" novalidate class="needs-validation" id="editPaymentForm">
        <input type="hidden" name="payment_id" value="<?= $paymentId ?>">

        <div class="form-section">
            <h5 class="section-title">💰 Payment Information</h5>
            <div class="row g-3">

                <!-- OR Number -->
                <div class="col-md-4">
                    <label class="form-label fw-bold">OR Number <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="or_number" required maxlength="50"
                        value="<?= htmlspecialchars($payment['or_number'] ?? '') ?>">
                    <div class="invalid-feedback">OR Number is required.</div>
                </div>

                <!-- Payment Type -->
                <div class="col-md-4">
                    <label class="form-label fw-bold">Payment Type <span class="text-danger">*</span></label>
                    <select class="form-select" name="particulars" id="particularsSelect" required>
                        <?php foreach ($ALL_PARTICULARS as $pt): ?>
                        <option value="<?= htmlspecialchars($pt) ?>" <?= ($payment['particulars'] ?? '') === $pt ? 'selected' : '' ?>>
                            <?= htmlspecialchars($pt) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- Status -->
                <div class="col-md-4">
                    <label class="form-label fw-bold">Status <span class="text-danger">*</span></label>
                    <select class="form-select" name="status">
                        <?php foreach ($statusOptions as $st): ?>
                        <option value="<?= $st ?>" <?= ($payment['status'] ?? '') === $st ? 'selected' : '' ?>>
                            <?= ucfirst($st) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- Amount -->
                <div class="col-md-4">
                    <label class="form-label fw-bold">Amount Paid <span class="text-danger">*</span></label>
                    <div class="input-group">
                        <span class="input-group-text fw-bold">₱</span>
                        <input type="number" class="form-control" name="amount" id="amountInput"
                            step="0.01" min="0.01" required
                            value="<?= htmlspecialchars($payment['amount'] ?? '0') ?>">
                    </div>
                    <div class="recalc-note">
                        <i class="bi bi-arrow-repeat me-1"></i>Balance will be auto-recalculated on save.
                        Current balance_before: <strong>₱<?= number_format(floatval($payment['balance_before'] ?? 0), 2) ?></strong>,
                        balance_after: <strong>₱<?= number_format(floatval($payment['balance_after'] ?? 0), 2) ?></strong>
                    </div>
                    <div class="invalid-feedback">Amount must be greater than 0.</div>
                </div>

                <!-- Date Paid -->
                <div class="col-md-4">
                    <label class="form-label fw-bold">Date Paid <span class="text-danger">*</span></label>
                    <input type="date" class="form-control" name="date_paid" required
                        max="<?= date('Y-m-d') ?>"
                        value="<?= htmlspecialchars($payment['date_paid'] ?? date('Y-m-d')) ?>">
                    <div class="invalid-feedback">Date paid is required.</div>
                </div>

                <!-- Coverage Year -->
                <div class="col-md-4">
                    <label class="form-label fw-bold">Coverage Year</label>
                    <input type="text" class="form-control" name="coverage_year"
                        placeholder="e.g. 2025-2030" maxlength="20"
                        value="<?= htmlspecialchars($payment['coverage_year'] ?? '') ?>">
                    <div class="form-text">Format: YYYY or YYYY-YYYY for range</div>
                </div>

                <!-- Payer Name -->
                <div class="col-md-6">
                    <label class="form-label fw-bold">Payer Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="payer_name" required maxlength="255"
                        value="<?= htmlspecialchars($payment['payer_name'] ?? '') ?>">
                    <div class="invalid-feedback">Payer name is required.</div>
                </div>

                <!-- Payer Contact -->
                <div class="col-md-6">
                    <label class="form-label">Payer Contact</label>
                    <input type="text" class="form-control" name="payer_contact" maxlength="20"
                        placeholder="09xxxxxxxxx"
                        value="<?= htmlspecialchars($payment['payer_contact'] ?? '') ?>">
                </div>

                <!-- Remarks -->
                <div class="col-12">
                    <label class="form-label">Remarks</label>
                    <textarea class="form-control" name="remarks" rows="2" maxlength="500"><?= htmlspecialchars($payment['remarks'] ?? '') ?></textarea>
                </div>

            </div>
        </div>

        <!-- Record Info (read only) -->
        <div class="form-section">
            <h5 class="section-title">📋 Linked Record (Read Only)</h5>
            <div class="row g-3">
                <div class="col-md-3"><label class="form-label small text-muted">Record Code</label><div class="fw-bold text-primary"><?= htmlspecialchars($payment['record_code'] ?? '—') ?></div></div>
                <div class="col-md-4"><label class="form-label small text-muted">Deceased Name</label><div class="fw-bold"><?= htmlspecialchars($payment['deceased_name'] ?? '—') ?></div></div>
                <div class="col-md-2"><label class="form-label small text-muted">Block</label><div><?= htmlspecialchars($payment['block'] ?? '—') ?></div></div>
                <div class="col-md-2"><label class="form-label small text-muted">Lot</label><div><?= htmlspecialchars($payment['lot'] ?? '—') ?></div></div>
                <div class="col-md-3"><label class="form-label small text-muted">Grave Type</label><div><?= htmlspecialchars($payment['grave_type'] ?? '—') ?></div></div>
                <div class="col-md-3"><label class="form-label small text-muted">🏛 Niche Total Due</label><div class="fw-bold">₱<?= number_format(floatval($payment['total_due'] ?? 0), 2) ?></div></div>
                <div class="col-md-3"><label class="form-label small text-muted">🔧 Maintenance Due</label><div class="fw-bold">₱<?= number_format(floatval($payment['maintenance_due'] ?? 0), 2) ?></div></div>
                <div class="col-md-3"><label class="form-label small text-muted">⚰ Exhume Due</label><div class="fw-bold">₱<?= number_format(floatval($payment['exhume_due'] ?? 0), 2) ?></div></div>
            </div>
        </div>

        <!-- Submit -->
        <div class="d-flex justify-content-end gap-2 mb-4">
            <a href="view_payment.php?id=<?= $paymentId ?>" class="btn btn-secondary btn-lg">
                <i class="bi bi-x-circle me-1"></i>Cancel
            </a>
            <button type="button" class="btn btn-warning btn-lg px-5 shadow fw-bold" id="btnSavePayment">
                <i class="bi bi-check-circle me-2"></i>Save Payment Changes
            </button>
        </div>
    </form>
</div>

<script>
document.getElementById('btnSavePayment').addEventListener('click', function () {
    const form = document.getElementById('editPaymentForm');
    if (!form.checkValidity()) {
        form.classList.add('was-validated');
        return;
    }
    const orNum  = document.querySelector('[name="or_number"]').value;
    const type   = document.querySelector('[name="particulars"]').value;
    const amount = parseFloat(document.querySelector('[name="amount"]').value || 0);
    const fmt    = v => '₱' + v.toLocaleString('en-PH', { minimumFractionDigits: 2 });

    Swal.fire({
        title: 'Save Payment Changes?',
        html: '<strong>OR#:</strong> ' + orNum + '<br><strong>Type:</strong> ' + type + '<br><strong>Amount:</strong> ' + fmt(amount) +
              '<br><br><span style="color:#f59e0b;font-size:.85rem;">⚠ Balance will be automatically recalculated.</span>',
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: 'Yes, Save Changes',
        confirmButtonColor: '#d97706',
        cancelButtonColor: '#6c757d',
    }).then(r => { if (r.isConfirmed) form.submit(); });
});
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>