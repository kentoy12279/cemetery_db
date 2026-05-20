<?php
/**
 * Admin - System Settings
 * Cemetery Records and Payment Management System
 * Bayan ng Oton, Lalawigan ng Iloilo
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

// ── AJAX-ONLY HANDLERS (must run before ANY output) ──────────────────────────
// These return JSON and exit immediately.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $__ajaxSection = $_POST['section'] ?? '';

    if ($__ajaxSection === 'contact_support' || $__ajaxSection === 'st_update_status') {
        ob_clean(); // discard any accidental buffered output
        header('Content-Type: application/json; charset=utf-8');
        global $db;

        // ── getSetting helper (needed here before the main function definition) ──
        if (!function_exists('_cs_getSetting')) {
            function _cs_getSetting($key, $default = '') {
                global $db;
                try {
                    $db->query("SELECT setting_value FROM system_settings WHERE setting_key = :key LIMIT 1");
                    $db->bind(':key', $key);
                    $row = $db->single();
                    return $row ? $row['setting_value'] : $default;
                } catch (\Exception $e) { return $default; }
            }
        }

        if ($__ajaxSection === 'contact_support') {
            $csSubject  = sanitize($_POST['cs_subject']      ?? '');
            $csMessage  = sanitize($_POST['cs_message']      ?? '');
            $csCategory = sanitize($_POST['cs_category']     ?? 'general');
            $csSender   = sanitize($_POST['cs_sender_label'] ?? '');

            if (empty($csSubject) || empty($csMessage)) {
                echo json_encode(['success' => false, 'message' => 'Subject and message are required.']);
                exit;
            }

            $categoryLabels = [
                'general' => 'General Inquiry', 'bug' => 'Bug / System Error',
                'access'  => 'Access / Login Issue', 'payment' => 'Payment Issue',
                'record'  => 'Record / Data Issue', 'other' => 'Other',
            ];
            $categoryLabel = $categoryLabels[$csCategory] ?? ucfirst($csCategory);

            $saved = false;
            try {
                $db->query("CREATE TABLE IF NOT EXISTS support_tickets (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    user_id INT NOT NULL,
                    sender_name VARCHAR(255) NOT NULL,
                    category VARCHAR(80) NOT NULL DEFAULT 'general',
                    subject VARCHAR(255) NOT NULL,
                    message TEXT NOT NULL,
                    status ENUM('open','in_progress','resolved','closed') NOT NULL DEFAULT 'open',
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                $db->execute();
            } catch (\Throwable $e) { /* table may already exist */ }

            try {
                $db->query("INSERT INTO support_tickets (user_id, sender_name, category, subject, message)
                            VALUES (:uid, :sender, :cat, :subj, :msg)");
                $db->bind(':uid',    $_SESSION['user_id'] ?? 0);
                $db->bind(':sender', $csSender);
                $db->bind(':cat',    $csCategory);
                $db->bind(':subj',   $csSubject);
                $db->bind(':msg',    $csMessage);
                $db->execute();
                $saved = true;
            } catch (\Throwable $e) { $saved = false; }

            // Also notify admin via email if SMTP configured
            $emailSent = false;
            $adminEmail = _cs_getSetting('office_email', defined('ADMIN_EMAIL') ? ADMIN_EMAIL : '');
            if (!empty($adminEmail) && function_exists('sendEmail')) {
                $emailBody = '<h3>📬 New Support Ticket</h3>
                    <table style="border-collapse:collapse;width:100%;font-size:14px;">
                        <tr><td style="padding:6px 12px;font-weight:600;background:#f8fafc;width:130px;">From</td><td style="padding:6px 12px;">' . htmlspecialchars($csSender) . '</td></tr>
                        <tr><td style="padding:6px 12px;font-weight:600;background:#f8fafc;">Category</td><td style="padding:6px 12px;">' . htmlspecialchars($categoryLabel) . '</td></tr>
                        <tr><td style="padding:6px 12px;font-weight:600;background:#f8fafc;">Subject</td><td style="padding:6px 12px;">' . htmlspecialchars($csSubject) . '</td></tr>
                        <tr><td style="padding:6px 12px;font-weight:600;background:#f8fafc;vertical-align:top;">Message</td><td style="padding:6px 12px;">' . nl2br(htmlspecialchars($csMessage)) . '</td></tr>
                        <tr><td style="padding:6px 12px;font-weight:600;background:#f8fafc;">Submitted</td><td style="padding:6px 12px;">' . date('F j, Y g:i A') . '</td></tr>
                    </table>';
                try { $emailSent = sendEmail($adminEmail, '[Support] ' . $csSubject, $emailBody); } catch (\Throwable $e) {}
            }

            if (function_exists('logAudit')) {
                logAudit($_SESSION['user_id'] ?? 0, 'contact_support', 'Submitted support ticket: ' . $csSubject);
            }

            echo json_encode($saved || $emailSent
                ? ['success' => true,  'message' => 'Your message has been sent. The admin will get back to you soon.']
                : ['success' => false, 'message' => 'Failed to save your ticket. Please try again or contact admin directly.']
            );
            exit;
        }

        if ($__ajaxSection === 'st_update_status') {
            $ticketId  = (int)($_POST['ticket_id'] ?? 0);
            $newStatus = sanitize($_POST['status'] ?? 'open');
            $allowed   = ['open', 'in_progress', 'resolved', 'closed'];
            if (!$ticketId || !in_array($newStatus, $allowed, true)) {
                echo json_encode(['success' => false, 'message' => 'Invalid parameters.']);
                exit;
            }
            try {
                $db->query("UPDATE support_tickets SET status = :status, updated_at = NOW() WHERE id = :id");
                $db->bind(':status', $newStatus);
                $db->bind(':id',     $ticketId);
                $db->execute();
                if (function_exists('logAudit')) {
                    logAudit($_SESSION['user_id'] ?? 0, 'update_ticket_status', "Ticket #{$ticketId} → {$newStatus}");
                }
                echo json_encode(['success' => true]);
            } catch (\Throwable $e) {
                echo json_encode(['success' => false, 'message' => 'DB error: ' . $e->getMessage()]);
            }
            exit;
        }
    }
}
// ── END AJAX-ONLY HANDLERS ────────────────────────────────────────────────────

