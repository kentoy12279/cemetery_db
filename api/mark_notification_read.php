<?php
/**
 * API to mark a single notification as read
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';

// Set content type to JSON
header('Content-Type: application/json');

// Check if user is logged in
if (!isLoggedIn()) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

// Get notification ID from request
$notificationId = isset($_GET['id']) ? intval($_GET['id']) : 0;

if ($notificationId > 0) {
    $result = markNotificationAsRead($notificationId, $_SESSION['user_id']);
    
    if ($result) {
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Failed to mark notification as read']);
    }
} else {
    echo json_encode(['success' => false, 'error' => 'Invalid notification ID']);
}

