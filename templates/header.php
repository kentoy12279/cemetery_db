<?php // This file is meant to be included ?>
<?php
/* ══════════════════════════════════════════════════════════════════════
 * NOTIFICATION BELL — AJAX ENDPOINT
 * ──────────────────────────────────────────────────────────────────────
 * FIX (moved to top of file): this block used to sit at the bottom of
 * header.php, AFTER the sidebar/topbar/HTML had already been echoed.
 * That meant header('Content-Type: application/json') ran too late
 * (headers already sent), and every ajax=nb_get / nb_count / etc.
 * request came back as HTML + JSON glued together, which broke
 * response.json() on the frontend (silently swallowed by .catch()).
 * Running it here — before <!DOCTYPE html> — guarantees no output has
 * been sent yet, so the JSON responses are clean.
 * ══════════════════════════════════════════════════════════════════════ */
if (isset($_GET['ajax']) && in_array($_GET['ajax'], [
    'nb_get', 'nb_count', 'nb_mark_read', 'nb_mark_all_read',
    'doc_req_update_status',
])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-cache, no-store, must-revalidate');

    if (!function_exists('isLoggedIn') || !isLoggedIn()) {
        echo json_encode(['error' => 'unauthenticated', 'notifications' => [], 'count' => 0]);
        exit;
    }

    global $db;
    $uid     = getCurrentUserId();
    $isAdm   = function_exists('isAdmin') && isAdmin();
    $ajaxAct = $_GET['ajax'];

    if ($ajaxAct === 'doc_req_update_status') {
        if (!$isAdm) { echo json_encode(['success' => false, 'message' => 'Unauthorized']); exit; }
        $reqId     = (int)($_POST['req_id'] ?? 0);
        $newStatus = trim($_POST['status'] ?? '');
        $adminNote = trim($_POST['admin_notes'] ?? '');
        $validStatuses = ['Pending', 'Processing', 'Ready for Pickup', 'Released'];
        if ($reqId < 1 || !in_array($newStatus, $validStatuses)) {
            echo json_encode(['success' => false, 'message' => 'Invalid request.']); exit;
        }
        try {
            $db->query("SELECT dr.*, cr.deceased_name, cr.record_code FROM document_requests dr
                        LEFT JOIN cemetery_records cr ON dr.record_id = cr.id
                        WHERE dr.id = :rid LIMIT 1");
            $db->bind(':rid', $reqId);
            $docReq = $db->single();
            if (!$docReq) { echo json_encode(['success' => false, 'message' => 'Request not found.']); exit; }

            $db->query("UPDATE document_requests SET status=:status, admin_notes=:notes, updated_at=NOW() WHERE id=:rid");
            $db->bind(':status', $newStatus);
            $db->bind(':notes',  $adminNote);
            $db->bind(':rid',    $reqId);
            $db->execute();

            $clientAccountId = (int)($docReq['account_id'] ?? 0);
            if ($clientAccountId > 0) {
                $notifTitle   = 'Document Request Update';
                $statusEmoji  = ['Pending'=>'⏳','Processing'=>'⚙️','Ready for Pickup'=>'✅','Released'=>'📄'];
                $emoji        = $statusEmoji[$newStatus] ?? '📋';
                $notifMessage = $emoji . ' Your request for "' . $docReq['document_type'] . '" is now: ' . $newStatus . '.';
                if (!empty($adminNote)) $notifMessage .= ' Note: ' . $adminNote;
                try {
                    $db->query("INSERT INTO notifications (user_id, type, title, message, is_read, created_at)
                                VALUES (:uid, 'doc_status', :title, :msg, 0, NOW())");
                    $db->bind(':uid',   $clientAccountId);
                    $db->bind(':title', $notifTitle);
                    $db->bind(':msg',   $notifMessage);
                    $db->execute();
                } catch (\Throwable $ignored) {}
            }

            echo json_encode(['success' => true, 'message' => 'Status updated and client notified.']);
        } catch (\Throwable $ex) {
            echo json_encode(['success' => false, 'message' => 'DB error: ' . $ex->getMessage()]);
        }
        exit;
    }

    if ($ajaxAct === 'nb_mark_read' && isset($_GET['id'])) {
        $nid = (int)$_GET['id'];
        try {
            $db->query("UPDATE notifications SET is_read=1, read_at=NOW() WHERE id=:id AND user_id=:uid");
            $db->bind(':id', $nid); $db->bind(':uid', $uid);
            $db->execute();
        } catch (\Exception $e) {}
        echo json_encode(['success' => true]);
        exit;
    }

    if ($ajaxAct === 'nb_mark_all_read') {
        $now = date('Y-m-d H:i:s');
        try {
            $db->query("UPDATE notifications SET is_read=1, read_at=NOW() WHERE user_id=:uid AND is_read=0 AND type NOT IN ('dismissed','_last_read')");
            $db->bind(':uid', $uid);
            $db->execute();
        } catch (\Exception $e) {}
        try {
            $db->query("DELETE FROM notifications WHERE user_id=:uid AND type='_last_read'");
            $db->bind(':uid', $uid);
            $db->execute();
            $db->query("INSERT INTO notifications (user_id, type, title, message, is_read, created_at) VALUES (:uid,'_last_read','_last_read',:ts,1,:ts2)");
            $db->bind(':uid', $uid);
            $db->bind(':ts',  $now);
            $db->bind(':ts2', $now);
            $db->execute();
        } catch (\Exception $e) {}
        if ($isAdm) {
            try {
                $db->query("UPDATE document_requests SET is_read_admin=1 WHERE is_read_admin=0");
                $db->execute();
            } catch (\Throwable $ignored) {}
        }
        if (!empty($_POST['dynamic_ids'])) {
            $rawIds = json_decode($_POST['dynamic_ids'], true);
            if (is_array($rawIds)) {
                foreach ($rawIds as $dynId) {
                    $dynId = trim((string)$dynId);
                    if (!$dynId || is_numeric($dynId)) continue;
                    try {
                        $db->query("DELETE FROM notifications WHERE user_id=:uid AND type='dismissed' AND message=:msg");
                        $db->bind(':uid', $uid); $db->bind(':msg', $dynId);
                        $db->execute();
                        $db->query("INSERT INTO notifications (user_id, type, title, message, is_read, created_at) VALUES (:uid,'dismissed','dismissed',:msg,1,NOW())");
                        $db->bind(':uid', $uid); $db->bind(':msg', $dynId);
                        $db->execute();
                    } catch (\Exception $e) {}
                }
            }
        }
        echo json_encode(['success' => true, 'ts' => $now]);
        exit;
    }

    if (!function_exists('_nbTimeAgo')) {
        function _nbTimeAgo(?string $dt): string {
            if (!$dt) return '—';
            try {
                $diff = (new DateTime())->diff(new DateTime($dt));
                if ($diff->days === 0) {
                    if ($diff->h === 0) return $diff->i <= 1 ? 'Just now' : $diff->i . ' min ago';
                    return $diff->h . ' hr' . ($diff->h > 1 ? 's' : '') . ' ago';
                }
                if ($diff->days === 1) return 'Yesterday';
                if ($diff->days < 7)  return $diff->days . ' days ago';
                if ($diff->days < 30) return ceil($diff->days / 7) . ' wks ago';
                return date('M j, Y', strtotime($dt));
            } catch (\Exception $e) { return '—'; }
        }
    }

    if (!function_exists('_nbBuild')) {
        function _nbBuild(object $db, int $uid, bool $isAdm): array {
            $items = [];
            $dismissedDynamic = [];
            $_lastReadTs = null;
            try {
                $db->query("SELECT message FROM notifications WHERE user_id=:uid AND type='_last_read' LIMIT 1");
                $db->bind(':uid', $uid);
                $_row = $db->single();
                if ($_row && !empty($_row['message'])) $_lastReadTs = $_row['message'];
            } catch (\Exception $e) {}

            if ($isAdm) {
                try {
                    $db->query("SELECT p.id, p.amount, p.or_number, p.created_at, p.particulars, cr.deceased_name, cr.record_code FROM payments p JOIN cemetery_records cr ON p.record_id=cr.id WHERE p.status='pending' ORDER BY p.created_at DESC LIMIT 15");
                    foreach ($db->resultSet() ?: [] as $r) {
                        $_wasRead = $_lastReadTs && $r['created_at'] <= $_lastReadTs;
                        $items[] = ['id'=>'pay_'.$r['id'],'type'=>'pending_payment','priority'=>1,'title'=>'Payment Awaiting Verification','message'=>htmlspecialchars($r['deceased_name']).' — ₱'.number_format(floatval($r['amount']),2).' ('.htmlspecialchars($r['particulars'] ?? '').')','code'=>$r['record_code'],'time_ago'=>_nbTimeAgo($r['created_at']),'raw_time'=>$r['created_at'],'is_read'=>$_wasRead,'url'=>'verify_payments.php','icon'=>'bi-hourglass-split','color'=>'nb-ic-amber','badge'=>'Verify','tab'=>'payment'];
                    }
                } catch (\Exception $e) {}
            }

            // ── ADDED: For Pull-Out Review notifications ──
            if ($isAdm) {
                try {
                    $db->query("SELECT cr.id, cr.deceased_name, cr.record_code, cr.pull_out_requested_date, cr.pull_out_reason
                                FROM cemetery_records cr
                                WHERE UPPER(TRIM(cr.status)) IN ('FOR_PULLOUT_REVIEW','FOR PULLOUT REVIEW')
                                  AND cr.is_locked = 0
                                ORDER BY cr.pull_out_requested_date DESC LIMIT 10");
                    foreach ($db->resultSet() ?: [] as $r) {
                        $dynId   = 'por_' . $r['id'];
                        $_prRead = !!$_lastReadTs;
                        $items[] = [
                            'id'       => $dynId,
                            'type'     => 'pullout_review',
                            'priority' => 2,
                            'title'    => '⚫ Pull-Out Review Pending',
                            'message'  => htmlspecialchars($r['deceased_name']) . ' — Awaiting LGU approval. Reason: ' . htmlspecialchars($r['pull_out_reason'] ?? 'Threshold reached'),
                            'code'     => $r['record_code'],
                            'time_ago' => _nbTimeAgo($r['pull_out_requested_date']),
                            'raw_time' => $r['pull_out_requested_date'] ?? date('Y-m-d'),
                            'is_read'  => $_prRead,
                            'url'      => 'pull_out_records.php?tab=review',
                            'icon'     => 'bi-box-arrow-up-right',
                            'color'    => 'nb-ic-dark',
                            'badge'    => 'Pull-Out Review',
                            'tab'      => 'urgent',
                        ];
                    }
                } catch (\Exception $e) {}
            }
            // ── END ADDED ──

            if ($isAdm) {
                try {
                    $db->query("SELECT cr.id, cr.deceased_name, cr.record_code, cr.burial_date, MAX(p.date_paid) AS last_paid, COALESCE(cr.total_due,0)+COALESCE(cr.maintenance_due,0)+COALESCE(cr.exhume_due,0) AS total_due, COALESCE(SUM(CASE WHEN p.status='confirmed' THEN p.amount ELSE 0 END),0) AS total_paid_s FROM cemetery_records cr LEFT JOIN payments p ON cr.id=p.record_id WHERE UPPER(TRIM(cr.status)) NOT IN ('FOR_PULLOUT_REVIEW','APPROVED_PULLOUT','FOR PULLOUT REVIEW') GROUP BY cr.id,cr.deceased_name,cr.record_code,cr.burial_date,cr.total_due,cr.maintenance_due,cr.exhume_due HAVING ((MAX(p.date_paid) IS NULL AND cr.burial_date IS NOT NULL AND cr.burial_date <= DATE_SUB(CURDATE(),INTERVAL 5 YEAR)) OR (MAX(p.date_paid) IS NOT NULL AND MAX(p.date_paid) <= DATE_SUB(CURDATE(),INTERVAL 5 YEAR))) AND (COALESCE(cr.total_due,0)+COALESCE(cr.maintenance_due,0)+COALESCE(cr.exhume_due,0)) > 0 ORDER BY cr.burial_date ASC LIMIT 10");
                    foreach ($db->resultSet() ?: [] as $r) {
                        $bal=$r['total_due']-$r['total_paid_s']; $anchor=$r['last_paid']??$r['burial_date']??null; $yrs=$anchor?(int)(new DateTime())->diff(new DateTime($anchor))->y:'5+';
                        $_poRead = !!$_lastReadTs;
                        $items[]=['id'=>'po_'.$r['id'],'type'=>'pullout','priority'=>3,'title'=>'⚫ Pull-Out Alert','message'=>htmlspecialchars($r['deceased_name']).' — Unpaid '.$yrs.' yrs · Bal ₱'.number_format(max(0,$bal),2),'code'=>$r['record_code'],'time_ago'=>$anchor?_nbTimeAgo($anchor):'Long overdue','raw_time'=>$anchor??date('Y-m-d'),'is_read'=>$_poRead,'url'=>'records.php?status=Pull-Out','icon'=>'bi-x-octagon-fill','color'=>'nb-ic-dark','badge'=>'Pull-Out','tab'=>'urgent'];
                    }
                } catch (\Exception $e) {}
            }

            if ($isAdm) {
                try {
                    $db->query("SELECT cr.id, cr.deceased_name, cr.record_code, cr.burial_date, cr.maintenance_due, COALESCE(SUM(CASE WHEN p.status='confirmed' AND p.particulars='Maintenance Fee' THEN p.amount ELSE 0 END),0) AS maint_paid FROM cemetery_records cr LEFT JOIN payments p ON cr.id=p.record_id WHERE cr.maintenance_due > 0 AND cr.burial_date IS NOT NULL AND DATE_ADD(cr.burial_date, INTERVAL 1 YEAR) < CURDATE() GROUP BY cr.id,cr.deceased_name,cr.record_code,cr.burial_date,cr.maintenance_due HAVING COALESCE(SUM(CASE WHEN p.status='confirmed' AND p.particulars='Maintenance Fee' THEN p.amount ELSE 0 END),0) < cr.maintenance_due ORDER BY cr.burial_date ASC LIMIT 10");
                    foreach ($db->resultSet() ?: [] as $r) {
                        $dueDate=date('M j, Y',strtotime($r['burial_date'].' +1 year')); $bal=max(0,floatval($r['maintenance_due'])-floatval($r['maint_paid'])); $penalty=round($bal*0.25,2);
                        $_ovRead = !!$_lastReadTs;
                        $items[]=['id'=>'ov_'.$r['id'],'type'=>'overdue','priority'=>4,'title'=>'🔴 Maintenance Overdue','message'=>htmlspecialchars($r['deceased_name']).' — ₱'.number_format($bal,2).' + ₱'.number_format($penalty,2).' penalty','code'=>$r['record_code'],'time_ago'=>'Due was '.$dueDate,'raw_time'=>date('Y-m-d',strtotime($r['burial_date'].' +1 year')),'is_read'=>$_ovRead,'url'=>'payments_history.php?status=Overdue','icon'=>'bi-exclamation-triangle-fill','color'=>'nb-ic-red','badge'=>'Overdue','tab'=>'urgent'];
                    }
                } catch (\Exception $e) {}
            }

            if ($isAdm) {
                try {
                    $db->query("SELECT cr.id, cr.deceased_name, cr.record_code, cr.burial_date, cr.maintenance_due, COALESCE(SUM(CASE WHEN p.status='confirmed' AND p.particulars='Maintenance Fee' THEN p.amount ELSE 0 END),0) AS maint_paid FROM cemetery_records cr LEFT JOIN payments p ON cr.id=p.record_id WHERE cr.maintenance_due > 0 AND cr.burial_date IS NOT NULL AND DATE_ADD(cr.burial_date, INTERVAL 1 YEAR) >= CURDATE() AND DATE_ADD(cr.burial_date, INTERVAL 1 YEAR) <= DATE_ADD(CURDATE(), INTERVAL 7 DAY) GROUP BY cr.id,cr.deceased_name,cr.record_code,cr.burial_date,cr.maintenance_due HAVING COALESCE(SUM(CASE WHEN p.status='confirmed' AND p.particulars='Maintenance Fee' THEN p.amount ELSE 0 END),0) < cr.maintenance_due ORDER BY cr.burial_date ASC LIMIT 10");
                    foreach ($db->resultSet() ?: [] as $r) {
                        $dueDate=date('Y-m-d',strtotime($r['burial_date'].' +1 year')); $daysLeft=(int)(new DateTime())->diff(new DateTime($dueDate))->days; $bal=max(0,floatval($r['maintenance_due'])-floatval($r['maint_paid']));
                        $_dsRead = !!$_lastReadTs;
                        $items[]=['id'=>'ds_'.$r['id'],'type'=>'due_soon','priority'=>5,'title'=>'🟡 Payment Due Soon','message'=>htmlspecialchars($r['deceased_name']).' — ₱'.number_format($bal,2).' due in '.$daysLeft.' day'.($daysLeft!==1?'s':''),'code'=>$r['record_code'],'time_ago'=>'In '.$daysLeft.' day'.($daysLeft!==1?'s':''),'raw_time'=>$dueDate,'is_read'=>$_dsRead,'url'=>'payments_history.php?status=Due','icon'=>'bi-calendar-event','color'=>'nb-ic-amber','badge'=>'Due Soon','tab'=>'payment'];
                    }
                } catch (\Exception $e) {}
            }

            if ($isAdm) {
                try {
                    $db->query("SELECT cr.id, cr.deceased_name, cr.record_code, cr.burial_date, cr.exhume_due, COALESCE(SUM(CASE WHEN p.status IN ('confirmed','paid','approved','verified') AND (p.particulars LIKE '%Exhume%') THEN p.amount ELSE 0 END),0) AS exhume_paid FROM cemetery_records cr LEFT JOIN payments p ON cr.id=p.record_id WHERE cr.exhume_due > 0 OR (cr.burial_date IS NOT NULL AND cr.burial_date <= DATE_SUB(CURDATE(), INTERVAL 5 YEAR)) GROUP BY cr.id,cr.deceased_name,cr.record_code,cr.burial_date,cr.exhume_due HAVING NOT (cr.exhume_due > 0 AND exhume_paid >= cr.exhume_due) ORDER BY cr.burial_date ASC LIMIT 8");
                    foreach ($db->resultSet() ?: [] as $r) {
                        $bal=max(0,floatval($r['exhume_due'])-floatval($r['exhume_paid']??0));
                        $_exRead = !!$_lastReadTs;
                        $items[]=['id'=>'ex_'.$r['id'],'type'=>'exhume','priority'=>6,'title'=>'⚰ Exhume Notice','message'=>htmlspecialchars($r['deceased_name']).($bal>0?' — Fee ₱'.number_format($bal,2).' unpaid':' — Lease expired'),'code'=>$r['record_code'],'time_ago'=>!empty($r['burial_date'])?'Buried: '.date('M j, Y',strtotime($r['burial_date'])):'—','raw_time'=>$r['burial_date']??date('Y-m-d'),'is_read'=>$_exRead,'url'=>'payments_history.php?status=Exhum','icon'=>'bi-exclamation-octagon-fill','color'=>'nb-ic-rose','badge'=>'Exhume','tab'=>'urgent'];
                    }
                } catch (\Exception $e) {}
            }

            if ($isAdm) {
                try {
                    $db->query("SELECT id,name,email,created_at FROM users WHERE role='staff' AND (status='pending' OR status='inactive') ORDER BY created_at DESC LIMIT 5");
                    foreach ($db->resultSet() ?: [] as $r) {
                        $_stRead = $_lastReadTs && $r['created_at'] <= $_lastReadTs;
                        $items[]=['id'=>'staff_'.$r['id'],'type'=>'staff_approval','priority'=>7,'title'=>'👤 Staff Approval Needed','message'=>htmlspecialchars($r['name']??$r['email']).' is awaiting approval','code'=>null,'time_ago'=>_nbTimeAgo($r['created_at']),'raw_time'=>$r['created_at'],'is_read'=>$_stRead,'url'=>'staff_approval.php','icon'=>'bi-person-check-fill','color'=>'nb-ic-blue','badge'=>'Approve','tab'=>'system'];
                    }
                } catch (\Exception $e) {}
            }

            if ($isAdm) {
                try {
                    $db->query("SELECT id,deceased_name,record_code,updated_at FROM cemetery_records WHERE status='Delinquent' AND is_locked=0 ORDER BY updated_at DESC LIMIT 5");
                    foreach ($db->resultSet() ?: [] as $r) {
                        $_delRead = !!$_lastReadTs;
                        $items[]=['id'=>'del_'.$r['id'],'type'=>'delinquent','priority'=>8,'title'=>'Delinquent Record','message'=>htmlspecialchars($r['deceased_name']).' — Marked delinquent','code'=>$r['record_code'],'time_ago'=>_nbTimeAgo($r['updated_at']??date('Y-m-d')),'raw_time'=>$r['updated_at']??date('Y-m-d'),'is_read'=>$_delRead,'url'=>'records.php','icon'=>'bi-flag-fill','color'=>'nb-ic-red','badge'=>'Delinquent','tab'=>'urgent'];
                    }
                } catch (\Exception $e) {}
            }

            if ($isAdm) {
                try {
                    $db->query("SELECT dr.id, dr.document_type, dr.purpose, dr.status, dr.requested_at, dr.is_read_admin,
                                       cr.deceased_name, cr.record_code
                                FROM document_requests dr
                                LEFT JOIN cemetery_records cr ON dr.record_id = cr.id
                                WHERE dr.status = 'Pending'
                                ORDER BY dr.requested_at DESC LIMIT 15");
                    foreach ($db->resultSet() ?: [] as $r) {
                        $dynId   = 'docreq_' . $r['id'];
                        $_drRead = (int)($r['is_read_admin'] ?? 0) === 1;
                        $payerDisplay = htmlspecialchars($r['deceased_name'] ?? 'Unknown');
                        $items[] = [
                            'id'       => $dynId,
                            'type'     => 'doc_request',
                            'priority' => 9,
                            'title'    => '📄 New Document Request',
                            'message'  => $payerDisplay . ' — ' . htmlspecialchars($r['document_type']) . ' · ' . htmlspecialchars($r['purpose']),
                            'code'     => $r['record_code'] ?? null,
                            'time_ago' => _nbTimeAgo($r['requested_at']),
                            'raw_time' => $r['requested_at'],
                            'is_read'  => $_drRead,
                            'url'      => 'document_requests.php',
                            'icon'     => 'bi-folder-check',
                            'color'    => 'nb-ic-pink',
                            'badge'    => 'Doc Request',
                            'tab'      => 'docs',
                        ];
                    }
                } catch (\Exception $e) {}
            }

            // ── STAFF: Due Soon (30 days) from LGU workflow ──
            if (!$isAdm) {
                try {
                    $db->query("SELECT cr.id, cr.deceased_name, cr.record_code, cr.burial_date,
                                       MAX(p.date_paid) AS last_new_niche,
                                       COALESCE(cr.total_due,0)+COALESCE(cr.maintenance_due,0) AS total_due
                                FROM cemetery_records cr
                                LEFT JOIN payments p ON cr.id=p.record_id AND p.particulars='New Niche' AND p.status='confirmed'
                                WHERE cr.is_locked=0
                                  AND UPPER(TRIM(cr.status)) NOT IN ('FOR_PULLOUT_REVIEW','APPROVED_PULLOUT','FOR PULLOUT REVIEW')
                                GROUP BY cr.id,cr.deceased_name,cr.record_code,cr.burial_date,cr.total_due,cr.maintenance_due
                                HAVING (
                                    (MAX(p.date_paid) IS NULL AND cr.burial_date IS NOT NULL
                                     AND DATEDIFF(DATE_ADD(cr.burial_date,INTERVAL 5 YEAR),CURDATE()) BETWEEN 1 AND 30)
                                 OR (MAX(p.date_paid) IS NOT NULL
                                     AND DATEDIFF(DATE_ADD(MAX(p.date_paid),INTERVAL 3 YEAR),CURDATE()) BETWEEN 1 AND 30)
                                ) ORDER BY cr.burial_date ASC LIMIT 8");
                    foreach ($db->resultSet() ?: [] as $r) {
                        $anchor  = $r['last_new_niche'] ?? $r['burial_date'] ?? null;
                        $period  = $r['last_new_niche'] ? 3 : 5;
                        $dueDate = $anchor ? date('Y-m-d', strtotime($anchor . ' +' . $period . ' years')) : null;
                        $daysLeft= $dueDate ? max(0,(int)(new DateTime())->diff(new DateTime($dueDate))->days) : 0;
                        $_dsStRead = !!$_lastReadTs;
                        $items[] = [
                            'id'       => 'st_ds_'.$r['id'],
                            'type'     => 'due_soon',
                            'priority' => 5,
                            'title'    => '🟡 Payment Due Soon',
                            'message'  => htmlspecialchars($r['deceased_name']).' — Due in '.$daysLeft.' day'.($daysLeft!==1?'s':'').' · ₱'.number_format(max(0,floatval($r['total_due'])),2),
                            'code'     => $r['record_code'],
                            'time_ago' => 'In '.$daysLeft.' day'.($daysLeft!==1?'s':''),
                            'raw_time' => $dueDate ?? date('Y-m-d'),
                            'is_read'  => $_dsStRead,
                            'url'      => '../staff/payments_history.php',
                            'icon'     => 'bi-calendar-event',
                            'color'    => 'nb-ic-amber',
                            'badge'    => 'Due Soon',
                            'tab'      => 'payment',
                        ];
                    }
                } catch (\Exception $e) {}
            }

            // ── STAFF: Urgent Reminder (15 days) ──
            if (!$isAdm) {
                try {
                    $db->query("SELECT cr.id, cr.deceased_name, cr.record_code, cr.burial_date,
                                       MAX(p.date_paid) AS last_new_niche,
                                       COALESCE(cr.total_due,0)+COALESCE(cr.maintenance_due,0) AS total_due
                                FROM cemetery_records cr
                                LEFT JOIN payments p ON cr.id=p.record_id AND p.particulars='New Niche' AND p.status='confirmed'
                                WHERE cr.is_locked=0
                                  AND UPPER(TRIM(cr.status)) NOT IN ('FOR_PULLOUT_REVIEW','APPROVED_PULLOUT','FOR PULLOUT REVIEW')
                                GROUP BY cr.id,cr.deceased_name,cr.record_code,cr.burial_date,cr.total_due,cr.maintenance_due
                                HAVING (
                                    (MAX(p.date_paid) IS NULL AND cr.burial_date IS NOT NULL
                                     AND DATEDIFF(DATE_ADD(cr.burial_date,INTERVAL 5 YEAR),CURDATE()) BETWEEN 1 AND 15)
                                 OR (MAX(p.date_paid) IS NOT NULL
                                     AND DATEDIFF(DATE_ADD(MAX(p.date_paid),INTERVAL 3 YEAR),CURDATE()) BETWEEN 1 AND 15)
                                ) ORDER BY cr.burial_date ASC LIMIT 8");
                    foreach ($db->resultSet() ?: [] as $r) {
                        $anchor  = $r['last_new_niche'] ?? $r['burial_date'] ?? null;
                        $period  = $r['last_new_niche'] ? 3 : 5;
                        $dueDate = $anchor ? date('Y-m-d', strtotime($anchor . ' +' . $period . ' years')) : null;
                        $daysLeft= $dueDate ? max(0,(int)(new DateTime())->diff(new DateTime($dueDate))->days) : 0;
                        $_urStRead = !!$_lastReadTs;
                        $items[] = [
                            'id'       => 'st_ur_'.$r['id'],
                            'type'     => 'overdue',
                            'priority' => 3,
                            'title'    => '🔴 Urgent: Payment in '.$daysLeft.' Day'.($daysLeft!==1?'s':''),
                            'message'  => htmlspecialchars($r['deceased_name']).' — Niche lease expires soon! ₱'.number_format(max(0,floatval($r['total_due'])),2).' due',
                            'code'     => $r['record_code'],
                            'time_ago' => 'In '.$daysLeft.' day'.($daysLeft!==1?'s':''),
                            'raw_time' => $dueDate ?? date('Y-m-d'),
                            'is_read'  => $_urStRead,
                            'url'      => '../staff/payments_history.php',
                            'icon'     => 'bi-exclamation-triangle-fill',
                            'color'    => 'nb-ic-red',
                            'badge'    => 'Urgent',
                            'tab'      => 'urgent',
                        ];
                    }
                } catch (\Exception $e) {}
            }

            // ── STAFF: Pending payments they submitted (awaiting admin verification) ──
            if (!$isAdm) {
                try {
                    $db->query("SELECT p.id, p.amount, p.or_number, p.created_at, p.particulars,
                                       cr.deceased_name, cr.record_code
                                FROM payments p
                                JOIN cemetery_records cr ON p.record_id=cr.id
                                WHERE p.status='pending' AND p.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
                                ORDER BY p.created_at DESC LIMIT 8");
                    foreach ($db->resultSet() ?: [] as $r) {
                        $dynId = 'stp_'.$r['id'];
                        $_stpRead = isset($dismissedDynamic[$dynId]);
                        $items[] = [
                            'id'       => $dynId,
                            'type'     => 'pending_payment',
                            'priority' => 2,
                            'title'    => '⏳ Payment Awaiting Verification',
                            'message'  => htmlspecialchars($r['deceased_name']).' — ₱'.number_format(floatval($r['amount']),2).' '.htmlspecialchars($r['particulars']??''),
                            'code'     => $r['record_code'],
                            'time_ago' => _nbTimeAgo($r['created_at']),
                            'raw_time' => $r['created_at'],
                            'is_read'  => $_stpRead,
                            'url'      => '../staff/payments_history.php',
                            'icon'     => 'bi-hourglass-split',
                            'color'    => 'nb-ic-amber',
                            'badge'    => 'Pending',
                            'tab'      => 'payment',
                        ];
                    }
                } catch (\Exception $e) {}
            }

            // ── STAFF: FOR_PULLOUT_REVIEW records (they submitted, now pending admin) ──
            if (!$isAdm) {
                try {
                    $db->query("SELECT cr.id, cr.deceased_name, cr.record_code, cr.pull_out_requested_date
                                FROM cemetery_records cr
                                WHERE UPPER(TRIM(cr.status)) IN ('FOR_PULLOUT_REVIEW','FOR PULLOUT REVIEW')
                                  AND cr.is_locked=0
                                ORDER BY cr.pull_out_requested_date DESC LIMIT 5");
                    foreach ($db->resultSet() ?: [] as $r) {
                        $dynId = 'stpor_'.$r['id'];
                        $_stporRead = isset($dismissedDynamic[$dynId]);
                        $items[] = [
                            'id'       => $dynId,
                            'type'     => 'pullout_review',
                            'priority' => 2,
                            'title'    => '⚫ Pull-Out Submitted for Review',
                            'message'  => htmlspecialchars($r['deceased_name']).' — Awaiting LGU admin approval',
                            'code'     => $r['record_code'],
                            'time_ago' => _nbTimeAgo($r['pull_out_requested_date']),
                            'raw_time' => $r['pull_out_requested_date'] ?? date('Y-m-d'),
                            'is_read'  => $_stporRead,
                            'url'      => '../staff/pull_out_records.php',
                            'icon'     => 'bi-box-arrow-up-right',
                            'color'    => 'nb-ic-dark',
                            'badge'    => 'Pull-Out',
                            'tab'      => 'urgent',
                        ];
                    }
                } catch (\Exception $e) {}
            }


            try {
                $db->query("SELECT message FROM notifications WHERE user_id=:uid AND type='dismissed'");
                $db->bind(':uid', $uid);
                foreach ($db->resultSet() ?: [] as $dr) {
                    $dismissedDynamic[$dr['message']] = true;
                }
            } catch (\Exception $e) {}

            try {
                $db->query("SELECT id,deceased_name,record_code,created_at FROM cemetery_records WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) ORDER BY created_at DESC LIMIT 5");
                foreach ($db->resultSet() ?: [] as $r) {
                    $dynId = 'new_'.$r['id'];
                    $items[]=['id'=>$dynId,'type'=>'new_record','priority'=>10,'title'=>'New Record Added','message'=>htmlspecialchars($r['deceased_name']).' — Record created','code'=>$r['record_code'],'time_ago'=>_nbTimeAgo($r['created_at']),'raw_time'=>$r['created_at'],'is_read'=>isset($dismissedDynamic[$dynId]),'url'=>'records.php','icon'=>'bi-folder-plus','color'=>'nb-ic-green','badge'=>'New','tab'=>'system'];
                }
            } catch (\Exception $e) {}

            try {
                $db->query("SELECT p.id, p.amount, p.or_number, p.created_at, p.particulars, cr.deceased_name, cr.record_code FROM payments p JOIN cemetery_records cr ON p.record_id=cr.id WHERE p.status IN ('confirmed','paid') AND p.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) ORDER BY p.created_at DESC LIMIT 5");
                foreach ($db->resultSet() ?: [] as $r) {
                    $dynId = 'cpay_'.$r['id'];
                    $items[]=['id'=>$dynId,'type'=>'new_record','priority'=>11,'title'=>'✅ Payment Confirmed','message'=>htmlspecialchars($r['deceased_name']).' — ₱'.number_format(floatval($r['amount']),2).' '.htmlspecialchars($r['particulars']??''),'code'=>$r['record_code'],'time_ago'=>_nbTimeAgo($r['created_at']),'raw_time'=>$r['created_at'],'is_read'=>isset($dismissedDynamic[$dynId]),'url'=>'payments_history.php','icon'=>'bi-check-circle-fill','color'=>'nb-ic-green','badge'=>'Confirmed','tab'=>'payment'];
                }
            } catch (\Exception $e) {}

            try {
                $db->query("SELECT id,title,message,type,is_read,created_at FROM notifications WHERE user_id=:uid ORDER BY is_read ASC, created_at DESC LIMIT 10");
                $db->bind(':uid', $uid);
                $iconMap=['payment'=>['bi-cash-coin','nb-ic-amber'],'success'=>['bi-check-circle-fill','nb-ic-green'],'warning'=>['bi-exclamation-triangle','nb-ic-amber'],'danger'=>['bi-x-circle-fill','nb-ic-red'],'info'=>['bi-info-circle-fill','nb-ic-blue'],'pullout'=>['bi-x-octagon-fill','nb-ic-dark'],'staff'=>['bi-person-check-fill','nb-ic-blue'],'reminder'=>['bi-bell-fill','nb-ic-purple'],'doc_status'=>['bi-folder-check','nb-ic-pink'],'pullout_review'=>['bi-box-arrow-up-right','nb-ic-dark']];
                foreach ($db->resultSet() ?: [] as $r) {
                    $t=$r['type']??'info'; [$ico,$col]=$iconMap[$t]??['bi-bell','nb-ic-gray'];
                    $items[]=['id'=>(int)$r['id'],'type'=>$t,'priority'=>12,'title'=>htmlspecialchars($r['title']??'Notification'),'message'=>htmlspecialchars($r['message']??''),'code'=>null,'time_ago'=>_nbTimeAgo($r['created_at']),'raw_time'=>$r['created_at'],'is_read'=>(bool)(int)$r['is_read'],'url'=>'#','icon'=>$ico,'color'=>$col,'badge'=>ucfirst($t),'tab'=>'system'];
                }
            } catch (\Exception $e) {}

            usort($items, function($a, $b) {
                if ($a['is_read'] !== $b['is_read']) return $a['is_read'] ? 1 : -1;
                if ($a['priority'] !== $b['priority']) return $a['priority'] - $b['priority'];
                return strcmp($b['raw_time'] ?? '', $a['raw_time'] ?? '');
            });

            return array_slice($items, 0, 35);
        }
    }

    if ($ajaxAct === 'nb_count') {
        $lastReadTs = null;
        try {
            $db->query("SELECT message FROM notifications WHERE user_id=:uid AND type='_last_read' LIMIT 1");
            $db->bind(':uid', $uid);
            $row = $db->single();
            if ($row && !empty($row['message'])) $lastReadTs = $row['message'];
        } catch (\Exception $e) {}

        $count = 0;
        if ($isAdm) {
            if ($lastReadTs) {
                try { $db->query("SELECT COUNT(*) AS c FROM payments WHERE status='pending' AND created_at > :lr"); $db->bind(':lr',$lastReadTs); $count += (int)($db->single()['c']??0); } catch(\Exception $e){}
                try { $db->query("SELECT COUNT(*) AS c FROM users WHERE role='staff' AND (status='pending' OR status='inactive') AND created_at > :lr"); $db->bind(':lr',$lastReadTs); $count += (int)($db->single()['c']??0); } catch(\Exception $e){}
            } else {
                try { $db->query("SELECT COUNT(*) AS c FROM payments WHERE status='pending'"); $count += (int)($db->single()['c']??0); } catch(\Exception $e){}
                try { $db->query("SELECT COUNT(*) AS c FROM users WHERE role='staff' AND (status='pending' OR status='inactive')"); $count += (int)($db->single()['c']??0); } catch(\Exception $e){}
                try { $db->query("SELECT COUNT(*) AS c FROM cemetery_records cr LEFT JOIN (SELECT record_id,MAX(date_paid) AS lp FROM payments WHERE status='confirmed' GROUP BY record_id) lp ON cr.id=lp.record_id WHERE ((lp.lp IS NULL AND cr.burial_date IS NOT NULL AND cr.burial_date<=DATE_SUB(CURDATE(),INTERVAL 5 YEAR)) OR (lp.lp IS NOT NULL AND lp.lp<=DATE_SUB(CURDATE(),INTERVAL 5 YEAR))) AND (COALESCE(cr.total_due,0)+COALESCE(cr.maintenance_due,0)+COALESCE(cr.exhume_due,0))>0 AND UPPER(TRIM(cr.status)) NOT IN ('FOR_PULLOUT_REVIEW','APPROVED_PULLOUT')"); $count += (int)($db->single()['c']??0); } catch(\Exception $e){}
                try { $db->query("SELECT COUNT(*) AS c FROM cemetery_records cr LEFT JOIN (SELECT record_id,SUM(amount) AS pd FROM payments WHERE particulars='Maintenance Fee' AND status='confirmed' GROUP BY record_id) mp ON cr.id=mp.record_id WHERE cr.maintenance_due>0 AND COALESCE(mp.pd,0)<cr.maintenance_due AND cr.burial_date IS NOT NULL AND DATE_ADD(cr.burial_date,INTERVAL 1 YEAR)<CURDATE()"); $count += (int)($db->single()['c']??0); } catch(\Exception $e){}
            }
            // ── ADDED: Count pull-out review records ──
            try {
                $db->query("SELECT COUNT(*) AS c FROM cemetery_records WHERE UPPER(TRIM(status)) IN ('FOR_PULLOUT_REVIEW','FOR PULLOUT REVIEW') AND is_locked=0");
                $count += (int)($db->single()['c'] ?? 0);
            } catch (\Exception $e) {}
            try {
                $db->query("SELECT COUNT(*) AS c FROM document_requests WHERE status='Pending' AND is_read_admin=0");
                $count += (int)($db->single()['c'] ?? 0);
            } catch (\Exception $e) {}
        }
        if ($lastReadTs) {
            try { $db->query("SELECT COUNT(*) AS c FROM notifications WHERE user_id=:uid AND is_read=0 AND type NOT IN ('dismissed','_last_read') AND created_at > :lr"); $db->bind(':uid',$uid); $db->bind(':lr',$lastReadTs); $count += (int)($db->single()['c']??0); } catch(\Exception $e){}
        } else {
            try { $db->query("SELECT COUNT(*) AS c FROM notifications WHERE user_id=:uid AND is_read=0 AND type NOT IN ('dismissed','_last_read')"); $db->bind(':uid',$uid); $count += (int)($db->single()['c']??0); } catch(\Exception $e){}
        }
        if ($lastReadTs) {
            try { $db->query("SELECT COUNT(*) AS c FROM cemetery_records WHERE created_at > :lr"); $db->bind(':lr',$lastReadTs); $count += (int)($db->single()['c']??0); } catch(\Exception $e){}
        } else {
            try { $db->query("SELECT COUNT(*) AS c FROM cemetery_records cr WHERE cr.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) AND NOT EXISTS (SELECT 1 FROM notifications n WHERE n.user_id=:uid AND n.type='dismissed' AND n.message=CONCAT('new_', cr.id))"); $db->bind(':uid',$uid); $count += (int)($db->single()['c']??0); } catch(\Exception $e){}
        }
        if (!$isAdm) {
            // Staff: count pending payments they can see (submitted by anyone, last 7 days)
            try { $db->query("SELECT COUNT(*) AS c FROM payments WHERE status='pending' AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)"); $count += (int)($db->single()['c']??0); } catch(\Exception $e){}
            // Staff: count records due within 30 days (Due Soon)
            try {
                $db->query("SELECT COUNT(*) AS c FROM (
                    SELECT cr.id FROM cemetery_records cr
                    LEFT JOIN (SELECT record_id,MAX(date_paid) AS lnp FROM payments WHERE particulars='New Niche' AND status='confirmed' GROUP BY record_id) np ON cr.id=np.record_id
                    WHERE cr.is_locked=0 AND UPPER(TRIM(cr.status)) NOT IN ('FOR_PULLOUT_REVIEW','APPROVED_PULLOUT','FOR PULLOUT REVIEW')
                    HAVING (
                        (np.lnp IS NULL AND cr.burial_date IS NOT NULL AND DATEDIFF(DATE_ADD(cr.burial_date,INTERVAL 5 YEAR),CURDATE()) BETWEEN 1 AND 30)
                     OR (np.lnp IS NOT NULL AND DATEDIFF(DATE_ADD(np.lnp,INTERVAL 3 YEAR),CURDATE()) BETWEEN 1 AND 30)
                    )
                ) AS ds");
                $count += (int)($db->single()['c']??0);
            } catch(\Exception $e){}
            // Staff: FOR_PULLOUT_REVIEW they submitted
            try { $db->query("SELECT COUNT(*) AS c FROM cemetery_records WHERE UPPER(TRIM(status)) IN ('FOR_PULLOUT_REVIEW','FOR PULLOUT REVIEW') AND is_locked=0"); $count += (int)($db->single()['c']??0); } catch(\Exception $e){}
        }
        echo json_encode(['count' => $count, 'last_read_ts' => $lastReadTs]);
        exit;
    }

    if ($ajaxAct === 'nb_get') {
        $notifs = _nbBuild($db, $uid, $isAdm);
        $unread = count(array_filter($notifs, fn($n) => !$n['is_read']));
        echo json_encode(['notifications' => $notifs, 'count' => $unread, 'total' => count($notifs), 'timestamp' => date('M j, g:i A')]);
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($pageTitle ?? 'Dashboard'); ?> - <?php echo htmlspecialchars(defined('SITE_NAME') ? SITE_NAME : 'Cemetery System'); ?></title>

    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <!-- Google Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

<style>
/* ═══════════════════════════════════════════════════════════════
   CEMETERY RECORDS MANAGEMENT SYSTEM — ENHANCED LGU UI v3.0
═══════════════════════════════════════════════════════════════ */
*, *::before, *::after { box-sizing: border-box; }

:root {
    /* ── Sidebar ── */
    --sidebar-bg: #0a1628;
    --sidebar-bg2: #0d1d35;
    --sidebar-width: 260px;
    --sidebar-hover: rgba(255,255,255,.06);
    --sidebar-active: rgba(56,189,248,.12);
    --sidebar-active-border: #38bdf8;
    --sidebar-text: rgba(255,255,255,.55);
    --sidebar-text-active: #fff;
    --sidebar-heading: rgba(255,255,255,.22);

    /* ── Topbar ── */
    --topbar-height: 64px;
    --topbar-bg: #fff;
    --topbar-border: #e8ecf0;

    /* ── App ── */
    --body-bg: #f0f4f8;
    --accent: #0ea5e9;
    --accent2: #6366f1;
    --accent3: #10b981;
    --font-main: 'Inter', 'Plus Jakarta Sans', sans-serif;
    --radius-card: 16px;
    --shadow-card: 0 1px 3px rgba(0,0,0,.06), 0 4px 16px rgba(0,0,0,.05);

    /* ── Sidebar section colors ── */
    --sec-core:    #38bdf8;
    --sec-user:    #a78bfa;
    --sec-client:  #34d399;
    --sec-comms:   #fb923c;
    --sec-docs:    #f472b6;
    --sec-finance: #fbbf24;
    --sec-analytics: #60a5fa;
    --sec-system:  #94a3b8;
    /* ── ADDED: pull-out section color ── */
    --sec-pullout: #f87171;
}

html, body {
    height: 100%;
    margin: 0;
    font-family: var(--font-main);
    background: var(--body-bg);
    color: #1e293b;
    font-size: 14px;
}

/* ── Layout Shell ── */
#appShell { display: flex; height: 100vh; overflow: hidden; }

/* ══════════════════════════════════════════════════════════════
   ENHANCED SIDEBAR
══════════════════════════════════════════════════════════════ */
#appSidebar {
    width: var(--sidebar-width);
    min-width: var(--sidebar-width);
    background: var(--sidebar-bg);
    background-image:
        radial-gradient(ellipse at 20% 0%, rgba(14,165,233,.12) 0%, transparent 60%),
        radial-gradient(ellipse at 80% 100%, rgba(99,102,241,.08) 0%, transparent 55%);
    display: flex;
    flex-direction: column;
    height: 100vh;
    overflow-y: auto;
    overflow-x: hidden;
    position: fixed;
    left: 0; top: 0;
    z-index: 1000;
    scrollbar-width: thin;
    scrollbar-color: rgba(255,255,255,.06) transparent;
    transition: transform .28s cubic-bezier(.4,0,.2,1);
    border-right: 1px solid rgba(255,255,255,.04);
}
#appSidebar::-webkit-scrollbar { width: 3px; }
#appSidebar::-webkit-scrollbar-thumb { background: rgba(255,255,255,.06); border-radius: 2px; }

/* ── Brand ── */
.sb-brand {
    display: flex; align-items: center; gap: 12px;
    padding: 20px 18px 18px;
    border-bottom: 1px solid rgba(255,255,255,.06);
    text-decoration: none; flex-shrink: 0;
    position: relative;
    overflow: hidden;
}
.sb-brand::before {
    content: '';
    position: absolute; inset: 0;
    background: linear-gradient(135deg, rgba(14,165,233,.06), transparent 70%);
    pointer-events: none;
}
.sb-brand-logo-wrap {
    width: 42px; height: 42px; border-radius: 12px;
    background: linear-gradient(135deg, rgba(14,165,233,.3), rgba(99,102,241,.2));
    border: 1px solid rgba(14,165,233,.35);
    display: flex; align-items: center; justify-content: center;
    flex-shrink: 0; overflow: hidden; padding: 3px;
    box-shadow: 0 4px 12px rgba(14,165,233,.2);
}
.sb-brand-logo { width: 34px; height: 34px; object-fit: contain; border-radius: 8px; }
.sb-brand-text { line-height: 1.25; }
.sb-brand-name { font-size: .84rem; font-weight: 800; color: #fff; display: block; letter-spacing: -.01em; }
.sb-brand-sub  { font-size: .67rem; color: rgba(255,255,255,.35); display: block; letter-spacing: .02em; margin-top: 1px; }

/* ── Navigation ── */
.sb-nav { padding: 8px 0 20px; flex: 1; }

/* Section labels with colored accent */
.sb-section-label {
    font-size: .6rem; font-weight: 700; text-transform: uppercase;
    letter-spacing: .1em; color: var(--sidebar-heading);
    padding: 16px 18px 5px 16px;
    pointer-events: none;
    display: flex; align-items: center; gap: 8px;
}
.sb-section-label::before {
    content: '';
    display: block; width: 14px; height: 2px;
    border-radius: 2px; flex-shrink: 0;
    background: var(--sec-color, rgba(255,255,255,.2));
}
.sb-section-label[data-sec="core"]::before     { background: var(--sec-core); }
.sb-section-label[data-sec="user"]::before     { background: var(--sec-user); }
.sb-section-label[data-sec="client"]::before   { background: var(--sec-client); }
.sb-section-label[data-sec="comms"]::before    { background: var(--sec-comms); }
.sb-section-label[data-sec="docs"]::before     { background: var(--sec-docs); }
.sb-section-label[data-sec="finance"]::before  { background: var(--sec-finance); }
.sb-section-label[data-sec="analytics"]::before { background: var(--sec-analytics); }
.sb-section-label[data-sec="system"]::before   { background: var(--sec-system); }
/* ── ADDED: pull-out section label color ── */
.sb-section-label[data-sec="pullout"]::before  { background: var(--sec-pullout); }

/* ── Sidebar links ── */
.sb-link {
    display: flex; align-items: center; gap: 10px;
    padding: 8.5px 16px 8.5px 14px;
    font-size: .79rem; font-weight: 500;
    color: var(--sidebar-text); text-decoration: none;
    border-left: 3px solid transparent;
    transition: background .15s, color .15s, border-color .15s;
    position: relative; white-space: nowrap;
    margin: 0 6px; border-radius: 8px;
    border-left: none;
}
.sb-link::before {
    content: '';
    position: absolute; left: 0; top: 50%;
    transform: translateY(-50%) scaleY(0);
    width: 3px; height: 70%;
    border-radius: 0 3px 3px 0;
    background: var(--sec-core);
    transition: transform .2s;
}
.sb-link:hover { background: var(--sidebar-hover); color: rgba(255,255,255,.88); }
.sb-link.active {
    background: var(--sidebar-active);
    color: var(--sidebar-text-active);
    font-weight: 600;
}
.sb-link.active::before { transform: translateY(-50%) scaleY(1); }

/* Section-colored active indicators */
.sb-link[data-sec="user"].active::before, .sb-link[data-sec="user"]:hover { --sec-core: var(--sec-user); }
.sb-link[data-sec="client"].active::before { --sec-core: var(--sec-client); }
.sb-link[data-sec="comms"].active::before  { --sec-core: var(--sec-comms); }
.sb-link[data-sec="docs"].active::before   { --sec-core: var(--sec-docs); }
.sb-link[data-sec="finance"].active::before { --sec-core: var(--sec-finance); }
.sb-link[data-sec="analytics"].active::before { --sec-core: var(--sec-analytics); }
/* ── ADDED: pull-out active indicator ── */
.sb-link[data-sec="pullout"].active::before { --sec-core: var(--sec-pullout); }
.sb-link[data-sec="pullout"].active i { color: var(--sec-pullout); }

.sb-link i { font-size: .92rem; width: 19px; text-align: center; flex-shrink: 0; opacity: .7; transition: opacity .15s; }
.sb-link.active i { opacity: 1; }
.sb-link:hover i  { opacity: 1; }

/* Icon tinting per section */
.sb-link[data-sec="core"].active i    { color: var(--sec-core); }
.sb-link[data-sec="user"].active i    { color: var(--sec-user); }
.sb-link[data-sec="client"].active i  { color: var(--sec-client); }
.sb-link[data-sec="comms"].active i   { color: var(--sec-comms); }
.sb-link[data-sec="docs"].active i    { color: var(--sec-docs); }
.sb-link[data-sec="finance"].active i { color: var(--sec-finance); }
.sb-link[data-sec="analytics"].active i { color: var(--sec-analytics); }

.sb-badge {
    margin-left: auto;
    background: #ef4444; color: #fff;
    font-size: .58rem; font-weight: 800;
    border-radius: 20px; padding: 2px 7px; line-height: 1.3;
    flex-shrink: 0;
    animation: pulse-badge 2.5s infinite;
}
/* ── ADDED: pull-out badge uses a distinct dark-red color ── */
.sb-badge-pullout {
    margin-left: auto;
    background: #7f1d1d; color: #fca5a5;
    font-size: .58rem; font-weight: 800;
    border-radius: 20px; padding: 2px 7px; line-height: 1.3;
    flex-shrink: 0; border: 1px solid #991b1b;
    animation: pulse-badge 2.5s infinite;
}
@keyframes pulse-badge { 0%,100%{opacity:1} 50%{opacity:.7} }

/* ── Collapsible sub-menus ── */
.sb-submenu {
    overflow: hidden;
    max-height: 0;
    transition: max-height .3s cubic-bezier(.4,0,.2,1);
}
.sb-submenu.open { max-height: 600px; }
.sb-submenu-toggle {
    cursor: pointer;
    user-select: none;
}
.sb-submenu-toggle .sb-chevron {
    margin-left: auto;
    font-size: .68rem;
    color: rgba(255,255,255,.3);
    transition: transform .25s;
    flex-shrink: 0;
}
.sb-submenu-toggle.open .sb-chevron { transform: rotate(180deg); }
.sb-sub-link {
    display: flex; align-items: center; gap: 9px;
    padding: 7px 16px 7px 40px;
    font-size: .76rem; font-weight: 500;
    color: rgba(255,255,255,.42); text-decoration: none;
    transition: background .15s, color .15s;
    margin: 0 6px; border-radius: 7px;
    white-space: nowrap;
}
.sb-sub-link:hover { background: rgba(255,255,255,.05); color: rgba(255,255,255,.78); }
.sb-sub-link.active { color: #fff; background: rgba(255,255,255,.06); }
.sb-sub-link i { font-size: .78rem; width: 15px; text-align: center; flex-shrink: 0; opacity: .65; }
.sb-sub-link:hover i, .sb-sub-link.active i { opacity: 1; }
.sb-sub-link .sb-badge { font-size: .54rem; padding: 1px 6px; }

/* ── Sidebar footer ── */
.sb-footer {
    padding: 14px 14px 18px;
    border-top: 1px solid rgba(255,255,255,.05);
    flex-shrink: 0;
}
.sb-footer-user {
    display: flex; align-items: center; gap: 10px;
    margin-bottom: 10px; padding: 8px 10px;
    background: rgba(255,255,255,.04); border-radius: 10px;
    border: 1px solid rgba(255,255,255,.06);
}
.sb-footer-avatar {
    width: 32px; height: 32px; border-radius: 50%;
    background: linear-gradient(135deg, #0ea5e9, #6366f1);
    display: flex; align-items: center; justify-content: center;
    font-size: .7rem; font-weight: 800; color: #fff; flex-shrink: 0;
}
.sb-footer-label { font-size: .73rem; font-weight: 700; color: rgba(255,255,255,.7); margin: 0 0 1px; }
.sb-footer-sub   { font-size: .65rem; color: rgba(255,255,255,.3); margin: 0; }
.sb-help-btn {
    display: flex; align-items: center; justify-content: center; gap: 6px;
    font-size: .75rem; font-weight: 600; color: rgba(255,255,255,.5);
    text-decoration: none; background: rgba(255,255,255,.05);
    border: 1px solid rgba(255,255,255,.08); border-radius: 9px;
    padding: 7px 14px; transition: background .15s, color .15s;
    width: 100%;
}
.sb-help-btn:hover { background: rgba(255,255,255,.1); color: rgba(255,255,255,.85); }

/* ══════════════════════════════════════════════════════════════
   MAIN AREA
══════════════════════════════════════════════════════════════ */
#appMain {
    margin-left: var(--sidebar-width);
    flex: 1; display: flex; flex-direction: column;
    height: 100vh; overflow: hidden; min-width: 0;
}

/* ══════════════════════════════════════════════════════════════
   ENHANCED TOPBAR
══════════════════════════════════════════════════════════════ */
#appTopbar {
    height: var(--topbar-height);
    background: var(--topbar-bg);
    border-bottom: 1px solid var(--topbar-border);
    display: flex; align-items: center; padding: 0 22px; gap: 12px;
    flex-shrink: 0; position: sticky; top: 0; z-index: 900;
    box-shadow: 0 1px 0 var(--topbar-border), 0 2px 8px rgba(0,0,0,.03);
}

/* ── Breadcrumb trail in topbar ── */
.topbar-breadcrumb {
    display: flex; align-items: center; gap: 6px;
    font-size: .76rem; color: #64748b; white-space: nowrap;
    overflow: hidden;
}
.topbar-breadcrumb .bc-item { color: #94a3b8; }
.topbar-breadcrumb .bc-item.active { color: #1e293b; font-weight: 600; }
.topbar-breadcrumb .bc-sep { color: #cbd5e1; font-size: .65rem; }

/* ── Topbar System Title (replaces search bar) ── */
.topbar-system-title {
    display: flex; align-items: center; gap: 11px;
    flex: 1; min-width: 0; overflow: hidden;
}
.topbar-sys-logo {
    width: 42px; height: 42px; object-fit: contain;
    flex-shrink: 0; border-radius: 50%;
    filter: drop-shadow(0 2px 6px rgba(14,165,233,.25));
}
.topbar-sys-text { display: flex; flex-direction: column; min-width: 0; }
.topbar-sys-name {
    font-size: .83rem; font-weight: 800; color: #0a1628;
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
    letter-spacing: -.01em; line-height: 1.2;
}
.topbar-sys-sub {
    font-size: .64rem; color: #64748b; font-weight: 500; letter-spacing: .02em; margin-top: 1px;
}
@media (max-width: 767px) {
    .topbar-sys-name { font-size: .72rem; }
    .topbar-sys-sub  { display: none; }
    .topbar-sys-logo { width: 32px; height: 32px; }
}

.topbar-spacer { flex: 0 0 auto; }

.topbar-date {
    font-size: .77rem; color: #64748b;
    display: flex; align-items: center; gap: 5px;
    white-space: nowrap; font-weight: 500;
    padding: 6px 12px; background: #f8fafc;
    border: 1px solid #e8ecf0; border-radius: 9px;
}
.topbar-date i { color: #94a3b8; font-size: .85rem; }

/* ── Quick action chips in topbar ── */
.topbar-quick-actions {
    display: flex; align-items: center; gap: 6px;
}
.tqa-chip {
    display: flex; align-items: center; gap: 5px;
    padding: 6px 11px; font-size: .72rem; font-weight: 600;
    border-radius: 8px; border: 1.5px solid; cursor: pointer;
    text-decoration: none; transition: all .15s; white-space: nowrap;
}
.tqa-chip-primary {
    background: linear-gradient(135deg, #0ea5e9, #0284c7);
    border-color: transparent; color: #fff;
    box-shadow: 0 2px 8px rgba(14,165,233,.25);
}
.tqa-chip-primary:hover { opacity: .88; color: #fff; box-shadow: 0 4px 14px rgba(14,165,233,.35); }
.tqa-chip-outline { background: #fff; border-color: #e2e8f0; color: #374151; }
.tqa-chip-outline:hover { border-color: #0ea5e9; color: #0ea5e9; background: #f0f9ff; }

/* ── Icon buttons ── */
.tb-icon-btn {
    position: relative; width: 38px; height: 38px;
    border: 1.5px solid #e8ecf0; border-radius: 10px; background: #fff;
    display: flex; align-items: center; justify-content: center;
    cursor: pointer; transition: background .15s, border-color .15s, box-shadow .15s;
    color: #374151; font-size: 1.02rem; flex-shrink: 0; outline: none;
}
.tb-icon-btn:hover { background: #f4f6f9; border-color: #cbd5e1; box-shadow: 0 2px 6px rgba(0,0,0,.06); }

.tb-notif-badge {
    position: absolute; top: -5px; right: -5px;
    background: #ef4444; color: #fff; font-size: .55rem; font-weight: 800;
    border-radius: 50%; min-width: 17px; height: 17px;
    display: flex; align-items: center; justify-content: center;
    border: 2px solid #fff; padding: 0 3px;
    animation: nbpulse 2.2s infinite;
}
@keyframes nbpulse { 0%,100%{transform:scale(1)} 50%{transform:scale(1.18)} }
@keyframes nbellring {
    0%,100%{transform:rotate(0deg)}
    10%{transform:rotate(14deg)}
    20%{transform:rotate(-12deg)}
    30%{transform:rotate(10deg)}
    40%{transform:rotate(-8deg)}
    50%{transform:rotate(6deg)}
    60%{transform:rotate(-4deg)}
    70%{transform:rotate(2deg)}
    80%,90%{transform:rotate(0deg)}
}

/* ── Profile button ── */
.tb-profile-btn {
    display: flex; align-items: center; gap: 9px;
    padding: 5px 11px 5px 5px; border: 1.5px solid #e8ecf0;
    border-radius: 11px; background: #fff; cursor: pointer;
    transition: background .15s, border-color .15s, box-shadow .15s;
    text-decoration: none; outline: none;
}
.tb-profile-btn:hover { background: #f8fafc; border-color: #bae6fd; box-shadow: 0 2px 8px rgba(14,165,233,.1); }
.tb-avatar {
    width: 32px; height: 32px; border-radius: 50%;
    background: linear-gradient(135deg, #0ea5e9, #6366f1);
    color: #fff; font-size: .72rem; font-weight: 800;
    display: flex; align-items: center; justify-content: center; flex-shrink: 0;
}
.tb-profile-name { font-size: .78rem; font-weight: 600; color: #1e293b; max-width: 150px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; display: block; line-height: 1.3; }
.tb-profile-role { font-size: .65rem; color: #94a3b8; line-height: 1; display: block; }
.tb-chevron { font-size: .68rem; color: #94a3b8; flex-shrink: 0; }

/* ══════════════════════════════════════════════════════════════
   NOTIFICATION BELL
══════════════════════════════════════════════════════════════ */
.nb-dropdown-menu {
    width: 370px !important;
    border-radius: 16px !important;
    border: 1px solid #e2e8f0 !important;
    box-shadow: 0 8px 32px rgba(0,0,0,.14) !important;
    padding: 0 !important;
    overflow: hidden;
    right: 0 !important; left: auto !important;
    margin-top: 8px !important;
    background: #fff !important;
}
.nb-panel-head {
    display: flex; align-items: center; justify-content: space-between;
    padding: 13px 16px 10px;
    border-bottom: 1px solid #f1f5f9;
    background: linear-gradient(135deg, #0a1628 0%, #0d2444 60%, #0e3558 100%);
}
.nb-panel-title {
    display: flex; align-items: center; gap: 8px;
    font-size: .82rem; font-weight: 700; color: #fff;
}
.nb-panel-title i { color: #7dd3fc; font-size: .9rem; }
.nb-count-pill {
    display: inline-flex; align-items: center;
    background: rgba(255,255,255,.15); color: #fff;
    font-size: .62rem; font-weight: 700;
    border-radius: 20px; padding: 2px 9px; margin-left: 4px;
    border: 1px solid rgba(255,255,255,.2);
}
.nb-panel-actions { display: flex; gap: 6px; align-items: center; }
.nb-mark-all-btn {
    background: rgba(255,255,255,.12); border: 1px solid rgba(255,255,255,.2);
    font-size: .68rem; font-weight: 600; color: rgba(255,255,255,.85);
    cursor: pointer; padding: 4px 10px; border-radius: 7px;
    font-family: var(--font-main); transition: background .13s; line-height: 1;
}
.nb-mark-all-btn:hover { background: rgba(255,255,255,.22); color: #fff; }
.nb-refresh-btn {
    width: 26px; height: 26px; border-radius: 7px;
    background: rgba(255,255,255,.12); border: 1px solid rgba(255,255,255,.2);
    color: rgba(255,255,255,.8); font-size: .75rem;
    cursor: pointer; display: flex; align-items: center; justify-content: center;
    transition: background .13s;
}
.nb-refresh-btn:hover { background: rgba(255,255,255,.22); color: #fff; }
.nb-refresh-btn.spinning i { animation: nbspin .6s linear infinite; }
@keyframes nbspin { from{transform:rotate(0)} to{transform:rotate(360deg)} }
.nb-tabs {
    display: flex; gap: 0;
    border-bottom: 1px solid #f1f5f9;
    background: #f8fafc; padding: 0 12px;
}
.nb-tab {
    padding: 8px 12px; font-size: .7rem; font-weight: 600;
    color: #64748b; border-bottom: 2px solid transparent;
    cursor: pointer; transition: color .15s, border-color .15s;
    white-space: nowrap; background: none; border-top: none; border-left: none; border-right: none;
    font-family: var(--font-main);
}
.nb-tab:hover { color: #0ea5e9; }
.nb-tab.active { color: #0ea5e9; border-bottom-color: #0ea5e9; }
.nb-tab .nb-tab-count {
    display: inline-flex; align-items: center; justify-content: center;
    width: 16px; height: 16px; border-radius: 50%;
    font-size: .58rem; font-weight: 800; margin-left: 4px;
}
.tc-all     { background: #e0e7ff; color: #4338ca; }
.tc-urgent  { background: #fee2e2; color: #991b1b; }
.tc-payment { background: #fef3c7; color: #92400e; }
.tc-system  { background: #dcfce7; color: #166534; }
.tc-docs    { background: #fce7f3; color: #9d174d; }
.nb-list-wrap {
    max-height: 320px; overflow-y: auto;
    scrollbar-width: thin; scrollbar-color: #e2e8f0 transparent;
}
.nb-list-wrap::-webkit-scrollbar { width: 3px; }
.nb-list-wrap::-webkit-scrollbar-thumb { background: #e2e8f0; border-radius: 2px; }
.nb-item {
    display: flex; align-items: flex-start; gap: 11px;
    padding: 11px 14px;
    border-bottom: 1px solid #f8fafc;
    cursor: pointer; transition: background .12s;
    background: #fff;
    animation: nbslide .25s ease;
}
@keyframes nbslide { from{opacity:0;transform:translateX(-6px)} to{opacity:1;transform:translateX(0)} }
.nb-item:last-child { border-bottom: none; }
.nb-item:hover { background: #f8faff; }
.nb-item.nb-unread { background: #fafbff; border-left: 3px solid #0ea5e9; }
.nb-item.nb-unread:hover { background: #f0f9ff; }
.nb-icon-circle {
    width: 36px; height: 36px; border-radius: 10px;
    display: flex; align-items: center; justify-content: center;
    font-size: .9rem; flex-shrink: 0; margin-top: 1px;
}
.nb-ic-amber  { background: #fef9c3; color: #a16207; }
.nb-ic-red    { background: #fee2e2; color: #be123c; }
.nb-ic-blue   { background: #dbeafe; color: #1d4ed8; }
.nb-ic-green  { background: #dcfce7; color: #15803d; }
.nb-ic-purple { background: #ede9fe; color: #6d28d9; }
.nb-ic-rose   { background: #fff1f2; color: #e11d48; }
.nb-ic-dark   { background: #1e293b; color: #7dd3fc; }
.nb-ic-gray   { background: #f1f5f9; color: #64748b; }
.nb-ic-pink   { background: #fce7f3; color: #be185d; }
.nb-item-body { flex: 1; min-width: 0; }
.nb-item-top  { display: flex; align-items: center; gap: 6px; margin-bottom: 2px; flex-wrap: wrap; }
.nb-item-title {
    font-size: .78rem; font-weight: 600; color: #1e293b;
    line-height: 1.35; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
    max-width: 180px;
}
.nb-item-badge {
    font-size: .58rem; font-weight: 700; padding: 1px 6px;
    border-radius: 20px; white-space: nowrap; flex-shrink: 0;
}
.nb-badge-pending_payment { background: #fef3c7; color: #92400e; }
.nb-badge-pullout         { background: #1e293b; color: #7dd3fc; }
.nb-badge-overdue         { background: #fee2e2; color: #991b1b; }
.nb-badge-due_soon        { background: #fef3c7; color: #92400e; }
.nb-badge-exhume          { background: #fff1f2; color: #be123c; }
.nb-badge-staff_approval  { background: #dbeafe; color: #1d4ed8; }
.nb-badge-delinquent      { background: #fee2e2; color: #991b1b; }
.nb-badge-new_record      { background: #dcfce7; color: #166534; }
.nb-badge-doc_request     { background: #fce7f3; color: #9d174d; }
/* ── ADDED: pull-out review badge ── */
.nb-badge-pullout_review  { background: #7f1d1d; color: #fca5a5; }
.nb-badge-default         { background: #f1f5f9; color: #64748b; }
.nb-code-chip {
    font-family: 'Courier New', monospace; font-size: .65rem;
    background: #f0f9ff; color: #0284c7; padding: 1px 6px;
    border-radius: 4px; font-weight: 700; flex-shrink: 0;
}
.nb-item-msg  { font-size: .71rem; color: #64748b; line-height: 1.4; margin-top: 2px; word-break: break-word; }
.nb-item-time { font-size: .63rem; color: #94a3b8; margin-top: 3px; display: flex; align-items: center; gap: 3px; }
.nb-unread-dot { width: 7px; height: 7px; background: #0ea5e9; border-radius: 50%; flex-shrink: 0; margin-top: 5px; }
.nb-loading { display: flex; align-items: center; justify-content: center; gap: 10px; padding: 28px 16px; font-size: .78rem; color: #94a3b8; }
.nb-spinner { width: 18px; height: 18px; border: 2px solid #e2e8f0; border-top-color: #0ea5e9; border-radius: 50%; animation: nbspin .7s linear infinite; flex-shrink: 0; }
.nb-empty { padding: 32px 16px; text-align: center; color: #94a3b8; }
.nb-empty i { font-size: 2rem; opacity: .18; display: block; margin-bottom: 8px; }
.nb-empty p { font-size: .78rem; margin: 0; line-height: 1.6; }
.nb-panel-footer {
    padding: 10px 14px; text-align: center;
    border-top: 1px solid #f1f5f9; background: #f8fafc;
    display: flex; align-items: center; justify-content: space-between;
}
.nb-see-all {
    display: inline-flex; align-items: center; gap: 5px;
    font-size: .72rem; font-weight: 600; color: #0ea5e9;
    text-decoration: none; background: none;
    border: 1px solid #bae6fd; border-radius: 8px; padding: 5px 14px;
    transition: background .13s; font-family: var(--font-main); cursor: pointer;
}
.nb-see-all:hover { background: #f0f9ff; color: #0284c7; text-decoration: none; }
.nb-timestamp { font-size: .62rem; color: #94a3b8; }
.nb-live-dot {
    width: 6px; height: 6px; border-radius: 50%;
    background: #10b981; display: inline-block;
    animation: nbblink 2s infinite; margin-right: 4px;
}
@keyframes nbblink { 0%,100%{opacity:1} 50%{opacity:.2} }

/* ══════════════════════════════════════════════════════════════
   ENHANCED PROFILE DROPDOWN
══════════════════════════════════════════════════════════════ */
.profile-dd-menu {
    width: 270px !important; border-radius: 16px !important;
    box-shadow: 0 12px 40px rgba(0,0,0,.15) !important;
    border: 1px solid #e2e8f0 !important; padding: 0 !important;
    overflow: hidden; right: 0 !important; left: auto !important; margin-top: 8px !important;
}
.profile-dd-header {
    background: linear-gradient(145deg, #0a1628 0%, #0d2444 50%, #0e3a5e 100%);
    padding: 1.2rem 1.2rem 1rem; text-align: center;
    position: relative; overflow: hidden;
}
.profile-dd-header::before {
    content: '';
    position: absolute; top: -20px; right: -20px;
    width: 80px; height: 80px;
    background: radial-gradient(circle, rgba(14,165,233,.2), transparent 70%);
    border-radius: 50%;
}
.profile-dd-avatar {
    width: 54px; height: 54px; background: linear-gradient(135deg, #0ea5e9, #6366f1);
    border-radius: 50%; display: flex; align-items: center; justify-content: center;
    font-size: 1.3rem; font-weight: 900; color: #fff;
    margin: 0 auto .65rem; border: 2px solid rgba(255,255,255,.25);
    box-shadow: 0 4px 14px rgba(0,0,0,.3);
    position: relative; z-index: 1;
}
.profile-dd-name  { color: #fff; font-weight: 700; font-size: .88rem; margin: 0; position: relative; z-index: 1; }
.profile-dd-email { color: rgba(255,255,255,.55); font-size: .7rem; margin: 2px 0 0; position: relative; z-index: 1; }
.profile-dd-role  {
    background: rgba(14,165,233,.2); color: #7dd3fc;
    border-radius: 10px; padding: 2px 11px; font-size: .62rem;
    font-weight: 700; text-transform: uppercase; letter-spacing: .06em;
    display: inline-block; margin-top: 7px; border: 1px solid rgba(14,165,233,.3);
    position: relative; z-index: 1;
}
.profile-dd-item {
    padding: .58rem 1.1rem; font-size: .8rem; color: #374151;
    display: flex; align-items: center; gap: .7rem;
    text-decoration: none; transition: background .15s, color .15s;
    border-bottom: 1px solid #f1f5f9; font-weight: 500;
}
.profile-dd-item:hover { background: #f0f9ff; color: #0284c7; }
.profile-dd-item i { width: 18px; text-align: center; font-size: .88rem; color: #94a3b8; }
.profile-dd-item:hover i { color: #0ea5e9; }
.profile-dd-item.danger { color: #dc2626; border-bottom: none; }
.profile-dd-item.danger i { color: #fca5a5; }
.profile-dd-item.danger:hover { background: #fff5f5; color: #991b1b; }
.profile-dd-hotkey { margin-left: auto; display: flex; align-items: center; gap: 3px; flex-shrink: 0; }
.profile-dd-hotkey kbd {
    display: inline-flex; align-items: center; justify-content: center;
    font-family: 'Inter', monospace; font-size: .6rem; font-weight: 700;
    color: #0284c7; background: #e0f2fe;
    border: 1px solid #bae6fd; border-bottom-width: 2px;
    border-radius: 5px; padding: 1px 6px; line-height: 1.5;
    box-shadow: 0 1px 0 #7dd3fc;
    transition: background .15s, color .15s;
}
.profile-dd-item:hover .profile-dd-hotkey kbd { background: #bae6fd; color: #0369a1; }
.profile-dd-divider { border: none; border-top: 1px solid #f1f5f9; margin: 0; }
.profile-dd-section-label {
    padding: .35rem 1.1rem .2rem;
    font-size: .6rem; font-weight: 700;
    text-transform: uppercase; letter-spacing: .08em;
    color: #94a3b8; pointer-events: none;
}

/* ══════════════════════════════════════════════════════════════
   STATUS BAR
══════════════════════════════════════════════════════════════ */
.topbar-status-strip {
    display: flex; align-items: center; gap: 16px;
    padding: 0 22px; height: 32px;
    background: #f8fafc; border-bottom: 1px solid #e8ecf0;
    font-size: .7rem; color: #64748b; flex-shrink: 0;
    overflow-x: auto; white-space: nowrap;
}
.status-pill {
    display: inline-flex; align-items: center; gap: 5px;
    padding: 2px 9px; border-radius: 20px; font-weight: 600; font-size: .66rem;
}
.sp-green { background: #dcfce7; color: #166534; }
.sp-amber { background: #fef3c7; color: #92400e; }
.sp-red   { background: #fee2e2; color: #991b1b; }
.sp-blue  { background: #dbeafe; color: #1d4ed8; }
.status-dot { width: 6px; height: 6px; border-radius: 50%; flex-shrink: 0; }
.sd-green { background: #22c55e; }
.sd-amber { background: #f59e0b; }
.sd-red   { background: #ef4444; }
.status-divider { width: 1px; height: 14px; background: #e2e8f0; flex-shrink: 0; }

/* ══════════════════════════════════════════════════════════════
   PAGE CONTENT
══════════════════════════════════════════════════════════════ */
#appContent { flex: 1; overflow-y: auto; overflow-x: hidden; background: var(--body-bg); padding: 0; }
#appContent main { padding: 24px 26px; min-height: calc(100vh - var(--topbar-height) - 32px); }

/* ── Global Overrides ── */
.text-muted { color: #64748b !important; }
h1,h2,h3,h4,h5,h6 { color: #1e293b; }
.form-control, .form-select,
.form-control:focus, .form-select:focus { color: #1e293b !important; background-color: #fff !important; }
.form-label, label.form-label { color: #1e293b !important; }
table td, table th { color: #1e293b; }
table a { color: #0284c7; }
.badge.bg-info    { color: #000 !important; }
.badge.bg-warning { color: #000 !important; }
.badge.bg-light   { color: #000 !important; }

#appContent::-webkit-scrollbar { width: 5px; }
#appContent::-webkit-scrollbar-track { background: transparent; }
#appContent::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 3px; }

/* ══════════════════════════════════════════════════════════════
   RESPONSIVE
══════════════════════════════════════════════════════════════ */
@media (max-width: 1199px) {
    :root { --sidebar-width: 240px; }
}
@media (max-width: 991px) {
    #appSidebar { transform: translateX(-100%); }
    #appSidebar.open { transform: translateX(0); box-shadow: 4px 0 32px rgba(0,0,0,.3); }
    #appMain { margin-left: 0; }
    #sidebarToggle { display: flex !important; }
    .sb-overlay { display: block !important; }
}
@media (max-width: 767px) {
    .topbar-search { max-width: 180px; }
    .topbar-date { display: none; }
    .topbar-quick-actions { display: none; }
    #appContent main { padding: 14px 16px; }
    .tb-profile-info { display: none; }
    .tb-chevron { display: none; }
    .topbar-status-strip { display: none; }
}

/* Sidebar overlay for mobile */
.sb-overlay {
    display: none; position: fixed; inset: 0;
    background: rgba(0,0,0,.5); z-index: 999;
    backdrop-filter: blur(2px);
}
</style>

</head>

<body>
<?php if (!isset($authPage) || !$authPage): ?>

<?php
$_tbName     = $_SESSION['user_name'] ?? 'Admin';
$_tbInitials = 'A';
$_tbParts    = explode(' ', trim($_tbName));
$_tbInitials = strtoupper(mb_substr($_tbParts[0], 0, 1));
if (count($_tbParts) > 1) {
    $last = end($_tbParts);
    if ($last !== $_tbParts[0]) $_tbInitials .= strtoupper(mb_substr($last, 0, 1));
}
$_tbEmail = $_SESSION['user_email'] ?? '';
$_tbRole  = (function_exists('isAdmin') && isAdmin()) ? 'Admin' : 'Staff';

// ── Resolve the dashboard AJAX endpoint ──────────────────────────────────
$_currentScript = $_SERVER['PHP_SELF'] ?? '';
if (strpos($_currentScript, '/admin/') !== false) {
    $_nbAjaxUrl = '../admin/dashboard.php';
} elseif (strpos($_currentScript, '/staff/') !== false) {
    $_nbAjaxUrl = '../staff/dashboard.php';
} else {
    $_nbAjaxUrl = '../admin/dashboard.php';
}
?>
<script>var NB_AJAX_URL = <?php echo json_encode($_nbAjaxUrl); ?>;</script>
<?php
// ── Pending counts for badges (safe fallbacks if DB fails) ──
$_pendingPayments    = 0;
$_pendingStaff       = 0;
$_pendingDocRequests = 0;
// ── ADDED: Pull-Out Review count for sidebar badge ──
$_pendingPulloutReview = 0;

if (function_exists('isAdmin') && isAdmin()) {
    try {
        global $db;
        $db->query("SELECT COUNT(*) AS c FROM payments WHERE status='pending'");
        $_pendingPayments = (int)($db->single()['c'] ?? 0);
    } catch (\Throwable $e) {}
    try {
        $db->query("SELECT COUNT(*) AS c FROM users WHERE role='staff' AND (status='pending' OR status='inactive')");
        $_pendingStaff = (int)($db->single()['c'] ?? 0);
    } catch (\Throwable $e) {}
    try {
        $db->query("SELECT COUNT(*) AS c FROM document_requests WHERE status='Pending' AND is_read_admin=0");
        $_pendingDocRequests = (int)($db->single()['c'] ?? 0);
    } catch (\Throwable $e) {
        $_pendingDocRequests = 0;
    }
    // ── ADDED: Count records in FOR_PULLOUT_REVIEW status ──
    try {
        $db->query("SELECT COUNT(*) AS c FROM cemetery_records WHERE UPPER(TRIM(status)) IN ('FOR_PULLOUT_REVIEW','FOR PULLOUT REVIEW') AND is_locked = 0");
        $_pendingPulloutReview = (int)($db->single()['c'] ?? 0);
    } catch (\Throwable $e) {
        $_pendingPulloutReview = 0;
    }
}
?>

<!-- Sidebar overlay (mobile) -->
<div class="sb-overlay" id="sbOverlay" onclick="sbClose()"></div>

<div id="appShell">

    <!-- ══ SIDEBAR ══════════════════════════════════════════════════════ -->
    <nav id="appSidebar">
        <a href="<?php echo (function_exists('isAdmin') && isAdmin()) ? '../admin/dashboard.php' : '../staff/dashboard.php'; ?>" class="sb-brand">
            <div class="sb-brand-logo-wrap">
                <img src="../assets/oton.png" alt="Oton Logo" class="sb-brand-logo"
                     onerror="this.style.display='none';this.parentElement.innerHTML='<i class=\'bi bi-building\' style=\'color:#7dd3fc;font-size:1.2rem;\'></i>';">
            </div>
            <div class="sb-brand-text">
                <span class="sb-brand-name">CRPMS</span>
                <span class="sb-brand-sub">Bayan ng Oton · LGU</span>
            </div>
        </a>

        <div class="sb-nav">
            <?php
            $self = $_SERVER['PHP_SELF'] ?? '';
            function sbActive($needle, $self) {
                return strpos($self, $needle) !== false ? ' active' : '';
            }
            function sbSubActive($needle, $self) {
                return strpos($self, $needle) !== false ? ' active' : '';
            }
            ?>

            <?php if (function_exists('isAdmin') && isAdmin()): ?>

            <!-- ══ CORE OPERATIONS ══ -->
            <div class="sb-section-label" data-sec="core">Core Operations</div>

            <a class="sb-link<?php echo sbActive('dashboard', $self); ?>" href="../admin/dashboard.php" data-sec="core">
                <i class="bi bi-grid-1x2-fill"></i> Dashboard
            </a>

            <a class="sb-link<?php echo (sbActive('records', $self) && !sbActive('verify', $self) && !sbActive('add_', $self) && !sbActive('archive', $self) && !sbActive('pull_out_records', $self) ? ' active' : ''); ?>" href="../admin/records.php" data-sec="core">
                <i class="bi bi-folder2-open"></i> Records
            </a>

            <a class="sb-link<?php echo sbActive('verify_payments', $self); ?>" href="../admin/verify_payments.php" data-sec="core">
                <i class="bi bi-patch-check"></i> Verify Payments
                <?php if ($_pendingPayments > 0): ?>
                <span class="sb-badge"><?php echo $_pendingPayments; ?></span>
                <?php endif; ?>
            </a>

            <a class="sb-link<?php echo sbActive('payments_history', $self); ?>" href="../admin/payments_history.php" data-sec="core">
                <i class="bi bi-clock-history"></i> Payments History
            </a>

            <a class="sb-link<?php echo sbActive('staff_approval', $self); ?>" href="../admin/staff_management.php" data-sec="core">
                <i class="bi bi-person-check"></i> Staff Management
                <?php if ($_pendingStaff > 0): ?>
                <span class="sb-badge"><?php echo $_pendingStaff; ?></span>
                <?php endif; ?>
            </a>

            <!-- ══ ADDED: PULL-OUT MANAGEMENT SECTION ══ -->
            <div class="sb-section-label" data-sec="pullout">Pull-Out Management</div>

            <a class="sb-link<?php echo sbActive('pull_out_records', $self); ?>" href="../admin/columbarium_transfer.php" data-sec="pullout">
                <i class="bi bi-box-arrow-up-right"></i> columbarium transfer
                <?php if ($_pendingPulloutReview > 0): ?>
                <span class="sb-badge-pullout"><?php echo $_pendingPulloutReview; ?></span>
                <?php endif; ?>
            </a>
            <!-- ══ END ADDED ══ -->

           

            <!-- ══ COMMUNICATION CENTER ══ -->
            <div class="sb-section-label" data-sec="comms">Communication</div>

           
            <a class="sb-link<?php echo sbActive('email_notifications', $self); ?>" href="../admin/email_notifications.php" data-sec="comms">
                <i class="bi bi-envelope-fill"></i> Email Notifications
            </a>

           

            <!-- ══ ANALYTICS & MONITORING ══ -->
            <div class="sb-section-label" data-sec="analytics">Analytics</div>

            <a class="sb-link<?php echo sbActive('analytics', $self); ?>" href="../admin/analytics.php" data-sec="analytics">
                <i class="bi bi-pie-chart-fill"></i> Analytics
            </a>

            <!-- ══ SYSTEM ══ -->
            <div class="sb-section-label" data-sec="system">System</div>

            <a class="sb-link<?php echo sbActive('archive', $self); ?>" href="../admin/archive_record.php" data-sec="system">
                <i class="bi bi-archive-fill"></i> Archive Records
            </a>
            <a class="sb-link<?php echo sbActive('audit', $self); ?>" href="../admin/audit_logs.php" data-sec="system">
                <i class="bi bi-journal-text"></i> Audit Logs
            </a>
            <a class="sb-link<?php echo sbActive('reminders', $self); ?>" href="../admin/reminders.php" data-sec="system">
                <i class="bi bi-bell-fill"></i> Reminders
            </a>
            <a class="sb-link<?php echo sbActive('backup', $self); ?>" href="../admin/backup.php" data-sec="system">
                <i class="bi bi-cloud-arrow-down-fill"></i> Backup
            </a>
            <a class="sb-link<?php echo sbActive('settings', $self); ?>" href="../admin/settings.php" data-sec="system">
                <i class="bi bi-gear-fill"></i> Settings
            </a>

            <?php elseif (function_exists('isStaff') && isStaff()): ?>

            <!-- ══ STAFF SIDEBAR ══ -->
            <div class="sb-section-label" data-sec="core">Core Operations</div>

            <a class="sb-link<?php echo sbActive('dashboard', $self); ?>" href="../staff/dashboard.php" data-sec="core">
                <i class="bi bi-grid-1x2-fill"></i> Dashboard
            </a>
            <a class="sb-link<?php echo (sbActive('records', $self) && !sbActive('add_record', $self) && !sbActive('archive', $self) && !sbActive('pull_out_records', $self) ? ' active' : ''); ?>" href="../staff/records.php" data-sec="core">
                <i class="bi bi-folder2-open"></i> Records
            </a>
            <a class="sb-link<?php echo sbActive('payments_history', $self); ?>" href="../staff/payments_history.php" data-sec="core">
                <i class="bi bi-clock-history"></i> Payments History
            </a>

            <!-- ══ ADDED: Pull-Out Records for Staff (view-only) ══ -->
            <div class="sb-section-label" data-sec="pullout">Pull-Out Management</div>

            <a class="sb-link<?php echo sbActive('pull_out_records', $self); ?>" href="../staff/columbarium_transfer.php" data-sec="pullout">
                <i class="bi bi-box-arrow-up-right"></i> Columbarium Transfer
            </a>
            <!-- ══ END ADDED ══ -->

            <div class="sb-section-label" data-sec="analytics">Analytics</div>
            <a class="sb-link<?php echo sbActive('analytics', $self); ?>" href="../staff/analytics.php" data-sec="analytics">
                <i class="bi bi-pie-chart-fill"></i> Analytics
            </a>

            <div class="sb-section-label" data-sec="system">System</div>
            <a class="sb-link<?php echo sbActive('archive', $self); ?>" href="../staff/archive_record.php" data-sec="system">
                <i class="bi bi-archive-fill"></i> Archive Records
            </a>

            <?php endif; ?>
        </div>

        <!-- ── Sidebar footer ── -->
        <div class="sb-footer">
            <div class="sb-footer-user">
                <div class="sb-footer-avatar"><?php echo htmlspecialchars($_tbInitials); ?></div>
                <div>
                    <p class="sb-footer-label"><?php echo htmlspecialchars($_tbName); ?></p>
                    <p class="sb-footer-sub"><?php echo $_tbRole; ?> · <?php echo date('g:i A'); ?></p>
                </div>
            </div>
            <a href="../auth/logout.php" class="sb-help-btn" onclick="return confirm('Are you sure you want to logout?')">
                <i class="bi bi-box-arrow-right"></i> Sign Out
            </a>
        </div>
    </nav>

    <!-- ══ MAIN AREA ════════════════════════════════════════════════════ -->
    <div id="appMain">

        <!-- ── TOP BAR ── -->
        <header id="appTopbar">

            <button class="tb-icon-btn border-0" id="sidebarToggle" style="display:none;" aria-label="Toggle sidebar"
                    onclick="sbOpen()">
                <i class="bi bi-list" style="font-size:1.25rem;"></i>
            </button>

            <!-- ── System Title (replaces search bar) ── -->
            <div class="topbar-system-title">
                <img src="../assets/oton.png" alt="Bayan ng Oton Logo" class="topbar-sys-logo"
                     onerror="this.style.display='none';">
                <div class="topbar-sys-text">
                    <span class="topbar-sys-name">Cemetery Record and Payment Management System</span>
                    <span class="topbar-sys-sub">Bayan ng Oton · Lalawigan ng Iloilo</span>
                </div>
            </div>
            <!-- Hidden search input kept for hotkey engine compatibility -->
            <input type="text" id="globalSearch" autocomplete="off" style="position:absolute;opacity:0;pointer-events:none;width:1px;height:1px;">

            <div class="topbar-spacer"></div>

            <div class="topbar-quick-actions">
               <a href="<?php echo (function_exists('isAdmin') && isAdmin()) ? '../admin/user_guide.php' : '../staff/user_guide.php'; ?>"
                  class="tqa-chip tqa-chip-outline" title="Open the user guide for your panel">
                   <i class="bi bi-question-circle"></i>
                   User Guide
               </a>
            </div>

            <div class="topbar-date">
               <i class="bi bi-calendar3"></i>
               <?php echo date('M j, Y'); ?>
            </div>

            <!-- ── NOTIFICATION BELL ── -->
            <div class="dropdown" id="notifDropdown">
                    <button class="tb-icon-btn" id="notifBtn"
                            data-bs-toggle="dropdown" data-bs-auto-close="outside"
                            aria-expanded="false" aria-label="Notifications">
                        <i class="bi bi-bell" id="notifBellIcon"></i>
                        <span class="tb-notif-badge" id="notifBadge" style="display:none;">0</span>
                    </button>

                <div class="dropdown-menu nb-dropdown-menu" id="notifDropdownMenu">
                    <div class="nb-panel-head">
                        <span class="nb-panel-title">
                            <i class="bi bi-bell-fill"></i>
                            Notifications
                            <span class="nb-count-pill" id="nbCountPill">0 new</span>
                        </span>
                        <div class="nb-panel-actions">
                            <button class="nb-refresh-btn" id="nbRefreshBtn" onclick="liveNotif.reload(true)" title="Refresh">
                                <i class="bi bi-arrow-clockwise"></i>
                            </button>
                            <button class="nb-mark-all-btn" onclick="liveNotif.markAllRead()">
                                Mark all read
                            </button>
                        </div>
                    </div>
                    <div class="nb-tabs">
                        <button class="nb-tab active" data-tab="all" onclick="liveNotif.switchTab('all', this)">
                            All <span class="nb-tab-count tc-all" id="nbTabAll">0</span>
                        </button>
                        <button class="nb-tab" data-tab="urgent" onclick="liveNotif.switchTab('urgent', this)">
                            Urgent <span class="nb-tab-count tc-urgent" id="nbTabUrgent">0</span>
                        </button>
                        <button class="nb-tab" data-tab="payment" onclick="liveNotif.switchTab('payment', this)">
                            Payments <span class="nb-tab-count tc-payment" id="nbTabPayment">0</span>
                        </button>
                        <button class="nb-tab" data-tab="system" onclick="liveNotif.switchTab('system', this)">
                            System <span class="nb-tab-count tc-system" id="nbTabSystem">0</span>
                        </button>
                        <button class="nb-tab" data-tab="docs" onclick="liveNotif.switchTab('docs', this)">
                            Docs <span class="nb-tab-count tc-docs" id="nbTabDocs">0</span>
                        </button>
                    </div>
                    <div class="nb-list-wrap" id="notifList">
                        <div class="nb-loading">
                            <span class="nb-spinner"></span> Loading…
                        </div>
                    </div>
                    <div class="nb-panel-footer" style="justify-content: space-between; align-items: center;">
                        <span class="nb-timestamp" id="nbTimestamp">
                            <span class="nb-live-dot"></span> Live
                        </span>
                        <span style="font-size:.68rem; color:#94a3b8;" id="nbLastUpdated">Updating every 30s</span>
                    </div>
                </div>
            </div>

            <!-- ── Profile Dropdown ── -->
            <div class="dropdown">
                <button class="tb-profile-btn" id="profileBtn" data-bs-toggle="dropdown" aria-expanded="false">
                    <div class="tb-avatar"><?php echo htmlspecialchars($_tbInitials); ?></div>
                    <div class="tb-profile-info">
                        <span class="tb-profile-name"><?php echo htmlspecialchars($_tbEmail ?: $_tbName); ?></span>
                        <span class="tb-profile-role"><?php echo $_tbRole; ?></span>
                    </div>
                    <i class="bi bi-chevron-down tb-chevron"></i>
                </button>
                <div class="dropdown-menu profile-dd-menu" aria-labelledby="profileBtn">
                    <div class="profile-dd-header">
                        <div class="profile-dd-avatar"><?php echo htmlspecialchars($_tbInitials); ?></div>
                        <p class="profile-dd-name"><?php echo htmlspecialchars($_tbName); ?></p>
                        <p class="profile-dd-email"><?php echo htmlspecialchars($_tbEmail); ?></p>
                        <span class="profile-dd-role"><?php echo $_tbRole; ?></span>
                    </div>

                    <a href="<?php echo (function_exists('isAdmin') && isAdmin()) ? '../admin/profile.php' : '../staff/profile.php'; ?>" class="profile-dd-item">
                        <i class="bi bi-person-circle"></i> My Profile
                    </a>
                    <a href="<?php echo (function_exists('isAdmin') && isAdmin()) ? '../admin/user_guide.php' : '../staff/user_guide.php'; ?>" class="profile-dd-item">
                        <i class="bi bi-question-circle"></i> User Guide
                    </a>
                    
                    <?php if (function_exists('isAdmin') && isAdmin()): ?>
                    <a href="../admin/change_password.php" class="profile-dd-item" id="changePasswordLink">
                        <i class="bi bi-shield-lock"></i> Change Password
                        <span class="profile-dd-hotkey"><kbd>Ctrl</kbd><kbd>Shift</kbd><kbd>W</kbd></span>
                    </a>
                    <a href="../admin/settings.php" class="profile-dd-item">
                        <i class="bi bi-gear"></i> System Settings
                    </a>
                    <a href="../admin/audit_logs.php" class="profile-dd-item">
                        <i class="bi bi-journal-text"></i> Audit Logs
                    </a>
                    <?php else: ?>
                    <a href="../staff/change_password.php" class="profile-dd-item">
                        <i class="bi bi-shield-lock"></i> Change Password
                    </a>
                    <?php endif; ?>

                    <hr class="profile-dd-divider">
                    <a href="../auth/logout.php" class="profile-dd-item danger"
                       onclick="return confirm('Are you sure you want to logout?')">
                        <i class="bi bi-box-arrow-right"></i> Sign Out
                    </a>
                </div>
            </div>

        </header>

        <!-- ── System Status Strip ── -->
        <div class="topbar-status-strip" id="statusStrip">
            <span class="status-pill sp-green">
                <span class="status-dot sd-green"></span> System Online
            </span>
            <span class="status-divider"></span>
            <span id="statusPendingPayments" style="display:none;">
                <span class="status-pill sp-amber">
                    <span class="status-dot sd-amber"></span>
                    <span id="statusPendingPaymentsCount">0</span> Pending Payments
                </span>
            </span>
            <span class="status-divider" id="statusDiv2" style="display:none;"></span>
            <!-- ── ADDED: Pull-Out Review status pill ── -->
            <?php if ($_pendingPulloutReview > 0): ?>
            <span class="status-divider"></span>
            <span class="status-pill sp-red">
                <span class="status-dot sd-red"></span>
                <?php echo $_pendingPulloutReview; ?> For Pull-Out Review
            </span>
            <?php endif; ?>
            <span class="status-pill sp-blue">
                <i class="bi bi-person-fill" style="font-size:.62rem;"></i>
                Logged in as <?php echo htmlspecialchars($_tbRole); ?>
            </span>
            <span class="status-divider"></span>
            <span style="color:#94a3b8; font-size:.68rem;">
                <i class="bi bi-clock" style="font-size:.65rem; margin-right:3px;"></i>
                <?php echo date('D, M j Y · g:i A'); ?>
            </span>
        </div>

        <div id="appContent">
            <main>
                <div class="container-fluid px-0">

<?php else: ?>
<!-- Auth pages: no sidebar/topbar -->
<?php endif; ?>

<script>
/* ══════════════════════════════════════════════════════════════════════
   SIDEBAR MOBILE TOGGLE
══════════════════════════════════════════════════════════════════════ */
function sbOpen() {
    var sb  = document.getElementById('appSidebar');
    var ov  = document.getElementById('sbOverlay');
    var tog = document.getElementById('sidebarToggle');
    if (sb)  sb.classList.add('open');
    if (ov)  ov.style.display = 'block';
    if (tog) tog.setAttribute('aria-expanded', 'true');
}
function sbClose() {
    var sb  = document.getElementById('appSidebar');
    var ov  = document.getElementById('sbOverlay');
    var tog = document.getElementById('sidebarToggle');
    if (sb)  sb.classList.remove('open');
    if (ov)  ov.style.display = 'none';
    if (tog) tog.setAttribute('aria-expanded', 'false');
}

/* ══════════════════════════════════════════════════════════════════════
   SIDEBAR SUBMENU TOGGLE
══════════════════════════════════════════════════════════════════════ */
function sbToggle(toggleEl, submenuId) {
    var submenu = document.getElementById(submenuId);
    if (!submenu) return;
    var isOpen = submenu.classList.contains('open');
    submenu.classList.toggle('open', !isOpen);
    toggleEl.classList.toggle('open', !isOpen);
}

/* ══════════════════════════════════════════════════════════════════════
   STATUS STRIP
══════════════════════════════════════════════════════════════════════ */
document.addEventListener('DOMContentLoaded', function () {
    function updateStatusStrip() {
        var badge = document.getElementById('notifBadge');
        var count = badge ? (parseInt(badge.textContent) || 0) : 0;
        var stripEl  = document.getElementById('statusPendingPayments');
        var countEl  = document.getElementById('statusPendingPaymentsCount');
        var divEl    = document.getElementById('statusDiv2');
        if (!stripEl) return;
        if (count > 0) {
            if (countEl) countEl.textContent = count;
            stripEl.style.display = 'inline';
            if (divEl) divEl.style.display = 'inline-block';
        } else {
            stripEl.style.display = 'none';
            if (divEl) divEl.style.display = 'none';
        }
    }
    setInterval(updateStatusStrip, 5000);
    updateStatusStrip();
});

/* ══════════════════════════════════════════════════════════════════════
   LIVE NOTIFICATION BELL
══════════════════════════════════════════════════════════════════════ */
var liveNotif = (function () {
    'use strict';

    var AJAX_URL   = (typeof NB_AJAX_URL !== 'undefined') ? NB_AJAX_URL : '../admin/dashboard.php';
    var POLL_MS    = 30000;
    var REFRESH_MS = 60000;
    var LS_KEY     = 'nb_dismissed_ids';
    var LS_ALLREAD = 'nb_all_read_ts';

    function getDismissed() { try{return JSON.parse(localStorage.getItem(LS_KEY)||'{}')}catch(e){return{}} }
    function saveDismissed(obj){try{localStorage.setItem(LS_KEY,JSON.stringify(obj))}catch(e){}}
    function dismissAll(items){var obj=getDismissed();items.forEach(function(n){obj[String(n.id)]=1});saveDismissed(obj)}
    function dismissOne(id){var obj=getDismissed();obj[String(id)]=1;saveDismissed(obj)}
    function isDismissed(id){return !!getDismissed()[String(id)]}
    function isGloballyMuted(){try{return parseInt(localStorage.getItem(LS_ALLREAD)||'0')>0}catch(e){return false}}
    function setGlobalMute(on){try{if(on)localStorage.setItem(LS_ALLREAD,String(Date.now()));else localStorage.removeItem(LS_ALLREAD)}catch(e){}}

    var COLORS={pending_payment:'nb-ic-amber',pullout:'nb-ic-dark',pullout_review:'nb-ic-dark',overdue:'nb-ic-red',due_soon:'nb-ic-amber',exhume:'nb-ic-rose',staff_approval:'nb-ic-blue',delinquent:'nb-ic-red',new_record:'nb-ic-green',payment:'nb-ic-amber',success:'nb-ic-green',warning:'nb-ic-amber',danger:'nb-ic-red',info:'nb-ic-blue',reminder:'nb-ic-purple',doc_request:'nb-ic-pink',doc_status:'nb-ic-pink',default:'nb-ic-gray'};
    var ICONS={pending_payment:'bi-hourglass-split',pullout:'bi-x-octagon-fill',pullout_review:'bi-box-arrow-up-right',overdue:'bi-exclamation-triangle-fill',due_soon:'bi-calendar-event',exhume:'bi-exclamation-octagon-fill',staff_approval:'bi-person-check-fill',delinquent:'bi-flag-fill',new_record:'bi-folder-plus',payment:'bi-cash-coin',success:'bi-check-circle-fill',warning:'bi-exclamation-triangle',danger:'bi-x-circle-fill',info:'bi-info-circle-fill',reminder:'bi-bell-fill',doc_request:'bi-folder-check',doc_status:'bi-folder-check',default:'bi-bell'};

    function esc(s){return String(s??'').replace(/[&<>"']/g,function(m){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]})}
    function el(id){return document.getElementById(id)}
    function ajaxUrl(action,extra){var base=AJAX_URL.split('?')[0];var params='ajax='+encodeURIComponent(action)+'&_='+Date.now();if(extra)params+='&'+extra;return base+'?'+params}
    function setBadge(n){_unread=Math.max(0,parseInt(n)||0);var badge=el('notifBadge');var pill=el('nbCountPill');var bellIcon=el('notifBellIcon');if(badge){badge.style.display=_unread>0?'flex':'none';badge.textContent=_unread>99?'99+':_unread}if(pill){pill.textContent=_unread+' new';pill.style.background=_unread>0?'rgba(255,255,255,.2)':'rgba(255,255,255,.1)'}if(bellIcon){if(_unread>0){bellIcon.className='bi bi-bell-fill';bellIcon.style.color='#ef4444';bellIcon.style.animation='nbellring 1.4s ease infinite';}else{bellIcon.className='bi bi-bell';bellIcon.style.color='';bellIcon.style.animation='';}}}
    function countUndismissed(items){return items.filter(function(n){return !n.is_read&&!isDismissed(n.id)}).length}
    function countUndismissed(items){return items.filter(function(n){return !n.is_read&&!isDismissed(n.id)}).length}

    function updateTabCounts(items){
        var tabs={all:0,urgent:0,payment:0,system:0,docs:0};
        items.forEach(function(n){
            tabs.all++;
            if(n.tab&&tabs[n.tab]!==undefined)tabs[n.tab]++;
        });
        var tabMap={all:'nbTabAll',urgent:'nbTabUrgent',payment:'nbTabPayment',system:'nbTabSystem',docs:'nbTabDocs'};
        Object.keys(tabMap).forEach(function(t){var e=el(tabMap[t]);if(e)e.textContent=tabs[t]||0;});
    }

    function render(items){var list=el('notifList');if(!list)return;if(!items||!items.length){list.innerHTML='<div class="nb-empty"><i class="bi bi-bell-slash"></i><p>All caught up!<br><small>No notifications in this category</small></p></div>';return}list.innerHTML=items.map(buildItem).join('')}
    function buildItem(n){var type=n.type||'default';var color=COLORS[type]||COLORS['default'];var icon=ICONS[type]||ICONS['default'];var unrd=!n.is_read&&!isDismissed(n.id);var idStr=esc(String(n.id));var url=esc(n.url||'#');var badge=n.badge?'<span class="nb-item-badge nb-badge-'+esc(type)+'">'+esc(n.badge)+'</span>':'';var code=n.code?'<span class="nb-code-chip">'+esc(n.code)+'</span> ':'';return'<div class="nb-item'+(unrd?' nb-unread':'')+'" data-id="'+idStr+'" data-url="'+url+'" onclick="liveNotif.onItemClick(this)"><div class="nb-icon-circle '+color+'"><i class="bi '+icon+'"></i></div><div class="nb-item-body"><div class="nb-item-top"><span class="nb-item-title">'+esc(n.title||'Notification')+'</span>'+badge+'</div><div class="nb-item-msg">'+code+esc(n.message||'')+'</div><div class="nb-item-time"><i class="bi bi-clock" style="font-size:.58rem;opacity:.45;"></i> '+esc(n.time_ago||'')+'</div></div>'+(unrd?'<div class="nb-unread-dot"></div>':'')+'</div>'}
    function setLoading(){var list=el('notifList');if(list)list.innerHTML='<div class="nb-loading"><span class="nb-spinner"></span>Loading…</div>'}
    function setRefreshSpinning(on){var btn=el('nbRefreshBtn');if(btn)btn.classList.toggle('spinning',on)}

    var _all=[], _filtered=[], _tab='all', _unread=0, _pollTimer=null, _rfTimer=null, _open=false, _loaded=false;

    function pollCount(){
        if(_loaded&&_all.length){setBadge(countUndismissed(_all));return}
        if(isGloballyMuted()){setBadge(0);}
        fetch(ajaxUrl('nb_count'),{credentials:'same-origin'}).then(function(r){return r.json()}).then(function(d){
            setBadge(parseInt(d.count)||0);
        }).catch(function(){});
    }

    function reload(force){if(!force&&_loaded&&_all.length){applyTab(_tab);return}setLoading();setRefreshSpinning(true);fetch(ajaxUrl('nb_get'),{credentials:'same-origin'}).then(function(r){return r.json()}).then(function(d){_all=d.notifications||[];_loaded=true;var undismissed=countUndismissed(_all);setBadge(undismissed);if(undismissed===0){setGlobalMute(true);}updateTabCounts(_all);applyTab(_tab);var ts=el('nbTimestamp');if(ts&&d.timestamp)ts.innerHTML='<span class="nb-live-dot"></span> '+esc(d.timestamp);var lu=el('nbLastUpdated');if(lu){var now=new Date();lu.textContent='Updated '+now.toLocaleTimeString([],{hour:'2-digit',minute:'2-digit'})}setRefreshSpinning(false)}).catch(function(){setRefreshSpinning(false);var list=el('notifList');if(list)list.innerHTML='<div class="nb-empty"><i class="bi bi-wifi-off"></i><p>Could not load<br><small>Check connection</small></p></div>'})}

    function applyTab(tab){_tab=tab;_filtered=(tab==='all')?_all:_all.filter(function(n){return n.tab===tab});render(_filtered)}
    function switchTab(tab,btn){_tab=tab;document.querySelectorAll('.nb-tab').forEach(function(t){t.classList.remove('active')});if(btn)btn.classList.add('active');applyTab(tab)}

    function onItemClick(itemEl){var id=itemEl.dataset.id;var url=itemEl.dataset.url;
        if(String(id).indexOf('docreq_')===0){
            fetch(ajaxUrl('nb_mark_read','id='+encodeURIComponent(id)),{credentials:'same-origin'}).catch(function(){});
        }
        if(itemEl.classList.contains('nb-unread')){itemEl.classList.remove('nb-unread');itemEl.style.borderLeft='none';var dot=itemEl.querySelector('.nb-unread-dot');if(dot)dot.remove();_all.forEach(function(n){if(String(n.id)===String(id))n.is_read=true});dismissOne(id);if(/^\d+$/.test(String(id))){fetch(ajaxUrl('nb_mark_read','id='+encodeURIComponent(id)),{credentials:'same-origin'}).catch(function(){})}setBadge(countUndismissed(_all))}if(url&&url!=='#'){setTimeout(function(){window.location.href=url},120)}}

    function markAllRead(){
        document.querySelectorAll('#notifList .nb-item.nb-unread').forEach(function(item){
            item.classList.remove('nb-unread');
            item.style.borderLeft='none';
            var dot=item.querySelector('.nb-unread-dot');
            if(dot)dot.remove();
        });
        _all.forEach(function(n){n.is_read=true});
        dismissAll(_all);
        setBadge(0);
        setGlobalMute(true);
        var dynamicIds = _all.filter(function(n){ return !/^\d+$/.test(String(n.id)); }).map(function(n){ return String(n.id); });
        var fd = new FormData();
        fd.append('dynamic_ids', JSON.stringify(dynamicIds));
        fetch(ajaxUrl('nb_mark_all_read'), { method: 'POST', body: fd, credentials: 'same-origin' }).catch(function(){});
        _loaded = false;
    }

    function attachDropdownEvents(){var btn=el('notifBtn');if(!btn)return;btn.addEventListener('shown.bs.dropdown',function(){_open=true;reload(false);if(REFRESH_MS>0){_rfTimer=setInterval(function(){if(_open)reload(true)},REFRESH_MS)}});btn.addEventListener('hidden.bs.dropdown',function(){_open=false;clearInterval(_rfTimer)})}
    function init(){pollCount();_pollTimer=setInterval(pollCount,POLL_MS);attachDropdownEvents()}

    return{init:init,reload:reload,markAllRead:markAllRead,switchTab:switchTab,onItemClick:onItemClick,getCount:function(){return _unread}};
})();

document.addEventListener('DOMContentLoaded', function() { liveNotif.init(); });

function markAllRead()          { liveNotif.markAllRead(); }
function refreshNotifications() { }
function updateBadgeCount(delta){var b=document.getElementById('notifBadge');if(!b)return;var c=Math.max(0,(parseInt(b.textContent)||0)+delta);b.style.display=c>0?'flex':'none';b.textContent=c>99?'99+':c}

/* ══════════════════════════════════════════════════════════════════════
   DYNAMIC HOTKEY ENGINE
══════════════════════════════════════════════════════════════════════ */
(function () {
    'use strict';
    var _script = window.location.pathname;
    var _adminBase = '';
    if (_script.indexOf('/admin/') !== -1) {
        _adminBase = _script.substring(0, _script.indexOf('/admin/') + 7);
    } else if (_script.indexOf('/staff/') !== -1) {
        _adminBase = _script.substring(0, _script.indexOf('/staff/') + 7);
    }

    var SPECIAL_ACTIONS = {
        'search_records': function () {
            var inp = document.getElementById('globalSearch');
            if (inp) { inp.focus(); inp.select(); }
        },
        'lock_screen': function () {
            if (typeof window._lockScreen === 'function') { window._lockScreen(); }
        }
    };

    window.loadHotkeys = function () {
        if (window._hkListener) { document.removeEventListener('keydown', window._hkListener); }
        var hotkeys = (typeof SYSTEM_HOTKEYS !== 'undefined' && SYSTEM_HOTKEYS.length) ? SYSTEM_HOTKEYS : [];
        var hkMap = {};
        hotkeys.forEach(function (hk) {
            if (!hk.is_active || !hk.key_char) return;
            var combo = [hk.ctrl?'ctrl':'',hk.shift?'shift':'',hk.alt?'alt':'',hk.key_char.toLowerCase()].filter(Boolean).join('_');
            hkMap[combo] = hk;
        });
        window._hkListener = function (e) {
            var tag = (e.target || {}).tagName || '';
            if (['INPUT','TEXTAREA','SELECT'].indexOf(tag) !== -1) return;
            var combo = [e.ctrlKey?'ctrl':'',e.shiftKey?'shift':'',e.altKey?'alt':'',e.key.toLowerCase()].filter(Boolean).join('_');
            var hk = hkMap[combo];
            if (!hk) return;
            e.preventDefault(); e.stopPropagation();
            var fk = hk.function_key || '';
            if (SPECIAL_ACTIONS[fk]) { SPECIAL_ACTIONS[fk](); return; }
            var url = hk.url || '';
            if (!url) return;
            if (url.indexOf('http') === 0 || url.indexOf('/') === 0) { window.location.href = url; return; }
            window.location.href = _adminBase + url;
        };
        document.addEventListener('keydown', window._hkListener);
    };

    document.addEventListener('DOMContentLoaded', function () { window.loadHotkeys(); });

    document.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && !e.shiftKey && !e.altKey && (e.key === 'k' || e.key === 'K')) {
            var inp = document.getElementById('globalSearch');
            if (inp) { e.preventDefault(); inp.focus(); inp.select(); }
        }
    });
    document.addEventListener('keydown', function (e) {
        var modKey = e.ctrlKey || e.metaKey;
        if (modKey && e.shiftKey && (e.key === 'P' || e.key === 'p')) {
            var link = document.getElementById('changePasswordLink');
            if (link) { e.preventDefault(); window.location.href = link.href; }
        }
    });
    document.addEventListener('keydown', function (e) {
        var modKey = e.ctrlKey || e.metaKey;
        if (modKey && e.shiftKey && (e.key === 'H' || e.key === 'h')) {
            var link = document.getElementById('hotkeySettingsLink');
            if (link) { e.preventDefault(); window.location.href = link.href; }
        }
    });
})();
</script>