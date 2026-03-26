<?php
/**
 * Staff Registration - Step 1: Email Registration
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

$pageTitle = 'Staff Registration';

$error = '';
$success = '';

// Redirect if already logged in
if (isLoggedIn()) {
    if (isAdmin()) {
        header('Location: ../admin/dashboard.php');
    } else {
        header('Location: ../staff/dashboard.php');
    }
    exit;
}

// Enforce first admin creation before staff registration
if (!adminExists()) {
    header('Location: admin_register.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = sanitize($_POST['email'] ?? '');
    
    if (empty($email) || !validateEmail($email)) {
        $error = 'Please enter a valid email address';
    } else {
        $existingUser = getUserByEmail($email);
        if ($existingUser) {
            $error = 'This email is already registered';
        } else {
            $otp = generateOTP();
            storeOTP($email, $otp, 'staff_register');
            $emailSent = sendOTPEmail($email, $otp, 'Staff Registration');
            
            if ($emailSent) {
                $_SESSION['staff_registration_email'] = $email;
                $_SESSION['staff_registration_step'] = 2;
                header('Location: staff_verify_otp.php');
                exit;
            } else {
                $error = 'Failed to send OTP. Please try again.';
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

                <div class="auth-alert auth-alert-info mb-lg">
                    <i class="fas fa-info-circle"></i>
                    Enter your email address to receive a verification code. Your account will need approval.
                </div>

                <form class="auth-form" method="POST" action="">
                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-envelope"></i> Email Address</label>
                        <div class="input-group">
                            <i class="input-group-icon fas fa-envelope"></i>
                            <input class="form-input" type="email" name="email" placeholder="Enter your email address" required
                                   value="<?php echo htmlspecialchars($_POST['email'] ?? ''); ?>">
                        </div>
                    </div>

                    <button type="submit" class="btn-gold">
                        <i class="fas fa-paper-plane"></i>
                        Send Verification Code
                    </button>
                </form>

                <div class="auth-extras">
                    <p>Already have an account? <a href="staff_login.php" class="btn-link">Login here</a></p>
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
</body>
</html>
