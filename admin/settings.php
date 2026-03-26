<?php
/**
 * Admin - Settings
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Settings';
$pageDescription = '';

$error = '';
$success = '';

// Save general settings
if (isset($_POST['save_general'])) {
    try {
        $siteName = sanitize($_POST['site_name'] ?? SITE_NAME);
        $siteEmail = sanitize($_POST['site_email'] ?? '');
        
        // Update site_name
        $db->query("SELECT id FROM settings WHERE setting_key = 'site_name'");
        if ($db->single()) {
            $db->query("UPDATE settings SET setting_value = :value WHERE setting_key = 'site_name'");
        } else {
            $db->query("INSERT INTO settings (setting_key, setting_value, description) VALUES ('site_name', :value, 'Site name')");
        }
        $db->bind(':value', $siteName);
        $db->execute();
        
        // Update site_email
        $db->query("SELECT id FROM settings WHERE setting_key = 'site_email'");
        if ($db->single()) {
            $db->query("UPDATE settings SET setting_value = :value WHERE setting_key = 'site_email'");
        } else {
            $db->query("INSERT INTO settings (setting_key, setting_value, description) VALUES ('site_email', :value, 'Site contact email')");
        }
        $db->bind(':value', $siteEmail);
        $db->execute();
        
        logAudit($_SESSION['user_id'], 'update_settings', "Updated general settings");
        $success = 'General settings saved successfully!';
    } catch (Exception $e) {
        $error = 'Failed to save general settings: ' . $e->getMessage();
    }
}

// Save payment settings
if (isset($_POST['save_payment'])) {
    try {
        $defaultDueDays = (int)($_POST['default_due_days'] ?? 30);
        $enableReminders = isset($_POST['enable_reminders']) ? true : false;
        $reminderDaysBefore = (int)($_POST['reminder_days_before'] ?? 7);
        
        $paymentSettings = json_encode([
            'default_due_days' => $defaultDueDays,
            'enable_reminders' => $enableReminders,
            'reminder_days_before' => $reminderDaysBefore
        ]);
        
        $db->query("SELECT id FROM settings WHERE setting_key = 'payment_settings'");
        if ($db->single()) {
            $db->query("UPDATE settings SET setting_value = :value WHERE setting_key = 'payment_settings'");
        } else {
            $db->query("INSERT INTO settings (setting_key, setting_value, description) VALUES ('payment_settings', :value, 'Payment configuration')");
        }
        $db->bind(':value', $paymentSettings);
        $db->execute();
        
        logAudit($_SESSION['user_id'], 'update_settings', "Updated payment settings");
        $success = 'Payment settings saved successfully!';
    } catch (Exception $e) {
        $error = 'Failed to save payment settings: ' . $e->getMessage();
    }
}

// Save notification settings
if (isset($_POST['save_notification'])) {
    try {
        $emailNotifications = isset($_POST['email_notifications']) ? true : false;
        $paymentAlerts = isset($_POST['payment_alerts']) ? true : false;
        $staffApprovalAlerts = isset($_POST['staff_approval_alerts']) ? true : false;
        
        $notificationSettings = json_encode([
            'email_notifications' => $emailNotifications,
            'payment_alerts' => $paymentAlerts,
            'staff_approval_alerts' => $staffApprovalAlerts
        ]);
        
        $db->query("SELECT id FROM settings WHERE setting_key = 'notification_settings'");
        if ($db->single()) {
            $db->query("UPDATE settings SET setting_value = :value WHERE setting_key = 'notification_settings'");
        } else {
            $db->query("INSERT INTO settings (setting_key, setting_value, description) VALUES ('notification_settings', :value, 'Notification configuration')");
        }
        $db->bind(':value', $notificationSettings);
        $db->execute();
        
        logAudit($_SESSION['user_id'], 'update_settings', "Updated notification settings");
        $success = 'Notification settings saved successfully!';
    } catch (Exception $e) {
        $error = 'Failed to save notification settings: ' . $e->getMessage();
    }
}

// Get current settings
$db->query("SELECT * FROM settings");
$allSettings = $db->resultSet();

$settings = [];
foreach ($allSettings as $setting) {
    $settings[$setting['setting_key']] = $setting['setting_value'];
}

$siteName = $settings['site_name'] ?? SITE_NAME;
$siteEmail = $settings['site_email'] ?? '';
$paymentSettings = isset($settings['payment_settings']) ? json_decode($settings['payment_settings'], true) : ['default_due_days' => 30, 'enable_reminders' => true, 'reminder_days_before' => 7];
$notificationSettings = isset($settings['notification_settings']) ? json_decode($settings['notification_settings'], true) : ['email_notifications' => true, 'payment_alerts' => true, 'staff_approval_alerts' => true];
?>

<?php include_once __DIR__ . '/../templates/header.php'; ?>

<!-- Page Header - Compact -->
<div class="page-header-compact">
    <div>
        <h4 class="page-header-title">Settings</h4>
    </div>
    <span class="badge bg-secondary">System</span>
</div>

<?php if (!empty($error)): ?>
<div class="alert alert-danger alert-dismissible fade show" role="alert">
    <i class="fas fa-exclamation-circle me-2"></i><?php echo $error; ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<?php if (!empty($success)): ?>
<div class="alert alert-success alert-dismissible fade show" role="alert">
    <i class="fas fa-check-circle me-2"></i><?php echo $success; ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<!-- General Settings -->
<div class="card mb-4">
    <div class="card-header">
        <h5 class="mb-0"><i class="fas fa-cog me-2"></i>General Settings</h5>
    </div>
    <div class="card-body">
        <form method="POST" action="" class="row g-3">
            <div class="col-md-6">
                <label for="site_name" class="form-label">Site Name</label>
                <input type="text" class="form-control" id="site_name" name="site_name" value="<?php echo htmlspecialchars($siteName); ?>">
            </div>
            <div class="col-md-6">
                <label for="site_email" class="form-label">Contact Email</label>
                <input type="email" class="form-control" id="site_email" name="site_email" value="<?php echo htmlspecialchars($siteEmail); ?>" placeholder="admin@example.com">
            </div>
            <div class="col-12">
                <button type="submit" name="save_general" class="btn btn-primary">
                    <i class="fas fa-save me-2"></i>Save General Settings
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Payment Settings -->
<div class="card mb-4">
    <div class="card-header">
        <h5 class="mb-0"><i class="fas fa-money-bill-wave me-2"></i>Payment Settings</h5>
    </div>
    <div class="card-body">
        <form method="POST" action="" class="row g-3">
            <div class="col-md-4">
                <label for="default_due_days" class="form-label">Default Due Days</label>
                <input type="number" class="form-control" id="default_due_days" name="default_due_days" value="<?php echo $paymentSettings['default_due_days'] ?? 30; ?>" min="1" max="365">
                <div class="form-text">Number of days before payment is due</div>
            </div>
            <div class="col-md-4">
                <label for="reminder_days_before" class="form-label">Reminder Days Before Due</label>
                <input type="number" class="form-control" id="reminder_days_before" name="reminder_days_before" value="<?php echo $paymentSettings['reminder_days_before'] ?? 7; ?>" min="1" max="30">
                <div class="form-text">Days before due date to send reminder</div>
            </div>
            <div class="col-md-4">
                <div class="form-check form-switch mt-4">
                    <input class="form-check-input" type="checkbox" id="enable_reminders" name="enable_reminders" <?php echo !empty($paymentSettings['enable_reminders']) ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="enable_reminders">Enable Payment Reminders</label>
                </div>
            </div>
            <div class="col-12">
                <button type="submit" name="save_payment" class="btn btn-primary">
                    <i class="fas fa-save me-2"></i>Save Payment Settings
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Notification Settings -->
<div class="card mb-4">
    <div class="card-header">
        <h5 class="mb-0"><i class="fas fa-bell me-2"></i>Notification Settings</h5>
    </div>
    <div class="card-body">
        <form method="POST" action="" class="row g-3">
            <div class="col-md-4">
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" id="email_notifications" name="email_notifications" <?php echo !empty($notificationSettings['email_notifications']) ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="email_notifications">Email Notifications</label>
                </div>
                <div class="form-text">Receive email notifications for system events</div>
            </div>
            <div class="col-md-4">
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" id="payment_alerts" name="payment_alerts" <?php echo !empty($notificationSettings['payment_alerts']) ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="payment_alerts">Payment Alerts</label>
                </div>
                <div class="form-text">Get notified about pending and overdue payments</div>
            </div>
            <div class="col-md-4">
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" id="staff_approval_alerts" name="staff_approval_alerts" <?php echo !empty($notificationSettings['staff_approval_alerts']) ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="staff_approval_alerts">Staff Approval Alerts</label>
                </div>
                <div class="form-text">Get notified about new staff registration requests</div>
            </div>
            <div class="col-12">
                <button type="submit" name="save_notification" class="btn btn-primary">
                    <i class="fas fa-save me-2"></i>Save Notification Settings
                </button>
            </div>
        </form>
    </div>
</div>

<!-- System Info -->
<div class="card">
    <div class="card-header">
        <h5 class="mb-0"><i class="fas fa-info-circle me-2"></i>System Information</h5>
    </div>
    <div class="card-body">
        <div class="row">
            <div class="col-md-6">
                <p class="mb-2"><strong>System Name:</strong> <?php echo htmlspecialchars(SITE_NAME); ?></p>
                <p class="mb-2"><strong>PHP Version:</strong> <?php echo phpversion(); ?></p>
                <p class="mb-2"><strong>Database:</strong> MySQL</p>
            </div>
            <div class="col-md-6">
                <p class="mb-2"><strong>Total Records:</strong> 
                    <?php 
                    $db->query("SELECT COUNT(*) as count FROM cemetery_records");
                    echo $db->single()['count'] ?? 0;
                    ?>
                </p>
                <p class="mb-2"><strong>Total Payments:</strong> 
                    <?php 
                    $db->query("SELECT COUNT(*) as count FROM payments");
                    echo $db->single()['count'] ?? 0;
                    ?>
                </p>
                <p class="mb-2"><strong>Total Users:</strong> 
                    <?php 
                    $db->query("SELECT COUNT(*) as count FROM users");
                    echo $db->single()['count'] ?? 0;
                    ?>
                </p>
            </div>
        </div>
    </div>
</div>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>
