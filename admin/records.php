<?php
/**
 * admin Records Management
 *
 * ══════════════════════════════════════════════════════════════════════
 * LGU-COMPLIANT STATUS WORKFLOW — NO PENALTY, EVER
 * ──────────────────────────────────────────────────────────────────────
 * RULE 1 — payment_mode = niche_5yr  (new client's FIRST burial)
 * RULE 2 — payment_mode = annual_3yr (NEW burial on a fully-paid Rule-1 record)
 * RULE 3 — No penalties / interest at any stage, ever.
 *
 * DELINQUENT FLOW:
 *  1. Record hits delinquent threshold → row shows "Review" button
 *  2. Admin clicks Review → Review modal opens with full record details
 *  3. Admin confirms → clicks "Flag Delinquent" inside modal
 *  4. POST action=flag_columbarium runs → record status = DELINQUENT, is_delinquent = 1
 *  5. Record disappears from active list → appears in columbarium_transfer.php
 *  6. Only Admin role can restore from columbarium_transfer.php
 *
 * CLOUD SAVE:
 *  "Save to Google" button pushes the current active records into a
 *  Google Sheet (overwrite-style save, not a timestamped backup).
 *  See /config/gsheet_save.php and /admin/save_to_google.php.
 * ══════════════════════════════════════════════════════════════════════
 */

require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/constants.php';

requireAdmin();

$pageTitle       = 'Records Management';
$pageDescription = 'Cemetery records with LGU-compliant Niche 5-Yr / Annual 3-Yr monitoring.';

global $db;

// ══════════════════════════════════════════════════════════════════════
// DB MIGRATION — Add tracking columns if missing
// ══════════════════════════════════════════════════════════════════════
$migrationColumns = [
    'payment_mode'          => "ENUM('niche_5yr','annual_3yr') NOT NULL DEFAULT 'niche_5yr'",
    'linked_record_id'      => "INT NULL DEFAULT NULL",
    'annual_due_date'       => "DATE NULL DEFAULT NULL",
    'annual_years_unpaid'   => "TINYINT NOT NULL DEFAULT 0",
    'is_delinquent'         => "TINYINT(1) NOT NULL DEFAULT 0",
    'delinquent_flagged_at' => "DATETIME NULL DEFAULT NULL",
    'delinquent_reason'     => "VARCHAR(255) NULL DEFAULT NULL",
    'delinquent_notes'      => "TEXT NULL DEFAULT NULL",
    'reminder_sent_at'      => "DATETIME NULL DEFAULT NULL",
    'reminder_count'        => "SMALLINT NOT NULL DEFAULT 0",
    'reminder_stage'        => "VARCHAR(20) NULL DEFAULT NULL",
];
foreach ($migrationColumns as $colName => $colDef) {
    try {
        $db->query("SHOW COLUMNS FROM cemetery_records LIKE '$colName'");
        $exists = $db->single();
        if (!$exists) {
            $db->query("ALTER TABLE cemetery_records ADD COLUMN `$colName` $colDef");
            $db->execute();
        }
    } catch (\Throwable $e) { /* silently skip */ }
}

// ══════════════════════════════════════════════════════════════════════
// LGU POLICY CONSTANTS
// ══════════════════════════════════════════════════════════════════════
if (!defined('LGU_NICHE_5YR_YEARS'))      define('LGU_NICHE_5YR_YEARS', 5);
if (!defined('LGU_ANNUAL_NOTIFY_YEARS'))  define('LGU_ANNUAL_NOTIFY_YEARS', 1);
if (!defined('LGU_ANNUAL_WARNING_YEARS')) define('LGU_ANNUAL_WARNING_YEARS', 2);
if (!defined('LGU_ANNUAL_OVERDUE_YEARS')) define('LGU_ANNUAL_OVERDUE_YEARS', 3);

// ══════════════════════════════════════════════════════════════════════
// SHARED MONITORING ENGINE
// ══════════════════════════════════════════════════════════════════════
if (!function_exists('lguComputeMonitoring')) {
    function lguComputeMonitoring(array $rec): array {
        $mode = $rec['payment_mode'] ?? 'niche_5yr';
        $out = [
            'monitoring_status' => 'active',
            'payment_mode'       => $mode,
            'anchor_label'       => '',
            'anchor_date'        => '',
            'threshold_date'     => '',
            'days_to_threshold'  => null,
            'years_overdue'      => 0.0,
        ];

        if ($mode === 'annual_3yr') {
            $anchor = $rec['annual_due_date'] ?? null;
            $out['anchor_label'] = 'Annual Due Date';
            $out['anchor_date']  = $anchor;
            if (empty($anchor)) { $out['monitoring_status'] = 'active'; return $out; }
            $dueTs = strtotime($anchor);
            $now   = time();
            $out['threshold_date'] = date('Y-m-d', $dueTs);
            if ($now < $dueTs) {
                $out['monitoring_status'] = 'active';
                $out['days_to_threshold'] = (int)ceil(($dueTs - $now) / 86400);
            } else {
                $daysOverdue  = (int)floor(($now - $dueTs) / 86400);
                $yearsOverdue = $daysOverdue / 365.25;
                $out['years_overdue'] = $yearsOverdue;
                if ($yearsOverdue < LGU_ANNUAL_NOTIFY_YEARS)       $out['monitoring_status'] = 'notification';
                elseif ($yearsOverdue < LGU_ANNUAL_WARNING_YEARS)  $out['monitoring_status'] = 'warning';
                elseif ($yearsOverdue < LGU_ANNUAL_OVERDUE_YEARS)  $out['monitoring_status'] = 'overdue';
                else                                                 $out['monitoring_status'] = 'delinquent';
            }
        } else {
            $anchor = $rec['burial_date'] ?? null;
            $out['anchor_label'] = 'Burial Date';
            $out['anchor_date']  = $anchor;
            $hasPayment = floatval($rec['total_paid'] ?? 0) > 0;
            $nicheDue   = floatval($rec['niche_due'] ?? 0);
            if ($hasPayment) {
                $out['monitoring_status'] = ($nicheDue > 0 && floatval($rec['total_paid']) >= $nicheDue)
                    ? 'paid' : 'active';
            } elseif (empty($anchor)) {
                $out['monitoring_status'] = 'active';
            } else {
                $thresholdTs   = strtotime('+' . LGU_NICHE_5YR_YEARS . ' years', strtotime($anchor));
                $now           = time();
                $daysRemaining = (int)ceil(($thresholdTs - $now) / 86400);
                $out['threshold_date']    = date('Y-m-d', $thresholdTs);
                $out['days_to_threshold'] = $daysRemaining;
                $out['monitoring_status'] = $daysRemaining > 0 ? 'active' : 'delinquent';
            }
        }
        return $out;
    }
}

// ══════════════════════════════════════════════════════════════════════
// POST HANDLER
// ══════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'], $_POST['record_id'])) {
    $recordId = (int)$_POST['record_id'];
    $action   = sanitize($_POST['action']);

    // ── Archive / Restore ──
    if (in_array($action, ['archive', 'restore']) && $recordId > 0) {
        $newLock = ($action === 'archive') ? 1 : 0;
        $reason  = ($action === 'archive') ? 'Staff archive' : 'Staff restore';
        $db->query("UPDATE cemetery_records SET is_locked=:s, lock_reason=:r, locked_at=NOW() WHERE id=:id");
        $db->bind(':s', $newLock);
        $db->bind(':r', $reason);
        $db->bind(':id', $recordId);
        if ($db->execute()) {
            logAudit(getCurrentUserId(), $action . '_record', "Record ID $recordId ($action)");
            setFlashMessage('success', 'Record ' . ucfirst($action) . 'd successfully.');
        } else {
            setFlashMessage('danger', 'Action failed. Please try again.');
        }
    }

    // ── Flag for Columbarium Transfer ──
    // Only reached after admin clicks "Review" then confirms "Flag Delinquent"
    elseif ($action === 'flag_columbarium' && $recordId > 0) {
        $reason = sanitize($_POST['delinquent_reason'] ?? 'Threshold reached under LGU policy');
        $notes  = sanitize($_POST['delinquent_notes']  ?? '');
        $db->query("UPDATE cemetery_records SET
                        status                  = 'DELINQUENT',
                        is_delinquent           = 1,
                        delinquent_flagged_at   = NOW(),
                        delinquent_reason       = :reason,
                        delinquent_notes        = :notes
                    WHERE id = :id AND is_locked = 0");
        $db->bind(':reason', $reason);
        $db->bind(':notes',  $notes);
        $db->bind(':id',     $recordId);
        if ($db->execute()) {
            logAudit(getCurrentUserId(), 'flag_columbarium', "Record ID $recordId flagged DELINQUENT. Reason: $reason");
            setFlashMessage('success', '⚫ Record flagged Delinquent and sent to Columbarium Transfer queue.');
        } else {
            setFlashMessage('danger', 'Failed to flag record for Columbarium Transfer.');
        }
    }

    // ── Send Reminder ──
    elseif ($action === 'send_reminder' && $recordId > 0) {
        $db->query("SELECT id, deceased_name, record_code, email, payer_name, annual_due_date FROM cemetery_records WHERE id = :id");
        $db->bind(':id', $recordId);
        $targetRec = $db->single();
        if ($targetRec) {
            $stage = sanitize($_POST['reminder_stage'] ?? 'notification');
            $db->query("UPDATE cemetery_records SET reminder_sent_at=NOW(), reminder_count=reminder_count+1, reminder_stage=:stage WHERE id=:id");
            $db->bind(':stage', $stage);
            $db->bind(':id', $recordId);
            $db->execute();
            $stageMeta = [
                'notification' => ['subject' => "Reminder: Annual Payment Due — {$targetRec['record_code']}", 'body' => 'This is a friendly reminder that your annual payment is now due (Year 1 unpaid). No penalties apply.'],
                'warning'      => ['subject' => "Warning: Annual Payment 2 Years Unpaid — {$targetRec['record_code']}", 'body' => 'Your annual payment has been unpaid for 2 years. No penalties apply.'],
                'overdue'      => ['subject' => "URGENT: Annual Payment Overdue (Year 3) — {$targetRec['record_code']}", 'body' => 'Final reminder before Delinquent flag. No penalties apply.'],
            ];
            $meta    = $stageMeta[$stage] ?? $stageMeta['notification'];
            $emailed = false;
            if (!empty($targetRec['email']) && filter_var($targetRec['email'], FILTER_VALIDATE_EMAIL) && function_exists('sendEmail')) {
                $siteName  = defined('SITE_NAME') ? SITE_NAME : 'Cemetery Records System';
                $emailBody = "<!DOCTYPE html><html><body style='font-family:Arial,sans-serif;'><p>Dear " . htmlspecialchars($targetRec['payer_name'] ?: 'Valued Client') . ",</p><p>{$meta['body']}</p><p><strong>Record:</strong> " . htmlspecialchars($targetRec['record_code']) . " — " . htmlspecialchars($targetRec['deceased_name']) . "<br><strong>Annual Due Date:</strong> " . htmlspecialchars($targetRec['annual_due_date'] ?? '—') . "</p><p>&copy; " . date('Y') . " {$siteName}</p></body></html>";
                $emailed   = sendEmail($targetRec['email'], $meta['subject'], $emailBody);
            }
            logAudit(getCurrentUserId(), 'send_reminder', "Reminder ($stage) sent for record ID $recordId" . ($emailed ? ' — emailed.' : '.'));
            setFlashMessage('success', $emailed ? '📧 Reminder emailed successfully.' : '🔔 Reminder logged. No email on file.');
        } else {
            setFlashMessage('danger', 'Record not found.');
        }
    }

    $q = http_build_query(array_filter([
        'search' => $_GET['search'] ?? '',
        'status' => $_GET['status'] ?? '',
        'letter' => $_GET['letter'] ?? '',
        'page'   => $_GET['page']   ?? 1,
    ], fn($v) => $v !== '' && $v !== 0));
    header("Location: records.php" . ($q ? "?$q" : ''));
    exit;
}

