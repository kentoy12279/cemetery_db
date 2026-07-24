<?php
/**
 * Log Reminder Action — AJAX Endpoint
 * Saves print/email actions to reminder_logs
 * POST JSON: { record_id, action_type, reminder_type, urgency_label, recipient_email? }
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

header('Content-Type: application/json; charset=utf-8');

function jsonOut(bool $ok, string $msg): void {
    echo json_encode(['success' => $ok, 'message' => $msg]);
    exit;
}

requireStaff();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonOut(false, 'Method not allowed.');
}

$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) {
    jsonOut(false, 'Invalid payload.');
}

$recordId     = isset($data['record_id'])      ? (int)$data['record_id']                : 0;
$actionType   = isset($data['action_type'])    ? trim($data['action_type'])             : '';
$reminderType = isset($data['reminder_type'])  ? sanitize($data['reminder_type'])       : '';
$urgencyLabel = isset($data['urgency_label'])  ? sanitize($data['urgency_label'])       : '';
$recipientEmail = isset($data['recipient_email']) ? sanitize($data['recipient_email']) : null;

if ($recordId <= 0) {
    jsonOut(false, 'Invalid record ID.');
}

if (!in_array($actionType, ['email', 'print'], true)) {
    jsonOut(false, 'Invalid action type. Must be "email" or "print".');
}

global $db;

$sentBy = $_SESSION['email'] ?? $_SESSION['name'] ?? 'staff';

try {
    $db->query("
        INSERT INTO reminder_logs
            (record_id, action_type, sent_at, sent_by, recipient_email, reminder_type, urgency_label)
        VALUES
            (:record_id, :action_type, NOW(), :sent_by, :recipient_email, :reminder_type, :urgency_label)
    ");
    $db->bind(':record_id',       $recordId);
    $db->bind(':action_type',     $actionType);
    $db->bind(':sent_by',         $sentBy);
    $db->bind(':recipient_email', $recipientEmail);
    $db->bind(':reminder_type',   $reminderType);
    $db->bind(':urgency_label',   $urgencyLabel);
    $db->execute();

    jsonOut(true, 'Logged successfully.');
} catch (\Throwable $e) {
    error_log('log_reminder.php insert failed: ' . $e->getMessage());
    jsonOut(false, 'Database error: ' . $e->getMessage());
}