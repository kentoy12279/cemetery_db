<?php
/**
 * Hotkey Session Check — AJAX Endpoint
 * Cemetery Records and Payment Management System
 *
 * Called by admin_hotkey.js on every page.
 * Returns JSON: { loggedIn, role, hotkey, reason? }
 * Also enforces the 20-minute inactivity timeout server-side.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate');

define('HOTKEY_SESSION_TIMEOUT', 1200); // 20 minutes in seconds

// ── Inactivity guard ─────────────────────────────────────────────────────────
if (isset($_SESSION['last_activity'])) {
    $idle = time() - (int)$_SESSION['last_activity'];
    if ($idle > HOTKEY_SESSION_TIMEOUT) {
        if (isset($_SESSION['user_id'])) {
            try {
                logAudit($_SESSION['user_id'], 'auto_logout', 'Session timed out after inactivity');
            } catch (Exception $e) {}
        }
        session_unset();
        session_destroy();
        echo json_encode([
            'loggedIn' => false,
            'role'     => null,
            'hotkey'   => 'ctrl+shift+a',
            'reason'   => 'timeout',
        ]);
        exit;
    }
}

// Refresh activity timestamp on every hotkey check
if (isset($_SESSION['user_id'])) {
    $_SESSION['last_activity'] = time();
}

// ── Load admin's saved hotkey from DB ────────────────────────────────────────
$hotkey = 'ctrl+shift+a'; // default
if (isset($_SESSION['user_id']) && isset($_SESSION['user_role']) && $_SESSION['user_role'] === 'admin') {
    try {
        $db->query("SELECT setting_value FROM admin_settings
                    WHERE user_id = :uid AND setting_key = 'dashboard_hotkey'
                    LIMIT 1");
        $db->bind(':uid', (int)$_SESSION['user_id']);
        $row = $db->single();
        if ($row && !empty($row['setting_value'])) {
            $hotkey = $row['setting_value'];
        }
    } catch (Exception $e) {
        // table may not exist yet on fresh install — use default
    }
}

echo json_encode([
    'loggedIn' => isLoggedIn(),
    'role'     => $_SESSION['user_role'] ?? null,
    'hotkey'   => $hotkey,
]);