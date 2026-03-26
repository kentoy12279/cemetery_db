<?php
/**
 * API - Import Records
 * Cemetery Records and Payment Management System
 * Handles importing records from CSV, Excel (.xlsx), and SQL files
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

// Set headers for JSON response
header('Content-Type: application/json');

// Check if user is logged in and is admin
if (!isset($_SESSION['user_id']) || !isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    echo json_encode([
        'success' => false,
        'error' => 'Unauthorized access. Admin login required.'
    ]);
    exit;
}

// Handle POST requests
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    $action = $_POST['action'] ?? '';
    
    // Preview uploaded file
    if ($action === 'preview') {
        handlePreview();
    }
    // Import records
    elseif ($action === 'import') {
        handleImport();
    }
    // Invalid action
    else {
        echo json_encode([
            'success' => false,
            'error' => 'Invalid action specified.'
        ]);
    }
} else {
    echo json_encode([
        'success' => false,
        'error' => 'Invalid request method. POST required.'
    ]);
}

/**
 * Handle file preview - parse file and return first few rows
 */
function handlePreview() {
    global $db;
    
    // Check if file was uploaded
    if (!isset($_FILES['import_file']) || $_FILES['import_file']['error'] !== UPLOAD_ERR_OK) {
        echo json_encode([
            'success' => false,
            'error' => 'No file uploaded or upload error occurred.'
        ]);
        return;
    }
    
    $file = $_FILES['import_file'];
    $fileName = $file['name'];
    $fileExt = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
    $fileSize = $file['size'];
    
    // Validate file extension
    $allowedExtensions = explode(',', str_replace(' ', '', IMPORT_ALLOWED_EXTENSIONS));
    if (!in_array($fileExt, $allowedExtensions)) {
        echo json_encode([
            'success' => false,
            'error' => 'Invalid file type. Allowed: ' . IMPORT_ALLOWED_EXTENSIONS
        ]);
        return;
    }
    
    // Validate file size
    if ($fileSize > IMPORT_MAX_FILE_SIZE) {
        echo json_encode([
            'success' => false,
            'error' => 'File too large. Maximum size: ' . (IMPORT_MAX_FILE_SIZE / 1048576) . 'MB'
        ]);
        return;
    }
    
    try {
        $data = [];
        $headers = [];
        
        // Parse based on file type
        if ($fileExt === 'csv') {
            $result = parseCSV($file['tmp_name']);
            $headers = $result['headers'];
            $data = $result['data'];
        } elseif ($fileExt === 'xlsx') {
            $result = parseExcel($file['tmp_name']);
            $headers = $result['headers'];
            $data = $result['data'];
        } elseif ($fileExt === 'sql') {
            $result = parseSQL($file['tmp_name']);
            $headers = $result['headers'];
            $data = $result['data'];
        }
        
        // Validate headers to ensure required fields exist
        $requiredFields = ['deceased_name', 'lot_number'];
        $missingFields = [];
        
        foreach ($requiredFields as $field) {
            // Check both original and normalized field names
            $found = false;
            foreach ($headers as $header) {
                $normalizedHeader = strtolower(str_replace(' ', '_', trim($header)));
                if ($normalizedHeader === $field || $normalizedHeader === str_replace('_', '', $field)) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $missingFields[] = $field;
            }
        }
        
        if (!empty($missingFields)) {
            echo json_encode([
                'success' => false,
                'error' => 'Missing required columns: ' . implode(', ', $missingFields)
            ]);
            return;
        }
        
        // Check for duplicates in the file itself
        $duplicateWarnings = checkDuplicatesInData($data, $headers);
        
        echo json_encode([
            'success' => true,
            'headers' => $headers,
            'data' => array_slice($data, 0, IMPORT_PREVIEW_LIMIT),
            'total_rows' => count($data),
            'duplicate_warnings' => $duplicateWarnings
        ]);
        
    } catch (Exception $e) {
        echo json_encode([
            'success' => false,
            'error' => 'Error parsing file: ' . $e->getMessage()
        ]);
    }
}