$pageTitle = 'System Settings';
global $db;

$error   = '';
$success = '';
$messageType = 'success';

// ── LOAD CURRENT SETTINGS ─────────────────────────────────────────────────────
function getSetting($key, $default = '') {
    global $db;
    try {
        $db->query("SELECT setting_value FROM system_settings WHERE setting_key = :key LIMIT 1");
        $db->bind(':key', $key);
        $row = $db->single();
        return $row ? $row['setting_value'] : $default;
    } catch (Exception $e) {
        return $default;
    }
}

function saveSetting($key, $value) {
    global $db;
    $db->query("INSERT INTO system_settings (setting_key, setting_value, updated_at)
                VALUES (:key, :val, NOW())
                ON DUPLICATE KEY UPDATE setting_value = :val2, updated_at = NOW()");
    $db->bind(':key',  $key);
    $db->bind(':val',  $value);
    $db->bind(':val2', $value);
    return $db->execute();
}

// ── HANDLE SAVE ───────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $section = $_POST['section'] ?? '';

    if ($section === 'general') {
        saveSetting('site_name',         sanitize($_POST['site_name'] ?? ''));
        saveSetting('lgu_name',          sanitize($_POST['lgu_name'] ?? ''));
        saveSetting('office_address',    sanitize($_POST['office_address'] ?? ''));
        saveSetting('office_phone',      sanitize($_POST['office_phone'] ?? ''));
        saveSetting('office_email',      sanitize($_POST['office_email'] ?? ''));
        saveSetting('site_url',          sanitize($_POST['site_url'] ?? ''));
        logAudit($_SESSION['user_id'], 'update_settings', 'Updated general settings');
        $success = '✅ General settings saved successfully.';
    }

    if ($section === 'payment') {
        saveSetting('default_maintenance_fee', floatval($_POST['default_maintenance_fee'] ?? 500));
        saveSetting('payment_due_days',        (int)($_POST['payment_due_days'] ?? 365));
        saveSetting('reminder_lead_days',      (int)($_POST['reminder_lead_days'] ?? 7));
        saveSetting('penalty_rate',            floatval($_POST['penalty_rate'] ?? 25));
        saveSetting('pullout_years',           (int)($_POST['pullout_years'] ?? 5));
        saveSetting('allow_partial_maintenance', isset($_POST['allow_partial_maintenance']) ? '1' : '0');
        logAudit($_SESSION['user_id'], 'update_settings', 'Updated payment settings');
        $success = '✅ Payment settings saved successfully.';
    }

    if ($section === 'email') {
        saveSetting('smtp_host',      sanitize($_POST['smtp_host'] ?? ''));
        saveSetting('smtp_port',      (int)($_POST['smtp_port'] ?? 587));
        saveSetting('smtp_username',  sanitize($_POST['smtp_username'] ?? ''));
        saveSetting('smtp_from_name', sanitize($_POST['smtp_from_name'] ?? ''));
        saveSetting('smtp_encryption', sanitize($_POST['smtp_encryption'] ?? 'tls'));
        if (!empty($_POST['smtp_password'])) {
            saveSetting('smtp_password', $_POST['smtp_password']);
        }
        logAudit($_SESSION['user_id'], 'update_settings', 'Updated email/SMTP settings');
        $success = '✅ Email settings saved successfully.';
    }

    if ($section === 'reminder') {
        saveSetting('auto_reminder_enabled', isset($_POST['auto_reminder_enabled']) ? '1' : '0');
        saveSetting('reminder_frequency',   sanitize($_POST['reminder_frequency'] ?? 'monthly'));
        saveSetting('reminder_lead_days',   (int)($_POST['reminder_lead_days'] ?? 7));
        saveSetting('due_alert_days',       (int)($_POST['due_alert_days'] ?? 7));
        logAudit($_SESSION['user_id'], 'update_settings', 'Updated reminder settings');
        $success = '✅ Reminder settings saved successfully.';
    }

    if ($section === 'test_email') {
        $testEmail = sanitize($_POST['test_email'] ?? '');
        if (!empty($testEmail) && filter_var($testEmail, FILTER_VALIDATE_EMAIL)) {
            $subject = 'Test Email — ' . getSetting('site_name', SITE_NAME);
            $body = '<p>This is a test email from the Cemetery Records Management System.</p>
                     <p>If you received this, your email configuration is working correctly.</p>
                     <p><small>Sent: ' . date('F j, Y g:i A') . '</small></p>';
            $sent = sendEmail($testEmail, $subject, $body);
            $success = $sent ? "✅ Test email sent to <strong>{$testEmail}</strong>." : '❌ Failed to send test email. Check SMTP settings.';
            $messageType = $sent ? 'success' : 'danger';
        } else {
            $error = '⚠️ Please enter a valid email address.';
        }
    }
}

