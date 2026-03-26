<?php
/**
 * API to get notifications for the current user
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';

// Set content type to JSON
header('Content-Type: application/json');

// Check if user is logged in
if (!isLoggedIn()) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized', 'notifications' => [], 'unread_count' => 0]);
    exit;
}

$userId = $_SESSION['user_id'];
$limit = isset($_GET['limit']) ? intval($_GET['limit']) : 10;
$unreadOnly = isset($_GET['unread_only']) && $_GET['unread_only'] === 'true';

// Get notifications
$notifications = getNotifications($userId, $limit, $unreadOnly);

// Get unread count
$unreadCount = getUnreadNotificationCount($userId);

// Format notifications for display
$formattedNotifications = [];
foreach ($notifications as $notification) {
    $formattedNotifications[] = [
        'id' => $notification['id'],
        'type' => $notification['type'],
        'title' => $notification['title'],
        'message' => $notification['message'],
        'link' => $notification['link'],
        'is_read' => (bool)$notification['is_read'],
        'created_at' => $notification['created_at'],
        'time_ago' => getTimeAgo($notification['created_at'])
    ];
}

echo json_encode([
    'success' => true,
    'notifications' => $formattedNotifications,
    'unread_count' => $unreadCount
]);

/**
 * Get time ago string for notifications
 */
function getTimeAgo($datetime) {
    $timestamp = strtotime($datetime);
    $diff = time() - $timestamp;
    
    if ($diff < 60) {
        return 'Just now';
    } elseif ($diff < 3600) {
        $mins = floor($diff / 60);
        return $mins . ' minute' . ($mins > 1 ? 's' : '') . ' ago';
    } elseif ($diff < 86400) {
        $hours = floor($diff / 3600);
        return $hours . ' hour' . ($hours > 1 ? 's' : '') . ' ago';
    } elseif ($diff < 604800) {
        $days = floor($diff / 86400);
        return $days . ' day' . ($days > 1 ? 's' : '') . ' ago';
    } else {
        return date('M j, Y', $timestamp);
    }
}