/**
 * Handle actual import of records
 */
function handleImport() {
    global $db;
    
    // Check if file was uploaded
    if (!isset($_FILES['import_file']) || $_FILES['import_file']['error'] !== UPLOAD_ERR_OK) {
        echo json_encode([
            'success' => false,
            'error' => 'No file uploaded or upload error occurred.'
        ]);
        return;
    }
    
    $file = $_FILES['import_file'];
    $fileName = $file['name'];
    $fileExt = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
    
    // Validate file extension
    $allowedExtensions = explode(',', str_replace(' ', '', IMPORT_ALLOWED_EXTENSIONS));
    if (!in_array($fileExt, $allowedExtensions)) {
        echo json_encode([
            'success' => false,
            'error' => 'Invalid file type. Allowed: ' . IMPORT_ALLOWED_EXTENSIONS
        ]);
        return;
    }
    
    try {
        // Parse file data
        if ($fileExt === 'csv') {
            $result = parseCSV($file['tmp_name']);
        } elseif ($fileExt === 'xlsx') {
            $result = parseExcel($file['tmp_name']);
        } elseif ($fileExt === 'sql') {
            $result = parseSQL($file['tmp_name']);
        }
        
        $headers = $result['headers'];
        $data = $result['data'];
        
        if (empty($data)) {
            echo json_encode([
                'success' => false,
                'error' => 'No data found in the file.'
            ]);
            return;
        }
        
        // Process and import records
        $importResult = processImport($data, $headers);
        
        // Log the import action
        logAudit(
            $_SESSION['user_id'], 
            'import_records', 
            "Imported {$importResult['imported']} records from {$fileExt} file. Skipped: {$importResult['skipped']} (duplicates/invalid)"
        );
        
        echo json_encode([
            'success' => true,
            'imported' => $importResult['imported'],
            'skipped' => $importResult['skipped'],
            'duplicates' => $importResult['duplicates'],
            'errors' => $importResult['errors']
        ]);
        
    } catch (Exception $e) {
        echo json_encode([
            'success' => false,
            'error' => 'Error importing file: ' . $e->getMessage()
        ]);
    }
}

/**
 * Parse CSV file
 */
function parseCSV($filePath) {
    $headers = [];
    $data = [];
    
    if (($handle = fopen($filePath, 'r')) !== false) {
        // Read first row as headers
        $headers = fgetcsv($handle);
        if ($headers) {
            $headers = array_map('trim', $headers);
        }
        
        // Read remaining rows
        while (($row = fgetcsv($handle)) !== false) {
            $row = array_map('trim', $row);
            // Only add if not empty
            if (!empty(array_filter($row))) {
                $data[] = $row;
            }
        }
        fclose($handle);
    }
    
    return ['headers' => $headers, 'data' => $data];
}

/**
 * Parse Excel (.xlsx) file using PhpSpreadsheet
 */
function parseExcel($filePath) {
    $headers = [];
    $data = [];
    
    // Check if PhpSpreadsheet is available
    $autoloadPath = dirname(__FILE__) . '/../vendor/autoload.php';
    
    if (!file_exists($autoloadPath)) {
        throw new Exception('PhpSpreadsheet not installed. Please run "composer install --ignore-platform-reqs" or use CSV format instead.');
    }
    
    // Check if GD extension is available (required for PhpSpreadsheet)
    if (!extension_loaded('gd')) {
        throw new Exception('PHP GD extension required for Excel import. Please run "composer install --ignore-platform-reqs" or use CSV format instead.');
    }
    
    require_once $autoloadPath;
    
    $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($filePath);
    $sheet = $spreadsheet->getActiveSheet();
    $rows = $sheet->toArray();
    
    if (!empty($rows)) {
        // First row is headers
        $headers = array_map('trim', $rows[0]);
        
        // Remaining rows are data
        for ($i = 1; $i < count($rows); $i++) {
            $row = array_map('trim', $rows[$i]);
            if (!empty(array_filter($row))) {
                $data[] = $row;
            }
        }
    }
    
    return ['headers' => $headers, 'data' => $data];
}