// ── LOAD ALL SETTINGS ─────────────────────────────────────────────────────────
$s = [
    'site_name'                  => getSetting('site_name',  defined('SITE_NAME') ? SITE_NAME : 'Cemetery Records Management System'),
    'lgu_name'                   => getSetting('lgu_name',   'Bayan ng Oton, Lalawigan ng Iloilo'),
    'office_address'             => getSetting('office_address', ''),
    'office_phone'               => getSetting('office_phone', defined('OFFICE_PHONE') ? OFFICE_PHONE : ''),
    'office_email'               => getSetting('office_email', defined('ADMIN_EMAIL') ? ADMIN_EMAIL : ''),
    'site_url'                   => getSetting('site_url',   defined('SITE_URL') ? SITE_URL : ''),
    'default_maintenance_fee'    => getSetting('default_maintenance_fee', defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500),
    'payment_due_days'           => getSetting('payment_due_days', defined('PAYMENT_DUE_DAYS') ? PAYMENT_DUE_DAYS : 365),
    'reminder_lead_days'         => getSetting('reminder_lead_days', 7),
    'due_alert_days'             => getSetting('due_alert_days', 7),
    'penalty_rate'               => getSetting('penalty_rate', 25),
    'pullout_years'              => getSetting('pullout_years', 5),
    'allow_partial_maintenance'  => getSetting('allow_partial_maintenance', '1'),
    'smtp_host'                  => getSetting('smtp_host',      defined('SMTP_HOST') ? SMTP_HOST : ''),
    'smtp_port'                  => getSetting('smtp_port',      defined('SMTP_PORT') ? SMTP_PORT : 587),
    'smtp_username'              => getSetting('smtp_username',  defined('SMTP_USERNAME') ? SMTP_USERNAME : ''),
    'smtp_from_name'             => getSetting('smtp_from_name', defined('SMTP_FROM_NAME') ? SMTP_FROM_NAME : ''),
    'smtp_encryption'            => getSetting('smtp_encryption', 'tls'),
    'auto_reminder_enabled'      => getSetting('auto_reminder_enabled', '1'),
    'reminder_frequency'         => getSetting('reminder_frequency', 'monthly'),
];
?>
<?php include_once __DIR__ . '/../templates/header.php'; ?>

