<?php
/**
 * Admin Registration - Step 1: Email Registration
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

$pageTitle = 'Admin Registration';

$error = '';

// ========== CRITICAL FIX ==========
// If registration was just completed, redirect to login
if (isset($_SESSION['registration_complete'])) {
    unset($_SESSION['registration_complete']);
    header('Location: admin_login.php');
    exit;
}

// ========== CRITICAL FIX ==========
// If user has registration session data, continue the flow
// DO NOT block them based on admin existence during registration
if (isset($_SESSION['admin_registration_email']) && isset($_SESSION['admin_registration_step'])) {
    // Allow them to continue their registration flow
    // Don't redirect them away
}
// ========== CRITICAL FIX ==========
// Only check if admin exists when NOT in registration process
else if (isFirstRunComplete()) {
    // Admin already exists and user is not in registration
    // This means registration is permanently disabled
    header('Location: ../index.php');
    exit;
}

// Redirect if already logged in
if (isLoggedIn()) {
    if (isAdmin()) {
        header('Location: ../admin/dashboard.php');
    } else {
        header('Location: ../staff/dashboard.php');
    }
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
            storeOTP($email, $otp, 'admin_register');
            $emailSent = sendOTPEmail($email, $otp, 'Admin Registration');
            
            if ($emailSent) {
                $_SESSION['admin_registration_email'] = $email;
                $_SESSION['admin_registration_step'] = 2;
                header('Location: admin_verify_otp.php');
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
    <link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@400;600;700&family=Inter:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link href="../assets/css/style.css" rel="stylesheet">
    <style>
        body { font-family: 'Inter', sans-serif; }

        .auth-page-wrapper {
            background: radial-gradient(ellipse at 20% 50%, rgba(30, 58, 95, 0.6) 0%, transparent 60%),
                        radial-gradient(ellipse at 80% 20%, rgba(250, 204, 21, 0.06) 0%, transparent 50%),
                        linear-gradient(160deg, #060818 0%, #0d1529 40%, #0f0c29 70%, #1a0f3a 100%);
            padding: 1.5rem;
        }

        .auth-grid-overlay {
            background-image:
                linear-gradient(rgba(255,255,255,0.02) 1px, transparent 1px),
                linear-gradient(90deg, rgba(255,255,255,0.02) 1px, transparent 1px);
            background-size: 60px 60px;
        }

        .auth-card {
            background: rgba(10, 9, 28, 0.85);
            border: 1px solid rgba(250, 204, 21, 0.12);
            border-radius: 20px;
            box-shadow: 0 0 0 1px rgba(255,255,255,0.04), 0 30px 60px rgba(0,0,0,0.6), 0 0 80px rgba(250,204,21,0.04);
            max-width: 460px;
            animation: cardReveal 0.6s cubic-bezier(0.16, 1, 0.3, 1);
        }

        @keyframes cardReveal {
            from { opacity: 0; transform: translateY(24px) scale(0.97); }
            to   { opacity: 1; transform: translateY(0) scale(1); }
        }

        .auth-header {
            padding: 2.5rem 2rem 1.75rem;
            background: linear-gradient(180deg, rgba(250, 204, 21, 0.06) 0%, transparent 100%);
            border-bottom: 1px solid rgba(250, 204, 21, 0.08);
        }

        .auth-logo img {
            width: 72px; height: 72px;
            border: 2px solid rgba(250, 204, 21, 0.35);
            box-shadow: 0 0 30px rgba(250, 204, 21, 0.15), 0 8px 20px rgba(0,0,0,0.4);
        }

        .auth-title {
            font-family: 'Cinzel', serif;
            font-size: 1.15rem; font-weight: 600;
            letter-spacing: 0.3px; color: #f0e6c8;
            margin-top: 0.25rem;
        }

        .auth-subtitle {
            font-size: 0.8rem; color: rgba(203,213,225,0.6);
            letter-spacing: 0.5px; text-transform: uppercase;
            font-weight: 500; margin-top: 0.25rem;
        }

        .auth-body { padding: 2rem; }

        .auth-alert {
            border-radius: 10px;
            font-size: 0.875rem;
            padding: 0.875rem 1rem;
        }

        /* Step indicator */
        .step-indicator {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0;
            margin-bottom: 1.75rem;
        }
        .step-dot {
            width: 32px; height: 32px;
            border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            font-size: 0.75rem; font-weight: 700;
            border: 2px solid rgba(255,255,255,0.15);
            color: rgba(255,255,255,0.3);
            background: rgba(255,255,255,0.03);
            transition: all 0.3s;
            position: relative; z-index: 1;
        }
        .step-dot.active {
            border-color: #facc15;
            background: rgba(250,204,21,0.15);
            color: #facc15;
            box-shadow: 0 0 15px rgba(250,204,21,0.3);
        }
        .step-line {
            width: 48px; height: 2px;
            background: rgba(255,255,255,0.08);
        }
        .step-label {
            font-size: 0.68rem; font-weight: 600;
            text-transform: uppercase; letter-spacing: 0.5px;
            color: rgba(203,213,225,0.4);
            text-align: center;
            margin-top: 0.3rem;
        }
        .step-dot.active + .step-label { color: #facc15; }

        .step-wrapper { display: flex; flex-direction: column; align-items: center; }

        .auth-form { gap: 1.1rem; }

        .input-group { position: relative; }
        .input-group-icon {
            position: absolute; left: 0.9rem; top: 50%;
            transform: translateY(-50%);
            color: rgba(255,255,255,0.35); font-size: 0.9rem;
            pointer-events: none; z-index: 2; transition: color 0.25s;
        }
        .input-group:focus-within .input-group-icon { color: #facc15; }

        .form-input {
            padding: 0.825rem 1rem 0.825rem 2.75rem;
            border-radius: 10px;
            background: rgba(255,255,255,0.04);
            border: 1px solid rgba(255,255,255,0.08);
            color: #fff; font-size: 0.95rem;
            transition: all 0.25s ease;
        }
        .form-input:focus {
            background: rgba(250,204,21,0.05);
            border-color: rgba(250,204,21,0.5);
            box-shadow: 0 0 0 3px rgba(250,204,21,0.1);
        }
        .form-input::placeholder { color: rgba(255,255,255,0.28); }

        .auth-form .form-label {
            font-size: 0.8rem; font-weight: 600;
            letter-spacing: 0.5px; text-transform: uppercase;
            color: rgba(203,213,225,0.7); margin-bottom: 0.4rem;
        }
        .auth-form .form-label i { color: rgba(250,204,21,0.7); }

        .btn-gold {
            padding: 0.9rem 1.5rem; border-radius: 10px;
            font-size: 0.95rem; letter-spacing: 0.3px; font-weight: 600;
            background: linear-gradient(135deg, #facc15 0%, #d97706 100%);
            box-shadow: 0 4px 20px rgba(250,204,21,0.25);
            transition: all 0.25s ease;
        }
        .btn-gold:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 30px rgba(250,204,21,0.4);
            background: linear-gradient(135deg, #fde047 0%, #eab308 100%);
        }

        .auth-extras { margin-top: 1.25rem; font-size: 0.875rem; color: rgba(203,213,225,0.55); }
        .btn-link { color: #facc15; font-weight: 500; }
        .btn-link:hover { color: #fde047; }

        .auth-footer { padding: 1rem 2rem; }
        .auth-footer p { font-size: 0.75rem; color: rgba(255,255,255,0.2); }
    </style>
</head>
<body>
    <div class="auth-page-wrapper">
        <div class="auth-grid-overlay"></div>
        <div class="auth-card">
            <div class="auth-header">
                <div class="auth-logo">
                    <img src="../assets/oton.png" alt="Logo">
                </div>
                <h1 class="auth-title">Cemetery Records &amp; Payment<br>Monitoring System</h1>
                <p class="auth-subtitle">LGU &mdash; Bayan ng Oton, Iloilo</p>
            </div>

            <div class="auth-body">
                <!-- Step Indicator -->
                <div class="step-indicator">
                    <div class="step-wrapper">
                        <div class="step-dot active">1</div>
                    </div>
                    <div class="step-line"></div>
                    <div class="step-wrapper">
                        <div class="step-dot">2</div>
                    </div>
                    <div class="step-line"></div>
                    <div class="step-wrapper">
                        <div class="step-dot">3</div>
                    </div>
                </div>

                <?php if (!empty($error)): ?>
                <div class="auth-alert auth-alert-danger">
                    <i class="fas fa-circle-exclamation"></i>
                    <?php echo $error; ?>
                </div>
                <?php endif; ?>

                <div class="auth-alert auth-alert-info mb-lg">
                    <i class="fas fa-info-circle"></i>
                    Enter your email address to receive a verification code.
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
                    <p>Already have an account? <a href="admin_login.php" class="btn-link">Login here</a></p>
                </div>
            </div>

            <div class="auth-footer">
                <p>&copy; 2026 LGU Cemetery System &mdash; All rights reserved.</p>
            </div>
        </div>
    </div>
</body>
</html>