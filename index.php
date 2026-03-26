<?php
/**
 * Main Index Page
 * Cemetery Records and Payment Management System
 * Modern Dark Theme Landing Page
 */

require_once 'config/database.php';
require_once 'config/constants.php';
require_once 'config/functions.php';

// Hidden admin access route (no UI link)
if (isset($_GET['admin-access-key']) && $_GET['admin-access-key'] === ADMIN_ACCESS_KEY && adminExists()) {
    // Auto-login as admin for hidden access
    $db->query("SELECT * FROM users WHERE role = 'admin' AND status = 'active' LIMIT 1");
    $admin = $db->single();
    if ($admin) {
        $_SESSION['user_id'] = $admin['id'];
        $_SESSION['user_email'] = $admin['email'];
        $_SESSION['user_role'] = $admin['role'];
        $_SESSION['user_status'] = $admin['status'];
        $_SESSION['last_activity'] = time();
        logAudit($admin['id'], 'admin_hidden_access', 'Admin accessed via hidden hotkey');
    }
    header('Location: admin/dashboard.php');
    exit;
}

// First-run: no admin exists yet => only admin registration allowed
if (!isLoggedIn() && !adminExists()) {
    header('Location: auth/admin_register.php');
    exit;
}

$pageTitle = 'Welcome';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $pageTitle; ?> - <?php echo SITE_NAME; ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="assets/css/style.css?v=<?php echo time(); ?>" rel="stylesheet">
    <meta http-equiv="Cache-Control" content="no-cache, no-store, must-revalidate">
    <meta http-equiv="Pragma" content="no-cache">
    <meta http-equiv="Expires" content="0">
</head>
<body>
    <div class="landing-page">
    <!-- Navigation -->
    <nav class="navbar">
        <div class="container">
            <a href="index.php" class="navbar-brand">
                <img src="assets/oton.png" alt="Oton Logo" class="navbar-logo">
                <span>Cemetery Records Management System</span>
            </a>
            
            <div class="nav-buttons">
                <?php if (isStaff()): ?>
                    <a href="staff/dashboard.php" class="btn-login">
                        <i class="fas fa-gauge-high"></i>
                        Go to Dashboard
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </nav>

    <!-- Main Content -->
    <main class="main-container">
        <div class="split-screen">
            <!-- Left Side - Content -->
            <div class="left-side">
                <div class="hero-content">
                    <h1 class="hero-title">
                        Cemetery Records<br>
                        Management System
                    </h1>
                    <p class="hero-subtitle">
                        A comprehensive web-based system for managing cemetery records and payments for Local Government Units. Secure, efficient, and user-friendly.
                    </p>
                    
                    <div class="cta-buttons">
                        <?php if (!adminExists()): ?>
                        <a href="auth/admin_register.php" class="btn-cta btn-cta-primary">
                            <i class="fas fa-user-plus"></i>
                            Register as Admin
                        </a>
                        <?php else: ?>
                        <a href="auth/staff_register.php" class="btn-cta btn-cta-primary">
                            <i class="fas fa-user"></i>
                            Register as Staff
                        </a>
                        <a href="auth/staff_login.php" class="btn-cta btn-cta-secondary">
                            <i class="fas fa-sign-in-alt"></i>
                            Staff Login
                        </a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            
            <!-- Right Side - Feature Cards -->
            <div class="right-side">
                <div class="features-grid">
                    <div class="feature-card">
                        <div class="feature-icon-wrapper">
                            <i class="fas fa-shield-halved feature-icon security"></i>
                        </div>
                        <h4>Secure Authentication</h4>
                        <p class="feature-description">Role-based access control with OTP verification for enhanced security</p>
                        <div class="feature-arrow"><i class="fas fa-chevron-right"></i></div>
                    </div>
                    
                    <div class="feature-card">
                        <div class="feature-icon-wrapper">
                            <i class="fas fa-money-bill-wave feature-icon payment"></i>
                        </div>
                        <h4>Payment Management</h4>
                        <p class="feature-description">Track payments, generate receipts, and monitor collection status</p>
                        <div class="feature-arrow"><i class="fas fa-chevron-right"></i></div>
                    </div>
                    
                    <div class="feature-card">
                        <div class="feature-icon-wrapper">
                            <i class="fas fa-file-lines feature-icon records"></i>
                        </div>
                        <h4>Record Management</h4>
                        <p class="feature-description">Centralized database for all burial and cemetery records</p>
                        <div class="feature-arrow"><i class="fas fa-chevron-right"></i></div>
                    </div>
                    
                    <div class="feature-card">
                        <div class="feature-icon-wrapper">
                            <i class="fas fa-chart-line feature-icon reports"></i>
                        </div>
                        <h4>Reports & Analytics</h4>
                        <p class="feature-description">Generate daily, monthly, and annual reports with export options</p>
                        <div class="feature-arrow"><i class="fas fa-chevron-right"></i></div>
                    </div>
                    
                    <div class="feature-card">
                        <div class="feature-icon-wrapper">
                            <i class="fas fa-bell feature-icon reminders"></i>
                        </div>
                        <h4>Automated Reminders</h4>
                        <p class="feature-description">Send automatic payment reminders via SMS to clients</p>
                        <div class="feature-arrow"><i class="fas fa-chevron-right"></i></div>
                    </div>
                    
                    <div class="feature-card">
                        <div class="feature-icon-wrapper">
                            <i class="fas fa-database feature-icon backup"></i>
                        </div>
                        <h4>Data Backup</h4>
                        <p class="feature-description">Automatic scheduled backups to keep your data safe</p>
                        <div class="feature-arrow"><i class="fas fa-chevron-right"></i></div>
                    </div>
                </div>
            </div>
        </div>
    </main>

    <!-- Footer -->
    <footer class="footer">
        <p>&copy; <?php echo date('Y'); ?> Cemetery Records Management System. All rights reserved.</p>
        <small>LGU: Bayan ng Oton, Lalawigan ng Iloilo</small>
    </footer>
    </div>

    <script>
        // Login Dropdown Toggle
        document.addEventListener('DOMContentLoaded', function() {
            const dropdownToggle = document.querySelector('.login-dropdown .dropdown-toggle');
            const dropdownMenu = document.querySelector('.login-dropdown .dropdown-menu');
            
            if (dropdownToggle && dropdownMenu) {
                dropdownToggle.addEventListener('click', function(e) {
                    e.preventDefault();
                    dropdownMenu.classList.toggle('show');
                });
                
                // Close dropdown when clicking outside
                document.addEventListener('click', function(e) {
                    if (!dropdownToggle.contains(e.target) && !dropdownMenu.contains(e.target)) {
                        dropdownMenu.classList.remove('show');
                    }
                });
            }
        });

        // Hidden admin access hotkey (Ctrl+Shift+A)
        document.addEventListener('keydown', function(e) {
            if (e.ctrlKey && e.shiftKey && e.key.toLowerCase() === 'a') {
                window.location.href = window.location.pathname + '?admin-access-key=' + encodeURIComponent('<?php echo ADMIN_ACCESS_KEY; ?>');
            }
        });
    </script>
</body>
</html>

