

<?php
/**
 * Utility Functions - Cemetery System
 * LGU-Compliant Payment Logic
 *
 * FIXES vs previous version:
 *  - Removed orphaned `return $db->resultSet();` after formatDateTime()
 *  - Removed duplicate getRecordYearsPaid() (was defined twice, second one overwrote the first)
 *  - Fixed computeTransactionStatus() which had a floating code block with no function wrapper
 *  - Completed getPaymentsHistory() computeTransactionStatus reference
 *  - Full LGU Rules:
 *      • New burial → min 5-year advance required
 *      • Existing record → yearly payments, duplicate year prevention
 *      • Penalty = Amount × 25% if overdue
 *      • Status engine: Active / Due / Delinquent / For Pull-Out
 */

require_once 'database.php';
require_once 'constants.php';


// ============================================
// SESSION MANAGEMENT
// ============================================

/**
 * Initialize Session
 */
function initializeSession() {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
}
// ============================================
// CSRF PROTECTION
// ============================================

/**
 * Generate (or reuse) a per-session CSRF token.
 * Call inside every form that modifies data:
 *   echo csrfTokenField();
 */
function csrfToken(): string {
    initializeSession();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Emit a hidden <input> for inclusion inside every mutating <form>.
 */
function csrfTokenField(): string {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

/**
 * Validate the token submitted with a POST request.
 * Call at the very top of every action file that processes POST data.
 * Terminates with HTTP 403 on failure.
 *
 * Usage:
 *   validateCsrfToken();          // reads $_POST['csrf_token']
 */
function validateCsrfToken(): void {
    initializeSession();
    $submitted = $_POST['csrf_token'] ?? '';
    $expected  = $_SESSION['csrf_token'] ?? '';

    if (
        empty($submitted) ||
        empty($expected) ||
        !hash_equals($expected, $submitted)
    ) {
        http_response_code(403);
        die('Invalid or missing CSRF token. Request blocked.');
    }
}

// ============================================
// PAYMENT LOCK FUNCTIONS
// ============================================

/**
 * Check if a payment is locked
 */
function isPaymentLocked($paymentId)
{
    global $db;

    $db->query("SELECT is_locked FROM payments WHERE id = :id LIMIT 1");
    $db->bind(':id', (int)$paymentId);
    $result = $db->single();

    return $result ? (bool)$result['is_locked'] : false;
}


/**
 * Lock a payment
 */
function lockPayment($paymentId, $userId, $reason = '')
{
    global $db;

    $db->query("
        UPDATE payments
        SET 
            is_locked = 1,
            locked_by = :user,
            locked_at = NOW(),
            lock_reason = :reason
        WHERE id = :id
    ");

    $db->bind(':user', (int)$userId);
    $db->bind(':reason', sanitize($reason));
    $db->bind(':id', (int)$paymentId);

    return $db->execute();
}


/**
 * Unlock a payment
 */
function unlockPayment($paymentId, $userId = null)
{
    global $db;

    $db->query("
        UPDATE payments
        SET 
            is_locked = 0,
            locked_by = NULL,
            locked_at = NULL,
            lock_reason = NULL
        WHERE id = :id
    ");

    $db->bind(':id', (int)$paymentId);
    return $db->execute();
}

// ============================================
// INPUT SANITIZATION & VALIDATION
// ============================================

/**
 * Sanitize input data (XSS protection, trim, strip tags)
 */
function sanitize($input) {
    if (is_array($input)) {
        return array_map('sanitize', $input);
    }
    return htmlspecialchars(trim(strip_tags($input)), ENT_QUOTES, 'UTF-8');
}

/**
 * Validate Email Format
 */
function validateEmail($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL) && strlen($email) <= 254;
}

/**
 * Validate Password (8+ chars, upper, lower, number, special)
 */
function validatePassword($password) {
    if (strlen($password) < 8)             return false;
    if (!preg_match('/[A-Z]/', $password)) return false;
    if (!preg_match('/[a-z]/', $password)) return false;
    if (!preg_match('/\d/', $password))    return false;
    if (!preg_match('/[^A-Za-z0-9]/', $password)) return false;
    return true;
}

// ============================================
// PASSWORD FUNCTIONS
// ============================================

function hashPassword($password) {
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]);
}

function verifyPassword($password, $hash) {
    return password_verify($password, $hash);
}

// ============================================
// OTP & EMAIL FUNCTIONS
// ============================================

function generateOTP($length = 6) {
    $chars = '0123456789';
    $otp   = '';
    for ($i = 0; $i < $length; $i++) {
        $otp .= $chars[rand(0, strlen($chars) - 1)];
    }
    return $otp;
}

function sendEmail($to, $subject, $body, $isHTML = true) {
    $autoloadPath = dirname(__FILE__) . '/../vendor/autoload.php';
    if (!file_exists($autoloadPath)) {
        error_log("PHPMailer autoload not found.");
        return false;
    }
    require_once $autoloadPath;
    $mail = new PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = defined('SMTP_HOST')     ? SMTP_HOST     : 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = defined('SMTP_USERNAME') ? SMTP_USERNAME : '';
        $mail->Password   = defined('SMTP_PASSWORD') ? SMTP_PASSWORD : '';
        $mail->SMTPSecure = 'tls';
        $mail->Port       = defined('SMTP_PORT')     ? SMTP_PORT     : 587;
        $mail->setFrom(
            defined('SMTP_FROM_EMAIL') ? SMTP_FROM_EMAIL : 'noreply@example.com',
            defined('SMTP_FROM_NAME')  ? SMTP_FROM_NAME  : 'Cemetery Record & Payment Management System'
        );
        $mail->addAddress($to);
        $mail->isHTML($isHTML);
        $mail->Subject = $subject;
        $mail->Body    = $body;
        $mail->send();
        return true;
    } catch (Exception $e) {
        error_log("Mailer Error: " . $mail->ErrorInfo);
        return false;
    }
}

function sendOTPEmail($email, $otp, $purpose) {
    $subject = 'Cemetery System - OTP Verification';
    $body    = "
    <html><body style='font-family:Arial,sans-serif;'>
        <div style='max-width:500px;margin:auto;padding:20px;border:1px solid #eee;border-radius:8px;'>
            <h2 style='color:#2c3e50;'>Cemetery Records Management System</h2>
            <p>Your OTP for <strong>$purpose</strong> is:</p>
            <div style='font-size:2rem;font-weight:bold;color:#e74c3c;letter-spacing:8px;text-align:center;padding:16px;background:#fff5f5;border-radius:8px;'>$otp</div>
            <p style='margin-top:16px;'><strong>Expires in 1 minutes.</strong></p>
            <p style='color:#999;font-size:0.8rem;'>If you did not request this OTP, please ignore this email.</p>
        </div>
    </body></html>";
    return sendEmail($email, $subject, $body);
}

function storeOTP($email, $otp, $purpose) {
    global $db;
    $db->query("DELETE FROM otp_verification WHERE email = :email AND purpose = :purpose");
    $db->bind(':email', $email);
    $db->bind(':purpose', $purpose);
    $db->execute();

    $expiresAt = date('Y-m-d H:i:s', strtotime('+1 minutes'));
    $db->query("INSERT INTO otp_verification (email, otp, purpose, expires_at) VALUES (:email, :otp, :purpose, :expires)");
    $db->bind(':email', $email);
    $db->bind(':otp', $otp);
    $db->bind(':purpose', $purpose);
    $db->bind(':expires', $expiresAt);
    return $db->execute();
}

function verifyOTP($email, $otp, $purpose) {
    global $db;
    $db->query("SELECT * FROM otp_verification WHERE email = :email AND otp = :otp AND purpose = :purpose AND expires_at > NOW()");
    $db->bind(':email', $email);
    $db->bind(':otp', $otp);
    $db->bind(':purpose', $purpose);
    $result = $db->single();
    if ($result) {
        $db->query("DELETE FROM otp_verification WHERE id = :id");
        $db->bind(':id', $result['id']);
        $db->execute();
        return true;
    }
    return false;
}

function isOTPExpired($email, $purpose) {
    global $db;
    $db->query("SELECT expires_at FROM otp_verification WHERE email = :email AND purpose = :purpose LIMIT 1");
    $db->bind(':email', $email);
    $db->bind(':purpose', $purpose);
    $result = $db->single();
    if (!$result) return true;
    return strtotime($result['expires_at']) <= time();
}

// ============================================
// RECORD CODE & ID GENERATION
// ============================================

function generateRecordCode($prefix = 'CEM') {
    global $db;
    
    $year = date('Y');
    $db->query("SELECT record_code FROM cemetery_records WHERE record_code LIKE :pattern ORDER BY id DESC LIMIT 1");
    $db->bind(':pattern', $prefix . '-' . $year . '-%');
    $result  = $db->single();
    $nextSeq = 1;
    if ($result && !empty($result['record_code'])) {
        $parts       = explode('-', $result['record_code']);
        $lastSeqStr  = end($parts);
        if (is_numeric($lastSeqStr)) {
            $nextSeq = intval($lastSeqStr) + 1;
        }
    }
    return strtoupper($prefix) . '-' . $year . '-' . str_pad($nextSeq, 6, '0', STR_PAD_LEFT);
}

function generateControlNumber() {
    global $db;
    $year = date('Y');
    $db->query("SELECT record_code FROM cemetery_records WHERE record_code LIKE :pattern ORDER BY id DESC LIMIT 1");
    $db->bind(':pattern', 'CEM-' . $year . '-%');
    $result  = $db->single();
    $nextSeq = 1;
    if ($result && $result['record_code']) {
        $parts      = explode('-', $result['record_code']);
        $lastSeq    = end($parts);
        if (is_numeric($lastSeq)) $nextSeq = intval($lastSeq) + 1;
    }
    return 'CEM-' . $year . '-' . str_pad($nextSeq, 6, '0', STR_PAD_LEFT);
}

