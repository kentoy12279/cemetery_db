<?php
/**
 * Admin - Payment Reminders Management
 * Cemetery Records and Payment Management System
 * Bayan ng Oton, Iloilo
 * 
 * Enhanced with:
 * - Exact due dates display
 * - Yearly payment schedule
 * - Notification timestamp tracking
 * - Detailed reminder information
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';
require_once __DIR__ . '/../config/reminder_functions.php';

requireAdmin();

$pageTitle = 'Payment Reminders';
$pageDescription = '';

// Auto-update overdue payments on page load
autoUpdateOverduePayments();

// Get categorized payments
$categorizedPayments = getCategorizedPayments();
$reminderStats = getReminderStats();

// Handle manual reminder sending
$message = '';
$messageType = '';

if (isset($_POST['send_reminder'])) {
    $paymentId = (int)$_POST['payment_id'];
    $reminderType = $_POST['reminder_type'] ?? 'email';
    
    // Get payment details
    $db->query("SELECT p.*, cr.deceased_name, cr.lot_number, cr.payer_name, cr.payer_contact, cr.payer_email
                FROM payments p 
                JOIN cemetery_records cr ON p.record_id = cr.id
                WHERE p.id = :id");
    $db->bind(':id', $paymentId);
    $payment = $db->single();
    
    if ($payment) {
        $isOverdue = strtotime($payment['due_date']) < time();
        $daysUntilDue = floor((strtotime($payment['due_date']) - time()) / (60 * 60 * 24));
        $reminderTypeLabel = $isOverdue ? 'Overdue Payment Reminder' : 'Upcoming Due Date Reminder';
        
        if ($reminderType === 'email' && !empty($payment['payer_email'])) {
            $subject = "Cemetery Payment Reminder - {$payment['or_number']}";
            
            // Enhanced email with detailed information
            $messageContent = "
            <html>
            <head>
                <style>
                    body { font-family: Arial, sans-serif; line-height: 1.6; }
                    .container { max-width: 600px; margin: 0 auto; padding: 20px; }
                    .header { background-color: #2c3e50; color: white; padding: 20px; text-align: center; }
                    .content { padding: 20px; background-color: #f9f9f9; }
                    .details { margin: 20px 0; }
                    .detail-row { display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #eee; }
                    .detail-label { font-weight: bold; color: #555; }
                    .schedule { background: white; padding: 15px; border-radius: 5px; margin-top: 15px; }
                    .footer { padding: 10px; text-align: center; font-size: 12px; color: #777; }
                </style>
            </head>
            <body>
                <div class='container'>
                    <div class='header'>
                        <h2>Cemetery Records Management System</h2>
                        <p>Bayan ng Oton, Iloilo</p>
                    </div>
                    <div class='content'>
                        <h3>$reminderTypeLabel</h3>
                        <div class='details'>
                            <div class='detail-row'>
                                <span class='detail-label'>OR Number:</span>
                                <span>{$payment['or_number']}</span>
                            </div>
                            <div class='detail-row'>
                                <span class='detail-label'>Deceased Name:</span>
                                <span>{$payment['deceased_name']}</span>
                            </div>
                            <div class='detail-row'>
                                <span class='detail-label'>Lot Number:</span>
                                <span>{$payment['lot_number']}</span>
                            </div>
                            <div class='detail-row'>
                                <span class='detail-label'>Payer Name:</span>
                                <span>{$payment['payer_name']}</span>
                            </div>
                            <div class='detail-row'>
                                <span class='detail-label'>Amount Due:</span>
                                <span>₱" . number_format($payment['amount'], 2) . "</span>
                            </div>
                            <div class='detail-row'>
                                <span class='detail-label'>Exact Due Date:</span>
                                <span>" . date('F j, Y', strtotime($payment['due_date'])) . "</span>
                            </div>
                            <div class='detail-row'>
                                <span class='detail-label'>Coverage Year:</span>
                                <span>{$payment['coverage_year']}</span>
                            </div>
                            <div class='detail-row'>
                                <span class='detail-label'>Status:</span>
                                <span>" . ($isOverdue ? '<strong style="color: red;">OVERDUE by ' . abs($daysUntilDue) . ' days</strong>' : 'Due in ' . $daysUntilDue . ' days') . "</span>
                            </div>
                            <div class='detail-row'>
                                <span class='detail-label'>Notification Time:</span>
                                <span>" . date('F j, Y g:i A') . "</span>
                            </div>
                        </div>
                        
                        <div class='schedule'>
                            <h4>Yearly Payment Schedule</h4>
                            <p>This is an annual maintenance fee. Please ensure payment is made every year to keep the cemetery lot in good standing.</p>
                            <ul>
                                <li>Payment Coverage: January 1 - December 31 of each year</li>
                                <li>Due Date: " . date('F j', strtotime($payment['due_date'])) . " of each year</li>
                                <li>Next Payment Due: " . date('F j, Y', strtotime($payment['due_date'] . ' +1 year')) . "</li>
                            </ul>
                        </div>
                        
                        <p>Please make your payment as soon as possible to avoid any inconvenience.</p>
                        <p>For questions, please contact the cemetery office.</p>
                    </div>
                    <div class='footer'>
                        <p>&copy; " . date('Y') . " Cemetery Records Management System - LGU Oton</p>
                        <p>This is an automated reminder sent on " . date('F j, Y g:i A') . "</p>
                    </div>
                </div>
            </body>
            </html>
            ";
            
            $emailSent = sendEmail($payment['payer_email'], $subject, $messageContent);
            
            // Log reminder with timestamp
            $db->query("INSERT INTO payment_reminders (payment_id, reminder_type, reminder_sent_date, status) VALUES (:payment_id, 'manual_email', CURDATE(), :status)");
            $db->bind(':payment_id', $paymentId);
            $db->bind(':status', $emailSent ? 'sent' : 'failed');
            $db->execute();
            
            // Update notification_time in payments table
            if ($emailSent) {
                $db->query("UPDATE payments SET notification_time = NOW(), last_reminder_date = CURDATE() WHERE id = :id");
                $db->bind(':id', $paymentId);
                $db->execute();
            }
            
            if ($emailSent) {
                $message = 'Email reminder sent successfully at ' . date('g:i A');
                $messageType = 'success';
                logAudit($_SESSION['user_id'], 'send_reminder', "Sent manual email reminder for payment ID: $paymentId");
            } else {
                $message = 'Failed to send email reminder.';
                $messageType = 'danger';
            }
        } elseif ($reminderType === 'sms' && !empty($payment['payer_contact'])) {
            // Enhanced SMS with detailed information
            $smsMessage = "Cemetery Payment Reminder for {$payment['payer_name']}:\n";
            $smsMessage .= "OR#: {$payment['or_number']}\n";
            $smsMessage .= "Amount: ₱" . number_format($payment['amount'], 2) . "\n";
            $smsMessage .= "Due Date: " . date('F j, Y', strtotime($payment['due_date'])) . "\n";
            if ($isOverdue) {
                $smsMessage .= "STATUS: OVERDUE by " . abs($daysUntilDue) . " days!";
            } else {
                $smsMessage .= "Due in: $daysUntilDue days";
            }
            $smsMessage .= "\nPlease settle immediately.";
            
            // Use the proper sendSMS function (which uses Twilio when configured)
            $smsResult = sendSMS($payment['payer_contact'], $smsMessage, $payment['record_id'], $payment['id']);
            $smsSent = $smsResult['success'];
            
            // Log SMS reminder
            $db->query("INSERT INTO payment_reminders (payment_id, reminder_type, reminder_sent_date, status) VALUES (:payment_id, 'manual_sms', CURDATE(), :status)");
            $db->bind(':payment_id', $paymentId);
            $db->bind(':status', $smsSent ? 'sent' : 'failed');
            $db->execute();
            
            // Update notification_time in payments table
            if ($smsSent) {
                $db->query("UPDATE payments SET notification_time = NOW(), last_reminder_date = CURDATE() WHERE id = :id");
                $db->bind(':id', $paymentId);
                $db->execute();
            }
            
            if ($smsSent) {
                $message = 'SMS reminder sent successfully at ' . date('g:i A');
                $messageType = 'success';
                logAudit($_SESSION['user_id'], 'send_reminder', "Sent manual SMS reminder for payment ID: $paymentId");
            } else {
                $message = 'Failed to send SMS reminder.';
                $messageType = 'danger';
            }
        } else {
            $message = 'No valid contact information found.';
            $messageType = 'danger';
        }
    } else {
        $message = 'Payment not found.';
        $messageType = 'danger';
    }
}

// Get reminder history with more details
$db->query("SELECT pr.*, p.or_number, p.amount, p.due_date, p.coverage_year, cr.deceased_name, cr.lot_number, cr.payer_name
            FROM payment_reminders pr
            JOIN payments p ON pr.payment_id = p.id
            JOIN cemetery_records cr ON p.record_id = cr.id
            ORDER BY pr.created_at DESC
            LIMIT 50");
$reminderHistory = $db->resultSet();

// Get current filter
$filter = $_GET['filter'] ?? 'all';
$search = $_GET['search'] ?? '';

// Filter payments based on selection
$displayPayments = [];
switch ($filter) {
    case 'confirmed':
        $displayPayments = $categorizedPayments['confirmed'];
        break;
    case 'pending':
        $displayPayments = $categorizedPayments['pending'];
        break;
    case 'due_soon':
        $displayPayments = $categorizedPayments['due_soon'];
        break;
    case 'overdue':
        $displayPayments = $categorizedPayments['overdue'];
        break;
    default:
        // Combine all payments
        $displayPayments = array_merge(
            $categorizedPayments['confirmed'],
            $categorizedPayments['pending'],
            $categorizedPayments['due_soon'],
            $categorizedPayments['overdue']
        );
}

// Apply search filter if provided
if (!empty($search)) {
    $displayPayments = array_filter($displayPayments, function($p) use ($search) {
        $searchLower = strtolower($search);
        return strpos(strtolower($p['deceased_name']), $searchLower) !== false ||
               strpos(strtolower($p['payer_name']), $searchLower) !== false ||
               strpos(strtolower($p['or_number'] ?? ''), $searchLower) !== false ||
               strpos(strtolower($p['lot_number']), $searchLower) !== false;
    });
}
?>

<?php include_once __DIR__ . '/../templates/header.php'; ?>

<!-- Page Header - Compact -->
<div class="page-header-compact">
    <div>
        <h4 class="page-header-title">Payment Reminders</h4>
        <small class="text-muted">Manage payment due dates, send reminders, and track yearly schedules</small>
    </div>
    <a href="settings.php" class="btn btn-outline-secondary btn-sm">
        <i class="fas fa-cog me-1"></i>Settings
    </a>
</div>

<?php if (!empty($message)): ?>
<div class="alert alert-<?php echo $messageType; ?> alert-dismissible fade show" role="alert">
    <i class="fas fa-<?php echo $messageType === 'success' ? 'check-circle' : 'exclamation-circle'; ?> me-2"></i>
    <?php echo $message; ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<!-- Filter Tabs -->
<ul class="nav nav-tabs mb-3">
    <li class="nav-item">
        <a class="nav-link <?php echo $filter === 'all' ? 'active' : ''; ?>" href="?filter=all">
            All Payments <span class="badge bg-secondary"><?php echo count($displayPayments); ?></span>
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?php echo $filter === 'confirmed' ? 'active' : ''; ?>" href="?filter=confirmed">
            <i class="fas fa-check-circle text-success me-1"></i>Confirmed <span class="badge bg-success"><?php echo count($categorizedPayments['confirmed']); ?></span>
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?php echo $filter === 'pending' ? 'active' : ''; ?>" href="?filter=pending">
            <i class="fas fa-hourglass-half text-secondary me-1"></i>Pending <span class="badge bg-warning text-dark"><?php echo count($categorizedPayments['pending']); ?></span>
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?php echo $filter === 'due_soon' ? 'active' : ''; ?>" href="?filter=due_soon">
            <i class="fas fa-calendar-alt text-warning me-1"></i>Due Soon <span class="badge bg-warning"><?php echo count($categorizedPayments['due_soon']); ?></span>
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?php echo $filter === 'overdue' ? 'active' : ''; ?>" href="?filter=overdue">
            <i class="fas fa-exclamation-circle text-danger me-1"></i>Overdue <span class="badge bg-danger"><?php echo count($categorizedPayments['overdue']); ?></span>
        </a>
    </li>
</ul>

<!-- Search Form -->
<form method="GET" action="" class="mb-3">
    <input type="hidden" name="filter" value="<?php echo htmlspecialchars($filter); ?>">
    <div class="row g-2">
        <div class="col-md-4">
            <input type="text" class="form-control" name="search" placeholder="Search by payer name, deceased name, or OR number..." value="<?php echo htmlspecialchars($search); ?>">
        </div>
        <div class="col-md-2">
            <button type="submit" class="btn btn-primary w-100">
                <i class="fas fa-search me-1"></i>Search
            </button>
        </div>
        <?php if (!empty($search)): ?>
        <div class="col-md-2">
            <a href="?filter=<?php echo $filter; ?>" class="btn btn-outline-secondary w-100">
                <i class="fas fa-times me-1"></i>Clear
            </a>
        </div>
        <?php endif; ?>
    </div>
</form>

<!-- Payments Table with Enhanced Reminder Actions -->
<div class="card mb-4">
    <div class="card-header">
        <div class="d-flex justify-content-between align-items-center">
            <div>
                <i class="fas fa-bell me-2"></i>
                Payments Requiring Reminders
            </div>
            <span class="badge bg-primary"><?php echo count($displayPayments); ?> records</span>
        </div>
    </div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-striped table-hover" id="datatablesSimple">
                <thead>
                    <tr>
                        <th>Payer / Deceased</th>
                        <th>Lot Number</th>
                        <th>Record Code</th>
                        <th>OR Number</th>
                        <th>Amount</th>
                        <th>Exact Due Date</th>
                        <th>Coverage Year</th>
                        <th>Status</th>
                        <th>Last Reminder</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($displayPayments)): ?>
                    <?php foreach ($displayPayments as $payment): ?>
                    <?php
                    $dueDate = strtotime($payment['due_date']);
                    $now = time();
                    $daysUntilDue = ceil(($dueDate - $now) / (60 * 60 * 24));
                    
                    // Calculate display status based on actual category
                    $displayStatus = $payment['payment_status'];
                    $badgeClass = 'bg-secondary';
                    
                    // Use calculated days_until_due from the categorized data
                    $paymentDaysUntilDue = $payment['days_until_due'] ?? $daysUntilDue;
                    
                    if ($payment['payment_status'] === 'confirmed') {
                        $displayStatus = 'Confirmed';
                        $badgeClass = 'bg-success';
                    } elseif ($payment['payment_status'] === 'cancelled') {
                        $displayStatus = 'Cancelled';
                        $badgeClass = 'bg-secondary';
                    } elseif ($paymentDaysUntilDue < 0) {
                        $displayStatus = 'Overdue';
                        $badgeClass = 'bg-danger';
                    } elseif ($paymentDaysUntilDue <= 7) {
                        $displayStatus = 'Due Soon';
                        $badgeClass = 'bg-warning text-dark';
                    } else {
                        $displayStatus = 'Pending';
                        $badgeClass = 'bg-info';
                    }
                    ?>
                    <tr>
                        <td>
                            <strong><?php echo htmlspecialchars($payment['payer_name']); ?></strong>
                            <div class="small text-muted"><?php echo htmlspecialchars($payment['deceased_name']); ?></div>
                        </td>
                        <td><?php echo htmlspecialchars($payment['lot_number']); ?></td>
                        <td><strong><?php echo htmlspecialchars($payment['record_code'] ?? 'N/A'); ?></strong></td>
                        <td><strong><?php echo htmlspecialchars($payment['or_number'] ?? 'N/A'); ?></strong></td>
                        <td><?php echo formatCurrency($payment['amount']); ?></td>
                        <td>
                            <strong><?php echo date('F j, Y', strtotime($payment['due_date'])); ?></strong>
                            <div class="small <?php echo $paymentDaysUntilDue < 0 ? 'text-danger' : ($paymentDaysUntilDue <= 7 ? 'text-warning' : 'text-muted'); ?>">
                                <?php if ($paymentDaysUntilDue < 0): ?>
                                    <?php echo abs($paymentDaysUntilDue); ?> days overdue
                                <?php elseif ($paymentDaysUntilDue == 0): ?>
                                    Due today
                                <?php else: ?>
                                    <?php echo $paymentDaysUntilDue; ?> days remaining
                                <?php endif; ?>
                            </div>
                        </td>
                        <td><strong><?php echo $payment['coverage_year']; ?></strong></td>
                        <td><span class="badge <?php echo $badgeClass; ?> rounded-pill"><?php echo $displayStatus; ?></span></td>
                        <td>
                            <?php if (!empty($payment['last_reminder_date'])): ?>
                            <small class="text-success">
                                <i class="fas fa-bell"></i> <?php echo date('M j', strtotime($payment['last_reminder_date'])); ?>
                            </small>
                            <?php else: ?>
                            <small class="text-muted">No reminders</small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($payment['payment_status'] !== 'confirmed'): ?>
                            <div class="dropdown">
                                <button class="btn btn-sm btn-outline-primary dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                    <i class="fas fa-paper-plane me-1"></i>Send Reminder
                                </button>
                                <ul class="dropdown-menu">
                                    <?php if (!empty($payment['payer_email'])): ?>
                                    <li>
                                        <form method="POST" class="d-inline" onsubmit="return confirm('Are you sure you want to SEND AN EMAIL REMINDER? This will include the exact due date and yearly schedule.');">
                                            <input type="hidden" name="payment_id" value="<?php echo $payment['id']; ?>">
                                            <input type="hidden" name="reminder_type" value="email">
                                            <button type="submit" name="send_reminder" class="dropdown-item">
                                                <i class="fas fa-envelope me-2"></i>Send Email
                                                <small class="d-block text-muted">Includes exact due date & schedule</small>
                                            </button>
                                        </form>
                                    </li>
                                    <?php endif; ?>
                                    <?php if (!empty($payment['payer_contact'])): ?>
                                    <li>
                                        <form method="POST" class="d-inline" onsubmit="return confirm('Are you sure you want to SEND AN SMS REMINDER?');">
                                            <input type="hidden" name="payment_id" value="<?php echo $payment['id']; ?>">
                                            <input type="hidden" name="reminder_type" value="sms">
                                            <button type="submit" name="send_reminder" class="dropdown-item">
                                                <i class="fas fa-sms me-2"></i>Send SMS
                                            </button>
                                        </form>
                                    </li>
                                    <?php endif; ?>
                                    <?php if (empty($payment['payer_email']) && empty($payment['payer_contact'])): ?>
                                    <li><span class="dropdown-item-text text-muted">No contact info</span></li>
                                    <?php endif; ?>
                                </ul>
                            </div>
                            <?php else: ?>
                            <span class="badge bg-success"><i class="fas fa-check me-1"></i>Paid</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php else: ?>
                    <tr>
                        <td colspan="10" class="text-center text-muted py-4">
                            <i class="fas fa-check-circle fs-2 mb-3 opacity-50"></i>
                            <p class="mb-0">No payments found in this category</p>
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Enhanced Reminder History -->
<div class="card">
    <div class="card-header">
        <div class="d-flex justify-content-between align-items-center">
            <div>
                <i class="fas fa-history me-2"></i>
                Reminder History with Timestamps
            </div>
            <span class="badge bg-secondary">Last 50</span>
        </div>
    </div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-sm table-hover">
                <thead>
                    <tr>
                        <th>Date/Time</th>
                        <th>OR Number</th>
                        <th>Deceased</th>
                        <th>Lot</th>
                        <th>Amount</th>
                        <th>Due Date</th>
                        <th>Type</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($reminderHistory)): ?>
                    <?php foreach ($reminderHistory as $history): ?>
                    <tr>
                        <td>
                            <strong><?php echo date('M j, Y', strtotime($history['created_at'])); ?></strong>
                            <div class="small text-muted"><?php echo date('g:i A', strtotime($history['created_at'])); ?></div>
                        </td>
                        <td><strong><?php echo htmlspecialchars($history['or_number']); ?></strong></td>
                        <td><?php echo htmlspecialchars($history['deceased_name']); ?></td>
                        <td><?php echo htmlspecialchars($history['lot_number']); ?></td>
                        <td><?php echo formatCurrency($history['amount']); ?></td>
                        <td><?php echo date('M j, Y', strtotime($history['due_date'])); ?></td>
                        <td>
                            <?php
                            $typeIcon = 'fa-envelope';
                            $typeLabel = 'Email';
                            if (strpos($history['reminder_type'], 'sms') !== false) {
                                $typeIcon = 'fa-sms';
                                $typeLabel = 'SMS';
                            } elseif (strpos($history['reminder_type'], 'yearly') !== false) {
                                $typeIcon = 'fa-calendar';
                                $typeLabel = 'Yearly';
                            } elseif (strpos($history['reminder_type'], 'manual') !== false) {
                                $typeIcon = 'fa-user';
                                $typeLabel = 'Manual';
                            }
                            ?>
                            <span class="badge bg-info">
                                <i class="fas <?php echo $typeIcon; ?> me-1"></i><?php echo $typeLabel; ?>
                            </span>
                        </td>
                        <td>
                            <?php if ($history['status'] === 'sent'): ?>
                            <span class="badge bg-success rounded-pill"><i class="fas fa-check me-1"></i>Sent</span>
                            <?php else: ?>
                            <span class="badge bg-danger rounded-pill"><i class="fas fa-times me-1"></i>Failed</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php else: ?>
                    <tr>
                        <td colspan="8" class="text-center text-muted py-3">No reminder history</td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>


