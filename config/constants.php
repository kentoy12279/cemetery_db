<?php
/**
 * System Constants
 * Cemetery Records and Payment Management System
 */



define('BASE_URL', 'http://localhost/cemetery_system');


// Site Configuration
define('SITE_NAME', 'Cemetery Records Management System');
define('SITE_URL', 'http://localhost/cemetery_system');
define('SITE_EMAIL', 'cemetery@lgu.gov.ph');

// ============================================
// SMTP CONFIGURATION FOR GMAIL
// ============================================
// To use Gmail SMTP:
// 1. Go to your Google Account > Security
// 2. Enable 2-Step Verification
// 3. Go to https://myaccount.google.com/apppasswords
// 4. Generate an App Password for "Mail"
// 5. Use your Gmail email as SMTP_USERNAME and the App Password as SMTP_PASSWORD

define('SMTP_HOST', 'smtp.gmail.com');
define('SMTP_PORT', 587);
define('SMTP_USERNAME', 'canaskentjohn@gmail.com');        
define('SMTP_PASSWORD', 'hckmkroawdryatwt');   
define('SMTP_FROM_EMAIL', 'canaskentjohn@gmail.com');       
define('SMTP_FROM_NAME', 'Cemetery Records System');    
define('SMTP_DEBUG', false);                             

// Payment Configuration
define('PAYMENT_DUE_DAYS', 30); // Days before payment is due
define('PAYMENT_REMINDER_DAYS', 7); // Days before due date to send reminder
define('OVERDUE_DAYS', 30); // Days after due date to mark as overdue

// Fee Configuration (LGU Ordinance)
define('MONTHLY_MAINTENANCE_FEE', 100.00);

define('DEFAULT_MAINTENANCE_FEE', 500.00); // Annual maintenance ₱500
define('NICHE_ACQUISITION_FEE', 12400.00); // One-time niche ₱12,400
define('EXHUMATION_FEE', 220.00); // Exhumation ₱220
 // 25% penalty on overdue
define('NEW_BURIAL_YEARS_UPFRONT', 5); // RULE 1: First 5 years upfront
define('OVERDUE_YEARS', 3); // RULE 3: 3 years unpaid = OVERDUE
define('FOR_COLOMBARIUM_YEARS', 6); // Beyond 3yr = FOR TRANSFER TO COLUMBARIUM
define('YEARLY_PAYMENT_AFTER', 5); // RULE 2: After 5 years = yearly
define('PAYMENT_COVERAGE_YEAR', 1); // Default coverage years


// Session Configuration
define('SESSION_TIMEOUT', 1800); // 30 minutes in seconds
define('OTP_EXPIRY', 300); // 5 minutes in seconds
define('MAX_LOGIN_ATTEMPTS', 5);

define('OTP_MAX_RESEND_ATTEMPTS', 3);
define('REMEMBER_ME_COOKIE', 'cemetery_remember_token');
define('REMEMBER_ME_EXPIRY', 2592000); // 30 days in seconds
define('ADMIN_ACCESS_KEY', 'CTRL_SHIFT_A_SECRET_2026');

// Rate Limiting
define('RATE_LIMIT_WINDOW', 900); // 15 minutes
define('RATE_LIMIT_MAX', 10); // Max requests per window

// File Upload Configuration
define('MAX_FILE_SIZE', 5242880); // 5MB
define('ALLOWED_EXTENSIONS', 'jpg,jpeg,png,gif,pdf');

// Import Configuration
define('IMPORT_MAX_FILE_SIZE', 10485760); // 10MB for import files
define('IMPORT_ALLOWED_EXTENSIONS', 'csv,xlsx,sql');
define('IMPORT_PREVIEW_LIMIT', 10); // Number of rows to preview

// Backup Configuration
define('BACKUP_PATH', __DIR__ . '/../backups/');
define('AUTO_BACKUP_ENABLED', false);

// Date Format
define('DATE_FORMAT', 'Y-m-d');
define('DISPLAY_DATE_FORMAT', 'F j, Y');
define('DATETIME_FORMAT', 'Y-m-d H:i:s');
define('DISPLAY_DATETIME_FORMAT', 'F j, Y g:i A');

// Record Code Prefix
define('RECORD_CODE_PREFIX', 'OTN');

// Pagination
define('ITEMS_PER_PAGE', 20);

// Report Configuration
define('REPORT_DATE_FORMAT', 'Y-m-d');


// ============================================
// SMS CONFIGURATION
// ============================================
// Sign up at https://www.twilio.com for a free trial
// Get your Account SID, Auth Token, and Twilio phone number
// For Philippines: Use Twilio's virtual numbers
// Alternative providers: Semaphore SMS (https://www.semaphore.co - cheaper for PH)

define('SMS_ENABLED', false); // SMS DISABLED - Email only per requirements
define('SMS_PROVIDER', 'semaphore'); // Options: 'twilio', 'semaphore', 'mock'

// Twilio Configuration
define('TWILIO_ACCOUNT_SID', 'YOUR_TWILIO_ACCOUNT_SID');
define('TWILIO_AUTH_TOKEN', 'YOUR_TWILIO_AUTH_TOKEN');
define('TWILIO_PHONE_NUMBER', '+1234567890');

// Semaphore SMS Configuration (Alternative for Philippines - often cheaper)
// Sign up at https://www.semaphore.co
define('SEMAPHORE_API_KEY', '8e6daaeff6ef2510c072614ca92e3c90');
define('SEMAPHORE_SENDER_NAME', 'Cemetery');

// SMS Reminder Settings
define('SMS_REMINDER_DAYS_BEFORE', 3); // Days before due date to send reminder
define('SMS_SEND_ON_DUE_DATE', true); // Send reminder on the due date
define('SMS_SEND_OVERDUE', true); // Send reminder for overdue payments
define('SMS_MAX_RETRIES', 3); // Max retry attempts for failed SMS

// ============================================
// DEBUG CONFIGURATION
// ============================================
define('DB_DEBUG', false); // Set to true to enable SQL error debugging