// ============================================
// CEMETERY RECORD FUNCTIONS
// ============================================

function getRecordById($recordId) {
    global $db;
    $db->query("SELECT * FROM cemetery_records WHERE id = :id LIMIT 1");
    $db->bind(':id', (int)$recordId);
    return $db->single();
}

function getRecordByCode($recordCode) {
    global $db;
    $db->query("SELECT * FROM cemetery_records WHERE record_code = :code LIMIT 1");
    $db->bind(':code', sanitize($recordCode));
    return $db->single();
}

function checkRecordCodeExists($recordCode) {
    global $db;
    $db->query("SELECT id FROM cemetery_records WHERE record_code = :code LIMIT 1");
    $db->bind(':code', sanitize($recordCode));
    $result = $db->single();
    return $result ? $result['id'] : false;
}

function getAllRecords($page = 1, $limit = 20) {
    global $db;
    $offset = ($page - 1) * $limit;
    $db->query("SELECT * FROM cemetery_records ORDER BY created_at DESC LIMIT :limit OFFSET :offset");
    $db->bind(':limit', (int)$limit);
    $db->bind(':offset', (int)$offset);
    return $db->resultSet();
}

function countRecords() {
    global $db;
    $db->query("SELECT COUNT(*) as count FROM cemetery_records");
    $result = $db->single();
    return $result['count'] ?? 0;
}

function adminExists() {
    global $db;
    $db->query("SELECT id FROM users WHERE role = 'admin' LIMIT 1");
    $db->execute();
    return $db->rowCount() > 0;
}

function lockRecord($recordId, $userId, $reason = '') {
    global $db;
    $db->query("UPDATE cemetery_records SET is_locked = 1, locked_by = :locked_by, lock_reason = :reason WHERE id = :id");
    $db->bind(':locked_by', (int)$userId);
    $db->bind(':reason', sanitize($reason));
    $db->bind(':id', (int)$recordId);
    return $db->execute();
}

function unlockRecord($recordId) {
    global $db;
    $db->query("UPDATE cemetery_records SET is_locked = 0, locked_by = NULL, lock_reason = NULL WHERE id = :id");
    $db->bind(':id', (int)$recordId);
    return $db->execute();
}

function isRecordLocked($recordId) {
    global $db;
    $db->query("SELECT is_locked FROM cemetery_records WHERE id = :id LIMIT 1");
    $db->bind(':id', (int)$recordId);
    $result = $db->single();
    return $result ? (bool)$result['is_locked'] : false;
}


/**
 * ════════════════════════════════════════════════════════════════
 * ADD THESE FUNCTIONS TO: config/functions.php
 * (paste anywhere below the existing AUTHENTICATION FUNCTIONS block)
 * ════════════════════════════════════════════════════════════════
 */

// ============================================
// STAFF PROVISIONING (Admin creates account)
// ============================================

/**
 * Generate a strong temporary password that satisfies validatePassword()
 */
function generateTempPassword($length = 10) {
    $upper   = 'ABCDEFGHJKLMNPQRSTUVWXYZ'; // no I/O to avoid confusion
    $lower   = 'abcdefghijkmnopqrstuvwxyz';
    $numbers = '23456789';                  // no 0/1 to avoid confusion
    $special = '!@#$%&*';

    $password  = $upper[random_int(0, strlen($upper) - 1)];
    $password .= $lower[random_int(0, strlen($lower) - 1)];
    $password .= $numbers[random_int(0, strlen($numbers) - 1)];
    $password .= $special[random_int(0, strlen($special) - 1)];

    $all = $upper . $lower . $numbers . $special;
    for ($i = strlen($password); $i < $length; $i++) {
        $password .= $all[random_int(0, strlen($all) - 1)];
    }

    return str_shuffle($password);
}

/**
 * Admin creates a staff account directly (no self-registration).
 * Account is created active immediately, with a temp password and
 * force_password_change=1 so the staff member MUST set a new
 * password before they can use any part of the system.
 *
 * Returns: ['success'=>bool, 'user_id'=>int, 'temp_password'=>string, 'error'=>string]
 */