// ══════════════════════════════════════════════════════════════════════
// QUERY PARAMS
// ══════════════════════════════════════════════════════════════════════
$search       = sanitize($_GET['search']  ?? '');
$statusFilter = sanitize($_GET['status']  ?? '');
$letterFilter = sanitize($_GET['letter']  ?? '');
$page         = max(1, (int)($_GET['page'] ?? 1));
$limit        = 25;
$offset       = ($page - 1) * $limit;

if (!empty($letterFilter)) {
    $l = strtoupper(trim($letterFilter));
    $letterFilter = (strlen($l) === 1 && $l >= 'A' && $l <= 'Z') ? $l : '';
}

// ── Counts ──────────────────────────────────────────────────────────
$db->query("SELECT COUNT(*) as total FROM cemetery_records WHERE is_locked = 1");
$archivedCount = (int)($db->single()['total'] ?? 0);

$db->query("SELECT COUNT(*) AS c FROM cemetery_records WHERE (is_delinquent = 1 OR UPPER(TRIM(status)) = 'DELINQUENT') AND is_locked = 0");
$delinquentCount = (int)($db->single()['c'] ?? 0);

// ── WHERE clauses — show active only, exclude locked and already-flagged-delinquent ──
$whereClauses = [
    "cr.is_locked = 0",
    "cr.is_delinquent = 0",
    "UPPER(TRIM(cr.status)) <> 'DELINQUENT'",
];
$params = [];

if (!empty($search)) {
    $whereClauses[] = "cr.deceased_name LIKE :search";
    $params[':search'] = "%$search%";
}
if (!empty($letterFilter)) {
    $whereClauses[] = "cr.deceased_name LIKE :letter";
    $params[':letter'] = $letterFilter . '%';
}

$isComputedFilter = in_array($statusFilter, ['Active', 'Notification', 'Warning', 'Overdue', 'Delinquent_Pending']);
if (!empty($statusFilter) && !$isComputedFilter) {
    $whereClauses[] = "cr.status = :status";
    $params[':status'] = $statusFilter;
}

$whereSQL = 'WHERE ' . implode(' AND ', $whereClauses);

$db->query("SELECT COUNT(*) as total FROM cemetery_records cr $whereSQL");
foreach ($params as $k => $v) $db->bind($k, $v);
$totalRecordsRaw = (int)($db->single()['total'] ?? 0);

$db->query("
    SELECT
        cr.id, cr.is_locked, cr.record_code, cr.deceased_name,
        cr.address, cr.date_of_death, cr.burial_date,
        cr.block, cr.lot, cr.layer, cr.grave_type,
        cr.status, cr.particulars,
        cr.payment_mode, cr.linked_record_id, cr.annual_due_date, cr.annual_years_unpaid,
        cr.is_delinquent, cr.delinquent_reason, cr.delinquent_flagged_at,
        cr.reminder_sent_at, cr.reminder_count, cr.reminder_stage,
        COALESCE(NULLIF(TRIM(cr.payer_name), ''), (
            SELECT p1.payer_name FROM payments p1
            WHERE p1.record_id = cr.id AND LOWER(TRIM(p1.status)) = 'confirmed'
            ORDER BY p1.id DESC LIMIT 1
        )) AS payer_name,
        cr.payer_contact, cr.email,
        COALESCE(cr.total_due,       0) AS niche_due,
        COALESCE(cr.maintenance_due, 0) AS maintenance_due,
        COALESCE(cr.exhume_due,      0) AS exhume_due,
        COALESCE((
            SELECT SUM(p.amount) FROM payments p
            WHERE p.record_id = cr.id AND LOWER(TRIM(p.status)) = 'confirmed'
        ), 0) AS total_paid,
        (SELECT p2.particulars FROM payments p2 WHERE p2.record_id = cr.id ORDER BY p2.created_at ASC LIMIT 1)  AS initial_particulars,
        (SELECT p3.particulars FROM payments p3 WHERE p3.record_id = cr.id AND LOWER(TRIM(p3.status))='confirmed' ORDER BY p3.created_at DESC LIMIT 1) AS latest_particulars
    FROM cemetery_records cr
    $whereSQL
    ORDER BY cr.record_code DESC
    LIMIT :limit OFFSET :offset
");
foreach ($params as $k => $v) $db->bind($k, $v);
$db->bind(':limit',  $limit);
$db->bind(':offset', $offset);
$rawRecords = $db->resultSet() ?: [];

// ══════════════════════════════════════════════════════════════════════
// COMPUTED MONITORING STATUS
// ══════════════════════════════════════════════════════════════════════
function computeMonitoring(array $rec): array {
    return lguComputeMonitoring($rec);
}

foreach ($rawRecords as &$rec) {
    $rec['grave_type'] = (!empty($rec['layer']) && $rec['layer'] > 0) ? 'Layer' : 'Floor';
    $parts = [];
    if ($rec['block']) $parts[] = 'Blk ' . $rec['block'];
    if ($rec['lot'])   $parts[] = 'Lot '  . $rec['lot'];
    if ($rec['layer']) $parts[] = 'Lyr '  . $rec['layer'];
    $rec['location']    = implode(', ', $parts) ?: 'TBD';
    $rec['particulars'] = $rec['particulars'] ?: $rec['initial_particulars'] ?: $rec['latest_particulars'] ?: 'Burial Fee';

    $mon = computeMonitoring($rec);
    $rec = array_merge($rec, $mon);

    switch ($rec['monitoring_status']) {
        case 'delinquent':
            // Still in active list = computed delinquent but NOT yet admin-flagged
            // Shows "Review" button so admin can review before flagging
            $rec['status_label'] = 'Pending Review — Delinquent';
            $rec['pill_class']   = 'pill-delinquent-pending';
            $rec['dot_color']    = '#7c3aed';
            $rec['row_class']    = 'row-delinquent-pending';
            break;
        case 'overdue':
            $rec['status_label'] = 'Overdue (Yr 3 Unpaid)';
            $rec['pill_class']   = 'pill-overdue';
            $rec['dot_color']    = '#dc2626';
            $rec['row_class']    = 'row-overdue';
            break;
        case 'warning':
            $rec['status_label'] = 'Warning (Yr 2 Unpaid)';
            $rec['pill_class']   = 'pill-warning';
            $rec['dot_color']    = '#f97316';
            $rec['row_class']    = 'row-warning';
            break;
        case 'notification':
            $rec['status_label'] = 'Notification (Yr 1 Unpaid)';
            $rec['pill_class']   = 'pill-notification';
            $rec['dot_color']    = '#eab308';
            $rec['row_class']    = 'row-notification';
            break;
        case 'paid':
            $rec['status_label'] = 'Paid';
            $rec['pill_class']   = 'pill-paid';
            $rec['dot_color']    = '#3b82f6';
            $rec['row_class']    = '';
            break;
        default:
            $rec['status_label'] = 'Active';
            $rec['pill_class']   = 'pill-active';
            $rec['dot_color']    = '#10b981';
            $rec['row_class']    = '';
    }
}
unset($rec);

if (!empty($statusFilter)) {
    switch ($statusFilter) {
        case 'Active':
            $rawRecords = array_values(array_filter($rawRecords, fn($r) => in_array($r['monitoring_status'], ['active', 'paid'])));
            break;
        case 'Notification':
            $rawRecords = array_values(array_filter($rawRecords, fn($r) => $r['monitoring_status'] === 'notification'));
            break;
        case 'Warning':
            $rawRecords = array_values(array_filter($rawRecords, fn($r) => $r['monitoring_status'] === 'warning'));
            break;
        case 'Overdue':
            $rawRecords = array_values(array_filter($rawRecords, fn($r) => $r['monitoring_status'] === 'overdue'));
            break;
        case 'Delinquent_Pending':
            $rawRecords = array_values(array_filter($rawRecords, fn($r) => $r['monitoring_status'] === 'delinquent'));
            break;
    }
}

$db->query("
    SELECT cr.id, cr.payment_mode, cr.burial_date, cr.annual_due_date, cr.total_due AS niche_due,
        COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.record_id = cr.id AND LOWER(TRIM(p.status)) = 'confirmed'), 0) AS total_paid
    FROM cemetery_records cr
    WHERE cr.is_locked = 0 AND cr.is_delinquent = 0 AND UPPER(TRIM(cr.status)) <> 'DELINQUENT'
