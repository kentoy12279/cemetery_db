<?php
/**
 * Admin Registration - Step 3: Create Password
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

$pageTitle = 'Create Admin Account';

$error = '';
$success = '';

// Redirect if not in registration process
if (!isset($_SESSION['admin_registration_email']) || !isset($_SESSION['admin_registration_step']) || $_SESSION['admin_registration_step'] !== 3) {
    header('Location: admin_register.php');
    exit;
}

$email = $_SESSION['admin_registration_email'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';
    
    if (empty($password)) {
        $error = 'Please enter a password';
    } elseif (strlen($password) < 8) {
        $error = 'Password must be at least 8 characters';
    } elseif ($password !== $confirmPassword) {
        $error = 'Passwords do not match';
    } else {
        // Check for duplicate email FIRST
        $db->query("SELECT COUNT(*) as email_count FROM users WHERE email = :email");
        $db->bind(':email', $email);
        $db->execute();
        $emailCheck = $db->single();
        
        if ($emailCheck['email_count'] > 0) {
            $error = 'An account with this email already exists. Please use a different email or contact administrator.';
        } else {
            try {
                $db->beginTransaction();
                
                $hashedPassword = hashPassword($password);
                
                $db->query("INSERT INTO users (email, password_hash, role, status) VALUES (:email, :password, 'admin', 'active')");
                $db->bind(':email', $email);
                $db->bind(':password', $hashedPassword);
                
                if (!$db->execute(true)) {  // Enable debug logging
                    throw new Exception("Insert execute failed: " . $db->getLastError());
                }
                
                if ($db->rowCount() === 0) {
                    throw new Exception("No rows inserted. Possible constraint violation.");
                }
                
                $userId = $db->lastInsertId();
                if ($userId <= 0) {
                    throw new Exception("Failed to retrieve new user ID.");
                }
                
                // Commit the transaction first
                $db->commit();
                
                // Verify user was created
                $db->query("SELECT id FROM users WHERE id = :id");
                $db->bind(':id', $userId);
                $db->execute();
                if ($db->rowCount() === 0) {
                    throw new Exception("User verification failed after insert.");
                }
                
                // Log audit AFTER commit - user now exists in database
                logAudit($userId, 'admin_register', 'Admin account created successfully: ' . $email);
                
                unset($_SESSION['admin_registration_email']);
                unset($_SESSION['admin_registration_step']);
                
                $success = 'Admin account created successfully! Redirecting to login...';
                
                header('Refresh: 3; URL=admin_login.php');
                
            } catch (Exception $e) {
                $db->rollback();
                
                // Specific PDO duplicate handling
                if ($e instanceof PDOException && $e->getCode() === '23000') {
                    error_log("Admin registration duplicate email: " . $email . " - " . $e->getMessage());
                    $error = 'This email is already registered. Please use a different email.';
                } else {
                    error_log("Admin registration detailed error for email {$email}: " . $e->getMessage() . " | Trace: " . $e->getTraceAsString());
                    $error = 'Failed to create account: ' . $e->getMessage();
                    if (strpos($e->getMessage(), 'Duplicate') !== false || strpos($e->getMessage(), 'unique') !== false) {
                        $error = 'Email already exists. Please choose another.';
                    }
                }
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $pageTitle; ?> - <?php echo SITE_NAME; ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="../assets/css/style.css" rel="stylesheet">
</head>
<body>
    <div class="auth-page-wrapper">
        <div class="auth-grid-overlay"></div>
        <div class="auth-card">
            <div class="auth-header">
                <div class="auth-logo">
                    <img src="../assets/oton.png" alt="Logo">
                </div>
                <h1 class="auth-title">Cemetery Records & Payment<br>Monitoring System</h1>
                <p class="auth-subtitle">LGU: Bayan ng Oton, Lalawigan ng Iloilo</p>
                <span class="auth-role-badge"><i class="fas fa-lock"></i> Create Password</span>
            </div>
            
            <div class="auth-body">
                <?php if (!empty($error)): ?>
                <div class="auth-alert auth-alert-danger">
                    <i class="fas fa-exclamation-triangle"></i>
                    <?php echo $error; ?>
                </div>
                <?php endif; ?>
                
                <?php if (!empty($success)): ?>
                <div class="success-message">
                    <div class="success-icon">
                        <i class="fas fa-check"></i>
                    </div>
                    <h3>Account Created Successfully!</h3>
                    <p>Redirecting to login page...</p>
                </div>
                <?php endif; ?>
                
                <?php if (empty($success)): ?>
                <div class="otp-instructions">
                    <i class="fas fa-shield-alt" style="margin-right: 8px;"></i>
                    Creating admin account for:<br>
                    <strong><?php echo htmlspecialchars($email); ?></strong>
                </div>
                
                <form class="auth-form" method="POST" action="">
                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-lock"></i> Password</label>
                        <div class="input-group">
                            <i class="input-group-icon fas fa-lock"></i>
                            <input class="form-input" type="password" name="password" id="password" placeholder="Create a password (min 8 characters)" minlength="8" required>
                            <button type="button" class="input-group-toggle" onclick="togglePassword('password')">
                                <i class="fas fa-eye" id="eye-password"></i>
                            </button>
                        </div>
                        <div class="password-strength">
                            <div class="password-strength-bar" id="strengthBar"></div>
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-lock"></i> Confirm Password</label>
                        <div class="input-group">
                            <i class="input-group-icon fas fa-lock"></i>
                            <input class="form-input" type="password" name="confirm_password" id="confirm_password" placeholder="Confirm your password" required>
                            <button type="button" class="input-group-toggle" onclick="togglePassword('confirm_password')">
                                <i class="fas fa-eye" id="eye-confirm_password"></i>
                            </button>
                        </div>
                    </div>
                    
                    <button type="submit" class="btn-gold">
                        <i class="fas fa-user-plus"></i>
                        Create Account
                    </button>
                </form>
                
                <div class="back-btn-container">
                    <a href="admin_register.php" class="back-btn">
                        <i class="fas fa-arrow-left"></i>
                        Back
                    </a>
                </div>
                <?php endif; ?>
            </div>
            
            <div class="auth-footer">
                <p>&copy; 2026 LGU Cemetery System. All rights reserved.</p>
            </div>
        </div>
    </div>
    
    <script>
        function togglePassword(inputId) {
            const input = document.getElementById(inputId);
            const eyeIcon = document.getElementById('eye-' + inputId);
            if (input.type === 'password') {
                input.type = 'text';
                eyeIcon.classList.replace('fa-eye', 'fa-eye-slash');
            } else {
                input.type = 'password';
                eyeIcon.classList.replace('fa-eye-slash', 'fa-eye');
            }
        }
        
        const passwordInput = document.getElementById('password');
        const strengthBar = document.getElementById('strengthBar');
        
        if (passwordInput && strengthBar) {
            passwordInput.addEventListener('input', function() {
                const password = this.value;
                let strength = 0;
                
                if (password.length >= 8) strength += 1;
                if (password.length >= 12) strength += 1;
                if (/[A-Z]/.test(password)) strength += 1;
                if (/[0-9]/.test(password)) strength += 1;
                if (/[^A-Za-z0-9]/.test(password)) strength += 1;
                
                strengthBar.className = 'password-strength-bar';
                if (password.length > 0) {
                    if (strength <= 2) {
                        strengthBar.classList.add('weak');
                    } else if (strength <= 3) {
                        strengthBar.classList.add('medium');
                    } else {
                        strengthBar.classList.add('strong');
                    }
                }
            });
        }
    </script>
</body>
</html>
