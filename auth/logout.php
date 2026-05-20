<?php
/**
 * Logout Handler
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';

// Log the logout - only if user exists in database
if (isset($_SESSION['user_id'])) {
    $userId = $_SESSION['user_id'];
    
    // Check if user still exists in database before logging
    $db->query("SELECT id FROM users WHERE id = :id");
    $db->bind(':id', $userId);
    $user = $db->single();
    
    // Only log audit if user exists
    if ($user) {
        try {
            logAudit($userId, 'logout', 'User logged out');
        } catch (Exception $e) {
            // Log error but don't prevent logout
            error_log("Audit logging failed during logout: " . $e->getMessage());
        }
    }
}

// Destroy session
session_unset();
clearRememberToken($_SESSION['user_id'] ?? null);
session_destroy();

// Redirect to home
header('Location: ../index.php');
exit;
