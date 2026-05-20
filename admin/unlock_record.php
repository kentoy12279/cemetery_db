<?php
/**
 * Admin — Unlock Payment (FULLY FUNCTIONAL)
 * Cemetery Records and Payment Management System
 * - Lists all locked payments
 * - Allows single and bulk unlock
 * - Logs every action to audit_logs table
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireAdmin();

$pageTitle = 'Unlock Payment';
global $db;

$currentUserId = getCurrentUserId();
$currentUser   = getUserById($currentUserId);
$adminEmail    = $currentUser['email'] ?? 'admin';

// ── Helper: write audit log ───────────────────────────────────────────────────
function writeAuditLog(string $action, string $module, string $description, int $recordId = 0, string $severity = 'info'): void {
    global $db, $currentUserId, $adminEmail;
    try {
        $db->query("INSERT INTO audit_logs (user_id, user_email, action, module, description, record_id, severity, ip_address, user_agent, created_at)
                    VALUES (:uid, :email, :action, :module, :desc, :rid, :sev, :ip, :ua, NOW())");
        $db->bind(':uid',    $currentUserId);
        $db->bind(':email',  $adminEmail);
        $db->bind(':action', $action);
        $db->bind(':module', $module);
        $db->bind(':desc',   $description);
        $db->bind(':rid',    $recordId);
        $db->bind(':sev',    $severity);
        $db->bind(':ip',     $_SERVER['REMOTE_ADDR'] ?? '');
        $db->bind(':ua',     substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255));
        $db->execute();
    } catch (Exception $e) {
        // Audit log table may not exist yet — fail silently but log to error_log
        error_log('AuditLog error: ' . $e->getMessage());
    }
}

// ── AJAX: search payments ─────────────────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'search') {
    header('Content-Type: application/json');
    $q = sanitize($_GET['q'] ?? '');
    $results = [];
    if (strlen($q) >= 2) {
        $like = '%'.$q.'%';
        $db->query("
            SELECT p.id, p.or_number, p.amount, p.status, p.is_locked, p.lock_reason, p.locked_at,
                   cr.record_code, cr.deceased_name, cr.lot, cr.block,
                   p.payer_name, u.email as locked_by_email
            FROM payments p
            JOIN cemetery_records cr ON p.record_id = cr.id
            LEFT JOIN users u ON p.locked_by = u.id
            WHERE (p.or_number LIKE :q1 OR cr.record_code LIKE :q2 OR p.payer_name LIKE :q3 OR cr.deceased_name LIKE :q4)
            ORDER BY p.id DESC LIMIT 20
        ");
        $db->bind(':q1', $like); $db->bind(':q2', $like);
        $db->bind(':q3', $like); $db->bind(':q4', $like);
        $results = $db->resultSet() ?: [];
    }
    echo json_encode(['results' => $results]);
    exit;
}

// ── AJAX: get payment detail ──────────────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'detail' && isset($_GET['id'])) {
    header('Content-Type: application/json');
    $id = (int)$_GET['id'];
    $db->query("
        SELECT p.*, cr.record_code, cr.deceased_name, cr.lot, cr.block, cr.payer_name as record_payer,
               u.email as locked_by_email
        FROM payments p
        JOIN cemetery_records cr ON p.record_id = cr.id
        LEFT JOIN users u ON p.locked_by = u.id
        WHERE p.id = :id
    ");
    $db->bind(':id', $id);
    echo json_encode($db->single() ?: []);
    exit;
}

// ── AJAX: get stats ───────────────────────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'stats') {
    header('Content-Type: application/json');
    $db->query("SELECT COUNT(*) as total, SUM(CASE WHEN is_locked=1 THEN 1 ELSE 0 END) as locked, SUM(CASE WHEN is_locked=1 THEN amount ELSE 0 END) as locked_amount FROM payments");
    $s = $db->single() ?: [];
    echo json_encode($s);
    exit;
}

// ── POST: Unlock single payment ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['unlock_payment'])) {
    header('Content-Type: application/json');
    $paymentId = (int)($_POST['payment_id'] ?? 0);
    $reason    = sanitize($_POST['unlock_reason'] ?? 'Admin unlocked');

    if ($paymentId <= 0) {
        echo json_encode(['success'=>false,'message'=>'Invalid payment ID.']);
        exit;
    }

    // Fetch payment for logging
    $db->query("SELECT p.*, cr.record_code, cr.deceased_name, p.or_number FROM payments p JOIN cemetery_records cr ON p.record_id=cr.id WHERE p.id=:id");
    $db->bind(':id', $paymentId);
    $pmt = $db->single();

    if (!$pmt) {
        echo json_encode(['success'=>false,'message'=>'Payment not found.']);
        exit;
    }

    if (!(int)($pmt['is_locked'] ?? 0)) {
        echo json_encode(['success'=>false,'message'=>'Payment is not locked.']);
        exit;
    }

    try {
        $db->query("UPDATE payments SET is_locked=0, locked_by=NULL, locked_at=NULL, lock_reason=NULL, updated_at=NOW() WHERE id=:id");
        $db->bind(':id', $paymentId);
        $db->execute();

        writeAuditLog(
            'UNLOCK_PAYMENT',
            'Payments',
            "Unlocked payment OR#{$pmt['or_number']} (ID:{$paymentId}) for record {$pmt['record_code']} — {$pmt['deceased_name']}. Reason: {$reason}",
            $paymentId,
            'warning'
        );

        echo json_encode(['success'=>true,'message'=>"Payment OR#{$pmt['or_number']} unlocked successfully."]);
    } catch (Exception $e) {
        echo json_encode(['success'=>false,'message'=>'Database error: '.$e->getMessage()]);
    }
    exit;
}

// ── POST: Bulk unlock ─────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_unlock'])) {
    header('Content-Type: application/json');
    $ids    = array_filter(array_map('intval', explode(',', $_POST['ids'] ?? '')));
    $reason = sanitize($_POST['unlock_reason'] ?? 'Bulk admin unlock');

    if (empty($ids)) {
        echo json_encode(['success'=>false,'message'=>'No payment IDs provided.']);
        exit;
    }

    $unlocked = 0;
    foreach ($ids as $id) {
        $db->query("SELECT p.or_number, p.is_locked, cr.record_code, cr.deceased_name FROM payments p JOIN cemetery_records cr ON p.record_id=cr.id WHERE p.id=:id");
        $db->bind(':id', $id);
        $pmt = $db->single();
        if ($pmt && (int)($pmt['is_locked'] ?? 0)) {
            $db->query("UPDATE payments SET is_locked=0, locked_by=NULL, locked_at=NULL, lock_reason=NULL, updated_at=NOW() WHERE id=:id");
            $db->bind(':id', $id);
            $db->execute();
            writeAuditLog('BULK_UNLOCK_PAYMENT','Payments',"Bulk unlocked OR#{$pmt['or_number']} for {$pmt['record_code']}. Reason: {$reason}", $id, 'warning');
            $unlocked++;
        }
    }
    echo json_encode(['success'=>true,'message'=>"{$unlocked} payment(s) unlocked successfully.",'count'=>$unlocked]);
    exit;
}

// ── POST: Lock a payment (admin can re-lock) ──────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['lock_payment'])) {
    header('Content-Type: application/json');
    $paymentId = (int)($_POST['payment_id'] ?? 0);
    $reason    = sanitize($_POST['lock_reason'] ?? 'Admin locked');

    $db->query("SELECT p.or_number, cr.record_code, cr.deceased_name FROM payments p JOIN cemetery_records cr ON p.record_id=cr.id WHERE p.id=:id");
    $db->bind(':id', $paymentId);
    $pmt = $db->single();

    if (!$pmt) {
        echo json_encode(['success'=>false,'message'=>'Payment not found.']);
        exit;
    }

    $db->query("UPDATE payments SET is_locked=1, locked_by=:uid, locked_at=NOW(), lock_reason=:reason, updated_at=NOW() WHERE id=:id");
    $db->bind(':uid',    $currentUserId);
    $db->bind(':reason', $reason);
    $db->bind(':id',     $paymentId);
    $db->execute();

    writeAuditLog('LOCK_PAYMENT','Payments',"Locked payment OR#{$pmt['or_number']} for {$pmt['record_code']}. Reason: {$reason}", $paymentId, 'info');
    echo json_encode(['success'=>true,'message'=>"Payment OR#{$pmt['or_number']} locked."]);
    exit;
}

// ── Load locked payments list ─────────────────────────────────────────────────
$searchQ = sanitize($_GET['search'] ?? '');
$statusF = sanitize($_GET['status_filter'] ?? 'locked');

$whereSQL = "WHERE 1=1";
$bindings = [];

if ($statusF === 'locked')   { $whereSQL .= " AND p.is_locked=1"; }
if ($statusF === 'unlocked') { $whereSQL .= " AND p.is_locked=0"; }
if (!empty($searchQ)) {
    $whereSQL .= " AND (p.or_number LIKE :sq1 OR cr.record_code LIKE :sq2 OR p.payer_name LIKE :sq3 OR cr.deceased_name LIKE :sq4)";
    $sl = '%'.$searchQ.'%';
    $bindings[':sq1']=$sl; $bindings[':sq2']=$sl; $bindings[':sq3']=$sl; $bindings[':sq4']=$sl;
}

$db->query("
    SELECT p.id, p.record_id, p.or_number, p.payer_name, p.amount, p.particulars,
           p.status, p.is_locked, p.lock_reason, p.locked_at, p.date_paid, p.coverage_year,
           cr.record_code, cr.deceased_name, cr.lot, cr.block,
           u.email as locked_by_email
    FROM payments p
    JOIN cemetery_records cr ON p.record_id = cr.id
    LEFT JOIN users u ON p.locked_by = u.id
    {$whereSQL}
    ORDER BY p.is_locked DESC, p.locked_at DESC, p.id DESC
");
foreach ($bindings as $k => $v) $db->bind($k, $v);
$lockedPayments = $db->resultSet() ?: [];

$db->query("SELECT COUNT(*) as total, SUM(CASE WHEN is_locked=1 THEN 1 ELSE 0 END) as locked, COALESCE(SUM(CASE WHEN is_locked=1 THEN amount ELSE 0 END),0) as locked_amount FROM payments");
$stats = $db->single() ?: [];

// Single payment detail (URL param)
$focusPayment = null;
$focusId = (int)($_GET['id'] ?? 0);
if ($focusId > 0) {
    $db->query("SELECT p.*, cr.record_code, cr.deceased_name, cr.lot, cr.block, cr.payer_name as record_payer, u.email as locked_by_email FROM payments p JOIN cemetery_records cr ON p.record_id=cr.id LEFT JOIN users u ON p.locked_by=u.id WHERE p.id=:id");
    $db->bind(':id', $focusId);
    $focusPayment = $db->single();
}

// Recent audit log for unlocks
$db->query("SELECT al.*, u.email FROM audit_logs al LEFT JOIN users u ON al.user_id=u.id WHERE al.action IN ('UNLOCK_PAYMENT','LOCK_PAYMENT','BULK_UNLOCK_PAYMENT') ORDER BY al.created_at DESC LIMIT 10");
$recentUnlockLogs = $db->resultSet() ?: [];
?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600;700;800&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<style>
:root {
    --bg:      #f0f2f7;
    --surface: #ffffff;
    --border:  #e4e8f0;
    --text:    #1a1f36;
    --sub:     #5a6072;
    --red:     #dc2626;
    --green:   #059669;
    --amber:   #d97706;
    --radius:  14px;
    --shadow:  0 2px 12px rgba(0,0,0,.07);
    --shadow-lg: 0 8px 32px rgba(0,0,0,.12);
}
body { font-family:'DM Sans',sans-serif; background:var(--bg); }

.up-header {
    background: linear-gradient(135deg, #1e293b 0%, #0f172a 100%);
    border-radius: var(--radius); padding: 1.5rem 2rem; margin-bottom: 1.5rem;
    color: #fff; display: flex; align-items: center; justify-content: space-between;
    flex-wrap: wrap; gap: 1rem; box-shadow: 0 4px 24px rgba(15,23,42,.25);
}
.up-header h2 { margin:0; font-size:1.35rem; font-weight:800; color:#fff; display:flex; align-items:center; gap:.6rem; }
.up-header p  { margin:.3rem 0 0; color:rgba(255,255,255,.6); font-size:.83rem; }

.stat-chips { display:flex; gap:.6rem; flex-wrap:wrap; }
.stat-chip {
    background:rgba(255,255,255,.12); border:1px solid rgba(255,255,255,.2);
    border-radius:8px; padding:.35rem .9rem; font-size:.78rem; font-weight:700;
    color:#fff; display:flex; align-items:center; gap:.4rem;
}
.stat-chip.danger { background:rgba(220,38,38,.25); border-color:rgba(220,38,38,.4); }

/* Filter bar */
.up-filter {
    background:var(--surface); border:1px solid var(--border); border-radius:var(--radius);
    padding:1rem 1.25rem; margin-bottom:1.25rem; box-shadow:var(--shadow);
    display:flex; gap:.75rem; flex-wrap:wrap; align-items:flex-end;
}
.up-filter .form-control, .up-filter .form-select {
    font-size:.82rem; border:1.5px solid #e2e8f0; border-radius:9px;
    color:#1e293b!important; background:#f8fafc!important; padding:.4rem .75rem;
    transition:border-color .15s;
}
.up-filter .form-control:focus, .up-filter .form-select:focus {
    border-color:#6366f1!important; box-shadow:0 0 0 3px rgba(99,102,241,.1)!important; outline:none;
}
.up-filter label { font-size:.68rem; font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:#64748b; margin-bottom:4px; display:block; }

/* Focus panel */
.focus-panel {
    background:var(--surface); border:2px solid #fca5a5;
    border-radius:var(--radius); box-shadow:0 4px 24px rgba(220,38,38,.1);
    margin-bottom:1.25rem; overflow:hidden;
}
.focus-panel-header {
    background:linear-gradient(135deg,#7f1d1d,#dc2626);
    padding:.9rem 1.5rem; display:flex; align-items:center; justify-content:space-between; gap:.75rem;
}
.focus-panel-header h5 { margin:0; color:#fff; font-size:.95rem; font-weight:700; display:flex; align-items:center; gap:.5rem; }
.focus-panel-body { padding:1.25rem 1.5rem; }
.info-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(190px,1fr)); gap:1rem 1.5rem; margin-bottom:1.25rem; }
.info-label { font-size:.65rem; text-transform:uppercase; letter-spacing:.06em; color:var(--sub); font-weight:700; margin-bottom:2px; }
.info-value { font-size:.88rem; font-weight:600; color:var(--text); }

.warn-box {
    background:#fffbeb; border:1.5px solid #fcd34d; border-radius:10px;
    padding:.9rem 1.1rem; display:flex; align-items:flex-start; gap:.7rem; margin-bottom:1.1rem;
}
.warn-box .uw-text { font-size:.82rem; color:#78350f; line-height:1.6; }

/* Table card */
.up-card { background:var(--surface); border:1px solid var(--border); border-radius:var(--radius); box-shadow:var(--shadow); overflow:hidden; margin-bottom:1.25rem; }
.up-card-header {
    background:#f8fafc; padding:.9rem 1.25rem; border-bottom:1px solid var(--border);
    display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:.5rem;
}
.up-card-header h5 { margin:0; font-size:.9rem; font-weight:700; color:var(--text); display:flex; align-items:center; gap:.5rem; }

/* Lock table */
.lock-tbl { width:100%; border-collapse:collapse; min-width:900px; }
.lock-tbl th {
    font-size:.65rem; font-weight:700; text-transform:uppercase; letter-spacing:.07em;
    color:#64748b; padding:.65rem 1rem; background:#f8fafc; border-bottom:2px solid var(--border); white-space:nowrap;
}
.lock-tbl td {
    font-size:.8rem; color:var(--text); padding:.7rem 1rem;
    border-bottom:1px solid #f1f5f9; vertical-align:middle;
}
.lock-tbl tr:last-child td { border-bottom:none; }
.lock-tbl tr:hover td { background:#fafbff; }
.lock-tbl tr.row-unlocked { opacity:.65; }

/* Code chips */
.or-code   { font-family:'DM Mono',monospace; font-size:.76rem; background:#f0f4ff; color:#4338ca; padding:2px 8px; border-radius:5px; display:inline-block; }
.rec-code  { font-family:'DM Mono',monospace; font-size:.76rem; background:#ecfdf5; color:#065f46; padding:2px 8px; border-radius:5px; display:inline-block; }
.lock-badge { display:inline-flex; align-items:center; gap:.3rem; background:#fee2e2; color:#991b1b; padding:.2rem .6rem; border-radius:20px; font-size:.65rem; font-weight:700; white-space:nowrap; }
.unlock-badge { display:inline-flex; align-items:center; gap:.3rem; background:#dcfce7; color:#166534; padding:.2rem .6rem; border-radius:20px; font-size:.65rem; font-weight:700; white-space:nowrap; }

/* Action buttons */
.aab { width:30px; height:30px; border-radius:8px; display:inline-flex; align-items:center; justify-content:center; font-size:.78rem; text-decoration:none; border:none; cursor:pointer; transition:all .18s; }
.aab:hover { transform:scale(1.1); }
.aab-unlock { background:#fee2e2; color:#991b1b; }
.aab-lock   { background:#fef3c7; color:#92400e; }
.aab-view   { background:#dbeafe; color:#1d4ed8; }
.aab-print  { background:#d1fae5; color:#065f46; }

/* Btn unlock main */
.btn-unlock { background:linear-gradient(135deg,#dc2626,#b91c1c); border:none; border-radius:10px; padding:.65rem 1.5rem; font-size:.85rem; font-weight:700; color:#fff; cursor:pointer; transition:all .2s; display:inline-flex; align-items:center; gap:.5rem; box-shadow:0 4px 14px rgba(220,38,38,.3); }
.btn-unlock:hover { transform:translateY(-1px); box-shadow:0 6px 20px rgba(220,38,38,.4); color:#fff; }

/* Search box */
.search-wrap { position:relative; }
.search-wrap input { padding:.42rem .75rem .42rem 2.1rem; border-radius:9px; border:1.5px solid var(--border); font-size:.82rem; color:var(--text); background:#fff; width:100%; transition:border-color .15s; }
.search-wrap input:focus { outline:none; border-color:#6366f1; }
.search-wrap i { position:absolute; left:.65rem; top:50%; transform:translateY(-50%); color:#94a3b8; font-size:.8rem; }

/* Toast */
.up-toast { position:fixed; bottom:24px; right:24px; z-index:9999; background:#fff; border-radius:12px; box-shadow:0 8px 28px rgba(0,0,0,.16); padding:.9rem 1.25rem; display:flex; align-items:center; gap:.75rem; font-size:.82rem; font-weight:600; color:var(--text); border:1px solid var(--border); transform:translateY(80px); opacity:0; transition:transform .3s cubic-bezier(.34,1.56,.64,1),opacity .22s; pointer-events:none; min-width:280px; max-width:400px; }
.up-toast.show { transform:translateY(0); opacity:1; pointer-events:auto; }
.up-toast.t-success { border-left:4px solid #10b981; }
.up-toast.t-error   { border-left:4px solid #ef4444; }
.up-toast.t-info    { border-left:4px solid #6366f1; }

/* Bulk bar */
.bulk-bar { background:#1e293b; color:#fff; border-radius:10px; padding:.6rem 1rem; display:none; align-items:center; gap:.75rem; flex-wrap:wrap; margin-bottom:1rem; font-size:.82rem; }
.bulk-bar.show { display:flex; animation:slideDown .2s ease; }
@keyframes slideDown { from{opacity:0;transform:translateY(-8px)} to{opacity:1;transform:translateY(0)} }

/* Log card */
.log-item { display:flex; align-items:flex-start; gap:.75rem; padding:.65rem 0; border-bottom:1px solid #f1f5f9; font-size:.78rem; }
.log-item:last-child { border-bottom:none; }
.log-dot { width:8px; height:8px; border-radius:50%; flex-shrink:0; margin-top:4px; }
.log-dot.warn { background:#f97316; }
.log-dot.info { background:#6366f1; }

/* Scroll */
.tbl-scroll { overflow-x:auto; }
.tbl-scroll::-webkit-scrollbar { height:4px; }
.tbl-scroll::-webkit-scrollbar-thumb { background:#e2e8f0; border-radius:2px; }

/* Empty */
.up-empty { text-align:center; padding:3rem 1.5rem; color:#94a3b8; }
.up-empty i { font-size:2.8rem; opacity:.18; display:block; margin-bottom:.75rem; }
.up-empty p { font-size:.85rem; margin:0; }

@media(max-width:767px){
    .up-header { flex-direction:column; }
    .stat-chips { flex-wrap:wrap; }
}
</style>

<div class="container-fluid px-4 py-3">

<!-- Page Header -->
<div class="up-header mt-2">
    <div>
        <h2><i class="bi bi-unlock-fill"></i>Unlock Payment Manager</h2>
        <p>View, lock and unlock payment records. All actions are logged to the Audit Trail.</p>
    </div>
    <div class="stat-chips" id="statChips">
        <div class="stat-chip"><i class="bi bi-receipt"></i><span id="chipTotal"><?php echo number_format($stats['total']??0); ?> Total</span></div>
        <div class="stat-chip danger"><i class="bi bi-lock-fill"></i><span id="chipLocked"><?php echo number_format($stats['locked']??0); ?> Locked</span></div>
        <div class="stat-chip" style="background:rgba(5,150,105,.25);border-color:rgba(5,150,105,.4);">
            <i class="bi bi-cash"></i><span id="chipAmt">₱<?php echo number_format(floatval($stats['locked_amount']??0),2); ?> Locked Value</span>
        </div>
    </div>
</div>

<!-- Flash messages from direct GET (non-AJAX nav) -->
<?php if (!empty($_GET['msg'])): ?>
<div class="alert alert-success alert-dismissible fade show border-0 shadow-sm mb-3" style="border-radius:10px;">
    <i class="bi bi-check-circle me-2"></i><?php echo htmlspecialchars($_GET['msg']); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<!-- Focus Panel: single payment from URL id= -->
<?php if ($focusPayment): ?>
<div class="focus-panel">
    <div class="focus-panel-header">
        <h5><i class="bi bi-lock-fill"></i>
            <?php echo (int)($focusPayment['is_locked']??0) ? 'Locked Payment Details' : 'Payment Details (Unlocked)'; ?>
        </h5>
        <span class="<?php echo (int)($focusPayment['is_locked']??0) ? 'lock-badge' : 'unlock-badge'; ?>">
            <i class="bi bi-<?php echo (int)($focusPayment['is_locked']??0) ? 'lock' : 'unlock'; ?>-fill"></i>
            <?php echo (int)($focusPayment['is_locked']??0) ? 'LOCKED' : 'UNLOCKED'; ?>
        </span>
    </div>
    <div class="focus-panel-body">
        <div class="info-grid">
            <div><div class="info-label">OR Number</div><div class="info-value"><span class="or-code"><?php echo htmlspecialchars($focusPayment['or_number']??'—'); ?></span></div></div>
            <div><div class="info-label">Record Code</div><div class="info-value"><span class="rec-code"><?php echo htmlspecialchars($focusPayment['record_code']??'—'); ?></span></div></div>
            <div><div class="info-label">Deceased</div><div class="info-value"><?php echo htmlspecialchars($focusPayment['deceased_name']??'—'); ?></div></div>
            <div><div class="info-label">Payer</div><div class="info-value"><?php echo htmlspecialchars($focusPayment['payer_name']??$focusPayment['record_payer']??'—'); ?></div></div>
            <div><div class="info-label">Amount</div><div class="info-value text-success fw-bold">₱<?php echo number_format(floatval($focusPayment['amount']??0),2); ?></div></div>
            <div><div class="info-label">Payment Type</div><div class="info-value"><?php echo htmlspecialchars($focusPayment['particulars']??'—'); ?></div></div>
            <div><div class="info-label">Status</div><div class="info-value"><span class="badge bg-<?php echo strtolower($focusPayment['status']??'')==='confirmed'?'success':'secondary'; ?>"><?php echo ucfirst($focusPayment['status']??''); ?></span></div></div>
            <div><div class="info-label">Date Paid</div><div class="info-value"><?php echo !empty($focusPayment['date_paid'])?date('M j, Y',strtotime($focusPayment['date_paid'])):'—'; ?></div></div>
            <?php if ((int)($focusPayment['is_locked']??0)): ?>
            <div><div class="info-label">Locked By</div><div class="info-value"><?php echo htmlspecialchars($focusPayment['locked_by_email']??'System'); ?></div></div>
            <div><div class="info-label">Locked At</div><div class="info-value"><?php echo !empty($focusPayment['locked_at'])?date('M j, Y g:i A',strtotime($focusPayment['locked_at'])):'—'; ?></div></div>
            <div style="grid-column:1/-1;"><div class="info-label">Lock Reason</div><div class="info-value"><?php echo htmlspecialchars($focusPayment['lock_reason']??'No reason provided'); ?></div></div>
            <?php endif; ?>
        </div>

        <?php if ((int)($focusPayment['is_locked']??0)): ?>
        <div class="warn-box">
            <span style="font-size:1.3rem;">⚠️</span>
            <div class="uw-text">
                <strong>Warning:</strong> Unlocking this payment allows it to be edited or deleted.
                This action is permanently recorded in the <strong>Audit Log</strong>.
                Only proceed if you have verified the need to modify this record.
            </div>
        </div>
        <div class="d-flex gap-2 flex-wrap align-items-center">
            <input type="text" id="focusUnlockReason" class="form-control" style="max-width:280px;font-size:.82rem;border-radius:9px;border:1.5px solid #e2e8f0;padding:.4rem .75rem;" placeholder="Reason for unlocking (optional)">
            <button class="btn-unlock" onclick="unlockSingle(<?php echo $focusPayment['id']; ?>,true)">
                <i class="bi bi-unlock-fill"></i> Unlock This Payment
            </button>
            <a href="unlock_payment.php" class="btn btn-secondary btn-sm" style="border-radius:9px;">
                <i class="bi bi-arrow-left me-1"></i> Back
            </a>
        </div>
        <?php else: ?>
        <div class="d-flex gap-2 flex-wrap align-items-center">
            <input type="text" id="focusLockReason" class="form-control" style="max-width:280px;font-size:.82rem;border-radius:9px;border:1.5px solid #e2e8f0;padding:.4rem .75rem;" placeholder="Reason for locking">
            <button class="btn btn-warning fw-bold" style="border-radius:9px;font-size:.83rem;" onclick="lockSingle(<?php echo $focusPayment['id']; ?>)">
                <i class="bi bi-lock-fill me-1"></i> Re-Lock Payment
            </button>
            <a href="unlock_payment.php" class="btn btn-secondary btn-sm" style="border-radius:9px;"><i class="bi bi-arrow-left me-1"></i>Back</a>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<!-- Filter & search -->
<div class="up-filter">
    <div>
        <label>Filter by Status</label>
        <select class="form-select" id="statusFilter" style="min-width:140px;" onchange="applyFilter()">
            <option value="locked"   <?php echo $statusF==='locked'?'selected':''; ?>>🔒 Locked Only</option>
            <option value="unlocked" <?php echo $statusF==='unlocked'?'selected':''; ?>>🔓 Unlocked Only</option>
            <option value="all"      <?php echo $statusF==='all'?'selected':''; ?>>All Payments</option>
        </select>
    </div>
    <div style="flex:1;min-width:220px;">
        <label>Live Search</label>
        <div class="search-wrap">
            <i class="bi bi-search"></i>
            <input type="text" id="tableSearch" placeholder="OR#, record, payer, deceased…" oninput="liveSearch(this.value)">
        </div>
    </div>
    <button class="btn btn-outline-secondary btn-sm" style="border-radius:9px;font-size:.8rem;height:38px;" onclick="refreshStats()">
        <i class="bi bi-arrow-clockwise me-1"></i>Refresh Stats
    </button>
    <?php if (!empty(array_filter($lockedPayments,fn($p)=>(int)($p['is_locked']??0)))): ?>
    <button class="btn btn-danger btn-sm fw-bold" style="border-radius:9px;font-size:.8rem;height:38px;" onclick="selectAll()">
        <i class="bi bi-check2-all me-1"></i>Select All Locked
    </button>
    <?php endif; ?>
</div>

<!-- Bulk action bar -->
<div class="bulk-bar" id="bulkBar">
    <i class="bi bi-shield-exclamation"></i>
    <span id="bulkCount">0</span> payment(s) selected
    <input type="text" id="bulkReason" placeholder="Reason (optional)" style="flex:1;min-width:160px;max-width:260px;border-radius:8px;border:1px solid rgba(255,255,255,.3);background:rgba(255,255,255,.12);color:#fff;padding:.3rem .65rem;font-size:.8rem;">
    <button class="btn btn-sm btn-danger fw-bold" style="border-radius:8px;font-size:.78rem;" onclick="bulkUnlock()">
        <i class="bi bi-unlock-fill me-1"></i>Bulk Unlock
    </button>
    <button class="btn btn-sm btn-secondary" style="border-radius:8px;font-size:.78rem;" onclick="clearSelection()">
        Cancel
    </button>
</div>

<!-- Main Table -->
<div class="up-card">
    <div class="up-card-header">
        <h5>
            <i class="bi bi-lock-fill text-danger"></i>
            Payments — <?php echo $statusF==='locked'?'Locked Only':($statusF==='unlocked'?'Unlocked Only':'All'); ?>
            <span class="badge bg-danger ms-1" style="font-size:.68rem;" id="tableCount"><?php echo count($lockedPayments); ?></span>
        </h5>
        <div class="d-flex gap-2">
            <a href="?export=csv&status_filter=<?php echo $statusF; ?>&search=<?php echo urlencode($searchQ); ?>"
               class="btn btn-sm btn-outline-success" style="border-radius:8px;font-size:.78rem;">
                <i class="bi bi-download me-1"></i>Export CSV
            </a>
        </div>
    </div>

    <?php
    // CSV Export
    if (isset($_GET['export']) && $_GET['export'] === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="payments_lock_log_'.date('Y-m-d').'.csv"');
        $out = fopen('php://output','w');
        fwrite($out, chr(0xEF).chr(0xBB).chr(0xBF));
        fputcsv($out,['ID','OR#','Record','Deceased','Payer','Amount','Type','Status','Locked','Locked By','Locked At','Lock Reason']);
        foreach ($lockedPayments as $p) {
            fputcsv($out,[$p['id'],$p['or_number'],$p['record_code'],$p['deceased_name'],$p['payer_name'],number_format(floatval($p['amount']),2),$p['particulars'],$p['status'],(int)($p['is_locked']??0)?'Yes':'No',$p['locked_by_email']??'—',$p['locked_at']??'—',$p['lock_reason']??'—']);
        }
        fclose($out); exit;
    }
    ?>

    <div class="tbl-scroll">
        <table class="lock-tbl" id="lockTable">
            <thead>
                <tr>
                    <th><input type="checkbox" id="masterCheck" onchange="toggleAll(this)" style="cursor:pointer;"></th>
                    <th>#</th>
                    <th>OR Number</th>
                    <th>Record</th>
                    <th>Deceased</th>
                    <th>Payer</th>
                    <th class="text-end">Amount</th>
                    <th>Type</th>
                    <th>Date Paid</th>
                    <th>Lock Status</th>
                    <th>Locked By</th>
                    <th>Lock Reason</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody id="lockTableBody">
            <?php if (!empty($lockedPayments)): ?>
            <?php foreach ($lockedPayments as $i => $p):
                $isLocked = (int)($p['is_locked'] ?? 0);
            ?>
            <tr class="<?php echo $isLocked?'':'row-unlocked'; ?>" data-id="<?php echo $p['id']; ?>" data-locked="<?php echo $isLocked; ?>">
                <td>
                    <?php if ($isLocked): ?>
                    <input type="checkbox" class="row-check" value="<?php echo $p['id']; ?>" onchange="updateBulkBar()">
                    <?php else: ?>
                    <input type="checkbox" disabled style="opacity:.3;">
                    <?php endif; ?>
                </td>
                <td style="color:#94a3b8;font-size:.72rem;"><?php echo $i+1; ?></td>
                <td>
                    <span class="or-code"><?php echo htmlspecialchars($p['or_number']??'—'); ?></span>
                    <?php if ($p['coverage_year']??false): ?>
                    <br><small style="font-size:.65rem;color:#94a3b8;"><?php echo htmlspecialchars($p['coverage_year']); ?></small>
                    <?php endif; ?>
                </td>
                <td>
                    <a href="view_record.php?id=<?php echo (int)$p['record_id']; ?>" style="text-decoration:none;">
                        <span class="rec-code"><?php echo htmlspecialchars($p['record_code']??'—'); ?></span>
                    </a>
                    <?php if (!empty($p['block'])): ?>
                    <br><small style="font-size:.66rem;color:#94a3b8;">Blk <?php echo htmlspecialchars($p['block']); ?> · Lot <?php echo htmlspecialchars($p['lot']??'—'); ?></small>
                    <?php endif; ?>
                </td>
                <td style="font-weight:600;"><?php echo htmlspecialchars($p['deceased_name']??'—'); ?></td>
                <td><?php echo htmlspecialchars($p['payer_name']??'—'); ?></td>
                <td class="text-end" style="font-family:'DM Mono',monospace;color:#059669;font-weight:700;">₱<?php echo number_format(floatval($p['amount']??0),2); ?></td>
                <td>
                    <?php if (!empty($p['particulars'])): ?>
                    <span class="badge" style="background:#f0f4ff;color:#4338ca;font-size:.7rem;"><?php echo htmlspecialchars($p['particulars']); ?></span>
                    <?php else: ?><span style="color:#94a3b8;">—</span><?php endif; ?>
                </td>
                <td style="font-size:.78rem;color:#64748b;white-space:nowrap;">
                    <?php echo !empty($p['date_paid'])?date('M j, Y',strtotime($p['date_paid'])):'—'; ?>
                </td>
                <td>
                    <?php if ($isLocked): ?>
                    <span class="lock-badge"><i class="bi bi-lock-fill"></i> LOCKED</span>
                    <?php else: ?>
                    <span class="unlock-badge"><i class="bi bi-unlock-fill"></i> OPEN</span>
                    <?php endif; ?>
                </td>
                <td style="font-size:.75rem;color:#64748b;"><?php echo htmlspecialchars($p['locked_by_email']??'—'); ?></td>
                <td style="font-size:.73rem;color:#64748b;max-width:160px;">
                    <?php echo htmlspecialchars(mb_substr($p['lock_reason']??'—',0,50)); ?>
                    <?php echo strlen($p['lock_reason']??'')>50?'…':''; ?>
                </td>
                <td>
                    <div class="d-flex gap-1">
                        <?php if ($isLocked): ?>
                        <button class="aab aab-unlock" title="Unlock this payment"
                                onclick="unlockSingle(<?php echo $p['id']; ?>)">
                            <i class="bi bi-unlock-fill"></i>
                        </button>
                        <?php else: ?>
                        <button class="aab aab-lock" title="Re-lock this payment"
                                onclick="lockSingle(<?php echo $p['id']; ?>)">
                            <i class="bi bi-lock-fill"></i>
                        </button>
                        <?php endif; ?>
                        <a href="unlock_payment.php?id=<?php echo $p['id']; ?>" class="aab aab-view" title="View Detail">
                            <i class="bi bi-eye"></i>
                        </a>
                        <a href="print_receipt.php?record_id=<?php echo (int)$p['record_id']; ?>&payment_id=<?php echo $p['id']; ?>"
                           class="aab aab-print" title="Print Receipt" target="_blank">
                            <i class="bi bi-printer"></i>
                        </a>
                    </div>
                </td>
            </tr>
            <?php endforeach; ?>
            <?php else: ?>
            <tr>
                <td colspan="13">
                    <div class="up-empty">
                        <i class="bi bi-unlock"></i>
                        <p>No <?php echo $statusF; ?> payments found<br><small style="color:#b0bec5;">All records are currently accessible</small></p>
                    </div>
                </td>
            </tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if (!empty($lockedPayments)): ?>
    <div style="background:#f8fafc;padding:.7rem 1.25rem;border-top:1px solid var(--border);font-size:.78rem;color:#64748b;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:.5rem;">
        <span>Showing <strong id="visibleCount"><?php echo count($lockedPayments); ?></strong> record(s)</span>
        <span>Locked value: <strong style="color:#dc2626;">₱<?php echo number_format(array_sum(array_map(fn($p)=>floatval($p['amount']*($p['is_locked']??0)),$lockedPayments)),2); ?></strong></span>
    </div>
    <?php endif; ?>
</div>

<!-- Recent Audit Log -->
<?php if (!empty($recentUnlockLogs)): ?>
<div class="up-card">
    <div class="up-card-header">
        <h5><i class="bi bi-journal-text text-primary"></i>Recent Unlock / Lock Activity</h5>
        <a href="audit_logs.php?action=unlock" class="btn btn-sm btn-outline-primary" style="border-radius:8px;font-size:.75rem;">View All Logs</a>
    </div>
    <div class="card-body" style="padding:.75rem 1.25rem;">
        <?php foreach ($recentUnlockLogs as $log): ?>
        <div class="log-item">
            <div class="log-dot <?php echo str_contains($log['action']??'','UNLOCK')?'warn':'info'; ?>"></div>
            <div style="flex:1;">
                <div style="font-weight:600;color:#1c2536;font-size:.8rem;">
                    <?php echo htmlspecialchars($log['email']??'System'); ?>
                    <span class="badge ms-1" style="font-size:.62rem;background:<?php echo str_contains($log['action']??'','UNLOCK')?'#fff7ed':'#f0f4ff'; ?>;color:<?php echo str_contains($log['action']??'','UNLOCK')?'#c2410c':'#4338ca'; ?>;">
                        <?php echo htmlspecialchars($log['action']??''); ?>
                    </span>
                </div>
                <div style="font-size:.74rem;color:#64748b;margin-top:2px;"><?php echo htmlspecialchars($log['description']??''); ?></div>
            </div>
            <div style="font-size:.68rem;color:#94a3b8;white-space:nowrap;">
                <?php echo !empty($log['created_at'])?date('M j, Y g:i A',strtotime($log['created_at'])):'—'; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

</div><!-- /container -->

<!-- Toast -->
<div class="up-toast" id="upToast">
    <span id="toastIcon" style="font-size:1.1rem;"></span>
    <div>
        <div id="toastMsg" style="font-weight:700;margin-bottom:.15rem;"></div>
        <div id="toastSub" style="font-size:.72rem;color:#64748b;font-weight:400;"></div>
    </div>
</div>

<!-- Unlock reason modal -->
<div class="modal fade" id="unlockModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius:14px;border:none;box-shadow:0 20px 60px rgba(0,0,0,.2);">
            <div class="modal-header" style="background:linear-gradient(135deg,#7f1d1d,#dc2626);border:none;border-radius:14px 14px 0 0;padding:16px 20px;">
                <h6 class="modal-title" style="color:#fff;font-weight:700;display:flex;align-items:center;gap:8px;margin:0;"><i class="bi bi-unlock-fill"></i>Confirm Unlock</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" style="padding:18px 20px;">
                <p style="font-size:.85rem;color:#374151;margin-bottom:12px;">
                    You are about to unlock payment <strong id="modalORNum"></strong>.<br>
                    This allows it to be edited or deleted by authorized staff.
                </p>
                <div class="mb-1" style="font-size:.72rem;font-weight:600;color:#64748b;text-transform:uppercase;letter-spacing:.05em;">Reason for Unlock</div>
                <input type="text" id="modalReason" class="form-control" style="border-radius:9px;border:1.5px solid #e2e8f0;font-size:.83rem;" placeholder="Enter reason (optional)">
                <div style="background:#fffbeb;border:1px solid #fcd34d;border-radius:8px;padding:.65rem .85rem;margin-top:12px;font-size:.78rem;color:#78350f;">
                    ⚠️ This action will be permanently logged in the Audit Trail.
                </div>
            </div>
            <div class="modal-footer" style="border-top:1px solid #f1f5f9;padding:12px 20px;gap:8px;">
                <button class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal" style="border-radius:9px;font-size:.8rem;">Cancel</button>
                <button class="btn btn-danger btn-sm fw-bold" id="modalConfirmBtn" style="border-radius:9px;font-size:.8rem;" onclick="confirmUnlockModal()">
                    <i class="bi bi-unlock-fill me-1"></i>Yes, Unlock
                </button>
            </div>
        </div>
    </div>
</div>

<script>
let pendingUnlockId = null;
let pendingIsRow    = false;

function showToast(msg, sub='', type='success') {
    const icons = { success:'✅', error:'❌', info:'ℹ️', warning:'⚠️' };
    const t = document.getElementById('upToast');
    document.getElementById('toastIcon').textContent = icons[type]||'ℹ️';
    document.getElementById('toastMsg').textContent  = msg;
    document.getElementById('toastSub').textContent  = sub;
    t.className = 'up-toast show t-'+(type==='warning'?'info':type);
    setTimeout(()=>t.classList.remove('show'), 4500);
}

// ── Unlock single via modal ───────────────────────────────────────────────────
function unlockSingle(id, fromFocusPanel=false) {
    pendingUnlockId = id;
    pendingIsRow    = !fromFocusPanel;
    // Find OR number from table
    const row = document.querySelector(`tr[data-id="${id}"]`);
    const orNum = row ? row.querySelector('.or-code')?.textContent?.trim() : 'this payment';
    document.getElementById('modalORNum').textContent = orNum || 'this payment';
    if (fromFocusPanel) {
        document.getElementById('modalReason').value = document.getElementById('focusUnlockReason')?.value || '';
    }
    new bootstrap.Modal(document.getElementById('unlockModal')).show();
}

function confirmUnlockModal() {
    const reason = document.getElementById('modalReason').value.trim() || 'Admin unlocked via Unlock Manager';
    doUnlock(pendingUnlockId, reason);
    bootstrap.Modal.getInstance(document.getElementById('unlockModal'))?.hide();
}

function doUnlock(id, reason) {
    const fd = new FormData();
    fd.append('unlock_payment','1');
    fd.append('payment_id', id);
    fd.append('unlock_reason', reason);

    fetch(window.location.href.split('?')[0], { method:'POST', body:fd })
        .then(r=>r.json())
        .then(d=>{
            if (d.success) {
                showToast(d.message,'Payment has been unlocked and logged.','success');
                // Update row in table
                const row=document.querySelector(`tr[data-id="${id}"]`);
                if(row){
                    row.dataset.locked='0';
                    row.classList.add('row-unlocked');
                    const badge=row.querySelector('.lock-badge');
                    if(badge){ badge.className='unlock-badge'; badge.innerHTML='<i class="bi bi-unlock-fill"></i> OPEN'; }
                    const checkEl=row.querySelector('.row-check');
                    if(checkEl){ checkEl.disabled=true; checkEl.style.opacity='.3'; }
                    const unlockBtn=row.querySelector('.aab-unlock');
                    if(unlockBtn){ unlockBtn.className='aab aab-lock'; unlockBtn.title='Re-lock'; unlockBtn.innerHTML='<i class="bi bi-lock-fill"></i>'; unlockBtn.onclick=()=>lockSingle(id); }
                }
                refreshStats();
            } else {
                showToast('Failed: '+d.message,'','error');
            }
        })
        .catch(()=>showToast('Network error. Please try again.','','error'));
}

// ── Lock single ───────────────────────────────────────────────────────────────
function lockSingle(id) {
    const fromFocusPanel = !!document.getElementById('focusLockReason');
    const reason = fromFocusPanel
        ? (document.getElementById('focusLockReason')?.value?.trim() || 'Admin re-locked')
        : 'Admin re-locked via Unlock Manager';

    if (!fromFocusPanel) {
        Swal.fire({
            title:'🔒 Re-Lock Payment?',
            html:'<input id="swalReason" class="swal2-input" placeholder="Reason for locking">',
            showCancelButton:true,
            confirmButtonText:'Lock',
            confirmButtonColor:'#d97706',
            preConfirm:()=>document.getElementById('swalReason').value||'Admin re-locked',
        }).then(r=>{
            if(r.isConfirmed) doLock(id, r.value||reason);
        });
        return;
    }
    doLock(id, reason);
}

function doLock(id, reason) {
    const fd=new FormData();
    fd.append('lock_payment','1');
    fd.append('payment_id',id);
    fd.append('lock_reason',reason);
    fetch(window.location.href.split('?')[0],{method:'POST',body:fd})
        .then(r=>r.json())
        .then(d=>{
            if(d.success){ showToast(d.message,'','warning'); setTimeout(()=>location.reload(),1500); }
            else showToast('Failed: '+d.message,'','error');
        });
}

// ── Bulk unlock ───────────────────────────────────────────────────────────────
function bulkUnlock() {
    const checked=[...document.querySelectorAll('.row-check:checked')].map(c=>c.value);
    if(!checked.length){ showToast('Select at least one locked payment.','','error'); return; }
    const reason=document.getElementById('bulkReason').value.trim()||'Bulk admin unlock';

    Swal.fire({
        title:'Bulk Unlock '+checked.length+' Payment(s)?',
        text:'This will unlock all selected payments and log each action.',
        icon:'warning', showCancelButton:true,
        confirmButtonText:'Yes, Unlock All', confirmButtonColor:'#dc2626',
    }).then(r=>{
        if(!r.isConfirmed) return;
        const fd=new FormData();
        fd.append('bulk_unlock','1');
        fd.append('ids',checked.join(','));
        fd.append('unlock_reason',reason);
        fetch(window.location.href.split('?')[0],{method:'POST',body:fd})
            .then(r=>r.json())
            .then(d=>{
                if(d.success){ showToast(d.message,'','success'); setTimeout(()=>location.reload(),1500); }
                else showToast('Error: '+d.message,'','error');
            });
    });
}

// ── Selection management ──────────────────────────────────────────────────────
function updateBulkBar() {
    const checked=[...document.querySelectorAll('.row-check:checked')];
    const bar=document.getElementById('bulkBar');
    if(checked.length>0){ bar.classList.add('show'); document.getElementById('bulkCount').textContent=checked.length; }
    else bar.classList.remove('show');
}
function toggleAll(master) {
    document.querySelectorAll('.row-check:not([disabled])').forEach(c=>{ c.checked=master.checked; });
    updateBulkBar();
}
function selectAll() {
    document.querySelectorAll('.row-check:not([disabled])').forEach(c=>{ c.checked=true; });
    document.getElementById('masterCheck').checked=true;
    updateBulkBar();
}
function clearSelection() {
    document.querySelectorAll('.row-check').forEach(c=>{ c.checked=false; });
    document.getElementById('masterCheck').checked=false;
    document.getElementById('bulkBar').classList.remove('show');
}

// ── Live table search ─────────────────────────────────────────────────────────
function liveSearch(q) {
    q=q.toLowerCase();
    const rows=document.querySelectorAll('#lockTableBody tr[data-id]');
    let vis=0;
    rows.forEach(tr=>{
        const match=tr.textContent.toLowerCase().includes(q);
        tr.style.display=match?'':'none';
        if(match) vis++;
    });
    const vc=document.getElementById('visibleCount');
    if(vc) vc.textContent=vis;
}

// ── Apply status filter ───────────────────────────────────────────────────────
function applyFilter() {
    const s=document.getElementById('statusFilter').value;
    const url=new URL(window.location.href);
    url.searchParams.set('status_filter',s);
    window.location.href=url.toString();
}

// ── Refresh stats via AJAX ────────────────────────────────────────────────────
function refreshStats() {
    fetch('?ajax=stats')
        .then(r=>r.json())
        .then(d=>{
            document.getElementById('chipTotal').textContent=Number(d.total||0).toLocaleString()+' Total';
            document.getElementById('chipLocked').textContent=Number(d.locked||0).toLocaleString()+' Locked';
            document.getElementById('chipAmt').textContent='₱'+Number(d.locked_amount||0).toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2})+' Locked Value';
        });
}

// Auto-refresh stats every 30 sec
setInterval(refreshStats, 30000);
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>