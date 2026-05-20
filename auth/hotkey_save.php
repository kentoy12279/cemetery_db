<?php
/**
 * Save Admin Hotkey Setting — AJAX Endpoint
 * Cemetery Records and Payment Management System
 *
 * POST body (JSON): { "hotkey": "ctrl+shift+a" }
 * Returns JSON: { success, message, hotkey? }
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

header('Content-Type: application/json');

// Must be authenticated admin
if (!isLoggedIn() || !isAdmin()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

$raw    = file_get_contents('php://input');
$data   = json_decode($raw, true);
$hotkey = isset($data['hotkey']) ? strtolower(trim($data['hotkey'])) : '';

// ── Validate ─────────────────────────────────────────────────────────────────
if (strlen($hotkey) < 3 || strlen($hotkey) > 50) {
    echo json_encode(['success' => false, 'message' => 'Invalid hotkey length.']);
    exit;
}

$parts       = explode('+', $hotkey);
$modifiers   = ['ctrl', 'alt', 'shift'];
$hasModifier = false;
$hasMainKey  = false;

foreach ($parts as $p) {
    if (in_array($p, $modifiers, true)) {
        $hasModifier = true;
    } else {
        $hasMainKey = true;
    }
}

if (!$hasModifier || !$hasMainKey) {
    echo json_encode(['success' => false, 'message' => 'Hotkey must include at least one modifier (Ctrl/Alt/Shift) and one key.']);
    exit;
}

// ── Upsert into admin_settings table ────────────────────────────────────────
$userId = (int)$_SESSION['user_id'];

try {
    // Create table on first use (graceful first-run, no migration needed)
    $db->query("CREATE TABLE IF NOT EXISTS admin_settings (
        id            INT AUTO_INCREMENT PRIMARY KEY,
        user_id       INT NOT NULL,
        setting_key   VARCHAR(100) NOT NULL,
        setting_value VARCHAR(255) NOT NULL,
        updated_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_user_setting (user_id, setting_key)
    )");
    $db->execute();

    $db->query("INSERT INTO admin_settings (user_id, setting_key, setting_value)
                VALUES (:uid, 'dashboard_hotkey', :val)
                ON DUPLICATE KEY UPDATE setting_value = :val2, updated_at = NOW()");
    $db->bind(':uid',  $userId);
    $db->bind(':val',  $hotkey);
    $db->bind(':val2', $hotkey);
    $db->execute();

    logAudit($userId, 'hotkey_updated', 'Admin changed dashboard hotkey to: ' . $hotkey);

    echo json_encode(['success' => true, 'message' => 'Hotkey saved successfully.', 'hotkey' => $hotkey]);

} catch (Exception $e) {
    error_log('hotkey_save error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Failed to save hotkey. Please try again.']);
}