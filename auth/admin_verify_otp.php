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
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $pageTitle; ?> - <?php echo SITE_NAME; ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@400;600;700&family=Inter:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link href="../assets/css/style.css" rel="stylesheet">
    <style>
        body { font-family: 'Inter', sans-serif; }

        .auth-wrapper {
            background: radial-gradient(ellipse at 20% 50%, rgba(30,58,95,0.6) 0%, transparent 60%),
                        radial-gradient(ellipse at 80% 20%, rgba(250,204,21,0.06) 0%, transparent 50%),
                        linear-gradient(160deg, #060818 0%, #0d1529 40%, #0f0c29 70%, #1a0f3a 100%);
            padding: 1.5rem;
            position: relative; overflow: hidden;
        }
        .auth-wrapper::before {
            content: '';
            position: absolute; inset: 0;
            background-image:
                linear-gradient(rgba(255,255,255,0.02) 1px, transparent 1px),
                linear-gradient(90deg, rgba(255,255,255,0.02) 1px, transparent 1px);
            background-size: 60px 60px;
            pointer-events: none;
        }

        .auth-card {
            background: rgba(10,9,28,0.85);
            border: 1px solid rgba(250,204,21,0.12);
            border-radius: 20px;
            box-shadow: 0 0 0 1px rgba(255,255,255,0.04), 0 30px 60px rgba(0,0,0,0.6);
            max-width: 460px;
            animation: cardReveal 0.6s cubic-bezier(0.16, 1, 0.3, 1);
        }

        @keyframes cardReveal {
            from { opacity: 0; transform: translateY(24px) scale(0.97); }
            to   { opacity: 1; transform: translateY(0) scale(1); }
        }

        .auth-header {
            padding: 2.5rem 2rem 1.75rem;
            background: linear-gradient(180deg, rgba(250,204,21,0.06) 0%, transparent 100%);
            border-bottom: 1px solid rgba(250,204,21,0.08);
        }

        .auth-logo img {
            width: 72px; height: 72px;
            border: 2px solid rgba(250,204,21,0.35);
            box-shadow: 0 0 30px rgba(250,204,21,0.15), 0 8px 20px rgba(0,0,0,0.4);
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

        .auth-role-badge {
            background: linear-gradient(135deg, rgba(250,204,21,0.12), rgba(234,179,8,0.08));
            border: 1px solid rgba(250,204,21,0.25);
            color: #facc15; font-size: 0.78rem;
            letter-spacing: 1px; text-transform: uppercase;
            font-weight: 600;
        }

        .auth-body { padding: 2rem; }

        /* Step indicator */
        .step-indicator {
            display: flex; align-items: center;
            justify-content: center; gap: 0; margin-bottom: 1.75rem;
        }
        .step-dot {
            width: 32px; height: 32px; border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            font-size: 0.75rem; font-weight: 700;
            border: 2px solid rgba(255,255,255,0.15);
            color: rgba(255,255,255,0.3);
            background: rgba(255,255,255,0.03);
            position: relative; z-index: 1;
        }
        .step-dot.done {
            border-color: rgba(34,197,94,0.5);
            background: rgba(34,197,94,0.1);
            color: #22c55e;
        }
        .step-dot.active {
            border-color: #facc15;
            background: rgba(250,204,21,0.15);
            color: #facc15;
            box-shadow: 0 0 15px rgba(250,204,21,0.3);
        }
        .step-line { width: 48px; height: 2px; background: rgba(255,255,255,0.08); }
        .step-line.done { background: rgba(34,197,94,0.3); }

        /* Alert */
        .auth-alert {
            display: flex; align-items: center; gap: 0.75rem;
            border-radius: 10px; font-size: 0.875rem;
            padding: 0.875rem 1rem; margin-bottom: 1.25rem;
        }

        /* OTP instructions */
        .otp-instructions {
            background: rgba(59,130,246,0.07);
            border: 1px solid rgba(59,130,246,0.18);
            border-radius: 10px;
            padding: 1rem; text-align: center;
            color: #93c5fd; font-size: 0.875rem;
            margin-bottom: 1.5rem;
            line-height: 1.6;
        }
        .otp-instructions i { color: #3b82f6; margin-right: 6px; }
        .otp-instructions strong { color: #fff; }

        /* OTP inputs */
        .otp-container {
            display: flex; justify-content: center;
            gap: 0.5rem; margin: 0 0 1.5rem;
        }
        .otp-input {
            width: 48px; height: 56px;
            text-align: center; font-size: 1.6rem; font-weight: 700;
            color: #fff;
            background: rgba(255,255,255,0.04);
            border: 2px solid rgba(255,255,255,0.1);
            border-radius: 12px; outline: none;
            transition: all 0.2s ease;
            caret-color: #facc15;
        }
        .otp-input:focus {
            border-color: #facc15;
            background: rgba(250,204,21,0.08);
            box-shadow: 0 0 0 4px rgba(250,204,21,0.12);
            transform: scale(1.04);
        }
        .otp-input.filled {
            border-color: rgba(250,204,21,0.6);
            background: rgba(250,204,21,0.08);
            box-shadow: 0 0 12px rgba(250,204,21,0.15);
        }

        /* Buttons */
        .auth-btn {
            display: inline-flex; align-items: center;
            justify-content: center; gap: 0.5rem;
            width: 100%; padding: 0.9rem 1.5rem;
            border-radius: 10px; font-size: 0.95rem; font-weight: 600;
            background: linear-gradient(135deg, #facc15 0%, #d97706 100%);
            color: #0f0c29; border: none; cursor: pointer;
            box-shadow: 0 4px 20px rgba(250,204,21,0.25);
            transition: all 0.25s ease; margin-top: 0;
        }
        .auth-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 30px rgba(250,204,21,0.4);
            background: linear-gradient(135deg, #fde047 0%, #eab308 100%);
        }
        .auth-btn.outline {
            background: transparent; color: rgba(203,213,225,0.7);
            border: 1px solid rgba(255,255,255,0.12); box-shadow: none;
            margin-top: 0.625rem;
        }
        .auth-btn.outline:hover {
            background: rgba(255,255,255,0.05);
            border-color: rgba(255,255,255,0.3); color: #fff;
            box-shadow: none; transform: translateY(-1px);
        }

        .back-link {
            display: inline-flex; align-items: center; gap: 0.5rem;
            color: rgba(250,204,21,0.7); text-decoration: none;
            font-size: 0.85rem; font-weight: 500;
            margin-top: 1rem; transition: color 0.25s;
        }
        .back-link:hover { color: #facc15; }
        .back-link:hover i { transform: translateX(-3px); }
        .back-link i { transition: transform 0.25s; }

        .auth-footer { padding: 1rem 2rem; text-align: center;
            background: rgba(0,0,0,0.2); border-top: 1px solid rgba(255,255,255,0.05); }
        .auth-footer { color: rgba(255,255,255,0.2); font-size: 0.75rem; }

        @media (max-width: 420px) {
            .otp-input { width: 40px; height: 50px; font-size: 1.4rem; }
            .otp-container { gap: 0.375rem; }
        }
    </style>
</head>
<body>
    <div class="auth-wrapper">
        <div class="auth-card">
            <div class="auth-header">
                <div class="auth-logo">
                    <img src="../assets/oton.png" alt="Logo">
                </div>
                <h1 class="auth-title">Cemetery Records &amp; Payment<br>Monitoring System</h1>
                <p class="auth-subtitle">LGU &mdash; Bayan ng Oton, Iloilo</p>
                <span class="auth-role-badge"><i class="fas fa-envelope-open-text"></i>&nbsp; Verify Email</span>
            </div>
            
            <div class="auth-body">
                <!-- Step indicator -->
                <div class="step-indicator">
                    <div class="step-dot done"><i class="fas fa-check" style="font-size:0.65rem;"></i></div>
                    <div class="step-line done"></div>
                    <div class="step-dot active">2</div>
                    <div class="step-line"></div>
                    <div class="step-dot">3</div>
                </div>

                <?php if (!empty($error)): ?>
                <div class="auth-alert auth-alert-danger">
                    <i class="fas fa-circle-exclamation"></i>
                    <?php echo $error; ?>
                </div>
                <?php endif; ?>
                
                <?php if (!empty($success)): ?>
                <div class="auth-alert auth-alert-success">
                    <i class="fas fa-circle-check"></i>
                    <?php echo $success; ?>
                </div>
                <?php endif; ?>
                
                <div class="otp-instructions">
                    <i class="fas fa-envelope-open-text"></i>
                    We've sent a 6-digit verification code to:<br>
                    <strong><?php echo htmlspecialchars($email); ?></strong>
                </div>
                
                <form method="POST" action="" id="otpForm">
                    <div class="otp-container">
                        <input type="text" class="otp-input" id="otp1" maxlength="1" pattern="[0-9]" autocomplete="off" inputmode="numeric">
                        <input type="text" class="otp-input" id="otp2" maxlength="1" pattern="[0-9]" autocomplete="off" inputmode="numeric">
                        <input type="text" class="otp-input" id="otp3" maxlength="1" pattern="[0-9]" autocomplete="off" inputmode="numeric">
                        <input type="text" class="otp-input" id="otp4" maxlength="1" pattern="[0-9]" autocomplete="off" inputmode="numeric">
                        <input type="text" class="otp-input" id="otp5" maxlength="1" pattern="[0-9]" autocomplete="off" inputmode="numeric">
                        <input type="text" class="otp-input" id="otp6" maxlength="1" pattern="[0-9]" autocomplete="off" inputmode="numeric">
                    </div>
                    
                    <input type="hidden" name="otp" id="otp">
                    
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
                if (this.value && index < otpInputs.length - 1) {
                    otpInputs[index + 1].focus();
                }
                updateOTP();
            });
            
            input.addEventListener('keydown', function(e) {
                if (e.key === 'Backspace' && !this.value && index > 0) {
                    otpInputs[index - 1].focus();
                }
            });
            
            input.addEventListener('paste', function(e) {
                e.preventDefault();
                const pasteData = e.clipboardData.getData('text').replace(/[^0-9]/g, '');
                const chars = pasteData.split('');
                otpInputs.forEach((inp, i) => {
                    if (chars[i]) {
                        inp.value = chars[i];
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
    </script>
</body>
</html>