<?php
header('Content-Type: application/json');
require_once '../config/database.php';
require_once '../config/functions.php';

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode([]);
    exit;
}

$db->query("SELECT p.or_number, p.payer_name, p.amount, p.payment_status, p.date_paid, cr.record_code
            FROM payments p 
            LEFT JOIN cemetery_records cr ON p.record_id = cr.id
            ORDER BY p.date_paid DESC, p.id DESC 
            LIMIT 10");
$db->execute();

$payments = $db->resultSet();
echo json_encode($payments);
?>