/**
 * Parse SQL file (INSERT statements)
 */
function parseSQL($filePath) {
    $headers = [];
    $data = [];
    
    $content = file_get_contents($filePath);
    
    // Match INSERT INTO statements
    preg_match_all('/INSERT INTO\s+`?(\w+)`?\s*\(([^)]+)\)\s*VALUES\s*(.+);/i', $content, $matches, PREG_SET_ORDER);
    
    foreach ($matches as $match) {
        $tableName = $match[1];
        $columnsStr = $match[2];
        $valuesStr = $match[3];
        
        // Only process cemetery_records or payments tables
        if ($tableName !== 'cemetery_records' && $tableName !== 'payments') {
            continue;
        }
        
        // Parse columns
        $columns = array_map('trim', explode(',', str_replace('`', '', $columnsStr)));
        
        // Parse multiple value sets
        preg_match_all('/\(([^)]+)\)/', $valuesStr, $valueMatches);
        
        foreach ($valueMatches[1] as $valueSet) {
            // Parse values
            $values = array_map('trim', explode(',', $valueSet));
            $values = array_map(function($v) {
                $v = trim($v);
                // Remove quotes
                if (preg_match('/^["\'](.*)["\']\s*$/', $v, $m)) {
                    return $m[1];
                }
                // Handle NULL
                if (strtoupper($v) === 'NULL') {
                    return '';
                }
                return $v;
            }, $values);
            
            if ($tableName === 'cemetery_records') {
                // Map SQL columns to our expected format
                $row = [];
                foreach ($columns as $idx => $col) {
                    $row[$col] = $values[$idx] ?? '';
                }
                $data[] = $row;
                if (empty($headers)) {
                    $headers = $columns;
                }
            }
        }
    }
    
    // For SQL, we need to transform column-based data to row-based for consistent processing
    if (!empty($data) && isset($data[0]) && is_array($data[0])) {
        // Headers are the keys
        $headers = array_keys($data[0]);
        // Convert associative array to indexed array
        $newData = [];
        foreach ($data as $row) {
            $newData[] = array_values($row);
        }
        $data = $newData;
    }
    
    return ['headers' => $headers, 'data' => $data];
}

/**
 * Check for duplicates within the imported data
 */
function checkDuplicatesInData($data, $headers) {
    $warnings = [];
    
    // Normalize headers to find lot_number and or_number columns
    $lotNumberIdx = null;
    $orNumberIdx = null;
    
    foreach ($headers as $idx => $header) {
        $normalized = strtolower(str_replace([' ', '_'], '', trim($header)));
        if ($normalized === 'lotnumber') {
            $lotNumberIdx = $idx;
        }
        if ($normalized === 'ornumber') {
            $orNumberIdx = $idx;
        }
    }
    
    // Check for duplicates in lot_number
    if ($lotNumberIdx !== null) {
        $lotNumbers = [];
        foreach ($data as $row) {
            $lot = $row[$lotNumberIdx] ?? '';
            if (!empty($lot)) {
                if (isset($lotNumbers[$lot])) {
                    $warnings[] = "Duplicate lot_number found: $lot";
                }
                $lotNumbers[$lot] = true;
            }
        }
    }
    
    // Check for duplicates in or_number
    if ($orNumberIdx !== null) {
        $orNumbers = [];
        foreach ($data as $row) {
            $or = $row[$orNumberIdx] ?? '';
            if (!empty($or)) {
                if (isset($orNumbers[$or])) {
                    $warnings[] = "Duplicate or_number found: $or";
                }
                $orNumbers[$or] = true;
            }
        }
    }
    
    return $warnings;
}