function createStaffAccount($email, $adminId) {
    global $db;

    $email = trim($email);

    if (!validateEmail($email)) {
        return ['success' => false, 'error' => 'Please enter a valid email address.'];
    }
    if (getUserByEmail($email)) {
        return ['success' => false, 'error' => 'An account with this email already exists.'];
    }

    $tempPassword = generateTempPassword();
    $hash         = hashPassword($tempPassword);

    try {
       // ✅ Fix — only the column name changes, :password placeholder stays the same:
$db->query("INSERT INTO users
                (email, password_hash, role, status, force_password_change, created_by, created_at)
            VALUES
                (:email, :password, 'staff', 'active', 1, :admin, NOW())");
        $db->bind(':email',    $email);
        $db->bind(':password', $hash);
        $db->bind(':admin',    (int)$adminId);

        if (!$db->execute()) {
            return ['success' => false, 'error' => 'Database error: could not create account.'];
        }

        $newId = $db->lastInsertId();
        logAudit($adminId, 'create_staff', "Created staff account ID $newId ($email)");

        // Try to email the credentials; if email fails, admin still gets
        // the temp password back to hand over manually/verbally.
        $emailSent = sendStaffWelcomeEmail($email, $tempPassword);

        return [
            'success'       => true,
            'user_id'       => $newId,
            'temp_password' => $tempPassword,
            'email_sent'    => $emailSent,
        ];
    } catch (Exception $e) {
        error_log('createStaffAccount error: ' . $e->getMessage());
        return ['success' => false, 'error' => 'Failed to create account: ' . $e->getMessage()];
    }
}

/**
 * Admin resets an existing staff member's password to a new temp
 * password and forces them to change it on next login.
 */
function resetStaffPassword($userId, $adminId) {
    global $db;

    $user = getUserById($userId);
    if (!$user || $user['role'] !== 'staff') {
        return ['success' => false, 'error' => 'Staff account not found.'];
    }

    $tempPassword = generateTempPassword();
    $hash         = hashPassword($tempPassword);

    $db->query("UPDATE users SET password = :password, force_password_change = 1 WHERE id = :id");
    $db->bind(':password', $hash);
    $db->bind(':id', (int)$userId);

    if (!$db->execute()) {
        return ['success' => false, 'error' => 'Failed to reset password.'];
    }

    logAudit($adminId, 'reset_staff_password', "Reset password for staff ID $userId ({$user['email']})");
    $emailSent = sendStaffWelcomeEmail($user['email'], $tempPassword, true);

    return ['success' => true, 'temp_password' => $tempPassword, 'email_sent' => $emailSent];
}

/**
 * Sends the temp password to the staff member.
 * $isReset = true changes the wording slightly for password resets.
 */
function sendStaffWelcomeEmail($email, $tempPassword, $isReset = false) {
    $siteName = defined('SITE_NAME') ? SITE_NAME : 'Cemetery Records Management System';
    $loginUrl = (defined('SITE_URL') ? SITE_URL : '') . '/auth/login.php';

    $heading = $isReset ? 'Your Password Has Been Reset' : 'Welcome to ' . $siteName;
    $intro   = $isReset
        ? 'An administrator has reset your account password.'
        : 'An administrator has created a staff account for you.';

    $subject = $isReset ? "$siteName - Password Reset" : "$siteName - Your Staff Account";
    $body = "
    <html><body style='font-family:Arial,sans-serif;'>
        <div style='max-width:520px;margin:auto;padding:24px;border:1px solid #eee;border-radius:8px;'>
            <h2 style='color:#0d1b2a;'>$heading</h2>
            <p>Hello,</p>
            <p>$intro Use the temporary password below to log in. You will be required to set a new password immediately after logging in.</p>
            <table style='width:100%;margin:16px 0;border-collapse:collapse;'>
                <tr><td style='padding:6px 0;color:#5a6483;font-size:.85rem;'>Email</td><td style='padding:6px 0;font-weight:700;'>" . htmlspecialchars($email) . "</td></tr>
                <tr><td style='padding:6px 0;color:#5a6483;font-size:.85rem;'>Temporary Password</td>
                    <td style='padding:6px 0;'><span style='font-family:monospace;font-size:1.1rem;font-weight:800;background:#f0f9ff;color:#0369a1;padding:4px 10px;border-radius:6px;'>" . htmlspecialchars($tempPassword) . "</span></td></tr>
            </table>
            <p><a href='" . htmlspecialchars($loginUrl) . "' style='display:inline-block;background:#0d1b2a;color:#fff;padding:10px 20px;border-radius:8px;text-decoration:none;font-weight:700;'>Log In Now</a></p>
            <p style='color:#999;font-size:.8rem;margin-top:18px;'>For security, this temporary password should be changed as soon as you log in — you'll be prompted automatically. If you did not expect this email, please contact your administrator.</p>
        </div>
    </body></html>";

    return sendEmail($email, $subject, $body);
}

// ============================================
// FORCED PASSWORD CHANGE GUARD
// ============================================

/**
 * Call this from requireAdmin() / requireStaff() (see patch below).
 * Redirects to the appropriate change-password page if the logged-in
 * user still has force_password_change = 1, EXCEPT when they are
 * already on that change-password page (avoids a redirect loop).
 */
function enforcePasswordChangeIfNeeded() {
    global $db;

    $uid = getCurrentUserId();
    if (!$uid) return;

    // Don't redirect if we're already on a change-password page
    $currentFile = basename(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '');
    if (in_array($currentFile, ['change_password.php', 'logout.php'])) {
        return;
    }

    try {
        $db->query("SELECT force_password_change FROM users WHERE id = :id");
        $db->bind(':id', $uid);
        $row = $db->single();
    } catch (Exception $e) {
        return; // fail open rather than lock everyone out on a DB hiccup
    }

    if ($row && (int)$row['force_password_change'] === 1) {
        $target = (function_exists('isAdmin') && isAdmin())
            ? BASE_URL . '/admin/change_password.php?forced=1'
            : BASE_URL . '/staff/change_password.php?forced=1';
        header('Location: ' . $target);
        exit;
    }
}


// ============================================
// PAYMENT FUNCTIONS
// ============================================

function getConfirmedPaymentsCount($recordId = null) {
    global $db;
    $where  = "p.status IN ('Confirmed','confirmed','paid')";
    $params = [];
    if ($recordId) {
        $where .= " AND p.record_id = :record_id";
        $params[':record_id'] = $recordId;
    }
    $db->query("SELECT COUNT(*) as count FROM payments p WHERE $where");
    foreach ($params as $key => $value) {
        $db->bind($key, $value);
    }
    $result = $db->single();
    return $result['count'] ?? 0;
}

function checkORNumberExists($orNumber, $excludeRecordId = 0) {
    global $db;
    $db->query("SELECT record_id FROM payments WHERE or_number = :or_number AND record_id != :exclude_id LIMIT 1");
    $db->bind(':or_number', sanitize($orNumber));
    $db->bind(':exclude_id', (int)$excludeRecordId);
    $result = $db->single();
    return $result ? $result['record_id'] : false;
}

function checkORNumberInPayments($orNumber) {
    global $db;
    $db->query("SELECT record_id, amount, date_paid FROM payments WHERE or_number = :or_number LIMIT 1");
    $db->bind(':or_number', sanitize($orNumber));
    return $db->single();
}

function getPaymentByORNumber($orNumber) {
    global $db;
    $db->query("SELECT * FROM payments WHERE or_number = :or_number LIMIT 1");
    $db->bind(':or_number', sanitize($orNumber));
    return $db->single();
}

function getRecordPayments($recordId) {
    global $db;
    $db->query("SELECT * FROM payments WHERE record_id = :record_id ORDER BY date_paid DESC");
    $db->bind(':record_id', (int)$recordId);
    return $db->resultSet();
}

/**
 * Calculate total paid (confirmed/paid/partial)
 */
function calculateTotalPaid($recordId) {
    global $db;
    $db->query("SELECT COALESCE(SUM(amount), 0) as total_paid FROM payments WHERE record_id = :record_id AND status IN ('paid','partial','confirmed','Confirmed')");
    $db->bind(':record_id', (int)$recordId);
    $result = $db->single();
    return floatval($result['total_paid'] ?? 0);
}

/**
 * Recalculate and update record balance
 * RULE: balance = total_due - total_paid; min 0
 */
function recalculateRecordBalance($recordId) {
    global $db;
    $db->query("SELECT total_due FROM cemetery_records WHERE id = :id");
    $db->bind(':id', (int)$recordId);
    $record = $db->single();
    if (!$record) return false;

    $totalDue  = floatval($record['total_due'] ?? 0);
    $totalPaid = calculateTotalPaid($recordId);
    $balance   = max(0, $totalDue - $totalPaid);

    $db->query("UPDATE cemetery_records SET total_paid = :total_paid, balance = :balance, last_payment_update = NOW() WHERE id = :id");
    $db->bind(':total_paid', $totalPaid);
    $db->bind(':balance', $balance);
    $db->bind(':id', (int)$recordId);
    return $db->execute();
}

function calculatePaymentStatus($recordId) {
    global $db;
    $db->query("SELECT status FROM payments WHERE record_id = :record_id ORDER BY date_paid DESC, id DESC LIMIT 1");
    $db->bind(':record_id', (int)$recordId);
    $latestPayment = $db->single();

    if ($latestPayment) {
        $s = strtoupper($latestPayment['status']);
        if (in_array($s, ['PAID','FULLY_PAID','CONFIRMED']))      return 'PAID';
        if (in_array($s, ['PARTIAL','PARTIALLY_PAID']))            return 'PARTIAL';
        if (in_array($s, ['PENDING','UNPAID']))                    return 'UNPAID';
    }

    $totalPaid = calculateTotalPaid($recordId);
    if ($totalPaid > 0) {
        $record   = getRecordById($recordId);
        $totalDue = (float)($record['total_due'] ?? 0);
        return ($totalPaid >= $totalDue) ? 'PAID' : 'PARTIAL';
    }
    return 'UNPAID';
}

function getFeeByType($feeType) {
    global $db;
    $db->query("SELECT amount FROM fee_settings WHERE fee_type = :type LIMIT 1");
    $db->bind(':type', sanitize($feeType));
    $result = $db->single();
    return $result ? (float)$result['amount'] : 0;
}

function calculateMaintenanceFee($years = 1) {
    return getFeeByType('maintenance') * $years;
}

function getAcquisitionFee() {
    return getFeeByType('acquisition');
}

function getExhumationFee() {
    return getFeeByType('exhumation');
}

function isPaymentOverdue($dueDate) {
    if (!$dueDate) return false;
    return strtotime($dueDate) < time();
}

function calculateDaysOverdue($dueDate) {
    if (!$dueDate || !isPaymentOverdue($dueDate)) return 0;
    $now      = new DateTime();
    $due      = new DateTime($dueDate);
    $interval = $now->diff($due);
    return $interval->days;
}

function calculatePenalty($amount, $daysOverdue, $penaltyRate = 0.01) {
    return $amount * $penaltyRate * $daysOverdue;
}

// ============================================
// LGU PAYMENT RULES
// ============================================

/**
 * Validate new burial — must pay minimum 5 years advance.
 * Returns: ['valid' => bool, 'message' => string, 'required_amount' => float]
 */
function validateNewBurialPayment($recordId, $amountBeingPaid) {
    global $db;

    // Get maintenance fee per year
    $db->query("SELECT COALESCE(maintenance_fee, 1500) as fee FROM fee_settings LIMIT 1");
    $feeSetting = $db->single();
    $annualFee  = floatval($feeSetting['fee'] ?? 1500);

    $minRequired = $annualFee * 5; // 5-year minimum

    // Total already paid
    $alreadyPaid = calculateTotalPaid($recordId);
    $totalAfter  = $alreadyPaid + $amountBeingPaid;

    if ($totalAfter < $minRequired) {
        $remaining = $minRequired - $alreadyPaid;
        return [
            'valid'           => false,
            'message'         => "❌ Minimum 5-year payment required. Need ₱" . number_format($minRequired, 2) . ". Still short by ₱" . number_format($remaining, 2) . ".",
            'required_amount' => $minRequired,
            'annual_fee'      => $annualFee,
        ];
    }

    return [
        'valid'           => true,
        'message'         => '✅ 5-year payment satisfied.',
        'required_amount' => $minRequired,
        'annual_fee'      => $annualFee,
    ];
}

/**
 * LGU Enforce — used for form validation before saving
 */
function enforceLGURule($isNewBurial, $totalAmount, $maintenanceFee = 1500.00) {
    if (!$isNewBurial) return true;
    $required = $maintenanceFee * 5;
    return $totalAmount >= $required;
}

/**
 * Check for duplicate coverage year payment (prevent double-paying same year)
 */
function checkDuplicateCoverageYear($recordId, $coverageYear) {
    global $db;
    $db->query("SELECT id FROM payments WHERE record_id = :record_id AND coverage_year = :year AND status IN ('confirmed','paid','PAID','partial') LIMIT 1");
    $db->bind(':record_id', (int)$recordId);
    $db->bind(':year', (int)$coverageYear);
    return $db->single() !== false;
}

/**
 * Get all coverage years already paid for a record
 */
function getRecordYearsPaid($recordId) {
    global $db;
    $db->query("SELECT DISTINCT coverage_year FROM payments WHERE record_id = :record_id AND status IN ('Confirmed','confirmed','paid') ORDER BY coverage_year DESC");
    $db->bind(':record_id', (int)$recordId);
    $years = $db->resultSet();
    return array_column($years ?: [], 'coverage_year');
}

/**
 * Suggest next unpaid sequential year
 */
function getUnpaidYearsSuggestion($recordId) {
    $yearsPaid   = getRecordYearsPaid($recordId);
    $currentYear = (int)date('Y');
    if (empty($yearsPaid)) return $currentYear;
    return max($yearsPaid) + 1;
}

/**
 * Calculate 25% LGU penalty if payment is overdue ≥ 1 year
 * Returns detailed breakdown array.
 */
function calculateAdminPenalty($recordId, $baseAmount) {
    $yearsPaid   = getRecordYearsPaid($recordId);
    $currentYear = (int)date('Y');
    $latestYear  = !empty($yearsPaid) ? max($yearsPaid) : ($currentYear - 5);
    $yearsOverdue = max(0, $currentYear - $latestYear - 1);

    $penalty = 0;
    if ($yearsOverdue >= 1) {
        $penalty = $baseAmount * 0.25;
    }

    return [
        'has_penalty'        => $penalty > 0,
        'years_overdue'      => $yearsOverdue,
        'penalty_rate'       => $yearsOverdue >= 1 ? 25 : 0,
        'penalty_amount'     => round($penalty, 2),
        'original_amount'    => $baseAmount,
        'total_with_penalty' => round($baseAmount + $penalty, 2),
    ];
}

/**
 * Compute full LGU payment breakdown for a record
 * Applies 5-year minimum rule for new burials + 25% penalty for overdue
 */
function computePayment($record) {
    $startYear   = isset($record['start_date'])
        ? (int)date('Y', strtotime($record['start_date']))
        : (int)date('Y');
    $yearsPaid   = (int)($record['years_paid'] ?? 0);
    $annualRate  = (float)($record['annual_rate'] ?? defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 1500.00);
    $currentYear = (int)date('Y');

    $yearsUsed    = $currentYear - $startYear;
    $yearsOverdue = max(0, $yearsUsed - $yearsPaid);

    // LGU RULE #1: Minimum 5 years advance for new burials
    $minYearsRequired = 5;
    $yearsToPay       = max($yearsOverdue, $minYearsRequired - $yearsPaid);
    $yearsToPay       = max(0, $yearsToPay);

    $baseAmount = $yearsToPay * $annualRate;
    $penalty    = ($yearsOverdue > 0) ? $baseAmount * 0.25 : 0;
    $totalDue   = $baseAmount + $penalty;

    // Status per LGU Ordinance
    if ($yearsOverdue == 0)      $status = 'ACTIVE';
    elseif ($yearsOverdue <= 2)  $status = 'DUE';
    elseif ($yearsOverdue < 5)   $status = 'DELINQUENT';
    else                          $status = 'FOR_PULLOUT';

    return [
        'amount'        => round($totalDue, 2),
        'status'        => $status,
        'base_amount'   => round($baseAmount, 2),
        'penalty'       => round($penalty, 2),
        'years_paid'    => $yearsPaid,
        'years_to_pay'  => $yearsToPay,
        'years_overdue' => $yearsOverdue,
        'annual_rate'   => $annualRate,
    ];
}

/**
 * Compute record operational status based on years unpaid
 * 🟢 Active → Current / fully paid
 * 🟡 Due    → 1 year unpaid
 * 🔴 Delinquent → 2–4 years unpaid
 * ⚫ For Pull-Out → 5+ years unpaid
 */
function computeRecordStatus($recordId) {
    $record = getRecordById($recordId);
    if (!$record) return 'Unknown';

    $yearsUnpaid = calculateYearsUnpaid($recordId);

    if ($yearsUnpaid >= 5)      return 'For Pull-Out';
    elseif ($yearsUnpaid >= 2)  return 'Delinquent';
    elseif ($yearsUnpaid >= 1)  return 'Due';
    else                         return 'Active';
}

/**
 * Auto-update record status in DB after payment
 */
function autoUpdateRecordStatus($recordId) {
    global $db;

    $status      = computeRecordStatus($recordId);
    $totalPaid   = calculateTotalPaid($recordId);
    $record      = getRecordById($recordId);
    $totalDue    = floatval($record['total_due'] ?? 0);
    $balance     = max(0, $totalDue - $totalPaid);

    // Map to DB status
    $dbStatus = match(true) {
        $balance <= 0        => 'PAID',
        $status === 'Active' => 'PARTIAL',
        $status === 'Due'    => 'DUE',
        $status === 'Delinquent' => 'DELINQUENT',
        default              => 'FOR_PULLOUT',
    };

    $db->query("UPDATE cemetery_records SET status = :status, balance = :balance, total_paid = :total_paid, last_payment_update = NOW() WHERE id = :id");
    $db->bind(':status', $dbStatus);
    $db->bind(':balance', $balance);
    $db->bind(':total_paid', $totalPaid);
    $db->bind(':id', (int)$recordId);
    return $db->execute();
}

/**
 * Admin direct payment — always confirmed, no pending state
 * Validates: LGU 5-year rule, duplicate year, applies 25% penalty if overdue
 * Returns ['success'=>bool, 'or_number'=>string, 'payment_id'=>int, 'error'=>string, 'penalty'=>array]
 */
function adminDirectPayment($data) {
    global $db;

    $recordId     = (int)$data['record_id'];
    $payerName    = sanitize($data['payer_name']);
    $amount       = floatval($data['amount']);
    $orNumber     = sanitize($data['or_number'] ?? '');
    $datePaid     = sanitize($data['date_paid'] ?? date('Y-m-d'));
    $coverageYear = (int)($data['coverage_year'] ?? date('Y'));
    $particulars  = sanitize($data['particulars'] ?? 'Maintenance Fee');
    $remarks      = sanitize($data['remarks'] ?? '');
    $isNewBurial  = !empty($data['is_new_burial']);

    // ── VALIDATION ──────────────────────────────────────

    // 1. New burial: enforce 5-year minimum
    if ($isNewBurial) {
        $lguCheck = validateNewBurialPayment($recordId, $amount);
        if (!$lguCheck['valid']) {
            return ['success' => false, 'error' => $lguCheck['message']];
        }
    }

    // 2. Prevent duplicate coverage year
    if ($coverageYear > 0 && checkDuplicateCoverageYear($recordId, $coverageYear)) {
        return [
            'success' => false,
            'error'   => "❌ Coverage year $coverageYear is already paid for this record.",
        ];
    }

    // 3. Calculate penalty breakdown
    $penaltyInfo = calculateAdminPenalty($recordId, $amount);

    // ── TRANSACTION ─────────────────────────────────────
    try {
        $db->beginTransaction();

        // Generate OR if empty
        if (empty($orNumber)) {
            $orNumber = 'OR-' . date('Ymd') . '-' . str_pad(mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);
        }

        $dueDate         = date('Y-m-d', strtotime($datePaid . ' +1 year'));
        $previousPaid    = calculateTotalPaid($recordId);
        $record          = getRecordById($recordId);
        $totalDue        = floatval($record['total_due'] ?? 0);
        $newTotalPaid    = $previousPaid + $amount;
        $newBalance      = max(0, $totalDue - $newTotalPaid);

        // Insert payment — ALWAYS status = 'confirmed' for admin
        $db->query("INSERT INTO payments
                    (record_id, or_number, payer_name, amount, balance, date_paid,
                     coverage_year, due_date, status, particulars, remarks,
                     created_by, updated_at)
                    VALUES
                    (:record_id, :or_number, :payer_name, :amount, :balance, :date_paid,
                     :coverage_year, :due_date, 'confirmed', :particulars, :remarks,
                     :created_by, NOW())");
        $db->bind(':record_id',    $recordId);
        $db->bind(':or_number',    $orNumber);
        $db->bind(':payer_name',   $payerName);
        $db->bind(':amount',       $amount);
        $db->bind(':balance',      $newBalance);
        $db->bind(':date_paid',    $datePaid);
        $db->bind(':coverage_year',$coverageYear);
        $db->bind(':due_date',     $dueDate);
        $db->bind(':particulars',  $particulars);
        $db->bind(':remarks',      $remarks);
        $db->bind(':created_by',   getCurrentUserId());

        if (!$db->execute()) {
            throw new Exception('Payment insert failed.');
        }
        $paymentId = $db->lastInsertId();

        // If penalty applies, insert a separate penalty record
        if ($penaltyInfo['has_penalty']) {
            $penaltyAmount = $penaltyInfo['penalty_amount'];
            $db->query("INSERT INTO payments
                        (record_id, or_number, payer_name, amount, balance, date_paid,
                         coverage_year, due_date, status, particulars, remarks,
                         created_by, updated_at)
                        VALUES
                        (:record_id, :or_number, :payer_name, :amount, 0, :date_paid,
                         :coverage_year, :due_date, 'confirmed',
                         'Penalty Fee (25%)', :remarks, :created_by, NOW())");
            $db->bind(':record_id',    $recordId);
            $db->bind(':or_number',    $orNumber . '-PEN');
            $db->bind(':payer_name',   $payerName);
            $db->bind(':amount',       $penaltyAmount);
            $db->bind(':date_paid',    $datePaid);
            $db->bind(':coverage_year',$coverageYear);
            $db->bind(':due_date',     $dueDate);
            $db->bind(':remarks',      '25% LGU Penalty — ' . $penaltyInfo['years_overdue'] . ' overdue year(s)');
            $db->bind(':created_by',   getCurrentUserId());
            $db->execute();
        }

        // Update record after payment
        $dbStatus = $newBalance <= 0 ? 'PAID' : computeRecordStatus($recordId);
        $db->query("UPDATE cemetery_records
                    SET total_paid        = total_paid + :amount,
                        balance           = :new_balance,
                        status            = :status,
                        last_payment_date = :date_paid,
                        last_payment_update = NOW()
                    WHERE id = :record_id");
        $db->bind(':amount',     $amount);
        $db->bind(':new_balance',$newBalance);
        $db->bind(':status',     $dbStatus);
        $db->bind(':date_paid',  $datePaid);
        $db->bind(':record_id',  $recordId);
        $db->execute();

        // Lock if fully paid
        if ($newBalance <= 0) {
            lockRecord($recordId, getCurrentUserId(), 'Admin direct payment — fully paid');
        }

        logAudit(getCurrentUserId(), 'admin_direct_payment',
            "OR# $orNumber | Record #$recordId | Amount: ₱$amount | Type: $particulars | Year: $coverageYear");

        $db->commit();

        return [
            'success'    => true,
            'or_number'  => $orNumber,
            'payment_id' => $paymentId,
            'penalty'    => $penaltyInfo,
            'new_balance'=> $newBalance,
            'db_status'  => $dbStatus,
        ];

    } catch (Exception $e) {
        $db->rollback();
        error_log('adminDirectPayment error: ' . $e->getMessage());
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

// ============================================
// YEARS PAID / UNPAID COMPUTATION
// ============================================

function calculateYearsPaidUnpaid($recordId) {
    global $db;
    $currentYear = (int)date('Y');

    $db->query("SELECT DISTINCT coverage_year FROM payments p
                WHERE record_id = :id AND status IN ('Confirmed','confirmed','paid')
                ORDER BY coverage_year DESC");
    $db->bind(':id', (int)$recordId);
    $payments = $db->resultSet() ?: [];

    $yearsPaid = 0;
    foreach ($payments as $p) {
        $expected = $currentYear - $yearsPaid;
        if ((int)$p['coverage_year'] === $expected) {
            $yearsPaid++;
        } else {
            break;
        }
    }

    $latestPaid  = !empty($payments) ? (int)$payments[0]['coverage_year'] : $currentYear;
    $yearsUnpaid = max(0, $currentYear - $latestPaid - $yearsPaid + 1);

    return ['years_paid' => $yearsPaid, 'years_unpaid' => $yearsUnpaid];
}

function calculateYearsPaid($recordId) {
    return calculateYearsPaidUnpaid($recordId)['years_paid'] ?? 0;
}

function calculateYearsUnpaid($recordId) {
    return calculateYearsPaidUnpaid($recordId)['years_unpaid'] ?? 0;
}

// ============================================
// TYPE-SPECIFIC BALANCE HELPERS
// ============================================

/**
 * Map payment particulars to internal type key
 */
function mapParticularsToType($particulars) {
    $niche       = ['New Niche Acquisition','Lot Purchase Payment','New Niche'];
    $maintenance = ['Maintenance Fee','Annual Maintenance Payment','Overdue Payment','Penalty Fee (25%)','Delinquent Payment'];
    $exhume      = ['Exhumation Fee','Exhumation Permit','Exhumation Processing Fee','Exhume'];

    if (in_array($particulars, $niche))       return 'niche';
    if (in_array($particulars, $maintenance)) return 'maintenance';
    if (in_array($particulars, $exhume))      return 'exhume';
    return 'maintenance'; // Safe default
}

function updateTypeBalance($recordId, $type, $amount) {
    global $db;
    $paidField    = $type . '_paid';
    $balanceField = $type . '_balance';
    $amountField  = $type . '_amount';

    $db->query("UPDATE cemetery_records SET
                    $paidField    = COALESCE($paidField, 0) + :amount,
                    $balanceField = GREATEST(COALESCE($amountField, 0) - (COALESCE($paidField, 0) + :amount2), 0)
                WHERE id = :id");
    $db->bind(':amount',  $amount);
    $db->bind(':amount2', $amount);
    $db->bind(':id',      (int)$recordId);
    return $db->execute();
}

function getTypeBalance($recordId, $type) {
    global $db;
    $balanceField = $type . '_balance';
    $db->query("SELECT $balanceField FROM cemetery_records WHERE id = :id");
    $db->bind(':id', (int)$recordId);
    $result = $db->single();
    return floatval($result[$balanceField] ?? 0);
}

/**
 * Get type balance BEFORE a specific payment (historical snapshot)
 */
function getHistoricalTypeBalanceBefore($recordId, $type, $paymentId, $paymentDate) {
    global $db;
    $recordId  = (int)$recordId;
    $paymentId = (int)$paymentId;

    if (empty($paymentDate) || $paymentDate === '0000-00-00') {
        $paymentDate = date('Y-m-d');
    }

    $typeMap = [
        'niche'       => ['New Niche','New Niche Acquisition','Lot Purchase Payment'],
        'maintenance' => ['Maintenance Fee','Annual Maintenance Payment','Overdue Payment','Penalty Fee (25%)','Delinquent Payment'],
        'exhume'      => ['Exhume','Exhumation Fee','Exhumation Permit','Exhumation Processing Fee'],
    ];

    if (!isset($typeMap[$type])) return 0;

    $placeholders = [];
    foreach ($typeMap[$type] as $i => $v) {
        $placeholders[] = ":type$i";
    }
    $inClause = implode(',', $placeholders);

    $sql = "SELECT COALESCE(SUM(p.amount), 0) as paid_before
            FROM payments p
            WHERE p.record_id = :record_id
              AND p.particulars IN ($inClause)
              AND (
                  p.date_paid < :payment_date
                  OR (p.date_paid = :payment_date AND p.id < :payment_id)
              )";
    try {
        $db->query($sql);
        $db->bind(':record_id',   $recordId,   PDO::PARAM_INT);
        $db->bind(':payment_date',$paymentDate,PDO::PARAM_STR);
        $db->bind(':payment_id',  $paymentId,  PDO::PARAM_INT);
        foreach ($typeMap[$type] as $i => $v) {
            $db->bind(":type$i", $v, PDO::PARAM_STR);
        }
        $result = $db->single();
        return floatval($result['paid_before'] ?? 0);
    } catch (PDOException $e) {
        error_log("getHistoricalTypeBalanceBefore error: " . $e->getMessage());
        return 0;
    }
}

/**
 * Compute transaction-level status
 */
function computeTransactionStatus($type, $balanceAfter, $recordId) {
    $balanceAfter = floatval($balanceAfter);
    if ($balanceAfter <= 0) return 'Paid';
    if ($type === 'maintenance' && isMaintenanceOverdue3Years($recordId)) {
        return 'For Exhumation Notice';
    }
    return 'Partial';
}

function isMaintenanceOverdue3Years($recordId) {
    global $db;
    $currentYear = (int)date('Y');
    $db->query("SELECT MAX(coverage_year) as latest_maintenance
                FROM payments p
                WHERE p.record_id = :record_id
                  AND p.particulars IN ('Maintenance Fee','Annual Maintenance Payment')");
    $db->bind(':record_id', (int)$recordId);
    $result = $db->single();
    $latest = (int)($result['latest_maintenance'] ?? 0);
    return $latest > 0 && ($currentYear - $latest) >= 3;
}

// ============================================
// LOCATION & GRAVE TYPE
// ============================================

function deriveGraveType($record) {
    $layer = intval($record['layer'] ?? 0);
    if (!empty($record['niche_number'])) return 'Niche';
    if ($layer >= 1)                     return 'Layer';
    return 'Floor';
}

function validateLocationUnique($block, $lot, $layer, $excludeId = null) {
    global $db;
    $query  = "SELECT id FROM cemetery_records WHERE block = :block AND lot = :lot AND layer = :layer";
    $params = [':block' => $block, ':lot' => $lot, ':layer' => $layer];
    if ($excludeId) {
        $query          .= " AND id != :exclude";
        $params[':exclude'] = $excludeId;
    }
    $db->query($query);
    foreach ($params as $k => $v) {
        $db->bind($k, $v);
    }
    $result = $db->single();
    return !$result; // true = unique
}

// ============================================
// PAYMENT SUMMARY / HISTORY
// ============================================

function getPaymentSummary($recordId) {
    global $db;
    $db->query("SELECT
                    cr.id,
                    cr.total_due,
                    COALESCE(SUM(p.amount), 0)                                    AS total_paid,
                    (cr.total_due - COALESCE(SUM(p.amount), 0))                   AS balance
                FROM cemetery_records cr
                LEFT JOIN payments p ON cr.id = p.record_id AND p.status IN ('confirmed','paid','partial')
                WHERE cr.id = :id
                GROUP BY cr.id");
    $db->bind(':id', (int)$recordId);
    return $db->single();
}

/**
 * Get comprehensive record summary with computed fields
 */
function getRecordSummary($recordId) {
    global $db;
    $db->query("SELECT cr.*,
                    COALESCE(SUM(p.amount), 0) as total_paid_all,
                    MAX(p.date_paid)            as last_payment_date_all
                FROM cemetery_records cr
                LEFT JOIN payments p ON cr.id = p.record_id
                WHERE cr.id = :id
                GROUP BY cr.id");
    $db->bind(':id', (int)$recordId);
    $record = $db->single();

    if ($record) {
        $record['status']      = computeRecordStatus($recordId);
        $record['grave_type']  = deriveGraveType($record);
        $record['years_paid']  = calculateYearsPaid($recordId);
        $record['years_unpaid']= calculateYearsUnpaid($recordId);
    }
    return $record;
}

/**
 * Get records with per-type payment summary (admin payments_history.php)
 */
function getRecordsWithPaymentSummary($filters = []) {
    global $db;

    $where  = [];
    $params = [];

    if (!empty($filters['search'])) {
        $where[]            = "(cr.record_code LIKE :search OR cr.deceased_name LIKE :search OR cr.payer_name LIKE :search)";
        $params[':search']  = '%' . $filters['search'] . '%';
    }

    $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

    $query = "SELECT
                cr.id,
                cr.record_code,
                cr.deceased_name,
                cr.payer_name,
                CONCAT(COALESCE(cr.block,''), ' ', COALESCE(cr.lot,'')) as location,
                COALESCE(cr.total_due, 0)       as total_due,
                COALESCE(pt.total_paid, 0)      as total_paid,
                GREATEST(COALESCE(cr.total_due, 0) - COALESCE(pt.total_paid, 0), 0) as balance,
                MAX(p.or_number)                as latest_or,
                MAX(p.date_paid)                as latest_date,
                (CASE
                    WHEN GREATEST(COALESCE(cr.total_due, 0) - COALESCE(pt.total_paid, 0), 0) <= 0
                         AND COALESCE(pt.total_paid, 0) > 0 THEN 'Paid'
                    WHEN COALESCE(pt.total_paid, 0) > 0 THEN 'Partial'
                    ELSE 'Unpaid'
                END) as display_status
              FROM cemetery_records cr
              LEFT JOIN payments p   ON cr.id = p.record_id
              LEFT JOIN (
                  SELECT record_id, SUM(amount) as total_paid
                  FROM payments
                  WHERE status IN ('confirmed','paid','partial')
                  GROUP BY record_id
              ) pt ON cr.id = pt.record_id
              $whereClause
              GROUP BY cr.id
              ORDER BY (balance IS NULL), balance ASC, cr.created_at DESC";

    $db->query($query);
    foreach ($params as $key => $value) {
        $db->bind($key, $value);
    }
    return $db->resultSet() ?: [];
}

/**
 * Get full payment history transactions
 */
function getPaymentsHistory($filters = []) {
    global $db;

    $where  = 'WHERE 1=1';
    $params = [];

    if (!empty($filters['search'])) {
        $where .= ' AND (p.or_number LIKE :search OR cr.record_code LIKE :search OR p.payer_name LIKE :search)';
        $params[':search'] = '%' . $filters['search'] . '%';
    }
    if (!empty($filters['status'])) {
        $where .= ' AND p.status = :status';
        $params[':status'] = $filters['status'];
    }
    if (!empty($filters['type'])) {
        $where .= ' AND p.particulars = :type';
        $params[':type'] = $filters['type'];
    }
    if (!empty($filters['date_start'])) {
        $where .= ' AND p.date_paid >= :date_start';
        $params[':date_start'] = $filters['date_start'];
    }
    if (!empty($filters['date_end'])) {
        $where .= ' AND p.date_paid <= :date_end';
        $params[':date_end'] = $filters['date_end'];
    }

    $sql = "SELECT
                p.id, p.record_id,
                cr.record_code,
                p.payer_name,
                p.or_number,
                p.particulars  as payment_type,
                p.amount       as amount_paid,
                p.date_paid,
                p.status,
                p.created_at
            FROM payments p
            JOIN cemetery_records cr ON p.record_id = cr.id
            $where
            ORDER BY p.date_paid DESC, p.id DESC";

    $db->query($sql);
    foreach ($params as $key => $value) {
        $db->bind($key, $value);
    }
    $transactions = $db->resultSet() ?: [];

    foreach ($transactions as &$txn) {
        try {
            $type         = mapParticularsToType($txn['payment_type']);
            $paidBefore   = getHistoricalTypeBalanceBefore($txn['record_id'], $type, $txn['id'], $txn['date_paid']);
            $balanceAfter = max(0, $paidBefore - $txn['amount_paid']);

            $txn['balance_before'] = $paidBefore;
            $txn['balance_after']  = $balanceAfter;
            $txn['computed_status']= computeTransactionStatus($type, $balanceAfter, $txn['record_id']);
        } catch (Exception $e) {
            error_log("getPaymentsHistory balance error txn#{$txn['id']}: " . $e->getMessage());
            $txn['balance_before'] = 0;
            $txn['balance_after']  = 0;
            $txn['computed_status']= 'Error';
        }
    }
    unset($txn);

    return $transactions;
}

// ============================================
// EXHUMATION
// ============================================

function isEligibleForExhumation($recordId) {
    $record = getRecordById($recordId);
    if (!$record) return false;
    if ($record['status'] !== 'PAID') return false;
    if ($record['is_locked']) return false;
    return true;
}

function createExhumationPermit($recordId, $requestedBy, $reason) {
    global $db;
    if (!isEligibleForExhumation($recordId)) return false;

    $exhumationFee = getExhumationFee();
    $db->query("UPDATE cemetery_records SET total_due = total_due + :fee WHERE id = :id");
    $db->bind(':fee', $exhumationFee);
    $db->bind(':id', (int)$recordId);
    $db->execute();

    $db->query("INSERT INTO payments (record_id, payer_name, amount, particulars, status, remarks, created_by)
               VALUES (:record_id, :payer_name, :amount, 'Exhumation Fee', 'UNPAID', :remarks, :created_by)");
    $db->bind(':record_id',  (int)$recordId);
    $db->bind(':payer_name', sanitize($requestedBy));
    $db->bind(':amount',     $exhumationFee);
    $db->bind(':remarks',    'Exhumation fee — ' . sanitize($reason));
    $db->bind(':created_by', getCurrentUserId());
    return $db->execute();
}

// ============================================
// AUDIT & LOGGING
// ============================================

function logAudit($user_id, $action, $description = '') {
    global $db;
    if (!$db) return false;

    $ip = $_SERVER['HTTP_X_FORWARDED_FOR']
        ?? $_SERVER['HTTP_X_REAL_IP']
        ?? $_SERVER['REMOTE_ADDR']
        ?? '0.0.0.0';
    $ip = trim(explode(',', $ip)[0]);
    $ip = substr($ip, 0, 45);

    $action      = substr(strip_tags(trim($action)), 0, 100);
    $description = substr(strip_tags(trim($description)), 0, 1000);

    try {
        $db->query("INSERT INTO audit_logs (user_id, action, description, ip_address, created_at)
                    VALUES (:user_id, :action, :description, :ip, NOW())");
        $db->bind(':user_id',     (int)($user_id ?: 0));
        $db->bind(':action',      $action);
        $db->bind(':description', $description);
        $db->bind(':ip',          $ip);
        return $db->execute();
    } catch (Exception $e) {
        error_log('[logAudit] FAILED: ' . $e->getMessage() .
                  ' | user_id=' . $user_id . ' action=' . $action);
        return false;
    }
}

function getAuditLogs($limit = 100) {
    global $db;
    $db->query("SELECT al.*, u.name, u.email, u.role
                FROM audit_logs al
                LEFT JOIN users u ON al.user_id = u.id
                ORDER BY al.created_at DESC
                LIMIT :limit");
    $db->bind(':limit', (int)$limit);
    return $db->resultSet();
}

function autoUpdateOverduePayments() {
    global $db;
    if (!$db) return false;
    $db->query("UPDATE payments SET status = 'overdue' WHERE status = 'pending' AND due_date < NOW()");
    return $db->execute();
}

// ============================================
// DASHBOARD STATISTICS
// ============================================

function getAdminStats() {
    global $db;
    $stats = [];

    $db->query("SELECT COUNT(*) as total_records FROM cemetery_records");
    $stats['total_records'] = $db->single()['total_records'] ?? 0;

    // Maintenance fee
    $db->query("SELECT COALESCE(maintenance_fee, 1500) as fee FROM fee_settings LIMIT 1");
    $feeRow       = $db->single();
    $mainFee      = floatval($feeRow['fee'] ?? 1500);
    $fiveYearMin  = $mainFee * 5;

    // Payment status breakdown
    $db->query("SELECT
                    COUNT(CASE WHEN COALESCE(pt.total_paid, 0) >= :min THEN 1 END)   as paid_count,
                    COUNT(CASE WHEN COALESCE(pt.total_paid, 0) > 0 AND COALESCE(pt.total_paid, 0) < :min2 THEN 1 END) as partial_count,
                    COUNT(CASE WHEN COALESCE(pt.total_paid, 0) = 0 THEN 1 END)        as unpaid_count
                FROM cemetery_records cr
                LEFT JOIN (
                    SELECT record_id, SUM(amount) as total_paid
                    FROM payments WHERE status IN ('Confirmed','confirmed','paid')
                    GROUP BY record_id
                ) pt ON cr.id = pt.record_id");
    $db->bind(':min',  $fiveYearMin);
    $db->bind(':min2', $fiveYearMin);
    $counts = $db->single();
    $stats['paid_count']    = $counts['paid_count']    ?? 0;
    $stats['partial_count'] = $counts['partial_count'] ?? 0;
    $stats['unpaid_count']  = $counts['unpaid_count']  ?? 0;

    // Total confirmed collected
    $db->query("SELECT COALESCE(SUM(amount), 0) as total FROM payments WHERE status IN ('confirmed','paid','Confirmed')");
    $stats['total_payments_collected'] = $db->single()['total'] ?? 0;

    // Staff count
    $db->query("SELECT COUNT(*) as total_staff FROM users WHERE role = 'staff'");
    $stats['total_staff'] = $db->single()['total_staff'] ?? 0;

    // OR issued
    $db->query("SELECT COUNT(DISTINCT or_number) as or_issued FROM payments WHERE or_number IS NOT NULL AND or_number != ''");
    $stats['or_issued'] = $db->single()['or_issued'] ?? 0;

    // Due this month
    $db->query("SELECT
                    COUNT(DISTINCT cr.id)                                                      as due_this_month_count,
                    COALESCE(SUM(GREATEST(:min3 - COALESCE(pt.total_paid, 0), 0)), 0) as due_this_month_amount
                FROM cemetery_records cr
                LEFT JOIN (
                    SELECT record_id, SUM(amount) as total_paid FROM payments GROUP BY record_id
                ) pt ON cr.id = pt.record_id
                WHERE MONTH(cr.created_at) = MONTH(CURDATE())
                  AND YEAR(cr.created_at)  = YEAR(CURDATE())");
    $db->bind(':min3', $fiveYearMin);
    $due = $db->single();
    $stats['due_this_month_count']  = $due['due_this_month_count']  ?? 0;
    $stats['due_this_month_amount'] = $due['due_this_month_amount'] ?? 0;

    // Overdue count
    $db->query("SELECT COUNT(*) as overdue_count
                FROM cemetery_records cr
                LEFT JOIN (
                    SELECT record_id, SUM(amount) as total_paid FROM payments GROUP BY record_id
                ) pt ON cr.id = pt.record_id
                WHERE COALESCE(pt.total_paid, 0) < :min4");
    $db->bind(':min4', $fiveYearMin);
    $stats['overdue_count'] = $db->single()['overdue_count'] ?? 0;

    return $stats;
}

function getDashboardAlerts() {
    global $db;
    $alerts = [];

    $db->query("SELECT COUNT(*) as count FROM cemetery_records WHERE status = 'UNPAID'");
    $alerts['overdue_payments'] = $db->single()['count'] ?? 0;

    $db->query("SELECT COUNT(*) as count FROM cemetery_records WHERE is_locked = 1");
    $alerts['locked_records'] = $db->single()['count'] ?? 0;

    $db->query("SELECT COUNT(*) as count FROM cemetery_records WHERE status = 'PARTIAL'");
    $alerts['partial_payments'] = $db->single()['count'] ?? 0;

    $db->query("SELECT COUNT(*) as count FROM cemetery_records");
    $alerts['total_records'] = $db->single()['count'] ?? 0;

    return $alerts;
}

// ============================================
// LOGIN ATTEMPT & SECURITY
// ============================================

function checkLoginAttempts($email) {
    global $db;
    $db->query("SELECT * FROM login_attempts WHERE email = :email AND locked_until > NOW()");
    $db->bind(':email', $email);
    return !$db->single(); // true = can try
}

function recordLoginAttempt($email, $failed = false) {
    global $db;
    $db->query("SELECT * FROM login_attempts WHERE email = :email");
    $db->bind(':email', $email);
    $result = $db->single();

    if ($result) {
        if ($failed) {
            $newAttempts = $result['attempts'] + 1;
            $lockedUntil = ($newAttempts >= 5) ? date('Y-m-d H:i:s', strtotime('+1 minutes')) : null;
            $db->query("UPDATE login_attempts SET attempts = :attempts, last_attempt = NOW(), locked_until = :locked WHERE id = :id");
            $db->bind(':attempts', $newAttempts);
            $db->bind(':locked',   $lockedUntil);
            $db->bind(':id',       $result['id']);
            $db->execute();
        } else {
            $db->query("DELETE FROM login_attempts WHERE email = :email");
            $db->bind(':email', $email);
            $db->execute();
        }
    } elseif ($failed) {
        $db->query("INSERT INTO login_attempts (email, ip_address, attempts, last_attempt) VALUES (:email, :ip, 1, NOW())");
        $db->bind(':email', $email);
        $db->bind(':ip',    $_SERVER['REMOTE_ADDR'] ?? 'Unknown');
        $db->execute();
    }
}

// ============================================
// AUTHENTICATION FUNCTIONS
// ============================================

function isLoggedIn() {
    initializeSession();
    return isset($_SESSION['user_id']) && isset($_SESSION['user_role']);
}

function isAdmin() {
    initializeSession();
    return isset($_SESSION['user_role']) && $_SESSION['user_role'] === 'admin';
}

function isStaff() {
    initializeSession();
    return isset($_SESSION['user_role']) && in_array($_SESSION['user_role'], ['staff','admin']);
}

function getCurrentUserId() {
    initializeSession();
    return (int)(
        $_SESSION['user_id']
        ?? $_SESSION['admin_id']
        ?? $_SESSION['staff_id']
        ?? $_SESSION['id']
        ?? 0
    );
}

function getCurrentUser() {
    $userId = getCurrentUserId();
    return $userId ? getUserById($userId) : null;
}

function requireLogin() {
    initializeSession();
    if (!isLoggedIn()) {
        header('Location: ' . BASE_URL . '/auth/login.php');
        exit;
    }
}

function requireAdmin() {
    initializeSession();
    requireLogin();
    if (!isAdmin()) {
        header('Location: ' . BASE_URL . '/pages/unauthorized.php');
        exit;
    }
}

function requireStaff() {
    initializeSession();
    requireLogin();
    if (!isStaff()) {
        header('Location: ' . BASE_URL . '/pages/unauthorized.php');
        exit;
    }
}

function logout() {
    initializeSession();
    $userId = $_SESSION['user_id'] ?? null;
    if ($userId) {
        clearRememberToken($userId);
        logAudit($userId, 'logout', 'User logged out');
    }
    $_SESSION = [];
    session_destroy();
    if (isset($_COOKIE[session_name()])) {
        setcookie(session_name(), '', time() - 3600, '/');
    }
    header('Location: ' . BASE_URL . '/auth/login.php');
    exit;
}

function isFirstRunComplete() {
    global $db;
    $db->query("SELECT COUNT(*) as admin_count FROM users WHERE role = 'admin'");
    $db->execute();
    $result = $db->single();
    return isset($result['admin_count']) && $result['admin_count'] > 0;
}

// ============================================
// USER FUNCTIONS
// ============================================
function getCurrentUserName() {
    if (isset($_SESSION['user_name'])) {
        return $_SESSION['user_name'];
    }

    if (isset($_SESSION['username'])) {
        return $_SESSION['username'];
    }

    return 'Unknown User';
}

function getUserById($id) {
    global $db;
    $db->query("SELECT * FROM users WHERE id = :id");
    $db->bind(':id', $id);
    return $db->single();
}

function getUserByEmail($email) {
    global $db;
    $db->query("SELECT * FROM users WHERE email = :email");
    $db->bind(':email', $email);
    return $db->single();
}

function getAllUsers($page = 1, $limit = 20) {
    global $db;
    $offset = ($page - 1) * $limit;
    $db->query("SELECT * FROM users ORDER BY created_at DESC LIMIT :limit OFFSET :offset");
    $db->bind(':limit',  (int)$limit);
    $db->bind(':offset', (int)$offset);
    return $db->resultSet();
}

function countUsers() {
    global $db;
    $db->query("SELECT COUNT(*) as count FROM users");
    $result = $db->single();
    return $result['count'] ?? 0;
}

// ============================================
// REMEMBER ME
// ============================================

function setRememberToken($userId) {
    global $db;
    if (!defined('REMEMBER_ME_EXPIRY'))  define('REMEMBER_ME_EXPIRY', 2592000);
    if (!defined('REMEMBER_ME_COOKIE'))  define('REMEMBER_ME_COOKIE', 'cemetery_remember_token');
    $token   = bin2hex(random_bytes(32));
    $expires = date('Y-m-d H:i:s', time() + REMEMBER_ME_EXPIRY);
    $db->query("UPDATE users SET remember_token = :token, remember_expires = :expires WHERE id = :id");
    $db->bind(':token',   hash('sha256', $token));
    $db->bind(':expires', $expires);
    $db->bind(':id',      $userId);
    $db->execute();
    setcookie(REMEMBER_ME_COOKIE, $token, time() + REMEMBER_ME_EXPIRY, '/', '', true, true);
}

function clearRememberToken($userId = null) {
    global $db;
    if (!defined('REMEMBER_ME_COOKIE')) define('REMEMBER_ME_COOKIE', 'cemetery_remember_token');
    if ($userId) {
        $db->query("UPDATE users SET remember_token = NULL, remember_expires = NULL WHERE id = :id");
        $db->bind(':id', $userId);
        $db->execute();
    }
    setcookie(REMEMBER_ME_COOKIE, '', time() - 3600, '/', '', true, true);
}

function checkRememberMeLogin() {
    if (!defined('REMEMBER_ME_COOKIE')) define('REMEMBER_ME_COOKIE', 'cemetery_remember_token');
    if (isset($_COOKIE[REMEMBER_ME_COOKIE]) && !isLoggedIn()) {
        global $db;
        $tokenHash = hash('sha256', $_COOKIE[REMEMBER_ME_COOKIE]);
        $db->query("SELECT * FROM users WHERE remember_token = :token AND remember_expires > NOW()");
        $db->bind(':token', $tokenHash);
        $user = $db->single();
        if ($user && $user['status'] === 'active') {
            $_SESSION['user_id']     = $user['id'];
            $_SESSION['user_email']  = $user['email'];
            $_SESSION['user_role']   = $user['role'];
            $_SESSION['user_status'] = $user['status'];
            $_SESSION['last_activity'] = time();
            logAudit($user['id'], 'remember_login', 'Auto-login via remember token');
        }
    }
}

// ============================================
// NOTIFICATION SYSTEM
// ============================================

function getUnreadNotificationCount($userId = null) {
    global $db;
    if (!$userId) $userId = getCurrentUserId();
    if (!$userId) return 0;
    try {
        $db->query("SELECT COUNT(*) as count FROM notifications WHERE user_id = :user_id AND is_read = 0");
        $db->bind(':user_id', $userId);
        $result = $db->single();
        return $result['count'] ?? 0;
    } catch (Exception $e) {
        error_log("Notification count error: " . $e->getMessage());
        return 0;
    }
}

function getUnreadNotifications($userId = null, $limit = 5) {
    global $db;
    if (!$userId) $userId = getCurrentUserId();
    if (!$userId) return [];
    try {
        $db->query("SELECT * FROM notifications WHERE user_id = :user_id AND is_read = 0 ORDER BY created_at DESC LIMIT :limit");
        $db->bind(':user_id', $userId);
        $db->bind(':limit',   (int)$limit);
        return $db->resultSet();
    } catch (Exception $e) {
        error_log("Get notifications error: " . $e->getMessage());
        return [];
    }
}

function markNotificationAsRead($notificationId) {
    global $db;
    try {
        $db->query("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE id = :id");
        $db->bind(':id', (int)$notificationId);
        return $db->execute();
    } catch (Exception $e) {
        error_log("Mark notification error: " . $e->getMessage());
        return false;
    }
}

function createNotification($userId, $title, $message, $type = 'info', $relatedId = null) {
    global $db;
    try {
        $db->query("INSERT INTO notifications (user_id, title, message, type, related_id, created_at) VALUES (:user_id, :title, :message, :type, :related_id, NOW())");
        $db->bind(':user_id',    (int)$userId);
        $db->bind(':title',      sanitize($title));
        $db->bind(':message',    sanitize($message));
        $db->bind(':type',       sanitize($type));
        $db->bind(':related_id', $relatedId ? (int)$relatedId : null);
        return $db->execute();
    } catch (Exception $e) {
        error_log("Create notification error: " . $e->getMessage());
        return false;
    }
}

function clearAllNotifications($userId = null) {
    global $db;
    if (!$userId) $userId = getCurrentUserId();
    if (!$userId) return false;
    try {
        $db->query("DELETE FROM notifications WHERE user_id = :user_id");
        $db->bind(':user_id', $userId);
        return $db->execute();
    } catch (Exception $e) {
        return false;
    }
}

function getAllNotifications($userId = null, $page = 1, $limit = 20) {
    global $db;
    if (!$userId) $userId = getCurrentUserId();
    if (!$userId) return [];
    $offset = ($page - 1) * $limit;
    try {
        $db->query("SELECT * FROM notifications WHERE user_id = :user_id ORDER BY created_at DESC LIMIT :limit OFFSET :offset");
        $db->bind(':user_id', $userId);
        $db->bind(':limit',   (int)$limit);
        $db->bind(':offset',  (int)$offset);
        return $db->resultSet();
    } catch (Exception $e) {
        return [];
    }
}

function countTotalNotifications($userId = null) {
    global $db;
    if (!$userId) $userId = getCurrentUserId();
    if (!$userId) return 0;
    try {
        $db->query("SELECT COUNT(*) as count FROM notifications WHERE user_id = :user_id");
        $db->bind(':user_id', $userId);
        $result = $db->single();
        return $result['count'] ?? 0;
    } catch (Exception $e) {
        return 0;
    }
}

// ============================================
// SEARCH HELPERS
// ============================================

function searchRecordsByCode($term) {
    global $db;
    $db->query("SELECT id, record_code, deceased_name, payer_name
                FROM cemetery_records
                WHERE record_code LIKE :term OR deceased_name LIKE :term OR payer_name LIKE :term
                ORDER BY record_code DESC
                LIMIT 20");
    $db->bind(':term', '%' . sanitize($term) . '%');
    return $db->resultSet();
}

function getLastPayer($recordId) {
    global $db;
    $db->query("SELECT payer_name FROM payments WHERE record_id = :id AND status IN ('paid','confirmed','PAID') ORDER BY created_at DESC LIMIT 1");
    $db->bind(':id', $recordId);
    $result = $db->single();
    return $result ? $result['payer_name'] : 'N/A';
}
/**
 * SHARED: Compute monitoring status for a record
 * Returns array with status, notification, penalty info
 */
function computeMonitoringStatus(array $record): array {
    global $db;

    $today       = date('Y-m-d');
    $burialDate  = $record['burial_date'] ?? null;
    $lastPayDate = $record['last_payment_date'] ?? $record['latest_date'] ?? null;

    $maintBal    = floatval($record['maintenance_balance'] ?? 0);
    $totalBal    = floatval($record['total_bal_all'] ?? (
        floatval($record['niche_balance'] ?? 0) +
        floatval($record['maintenance_balance'] ?? 0) +
        floatval($record['exhume_balance'] ?? 0)
    ));

    $result = [
        'monitoring_status'     => 'active',
        'penalty_amount'        => 0,
        'penalty_applicable'    => false,
        'days_overdue'          => 0,
        'days_until_due'        => null,
        'monitoring_due_date'   => null,
        'monitoring_notify_msg' => '',
        'row_monitor_badge'     => 'active',
        'row_monitor_label'     => '🟢 ACTIVE',
        'row_monitor_sublabel'  => 'Up to date',
    ];

    // STEP 1: PULL-OUT (5+ years no payment)
    $refDate    = $lastPayDate ?: $burialDate;
    $yearsUnpaid = 0;
    if ($refDate) {
        $yearsUnpaid = (int)(new DateTime())->diff(new DateTime($refDate))->y;
    }

    if ($yearsUnpaid >= 5 && $totalBal > 0) {
        $result['monitoring_status']     = 'pullout';
        $result['row_monitor_badge']     = 'pullout';
        $result['row_monitor_label']     = '⚫ PULL-OUT';
        $result['row_monitor_sublabel']  = 'No payment 5+ yrs';
        $result['monitoring_notify_msg'] = "⚫ Critical Alert: Record for {$record['deceased_name']} has been unpaid for over {$yearsUnpaid} years. Status set to PULL-OUT. Immediate action required.";
        return $result;
    }

    // STEP 2: OVERDUE + PENALTY
    if ($maintBal > 0 && $burialDate) {
        $dueDate    = date('Y-m-d', strtotime($burialDate . ' +1 year'));
        $result['monitoring_due_date'] = $dueDate;

        if ($today > $dueDate) {
            $daysOverdue = (int)(new DateTime())->diff(new DateTime($dueDate))->days;
            $penalty     = round($maintBal * 0.25, 2);
            $total       = $maintBal + $penalty;

            $result['monitoring_status']     = 'overdue';
            $result['penalty_amount']        = $penalty;
            $result['penalty_applicable']    = true;
            $result['days_overdue']          = $daysOverdue;
            $result['row_monitor_badge']     = 'overdue';
            $result['row_monitor_label']     = '🔴 OVERDUE';
            $result['row_monitor_sublabel']  = '+₱' . number_format($penalty, 2) . ' penalty';
            $result['monitoring_notify_msg'] = "❌ Overdue Notice: Payment for {$record['deceased_name']} is overdue since " . date('M j, Y', strtotime($dueDate)) . ". 💰 Original Amount: ₱" . number_format($maintBal, 2) . " ⚠️ Penalty (25%): ₱" . number_format($penalty, 2) . " 💵 Total Payable: ₱" . number_format($total, 2);
        } else {
            $daysUntil = (int)(new DateTime())->diff(new DateTime($dueDate))->days;
            if ($daysUntil <= 7) {
                $result['monitoring_status']     = 'due_soon';
                $result['days_until_due']        = $daysUntil;
                $result['row_monitor_badge']     = 'due_soon';
                $result['row_monitor_label']     = '🟡 DUE SOON';
                $result['row_monitor_sublabel']  = 'In ' . $daysUntil . ' day(s)';
                $result['monitoring_notify_msg'] = "⚠️ Reminder: Payment for {$record['deceased_name']} is due on " . date('M j, Y', strtotime($dueDate)) . ". Please settle before the deadline to avoid penalties. Amount: ₱" . number_format($maintBal, 2);
            }
        }
    }

    return $result;
}

/**
 * SHARED: Get dashboard stats for live charts
 */
function getDashboardStats(): array {
    global $db;

    // Monthly collections (last 12 months)
    $db->query("
        SELECT DATE_FORMAT(date_paid,'%Y-%m') AS ym,
               DATE_FORMAT(date_paid,'%b %Y') AS label,
               SUM(amount) AS total
        FROM payments
        WHERE status='confirmed'
          AND date_paid >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)
        GROUP BY ym, label ORDER BY ym
    ");
    $monthly = $db->resultSet() ?: [];

    // By type
    $db->query("
        SELECT particulars, SUM(amount) AS total
        FROM payments WHERE status='confirmed'
        GROUP BY particulars ORDER BY total DESC LIMIT 6
    ");
    $byType = $db->resultSet() ?: [];

    // Status counts
    $db->query("
        SELECT status, COUNT(*) AS cnt
        FROM cemetery_records GROUP BY status
    ");
    $statuses = $db->resultSet() ?: [];

    // Alert counts
    $db->query("SELECT COUNT(*) AS cnt FROM cemetery_records WHERE status='FOR_PULLOUT'");
    $pullout = (int)($db->single()['cnt'] ?? 0);

    $db->query("
        SELECT COUNT(*) AS cnt FROM cemetery_records cr
        WHERE cr.burial_date IS NOT NULL
          AND DATE_ADD(cr.burial_date, INTERVAL 1 YEAR) < CURDATE()
          AND (SELECT COALESCE(SUM(p.amount),0) FROM payments p
               WHERE p.record_id=cr.id AND p.particulars='Maintenance Fee'
               AND p.status='confirmed') < COALESCE(cr.maintenance_due,0)
    ");
    $overdue = (int)($db->single()['cnt'] ?? 0);

    return compact('monthly', 'byType', 'statuses', 'pullout', 'overdue');
}
function backupDatabase($filename = null)
{
    // Use the same credentials as the rest of the app (never hardcode root here).
    $host    = escapeshellarg(DB_HOST);
    $user    = escapeshellarg(DB_USER);
    $pass    = DB_PASS !== '' ? '--password=' . escapeshellarg(DB_PASS) : '';
    $dbname  = escapeshellarg(DB_NAME);
    $backupPath = defined('BACKUP_PATH') ? rtrim(BACKUP_PATH, '/') : '../backups';

    if (!$filename) {
        $filename = DB_NAME . '_' . date("Y-m-d_H-i-s") . '.sql';
    }

    $filepath = escapeshellarg($backupPath . '/' . $filename);
    $command  = "mysqldump --user=$user $pass --host=$host $dbname > $filepath";

    system($command, $exitCode);

    return $exitCode === 0 ? $filename : false;
}

// ============================================
// FORMATTING & UTILITIES
// ============================================

function formatCurrency($amount) {
    return '₱' . number_format(floatval($amount), 2);
}

function formatDate($dateString, $format = 'M j, Y') {
    if (empty($dateString) || $dateString === '0000-00-00') return 'N/A';
    return date($format, strtotime($dateString));
}

function formatDateTime($datetime) {
    if (!$datetime) return '';
    return date("M d, Y h:i A", strtotime($datetime));
}

function getTimeAgo($datetime) {
    $now      = new DateTime();
    $past     = new DateTime($datetime);
    $interval = $now->diff($past);

    if ($interval->y > 0) return $interval->y . ' year'  . ($interval->y > 1 ? 's' : '') . ' ago';
    if ($interval->m > 0) return $interval->m . ' month' . ($interval->m > 1 ? 's' : '') . ' ago';
    if ($interval->d > 0) return $interval->d . ' day'   . ($interval->d > 1 ? 's' : '') . ' ago';
    if ($interval->h > 0) return $interval->h . ' hour'  . ($interval->h > 1 ? 's' : '') . ' ago';
    return 'Just now';
}

function redirect($url, $statusCode = 303) {
    if (!headers_sent()) {
        header('Location: ' . $url, true, $statusCode);
    } else {
        echo '<script>window.location.href="' . htmlspecialchars($url) . '";</script>';
    }
    exit();
}

function getFlashMessage() {
    initializeSession();
    if (isset($_SESSION['flash_message'])) {
        $message = [
            'type'    => $_SESSION['flash_type']    ?? 'info',
            'message' => $_SESSION['flash_message'],
        ];
        unset($_SESSION['flash_type'], $_SESSION['flash_message']);
        return $message;
    }
    return null;
}

function setFlashMessage($type, $message) {
    initializeSession();
    $_SESSION['flash_type']    = $type;
    $_SESSION['flash_message'] = $message;
}

function exportToCSV($filename, $data) {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $output = fopen('php://output', 'w');
    if (count($data) > 0) {
        fputcsv($output, array_keys((array)$data[0]));
        foreach ($data as $row) {
            fputcsv($output, (array)$row);
        }
    }
    fclose($output);
    exit();
}

function generatePDFReport($type, $data) {
    // Placeholder for TCPDF/DomPDF integration
    return true;
}