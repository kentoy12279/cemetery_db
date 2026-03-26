<?php
/**
 * Staff Registration - Step 2: Verify OTP
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

$pageTitle = 'Verify OTP';

$error = '';
$success = '';

// Resend OTP attempt tracking
$otpResendAttempts = $_SESSION['staff_otp_resend_attempts'] ?? 0;
$maxOtpResendAttempts = OTP_MAX_RESEND_ATTEMPTS;

// Redirect if not in registration flow
if (!isset($_SESSION['staff_registration_email']) || !isset($_SESSION['staff_registration_step']) || $_SESSION['staff_registration_step'] !== 2) {
    header('Location: staff_register.php');
    exit;
}

$email = $_SESSION['staff_registration_email'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['resend'])) {
    $otp = sanitize($_POST['otp'] ?? '');
    
    if (empty($otp)) {
        $error = 'Please enter the OTP';
    } elseif (strlen($otp) !== 6) {
        $error = 'OTP must be 6 digits';
    } else {
        if (verifyOTP($email, $otp, 'staff_register')) {
            unset($_SESSION['staff_otp_resend_attempts']);
            $_SESSION['staff_registration_step'] = 3;
            header('Location: staff_create_account.php');
            exit;
        } else {
            $error = 'Invalid or expired OTP. Please try again.';
        }
    }
}

// Resend OTP
if (isset($_POST['resend'])) {
    if ($otpResendAttempts >= $maxOtpResendAttempts) {
        $error = 'Maximum resend attempts reached. Please try again later.';
    } else {
        $otp = generateOTP();
        storeOTP($email, $otp, 'staff_register');
        
        if (sendOTPEmail($email, $otp, 'Staff Registration')) {
            $otpResendAttempts++;
            $_SESSION['staff_otp_resend_attempts'] = $otpResendAttempts;
            $remaining = $maxOtpResendAttempts - $otpResendAttempts;
            $success = 'A new OTP has been sent to your email. (' . $remaining . ' resend(s) left)';
        } else {
            $error = 'Failed to resend OTP. Please try again.';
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
    <div class="auth-wrapper">
        <div class="auth-card">
            <div class="auth-header">
                <div class="auth-logo">
                    <img src="../assets/oton.png" alt="Logo">
                </div>
                <h1 class="auth-title">Cemetery Records & Payment<br>Monitoring System</h1>
                <p class="auth-subtitle">LGU: Bayan ng Oton, Lalawigan ng Iloilo</p>
                <span class="auth-role-badge"><i class="fas fa-envelope-check"></i> Verify Your Email</span>
            </div>
            
            <div class="auth-body">
                <?php if (!empty($error)): ?>
                <div class="auth-alert danger">
                    <i class="fas fa-exclamation-triangle"></i>
                    <?php echo $error; ?>
                </div>
                <?php endif; ?>
                
                <?php if (!empty($success)): ?>
                <div class="auth-alert success">
                    <i class="fas fa-check-circle"></i>
                    <?php echo $success; ?>
                </div>
                <?php endif; ?>
                
                <div class="otp-instructions">
                    <i class="fas fa-envelope-check" style="margin-right: 8px;"></i>
                    We've sent a 6-digit verification code to:<br>
                    <strong><?php echo htmlspecialchars($email); ?></strong>
                </div>
                
                <form method="POST" action="" id="otpForm">
                    <div class="otp-container">
                        <input type="text" class="otp-input" id="otp1" maxlength="1" pattern="[0-9]" autocomplete="off">
                        <input type="text" class="otp-input" id="otp2" maxlength="1" pattern="[0-9]" autocomplete="off">
                        <input type="text" class="otp-input" id="otp3" maxlength="1" pattern="[0-9]" autocomplete="off">
                        <input type="text" class="otp-input" id="otp4" maxlength="1" pattern="[0-9]" autocomplete="off">
                        <input type="text" class="otp-input" id="otp5" maxlength="1" pattern="[0-9]" autocomplete="off">
                        <input type="text" class="otp-input" id="otp6" maxlength="1" pattern="[0-9]" autocomplete="off">
                    </div>
                    
                    <input type="hidden" name="otp" id="otp">
                    
                    <button type="submit" class="auth-btn">
                        <i class="fas fa-check-circle"></i>
                        Verify & Continue
                    </button>
                </form>
                
                <form method="POST" action="" style="margin-top: 15px;">
                    <button type="submit" name="resend" class="auth-btn outline">
                        <i class="fas fa-redo"></i>
                        Resend Code
                    </button>
                </form>
                
                <div style="text-align: center;">
                    <a href="staff_register.php" class="back-link">
                        <i class="fas fa-arrow-left"></i>
                        Change email address
                    </a>
                </div>
            </div>
            
            <div class="auth-footer">
                &copy; 2026 LGU Cemetery System. All rights reserved.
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
                        if (i < otpInputs.length - 1) {
                            otpInputs[i + 1].focus();
                        }
                    }
                });
                
                updateOTP();
            });
        });
        
        function updateOTP() {
            let otp = '';
            otpInputs.forEach(input => {
                otp += input.value;
            });
            otpHidden.value = otp;
            
            otpInputs.forEach(input => {
                if (input.value) {
                    input.classList.add('filled');
                } else {
                    input.classList.remove('filled');
                }
            });
        }
    </script>
</body>
</html>
