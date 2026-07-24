<?php
/**
 * Staff — Verify OTP Before Changing Password
 * Cemetery Records and Payment Management System
 *
 * Reached right after staff_login.php when force_password_change = 1.
 * An OTP was already generated + emailed at login time (purpose =
 * 'staff_change_password'). This page verifies that code. On success it
 * marks the session as OTP-verified and sends the staff member to
 * change_password.php, where they set their new password (no OTP field
 * there anymore — it was already verified here).
 *
 * NOTE: Uses the Post/Redirect/Get (PRG) pattern — every POST ends in a
 * redirect back to a GET request. This prevents the browser from
 * resubmitting a stale/expired OTP check when the user hits refresh or
 * navigates back, which previously caused a false "Invalid or expired
 * OTP" message to reappear on an empty form.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireStaff();

const OTP_PURPOSE         = 'staff_change_password';
const OTP_RESEND_COOLDOWN = 60; // seconds

$currentUser = getCurrentUser();
if (!$currentUser) {
    header('Location: ../auth/staff_login.php');
    exit;
}

// Already verified in this session? Skip straight to the password form.
if (!empty($_SESSION['pwd_otp_verified'])) {
    header('Location: change_password.php');
    exit;
}

$email = $currentUser['email'];

// ── Handle POST actions (always ends in a redirect — PRG pattern) ──────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCsrfToken();

    if (isset($_POST['resend'])) {
        $lastSent = $_SESSION['cpwd_otp_last_sent'] ?? 0;
        $elapsed  = time() - $lastSent;

        if ($elapsed < OTP_RESEND_COOLDOWN) {
            $_SESSION['otp_flash_error'] = 'Please wait ' . (OTP_RESEND_COOLDOWN - $elapsed) . ' more second(s) before requesting another code.';
        } else {
            $otp = generateOTP(6);
            storeOTP($email, $otp, OTP_PURPOSE);
            $emailSent = sendOTPEmail($email, $otp, 'Staff Password Change');
            $_SESSION['cpwd_otp_last_sent'] = time();
            $_SESSION['otp_flash_success'] = $emailSent
                ? 'A new OTP has been sent to your email.'
                : 'OTP generated, but the email could not be sent. Please contact your administrator.';
        }
    } else {
        $otp = sanitize($_POST['otp'] ?? '');

        if (empty($otp)) {
            $_SESSION['otp_flash_error'] = 'Please enter the OTP.';
        } elseif (strlen($otp) !== 6) {
            $_SESSION['otp_flash_error'] = 'OTP must be 6 digits.';
        } elseif (!verifyOTP($email, $otp, OTP_PURPOSE)) {
            $_SESSION['otp_flash_error'] = 'Invalid or expired OTP. Please try again or resend the code.';
        } else {
            $_SESSION['pwd_otp_verified']    = true;
            $_SESSION['pwd_otp_verified_at'] = time();
            unset($_SESSION['cpwd_otp_last_sent']);
            logAudit($currentUser['id'], 'staff_change_password_otp_verified', 'OTP verified before forced password change');
            header('Location: ../auth/change_password.php');
            exit;
        }
    }

    // PRG: bounce back to a plain GET on this same page so a browser
    // refresh never resubmits the OTP form.
    $redirectQuery = !empty($_GET['forced']) ? '?forced=1' : '';
    header('Location: ' . basename($_SERVER['PHP_SELF']) . $redirectQuery);
    exit;
}

// Pull one-time flash messages set by the POST handler above (if any)
$error   = $_SESSION['otp_flash_error']   ?? '';
$success = $_SESSION['otp_flash_success'] ?? '';
unset($_SESSION['otp_flash_error'], $_SESSION['otp_flash_success']);

$cooldownRemaining = 0;
if (!empty($_SESSION['cpwd_otp_last_sent'])) {
    $cooldownRemaining = max(0, OTP_RESEND_COOLDOWN - (time() - $_SESSION['cpwd_otp_last_sent']));
}

function maskEmailForDisplay(string $email): string {
    if (strpos($email, '@') === false) return $email;
    [$local, $domain] = explode('@', $email, 2);
    $visible = mb_substr($local, 0, 1);
    return $visible . str_repeat('*', max(3, mb_strlen($local) - 1)) . '@' . $domain;
}

$pageTitle = 'Verify OTP';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title><?php echo $pageTitle; ?> - <?php echo defined('SITE_NAME') ? SITE_NAME : 'Cemetery System'; ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@400;600;700&family=Inter:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link href="../assets/css/style.css" rel="stylesheet">
    <style>
        html, body {
            height: 100%;
            overflow: hidden;
            font-family: 'Inter', sans-serif;
        }

        .auth-wrapper {
            background: radial-gradient(ellipse at 80% 50%, rgba(30,58,95,0.5) 0%, transparent 55%),
                        radial-gradient(ellipse at 20% 80%, rgba(59,130,246,0.08) 0%, transparent 45%),
                        linear-gradient(160deg, #060818 0%, #0d1529 40%, #0f0c29 70%, #0d1a2e 100%);
            padding: clamp(0.5rem, 2vh, 1.5rem); position: fixed; inset: 0; overflow: hidden;
            height: 100dvh; width: 100%;
            display: flex; align-items: center; justify-content: center;
        }
        .auth-wrapper::before {
            content: '';
            position: absolute; inset: 0;
            background-image:
                linear-gradient(rgba(255,255,255,0.018) 1px, transparent 1px),
                linear-gradient(90deg, rgba(255,255,255,0.018) 1px, transparent 1px);
            background-size: 60px 60px; pointer-events: none;
        }

        .auth-card {
            background: rgba(10,9,28,0.88);
            border: 1px solid rgba(99,179,237,0.12);
            border-radius: 20px;
            box-shadow: 0 0 0 1px rgba(255,255,255,0.04), 0 30px 60px rgba(0,0,0,0.6);
            max-width: 460px; width: 100%;
            max-height: 100%;
            height: fit-content;
            display: flex; flex-direction: column;
            position: relative; z-index: 1;
            animation: cardReveal 0.6s cubic-bezier(0.16,1,0.3,1);
        }

        @keyframes cardReveal {
            from { opacity: 0; transform: translateY(24px) scale(0.97); }
            to   { opacity: 1; transform: translateY(0) scale(1); }
        }

        .auth-header {
            padding: clamp(0.85rem, 3.5vh, 2.5rem) 2rem clamp(0.6rem, 2.2vh, 1.75rem); text-align: center;
            background: linear-gradient(180deg, rgba(59,130,246,0.05) 0%, transparent 100%);
            border-bottom: 1px solid rgba(99,179,237,0.08);
            flex-shrink: 0;
        }
        .auth-logo { display: flex; justify-content: center; margin-bottom: clamp(0.4rem, 1.5vh, 1rem); }
        .auth-logo img {
            width: clamp(34px, 7vh, 72px); height: clamp(34px, 7vh, 72px); border-radius: 50%;
            border: 2px solid rgba(99,179,237,0.35);
            box-shadow: 0 0 30px rgba(59,130,246,0.15), 0 8px 20px rgba(0,0,0,0.4);
        }
        .auth-title {
            font-family: 'Cinzel', serif;
            font-size: clamp(0.85rem, 2.1vh, 1.15rem); font-weight: 600;
            color: #e2eaf5; margin-top: 0.25rem;
        }
        .auth-subtitle {
            font-size: 0.8rem; color: rgba(203,213,225,0.6);
            letter-spacing: 0.5px; text-transform: uppercase;
            font-weight: 500; margin-top: 0.25rem;
        }
        .forced-badge {
            display: inline-flex; align-items: center; gap: 0.5rem;
            padding: 0.45rem 1rem; margin-top: clamp(0.4rem, 1.5vh, 1rem);
            background: linear-gradient(135deg, rgba(239,68,68,0.15), rgba(220,38,38,0.08));
            border: 1px solid rgba(239,68,68,0.3);
            border-radius: 50px; color: #fca5a5;
            font-size: 0.72rem; font-weight: 700;
            letter-spacing: 1px; text-transform: uppercase;
        }

        .auth-body {
            padding: clamp(0.85rem, 3vh, 2rem);
            overflow: hidden;
            flex: 1 1 auto;
            min-height: 0;
        }

        .auth-alert {
            display: flex; align-items: center; gap: 0.75rem;
            border-radius: 10px; font-size: 0.875rem;
            padding: 0.75rem 1rem; margin-bottom: clamp(0.6rem, 2vh, 1.25rem);
        }
        .auth-alert-danger  { background: rgba(239,68,68,0.1);  border: 1px solid rgba(239,68,68,0.3);  color: #fca5a5; }
        .auth-alert-success { background: rgba(34,197,94,0.1);  border: 1px solid rgba(34,197,94,0.3);  color: #86efac; }

        .otp-instructions {
            background: rgba(59,130,246,0.07);
            border: 1px solid rgba(59,130,246,0.18);
            border-radius: 10px; padding: clamp(0.5rem, 1.4vh, 0.7rem) 0.75rem; text-align: center;
            color: #93c5fd; font-size: 0.8rem; margin-bottom: clamp(0.6rem, 2vh, 1.1rem); line-height: 1.45;
        }
        .otp-instructions i { color: #60a5fa; margin-right: 6px; }
        .otp-instructions strong { color: #fff; }

        .otp-container {
            display: flex; justify-content: center;
            gap: 0.5rem; margin: 0 0 clamp(0.75rem, 2.5vh, 1.5rem);
        }
        .otp-input {
            width: clamp(34px, 7.5vh, 48px); height: clamp(40px, 8.5vh, 56px);
            text-align: center; font-size: clamp(1.1rem, 3vh, 1.6rem); font-weight: 700;
            color: #fff;
            background: rgba(255,255,255,0.04);
            border: 2px solid rgba(255,255,255,0.1);
            border-radius: 12px; outline: none;
            transition: all 0.2s ease; caret-color: #93c5fd;
        }
        .otp-input:focus {
            border-color: #93c5fd;
            background: rgba(59,130,246,0.08);
            box-shadow: 0 0 0 4px rgba(59,130,246,0.12);
            transform: scale(1.04);
        }
        .otp-input.filled {
            border-color: rgba(99,179,237,0.6);
            background: rgba(59,130,246,0.08);
            box-shadow: 0 0 12px rgba(59,130,246,0.15);
        }

        .auth-btn {
            display: inline-flex; align-items: center;
            justify-content: center; gap: 0.5rem;
            width: 100%; padding: clamp(0.65rem, 1.8vh, 0.9rem) 1.5rem;
            border-radius: 10px; font-size: 0.95rem; font-weight: 600;
            background: linear-gradient(135deg, #3b82f6 0%, #1d4ed8 100%);
            color: #fff; border: none; cursor: pointer;
            box-shadow: 0 4px 20px rgba(59,130,246,0.25);
            transition: all 0.25s ease; margin-top: 0;
        }
        .auth-btn:hover:not(:disabled) {
            transform: translateY(-2px);
            box-shadow: 0 8px 30px rgba(59,130,246,0.4);
            background: linear-gradient(135deg, #60a5fa 0%, #2563eb 100%);
        }
        .auth-btn:disabled { opacity: 0.5; cursor: not-allowed; }
        .auth-btn.outline {
            background: transparent; color: rgba(203,213,225,0.7);
            border: 1px solid rgba(255,255,255,0.12); box-shadow: none;
            margin-top: 0.625rem;
        }
        .auth-btn.outline:hover:not(:disabled) {
            background: rgba(255,255,255,0.05);
            border-color: rgba(255,255,255,0.3); color: #fff;
            box-shadow: none; transform: translateY(-1px);
        }

        .auth-footer { padding: clamp(0.5rem, 1.5vh, 1rem) 2rem; text-align: center;
            background: rgba(0,0,0,0.2); border-top: 1px solid rgba(255,255,255,0.04);
            flex-shrink: 0; }
        .auth-footer { color: rgba(255,255,255,0.2); font-size: 0.75rem; }

        @media (max-width: 420px) {
            .otp-input { width: clamp(30px, 7vh, 40px); height: clamp(38px, 8vh, 50px); font-size: clamp(1rem, 2.8vh, 1.4rem); }
            .otp-container { gap: 0.375rem; }
        }

        /* Very short viewports (e.g. mobile keyboard open) — hide the
           least essential elements so the OTP boxes, instructions, and
           buttons always stay fully visible without scrolling. */
        @media (max-height: 620px) {
            .auth-footer { display: none; }
            .auth-subtitle { display: none; }
        }
        @media (max-height: 480px) {
            .auth-logo { display: none; }
            .forced-badge { margin-top: 0; }
            .otp-instructions span { display: none; }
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
                <span class="forced-badge"><i class="fas fa-triangle-exclamation"></i> Verification Required</span>
            </div>

            <div class="auth-body">
                <?php if (!empty($error)): ?>
                <div class="auth-alert auth-alert-danger">
                    <i class="fas fa-circle-exclamation"></i>
                    <?php echo htmlspecialchars($error); ?>
                </div>
                <?php endif; ?>

                <?php if (!empty($success)): ?>
                <div class="auth-alert auth-alert-success">
                    <i class="fas fa-circle-check"></i>
                    <?php echo htmlspecialchars($success); ?>
                </div>
                <?php endif; ?>

                <div class="otp-instructions">
                    <i class="fas fa-envelope-open-text"></i>
                    We've sent a 6-digit verification code to:<br>
                    <strong><?php echo htmlspecialchars(maskEmailForDisplay($email)); ?></strong>
                    <br><span style="font-size:.7rem;opacity:.75;">You must verify this code before you can set a new password.</span>
                </div>

                <form method="POST" action="" id="otpForm">
                    <?= csrfTokenField() ?>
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
                    <?= csrfTokenField() ?>
                    <button type="submit" name="resend" class="auth-btn outline" <?php echo $cooldownRemaining > 0 ? 'disabled' : ''; ?>>
                        <i class="fas fa-rotate-right"></i>
                        <span id="resendLabel">
                            <?php echo $cooldownRemaining > 0 ? 'Resend in ' . $cooldownRemaining . 's' : 'Resend Code'; ?>
                        </span>
                    </button>
                </form>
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
            input.addEventListener('input', function() {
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

        // Resend cooldown countdown
        let remaining = <?php echo (int)$cooldownRemaining; ?>;
        const resendBtn   = document.querySelector('.auth-btn.outline');
        const resendLabel = document.getElementById('resendLabel');
        if (remaining > 0 && resendBtn) {
            const timer = setInterval(() => {
                remaining--;
                if (remaining <= 0) {
                    clearInterval(timer);
                    resendBtn.disabled = false;
                    resendLabel.textContent = 'Resend Code';
                } else {
                    resendLabel.textContent = 'Resend in ' + remaining + 's';
                }
            }, 1000);
        }
    </script>
</body>
</html>