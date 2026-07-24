<?php
/**
 * Admin - System Settings
 * Cemetery Records & Payment Management System
 *
 * ══════════════════════════════════════════════════════════════════════
 * This page centralizes the values that records.php and
 * payments_history.php currently hard-code as LGU_* constants and
 * literal arrays ($paymentTypes, SITE_NAME, etc). Settings are stored
 * as simple key/value rows in `system_settings` so they can be changed
 * without editing code.
 *
 * IMPORTANT — to make records.php / payments_history.php actually use
 * these values, replace their `define('LGU_...', N)` blocks and the
 * hard-coded `$paymentTypes = [...]` array with calls to getSetting(),
 * e.g.:
 *     define('LGU_NICHE_5YR_YEARS', (int)getSetting('niche_5yr_years', 5));
 *     $paymentTypes = getSettingList('payment_types', ['New Niche','Maintenance Fee','Exhume']);
 * Until that swap is made, this page only edits the stored values —
 * it does not change the currently-hard-coded behavior of those pages.
 * ══════════════════════════════════════════════════════════════════════
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'System Settings';
global $db;

// ══════════════════════════════════════════════════════════════════════
// DB MIGRATION — settings key/value store (idempotent)
// ══════════════════════════════════════════════════════════════════════
try {
    $db->query("
        CREATE TABLE IF NOT EXISTS system_settings (
            setting_key   VARCHAR(100) NOT NULL PRIMARY KEY,
            setting_value LONGTEXT     NULL,
            updated_at    DATETIME     NULL DEFAULT NULL,
            updated_by    VARCHAR(150) NULL DEFAULT NULL
        )
    ");
    $db->execute();
} catch (\Throwable $e) { /* silently skip */ }

// ══════════════════════════════════════════════════════════════════════
// DEFAULTS — mirrors the LGU_* constants / literals in records.php
// and payments_history.php
// ══════════════════════════════════════════════════════════════════════
$SETTINGS_DEFAULTS = [
    // Organization / Site
    'site_name'                 => 'Cemetery Records & Payment Management System',
    'site_address'               => '',
    'site_contact_email'         => '',
    'site_contact_phone'         => '',
    'site_logo_url'              => '',

    // LGU Monitoring Policy (years)
    'niche_5yr_years'            => '5',
    'annual_notify_years'        => '1',
    'annual_warning_years'       => '2',
    'annual_overdue_years'       => '3',
    'no_penalty_policy'          => '1', // 1 = enforced, always on per LGU Rule 3

    // Payment particulars (comma-separated, order preserved)
    'payment_types'              => 'New Niche,Maintenance Fee,Exhume',

    // Email / Reminders
    'enable_email_reminders'     => '1',
    'reminder_from_name'         => 'Cemetery Records Office',
    'reminder_signature'         => '',
    'reminder_notification_subject' => 'Reminder: Annual Payment Due — {record_code}',
    'reminder_warning_subject'      => 'Warning: Annual Payment 2 Years Unpaid — {record_code}',
    'reminder_overdue_subject'      => 'URGENT: Annual Payment Overdue (Year 3) — {record_code}',

    // Records list behavior
    'records_per_page'           => '25',
];

// ══════════════════════════════════════════════════════════════════════
// SETTINGS HELPERS
// ══════════════════════════════════════════════════════════════════════
if (!function_exists('getAllSettingsRaw')) {
    function getAllSettingsRaw(): array {
        global $db;
        $out = [];
        try {
            $db->query("SELECT setting_key, setting_value FROM system_settings");
            foreach ($db->resultSet() ?: [] as $row) {
                $out[$row['setting_key']] = $row['setting_value'];
            }
        } catch (\Throwable $e) { /* ignore */ }
        return $out;
    }
}

if (!function_exists('getSetting')) {
    function getSetting(string $key, $default = null) {
        static $cache = null;
        if ($cache === null) $cache = getAllSettingsRaw();
        return array_key_exists($key, $cache) ? $cache[$key] : $default;
    }
}

if (!function_exists('getSettingList')) {
    function getSettingList(string $key, array $default = []): array {
        $raw = getSetting($key, null);
        if ($raw === null || trim($raw) === '') return $default;
        return array_values(array_filter(array_map('trim', explode(',', $raw)), fn($v) => $v !== ''));
    }
}

