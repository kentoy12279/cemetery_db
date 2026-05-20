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
            $error = 'Too many login attempts. Account locked for 15 minutes.';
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
        /* ── Page-level overrides for refined aesthetic ── */
        body { font-family: 'Inter', sans-serif; }

        .auth-page-wrapper {
            background: radial-gradient(ellipse at 20% 50%, rgba(30, 58, 95, 0.6) 0%, transparent 60%),
                        radial-gradient(ellipse at 80% 20%, rgba(250, 204, 21, 0.06) 0%, transparent 50%),
                        linear-gradient(160deg, #060818 0%, #0d1529 40%, #0f0c29 70%, #1a0f3a 100%);
            padding: 1.5rem;
        }

        /* Floating orbs */
        .auth-page-wrapper::after {
            content: '';
            position: absolute;
            width: 500px;
            height: 500px;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(250, 204, 21, 0.04) 0%, transparent 70%);
            top: -100px;
            right: -100px;
            pointer-events: none;
        }

        .auth-grid-overlay {
            background-image:
                linear-gradient(rgba(255,255,255,0.02) 1px, transparent 1px),
                linear-gradient(90deg, rgba(255,255,255,0.02) 1px, transparent 1px);
            background-size: 60px 60px;
        }

        /* Card refinements */
        .auth-card {
            background: rgba(10, 9, 28, 0.85);
            border: 1px solid rgba(250, 204, 21, 0.12);
            border-radius: 20px;
            box-shadow:
                0 0 0 1px rgba(255,255,255,0.04),
                0 30px 60px rgba(0,0,0,0.6),
                0 0 80px rgba(250, 204, 21, 0.04);
            max-width: 460px;
            animation: cardReveal 0.6s cubic-bezier(0.16, 1, 0.3, 1);
        }

        @keyframes cardReveal {
            from { opacity: 0; transform: translateY(24px) scale(0.97); }
            to   { opacity: 1; transform: translateY(0) scale(1); }
        }

        /* Header */
        .auth-header {
            padding: 2.5rem 2rem 1.75rem;
            background: linear-gradient(180deg, rgba(250, 204, 21, 0.06) 0%, transparent 100%);
            border-bottom: 1px solid rgba(250, 204, 21, 0.08);
        }

        .auth-logo img {
            width: 72px;
            height: 72px;
            border: 2px solid rgba(250, 204, 21, 0.35);
            box-shadow: 0 0 30px rgba(250, 204, 21, 0.15), 0 8px 20px rgba(0,0,0,0.4);
        }

        .auth-title {
            font-family: 'Cinzel', serif;
            font-size: 1.15rem;
            font-weight: 600;
            letter-spacing: 0.3px;
            color: #f0e6c8;
            margin-top: 0.25rem;
        }

        .auth-subtitle {
            font-size: 0.8rem;
            color: rgba(203, 213, 225, 0.6);
            letter-spacing: 0.5px;
            text-transform: uppercase;
            font-weight: 500;
            margin-top: 0.25rem;
        }

        .auth-role-badge {
            background: linear-gradient(135deg, rgba(250, 204, 21, 0.12), rgba(234, 179, 8, 0.08));
            border: 1px solid rgba(250, 204, 21, 0.25);
            color: #facc15;
            font-size: 0.78rem;
            letter-spacing: 1px;
            text-transform: uppercase;
            font-weight: 600;
        }

        /* Body */
        .auth-body { padding: 2rem; }

        /* Alert */
        .auth-alert {
            border-radius: 10px;
            font-size: 0.875rem;
            padding: 0.875rem 1rem;
        }

        /* Form group spacing */
        .auth-form { gap: 1.1rem; }

        /* Input styling */
        .form-input {
            padding: 0.825rem 3rem 0.825rem 2.75rem;
            border-radius: 10px;
            background: rgba(255,255,255,0.04);
            border: 1px solid rgba(255,255,255,0.08);
            color: #fff;
            font-size: 0.95rem;
            transition: all 0.25s ease;
        }
        .form-input:focus {
            background: rgba(250, 204, 21, 0.05);
            border-color: rgba(250, 204, 21, 0.5);
            box-shadow: 0 0 0 3px rgba(250, 204, 21, 0.1);
        }
        .form-input::placeholder { color: rgba(255,255,255,0.28); }

        .form-label {
            font-size: 0.8rem;
            font-weight: 600;
            letter-spacing: 0.5px;
            text-transform: uppercase;
            color: rgba(203, 213, 225, 0.7);
            margin-bottom: 0.4rem;
        }
        .form-label i { color: rgba(250, 204, 21, 0.7); }

        .input-group-icon { color: rgba(255,255,255,0.35); }
        .input-group:focus-within .input-group-icon { color: #facc15; }

        .input-group-toggle { color: rgba(255,255,255,0.35); }
        .input-group-toggle:hover { color: #facc15; }

        /* Button */
        .btn-gold {
            padding: 0.9rem 1.5rem;
            border-radius: 10px;
            font-size: 0.95rem;
            letter-spacing: 0.3px;
            font-weight: 600;
            background: linear-gradient(135deg, #facc15 0%, #d97706 100%);
            box-shadow: 0 4px 20px rgba(250,204,21,0.25);
            transition: all 0.25s ease;
        }
        .btn-gold:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 30px rgba(250,204,21,0.4);
            background: linear-gradient(135deg, #fde047 0%, #eab308 100%);
        }

        /* Extras */
        .auth-extras { margin-top: 1.25rem; font-size: 0.875rem; color: rgba(203,213,225,0.55); }
        .btn-link { color: #facc15; font-weight: 500; }
        .btn-link:hover { color: #fde047; }

        .auth-divider {
            margin: 1.25rem 0;
            background: linear-gradient(90deg, transparent, rgba(250,204,21,0.15), transparent);
            height: 1px;
        }

        .back-to-home-btn {
            font-size: 0.85rem;
            color: rgba(203,213,225,0.5);
            border-color: rgba(255,255,255,0.1);
            border-radius: 10px;
            padding: 0.7rem 1.5rem;
        }
        .back-to-home-btn:hover {
            color: #fff;
            border-color: rgba(255,255,255,0.3);
            background: rgba(255,255,255,0.05);
        }

        /* Footer */
        .auth-footer { padding: 1rem 2rem; }
        .auth-footer p { font-size: 0.75rem; color: rgba(255,255,255,0.2); }

        /* ── Hotkey hint shown below the back button ── */
        .hotkey-hint {
            display: inline-flex; align-items: center; gap: 0.4rem;
            margin-top: 0.85rem; font-size: 0.71rem;
            color: rgba(250,204,21,0.38); letter-spacing: 0.2px;
        }
        .hotkey-hint .hk {
            background: rgba(250,204,21,0.07);
            border: 1px solid rgba(250,204,21,0.15);
            border-radius: 4px; padding: 0.08rem 0.38rem;
            font-family: monospace; font-weight: 700; font-size: 0.68rem;
            color: rgba(250,204,21,0.5);
        }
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
                <span class="auth-role-badge"><i class="fas fa-shield-halved"></i>&nbsp; Admin Portal</span>
            </div>

            <div class="auth-body">
                <?php if (!empty($error)): ?>
                <div class="auth-alert auth-alert-danger">
                    <i class="fas fa-circle-exclamation"></i>
                    <?php echo $error; ?>
                </div>
                <?php endif; ?>

                <?php if (isset($_GET['reason']) && $_GET['reason'] === 'timeout'): ?>
                <div class="auth-alert auth-alert-danger">
                    <i class="fas fa-clock"></i>
                    Your session expired due to inactivity. Please log in again.
                </div>
                <?php endif; ?>

                <form class="auth-form" method="POST" action="">
                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-envelope"></i> Email Address</label>
                        <div class="input-group">
                            <i class="input-group-icon fas fa-envelope"></i>
                            <input class="form-input" type="email" name="email" placeholder="Enter your email address" required
                                   value="<?php echo htmlspecialchars($_POST['email'] ?? ''); ?>">
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-lock"></i> Password</label>
                        <div class="input-group">
                            <i class="input-group-icon fas fa-lock"></i>
                            <input class="form-input" type="password" name="password" placeholder="Enter your password" required id="password">
                            <button type="button" class="input-group-toggle" onclick="togglePassword('password', 'eye-password')" aria-label="Toggle password visibility">
                                <i class="fas fa-eye" id="eye-password"></i>
                            </button>
                        </div>
                    </div>

                    <button type="submit" class="btn-gold">
                        <i class="fas fa-arrow-right-to-bracket"></i>
                        Sign In
                    </button>
                </form>

                <div class="auth-extras">
                    <p>Don't have an account? <a href="admin_register.php" class="btn-link">Register as Admin</a></p>
                </div>

                <div class="auth-divider"></div>

                <div style="text-align: center;">
                    <a href="../index.php" class="back-to-home-btn">
                        <i class="fas fa-arrow-left"></i>
                        Back to Home
                    </a>
                    <!-- Subtle hint — hotkey works once logged in -->
                    <div class="hotkey-hint">
                        <i class="fas fa-keyboard" style="font-size:0.68rem;"></i>
                        Quick-access shortcut active after login
                    </div>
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

    <!--
        SECURE ADMIN HOTKEY ENGINE
        The old Ctrl+Alt+A code that called activate_admin_session.php has been
        removed entirely.  The new engine below checks the session server-side on
        every keypress.  Pressing the hotkey on this page (before login) will
        simply redirect to this same login page — it cannot bypass authentication.
    -->
    <script src="../assets/js/admin_hotkey.js"></script>
</body>
</html>