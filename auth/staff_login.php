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
            $error = 'Too many login attempts. Please try again in 15 minutes.';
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
                        
                        header('Location: ../staff/dashboard.php');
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
        body { font-family: 'Inter', sans-serif; }

        .auth-page-wrapper {
            background: radial-gradient(ellipse at 80% 50%, rgba(30,58,95,0.5) 0%, transparent 55%),
                        radial-gradient(ellipse at 20% 80%, rgba(59,130,246,0.08) 0%, transparent 45%),
                        linear-gradient(160deg, #060818 0%, #0d1529 40%, #0f0c29 70%, #0d1a2e 100%);
            padding: 1.5rem;
        }

        .auth-grid-overlay {
            background-image:
                linear-gradient(rgba(255,255,255,0.018) 1px, transparent 1px),
                linear-gradient(90deg, rgba(255,255,255,0.018) 1px, transparent 1px);
            background-size: 60px 60px;
        }

        .auth-card {
            background: rgba(10,9,28,0.88);
            border: 1px solid rgba(99,179,237,0.12);
            border-radius: 20px;
            box-shadow: 0 0 0 1px rgba(255,255,255,0.04), 0 30px 60px rgba(0,0,0,0.6), 0 0 60px rgba(59,130,246,0.04);
            max-width: 460px;
            animation: cardReveal 0.6s cubic-bezier(0.16,1,0.3,1);
        }

        @keyframes cardReveal {
            from { opacity: 0; transform: translateY(24px) scale(0.97); }
            to   { opacity: 1; transform: translateY(0) scale(1); }
        }

        .auth-header {
            padding: 2.5rem 2rem 1.75rem;
            background: linear-gradient(180deg, rgba(59,130,246,0.05) 0%, transparent 100%);
            border-bottom: 1px solid rgba(99,179,237,0.08);
        }

        .auth-logo img {
            width: 72px; height: 72px;
            border: 2px solid rgba(99,179,237,0.35);
            box-shadow: 0 0 30px rgba(59,130,246,0.15), 0 8px 20px rgba(0,0,0,0.4);
        }

        .auth-title {
            font-family: 'Cinzel', serif;
            font-size: 1.15rem; font-weight: 600;
            letter-spacing: 0.3px; color: #e2eaf5;
            margin-top: 0.25rem;
        }
        .auth-subtitle {
            font-size: 0.8rem; color: rgba(203,213,225,0.6);
            letter-spacing: 0.5px; text-transform: uppercase;
            font-weight: 500; margin-top: 0.25rem;
        }

        /* Staff badge - blue accent instead of gold */
        .staff-badge {
            display: inline-flex; align-items: center; gap: 0.5rem;
            padding: 0.45rem 1rem; margin-top: 1rem;
            background: linear-gradient(135deg, rgba(59,130,246,0.15), rgba(37,99,235,0.08));
            border: 1px solid rgba(59,130,246,0.25);
            border-radius: 50px; color: #93c5fd;
            font-size: 0.78rem; font-weight: 600;
            letter-spacing: 1px; text-transform: uppercase;
        }

        .auth-body { padding: 2rem; }

        .auth-alert {
            display: flex; align-items: center; gap: 0.75rem;
            border-radius: 10px; font-size: 0.875rem;
            padding: 0.875rem 1rem; margin-bottom: 1.25rem;
        }

        .auth-form { display: flex; flex-direction: column; gap: 1.1rem; }
        .auth-form .form-group { margin-bottom: 0; }

        .auth-form .form-label {
            font-size: 0.8rem; font-weight: 600;
            letter-spacing: 0.5px; text-transform: uppercase;
            color: rgba(203,213,225,0.7); margin-bottom: 0.4rem;
            display: flex; align-items: center; gap: 0.4rem;
        }
        .auth-form .form-label i { color: rgba(147,197,253,0.8); }

        .input-group { position: relative; display: flex; align-items: center; }
        .input-group-icon {
            position: absolute; left: 0.9rem; top: 50%;
            transform: translateY(-50%);
            color: rgba(255,255,255,0.3); font-size: 0.9rem;
            pointer-events: none; z-index: 2; transition: color 0.25s;
        }
        .input-group:focus-within .input-group-icon { color: #93c5fd; }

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
            background: rgba(59,130,246,0.05);
            border-color: rgba(59,130,246,0.5);
            box-shadow: 0 0 0 3px rgba(59,130,246,0.1);
        }
        .form-input::placeholder { color: rgba(255,255,255,0.25); }

        .input-group-toggle {
            position: absolute; right: 0; top: 0;
            height: 100%; width: 3rem;
            display: flex; align-items: center; justify-content: center;
            background: none; border: none;
            color: rgba(255,255,255,0.3);
            cursor: pointer; z-index: 2; transition: color 0.25s;
            border-radius: 0 10px 10px 0;
        }
        .input-group-toggle:hover { color: #93c5fd; }
        .input-group-toggle i { font-size: 0.9rem; pointer-events: none; }

        /* Staff uses blue button */
        .btn-gold {
            padding: 0.9rem 1.5rem; border-radius: 10px;
            font-size: 0.95rem; letter-spacing: 0.3px; font-weight: 600;
            background: linear-gradient(135deg, #3b82f6 0%, #1d4ed8 100%);
            color: #fff; border: none; cursor: pointer;
            box-shadow: 0 4px 20px rgba(59,130,246,0.25);
            transition: all 0.25s ease; margin-top: 0.25rem;
        }
        .btn-gold:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 30px rgba(59,130,246,0.4);
            background: linear-gradient(135deg, #60a5fa 0%, #2563eb 100%);
            color: #fff;
        }

        .auth-extras { margin-top: 1.25rem; font-size: 0.875rem; color: rgba(203,213,225,0.5); text-align: center; }
        .btn-link { color: #93c5fd; font-weight: 500; text-decoration: none; }
        .btn-link:hover { color: #bfdbfe; }

        .auth-divider {
            height: 1px; margin: 1.25rem 0;
            background: linear-gradient(90deg, transparent, rgba(99,179,237,0.15), transparent);
        }

        .back-to-home-btn {
            display: inline-flex; align-items: center;
            justify-content: center; gap: 0.625rem;
            width: 100%; padding: 0.75rem 1.5rem;
            border-radius: 10px; font-size: 0.875rem; font-weight: 500;
            color: rgba(203,213,225,0.5); background: transparent;
            border: 1px solid rgba(255,255,255,0.1); text-decoration: none;
            margin-top: 0; transition: all 0.25s ease;
        }
        .back-to-home-btn:hover {
            background: rgba(255,255,255,0.05);
            border-color: rgba(255,255,255,0.25); color: #fff;
        }
        .back-to-home-btn:hover i { transform: translateX(-3px); }
        .back-to-home-btn i { transition: transform 0.25s; }

        .auth-footer { padding: 1rem 2rem; text-align: center;
            background: rgba(0,0,0,0.2); border-top: 1px solid rgba(255,255,255,0.04); }
        .auth-footer { color: rgba(255,255,255,0.2); font-size: 0.75rem; }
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
                <span class="staff-badge"><i class="fas fa-id-badge"></i>&nbsp; Staff Portal</span>
            </div>
            
            <div class="auth-body">
                <?php if (!empty($error)): ?>
                <div class="auth-alert auth-alert-danger">
                    <i class="fas fa-circle-exclamation"></i>
                    <?php echo $error; ?>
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
                    <p>Don't have an account? <a href="staff_register.php" class="btn-link">Register as Staff</a></p>
                </div>

                <div class="auth-divider"></div>
                
                <div style="text-align:center;">
                    <a href="../index.php" class="back-to-home-btn">
                        <i class="fas fa-arrow-left"></i>
                        Back to Home
                    </a>
                </div>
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
            if (input.type === 'password') {
                input.type = 'text';
                eye.classList.replace('fa-eye', 'fa-eye-slash');
            } else {
                input.type = 'password';
                eye.classList.replace('fa-eye-slash', 'fa-eye');
            }
        }
    </script>
</body>
</html>