if (!function_exists('setSetting')) {
    function setSetting(string $key, string $value, string $updatedBy = ''): bool {
        global $db;
        $db->query("
            INSERT INTO system_settings (setting_key, setting_value, updated_at, updated_by)
            VALUES (:k, :v, NOW(), :u)
            ON DUPLICATE KEY UPDATE setting_value = :v2, updated_at = NOW(), updated_by = :u2
        ");
        $db->bind(':k',  $key);
        $db->bind(':v',  $value);
        $db->bind(':u',  $updatedBy);
        $db->bind(':v2', $value);
        $db->bind(':u2', $updatedBy);
        return $db->execute();
    }
}

// ── Seed defaults on first run (does not overwrite existing rows) ──────
$existing = getAllSettingsRaw();
foreach ($SETTINGS_DEFAULTS as $k => $v) {
    if (!array_key_exists($k, $existing)) {
        $db->query("INSERT IGNORE INTO system_settings (setting_key, setting_value, updated_at) VALUES (:k, :v, NOW())");
        $db->bind(':k', $k);
        $db->bind(':v', $v);
        $db->execute();
    }
}

$actorName = $_SESSION['user_name'] ?? $_SESSION['user_email'] ?? 'Admin';

// ══════════════════════════════════════════════════════════════════════
// POST HANDLER
// ══════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = sanitize($_POST['action']);

    // ── Save Organization Info ──
    if ($action === 'save_org') {
        setSetting('site_name',         sanitize($_POST['site_name'] ?? ''),         $actorName);
        setSetting('site_address',      sanitize($_POST['site_address'] ?? ''),      $actorName);
        setSetting('site_contact_email',sanitize($_POST['site_contact_email'] ?? ''),$actorName);
        setSetting('site_contact_phone',sanitize($_POST['site_contact_phone'] ?? ''),$actorName);
        setSetting('site_logo_url',     sanitize($_POST['site_logo_url'] ?? ''),     $actorName);
        logAudit(getCurrentUserId(), 'settings_update', 'Organization info updated.');
        setFlashMessage('success', '✅ Organization info saved.');
        header('Location: settings.php?section=org&status=saved'); exit;
    }

    // ── Save LGU Monitoring Policy ──
    elseif ($action === 'save_lgu') {
        $niche    = max(1, (int)($_POST['niche_5yr_years']      ?? 5));
        $notify   = max(1, (int)($_POST['annual_notify_years']  ?? 1));
        $warning  = max(1, (int)($_POST['annual_warning_years'] ?? 2));
        $overdue  = max(1, (int)($_POST['annual_overdue_years'] ?? 3));

        // Enforce ascending order — Notification < Warning < Overdue
        if (!($notify < $warning && $warning < $overdue)) {
            setFlashMessage('danger', '⚠️ Years must increase: Notification < Warning < Overdue. Settings were not saved.');
            header('Location: settings.php?section=lgu&status=error'); exit;
        }

        setSetting('niche_5yr_years',      (string)$niche,   $actorName);
        setSetting('annual_notify_years',  (string)$notify,  $actorName);
        setSetting('annual_warning_years', (string)$warning, $actorName);
        setSetting('annual_overdue_years', (string)$overdue, $actorName);
        // Rule 3 — no penalty ever. Kept as a locked/reference toggle, not user-disable-able.
        setSetting('no_penalty_policy', '1', $actorName);

        logAudit(getCurrentUserId(), 'settings_update',
            "LGU policy updated — Niche5yr=$niche, Notify=$notify, Warning=$warning, Overdue=$overdue");
        setFlashMessage('success', '✅ LGU monitoring policy saved.');
        header('Location: settings.php?section=lgu&status=saved'); exit;
    }

    // ── Save Payment Types ──
    elseif ($action === 'save_payment_types') {
        $typesRaw = $_POST['payment_types'] ?? '';
        $types = array_values(array_filter(array_map('trim', explode(',', $typesRaw)), fn($v) => $v !== ''));
        if (empty($types)) {
            setFlashMessage('danger', '⚠️ You must keep at least one payment type. Settings were not saved.');
            header('Location: settings.php?section=payment_types&status=error'); exit;
        }
        $clean = array_map(fn($t) => sanitize($t), $types);
        setSetting('payment_types', implode(',', $clean), $actorName);
        logAudit(getCurrentUserId(), 'settings_update', 'Payment particulars list updated: ' . implode(', ', $clean));
        setFlashMessage('success', '✅ Payment particulars saved.');
        header('Location: settings.php?section=payment_types&status=saved'); exit;
    }

    // ── Save Email / Reminder settings ──
    elseif ($action === 'save_email') {
        setSetting('enable_email_reminders', isset($_POST['enable_email_reminders']) ? '1' : '0', $actorName);
        setSetting('reminder_from_name',     sanitize($_POST['reminder_from_name'] ?? ''),        $actorName);
        setSetting('reminder_signature',     sanitize($_POST['reminder_signature'] ?? ''),        $actorName);
        setSetting('reminder_notification_subject', sanitize($_POST['reminder_notification_subject'] ?? ''), $actorName);
        setSetting('reminder_warning_subject',      sanitize($_POST['reminder_warning_subject'] ?? ''),      $actorName);
        setSetting('reminder_overdue_subject',      sanitize($_POST['reminder_overdue_subject'] ?? ''),      $actorName);
        logAudit(getCurrentUserId(), 'settings_update', 'Email / reminder settings updated.');
        setFlashMessage('success', '✅ Email & reminder settings saved.');
        header('Location: settings.php?section=email&status=saved'); exit;
    }

    // ── Save Display settings ──
    elseif ($action === 'save_display') {
        $perPage = max(5, min(200, (int)($_POST['records_per_page'] ?? 25)));
        setSetting('records_per_page', (string)$perPage, $actorName);
        logAudit(getCurrentUserId(), 'settings_update', "Records per page set to $perPage.");
        setFlashMessage('success', '✅ Display settings saved.');
        header('Location: settings.php?section=display&status=saved'); exit;
    }

    // ── Reset a section to defaults ──
    elseif ($action === 'reset_section') {
        $section = sanitize($_POST['section'] ?? '');
        $sectionKeys = [
            'org'           => ['site_name','site_address','site_contact_email','site_contact_phone','site_logo_url'],
            'lgu'           => ['niche_5yr_years','annual_notify_years','annual_warning_years','annual_overdue_years'],
            'payment_types' => ['payment_types'],
            'email'         => ['enable_email_reminders','reminder_from_name','reminder_signature','reminder_notification_subject','reminder_warning_subject','reminder_overdue_subject'],
            'display'       => ['records_per_page'],
        ];
        if (isset($sectionKeys[$section])) {
            foreach ($sectionKeys[$section] as $k) {
                setSetting($k, $SETTINGS_DEFAULTS[$k] ?? '', $actorName);
            }
            logAudit(getCurrentUserId(), 'settings_reset', "Settings section '$section' reset to defaults.");
            setFlashMessage('success', '↺ Section reset to default values.');
        } else {
            setFlashMessage('danger', 'Unknown settings section.');
        }
        header('Location: settings.php?section=' . urlencode($section) . '&status=reset'); exit;
    }

    header('Location: settings.php'); exit;
}

