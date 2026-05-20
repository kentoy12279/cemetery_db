<?php
/**
 * contact_support_ajax.php
 * ─────────────────────────────────────────────────────────────────────────────
 * Place at: /Cemetery_system/ajax/contact_support_ajax.php
 *
 * Shared endpoint — works for both /admin/ and /staff/ panels.
 * ─────────────────────────────────────────────────────────────────────────────
 */

/* ── 1. Capture EVERYTHING so no stray bytes break JSON output ────────────── */
ob_start();

/* ── 2. Load config — tries every common path automatically ──────────────── */
$_found = false;
foreach ([
    __DIR__ . '/../includes/config.php',
    __DIR__ . '/../includes/init.php',
    __DIR__ . '/../config/config.php',
    __DIR__ . '/../config.php',
    __DIR__ . '/../init.php',
] as $_path) {
    if (file_exists($_path)) {
        require_once $_path;
        $_found = true;
        break;
    }
}

/* ── 3. Discard any whitespace / BOM the config may have printed ─────────── */
ob_clean();

/* ── 4. All output from here is pure JSON ────────────────────────────────── */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('X-Content-Type-Options: nosniff');

/* ── 5. Config not found ─────────────────────────────────────────────────── */
if (!$_found) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server config error. Contact the developer.']);
    exit;
}

/* ── 6. Session must already be started by config.php.
        If for some reason it wasn't, start it now. ─────────────────────────*/
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* ── 7. Auth guard ───────────────────────────────────────────────────────── */
$_loggedIn = (function_exists('isLoggedIn') && isLoggedIn())
          || !empty($_SESSION['user_id']);          // fallback

if (!$_loggedIn) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthenticated. Please log in again.']);
    exit;
}

/* ── 8. POST only ────────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

/* ── 9. Section guard ────────────────────────────────────────────────────── */
if (trim($_POST['section'] ?? '') !== 'contact_support') {
    echo json_encode(['success' => false, 'message' => 'Unknown section.']);
    exit;
}

/* ── 10. Collect & validate inputs ──────────────────────────────────────── */
$subject  = trim($_POST['cs_subject']  ?? '');
$message  = trim($_POST['cs_message']  ?? '');
$category = trim($_POST['cs_category'] ?? 'general');

if ($subject === '') {
    echo json_encode(['success' => false, 'message' => 'Please enter a subject.']);
    exit;
}
if ($message === '') {
    echo json_encode(['success' => false, 'message' => 'Please enter your message.']);
    exit;
}
if (mb_strlen($subject) > 120) {
    echo json_encode(['success' => false, 'message' => 'Subject too long (max 120 chars).']);
    exit;
}
if (mb_strlen($message) > 2000) {
    echo json_encode(['success' => false, 'message' => 'Message too long (max 2000 chars).']);
    exit;
}

$allowed = ['general','bug','access','payment','record','other'];
if (!in_array($category, $allowed, true)) {
    $category = 'general';
}

/* ── 11. Resolve user info ───────────────────────────────────────────────── */
$userId    = (function_exists('getCurrentUserId') ? getCurrentUserId() : null)
           ?? $_SESSION['user_id']
           ?? 0;
$userName  = $_SESSION['user_name']  ?? 'Unknown';
$userEmail = $_SESSION['user_email'] ?? '';
$userRole  = (function_exists('isAdmin') && isAdmin()) ? 'Admin' : 'Staff';

/* ── 12. Save to DB ──────────────────────────────────────────────────────── */
try {
    global $db;

    if (empty($db)) {
        throw new \RuntimeException('$db is not available. Check config.php.');
    }

    /* Auto-create table if missing */
    $db->query("
        CREATE TABLE IF NOT EXISTS `support_tickets` (
            `id`         INT UNSIGNED     NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `user_id`    INT UNSIGNED     NOT NULL DEFAULT 0,
            `user_name`  VARCHAR(120)     NOT NULL DEFAULT '',
            `user_email` VARCHAR(180)     NOT NULL DEFAULT '',
            `user_role`  VARCHAR(20)      NOT NULL DEFAULT 'Staff',
            `category`   VARCHAR(40)      NOT NULL DEFAULT 'general',
            `subject`    VARCHAR(120)     NOT NULL,
            `message`    TEXT             NOT NULL,
            `status`     VARCHAR(20)      NOT NULL DEFAULT 'open',
            `created_at` DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP
                                          ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
    $db->execute();

    /* Insert ticket */
    $db->query("
        INSERT INTO `support_tickets`
            (`user_id`, `user_name`, `user_email`, `user_role`,
             `category`, `subject`, `message`)
        VALUES
            (:uid, :uname, :uemail, :urole, :cat, :subj, :msg)
    ");
    $db->bind(':uid',   $userId);
    $db->bind(':uname', $userName);
    $db->bind(':uemail',$userEmail);
    $db->bind(':urole', $userRole);
    $db->bind(':cat',   $category);
    $db->bind(':subj',  $subject);
    $db->bind(':msg',   $message);
    $db->execute();

    $ticketId = $db->lastInsertId();

} catch (\Throwable $e) {
    error_log('[ContactSupport] ' . $e->getMessage());
    echo json_encode([
        'success' => false,
        'message' => 'Database error: ' . $e->getMessage(),
    ]);
    exit;
}

/* ── 13. Optional audit log (non-fatal) ─────────────────────────────────── */
try {
    $logMsg = "Support ticket #{$ticketId} by {$userName} ({$userRole}): [{$category}] {$subject}";
    if (function_exists('logAudit'))      { logAudit('contact_support', $logMsg); }
    elseif (function_exists('writeAuditLog')) { writeAuditLog($userId, 'contact_support', $logMsg); }
} catch (\Throwable $_) { /* non-critical */ }

/* ── 14. Success ─────────────────────────────────────────────────────────── */
echo json_encode([
    'success'   => true,
    'ticket_id' => (int) $ticketId,
    'message'   => 'Your message has been sent successfully. We will get back to you shortly.',
]);
exit;