<?php
/**
 * Test SMS Script
 * Run: php api/test_sms.php
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

echo "=== SMS Test Script ===\n\n";

// Check configuration
echo "1. Configuration Check:\n";
echo "   SMS_ENABLED: " . (defined('SMS_ENABLED') ? (SMS_ENABLED ? 'true' : 'false') : 'NOT DEFINED') . "\n";
echo "   SMS_PROVIDER: " . (defined('SMS_PROVIDER') ? SMS_PROVIDER : 'NOT DEFINED') . "\n";
echo "   TWILIO_ACCOUNT_SID: " . (defined('TWILIO_ACCOUNT_SID') ? TWILIO_ACCOUNT_SID : 'NOT DEFINED') . "\n";
echo "   TWILIO_AUTH_TOKEN: " . (defined('TWILIO_AUTH_TOKEN') ? (TWILIO_AUTH_TOKEN ? 'SET' : 'EMPTY') : 'NOT DEFINED') . "\n";
echo "   TWILIO_PHONE_NUMBER: " . (defined('TWILIO_PHONE_NUMBER') ? TWILIO_PHONE_NUMBER : 'NOT DEFINED') . "\n\n";

// Test phone number validation
echo "2. Phone Validation Test:\n";
$testPhones = ['09123456789', '+639123456789', '9123456789', '1234567890'];
foreach ($testPhones as $phone) {
    $result = validatePhoneNumber($phone);
    echo "   $phone => " . ($result ? $result : 'INVALID') . "\n";
}
echo "\n";

// Get records with phone numbers
echo "3. Records with Phone Numbers:\n";
$db->query("SELECT id, payer_name, payer_contact FROM cemetery_records WHERE payer_contact IS NOT NULL AND payer_contact != ''");
$records = $db->resultSet();

if (count($records) > 0) {
    foreach ($records as $record) {
        $validPhone = validatePhoneNumber($record['payer_contact']);
        echo "   ID: {$record['id']}, Name: {$record['payer_name']}, Phone: {$record['payer_contact']}, Valid: " . ($validPhone ? 'YES' : 'NO') . "\n";
    }
} else {
    echo "   No records with phone numbers found.\n";
}
echo "\n";

// Try to send a test SMS if we have a valid phone
echo "4. SMS Send Test:\n";
if (count($records) > 0) {
    // Find the first valid phone number
    $validPhone = null;
    $validRecordId = null;
    
    foreach ($records as $record) {
        $check = validatePhoneNumber($record['payer_contact']);
        if ($check) {
            $validPhone = $check;
            $validRecordId = $record['id'];
            break;
        }
    }
    
    if ($validPhone) {
        echo "   Sending test SMS to $validPhone...\n";
        $result = sendSMS($validPhone, "Test SMS from Cemetery System", $validRecordId);
        echo "   Result: " . ($result['success'] ? 'SUCCESS' : 'FAILED') . "\n";
        if (isset($result['error'])) {
            echo "   Error: {$result['error']}\n";
        }
        if (isset($result['status'])) {
            echo "   Status: {$result['status']}\n";
        }
    } else {
        echo "   No valid phone number to test.\n";
    }
} else {
    echo "   No phone numbers in database to test.\n";
}

echo "\n=== End of Test ===\n";

