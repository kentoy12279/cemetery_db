<?php
/**
 * Staff — Set New Password (After OTP Verification)
 * Cemetery Records and Payment Management System
 *
 * Reached only after verify_password_otp.php has confirmed the OTP and
 * set $_SESSION['pwd_otp_verified'] = true. If that flag isn't present,
 * the staff member is bounced back to the OTP screen — there is no way
 * to set a new password without having verified the code first.
 *
 * On success: password_hash updated, force_password_change cleared,
 * audit logged, session verification flag cleared, redirected to dashboard.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireStaff();

global $db;

$currentUser = getCurrentUser();
if (!$currentUser) {
    header('Location: ../auth/staff_login.php');
    exit;
}

// ── OTP VERIFICATION GUARD ──────────────────────────────────────────────
// Must have passed verify_password_otp.php in this session, and that
// verification must still be fresh (15 minute window) before this page
// will accept a new password.
const OTP_VERIFICATION_WINDOW = 900; // 15 minutes

$verifiedAt = $_SESSION['pwd_otp_verified_at'] ?? 0;
$isVerified = !empty($_SESSION['pwd_otp_verified']) && (time() - $verifiedAt) <= OTP_VERIFICATION_WINDOW;

if (!$isVerified) {
    unset($_SESSION['pwd_otp_verified'], $_SESSION['pwd_otp_verified_at']);
   header('Location: ../auth/staff_verify_otp.php?forced=1'); 
    exit;
}

$forced  = !empty($_GET['forced']) || !empty($currentUser['force_password_change']);
$error   = '';
$success = '';

// ── Handle password change ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCsrfToken();

    $newPassword     = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if (empty($newPassword) || empty($confirmPassword)) {
        $error = 'Please fill in both password fields.';
    } elseif ($newPassword !== $confirmPassword) {
        $error = 'New password and confirmation do not match.';
    } elseif (!validatePassword($newPassword)) {
        $error = 'Password must be at least 8 characters and include an uppercase letter, a lowercase letter, a number, and a special character.';
    } else {
        $newHash = hashPassword($newPassword);
        $db->query("UPDATE users SET password_hash = :hash, force_password_change = 0 WHERE id = :id");
        $db->bind(':hash', $newHash);
        $db->bind(':id', (int)$currentUser['id']);

        if ($db->execute()) {
            logAudit($currentUser['id'], 'staff_change_password', 'Staff changed their password after OTP verification');
            unset($_SESSION['pwd_otp_verified'], $_SESSION['pwd_otp_verified_at'], $_SESSION['cpwd_otp_last_sent']);
            setFlashMessage('success', 'Your password has been changed successfully.');
            header('Location: ../staff/dashboard.php');
            exit;
        } else {
            $error = 'Failed to update password. Please try again.';
        }
    }
}

function maskEmailForDisplay(string $email): string {
    if (strpos($email, '@') === false) return $email;
    [$local, $domain] = explode('@', $email, 2);
    $visible = mb_substr($local, 0, 1);
    return $visible . str_repeat('*', max(3, mb_strlen($local) - 1)) . '@' . $domain;
}

$pageTitle = 'Set New Password';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($pageTitle); ?> - <?php echo defined('SITE_NAME') ? SITE_NAME : 'Cemetery System'; ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@400;600;700&family=Inter:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link href="../assets/css/style.css" rel="stylesheet">
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Inter', sans-serif; min-height: 100vh; background: #040a18; color: #fff; overflow-x: hidden; }

        .auth-page-wrapper {
            min-height: 100vh; display: flex; align-items: center; justify-content: center;
            position: relative; padding: 2rem 1rem;
            background:
                radial-gradient(ellipse 70% 60% at 85% 30%, rgba(30,58,138,0.6) 0%, transparent 55%),
                radial-gradient(ellipse 60% 70% at 15% 70%, rgba(59,130,246,0.1) 0%, transparent 50%),
                radial-gradient(ellipse 50% 50% at 50% 100%, rgba(15,23,42,0.8) 0%, transparent 60%),
                linear-gradient(150deg, #040a18 0%, #060f2a 40%, #071220 65%, #04111f 100%);
        }
        .orb { position: fixed; border-radius: 50%; pointer-events: none; z-index: 0; filter: blur(80px); opacity: 0.3; }
        .orb-1 { width: 500px; height: 500px; background: radial-gradient(circle, rgba(59,130,246,0.35) 0%, transparent 70%); top: -100px; right: -100px; animation: orbFloat 14s ease-in-out infinite alternate; }
        .orb-2 { width: 350px; height: 350px; background: radial-gradient(circle, rgba(99,102,241,0.3) 0%, transparent 70%); bottom: -80px; left: -60px; animation: orbFloat 18s ease-in-out infinite alternate-reverse; }
        @keyframes orbFloat { 0% { transform: translate(0,0) scale(1); } 100% { transform: translate(25px,15px) scale(1.1); } }

        .auth-card {
            position: relative; z-index: 1; width: 100%; max-width: 480px;
            background: rgba(4,10,24,0.85); backdrop-filter: blur(24px); -webkit-backdrop-filter: blur(24px);
            border: 1px solid rgba(59,130,246,0.18); border-radius: 24px;
            box-shadow: 0 0 0 1px rgba(255,255,255,0.04) inset, 0 40px 80px rgba(0,0,0,0.7), 0 0 80px rgba(59,130,246,0.06);
            animation: cardReveal 0.7s cubic-bezier(0.16,1,0.3,1) both;
        }
        .auth-card::before { content: ''; position: absolute; top: 0; left: 10%; right: 10%; height: 1px; background: linear-gradient(90deg, transparent, rgba(99,179,237,0.5), transparent); }
        @keyframes cardReveal { from { opacity: 0; transform: translateY(32px) scale(0.96); } to { opacity: 1; transform: translateY(0) scale(1); } }

        .auth-header { padding: 2.25rem 2.25rem 1.5rem; text-align: center; background: linear-gradient(180deg, rgba(59,130,246,0.06) 0%, transparent 100%); border-bottom: 1px solid rgba(255,255,255,0.05); }
        .auth-header i.big-icon { font-size: 2.2rem; color: #6ee7b7; margin-bottom: .75rem; display: block; }
        .auth-title { font-family: 'Cinzel', serif; font-size: 1.05rem; font-weight: 700; color: #dbeafe; letter-spacing: 0.5px; line-height: 1.45; margin-bottom: 0.3rem; }
        .auth-subtitle { font-size: 0.75rem; color: rgba(203,213,225,0.5); }
        .verified-badge { display: inline-flex; align-items: center; gap: 0.45rem; margin-top: 1rem; padding: 0.5rem 1.1rem; background: linear-gradient(135deg, rgba(16,185,129,0.15), rgba(5,150,105,0.08)); border: 1px solid rgba(16,185,129,0.3); border-radius: 50px; color: #6ee7b7; font-size: 0.7rem; font-weight: 700; letter-spacing: 1px; text-transform: uppercase; }

        .auth-body { padding: 2rem 2.25rem; }

        .auth-alert { display: flex; align-items: flex-start; gap: 0.75rem; padding: 1rem 1.1rem; border-radius: 12px; font-size: 0.85rem; line-height: 1.5; margin-bottom: 1.25rem; animation: alertSlide 0.35s ease-out; }
        @keyframes alertSlide { from { opacity: 0; transform: translateY(-8px); } to { opacity: 1; transform: translateY(0); } }
        .auth-alert-danger  { background: rgba(239,68,68,0.1);  border: 1px solid rgba(239,68,68,0.3);  color: #fca5a5; }
        .auth-alert i { flex-shrink: 0; margin-top: 1px; }

        .auth-form { display: flex; flex-direction: column; gap: 1.15rem; }
        .form-group { display: flex; flex-direction: column; }
        .form-label { display: flex; align-items: center; gap: 0.4rem; font-size: 0.72rem; font-weight: 700; letter-spacing: 1px; text-transform: uppercase; color: rgba(203,213,225,0.65); margin-bottom: 0.5rem; }
        .form-label i { color: rgba(147,197,253,0.7); font-size: 0.7rem; }

        .input-group { position: relative; display: flex; align-items: center; }
        .input-group-icon { position: absolute; left: 1rem; top: 50%; transform: translateY(-50%); color: rgba(255,255,255,0.28); font-size: 0.85rem; pointer-events: none; z-index: 2; }
        .input-group:focus-within .input-group-icon { color: #93c5fd; }

        .form-input { width: 100%; padding: 0.8rem 3rem 0.8rem 2.75rem; border-radius: 12px; background: rgba(255,255,255,0.04); border: 1px solid rgba(255,255,255,0.08); color: #fff; font-size: 0.92rem; font-family: 'Inter', sans-serif; transition: all 0.25s ease; outline: none; }
        .form-input:focus { background: rgba(59,130,246,0.06); border-color: rgba(59,130,246,0.5); box-shadow: 0 0 0 4px rgba(59,130,246,0.08); }
        .form-input::placeholder { color: rgba(255,255,255,0.22); }

        .input-group-toggle { position: absolute; right: 0; top: 0; height: 100%; width: 3rem; display: flex; align-items: center; justify-content: center; background: none; border: none; color: rgba(255,255,255,0.3); cursor: pointer; z-index: 2; }
        .input-group-toggle:hover { color: #93c5fd; }

        .btn-gold { width: 100%; display: flex; align-items: center; justify-content: center; gap: 0.6rem; padding: 0.95rem 1.5rem; border-radius: 12px; font-size: 0.92rem; font-weight: 700; font-family: 'Inter', sans-serif; background: linear-gradient(135deg, #3b82f6 0%, #2563eb 50%, #1d4ed8 100%); color: #fff; border: none; cursor: pointer; box-shadow: 0 4px 24px rgba(59,130,246,0.35); transition: all 0.25s ease; }
        .btn-gold:hover { transform: translateY(-2px); box-shadow: 0 8px 32px rgba(59,130,246,0.5); }

        .pw-hint { font-size: 0.72rem; color: rgba(203,213,225,0.4); margin-top: .35rem; line-height: 1.4; }

        .auth-footer { padding: 1rem 2.25rem; text-align: center; border-top: 1px solid rgba(255,255,255,0.04); background: rgba(0,0,0,0.15); border-radius: 0 0 24px 24px; }
        .auth-footer p { font-size: 0.72rem; color: rgba(255,255,255,0.18); }
    </style>
</head>
<body>
    <div class="orb orb-1"></div>
    <div class="orb orb-2"></div>

    <div class="auth-page-wrapper">
        <div class="auth-card">
            <div class="auth-header">
                <i class="fas fa-shield-halved big-icon"></i>
                <h1 class="auth-title">
                    <?php echo $forced ? 'You Must Set a New Password' : 'Set a New Password'; ?>
                </h1>
                <p class="auth-subtitle">LGU &mdash; Bayan ng Oton, Iloilo</p>
                <span class="verified-badge"><i class="fas fa-check-circle"></i> OTP Verified</span>
            </div>

            <div class="auth-body">
                <?php if ($error): ?>
                <div class="auth-alert auth-alert-danger">
                    <i class="fas fa-circle-exclamation"></i>
                    <span><?php echo htmlspecialchars($error); ?></span>
                </div>
                <?php endif; ?>

                <form class="auth-form" method="POST" action="">
                    <?= csrfTokenField() ?>

                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-lock"></i> New Password</label>
                        <div class="input-group">
                            <i class="input-group-icon fas fa-lock"></i>
                            <input class="form-input" type="password" name="new_password" id="new_password" placeholder="Enter new password" required autocomplete="new-password">
                            <button type="button" class="input-group-toggle" onclick="togglePassword('new_password','eye-new')">
                                <i class="fas fa-eye" id="eye-new"></i>
                            </button>
                        </div>
                        <div class="pw-hint">Min 8 characters, with an uppercase, lowercase, number, and special character.</div>
                    </div>

                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-lock"></i> Confirm New Password</label>
                        <div class="input-group">
                            <i class="input-group-icon fas fa-lock"></i>
                            <input class="form-input" type="password" name="confirm_password" id="confirm_password" placeholder="Re-enter new password" required autocomplete="new-password">
                            <button type="button" class="input-group-toggle" onclick="togglePassword('confirm_password','eye-confirm')">
                                <i class="fas fa-eye" id="eye-confirm"></i>
                            </button>
                        </div>
                    </div>

                    <button type="submit" class="btn-gold">
                        <i class="fas fa-check"></i>
                        Save New Password
                    </button>
                </form>
            </div>

            <div class="auth-footer">
                <p>&copy; 2026 LGU Cemetery System &mdash; All rights reserved.</p>
            </div>
        </div>
    </div>

    <script>
        function togglePassword(inputId, eyeId) {
            const input = document.getElementById(inputId);
            const eye   = document.getElementById(eyeId);
            if (!input || !eye) return;
            input.type = input.type === 'password' ? 'text' : 'password';
            eye.classList.toggle('fa-eye'); eye.classList.toggle('fa-eye-slash');
        }
    </script>
</body>
</html>