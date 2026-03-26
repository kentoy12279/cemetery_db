<?php
/**
 * Staff Registration - Step 3: Create Password
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

$pageTitle = 'Create Staff Account';

$error = '';
$success = '';

// Redirect if not in registration process
if (!isset($_SESSION['staff_registration_email']) || !isset($_SESSION['staff_registration_step']) || $_SESSION['staff_registration_step'] !== 3) {
    header('Location: staff_register.php');
    exit;
}

$email = $_SESSION['staff_registration_email'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';
    
    if (empty($password)) {
        $error = 'Please enter a password';
    } elseif (strlen($password) < 8) {
        $error = 'Password must be at least 8 characters';
    } elseif (!preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/[0-9]/', $password) || !preg_match('/[\\W_]/', $password)) {
        $error = 'Password must include uppercase, lowercase, number, and special character';
    } elseif ($password !== $confirmPassword) {
        $error = 'Passwords do not match';
    } else {
        try {
            $db->beginTransaction();
            
            $hashedPassword = hashPassword($password);
            
            $db->query("INSERT INTO users (email, password_hash, role, status) VALUES (:email, :password, 'staff', 'pending')");
            $db->bind(':email', $email);
            $db->bind(':password', $hashedPassword);
            $db->execute();
            
            $userId = $db->lastInsertId();
            logAudit($userId, 'staff_register', 'Staff registered successfully - pending approval');
            
            $db->commit();
            
            unset($_SESSION['staff_registration_email']);
            unset($_SESSION['staff_registration_step']);
            
            $success = 'Account created successfully! Waiting for admin approval.';
            
            header('Refresh: 5; URL=staff_login.php');
            
        } catch (Exception $e) {
            $db->rollback();
            error_log("Staff registration error: " . $e->getMessage());
            $error = 'Failed to create account. Please try again.';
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
                    <p>Your account is pending approval. You will be redirected to the login page...</p>
                </div>
                <?php endif; ?>
                
                <?php if (empty($success)): ?>
                <div class="otp-instructions">
                    <i class="fas fa-user-tie" style="margin-right: 8px;"></i>
                    Creating staff account for:<br>
                    <strong><?php echo htmlspecialchars($email); ?></strong>
                </div>
                
                <form class="auth-form" method="POST" action="">
                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-lock"></i> Password</label>
                        <div class="input-group">
                            <i class="input-group-icon fas fa-lock"></i>
                            <input class="form-input" type="password" name="password" id="password" placeholder="Create a password (min 8 characters)" minlength="8" required>
                        </div>
                        <div class="password-strength">
                            <div class="password-strength-bar" id="strengthBar"></div>
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-lock"></i> Confirm Password</label>
                        <div class="input-group">
                            <i class="fas fa-lock"></i>
                            <input class="form-input" type="password" name="confirm_password" id="confirm_password" placeholder="Confirm your password" required>
                        </div>
                    </div>
                    
                    <button type="submit" class="btn-gold">
                        <i class="fas fa-user-plus"></i>
                        Create Account
                    </button>
                </form>
                
                <div class="back-btn-container">
                    <a href="staff_register.php" class="back-btn">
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
