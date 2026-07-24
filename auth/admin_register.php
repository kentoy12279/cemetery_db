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
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        html, body {
            height: 100%;
            overflow: hidden;
        }
        body {
            font-family: 'Inter', sans-serif;
            min-height: 100vh;
            background: #050714;
            color: #fff;
            overflow-x: hidden;
        }
        .auth-page-wrapper {
            height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            position: relative;
            padding: 0.75rem;
            overflow: hidden;
            background:
                radial-gradient(ellipse 80% 60% at 10% 40%, rgba(250,204,21,0.07) 0%, transparent 60%),
                radial-gradient(ellipse 60% 80% at 90% 10%, rgba(30,58,138,0.5) 0%, transparent 55%),
                radial-gradient(ellipse 50% 50% at 50% 100%, rgba(88,28,135,0.25) 0%, transparent 60%),
                linear-gradient(150deg, #050714 0%, #0a0f2e 35%, #0d0b26 65%, #160830 100%);
        }
        .bg-particles {
            position: fixed; inset: 0; pointer-events: none; z-index: 0; overflow: hidden;
        }
        .bg-particles::before {
            content: '';
            position: absolute; inset: 0;
            background-image:
                radial-gradient(1px 1px at 20% 30%, rgba(250,204,21,0.25) 0%, transparent 100%),
                radial-gradient(1px 1px at 80% 10%, rgba(255,255,255,0.2) 0%, transparent 100%),
                radial-gradient(1.5px 1.5px at 40% 70%, rgba(250,204,21,0.2) 0%, transparent 100%),
                radial-gradient(1px 1px at 70% 50%, rgba(255,255,255,0.15) 0%, transparent 100%),
                radial-gradient(1px 1px at 55% 25%, rgba(255,255,255,0.2) 0%, transparent 100%);
            animation: twinkle 6s ease-in-out infinite alternate;
        }
        @keyframes twinkle { 0% { opacity: 0.4; } 100% { opacity: 1; } }

        .auth-grid-overlay {
            position: fixed; inset: 0; pointer-events: none; z-index: 0;
            background-image:
                linear-gradient(rgba(250,204,21,0.025) 1px, transparent 1px),
                linear-gradient(90deg, rgba(250,204,21,0.025) 1px, transparent 1px);
            background-size: 72px 72px;
            mask-image: radial-gradient(ellipse 80% 80% at 50% 50%, black 40%, transparent 100%);
        }
        .orb { position: fixed; border-radius: 50%; pointer-events: none; z-index: 0; filter: blur(80px); opacity: 0.35; }
        .orb-1 { width: 500px; height: 500px; background: radial-gradient(circle, rgba(250,204,21,0.3) 0%, transparent 70%); top: -150px; left: -100px; animation: orbFloat 12s ease-in-out infinite alternate; }
        .orb-2 { width: 400px; height: 400px; background: radial-gradient(circle, rgba(99,102,241,0.4) 0%, transparent 70%); bottom: -100px; right: -80px; animation: orbFloat 15s ease-in-out infinite alternate-reverse; }
        @keyframes orbFloat { 0% { transform: translate(0,0) scale(1); } 100% { transform: translate(30px,20px) scale(1.1); } }

        .auth-card {
            position: relative; z-index: 1; width: 100%; max-width: 460px;
            max-height: 96vh;
            overflow-y: auto;
            background: rgba(8,7,24,0.82);
            backdrop-filter: blur(24px); -webkit-backdrop-filter: blur(24px);
            border: 1px solid rgba(250,204,21,0.15); border-radius: 20px;
            box-shadow: 0 0 0 1px rgba(255,255,255,0.04) inset, 0 40px 80px rgba(0,0,0,0.7), 0 0 100px rgba(250,204,21,0.05);
            animation: cardReveal 0.7s cubic-bezier(0.16,1,0.3,1) both;
        }
        .auth-card::-webkit-scrollbar { width: 0; height: 0; }
        .auth-card::before {
            content: ''; position: absolute; top: 0; left: 10%; right: 10%; height: 1px;
            background: linear-gradient(90deg, transparent, rgba(250,204,21,0.6), transparent);
        }
        @keyframes cardReveal { from { opacity: 0; transform: translateY(32px) scale(0.96); } to { opacity: 1; transform: translateY(0) scale(1); } }

        .auth-header {
            padding: 1.5rem 2rem 1.1rem; text-align: center;
            background: linear-gradient(180deg, rgba(250,204,21,0.05) 0%, transparent 100%);
            border-bottom: 1px solid rgba(255,255,255,0.05); position: relative;
        }
        .auth-logo { display: flex; justify-content: center; margin-bottom: 0.75rem; }
        .auth-logo-ring { position: relative; display: inline-flex; align-items: center; justify-content: center; }
        .auth-logo-ring::before {
            content: ''; position: absolute; inset: -6px; border-radius: 50%;
            background: conic-gradient(from 0deg, rgba(250,204,21,0.6), rgba(250,204,21,0.1), rgba(250,204,21,0.6));
            animation: spinRing 8s linear infinite;
            mask: radial-gradient(farthest-side, transparent calc(100% - 2px), black calc(100% - 2px));
        }
        @keyframes spinRing { to { transform: rotate(360deg); } }
        .auth-logo img {
            width: 56px; height: 56px; border-radius: 50%;
            border: 2px solid rgba(250,204,21,0.4);
            box-shadow: 0 0 0 5px rgba(250,204,21,0.06), 0 0 30px rgba(250,204,21,0.2), 0 8px 20px rgba(0,0,0,0.5);
            position: relative; z-index: 1;
        }
        .auth-title { font-family: 'Cinzel', serif; font-size: 0.95rem; font-weight: 700; color: #f5e8c0; letter-spacing: 0.5px; line-height: 1.35; margin-bottom: 0.25rem; }
        .auth-subtitle { font-size: 0.68rem; color: rgba(203,213,225,0.5); letter-spacing: 1.5px; text-transform: uppercase; font-weight: 500; }

        .auth-body { padding: 1.25rem 2rem 1.5rem; }

        /* Step Indicator */
        .step-indicator { display: flex; align-items: center; justify-content: center; margin-bottom: 1rem; }
        .step-wrapper { display: flex; flex-direction: column; align-items: center; gap: 0.3rem; }
        .step-dot {
            width: 30px; height: 30px; border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            font-size: 0.72rem; font-weight: 700;
            border: 2px solid rgba(255,255,255,0.1);
            color: rgba(255,255,255,0.25);
            background: rgba(255,255,255,0.03);
            position: relative; z-index: 1;
            transition: all 0.3s ease;
        }
        .step-dot.active {
            border-color: #facc15;
            background: rgba(250,204,21,0.15);
            color: #facc15;
            box-shadow: 0 0 0 4px rgba(250,204,21,0.1), 0 0 20px rgba(250,204,21,0.25);
        }
        .step-dot.done {
            border-color: rgba(34,197,94,0.6);
            background: rgba(34,197,94,0.12);
            color: #22c55e;
        }
        .step-label {
            font-size: 0.58rem; font-weight: 600; letter-spacing: 0.5px;
            text-transform: uppercase; color: rgba(203,213,225,0.3);
            white-space: nowrap;
        }
        .step-dot.active ~ .step-label,
        .step-wrapper:has(.active) .step-label { color: #facc15; }
        .step-line {
            flex: 1; max-width: 48px; height: 2px; margin: 0 4px; margin-bottom: 18px;
            background: rgba(255,255,255,0.07);
            transition: background 0.3s;
        }
        .step-line.done { background: rgba(34,197,94,0.3); }

        .auth-alert {
            display: flex; align-items: flex-start; gap: 0.65rem;
            padding: 0.75rem 0.9rem; border-radius: 12px; font-size: 0.82rem; line-height: 1.4; margin-bottom: 1rem;
            animation: alertSlide 0.35s ease-out;
        }
        @keyframes alertSlide { from { opacity: 0; transform: translateY(-8px); } to { opacity: 1; transform: translateY(0); } }
        .auth-alert-danger { background: rgba(239,68,68,0.1); border: 1px solid rgba(239,68,68,0.3); color: #fca5a5; }
        .auth-alert-danger i { color: #f87171; margin-top: 1px; flex-shrink: 0; }
        .auth-alert-info { background: rgba(59,130,246,0.08); border: 1px solid rgba(59,130,246,0.25); color: #93c5fd; }
        .auth-alert-info i { color: #60a5fa; margin-top: 1px; flex-shrink: 0; }

        .mb-lg { margin-bottom: 1rem; }

        .auth-form { display: flex; flex-direction: column; gap: 1rem; }
        .form-group { display: flex; flex-direction: column; }
        .form-label { display: flex; align-items: center; gap: 0.4rem; font-size: 0.7rem; font-weight: 700; letter-spacing: 1px; text-transform: uppercase; color: rgba(203,213,225,0.65); margin-bottom: 0.4rem; }
        .form-label i { color: rgba(250,204,21,0.65); font-size: 0.7rem; }

        .input-group { position: relative; display: flex; align-items: center; }
        .input-group-icon { position: absolute; left: 1rem; top: 50%; transform: translateY(-50%); color: rgba(255,255,255,0.28); font-size: 0.85rem; pointer-events: none; z-index: 2; transition: color 0.25s, transform 0.25s; }
        .input-group:focus-within .input-group-icon { color: #facc15; transform: translateY(-50%) scale(1.1); }

        .form-input {
            width: 100%; padding: 0.8rem 1rem 0.8rem 2.75rem;
            border-radius: 12px; background: rgba(255,255,255,0.04);
            border: 1px solid rgba(255,255,255,0.08); color: #fff; font-size: 0.92rem;
            font-family: 'Inter', sans-serif; transition: all 0.25s ease; outline: none;
        }
        .form-input:focus { background: rgba(250,204,21,0.05); border-color: rgba(250,204,21,0.5); box-shadow: 0 0 0 4px rgba(250,204,21,0.08); }
        .form-input:hover:not(:focus) { background: rgba(255,255,255,0.06); border-color: rgba(255,255,255,0.14); }
        .form-input::placeholder { color: rgba(255,255,255,0.22); }
        .form-input:-webkit-autofill, .form-input:-webkit-autofill:focus { -webkit-box-shadow: 0 0 0 1000px rgba(8,7,24,0.9) inset; -webkit-text-fill-color: #fff; }

        .btn-gold {
            width: 100%; display: flex; align-items: center; justify-content: center; gap: 0.6rem;
            padding: 0.85rem 1.5rem; border-radius: 12px; font-size: 0.92rem; font-weight: 700;
            font-family: 'Inter', sans-serif;
            background: linear-gradient(135deg, #facc15 0%, #f59e0b 50%, #d97706 100%);
            color: #1a0a00; border: none; cursor: pointer;
            box-shadow: 0 4px 24px rgba(250,204,21,0.3), 0 1px 0 rgba(255,255,255,0.2) inset;
            transition: all 0.25s ease; position: relative; overflow: hidden; margin-top: 0.15rem;
        }
        .btn-gold::before { content: ''; position: absolute; top: 0; left: -100%; width: 100%; height: 100%; background: linear-gradient(90deg, transparent, rgba(255,255,255,0.15), transparent); transition: left 0.5s ease; }
        .btn-gold:hover { transform: translateY(-2px); box-shadow: 0 8px 32px rgba(250,204,21,0.45); background: linear-gradient(135deg, #fde047 0%, #facc15 50%, #eab308 100%); }
        .btn-gold:hover::before { left: 100%; }

        .auth-extras { margin-top: 1rem; text-align: center; font-size: 0.85rem; color: rgba(203,213,225,0.45); }
        .btn-link { color: #facc15; font-weight: 600; text-decoration: none; transition: color 0.2s; }
        .btn-link:hover { color: #fde047; text-decoration: underline; }

        .auth-footer { padding: 0.75rem 2rem; text-align: center; border-top: 1px solid rgba(255,255,255,0.04); background: rgba(0,0,0,0.15); border-radius: 0 0 20px 20px; }
        .auth-footer p { font-size: 0.7rem; color: rgba(255,255,255,0.18); }

        /* Fallback: on very short viewports, allow the card to scroll internally
           instead of the whole page scrolling, so the layout stays "sticky". */
        @media (max-height: 620px) {
            .auth-header { padding: 1rem 2rem 0.75rem; }
            .auth-body { padding: 1rem 2rem 1.1rem; }
            .step-indicator { margin-bottom: 0.75rem; }
        }
    </style>
</head>
<body>
    <div class="bg-particles"></div>
    <div class="auth-grid-overlay"></div>
    <div class="orb orb-1"></div>
    <div class="orb orb-2"></div>

    <div class="auth-page-wrapper">
        <div class="auth-card">
            <div class="auth-header">
                <div class="auth-logo">
                    <div class="auth-logo-ring">
                        <img src="../assets/oton.png" alt="Logo">
                    </div>
                </div>
                <h1 class="auth-title">Cemetery Records &amp; Payment<br>Monitoring System</h1>
                <p class="auth-subtitle">LGU &mdash; Bayan ng Oton, Iloilo</p>
            </div>

            <div class="auth-body">
                <!-- Step Indicator -->
                <div class="step-indicator">
                    <div class="step-wrapper">
                        <div class="step-dot active">1</div>
                        <div class="step-label">Email</div>
                    </div>
                    <div class="step-line"></div>
                    <div class="step-wrapper">
                        <div class="step-dot">2</div>
                        <div class="step-label">Verify</div>
                    </div>
                    <div class="step-line"></div>
                    <div class="step-wrapper">
                        <div class="step-dot">3</div>
                        <div class="step-label">Password</div>
                    </div>
                </div>

                <?php if (!empty($error)): ?>
                <div class="auth-alert auth-alert-danger">
                    <i class="fas fa-circle-exclamation"></i>
                    <span><?php echo $error; ?></span>
                </div>
                <?php endif; ?>

                <div class="auth-alert auth-alert-info mb-lg">
                    <i class="fas fa-info-circle"></i>
                    <span>Enter your email address to receive a verification code.</span>
                </div>

                <form class="auth-form" method="POST" action="">
                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-envelope"></i> Email Address</label>
                        <div class="input-group">
                            <i class="input-group-icon fas fa-envelope"></i>
                            <input class="form-input" type="email" name="email" placeholder="admin@example.com" required
                                   value="<?php echo htmlspecialchars($_POST['email'] ?? ''); ?>" autocomplete="email">
                        </div>
                    </div>

                    <button type="submit" class="btn-gold">
                        <i class="fas fa-paper-plane"></i>
                        Send Verification Code
                    </button>
                </form>

               

            <div class="auth-footer">
                <p>&copy; 2026 LGU Cemetery System &mdash; All rights reserved.</p>
            </div>
        </div>
    </div>
</body>
</html>