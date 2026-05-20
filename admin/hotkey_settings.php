<?php
/**
 * Admin — Hotkey Settings
 * Cemetery Records & Payment Management System
 *
 * Place at: /cemetery_system/admin/hotkey_settings.php
 *
 * Allows administrators to view, customise, enable/disable, test,
 * and reset keyboard shortcuts used system-wide.
 * Every change is written to the audit_logs table.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Hotkey Settings';
global $db;

// Load all hotkeys
$db->query("SELECT * FROM system_hotkeys ORDER BY id ASC");
$hotkeys = $db->resultSet() ?: [];

// Helper: build human-readable combo string
function comboLabel(array $hk): string
{
    $parts = [];
    if (!empty($hk['ctrl']))  $parts[] = 'Ctrl';
    if (!empty($hk['shift'])) $parts[] = 'Shift';
    if (!empty($hk['alt']))   $parts[] = 'Alt';
    if (!empty($hk['key_char'])) $parts[] = strtoupper($hk['key_char']);
    return implode(' + ', $parts) ?: '—';
}

// Icons per function key
$icons = [
    'open_dashboard'  => 'bi-grid-1x2-fill',
    'add_record'      => 'bi-folder-plus',
    'add_payment'     => 'bi-cash-coin',
    'view_reports'    => 'bi-bar-chart-line',
    'search_records'  => 'bi-search',
    'open_reminders'  => 'bi-bell-fill',
    'open_settings'   => 'bi-gear-fill',
    'open_hotkeys'    => 'bi-keyboard',
    'change_password' => 'bi-shield-lock-fill',
    'logout'          => 'bi-box-arrow-right',
];
?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;700&display=swap" rel="stylesheet">

<style>
/* ══════════════════════════════════════════════════════════
   HOTKEY SETTINGS PAGE
   ══════════════════════════════════════════════════════════ */
:root {
    --hk-navy:    #0d1b2a;
    --hk-ink:     #1c2536;
    --hk-sub:     #64748b;
    --hk-border:  #e1e7ef;
    --hk-bg:      #f0f4f8;
    --hk-surface: #ffffff;
    --hk-accent:  #6366f1;
    --hk-radius:  14px;
    --hk-shadow:  0 2px 14px rgba(13,27,42,.09);
}

.hk-page { font-family: 'Sora', sans-serif; }

