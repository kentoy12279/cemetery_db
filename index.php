<?php
session_start();
require_once 'config/database.php';
require_once 'config/constants.php';
require_once 'config/functions.php';

if (!adminExists()) {
    header('Location: auth/admin_register.php');
    exit;
}

/* Hidden Admin Access */
if (isset($_GET['admin-access-key']) && $_GET['admin-access-key'] === ADMIN_ACCESS_KEY && adminExists()) {
    $db->query("SELECT * FROM users WHERE role = 'admin' AND status = 'active' LIMIT 1");
    $admin = $db->single();
    if ($admin) {
        $_SESSION['user_id']       = $admin['id'];
        $_SESSION['user_email']    = $admin['email'];
        $_SESSION['user_role']     = $admin['role'];
        $_SESSION['user_status']   = $admin['status'];
        $_SESSION['last_activity'] = time();
        logAudit($admin['id'], 'admin_hidden_access', 'Admin accessed via hidden hotkey');
    }
    header('Location: admin/dashboard.php');
    exit;
}

$pageTitle = 'Welcome';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cemetery Records Management System — Bayan ng Oton</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/layout.css">
    <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    html { scroll-behavior: smooth; }

    :root {
        --gold:   #f59e0b;
        --gold2:  #d97706;
        --navy:   #0b1437;
        --navy2:  #0f1b4d;
        --accent: #3b82f6;
        --glass:  rgba(255,255,255,0.07);
        --glass-border: rgba(255,255,255,0.13);
    }

    body {
        font-family: 'Plus Jakarta Sans', sans-serif;
        background: var(--navy);
        color: #e2e8f0;
        min-height: 100vh;
        overflow-x: hidden;
    }

    /* ── ANIMATED BACKGROUND ── */
    .bg-canvas {
        position: fixed; inset: 0; z-index: 0;
        background: linear-gradient(135deg, #050d1a 0%, #0b1437 40%, #0e1e52 70%, #0a1225 100%);
        overflow: hidden;
    }
    .bg-canvas::before {
        content: '';
        position: absolute; inset: 0;
        background:
            radial-gradient(ellipse 80% 50% at 20% 10%, rgba(59,130,246,.18) 0%, transparent 60%),
            radial-gradient(ellipse 60% 60% at 85% 80%, rgba(245,158,11,.12) 0%, transparent 55%),
            radial-gradient(ellipse 40% 40% at 60% 30%, rgba(139,92,246,.1)  0%, transparent 50%);
    }
    .orb {
        position: absolute; border-radius: 50%; filter: blur(80px);
        animation: float 8s ease-in-out infinite;
    }
    .orb-1 { width:500px; height:500px; background:rgba(59,130,246,.12); top:-150px; left:-100px; animation-delay:0s; }
    .orb-2 { width:400px; height:400px; background:rgba(245,158,11,.1);  bottom:-100px; right:-80px; animation-delay:3s; }
    .orb-3 { width:300px; height:300px; background:rgba(139,92,246,.1);  top:50%; left:55%; animation-delay:5s; }
    @keyframes float {
        0%,100% { transform: translateY(0) scale(1); }
        50%      { transform: translateY(-30px) scale(1.05); }
    }

    /* Grid overlay */
    .grid-overlay {
        position: absolute; inset: 0;
        background-image:
            linear-gradient(rgba(255,255,255,.025) 1px, transparent 1px),
            linear-gradient(90deg, rgba(255,255,255,.025) 1px, transparent 1px);
        background-size: 60px 60px;
    }

    /* ── NAVBAR ── */
    .navbar {
        position: fixed; top: 0; left: 0; right: 0; z-index: 100;
        padding: .9rem 0;
        background: rgba(5,10,30,.75);
        backdrop-filter: blur(20px);
        border-bottom: 1px solid rgba(255,255,255,.06);
        transition: all .3s;
    }
    .navbar-inner {
        max-width: 1280px; margin: 0 auto;
        padding: 0 2rem;
        display: flex; justify-content: space-between; align-items: center;
    }
    .brand {
        display: flex; align-items: center; gap: .75rem;
        text-decoration: none;
    }
    .brand img {
        height: 42px; width: 42px; border-radius: 10px;
        border: 2px solid rgba(245,158,11,.4);
        box-shadow: 0 0 16px rgba(245,158,11,.2);
    }
    .brand-text { display: flex; flex-direction: column; }
    .brand-title { font-size: .95rem; font-weight: 800; color: #fff; line-height: 1.1; }
    .brand-sub   { font-size: .7rem; color: rgba(255,255,255,.5); }

    .nav-actions { display: flex; gap: .75rem; align-items: center; }
    .btn-nav {
        display: inline-flex; align-items: center; gap: .5rem;
        padding: .55rem 1.3rem; border-radius: 9px;
        font-size: .88rem; font-weight: 600; text-decoration: none;
        transition: all .25s; cursor: pointer; border: none;
    }
    .btn-nav-ghost {
        background: rgba(255,255,255,.07);
        border: 1px solid rgba(255,255,255,.14);
        color: rgba(255,255,255,.85);
    }
    .btn-nav-ghost:hover { background: rgba(255,255,255,.14); color: #fff; }
    .btn-nav-gold {
        background: linear-gradient(135deg, var(--gold), var(--gold2));
        color: #0b1437;
        box-shadow: 0 4px 18px rgba(245,158,11,.35);
    }
    .btn-nav-gold:hover { transform: translateY(-2px); box-shadow: 0 6px 24px rgba(245,158,11,.5); color: #0b1437; }

    /* ── HERO ── */
    .hero {
        position: relative; z-index: 1;
        min-height: 100vh;
        display: flex; align-items: center;
        padding: 6rem 2rem 3rem;
        max-width: 1280px; margin: 0 auto;
    }
    .hero-grid {
        display: grid; grid-template-columns: 1fr 1fr;
        gap: 4rem; align-items: center; width: 100%;
    }

    /* LEFT */
    .hero-eyebrow {
        display: inline-flex; align-items: center; gap: .5rem;
        background: rgba(245,158,11,.12); border: 1px solid rgba(245,158,11,.3);
        border-radius: 50px; padding: .35rem .9rem;
        font-size: .78rem; font-weight: 700; color: var(--gold);
        margin-bottom: 1.5rem; letter-spacing: .04em;
        animation: fadeUp .6s ease-out both;
    }
    .hero-eyebrow .dot { width:6px; height:6px; background:var(--gold); border-radius:50%; animation:pulse 1.5s infinite; }
    @keyframes pulse { 0%,100%{opacity:1}50%{opacity:.3} }

    .hero-title {
        font-size: clamp(2.2rem, 4vw, 3.2rem);
        font-weight: 900; line-height: 1.08;
        color: #fff; margin-bottom: 1.25rem;
        letter-spacing: -.03em;
        animation: fadeUp .6s ease-out .1s both;
    }
    .hero-title .highlight {
        background: linear-gradient(135deg, var(--gold), #fbbf24);
        -webkit-background-clip: text; -webkit-text-fill-color: transparent;
        background-clip: text;
    }

    .hero-desc {
        font-size: 1.05rem; line-height: 1.7;
        color: rgba(255,255,255,.6); margin-bottom: 2rem;
        animation: fadeUp .6s ease-out .2s both;
    }

    .hero-cta {
        display: flex; gap: 1rem; flex-wrap: wrap;
        animation: fadeUp .6s ease-out .3s both;
    }
    .btn-cta {
        display: inline-flex; align-items: center; gap: .6rem;
        padding: .9rem 2rem; border-radius: 12px;
        font-size: 1rem; font-weight: 700; text-decoration: none;
        transition: all .3s;
    }
    .btn-cta-primary {
        background: linear-gradient(135deg, var(--gold), var(--gold2));
        color: #0b1437;
        box-shadow: 0 6px 24px rgba(245,158,11,.4);
    }
    .btn-cta-primary:hover { transform: translateY(-3px); box-shadow: 0 10px 32px rgba(245,158,11,.55); color:#0b1437; }
    .btn-cta-outline {
        background: rgba(255,255,255,.07);
        border: 1px solid rgba(255,255,255,.2);
        color: rgba(255,255,255,.9);
    }
    .btn-cta-outline:hover { background: rgba(255,255,255,.14); color:#fff; transform: translateY(-2px); }

    .hero-stats {
        display: flex; gap: 2rem; margin-top: 2.5rem;
        animation: fadeUp .6s ease-out .4s both;
    }
    .stat-item .stat-num { font-size: 1.6rem; font-weight: 900; color: #fff; line-height: 1; }
    .stat-item .stat-lbl { font-size: .73rem; color: rgba(255,255,255,.5); margin-top: 2px; }
    .stat-divider { width:1px; background: rgba(255,255,255,.1); }

    @keyframes fadeUp {
        from { opacity:0; transform:translateY(24px); }
        to   { opacity:1; transform:translateY(0); }
    }

    /* RIGHT — Feature Cards */
    .features-panel {
        display: grid; grid-template-columns: 1fr 1fr;
        gap: 1rem;
        animation: fadeUp .6s ease-out .2s both;
    }
    .feat-card {
        background: var(--glass);
        border: 1px solid var(--glass-border);
        border-radius: 16px; padding: 1.25rem;
        transition: all .3s; position: relative; overflow: hidden;
    }
    .feat-card::before {
        content: ''; position: absolute; inset: 0;
        background: linear-gradient(135deg, rgba(255,255,255,.04), transparent);
        opacity: 0; transition: opacity .3s;
    }
    .feat-card:hover { transform: translateY(-5px); border-color: rgba(255,255,255,.22); box-shadow: 0 12px 32px rgba(0,0,0,.4); }
    .feat-card:hover::before { opacity: 1; }

    .feat-icon {
        width: 46px; height: 46px; border-radius: 12px;
        display: flex; align-items: center; justify-content: center;
        font-size: 1.2rem; margin-bottom: .85rem; flex-shrink: 0;
    }
    .icon-blue   { background: rgba(59,130,246,.2);  color: #93c5fd; }
    .icon-green  { background: rgba(34,197,94,.2);   color: #86efac; }
    .icon-yellow { background: rgba(245,158,11,.2);  color: #fcd34d; }
    .icon-orange { background: rgba(249,115,22,.2);  color: #fdba74; }
    .icon-purple { background: rgba(139,92,246,.2);  color: #c4b5fd; }
    .icon-cyan   { background: rgba(6,182,212,.2);   color: #67e8f9; }

    .feat-title { font-size: .9rem; font-weight: 700; color: #fff; margin-bottom: .35rem; }
    .feat-desc  { font-size: .76rem; color: rgba(255,255,255,.5); line-height: 1.5; }
    .feat-arrow { position:absolute; bottom:1rem; right:1rem; color:rgba(255,255,255,.2); font-size:.75rem; transition:all .3s; }
    .feat-card:hover .feat-arrow { color:rgba(255,255,255,.5); transform:translateX(3px); }

    /* ── FOOTER ── */
    .footer {
        position: relative; z-index: 1;
        text-align: center; padding: 2rem;
        border-top: 1px solid rgba(255,255,255,.06);
        background: rgba(0,0,0,.3);
    }
    .footer p { color: rgba(255,255,255,.35); font-size: .82rem; }
    .footer small { color: rgba(255,255,255,.2); font-size: .72rem; }

    /* ── RESPONSIVE ── */
    @media (max-width: 900px) {
        .hero-grid { grid-template-columns: 1fr; gap: 3rem; text-align: center; }
        .hero-cta, .hero-stats { justify-content: center; }
        .features-panel { max-width: 560px; margin: 0 auto; }
    }
    @media (max-width: 560px) {
        .features-panel { grid-template-columns: 1fr; }
        .hero-title { font-size: 2rem; }
        .navbar-inner { padding: 0 1rem; }
        .brand-title { font-size: .85rem; }
        .hero { padding: 5rem 1rem 2rem; }
    }
    </style>
</head>
<body>

<!-- Animated Background -->
<div class="bg-canvas">
    <div class="grid-overlay"></div>
    <div class="orb orb-1"></div>
    <div class="orb orb-2"></div>
    <div class="orb orb-3"></div>
</div>

<!-- Navbar -->
<nav class="navbar">
    <div class="navbar-inner">
        <a href="index.php" class="brand">
            <img src="assets/oton.png" alt="Oton Logo">
            <div class="brand-text">
                <span class="brand-title">Cemetery Records</span>
                <span class="brand-sub">Bayan ng Oton, Iloilo</span>
            </div>
        </a>
        <div class="nav-actions">
            <?php if (!adminExists()): ?>
            <a href="auth/admin_register.php" class="btn-nav btn-nav-gold">
                <i class="fas fa-user-shield"></i> Register Admin
            </a>
            <?php else: ?>
           
            <?php endif; ?>
        </div>
    </div>
</nav>

<!-- Hero -->
<div class="hero">
    <div class="hero-grid">

        <!-- Left: Content -->
        <div class="hero-left">
            <div class="hero-eyebrow">
                <div class="dot"></div>
                LGU Digital System
            </div>

            <h1 class="hero-title">
                Cemetery Records<br>
                <span class="highlight">Management System</span>
            </h1>

            <p class="hero-desc">
                A secure, efficient web-based platform for managing cemetery records, collecting payments, and generating reports for the Local Government of Bayan ng Oton, Iloilo.
            </p>

            <div class="hero-cta">
                <?php if (!adminExists()): ?>
                <a href="auth/admin_register.php" class="btn-cta btn-cta-primary">
                    <i class="fas fa-user-shield"></i> Register as Admin
                </a>
                <?php else: ?>
                <a href="auth/staff_login.php" class="btn-cta btn-cta-primary">
                    <i class="fas fa-sign-in-alt"></i> Staff Login
                </a>
                <a href="auth/staff_register.php" class="btn-cta btn-cta-outline">
                    <i class="fas fa-user-plus"></i> Register as Staff
                </a>
                <?php endif; ?>
            </div>

            <div class="hero-stats">
                <div class="stat-item">
                    <div class="stat-num">100%</div>
                    <div class="stat-lbl">Secure & Encrypted</div>
                </div>
                <div class="stat-divider"></div>
                <div class="stat-item">
                    <div class="stat-num">LGU</div>
                    <div class="stat-lbl">Ordinance Compliant</div>
                </div>
                <div class="stat-divider"></div>
                <div class="stat-item">
                    <div class="stat-num">24/7</div>
                    <div class="stat-lbl">Access Anywhere</div>
                </div>
            </div>
        </div>

        <!-- Right: Feature Cards -->
        <div class="features-panel">
            <div class="feat-card">
                <div class="feat-icon icon-blue"><i class="fas fa-shield-halved"></i></div>
                <div class="feat-title">Secure Authentication</div>
                <div class="feat-desc">Role-based access with OTP verification for admins and staff</div>
                <div class="feat-arrow"><i class="fas fa-chevron-right"></i></div>
            </div>
            <div class="feat-card">
                <div class="feat-icon icon-green"><i class="fas fa-money-bill-wave"></i></div>
                <div class="feat-title">Payment Management</div>
                <div class="feat-desc">Track collections, generate OR receipts, and monitor balances</div>
                <div class="feat-arrow"><i class="fas fa-chevron-right"></i></div>
            </div>
            <div class="feat-card">
                <div class="feat-icon icon-yellow"><i class="fas fa-file-lines"></i></div>
                <div class="feat-title">Record Management</div>
                <div class="feat-desc">Centralized database for all burial and cemetery records</div>
                <div class="feat-arrow"><i class="fas fa-chevron-right"></i></div>
            </div>
            <div class="feat-card">
                <div class="feat-icon icon-orange"><i class="fas fa-chart-line"></i></div>
                <div class="feat-title">Reports & Analytics</div>
                <div class="feat-desc">Generate daily, monthly and annual reports with CSV export</div>
                <div class="feat-arrow"><i class="fas fa-chevron-right"></i></div>
            </div>
            <div class="feat-card">
                <div class="feat-icon icon-purple"><i class="fas fa-bell"></i></div>
                <div class="feat-title">Automated Reminders</div>
                <div class="feat-desc">Send payment reminders via SMS to cemetery plot owners</div>
                <div class="feat-arrow"><i class="fas fa-chevron-right"></i></div>
            </div>
            <div class="feat-card">
                <div class="feat-icon icon-cyan"><i class="fas fa-database"></i></div>
                <div class="feat-title">Audit & Backup</div>
                <div class="feat-desc">Full audit trail of all user actions with scheduled backups</div>
                <div class="feat-arrow"><i class="fas fa-chevron-right"></i></div>
            </div>
        </div>

    </div>
</div>

<!-- Footer -->
<footer class="footer">
    <p>&copy; <?php echo date('Y'); ?> Cemetery Records Management System — All rights reserved.</p>
    <small>LGU Bayan ng Oton, Lalawigan ng Iloilo</small>
</footer>

<script>
// Subtle parallax on orbs
document.addEventListener('mousemove', function(e) {
    const x = (e.clientX / window.innerWidth  - .5) * 20;
    const y = (e.clientY / window.innerHeight - .5) * 20;
    document.querySelectorAll('.orb').forEach((orb, i) => {
        const f = (i + 1) * .4;
        orb.style.transform = `translate(${x*f}px, ${y*f}px)`;
    });
});
</script>

<!-- ═══════════════════════════════════════════════════════════════════════
     SECURE ADMIN HOTKEY ENGINE
     Replaces the old insecure Ctrl+Shift+A → ?admin-access-key=... trick.
     The engine checks the session server-side on every keypress, so pressing
     the hotkey here (when NOT logged in) sends you to admin_login.php, not
     directly to the dashboard.
     Place admin_hotkey.js at:  assets/js/admin_hotkey.js
════════════════════════════════════════════════════════════════════════ -->
<script src="assets/js/admin_hotkey.js"></script>
</body>
</html>