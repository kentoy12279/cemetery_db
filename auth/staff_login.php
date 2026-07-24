<?php
/**
 * Staff Login
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

$pageTitle = 'Staff Login';

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = sanitize($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    
    if (empty($email) || empty($password)) {
        $error = 'Please enter email and password';
    } else {
        if (!checkLoginAttempts($email)) {
            $error = 'Too many login attempts. Please try again in 1 minutes.';
        } else {
            $user = getUserByEmail($email);
            
            if (!$user || $user['role'] !== 'staff') {
                $error = 'Invalid email or password';
                recordLoginAttempt($email, true);
            } else {
                if (!verifyPassword($password, $user['password_hash'])) {
                    $error = 'Invalid email or password';
                    recordLoginAttempt($email, true);
                } else {
                    if ($user['status'] !== 'active') {
                        if ($user['status'] === 'pending') {
                            $error = 'Your account is pending approval. Please contact administrator.';
                        } else {
                            $error = 'Your account is not active. Please contact administrator.';
                        }
                    } else {
                        $_SESSION['user_id'] = $user['id'];
                        $_SESSION['user_email'] = $user['email'];
                        $_SESSION['user_role'] = $user['role'];
                        
                        if (!empty($_POST['remember_me'])) {
                            setRememberToken($user['id']);
                        }
                        
                        logAudit($user['id'], 'staff_login', 'Staff logged in');
                        recordLoginAttempt($email, false);

                        // ── FORCE PASSWORD CHANGE CHECK ──────────────────
                        // If this account still has force_password_change = 1
                        // (fresh account or admin-triggered reset), generate
                        // and email an OTP right now, then send the staff
                        // member to the OTP verification screen. Only after
                        // that OTP is verified can they reach change_password.php,
                        // and only after that is cleared can they reach the
                        // dashboard or any other staff page.
                        if (!empty($user['force_password_change'])) {
                            $otp = generateOTP(6);
                            storeOTP($user['email'], $otp, 'staff_change_password');
                            sendOTPEmail($user['email'], $otp, 'Staff Password Change');
                            $_SESSION['cpwd_otp_last_sent'] = time();
                            unset($_SESSION['pwd_otp_verified'], $_SESSION['pwd_otp_verified_at']);

                            header('Location: ../auth/staff_verify_otp.php?forced=1');
                        } else {
                            header('Location: ../staff/dashboard.php');
                        }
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
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title><?php echo $pageTitle; ?> - <?php echo SITE_NAME; ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@400;600;700&family=Inter:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link href="../assets/css/style.css" rel="stylesheet">
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        html, body { height: 100%; overflow: hidden; }
        body { font-family: 'Inter', sans-serif; background: #040a18; color: #fff; }

        .auth-page-wrapper {
            height: 100dvh; display: flex; align-items: center; justify-content: center;
            position: fixed; inset: 0; padding: clamp(0.5rem, 2vh, 2rem) 1rem; overflow: hidden;
            background:
                radial-gradient(ellipse 70% 60% at 85% 30%, rgba(30,58,138,0.6) 0%, transparent 55%),
                radial-gradient(ellipse 60% 70% at 15% 70%, rgba(59,130,246,0.1) 0%, transparent 50%),
                radial-gradient(ellipse 50% 50% at 50% 100%, rgba(15,23,42,0.8) 0%, transparent 60%),
                linear-gradient(150deg, #040a18 0%, #060f2a 40%, #071220 65%, #04111f 100%);
        }
        .bg-particles { position: fixed; inset: 0; pointer-events: none; z-index: 0; }
        .bg-particles::before { content: ''; position: absolute; inset: 0; background-image: radial-gradient(1px 1px at 25% 35%, rgba(147,197,253,0.3) 0%, transparent 100%), radial-gradient(1.5px 1.5px at 75% 15%, rgba(255,255,255,0.2) 0%, transparent 100%), radial-gradient(1px 1px at 45% 65%, rgba(59,130,246,0.25) 0%, transparent 100%), radial-gradient(1px 1px at 65% 45%, rgba(255,255,255,0.15) 0%, transparent 100%), radial-gradient(1.5px 1.5px at 90% 80%, rgba(147,197,253,0.2) 0%, transparent 100%); animation: twinkle 7s ease-in-out infinite alternate; }
        @keyframes twinkle { 0% { opacity: 0.4; } 100% { opacity: 1; } }
        .auth-grid-overlay { position: fixed; inset: 0; pointer-events: none; z-index: 0; background-image: linear-gradient(rgba(59,130,246,0.03) 1px, transparent 1px), linear-gradient(90deg, rgba(59,130,246,0.03) 1px, transparent 1px); background-size: 72px 72px; mask-image: radial-gradient(ellipse 80% 80% at 50% 50%, black 40%, transparent 100%); }
        .orb { position: fixed; border-radius: 50%; pointer-events: none; z-index: 0; filter: blur(80px); opacity: 0.3; }
        .orb-1 { width: 500px; height: 500px; background: radial-gradient(circle, rgba(59,130,246,0.35) 0%, transparent 70%); top: -100px; right: -100px; animation: orbFloat 14s ease-in-out infinite alternate; }
        .orb-2 { width: 350px; height: 350px; background: radial-gradient(circle, rgba(99,102,241,0.3) 0%, transparent 70%); bottom: -80px; left: -60px; animation: orbFloat 18s ease-in-out infinite alternate-reverse; }
        @keyframes orbFloat { 0% { transform: translate(0,0) scale(1); } 100% { transform: translate(25px,15px) scale(1.1); } }

        .auth-card {
            position: relative; z-index: 1; width: 100%; max-width: 480px;
            max-height: 100%; height: fit-content; display: flex; flex-direction: column;
            background: rgba(4,10,24,0.85); backdrop-filter: blur(24px); -webkit-backdrop-filter: blur(24px);
            border: 1px solid rgba(59,130,246,0.18); border-radius: 24px;
            box-shadow: 0 0 0 1px rgba(255,255,255,0.04) inset, 0 40px 80px rgba(0,0,0,0.7), 0 0 80px rgba(59,130,246,0.06);
            animation: cardReveal 0.7s cubic-bezier(0.16,1,0.3,1) both;
        }
        .auth-card::before { content: ''; position: absolute; top: 0; left: 10%; right: 10%; height: 1px; background: linear-gradient(90deg, transparent, rgba(99,179,237,0.5), transparent); }
        @keyframes cardReveal { from { opacity: 0; transform: translateY(32px) scale(0.96); } to { opacity: 1; transform: translateY(0) scale(1); } }

        .auth-header { padding: clamp(0.75rem, 3.5vh, 2.75rem) 2.25rem clamp(0.6rem, 2.5vh, 2rem); text-align: center; background: linear-gradient(180deg, rgba(59,130,246,0.06) 0%, transparent 100%); border-bottom: 1px solid rgba(255,255,255,0.05); flex-shrink: 0; }
        .auth-logo { display: flex; justify-content: center; margin-bottom: clamp(0.4rem, 1.5vh, 1.25rem); }
        .auth-logo-ring { position: relative; display: inline-flex; align-items: center; justify-content: center; }
        .auth-logo-ring::before { content: ''; position: absolute; inset: -6px; border-radius: 50%; background: conic-gradient(from 0deg, rgba(99,179,237,0.6), rgba(59,130,246,0.1), rgba(99,179,237,0.6)); animation: spinRing 8s linear infinite; mask: radial-gradient(farthest-side, transparent calc(100% - 2px), black calc(100% - 2px)); }
        @keyframes spinRing { to { transform: rotate(360deg); } }
        .auth-logo img { width: clamp(36px, 8vh, 80px); height: clamp(36px, 8vh, 80px); border-radius: 50%; border: 2px solid rgba(99,179,237,0.4); box-shadow: 0 0 0 6px rgba(59,130,246,0.06), 0 0 40px rgba(59,130,246,0.2), 0 10px 30px rgba(0,0,0,0.5); position: relative; z-index: 1; }
        .auth-title { font-family: 'Cinzel', serif; font-size: clamp(0.85rem, 2.2vh, 1.1rem); font-weight: 700; color: #dbeafe; letter-spacing: 0.5px; line-height: 1.45; margin-bottom: 0.3rem; }
        .auth-subtitle { font-size: 0.75rem; color: rgba(203,213,225,0.5); letter-spacing: 1.5px; text-transform: uppercase; font-weight: 500; }
        .staff-badge { display: inline-flex; align-items: center; gap: 0.45rem; margin-top: clamp(0.4rem, 1.5vh, 1rem); padding: 0.5rem 1.1rem; background: linear-gradient(135deg, rgba(59,130,246,0.15), rgba(37,99,235,0.08)); border: 1px solid rgba(59,130,246,0.3); border-radius: 50px; color: #93c5fd; font-size: 0.72rem; font-weight: 700; letter-spacing: 1.5px; text-transform: uppercase; box-shadow: 0 0 20px rgba(59,130,246,0.08); }

        .auth-body { padding: clamp(0.85rem, 3vh, 2.25rem) 2.25rem; overflow: hidden; flex: 1 1 auto; min-height: 0; }

        .auth-alert { display: flex; align-items: flex-start; gap: 0.75rem; padding: 0.85rem 1.1rem; border-radius: 12px; font-size: 0.875rem; line-height: 1.5; margin-bottom: clamp(0.6rem, 2vh, 1.5rem); animation: alertSlide 0.35s ease-out; }
        @keyframes alertSlide { from { opacity: 0; transform: translateY(-8px); } to { opacity: 1; transform: translateY(0); } }
        .auth-alert-danger { background: rgba(239,68,68,0.1); border: 1px solid rgba(239,68,68,0.3); color: #fca5a5; }
        .auth-alert-danger i { color: #f87171; flex-shrink: 0; margin-top: 1px; }

        .auth-form { display: flex; flex-direction: column; gap: clamp(0.6rem, 2vh, 1.25rem); }
        .form-group { display: flex; flex-direction: column; }
        .form-label { display: flex; align-items: center; gap: 0.4rem; font-size: 0.72rem; font-weight: 700; letter-spacing: 1px; text-transform: uppercase; color: rgba(203,213,225,0.65); margin-bottom: 0.4rem; }
        .form-label i { color: rgba(147,197,253,0.7); font-size: 0.7rem; }

        .input-group { position: relative; display: flex; align-items: center; }
        .input-group-icon { position: absolute; left: 1rem; top: 50%; transform: translateY(-50%); color: rgba(255,255,255,0.28); font-size: 0.85rem; pointer-events: none; z-index: 2; transition: color 0.25s, transform 0.25s; }
        .input-group:focus-within .input-group-icon { color: #93c5fd; transform: translateY(-50%) scale(1.1); }

        .form-input { width: 100%; padding: clamp(0.6rem, 1.8vh, 0.875rem) 3rem clamp(0.6rem, 1.8vh, 0.875rem) 2.75rem; border-radius: 12px; background: rgba(255,255,255,0.04); border: 1px solid rgba(255,255,255,0.08); color: #fff; font-size: 0.95rem; font-family: 'Inter', sans-serif; transition: all 0.25s ease; outline: none; }
        .form-input:focus { background: rgba(59,130,246,0.06); border-color: rgba(59,130,246,0.5); box-shadow: 0 0 0 4px rgba(59,130,246,0.08), 0 2px 12px rgba(59,130,246,0.1); }
        .form-input:hover:not(:focus) { background: rgba(255,255,255,0.06); border-color: rgba(255,255,255,0.12); }
        .form-input::placeholder { color: rgba(255,255,255,0.22); }
        .form-input:-webkit-autofill { -webkit-box-shadow: 0 0 0 1000px rgba(4,10,24,0.9) inset; -webkit-text-fill-color: #fff; }

        .input-group-toggle { position: absolute; right: 0; top: 0; height: 100%; width: 3rem; display: flex; align-items: center; justify-content: center; background: none; border: none; color: rgba(255,255,255,0.3); cursor: pointer; z-index: 2; transition: color 0.2s; border-radius: 0 12px 12px 0; }
        .input-group-toggle:hover { color: #93c5fd; }
        .input-group-toggle i { font-size: 0.85rem; pointer-events: none; }

        .btn-gold { width: 100%; display: flex; align-items: center; justify-content: center; gap: 0.6rem; padding: clamp(0.7rem, 2vh, 0.975rem) 1.5rem; border-radius: 12px; font-size: 0.95rem; font-weight: 700; font-family: 'Inter', sans-serif; background: linear-gradient(135deg, #3b82f6 0%, #2563eb 50%, #1d4ed8 100%); color: #fff; border: none; cursor: pointer; box-shadow: 0 4px 24px rgba(59,130,246,0.35); transition: all 0.25s ease; position: relative; overflow: hidden; margin-top: 0.25rem; }
        .btn-gold::before { content: ''; position: absolute; top: 0; left: -100%; width: 100%; height: 100%; background: linear-gradient(90deg, transparent, rgba(255,255,255,0.12), transparent); transition: left 0.5s; }
        .btn-gold:hover { transform: translateY(-2px); box-shadow: 0 8px 32px rgba(59,130,246,0.5); background: linear-gradient(135deg, #60a5fa 0%, #3b82f6 50%, #2563eb 100%); }
        .btn-gold:hover::before { left: 100%; }
        .btn-gold:active { transform: translateY(0); }

        .auth-extras { margin-top: clamp(0.6rem, 2vh, 1.5rem); text-align: center; font-size: 0.875rem; color: rgba(203,213,225,0.45); }
        .btn-link { color: #93c5fd; font-weight: 600; text-decoration: none; transition: color 0.2s; }
        .btn-link:hover { color: #bfdbfe; text-decoration: underline; }

        .auth-divider { margin: clamp(0.6rem, 2vh, 1.5rem) 0; height: 1px; background: linear-gradient(90deg, transparent, rgba(99,179,237,0.12), transparent); }

        .back-to-home-btn { display: flex; align-items: center; justify-content: center; gap: 0.6rem; padding: clamp(0.55rem, 1.8vh, 0.8rem) 1.5rem; border-radius: 12px; font-size: 0.875rem; font-weight: 500; color: rgba(203,213,225,0.45); background: transparent; border: 1px solid rgba(255,255,255,0.08); text-decoration: none; transition: all 0.25s ease; width: 100%; }
        .back-to-home-btn:hover { color: #fff; background: rgba(255,255,255,0.05); border-color: rgba(255,255,255,0.18); }
        .back-to-home-btn i { transition: transform 0.25s; }
        .back-to-home-btn:hover i { transform: translateX(-3px); }

        .auth-footer { padding: clamp(0.5rem, 1.5vh, 1.1rem) 2.25rem; text-align: center; border-top: 1px solid rgba(255,255,255,0.04); background: rgba(0,0,0,0.15); border-radius: 0 0 24px 24px; flex-shrink: 0; }
        .auth-footer, .auth-footer p { font-size: 0.72rem; color: rgba(255,255,255,0.18); }

        /* Very short viewports (e.g. mobile keyboard open) — hide the
           least essential elements outright so the email/password fields
           and sign-in button always stay fully visible without scrolling. */
        @media (max-height: 620px) {
            .auth-footer { display: none; }
            .auth-subtitle { display: none; }
        }
        @media (max-height: 500px) {
            .auth-logo { display: none; }
            .staff-badge { margin-top: 0; }
            .auth-divider { display: none; }
            .back-to-home-btn { display: none; }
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
                <span class="staff-badge"><i class="fas fa-id-badge"></i> Staff Portal</span>
            </div>

            <div class="auth-body">
                <?php if (!empty($error)): ?>
                <div class="auth-alert auth-alert-danger">
                    <i class="fas fa-circle-exclamation"></i>
                    <span><?php echo $error; ?></span>
                </div>
                <?php endif; ?>

                <form class="auth-form" method="POST" action="">
                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-envelope"></i> Email Address</label>
                        <div class="input-group">
                            <i class="input-group-icon fas fa-envelope"></i>
                            <input class="form-input" type="email" name="email" placeholder="staff@example.com" required
                                   value="<?php echo htmlspecialchars($_POST['email'] ?? ''); ?>" autocomplete="email">
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-lock"></i> Password</label>
                        <div class="input-group">
                            <i class="input-group-icon fas fa-lock"></i>
                            <input class="form-input" type="password" name="password" placeholder="Enter your password" required id="password" autocomplete="current-password">
                            <button type="button" class="input-group-toggle" onclick="togglePassword('password','eye-password')" aria-label="Toggle password visibility">
                                <i class="fas fa-eye" id="eye-password"></i>
                            </button>
                        </div>
                    </div>

                    <button type="submit" class="btn-gold">
                        <i class="fas fa-arrow-right-to-bracket"></i>
                        Sign In to Staff
                    </button>
                </form>

                <div class="auth-extras">
                    <p>Don't have an account? <a href="staff_register.php" class="btn-link">Register as Staff</a></p>
                </div>

                <div class="auth-divider"></div>

                <a href="../index.php" class="back-to-home-btn">
                    <i class="fas fa-arrow-left"></i>
                    Back to Home
                </a>
            </div>

            <div class="auth-footer">
                &copy; 2026 LGU Cemetery System &mdash; All rights reserved.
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