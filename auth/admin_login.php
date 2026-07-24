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

// Redirect if already logged in as admin
if (isLoggedIn() && isAdmin()) {
    header('Location: ../admin/dashboard.php');
    exit;
}

// Redirect if logged in as staff
if (isLoggedIn() && isStaff()) {
    header('Location: ../staff/dashboard.php');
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
    } elseif (!validateEmail($email)) {
        $error = 'Please enter a valid email address';
    } else {
        if (!checkLoginAttempts($email)) {
            $error = 'Too many login attempts. Account locked for 1 minutes.';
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
                        // Successful login - create persistent admin session
                        $_SESSION['user_id'] = $user['id'];
                        $_SESSION['user_email'] = $user['email'];
                        $_SESSION['user_role'] = $user['role'];
                        $_SESSION['user_status'] = $user['status'];
                        $_SESSION['last_activity'] = time();
                        
                        // Set very long session lifetime - Admin stays logged in
                        ini_set('session.gc_maxlifetime', 86400 * 365); // 1 year
                        session_set_cookie_params(['lifetime' => 86400 * 365]);
                        
                        logAudit($user['id'], 'admin_login', 'Admin logged in');
                        recordLoginAttempt($email, false);
                        
                        // Redirect to admin dashboard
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
    <link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@400;600;700&family=Inter:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link href="../assets/css/style.css" rel="stylesheet">
    <style>
        /* ── Reset & Base ── */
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

        /* ── Page Wrapper ── */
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

        /* Animated background particles */
        .bg-particles {
            position: fixed;
            inset: 0;
            pointer-events: none;
            z-index: 0;
            overflow: hidden;
        }
        .bg-particles::before {
            content: '';
            position: absolute;
            inset: 0;
            background-image:
                radial-gradient(1px 1px at 20% 30%, rgba(250,204,21,0.25) 0%, transparent 100%),
                radial-gradient(1px 1px at 80% 10%, rgba(255,255,255,0.2) 0%, transparent 100%),
                radial-gradient(1.5px 1.5px at 40% 70%, rgba(250,204,21,0.2) 0%, transparent 100%),
                radial-gradient(1px 1px at 70% 50%, rgba(255,255,255,0.15) 0%, transparent 100%),
                radial-gradient(1px 1px at 10% 80%, rgba(250,204,21,0.15) 0%, transparent 100%),
                radial-gradient(1.5px 1.5px at 55% 25%, rgba(255,255,255,0.2) 0%, transparent 100%),
                radial-gradient(1px 1px at 90% 75%, rgba(250,204,21,0.2) 0%, transparent 100%),
                radial-gradient(1px 1px at 30% 55%, rgba(255,255,255,0.12) 0%, transparent 100%);
            animation: twinkle 6s ease-in-out infinite alternate;
        }
        @keyframes twinkle {
            0%   { opacity: 0.4; }
            100% { opacity: 1; }
        }

        /* Subtle grid */
        .auth-grid-overlay {
            position: fixed;
            inset: 0;
            pointer-events: none;
            z-index: 0;
            background-image:
                linear-gradient(rgba(250,204,21,0.025) 1px, transparent 1px),
                linear-gradient(90deg, rgba(250,204,21,0.025) 1px, transparent 1px);
            background-size: 72px 72px;
            mask-image: radial-gradient(ellipse 80% 80% at 50% 50%, black 40%, transparent 100%);
        }

        /* Glowing orbs */
        .orb {
            position: fixed;
            border-radius: 50%;
            pointer-events: none;
            z-index: 0;
            filter: blur(80px);
            opacity: 0.35;
        }
        .orb-1 {
            width: 500px; height: 500px;
            background: radial-gradient(circle, rgba(250,204,21,0.3) 0%, transparent 70%);
            top: -150px; left: -100px;
            animation: orbFloat 12s ease-in-out infinite alternate;
        }
        .orb-2 {
            width: 400px; height: 400px;
            background: radial-gradient(circle, rgba(99,102,241,0.4) 0%, transparent 70%);
            bottom: -100px; right: -80px;
            animation: orbFloat 15s ease-in-out infinite alternate-reverse;
        }
        @keyframes orbFloat {
            0%   { transform: translate(0, 0) scale(1); }
            100% { transform: translate(30px, 20px) scale(1.1); }
        }

        /* ── Auth Card ── */
        .auth-card {
            position: relative;
            z-index: 1;
            width: 100%;
            max-width: 460px;
            max-height: 96vh;
            overflow-y: auto;
            background: rgba(8, 7, 24, 0.82);
            backdrop-filter: blur(24px);
            -webkit-backdrop-filter: blur(24px);
            border: 1px solid rgba(250,204,21,0.15);
            border-radius: 20px;
            box-shadow:
                0 0 0 1px rgba(255,255,255,0.04) inset,
                0 40px 80px rgba(0,0,0,0.7),
                0 0 100px rgba(250,204,21,0.05);
            animation: cardReveal 0.7s cubic-bezier(0.16, 1, 0.3, 1) both;
        }
        .auth-card::-webkit-scrollbar { width: 0; height: 0; }
        @keyframes cardReveal {
            from { opacity: 0; transform: translateY(32px) scale(0.96); }
            to   { opacity: 1; transform: translateY(0) scale(1); }
        }

        /* Top accent line */
        .auth-card::before {
            content: '';
            position: absolute;
            top: 0; left: 10%; right: 10%;
            height: 1px;
            background: linear-gradient(90deg, transparent, rgba(250,204,21,0.6), transparent);
            border-radius: 1px;
        }

        /* ── Header ── */
        .auth-header {
            padding: 1.5rem 2rem 1.1rem;
            text-align: center;
            background: linear-gradient(180deg, rgba(250,204,21,0.05) 0%, transparent 100%);
            border-bottom: 1px solid rgba(255,255,255,0.05);
            position: relative;
        }

        .auth-logo {
            display: flex;
            justify-content: center;
            margin-bottom: 0.75rem;
        }
        .auth-logo-ring {
            position: relative;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }
        .auth-logo-ring::before {
            content: '';
            position: absolute;
            inset: -6px;
            border-radius: 50%;
            background: conic-gradient(from 0deg, rgba(250,204,21,0.6), rgba(250,204,21,0.1), rgba(250,204,21,0.6));
            animation: spinRing 8s linear infinite;
            mask: radial-gradient(farthest-side, transparent calc(100% - 2px), black calc(100% - 2px));
        }
        @keyframes spinRing { to { transform: rotate(360deg); } }

        .auth-logo img {
            width: 56px;
            height: 56px;
            border-radius: 50%;
            border: 2px solid rgba(250,204,21,0.4);
            box-shadow:
                0 0 0 5px rgba(250,204,21,0.06),
                0 0 30px rgba(250,204,21,0.2),
                0 8px 20px rgba(0,0,0,0.5);
            position: relative;
            z-index: 1;
        }

        .auth-title {
            font-family: 'Cinzel', serif;
            font-size: 0.95rem;
            font-weight: 700;
            color: #f5e8c0;
            letter-spacing: 0.5px;
            line-height: 1.35;
            margin-bottom: 0.25rem;
        }
        .auth-subtitle {
            font-size: 0.68rem;
            color: rgba(203,213,225,0.5);
            letter-spacing: 1.5px;
            text-transform: uppercase;
            font-weight: 500;
        }
        .auth-role-badge {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            margin-top: 0.7rem;
            padding: 0.4rem 1rem;
            background: linear-gradient(135deg, rgba(250,204,21,0.12), rgba(217,119,6,0.08));
            border: 1px solid rgba(250,204,21,0.28);
            border-radius: 50px;
            color: #facc15;
            font-size: 0.68rem;
            font-weight: 700;
            letter-spacing: 1.5px;
            text-transform: uppercase;
            box-shadow: 0 0 20px rgba(250,204,21,0.08);
        }

        /* ── Body ── */
        .auth-body { padding: 1.25rem 2rem 1.5rem; }

        /* ── Alerts ── */
        .auth-alert {
            display: flex;
            align-items: flex-start;
            gap: 0.65rem;
            padding: 0.75rem 0.9rem;
            border-radius: 12px;
            font-size: 0.82rem;
            line-height: 1.4;
            margin-bottom: 1rem;
            animation: alertSlide 0.35s ease-out;
        }
        @keyframes alertSlide {
            from { opacity: 0; transform: translateY(-8px); }
            to   { opacity: 1; transform: translateY(0); }
        }
        .auth-alert-danger {
            background: rgba(239,68,68,0.1);
            border: 1px solid rgba(239,68,68,0.3);
            color: #fca5a5;
        }
        .auth-alert-danger i { color: #f87171; margin-top: 1px; flex-shrink: 0; }
        .auth-alert-info {
            background: rgba(59,130,246,0.08);
            border: 1px solid rgba(59,130,246,0.25);
            color: #93c5fd;
        }
        .auth-alert-info i { color: #60a5fa; margin-top: 1px; flex-shrink: 0; }

        /* ── Form ── */
        .auth-form {
            display: flex;
            flex-direction: column;
            gap: 1rem;
        }
        .form-group { display: flex; flex-direction: column; }

        .form-label {
            display: flex;
            align-items: center;
            gap: 0.4rem;
            font-size: 0.7rem;
            font-weight: 700;
            letter-spacing: 1px;
            text-transform: uppercase;
            color: rgba(203,213,225,0.65);
            margin-bottom: 0.4rem;
        }
        .form-label i { color: rgba(250,204,21,0.65); font-size: 0.7rem; }

        .input-group {
            position: relative;
            display: flex;
            align-items: center;
        }
        .input-group-icon {
            position: absolute;
            left: 1rem;
            top: 50%;
            transform: translateY(-50%);
            color: rgba(255,255,255,0.28);
            font-size: 0.85rem;
            pointer-events: none;
            z-index: 2;
            transition: color 0.25s, transform 0.25s;
        }
        .input-group:focus-within .input-group-icon {
            color: #facc15;
            transform: translateY(-50%) scale(1.1);
        }

        .form-input {
            width: 100%;
            padding: 0.8rem 3rem 0.8rem 2.75rem;
            border-radius: 12px;
            background: rgba(255,255,255,0.04);
            border: 1px solid rgba(255,255,255,0.08);
            color: #fff;
            font-size: 0.92rem;
            font-family: 'Inter', sans-serif;
            transition: all 0.25s ease;
            outline: none;
        }
        .form-input:focus {
            background: rgba(250,204,21,0.05);
            border-color: rgba(250,204,21,0.5);
            box-shadow: 0 0 0 4px rgba(250,204,21,0.08), 0 2px 12px rgba(250,204,21,0.1);
        }
        .form-input:hover:not(:focus) {
            background: rgba(255,255,255,0.06);
            border-color: rgba(255,255,255,0.14);
        }
        .form-input::placeholder { color: rgba(255,255,255,0.22); }
        .form-input:-webkit-autofill,
        .form-input:-webkit-autofill:focus {
            -webkit-box-shadow: 0 0 0 1000px rgba(8,7,24,0.9) inset;
            -webkit-text-fill-color: #fff;
        }

        .input-group-toggle {
            position: absolute;
            right: 0;
            top: 0;
            height: 100%;
            width: 3rem;
            display: flex;
            align-items: center;
            justify-content: center;
            background: none;
            border: none;
            color: rgba(255,255,255,0.3);
            cursor: pointer;
            z-index: 2;
            transition: color 0.2s;
            border-radius: 0 12px 12px 0;
        }
        .input-group-toggle:hover { color: #facc15; }
        .input-group-toggle i { font-size: 0.85rem; pointer-events: none; }

        /* ── Submit Button ── */
        .btn-gold {
            width: 100%;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.6rem;
            padding: 0.85rem 1.5rem;
            border-radius: 12px;
            font-size: 0.92rem;
            font-weight: 700;
            letter-spacing: 0.3px;
            font-family: 'Inter', sans-serif;
            background: linear-gradient(135deg, #facc15 0%, #f59e0b 50%, #d97706 100%);
            color: #1a0a00;
            border: none;
            cursor: pointer;
            box-shadow:
                0 4px 24px rgba(250,204,21,0.3),
                0 1px 0 rgba(255,255,255,0.2) inset;
            transition: all 0.25s ease;
            position: relative;
            overflow: hidden;
            margin-top: 0.15rem;
        }
        .btn-gold::before {
            content: '';
            position: absolute;
            top: 0; left: -100%;
            width: 100%; height: 100%;
            background: linear-gradient(90deg, transparent, rgba(255,255,255,0.15), transparent);
            transition: left 0.5s ease;
        }
        .btn-gold:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 32px rgba(250,204,21,0.45), 0 1px 0 rgba(255,255,255,0.2) inset;
            background: linear-gradient(135deg, #fde047 0%, #facc15 50%, #eab308 100%);
        }
        .btn-gold:hover::before { left: 100%; }
        .btn-gold:active { transform: translateY(0); }

        /* ── Extras ── */
        .auth-extras {
            margin-top: 1rem;
            text-align: center;
            font-size: 0.85rem;
            color: rgba(203,213,225,0.45);
        }
        .btn-link {
            color: #facc15;
            font-weight: 600;
            text-decoration: none;
            transition: color 0.2s;
        }
        .btn-link:hover { color: #fde047; text-decoration: underline; }

        .auth-divider {
            margin: 1rem 0;
            height: 1px;
            background: linear-gradient(90deg, transparent, rgba(250,204,21,0.12), transparent);
        }

        /* ── Back Button ── */
        .back-to-home-btn {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.6rem;
            padding: 0.7rem 1.5rem;
            border-radius: 12px;
            font-size: 0.85rem;
            font-weight: 500;
            color: rgba(203,213,225,0.45);
            background: transparent;
            border: 1px solid rgba(255,255,255,0.08);
            text-decoration: none;
            transition: all 0.25s ease;
            width: 100%;
        }
        .back-to-home-btn:hover {
            color: #fff;
            background: rgba(255,255,255,0.05);
            border-color: rgba(255,255,255,0.2);
        }
        .back-to-home-btn i { transition: transform 0.25s; }
        .back-to-home-btn:hover i { transform: translateX(-3px); }

        /* Hotkey hint */
        .hotkey-hint {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.4rem;
            margin-top: 0.75rem;
            font-size: 0.68rem;
            color: rgba(250,204,21,0.3);
        }
        .hotkey-hint .hk {
            background: rgba(250,204,21,0.06);
            border: 1px solid rgba(250,204,21,0.15);
            border-radius: 4px;
            padding: 0.06rem 0.35rem;
            font-family: monospace;
            font-weight: 700;
            font-size: 0.66rem;
        }

        /* ── Footer ── */
        .auth-footer {
            padding: 0.75rem 2rem;
            text-align: center;
            border-top: 1px solid rgba(255,255,255,0.04);
            background: rgba(0,0,0,0.15);
            border-radius: 0 0 20px 20px;
        }
        .auth-footer p {
            font-size: 0.7rem;
            color: rgba(255,255,255,0.18);
        }

        /* Fallback: on very short viewports, let the card scroll internally
           instead of the page, so the layout stays "sticky". */
        @media (max-height: 620px) {
            .auth-header { padding: 1rem 2rem 0.75rem; }
            .auth-body { padding: 1rem 2rem 1.1rem; }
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
                <span class="auth-role-badge"><i class="fas fa-shield-halved"></i> Admin Portal</span>
            </div>

            <div class="auth-body">
                <?php if (!empty($error)): ?>
                <div class="auth-alert auth-alert-danger">
                    <i class="fas fa-circle-exclamation"></i>
                    <span><?php echo $error; ?></span>
                </div>
                <?php endif; ?>

                <?php if (isset($_GET['reason']) && $_GET['reason'] === 'timeout'): ?>
                <div class="auth-alert auth-alert-info">
                    <i class="fas fa-clock"></i>
                    <span>Your session expired due to inactivity. Please log in again.</span>
                </div>
                <?php endif; ?>

                <form class="auth-form" method="POST" action="">
                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-envelope"></i> Email Address</label>
                        <div class="input-group">
                            <i class="input-group-icon fas fa-envelope"></i>
                            <input class="form-input" type="email" name="email" placeholder="admin@example.com" required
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
                        Sign In to Admin
                    </button>
                </form>

                <div class="auth-extras">
                    <p>Don't have an account? <a href="admin_register.php" class="btn-link">Register as Admin</a></p>
                </div>

                <div class="auth-divider"></div>

                <a href="../index.php" class="back-to-home-btn">
                    <i class="fas fa-arrow-left"></i>
                    Back to Home
                </a>
                <div class="hotkey-hint">
                    <i class="fas fa-keyboard"></i>
                    Quick-access shortcut active after login
                </div>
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
            if (input.type === 'password') {
                input.type = 'text';
                eye.classList.replace('fa-eye', 'fa-eye-slash');
            } else {
                input.type = 'password';
                eye.classList.replace('fa-eye-slash', 'fa-eye');
            }
        }
    </script>
    <script src="../assets/js/admin_hotkey.js"></script>
</body>
</html>