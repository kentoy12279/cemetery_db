<?php
/**
 * Staff — All Cemetery Records
 * Full paginated view of every record in the system.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

requireStaff();

$pageTitle = 'All Records';
global $db;

// ── PAGINATION & FILTERS ───────────────────────────────────────────────────
$perPage = 25;
$page    = max(1, (int)($_GET['page'] ?? 1));
$offset  = ($page - 1) * $perPage;

$filters = [
    'search'  => sanitize($_GET['search']  ?? ''),
    'status'  => sanitize($_GET['status']  ?? ''),
    'block'   => sanitize($_GET['block']   ?? ''),
    'sort'    => sanitize($_GET['sort']    ?? 'newest'),
];

// ── BUILD WHERE ────────────────────────────────────────────────────────────
$where    = "WHERE 1=1";
$bindings = [];

if (!empty($filters['search'])) {
    $where .= " AND (cr.record_code LIKE :s1 OR cr.deceased_name LIKE :s2
                  OR cr.payer_name LIKE :s3 OR cr.lot LIKE :s4 OR cr.block LIKE :s5)";
    $s = '%' . $filters['search'] . '%';
    $bindings[':s1']=$s; $bindings[':s2']=$s;
    $bindings[':s3']=$s; $bindings[':s4']=$s; $bindings[':s5']=$s;
}
if (!empty($filters['block'])) {
    $where .= " AND cr.block = :block";
    $bindings[':block'] = $filters['block'];
}

$orderBy = match($filters['sort']) {
    'oldest'   => 'cr.created_at ASC',
    'name'     => 'cr.deceased_name ASC',
    'balance'  => 'niche_balance DESC',
    default    => 'cr.created_at DESC',
};

// ── COUNT ──────────────────────────────────────────────────────────────────
$db->query("SELECT COUNT(*) as total FROM cemetery_records cr $where");
foreach ($bindings as $k => $v) $db->bind($k, $v);
$totalCount = (int)($db->single()['total'] ?? 0);
$totalPages = max(1, (int)ceil($totalCount / $perPage));

// ── MAIN QUERY ─────────────────────────────────────────────────────────────
$db->query("
    SELECT cr.*,
           COALESCE(ps.niche_paid,  0) AS niche_paid,
           COALESCE(ps.total_paid,  0) AS total_paid,
           GREATEST(0, COALESCE(cr.total_due,0) - COALESCE(ps.niche_paid,0)) AS niche_balance,
           p_last.or_number AS latest_or,
           p_last.date_paid AS latest_date
    FROM cemetery_records cr
    LEFT JOIN (
        SELECT record_id,
               SUM(CASE WHEN particulars='New Niche' THEN amount ELSE 0 END) AS niche_paid,
               SUM(amount) AS total_paid
        FROM payments WHERE status IN ('confirmed','paid')
        GROUP BY record_id
    ) ps ON ps.record_id = cr.id
    LEFT JOIN (
        SELECT p1.record_id, p1.or_number, p1.date_paid
        FROM payments p1
        INNER JOIN (SELECT record_id, MAX(id) AS mx FROM payments WHERE status IN ('confirmed','paid') GROUP BY record_id) p2
        ON p1.id = p2.mx
    ) p_last ON p_last.record_id = cr.id
    $where
    ORDER BY $orderBy
    LIMIT :offset, :limit
");
foreach ($bindings as $k => $v) $db->bind($k, $v);
$db->bind(':offset', $offset, PDO::PARAM_INT);
$db->bind(':limit',  $perPage, PDO::PARAM_INT);
$records = $db->resultSet() ?: [];

// ── APPLY STATUS FILTER & DECORATE ────────────────────────────────────────
$filtered = [];
foreach ($records as $r) {
    $paid = floatval($r['total_paid'] ?? 0);
    $due  = floatval($r['total_due']  ?? 0);
    if ($paid >= $due && $due > 0) { $r['display_status']='Paid';    $r['sc']='st-paid'; }
    elseif ($paid > 0)             { $r['display_status']='Partial'; $r['sc']='st-partial'; }
    else                           { $r['display_status']='Unpaid';  $r['sc']='st-unpaid'; }

    if (!empty($filters['status']) && strtolower($r['display_status']) !== strtolower($filters['status'])) continue;
    $filtered[] = $r;
}
$records = $filtered;

// Distinct blocks
$db->query("SELECT DISTINCT block FROM cemetery_records WHERE block IS NOT NULL AND block!='' ORDER BY block");
$blocks = array_column($db->resultSet() ?: [], 'block');

// Summary stats
$db->query("SELECT COUNT(*) as c, SUM(COALESCE(ps.niche_paid,0)) as tp, SUM(GREATEST(0,COALESCE(cr.total_due,0)-COALESCE(ps.niche_paid,0))) as tb
    FROM cemetery_records cr
    LEFT JOIN (SELECT record_id,SUM(CASE WHEN particulars='New Niche' THEN amount ELSE 0 END) AS niche_paid FROM payments WHERE status IN ('confirmed','paid') GROUP BY record_id) ps ON ps.record_id=cr.id");
$stats = $db->single();
?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<style>
.all-rec-header {
    background:linear-gradient(135deg,#7c3aed 0%,#6d28d9 100%);
    border-radius:14px; padding:1.25rem 1.75rem; margin-bottom:1.5rem; color:#fff;
}
.all-rec-header h2 { color:#fff; margin:0; font-size:1.35rem; font-weight:800; }
.all-rec-header p  { color:rgba(255,255,255,.8); margin:0; font-size:.85rem; }

.filter-bar {
    background:linear-gradient(135deg,#f5f3ff,#ede9fe);
    border-radius:12px; padding:1.25rem; margin-bottom:1.5rem; border:1px solid #c4b5fd;
}

.rec-table th {
    font-weight:700; background:#f5f3ff; white-space:nowrap;
    font-size:.72rem; text-transform:uppercase; letter-spacing:.04em; color:#5b21b6;
}
.rec-table td { vertical-align:middle; font-size:.83rem; }
.rec-table tbody tr:hover { background:#f5f3ff; }

.st-paid    { background:#d4edda; color:#155724; border-radius:10px; padding:2px 9px; font-size:.68rem; font-weight:700; }
.st-partial { background:#fff3cd; color:#856404; border-radius:10px; padding:2px 9px; font-size:.68rem; font-weight:700; }
.st-unpaid  { background:#f8d7da; color:#721c24; border-radius:10px; padding:2px 9px; font-size:.68rem; font-weight:700; }

.act-btn { display:inline-flex; align-items:center; justify-content:center;
  width:28px; height:28px; border-radius:6px; text-decoration:none;
  font-size:.78rem; border:none; cursor:pointer; transition:all .15s; }
.act-btn:hover { transform:scale(1.12); }
.act-view  { background:#dbeafe; color:#1e40af; }
.act-pay   { background:#d1fae5; color:#065f46; }
.act-print { background:#fef3c7; color:#92400e; }
.act-lock  { background:#f3f4f6; color:#9ca3af; cursor:not-allowed; }

.money { font-family:'Courier New',monospace; font-weight:700; }
.or-code { font-family:monospace; font-size:.73rem; background:#f5f3ff; padding:2px 7px;
  border-radius:4px; border:1px solid #c4b5fd; color:#5b21b6; }

.stat-pill { background:rgba(255,255,255,.2); border:1px solid rgba(255,255,255,.3);
  border-radius:10px; padding:.4rem 1rem; text-align:center; }
.stat-pill .val { font-size:1.2rem; font-weight:900; line-height:1; }
.stat-pill .lbl { font-size:.68rem; opacity:.85; }

.page-link { color:#7c3aed; }
.page-item.active .page-link { background:#7c3aed; border-color:#7c3aed; color:#fff; }
</style>

<div class="container-fluid px-4">

<!-- Header -->
<div class="all-rec-header d-flex justify-content-between align-items-center flex-wrap gap-3 mt-3">
    <div>
        <h2><i class="bi bi-grid-3x3-gap me-2"></i>All Cemetery Records</h2>
        <p>Complete record registry — <?= number_format($totalCount) ?> total records</p>
    </div>
    <div class="d-flex gap-2 flex-wrap align-items-center">
        <div class="stat-pill">
            <div class="val"><?= number_format($stats['c'] ?? 0) ?></div>
            <div class="lbl">Total</div>
        </div>
        <div class="stat-pill">
            <div class="val">₱<?= number_format($stats['tp'] ?? 0, 0) ?></div>
            <div class="lbl">Collected</div>
        </div>
        <div class="stat-pill">
            <div class="val">₱<?= number_format($stats['tb'] ?? 0, 0) ?></div>
            <div class="lbl">Outstanding</div>
        </div>
        <a href="add_record.php" class="btn btn-light btn-sm fw-bold">
            <i class="bi bi-plus-circle me-1"></i>Add Record
        </a>
        <a href="records.php" class="btn btn-light btn-sm fw-bold">
            <i class="bi bi-arrow-left me-1"></i>Back
        </a>
    </div>
</div>

<!-- Filters -->
<form method="GET" class="filter-bar">
    <div class="row g-2 align-items-end">
        <div class="col-md-3">
            <label class="form-label fw-bold small mb-1">🔍 Search</label>
            <input type="search" class="form-control" name="search"
                   value="<?= htmlspecialchars($filters['search']) ?>"
                   placeholder="Record code, deceased, payer…">
        </div>
        <div class="col-md-2">
            <label class="form-label fw-bold small mb-1">Status</label>
            <select class="form-select" name="status">
                <option value="">All</option>
                <option value="paid"    <?= $filters['status']==='paid'   ?'selected':'' ?>>✅ Paid</option>
                <option value="partial" <?= $filters['status']==='partial'?'selected':'' ?>>🟡 Partial</option>
                <option value="unpaid"  <?= $filters['status']==='unpaid' ?'selected':'' ?>>🔴 Unpaid</option>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label fw-bold small mb-1">Block</label>
            <select class="form-select" name="block">
                <option value="">All Blocks</option>
                <?php foreach ($blocks as $b): ?>
                <option value="<?= htmlspecialchars($b) ?>" <?= $filters['block']===$b?'selected':'' ?>>
                    Block <?= htmlspecialchars($b) ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label fw-bold small mb-1">Sort By</label>
            <select class="form-select" name="sort">
                <option value="newest"  <?= $filters['sort']==='newest' ?'selected':'' ?>>Newest First</option>
                <option value="oldest"  <?= $filters['sort']==='oldest' ?'selected':'' ?>>Oldest First</option>
                <option value="name"    <?= $filters['sort']==='name'   ?'selected':'' ?>>Name A–Z</option>
                <option value="balance" <?= $filters['sort']==='balance'?'selected':'' ?>>Highest Balance</option>
            </select>
        </div>
        <div class="col-md-2 d-flex gap-1">
            <button type="submit" class="btn flex-fill" style="background:#7c3aed;color:#fff;border-color:#7c3aed;">
                <i class="bi bi-funnel"></i> Filter
            </button>
            <a href="all_records.php" class="btn btn-outline-secondary"><i class="bi bi-x"></i></a>
        </div>
    </div>
</form>

<!-- Table -->
<div class="card shadow-sm border-0" style="border-radius:14px;overflow:hidden;">
    <div class="table-responsive">
        <table class="table table-hover mb-0 rec-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Record Code</th>
                    <th>Deceased</th>
                    <th>Payer</th>
                    <th>Location</th>
                    <th>Burial Date</th>
                    <th class="text-end">Total Due</th>
                    <th class="text-end">Paid</th>
                    <th class="text-end">Balance</th>
                    <th>Status</th>
                    <th>Latest OR#</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($records)): ?>
                    <?php foreach ($records as $i => $r): ?>
                    <tr>
                        <td class="text-muted" style="font-size:.72rem;"><?= $offset + $i + 1 ?></td>
                        <td>
                            <strong style="color:#7c3aed;font-size:.8rem;"><?= htmlspecialchars($r['record_code']) ?></strong>
                        </td>
                        <td>
                            <div class="fw-semibold"><?= htmlspecialchars($r['deceased_name']) ?></div>
                        </td>
                        <td>
                            <div style="font-size:.8rem;"><?= htmlspecialchars($r['payer_name'] ?? '—') ?></div>
                            <?php if (!empty($r['payer_contact'])): ?>
                            <div class="text-muted" style="font-size:.7rem;"><?= htmlspecialchars($r['payer_contact']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td style="font-size:.78rem;">
                            <?php if (!empty($r['block']) || !empty($r['lot'])): ?>
                            Blk <strong><?= htmlspecialchars($r['block']??'—') ?></strong>
                            · Lot <strong><?= htmlspecialchars($r['lot']??'—') ?></strong>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                        <td style="font-size:.78rem;">
                            <?= !empty($r['burial_date']) ? date('M j, Y', strtotime($r['burial_date'])) : '—' ?>
                        </td>
                        <td class="text-end">
                            <span class="money" style="color:#374151;">₱<?= number_format(floatval($r['total_due']??0),2) ?></span>
                        </td>
                        <td class="text-end">
                            <span class="money" style="color:#15803d;">₱<?= number_format(floatval($r['niche_paid']??0),2) ?></span>
                        </td>
                        <td class="text-end">
                            <?php $bal = floatval($r['niche_balance']??0); ?>
                            <span class="money" style="color:<?= $bal<=0?'#15803d':'#dc2626' ?>;">
                                ₱<?= number_format($bal,2) ?><?= $bal<=0?' ✓':'' ?>
                            </span>
                        </td>
                        <td><span class="<?= $r['sc'] ?>"><?= $r['display_status'] ?></span></td>
                        <td>
                            <?php if (!empty($r['latest_or'])): ?>
                            <span class="or-code"><?= htmlspecialchars($r['latest_or']) ?></span>
                            <?php if (!empty($r['latest_date'])): ?>
                            <div class="text-muted" style="font-size:.66rem;"><?= date('M j, Y', strtotime($r['latest_date'])) ?></div>
                            <?php endif; ?>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                        <td>
                            <div class="d-flex gap-1">
                                
                                <a href="view.php?id=<?= (int)$r['id'] ?>" class="act-btn act-view" title="View Record"><i class="bi bi-eye"></i></a>
                                <a href="add_payment.php?record_id=<?= (int)$r['id'] ?>" class="act-btn act-pay" title="Add Payment"><i class="bi bi-plus-circle"></i></a>
                                <a href="print_receipt.php?record_id=<?= (int)$r['id'] ?>" class="act-btn act-print" title="Print" target="_blank"><i class="bi bi-printer"></i></a>
                                <span class="act-btn act-lock" title="Edit requires Admin"><i class="bi bi-lock"></i></span>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                <tr>
                    <td colspan="12" class="text-center py-5 text-muted">
                        <i class="bi bi-folder2-open fs-1 d-block mb-3 opacity-25"></i>
                        No records found.
                        <?php if (!empty(array_filter(array_values($filters)))): ?>
                        <br><a href="all_records.php" class="btn btn-sm btn-outline-secondary mt-2">Clear Filters</a>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- Footer: totals + pagination -->
    <?php if ($totalPages > 1 || !empty($records)): ?>
    <div class="d-flex justify-content-between align-items-center px-4 py-3 flex-wrap gap-2"
         style="background:#f5f3ff;border-top:2px solid #c4b5fd;font-size:.83rem;">
        <span class="text-muted">
            Showing <?= $offset+1 ?>–<?= min($offset+$perPage,$totalCount) ?> of <?= number_format($totalCount) ?> records
        </span>
        <?php if ($totalPages > 1): ?>
        <nav>
            <ul class="pagination pagination-sm mb-0">
                <?php if ($page > 1): ?>
                <li class="page-item">
                    <a class="page-link" href="?<?= http_build_query(array_merge($filters, ['page'=>$page-1])) ?>">‹ Prev</a>
                </li>
                <?php endif; ?>
                <?php
                $startP = max(1, $page-2); $endP = min($totalPages, $page+2);
                for ($p = $startP; $p <= $endP; $p++): ?>
                <li class="page-item <?= $p===$page?'active':'' ?>">
                    <a class="page-link" href="?<?= http_build_query(array_merge($filters, ['page'=>$p])) ?>"><?= $p ?></a>
                </li>
                <?php endfor; ?>
                <?php if ($page < $totalPages): ?>
                <li class="page-item">
                    <a class="page-link" href="?<?= http_build_query(array_merge($filters, ['page'=>$page+1])) ?>">Next ›</a>
                </li>
                <?php endif; ?>
            </ul>
        </nav>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>

</div>

<?php include __DIR__ . '/../templates/footer.php'; ?>