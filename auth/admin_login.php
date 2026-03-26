<?php
/**
 * Admin Login
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

$pageTitle = 'Admin Login';

$error = '';

// Redirect if already logged in
if (isLoggedIn()) {
    if (isAdmin()) {
        header('Location: ../admin/dashboard.php');
    } else {
        header('Location: ../staff/dashboard.php');
    }
    exit;
}

// If no admin exists, force admin registration first
if (!adminExists()) {
    header('Location: admin_register.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = sanitize($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    
    if (empty($email) || empty($password)) {
        $error = 'Please enter email and password';
    } else {
        if (!checkLoginAttempts($email)) {
            $error = 'Too many login attempts. Account locked for 1 minute.';
        } else {
            $user = getUserByEmail($email);
            
            if (!$user || $user['role'] !== 'admin') {
                $error = 'Invalid email or password';
                recordLoginAttempt($email, true);
            } else {
                if (!verifyPassword($password, $user['password_hash'])) {
                    $error = 'Invalid email or password';
                    recordLoginAttempt($email, true);
                } else {
                    if ($user['status'] !== 'active') {
                        $error = 'Your account is not active. Please contact administrator.';
                    } else {
                        $_SESSION['user_id'] = $user['id'];
                        $_SESSION['user_email'] = $user['email'];
                        $_SESSION['user_role'] = $user['role'];
                        $_SESSION['user_status'] = $user['status'];
                        
                        if (!empty($_POST['remember_me'])) {
                            setRememberToken($user['id']);
                        } else {
                            clearRememberToken($user['id']);
                        }

                        logAudit($user['id'], 'admin_login', 'Admin logged in');
                        recordLoginAttempt($email, false);
                        
                        header('Location: ../admin/dashboard.php');
                        exit;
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
            </div>

            <div class="auth-body">
                <?php if (!empty($error)): ?>
                <div class="auth-alert auth-alert-danger">
                    <i class="fas fa-exclamation-triangle"></i>
                    <?php echo $error; ?>
                </div>
                <?php endif; ?>

                <form class="auth-form" method="POST" action="">
                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-envelope"></i> Email Address</label>
                        <div class="input-group">
                            <i class="input-group-icon fas fa-envelope"></i>
                            <input class="form-input" type="email" name="email" placeholder="Enter your email address" required
                                   value="<?php echo htmlspecialchars($_POST['email'] ?? ''); ?>">
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-lock"></i> Password</label>
                        <div class="input-group">
                            <i class="input-group-icon fas fa-lock"></i>
                            <input class="form-input" type="password" name="password" placeholder="Enter your password" required id="password">
                            <button type="button" class="input-group-toggle" onclick="togglePassword()">
                                <i class="fas fa-eye" id="eye-icon"></i>
                            </button>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="checkbox-label" style="display: flex; align-items: center; gap: 8px;">
                            <input type="checkbox" name="remember_me" value="1">
                            Remember Me
                        </label>
                    </div>
                    <button type="submit" class="btn-gold">
                        <i class="fas fa-sign-in-alt"></i>
                        Login
                    </button>
                </form>

                <div class="auth-extras">
                    <p>Don't have an account? <a href="admin_register.php" class="btn-link">Register as Admin</a></p>
                </div>

                <div class="auth-divider"></div>

                <div style="text-align: center;">
                    <a href="../index.php" class="back-to-home-btn">
                        <i class="fas fa-arrow-left"></i>
                        Back to Home
                    </a>
                </div>
            </div>

            <div class="auth-footer">
                <p>&copy; 2026 LGU Cemetery System. All rights reserved.</p>
            </div>
        </div>
    </div>

    <script>
        function togglePassword() {
            const passwordInput = document.getElementById('password');
            const eyeIcon = document.getElementById('eye-icon');
            if (passwordInput.type === 'password') {
                passwordInput.type = 'text';
                eyeIcon.classList.replace('fa-eye', 'fa-eye-slash');
            } else {
                passwordInput.type = 'password';
                eyeIcon.classList.replace('fa-eye-slash', 'fa-eye');
            }
        }
    </script>

</body>
</html>
