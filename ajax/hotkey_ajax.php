<?php
/**
 * Hotkey Settings — AJAX Endpoint
 * Cemetery Records & Payment Management System
 *
 * Actions (POST JSON body, field "action"):
 *   get_all       → returns all hotkeys
 *   save          → saves one hotkey row
 *   reset_default → restores one hotkey to its default
 *   reset_all     → restores every hotkey to defaults
 *   toggle        → enable / disable a hotkey
 *
 * Security: requireAdmin() must pass; every write is logged to audit_logs.
 *
 * Place at: /cemetery_system/admin/hotkey_ajax.php
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

// ── Helpers ───────────────────────────────────────────────────────────────────
function jsonOut(bool $ok, string $msg, array $extra = []): void
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array_merge(['success' => $ok, 'message' => $msg], $extra));
    exit;
}

function auditLog(string $action, string $detail): void
{
    global $db;
    try {
        $uid   = $_SESSION['user_id'] ?? 0;
        $uname = $_SESSION['user_name'] ?? 'Admin';
        $db->query("INSERT INTO audit_logs (user_id, user_name, action, details, created_at)
                    VALUES (:uid, :uname, :action, :detail, NOW())");
        $db->bind(':uid',    (int)$uid);
        $db->bind(':uname',  $uname);
        $db->bind(':action', $action);
        $db->bind(':detail', $detail);
        $db->execute();
    } catch (\Throwable $e) {
        error_log('Hotkey audit log failed: ' . $e->getMessage());
    }
}

// ── Defaults table (used for reset) ──────────────────────────────────────────
const DEFAULTS = [
    'open_dashboard'  => ['label'=>'Open Dashboard',   'ctrl'=>1,'shift'=>1,'alt'=>0,'key_char'=>'D','url'=>'dashboard.php',       'description'=>'Navigate to the Admin Dashboard'],
    'add_record'      => ['label'=>'Add New Record',   'ctrl'=>1,'shift'=>1,'alt'=>0,'key_char'=>'N','url'=>'add_record.php',       'description'=>'Open the Add New Record form'],
    'add_payment'     => ['label'=>'Add Payment',      'ctrl'=>1,'shift'=>1,'alt'=>0,'key_char'=>'P','url'=>'payments_history.php', 'description'=>'Open the Add Payment form'],
    'view_reports'    => ['label'=>'View Reports',     'ctrl'=>1,'shift'=>1,'alt'=>0,'key_char'=>'R','url'=>'reports.php',          'description'=>'Navigate to the Reports page'],
    'search_records'  => ['label'=>'Search Records',   'ctrl'=>1,'shift'=>0,'alt'=>0,'key_char'=>'K','url'=>'',                    'description'=>'Focus the global search bar'],
    'open_reminders'  => ['label'=>'Open Reminders',   'ctrl'=>1,'shift'=>1,'alt'=>0,'key_char'=>'M','url'=>'reminders.php',       'description'=>'Navigate to the Reminders page'],
    'open_settings'   => ['label'=>'Open Settings',    'ctrl'=>1,'shift'=>1,'alt'=>0,'key_char'=>'S','url'=>'settings.php',        'description'=>'Navigate to System Settings'],
    'open_hotkeys'    => ['label'=>'Hotkey Settings',  'ctrl'=>1,'shift'=>1,'alt'=>0,'key_char'=>'H','url'=>'hotkey_settings.php', 'description'=>'Open the Hotkey Settings page'],
    'change_password' => ['label'=>'Change Password',  'ctrl'=>1,'shift'=>1,'alt'=>0,'key_char'=>'W','url'=>'change_password.php', 'description'=>'Navigate to the Change Password page'],
    'logout'          => ['label'=>'Logout',           'ctrl'=>1,'shift'=>1,'alt'=>0,'key_char'=>'L','url'=>'../auth/logout.php',  'description'=>'Securely log out of the system'],
];

// ── Browser-conflicting combinations to reject ────────────────────────────────
const BLOCKED_COMBOS = [
    // Ctrl-only browser shortcuts that must never be overridden
    'ctrl_0_0_W','ctrl_0_0_T','ctrl_0_0_N','ctrl_0_0_Tab',
    'ctrl_0_0_F4','ctrl_0_0_R','ctrl_0_0_F5','ctrl_0_0_A',
    'ctrl_0_0_C','ctrl_0_0_V','ctrl_0_0_X','ctrl_0_0_Z',
    'ctrl_0_0_Y','ctrl_0_0_F',
];

function comboKey(int $ctrl, int $shift, int $alt, string $key): string
{
    return ($ctrl  ? 'ctrl'  : '0') . '_' .
           ($shift ? 'shift' : '0') . '_' .
           ($alt   ? 'alt'   : '0') . '_' . strtoupper(trim($key));
}

// ── Auth ──────────────────────────────────────────────────────────────────────
requireAdmin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonOut(false, 'Method not allowed.');
}

$raw  = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) { jsonOut(false, 'Invalid payload.'); }

global $db;
$action = trim($data['action'] ?? '');

// ═════════════════════════════════════════════════════════════════════════════
// GET ALL
// ═════════════════════════════════════════════════════════════════════════════
if ($action === 'get_all') {
    $db->query("SELECT * FROM system_hotkeys ORDER BY id ASC");
    $rows = $db->resultSet() ?: [];
    jsonOut(true, '', ['hotkeys' => $rows]);
}

// ═════════════════════════════════════════════════════════════════════════════
// SAVE ONE
// ═════════════════════════════════════════════════════════════════════════════
if ($action === 'save') {
    $id       = (int)($data['id']       ?? 0);
    $ctrl     = (int)!empty($data['ctrl']);
    $shift    = (int)!empty($data['shift']);
    $alt      = (int)!empty($data['alt']);
    $keyChar  = strtoupper(trim($data['key_char'] ?? ''));

    // Validation
    if ($id <= 0)           jsonOut(false, 'Invalid hotkey ID.');
    if ($keyChar === '')    jsonOut(false, 'Key character is required.');
    if (!$ctrl && !$shift && !$alt) jsonOut(false, 'At least one modifier (Ctrl, Shift, Alt) is required.');

    // Check browser conflict
    $combo = comboKey($ctrl, $shift, $alt, $keyChar);
    if (in_array($combo, BLOCKED_COMBOS)) {
        jsonOut(false, "The combination you chose conflicts with a reserved browser shortcut and cannot be used.");
    }

    // Check duplicate (excluding self)
    $db->query("SELECT id FROM system_hotkeys WHERE ctrl=:c AND shift=:s AND alt=:a AND key_char=:k AND id != :id AND is_active=1");
    $db->bind(':c', $ctrl); $db->bind(':s', $shift); $db->bind(':a', $alt);
    $db->bind(':k', $keyChar); $db->bind(':id', $id);
    $dupe = $db->single();
    if ($dupe) { jsonOut(false, 'That hotkey combination is already assigned to another function.'); }

    // Fetch old value for audit
    $db->query("SELECT label, ctrl, shift, alt, key_char FROM system_hotkeys WHERE id=:id");
    $db->bind(':id', $id);
    $old = $db->single();

    // Update
    $db->query("UPDATE system_hotkeys SET ctrl=:c, shift=:s, alt=:a, key_char=:k, updated_at=NOW() WHERE id=:id");
    $db->bind(':c', $ctrl); $db->bind(':s', $shift); $db->bind(':a', $alt);
    $db->bind(':k', $keyChar); $db->bind(':id', $id);
    $db->execute();

    $oldStr = buildComboStr((int)($old['ctrl']??0),(int)($old['shift']??0),(int)($old['alt']??0),$old['key_char']??'');
    $newStr = buildComboStr($ctrl, $shift, $alt, $keyChar);
    auditLog('HOTKEY_SAVE', "Updated hotkey '{$old['label']}': {$oldStr} → {$newStr}");

    // Return updated row
    $db->query("SELECT * FROM system_hotkeys WHERE id=:id");
    $db->bind(':id', $id);
    $updated = $db->single();
    jsonOut(true, 'Hotkey saved successfully.', ['hotkey' => $updated]);
}

// ═════════════════════════════════════════════════════════════════════════════
// RESET ONE
// ═════════════════════════════════════════════════════════════════════════════
if ($action === 'reset_default') {
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) jsonOut(false, 'Invalid ID.');

    $db->query("SELECT function_key, label FROM system_hotkeys WHERE id=:id");
    $db->bind(':id', $id);
    $row = $db->single();
    if (!$row) jsonOut(false, 'Hotkey not found.');

    $fk = $row['function_key'];
    $def = DEFAULTS[$fk] ?? null;
    if (!$def) jsonOut(false, 'No default defined for this hotkey.');

    $db->query("UPDATE system_hotkeys SET ctrl=:c, shift=:s, alt=:a, key_char=:k, is_active=1, updated_at=NOW() WHERE id=:id");
    $db->bind(':c', $def['ctrl']); $db->bind(':s', $def['shift']);
    $db->bind(':a', $def['alt']);  $db->bind(':k', $def['key_char']);
    $db->bind(':id', $id);
    $db->execute();

    auditLog('HOTKEY_RESET', "Reset hotkey '{$row['label']}' to default.");

    $db->query("SELECT * FROM system_hotkeys WHERE id=:id");
    $db->bind(':id', $id);
    jsonOut(true, "Reset to default.", ['hotkey' => $db->single()]);
}

// ═════════════════════════════════════════════════════════════════════════════
// RESET ALL
// ═════════════════════════════════════════════════════════════════════════════
if ($action === 'reset_all') {
    foreach (DEFAULTS as $fk => $def) {
        $db->query("UPDATE system_hotkeys SET ctrl=:c, shift=:s, alt=:a, key_char=:k, is_active=1, updated_at=NOW() WHERE function_key=:fk");
        $db->bind(':c', $def['ctrl']); $db->bind(':s', $def['shift']);
        $db->bind(':a', $def['alt']);  $db->bind(':k', $def['key_char']);
        $db->bind(':fk', $fk);
        $db->execute();
    }
    auditLog('HOTKEY_RESET_ALL', 'Reset ALL hotkeys to system defaults.');
    jsonOut(true, 'All hotkeys have been reset to defaults.');
}

// ═════════════════════════════════════════════════════════════════════════════
// TOGGLE ACTIVE
// ═════════════════════════════════════════════════════════════════════════════
if ($action === 'toggle') {
    $id    = (int)($data['id']     ?? 0);
    $state = (int)!empty($data['is_active']);
    if ($id <= 0) jsonOut(false, 'Invalid ID.');

    $db->query("SELECT label FROM system_hotkeys WHERE id=:id");
    $db->bind(':id', $id);
    $row = $db->single();

    $db->query("UPDATE system_hotkeys SET is_active=:s, updated_at=NOW() WHERE id=:id");
    $db->bind(':s', $state); $db->bind(':id', $id);
    $db->execute();

    $verb = $state ? 'Enabled' : 'Disabled';
    auditLog('HOTKEY_TOGGLE', "{$verb} hotkey '{$row['label']}'.");
    jsonOut(true, "{$verb} successfully.", ['is_active' => $state]);
}

jsonOut(false, 'Unknown action.');

// ── Utility ───────────────────────────────────────────────────────────────────
function buildComboStr(int $ctrl, int $shift, int $alt, string $key): string
{
    $parts = [];
    if ($ctrl)  $parts[] = 'Ctrl';
    if ($shift) $parts[] = 'Shift';
    if ($alt)   $parts[] = 'Alt';
    $parts[] = strtoupper($key);
    return implode('+', $parts);
}