// ── Reload settings fresh (after any POST redirect above this never runs, but on GET it will) ──
$existing = getAllSettingsRaw();
$get = fn($k) => $existing[$k] ?? ($SETTINGS_DEFAULTS[$k] ?? '');

$activeSection = sanitize($_GET['section'] ?? 'org');
$validSections = ['org','lgu','payment_types','email','display'];
if (!in_array($activeSection, $validSections)) $activeSection = 'org';

$flash = getFlashMessage();
?>
<?php include_once __DIR__ . '/../templates/header.php'; ?>

<link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;700&display=swap" rel="stylesheet">

<style>
/* ══════════════════════════════════════════════════════════════════════
   SETTINGS PAGE — shares design language with records.php / payments_history.php
   ══════════════════════════════════════════════════════════════════════ */
:root {
    --st-bg:      #f5f6fa;
    --st-surface: #ffffff;
    --st-border:  #e8eaf0;
    --st-navy:    #0d1b2a;
    --st-ink:     #1c2536;
    --st-sub:     #64748b;
    --st-radius:  12px;
    --st-shadow:  0 2px 12px rgba(13,27,42,.08);
}

.st-page { font-family:'Sora',sans-serif; background:var(--st-bg); min-height:100vh; }

/* HEADER */
.st-header {
    background:linear-gradient(135deg,#0d1b2a 0%,#1e3a5f 50%,#0d2d4a 100%);
    border-radius:16px; padding:1.5rem 2rem; margin-bottom:1.5rem;
    display:flex; align-items:center; justify-content:space-between;
    flex-wrap:wrap; gap:1rem; box-shadow:0 6px 28px rgba(13,27,42,.3);
    position:relative; overflow:hidden;
}
.st-header::before { content:''; position:absolute; top:-40px; right:-40px; width:200px; height:200px; border-radius:50%; background:rgba(37,99,235,.12); pointer-events:none; }
.st-header h2 { margin:0; font-size:1.35rem; font-weight:800; color:#fff; display:flex; align-items:center; gap:.6rem; letter-spacing:-.02em; }
.st-header p  { margin:.3rem 0 0; color:rgba(255,255,255,.6); font-size:.8rem; }
.st-header-actions { display:flex; gap:.6rem; flex-wrap:wrap; align-items:center; }

.st-btn { display:inline-flex; align-items:center; gap:.4rem; padding:.48rem 1.1rem; border-radius:9px; font-size:.78rem; font-weight:700; text-decoration:none; border:none; cursor:pointer; transition:all .2s; white-space:nowrap; font-family:'Sora',sans-serif; }
.st-btn:hover { transform:translateY(-1px); text-decoration:none; }
.st-btn-primary { background:#2563eb; color:#fff; box-shadow:0 2px 10px rgba(37,99,235,.35); }
.st-btn-primary:hover { background:#1d4ed8; color:#fff; }
.st-btn-ghost { background:rgba(255,255,255,.12); color:#fff; border:1px solid rgba(255,255,255,.2); }
.st-btn-ghost:hover { background:rgba(255,255,255,.2); color:#fff; }
.st-btn-outline { background:#fff; color:#374151; border:1px solid var(--st-border); }
.st-btn-outline:hover { background:#f8fafc; color:#1e293b; }

/* FLASH */
.flash-alert   { display:flex; align-items:center; gap:10px; padding:11px 16px; border-radius:11px; font-size:.82rem; font-weight:500; margin-bottom:16px; border:1px solid transparent; }
.flash-success { background:#f0fdf4; color:#15803d; border-color:#bbf7d0; }
.flash-danger  { background:#fff1f2; color:#be123c; border-color:#fecdd3; }

/* LAYOUT — sidebar nav + content */
.st-layout { display:flex; gap:1.25rem; align-items:flex-start; }
.st-nav {
    background:var(--st-surface); border:1px solid var(--st-border); border-radius:16px;
    box-shadow:var(--st-shadow); width:250px; flex-shrink:0; overflow:hidden;
    position:sticky; top:1rem;
}
.st-nav-item {
    display:flex; align-items:center; gap:.6rem; padding:.85rem 1.1rem;
    font-size:.82rem; font-weight:600; color:#475569; text-decoration:none;
    border-left:3px solid transparent; transition:all .15s; border-bottom:1px solid #f8fafc;
}
.st-nav-item:last-child { border-bottom:none; }
.st-nav-item:hover { background:#f8fafc; color:#1e293b; text-decoration:none; }
.st-nav-item.active { background:#eff6ff; color:#1d4ed8; border-left-color:#2563eb; font-weight:700; }
.st-nav-item i { font-size:.95rem; width:18px; text-align:center; }

.st-content { flex:1; min-width:0; }

/* CARD */
.st-card { background:var(--st-surface); border:1px solid var(--st-border); border-radius:16px; box-shadow:var(--st-shadow); overflow:hidden; margin-bottom:1.25rem; }
.st-card-header { padding:1.1rem 1.4rem; border-bottom:1px solid #f1f5f9; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:.6rem; }
.st-card-title { font-size:1rem; font-weight:800; color:var(--st-ink); margin:0; display:flex; align-items:center; gap:.55rem; }
.st-card-sub { font-size:.78rem; color:var(--st-sub); margin:.2rem 0 0; }
.st-card-body { padding:1.4rem; }

.st-form-label { font-size:.72rem; font-weight:700; text-transform:uppercase; letter-spacing:.05em; color:var(--st-sub); margin-bottom:.35rem; display:block; }
.st-form-hint  { font-size:.72rem; color:#94a3b8; margin-top:.3rem; }
.st-card-body .form-control,
.st-card-body .form-select { font-size:.85rem; color:#1c2536 !important; background:#f8fafc !important; border:1.5px solid #e2e8f0; border-radius:9px; padding:.55rem .8rem; font-family:'Sora',sans-serif; transition:border-color .2s,box-shadow .2s; }
.st-card-body .form-control:focus,
.st-card-body .form-select:focus { border-color:#2563eb; box-shadow:0 0 0 3px rgba(37,99,235,.1); outline:none; }
.st-card-body textarea.form-control { resize:vertical; }

.st-row { display:grid; grid-template-columns:1fr 1fr; gap:1rem; margin-bottom:1rem; }
.st-row-3 { display:grid; grid-template-columns:1fr 1fr 1fr; gap:1rem; margin-bottom:1rem; }
.st-field { margin-bottom:1rem; }

.st-footer-actions { display:flex; justify-content:space-between; align-items:center; padding:1rem 1.4rem; background:#f8fafc; border-top:1px solid var(--st-border); gap:.6rem; flex-wrap:wrap; }

/* Toggle switch */
.st-switch-row { display:flex; align-items:center; justify-content:space-between; padding:.85rem 0; border-bottom:1px solid #f8fafc; }
.st-switch-row:last-child { border-bottom:none; }
.st-switch-label { font-size:.85rem; font-weight:600; color:var(--st-ink); }
.st-switch-desc  { font-size:.74rem; color:var(--st-sub); margin-top:2px; }
.st-switch { position:relative; width:44px; height:24px; flex-shrink:0; }
.st-switch input { opacity:0; width:0; height:0; }
.st-switch-slider { position:absolute; cursor:pointer; inset:0; background:#cbd5e1; border-radius:24px; transition:.2s; }
.st-switch-slider::before { content:''; position:absolute; height:18px; width:18px; left:3px; bottom:3px; background:#fff; border-radius:50%; transition:.2s; box-shadow:0 1px 3px rgba(0,0,0,.3); }
.st-switch input:checked + .st-switch-slider { background:#2563eb; }
.st-switch input:checked + .st-switch-slider::before { transform:translateX(20px); }

/* LGU timeline preview */
.lgu-preview { background:#f8fafc; border:1px solid #e2e8f0; border-radius:12px; padding:1rem 1.2rem; margin-bottom:1.25rem; }
.lgu-preview-title { font-size:.72rem; font-weight:800; text-transform:uppercase; letter-spacing:.06em; color:var(--st-sub); margin-bottom:.85rem; display:flex; align-items:center; gap:.4rem; }
.lgu-timeline { display:flex; align-items:center; gap:0; flex-wrap:wrap; }
.lgu-step { display:flex; flex-direction:column; align-items:center; gap:.3rem; min-width:100px; position:relative; }
.lgu-step .dot { width:14px; height:14px; border-radius:50%; }
.lgu-step .lbl { font-size:.68rem; font-weight:700; text-align:center; }
.lgu-step .yr  { font-size:.62rem; color:#94a3b8; font-family:'JetBrains Mono',monospace; }
.lgu-arrow { flex:1; height:2px; background:#e2e8f0; min-width:24px; margin:0 4px; position:relative; top:-14px; }
.lgu-dot-active   { background:#10b981; }
.lgu-dot-notif    { background:#eab308; }
.lgu-dot-warn     { background:#f97316; }
.lgu-dot-overdue  { background:#dc2626; }
.lgu-dot-delinq   { background:#7c3aed; }

/* Payment types tag editor */
.tag-editor { display:flex; flex-wrap:wrap; gap:.4rem; padding:.6rem; background:#f8fafc; border:1.5px solid #e2e8f0; border-radius:9px; min-height:48px; }
.tag-chip { display:inline-flex; align-items:center; gap:6px; background:#eff6ff; color:#1e40af; border:1.5px solid #bfdbfe; border-radius:20px; padding:.3rem .7rem .3rem .9rem; font-size:.78rem; font-weight:600; }
.tag-chip button { background:none; border:none; color:#1e40af; opacity:.6; cursor:pointer; font-size:.85rem; line-height:1; padding:0; }
.tag-chip button:hover { opacity:1; }
.tag-add-input { border:none; background:transparent; outline:none; font-size:.82rem; font-family:'Sora',sans-serif; flex:1; min-width:140px; padding:.3rem; }

/* No-penalty badge */
.locked-policy-badge { display:inline-flex; align-items:center; gap:6px; font-size:.72rem; font-weight:700; padding:.35rem .8rem; border-radius:20px; background:#f0fdf4; color:#065f46; border:1.5px solid #bbf7d0; }

.setting-updated-note { font-size:.7rem; color:#94a3b8; margin-top:.3rem; }

@media (max-width:900px) {
    .st-layout { flex-direction:column; }
    .st-nav { width:100%; position:static; display:flex; overflow-x:auto; }
    .st-nav-item { border-left:none; border-bottom:3px solid transparent; white-space:nowrap; }
    .st-nav-item.active { border-left:none; border-bottom-color:#2563eb; }
    .st-row, .st-row-3 { grid-template-columns:1fr; }
}
</style>

<div class="st-page">
<div class="container-fluid px-4 py-3">

<?php if ($flash): ?>
<div class="flash-alert flash-<?= $flash['type'] ?>">
    <i class="bi bi-<?= $flash['type'] === 'success' ? 'check-circle-fill' : 'exclamation-triangle-fill' ?>"></i>
    <?= htmlspecialchars($flash['message']) ?>
</div>
<?php endif; ?>

<!-- PAGE HEADER -->
<div class="st-header">
    <div>
        <h2><i class="bi bi-gear-fill"></i> System Settings</h2>
        <p>Configure LGU monitoring policy, organization info, payment particulars, and reminder emails.</p>
    </div>
    <div class="st-header-actions">
        <a href="records.php" class="st-btn st-btn-ghost"><i class="bi bi-table"></i> Records Management</a>
        <a href="payments_history.php" class="st-btn st-btn-ghost"><i class="bi bi-clock-history"></i> Payments History</a>
    </div>
</div>

<div class="st-layout">

    <!-- SIDEBAR NAV -->
    <div class="st-nav">
        <a href="settings.php?section=org" class="st-nav-item <?= $activeSection==='org'?'active':'' ?>">
            <i class="bi bi-building"></i> Organization Info
        </a>
        <a href="settings.php?section=lgu" class="st-nav-item <?= $activeSection==='lgu'?'active':'' ?>">
            <i class="bi bi-shield-check"></i> LGU Monitoring Policy
        </a>
        <a href="settings.php?section=payment_types" class="st-nav-item <?= $activeSection==='payment_types'?'active':'' ?>">
            <i class="bi bi-tags-fill"></i> Payment Particulars
        </a>
        <a href="settings.php?section=email" class="st-nav-item <?= $activeSection==='email'?'active':'' ?>">
            <i class="bi bi-envelope-fill"></i> Email &amp; Reminders
        </a>
        <a href="settings.php?section=display" class="st-nav-item <?= $activeSection==='display'?'active':'' ?>">
            <i class="bi bi-layout-text-window"></i> Display
        </a>
    </div>

    <!-- CONTENT -->
    <div class="st-content">

    <?php if ($activeSection === 'org'): ?>
    <!-- ═══════════════════ ORGANIZATION INFO ═══════════════════ -->
    <form method="POST">
        <input type="hidden" name="action" value="save_org">
        <div class="st-card">
            <div class="st-card-header">
                <div>
                    <h3 class="st-card-title"><i class="bi bi-building" style="color:#2563eb;"></i> Organization Info</h3>
                    <p class="st-card-sub">Shown on printed receipts, reminder emails, and page headers (SITE_NAME).</p>
                </div>
            </div>
            <div class="st-card-body">
                <div class="st-field">
                    <label class="st-form-label">Organization / Site Name</label>
                    <input type="text" class="form-control" name="site_name" value="<?= htmlspecialchars($get('site_name')) ?>" placeholder="Cemetery Records &amp; Payment Management System">
                </div>
                <div class="st-field">
                    <label class="st-form-label">Address</label>
                    <input type="text" class="form-control" name="site_address" value="<?= htmlspecialchars($get('site_address')) ?>" placeholder="LGU Cemetery Office address…">
                </div>
                <div class="st-row">
                    <div class="st-field mb-0">
                        <label class="st-form-label">Contact Email</label>
                        <input type="email" class="form-control" name="site_contact_email" value="<?= htmlspecialchars($get('site_contact_email')) ?>" placeholder="cemetery.office@lgu.gov.ph">
                    </div>
                    <div class="st-field mb-0">
                        <label class="st-form-label">Contact Phone</label>
                        <input type="text" class="form-control" name="site_contact_phone" value="<?= htmlspecialchars($get('site_contact_phone')) ?>" placeholder="(033) 000-0000">
                    </div>
                </div>
                <div class="st-field">
                    <label class="st-form-label">Logo URL</label>
                    <input type="text" class="form-control" name="site_logo_url" value="<?= htmlspecialchars($get('site_logo_url')) ?>" placeholder="https://…/logo.png">
                    <div class="st-form-hint">Optional — used on printed summaries if set.</div>
                </div>
            </div>
            <div class="st-footer-actions">
                <button type="button" class="st-btn st-btn-outline" onclick="submitReset('org')">
                    <i class="bi bi-arrow-counterclockwise"></i> Reset to Default
                </button>
                <button type="submit" class="st-btn st-btn-primary"><i class="bi bi-check-lg"></i> Save Organization Info</button>
            </div>
        </div>
    </form>

    <?php elseif ($activeSection === 'lgu'): ?>
    <!-- ═══════════════════ LGU MONITORING POLICY ═══════════════════ -->
    <?php
        $niche   = (int)$get('niche_5yr_years');
        $notify  = (int)$get('annual_notify_years');
        $warning = (int)$get('annual_warning_years');
        $overdue = (int)$get('annual_overdue_years');
    ?>
    <div class="st-card">
        <div class="st-card-header">
            <div>
                <h3 class="st-card-title"><i class="bi bi-shield-check" style="color:#7c3aed;"></i> LGU Monitoring Policy</h3>
                <p class="st-card-sub">Controls the thresholds used by <code>lguComputeMonitoring()</code> in Records Management &amp; Payments History.</p>
            </div>
            <span class="locked-policy-badge"><i class="bi bi-lock-fill"></i> No Penalty / Interest — Ever (Rule 3)</span>
        </div>
        <div class="st-card-body">

            <div class="lgu-preview">
                <div class="lgu-preview-title"><i class="bi bi-signpost-split-fill"></i> Annual 3-Yr Timeline Preview (Rule 2)</div>
                <div class="lgu-timeline">
                    <div class="lgu-step">
                        <span class="dot lgu-dot-active"></span>
                        <span class="lbl">🟢 Active</span>
                        <span class="yr">until due date</span>
                    </div>
                    <div class="lgu-arrow"></div>
                    <div class="lgu-step">
                        <span class="dot lgu-dot-notif"></span>
                        <span class="lbl">🟡 Notification</span>
                        <span class="yr" id="prevNotify">Yr 1</span>
                    </div>
                    <div class="lgu-arrow"></div>
                    <div class="lgu-step">
                        <span class="dot lgu-dot-warn"></span>
                        <span class="lbl">🟠 Warning</span>
                        <span class="yr" id="prevWarning">Yr 2</span>
                    </div>
                    <div class="lgu-arrow"></div>
                    <div class="lgu-step">
                        <span class="dot lgu-dot-overdue"></span>
                        <span class="lbl">🔴 Overdue</span>
                        <span class="yr" id="prevOverdue">Yr 3</span>
                    </div>
                    <div class="lgu-arrow"></div>
                    <div class="lgu-step">
                        <span class="dot lgu-dot-delinq"></span>
                        <span class="lbl">🟣 Delinquent</span>
                        <span class="yr">→ Flag / Review</span>
                    </div>
                </div>
            </div>

            <form method="POST" id="lguForm">
                <input type="hidden" name="action" value="save_lgu">

                <label class="st-form-label">Rule 1 — Niche 5-Yr (new client's first burial)</label>
                <div class="st-field">
                    <div class="input-group" style="max-width:260px;">
                        <input type="number" min="1" max="20" class="form-control" name="niche_5yr_years" value="<?= $niche ?>">
                        <span class="input-group-text">years from burial date</span>
                    </div>
                    <div class="st-form-hint">Zero confirmed payments by this mark → record becomes Delinquent (Flag/Review).</div>
                </div>

                <hr style="border-color:#f1f5f9;margin:1.2rem 0;">

                <label class="st-form-label">Rule 2 — Annual 3-Yr (new burial on a fully-paid Rule-1 record)</label>
                <div class="st-row-3">
                    <div class="st-field mb-0">
                        <label class="st-form-label" style="text-transform:none;font-size:.74rem;">🟡 Notification threshold</label>
                        <div class="input-group">
                            <input type="number" min="1" max="10" class="form-control lgu-year-input" id="notifyInput" name="annual_notify_years" value="<?= $notify ?>">
                            <span class="input-group-text">yr(s)</span>
                        </div>
                    </div>
                    <div class="st-field mb-0">
                        <label class="st-form-label" style="text-transform:none;font-size:.74rem;">🟠 Warning threshold</label>
                        <div class="input-group">
                            <input type="number" min="1" max="10" class="form-control lgu-year-input" id="warningInput" name="annual_warning_years" value="<?= $warning ?>">
                            <span class="input-group-text">yr(s)</span>
                        </div>
                    </div>
                    <div class="st-field mb-0">
                        <label class="st-form-label" style="text-transform:none;font-size:.74rem;">🔴 Overdue threshold</label>
                        <div class="input-group">
                            <input type="number" min="1" max="10" class="form-control lgu-year-input" id="overdueInput" name="annual_overdue_years" value="<?= $overdue ?>">
                            <span class="input-group-text">yr(s)</span>
                        </div>
                    </div>
                </div>
                <div class="st-form-hint" id="lguValidationMsg" style="margin-bottom:1rem;">
                    Must increase in order: Notification &lt; Warning &lt; Overdue. Past the Overdue threshold → 🟣 Delinquent.
                </div>

                <div class="st-switch-row" style="opacity:.7;">
                    <div>
                        <div class="st-switch-label">No Penalty / Interest Policy</div>
                        <div class="st-switch-desc">Rule 3 — always enforced. No fees are ever added regardless of how long a balance is unpaid.</div>
                    </div>
                    <label class="st-switch">
                        <input type="checkbox" checked disabled>
                        <span class="st-switch-slider"></span>
                    </label>
                </div>
            </form>
        </div>
        <div class="st-footer-actions">
            <button type="button" class="st-btn st-btn-outline" onclick="submitReset('lgu')">
                <i class="bi bi-arrow-counterclockwise"></i> Reset to Default (5 / 1 / 2 / 3)
            </button>
            <button type="submit" form="lguForm" class="st-btn st-btn-primary"><i class="bi bi-check-lg"></i> Save LGU Policy</button>
        </div>
    </div>

    <?php elseif ($activeSection === 'payment_types'): ?>
    <!-- ═══════════════════ PAYMENT PARTICULARS ═══════════════════ -->
    <?php $currentTypes = getSettingList('payment_types', ['New Niche','Maintenance Fee','Exhume']); ?>
    <form method="POST" id="ptForm">
        <input type="hidden" name="action" value="save_payment_types">
        <input type="hidden" name="payment_types" id="ptHidden" value="<?= htmlspecialchars(implode(',', $currentTypes)) ?>">
        <div class="st-card">
            <div class="st-card-header">
                <div>
                    <h3 class="st-card-title"><i class="bi bi-tags-fill" style="color:#059669;"></i> Payment Particulars</h3>
                    <p class="st-card-sub">The particulars used across Add Payment, filters, and record summaries (e.g. New Niche, Maintenance Fee, Exhume).</p>
                </div>
            </div>
            <div class="st-card-body">
                <label class="st-form-label">Particulars</label>
                <div class="tag-editor" id="tagEditor">
                    <?php foreach ($currentTypes as $t): ?>
                    <span class="tag-chip" data-value="<?= htmlspecialchars($t) ?>">
                        <?= htmlspecialchars($t) ?>
                        <button type="button" onclick="removeTag(this)">&times;</button>
                    </span>
                    <?php endforeach; ?>
                    <input type="text" class="tag-add-input" id="tagInput" placeholder="Type a particular and press Enter…">
                </div>
                <div class="st-form-hint">Press <strong>Enter</strong> or <strong>,</strong> to add a particular. At least one is required.</div>
            </div>
            <div class="st-footer-actions">
                <button type="button" class="st-btn st-btn-outline" onclick="submitReset('payment_types')">
                    <i class="bi bi-arrow-counterclockwise"></i> Reset to Default
                </button>
                <button type="submit" class="st-btn st-btn-primary"><i class="bi bi-check-lg"></i> Save Particulars</button>
            </div>
        </div>
    </form>

    <?php elseif ($activeSection === 'email'): ?>
    <!-- ═══════════════════ EMAIL & REMINDERS ═══════════════════ -->
    <form method="POST">
        <input type="hidden" name="action" value="save_email">
        <div class="st-card">
            <div class="st-card-header">
                <div>
                    <h3 class="st-card-title"><i class="bi bi-envelope-fill" style="color:#d97706;"></i> Email &amp; Reminders</h3>
                    <p class="st-card-sub">Controls the "Send Reminder" emails triggered from Records Management &amp; Payments History.</p>
                </div>
            </div>
            <div class="st-card-body">
                <div class="st-switch-row">
                    <div>
                        <div class="st-switch-label">Enable Email Reminders</div>
                        <div class="st-switch-desc">When off, reminders are still logged but no email is sent — use Print Notice instead.</div>
                    </div>
                    <label class="st-switch">
                        <input type="checkbox" name="enable_email_reminders" <?= $get('enable_email_reminders')==='1'?'checked':'' ?>>
                        <span class="st-switch-slider"></span>
                    </label>
                </div>

                <div class="st-field" style="margin-top:1.1rem;">
                    <label class="st-form-label">"From" Display Name</label>
                    <input type="text" class="form-control" name="reminder_from_name" value="<?= htmlspecialchars($get('reminder_from_name')) ?>" placeholder="Cemetery Records Office">
                </div>

                <div class="st-field">
                    <label class="st-form-label">🟡 Notification (Yr 1) Subject</label>
                    <input type="text" class="form-control" name="reminder_notification_subject" value="<?= htmlspecialchars($get('reminder_notification_subject')) ?>">
                </div>
                <div class="st-field">
                    <label class="st-form-label">🟠 Warning (Yr 2) Subject</label>
                    <input type="text" class="form-control" name="reminder_warning_subject" value="<?= htmlspecialchars($get('reminder_warning_subject')) ?>">
                </div>
                <div class="st-field">
                    <label class="st-form-label">🔴 Overdue (Yr 3) Subject</label>
                    <input type="text" class="form-control" name="reminder_overdue_subject" value="<?= htmlspecialchars($get('reminder_overdue_subject')) ?>">
                </div>
                <div class="st-form-hint" style="margin-bottom:1rem;">Use <code>{record_code}</code> as a placeholder — it is replaced automatically when the email is sent.</div>

                <div class="st-field mb-0">
                    <label class="st-form-label">Email Signature</label>
                    <textarea class="form-control" name="reminder_signature" rows="3" placeholder="Thank you,&#10;Cemetery Records Office"><?= htmlspecialchars($get('reminder_signature')) ?></textarea>
                    <div class="st-form-hint">Appended to the bottom of every reminder email, above the copyright line.</div>
                </div>
            </div>
            <div class="st-footer-actions">
                <button type="button" class="st-btn st-btn-outline" onclick="submitReset('email')">
                    <i class="bi bi-arrow-counterclockwise"></i> Reset to Default
                </button>
                <button type="submit" class="st-btn st-btn-primary"><i class="bi bi-check-lg"></i> Save Email Settings</button>
            </div>
        </div>
    </form>

    <?php elseif ($activeSection === 'display'): ?>
    <!-- ═══════════════════ DISPLAY ═══════════════════ -->
    <form method="POST">
        <input type="hidden" name="action" value="save_display">
        <div class="st-card">
            <div class="st-card-header">
                <div>
                    <h3 class="st-card-title"><i class="bi bi-layout-text-window" style="color:#0891b2;"></i> Display</h3>
                    <p class="st-card-sub">Controls table pagination in Records Management.</p>
                </div>
            </div>
            <div class="st-card-body">
                <div class="st-field">
                    <label class="st-form-label">Records Per Page</label>
                    <input type="number" min="5" max="200" class="form-control" style="max-width:180px;" name="records_per_page" value="<?= (int)$get('records_per_page') ?>">
                    <div class="st-form-hint">Applies to the Records Management table pagination.</div>
                </div>
            </div>
            <div class="st-footer-actions">
                <button type="button" class="st-btn st-btn-outline" onclick="submitReset('display')">
                    <i class="bi bi-arrow-counterclockwise"></i> Reset to Default
                </button>
                <button type="submit" class="st-btn st-btn-primary"><i class="bi bi-check-lg"></i> Save Display Settings</button>
            </div>
        </div>
    </form>
    <?php endif; ?>

    </div><!-- /st-content -->
</div><!-- /st-layout -->

</div><!-- /container -->
</div><!-- /st-page -->

<!-- Hidden reset form -->
<form method="POST" id="resetForm" style="display:none;">
    <input type="hidden" name="action" value="reset_section">
    <input type="hidden" name="section" id="resetSection" value="">
</form>

<script>
function submitReset(section) {
    if (!confirm('Reset "' + section.replace('_',' ') + '" settings back to their default values?')) return;
    document.getElementById('resetSection').value = section;
    document.getElementById('resetForm').submit();
}

// ── LGU live preview ─────────────────────────────────────────────────
function updateLguPreview() {
    const n = document.getElementById('notifyInput');
    const w = document.getElementById('warningInput');
    const o = document.getElementById('overdueInput');
    if (!n || !w || !o) return;
    document.getElementById('prevNotify').textContent  = 'Yr ' + (n.value || '1');
    document.getElementById('prevWarning').textContent = 'Yr ' + (w.value || '2');
    document.getElementById('prevOverdue').textContent = 'Yr ' + (o.value || '3');

    const msg = document.getElementById('lguValidationMsg');
    const nv = parseInt(n.value, 10), wv = parseInt(w.value, 10), ov = parseInt(o.value, 10);
    if (nv < wv && wv < ov) {
        msg.style.color = '#94a3b8';
        msg.innerHTML = 'Must increase in order: Notification &lt; Warning &lt; Overdue. Past the Overdue threshold → 🟣 Delinquent.';
    } else {
        msg.style.color = '#dc2626';
        msg.innerHTML = '⚠️ Invalid order — Notification must be less than Warning, which must be less than Overdue.';
    }
}
['notifyInput','warningInput','overdueInput'].forEach(id => {
    const el = document.getElementById(id);
    if (el) el.addEventListener('input', updateLguPreview);
});
updateLguPreview();

document.getElementById('lguForm')?.addEventListener('submit', function (e) {
    const nv = parseInt(document.getElementById('notifyInput').value, 10);
    const wv = parseInt(document.getElementById('warningInput').value, 10);
    const ov = parseInt(document.getElementById('overdueInput').value, 10);
    if (!(nv < wv && wv < ov)) {
        e.preventDefault();
        alert('Years must increase: Notification < Warning < Overdue.');
    }
});

// ── Payment particulars tag editor ──────────────────────────────────
function syncTagsToHidden() {
    const chips = document.querySelectorAll('#tagEditor .tag-chip');
    const values = Array.from(chips).map(c => c.dataset.value);
    document.getElementById('ptHidden').value = values.join(',');
}

function removeTag(btn) {
    const chip = btn.closest('.tag-chip');
    const editor = document.getElementById('tagEditor');
    if (editor.querySelectorAll('.tag-chip').length <= 1) {
        alert('You must keep at least one payment particular.');
        return;
    }
    chip.remove();
    syncTagsToHidden();
}

function addTag(value) {
    value = value.trim();
    if (!value) return;
    const editor = document.getElementById('tagEditor');
    const existing = Array.from(editor.querySelectorAll('.tag-chip')).map(c => c.dataset.value.toLowerCase());
    if (existing.includes(value.toLowerCase())) return;

    const chip = document.createElement('span');
    chip.className = 'tag-chip';
    chip.dataset.value = value;
    chip.innerHTML = value.replace(/</g,'&lt;').replace(/>/g,'&gt;') +
        ' <button type="button" onclick="removeTag(this)">&times;</button>';

    const input = document.getElementById('tagInput');
    editor.insertBefore(chip, input);
    input.value = '';
    syncTagsToHidden();
}

const tagInput = document.getElementById('tagInput');
if (tagInput) {
    tagInput.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' || e.key === ',') {
            e.preventDefault();
            addTag(this.value.replace(/,/g, ''));
        } else if (e.key === 'Backspace' && this.value === '') {
            const chips = document.querySelectorAll('#tagEditor .tag-chip');
            if (chips.length > 1) removeTag(chips[chips.length - 1].querySelector('button'));
        }
    });
    document.getElementById('tagEditor')?.addEventListener('click', () => tagInput.focus());
}

document.getElementById('ptForm')?.addEventListener('submit', function () {
    syncTagsToHidden();
});
</script>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>