<style>
/* ── SETTINGS HEADER ────────────────────────────────────────────────────── */
.settings-header {
    background: linear-gradient(135deg, #0f172a 0%, #1e3a5f 60%, #0c4a6e 100%);
    border-radius: 16px; padding: 1.5rem 2rem; margin-bottom: 1.5rem; color: #fff;
    position: relative; overflow: hidden;
    box-shadow: 0 6px 20px rgba(15,23,42,.2);
}
.settings-header::before {
    content:''; position:absolute; inset:0;
    background:url("data:image/svg+xml,%3Csvg width='60' height='60' viewBox='0 0 60 60' xmlns='http://www.w3.org/2000/svg'%3E%3Cg fill='%23ffffff' fill-opacity='0.03'%3E%3Cpath d='M36 34v-4h-2v4h-4v2h4v4h2v-4h4v-2h-4zm0-30V0h-2v4h-4v2h4v4h2V6h4V4h-4zM6 34v-4H4v4H0v2h4v4h2v-4h4v-2H6zM6 4V0H4v4H0v2h4v4h2V6h4V4H6z'/%3E%3C/g%3E%3C/svg%3E");
    pointer-events: none;
}
.settings-header h2 { color:#fff; margin:0; font-size:1.45rem; font-weight:800; position:relative; }
.settings-header p  { color:rgba(255,255,255,.7); margin:.25rem 0 0; font-size:.84rem; position:relative; }

/* ── NAV TABS ──────────────────────────────────────────────────────────── */
.settings-nav { display:flex; gap:.5rem; flex-wrap:wrap; margin-bottom:1.5rem; }
.settings-nav .nav-tab {
    padding:.5rem 1.2rem; border-radius:10px; font-size:.84rem; font-weight:600;
    border:1.5px solid #e2e8f0; cursor:pointer; transition:all .15s;
    background:#fff; color:#475569; text-decoration:none;
    display:inline-flex; align-items:center; gap:.4rem;
}
.settings-nav .nav-tab.active,
.settings-nav .nav-tab:hover { background:#0c4a6e; color:#fff; border-color:#0c4a6e; }

/* ── SECTION CARDS ──────────────────────────────────────────────────────── */
.section-card {
    background:#fff; border-radius:14px; border:1px solid #e2e8f0;
    padding:1.75rem; margin-bottom:1.25rem;
    box-shadow:0 2px 10px rgba(0,0,0,.05);
    display:none;
}
.section-card.active { display:block; }
.section-card h5 {
    font-size:1rem; font-weight:800; color:#1e293b;
    margin-bottom:1.25rem; padding-bottom:.75rem;
    border-bottom:2px solid #f1f5f9;
    display:flex; align-items:center; gap:.5rem;
}

/* ── FORM ELEMENTS ─────────────────────────────────────────────────────── */
.form-label { font-weight:600; font-size:.85rem; color:#374151 !important; }
.form-text  { font-size:.76rem; color:#64748b; }
.form-control, .form-select {
    border-radius:9px; border:1.5px solid #e2e8f0; font-size:.87rem;
    color:#1e293b !important; background:#fff !important;
    transition:border-color .15s, box-shadow .15s;
}
.form-control:focus, .form-select:focus {
    border-color:#0c4a6e; box-shadow:0 0 0 3px rgba(12,74,110,.12);
}
.input-group-text { background:#f8fafc; border-color:#e2e8f0; font-size:.87rem; color:#475569; }

/* ── LGU RULES INFO BOX ────────────────────────────────────────────────── */
.lgu-rules-box {
    background:linear-gradient(135deg,#f0f9ff,#e0f2fe);
    border:1px solid #bae6fd; border-radius:12px;
    padding:1.1rem 1.4rem; margin-bottom:1.25rem;
}
.lgu-rules-box h6 { color:#0c4a6e; font-weight:800; font-size:.85rem; margin-bottom:.6rem; }
.rule-item { display:flex; align-items:flex-start; gap:.5rem; margin-bottom:.4rem; font-size:.82rem; color:#374151; }
.rule-dot  { width:8px; height:8px; border-radius:50%; flex-shrink:0; margin-top:4px; }

/* ── SUBMIT BUTTONS ─────────────────────────────────────────────────────── */
.btn-save-general  { background:linear-gradient(135deg,#1a56db,#1e40af); border:none; }
.btn-save-payment  { background:linear-gradient(135deg,#059669,#065f46); border:none; }
.btn-save-email    { background:linear-gradient(135deg,#d97706,#b45309); border:none; }
.btn-save-reminder { background:linear-gradient(135deg,#dc2626,#991b1b); border:none; }
.btn-save-general:hover,.btn-save-payment:hover,.btn-save-email:hover,.btn-save-reminder:hover { opacity:.9; }

/* Global fixes */
.container-fluid, .card, table td, table th { color:#1e293b; }
.navbar, .navbar * { color:#000 !important; }
</style>

<div class="container-fluid px-4">

<!-- Header -->
<div class="settings-header d-flex justify-content-between align-items-center mt-3 flex-wrap gap-3">
    <div>
        <h2><i class="bi bi-gear-fill me-2"></i>System Settings</h2>
        <p>Configure system behavior, LGU payment rules, email/SMTP, and reminder engine</p>
    </div>
    <a href="dashboard.php" class="btn btn-light btn-sm fw-bold" style="position:relative;">
        <i class="bi bi-speedometer2 me-1"></i>Dashboard
    </a>
</div>

<!-- Alerts -->
<?php if (!empty($success)): ?>
<div class="alert alert-<?= $messageType ?> alert-dismissible fade show shadow-sm" style="border-radius:10px;">
    <i class="bi bi-check-circle-fill me-2"></i><?= $success ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>
<?php if (!empty($error)): ?>
<div class="alert alert-danger alert-dismissible fade show shadow-sm" style="border-radius:10px;">
    <i class="bi bi-exclamation-triangle me-2"></i><?= $error ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<!-- Navigation Tabs -->
<div class="settings-nav">
    <a class="nav-tab active" data-section="general" href="#">
        <i class="bi bi-building"></i>General
    </a>
    <a class="nav-tab" data-section="payment" href="#">
        <i class="bi bi-cash-stack"></i>Payment Rules
    </a>
    <a class="nav-tab" data-section="email" href="#">
        <i class="bi bi-envelope"></i>Email / SMTP
    </a>
    <a class="nav-tab" data-section="reminder" href="#">
        <i class="bi bi-bell"></i>Notification Engine
    </a>
    <a class="nav-tab" data-section="support" href="#">
        <i class="bi bi-headset"></i>Support Tickets
    </a>
</div>

<!-- ── GENERAL SETTINGS ────────────────────────────────────────────────────── -->
<div class="section-card active" id="section-general">
    <h5><i class="bi bi-building text-primary"></i>General / Organization Settings</h5>
    <form method="POST">
        <input type="hidden" name="section" value="general">
        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label">System Name</label>
                <input type="text" class="form-control" name="site_name" value="<?= htmlspecialchars($s['site_name']) ?>" required>
            </div>
            <div class="col-md-6">
                <label class="form-label">LGU / Organization Name</label>
                <input type="text" class="form-control" name="lgu_name" value="<?= htmlspecialchars($s['lgu_name']) ?>">
            </div>
            <div class="col-md-12">
                <label class="form-label">Office Address</label>
                <input type="text" class="form-control" name="office_address" value="<?= htmlspecialchars($s['office_address']) ?>" placeholder="Bayan ng Oton, Iloilo…">
            </div>
            <div class="col-md-6">
                <label class="form-label">Office Phone</label>
                <input type="text" class="form-control" name="office_phone" value="<?= htmlspecialchars($s['office_phone']) ?>" placeholder="+63…">
            </div>
            <div class="col-md-6">
                <label class="form-label">Office Email</label>
                <input type="email" class="form-control" name="office_email" value="<?= htmlspecialchars($s['office_email']) ?>">
            </div>
            <div class="col-md-12">
                <label class="form-label">Site URL</label>
                <input type="url" class="form-control" name="site_url" value="<?= htmlspecialchars($s['site_url']) ?>" placeholder="https://…">
                <div class="form-text">Used for links in emails and receipts.</div>
            </div>
        </div>
        <div class="d-flex justify-content-end mt-3">
            <button type="submit" class="btn text-white fw-bold btn-save-general px-4">
                <i class="bi bi-save me-1"></i>Save General Settings
            </button>
        </div>
    </form>
</div>

<!-- ── PAYMENT SETTINGS ───────────────────────────────────────────────────── -->
<div class="section-card" id="section-payment">
    <h5><i class="bi bi-cash-stack text-success"></i>Payment Rules & LGU Fees</h5>

    <div class="lgu-rules-box">
        <h6><i class="bi bi-info-circle me-2"></i>LGU Payment Status Rules (Bayan ng Oton)</h6>
        <div class="rule-item"><span class="rule-dot" style="background:#22c55e;"></span><span>🟢 <strong>ACTIVE</strong> — Payments up to date. No overdue balance. No action required.</span></div>
        <div class="rule-item"><span class="rule-dot" style="background:#eab308;"></span><span>🟡 <strong>DUE</strong> — Payment due within <strong>7 days</strong>. System sends reminder automatically.</span></div>
        <div class="rule-item"><span class="rule-dot" style="background:#ef4444;"></span><span>🔴 <strong>DELINQUENT</strong> — Payment past due date. <strong>25% penalty</strong> applied to original amount.</span></div>
        <div class="rule-item"><span class="rule-dot" style="background:#1e1b4b;"></span><span>⚫ <strong>PULL-OUT</strong> — Unpaid for <strong>5+ years</strong>. Immediate action required.</span></div>
    </div>

    <form method="POST">
        <input type="hidden" name="section" value="payment">
        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label">Default Maintenance Fee (₱)</label>
                <div class="input-group">
                    <span class="input-group-text">₱</span>
                    <input type="number" step="0.01" min="0" class="form-control" name="default_maintenance_fee"
                        value="<?= htmlspecialchars($s['default_maintenance_fee']) ?>">
                </div>
                <div class="form-text">Applied when no specific maintenance fee is set per record.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label">Payment Due Period (days)</label>
                <input type="number" min="1" class="form-control" name="payment_due_days"
                    value="<?= htmlspecialchars($s['payment_due_days']) ?>">
                <div class="form-text">Days from payment date until next payment is due (default: 365).</div>
            </div>
            <div class="col-md-4">
                <label class="form-label">Penalty Rate (%)</label>
                <div class="input-group">
                    <input type="number" step="0.1" min="0" max="100" class="form-control" name="penalty_rate"
                        value="<?= htmlspecialchars($s['penalty_rate']) ?>">
                    <span class="input-group-text">%</span>
                </div>
                <div class="form-text">Penalty applied to overdue payments (LGU default: 25%).</div>
            </div>
            <div class="col-md-4">
                <label class="form-label">Due Alert Days</label>
                <div class="input-group">
                    <input type="number" min="1" class="form-control" name="reminder_lead_days"
                        value="<?= htmlspecialchars($s['reminder_lead_days']) ?>">
                    <span class="input-group-text">days</span>
                </div>
                <div class="form-text">Send reminder when payment is due within N days (LGU default: 7).</div>
            </div>
            <div class="col-md-4">
                <label class="form-label">Pull-Out Threshold (years)</label>
                <div class="input-group">
                    <input type="number" min="1" class="form-control" name="pullout_years"
                        value="<?= htmlspecialchars($s['pullout_years']) ?>">
                    <span class="input-group-text">yrs</span>
                </div>
                <div class="form-text">Years of non-payment to trigger PULL-OUT status (LGU default: 5).</div>
            </div>
            <div class="col-12">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="allow_partial_maintenance"
                        id="partialCheck" value="1"
                        <?= $s['allow_partial_maintenance'] === '1' ? 'checked' : '' ?>>
                    <label class="form-check-label fw-bold" for="partialCheck">
                        Allow partial payments for Maintenance Fee
                    </label>
                    <div class="form-text">When enabled, payers can pay any amount toward their maintenance balance.</div>
                </div>
            </div>
        </div>
        <div class="d-flex justify-content-end mt-3">
            <button type="submit" class="btn text-white fw-bold btn-save-payment px-4">
                <i class="bi bi-save me-1"></i>Save Payment Settings
            </button>
        </div>
    </form>
</div>

<!-- ── EMAIL / SMTP SETTINGS ─────────────────────────────────────────────── -->
<div class="section-card" id="section-email">
    <h5><i class="bi bi-envelope text-warning"></i>Email / SMTP Configuration</h5>
    <div class="alert alert-info" style="font-size:.83rem;border-radius:10px;">
        <i class="bi bi-info-circle me-1"></i>
        Configure SMTP to enable email reminders and payment notifications.
        These values override what's in your <code>config/constants.php</code>.
    </div>
    <form method="POST">
        <input type="hidden" name="section" value="email">
        <div class="row g-3">
            <div class="col-md-8">
                <label class="form-label">SMTP Host</label>
                <input type="text" class="form-control" name="smtp_host"
                    value="<?= htmlspecialchars($s['smtp_host']) ?>" placeholder="smtp.gmail.com">
            </div>
            <div class="col-md-4">
                <label class="form-label">SMTP Port</label>
                <input type="number" class="form-control" name="smtp_port"
                    value="<?= htmlspecialchars($s['smtp_port']) ?>" placeholder="587">
            </div>
            <div class="col-md-6">
                <label class="form-label">SMTP Username / Email</label>
                <input type="text" class="form-control" name="smtp_username"
                    value="<?= htmlspecialchars($s['smtp_username']) ?>" placeholder="your@email.com">
            </div>
            <div class="col-md-6">
                <label class="form-label">SMTP Password</label>
                <input type="password" class="form-control" name="smtp_password"
                    placeholder="Leave blank to keep current">
                <div class="form-text">Only fill this to change the saved password.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label">From Name</label>
                <input type="text" class="form-control" name="smtp_from_name"
                    value="<?= htmlspecialchars($s['smtp_from_name']) ?>" placeholder="LGU Cemetery Office">
            </div>
            <div class="col-md-6">
                <label class="form-label">Encryption</label>
                <select class="form-select" name="smtp_encryption">
                    <option value="tls"  <?= $s['smtp_encryption']==='tls'  ? 'selected':'' ?>>TLS (port 587)</option>
                    <option value="ssl"  <?= $s['smtp_encryption']==='ssl'  ? 'selected':'' ?>>SSL (port 465)</option>
                    <option value="none" <?= $s['smtp_encryption']==='none' ? 'selected':'' ?>>None (port 25)</option>
                </select>
            </div>
        </div>
        <div class="d-flex justify-content-end mt-3">
            <button type="submit" class="btn text-white fw-bold btn-save-email px-4">
                <i class="bi bi-save me-1"></i>Save Email Settings
            </button>
        </div>
    </form>

    <hr class="my-4">
    <h6 class="fw-bold">📧 Send Test Email</h6>
    <p class="text-muted" style="font-size:.83rem;">Verify your SMTP configuration by sending a test email.</p>
    <form method="POST" class="d-flex gap-2 align-items-end">
        <input type="hidden" name="section" value="test_email">
        <div class="flex-fill">
            <label class="form-label">Test Recipient Email</label>
            <input type="email" class="form-control" name="test_email" placeholder="admin@example.com">
        </div>
        <button type="submit" class="btn btn-outline-primary fw-bold" style="border-radius:9px;">
            <i class="bi bi-send me-1"></i>Send Test
        </button>
    </form>
</div>

<!-- ── NOTIFICATION ENGINE SETTINGS ───────────────────────────────────────── -->
<div class="section-card" id="section-reminder">
    <h5><i class="bi bi-bell-fill text-danger"></i>Payment Notification Engine</h5>

    <div class="lgu-rules-box">
        <h6><i class="bi bi-cpu me-2"></i>How the Notification Engine Works</h6>
        <div class="rule-item"><span class="rule-dot" style="background:#eab308;"></span><span>🟡 <strong>DUE Notification</strong> — Sent when payment due date is within the configured alert days.</span></div>
        <div class="rule-item"><span class="rule-dot" style="background:#ef4444;"></span><span>🔴 <strong>DELINQUENT Notice</strong> — Sent when due date passes. Penalty (25%) calculated in email.</span></div>
        <div class="rule-item"><span class="rule-dot" style="background:#1e1b4b;"></span><span>⚫ <strong>PULL-OUT Alert</strong> — Critical alert when record is unpaid for 5+ years.</span></div>
    </div>

    <form method="POST">
        <input type="hidden" name="section" value="reminder">
        <div class="row g-3">
            <div class="col-12">
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" role="switch"
                        name="auto_reminder_enabled" id="autoReminder"
                        <?= $s['auto_reminder_enabled'] === '1' ? 'checked' : '' ?>>
                    <label class="form-check-label fw-bold" for="autoReminder">
                        Enable Automatic Email Notifications
                    </label>
                    <div class="form-text">When enabled, the system sends email notifications for due, overdue, and pull-out status payments.</div>
                </div>
            </div>
            <div class="col-md-6">
                <label class="form-label">Due Alert Threshold (days)</label>
                <div class="input-group">
                    <input type="number" min="1" class="form-control" name="due_alert_days"
                        value="<?= htmlspecialchars($s['due_alert_days'] ?? 7) ?>">
                    <span class="input-group-text">days</span>
                </div>
                <div class="form-text">Send ⚠️ DUE notification when payment is due within N days (LGU rule: 7 days).</div>
            </div>
            <div class="col-md-6">
                <label class="form-label">Reminder Lead Days</label>
                <div class="input-group">
                    <input type="number" min="1" class="form-control" name="reminder_lead_days"
                        value="<?= htmlspecialchars($s['reminder_lead_days']) ?>">
                    <span class="input-group-text">days</span>
                </div>
                <div class="form-text">Days before due date to start sending early reminders.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label">Reminder Frequency</label>
                <select class="form-select" name="reminder_frequency">
                    <option value="daily"   <?= $s['reminder_frequency']==='daily'   ? 'selected':'' ?>>Daily</option>
                    <option value="weekly"  <?= $s['reminder_frequency']==='weekly'  ? 'selected':'' ?>>Weekly</option>
                    <option value="monthly" <?= $s['reminder_frequency']==='monthly' ? 'selected':'' ?>>Monthly</option>
                </select>
                <div class="form-text">How often automatic notifications are sent (requires cron job).</div>
            </div>
        </div>
        <div class="alert alert-light border mt-3" style="font-size:.82rem;border-radius:10px;">
            <i class="bi bi-terminal me-2"></i>
            To automate notifications, add this cron job to your server:<br>
            <code>0 8 * * * php <?= htmlspecialchars(dirname(__DIR__)) ?>/cron/send_reminders.php</code>
        </div>
        <div class="d-flex justify-content-end mt-3">
            <button type="submit" class="btn text-white fw-bold btn-save-reminder px-4">
                <i class="bi bi-save me-1"></i>Save Notification Settings
            </button>
        </div>
    </form>
</div>

<!-- ── SUPPORT TICKETS ────────────────────────────────────────────────────── -->
<div class="section-card" id="section-support">
    <h5><i class="bi bi-headset text-primary"></i>Support Tickets</h5>
    <p style="font-size:.84rem;color:#64748b;margin-bottom:1.25rem;">
        Messages submitted via the <strong>Contact Support</strong> button in the sidebar.
    </p>
    <?php
    // Load support tickets
    $tickets = [];
    try {
        $db->query("SELECT * FROM support_tickets ORDER BY created_at DESC LIMIT 100");
        $tickets = $db->resultSet() ?: [];
    } catch (\Throwable $_stEx) {
        $tickets = [];
    }

    $statusColors = [
        'open'        => ['bg' => '#dbeafe', 'color' => '#1d4ed8', 'label' => 'Open'],
        'in_progress' => ['bg' => '#fef9c3', 'color' => '#a16207', 'label' => 'In Progress'],
        'resolved'    => ['bg' => '#dcfce7', 'color' => '#166534', 'label' => 'Resolved'],
        'closed'      => ['bg' => '#f1f5f9', 'color' => '#64748b', 'label' => 'Closed'],
    ];
    $categoryLabels = [
        'general' => 'General Inquiry',
        'bug'     => '🐛 Bug / Error',
        'access'  => '🔑 Access Issue',
        'payment' => '💳 Payment',
        'record'  => '📄 Record / Data',
        'other'   => 'Other',
    ];
    ?>
    <?php if (empty($tickets)): ?>
    <div style="text-align:center;padding:2.5rem 1rem;color:#94a3b8;">
        <i class="bi bi-inbox" style="font-size:2.5rem;display:block;margin-bottom:.75rem;"></i>
        <p style="font-size:.85rem;margin:0;">No support tickets yet.</p>
    </div>
    <?php else: ?>
    <div style="overflow-x:auto;">
    <table style="width:100%;border-collapse:collapse;font-size:.82rem;">
        <thead>
            <tr style="border-bottom:2px solid #f1f5f9;text-align:left;">
                <th style="padding:.55rem .8rem;color:#64748b;font-weight:700;white-space:nowrap;">#</th>
                <th style="padding:.55rem .8rem;color:#64748b;font-weight:700;white-space:nowrap;">From</th>
                <th style="padding:.55rem .8rem;color:#64748b;font-weight:700;white-space:nowrap;">Category</th>
                <th style="padding:.55rem .8rem;color:#64748b;font-weight:700;">Subject / Message</th>
                <th style="padding:.55rem .8rem;color:#64748b;font-weight:700;white-space:nowrap;">Status</th>
                <th style="padding:.55rem .8rem;color:#64748b;font-weight:700;white-space:nowrap;">Date</th>
                <th style="padding:.55rem .8rem;color:#64748b;font-weight:700;white-space:nowrap;">Action</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($tickets as $tk):
            $st = $statusColors[$tk['status']] ?? $statusColors['open'];
            $cat = $categoryLabels[$tk['category']] ?? ucfirst($tk['category']);
        ?>
            <tr style="border-bottom:1px solid #f8fafc;vertical-align:top;" id="stRow<?= (int)$tk['id'] ?>">
                <td style="padding:.6rem .8rem;color:#94a3b8;">#<?= (int)$tk['id'] ?></td>
                <td style="padding:.6rem .8rem;white-space:nowrap;">
                    <span style="font-weight:600;color:#1e293b;"><?= htmlspecialchars($tk['sender_name']) ?></span>
                </td>
                <td style="padding:.6rem .8rem;white-space:nowrap;color:#475569;"><?= htmlspecialchars($cat) ?></td>
                <td style="padding:.6rem .8rem;">
                    <div style="font-weight:600;color:#1e293b;margin-bottom:2px;"><?= htmlspecialchars($tk['subject']) ?></div>
                    <div style="color:#64748b;font-size:.78rem;line-height:1.4;max-width:340px;overflow:hidden;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;"><?= htmlspecialchars($tk['message']) ?></div>
                </td>
                <td style="padding:.6rem .8rem;">
                    <span style="background:<?= $st['bg'] ?>;color:<?= $st['color'] ?>;border-radius:20px;padding:2px 10px;font-size:.72rem;font-weight:700;white-space:nowrap;">
                        <?= $st['label'] ?>
                    </span>
                </td>
                <td style="padding:.6rem .8rem;white-space:nowrap;color:#64748b;">
                    <?= date('M j, Y', strtotime($tk['created_at'])) ?><br>
                    <span style="font-size:.72rem;"><?= date('g:i A', strtotime($tk['created_at'])) ?></span>
                </td>
                <td style="padding:.6rem .8rem;">
                    <select onchange="stUpdateStatus(<?= (int)$tk['id'] ?>, this.value, this)"
                        style="border-radius:7px;border:1.5px solid #e2e8f0;font-size:.75rem;padding:3px 8px;color:#1e293b;background:#fff;cursor:pointer;font-family:inherit;">
                        <option value="open"        <?= $tk['status']==='open'        ? 'selected':'' ?>>Open</option>
                        <option value="in_progress" <?= $tk['status']==='in_progress' ? 'selected':'' ?>>In Progress</option>
                        <option value="resolved"    <?= $tk['status']==='resolved'    ? 'selected':'' ?>>Resolved</option>
                        <option value="closed"      <?= $tk['status']==='closed'      ? 'selected':'' ?>>Closed</option>
                    </select>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
</div>

</div><!-- /container -->

<script>
/* Support Ticket — inline status update */
function stUpdateStatus(id, newStatus, selectEl) {
    selectEl.disabled = true;
    var formData = new FormData();
    formData.append('section',   'st_update_status');
    formData.append('ticket_id', id);
    formData.append('status',    newStatus);
    fetch(window.location.pathname, { method: 'POST', body: formData, credentials: 'same-origin' })
        .then(function(r) { return r.json(); })
        .then(function(d) {
            selectEl.disabled = false;
            if (!d.success) { alert('Could not update status.'); }
        })
        .catch(function() { selectEl.disabled = false; alert('Network error.'); });
}
</script>
<script>
document.querySelectorAll('.nav-tab').forEach(tab => {
    tab.addEventListener('click', function(e) {
        e.preventDefault();
        const sectionId = 'section-' + this.dataset.section;
        document.querySelectorAll('.nav-tab').forEach(t => t.classList.remove('active'));
        document.querySelectorAll('.section-card').forEach(s => s.classList.remove('active'));
        this.classList.add('active');
        document.getElementById(sectionId)?.classList.add('active');
    });
});
</script>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>