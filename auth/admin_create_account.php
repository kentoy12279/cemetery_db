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
                
                if (!$db->execute(true)) {  // Enable debug logging
                    throw new Exception("Insert execute failed: " . $db->getLastError());
                }
                
                if ($db->rowCount() === 0) {
                    throw new Exception("No rows inserted. Possible constraint violation.");
                }
                
                $userId = $db->lastInsertId();
                if ($userId <= 0) {
                    throw new Exception("Failed to retrieve new user ID.");
                }
                
                // Commit the transaction first
                $db->commit();
                
                // Verify user was created
                $db->query("SELECT id FROM users WHERE id = :id");
                $db->bind(':id', $userId);
                $db->execute();
                if ($db->rowCount() === 0) {
                    throw new Exception("User verification failed after insert.");
                }
                
                // Log audit AFTER commit - user now exists in database
                logAudit($userId, 'admin_register', 'Admin account created successfully: ' . $email);
                
                // CRITICAL FIX: Clear ALL registration sessions before redirect
                unset($_SESSION['admin_registration_email']);
                unset($_SESSION['admin_registration_step']);
                
                // Set completion flag
                $_SESSION['registration_complete'] = true;
                
                // Force session to save
                session_write_close();
                
                $success = 'Admin account created successfully! Redirecting to login...';
                
            } catch (Exception $e) {
                $db->rollback();
                
                // Specific PDO duplicate handling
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
        body { font-family: 'Inter', sans-serif; }

        .auth-page-wrapper {
            background: radial-gradient(ellipse at 20% 50%, rgba(30,58,95,0.6) 0%, transparent 60%),
                        radial-gradient(ellipse at 80% 20%, rgba(250,204,21,0.06) 0%, transparent 50%),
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
            background: rgba(10,9,28,0.85);
            border: 1px solid rgba(250,204,21,0.12);
            border-radius: 20px;
            box-shadow: 0 0 0 1px rgba(255,255,255,0.04), 0 30px 60px rgba(0,0,0,0.6);
            max-width: 460px;
            animation: cardReveal 0.6s cubic-bezier(0.16,1,0.3,1);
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
            letter-spacing: 1px; text-transform: uppercase; font-weight: 600;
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

        /* Email info box */
        .otp-instructions {
            background: rgba(59,130,246,0.07);
            border: 1px solid rgba(59,130,246,0.18);
            border-radius: 10px; padding: 1rem;
            text-align: center; color: #93c5fd;
            font-size: 0.875rem; margin-bottom: 1.5rem; line-height: 1.6;
        }
        .otp-instructions i { color: #3b82f6; }
        .otp-instructions strong { color: #fff; }

        /* Form */
        .auth-form { display: flex; flex-direction: column; gap: 1.1rem; }
        .auth-form .form-group { margin-bottom: 0; }

        .auth-form .form-label {
            font-size: 0.8rem; font-weight: 600;
            letter-spacing: 0.5px; text-transform: uppercase;
            color: rgba(203,213,225,0.7); margin-bottom: 0.4rem;
            display: flex; align-items: center; gap: 0.4rem;
        }
        .auth-form .form-label i { color: rgba(250,204,21,0.7); }

        /* Input group - FIXED eye toggle */
        .input-group { position: relative; display: flex; align-items: center; }

        .input-group-icon {
            position: absolute; left: 0.9rem; top: 50%;
            transform: translateY(-50%);
            color: rgba(255,255,255,0.35); font-size: 0.9rem;
            pointer-events: none; z-index: 2; transition: color 0.25s;
        }
        .input-group:focus-within .input-group-icon { color: #facc15; }

        .form-input {
            width: 100%;
            padding: 0.825rem 3rem 0.825rem 2.75rem;
            border-radius: 10px;
            background: rgba(255,255,255,0.04);
            border: 1px solid rgba(255,255,255,0.08);
            color: #fff; font-size: 0.95rem; font-family: inherit;
            transition: all 0.25s ease;
        }
        .form-input:focus {
            outline: none;
            background: rgba(250,204,21,0.05);
            border-color: rgba(250,204,21,0.5);
            box-shadow: 0 0 0 3px rgba(250,204,21,0.1);
        }
        .form-input::placeholder { color: rgba(255,255,255,0.28); }

        /* Eye toggle button - properly positioned */
        .input-group-toggle {
            position: absolute; right: 0; top: 0;
            height: 100%; width: 3rem;
            display: flex; align-items: center; justify-content: center;
            background: none; border: none;
            color: rgba(255,255,255,0.35);
            cursor: pointer; z-index: 2;
            transition: color 0.25s;
            border-radius: 0 10px 10px 0;
        }
        .input-group-toggle:hover { color: #facc15; }
        .input-group-toggle i { font-size: 0.9rem; pointer-events: none; }

        /* Password strength */
        .password-strength {
            height: 4px; background: rgba(255,255,255,0.08);
            border-radius: 2px; margin-top: 0.6rem; overflow: hidden;
        }
        .password-strength-bar {
            height: 100%; width: 0; border-radius: 2px;
            transition: all 0.35s ease;
        }
        .password-strength-bar.weak   { width: 33%; background: linear-gradient(90deg, #ef4444, #f87171); box-shadow: 0 0 8px rgba(239,68,68,0.4); }
        .password-strength-bar.medium { width: 66%; background: linear-gradient(90deg, #f59e0b, #fbbf24); box-shadow: 0 0 8px rgba(245,158,11,0.4); }
        .password-strength-bar.strong { width: 100%; background: linear-gradient(90deg, #22c55e, #4ade80); box-shadow: 0 0 8px rgba(34,197,94,0.4); }

        /* Strength label */
        .strength-label {
            font-size: 0.72rem; font-weight: 600;
            margin-top: 0.3rem; letter-spacing: 0.5px;
            text-transform: uppercase; height: 1em;
            transition: color 0.3s;
        }
        .strength-label.weak   { color: #f87171; }
        .strength-label.medium { color: #fbbf24; }
        .strength-label.strong { color: #4ade80; }

        /* Submit */
        .btn-gold {
            display: inline-flex; align-items: center;
            justify-content: center; gap: 0.5rem;
            width: 100%; padding: 0.9rem 1.5rem;
            border-radius: 10px; font-size: 0.95rem;
            font-weight: 600; letter-spacing: 0.3px;
            background: linear-gradient(135deg, #facc15 0%, #d97706 100%);
            color: #0f0c29; border: none; cursor: pointer;
            box-shadow: 0 4px 20px rgba(250,204,21,0.25);
            transition: all 0.25s ease; margin-top: 0.25rem;
        }
        .btn-gold:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 30px rgba(250,204,21,0.4);
            background: linear-gradient(135deg, #fde047 0%, #eab308 100%);
        }

        /* Back button */
        .back-btn-container { text-align: center; margin-top: 1rem; }
        .back-btn {
            display: inline-flex; align-items: center;
            justify-content: center; gap: 0.5rem;
            width: 100%; padding: 0.75rem 1.5rem;
            border-radius: 10px; font-size: 0.875rem; font-weight: 500;
            color: rgba(203,213,225,0.6); background: transparent;
            border: 1px solid rgba(255,255,255,0.1); text-decoration: none;
            transition: all 0.25s ease;
        }
        .back-btn:hover {
            background: rgba(255,255,255,0.05);
            border-color: rgba(255,255,255,0.25);
            color: #fff; transform: translateY(-1px);
        }
        .back-btn i { font-size: 0.8rem; transition: transform 0.25s; }
        .back-btn:hover i { transform: translateX(-3px); }

        /* Success */
        .success-message { text-align: center; padding: 2rem 1rem; animation: successIn 0.5s ease-out; }
        @keyframes successIn {
            from { opacity: 0; transform: scale(0.9); }
            to   { opacity: 1; transform: scale(1); }
        }
        .success-icon {
            width: 80px; height: 80px; margin: 0 auto 1.5rem;
            border: 2px solid rgba(34,197,94,0.4);
            background: linear-gradient(135deg, rgba(34,197,94,0.15), rgba(34,197,94,0.05));
            border-radius: 50%; display: flex;
            align-items: center; justify-content: center;
            animation: iconPulse 2s ease-in-out infinite;
        }
        @keyframes iconPulse {
            0%,100% { box-shadow: 0 0 0 0 rgba(34,197,94,0.4); }
            50%      { box-shadow: 0 0 0 14px rgba(34,197,94,0); }
        }
        .success-icon i { font-size: 2.5rem; color: #22c55e; }
        .success-message h3 { color: #fff; font-size: 1.4rem; font-weight: 600; margin: 0 0 0.5rem; }
        .success-message p { color: rgba(203,213,225,0.7); font-size: 0.95rem; margin: 0; }
        .success-message #countdown { color: #facc15; font-weight: 700; }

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
                <span class="auth-role-badge"><i class="fas fa-key"></i>&nbsp; Create Password</span>
            </div>
            
            <div class="auth-body">
                <!-- Step indicator -->
                <div class="step-indicator">
                    <div class="step-dot done"><i class="fas fa-check" style="font-size:0.65rem;"></i></div>
                    <div class="step-line done"></div>
                    <div class="step-dot done"><i class="fas fa-check" style="font-size:0.65rem;"></i></div>
                    <div class="step-line done"></div>
                    <div class="step-dot active">3</div>
                </div>

                <?php if (!empty($error)): ?>
                <div class="auth-alert auth-alert-danger">
                    <i class="fas fa-circle-exclamation"></i>
                    <?php echo $error; ?>
                </div>
                <?php endif; ?>
                
                <?php if (!empty($success)): ?>
                <div class="success-message">
                    <div class="success-icon">
                        <i class="fas fa-check-circle"></i>
                    </div>
                    <h3>Account Created!</h3>
                    <p>Redirecting to login in <span id="countdown">2</span> seconds&hellip;</p>
                </div>

                <!-- PRIMARY: Meta Refresh - Most Reliable -->
                <meta http-equiv="refresh" content="2;url=admin_login.php">

                <script>
                    let count = 2;
                    const countdownElement = document.getElementById('countdown');
                    const countdownInterval = setInterval(function() {
                        count--;
                        if (countdownElement) countdownElement.textContent = count;
                        if (count <= 0) clearInterval(countdownInterval);
                    }, 1000);

                    // SECONDARY: JavaScript Redirect - Fallback
                    setTimeout(function() {
                        window.location.replace('admin_login.php');
                    }, 2100);
                </script>
                <?php endif; ?>
                
                <?php if (empty($success)): ?>
                <div class="otp-instructions">
                    <i class="fas fa-shield-halved" style="margin-right:6px;"></i>
                    Creating admin account for:<br>
                    <strong><?php echo htmlspecialchars($email); ?></strong>
                </div>
                
                <form class="auth-form" method="POST" action="">
                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-lock"></i> Password</label>
                        <div class="input-group">
                            <i class="input-group-icon fas fa-lock"></i>
                            <input class="form-input" type="password" name="password" id="password" placeholder="Create a password (min. 8 characters)" minlength="8" required>
                            <button type="button" class="input-group-toggle" onclick="togglePassword('password', 'eye-password')" aria-label="Toggle password visibility">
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
                            <input class="form-input" type="password" name="confirm_password" id="confirm_password" placeholder="Confirm your password" required>
                            <button type="button" class="input-group-toggle" onclick="togglePassword('confirm_password', 'eye-confirm')" aria-label="Toggle confirm password visibility">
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
            if (input.type === 'password') {
                input.type = 'text';
                eye.classList.replace('fa-eye', 'fa-eye-slash');
            } else {
                input.type = 'password';
                eye.classList.replace('fa-eye-slash', 'fa-eye');
            }
        }
        
        const passwordInput  = document.getElementById('password');
        const strengthBar    = document.getElementById('strengthBar');
        const strengthLabel  = document.getElementById('strengthLabel');
        const labels = ['', 'Weak', 'Weak', 'Fair', 'Strong', 'Very Strong'];
        
        if (passwordInput && strengthBar) {
            passwordInput.addEventListener('input', function() {
                const password = this.value;
                let strength = 0;
                
                if (password.length >= 8)            strength += 1;
                if (password.length >= 12)           strength += 1;
                if (/[A-Z]/.test(password))          strength += 1;
                if (/[0-9]/.test(password))          strength += 1;
                if (/[^A-Za-z0-9]/.test(password))   strength += 1;
                
                strengthBar.className = 'password-strength-bar';
                strengthLabel.className = 'strength-label';
                if (password.length > 0) {
                    if (strength <= 2) {
                        strengthBar.classList.add('weak');
                        strengthLabel.classList.add('weak');
                        strengthLabel.textContent = 'Weak';
                    } else if (strength <= 3) {
                        strengthBar.classList.add('medium');
                        strengthLabel.classList.add('medium');
                        strengthLabel.textContent = 'Fair';
                    } else {
                        strengthBar.classList.add('strong');
                        strengthLabel.classList.add('strong');
                        strengthLabel.textContent = 'Strong';
                    }
                } else {
                    strengthLabel.textContent = '';
                }
            });
        }
    </script>
</body>
</html>