/* ── Page header ── */
.hk-header {
    background: linear-gradient(135deg, #0d1b2a 0%, #1b3a6e 55%, #0d2d4a 100%);
    border-radius: 18px;
    padding: 1.6rem 2rem;
    margin-bottom: 1.6rem;
    display: flex; align-items: center; justify-content: space-between;
    flex-wrap: wrap; gap: 1rem;
}
.hk-header-left { display: flex; align-items: center; gap: 1rem; }
.hk-header-icon {
    width: 52px; height: 52px; border-radius: 14px;
    background: rgba(99,102,241,.25);
    border: 1.5px solid rgba(99,102,241,.4);
    display: flex; align-items: center; justify-content: center;
    font-size: 1.4rem; color: #a5b4fc; flex-shrink: 0;
}
.hk-header-title  { font-size: 1.35rem; font-weight: 800; color: #fff; line-height: 1.2; }
.hk-header-sub    { font-size: .75rem; color: rgba(255,255,255,.5); margin-top: 3px; }
.hk-header-actions { display: flex; gap: .6rem; flex-wrap: wrap; }

/* ── Stat pills ── */
.hk-stats { display: flex; gap: .8rem; flex-wrap: wrap; margin-bottom: 1.6rem; }
.hk-stat {
    background: var(--hk-surface); border: 1.5px solid var(--hk-border);
    border-radius: 12px; padding: .75rem 1.2rem;
    display: flex; align-items: center; gap: .7rem;
    box-shadow: var(--hk-shadow); flex: 1; min-width: 130px;
}
.hk-stat-icon {
    width: 36px; height: 36px; border-radius: 10px;
    display: flex; align-items: center; justify-content: center;
    font-size: .95rem; flex-shrink: 0;
}
.hk-stat-val  { font-size: 1.2rem; font-weight: 800; color: var(--hk-ink); line-height: 1.1; }
.hk-stat-lbl  { font-size: .68rem; color: var(--hk-sub); font-weight: 500; }

/* ── Card ── */
.hk-card {
    background: var(--hk-surface); border: 1.5px solid var(--hk-border);
    border-radius: var(--hk-radius); box-shadow: var(--hk-shadow);
    overflow: hidden; margin-bottom: 1.6rem;
}
.hk-card-head {
    padding: 1rem 1.4rem; border-bottom: 1.5px solid var(--hk-border);
    display: flex; align-items: center; justify-content: space-between;
    gap: .7rem; flex-wrap: wrap;
}
.hk-card-title {
    font-size: .85rem; font-weight: 700; color: var(--hk-ink);
    display: flex; align-items: center; gap: .5rem;
}
.hk-card-title i { color: var(--hk-accent); }

/* ── Table ── */
.hk-table { width: 100%; border-collapse: collapse; }
.hk-table thead th {
    padding: .75rem 1.1rem; font-size: .67rem; font-weight: 700;
    text-transform: uppercase; letter-spacing: .07em; color: var(--hk-sub);
    background: #f8fafc; border-bottom: 1.5px solid var(--hk-border); white-space: nowrap;
}
.hk-table tbody tr {
    transition: background .15s;
    border-bottom: 1px solid #f1f5f9;
}
.hk-table tbody tr:hover { background: #f8faff; }
.hk-table tbody tr:last-child { border-bottom: none; }
.hk-table td { padding: .85rem 1.1rem; vertical-align: middle; }

/* Function cell */
.hk-fn {
    display: flex; align-items: center; gap: .75rem;
}
.hk-fn-icon {
    width: 34px; height: 34px; border-radius: 9px;
    display: flex; align-items: center; justify-content: center;
    font-size: .88rem; flex-shrink: 0;
}
.hk-fn-name  { font-size: .82rem; font-weight: 700; color: var(--hk-ink); }
.hk-fn-desc  { font-size: .68rem; color: var(--hk-sub); margin-top: 1px; }

/* Combo badge */
.hk-combo {
    display: inline-flex; align-items: center; gap: 4px; flex-wrap: wrap;
}
.hk-key {
    display: inline-flex; align-items: center; justify-content: center;
    font-family: 'JetBrains Mono', monospace; font-size: .7rem; font-weight: 700;
    color: #4338ca; background: #eef0ff;
    border: 1.5px solid #c7d2fe; border-bottom-width: 3px;
    border-radius: 6px; padding: 3px 8px; line-height: 1.4;
    box-shadow: 0 1px 0 #a5b4fc;
    white-space: nowrap;
}
.hk-key.mod   { background: #f0fdf4; color: #166534; border-color: #86efac; box-shadow: 0 1px 0 #4ade80; }
.hk-key.alt-m { background: #fff7ed; color: #c2410c; border-color: #fdba74; box-shadow: 0 1px 0 #fb923c; }
.hk-plus { font-size: .65rem; color: var(--hk-sub); font-weight: 600; }
.hk-inactive .hk-key { opacity: .35; filter: grayscale(1); }

/* Status toggle */
.hk-toggle {
    position: relative; width: 38px; height: 20px; cursor: pointer;
    display: inline-block;
}
.hk-toggle input { opacity: 0; width: 0; height: 0; }
.hk-toggle-slider {
    position: absolute; inset: 0; background: #cbd5e1;
    border-radius: 20px; transition: background .2s;
    cursor: pointer;
}
.hk-toggle-slider::before {
    content: ''; position: absolute;
    width: 14px; height: 14px; border-radius: 50%;
    background: #fff; left: 3px; top: 3px;
    transition: transform .2s;
    box-shadow: 0 1px 3px rgba(0,0,0,.2);
}
.hk-toggle input:checked + .hk-toggle-slider { background: #6366f1; }
.hk-toggle input:checked + .hk-toggle-slider::before { transform: translateX(18px); }

/* Action buttons */
.hk-btn {
    display: inline-flex; align-items: center; gap: 5px;
    border-radius: 9px; font-size: .75rem; font-weight: 600;
    padding: 6px 13px; cursor: pointer; border: 1.5px solid;
    transition: background .15s, color .15s, border-color .15s, transform .1s;
    font-family: 'Sora', sans-serif; white-space: nowrap; outline: none;
}
.hk-btn:active { transform: scale(.96); }
.hk-btn-edit  { background: #f0f4ff; color: #4338ca; border-color: #c7d2fe; }
.hk-btn-edit:hover  { background: #e0e7ff; border-color: #a5b4fc; }
.hk-btn-test  { background: #f0fdf4; color: #166534; border-color: #86efac; }
.hk-btn-test:hover  { background: #dcfce7; border-color: #4ade80; }
.hk-btn-reset { background: #fff7ed; color: #c2410c; border-color: #fdba74; }
.hk-btn-reset:hover { background: #fed7aa; border-color: #fb923c; }
.hk-btn-primary { background: var(--hk-accent); color: #fff; border-color: var(--hk-accent); }
.hk-btn-primary:hover { background: #4f46e5; border-color: #4f46e5; }
.hk-btn-danger  { background: #fef2f2; color: #dc2626; border-color: #fca5a5; }
.hk-btn-danger:hover  { background: #fee2e2; border-color: #f87171; }
.hk-btn-secondary { background: #f8fafc; color: #374151; border-color: #e2e8f0; }
.hk-btn-secondary:hover { background: #f1f5f9; border-color: #cbd5e1; }
.hk-btn-lg { padding: 9px 20px; font-size: .82rem; border-radius: 11px; }

/* ── Modal ── */
.hk-modal-overlay {
    display: none; position: fixed; inset: 0;
    background: rgba(13,27,42,.55); backdrop-filter: blur(4px);
    z-index: 9999; align-items: center; justify-content: center;
    animation: hkFadeIn .18s ease;
}
.hk-modal-overlay.open { display: flex; }
@keyframes hkFadeIn { from{opacity:0} to{opacity:1} }

.hk-modal {
    background: #fff; border-radius: 18px;
    box-shadow: 0 20px 60px rgba(0,0,0,.22);
    width: 100%; max-width: 480px;
    margin: 1rem; animation: hkSlideUp .22s ease;
    overflow: hidden;
}
@keyframes hkSlideUp { from{transform:translateY(14px);opacity:0} to{transform:translateY(0);opacity:1} }

.hk-modal-head {
    background: linear-gradient(135deg, #0d1b2a 0%, #1b3a6e 100%);
    padding: 1.2rem 1.4rem;
    display: flex; align-items: center; justify-content: space-between;
}
.hk-modal-head-title { font-size: .95rem; font-weight: 700; color: #fff; display: flex; align-items: center; gap: .55rem; }
.hk-modal-head-title i { color: #a5b4fc; }
.hk-modal-close {
    width: 30px; height: 30px; border-radius: 8px; border: none;
    background: rgba(255,255,255,.1); color: rgba(255,255,255,.7);
    display: flex; align-items: center; justify-content: center;
    cursor: pointer; font-size: .9rem; transition: background .15s;
}
.hk-modal-close:hover { background: rgba(255,255,255,.2); color: #fff; }

.hk-modal-body { padding: 1.4rem; }
.hk-modal-foot {
    padding: .9rem 1.4rem; background: #f8fafc;
    border-top: 1.5px solid #e1e7ef;
    display: flex; align-items: center; justify-content: flex-end; gap: .6rem;
    flex-wrap: wrap;
}

/* Modifier checkboxes */
.hk-mod-grid {
    display: grid; grid-template-columns: repeat(3, 1fr); gap: .6rem;
    margin-bottom: 1rem;
}
.hk-mod-check {
    display: flex; align-items: center; gap: .5rem;
    padding: .55rem .8rem; border: 1.5px solid #e1e7ef;
    border-radius: 10px; cursor: pointer;
    transition: background .15s, border-color .15s;
    font-size: .78rem; font-weight: 600; color: #374151;
    user-select: none;
}
.hk-mod-check input { margin: 0; accent-color: #6366f1; width: 15px; height: 15px; cursor: pointer; }
.hk-mod-check:has(input:checked) { background: #eef0ff; border-color: #c7d2fe; color: #4338ca; }

/* Key input */
.hk-key-input {
    width: 100%; padding: .75rem 1rem; font-family: 'JetBrains Mono', monospace;
    font-size: .9rem; font-weight: 700; letter-spacing: .04em;
    border: 2px solid #e1e7ef; border-radius: 11px; outline: none;
    text-align: center; color: #4338ca; background: #f8faff;
    transition: border-color .15s, box-shadow .15s;
}
.hk-key-input:focus { border-color: #6366f1; box-shadow: 0 0 0 3px rgba(99,102,241,.15); }
.hk-key-input.capturing { border-color: #22c55e; background: #f0fdf4; color: #166534; }

/* Preview badge in modal */
.hk-preview-wrap {
    background: #f8fafc; border: 1.5px dashed #c7d2fe; border-radius: 12px;
    padding: .9rem; text-align: center; margin-top: 1rem;
}
.hk-preview-label { font-size: .65rem; color: var(--hk-sub); font-weight: 600; text-transform: uppercase; letter-spacing: .07em; margin-bottom: .5rem; }
#hkPreviewCombo { display: inline-flex; align-items: center; gap: 4px; flex-wrap: wrap; justify-content: center; }

/* Test zone */
.hk-test-zone {
    background: linear-gradient(135deg,#f0fdf4,#dcfce7);
    border: 1.5px solid #86efac; border-radius: 11px;
    padding: .9rem 1rem; text-align: center; margin-top: 1rem;
    display: none;
}
.hk-test-zone.open { display: block; }
.hk-test-result {
    font-size: .78rem; font-weight: 600; color: #166534; margin-top: .4rem;
    min-height: 1.2rem;
}

/* Toast */
.hk-toast {
    position: fixed; bottom: 28px; right: 28px; z-index: 99999;
    min-width: 280px; max-width: 380px;
    background: #fff; border: 1.5px solid #e1e7ef; border-radius: 14px;
    box-shadow: 0 8px 28px rgba(0,0,0,.14);
    padding: .9rem 1.1rem;
    display: flex; align-items: flex-start; gap: .8rem;
    transform: translateY(20px); opacity: 0;
    transition: transform .28s ease, opacity .28s ease;
    pointer-events: none;
}
.hk-toast.show { transform: translateY(0); opacity: 1; pointer-events: auto; }
.hk-toast-icon { font-size: 1.2rem; flex-shrink: 0; margin-top: 1px; }
.hk-toast-msg  { font-size: .8rem; font-weight: 700; color: #1c2536; }
.hk-toast-sub  { font-size: .72rem; color: #64748b; margin-top: 2px; }
.hk-toast.t-success { border-left: 4px solid #22c55e; }
.hk-toast.t-error   { border-left: 4px solid #ef4444; }
.hk-toast.t-info    { border-left: 4px solid #6366f1; }

/* Spinner */
.hk-spinner { width: 14px; height: 14px; border: 2px solid rgba(99,102,241,.25); border-top-color: #6366f1; border-radius: 50%; animation: hkspin .7s linear infinite; display: inline-block; }
@keyframes hkspin { to{transform:rotate(360deg)} }
</style>

<div class="hk-page">

    <!-- ── Page Header ── -->
    <div class="hk-header">
        <div class="hk-header-left">
            <div class="hk-header-icon"><i class="bi bi-keyboard"></i></div>
            <div>
                <div class="hk-header-title">Hotkey Settings</div>
                <div class="hk-header-sub">Customize system keyboard shortcuts · Changes are saved to the database and logged</div>
            </div>
        </div>
        <div class="hk-header-actions">
            <button class="hk-btn hk-btn-secondary hk-btn-lg" onclick="openResetAllConfirm()">
                <i class="bi bi-arrow-counterclockwise"></i> Reset All to Defaults
            </button>
        </div>
    </div>

    <!-- ── Stats ── -->
    <?php
    $total   = count($hotkeys);
    $active  = count(array_filter($hotkeys, fn($h) => !empty($h['is_active'])));
    $inactive= $total - $active;
    ?>
    <div class="hk-stats">
        <div class="hk-stat">
            <div class="hk-stat-icon" style="background:#eef0ff;color:#6366f1;"><i class="bi bi-keyboard"></i></div>
            <div><div class="hk-stat-val"><?= $total ?></div><div class="hk-stat-lbl">Total Hotkeys</div></div>
        </div>
        <div class="hk-stat">
            <div class="hk-stat-icon" style="background:#dcfce7;color:#16a34a;"><i class="bi bi-check-circle-fill"></i></div>
            <div><div class="hk-stat-val"><?= $active ?></div><div class="hk-stat-lbl">Active</div></div>
        </div>
        <div class="hk-stat">
            <div class="hk-stat-icon" style="background:#fef2f2;color:#dc2626;"><i class="bi bi-slash-circle"></i></div>
            <div><div class="hk-stat-val"><?= $inactive ?></div><div class="hk-stat-lbl">Disabled</div></div>
        </div>
        <div class="hk-stat">
            <div class="hk-stat-icon" style="background:#fff7ed;color:#ea580c;"><i class="bi bi-shield-lock-fill"></i></div>
            <div><div class="hk-stat-val">Admin</div><div class="hk-stat-lbl">Only Role</div></div>
        </div>
    </div>

    <!-- ── Usage tip ── -->
    <div class="hk-card" style="border-left:4px solid #6366f1;">
        <div style="padding:.9rem 1.2rem;display:flex;align-items:flex-start;gap:.8rem;">
            <i class="bi bi-info-circle-fill" style="color:#6366f1;font-size:1.05rem;margin-top:2px;flex-shrink:0;"></i>
            <div style="font-size:.78rem;color:#374151;line-height:1.7;">
                <strong>How to use:</strong> Press the assigned combination anywhere in the system (when logged in as Admin) to trigger the action instantly.
                Click <strong>Edit</strong> to change a shortcut, <strong>Test</strong> to try it live, and toggle the switch to enable or disable a hotkey without deleting it.
                Browser-reserved shortcuts (e.g. <kbd style="font-family:monospace;background:#f1f5f9;padding:1px 5px;border-radius:4px;font-size:.75rem;">Ctrl+W</kbd>, <kbd style="font-family:monospace;background:#f1f5f9;padding:1px 5px;border-radius:4px;font-size:.75rem;">Ctrl+T</kbd>) cannot be assigned.
            </div>
        </div>
    </div>

    <!-- ── Main Table ── -->
    <div class="hk-card">
        <div class="hk-card-head">
            <div class="hk-card-title"><i class="bi bi-keyboard"></i> System Keyboard Shortcuts</div>
            <div style="font-size:.72rem;color:#94a3b8;">Ctrl = Control key &nbsp;·&nbsp; Shift = Shift key &nbsp;·&nbsp; Alt = Alt / Option key</div>
        </div>
        <div style="overflow-x:auto;">
        <table class="hk-table">
            <thead>
                <tr>
                    <th style="width:36%;">Function</th>
                    <th style="width:22%;">Current Shortcut</th>
                    <th style="width:10%;text-align:center;">Active</th>
                    <th style="width:32%;text-align:center;">Actions</th>
                </tr>
            </thead>
            <tbody id="hkTableBody">
            <?php foreach ($hotkeys as $hk):
                $ico    = $icons[$hk['function_key']] ?? 'bi-keyboard';
                $active = !empty($hk['is_active']);
                $combo  = comboLabel($hk);
                $rowCls = $active ? '' : 'hk-inactive';

                // Icon bg colours cycling
                $iconColors = [
                    'open_dashboard'  => ['#eef0ff','#6366f1'],
                    'add_record'      => ['#dcfce7','#16a34a'],
                    'add_payment'     => ['#fef9c3','#a16207'],
                    'view_reports'    => ['#dbeafe','#1d4ed8'],
                    'search_records'  => ['#f0fdf4','#15803d'],
                    'open_reminders'  => ['#fef3c7','#d97706'],
                    'open_settings'   => ['#f3f4f6','#374151'],
                    'open_hotkeys'    => ['#ede9fe','#7c3aed'],
                    'change_password' => ['#fff1f2','#e11d48'],
                    'logout'          => ['#fef2f2','#dc2626'],
                ];
                [$ibg, $icol] = $iconColors[$hk['function_key']] ?? ['#f0f4f8','#64748b'];
            ?>
            <tr id="hkRow<?= $hk['id'] ?>" class="<?= $rowCls ?>">
                <td>
                    <div class="hk-fn">
                        <div class="hk-fn-icon" style="background:<?= $ibg ?>;color:<?= $icol ?>;">
                            <i class="bi <?= $ico ?>"></i>
                        </div>
                        <div>
                            <div class="hk-fn-name"><?= htmlspecialchars($hk['label']) ?></div>
                            <div class="hk-fn-desc"><?= htmlspecialchars($hk['description']) ?></div>
                        </div>
                    </div>
                </td>
                <td>
                    <div class="hk-combo" id="hkCombo<?= $hk['id'] ?>">
                        <?php
                        $parts = [];
                        if (!empty($hk['ctrl']))     $parts[] = ['Ctrl',  true,  'mod'];
                        if (!empty($hk['shift']))    $parts[] = ['Shift', true,  'mod'];
                        if (!empty($hk['alt']))      $parts[] = ['Alt',   true,  'alt-m'];
                        if (!empty($hk['key_char'])) $parts[] = [strtoupper($hk['key_char']), false, ''];
                        foreach ($parts as $idx => [$lbl, $isMod, $cls]): ?>
                            <?php if ($idx > 0): ?><span class="hk-plus">+</span><?php endif; ?>
                            <span class="hk-key <?= $cls ?>"><?= htmlspecialchars($lbl) ?></span>
                        <?php endforeach; ?>
                    </div>
                </td>
                <td style="text-align:center;">
                    <label class="hk-toggle" title="<?= $active ? 'Click to disable' : 'Click to enable' ?>">
                        <input type="checkbox" <?= $active ? 'checked' : '' ?>
                               onchange="toggleHotkey(<?= $hk['id'] ?>, this.checked)">
                        <span class="hk-toggle-slider"></span>
                    </label>
                </td>
                <td>
                    <div style="display:flex;align-items:center;gap:.4rem;justify-content:center;flex-wrap:wrap;">
                        <button class="hk-btn hk-btn-edit"
                                onclick="openEditModal(<?= htmlspecialchars(json_encode($hk)) ?>)">
                            <i class="bi bi-pencil-fill"></i> Edit
                        </button>
                        <button class="hk-btn hk-btn-test"
                                onclick="openTestModal(<?= htmlspecialchars(json_encode($hk)) ?>)">
                            <i class="bi bi-play-circle-fill"></i> Test
                        </button>
                        <button class="hk-btn hk-btn-reset"
                                onclick="resetOneHotkey(<?= $hk['id'] ?>, '<?= htmlspecialchars($hk['label']) ?>')">
                            <i class="bi bi-arrow-counterclockwise"></i>
                        </button>
                    </div>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>

</div><!-- /.hk-page -->

<!-- ═══════════════════════════════════════════════════════════
     EDIT MODAL
═══════════════════════════════════════════════════════════ -->
<div class="hk-modal-overlay" id="editModal">
    <div class="hk-modal">
        <div class="hk-modal-head">
            <div class="hk-modal-head-title"><i class="bi bi-keyboard"></i> Edit Hotkey</div>
            <button class="hk-modal-close" onclick="closeModal('editModal')"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="hk-modal-body">

            <input type="hidden" id="editHkId">

            <!-- Function name display -->
            <div style="display:flex;align-items:center;gap:.7rem;padding:.7rem .9rem;background:#f8fafc;border-radius:10px;margin-bottom:1rem;border:1.5px solid #e1e7ef;">
                <i class="bi bi-info-circle" style="color:#6366f1;font-size:.95rem;"></i>
                <div>
                    <div style="font-size:.75rem;font-weight:700;color:#1c2536;" id="editFnLabel">—</div>
                    <div style="font-size:.68rem;color:#64748b;" id="editFnDesc">—</div>
                </div>
            </div>

            <!-- Modifiers -->
            <label style="font-size:.7rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#64748b;display:block;margin-bottom:.5rem;">
                Modifier Keys <span style="color:#ef4444;">*</span>
            </label>
            <div class="hk-mod-grid">
                <label class="hk-mod-check">
                    <input type="checkbox" id="editCtrl"> Ctrl
                </label>
                <label class="hk-mod-check">
                    <input type="checkbox" id="editShift"> Shift
                </label>
                <label class="hk-mod-check">
                    <input type="checkbox" id="editAlt"> Alt
                </label>
            </div>

            <!-- Key capture -->
            <label style="font-size:.7rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#64748b;display:block;margin-bottom:.5rem;">
                Key Character <span style="color:#ef4444;">*</span>
            </label>
            <input type="text" id="editKeyChar" class="hk-key-input" maxlength="3"
                   placeholder="Press a key or type it (e.g. D)"
                   readonly>
            <div style="font-size:.68rem;color:#94a3b8;margin-top:.35rem;">
                Click the field and press a key to capture it automatically.
            </div>

            <!-- Preview -->
            <div class="hk-preview-wrap">
                <div class="hk-preview-label">Live Preview</div>
                <div id="hkPreviewCombo">
                    <span class="hk-key" style="opacity:.3;">—</span>
                </div>
            </div>

        </div>
        <div class="hk-modal-foot">
            <button class="hk-btn hk-btn-secondary" onclick="closeModal('editModal')">Cancel</button>
            <button class="hk-btn hk-btn-primary" id="editSaveBtn" onclick="saveHotkey()">
                <i class="bi bi-floppy-fill"></i> Save Hotkey
            </button>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════
     TEST MODAL
═══════════════════════════════════════════════════════════ -->
<div class="hk-modal-overlay" id="testModal">
    <div class="hk-modal">
        <div class="hk-modal-head">
            <div class="hk-modal-head-title"><i class="bi bi-play-circle-fill"></i> Test Hotkey</div>
            <button class="hk-modal-close" onclick="closeModal('testModal')"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="hk-modal-body">
            <div style="text-align:center;padding:.5rem 0 .8rem;">
                <div style="font-size:.75rem;color:#64748b;margin-bottom:.7rem;">Testing shortcut for:</div>
                <div style="font-size:.9rem;font-weight:700;color:#1c2536;" id="testFnLabel">—</div>
            </div>

            <div style="background:#f8fafc;border:1.5px dashed #c7d2fe;border-radius:12px;padding:1rem;text-align:center;margin-bottom:1rem;">
                <div style="font-size:.65rem;color:#94a3b8;font-weight:600;text-transform:uppercase;letter-spacing:.07em;margin-bottom:.5rem;">Assigned shortcut</div>
                <div id="testComboDisplay" class="hk-combo" style="justify-content:center;"></div>
            </div>

            <div class="hk-test-zone open" id="testZone">
                <div style="font-size:.75rem;font-weight:700;color:#166534;">🎯 Press the shortcut now to test it</div>
                <div class="hk-test-result" id="testResult">Waiting for keypress…</div>
            </div>
        </div>
        <div class="hk-modal-foot">
            <button class="hk-btn hk-btn-secondary" onclick="closeModal('testModal')">Close</button>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════
     RESET ALL CONFIRM MODAL
═══════════════════════════════════════════════════════════ -->
<div class="hk-modal-overlay" id="resetAllModal">
    <div class="hk-modal" style="max-width:400px;">
        <div class="hk-modal-head">
            <div class="hk-modal-head-title"><i class="bi bi-arrow-counterclockwise"></i> Reset All Hotkeys</div>
            <button class="hk-modal-close" onclick="closeModal('resetAllModal')"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="hk-modal-body">
            <div style="text-align:center;padding:.5rem 0;">
                <div style="font-size:2.5rem;margin-bottom:.8rem;">⚠️</div>
                <div style="font-size:.88rem;font-weight:700;color:#1c2536;margin-bottom:.5rem;">Reset ALL hotkeys to defaults?</div>
                <div style="font-size:.78rem;color:#64748b;line-height:1.7;">This will overwrite every custom shortcut and restore the original system defaults. This action will be recorded in the audit log.</div>
            </div>
        </div>
        <div class="hk-modal-foot">
            <button class="hk-btn hk-btn-secondary" onclick="closeModal('resetAllModal')">Cancel</button>
            <button class="hk-btn hk-btn-danger hk-btn-lg" id="resetAllConfirmBtn" onclick="doResetAll()">
                <i class="bi bi-arrow-counterclockwise"></i> Yes, Reset All
            </button>
        </div>
    </div>
</div>

<!-- ── Toast ── -->
<div class="hk-toast" id="hkToast">
    <span class="hk-toast-icon" id="hkToastIcon"></span>
    <div>
        <div class="hk-toast-msg" id="hkToastMsg"></div>
        <div class="hk-toast-sub" id="hkToastSub"></div>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════
     JS
═══════════════════════════════════════════════════════════ -->
<script>
/* ── Shared helpers ───────────────────────────────────────────────────── */
const AJAX_URL = 'hotkey_ajax.php';

let _toastTimer = null;
function showToast(type, msg, sub) {
    const t = document.getElementById('hkToast');
    const icons = { success:'✅', error:'❌', info:'ℹ️' };
    t.className = 'hk-toast t-' + type;
    document.getElementById('hkToastIcon').textContent = icons[type] || 'ℹ️';
    document.getElementById('hkToastMsg').textContent  = msg;
    document.getElementById('hkToastSub').textContent  = sub || '';
    t.classList.add('show');
    clearTimeout(_toastTimer);
    _toastTimer = setTimeout(() => t.classList.remove('show'), 5500);
    t.onclick = () => t.classList.remove('show');
}

function openModal(id)  { document.getElementById(id).classList.add('open'); }
function closeModal(id) {
    document.getElementById(id).classList.remove('open');
    if (id === 'testModal') stopTestListening();
    if (id === 'editModal') stopKeyCapture();
}

function buildComboHTML(ctrl, shift, alt, key) {
    const parts = [];
    if (ctrl)  parts.push(['Ctrl',  'mod']);
    if (shift) parts.push(['Shift', 'mod']);
    if (alt)   parts.push(['Alt',   'alt-m']);
    if (key)   parts.push([key.toUpperCase(), '']);
    return parts.map((p, i) =>
        (i > 0 ? '<span class="hk-plus">+</span>' : '') +
        `<span class="hk-key ${p[1]}">${p[0]}</span>`
    ).join('');
}

function refreshCombo(rowId, ctrl, shift, alt, key) {
    const el = document.getElementById('hkCombo' + rowId);
    if (el) el.innerHTML = buildComboHTML(ctrl, shift, alt, key);
}

function setRowActive(rowId, active) {
    const row = document.getElementById('hkRow' + rowId);
    if (!row) return;
    if (active) row.classList.remove('hk-inactive');
    else        row.classList.add('hk-inactive');
}

/* ── TOGGLE ───────────────────────────────────────────────────────────── */
function toggleHotkey(id, isActive) {
    fetch(AJAX_URL, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'toggle', id, is_active: isActive })
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            setRowActive(id, isActive);
            showToast('success', isActive ? 'Hotkey Enabled' : 'Hotkey Disabled', d.message);
        } else {
            showToast('error', 'Toggle Failed', d.message);
        }
    })
    .catch(() => showToast('error', 'Network Error', 'Could not reach the server.'));
}

/* ── EDIT MODAL ───────────────────────────────────────────────────────── */
let _editCapturing = false;

function openEditModal(hk) {
    document.getElementById('editHkId').value      = hk.id;
    document.getElementById('editFnLabel').textContent = hk.label;
    document.getElementById('editFnDesc').textContent  = hk.description;
    document.getElementById('editCtrl').checked  = !!+hk.ctrl;
    document.getElementById('editShift').checked = !!+hk.shift;
    document.getElementById('editAlt').checked   = !!+hk.alt;
    document.getElementById('editKeyChar').value  = hk.key_char ? hk.key_char.toUpperCase() : '';
    updatePreview();
    openModal('editModal');
    startKeyCapture();
}

function updatePreview() {
    const ctrl  = document.getElementById('editCtrl').checked;
    const shift = document.getElementById('editShift').checked;
    const alt   = document.getElementById('editAlt').checked;
    const key   = document.getElementById('editKeyChar').value.trim();
    const el    = document.getElementById('hkPreviewCombo');
    if (!ctrl && !shift && !alt && !key) {
        el.innerHTML = '<span class="hk-key" style="opacity:.3;">—</span>';
    } else {
        el.innerHTML = buildComboHTML(ctrl, shift, alt, key || '?');
    }
}

// Attach live preview to modifier checkboxes
['editCtrl','editShift','editAlt'].forEach(id => {
    document.getElementById(id).addEventListener('change', updatePreview);
});

/* Key capture ── click the input field → next keydown sets the value */
function startKeyCapture() {
    const inp = document.getElementById('editKeyChar');
    inp.classList.add('capturing');
    inp.placeholder = '▶ Press a key…';
    _editCapturing = true;
    inp.addEventListener('keydown', _captureKey);
}
function stopKeyCapture() {
    const inp = document.getElementById('editKeyChar');
    inp.classList.remove('capturing');
    inp.placeholder = 'Press a key or type it (e.g. D)';
    _editCapturing = false;
    inp.removeEventListener('keydown', _captureKey);
}
function _captureKey(e) {
    e.preventDefault();
    // Ignore pure modifier key presses
    if (['Control','Shift','Alt','Meta'].includes(e.key)) return;
    const key = e.key.length === 1 ? e.key.toUpperCase() : e.key;
    document.getElementById('editKeyChar').value = key;
    stopKeyCapture();
    updatePreview();
}
document.getElementById('editKeyChar').addEventListener('click', () => {
    stopKeyCapture();
    startKeyCapture();
});
document.getElementById('editKeyChar').addEventListener('input', function() {
    this.value = this.value.toUpperCase();
    updatePreview();
});

/* ── SAVE ────────────────────────────────────────────────────────────── */
function saveHotkey() {
    const id      = parseInt(document.getElementById('editHkId').value);
    const ctrl    = document.getElementById('editCtrl').checked;
    const shift   = document.getElementById('editShift').checked;
    const alt     = document.getElementById('editAlt').checked;
    const keyChar = document.getElementById('editKeyChar').value.trim();

    if (!keyChar) { showToast('error', 'Missing Key', 'Please specify a key character.'); return; }
    if (!ctrl && !shift && !alt) { showToast('error', 'Modifier Required', 'At least one modifier (Ctrl/Shift/Alt) is required.'); return; }

    const btn = document.getElementById('editSaveBtn');
    btn.disabled = true;
    btn.innerHTML = '<span class="hk-spinner"></span> Saving…';

    fetch(AJAX_URL, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'save', id, ctrl, shift, alt, key_char: keyChar })
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            closeModal('editModal');
            const hk = d.hotkey;
            refreshCombo(hk.id, +hk.ctrl, +hk.shift, +hk.alt, hk.key_char);
            showToast('success', 'Hotkey Saved', `Updated to ${buildComboText(+hk.ctrl,+hk.shift,+hk.alt,hk.key_char)}`);
            // Reload global hotkeys engine
            if (typeof loadHotkeys === 'function') loadHotkeys();
        } else {
            showToast('error', 'Save Failed', d.message);
        }
    })
    .catch(() => showToast('error', 'Network Error', 'Could not reach the server.'))
    .finally(() => {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-floppy-fill"></i> Save Hotkey';
    });
}

function buildComboText(ctrl, shift, alt, key) {
    const parts = [];
    if (ctrl)  parts.push('Ctrl');
    if (shift) parts.push('Shift');
    if (alt)   parts.push('Alt');
    if (key)   parts.push(key.toUpperCase());
    return parts.join('+');
}

/* ── RESET ONE ────────────────────────────────────────────────────────── */
function resetOneHotkey(id, label) {
    if (!confirm(`Reset "${label}" to its default shortcut?`)) return;
    fetch(AJAX_URL, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'reset_default', id })
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            const hk = d.hotkey;
            refreshCombo(hk.id, +hk.ctrl, +hk.shift, +hk.alt, hk.key_char);
            setRowActive(hk.id, true);
            // Sync toggle checkbox
            const cb = document.querySelector(`#hkRow${hk.id} .hk-toggle input`);
            if (cb) cb.checked = true;
            showToast('success', 'Reset to Default', d.message);
            if (typeof loadHotkeys === 'function') loadHotkeys();
        } else {
            showToast('error', 'Reset Failed', d.message);
        }
    })
    .catch(() => showToast('error', 'Network Error', 'Could not reach the server.'));
}

/* ── RESET ALL ────────────────────────────────────────────────────────── */
function openResetAllConfirm() { openModal('resetAllModal'); }

function doResetAll() {
    const btn = document.getElementById('resetAllConfirmBtn');
    btn.disabled = true;
    btn.innerHTML = '<span class="hk-spinner"></span> Resetting…';

    fetch(AJAX_URL, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'reset_all' })
    })
    .then(r => r.json())
    .then(d => {
        closeModal('resetAllModal');
        if (d.success) {
            showToast('success', 'All Reset', 'All hotkeys restored to system defaults. Reloading…');
            setTimeout(() => location.reload(), 1400);
        } else {
            showToast('error', 'Reset Failed', d.message);
        }
    })
    .catch(() => {
        closeModal('resetAllModal');
        showToast('error', 'Network Error', 'Could not reach the server.');
    })
    .finally(() => {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-arrow-counterclockwise"></i> Yes, Reset All';
    });
}

/* ── TEST MODAL ───────────────────────────────────────────────────────── */
let _testHk        = null;
let _testListening = false;

function openTestModal(hk) {
    _testHk = hk;
    document.getElementById('testFnLabel').textContent = hk.label;
    document.getElementById('testComboDisplay').innerHTML = buildComboHTML(+hk.ctrl, +hk.shift, +hk.alt, hk.key_char);
    document.getElementById('testResult').textContent = 'Waiting for keypress…';
    document.getElementById('testResult').style.color = '#166534';
    openModal('testModal');
    startTestListening();
}

function startTestListening() {
    _testListening = true;
    document.addEventListener('keydown', _testKeyHandler);
}
function stopTestListening() {
    _testListening = false;
    document.removeEventListener('keydown', _testKeyHandler);
}

function _testKeyHandler(e) {
    if (!_testHk || !_testListening) return;
    const hk     = _testHk;
    const pressed = (e.ctrlKey  === !!+hk.ctrl)  &&
                    (e.shiftKey === !!+hk.shift) &&
                    (e.altKey   === !!+hk.alt)   &&
                    (e.key.toUpperCase() === (hk.key_char || '').toUpperCase());

    const resultEl = document.getElementById('testResult');
    if (pressed) {
        e.preventDefault();
        resultEl.textContent = '✅ Match! Shortcut detected correctly.';
        resultEl.style.color = '#166534';
    } else {
        resultEl.textContent = `❌ No match. You pressed: ${buildComboText(e.ctrlKey,e.shiftKey,e.altKey,e.key)}`;
        resultEl.style.color = '#dc2626';
    }
}

/* ── Close modals on overlay click ───────────────────────────────────── */
document.querySelectorAll('.hk-modal-overlay').forEach(ov => {
    ov.addEventListener('click', function(e) {
        if (e.target === this) closeModal(this.id);
    });
});

/* ── ESC closes open modals ──────────────────────────────────────────── */
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        document.querySelectorAll('.hk-modal-overlay.open').forEach(m => closeModal(m.id));
    }
});
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>