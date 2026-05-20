<?php
/**
 * ADMIN — Add New Cemetery Record
 *
 * RULES:
 *  - Coverage year stored as range string e.g. "2020-2025" (auto from burial date)
 *  - Payment status always Confirmed for admin
 *  - 5-year minimum enforced for new burial
 *  - Auto record status update after payment
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle       = 'Add New Cemetery Record';
$pageDescription = 'LGU-compliant dynamic form | Auto Control # | Secure validation';

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    global $db;

    // ── SANITIZE INPUTS ────────────────────────────────────────────────────
    $deceased_name      = sanitize($_POST['deceased_name']      ?? '');
    $address            = sanitize($_POST['address']            ?? '');
    $date_of_death      = sanitize($_POST['date_of_death']      ?? '');
    $burial_date        = sanitize($_POST['burial_date']        ?? '');
    $grave_type         = sanitize($_POST['grave_type']         ?? '');
    $block              = sanitize($_POST['block']              ?? '');
    $lot                = sanitize($_POST['lot']                ?? '');
    $layer              = (int)($_POST['layer']                 ?? 1);
    $payer_name         = sanitize($_POST['payer_name']         ?? '');
    $payer_contact      = sanitize($_POST['payer_contact']      ?? '');
    $email              = sanitize($_POST['email']              ?? '');
    $total_due          = floatval($_POST['total_due']          ?? 0);
    $coverage_year_from = (int)($_POST['coverage_year_from']    ?? date('Y'));
    $coverage_year_to   = (int)($_POST['coverage_year_to']      ?? (date('Y') + 4));

    // Build coverage year range string e.g. "2020-2025"
    $coverage_year_range = $coverage_year_from . '-' . $coverage_year_to;

    // Auto particulars from grave_type + coverage range
    $particulars = 'New ' . ucfirst($grave_type ?: 'Niche') . ' (' . $coverage_year_range . ')';

    // ── VALIDATION ─────────────────────────────────────────────────────────
    $validationErrors = [];

    if (empty($deceased_name))
        $validationErrors[] = 'Deceased name is required.';

    if (empty($address))
        $validationErrors[] = 'Address is required.';

    if (empty($date_of_death))
        $validationErrors[] = 'Date of death is required.';
    elseif (!DateTime::createFromFormat('Y-m-d', $date_of_death) || $date_of_death > date('Y-m-d'))
        $validationErrors[] = 'Date of death must be valid and not in the future.';

    if (!in_array($grave_type, ['Floor', 'Layer', 'Niche']))
        $validationErrors[] = 'Grave type must be Floor, Layer, or Niche.';

    if (empty($block))
        $validationErrors[] = 'Block is required.';

    if (empty($lot))
        $validationErrors[] = 'Lot is required.';

    if ($layer < 1 || $layer > 50)
        $validationErrors[] = 'Layer must be between 1 and 50.';

    if ($total_due <= 0)
        $validationErrors[] = 'Amount (Total Due) must be greater than 0.';

    if ($coverage_year_from > $coverage_year_to)
        $validationErrors[] = 'Coverage year "From" must not be later than "To".';

    // LGU Rule: 5-year minimum for new burial
    $yearSpan = ($coverage_year_to - $coverage_year_from) + 1;
    if ($yearSpan < 5) {
        $validationErrors[] = '❌ Minimum 5-year payment required. Your selection covers only '
            . $yearSpan . ' year(s). Please select a range of at least 5 years (e.g., '
            . $coverage_year_from . '–' . ($coverage_year_from + 4) . ').';
    }

    // ── UNIQUE LOCATION ────────────────────────────────────────────────────
    if (empty($validationErrors)) {
        $db->query("SELECT id FROM cemetery_records WHERE block = :block AND lot = :lot AND layer = :layer");
        $db->bind(':block', $block);
        $db->bind(':lot',   $lot);
        $db->bind(':layer', $layer);
        $db->execute();
        if ($db->single()) {
            $validationErrors[] = "Location (Block {$block}, Lot {$lot}, Layer {$layer}) already exists.";
        }
    }

    // ── PROCESS IF VALID ───────────────────────────────────────────────────
    if (empty($validationErrors)) {
        try {
            $db->beginTransaction();

            $record_code = function_exists('generateRecordCode')
                ? generateRecordCode()
                : ('CEM-' . date('Y') . '-' . str_pad(rand(1, 9999), 4, '0', STR_PAD_LEFT));

            $db->query("
                INSERT INTO cemetery_records (
                    record_code, deceased_name, address, date_of_death, burial_date,
                    grave_type, block, lot, layer,
                    status, payer_name, payer_contact, email,
                    total_due, particulars,
                    created_at
                ) VALUES (
                    :record_code, :deceased_name, :address, :date_of_death, :burial_date,
                    :grave_type, :block, :lot, :layer,
                    'Active', :payer_name, :payer_contact, :email,
                    :total_due, :particulars,
                    NOW()
                )
            ");
            $db->bind(':record_code',   $record_code);
            $db->bind(':deceased_name', $deceased_name);
            $db->bind(':address',       $address);
            $db->bind(':date_of_death', $date_of_death);
            $db->bind(':burial_date',   $burial_date ?: null);
            $db->bind(':grave_type',    $grave_type);
            $db->bind(':block',         $block);
            $db->bind(':lot',           $lot);
            $db->bind(':layer',         $layer);
            $db->bind(':payer_name',    $payer_name    ?: null);
            $db->bind(':payer_contact', $payer_contact ?: null);
            $db->bind(':email',         $email         ?: null);
            $db->bind(':total_due',     $total_due);
            $db->bind(':particulars',   $particulars);
            $db->execute();

            $record_id = $db->lastInsertId();

            // ── PAYMENT RECORD — always Confirmed per admin rules ──────────
            if ($total_due > 0) {
                $or_number = 'OR-' . date('Ymd') . '-' . str_pad(rand(1000, 9999), 4, '0', STR_PAD_LEFT);
                $user_id   = getCurrentUserId() ?: 1;

                // balance_before = full amount owed before this payment
                // balance_after  = 0 because admin pays in full at record creation
                $balance_before = $total_due;
                $balance_after  = 0;

                // due_date = 1 year from today (standard renewal trigger)
                $due_date = date('Y-m-d', strtotime('+1 year'));

                $db->query("
                    INSERT INTO payments (
                        record_id, or_number, payer_name, payer_contact,
                        amount, balance_before, balance_after,
                        status, particulars,
                        date_paid, due_date, coverage_year,
                        penalty_amount, remarks,
                        created_by, created_at
                    ) VALUES (
                        :record_id, :or_number, :payer_name, :payer_contact,
                        :amount, :balance_before, :balance_after,
                        'confirmed', :particulars,
                        :date_paid, :due_date, :coverage_year,
                        :penalty_amount, :remarks,
                        :created_by, NOW()
                    )
                ");
                $db->bind(':record_id',      $record_id);
                $db->bind(':or_number',      $or_number);
                $db->bind(':payer_name',     $payer_name     ?: null);
                $db->bind(':payer_contact',  $payer_contact  ?: null);
                $db->bind(':amount',         $total_due);
                $db->bind(':balance_before', $balance_before);
                $db->bind(':balance_after',  $balance_after);
                $db->bind(':particulars',    $particulars);
                $db->bind(':date_paid',      date('Y-m-d'));
                $db->bind(':due_date',       $due_date);
                $db->bind(':coverage_year',  $coverage_year_range);
                $db->bind(':penalty_amount', 0);
                $db->bind(':remarks',        null);
                $db->bind(':created_by',     $user_id);
                $db->execute();

                // Update last_payment_date
                $db->query("UPDATE cemetery_records SET last_payment_date = :d WHERE id = :id");
                $db->bind(':d',  date('Y-m-d'));
                $db->bind(':id', $record_id);
                $db->execute();
            }

            // ── AUTO STATUS UPDATE ─────────────────────────────────────────
            // Recalculate balance and update record status
            if (function_exists('recalculateRecordBalance')) {
                recalculateRecordBalance($record_id);
            } else {
                // Inline status update logic
                $db->query("SELECT total_due,
                    COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.record_id = :rid AND p.status = 'confirmed'),0) AS total_paid,
                    burial_date
                    FROM cemetery_records WHERE id = :rid2");
                $db->bind(':rid',  $record_id);
                $db->bind(':rid2', $record_id);
                $rec = $db->single();
                if ($rec) {
                    $paid      = floatval($rec['total_paid']);
                    $due       = floatval($rec['total_due']);
                    $remaining = max(0, $due - $paid);
                    $newStatus = 'Active';
                    if ($remaining <= 0) {
                        $newStatus = 'Active';
                    } elseif (!empty($rec['burial_date'])) {
                       $today = new DateTime();
$dueDate = new DateTime($rec['burial_date']);
$dueDate->modify('+5 years');

$remaining = $due - $paid;

$newStatus = 'Active';

// ── Last payment date (fall back to burial date if no payments yet) ──
$lastPayment = !empty($rec['last_payment_date'])
    ? $rec['last_payment_date']
    : ($rec['burial_date'] ?? null);

$yearsUnpaid = $lastPayment
    ? floor((time() - strtotime($lastPayment)) / (365.25 * 86400))
    : 999;

// ⚫ FOR PULL-OUT: 5+ years with no confirmed payment
if ($yearsUnpaid >= 5 && $remaining > 0) {
    $newStatus = 'For Pull-Out';
}
// 🔴 DELINQUENT: past due date with outstanding balance
elseif ($today > $dueDate && $remaining > 0) {
    $newStatus = 'Delinquent';
}
// 🟡 DUE: within 7 days of due date
elseif ($today <= $dueDate && $today->diff($dueDate)->days <= 7 && $remaining > 0) {
    $newStatus = 'Due';
}
// 🟢 ACTIVE
else {
    $newStatus = 'Active';
}
                        if ($yearsUnpaid >= 5 && $paid == 0) {
                            $newStatus = 'For Pull-Out';
                        } elseif ($yearsUnpaid >= 2) {
                            $newStatus = 'Delinquent';
                        } elseif ($yearsUnpaid >= 1) {
                            $newStatus = 'Due';
                        }
                    }
                    $db->query("UPDATE cemetery_records SET status = :s WHERE id = :id");
                    $db->bind(':s',  $newStatus);
                    $db->bind(':id', $record_id);
                    $db->execute();
                }
            }

            $db->commit();

            // ── EMAIL CONFIRMATION ─────────────────────────────────────────
            if (!empty($email) && filter_var($email, FILTER_VALIDATE_EMAIL) && function_exists('sendEmail')) {
                $siteName   = defined('SITE_NAME') ? SITE_NAME : 'Cemetery Records System';
                $subject    = "Record Created — {$record_code} | {$siteName}";
                $emailBody  = "<!DOCTYPE html><html><head><meta charset='UTF-8'></head>
                <body style='font-family:Arial,sans-serif;background:#f4f4f4;margin:0;padding:0;'>
                <div style='max-width:600px;margin:30px auto;background:#fff;border-radius:10px;overflow:hidden;box-shadow:0 2px 12px rgba(0,0,0,.1);'>
                    <div style='background:#1a3c5e;color:#fff;padding:28px 32px;'>
                        <h1 style='margin:0;font-size:22px;'>🏛 Cemetery Record Created</h1>
                        <p style='margin:4px 0 0;opacity:.8;font-size:13px;'>{$siteName}</p>
                    </div>
                    <div style='padding:28px 32px;'>
                        <p>Dear <strong>" . htmlspecialchars($payer_name ?: 'Payer') . "</strong>,</p>
                        <p>A cemetery record has been created for your reference.</p>
                        <table style='width:100%;border-collapse:collapse;font-size:14px;'>
                            <tr><td style='padding:8px;color:#666;'>Record Code</td><td style='font-weight:700;'>" . htmlspecialchars($record_code) . "</td></tr>
                            <tr><td style='padding:8px;color:#666;'>Deceased</td><td>" . htmlspecialchars($deceased_name) . "</td></tr>
                            <tr><td style='padding:8px;color:#666;'>Location</td><td>Block {$block} • Lot {$lot} • Layer {$layer}</td></tr>
                            <tr><td style='padding:8px;color:#666;'>Grave Type</td><td>" . htmlspecialchars($grave_type) . "</td></tr>
                            <tr><td style='padding:8px;color:#666;'>Coverage Years</td><td style='font-weight:700;'>{$coverage_year_range}</td></tr>
                            <tr><td style='padding:8px;color:#666;'>Total Paid</td><td style='font-weight:700;color:#1a3c5e;'>₱" . number_format($total_due,2) . "</td></tr>
                            <tr><td style='padding:8px;color:#666;'>Payment Status</td><td><strong>✅ Confirmed</strong></td></tr>
                        </table>
                    </div>
                    <div style='background:#f8fafc;padding:16px 32px;text-align:center;font-size:12px;color:#94a3b8;border-top:1px solid #e2e8f0;'>
                        &copy; " . date('Y') . " {$siteName}
                    </div>
                </div></body></html>";
                sendEmail($email, $subject, $emailBody);
            }

            if (function_exists('logAudit')) {
                logAudit(getCurrentUserId(), 'add_record',
                    "Created record {$record_code} for {$deceased_name} | Coverage: {$coverage_year_range}"
                    . " | Total Paid: ₱" . number_format($total_due,2));
            }

            header('Location: all_records.php?success=1&new_record_id=' . $record_id);
            exit;

        } catch (Exception $e) {
            $db->rollback();
            error_log('Add record error: ' . $e->getMessage());
            $error = 'Database error: ' . $e->getMessage();
        }

    } else {
        $error = '<strong>Validation Errors:</strong><ul>' .
            implode('', array_map(fn($e) => '<li>' . htmlspecialchars($e) . '</li>', $validationErrors)) .
            '</ul>';
    }
}
?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<style>
.form-section {
    background: #fff; border-radius: 12px; padding: 25px; margin-bottom: 25px;
    border: 1px solid #e2e8f0; box-shadow: 0 2px 10px rgba(0,0,0,.05);
}
.section-title {
    color: #1e293b; margin-bottom: 20px; padding-bottom: 12px;
    border-bottom: 3px solid #3b82f6; font-weight: 700;
}
.location-preview {
    background: #e3f2fd; padding: 12px; border-radius: 8px;
    font-family: 'Courier New', monospace; font-weight: 600; color: #1976d2;
    border-left: 5px solid #2196f3;
}
.ar-header {
    background: linear-gradient(135deg, #1e3a5f 0%, #2563eb 100%);
    border-radius: 14px; padding: 1.25rem 1.75rem; margin-bottom: 1.5rem; color: #fff;
}
.ar-header h2 { color: #fff; margin: 0; font-size: 1.4rem; font-weight: 800; }

/* Coverage Year Range */
.coverage-range-display {
    background: linear-gradient(135deg, #f0f9ff, #e0f2fe);
    border: 2px solid #38bdf8; border-radius: 10px;
    padding: 12px 16px; font-size: .9rem; font-weight: 700;
    color: #0369a1; text-align: center; margin-top: 8px; display: none;
}
.coverage-range-display .yr-badge {
    display: inline-block; background: #0284c7; color: #fff;
    border-radius: 6px; padding: 2px 10px; font-size: 1rem; margin: 0 4px;
}
.year-span-indicator { font-size: .78rem; color: #475569; margin-top: 4px; }

/* FORCE ALL TEXT INSIDE FORM SECTIONS TO BLACK */
.form-section h5,
.form-section label,
.form-section p,
.form-section span,
.form-section small,
.form-section div,
.form-section input,
.form-section textarea,
.form-section select {
    color: #000 !important;
}
/* FORCE DROPDOWN TEXT TO BLACK */
.form-control,
.form-select,
.form-control:focus,
.form-select:focus {
    color: #000 !important;
    background-color: #fff !important;
}

/* SELECT OPTIONS */
.form-select option {
    color: #000 !important;
    background-color: #fff !important;
}

.coverage-range-display {
    color: #1e293b !important;
    background: #f0f9ff;
    border: 2px solid #38bdf8;
    border-radius: 10px;
    padding: 12px 16px;
    font-weight: 700;
}

/* Fix badge text contrast */
.yr-badge {
    color: #fff !important;
}
</style>

<div class="container-fluid px-4">

    <div class="ar-header d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3">
        <div>
            <h2><i class="bi bi-plus-circle-fill me-2"></i>Add New Cemetery Record</h2>
            <p style="margin:0;color:rgba(255,255,255,.8);font-size:.84rem;">
                LGU-compliant | Auto Control # | Coverage Year Range | Always Confirmed
            </p>
        </div>
        <a href="all_records.php" class="btn btn-light btn-sm fw-bold shadow-sm">
            <i class="bi bi-arrow-left me-1"></i>Back to Records
        </a>
    </div>

    <?php if ($error): ?>
    <div class="alert alert-danger shadow-sm">
        <i class="bi bi-exclamation-triangle-fill me-2"></i><?= $error ?>
    </div>
    <?php endif; ?>

    <form method="POST" novalidate class="needs-validation" id="addRecordForm">

        <!-- SECTION 1: DECEASED INFO -->
        <div class="form-section">
            <h5 class="section-title">👤 Deceased Information</h5>
            <div class="row g-3">
                <div class="col-lg-8">
                    <label class="form-label fw-bold">Full Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="deceased_name" required maxlength="255"
                        value="<?= htmlspecialchars($_POST['deceased_name'] ?? '') ?>"
                        placeholder="Enter full name of deceased">
                    <div class="invalid-feedback">Deceased full name is required.</div>
                </div>
                <div class="col-lg-4">
                    <label class="form-label fw-bold">Date of Death <span class="text-danger">*</span></label>
                    <input type="date" class="form-control" name="date_of_death" required
                        value="<?= htmlspecialchars($_POST['date_of_death'] ?? '') ?>"
                        max="<?= date('Y-m-d') ?>">
                    <div class="invalid-feedback">Date of death is required.</div>
                </div>
                <div class="col-lg-6">
                    <label class="form-label fw-bold">Burial Date</label>
                    <input type="date" class="form-control" name="burial_date" id="burialDateInput"
                        value="<?= htmlspecialchars($_POST['burial_date'] ?? '') ?>">
                    <div class="form-text">Optional. Used for status tracking purposes.</div>
                </div>
                <div class="col-12">
                    <label class="form-label fw-bold">Address <span class="text-danger">*</span></label>
                    <textarea class="form-control" name="address" rows="2" required maxlength="500"
                        placeholder="Complete residential address"><?= htmlspecialchars($_POST['address'] ?? '') ?></textarea>
                    <div class="invalid-feedback">Address is required.</div>
                </div>
            </div>
        </div>

        <!-- SECTION 2: GRAVE LOCATION -->
        <div class="form-section">
            <h5 class="section-title">⚰️ Grave Location Details</h5>
            <div class="row g-3">
                <div class="col-md-3">
                    <label class="form-label fw-bold">Grave Type <span class="text-danger">*</span></label>
                    <select class="form-select" name="grave_type" required id="graveTypeSelect">
                        <option value="">-- Select --</option>
                        <option value="Floor" <?= ($_POST['grave_type']??'')==='Floor'?'selected':'' ?>>Floor</option>
                        <option value="Layer" <?= ($_POST['grave_type']??'')==='Layer'?'selected':'' ?>>Layer</option>
                        <option value="Niche" <?= ($_POST['grave_type']??'')==='Niche'?'selected':'' ?>>Niche</option>
                    </select>
                    <div class="invalid-feedback">Grave type is required.</div>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold">Block <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="block" required maxlength="20"
                        value="<?= htmlspecialchars($_POST['block'] ?? '') ?>" placeholder="e.g. 1">
                    <div class="invalid-feedback">Block is required.</div>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold">Lot <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="lot" required maxlength="20"
                        value="<?= htmlspecialchars($_POST['lot'] ?? '') ?>" placeholder="e.g. 15">
                    <div class="invalid-feedback">Lot is required.</div>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold">Layer <span class="text-danger">*</span></label>
                    <input type="number" class="form-control" name="layer" min="1" max="50" required
                        value="<?= htmlspecialchars($_POST['layer'] ?? '1') ?>">
                    <div class="invalid-feedback">Layer (1–50) is required.</div>
                </div>
            </div>
            <div class="mt-4 p-3 bg-light rounded-3 location-preview border shadow-sm">
                <div class="d-flex justify-content-between align-items-center">
                    <strong>📍 Location Preview:</strong>
                    <span id="locationStatus" class="badge bg-secondary">Enter details</span>
                </div>
                <code id="locationPreview" class="d-block mt-2 fs-6">Block [ ] Lot [ ] Layer [ ]</code>
            </div>
        </div>

        <!-- SECTION 3: PAYER INFO -->
        <div class="form-section">
            <h5 class="section-title">🧾 Payer Information</h5>
            <div class="row g-3">
                <div class="col-lg-4">
                    <label class="form-label fw-bold">Payer Name</label>
                    <input type="text" class="form-control" name="payer_name" maxlength="255"
                        value="<?= htmlspecialchars($_POST['payer_name'] ?? '') ?>"
                        placeholder="Enter payer full name">
                </div>
                <div class="col-lg-4">
                    <label class="form-label fw-bold">Payer Contact</label>
                    <input type="text" class="form-control" name="payer_contact" maxlength="20"
                        value="<?= htmlspecialchars($_POST['payer_contact'] ?? '') ?>"
                        placeholder="09xxxxxxxxx">
                </div>
                <div class="col-lg-4">
                    <label class="form-label fw-bold">Payer Email</label>
                    <input type="email" class="form-control" name="email" maxlength="255"
                        value="<?= htmlspecialchars($_POST['email'] ?? '') ?>"
                        placeholder="example@domain.com">
                    <div class="form-text">Email confirmation will be sent upon record creation.</div>
                </div>
            </div>
        </div>

        <!-- SECTION 4: PAYMENT PARTICULARS -->
        <div class="form-section">
            <h5 class="section-title">💰 Payment Particulars (LGU Rules Apply)</h5>

            <!-- Coverage Year Range -->
            <div class="row g-3 mb-3">
                <div class="col-12">
                    <label class="form-label fw-bold">
                        📅 Coverage Year Range <span class="text-danger">*</span>
                        <span class="badge bg-info text-dark ms-1" style="font-size:.7rem;">Minimum 5 years required</span>
                    </label>
                </div>
                <div class="col-md-3">
                    <label class="form-label small text-muted">From Year</label>
                    <input type="number" class="form-control fw-bold" name="coverage_year_from"
                        id="coverageFrom"
                        min="1900" max="<?= date('Y') + 50 ?>"
                        value="<?= htmlspecialchars($_POST['coverage_year_from'] ?? date('Y')) ?>"
                        required>
                    <div class="invalid-feedback">Start year is required.</div>
                </div>
                <div class="col-md-3">
                    <label class="form-label small text-muted">To Year</label>
                    <input type="number" class="form-control fw-bold" name="coverage_year_to"
                        id="coverageTo"
                        min="1900" max="<?= date('Y') + 50 ?>"
                        value="<?= htmlspecialchars($_POST['coverage_year_to'] ?? (date('Y') + 4)) ?>"
                        required>
                    <div class="invalid-feedback">End year is required.</div>
                </div>
                <div class="col-md-6 d-flex align-items-end">
                    <div id="coverageRangeDisplay" class="coverage-range-display w-100">
                        Coverage: <span class="yr-badge" id="yrFromBadge"></span> – <span class="yr-badge" id="yrToBadge"></span>
                        <div class="year-span-indicator" id="yrSpanText"></div>
                    </div>
                </div>
                <div class="col-12">
                    <div id="lguWarning" class="alert alert-danger py-2 small" style="display:none;">
                        <i class="bi bi-exclamation-triangle-fill me-1"></i>
                        <strong>LGU Rule:</strong> Minimum 5-year coverage required.
                        Please extend the "To Year" to at least <strong id="minToYear"></strong>.
                    </div>
                </div>
            </div>

            <div class="row g-3">
                <div class="col-lg-6">
                    <label class="form-label fw-bold">Particulars (Auto-set)</label>
                    <input type="hidden" name="particulars" id="particularsHidden" value="New Niche">
                    <input type="text" class="form-control" id="particularsDisplay" value="New Niche" readonly>
                    <div class="form-text">Automatically assigned based on grave type and coverage years.</div>
                </div>
                <div class="col-lg-6">
                    <label class="form-label fw-bold">
                        Amount <span class="text-danger">*</span>
                    </label>
                    <div class="input-group">
                        <span class="input-group-text fw-bold">₱</span>
                        <input type="number" class="form-control" name="total_due" id="amountInput"
                            step="0.01" min="0.01"
                            value="<?= htmlspecialchars($_POST['total_due'] ?? '') ?>"
                            placeholder="0.00" required>
                        <button type="button" class="btn btn-outline-secondary" id="clearAmount">
                            <i class="bi bi-x"></i>
                        </button>
                    </div>
                </div>

                <!-- Confirmed notice -->
                <div class="col-12">
                    <div class="alert alert-success py-2 small">
                        <i class="bi bi-check-circle-fill me-1"></i>
                        <strong>Admin Submission:</strong> Payment will be saved as <strong>✅ Confirmed</strong> with an auto-generated OR number.
                        Record status will be auto-updated: 🟢 Active / 🟡 Due / 🔴 Delinquent / ⚫ For Pull-Out.
                    </div>
                </div>
            </div>
        </div>

        <!-- Submit -->
        <div class="text-end mt-4 mb-4">
            <a href="all_records.php" class="btn btn-secondary btn-lg me-2">
                <i class="bi bi-arrow-left me-1"></i>Cancel
            </a>
            <button type="button" class="btn btn-success btn-lg px-5 shadow-lg" id="btnCreateRecord">
                <i class="bi bi-check-lg me-2"></i><strong>Create Record</strong>
            </button>
        </div>

    </form>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {

    const fmt = v => '₱' + parseFloat(v).toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2});

    const graveTypeSelect    = document.getElementById('graveTypeSelect');
    const particularsHidden  = document.getElementById('particularsHidden');
    const particularsDisplay = document.getElementById('particularsDisplay');
    const amountInput        = document.getElementById('amountInput');
    const coverageFrom       = document.getElementById('coverageFrom');
    const coverageTo         = document.getElementById('coverageTo');
    const coverageRangeDisp  = document.getElementById('coverageRangeDisplay');
    const yrFromBadge        = document.getElementById('yrFromBadge');
    const yrToBadge          = document.getElementById('yrToBadge');
    const yrSpanText         = document.getElementById('yrSpanText');
    const lguWarning         = document.getElementById('lguWarning');
    const minToYearSpan      = document.getElementById('minToYear');

    // ── Coverage Year Range ───────────────────────────────────────────────
    function updateCoverageDisplay() {
        const fromVal = parseInt(coverageFrom.value) || 0;
        const toVal   = parseInt(coverageTo.value)   || 0;

        if (fromVal && toVal) {
            yrFromBadge.textContent = fromVal;
            yrToBadge.textContent   = toVal;
            coverageRangeDisp.style.display = 'block';

            const span = (toVal - fromVal) + 1;
            yrSpanText.textContent = span + ' year' + (span !== 1 ? 's' : '') + ' of coverage';
            yrSpanText.style.color = span >= 5 ? '#065f46' : '#b45309';

            if (span < 5 && fromVal <= toVal) {
                lguWarning.style.display = 'block';
                minToYearSpan.textContent = fromVal + 4;
            } else {
                lguWarning.style.display = 'none';
            }
        } else {
            coverageRangeDisp.style.display = 'none';
            lguWarning.style.display = 'none';
        }
        updateParticulars();
    }

    coverageFrom.addEventListener('input', updateCoverageDisplay);
    coverageTo.addEventListener('input', updateCoverageDisplay);

    // ── Particulars ───────────────────────────────────────────────────────
    function updateParticulars() {
        const gt   = graveTypeSelect.value || 'Niche';
        const from = coverageFrom.value || '—';
        const to   = coverageTo.value   || '—';
        const label = 'New ' + gt + ' (' + from + '-' + to + ')';
        particularsHidden.value  = label;
        particularsDisplay.value = label;
    }
    if (graveTypeSelect) graveTypeSelect.addEventListener('change', updateParticulars);

    document.getElementById('clearAmount').addEventListener('click', function () {
        amountInput.value = '';
    });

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
    ['block','lot','layer'].forEach(f => {
        const el = document.querySelector('input[name="'+f+'"]');
        if (el) el.addEventListener('input', updateLocationPreview);
    });

    // ── Submit ────────────────────────────────────────────────────────────
    document.getElementById('btnCreateRecord').addEventListener('click', function () {
        const form = document.getElementById('addRecordForm');
        if (!form.checkValidity()) {
            form.classList.add('was-validated');
            const first = form.querySelector(':invalid');
            if (first) { first.scrollIntoView({behavior:'smooth',block:'center'}); first.focus(); }
            return;
        }

        const fromVal = parseInt(coverageFrom.value) || 0;
        const toVal   = parseInt(coverageTo.value)   || 0;
        const span    = (toVal - fromVal) + 1;
        if (span < 5) {
            Swal.fire({ title: 'LGU Rule Violation', text: 'Minimum 5-year coverage required. Please extend the To Year to at least ' + (fromVal + 4) + '.', icon: 'error' });
            return;
        }

        const base     = parseFloat(amountInput.value) || 0;
        const gt       = graveTypeSelect.value || '—';
        const deceased = document.querySelector('input[name="deceased_name"]').value || '—';
        const bk       = document.querySelector('input[name="block"]').value || '—';
        const lt       = document.querySelector('input[name="lot"]').value   || '—';

        Swal.fire({
            title: 'Create Cemetery Record?',
            html:
                'Deceased: <strong>' + deceased + '</strong><br>' +
                'Location: Block ' + bk + ' • Lot ' + lt + '<br>' +
                'Grave Type: <strong>' + gt + '</strong><br>' +
                'Coverage: <strong>' + fromVal + '-' + toVal + '</strong> (' + span + ' years)<br>' +
                'Amount: <strong style="color:#1e40af;">' + fmt(base) + '</strong><br>' +
                'Status: <strong style="color:#065f46;">✅ Confirmed</strong><br>' +
                '<hr><small class="text-muted">Record will appear immediately in All Records and All Payments.</small>',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: '✅ Yes, Create Record',
            cancelButtonText:  'Cancel',
            confirmButtonColor: '#198754',
            cancelButtonColor:  '#6c757d',
        }).then(result => {
            if (result.isConfirmed) {
                Swal.fire({title:'Creating record…',text:'Please wait.',allowOutsideClick:false,allowEscapeKey:false,didOpen:()=>Swal.showLoading()});
                form.submit();
            }
        });
    });

    // Init
    updateLocationPreview();
    updateCoverageDisplay();
});
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>