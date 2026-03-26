<?php
/**
 * Utility Functions
 * Cemetery Records and Payment Management System
 */

require_once 'database.php';
require_once 'constants.php';

function adminExists() {
    global $db; // Your Database instance

    // Use your Database class methods instead of PDO prepare/execute
    $db->query("SELECT COUNT(*) AS total FROM users WHERE role = 'admin' AND status = 'active'");
    $result = $db->single(); // This should return the first row as an associative array
    return $result && $result['total'] > 0;
}
/**
 * Set Remember Me token for a user
 */
function setRememberToken($userId) {
    global $db;

    // Generate a random token
    $token = bin2hex(random_bytes(16));
    
    // Store token in database (you may need a column `remember_token` in users table)
    $db->query("UPDATE users SET remember_token = :token WHERE id = :id");
    $db->bind(':token', $token);
    $db->bind(':id', $userId);
    $db->execute();

    // Set cookie for 30 days
    setcookie('remember_token', $token, time() + (86400 * 30), "/"); // 86400 = 1 day
}
function clearRememberToken($userId) {
    global $db;

    // Remove token from database
    $db->query("UPDATE users SET remember_token = NULL WHERE id = :id");
    $db->bind(':id', $userId);
    $db->execute();

    // Remove cookie
    if (isset($_COOKIE['remember_token'])) {
        setcookie('remember_token', '', time() - 3600, '/');
    }
}

/**
 * Generate OTP Code
 */
function generateOTP($length = 6) {
    $characters = '0123456789';
    $otp = '';
    for ($i = 0; $i < $length; $i++) {
        $otp .= $characters[rand(0, strlen($characters) - 1)];
    }
    return $otp;
}

/**
 * Send Email using PHPMailer with Gmail SMTP
 */