");
$allForCount = $db->resultSet() ?: [];

$statusCounts = ['active' => 0, 'notification' => 0, 'warning' => 0, 'overdue' => 0, 'delinquent_pending' => 0];
foreach ($allForCount as $row) {
    $m = computeMonitoring($row);
    if (in_array($m['monitoring_status'], ['active', 'paid']))  $statusCounts['active']++;
    elseif ($m['monitoring_status'] === 'notification')          $statusCounts['notification']++;
    elseif ($m['monitoring_status'] === 'warning')               $statusCounts['warning']++;
    elseif ($m['monitoring_status'] === 'overdue')               $statusCounts['overdue']++;
    elseif ($m['monitoring_status'] === 'delinquent')            $statusCounts['delinquent_pending']++;
}

$totalRecords = count($rawRecords);
$totalPages   = max(1, (int)ceil(($isComputedFilter ? $totalRecords : $totalRecordsRaw) / $limit));
$records      = $rawRecords;

function buildUrl(int $pageNum, string $search, string $status, string $letter): string {
    return 'records.php?' . http_build_query(array_filter([
        'page' => $pageNum, 'search' => $search, 'status' => $status, 'letter' => $letter,
    ], fn($v) => $v !== '' && $v !== 0));
}
?>
<?php include '../templates/header.php'; ?>

<link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;700&display=swap" rel="stylesheet">

