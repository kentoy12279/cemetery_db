<?php
/**
 * Admin Registration - Step 2: Verify OTP
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

$pageTitle = 'Verify OTP';

$error = '';
$success = '';

// Redirect if not in registration flow
if (!isset($_SESSION['admin_registration_email']) || !isset($_SESSION['admin_registration_step']) || $_SESSION['admin_registration_step'] !== 2) {
    header('Location: admin_register.php');
    exit;
}

$email = $_SESSION['admin_registration_email'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['resend'])) {
    $otp = sanitize($_POST['otp'] ?? '');
    
    if (empty($otp)) {
        $error = 'Please enter the OTP';
    } elseif (strlen($otp) !== 6) {
        $error = 'OTP must be 6 digits';
    } else {
        if (verifyOTP($email, $otp, 'admin_register')) {
            $_SESSION['admin_registration_step'] = 3;
            header('Location: admin_create_account.php');
            exit;
        } else {
            $error = 'Invalid or expired OTP. Please try again.';
        }
    }
}

// Sticky OTP digits: only ever populated on the error path above, since a
// correct OTP redirects immediately and never reaches this render.
$otpDigits = (!empty($error) && isset($otp)) ? str_split(substr(str_pad($otp, 6), 0, 6)) : ['', '', '', '', '', ''];

// Resend OTP
if (isset($_POST['resend'])) {
    $otp = generateOTP();
    storeOTP($email, $otp, 'admin_register');
    
    if (sendOTPEmail($email, $otp, 'Admin Registration')) {
        $success = 'A new OTP has been sent to your email';
    } else {
        $error = 'Failed to resend OTP. Please try again.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title><?php echo $pageTitle; ?> - <?php echo SITE_NAME; ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@400;600;700&family=Inter:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link href="../assets/css/style.css" rel="stylesheet">
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        html, body { min-height: 100%; }
        body { font-family: 'Inter', sans-serif; background: #050714; color: #fff; }

        .auth-wrapper {
            min-height: 100dvh; display: flex; align-items: center; justify-content: center;
            padding: 1.25rem 1rem;
            background:
                radial-gradient(ellipse 80% 60% at 10% 40%, rgba(250,204,21,0.07) 0%, transparent 60%),
                radial-gradient(ellipse 60% 80% at 90% 10%, rgba(30,58,138,0.5) 0%, transparent 55%),
                radial-gradient(ellipse 50% 50% at 50% 100%, rgba(88,28,135,0.25) 0%, transparent 60%),
                linear-gradient(150deg, #050714 0%, #0a0f2e 35%, #0d0b26 65%, #160830 100%);
        }
        .bg-particles { position: fixed; inset: 0; pointer-events: none; z-index: 0; }
        .bg-particles::before {
            content: ''; position: absolute; inset: 0;
            background-image:
                radial-gradient(1px 1px at 20% 30%, rgba(250,204,21,0.25) 0%, transparent 100%),
                radial-gradient(1.5px 1.5px at 40% 70%, rgba(250,204,21,0.2) 0%, transparent 100%),
                radial-gradient(1px 1px at 70% 50%, rgba(255,255,255,0.15) 0%, transparent 100%),
                radial-gradient(1px 1px at 55% 25%, rgba(255,255,255,0.2) 0%, transparent 100%);
            animation: twinkle 6s ease-in-out infinite alternate;
        }
        @keyframes twinkle { 0% { opacity: 0.4; } 100% { opacity: 1; } }
        .auth-grid-overlay { position: fixed; inset: 0; pointer-events: none; z-index: 0; background-image: linear-gradient(rgba(250,204,21,0.025) 1px, transparent 1px), linear-gradient(90deg, rgba(250,204,21,0.025) 1px, transparent 1px); background-size: 72px 72px; mask-image: radial-gradient(ellipse 80% 80% at 50% 50%, black 40%, transparent 100%); }
        .orb { position: fixed; border-radius: 50%; pointer-events: none; z-index: 0; filter: blur(80px); opacity: 0.35; }
        .orb-1 { width: 500px; height: 500px; background: radial-gradient(circle, rgba(250,204,21,0.3) 0%, transparent 70%); top: -150px; left: -100px; animation: orbFloat 12s ease-in-out infinite alternate; }
        .orb-2 { width: 400px; height: 400px; background: radial-gradient(circle, rgba(99,102,241,0.4) 0%, transparent 70%); bottom: -100px; right: -80px; animation: orbFloat 15s ease-in-out infinite alternate-reverse; }
        @keyframes orbFloat { 0% { transform: translate(0,0) scale(1); } 100% { transform: translate(30px,20px) scale(1.1); } }

        .auth-card {
            position: sticky; top: 0.5rem; z-index: 1; width: 100%; max-width: 480px;
            display: flex; flex-direction: column;
            background: rgba(8,7,24,0.82); backdrop-filter: blur(24px); -webkit-backdrop-filter: blur(24px);
            border: 1px solid rgba(250,204,21,0.15); border-radius: 24px;
            box-shadow: 0 0 0 1px rgba(255,255,255,0.04) inset, 0 40px 80px rgba(0,0,0,0.7), 0 0 100px rgba(250,204,21,0.05);
            animation: cardReveal 0.7s cubic-bezier(0.16,1,0.3,1) both;
        }
        .auth-card::before { content: ''; position: absolute; top: 0; left: 10%; right: 10%; height: 1px; background: linear-gradient(90deg, transparent, rgba(250,204,21,0.6), transparent); }
        @keyframes cardReveal { from { opacity: 0; transform: translateY(32px) scale(0.96); } to { opacity: 1; transform: translateY(0) scale(1); } }

        .auth-header { padding: 1.75rem 2.25rem 1.25rem; text-align: center; background: linear-gradient(180deg, rgba(250,204,21,0.05) 0%, transparent 100%); border-bottom: 1px solid rgba(255,255,255,0.05); flex-shrink: 0; }
        .auth-logo { display: flex; justify-content: center; margin-bottom: 0.85rem; }
        .auth-logo-ring { position: relative; display: inline-flex; align-items: center; justify-content: center; }
        .auth-logo-ring::before { content: ''; position: absolute; inset: -6px; border-radius: 50%; background: conic-gradient(from 0deg, rgba(250,204,21,0.6), rgba(250,204,21,0.1), rgba(250,204,21,0.6)); animation: spinRing 8s linear infinite; mask: radial-gradient(farthest-side, transparent calc(100% - 2px), black calc(100% - 2px)); }
        @keyframes spinRing { to { transform: rotate(360deg); } }
        .auth-logo img { width: 60px; height: 60px; border-radius: 50%; border: 2px solid rgba(250,204,21,0.4); box-shadow: 0 0 0 6px rgba(250,204,21,0.06), 0 0 40px rgba(250,204,21,0.2), 0 10px 30px rgba(0,0,0,0.5); position: relative; z-index: 1; }
        .auth-title { font-family: 'Cinzel', serif; font-size: 1rem; font-weight: 700; color: #f5e8c0; letter-spacing: 0.5px; line-height: 1.4; margin-bottom: 0.3rem; }
        .auth-subtitle { font-size: 0.72rem; color: rgba(203,213,225,0.5); letter-spacing: 1.5px; text-transform: uppercase; font-weight: 500; }
        .auth-role-badge { display: inline-flex; align-items: center; gap: 0.45rem; margin-top: 0.75rem; padding: 0.4rem 1rem; background: linear-gradient(135deg, rgba(250,204,21,0.12), rgba(217,119,6,0.08)); border: 1px solid rgba(250,204,21,0.28); border-radius: 50px; color: #facc15; font-size: 0.7rem; font-weight: 700; letter-spacing: 1.5px; text-transform: uppercase; box-shadow: 0 0 20px rgba(250,204,21,0.08); }

        .auth-body { padding: 1.5rem 2.25rem; flex: 1 1 auto; }

        /* Step Indicator */
        .step-indicator { display: flex; align-items: center; justify-content: center; margin-bottom: 1.25rem; }
        .step-wrapper { display: flex; flex-direction: column; align-items: center; gap: 0.35rem; }
        .step-dot { width: 32px; height: 32px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 0.75rem; font-weight: 700; border: 2px solid rgba(255,255,255,0.1); color: rgba(255,255,255,0.25); background: rgba(255,255,255,0.03); transition: all 0.3s; }
        .step-dot.active { border-color: #facc15; background: rgba(250,204,21,0.15); color: #facc15; box-shadow: 0 0 0 4px rgba(250,204,21,0.1), 0 0 20px rgba(250,204,21,0.25); }
        .step-dot.done { border-color: rgba(34,197,94,0.6); background: rgba(34,197,94,0.12); color: #22c55e; }
        .step-label { font-size: 0.6rem; font-weight: 600; letter-spacing: 0.5px; text-transform: uppercase; color: rgba(203,213,225,0.3); }
        .step-line { flex: 1; max-width: 48px; height: 2px; margin: 0 4px; margin-bottom: 20px; background: rgba(255,255,255,0.07); }
        .step-line.done { background: rgba(34,197,94,0.3); }

        /* Alerts */
        .auth-alert { display: flex; align-items: flex-start; gap: 0.75rem; padding: 0.85rem 1rem; border-radius: 12px; font-size: 0.85rem; line-height: 1.45; margin-bottom: 1.1rem; animation: alertSlide 0.35s ease-out; }
        @keyframes alertSlide { from { opacity: 0; transform: translateY(-8px); } to { opacity: 1; transform: translateY(0); } }
        .auth-alert-danger { background: rgba(239,68,68,0.1); border: 1px solid rgba(239,68,68,0.3); color: #fca5a5; }
        .auth-alert-danger i { color: #f87171; flex-shrink: 0; }
        .auth-alert-success { background: rgba(34,197,94,0.1); border: 1px solid rgba(34,197,94,0.3); color: #86efac; }
        .auth-alert-success i { color: #4ade80; flex-shrink: 0; }

        /* OTP Info Box */
        .otp-instructions {
            background: rgba(250,204,21,0.05);
            border: 1px solid rgba(250,204,21,0.15);
            border-radius: 12px; padding: 0.55rem 0.75rem; text-align: center;
            color: rgba(250,204,21,0.8); font-size: 0.76rem; margin-bottom: 1rem; line-height: 1.4;
        }
        .otp-instructions i { color: #facc15; margin-right: 5px; }
        .otp-instructions strong { color: #fff; font-weight: 600; }

        /* OTP Input Boxes */
        .otp-container { display: flex; justify-content: center; gap: 0.55rem; margin-bottom: 1.25rem; }
        .otp-input {
            width: 46px; height: 54px; text-align: center;
            font-size: 1.55rem; font-weight: 700; color: #fff;
            background: rgba(255,255,255,0.04); border: 2px solid rgba(255,255,255,0.1);
            border-radius: 14px; outline: none; caret-color: #facc15;
            transition: all 0.2s ease; font-family: 'Inter', sans-serif;
        }
        .otp-input:focus {
            border-color: #facc15; background: rgba(250,204,21,0.08);
            box-shadow: 0 0 0 4px rgba(250,204,21,0.1), 0 0 20px rgba(250,204,21,0.15);
            transform: translateY(-2px) scale(1.05);
        }
        .otp-input.filled {
            border-color: rgba(250,204,21,0.5); background: rgba(250,204,21,0.07);
            box-shadow: 0 0 12px rgba(250,204,21,0.12);
        }

        /* Buttons */
        .auth-btn {
            display: flex; align-items: center; justify-content: center; gap: 0.6rem;
            width: 100%; padding: 0.85rem 1.5rem; border-radius: 12px;
            font-size: 0.92rem; font-weight: 700; font-family: 'Inter', sans-serif;
            background: linear-gradient(135deg, #facc15 0%, #f59e0b 50%, #d97706 100%);
            color: #1a0a00; border: none; cursor: pointer;
            box-shadow: 0 4px 24px rgba(250,204,21,0.3);
            transition: all 0.25s ease; position: relative; overflow: hidden;
        }
        .auth-btn::before { content: ''; position: absolute; top: 0; left: -100%; width: 100%; height: 100%; background: linear-gradient(90deg, transparent, rgba(255,255,255,0.15), transparent); transition: left 0.5s; }
        .auth-btn:hover { transform: translateY(-2px); box-shadow: 0 8px 32px rgba(250,204,21,0.45); background: linear-gradient(135deg, #fde047 0%, #facc15 50%, #eab308 100%); }
        .auth-btn:hover::before { left: 100%; }

        .auth-btn.outline {
            background: transparent; color: rgba(203,213,225,0.6);
            border: 1px solid rgba(255,255,255,0.1); box-shadow: none; margin-top: 0.65rem;
        }
        .auth-btn.outline:hover { background: rgba(255,255,255,0.05); border-color: rgba(255,255,255,0.2); color: #fff; box-shadow: none; }

        .back-link {
            display: inline-flex; align-items: center; gap: 0.5rem;
            color: rgba(250,204,21,0.6); text-decoration: none; font-size: 0.83rem;
            font-weight: 500; margin-top: 1rem; transition: color 0.25s;
        }
        .back-link:hover { color: #facc15; }
        .back-link:hover i { transform: translateX(-3px); }
        .back-link i { transition: transform 0.25s; }

        .auth-footer { padding: 0.85rem 2.25rem; text-align: center; border-top: 1px solid rgba(255,255,255,0.04); background: rgba(0,0,0,0.15); border-radius: 0 0 24px 24px; flex-shrink: 0; }
        .auth-footer p, .auth-footer { font-size: 0.7rem; color: rgba(255,255,255,0.18); }

        @media (max-width: 420px) {
            .otp-input { width: 42px; height: 52px; font-size: 1.4rem; }
            .otp-container { gap: 0.4rem; }
        }

        /* Short viewports (e.g. mobile keyboard open) — compress spacing
           instead of letting the page scroll, so every field + the submit
           button stay on screen while typing. */
        @media (max-height: 800px) {
            .auth-header { padding: 1.1rem 2.25rem 0.85rem; }
            .auth-logo { margin-bottom: 0.5rem; }
            .auth-logo img { width: 48px; height: 48px; }
            .auth-title { font-size: 0.92rem; }
            .auth-role-badge { margin-top: 0.5rem; padding: 0.35rem 0.85rem; }
            .auth-body { padding: 1rem 2.25rem; }
            .step-indicator { margin-bottom: 0.9rem; }
            .step-dot { width: 28px; height: 28px; font-size: 0.7rem; }
            .otp-instructions { padding: 0.5rem 0.7rem; margin-bottom: 0.75rem; font-size: 0.72rem; }
            .otp-container { margin-bottom: 0.9rem; }
            .otp-input { width: 42px; height: 48px; font-size: 1.35rem; }
            .auth-btn { padding: 0.75rem 1.5rem; }
            .back-link { margin-top: 0.75rem; }
            .auth-footer { padding: 0.55rem 2.25rem; }
        }
        @media (max-height: 700px) {
            .auth-header { padding: 0.85rem 2.25rem 0.65rem; }
            .auth-logo img { width: 40px; height: 40px; }
            .step-indicator { margin-bottom: 0.7rem; }
            .otp-instructions { padding: 0.4rem 0.6rem; margin-bottom: 0.6rem; font-size: 0.68rem; }
            .otp-container { margin-bottom: 0.7rem; }
            .otp-input { width: 38px; height: 44px; font-size: 1.2rem; }
            .auth-footer { padding: 0.4rem 2.25rem; }
        }
        @media (max-height: 560px) {
            .auth-header { padding: 0.6rem 2.25rem 0.5rem; }
            .auth-logo { margin-bottom: 0.35rem; }
            .auth-logo img { width: 34px; height: 34px; }
            .auth-title { font-size: 0.85rem; }
            .auth-role-badge { margin-top: 0.35rem; }
            .step-indicator { margin-bottom: 0.55rem; }
            .otp-instructions { font-size: 0.75rem; padding: 0.5rem; }
            .otp-input { width: 34px; height: 40px; font-size: 1.1rem; }
            .auth-footer { display: none; }
        }
    </style>
</head>
<body>
    <div class="bg-particles"></div>
    <div class="auth-grid-overlay"></div>
    <div class="orb orb-1"></div>
    <div class="orb orb-2"></div>

    <div class="auth-wrapper">
        <div class="auth-card">
            <div class="auth-header">
                <div class="auth-logo">
                    <div class="auth-logo-ring">
                        <img src="../assets/oton.png" alt="Logo">
                    </div>
                </div>
                <h1 class="auth-title">Cemetery Records &amp; Payment<br>Monitoring System</h1>
                <p class="auth-subtitle">LGU &mdash; Bayan ng Oton, Iloilo</p>
                <span class="auth-role-badge"><i class="fas fa-envelope-open-text"></i> Verify Email</span>
            </div>

            <div class="auth-body">
                <!-- Step Indicator -->
                <div class="step-indicator">
                    <div class="step-wrapper">
                        <div class="step-dot done"><i class="fas fa-check" style="font-size:0.65rem;"></i></div>
                        <div class="step-label">Email</div>
                    </div>
                    <div class="step-line done"></div>
                    <div class="step-wrapper">
                        <div class="step-dot active">2</div>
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

                <?php if (!empty($success)): ?>
                <div class="auth-alert auth-alert-success">
                    <i class="fas fa-circle-check"></i>
                    <span><?php echo $success; ?></span>
                </div>
                <?php endif; ?>

                <div class="otp-instructions">
                    <i class="fas fa-envelope-open-text"></i>
                    We've sent a 6-digit verification code to:<br>
                    <strong><?php echo htmlspecialchars($email); ?></strong>
                </div>

                <form method="POST" action="" id="otpForm">
                    <div class="otp-container">
                        <input type="text" class="otp-input" id="otp1" maxlength="1" pattern="[0-9]" autocomplete="off" inputmode="numeric" value="<?php echo htmlspecialchars(trim($otpDigits[0])); ?>">
                        <input type="text" class="otp-input" id="otp2" maxlength="1" pattern="[0-9]" autocomplete="off" inputmode="numeric" value="<?php echo htmlspecialchars(trim($otpDigits[1])); ?>">
                        <input type="text" class="otp-input" id="otp3" maxlength="1" pattern="[0-9]" autocomplete="off" inputmode="numeric" value="<?php echo htmlspecialchars(trim($otpDigits[2])); ?>">
                        <input type="text" class="otp-input" id="otp4" maxlength="1" pattern="[0-9]" autocomplete="off" inputmode="numeric" value="<?php echo htmlspecialchars(trim($otpDigits[3])); ?>">
                        <input type="text" class="otp-input" id="otp5" maxlength="1" pattern="[0-9]" autocomplete="off" inputmode="numeric" value="<?php echo htmlspecialchars(trim($otpDigits[4])); ?>">
                        <input type="text" class="otp-input" id="otp6" maxlength="1" pattern="[0-9]" autocomplete="off" inputmode="numeric" value="<?php echo htmlspecialchars(trim($otpDigits[5])); ?>">
                    </div>
                    <input type="hidden" name="otp" id="otp" value="<?php echo htmlspecialchars(!empty($error) && isset($otp) ? $otp : ''); ?>">
                    <button type="submit" class="auth-btn">
                        <i class="fas fa-circle-check"></i>
                        Verify &amp; Continue
                    </button>
                </form>

                <form method="POST" action="">
                    <button type="submit" name="resend" class="auth-btn outline">
                        <i class="fas fa-rotate-right"></i>
                        Resend Code
                    </button>
                </form>

                <div style="text-align:center;">
                    <a href="admin_register.php" class="back-link">
                        <i class="fas fa-arrow-left"></i>
                        Change email address
                    </a>
                </div>
            </div>

            <div class="auth-footer">
                &copy; 2026 LGU Cemetery System &mdash; All rights reserved.
            </div>
        </div>
    </div>

    <script>
        const otpInputs = document.querySelectorAll('.otp-input');
        const otpHidden = document.getElementById('otp');

        otpInputs.forEach((input, index) => {
            input.addEventListener('input', function(e) {
                this.value = this.value.replace(/[^0-9]/g, '');
                if (this.value && index < otpInputs.length - 1) otpInputs[index + 1].focus();
                updateOTP();
            });
            input.addEventListener('keydown', function(e) {
                if (e.key === 'Backspace' && !this.value && index > 0) otpInputs[index - 1].focus();
            });
            input.addEventListener('paste', function(e) {
                e.preventDefault();
                const pasteData = e.clipboardData.getData('text').replace(/[^0-9]/g, '');
                pasteData.split('').forEach((char, i) => {
                    if (otpInputs[i]) {
                        otpInputs[i].value = char;
                        if (i < otpInputs.length - 1) otpInputs[i + 1].focus();
                    }
                });
                updateOTP();
            });
        });

        function updateOTP() {
            let otp = '';
            otpInputs.forEach(input => {
                otp += input.value;
                input.classList.toggle('filled', !!input.value);
            });
            otpHidden.value = otp;
        }

        // Reflect any sticky pre-filled digits, then focus the first empty box
        updateOTP();
        const firstEmpty = Array.from(otpInputs).find(i => !i.value);
        (firstEmpty || otpInputs[otpInputs.length - 1]).focus();
    </script>
</body>
</html>