function sendEmail($to, $subject, $body, $isHTML = true) {
    // Check if PHPMailer is available
    $autoloadPath = dirname(__FILE__) . '/../vendor/autoload.php';
    
    if (!file_exists($autoloadPath)) {
        error_log("PHPMailer autoload not found. Please run 'composer install' in the project root.");
        return false;
    }
    
    require_once $autoloadPath;
    
    $mail = new PHPMailer\PHPMailer\PHPMailer(true);
    
    try {
        // Server settings - Gmail SMTP
        $mail->isSMTP();
        $mail->Host       = defined('SMTP_HOST') ? SMTP_HOST : 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = defined('SMTP_USERNAME') ? SMTP_USERNAME : 'canaskentjohn@gmail.com';
        $mail->Password   = defined('SMTP_PASSWORD') ? SMTP_PASSWORD : 'hckmkroawdryatwt';
        $mail->SMTPSecure = 'tls';
        $mail->Port       = defined('SMTP_PORT') ? SMTP_PORT : 587;
        
        // Recipients
        $mail->setFrom(
            defined('SMTP_FROM_EMAIL') ? SMTP_FROM_EMAIL : 'noreply@gmail.com', 
            defined('SMTP_FROM_NAME') ? SMTP_FROM_NAME : 'Cemetery System'
        );
        $mail->addAddress($to);
        
        // Content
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

/**
 * Send OTP Email
 */
function sendOTPEmail($email, $otp, $purpose) {
    $subject = 'Cemetery System - OTP Verification';
    
    $message = "
    <html>
    <head>
        <style>
            body { font-family: Arial, sans-serif; line-height: 1.6; }
            .container { max-width: 600px; margin: 0 auto; padding: 20px; }
            .header { background-color: #2c3e50; color: white; padding: 20px; text-align: center; }
            .content { padding: 20px; background-color: #f9f9f9; }
            .otp-code { font-size: 32px; font-weight: bold; color: #e74c3c; text-align: center; letter-spacing: 5px; }
            .footer { padding: 10px; text-align: center; font-size: 12px; color: #777; }
        </style>
    </head>
    <body>
        <div class='container'>
            <div class='header'>
                <h2>Cemetery Records Management System</h2>
            </div>
            <div class='content'>
                <h3>One-Time Password (OTP)</h3>
                <p>Your OTP for $purpose is:</p>
                <div class='otp-code'>$otp</div>
                <p><strong>Expires in 5 minutes</strong></p>
                <p>If you did not request this OTP, please ignore this email.</p>
            </div>
            <div class='footer'>
                <p>&copy; " . date('Y') . " Cemetery Records Management System - LGU</p>
            </div>
        </div>
    </body>
    </html>
    ";
    
    return sendEmail($email, $subject, $message);
}

/**
 * Store OTP in Database
 */
function storeOTP($email, $otp, $purpose) {
    global $db;
    
    // Delete any existing OTPs for this email and purpose
    $db->query("DELETE FROM otp_verification WHERE email = :email AND purpose = :purpose");
    $db->bind(':email', $email);
    $db->bind(':purpose', $purpose);
    $db->execute();
    
    // Insert new OTP
    $expiresAt = date('Y-m-d H:i:s', strtotime('+5 minutes'));
    
    $db->query("INSERT INTO otp_verification (email, otp, purpose, expires_at) VALUES (:email, :otp, :purpose, :expires)");
    $db->bind(':email', $email);
    $db->bind(':otp', $otp);
    $db->bind(':purpose', $purpose);
    $db->bind(':expires', $expiresAt);
    
    return $db->execute();
}

/**
 * Verify OTP
 */
function verifyOTP($email, $otp, $purpose) {
    global $db;
    
    $db->query("SELECT * FROM otp_verification WHERE email = :email AND otp = :otp AND purpose = :purpose AND expires_at > NOW()");
    $db->bind(':email', $email);
    $db->bind(':otp', $otp);
    $db->bind(':purpose', $purpose);
    
    $result = $db->single();
    
    if ($result) {
        // Delete the used OTP
        $db->query("DELETE FROM otp_verification WHERE id = :id");
        $db->bind(':id', $result['id']);
        $db->execute();
        
        return true;
    }
    
    return false;
}

/**
 * Hash Password
 */
function hashPassword($password) {
    return password_hash($password, PASSWORD_BCRYPT);
}

/**
 * Verify Password
 */
function verifyPassword($password, $hash) {
    return password_verify($password, $hash);
}

/**
 * Generate Record Code
 * Fixed: Avoids scientific notation by using different approach
 */
function generateRecordCode($prefix = 'OTN') {
    global $db;
    
    $year = date('Y');
    
    // Use a more reliable method - extract numeric part after last hyphen
    // This avoids CAST overflow issues with large numbers
    $db->query("SELECT record_code FROM cemetery_records 
                WHERE record_code LIKE :pattern 
                ORDER BY id DESC LIMIT 1");
    $db->bind(':pattern', $prefix . '-' . $year . '-%');
    
    $result = $db->single();
    
    $nextSeq = 1;
    if ($result) {
        // Extract the numeric part after the last '-'
        $lastCode = $result['record_code'];
        $parts = explode('-', $lastCode);
        $lastSeq = end($parts);
        
        // Only increment if it's a valid number and for current year
        if (is_numeric($lastSeq)) {
            $nextSeq = intval($lastSeq) + 1;
        }
    }
    
    return $prefix . '-' . $year . '-' . str_pad($nextSeq, 4, '0', STR_PAD_LEFT);
}

/**
 * Log Audit
 */
function logAudit($userId, $action, $description) {
    global $db;
    
    // Validate user_id exists in database before attempting to log
    if (!$userId) {
        error_log("logAudit: Invalid user_id (null or empty)");
        return false;
    }
    
    // Check if user exists
    $db->query("SELECT id FROM users WHERE id = :id");
    $db->bind(':id', $userId);
    $user = $db->single();
    
    if (!$user) {
        error_log("logAudit: User with ID $userId does not exist");
        return false;
    }
    
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
    
    $db->query("INSERT INTO audit_logs (user_id, action, description, ip_address) VALUES (:user_id, :action, :desc, :ip)");
    $db->bind(':user_id', $userId);
    $db->bind(':action', $action);
    $db->bind(':desc', $description);
    $db->bind(':ip', $ip);
    
    return $db->execute();
}

/**
 * Check Login Attempts (Enhanced - 5 attempts OR locked)
 */
function checkLoginAttempts($email) {
    global $db;
    
    $db->query("SELECT attempts, locked_until FROM login_attempts WHERE email = :email AND locked_until > NOW()");
    $db->bind(':email', $email);
    
    $result = $db->single();
    
    return !$result; // true if NOT locked/blocked
}

/**
 * Record Login Attempt (Enhanced - Email alert + 1min lock)
 */
function recordLoginAttempt($email, $failed = true, $userId = null) {
    global $db;
    
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
    
    $db->query("SELECT * FROM login_attempts WHERE email = :email");
    $db->bind(':email', $email);
    $result = $db->single();
    
    if ($result) {
        if ($failed) {
            $currentAttempts = intval($result['attempts']);
            if ($currentAttempts >= 5) {
                // Already maxed - refresh lock time only
                $db->query("UPDATE login_attempts SET last_attempt = NOW(), locked_until = :locked WHERE id = :id");
                $db->bind(':locked', date('Y-m-d H:i:s', strtotime('+1 minute')));
                $db->bind(':id', $result['id']);
                $db->execute();
                return;
            }
            
            $newAttempts = $currentAttempts + 1;
            $sendEmail = ($currentAttempts + 1 == 5); // Email on 5th failure
            
            $lockedUntil = ($newAttempts >= 5) ? date('Y-m-d H:i:s', strtotime('+1 minute')) : null;
            
$db->query("UPDATE login_attempts SET attempts = :attempts, ip_address = :ip, last_attempt = NOW(), locked_until = :locked WHERE id = :id");
            $db->bind(':attempts', $newAttempts);
            $db->bind(':ip', $ip);
            $db->bind(':locked', $lockedUntil);
            $db->bind(':id', $result['id']);
            $db->execute();

            // Reset attempts after lock expires (cleanup)
            if ($lockedUntil) {
                $db->query("UPDATE login_attempts SET attempts = 0 WHERE id = :id AND locked_until <= NOW()");
                $db->bind(':id', $result['id']);
                $db->execute();
            }
            
            // Send security email if 5th attempt
            if ($sendEmail) {
                sendSecurityAlertEmail($email);
            }
        } else {
            // SUCCESS: Reset to 0 attempts
            $db->query("UPDATE login_attempts SET attempts = 0, locked_until = NULL, last_attempt = NOW() WHERE email = :email");
            $db->bind(':email', $email);
            $db->execute();
        }
    } else {
        if ($failed) {
            // First failure
            $db->query("INSERT INTO login_attempts (email, ip_address, attempts, last_attempt) VALUES (:email, :ip, 1, NOW())");
            $db->bind(':email', $email);
            $db->bind(':ip', $ip);
            $db->execute();
        }
    }
}

/**
 * Send Security Alert Email for Failed Login Attempts
 */
function sendSecurityAlertEmail($email) {
    global $db;
    
    $user = getUserByEmail($email);
    if (!$user) return false;
    
    $subject = 'Security Alert - Multiple Login Attempts';
    $message = "
    <html>
    <head><style>
        body { font-family: Arial, sans-serif; line-height: 1.6; max-width: 600px; margin: 0 auto; padding: 20px; }
        .header { background: #e74c3c; color: white; padding: 20px; text-align: center; }
        .content { padding: 20px; background: #f9f9f9; }
        .warning { background: #fff3cd; border: 1px solid #ffeaa7; padding: 15px; border-radius: 5px; margin: 20px 0; }
    </style></head>
    <body>
        <div class='header'>
            <h2>🚨 Security Alert</h2>
        </div>
        <div class='content'>
            <p>We detected <strong>5 failed login attempts</strong> on your account:</p>
            <div class='warning'>
                <strong>Email:</strong> {$user['email']}<br>
                <strong>IP Address:</strong> " . ($_SERVER['REMOTE_ADDR'] ?? 'Unknown') . "<br>
                <strong>Time:</strong> " . date('F j, Y g:i A') . "
            </div>
            <p>If this wasn\\'t you, please secure your account immediately and contact the administrator.</p>
            <p>Your account is temporarily locked for 1 minute.</p>
        </div>
    </body>
    </html>
    ";
    
    return sendEmail($user['email'], $subject, $message);
}

/**
 * Is User Logged In
 */
function isLoggedIn() {
    return isset($_SESSION['user_id']) && isset($_SESSION['user_role']);
}

/**
 * Is Admin
 */
function isAdmin() {
    return isset($_SESSION['user_role']) && $_SESSION['user_role'] === 'admin';
}

/**
 * Is Staff
 */
function isStaff() {
    return isset($_SESSION['user_role']) && $_SESSION['user_role'] === 'staff';
}

/**
 * Require Login
 */
function requireLogin() {
    if (!isLoggedIn()) {
        header('Location: auth/login.php');
        exit;
    }
}

/**
 * Require Admin
 */
function requireAdmin() {
    requireLogin();
    if (!isAdmin()) {
        header('Location: staff/dashboard.php');
        exit;
    }
}

/**
 * Require Staff
 */
function requireStaff() {
    requireLogin();
    if (!isStaff()) {
        header('Location: admin/dashboard.php');
        exit;
    }
}

/**
 * Get User by ID
 */
function getUserById($id) {
    global $db;
    
    $db->query("SELECT * FROM users WHERE id = :id");
    $db->bind(':id', $id);
    
    return $db->single();
}

/**
 * Get User by Email
 */
function getUserByEmail($email) {
    global $db;
    
    $db->query("SELECT * FROM users WHERE email = :email");
    $db->bind(':email', $email);
    
    return $db->single();
}

/**
 * Get All Cemetery Records
 * Returns all records without limit
 */
function getAllRecords() {
    global $db;
    
    $db->query("SELECT * FROM cemetery_records ORDER BY created_at DESC");
    
    return $db->resultSet();
}

/**
 * Get Record by ID
 */
function getRecordById($id) {
    global $db;
    
    $db->query("SELECT * FROM cemetery_records WHERE id = :id");
    $db->bind(':id', $id);
    
    return $db->single();
}

/**
 * Search Records
 */
function searchRecords($searchTerm, $field = 'all') {
    global $db;
    
    $conditions = [];
    
    if ($field === 'all' || $field === 'deceased_name') {
        $conditions[] = "deceased_name LIKE :deceased";
    }
    if ($field === 'all' || $field === 'lot_number') {
        $conditions[] = "lot_number LIKE :lot";
    }
    if ($field === 'all' || $field === 'record_code') {
        $conditions[] = "record_code LIKE :code";
    }
    
    $whereClause = implode(' OR ', $conditions);
    
    $db->query("SELECT * FROM cemetery_records WHERE $whereClause ORDER BY created_at DESC");
    
    $searchPattern = "%$searchTerm%";
    
    if ($field === 'all' || $field === 'deceased_name') {
        $db->bind(':deceased', $searchPattern);
    }
    if ($field === 'all' || $field === 'lot_number') {
        $db->bind(':lot', $searchPattern);
    }
    if ($field === 'all' || $field === 'record_code') {
        $db->bind(':code', $searchPattern);
    }
    
    return $db->resultSet();
}

/**
 * Get Payments by Record ID
 */
function getPaymentsByRecordId($recordId) {
    global $db;
    
    $db->query("SELECT * FROM payments WHERE record_id = :record_id ORDER BY date_paid DESC");
    $db->bind(':record_id', $recordId);
    
    return $db->resultSet();
}

/**
 * Get Payment by ID
 */
function getPaymentById($id) {
    global $db;
    
    $db->query("SELECT * FROM payments WHERE id = :id");
    $db->bind(':id', $id);
    
    return $db->single();
}

/**
 * Get Pending Payments (CLEANED)
 */
function getPendingPayments() {
    global $db;
    
    $db->query("SELECT p.*, cr.deceased_name, cr.lot_number, cr.record_code 
                FROM payments p 
                JOIN cemetery_records cr ON p.record_id = cr.id 
                JOIN users u ON p.created_by = u.id
                WHERE u.role = 'staff' 
                AND p.payment_status IN ('unpaid', 'partial', 'paid')
                ORDER BY p.created_at DESC");
    
    return $db->resultSet();
}

function autoUpdateOverduePayments() {
    global $db;

    // Update payments that passed the due date and are still unpaid
    $db->query("
        UPDATE payments 
        SET status = 'overdue'
        WHERE status = 'pending'
        AND due_date < CURDATE()
    ");
}


/**
 * Calculate payment status based on total paid vs total due
 * Used in payment_history.php for display purposes
 * 
 * @param float $totalPaid Total amount paid
 * @param float $totalDue Total amount due
 * @return string Payment status: 'paid', 'partial', or 'unpaid'
 */
function calculatePaymentStatusByTotal($totalPaid, $totalDue) {
    $totalPaid = floatval($totalPaid);
    $totalDue = floatval($totalDue);
    
    if ($totalPaid >= $totalDue) {
        return 'paid';
    } elseif ($totalPaid > 0) {
        return 'partial';
    } else {
        return 'unpaid';
    }
}



/**
 * Get Dashboard Stats (Admin)
 */
function getAdminStats() {
    global $db;
    
    $stats = [];
    
    // Total records
    $db->query("SELECT COUNT(*) as total FROM cemetery_records");
    $stats['total_records'] = $db->single()['total'] ?? 0;
    
    // Total payments
    $db->query("SELECT COUNT(*) as total FROM payments");
    $stats['total_payments'] = $db->single()['total'] ?? 0;
    
    // Total payments collected (all confirmed payments)
    $db->query("SELECT COALESCE(SUM(amount), 0) as total FROM payments WHERE payment_status = 'confirmed'");
    $stats['total_payments_collected'] = $db->single()['total'] ?? 0;
    
    // Payments due this month COUNT
    $db->query("SELECT COUNT(*) as count FROM payments WHERE payment_status = 'pending' AND MONTH(due_date) = MONTH(CURDATE()) AND YEAR(due_date) = YEAR(CURDATE())");
    $stats['due_this_month_count'] = $db->single()['count'] ?? 0;
    
    // Payments due this month AMOUNT (NEW)
    $db->query("SELECT COALESCE(SUM(amount), 0) as amount FROM payments WHERE payment_status = 'pending' AND MONTH(due_date) = MONTH(CURDATE()) AND YEAR(due_date) = YEAR(CURDATE())");
    $stats['due_this_month_amount'] = $db->single()['amount'] ?? 0.0;
    
    // Pending payments
    $db->query("SELECT COUNT(*) as total FROM payments WHERE payment_status = 'pending'");
    $stats['pending_payments'] = $db->single()['total'] ?? 0;
    
    // Confirmed payments this month
    $db->query("SELECT COALESCE(SUM(amount), 0) as total FROM payments WHERE payment_status = 'confirmed' AND MONTH(date_paid) = MONTH(CURDATE()) AND YEAR(date_paid) = YEAR(CURDATE())");
    $stats['monthly_collection'] = $db->single()['total'] ?? 0;
    
    // Removed overdue_payments count
    
    // Total staff (active)
    $db->query("SELECT COUNT(*) as total FROM users WHERE role = 'staff' AND status = 'active'");
    $stats['total_staff'] = $db->single()['total'] ?? 0;
    
    // Total OR Issued (all payment records with OR number)
    $db->query("SELECT COUNT(*) as total FROM payments WHERE or_number IS NOT NULL AND or_number != ''");
    $stats['total_or_issued'] = $db->single()['total'] ?? 0;
    
    // Pending staff approvals
    $db->query("SELECT COUNT(*) as total FROM users WHERE role = 'staff' AND status = 'pending'");
    $stats['pending_staff'] = $db->single()['total'] ?? 0;
    
    return $stats;
}

// ============================================
// MAINTENANCE FEE CALCULATION FUNCTIONS
// ============================================

/**
 * Calculate the required maintenance fee amount
 * Based on payment type (annual/monthly)
 */
function calculateMaintenanceFee($paymentType = 'annual', $year = null, $years = 1) {
    if ($year === null) {
        $year = date('Y');
    }

    // Base yearly fee
    $annualFee = defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500.00;

    // Monthly fee (auto compute if not defined)
    $monthlyFee = defined('MONTHLY_MAINTENANCE_FEE') 
        ? MONTHLY_MAINTENANCE_FEE 
        : ($annualFee / 12);

    switch ($paymentType) {

        case 'monthly':
            return round($monthlyFee, 2);

        case 'one_time':
            // One-time = multiple years payment
            return round($annualFee * $years, 2);

        case 'annual':
        default:
            return round($annualFee, 2);
    }
}

/**
 * Get the default coverage year based on last payment
 */
function getDefaultCoverageYear($recordId) {
    global $db;
    
    // Get the latest confirmed payment for this record
    $db->query("SELECT MAX(coverage_year) as latest_year FROM payments 
                WHERE record_id = :record_id AND payment_status = 'confirmed'");
    $db->bind(':record_id', $recordId);
    $result = $db->single();
    
    if ($result && $result['latest_year']) {
        // Return next year after last payment
        return $result['latest_year'] + 1;
    }
    
    // If no previous payments, use current year
    return date('Y');
}

/**
 * Get next due date for a record
 */
function getNextDueDate($recordId) {
    global $db;
    
    // Get the latest confirmed payment
    $db->query("SELECT due_date FROM payments 
                WHERE record_id = :record_id AND payment_status = 'confirmed' 
                ORDER BY date_paid DESC LIMIT 1");
    $db->bind(':record_id', $recordId);
    $result = $db->single();
    
    if ($result && $result['due_date']) {
        // Next due date is 1 year from last due date
        return date('Y-m-d', strtotime($result['due_date'] . ' + 1 year'));
    }
    
    // If no previous payments, due date is 1 year from now
    return date('Y-m-d', strtotime('+ 1 year'));
}



/**
 * Get Dashboard Stats (Staff)
 */
function getStaffStats() {
    global $db;
    $userId = $_SESSION['user_id'];
    
    $stats = [];
    
    // Records created by this staff
    $db->query("SELECT COUNT(*) as total FROM cemetery_records WHERE created_by = :user_id");
    $db->bind(':user_id', $userId);
    $stats['my_records'] = $db->single()['total'] ?? 0;
    
    // Payments encoded by this staff
    $db->query("SELECT COUNT(*) as total FROM payments WHERE created_by = :user_id");
    $db->bind(':user_id', $userId);
    $stats['my_payments'] = $db->single()['total'] ?? 0;
    
    // Total records
    $db->query("SELECT COUNT(*) as total FROM cemetery_records");
    $stats['total_records'] = $db->single()['total'] ?? 0;
    
    // Pending payments
    $db->query("SELECT COUNT(*) as total FROM payments WHERE payment_status = 'pending'");
    $stats['pending_payments'] = $db->single()['total'] ?? 0;
    
    // Total payments collected (all confirmed payments)
    $db->query("SELECT COALESCE(SUM(amount), 0) as total FROM payments WHERE payment_status = 'confirmed'");
    $stats['total_payments_collected'] = $db->single()['total'] ?? 0;
    
    // Payments due this month COUNT
    $db->query("SELECT COUNT(*) as count FROM payments WHERE payment_status = 'pending' AND MONTH(due_date) = MONTH(CURDATE()) AND YEAR(due_date) = YEAR(CURDATE())");
    $stats['due_this_month_count'] = $db->single()['count'] ?? 0;
    
    // Payments due this month AMOUNT (NEW)
    $db->query("SELECT COALESCE(SUM(amount), 0) as amount FROM payments WHERE payment_status = 'pending' AND MONTH(due_date) = MONTH(CURDATE()) AND YEAR(due_date) = YEAR(CURDATE())");
    $stats['due_this_month_amount'] = $db->single()['amount'] ?? 0.0;
    
    // Removed overdue_payments count
    
    // Total OR Issued
    $db->query("SELECT COUNT(*) as total FROM payments WHERE or_number IS NOT NULL AND or_number != ''");
    $stats['total_or_issued'] = $db->single()['total'] ?? 0;
    
    return $stats;
}

/**
 * Get Audit Logs
 */
function getAuditLogs($limit = 100) {
    global $db;
    
    $db->query("SELECT al.*, u.email, u.role 
                FROM audit_logs al 
                JOIN users u ON al.user_id = u.id 
                ORDER BY al.created_at DESC 
                LIMIT :limit");
    $db->bind(':limit', $limit, PDO::PARAM_INT);
    
    return $db->resultSet();
}

/**
 * Get Staff Pending Approvals
 */
function getPendingStaffApprovals() {
    global $db;
    
    $db->query("SELECT * FROM users WHERE role = 'staff' AND status = 'pending' ORDER BY created_at DESC");
    
    return $db->resultSet();
}

/**
 * Format Currency
 */
function formatCurrency($amount) {
    return '₱' . number_format($amount, 2);
}

/**
 * Format Date
 */
function formatDate($date) {
    return date('F j, Y', strtotime($date));
}

/**
 * Format DateTime
 */
function formatDateTime($datetime) {
    return date('F j, Y g:i A', strtotime($datetime));
}

/**
 * Redirect
 */
function redirect($url) {
    header('Location: ' . $url);
    exit;
}

/**
 * Show Message
 */
function showMessage($message, $type = 'info') {
    $_SESSION['message'] = $message;
    $_SESSION['message_type'] = $type;
}

/**
 * Display Flash Message
 */
function displayMessage() {
    if (isset($_SESSION['message'])) {
        $type = $_SESSION['message_type'] ?? 'info';
        $message = $_SESSION['message'];
        
        echo "<div class='alert alert-$type alert-dismissible fade show' role='alert'>";
        echo $message;
        echo "<button type='button' class='btn-close' data-bs-dismiss='alert'></button>";
        echo "</div>";
        
        unset($_SESSION['message'], $_SESSION['message_type']);
    }
}

/**
 * Generate OR Number
 * Format: OR-YYYYMM-XXXXX (e.g., OR-202603-00001)
 * Includes retry mechanism to prevent duplicate OR numbers
 */
function generateORNumber($maxRetries = 5) {
    global $db;
    
    $year = date('Y');
    $month = date('m');
    $prefix = "OR-$year$month-";
    
    for ($attempt = 0; $attempt < $maxRetries; $attempt++) {
        // Get the maximum sequence number for the current month
        // Using SUBSTRING_INDEX to extract the sequence after the last hyphen
        $db->query("SELECT MAX(CAST(SUBSTRING_INDEX(or_number, '-', -1) AS UNSIGNED)) as max_seq 
                    FROM payments 
                    WHERE or_number LIKE :pattern");
        $db->bind(':pattern', $prefix . "%");
        
        $result = $db->single();
        $nextSeq = ($result['max_seq'] ?? 0) + 1;
        
        $orNumber = $prefix . str_pad($nextSeq, 5, '0', STR_PAD_LEFT);
        
        // Verify this OR number doesn't already exist (additional safety check)
        $db->query("SELECT COUNT(*) as count FROM payments WHERE or_number = :or_number");
        $db->bind(':or_number', $orNumber);
        $checkResult = $db->single();
        
        if ($checkResult['count'] == 0) {
            // OR number is unique, return it
            return $orNumber;
        }
        
        // OR number already exists, try next sequence (rare case)
        error_log("Duplicate OR number detected: $orNumber, attempting next sequence");
    }
    
    // If all retries failed, throw an exception
    throw new Exception("Failed to generate unique OR number after $maxRetries attempts");
}

/**
 * Export to CSV
 */
function exportToCSV($data, $filename) {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    
    $output = fopen('php://output', 'w');
    
    // Add UTF-8 BOM for Excel
    fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));
    
    if (!empty($data)) {
        // Header row
        fputcsv($output, array_keys($data[0]));
        
        // Data rows
        foreach ($data as $row) {
            fputcsv($output, $row);
        }
    }
    
    fclose($output);
    exit;
}

/**
 * Backup Database
 */
function backupDatabase($backupName) {
    global $db;
    
    $tables = [];
    $result = $db->query("SHOW TABLES");
    $tables = $db->resultSet();
    
    $sql = "-- Cemetery System Database Backup\n";
    $sql .= "-- Generated: " . date('Y-m-d H:i:s') . "\n\n";
    
    foreach ($tables as $table) {
        $tableName = array_values($table)[0];
        
        // Drop table
        $sql .= "DROP TABLE IF EXISTS `$tableName`;\n";
        
        // Create table - use array_values to handle different MySQL key casing
        $createResult = $db->query("SHOW CREATE TABLE `$tableName`");
        $createRow = $db->single();
        $createTableSQL = array_values($createRow)[1] ?? '';
        $sql .= $createTableSQL . ";\n\n";
        
        // Insert data
        $db->query("SELECT * FROM `$tableName`");
        $rows = $db->resultSet();
        
        if (!empty($rows)) {
            foreach ($rows as $row) {
                $values = array_map(function($val) {
                    return is_null($val) ? 'NULL' : "'" . addslashes($val) . "'";
                }, array_values($row));
                
                $sql .= "INSERT INTO `$tableName` VALUES (" . implode(', ', $values) . ");\n";
            }
            $sql .= "\n";
        }
    }
    
    return $sql;
}

/**
 * Mock SMS Send (for testing)
 */
function sendMockSMS($phoneNumber, $message) {
    // Log the mock SMS
    error_log("MOCK SMS to $phoneNumber: $message");
    return true;
}

/**
 * Sanitize Input
 */
function sanitize($input) {
    return htmlspecialchars(strip_tags(trim($input)), ENT_QUOTES, 'UTF-8');
}

/**
 * Validate Email
 */
function validateEmail($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * Check Session Timeout
 */
function checkSessionTimeout($timeout = 1800) { // 30 minutes default
    if (isset($_SESSION['last_activity'])) {
        $elapsed = time() - $_SESSION['last_activity'];
        if ($elapsed > $timeout) {
            session_unset();
            session_destroy();
            return false;
        }
    }
    $_SESSION['last_activity'] = time();
    return true;
}

/**
 * Get All Records Sorted Alphabetically by Name
 * Returns all records without limit
 */
function getAllRecordsAlphabetical() {
    global $db;
    
    $db->query("SELECT * FROM cemetery_records ORDER BY deceased_name ASC, created_at DESC");
    
    return $db->resultSet();
}

/**
 * Get All Records Sorted Chronologically (Latest First)
 * Returns all records without limit, ordered by newest first
 */
function getAllRecordsChronological() {
    global $db;
    
    $db->query("SELECT * FROM cemetery_records ORDER BY created_at DESC, id DESC");
    
    return $db->resultSet();
}

/**
 * Search Records by Multiple Fields (Enhanced Search)
 */
function searchRecordsEnhanced($searchTerm, $field = 'all') {
    global $db;
    
    $conditions = [];
    
    if ($field === 'all' || $field === 'deceased_name') {
        $conditions[] = "deceased_name LIKE :deceased";
    }
    if ($field === 'all' || $field === 'lot_number') {
        $conditions[] = "lot_number LIKE :lot";
    }
    if ($field === 'all' || $field === 'record_code') {
        $conditions[] = "record_code LIKE :code";
    }
    if ($field === 'all' || $field === 'payer_contact') {
        $conditions[] = "payer_contact LIKE :contact";
    }
    if ($field === 'all' || $field === 'payer_name') {
        $conditions[] = "payer_name LIKE :payer";
    }
    
    $whereClause = implode(' OR ', $conditions);
    
    $db->query("SELECT * FROM cemetery_records WHERE $whereClause ORDER BY deceased_name ASC");
    
    $searchPattern = "%$searchTerm%";
    
    if ($field === 'all' || $field === 'deceased_name') {
        $db->bind(':deceased', $searchPattern);
    }
    if ($field === 'all' || $field === 'lot_number') {
        $db->bind(':lot', $searchPattern);
    }
    if ($field === 'all' || $field === 'record_code') {
        $db->bind(':code', $searchPattern);
    }
    if ($field === 'all' || $field === 'payer_contact') {
        $db->bind(':contact', $searchPattern);
    }
    if ($field === 'all' || $field === 'payer_name') {
        $db->bind(':payer', $searchPattern);
    }
    
    return $db->resultSet();
}

/**
 * Get Records Sorted by OR Number
 */
function getRecordsByORNumber($limit = 100) {
    global $db;
    
    $db->query("SELECT cr.*, p.or_number, p.amount as last_payment_amount, p.date_paid as last_payment_date
                FROM cemetery_records cr
                LEFT JOIN (
                    SELECT record_id, or_number, amount, date_paid
                    FROM payments
                    WHERE payment_status = 'confirmed'
                    ORDER BY date_paid DESC
                ) p ON cr.id = p.record_id
                ORDER BY p.or_number DESC, cr.deceased_name ASC
                LIMIT :limit");
    $db->bind(':limit', $limit, PDO::PARAM_INT);
    
    return $db->resultSet();
}

/**
 * Get Yearly Summary Report Data
 */
function getYearlySummary($year = null) {
    global $db;
    
    if ($year === null) {
        $year = date('Y');
    }
    
    $db->query("SELECT 
                    COUNT(DISTINCT cr.id) as total_records,
                    COALESCE(SUM(CASE WHEN p.payment_status = 'confirmed' THEN p.amount ELSE 0 END), 0) as total_collections,
                    COUNT(CASE WHEN p.payment_status = 'confirmed' THEN 1 END) as total_confirmed_transactions,
                    COUNT(CASE WHEN p.payment_status = 'pending' THEN 1 END) as total_pending,
                    COUNT(CASE WHEN p.due_date < CURDATE() AND p.payment_status NOT IN ('confirmed', 'cancelled') THEN 1 END) as total_overdue,
                    COUNT(DISTINCT p.coverage_year) as years_covered
                FROM cemetery_records cr
                LEFT JOIN payments p ON cr.id = p.record_id
                WHERE YEAR(COALESCE(p.date_paid, cr.created_at)) = :year
                OR YEAR(cr.created_at) = :year");
    $db->bind(':year', $year);
    
    return $db->single();
}

/**
 * Get Yearly Payment History
 */
function getYearlyPaymentHistory($recordId, $year = null) {
    global $db;
    
    if ($year === null) {
        $year = date('Y');
    }
    
    $db->query("SELECT * FROM payments 
                WHERE record_id = :record_id 
                AND coverage_year = :year
                ORDER BY date_paid DESC");
    $db->bind(':record_id', $recordId);
    $db->bind(':year', $year);
    
    return $db->resultSet();
}

/**
 * Get Next Due Date for Yearly Payment
 */
function getNextPaymentDueDate($recordId) {
    global $db;
    
    $db->query("SELECT MAX(due_date) as last_due_date FROM payments 
                WHERE record_id = :record_id AND payment_status = 'confirmed'");
    $db->bind(':record_id', $recordId);
    
    $result = $db->single();
    
    if ($result && $result['last_due_date']) {
        return date('Y-m-d', strtotime($result['last_due_date'] . ' + 1 year'));
    }
    
    return null;
}

/**
 * Check and Create Yearly Payment Reminder
 */
function createYearlyPaymentReminder($recordId, $lastPaymentDate, $amount) {
    global $db;
    
    // Calculate next due date (1 year from last payment)
    $nextDueDate = date('Y-m-d', strtotime($lastPaymentDate . ' + 1 year'));
    
    // Check if reminder already exists for this year
    $db->query("SELECT id FROM payments 
                WHERE record_id = :record_id 
                AND coverage_year = :year 
                AND payment_status = 'pending'");
    $db->bind(':record_id', $recordId);
    $db->bind(':year', date('Y', strtotime($nextDueDate)));
    
    $existing = $db->single();
    
    if (!$existing) {
        // Create pending payment for next year
        $orNumber = generateORNumber();
        
                    $db->query("INSERT INTO payments
                    (record_id, or_number, amount, date_paid, coverage_year, due_date, payment_status, yearly_reminder_enabled, created_by, next_due_date)
                    VALUES (:record_id, :or_number, :amount, NULL, :coverage_year, :due_date, 'pending', 1, NULL, :next_due_date)");
        
        $db->bind(':record_id', $recordId);
        $db->bind(':or_number', $orNumber);
        $db->bind(':amount', $amount);
        $db->bind(':coverage_year', date('Y', strtotime($nextDueDate)));
        $db->bind(':due_date', $nextDueDate);
        $db->bind(':next_due_date', $nextDueDate);
        
        return $db->execute();
    }
    
    return false;
}



/**
 * Get Payment Statistics by Year
 */
function getYearlyPaymentStats($year) {
    global $db;
    
    $db->query("SELECT 
                    MONTH(date_paid) as month,
                    COUNT(*) as total_transactions,
                    SUM(amount) as total_amount,
                    COUNT(CASE WHEN payment_status = 'confirmed' THEN 1 END) as confirmed_count,
                    COUNT(CASE WHEN payment_status = 'pending' THEN 1 END) as pending_count,
                    COUNT(CASE WHEN payment_status = 'overdue' THEN 1 END) as overdue_count
                FROM payments 
                WHERE YEAR(date_paid) = :year 
                AND date_paid IS NOT NULL
                GROUP BY MONTH(date_paid)
                ORDER BY month ASC");
    $db->bind(':year', $year);
    
    return $db->resultSet();
}

/**
 * Send Payment Confirmation Email
 */
function sendPaymentConfirmationEmail($email, $paymentDetails) {
    $subject = "Payment Confirmation - OR# {$paymentDetails['or_number']} - Cemetery System";
    
    $message = "
    <html>
    <head>
        <style>
            body { font-family: Arial, sans-serif; line-height: 1.6; }
            .container { max-width: 600px; margin: 0 auto; padding: 20px; }
            .header { background-color: #2c3e50; color: white; padding: 20px; text-align: center; }
            .content { padding: 20px; background-color: #f9f9f9; }
            .details { margin: 20px 0; background: white; padding: 15px; border-radius: 5px; }
            .detail-row { display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #eee; }
            .detail-label { font-weight: bold; color: #555; }
            .status-confirmed { color: #27ae60; font-weight: bold; }
            .footer { padding: 10px; text-align: center; font-size: 12px; color: #777; }
        </style>
    </head>
    <body>
        <div class='container'>
            <div class='header'>
                <h2>Cemetery Records Management System</h2>
                <p>Bayan ng Oton, Iloilo</p>
            </div>
            <div class='content'>
                <h3>Payment Confirmation</h3>
                <p>Dear <strong>{$paymentDetails['payer_name']}</strong>,</p>
                <p>We have received your payment. Here are the details:</p>
                <div class='details'>
                    <div class='detail-row'>
                        <span class='detail-label'>OR Number:</span>
                        <span>{$paymentDetails['or_number']}</span>
                    </div>
                    <div class='detail-row'>
                        <span class='detail-label'>Deceased Name:</span>
                        <span>{$paymentDetails['deceased_name']}</span>
                    </div>
                    <div class='detail-row'>
                        <span class='detail-label'>Lot Number:</span>
                        <span>{$paymentDetails['lot_number']}</span>
                    </div>
                    <div class='detail-row'>
                        <span class='detail-label'>Amount Paid:</span>
                        <span>" . formatCurrency($paymentDetails['amount']) . "</span>
                    </div>
                    <div class='detail-row'>
                        <span class='detail-label'>Date Paid:</span>
                        <span>" . formatDate($paymentDetails['date_paid']) . "</span>
                    </div>
                    <div class='detail-row'>
                        <span class='detail-label'>Coverage Year:</span>
                        <span>{$paymentDetails['coverage_year']}</span>
                    </div>
                    <div class='detail-row'>
                        <span class='detail-label'>Next Due Date:</span>
                        <span>" . formatDate($paymentDetails['due_date']) . "</span>
                    </div>
                    <div class='detail-row'>
                        <span class='detail-label'>Status:</span>
                        <span class='status-confirmed'>CONFIRMED</span>
                    </div>
                </div>
                <p>Please keep this receipt for your records.</p>
                <p>Thank you for your payment!</p>
            </div>
            <div class='footer'>
                <p>&copy; " . date('Y') . " Cemetery Records Management System - LGU Oton</p>
                <p>This is an automated confirmation. Please do not reply to this email.</p>
            </div>
        </div>
    </body>
    </html>
    ";
    
    return sendEmail($email, $subject, $message);
}

/**
 * Send Payment Reminder Email with PHPMailer
 */
function sendPaymentReminderEmail($email, $paymentDetails, $isOverdue = false) {
    $subject = $isOverdue 
        ? "OVERDUE Payment Reminder - Cemetery System" 
        : "Payment Due Soon - Cemetery System";
    
    $daysText = $isOverdue 
        ? abs($paymentDetails['days_overdue']) . ' days overdue' 
        : $paymentDetails['days_until_due'] . ' days';
    
    $statusClass = $isOverdue ? '#e74c3c' : '#f39c12';
    
    $message = "
    <html>
    <head>
        <style>
            body { font-family: Arial, sans-serif; line-height: 1.6; }
            .container { max-width: 600px; margin: 0 auto; padding: 20px; }
            .header { background-color: #2c3e50; color: white; padding: 20px; text-align: center; }
            .content { padding: 20px; background-color: #f9f9f9; }
            .details { margin: 20px 0; background: white; padding: 15px; border-radius: 5px; }
            .detail-row { display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #eee; }
            .detail-label { font-weight: bold; color: #555; }
            .status-overdue { color: #e74c3c; font-weight: bold; }
            .status-upcoming { color: #f39c12; font-weight: bold; }
            .footer { padding: 10px; text-align: center; font-size: 12px; color: #777; }
            .btn { display: inline-block; padding: 10px 20px; background: #3498db; color: white; text-decoration: none; border-radius: 5px; margin-top: 15px; }
        </style>
    </head>
    <body>
        <div class='container'>
            <div class='header'>
                <h2>Cemetery Records Management System</h2>
            </div>
            <div class='content'>
                <h3>" . ($isOverdue ? '⚠️ OVERDUE PAYMENT REMINDER' : '📅 Payment Due Soon') . "</h3>
                <div class='details'>
                    <div class='detail-row'>
                        <span class='detail-label'>OR Number:</span>
                        <span>{$paymentDetails['or_number']}</span>
                    </div>
                    <div class='detail-row'>
                        <span class='detail-label'>Deceased Name:</span>
                        <span>{$paymentDetails['deceased_name']}</span>
                    </div>
                    <div class='detail-row'>
                        <span class='detail-label'>Lot Number:</span>
                        <span>{$paymentDetails['lot_number']}</span>
                    </div>
                    <div class='detail-row'>
                        <span class='detail-label'>Amount Due:</span>
                        <span>" . formatCurrency($paymentDetails['amount']) . "</span>
                    </div>
                    <div class='detail-row'>
                        <span class='detail-label'>Due Date:</span>
                        <span>" . formatDate($paymentDetails['due_date']) . "</span>
                    </div>
                    <div class='detail-row'>
                        <span class='detail-label'>Status:</span>
                        <span class='" . ($isOverdue ? 'status-overdue' : 'status-upcoming') . "'>$daysText</span>
                    </div>
                </div>
                <p>Please make your payment as soon as possible to avoid any inconvenience.</p>
                <p>For questions, please contact the cemetery office.</p>
            </div>
            <div class='footer'>
                <p>&copy; " . date('Y') . " Cemetery Records Management System - LGU</p>
                <p>This is an automated reminder. Please do not reply to this email.</p>
            </div>
        </div>
    </body>
    </html>
    ";
    
    return sendEmail($email, $subject, $message);
}

/**
 * Get Record with Payment History
 */
function getRecordWithPaymentHistory($recordId) {
    global $db;
    
    // Get record details
    $db->query("SELECT * FROM cemetery_records WHERE id = :id");
    $db->bind(':id', $recordId);
    $record = $db->single();
    
    if ($record) {
        // Get all payments for this record
        $db->query("SELECT * FROM payments WHERE record_id = :record_id ORDER BY date_paid DESC");
        $db->bind(':record_id', $recordId);
        $record['payments'] = $db->resultSet();
        
        // Get next due date
        $record['next_due_date'] = getNextPaymentDueDate($recordId);
    }
    
    return $record;
}

/**
 * Lock Record with Reason
 */
function lockRecord($recordId, $userId, $reason = '') {
    global $db;
    
    $db->query("UPDATE cemetery_records 
                SET is_locked = 1, locked_at = NOW(), locked_by = :locked_by, lock_reason = :reason 
                WHERE id = :id");
    $db->bind(':id', $recordId);
    $db->bind(':locked_by', $userId);
    $db->bind(':reason', $reason);
    
    return $db->execute();
}

/**
 * Unlock Record
 */
function unlockRecord($recordId, $userId) {
    global $db;
    
    $db->query("UPDATE cemetery_records 
                SET is_locked = 0, locked_at = NULL, locked_by = NULL, lock_reason = NULL 
                WHERE id = :id");
    $db->bind(':id', $recordId);
    
    logAudit($userId, 'unlock_record', "Unlocked record ID: $recordId");
    
    return $db->execute();
}

// ============================================
// PAYMENT LOCKING FUNCTIONS
// ============================================

/**
 * Lock a payment record
 */
function lockPayment($paymentId, $userId, $reason = '') {
    global $db;
    
    $db->query("UPDATE payments 
                SET is_locked = 1, locked_at = NOW(), locked_by = :locked_by, lock_reason = :reason 
                WHERE id = :id");
    $db->bind(':id', $paymentId);
    $db->bind(':locked_by', $userId);
    $db->bind(':reason', $reason);
    
    logAudit($userId, 'lock_payment', "Locked payment ID: $paymentId. Reason: $reason");
    
    return $db->execute();
}

/**
 * Unlock a payment record
 */
function unlockPayment($paymentId, $userId) {
    global $db;
    
    $db->query("UPDATE payments 
                SET is_locked = 0, locked_at = NULL, locked_by = NULL, lock_reason = NULL 
                WHERE id = :id");
    $db->bind(':id', $paymentId);
    
    logAudit($userId, 'unlock_payment', "Unlocked payment ID: $paymentId");
    
    return $db->execute();
}

/**
 * Check if payment is locked
 */
function isPaymentLocked($paymentId) {
    global $db;
    
    $db->query("SELECT is_locked FROM payments WHERE id = :id");
    $db->bind(':id', $paymentId);
    $result = $db->single();
    
    return $result && $result['is_locked'] == 1;
}

/**
 * Auto-lock payment when marked as confirmed (Fully Paid)
 */
function autoLockPayment($paymentId, $userId, $reason = '') {
    global $db;
    
    // Check if payment is confirmed
    $db->query("SELECT payment_status FROM payments WHERE id = :id");
    $db->bind(':id', $paymentId);
    $payment = $db->single();
    
    if ($payment && $payment['payment_status'] === 'confirmed') {
        // Lock the payment
        lockPayment($paymentId, $userId, $reason);
        return true;
    }
    
    return false;
}

/**
 * Check if OR Number already exists
 */
function checkORNumberExists($orNumber, $excludePaymentId = null) {
    global $db;
    
    if ($excludePaymentId) {
        $db->query("SELECT id FROM payments WHERE or_number = :or_number AND id != :exclude_id");
        $db->bind(':or_number', $orNumber);
        $db->bind(':exclude_id', $excludePaymentId);
    } else {
        $db->query("SELECT id FROM payments WHERE or_number = :or_number");
        $db->bind(':or_number', $orNumber);
    }
    
    $result = $db->single();
    return $result ? $result['id'] : false;
}

/**
 * Check if record_id + coverage_year combination exists
 */
function checkRecordYearExists($recordId, $coverageYear, $excludePaymentId = null) {
    global $db;
    
    if ($excludePaymentId) {
        $db->query("SELECT id FROM payments WHERE record_id = :record_id AND coverage_year = :year AND id != :exclude_id");
        $db->bind(':record_id', $recordId);
        $db->bind(':year', $coverageYear);
        $db->bind(':exclude_id', $excludePaymentId);
    } else {
        $db->query("SELECT id FROM payments WHERE record_id = :record_id AND coverage_year = :year");
        $db->bind(':record_id', $recordId);
        $db->bind(':year', $coverageYear);
    }
    
    $result = $db->single();
    return $result ? $result['id'] : false;
}

/**
 * Get latest payment for a record
 */
function getLatestPaymentByRecordId($recordId) {
    global $db;
    
    $db->query("SELECT * FROM payments WHERE record_id = :record_id ORDER BY date_paid DESC LIMIT 1");
    $db->bind(':record_id', $recordId);
    
    return $db->single();
}

/**
 * Get all payments for a record with full details
 */
function getAllPaymentsWithDetails($recordId) {
    global $db;
    
    $db->query("SELECT p.*, cr.deceased_name, cr.lot_number, cr.record_code, cr.payer_name as record_payer_name
                FROM payments p 
                JOIN cemetery_records cr ON p.record_id = cr.id 
                WHERE p.record_id = :record_id 
                ORDER BY p.date_paid DESC, p.created_at DESC");
    $db->bind(':record_id', $recordId);
    
    return $db->resultSet();
}

// ============================================
// RECORD MANAGEMENT FUNCTIONS
// ============================================

/**
 * Check if record exists by record_code
 */
function checkRecordCodeExists($recordCode) {
    global $db;
    
    $db->query("SELECT id FROM cemetery_records WHERE record_code = :code");
    $db->bind(':code', $recordCode);
    $result = $db->single();
    
    return $result ? $result['id'] : false;
}

/**
 * Check if record has payments with given OR number
 */
function checkORNumberInPayments($orNumber) {
    global $db;
    
    $db->query("SELECT p.id, p.record_id, cr.record_code, cr.deceased_name 
                FROM payments p 
                JOIN cemetery_records cr ON p.record_id = cr.id 
                WHERE p.or_number = :or_number");
    $db->bind(':or_number', $orNumber);
    $result = $db->single();
    
    return $result ? $result : false;
}

/**
 * Find existing record by record_code or OR number
 */
function findExistingRecord($recordCode, $orNumber = null) {
    // First check by record_code
    $recordId = checkRecordCodeExists($recordCode);
    
    if ($recordId) {
        return ['found_by' => 'record_code', 'record_id' => $recordId];
    }
    
    // Then check by OR number in payments
    if ($orNumber) {
        $paymentInfo = checkORNumberInPayments($orNumber);
        if ($paymentInfo) {
            return ['found_by' => 'or_number', 'record_id' => $paymentInfo['record_id'], 'payment_info' => $paymentInfo];
        }
    }
    
    return null;
}

/**
 * Get payment summary for a record
 */
function getPaymentSummaryForRecord($recordId) {
    global $db;
    
    $db->query("SELECT 
                    COUNT(*) as total_payments,
                    SUM(CASE WHEN payment_status = 'confirmed' THEN amount ELSE 0 END) as total_paid,
                    SUM(CASE WHEN payment_status = 'pending' THEN amount ELSE 0 END) as total_pending,
                    SUM(CASE WHEN payment_status = 'overdue' THEN amount ELSE 0 END) as total_overdue,
                    MAX(date_paid) as last_payment_date,
                    MAX(CASE WHEN payment_status = 'confirmed' THEN coverage_year END) as latest_paid_year,
                    MAX(or_number) as latest_or_number
                FROM payments 
                WHERE record_id = :record_id");
    $db->bind(':record_id', $recordId);
    
    return $db->single();
}

// ============================================
// SMS FUNCTIONS
// ============================================

/**
 * Validate Philippine Phone Number
 * Accepts formats: 09123456789, +639123456789, 639123456789, 123456789
 * Returns normalized number or false if invalid
 */
function validatePhoneNumber($phone) {
    // Remove all spaces, dashes, and parentheses
    $phone = preg_replace('/[\s\-\(\)]/', '', $phone);
    
    // Check for valid Philippine phone number patterns
    // Pattern 1: +63 followed by 10 digits (e.g., +639123456789)
    if (preg_match('/^\+63[0-9]{10}$/', $phone)) {
        return $phone;
    }
    
    // Pattern 2: 63 followed by 10 digits (e.g., 639123456789)
    if (preg_match('/^63[0-9]{10}$/', $phone)) {
        return $phone;
    }
    
    // Pattern 3: 0 followed by 10 digits (e.g., 09123456789)
    if (preg_match('/^0[0-9]{10}$/', $phone)) {
        return '+63' . substr($phone, 1);
    }
    
    // Pattern 4: 10 digits without prefix (e.g., 9123456789)
    if (preg_match('/^[0-9]{10}$/', $phone)) {
        return '+63' . $phone;
    }
    
    // Pattern 5: 11 digits starting with 09 (mobile)
    if (preg_match('/^09[0-9]{9}$/', $phone)) {
        return '+63' . substr($phone, 1);
    }
    
    return false;
}

/**
 * Send SMS using configured provider (Twilio or Semaphore)
 */
function sendSMS($phoneNumber, $message, $clientId = null, $paymentId = null) {
    global $db;
    
    // Validate phone number
    $normalizedPhone = validatePhoneNumber($phoneNumber);
    
    if (!$normalizedPhone) {
        error_log("Invalid phone number: $phoneNumber");
        return [
            'success' => false,
            'error' => 'Invalid phone number format',
            'status' => 'failed'
        ];
    }
    
    // Check if SMS is enabled
    if (!defined('SMS_ENABLED') || !SMS_ENABLED) {
        error_log("SMS is disabled in configuration");
        return [
            'success' => false,
            'error' => 'SMS is disabled',
            'status' => 'disabled'
        ];
    }
    
    $provider = defined('SMS_PROVIDER') ? SMS_PROVIDER : 'mock';
    $status = 'failed';
    $errorMessage = '';
    $messageId = null;
    
    try {
        switch ($provider) {
            case 'twilio':
                $result = sendTwilioSMS($normalizedPhone, $message);
                $status = $result['success'] ? 'sent' : 'failed';
                $errorMessage = $result['error'] ?? '';
                $messageId = $result['message_id'] ?? null;
                break;
                
            case 'semaphore':
                $result = sendSemaphoreSMS($normalizedPhone, $message);
                $status = $result['success'] ? 'sent' : 'failed';
                $errorMessage = $result['error'] ?? '';
                $messageId = $result['message_id'] ?? null;
                break;
                
            case 'mock':
            default:
                // Mock SMS for testing - always succeeds
                $status = 'sent';
                $messageId = 'MOCK_' . time();
                error_log("MOCK SMS to $normalizedPhone: $message");
                break;
        }
    } catch (Exception $e) {
        $status = 'failed';
        $errorMessage = $e->getMessage();
        error_log("SMS Send Error: " . $e->getMessage());
    }
    
    // Log SMS to database
    if ($clientId && $db) {
        $db->query("INSERT INTO sms_logs (client_id, payment_id, phone_number, message, status, error_message, date_sent) 
                    VALUES (:client_id, :payment_id, :phone, :message, :status, :error, NOW())");
        $db->bind(':client_id', $clientId);
        $db->bind(':payment_id', $paymentId);
        $db->bind(':phone', $normalizedPhone);
        $db->bind(':message', $message);
        $db->bind(':status', $status);
        $db->bind(':error', $errorMessage);
        $db->execute();
    }
    
    return [
        'success' => ($status === 'sent'),
        'status' => $status,
        'message_id' => $messageId,
        'error' => $errorMessage
    ];
}

/**
 * Send SMS via Twilio
 */
function sendTwilioSMS($phoneNumber, $message) {
    // Check if Twilio SDK is available
    $autoloadPath = dirname(__FILE__) . '/../vendor/autoload.php';
    
    if (!file_exists($autoloadPath)) {
        error_log("Twilio SDK autoload not found. Please run 'composer install'.");
        return [
            'success' => false,
            'error' => 'Twilio SDK not installed. Run composer install.'
        ];
    }
    
    require_once $autoloadPath;
    
    // Get Twilio credentials from constants
    $accountSid = defined('TWILIO_ACCOUNT_SID') ? TWILIO_ACCOUNT_SID : '';
    $authToken = defined('TWILIO_AUTH_TOKEN') ? TWILIO_AUTH_TOKEN : '';
    $twilioPhone = defined('TWILIO_PHONE_NUMBER') ? TWILIO_PHONE_NUMBER : '';
    
    // Check if credentials are configured
    if (empty($accountSid) || empty($authToken) || $accountSid === 'YOUR_TWILIO_ACCOUNT_SID') {
        error_log("Twilio credentials not configured");
        return [
            'success' => false,
            'error' => 'Twilio credentials not configured'
        ];
    }
    
    try {
        $client = new Twilio\Rest\Client($accountSid, $authToken);
        
        $twilioMessage = $client->messages->create(
            $phoneNumber, // To
            [
                'from' => $twilioPhone,
                'body' => $message
            ]
        );
        
        return [
            'success' => true,
            'message_id' => $twilioMessage->sid
        ];
    } catch (Exception $e) {
        error_log("Twilio Error: " . $e->getMessage());
        return [
            'success' => false,
            'error' => $e->getMessage()
        ];
    }
}

/**
 * Send SMS via Semaphore (Alternative for Philippines)
 * Semaphore is often cheaper than Twilio for Philippine numbers
 */
function sendSemaphoreSMS($phoneNumber, $message) {
    $apiKey = defined('SEMAPHORE_API_KEY') ? SEMAPHORE_API_KEY : '';
    $senderName = defined('SEMAPHORE_SENDER_NAME') ? SEMAPHORE_SENDER_NAME : 'Cemetery';
    
    // Check if API key is configured
    if (empty($apiKey) || $apiKey === 'YOUR_SEMAPHORE_API_KEY') {
        return [
            'success' => false,
            'error' => 'Semaphore API key not configured'
        ];
    }
    
    // Convert phone number format for Semaphore
    // Semaphore expects: 639123456789 (without +)
    // Our validatePhoneNumber returns: +639123456789 (with +)
    $semaphorePhone = $phoneNumber;
    if (strpos($phoneNumber, '+63') === 0) {
        $semaphorePhone = '63' . substr($phoneNumber, 3);
    } elseif (strpos($phoneNumber, '0') === 0) {
        $semaphorePhone = '63' . substr($phoneNumber, 1);
    }
    
    // Semaphore API endpoint - try alternative endpoint
    $url = 'https://api.semaphore.co/api/v4/messages';
    
    // Prepare data - Semaphore expects JSON
    $postData = json_encode([
        'apikey' => $apiKey,
        'sendername' => $senderName,
        'number' => $semaphorePhone,
        'message' => $message
    ]);
    
    // Initialize cURL
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Accept: application/json'
    ]);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    
    if ($curlError) {
        error_log("Semaphore cURL Error: " . $curlError);
        return [
            'success' => false,
            'error' => $curlError
        ];
    }
    
    $responseData = json_decode($response, true);
    
    // Check for success
    if ($httpCode === 200 && isset($responseData[0]['status']) && $responseData[0]['status'] === 'Queued') {
        return [
            'success' => true,
            'message_id' => $responseData[0]['message_id'] ?? null
        ];
    } elseif ($httpCode === 200 && isset($responseData['status']) && $responseData['status'] === 'queued') {
        // Alternative success format
        return [
            'success' => true,
            'message_id' => $responseData['message_id'] ?? null
        ];
    } else {
        $errorMsg = isset($responseData[0]['error']) ? $responseData[0]['error'] : 
                    (isset($responseData['error']) ? $responseData['error'] : 
                    "HTTP $httpCode: Unknown error");
        error_log("Semaphore Error: " . $errorMsg . " | Response: " . $response);
        return [
            'success' => false,
            'error' => $errorMsg
        ];
    }
}

/**
 * Format SMS reminder message
 */
function formatReminderMessage($payerName, $dueDate, $amount, $isOverdue = false) {
    $formattedDate = date('F j, Y', strtotime($dueDate));
    $formattedAmount = formatCurrency($amount);
    
    $statusText = $isOverdue ? 'overdue' : 'due';
    
    $message = "Good day {$payerName}, this is a reminder that your cemetery payment due on {$formattedDate} is {$statusText}. Please settle it immediately. Thank you.";
    
    // Truncate message if too long (SMS limit is 160 characters for single SMS)
    // But most providers support up to 160 characters per segment
    // For long messages, we'll let the provider handle splitting
    if (strlen($message) > 480) {
        $message = substr($message, 0, 477) . '...';
    }
    
    return $message;
}

/**
 * Check if reminder should be sent for a payment
 */
function shouldSendReminder($paymentId) {
    global $db;
    
    // Check if reminder already sent for this payment today
    $db->query("SELECT COUNT(*) as count FROM sms_logs 
                WHERE payment_id = :payment_id 
                AND DATE(date_sent) = CURDATE() 
                AND status = 'sent'");
    $db->bind(':payment_id', $paymentId);
    $result = $db->single();
    
    // Also check the reminder_sent column in payments table
    $db->query("SELECT reminder_sent, due_date, payment_status FROM payments WHERE id = :id");
    $db->bind(':id', $paymentId);
    $payment = $db->single();
    
    if (!$payment) {
        return false;
    }
    
    // If reminder already sent today, don't send again
    if ($result['count'] > 0) {
        return false;
    }
    
    // If reminder_sent is 'yes', check if we need to send for different reminder type
    // We'll send for: 3 days before, on due date, and overdue
    $dueDate = strtotime($payment['due_date']);
    $today = strtotime(date('Y-m-d'));
    $daysDiff = floor(($dueDate - $today) / (60 * 60 * 24));
    
    // Check reminder conditions
    $shouldRemind = false;
    
    // 3 days before due date
    if (defined('SMS_REMINDER_DAYS_BEFORE') && $daysDiff == SMS_REMINDER_DAYS_BEFORE) {
        $shouldRemind = true;
    }
    
    // On due date
    if (defined('SMS_SEND_ON_DUE_DATE') && SMS_SEND_ON_DUE_DATE && $daysDiff == 0) {
        $shouldRemind = true;
    }
    
    // Overdue
    if (defined('SMS_SEND_OVERDUE') && SMS_SEND_OVERDUE && $daysDiff < 0) {
        $shouldRemind = true;
    }
    
    return $shouldRemind;
}

// ============================================
// NOTIFICATION FUNCTIONS
// ============================================

/**
 * Create a new notification
 */
function createNotification($userId, $type, $title, $message, $link = null) {
    global $db;
    
    $db->query("INSERT INTO notifications (user_id, type, title, message, link) VALUES (:user_id, :type, :title, :message, :link)");
    $db->bind(':user_id', $userId);
    $db->bind(':type', $type);
    $db->bind(':title', $title);
    $db->bind(':message', $message);
    $db->bind(':link', $link);
    
    return $db->execute();
}

/**
 * Create notification for all admins
 */
function createAdminNotification($type, $title, $message, $link = null) {
    global $db;
    
    // Get all admin users
    $db->query("SELECT id FROM users WHERE role = 'admin' AND status = 'active'");
    $admins = $db->resultSet();
    
    foreach ($admins as $admin) {
        createNotification($admin['id'], $type, $title, $message, $link);
    }
    
    return count($admins);
}

/**
 * Get notifications for a user
 */
function getNotifications($userId, $limit = 20, $unreadOnly = false) {
    global $db;
    
    $sql = "SELECT * FROM notifications WHERE user_id = :user_id";
    
    if ($unreadOnly) {
        $sql .= " AND is_read = 0";
    }
    
    $sql .= " ORDER BY created_at DESC LIMIT :limit";
    
    $db->query($sql);
    $db->bind(':user_id', $userId);
    $db->bind(':limit', $limit, PDO::PARAM_INT);
    
    return $db->resultSet();
}

/**
 * Get unread notification count for a user
 */
function getUnreadNotificationCount($userId) {
    global $db;
    
    $db->query("SELECT COUNT(*) as count FROM notifications WHERE user_id = :user_id AND is_read = 0");
    $db->bind(':user_id', $userId);
    
    $result = $db->single();
    return $result['count'] ?? 0;
}

/**
 * Mark a notification as read
 */
function markNotificationAsRead($notificationId, $userId) {
    global $db;
    
    $db->query("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE id = :id AND user_id = :user_id");
    $db->bind(':id', $notificationId);
    $db->bind(':user_id', $userId);
    
    return $db->execute();
}

/**
 * Mark all notifications as read for a user
 */
function markAllNotificationsAsRead($userId) {
    global $db;
    
    $db->query("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE user_id = :user_id AND is_read = 0");
    $db->bind(':user_id', $userId);
    
    return $db->execute();
}

/**
 * Delete a notification
 */
function deleteNotification($notificationId, $userId) {
    global $db;
    
    $db->query("DELETE FROM notifications WHERE id = :id AND user_id = :user_id");
    $db->bind(':id', $notificationId);
    $db->bind(':user_id', $userId);
    
    return $db->execute();
}

/**
 * Clear all notifications for a user
 */
function clearAllNotifications($userId) {
    global $db;
    
    $db->query("DELETE FROM notifications WHERE user_id = :user_id");
    $db->bind(':user_id', $userId);
    
    return $db->execute();
}

/**
 * Generate notifications from system data (call this on dashboard load)
 * Creates notifications for pending staff only (RESTORED - no overdue logic)
 */
function generateSystemNotifications($adminId) {
    global $db;
    
    $notificationsCreated = 0;
    
    // Check for pending staff registrations
    $db->query("SELECT id, email FROM users WHERE role = 'staff' AND status = 'pending'");
    $pendingStaff = $db->resultSet();
    
    foreach ($pendingStaff as $staff) {
        // Check if notification already exists
        $db->query("SELECT id FROM notifications 
                    WHERE user_id = :user_id 
                    AND type = 'staff_pending' 
                    AND message LIKE :pattern
                    AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)");
        $db->bind(':user_id', $adminId);
        $db->bind(':pattern', '%' . $staff['email'] . '%');
        
        $existing = $db->single();
        
        if (!$existing) {
            $title = 'Pending Staff Approval';
            $message = "New staff registration pending approval: {$staff['email']}";
            $link = '../admin/staff_approval.php';
            
            createNotification($adminId, 'staff_pending', $title, $message, $link);
            $notificationsCreated++;
        }
    }
    
    return $notificationsCreated;
}

/**
 * Get time ago string from datetime
 */
function timeAgo($datetime) {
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

// ============================================
// SYSTEM INTEGRATION FUNCTIONS
// ============================================











/**
 * Get payment status with automatic calculation
 * Returns the current status considering the due date
 */
function getPaymentStatus($payment) {
    // If already confirmed or cancelled, return as-is
    if ($payment['payment_status'] === 'confirmed' || $payment['payment_status'] === 'cancelled') {
        return $payment['payment_status'];
    }
    
    // Check if overdue based on due date
    $dueDate = strtotime($payment['due_date']);
    $now = time();
    
    if ($dueDate < $now) {
        return 'overdue';
    }
    
    // Check if due soon (within 7 days)
    $daysUntilDue = floor(($dueDate - $now) / (60 * 60 * 24));
    if ($daysUntilDue <= 7) {
        return 'due_soon';
    }
    
    return $payment['payment_status'];
}

/** REMOVED: getCategorizedPayments (overdue categorization) */

/**
 * Create notification for payment events
 * Called when payments are added, updated, or verified
 */
function createPaymentNotification($paymentId, $eventType) {
    global $db;
    
    // Get payment details with record info
    $db->query("SELECT p.*, cr.deceased_name, cr.lot_number, cr.record_code, cr.payer_name
                FROM payments p 
                JOIN cemetery_records cr ON p.record_id = cr.id
                WHERE p.id = :id");
    $db->bind(':id', $paymentId);
    $payment = $db->single();
    
    if (!$payment) {
        return false;
    }
    
    $title = '';
    $message = '';
    $type = '';
    $link = '../admin/payment_history.php';
    
    switch ($eventType) {
        case 'added':
            $type = 'payment_added';
            $title = 'New Payment Added';
            $message = "New payment of " . formatCurrency($payment['amount']) . " for {$payment['deceased_name']} (Lot: {$payment['lot_number']}) - Status: {$payment['payment_status']}";
            break;
            
        case 'verified':
            $type = 'payment_verified';
            $title = 'Payment Verified';
            $message = "Payment of " . formatCurrency($payment['amount']) . " for {$payment['deceased_name']} has been verified and confirmed.";
            $link = '../admin/verify_payments.php';
            break;
            
        case 'overdue':
            $type = 'payment_overdue';
            $daysOverdue = floor((time() - strtotime($payment['due_date'])) / (60 * 60 * 24));
            $title = 'Payment Overdue';
            $message = "Payment for {$payment['deceased_name']} (Lot: {$payment['lot_number']}) is {$daysOverdue} days overdue. Amount: " . formatCurrency($payment['amount']);
            $link = '../admin/reminders.php?filter=overdue';
            break;
            
        case 'due_soon':
            $type = 'payment_due_soon';
            $daysUntil = floor((strtotime($payment['due_date']) - time()) / (60 * 60 * 24));
            $title = 'Payment Due Soon';
            $message = "Payment for {$payment['deceased_name']} (Lot: {$payment['lot_number']}) is due in {$daysUntil} days. Amount: " . formatCurrency($payment['amount']);
            $link = '../admin/reminders.php?filter=upcoming';
            break;
            
        default:
            return false;
    }
    
    // Create notification for all admins
    return createAdminNotification($type, $title, $message, $link);
}



// ============================================
// CLIENT PAYMENT TRACKING FUNCTIONS
// ============================================

/**
 * Calculate total paid amount for a client (record)
 * Includes confirmed, paid, and partial payment statuses
 */
function getTotalPaidForClient($recordId) {
    global $db;
    
    $db->query("SELECT COALESCE(SUM(amount), 0) as total_paid 
                FROM payments 
                WHERE record_id = :record_id AND payment_status IN ('confirmed', 'paid', 'partial')");
    $db->bind(':record_id', $recordId);
    $result = $db->single();
    
    return $result['total_paid'] ?? 0;
}

/**
 * Calculate outstanding balance for a client (record)
 * Outstanding = Pending + Overdue payments
 */
function getOutstandingBalanceForClient($recordId) {
    global $db;
    
    $db->query("SELECT COALESCE(SUM(amount), 0) as outstanding 
                FROM payments 
                WHERE record_id = :record_id AND payment_status IN ('pending', 'overdue')");
    $db->bind(':record_id', $recordId);
    $result = $db->single();
    
    return $result['outstanding'] ?? 0;
}

/**
 * Get next due date for a client (record)
 * Calculates from the latest confirmed payment's coverage year
 */
function getNextDueDateForClient($recordId) {
    global $db;
    
    // Get the latest confirmed payment's coverage year
    $db->query("SELECT MAX(coverage_year) as latest_year, MAX(due_date) as latest_due_date
                FROM payments 
                WHERE record_id = :record_id AND payment_status = 'confirmed'");
    $db->bind(':record_id', $recordId);
    $result = $db->single();
    
    if ($result && $result['latest_year']) {
        // Next due year is coverage year + 1
        $nextYear = $result['latest_year'] + 1;
        // Due date is January 1st of the next year
        return date('Y-m-d', strtotime($nextYear . '-01-01'));
    }
    
    // If no confirmed payments, return null
    return null;
}

/**
 * Get complete payment tracking info for a client
 * Returns: last_payment_date, next_due_date, total_paid, outstanding_balance
 */
function getClientPaymentTracking($recordId) {
    global $db;
    
    $tracking = [
        'last_payment_date' => null,
        'last_payment_update' => null,
        'next_due_date' => null,
        'total_paid' => 0,
        'outstanding_balance' => 0,
        'latest_or_number' => null,
        'latest_coverage_year' => null,
        'payment_count' => 0
    ];
    
    // Get record info from cemetery_records
    $db->query("SELECT last_payment_date, last_payment_update, next_due_date, outstanding_balance 
                FROM cemetery_records WHERE id = :id");
    $db->bind(':id', $recordId);
    $record = $db->single();
    
    if ($record) {
        $tracking['last_payment_date'] = $record['last_payment_date'];
        $tracking['last_payment_update'] = $record['last_payment_update'];
        $tracking['next_due_date'] = $record['next_due_date'];
        $tracking['outstanding_balance'] = $record['outstanding_balance'] ?? 0;
    }
    
    // Get payment stats
    $db->query("SELECT 
                    COALESCE(SUM(CASE WHEN payment_status = 'confirmed' THEN amount ELSE 0 END), 0) as total_paid,
                    COUNT(*) as payment_count,
                    MAX(or_number) as latest_or_number,
                    MAX(CASE WHEN payment_status = 'confirmed' THEN coverage_year END) as latest_coverage_year
                FROM payments 
                WHERE record_id = :record_id");
    $db->bind(':record_id', $recordId);
    $paymentStats = $db->single();
    
    if ($paymentStats) {
        $tracking['total_paid'] = $paymentStats['total_paid'] ?? 0;
        $tracking['payment_count'] = $paymentStats['payment_count'] ?? 0;
        $tracking['latest_or_number'] = $paymentStats['latest_or_number'];
        $tracking['latest_coverage_year'] = $paymentStats['latest_coverage_year'];
        
        // Recalculate outstanding if not set in record
        if ($tracking['outstanding_balance'] == 0) {
            $tracking['outstanding_balance'] = getOutstandingBalanceForClient($recordId);
        }
        
        // Recalculate next due date if not set in record
        if (!$tracking['next_due_date'] && $tracking['latest_coverage_year']) {
            $tracking['next_due_date'] = getNextDueDateForClient($recordId);
        }
    }
    
    return $tracking;
}

/**
 * Update client payment summary in cemetery_records table
 * This should be called after payment insert/update/delete
 */
function updateClientPaymentSummary($recordId) {
    global $db;
    
    $tracking = getClientPaymentTracking($recordId);
    
    $db->query("UPDATE cemetery_records 
                SET last_payment_date = :last_payment_date,
                    last_payment_update = NOW(),
                    outstanding_balance = :outstanding_balance,
                    next_due_date = :next_due_date
                WHERE id = :id");
    
    $db->bind(':last_payment_date', $tracking['last_payment_date']);
    $db->bind(':outstanding_balance', $tracking['outstanding_balance']);
    $db->bind(':next_due_date', $tracking['next_due_date']);
    $db->bind(':id', $recordId);
    
    return $db->execute();
}

/**
 * Sync payment status between payments and cemetery_records tables
 * 
 * This function ensures that when a payment is updated, the corresponding
 * record's payment_status is also updated to maintain data consistency.
 * 
 * Logic:
 * - If payment_status = 'confirmed' or 'paid' → records.payment_status = 'Paid'
 * - If payment_status = 'partial' → records.payment_status = 'Partial'
 * - If payment_status = 'unpaid' → records.payment_status = 'Unpaid'
 * 
 * @param int $recordId The record ID to sync
 * @param string $paymentStatus The payment status from payments table
 * @return bool Success status
 */
function syncPaymentStatusWithRecord($recordId, $paymentStatus) {
    global $db;
    
    // Map payment status to record payment status
    $recordPaymentStatus = 'Unpaid';
    
    if ($paymentStatus === 'confirmed' || $paymentStatus === 'paid') {
        $recordPaymentStatus = 'Paid';
    } elseif ($paymentStatus === 'partial') {
        $recordPaymentStatus = 'Partial';
    } else {
        $recordPaymentStatus = 'Unpaid';
    }
    
    // Update payment_status in cemetery_records table
    $db->query("UPDATE cemetery_records 
                SET payment_status = :payment_status,
                    last_payment_update = NOW()
                WHERE id = :record_id");
    
    $db->bind(':payment_status', $recordPaymentStatus);
    $db->bind(':record_id', $recordId);
    
    return $db->execute();
}

/**
 * Check if a record exists before adding payment
 * Returns record info if exists, false otherwise
 */
function checkRecordExists($recordId) {
    global $db;
    
    $db->query("SELECT id, record_code, deceased_name, payer_name, lot_number, is_locked 
                FROM cemetery_records WHERE id = :id");
    $db->bind(':id', $recordId);
    
    return $db->single();
}

/**
 * Validate payment can be added for a record
 * Returns array with 'valid' boolean and 'error' message
 */
function validatePaymentForRecord($recordId) {
    $record = checkRecordExists($recordId);
    
    if (!$record) {
        return ['valid' => false, 'error' => 'Record not found. Cannot add payment without an existing record.'];
    }
    
    if ($record['is_locked']) {
        return ['valid' => false, 'error' => 'Record is locked. Cannot add payment to a locked record.'];
    }
    
    return ['valid' => true, 'error' => null, 'record' => $record];
}

/**
 * Get all records with payment summary for dropdowns
 * Sorted alphabetically by payer name
 */
function getRecordsForPaymentDropdown() {
    global $db;
    
    // Use a two-level subquery to avoid invalid use of group function
    // First, get the MAX(date_paid) per record_id in an inner subquery
    // Then, calculate next_due_date in the outer subquery
    $db->query("SELECT 
                    cr.id,
                    cr.record_code,
                    cr.deceased_name,
                    cr.lot_number,
                    cr.payer_name,
                    cr.is_locked,
                    COALESCE(payment_stats.total_paid, 0) as total_paid,
                    COALESCE(payment_stats.outstanding, 0) as outstanding,
                    payment_stats.next_due_date,
                    payment_stats.latest_payment_status
                FROM cemetery_records cr
                LEFT JOIN (
                    SELECT 
                        p.record_id,
                        SUM(CASE WHEN p.payment_status = 'confirmed' THEN p.amount ELSE 0 END) as total_paid,
                        SUM(CASE WHEN p.payment_status IN ('pending', 'overdue') THEN p.amount ELSE 0 END) as outstanding,
                        MAX(p.payment_status) as latest_payment_status,
                        MAX(CASE WHEN p.payment_status = 'confirmed' THEN DATE_ADD(latest_dates.max_date_paid, INTERVAL 1 YEAR) END) as next_due_date
                    FROM payments p
                    LEFT JOIN (
                        SELECT record_id, MAX(date_paid) as max_date_paid
                        FROM payments
                        WHERE payment_status = 'confirmed' AND date_paid IS NOT NULL
                        GROUP BY record_id
                    ) latest_dates ON p.record_id = latest_dates.record_id
                    GROUP BY p.record_id
                ) payment_stats ON cr.id = payment_stats.record_id
                ORDER BY cr.payer_name ASC, cr.deceased_name ASC");
    
    return $db->resultSet();
}

/**
 * Search records by payer name, OR number, or other fields
 * Used for enhanced filtering
 */
function searchRecordsAdvanced($searchTerm, $filters = []) {
    global $db;
    
    $conditions = ["cr.deceased_name LIKE :search1 OR cr.payer_name LIKE :search2 OR cr.record_code LIKE :search3 OR cr.lot_number LIKE :search4"];
    $params = [
        ':search1' => "%$searchTerm%",
        ':search2' => "%$searchTerm%",
        ':search3' => "%$searchTerm%",
        ':search4' => "%$searchTerm%"
    ];
    
    // Add OR number search
    $conditions[] = "p.or_number LIKE :search5";
    $params[':search5'] = "%$searchTerm%";
    
    // Add payment year filter
    if (!empty($filters['payment_year'])) {
        $conditions[] = "p.coverage_year = :payment_year";
        $params[':payment_year'] = $filters['payment_year'];
    }
    
    // Add payment status filter
    if (!empty($filters['payment_status'])) {
        $conditions[] = "p.payment_status = :payment_status";
        $params[':payment_status'] = $filters['payment_status'];
    }
    
    // Add funeral date filter
    if (!empty($filters['funeral_date_from'])) {
        $conditions[] = "cr.date_of_burial >= :date_from";
        $params[':date_from'] = $filters['funeral_date_from'];
    }
    if (!empty($filters['funeral_date_to'])) {
        $conditions[] = "cr.date_of_burial <= :date_to";
        $params[':date_to'] = $filters['funeral_date_to'];
    }
    
    $whereClause = implode(' AND ', array_map(function($c) { return "($c)"; }, $conditions));
    
    $db->query("SELECT DISTINCT cr.*, 
                    p.or_number as latest_or_number,
                    p.payment_status as latest_payment_status,
                    p.coverage_year as latest_coverage_year
                FROM cemetery_records cr
                LEFT JOIN payments p ON cr.id = p.record_id
                WHERE $whereClause
                ORDER BY cr.payer_name ASC, cr.deceased_name ASC");
    
    foreach ($params as $key => $value) {
        $db->bind($key, $value);
    }
    
    return $db->resultSet();
}

// ============================================
// PAYMENTS 2 - ENHANCED PAYMENT STATUS FUNCTIONS
// ============================================

/**
 * Calculate payment status based on payment amount vs total due
 * This is the core function for Payments 2 feature
 * 
 * Logic:
 * - Payment Amount = 0 → Unpaid
 * - 0 < Payment Amount < Total Due → Partial
 * - Payment Amount >= Total Due → Paid
 * 
 * @param float $paymentAmount The payment amount
 * @param float|null $totalDue Optional total due amount (defaults to DEFAULT_MAINTENANCE_FEE)
 * @return string Payment status: 'unpaid', 'partial', or 'paid'
 */
function calculatePaymentStatusByAmount($paymentAmount, $totalDue = null) {
    if ($totalDue === null) {
        $totalDue = defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500.00;
    }
    
    $paymentAmount = floatval($paymentAmount);
    
    if ($paymentAmount == 0) {
        return 'unpaid';
    } elseif ($paymentAmount >= $totalDue) {
        return 'paid';
    } else {
        return 'partial';
    }
}

/**
 * Auto-detect if payment is overdue
 * Checks:
 * 1. If due_date < current date AND total paid < total due
 * 2. If coverage_year < current_year AND total paid < total due
 * 
 * @param int $recordId The record ID to check
 * @param string $coverageYear The coverage year of the payment
 * @param string|null $dueDate Optional due date override
 * @return bool True if overdue, false otherwise
 */
function autoDetectOverdue($recordId, $coverageYear, $dueDate = null) {
    global $db;
    
    $currentYear = date('Y');
    $today = strtotime(date('Y-m-d'));
    
    // Check 1: Coverage year is in the past
    if (intval($coverageYear) < $currentYear) {
        // Get total paid for this record
        $totalPaid = getTotalPaidForRecord($recordId);
        $totalDue = defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500.00;
        
        if ($totalPaid < $totalDue) {
            return true;
        }
    }
    
    // Check 2: Due date has passed
    if ($dueDate !== null) {
        $dueTimestamp = strtotime($dueDate);
        if ($dueTimestamp < $today) {
            // Get total paid for this record
            $totalPaid = getTotalPaidForRecord($recordId);
            $totalDue = defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500.00;
            
            if ($totalPaid < $totalDue) {
                return true;
            }
        }
    }
    
    return false;
}

/**
 * Get total paid amount for a specific record (for payments 2)
 * Includes confirmed, paid, and partial payment statuses
 * @param int $recordId The record ID
 * @return float Total paid amount
 */
function getTotalPaidForRecord($recordId) {
    global $db;
    
    $db->query("SELECT COALESCE(SUM(amount), 0) as total_paid 
                FROM payments 
                WHERE record_id = :record_id AND payment_status IN ('confirmed', 'paid', 'partial')");
    $db->bind(':record_id', $recordId);
    $result = $db->single();
    
    return floatval($result['total_paid'] ?? 0);
}

/**
 * Get complete payment tracking summary for a client record
 * Returns: last_payment_date, next_due_date, total_paid, remaining_balance
 * 
 * @param int $recordId The record ID
 * @return array Payment tracking details
 */
function getPaymentTrackingSummary($recordId) {
    global $db;
    
    $totalDue = defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500.00;
    
    // Get total paid - include confirmed, paid, AND partial
    $db->query("SELECT COALESCE(SUM(amount), 0) as total_paid, 
                MAX(date_paid) as last_payment_date,
                MAX(updated_at) as last_payment_update,
                MAX(coverage_year) as latest_coverage_year,
                MAX(due_date) as latest_due_date
                FROM payments 
                WHERE record_id = :record_id AND payment_status IN ('confirmed', 'paid', 'partial')");
    $db->bind(':record_id', $recordId);
    $result = $db->single();
    
    $totalPaid = floatval($result['total_paid'] ?? 0);
    $lastPaymentDate = $result['last_payment_date'] ?? null;
    $lastPaymentUpdate = $result['last_payment_update'] ?? null;
    $latestCoverageYear = $result['latest_coverage_year'] ?? null;
    $latestDueDate = $result['latest_due_date'] ?? null;
    
    // Calculate remaining balance
    $remainingBalance = max(0, $totalDue - $totalPaid);
    
    // Calculate next due date (1 year from last due date or current date)
    $nextDueDate = null;
    if ($latestDueDate) {
        $nextDueDate = date('Y-m-d', strtotime($latestDueDate . ' + 1 year'));
    } elseif ($lastPaymentDate) {
        $nextDueDate = date('Y-m-d', strtotime($lastPaymentDate . ' + 1 year'));
    } else {
        // No payments yet, due date is 1 year from now
        $nextDueDate = date('Y-m-d', strtotime('+ 1 year'));
    }
    
    // Determine overall payment status
    $isOverdue = false;
    
    // Check if overdue by due date
    if ($latestDueDate && strtotime($latestDueDate) < time() && $totalPaid < $totalDue) {
        $isOverdue = true;
    }
    
    // Check if overdue by coverage year
    if ($latestCoverageYear && intval($latestCoverageYear) < date('Y') && $totalPaid < $totalDue) {
        $isOverdue = true;
    }
    
    // Determine status based on amount
    if ($isOverdue) {
        $overallStatus = 'Overdue';
    } elseif ($totalPaid >= $totalDue) {
        $overallStatus = 'Paid';
    } elseif ($totalPaid > 0) {
        $overallStatus = 'Partial';
    } else {
        $overallStatus = 'Unpaid';
    }
    
    return [
        'last_payment_date' => $lastPaymentDate,
        'last_payment_update' => $lastPaymentUpdate,
        'next_due_date' => $nextDueDate,
        'total_paid' => $totalPaid,
        'total_due' => $totalDue,
        'remaining_balance' => $remainingBalance,
        'latest_coverage_year' => $latestCoverageYear,
        'payment_status' => $overallStatus,
        'is_overdue' => $isOverdue
    ];
}

/**
 * Determine final payment status considering both amount and overdue detection
 * This combines calculatePaymentStatusByAmount and autoDetectOverdue
 * 
 * @param float $paymentAmount The payment amount being added
 * @param int $recordId The record ID
 * @param string $coverageYear The coverage year
 * @param string|null $dueDate Optional due date
 * @return string Final payment status
 */
function determineFinalPaymentStatus($paymentAmount, $recordId, $coverageYear, $dueDate = null) {
    // First, calculate status based on amount
    $amountStatus = calculatePaymentStatusByAmount($paymentAmount);
    
    // If amount status is 'paid' (full payment), return 'paid'
    if ($amountStatus === 'paid') {
        return 'paid';
    }
    
    // If amount is partial or unpaid, check for overdue
    // Get total paid including this payment
    $currentTotalPaid = getTotalPaidForRecord($recordId);
    $newTotalPaid = $currentTotalPaid + floatval($paymentAmount);
    $totalDue = defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500.00;
    
    // Check if overdue
    $isOverdue = false;
    
    // Check by coverage year
    $currentYear = date('Y');
    if (intval($coverageYear) < $currentYear && $newTotalPaid < $totalDue) {
        $isOverdue = true;
    }
    
    // Check by due date
    if ($dueDate !== null && strtotime($dueDate) < time() && $newTotalPaid < $totalDue) {
        $isOverdue = true;
    }
    
    if ($isOverdue) {
        return 'overdue';
    }
    
    // Return amount-based status
    return $amountStatus;
}

/**
 * Trigger automated reminders for payments
 * This can be called by cron job or manually
 * 
 * @param string $type 'upcoming' or 'overdue'
 * @param int $days Number of days to look ahead (for upcoming)
 * @return array Results of reminder sending
 */
function triggerPaymentReminders($type = 'upcoming', $days = 7) {
    global $db;
    
    $results = [
        'total' => 0,
        'sent' => 0,
        'failed' => 0,
        'errors' => []
    ];
    
    if ($type === 'overdue') {
        // Get overdue payments
        $db->query("SELECT p.*, cr.deceased_name, cr.lot_number, cr.payer_name, cr.payer_contact, cr.payer_email
                    FROM payments p 
                    JOIN cemetery_records cr ON p.record_id = cr.id
                    WHERE p.due_date < CURDATE() 
                    AND p.payment_status NOT IN ('confirmed', 'paid', 'cancelled')");
    } else {
        // Get upcoming payments (due within X days)
        $db->query("SELECT p.*, cr.deceased_name, cr.lot_number, cr.payer_name, cr.payer_contact, cr.payer_email
                    FROM payments p 
                    JOIN cemetery_records cr ON p.record_id = cr.id
                    WHERE p.due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL :days DAY)
                    AND p.payment_status NOT IN ('confirmed', 'paid', 'cancelled')");
        $db->bind(':days', $days);
    }
    
    $payments = $db->resultSet();
    $results['total'] = count($payments);
    
    foreach ($payments as $payment) {
        // Skip if no contact info
        if (empty($payment['payer_contact']) && empty($payment['payer_email'])) {
            continue;
        }
        
        $message = '';
        
        if ($type === 'overdue') {
            $daysOverdue = floor((time() - strtotime($payment['due_date'])) / (60 * 60 * 24));
            $message = "Your cemetery payment for {$payment['deceased_name']} (Lot: {$payment['lot_number']}) is {$daysOverdue} days overdue. Amount: " . formatCurrency($payment['amount']) . ". Please settle immediately.";
        } else {
            $daysUntil = floor((strtotime($payment['due_date']) - time()) / (60 * 60 * 24));
            $message = "Reminder: Your cemetery payment for {$payment['deceased_name']} (Lot: {$payment['lot_number']}) is due in {$daysUntil} days. Amount: " . formatCurrency($payment['amount']);
        }
        
        // Send email reminder if available
        if (!empty($payment['payer_email'])) {
            $emailSent = sendPaymentReminderEmail(
                $payment['payer_email'],
                [
                    'or_number' => $payment['or_number'],
                    'amount' => $payment['amount'],
                    'due_date' => $payment['due_date'],
                    'deceased_name' => $payment['deceased_name'],
                    'lot_number' => $payment['lot_number'],
                    'days_overdue' => ($type === 'overdue') ? abs($daysOverdue) : 0,
                    'days_until_due' => ($type === 'upcoming') ? $daysUntil : 0
                ],
                ($type === 'overdue')
            );
            
            if ($emailSent) {
                $results['sent']++;
            } else {
                $results['failed']++;
            }
        }
        
        // SMS reminder would go here if phone number available
        // if (!empty($payment['payer_contact'])) { ... }
    }
    
    return $results;
}

// ============================================
// NEW RECORD & PAYMENT FORM ENHANCEMENT FUNCTIONS
// ============================================

/**
 * Calculate initial payment status based on payment amount
 * Used when creating a new record with initial payment
 * 
 * Logic:
 * - 0 → Unpaid
 * - Partial (any amount < total due) → Partial
 * - Full (amount >= total due) → Paid (confirmed)
 * 
 * @param float $paymentAmount The payment amount entered
 * @param float|null $totalDue Optional custom total due amount
 * @return string Payment status: 'unpaid', 'partial', or 'confirmed'
 */
function calculateInitialPaymentStatus($paymentAmount, $totalDue = null) {
    if ($totalDue === null) {
        $totalDue = defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500.00;
    }
    
    $paymentAmount = floatval($paymentAmount);
    
    if ($paymentAmount == 0) {
        return 'unpaid';
    } elseif ($paymentAmount >= $totalDue) {
        return 'confirmed'; // Paid in full
    } else {
        return 'partial';
    }
}

/**
 * Calculate due date from payment year and optional payment date
 * Due date is 1 year from the payment date
 * 
 * @param int $coverageYear The coverage/payment year
 * @param string|null $paymentDate Optional payment date (defaults to today)
 * @return string Due date in YYYY-MM-DD format
 */
function calculateDueDateFromYear($coverageYear, $paymentDate = null) {
    if ($paymentDate === null) {
        $paymentDate = date('Y-m-d');
    }
    
    // Due date is 1 year from payment date
    return date('Y-m-d', strtotime($paymentDate . ' +1 year'));
}

/**
 * Get the calculated payment status for display purposes
 * Considers total paid vs total due, and checks for overdue
 * 
 * @param int $recordId The record ID to check
 * @return string Payment status: 'Paid', 'Partial', 'Unpaid', or 'Overdue'
 */
function getDisplayPaymentStatus($recordId) {
    global $db;
    
    $totalDue = defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500.00;
    
    // Get total paid for this record
    $db->query("SELECT COALESCE(SUM(amount), 0) as total_paid 
                FROM payments 
                WHERE record_id = :record_id AND payment_status = 'confirmed'");
    $db->bind(':record_id', $recordId);
    $result = $db->single();
    $totalPaid = floatval($result['total_paid'] ?? 0);
    
    // Get the latest due date and check if overdue
    $db->query("SELECT due_date, coverage_year FROM payments 
                WHERE record_id = :record_id 
                ORDER BY date_paid DESC LIMIT 1");
    $db->bind(':record_id', $recordId);
    $latestPayment = $db->single();
    
    // Check if overdue
    if ($latestPayment && !empty($latestPayment['due_date'])) {
        $dueDate = strtotime($latestPayment['due_date']);
        $now = time();
        
        // Also check coverage year
        $currentYear = date('Y');
        $coverageYear = intval($latestPayment['coverage_year'] ?? 0);
        
        // If past due date OR coverage year is in the past, mark as overdue
        if (($dueDate < $now && $totalPaid < $totalDue) || ($coverageYear < $currentYear && $totalPaid < $totalDue)) {
            return 'Overdue';
        }
    }
    
    // Calculate status based on amount
    if ($totalPaid >= $totalDue) {
        return 'Paid';
    } elseif ($totalPaid > 0) {
        return 'Partial';
    } else {
        return 'Unpaid';
    }
}

/**
 * Calculate and return payment status details for display
 * Returns an array with status, total_paid, total_due, and outstanding
 * 
 * @param int $recordId The record ID to check
 * @return array Payment status details
 */
function getPaymentStatusDetails($recordId) {
    global $db;
    
    $totalDue = defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500.00;
    
    // Get total paid for this record
    $db->query("SELECT COALESCE(SUM(amount), 0) as total_paid 
                FROM payments 
                WHERE record_id = :record_id AND payment_status = 'confirmed'");
    $db->bind(':record_id', $recordId);
    $result = $db->single();
    $totalPaid = floatval($result['total_paid'] ?? 0);
    
    // Get the latest due date and coverage year
    $db->query("SELECT due_date, coverage_year, MAX(date_paid) as last_payment_date
                FROM payments 
                WHERE record_id = :record_id");
    $db->bind(':record_id', $recordId);
    $latestPayment = $db->single();
    
    $isOverdue = false;
    $nextDueDate = null;
    
    if ($latestPayment && !empty($latestPayment['due_date'])) {
        $dueDate = strtotime($latestPayment['due_date']);
        $now = time();
        
        // Check if overdue by due date
        if ($dueDate < $now) {
            $isOverdue = true;
        }
        
        // Also check coverage year
        $currentYear = date('Y');
        $coverageYear = intval($latestPayment['coverage_year'] ?? 0);
        
        if ($coverageYear < $currentYear && $totalPaid < $totalDue) {
            $isOverdue = true;
        }
        
        // Calculate next due date (1 year from last due date)
        $nextDueDate = date('Y-m-d', strtotime($latestPayment['due_date'] . ' +1 year'));
    }
    
    $outstanding = max(0, $totalDue - $totalPaid);
    
    // Determine status
    if ($isOverdue) {
        $status = 'Overdue';
    } elseif ($totalPaid >= $totalDue) {
        $status = 'Paid';
    } elseif ($totalPaid > 0) {
        $status = 'Partial';
    } else {
        $status = 'Unpaid';
    }
    
    return [
        'status' => $status,
        'total_paid' => $totalPaid,
        'total_due' => $totalDue,
        'outstanding' => $outstanding,
        'last_payment_date' => $latestPayment['last_payment_date'] ?? null,
        'due_date' => $latestPayment['due_date'] ?? null,
        'next_due_date' => $nextDueDate,
        'coverage_year' => $latestPayment['coverage_year'] ?? null,
        'is_overdue' => $isOverdue
    ];
}

/**
 * Auto-update payment status based on total payments vs total due
 * This should be called after adding a new payment to a record
 * 
 * @param int $recordId The record ID to update
 * @return bool Success status
 */
function autoUpdatePaymentStatus($recordId) {
    global $db;
    
    $totalDue = defined('DEFAULT_MAINTENANCE_FEE') ? DEFAULT_MAINTENANCE_FEE : 500.00;
    
    // Get total paid for this record - include confirmed, paid, AND partial
    $db->query("SELECT COALESCE(SUM(amount), 0) as total_paid, MAX(due_date) as latest_due_date
                FROM payments 
                WHERE record_id = :record_id AND payment_status IN ('confirmed', 'paid', 'partial')");
    $db->bind(':record_id', $recordId);
    $result = $db->single();
    $totalPaid = floatval($result['total_paid'] ?? 0);
    $latestDueDate = $result['latest_due_date'] ?? null;
    
    // Determine new status
    $newStatus = 'unpaid';
    if ($totalPaid >= $totalDue) {
        $newStatus = 'confirmed'; // Fully paid
    } elseif ($totalPaid > 0) {
        $newStatus = 'partial';
    }
    
    // Check for overdue (if not fully paid and past due date)
    if ($latestDueDate && strtotime($latestDueDate) < time() && $newStatus !== 'confirmed') {
        $newStatus = 'overdue';
    }
    
    // Also check coverage year
    $currentYear = date('Y');
    $db->query("SELECT MAX(coverage_year) as latest_year FROM payments WHERE record_id = :record_id");
    $db->bind(':record_id', $recordId);
    $yearResult = $db->single();
    $latestYear = intval($yearResult['latest_year'] ?? 0);
    
    if ($latestYear < $currentYear && $newStatus !== 'confirmed') {
        $newStatus = 'overdue';
    }
    
    // Update all pending/partial payments for this record
    $db->query("UPDATE payments 
                SET payment_status = :status 
                WHERE record_id = :record_id 
                AND payment_status NOT IN ('confirmed', 'cancelled')");
    $db->bind(':status', $newStatus);
    $db->bind(':record_id', $recordId);
    
    return $db->execute();
}

/**
 * Get all payment years from payments table
 * Used for filtering dropdowns
 * 
 * @return array Array of years
 */
function getAllPaymentYears() {
    global $db;
    
    $db->query("SELECT DISTINCT coverage_year FROM payments ORDER BY coverage_year DESC");
    $results = $db->resultSet();
    
    return array_map(function($row) {
        return $row['coverage_year'];
    }, $results);
}



/**
 * Get records with sorting options
 * 
 * @param string $sortBy Field to sort by (payer_name, or_number, date_of_burial, created_at)
 * @param string $sortOrder Sort order (ASC or DESC)
 * @return array Records
 */
function getRecordsSorted($sortBy = 'payer_name', $sortOrder = 'ASC') {
    global $db;
    
    // Validate sortBy to prevent SQL injection
    $allowedSortFields = ['payer_name', 'or_number', 'date_of_burial', 'created_at', 'deceased_name'];
    if (!in_array($sortBy, $allowedSortFields)) {
        $sortBy = 'payer_name';
    }
    
    // Validate sortOrder
    $sortOrder = strtoupper($sortOrder) === 'DESC' ? 'DESC' : 'ASC';
    
    // Build query with LEFT JOIN to get OR number
    $query = "SELECT cr.*, 
                    p.or_number as latest_or_number,
                    p.amount as last_payment_amount,
                    p.date_paid as last_payment_date,
                    p.payment_status as last_payment_status,
                    p.coverage_year as last_coverage_year
              FROM cemetery_records cr
              LEFT JOIN (
                  SELECT record_id, or_number, amount, date_paid, payment_status, coverage_year
                  FROM payments
                  WHERE (record_id, date_paid) IN (
                      SELECT record_id, MAX(date_paid)
                      FROM payments
                      WHERE payment_status = 'confirmed'
                      GROUP BY record_id
                  )
              ) p ON cr.id = p.record_id
              ORDER BY";
              
    
    // Add sorting based on field
    switch ($sortBy) {
        case 'or_number':
            $query .= " p.or_number $sortOrder, cr.payer_name ASC";
            break;
        case 'date_of_burial':
            $query .= " cr.date_of_burial $sortOrder, cr.payer_name ASC";
            break;
        case 'created_at':
            $query .= " cr.created_at $sortOrder, cr.payer_name ASC";
            break;
        case 'deceased_name':
            $query .= " cr.deceased_name $sortOrder, cr.payer_name ASC";
            break;
        case 'payer_name':
        default:
            $query .= " cr.payer_name $sortOrder, cr.created_at DESC";
            break;
    }
    
    $db->query($query);
    return $db->resultSet();
    
}
