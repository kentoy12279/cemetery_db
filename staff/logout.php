<?php
/**
 * Staff Logout
 * Destroys session and redirects to login page
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Log before destroying (if DB available)
if (isset($_SESSION['user_id'])) {
    try {
        require_once __DIR__ . '/../config/database.php';
        require_once __DIR__ . '/../config/functions.php';
        $uid = $_SESSION['user_id'];
        logAudit($uid, 'logout', 'Staff logged out');
    } catch (Exception $e) {
        // Silently fail if DB unavailable
    }
}

// Clear session data
$_SESSION = [];

// Destroy session cookie
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(), '', time() - 42000,
        $params['path'], $params['domain'],
        $params['secure'], $params['httponly']
    );
}

session_destroy();

// Redirect to login
header('Location: ../login.php?logout=1');
exit;
?>