/**
 * Process and import records into database
 */
function processImport($data, $headers) {
    global $db;
    
    $imported = 0;
    $skipped = 0;
    $duplicates = 0;
    $errors = [];
    
    // Map headers to expected field names
    $headerMap = [];
    foreach ($headers as $idx => $header) {
        $normalized = strtolower(str_replace([' ', '_'], '', trim($header)));
        
        // Cemetery Records fields
        if (in_array($normalized, ['deceasedname', 'name', 'deceased'])) {
            $headerMap[$idx] = 'deceased_name';
        } elseif (in_array($normalized, ['lotnumber', 'lot', 'lotno'])) {
            $headerMap[$idx] = 'lot_number';
        } elseif (in_array($normalized, ['blocknumber', 'block', 'section'])) {
            $headerMap[$idx] = 'block_number';
        } elseif (in_array($normalized, ['dateofburial', 'burialdate', 'burial', 'date'])) {
            $headerMap[$idx] = 'date_of_burial';
        } elseif (in_array($normalized, ['funeraltime', 'time'])) {
            $headerMap[$idx] = 'funeral_time';
        } elseif (in_array($normalized, ['payername', 'payer', 'contactname'])) {
            $headerMap[$idx] = 'payer_name';
        } elseif (in_array($normalized, ['payercontact', 'contact', 'phone'])) {
            $headerMap[$idx] = 'payer_contact';
        } elseif (in_array($normalized, ['payeremail', 'email'])) {
            $headerMap[$idx] = 'payer_email';
        } elseif (in_array($normalized, ['address', 'location'])) {
            $headerMap[$idx] = 'address';
        }
        
        // Payment fields
        if (in_array($normalized, ['ornumber', 'or', 'receipt'])) {
            $headerMap[$idx] = 'or_number';
        } elseif (in_array($normalized, ['amount', 'paymentamount', 'payment'])) {
            $headerMap[$idx] = 'amount';
        } elseif (in_array($normalized, ['datepaid', 'paymentdate', 'paid'])) {
            $headerMap[$idx] = 'date_paid';
        } elseif (in_array($normalized, ['coverageyear', 'year'])) {
            $headerMap[$idx] = 'coverage_year';
        } elseif (in_array($normalized, ['duedate'])) {
            $headerMap[$idx] = 'due_date';
        }
    }
    
    // Process each row
    foreach ($data as $rowIndex => $row) {
        try {
            // Extract fields based on header mapping
            $recordData = [];
            $paymentData = [];
            
            foreach ($headerMap as $idx => $fieldName) {
                $value = $row[$idx] ?? '';
                
                if (in_array($fieldName, ['deceased_name', 'lot_number', 'block_number', 'date_of_burial', 
                    'funeral_time', 'payer_name', 'payer_contact', 'payer_email', 'address'])) {
                    $recordData[$fieldName] = $value;
                } else {
                    $paymentData[$fieldName] = $value;
                }
            }
            
            // Validate required fields for record
            if (empty($recordData['deceased_name']) || empty($recordData['lot_number'])) {
                $errors[] = "Row " . ($rowIndex + 1) . ": Missing required fields (deceased_name or lot_number)";
                $skipped++;
                continue;
            }
            
            // Check for duplicate lot_number
            $db->query("SELECT id FROM cemetery_records WHERE lot_number = :lot_number");
            $db->bind(':lot_number', $recordData['lot_number']);
            $existingRecord = $db->single();
            
            if ($existingRecord) {
                $errors[] = "Row " . ($rowIndex + 1) . ": Duplicate lot_number - {$recordData['lot_number']}";
                $duplicates++;
                $skipped++;
                continue;
            }
            
            // Generate record code
            $recordCode = generateRecordCode();
            
            // Set default values
            $dateOfBurial = !empty($recordData['date_of_burial']) ? $recordData['date_of_burial'] : date('Y-m-d');
            $blockNumber = $recordData['block_number'] ?? '';
            $address = $recordData['address'] ?? '';
            $payerName = $recordData['payer_name'] ?? 'N/A';
            $payerContact = $recordData['payer_contact'] ?? '';
            $payerEmail = $recordData['payer_email'] ?? '';
            
            // Insert cemetery record
            $db->query("INSERT INTO cemetery_records 
                (record_code, deceased_name, date_of_burial, funeral_time, lot_number, block_number, 
                address, payer_name, payer_contact, payer_email, created_by) 
                VALUES (:code, :name, :burial, :time, :lot, :block, :address, :payer, :contact, :email, :user_id)");
            
            $db->bind(':code', $recordCode);
            $db->bind(':name', $recordData['deceased_name']);
            $db->bind(':burial', $dateOfBurial);
            $db->bind(':time', !empty($recordData['funeral_time']) ? $recordData['funeral_time'] : null);
            $db->bind(':lot', $recordData['lot_number']);
            $db->bind(':block', $blockNumber);
            $db->bind(':address', $address);
            $db->bind(':payer', $payerName);
            $db->bind(':contact', $payerContact);
            $db->bind(':email', $payerEmail);
            $db->bind(':user_id', $_SESSION['user_id']);
            
            $db->execute();
            $recordId = $db->lastInsertId();
            
            // If payment data exists, insert payment record
            if (!empty($paymentData['or_number']) || !empty($paymentData['amount'])) {
                // Check for duplicate OR number
                if (!empty($paymentData['or_number'])) {
                    $db->query("SELECT id FROM payments WHERE or_number = :or_number");
                    $db->bind(':or_number', $paymentData['or_number']);
                    $existingPayment = $db->single();
                    
                    if ($existingPayment) {
                        $errors[] = "Row " . ($rowIndex + 1) . ": Duplicate or_number - {$paymentData['or_number']} (record created without payment)";
                        // Continue without payment
                    } else {
                        insertPayment($recordId, $paymentData);
                    }
                } else {
                    // Generate OR number if not provided
                    insertPayment($recordId, $paymentData);
                }
            }
            
            $imported++;
            
        } catch (Exception $e) {
            $errors[] = "Row " . ($rowIndex + 1) . ": " . $e->getMessage();
            $skipped++;
        }
    }
    
    return [
        'imported' => $imported,
        'skipped' => $skipped,
        'duplicates' => $duplicates,
        'errors' => $errors
    ];
}

/**
 * Insert payment record
 */
function insertPayment($recordId, $paymentData) {
    global $db;
    
    $orNumber = $paymentData['or_number'] ?? generateORNumber();
    $amount = !empty($paymentData['amount']) ? floatval(str_replace(['₱', ',', ' '], '', $paymentData['amount'])) : 0;
    $datePaid = !empty($paymentData['date_paid']) ? $paymentData['date_paid'] : date('Y-m-d');
    $coverageYear = !empty($paymentData['coverage_year']) ? intval($paymentData['coverage_year']) : date('Y');
    $dueDate = !empty($paymentData['due_date']) ? $paymentData['due_date'] : date('Y-m-d', strtotime('+1 year'));
    
    $db->query("INSERT INTO payments 
        (record_id, or_number, amount, date_paid, coverage_year, due_date, payment_status, created_by) 
        VALUES (:record_id, :or_number, :amount, :date_paid, :coverage_year, :due_date, 'confirmed', :user_id)");
    
    $db->bind(':record_id', $recordId);
    $db->bind(':or_number', $orNumber);
    $db->bind(':amount', $amount);
    $db->bind(':date_paid', $datePaid);
    $db->bind(':coverage_year', $coverageYear);
    $db->bind(':due_date', $dueDate);
    $db->bind(':user_id', $_SESSION['user_id']);
    
    $db->execute();
}

