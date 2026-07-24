<?php
/**
 * Admin Registration - Step 3: Create Password
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

$pageTitle = 'Create Admin Account';

$error = '';
$success = '';

// Redirect if not in registration process
if (!isset($_SESSION['admin_registration_email']) || !isset($_SESSION['admin_registration_step']) || $_SESSION['admin_registration_step'] !== 3) {
    header('Location: admin_login.php');
    exit;
}

$email = $_SESSION['admin_registration_email'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCsrfToken();

    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';
    
    if (empty($password)) {
        $error = 'Please enter a password';
    } elseif (strlen($password) < 8) {
        $error = 'Password must be at least 8 characters';
    } elseif ($password !== $confirmPassword) {
        $error = 'Passwords do not match';
    } else {
        // Check for duplicate email FIRST
        $db->query("SELECT COUNT(*) as email_count FROM users WHERE email = :email");
        $db->bind(':email', $email);
        $db->execute();
        $emailCheck = $db->single();
        
        if ($emailCheck['email_count'] > 0) {
            $error = 'An account with this email already exists. Please use a different email or contact administrator.';
        } else {
            try {
                $db->beginTransaction();
                
                $hashedPassword = hashPassword($password);
                
                $db->query("INSERT INTO users (email, password_hash, role, status) VALUES (:email, :password, 'admin', 'active')");
                $db->bind(':email', $email);
                $db->bind(':password', $hashedPassword);
                
                if (!$db->execute(true)) {
                    throw new Exception("Insert execute failed: " . $db->getLastError());
                }
                
                if ($db->rowCount() === 0) {
                    throw new Exception("No rows inserted. Possible constraint violation.");
                }
                
                $userId = $db->lastInsertId();
                if ($userId <= 0) {
                    throw new Exception("Failed to retrieve new user ID.");
                }
                
                $db->commit();
                
                $db->query("SELECT id FROM users WHERE id = :id");
                $db->bind(':id', $userId);
                $db->execute();
                if ($db->rowCount() === 0) {
                    throw new Exception("User verification failed after insert.");
                }
                
                logAudit($userId, 'admin_register', 'Admin account created successfully: ' . $email);
                
                unset($_SESSION['admin_registration_email']);
                unset($_SESSION['admin_registration_step']);
                
                $_SESSION['registration_complete'] = true;
                
                session_write_close();
                
                $success = 'Admin account created successfully! Redirecting to login...';
                
            } catch (Exception $e) {
                $db->rollback();
                
                if ($e instanceof PDOException && $e->getCode() === '23000') {
                    error_log("Admin registration duplicate email: " . $email . " - " . $e->getMessage());
                    $error = 'This email is already registered. Please use a different email.';
                } else {
                    error_log("Admin registration detailed error for email {$email}: " . $e->getMessage() . " | Trace: " . $e->getTraceAsString());
                    $error = 'Failed to create account: ' . $e->getMessage();
                    if (strpos($e->getMessage(), 'Duplicate') !== false || strpos($e->getMessage(), 'unique') !== false) {
                        $error = 'Email already exists. Please choose another.';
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
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        html, body { height: 100%; overflow: hidden; }
        body { font-family: 'Inter', sans-serif; min-height: 100vh; background: #050714; color: #fff; overflow-x: hidden; }

        .auth-page-wrapper {
            height: 100vh; display: flex; align-items: center; justify-content: center;
            position: relative; padding: 0.75rem; overflow: hidden;
            background:
                radial-gradient(ellipse 80% 60% at 10% 40%, rgba(250,204,21,0.07) 0%, transparent 60%),
                radial-gradient(ellipse 60% 80% at 90% 10%, rgba(30,58,138,0.5) 0%, transparent 55%),
                radial-gradient(ellipse 50% 50% at 50% 100%, rgba(88,28,135,0.25) 0%, transparent 60%),
                linear-gradient(150deg, #050714 0%, #0a0f2e 35%, #0d0b26 65%, #160830 100%);
        }
        .bg-particles { position: fixed; inset: 0; pointer-events: none; z-index: 0; }
        .bg-particles::before { content: ''; position: absolute; inset: 0; background-image: radial-gradient(1px 1px at 20% 30%, rgba(250,204,21,0.25) 0%, transparent 100%), radial-gradient(1.5px 1.5px at 40% 70%, rgba(250,204,21,0.2) 0%, transparent 100%), radial-gradient(1px 1px at 70% 50%, rgba(255,255,255,0.15) 0%, transparent 100%); animation: twinkle 6s ease-in-out infinite alternate; }
        @keyframes twinkle { 0% { opacity: 0.4; } 100% { opacity: 1; } }
        .auth-grid-overlay { position: fixed; inset: 0; pointer-events: none; z-index: 0; background-image: linear-gradient(rgba(250,204,21,0.025) 1px, transparent 1px), linear-gradient(90deg, rgba(250,204,21,0.025) 1px, transparent 1px); background-size: 72px 72px; mask-image: radial-gradient(ellipse 80% 80% at 50% 50%, black 40%, transparent 100%); }
        .orb { position: fixed; border-radius: 50%; pointer-events: none; z-index: 0; filter: blur(80px); opacity: 0.35; }
        .orb-1 { width: 500px; height: 500px; background: radial-gradient(circle, rgba(250,204,21,0.3) 0%, transparent 70%); top: -150px; left: -100px; animation: orbFloat 12s ease-in-out infinite alternate; }
        .orb-2 { width: 400px; height: 400px; background: radial-gradient(circle, rgba(99,102,241,0.4) 0%, transparent 70%); bottom: -100px; right: -80px; animation: orbFloat 15s ease-in-out infinite alternate-reverse; }
        @keyframes orbFloat { 0% { transform: translate(0,0) scale(1); } 100% { transform: translate(30px,20px) scale(1.1); } }

        .auth-card {
            position: relative; z-index: 1; width: 100%; max-width: 400px;
            max-height: 92vh; overflow-y: auto;
            background: rgba(8,7,24,0.82); backdrop-filter: blur(24px); -webkit-backdrop-filter: blur(24px);
            border: 1px solid rgba(250,204,21,0.15); border-radius: 16px;
            box-shadow: 0 0 0 1px rgba(255,255,255,0.04) inset, 0 40px 80px rgba(0,0,0,0.7);
            animation: cardReveal 0.7s cubic-bezier(0.16,1,0.3,1) both;
        }
        .auth-card::-webkit-scrollbar { width: 0; height: 0; }
        .auth-card::before { content: ''; position: absolute; top: 0; left: 10%; right: 10%; height: 1px; background: linear-gradient(90deg, transparent, rgba(250,204,21,0.6), transparent); }
        @keyframes cardReveal { from { opacity: 0; transform: translateY(32px) scale(0.96); } to { opacity: 1; transform: translateY(0) scale(1); } }

        .auth-header { padding: 0.85rem 1.5rem 0.6rem; text-align: center; background: linear-gradient(180deg, rgba(250,204,21,0.05) 0%, transparent 100%); border-bottom: 1px solid rgba(255,255,255,0.05); }
        .auth-logo { display: flex; justify-content: center; margin-bottom: 0.4rem; }
        .auth-logo-ring { position: relative; display: inline-flex; align-items: center; justify-content: center; }
        .auth-logo-ring::before { content: ''; position: absolute; inset: -5px; border-radius: 50%; background: conic-gradient(from 0deg, rgba(250,204,21,0.6), rgba(250,204,21,0.1), rgba(250,204,21,0.6)); animation: spinRing 8s linear infinite; mask: radial-gradient(farthest-side, transparent calc(100% - 2px), black calc(100% - 2px)); }
        @keyframes spinRing { to { transform: rotate(360deg); } }
        .auth-logo img { width: 38px; height: 38px; border-radius: 50%; border: 2px solid rgba(250,204,21,0.4); box-shadow: 0 0 0 4px rgba(250,204,21,0.06), 0 0 20px rgba(250,204,21,0.2), 0 6px 14px rgba(0,0,0,0.5); position: relative; z-index: 1; }
        .auth-title { font-family: 'Cinzel', serif; font-size: 0.78rem; font-weight: 700; color: #f5e8c0; letter-spacing: 0.3px; line-height: 1.25; margin-bottom: 0.15rem; }
        .auth-subtitle { font-size: 0.6rem; color: rgba(203,213,225,0.5); letter-spacing: 1.2px; text-transform: uppercase; font-weight: 500; }
        .auth-role-badge { display: inline-flex; align-items: center; gap: 0.35rem; margin-top: 0.4rem; padding: 0.25rem 0.75rem; background: linear-gradient(135deg, rgba(250,204,21,0.12), rgba(217,119,6,0.08)); border: 1px solid rgba(250,204,21,0.28); border-radius: 50px; color: #facc15; font-size: 0.6rem; font-weight: 700; letter-spacing: 1.2px; text-transform: uppercase; }

        .auth-body { padding: 0.7rem 1.5rem 0.85rem; }

        /* Steps */
        .step-indicator { display: flex; align-items: center; justify-content: center; margin-bottom: 0.6rem; }
        .step-wrapper { display: flex; flex-direction: column; align-items: center; gap: 0.2rem; }
        .step-dot { width: 22px; height: 22px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 0.62rem; font-weight: 700; border: 2px solid rgba(255,255,255,0.1); color: rgba(255,255,255,0.25); background: rgba(255,255,255,0.03); transition: all 0.3s; }
        .step-dot.active { border-color: #facc15; background: rgba(250,204,21,0.15); color: #facc15; box-shadow: 0 0 0 3px rgba(250,204,21,0.1), 0 0 14px rgba(250,204,21,0.25); }
        .step-dot.done { border-color: rgba(34,197,94,0.6); background: rgba(34,197,94,0.12); color: #22c55e; }
        .step-label { font-size: 0.52rem; font-weight: 600; letter-spacing: 0.4px; text-transform: uppercase; color: rgba(203,213,225,0.3); }
        .step-line { flex: 1; max-width: 36px; height: 2px; margin: 0 3px; margin-bottom: 14px; background: rgba(255,255,255,0.07); }
        .step-line.done { background: rgba(34,197,94,0.3); }

        /* Alerts */
        .auth-alert { display: flex; align-items: flex-start; gap: 0.5rem; padding: 0.5rem 0.7rem; border-radius: 10px; font-size: 0.72rem; line-height: 1.35; margin-bottom: 0.6rem; animation: alertSlide 0.35s ease-out; }
        @keyframes alertSlide { from { opacity: 0; transform: translateY(-8px); } to { opacity: 1; transform: translateY(0); } }
        .auth-alert-danger { background: rgba(239,68,68,0.1); border: 1px solid rgba(239,68,68,0.3); color: #fca5a5; }
        .auth-alert-danger i { color: #f87171; flex-shrink: 0; }

        /* Email box */
        .otp-instructions { background: rgba(250,204,21,0.05); border: 1px solid rgba(250,204,21,0.15); border-radius: 10px; padding: 0.55rem; text-align: center; color: rgba(250,204,21,0.8); font-size: 0.72rem; margin-bottom: 0.6rem; line-height: 1.35; }
        .otp-instructions i { color: #facc15; margin-right: 6px; }
        .otp-instructions strong { color: #fff; font-weight: 600; }

        /* Form */
        .auth-form { display: flex; flex-direction: column; gap: 0.55rem; }
        .form-group { display: flex; flex-direction: column; }
        .form-label { display: flex; align-items: center; gap: 0.35rem; font-size: 0.62rem; font-weight: 700; letter-spacing: 0.8px; text-transform: uppercase; color: rgba(203,213,225,0.65); margin-bottom: 0.25rem; }
        .form-label i { color: rgba(250,204,21,0.65); font-size: 0.62rem; }

        .input-group { position: relative; display: flex; align-items: center; }
        .input-group-icon { position: absolute; left: 0.85rem; top: 50%; transform: translateY(-50%); color: rgba(255,255,255,0.28); font-size: 0.78rem; pointer-events: none; z-index: 2; transition: color 0.25s, transform 0.25s; }
        .input-group:focus-within .input-group-icon { color: #facc15; transform: translateY(-50%) scale(1.1); }

        .form-input { width: 100%; padding: 0.5rem 2.5rem 0.5rem 2.3rem; border-radius: 10px; background: rgba(255,255,255,0.04); border: 1px solid rgba(255,255,255,0.08); color: #fff; font-size: 0.8rem; font-family: 'Inter', sans-serif; transition: all 0.25s ease; outline: none; }
        .form-input:focus { background: rgba(250,204,21,0.05); border-color: rgba(250,204,21,0.5); box-shadow: 0 0 0 4px rgba(250,204,21,0.08); }
        .form-input:hover:not(:focus) { background: rgba(255,255,255,0.06); border-color: rgba(255,255,255,0.14); }
        .form-input::placeholder { color: rgba(255,255,255,0.22); }
        .form-input:-webkit-autofill { -webkit-box-shadow: 0 0 0 1000px rgba(8,7,24,0.9) inset; -webkit-text-fill-color: #fff; }

        .input-group-toggle { position: absolute; right: 0; top: 0; height: 100%; width: 2.4rem; display: flex; align-items: center; justify-content: center; background: none; border: none; color: rgba(255,255,255,0.3); cursor: pointer; z-index: 2; transition: color 0.2s; border-radius: 0 10px 10px 0; }
        .input-group-toggle:hover { color: #facc15; }
        .input-group-toggle i { font-size: 0.78rem; pointer-events: none; }

        /* Password strength */
        .password-strength { height: 3px; background: rgba(255,255,255,0.07); border-radius: 3px; margin-top: 0.35rem; overflow: hidden; }
        .password-strength-bar { height: 100%; width: 0; border-radius: 3px; transition: width 0.4s ease, background 0.4s ease; }
        .password-strength-bar.weak { width: 33%; background: linear-gradient(90deg, #ef4444, #f87171); }
        .password-strength-bar.medium { width: 66%; background: linear-gradient(90deg, #f59e0b, #fbbf24); }
        .password-strength-bar.strong { width: 100%; background: linear-gradient(90deg, #22c55e, #4ade80); }
        .strength-label { font-size: 0.6rem; font-weight: 600; margin-top: 0.2rem; letter-spacing: 0.4px; }
        .strength-label.weak { color: #f87171; }
        .strength-label.medium { color: #fbbf24; }
        .strength-label.strong { color: #4ade80; }

        /* Button */
        .btn-gold { width: 100%; display: flex; align-items: center; justify-content: center; gap: 0.5rem; padding: 0.6rem 1.2rem; border-radius: 10px; font-size: 0.8rem; font-weight: 700; font-family: 'Inter', sans-serif; background: linear-gradient(135deg, #facc15 0%, #f59e0b 50%, #d97706 100%); color: #1a0a00; border: none; cursor: pointer; box-shadow: 0 4px 20px rgba(250,204,21,0.3); transition: all 0.25s ease; position: relative; overflow: hidden; margin-top: 0.1rem; }
        .btn-gold::before { content: ''; position: absolute; top: 0; left: -100%; width: 100%; height: 100%; background: linear-gradient(90deg, transparent, rgba(255,255,255,0.15), transparent); transition: left 0.5s; }
        .btn-gold:hover { transform: translateY(-2px); box-shadow: 0 8px 28px rgba(250,204,21,0.45); background: linear-gradient(135deg, #fde047 0%, #facc15 50%, #eab308 100%); }
        .btn-gold:hover::before { left: 100%; }

        /* Back btn */
        .back-btn-container { margin-top: 0.6rem; text-align: center; }
        .back-btn { display: inline-flex; align-items: center; gap: 0.4rem; color: rgba(250,204,21,0.6); text-decoration: none; font-size: 0.72rem; font-weight: 500; transition: color 0.25s; }
        .back-btn:hover { color: #facc15; }
        .back-btn:hover i { transform: translateX(-3px); }
        .back-btn i { transition: transform 0.25s; }

        /* Success */
        .success-message { text-align: center; padding: 0.9rem 0.5rem; animation: successIn 0.5s ease-out; }
        @keyframes successIn { from { opacity: 0; transform: scale(0.9); } to { opacity: 1; transform: scale(1); } }
        .success-icon { width: 48px; height: 48px; margin: 0 auto 0.6rem; border: 2px solid rgba(34,197,94,0.4); background: linear-gradient(135deg, rgba(34,197,94,0.15), rgba(34,197,94,0.05)); border-radius: 50%; display: flex; align-items: center; justify-content: center; animation: iconPulse 2s ease-in-out infinite; }
        @keyframes iconPulse { 0%,100% { box-shadow: 0 0 0 0 rgba(34,197,94,0.4); } 50% { box-shadow: 0 0 0 12px rgba(34,197,94,0); } }
        .success-icon i { font-size: 1.5rem; color: #22c55e; }
        .success-message h3 { color: #fff; font-size: 1rem; font-weight: 700; font-family: 'Cinzel', serif; margin: 0 0 0.3rem; }
        .success-message p { color: rgba(203,213,225,0.65); font-size: 0.78rem; margin: 0; }
        .success-message #countdown { color: #facc15; font-weight: 700; }

        .auth-footer { padding: 0.4rem 1.5rem; text-align: center; border-top: 1px solid rgba(255,255,255,0.04); background: rgba(0,0,0,0.15); border-radius: 0 0 16px 16px; }
        .auth-footer p { font-size: 0.6rem; color: rgba(255,255,255,0.18); }

        @media (max-height: 620px) {
            .auth-header { padding: 0.6rem 1.5rem 0.45rem; }
            .auth-body { padding: 0.5rem 1.5rem 0.7rem; }
            .step-indicator { margin-bottom: 0.4rem; }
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
                <span class="auth-role-badge"><i class="fas fa-key"></i> Create Password</span>
            </div>

            <div class="auth-body">
                <!-- Step indicator -->
                <div class="step-indicator">
                    <div class="step-wrapper">
                        <div class="step-dot done"><i class="fas fa-check" style="font-size:0.65rem;"></i></div>
                        <div class="step-label">Email</div>
                    </div>
                    <div class="step-line done"></div>
                    <div class="step-wrapper">
                        <div class="step-dot done"><i class="fas fa-check" style="font-size:0.65rem;"></i></div>
                        <div class="step-label">Verify</div>
                    </div>
                    <div class="step-line done"></div>
                    <div class="step-wrapper">
                        <div class="step-dot active">3</div>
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
                <div class="success-message">
                    <div class="success-icon"><i class="fas fa-check-circle"></i></div>
                    <h3>Account Created!</h3>
                    <p>Redirecting to login in <span id="countdown">2</span> seconds&hellip;</p>
                </div>
                <meta http-equiv="refresh" content="2;url=admin_login.php">
                <script>
                    let count = 2;
                    const el = document.getElementById('countdown');
                    const iv = setInterval(() => {
                        count--;
                        if (el) el.textContent = count;
                        if (count <= 0) clearInterval(iv);
                    }, 1000);
                    setTimeout(() => window.location.replace('admin_login.php'), 2100);
                </script>
                <?php endif; ?>

                <?php if (empty($success)): ?>
                <div class="otp-instructions">
                    <i class="fas fa-shield-halved"></i>
                    Creating admin account for:<br>
                    <strong><?php echo htmlspecialchars($email); ?></strong>
                </div>

                <form class="auth-form" method="POST" action="">
                    <?= csrfTokenField() ?>
                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-lock"></i> Password</label>
                        <div class="input-group">
                            <i class="input-group-icon fas fa-lock"></i>
                            <input class="form-input" type="password" name="password" id="password" placeholder="Create a password (min. 8 characters)" minlength="8" required autocomplete="new-password">
                            <button type="button" class="input-group-toggle" onclick="togglePassword('password','eye-password')" aria-label="Toggle password visibility">
                                <i class="fas fa-eye" id="eye-password"></i>
                            </button>
                        </div>
                        <div class="password-strength">
                            <div class="password-strength-bar" id="strengthBar"></div>
                        </div>
                        <div class="strength-label" id="strengthLabel"></div>
                    </div>

                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-lock"></i> Confirm Password</label>
                        <div class="input-group">
                            <i class="input-group-icon fas fa-lock"></i>
                            <input class="form-input" type="password" name="confirm_password" id="confirm_password" placeholder="Confirm your password" required autocomplete="new-password">
                            <button type="button" class="input-group-toggle" onclick="togglePassword('confirm_password','eye-confirm')" aria-label="Toggle confirm password visibility">
                                <i class="fas fa-eye" id="eye-confirm"></i>
                            </button>
                        </div>
                    </div>

                    <button type="submit" class="btn-gold">
                        <i class="fas fa-user-plus"></i>
                        Create Admin Account
                    </button>
                </form>

                <div class="back-btn-container">
                    <a href="admin_register.php" class="back-btn">
                        <i class="fas fa-arrow-left"></i>
                        Back
                    </a>
                </div>
                <?php endif; ?>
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

        const passwordInput = document.getElementById('password');
        const strengthBar   = document.getElementById('strengthBar');
        const strengthLabel = document.getElementById('strengthLabel');

        if (passwordInput && strengthBar) {
            passwordInput.addEventListener('input', function() {
                const p = this.value;
                let s = 0;
                if (p.length >= 8)            s++;
                if (p.length >= 12)           s++;
                if (/[A-Z]/.test(p))          s++;
                if (/[0-9]/.test(p))          s++;
                if (/[^A-Za-z0-9]/.test(p))   s++;

                strengthBar.className = 'password-strength-bar';
                strengthLabel.className = 'strength-label';
                if (p.length > 0) {
                    const tier = s <= 2 ? 'weak' : s <= 3 ? 'medium' : 'strong';
                    const label = tier === 'weak' ? 'Weak' : tier === 'medium' ? 'Fair' : 'Strong';
                    strengthBar.classList.add(tier);
                    strengthLabel.classList.add(tier);
                    strengthLabel.textContent = label;
                } else {
                    strengthLabel.textContent = '';
                }
            });
        }
    </script>
</body>
</html>