<style>
:root {
    --rm-bg:#f5f6fa; --rm-surface:#ffffff; --rm-border:#e8eaf0;
    --rm-navy:#0d1b2a; --rm-ink:#1c2536; --rm-sub:#64748b;
    --rm-radius:12px; --rm-shadow:0 2px 12px rgba(13,27,42,.07);
}
.rm-page { font-family:'Sora',sans-serif; background:var(--rm-bg); min-height:100vh; }
.rm-header { background:linear-gradient(135deg,#0d1b2a 0%,#1e3a5f 60%,#0d2d4a 100%); border-radius:16px; padding:1.4rem 2rem; margin-bottom:1.4rem; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:.9rem; box-shadow:0 6px 28px rgba(13,27,42,.28); position:relative; overflow:hidden; }
.rm-header::before { content:''; position:absolute; top:-40px; right:-40px; width:200px; height:200px; border-radius:50%; background:rgba(37,99,235,.1); pointer-events:none; }
.rm-header h2 { margin:0; font-size:1.3rem; font-weight:800; color:#fff; display:flex; align-items:center; gap:.55rem; letter-spacing:-.02em; }
.rm-header p  { margin:.25rem 0 0; color:rgba(255,255,255,.55); font-size:.78rem; }
.rm-header-actions { display:flex; gap:.55rem; flex-wrap:wrap; align-items:center; }
.rm-btn { display:inline-flex; align-items:center; gap:.38rem; padding:.45rem 1rem; border-radius:9px; font-size:.77rem; font-weight:700; text-decoration:none; border:none; cursor:pointer; transition:all .18s; white-space:nowrap; font-family:'Sora',sans-serif; }
.rm-btn:hover { transform:translateY(-1px); text-decoration:none; }
.rm-btn:disabled { opacity:.65; cursor:not-allowed; transform:none; }
.rm-btn-indigo  { background:#4f46e5; color:#fff; box-shadow:0 2px 10px rgba(79,70,229,.35); }
.rm-btn-indigo:hover { background:#4338ca; color:#fff; }
.rm-btn-ghost   { background:rgba(255,255,255,.12); color:#fff; border:1px solid rgba(255,255,255,.2); }
.rm-btn-ghost:hover { background:rgba(255,255,255,.22); color:#fff; }
.rm-btn-outline { background:#fff; color:#374151; border:1px solid var(--rm-border); }
.rm-btn-outline:hover { background:#f8fafc; color:#1e293b; }
.rm-btn-red   { background:rgba(0,0,0,.3); color:#fca5a5; border:1px solid rgba(0,0,0,.4); }
.rm-btn-red:hover { background:rgba(0,0,0,.5); color:#fff; }
.rm-btn-amber { background:rgba(217,119,6,.15); color:#fde68a; border:1px solid rgba(217,119,6,.3); }
.rm-btn-amber:hover { background:rgba(217,119,6,.3); color:#fff; }
.rm-btn-blue  { background:rgba(59,130,246,.15); color:#bfdbfe; border:1px solid rgba(59,130,246,.3); }
.rm-btn-blue:hover { background:rgba(59,130,246,.3); color:#fff; }
.rm-btn-green { background:rgba(16,185,129,.15); color:#a7f3d0; border:1px solid rgba(16,185,129,.35); }
.rm-btn-green:hover { background:rgba(16,185,129,.3); color:#fff; }

.qf-bar { display:flex; gap:.5rem; flex-wrap:wrap; align-items:stretch; background:var(--rm-surface); border:1px solid var(--rm-border); border-radius:14px; padding:.7rem 1rem; margin-bottom:1rem; box-shadow:var(--rm-shadow); }
.qf-label { font-size:.67rem; font-weight:800; text-transform:uppercase; letter-spacing:.08em; color:var(--rm-sub); display:flex; align-items:center; gap:.3rem; white-space:nowrap; padding-right:.4rem; border-right:2px solid #e8eaf0; margin-right:.1rem; flex-shrink:0; align-self:center; }
.qf-btn { display:inline-flex; flex-direction:column; align-items:center; justify-content:center; gap:1px; padding:.5rem .95rem; border-radius:10px; font-size:.73rem; font-weight:700; text-decoration:none; border:2px solid transparent; cursor:pointer; transition:all .17s; white-space:nowrap; font-family:'Sora',sans-serif; min-width:82px; line-height:1.2; }
.qf-btn:hover { transform:translateY(-2px); text-decoration:none; }
.qf-btn .qc { font-size:1.1rem; font-weight:900; line-height:1; font-family:'JetBrains Mono',monospace; }
.qf-btn .ql { font-size:.61rem; font-weight:700; text-transform:uppercase; letter-spacing:.06em; opacity:.85; }
.qf-all    { background:#f1f5f9; color:#334155; border-color:#e2e8f0; }
.qf-all:hover,.qf-all.qf-on { background:#0f172a; color:#fff; border-color:#0f172a; }
.qf-active { background:#f0fdf4; color:#065f46; border-color:#bbf7d0; }
.qf-active:hover,.qf-active.qf-on { background:#059669; color:#fff; border-color:#047857; box-shadow:0 3px 12px rgba(5,150,105,.3); }
.qf-notif  { background:#fefce8; color:#713f12; border-color:#fde68a; }
.qf-notif:hover,.qf-notif.qf-on { background:#ca8a04; color:#fff; border-color:#a16207; }
.qf-warn   { background:#fff7ed; color:#7c2d12; border-color:#fdba74; }
.qf-warn:hover,.qf-warn.qf-on { background:#ea580c; color:#fff; border-color:#c2410c; }
.qf-overdue{ background:#fef2f2; color:#7f1d1d; border-color:#fca5a5; }
.qf-overdue:hover,.qf-overdue.qf-on { background:#dc2626; color:#fff; border-color:#b91c1c; }
.qf-delinq-pending { background:#f5f3ff; color:#5b21b6; border-color:#ddd6fe; }
.qf-delinq-pending:hover,.qf-delinq-pending.qf-on { background:#7c3aed; color:#fff; border-color:#6d28d9; }
.qf-delinq-pending .qc { animation:blink-count 1.4s infinite; }
.qf-delinq { background:#0a0a0a; color:#fca5a5; border-color:#3f3f3f; }
.qf-delinq:hover,.qf-delinq.qf-on { background:#000; color:#fff; border-color:#000; }
.qf-delinq .qc { animation:blink-count 1.4s infinite; }
@keyframes blink-count { 0%,100%{opacity:1} 50%{opacity:.5} }
.qf-pulse { display:inline-block; width:6px; height:6px; border-radius:50%; background:#dc2626; position:absolute; top:5px; right:6px; animation:blink 1s infinite; }
.qf-pulse-purple { display:inline-block; width:6px; height:6px; border-radius:50%; background:#7c3aed; position:absolute; top:5px; right:6px; animation:blink 1s infinite; }
@keyframes blink { 0%,100%{opacity:1} 50%{opacity:.15} }

.archive-notice { display:flex; align-items:center; gap:10px; background:#fffbeb; border:1px solid #fde68a; border-radius:12px; padding:10px 16px; margin-bottom:16px; font-size:.8rem; color:#92400e; }
.archive-notice a { color:#d97706; font-weight:700; text-decoration:none; }

.filter-card { background:#fff; border:1px solid var(--rm-border); border-radius:12px; padding:1rem 1.2rem; margin-bottom:1rem; box-shadow:var(--rm-shadow); }
.filter-card .form-label { font-size:.7rem; font-weight:700; color:var(--rm-sub); text-transform:uppercase; letter-spacing:.06em; margin-bottom:4px; display:block; }
.filter-card .form-control,.filter-card .form-select { font-size:.81rem; border:1.5px solid #e2e8f0; border-radius:8px; color:#1e293b !important; background:#f8fafc !important; padding:.42rem .75rem; transition:border-color .15s; }
.filter-card .form-control:focus,.filter-card .form-select:focus { border-color:#4f46e5; box-shadow:0 0 0 3px rgba(79,70,229,.12); }
.filter-card .input-group-text { background:#f8fafc; border:1.5px solid #e2e8f0; border-right:none; border-radius:8px 0 0 8px; color:#94a3b8; }
.filter-card .input-group .form-control { border-left:none; border-radius:0 8px 8px 0; }

.az-bar { background:#fff; border:1px solid var(--rm-border); border-radius:12px; padding:.65rem 1rem; margin-bottom:1rem; box-shadow:var(--rm-shadow); display:flex; align-items:center; gap:.45rem; flex-wrap:wrap; }
.az-bar-label { font-size:.68rem; font-weight:700; text-transform:uppercase; letter-spacing:.07em; color:var(--rm-sub); flex-shrink:0; }
.az-btn { display:inline-flex; align-items:center; justify-content:center; min-width:29px; height:29px; border-radius:7px; font-size:.72rem; font-weight:700; text-decoration:none; border:1.5px solid #e2e8f0; color:#475569; background:#f8fafc; transition:all .15s; flex-shrink:0; padding:0 5px; }
.az-btn:hover { background:#4f46e5; color:#fff; border-color:#4f46e5; transform:translateY(-1px); text-decoration:none; }
.az-btn.active { background:#4f46e5; color:#fff; border-color:#3730a3; }
.az-btn.az-all { background:#f1f5f9; color:#334155; border-color:#cbd5e1; font-size:.68rem; padding:0 9px; }
.az-btn.az-all:hover,.az-btn.az-all.active { background:#0f172a; color:#fff; border-color:#0f172a; }
.az-active-badge { display:inline-flex; align-items:center; gap:4px; background:#eff6ff; border:1.5px solid #bfdbfe; border-radius:20px; padding:3px 10px; font-size:.7rem; font-weight:700; color:#1d4ed8; white-space:nowrap; margin-left:auto; flex-shrink:0; }

.table-card { background:#fff; border:1px solid var(--rm-border); border-radius:16px; overflow:hidden; box-shadow:var(--rm-shadow); margin-bottom:1.5rem; }
.table-card-header { display:flex; align-items:center; justify-content:space-between; padding:.9rem 1.25rem; border-bottom:1px solid #f1f5f9; flex-wrap:wrap; gap:.6rem; }
.table-card-title { font-size:.88rem; font-weight:700; color:#1e293b; display:flex; align-items:center; gap:.5rem; margin:0; }
.count-badge { background:#f0f4ff; color:#4f46e5; border-radius:20px; font-size:.66rem; font-weight:700; padding:2px 9px; }
.count-badge-red { background:#0a0a0a; color:#fca5a5; border:1px solid #3f3f3f; border-radius:20px; font-size:.66rem; font-weight:700; padding:2px 9px; }
.count-badge-amber { background:#fffbeb; color:#92400e; border:1px solid #fde68a; border-radius:20px; font-size:.66rem; font-weight:700; padding:2px 9px; }
.count-badge-purple { background:#f5f3ff; color:#5b21b6; border:1px solid #ddd6fe; border-radius:20px; font-size:.66rem; font-weight:700; padding:2px 9px; }

.rm-table { width:100%; border-collapse:collapse; font-size:.78rem; min-width:1020px; font-family:'Sora',sans-serif; }
.rm-table thead th { font-size:.64rem; font-weight:700; text-transform:uppercase; letter-spacing:.07em; color:#94a3b8; background:#f8fafc; padding:.6rem .9rem; border-bottom:2px solid #e8eaf0; white-space:nowrap; }
.rm-table tbody td { padding:.65rem .9rem; border-bottom:1px solid #f8fafc; color:#374151; vertical-align:middle; }
.rm-table tbody tr:last-child td { border-bottom:none; }
.rm-table tbody tr:hover td { background:#fafbff; }
.rm-table th:last-child,.rm-table td:last-child { position:sticky; right:0; z-index:2; background:#fff; box-shadow:-3px 0 10px rgba(0,0,0,.05); min-width:120px; }
.rm-table th:last-child { background:#f8fafc; z-index:3; }

/* Row tints */
.row-delinquent-pending td { background:#faf5ff !important; border-bottom:1px solid #ddd6fe !important; }
.row-delinquent-pending:hover td { background:#f3e8ff !important; }
.row-delinquent-pending td:last-child { background:#faf5ff !important; }
.row-overdue td { background:#fff8f8 !important; border-bottom:1px solid #fee2e2 !important; }
.row-overdue:hover td { background:#fef2f2 !important; }
.row-overdue td:last-child { background:#fff8f8 !important; }
.row-warning td { background:#fff7ed !important; border-bottom:1px solid #fed7aa !important; }
.row-warning:hover td { background:#fff3e6 !important; }
.row-warning td:last-child { background:#fff7ed !important; }
.row-notification td { background:#fefce8 !important; border-bottom:1px solid #fef08a !important; }
.row-notification:hover td { background:#fefce0 !important; }
.row-notification td:last-child { background:#fefce8 !important; }

.rec-code { font-family:'JetBrains Mono',monospace; font-size:.78rem; font-weight:700; color:#4f46e5; background:#f0f4ff; padding:2px 8px; border-radius:5px; display:inline-block; }
.row-overdue .rec-code { color:#dc2626 !important; background:#fff1f2 !important; }
.row-warning .rec-code { color:#ea580c !important; background:#fff7ed !important; }
.row-delinquent-pending .rec-code { color:#7c3aed !important; background:#f5f3ff !important; }
.loc-code { font-family:'JetBrains Mono',monospace; font-size:.7rem; font-weight:600; color:#4f46e5; background:#f0f4ff; border-radius:5px; padding:2px 7px; }
.grave-pill { font-size:.63rem; font-weight:700; padding:2px 8px; border-radius:20px; background:#e0f2fe; color:#0369a1; }
.mode-pill  { font-size:.6rem; font-weight:700; padding:2px 7px; border-radius:20px; display:inline-block; }
.mode-niche  { background:#e0e7ff; color:#3730a3; }
.mode-annual { background:#fce7f3; color:#86198f; }

.status-pill { display:inline-flex; align-items:center; gap:5px; font-size:.67rem; font-weight:700; padding:3px 10px; border-radius:20px; white-space:nowrap; }
.status-dot  { width:6px; height:6px; border-radius:50%; flex-shrink:0; }
.pill-active              { background:#d1fae5; color:#065f46; }
.pill-paid                { background:#dbeafe; color:#1e40af; }
.pill-notification        { background:#fef9c3; color:#713f12; border:1px solid #fde68a; }
.pill-warning             { background:#fff3e6; color:#7c2d12; border:1px solid #fdba74; }
.pill-overdue             { background:#fee2e2; color:#991b1b; border:1px solid #fca5a5; animation:blink-hard .9s infinite; }
.pill-delinquent-pending  { background:#f5f3ff; color:#5b21b6; border:1px solid #ddd6fe; animation:blink-hard .9s infinite; }
.pill-delinquent          { background:#0a0a0a; color:#fca5a5; border:1px solid #3f3f3f; }
@keyframes blink-hard { 0%,100%{opacity:1} 50%{opacity:.7} }

.countdown-chip { display:inline-flex; align-items:center; gap:3px; font-size:.62rem; font-weight:700; padding:1px 7px; border-radius:8px; white-space:nowrap; margin-top:3px; }
.cc-overdue  { background:#fee2e2; color:#991b1b; border:1px solid #fca5a5; }
.cc-warning  { background:#fff3e6; color:#7c2d12; border:1px solid #fdba74; }
.cc-notif    { background:#fef9c3; color:#713f12; border:1px solid #fde68a; }
.cc-normal   { background:#f0fdf4; color:#166534; border:1px solid #bbf7d0; }
.cc-dlq-pend { background:#f5f3ff; color:#5b21b6; border:1px solid #ddd6fe; }

.flash-alert   { display:flex; align-items:center; gap:10px; padding:11px 16px; border-radius:11px; font-size:.82rem; font-weight:500; margin-bottom:16px; border:1px solid transparent; }
.flash-success { background:#f0fdf4; color:#15803d; border-color:#bbf7d0; }
.flash-danger  { background:#fff1f2; color:#be123c; border-color:#fecdd3; }
.modal-content { border-radius:16px !important; border:none !important; }

.pagination-wrap { display:flex; justify-content:space-between; align-items:center; padding:.8rem 1.25rem; border-top:1px solid #f1f5f9; background:#fafbfc; flex-wrap:wrap; gap:.6rem; }
.pag-info { font-size:.77rem; color:#64748b; }
.pag-list { display:flex; gap:4px; list-style:none; margin:0; padding:0; }
.pag-list .pag-item a,.pag-list .pag-item span { display:flex; align-items:center; justify-content:center; min-width:30px; height:30px; border-radius:7px; font-size:.76rem; font-weight:600; border:1px solid #e2e8f0; background:#fff; color:#374151; text-decoration:none; padding:0 7px; transition:all .15s; }
.pag-list .pag-item a:hover { background:#f0f4ff; border-color:#c7d2fe; color:#4f46e5; }
.pag-list .pag-item.active span { background:#4f46e5; border-color:#4f46e5; color:#fff; }
.pag-list .pag-item.disabled span { color:#cbd5e1; cursor:not-allowed; }

.empty-state { text-align:center; padding:55px 20px; }
.empty-state i { font-size:2.4rem; color:#cbd5e1; margin-bottom:12px; display:block; }
.empty-state h6 { color:#374151; font-weight:700; margin-bottom:4px; }
.empty-state p  { color:#94a3b8; font-size:.81rem; margin:0; }

.ap-act { display:flex; gap:4px; flex-wrap:wrap; }
.aab { width:29px; height:29px; border-radius:7px; display:flex; align-items:center; justify-content:center; font-size:.76rem; text-decoration:none; border:none; cursor:pointer; transition:all .15s; }
.aab:hover { transform:scale(1.09); box-shadow:0 3px 10px rgba(0,0,0,.14); }
.aab-info    { background:#fef3c7; color:#92400e; }
.aab-archive { background:#fff1f2; color:#be123c; }
.aab-review  { background:#f5f3ff; color:#5b21b6; border:1px solid #ddd6fe; width:auto; padding:0 11px; font-size:.72rem; font-weight:700; gap:4px; }
.aab-review:hover { background:#7c3aed; color:#fff; border-color:#6d28d9; }
.aab-remind-notif { background:#fef9c3; color:#713f12; border:1px solid #fde68a; width:auto; padding:0 9px; font-size:.7rem; font-weight:700; cursor:pointer; }
.aab-remind-warn  { background:#fff3e6; color:#7c2d12; border:1px solid #fdba74; width:auto; padding:0 9px; font-size:.7rem; font-weight:700; cursor:pointer; }
.aab-remind-over  { background:#fee2e2; color:#991b1b; border:1px solid #fca5a5; width:auto; padding:0 9px; font-size:.7rem; font-weight:700; cursor:pointer; }

/* Review modal details table */
.review-detail-table td { padding:7px 10px; font-size:.82rem; border-bottom:1px solid #f1f5f9; }
.review-detail-table td:first-child { font-weight:700; color:#64748b; width:42%; }
.review-detail-table tr:last-child td { border-bottom:none; }

/* Save-to-Google toast */
.gsave-toast { position:fixed; bottom:24px; right:24px; z-index:9999; background:#fff; border-radius:12px; box-shadow:0 8px 28px rgba(0,0,0,.16); padding:.9rem 1.25rem; display:flex; align-items:center; gap:.75rem; font-size:.82rem; font-weight:600; color:#1c2536; border:1px solid #e8eaf0; border-left:4px solid #10b981; transform:translateY(80px); opacity:0; transition:transform .3s cubic-bezier(.34,1.56,.64,1),opacity .22s ease; pointer-events:none; min-width:260px; max-width:420px; font-family:'Sora',sans-serif; }
.gsave-toast.show { transform:translateY(0); opacity:1; pointer-events:auto; }
.gsave-toast.gsave-error { border-left-color:#dc2626; }

@media (max-width:767px) {
    .rm-header { padding:1rem 1.1rem; }
    .qf-btn { min-width:68px; padding:.42rem .65rem; }
    .qf-btn .qc { font-size:.92rem; }
}
</style>

<div class="rm-page">
<div class="container-fluid px-3 py-3">

<?php if ($flash = getFlashMessage()): ?>
<div class="flash-alert flash-<?= $flash['type'] ?>">
    <i class="bi bi-<?= $flash['type'] === 'success' ? 'check-circle-fill' : 'exclamation-triangle-fill' ?>"></i>
    <?= $flash['message'] ?>
</div>
<?php endif; ?>

<!-- PAGE HEADER -->
<div class="rm-header">
    <div>
        <h2>
            <i class="bi bi-table"></i>
            Records Management
            <span style="background:rgba(255,255,255,.13);padding:.14rem .6rem;border-radius:8px;font-size:.82rem;">
                Active Records
            </span>
        </h2>
        <p>LGU Cemetery — Niche 5-Yr (Rule 1) · Annual 3-Yr (Rule 2) · Notification → Warning → Overdue → Review → Delinquent · No Penalty</p>
    </div>
    <div class="rm-header-actions">
        

        <?php if ($delinquentCount > 0): ?>
        <a href="columbarium_transfer.php" class="rm-btn rm-btn-red">
            <i class="bi bi-exclamation-octagon-fill"></i>
            <?= $delinquentCount ?> For Columbarium Transfer
        </a>
        <?php endif; ?>
        <a href="payments_history.php" class="rm-btn rm-btn-blue">
            <i class="bi bi-clock-history"></i> Payments History
        </a>
        
        <a href="add_records.php" class="rm-btn rm-btn-indigo">
            <i class="bi bi-plus-circle-fill"></i> Add New Record
        </a>
        <a href="import_records.php" class="rm-btn rm-btn-green">
    <i class="bi bi-cloud-arrow-down-fill"></i> Import Records
</a>
    </div>
</div>

<!-- ARCHIVE NOTICE -->
<?php if ($archivedCount > 0): ?>
<div class="archive-notice">
    <i class="bi bi-archive-fill" style="color:#d97706;flex-shrink:0;"></i>
    <span>
        <strong><?= number_format($archivedCount) ?> archived record<?= $archivedCount !== 1 ? 's' : '' ?></strong> hidden from this view.
        <a href="archive_record.php">View &amp; manage archived records →</a>
    </span>
</div>
<?php endif; ?>

<!-- QUICK-FILTER STATUS BAR -->
<?php
$qfBase = array_filter(['search' => $search, 'letter' => $letterFilter], fn($v) => $v !== '');
function qfUrl(string $status, array $base): string {
    $p = $status ? array_merge($base, ['status' => $status]) : $base;
    return 'records.php' . (!empty($p) ? '?' . http_build_query($p) : '');
}
$totalActive = array_sum($statusCounts);
?>
<div class="qf-bar">
    <span class="qf-label"><i class="bi bi-lightning-fill"></i> Quick Filter</span>
    <a href="<?= htmlspecialchars(qfUrl('', $qfBase)) ?>" class="qf-btn qf-all <?= $statusFilter===''?'qf-on':'' ?>">
        <span class="qc"><?= number_format($totalActive) ?></span><span class="ql">All Active</span>
    </a>
    <a href="<?= htmlspecialchars(qfUrl('Active', $qfBase)) ?>" class="qf-btn qf-active <?= $statusFilter==='Active'?'qf-on':'' ?>">
        <span class="qc"><?= number_format($statusCounts['active']) ?></span><span class="ql">🟢 Active</span>
    </a>
    <a href="<?= htmlspecialchars(qfUrl('Notification', $qfBase)) ?>" class="qf-btn qf-notif <?= $statusFilter==='Notification'?'qf-on':'' ?>">
        <span class="qc"><?= number_format($statusCounts['notification']) ?></span><span class="ql">🟡 Notification</span>
    </a>
    <a href="<?= htmlspecialchars(qfUrl('Warning', $qfBase)) ?>" class="qf-btn qf-warn <?= $statusFilter==='Warning'?'qf-on':'' ?>" style="position:relative;">
        <?php if ($statusCounts['warning'] > 0): ?><span class="qf-pulse"></span><?php endif; ?>
        <span class="qc"><?= number_format($statusCounts['warning']) ?></span><span class="ql">🟠 Warning</span>
    </a>
    <a href="<?= htmlspecialchars(qfUrl('Overdue', $qfBase)) ?>" class="qf-btn qf-overdue <?= $statusFilter==='Overdue'?'qf-on':'' ?>" style="position:relative;">
        <?php if ($statusCounts['overdue'] > 0): ?><span class="qf-pulse"></span><?php endif; ?>
        <span class="qc"><?= number_format($statusCounts['overdue']) ?></span><span class="ql">🔴 Overdue</span>
    </a>
    <?php if ($statusCounts['delinquent_pending'] > 0): ?>
    <a href="<?= htmlspecialchars(qfUrl('Delinquent_Pending', $qfBase)) ?>" class="qf-btn qf-delinq-pending <?= $statusFilter==='Delinquent_Pending'?'qf-on':'' ?>" style="position:relative;">
        <span class="qf-pulse-purple"></span>
        <span class="qc"><?= number_format($statusCounts['delinquent_pending']) ?></span><span class="ql">🟣 Needs Review</span>
    </a>
    <?php endif; ?>
    <?php if ($delinquentCount > 0): ?>
    <a href="columbarium_transfer.php" class="qf-btn qf-delinq" style="position:relative;">
        <span class="qf-pulse"></span>
        <span class="qc"><?= $delinquentCount ?></span><span class="ql">⚫ Columbarium</span>
    </a>
    <?php endif; ?>
</div>

<!-- FILTER FORM -->
<div class="filter-card">
    <form method="GET" class="d-flex gap-2 flex-wrap align-items-end">
        <?php if (!empty($letterFilter)): ?>
        <input type="hidden" name="letter" value="<?= htmlspecialchars($letterFilter) ?>">
        <?php endif; ?>
        <div class="flex-grow-1" style="min-width:200px;">
            <label class="form-label">Search Deceased Name</label>
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search" style="font-size:.78rem;"></i></span>
                <input type="search" class="form-control" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="Search deceased name…">
            </div>
        </div>
        <div style="min-width:210px;">
            <label class="form-label">Status</label>
            <select class="form-select" name="status">
                <option value="">All Active Records</option>
                <option value="Active"              <?= $statusFilter==='Active'?'selected':'' ?>>🟢 Active</option>
                <option value="Notification"        <?= $statusFilter==='Notification'?'selected':'' ?>>🟡 Notification (Yr 1 Unpaid)</option>
                <option value="Warning"             <?= $statusFilter==='Warning'?'selected':'' ?>>🟠 Warning (Yr 2 Unpaid)</option>
                <option value="Overdue"             <?= $statusFilter==='Overdue'?'selected':'' ?>>🔴 Overdue (Yr 3 Unpaid)</option>
                <option value="Delinquent_Pending"  <?= $statusFilter==='Delinquent_Pending'?'selected':'' ?>>🟣 Needs Admin Review</option>
            </select>
        </div>
        <div class="d-flex gap-2">
            <button type="submit" class="rm-btn rm-btn-indigo" style="color:#fff;padding:.45rem 1.1rem;">
                <i class="bi bi-funnel-fill"></i> Filter
            </button>
            <?php if (!empty($search) || !empty($statusFilter) || !empty($letterFilter)): ?>
            <a href="records.php" class="rm-btn rm-btn-outline"><i class="bi bi-x-lg"></i> Clear</a>
            <?php endif; ?>
        </div>
    </form>
</div>

<!-- A-Z BAR -->
<div class="az-bar">
    <span class="az-bar-label"><i class="bi bi-sort-alpha-down me-1"></i>Filter by Name</span>
    <?php
    $azBase = array_filter(['search' => $search, 'status' => $statusFilter], fn($v) => $v !== '');
    $allAzUrl = 'records.php' . (!empty($azBase) ? '?' . http_build_query($azBase) : '');
    ?>
    <a href="<?= htmlspecialchars($allAzUrl) ?>" class="az-btn az-all <?= empty($letterFilter)?'active':'' ?>">All</a>
    <?php foreach (range('A','Z') as $letter):
        $lUrl = 'records.php?' . http_build_query(array_merge($azBase, ['letter' => $letter]));
    ?>
    <a href="<?= htmlspecialchars($lUrl) ?>" class="az-btn <?= $letterFilter===$letter?'active':'' ?>"><?= $letter ?></a>
    <?php endforeach; ?>
    <?php if (!empty($letterFilter)): ?>
    <span class="az-active-badge"><i class="bi bi-funnel-fill"></i> "<?= htmlspecialchars($letterFilter) ?>…" · <?= number_format($totalRecords) ?> result<?= $totalRecords!==1?'s':'' ?></span>
    <?php endif; ?>
</div>

<!-- ═══════════════════════════════════════════════════════════════
     MODAL: Review & Flag Delinquent
     Admin reviews full record details before confirming flag.
     Clicking "Flag Delinquent" submits the POST → record moves
     to columbarium_transfer.php and disappears from this list.
═══════════════════════════════════════════════════════════════ -->
<div class="modal fade" id="reviewDelinquentModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header" style="background:linear-gradient(135deg,#4c1d95,#7c3aed);border:none;border-radius:16px 16px 0 0;padding:18px 22px;">
                <h6 class="modal-title" style="color:#fff;font-weight:700;margin:0;display:flex;align-items:center;gap:8px;">
                    <i class="bi bi-clipboard2-pulse-fill"></i> Admin Review — Delinquent Record
                </h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" style="padding:20px 22px;">

                <!-- Info banner -->
                <div style="background:#faf5ff;border:1px solid #ddd6fe;border-radius:10px;padding:11px 15px;font-size:.8rem;color:#5b21b6;margin-bottom:16px;display:flex;gap:10px;align-items:flex-start;">
                    <i class="bi bi-info-circle-fill" style="flex-shrink:0;margin-top:1px;"></i>
                    <div>
                        <strong>Admin Review Required.</strong> This record has reached the delinquency threshold under LGU policy.
                        Review the details below, select a reason, and click <strong>Flag Delinquent</strong> to transfer it to the
                        Columbarium Transfer queue. <em>No penalties apply.</em>
                        <br><small style="opacity:.75;">Only an Admin can restore a record after it has been flagged.</small>
                    </div>
                </div>

                <!-- Record summary (filled by JS) -->
                <div id="reviewRecordSummary" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;margin-bottom:16px;overflow:hidden;">
                    <div style="background:#f1f5f9;padding:8px 14px;font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#64748b;">
                        Record Details
                    </div>
                    <table class="review-detail-table" style="width:100%;border-collapse:collapse;">
                        <tr><td>Record Code</td><td><code id="rv_code" style="font-weight:700;color:#4f46e5;"></code></td></tr>
                        <tr><td>Deceased Name</td><td id="rv_name" style="font-weight:600;"></td></tr>
                        <tr><td>Payer / Client</td><td id="rv_payer"></td></tr>
                        <tr><td>Address</td><td id="rv_address"></td></tr>
                        <tr><td>Location</td><td id="rv_location"></td></tr>
                        <tr><td>Burial Date</td><td id="rv_burial"></td></tr>
                        <tr><td>Payment Plan</td><td id="rv_mode"></td></tr>
                        <tr><td>Threshold / Due Date</td><td id="rv_threshold"></td></tr>
                        <tr><td>Total Due</td><td id="rv_due" style="font-weight:700;"></td></tr>
                        <tr><td>Total Paid</td><td id="rv_paid" style="font-weight:700;color:#059669;"></td></tr>
                        <tr><td>Balance</td><td id="rv_balance" style="font-weight:900;font-size:.9rem;"></td></tr>
                    </table>
                </div>

                <!-- Flag form (inline, no separate modal needed) -->
                <form method="POST" id="reviewFlagForm">
                    <input type="hidden" name="action"    value="flag_columbarium">
                    <input type="hidden" name="record_id" id="rv_record_id">

                    <div class="mb-3">
                        <label style="font-size:.78rem;font-weight:700;color:#374151;display:block;margin-bottom:5px;">
                            Delinquency Reason <span style="color:#dc2626;">*</span>
                        </label>
                        <select class="form-select" name="delinquent_reason" id="rv_reason" required style="font-size:.82rem;border-radius:8px;border:1.5px solid #e2e8f0;">
                            <option value="">— Select reason —</option>
                            <option value="5 years no payment (Rule 1 — niche_5yr)">5 years no payment (Rule 1 — Niche 5-Yr)</option>
                            <option value="3 years annual payment unpaid (Rule 2 — annual_3yr)">3 years annual payment unpaid (Rule 2 — Annual 3-Yr)</option>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label style="font-size:.78rem;font-weight:700;color:#374151;display:block;margin-bottom:5px;">Additional Notes (optional)</label>
                        <textarea class="form-control" name="delinquent_notes" rows="2"
                                  style="font-size:.82rem;border-radius:8px;border:1.5px solid #e2e8f0;"
                                  placeholder="Any additional context for this delinquency…"></textarea>
                    </div>

                    <div style="background:#0a0a0a;border:1px solid #3f3f3f;border-radius:10px;padding:11px 14px;font-size:.79rem;color:#fca5a5;margin-top:14px;">
                        <i class="bi bi-exclamation-octagon-fill me-2"></i>
                        <strong>Confirm:</strong> Flagging this record will move it to the <strong>Columbarium Transfer</strong> queue
                        and remove it from the active records list. Only Admin can restore it.
                    </div>
                </form>
            </div>
            <div class="modal-footer" style="padding:14px 22px;gap:8px;border-top:1px solid #f1f5f9;">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal" style="border-radius:9px;font-size:.82rem;">
                    <i class="bi bi-x-lg me-1"></i> Cancel
                </button>
                <button type="submit" form="reviewFlagForm" class="btn"
                        style="background:#7c3aed;color:#fff;border-radius:9px;font-weight:700;font-size:.82rem;padding:.45rem 1.2rem;">
                    <i class="bi bi-exclamation-octagon-fill me-1"></i> Flag Delinquent &amp; Send to Columbarium Transfer
                </button>
            </div>
        </div>
    </div>
</div>

<!-- RECORD DETAIL MODAL -->
<div class="modal fade" id="recordDetailModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header" style="background:linear-gradient(135deg,#3730a3,#4f46e5);border:none;border-radius:16px 16px 0 0;padding:18px 22px;">
                <h6 class="modal-title" style="color:#fff;font-weight:700;display:flex;align-items:center;gap:8px;margin:0;">
                    <i class="bi bi-person-vcard"></i> Record Details
                </h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="recordDetailBody" style="padding:20px 22px;"></div>
            <div class="modal-footer" style="border-top:1px solid #f1f5f9;padding:14px 22px;gap:8px;">
                <a href="#" id="recordDetailEdit" class="btn btn-warning btn-sm" style="border-radius:8px;font-weight:700;font-size:.8rem;">
                    <i class="bi bi-pencil-fill me-1"></i>Edit
                </a>
                <a href="#" id="recordDetailView" class="btn btn-primary btn-sm" style="border-radius:8px;font-weight:700;font-size:.8rem;">
                    <i class="bi bi-eye me-1"></i>Full View
                </a>
                <button class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal" style="border-radius:8px;font-size:.8rem;">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- MAIN TABLE -->
<div class="table-card">
    <div class="table-card-header">
        <h6 class="table-card-title">
            <i class="bi bi-table" style="color:#4f46e5;"></i>
            Active Cemetery Records
            <span class="count-badge"><?= number_format($totalRecords) ?> shown</span>
            <?php if ($statusCounts['delinquent_pending'] > 0): ?>
            <span class="count-badge-purple">🟣 <?= $statusCounts['delinquent_pending'] ?> Needs Review</span>
            <?php endif; ?>
            <?php if ($statusCounts['overdue'] > 0): ?>
            <span class="count-badge-amber">🔴 <?= $statusCounts['overdue'] ?> Overdue</span>
            <?php endif; ?>
            <?php if ($delinquentCount > 0): ?>
            <span class="count-badge-red">⚫ <?= $delinquentCount ?> For Columbarium Transfer</span>
            <?php endif; ?>
        </h6>
        <div class="d-flex gap-2 flex-wrap">
            <a href="all_records.php" class="rm-btn rm-btn-outline" style="font-size:.75rem;padding:.38rem .9rem;color:#2563eb;border-color:#93c5fd;">
                <i class="bi bi-clock-history"></i> All Transactions
            </a>
            <a href="archive_record.php" class="rm-btn rm-btn-outline" style="font-size:.75rem;padding:.38rem .9rem;color:#d97706;border-color:#fde68a;">
                <i class="bi bi-archive"></i> <?= number_format($archivedCount) ?> Archived
            </a>
            <a href="export_records.php?<?= http_build_query($_GET) ?>" class="rm-btn rm-btn-outline" style="font-size:.75rem;padding:.38rem .9rem;color:#059669;border-color:#bbf7d0;">
                <i class="bi bi-download"></i> Export CSV
            </a>
        </div>
    </div>

    <div class="table-responsive">
        <table class="rm-table">
            <thead>
                <tr>
                    <th style="padding-left:18px;">Control #</th>
                    <th>Deceased Name</th>
                    <th>Address</th>
                    <th>Mode</th>
                    <th>Grave Type</th>
                    <th>Location</th>
                    <th>Particulars</th>
                    <th>Status / Threshold</th>
                    <th style="padding-right:18px;">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($records)): ?>
                    <?php foreach ($records as $r): ?>
                    <tr class="<?= $r['row_class'] ?>" id="record-row-<?= $r['id'] ?>">

                        <!-- Control # -->
                        <td style="padding-left:18px;">
                            <span class="rec-code"><?= htmlspecialchars($r['record_code']) ?></span>
                            <?php if ($r['monitoring_status'] === 'delinquent'): ?>
                            <br><span class="countdown-chip cc-dlq-pend">🟣 Needs Admin Review</span>
                            <?php elseif ($r['monitoring_status'] === 'overdue'): ?>
                            <br><span class="countdown-chip cc-overdue">🔴 Year 3 unpaid</span>
                            <?php elseif ($r['monitoring_status'] === 'warning'): ?>
                            <br><span class="countdown-chip cc-warning">🟠 Year 2 unpaid</span>
                            <?php elseif ($r['monitoring_status'] === 'notification'): ?>
                            <br><span class="countdown-chip cc-notif">🟡 Year 1 unpaid</span>
                            <?php elseif ($r['payment_mode'] === 'niche_5yr' && !is_null($r['days_to_threshold']) && $r['monitoring_status'] === 'active'): ?>
                            <br><span class="countdown-chip cc-normal">✓ <?= $r['days_to_threshold'] ?>d to 5-yr mark</span>
                            <?php endif; ?>
                        </td>

                        <td><span style="font-weight:600;color:#1e293b;"><?= htmlspecialchars($r['deceased_name']) ?></span></td>

                        <td style="max-width:180px;">
                            <span style="font-size:.76rem;color:#64748b;"><?= htmlspecialchars(mb_strimwidth($r['address'] ?? '', 0, 46, '…')) ?></span>
                        </td>

                        <td>
                            <?php if ($r['payment_mode'] === 'annual_3yr'): ?>
                            <span class="mode-pill mode-annual">🔗 Annual 3-Yr</span>
                            <?php else: ?>
                            <span class="mode-pill mode-niche">🆕 Niche 5-Yr</span>
                            <?php endif; ?>
                        </td>

                        <td><span class="grave-pill"><?= htmlspecialchars($r['grave_type']) ?></span></td>
                        <td><span class="loc-code"><?= htmlspecialchars($r['location']) ?></span></td>
                        <td><span style="font-size:.76rem;color:#374151;"><?= htmlspecialchars($r['particulars']) ?></span></td>

                        <td>
                            <span class="status-pill <?= $r['pill_class'] ?>">
                                <span class="status-dot" style="background:<?= $r['dot_color'] ?>;"></span>
                                <?= htmlspecialchars($r['status_label']) ?>
                            </span>
                            <?php if (!empty($r['threshold_date'])): ?>
                            <br><small style="font-size:.63rem;color:#94a3b8;"><?= $r['payment_mode']==='annual_3yr'?'Due:':'Threshold:' ?> <?= date('M j, Y', strtotime($r['threshold_date'])) ?></small>
                            <?php endif; ?>
                            <?php if (!empty($r['anchor_label']) && !empty($r['anchor_date'])): ?>
                            <br><small style="font-size:.61rem;color:#cbd5e1;"><?= htmlspecialchars($r['anchor_label']) ?>: <?= date('M j, Y', strtotime($r['anchor_date'])) ?></small>
                            <?php endif; ?>
                        </td>

                        <!-- Actions -->
                        <td style="padding-right:18px;">
                            <div class="ap-act">
                                <!-- View Details -->
                                <button class="aab aab-info" title="View Details"
                                    onclick='showRecordDetail(<?= htmlspecialchars(json_encode([
                                        "id"               => $r["id"],
                                        "record_code"      => $r["record_code"],
                                        "deceased_name"    => $r["deceased_name"],
                                        "payer_name"       => $r["payer_name"] ?? "",
                                        "burial_date"      => $r["burial_date"] ?? "",
                                        "location"         => $r["location"],
                                        "particulars"      => $r["particulars"],
                                        "status_label"     => $r["status_label"],
                                        "monitoring_status"=> $r["monitoring_status"],
                                        "payment_mode"     => $r["payment_mode"],
                                        "anchor_label"     => $r["anchor_label"] ?? "",
                                        "anchor_date"      => $r["anchor_date"] ?? "",
                                        "threshold_date"   => $r["threshold_date"] ?? "",
                                        "niche_due"        => floatval($r["niche_due"]),
                                        "maintenance_due"  => floatval($r["maintenance_due"]),
                                        "exhume_due"       => floatval($r["exhume_due"]),
                                        "total_paid"       => floatval($r["total_paid"]),
                                    ])) ?>)'>
                                    <i class="bi bi-info-circle"></i>
                                </button>

                                <?php if ($r['monitoring_status'] === 'delinquent'): ?>
                                <!-- REVIEW BUTTON: Admin must review before flagging -->
                                <button class="aab aab-review" title="Review & Flag Delinquent"
                                    onclick='openReviewModal(<?= htmlspecialchars(json_encode([
                                        "id"            => $r["id"],
                                        "record_code"   => $r["record_code"],
                                        "deceased_name" => $r["deceased_name"],
                                        "payer_name"    => $r["payer_name"] ?? "",
                                        "address"       => $r["address"] ?? "",
                                        "location"      => $r["location"],
                                        "burial_date"   => $r["burial_date"] ?? "",
                                        "payment_mode"  => $r["payment_mode"],
                                        "threshold_date"=> $r["threshold_date"] ?? "",
                                        "niche_due"     => floatval($r["niche_due"]),
                                        "maintenance_due"=> floatval($r["maintenance_due"]),
                                        "exhume_due"    => floatval($r["exhume_due"]),
                                        "total_paid"    => floatval($r["total_paid"]),
                                    ])) ?>)'>
                                    <i class="bi bi-clipboard2-pulse"></i> Review
                                </button>

                               
                                <?php else: ?>
                                <!-- Standard archive for active/paid/notification records -->
                                <form method="POST" class="d-inline"
                                      onsubmit="return confirm('Archive this record? It will be hidden until restored.');">
                                    <input type="hidden" name="action"    value="archive">
                                    <input type="hidden" name="record_id" value="<?= $r['id'] ?>">
                                    <button type="submit" class="aab aab-archive" title="Archive Record">
                                        <i class="bi bi-archive"></i>
                                    </button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                <tr><td colspan="9">
                    <div class="empty-state">
                        <i class="bi bi-inbox"></i>
                        <h6>No records found</h6>
                        <p>
                            <?php if (!empty($statusFilter)): ?>
                                No records with status <strong><?= htmlspecialchars($statusFilter) ?></strong>.
                            <?php elseif (!empty($search)): ?>
                                No records matching "<strong><?= htmlspecialchars($search) ?></strong>".
                            <?php elseif (!empty($letterFilter)): ?>
                                No records with names starting with "<strong><?= htmlspecialchars($letterFilter) ?></strong>".
                            <?php else: ?>
                                No active records found.
                            <?php endif; ?>
                        </p>
                        <a href="records.php" class="rm-btn rm-btn-indigo" style="color:#fff;font-size:.78rem;padding:7px 16px;margin-top:10px;display:inline-flex;">
                            <i class="bi bi-x-circle me-1"></i> Clear Filters
                        </a>
                    </div>
                </td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($totalPages > 1): ?>
    <div class="pagination-wrap">
        <span class="pag-info">
            Showing <strong><?= min(($offset+1), $totalRecords) ?>–<?= min($offset+$limit, $totalRecords) ?></strong>
            of <strong><?= number_format($totalRecords) ?></strong> record<?= $totalRecords!==1?'s':'' ?>
        </span>
        <ul class="pag-list">
            <?php if ($page > 1): ?>
            <li class="pag-item"><a href="<?= htmlspecialchars(buildUrl($page-1,$search,$statusFilter,$letterFilter)) ?>"><i class="bi bi-chevron-left" style="font-size:.64rem;"></i></a></li>
            <?php endif; ?>
            <?php for ($i = max(1,$page-2); $i <= min($totalPages,$page+2); $i++): ?>
            <li class="pag-item <?= $i===$page?'active':'' ?>">
                <?php if ($i===$page): ?><span><?= $i ?></span>
                <?php else: ?><a href="<?= htmlspecialchars(buildUrl($i,$search,$statusFilter,$letterFilter)) ?>"><?= $i ?></a><?php endif; ?>
            </li>
            <?php endfor; ?>
            <?php if ($page < $totalPages): ?>
            <li class="pag-item"><a href="<?= htmlspecialchars(buildUrl($page+1,$search,$statusFilter,$letterFilter)) ?>"><i class="bi bi-chevron-right" style="font-size:.64rem;"></i></a></li>
            <?php endif; ?>
        </ul>
    </div>
    <?php endif; ?>
</div>

</div><!-- /container -->
</div><!-- /rm-page -->

<!-- Save to Google — toast notification -->
<div class="gsave-toast" id="gsaveToast">
    <span id="gsaveToastIcon" style="font-size:1.1rem;">☁️</span>
    <div>
        <div id="gsaveToastMsg" style="font-weight:700;margin-bottom:.15rem;"></div>
        <div id="gsaveToastSub" style="font-size:.72rem;color:#64748b;font-weight:400;"></div>
    </div>
</div>

<script>
// ── Save to Google Sheets ────────────────────────────────────────────
function saveToGoogle() {
    const btn      = document.getElementById('gsaveBtn');
    const label    = document.getElementById('gsaveBtnLabel');
    const original = label.textContent;

    btn.disabled = true;
    label.textContent = 'Saving…';

    fetch('save_to_google.php', { method: 'POST' })
        .then(r => r.json())
        .then(data => {
            showGsaveToast(data.ok, data.message);
        })
        .catch(() => {
            showGsaveToast(false, 'Save request failed. Check your connection.');
        })
        .finally(() => {
            btn.disabled = false;
            label.textContent = original;
        });
}

let gsaveToastTimer;
function showGsaveToast(ok, message) {
    const toast = document.getElementById('gsaveToast');
    toast.className = 'gsave-toast' + (ok ? '' : ' gsave-error');
    document.getElementById('gsaveToastIcon').textContent = ok ? '✅' : '❌';
    document.getElementById('gsaveToastMsg').textContent  = ok ? 'Saved to Google' : 'Save failed';
    document.getElementById('gsaveToastSub').textContent  = message || '';
    toast.classList.add('show');
    clearTimeout(gsaveToastTimer);
    gsaveToastTimer = setTimeout(() => toast.classList.remove('show'), 5000);
    toast.onclick = () => toast.classList.remove('show');
}

// ── Record Detail Modal ──────────────────────────────────────────────
function showRecordDetail(r) {
    const fmt   = v => '₱' + parseFloat(v||0).toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
    const dash  = v => v || '—';
    const fmtDt = v => {
        if (!v) return '—';
        const d = new Date(v.indexOf('T')===-1 ? v+'T00:00:00' : v);
        return isNaN(d) ? v : d.toLocaleDateString('en-PH',{year:'numeric',month:'short',day:'numeric'});
    };
    const totalDue = parseFloat(r.niche_due||0)+parseFloat(r.maintenance_due||0)+parseFloat(r.exhume_due||0);
    const totalBal = Math.max(0, totalDue - parseFloat(r.total_paid||0));
    const statusColors = {
        delinquent: 'background:#f5f3ff;color:#5b21b6;border:1px solid #ddd6fe;',
        overdue:    'background:#fee2e2;color:#991b1b;border:1px solid #fca5a5;',
        warning:    'background:#fff3e6;color:#7c2d12;border:1px solid #fdba74;',
        notification:'background:#fef9c3;color:#713f12;border:1px solid #fde68a;',
        paid:       'background:#dbeafe;color:#1e40af;',
        active:     'background:#d1fae5;color:#065f46;',
    };
    const monBg    = statusColors[r.monitoring_status] || statusColors.active;
    const modeLabel = r.payment_mode==='annual_3yr'
        ? 'Rule 2 — Annual 3-Yr (existing fully-paid client, new burial)'
        : 'Rule 1 — Niche 5-Yr (new client)';
    const thresholdRow = r.threshold_date
        ? `<tr><td class="text-muted fw-bold">${r.payment_mode==='annual_3yr'?'Annual Due Date':'5-Yr Threshold'}</td>
           <td style="font-size:.78rem;color:#374151;">${fmtDt(r.threshold_date)}</td></tr>` : '';
    document.getElementById('recordDetailBody').innerHTML = `
        <table class="table table-sm mb-0" style="font-size:.82rem;">
            <tr><td class="text-muted fw-bold" style="width:42%">Record Code</td>
                <td><code style="color:#4f46e5;font-weight:700;">${dash(r.record_code)}</code></td></tr>
            <tr><td class="text-muted fw-bold">Deceased</td><td><strong>${dash(r.deceased_name)}</strong></td></tr>
            <tr><td class="text-muted fw-bold">Payer</td><td>${dash(r.payer_name)}</td></tr>
            <tr><td class="text-muted fw-bold">Burial Date</td><td>${fmtDt(r.burial_date)}</td></tr>
            <tr><td class="text-muted fw-bold">Location</td><td>${dash(r.location)}</td></tr>
            <tr><td class="text-muted fw-bold">Particulars</td><td>${dash(r.particulars)}</td></tr>
            <tr><td class="text-muted fw-bold">Payment Plan</td><td style="font-size:.75rem;">${modeLabel}</td></tr>
            ${thresholdRow}
            <tr><td class="text-muted fw-bold">Monitoring</td>
                <td><span style="font-size:.7rem;font-weight:700;padding:2px 9px;border-radius:20px;${monBg}">${r.status_label}</span></td></tr>
            <tr><td colspan="2" style="background:#f8fafc;padding:6px 12px;">
                <span style="font-size:.67rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#94a3b8;">Financial</span>
            </td></tr>
            <tr><td class="text-muted fw-bold">Total Due</td><td>${fmt(totalDue)}</td></tr>
            <tr><td class="text-muted fw-bold">Total Paid</td><td style="color:#059669;font-weight:700;">${fmt(r.total_paid)}</td></tr>
            <tr><td class="text-muted fw-bold">Balance</td>
                <td style="font-weight:900;font-size:.9rem;${totalBal>0?'color:#dc2626;':'color:#059669;'}">${fmt(totalBal)}</td></tr>
            <tr><td colspan="2" style="background:#fffbeb;padding:6px 12px;">
                <span style="font-size:.7rem;color:#92400e;font-weight:700;">ℹ️ No penalty applies — LGU policy</span>
            </td></tr>
        </table>`;
    document.getElementById('recordDetailEdit').href = 'edit_record.php?id=' + r.id;
    document.getElementById('recordDetailView').href  = 'view.php?id='        + r.id;
    new bootstrap.Modal(document.getElementById('recordDetailModal')).show();
}

// ── Review & Flag Delinquent Modal ───────────────────────────────────
function openReviewModal(r) {
    const fmt   = v => '₱' + parseFloat(v||0).toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
    const dash  = v => v || '—';
    const fmtDt = v => {
        if (!v) return '—';
        const d = new Date(v.indexOf('T')===-1 ? v+'T00:00:00' : v);
        return isNaN(d) ? v : d.toLocaleDateString('en-PH',{year:'numeric',month:'short',day:'numeric'});
    };

    const totalDue = parseFloat(r.niche_due||0) + parseFloat(r.maintenance_due||0) + parseFloat(r.exhume_due||0);
    const totalBal = Math.max(0, totalDue - parseFloat(r.total_paid||0));

    // Fill in the details table
    document.getElementById('rv_code').textContent      = r.record_code;
    document.getElementById('rv_name').textContent      = r.deceased_name;
    document.getElementById('rv_payer').textContent     = dash(r.payer_name);
    document.getElementById('rv_address').textContent   = dash(r.address);
    document.getElementById('rv_location').textContent  = dash(r.location);
    document.getElementById('rv_burial').textContent    = fmtDt(r.burial_date);
    document.getElementById('rv_mode').textContent      = r.payment_mode === 'annual_3yr'
        ? 'Rule 2 — Annual 3-Yr' : 'Rule 1 — Niche 5-Yr';
    document.getElementById('rv_threshold').textContent = fmtDt(r.threshold_date);
    document.getElementById('rv_due').textContent       = fmt(totalDue);
    document.getElementById('rv_paid').textContent      = fmt(r.total_paid);

    const balEl = document.getElementById('rv_balance');
    balEl.textContent = fmt(totalBal);
    balEl.style.color = totalBal > 0 ? '#dc2626' : '#059669';

    document.getElementById('rv_record_id').value = r.id;

    // Pre-select reason based on payment mode
    const sel = document.getElementById('rv_reason');
    const autoReason = r.payment_mode === 'annual_3yr'
        ? '3 years annual payment unpaid (Rule 2 — annual_3yr)'
        : '5 years no payment (Rule 1 — niche_5yr)';
    for (let i = 0; i < sel.options.length; i++) {
        if (sel.options[i].value === autoReason) { sel.selectedIndex = i; break; }
    }

    new bootstrap.Modal(document.getElementById('reviewDelinquentModal')).show();
}
</script>

<?php include '../templates/footer.php'; ?>