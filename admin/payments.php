<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Payments';

?>
<?php include_once __DIR__ . '/../templates/header.php'; ?>

<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2">All Payments</h1>
</div>

<div class="table-responsive">
    <table class="table table-striped table-hover">
        <thead class="table-dark">
            <tr>
                <th>OR Number</th>
                <th>Record</th>
                <th>Amount</th>
                <th>Date</th>
                <th>Status</th>
                <th>Staff</th>
            </tr>
        </thead>
        <tbody>
            <?php
            $db->query("SELECT p.*, cr.deceased_name, cr.lot_number, u.email as staff_email 
                        FROM payments p 
                        JOIN cemetery_records cr ON p.record_id = cr.id 
                        LEFT JOIN users u ON p.created_by = u.id 
                        ORDER BY p.created_at DESC");
            $payments = $db->resultSet();
            foreach ($payments as $p):
            ?>
            <tr>
                <td><?php echo htmlspecialchars($p['or_number']); ?></td>
                <td><?php echo htmlspecialchars($p['deceased_name'] . ' (' . $p['lot_number'] . ')'); ?></td>
                <td><?php echo formatCurrency($p['amount']); ?></td>
                <td><?php echo formatDateTime($p['created_at']); ?></td>
                <td>
                    <span class="badge <?php echo $p['payment_status'] == 'confirmed' ? 'bg-success' : 'bg-warning'; ?>">
                        <?php echo ucfirst($p['payment_status']); ?>
                    </span>
                </td>
                <td><?php echo htmlspecialchars($p['staff_email'] ?? 'N/A'); ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>

