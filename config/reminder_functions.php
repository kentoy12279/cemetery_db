<?php
/**
 * REMINDER SYSTEM FUNCTIONS
 * Added for admin/reminders.php functionality
 */

// Auto-update overdue payments on page load
function autoUpdateOverduePayments() {
    global $db;
    $db->query("UPDATE payments 
                SET payment_status = 'overdue' 
                WHERE due_date < CURDATE() 
                AND payment_status NOT IN ('confirmed', 'cancelled')");
    $db->execute();
    return $db->rowCount() > 0;
}

// Get payments categorized by status for reminders page
function getCategorizedPayments() {
    global $db;
    $categories = [
        'confirmed' => [],
        'pending' => [],
        'due_soon' => [],
        'overdue' => []
    ];
    
    $db->query("SELECT p.*, cr.deceased_name, cr.lot_number, cr.record_code, cr.payer_name, cr.payer_contact, cr.payer_email as payer_email
                FROM payments p 
                JOIN cemetery_records cr ON p.record_id = cr.id 
                WHERE p.payment_status != 'confirmed' 
                AND p.due_date <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)
                ORDER BY p.due_date ASC");
    $payments = $db->resultSet();
    
    foreach ($payments as $payment) {
        $dueDate = strtotime($payment['due_date']);
        $now = time();
        $daysUntilDue = floor(($dueDate - $now) / (60 * 60 * 24));
        $payment['days_until_due'] = $daysUntilDue;
        
        if ($daysUntilDue < 0) {
            $categories['overdue'][] = $payment;
        } elseif ($daysUntilDue <= 7) {
            $categories['due_soon'][] = $payment;
        } else {
            $categories['pending'][] = $payment;
        }
    }
    
    return $categories;
}

// Get basic reminder statistics (placeholder)
function getReminderStats() {
    global $db;
    $stats = [
        'total_payments' => 0,
        'overdue_count' => 0,
        'due_soon_count' => 0,
        'pending_count' => 0
    ];
    
    $db->query("SELECT 
                COUNT(*) as total,
                SUM(CASE WHEN due_date < CURDATE() AND payment_status NOT IN ('confirmed','cancelled') THEN 1 ELSE 0 END) as overdue,
                SUM(CASE WHEN due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY) AND payment_status NOT IN ('confirmed','cancelled') THEN 1 ELSE 0 END) as due_soon
                FROM payments");
    $result = $db->single();
    
    $stats['total_payments'] = $result['total'] ?? 0;
    $stats['overdue_count'] = $result['overdue'] ?? 0;
    $stats['due_soon_count'] = $result['due_soon'] ?? 0;
    
    return $stats;
}
?>

