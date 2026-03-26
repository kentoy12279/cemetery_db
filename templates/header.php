<?php // This file is meant to be included ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $pageTitle ?? 'Dashboard'; ?> - <?php echo SITE_NAME; ?></title>
    
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <!-- Google Fonts - Poppins -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    
    <!-- Custom CSS -->
    <link href="../assets/css/style.css" rel="stylesheet">
    
    <!-- Dashboard CSS -->
    <link href="../assets/css/dashboard.css" rel="stylesheet">
</head>
<body>
    <?php if (!isset($authPage) || !$authPage): ?>
    
    <!-- Main Layout Container -->
    <div id="layoutSidenav">
        
        <!-- Sidebar - Fixed Left -->
        <div id="layoutSidenav_nav">
            <nav class="sb-sidenav" id="sidenavAccordion">
                <!-- Sidebar Header with Brand -->
                <div class="sb-sidenav-header">
                    <div class="sidebar-brand-container">
                        <img src="../assets/oton.png" alt="Logo" class="sidebar-brand-logo">
                        <div class="sidebar-brand-text">
                            <span class="sidebar-brand-name">Cemetery System</span>
                            <span class="sidebar-brand-subtitle">Bayan ng Oton</span>
                        </div>
                    </div>
                </div>
                
                <div class="sb-sidenav-menu">
                    <div class="nav">
                        <?php if (isAdmin()): ?>
                        <a class="nav-link" href="../admin/dashboard.php">
                            <div class="sb-nav-link-icon"><i class="fas fa-tachometer-alt"></i></div>
                            <span>Dashboard</span>
                        </a>
                        <a class="nav-link" href="../admin/records.php">
                            <div class="sb-nav-link-icon"><i class="fas fa-folder"></i></div>
                            <span>Records</span>
                        </a>
                        <a class="nav-link" href="../admin/verify_payments.php">
                            <div class="sb-nav-link-icon"><i class="fas fa-check-circle"></i></div>
                            <span>Verify Payments</span>
                            <?php if (isset($stats['pending_payments']) && $stats['pending_payments'] > 0): ?>
                            <span class="badge bg-warning text-dark ms-auto"><?php echo $stats['pending_payments']; ?></span>
                            <?php endif; ?>
                        </a>
                        <a class="nav-link" href="../admin/payment_history.php">
                            <div class="sb-nav-link-icon"><i class="fas fa-history"></i></div>
                            <span>Payments History</span>
                        </a>
                        <a class="nav-link" href="../admin/staff_approval.php">
                            <div class="sb-nav-link-icon"><i class="fas fa-user-check"></i></div>
                            <span>Staff Approval</span>
                            <?php if (isset($stats['pending_staff']) && $stats['pending_staff'] > 0): ?>
                            <span class="badge bg-warning text-dark ms-auto"><?php echo $stats['pending_staff']; ?></span>
                            <?php endif; ?>
                        </a>
                        <a class="nav-link" href="../admin/reports.php">
                            <div class="sb-nav-link-icon"><i class="fas fa-chart-line"></i></div>
                            <span>Reports</span>
                        </a>
                        <a class="nav-link" href="../admin/unlock_record.php">
                            <div class="sb-nav-link-icon"><i class="fas fa-unlock"></i></div>
                            <span>Unlock Records</span>
                        </a>
                        <a class="nav-link" href="../admin/audit_logs.php">
                            <div class="sb-nav-link-icon"><i class="fas fa-journal-text"></i></div>
                            <span>Audit Logs</span>
                        </a>
                        <a class="nav-link" href="../admin/backup.php">
                            <div class="sb-nav-link-icon"><i class="fas fa-download"></i></div>
                            <span>Backup</span>
                        </a>
                        <a class="nav-link" href="../admin/reminders.php">
                            <div class="sb-nav-link-icon"><i class="fas fa-bell"></i></div>
                            <span>Reminders</span>
                        </a>
                        <a class="nav-link" href="../admin/settings.php">
                            <div class="sb-nav-link-icon"><i class="fas fa-cog"></i></div>
                            <span>Settings</span>
                        </a>
                        <?php elseif (isStaff()): ?>
                        <!-- Restricted Sidebar for Staff - Dark Navy Visual -->
                        <a class="nav-link" href="../staff/dashboard.php">
                            <div class="sb-nav-link-icon"><i class="fas fa-tachometer-alt"></i></div>
                            <span>Dashboard</span>
                        </a>
                        <div class="sb-sidenav-heading">Records</div>
                        <a class="nav-link" href="../staff/view_records.php">
                            <div class="sb-nav-link-icon"><i class="fas fa-folder-open"></i></div>
                            <span>View Records</span>
                        </a>
                        <a class="nav-link" href="../staff/add_record.php">
                            <div class="sb-nav-link-icon"><i class="fas fa-plus-circle"></i></div>
                            <span>Add New Record</span>
                        </a>
                        <div class="sb-sidenav-heading">Payments</div>
                        <a class="nav-link" href="../staff/add_payment.php">
                            <div class="sb-nav-link-icon"><i class="fas fa-plus-square"></i></div>
                            <span>Add Payment</span>
                        </a>
                        <a class="nav-link" href="../staff/payments_history.php">
                            <div class="sb-nav-link-icon"><i class="fas fa-history"></i></div>
                            <span>Payment History</span>
                        </a>
                        <a class="nav-link" href="../staff/staff_reports.php">
                            <div class="sb-nav-link-icon"><i class="fas fa-chart-bar"></i></div>
                            <span>Reports</span>
                        </a>
                        <a class="nav-link" href="../staff/staff_records.php">
                            <div class="sb-nav-link-icon"><i class="fas fa-calendar-check"></i></div>
                            <span>Reminders</span>
                        </a>
                        <div class="sb-sidenav-heading">Account</div>
                        <a class="nav-link" href="../staff/profile.php">
                            <div class="sb-nav-link-icon"><i class="fas fa-user"></i></div>
                            <span>Profile</span>
                        </a>
                        <a class="nav-link" href="../staff/logout.php">
                            <div class="sb-nav-link-icon"><i class="fas fa-sign-out-alt"></i></div>
                            <span>Logout</span>
                        </a>
                        <?php endif; ?>
                    </div>
                </div>
            </nav>
        </div>
        
        <!-- Main Content Area -->
        <div id="layoutSidenav_content">
            
            <!-- Top Navbar -->
            <nav class="sb-topnav navbar navbar-expand bg-white">
                <div class="container-fluid px-3">
                    <!-- Sidebar is now fixed/always visible - no toggle needed -->
                    <a href="<?php echo isAdmin() ? '../admin/dashboard.php' : '../staff/dashboard.php'; ?>" class="navbar-brand d-flex align-items-center">
                        <img src="../assets/oton.png" alt="Logo" class="navbar-logo" style="height: 35px; width: auto;">
                        <span class="navbar-system-name">Cemetery Records Management System</span>
                    </a>
                    <div class="navbar-nav ms-auto align-items-center">
                        <!-- Date Badge -->
                        <span class="badge bg-light text-dark me-3 py-2">
                            <i class="fas fa-calendar-alt me-1"></i>
                            <?php echo date('F j, Y'); ?>
                        </span>
                        
                        <!-- Notification Bell -->
                        <?php if (isLoggedIn()): ?>
                        <?php 
                        $unreadCount = getUnreadNotificationCount($_SESSION['user_id']);
                        $recentNotifications = getNotifications($_SESSION['user_id'], 5, false);
                        ?>
                        <div class="notification-container dropdown">
                            <button type="button" class="notification-bell" id="notificationBell" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">
                                <i class="fas fa-bell"></i>
                                <?php if ($unreadCount > 0): ?>
                                <span class="notification-badge-count" id="notificationBadge"><?php echo $unreadCount > 99 ? '99+' : $unreadCount; ?></span>
                                <?php else: ?>
                                <span class="notification-badge-count hidden" id="notificationBadge"></span>
                                <?php endif; ?>
                            </button>
                            
                            <!-- Notification Dropdown -->
                            <div class="notification-dropdown dropdown-menu" id="notificationDropdown">
                                <div class="notification-dropdown-header">
                                    <h6 class="notification-dropdown-title">Notifications</h6>
                                    <a href="#" class="notification-mark-all-read" onclick="markAllNotificationsRead(event)">Mark all as read</a>
                                </div>
                                <div class="notification-dropdown-body" id="notificationList">
                                    <?php if (!empty($recentNotifications)): ?>
                                    <ul class="notification-list">
                                        <?php foreach ($recentNotifications as $notif): ?>
                                        <li class="notification-item <?php echo $notif['is_read'] ? '' : 'unread'; ?>" 
                                            onclick="handleNotificationClick(<?php echo $notif['id']; ?>, '<?php echo addslashes($notif['link'] ?? ''); ?>')">
                                            <div class="notification-icon <?php 
                                                echo $notif['type'] === 'payment_overdue' ? 'payment-overdue' : 
                                                    ($notif['type'] === 'payment_due' ? 'payment-due' : 
                                                    ($notif['type'] === 'staff_pending' ? 'staff-pending' : 
                                                    ($notif['type'] === 'payment_confirmed' ? 'payment-confirmed' : 'default'))); 
                                            ?>">
                                                <i class="fas <?php 
                                                    echo $notif['type'] === 'payment_overdue' ? 'fa-exclamation-triangle' : 
                                                        ($notif['type'] === 'payment_due' ? 'fa-clock' : 
                                                        ($notif['type'] === 'staff_pending' ? 'fa-user-clock' : 
                                                        ($notif['type'] === 'payment_confirmed' ? 'fa-check-circle' : 'fa-bell'))); 
                                                ?>"></i>
                                            </div>
                                            <div class="notification-content">
                                                <div class="notification-title"><?php echo htmlspecialchars($notif['title']); ?></div>
                                                <div class="notification-message"><?php echo htmlspecialchars($notif['message']); ?></div>
                                                <div class="notification-time"><?php echo timeAgo($notif['created_at']); ?></div>
                                            </div>
                                        </li>
                                        <?php endforeach; ?>
                                    </ul>
                                    <?php else: ?>
                                    <div class="notification-empty">
                                        <div class="notification-empty-icon">
                                            <i class="fas fa-bell-slash"></i>
                                        </div>
                                        <p class="notification-empty-text">No notifications yet</p>
                                    </div>
                                    <?php endif; ?>
                                </div>
                                <div class="notification-dropdown-footer">
                                    <a href="#" class="notification-view-all">View All Notifications</a>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Click outside backdrop - outside navbar for proper positioning -->
                        <div class="notification-backdrop-global" id="notificationBackdrop"></div>
                        <?php endif; ?>
                        
                        <!-- User Dropdown -->
                        <li class="nav-item dropdown">
                            <a class="nav-link dropdown-toggle d-flex align-items-center" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                                <div class="user-avatar me-2">
                                    <i class="fas fa-user-circle fa-lg text-primary"></i>
                                </div>
                                <span class="d-none d-md-inline"><?php echo isStaff() ? 'Staff Member' : htmlspecialchars($_SESSION['user_email']); ?></span>
                                <span class="badge bg-primary ms-2"><?php echo isAdmin() ? 'Admin' : 'Staff'; ?></span>
                            </a>
                            <ul class="dropdown-menu dropdown-menu-end">
                                <li><span class="dropdown-item-text text-muted small">Logged in as: <?php echo isStaff() ? htmlspecialchars($_SESSION['user_email']) : htmlspecialchars($_SESSION['user_email']); ?></span></li>
                                <li><hr class="dropdown-divider" /></li>
                                <li><a class="dropdown-item confirm-logout" href="../auth/logout.php"><i class="fas fa-power-off me-2"></i>Logout</a></li>
                            </ul>
                        </li>
                    </div>
                </div>
            </nav>

            <!-- Main Content -->
            <main>
                <div class="container-fluid px-4">
                    <?php if (!isset($hidePageTitle) || !$hidePageTitle): ?>
                    <?php if (isset($pageDescription) && !empty($pageDescription)): ?>
                    <p class="text-muted mb-3"><?php echo $pageDescription; ?></p>
                    <?php endif; ?>
                    <?php endif; ?>
    <?php else: ?>
    <!-- Auth pages don't have sidebar -->
    <?php endif; ?>