<?php
/**
 * OVERDUE CRON JOB - LGU Cemetery System
 * Daily automated status update for records
 * Runs: update record_status based on last_paid_year
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';

echo "=== Cemetery Overdue Cron [" . date('Y-m-d H:i:s') . "] ===\n";

try {
    $db->query("
UPDATE cemetery_records cr
LEFT JOIN (
    SELECT record_id, MAX(coverage_year) as last_year 
    FROM payments 
    WHERE payment_status IN ('confirmed','paid') 
    GROUP BY record_id
) lp ON cr.id = lp.record_id
SET cr.last_paid_year = COALESCE(lp.last_year, YEAR(cr.created_at))
    cr.record_status = CASE 
        WHEN YEAR(NOW()) - COALESCE(lp.last_year, YEAR(cr.created_at)) >= 6 THEN 'FOR_TRANSFER'
        WHEN YEAR(NOW()) - COALESCE(lp.last_year, YEAR(cr.created_at)) >= 3 THEN 'OVERDUE' 
        ELSE 'ACTIVE'
    END
WHERE cr.record_status != 'FOR_TRANSFER' OR cr.record_status IS NULL
    ");

    $updated = $db->rowCount();
    echo "✓ Updated $updated records\n";
    
    // Notify admins of FOR_TRANSFER records
    $db->query("SELECT DISTINCT cr.payer_name, cr.deceased_name, cr.lot_number, cr.block_number
                FROM cemetery_records cr 
                WHERE cr.record_status = 'FOR_TRANSFER'");
    $forTransfer = $db->resultSet();
    
    if ($forTransfer) {
        $adminNotify = createAdminNotification(
            'for_transfer',
            'URGENT: Records Ready for Colombarium Transfer',
            count($forTransfer) . " records marked FOR_TRANSFER:\n" . 
            implode("\n", array_map(fn($r) => "- {$r['deceased_name']} (Lot {$r['lot_number']})", $forTransfer)),
            'admin/records.php?status=for_transfer'
        );
        echo "✓ Notified admins: $adminNotify\n";
    }
    
    echo "✅ Cron completed successfully\n";
    
} catch (Exception $e) {
    echo "❌ ERROR: " . $e->getMessage() . "\n";
    error_log("Overdue Cron ERROR: " . $e->getMessage());
    exit(1);
}
?>

