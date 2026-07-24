<?php
/**
 * ══════════════════════════════════════════════════════════════════════
 * EMAIL NOTIFICATIONS — Admin Compose & Send Tool
 * ──────────────────────────────────────────────────────────────────────
 * Lets an admin write any subject/message and send it by email to:
 *   • one or more clients picked from cemetery/account records
 *   • one or more manually-typed email addresses
 *   • every client on file (broadcast)
 *
 * Every send attempt is logged to `email_logs` / `email_log_recipients`
 * so there is a history of what was sent, to whom, and whether it worked.
 *
 * Sends via this project's existing sendEmail() helper (the same one
 * used by send_reminder_email.php), so it uses whatever mail/SMTP
 * configuration is already set up for the rest of the system.
 * ══════════════════════════════════════════════════════════════════════
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';
require_once __DIR__ . '/../config/constants.php';

requireAdmin();

global $db;

/* ═══════════════════════════════════════════════════════════════════
   sendOneEmail() — MUST be defined before the ajax block below, since
   it's called from inside it. Delegates to this project's existing
   sendEmail() helper (already used by send_reminder_email.php /
   records.php, and already wired to your SMTP config) when available;
   falls back to PHP's built-in mail() only if that helper is missing.
   Returns true on success, or an error string on failure.
═══════════════════════════════════════════════════════════════════ */
if (!function_exists('sendOneEmail')) {
    function sendOneEmail(string $toEmail, string $toName, string $subject, string $htmlBody) {
        // ── Preferred: use this project's own mailer helper ──
        if (function_exists('sendEmail')) {
            try {
                $ok = sendEmail($toEmail, $subject, $htmlBody, true);
                return $ok ? true : 'sendEmail() returned false — check your mail/SMTP configuration.';
            } catch (\Throwable $e) {
                return $e->getMessage();
            }
        }

        // ── Fallback: PHP's built-in mail() ──
        $fromEmail = defined('SITE_EMAIL') ? SITE_EMAIL : 'no-reply@' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $fromName  = defined('SITE_NAME') ? SITE_NAME : 'Cemetery Records System';
        $headers  = "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
        $headers .= "From: {$fromName} <{$fromEmail}>\r\n";
        $headers .= "Reply-To: {$fromEmail}\r\n";

        $ok = @mail($toEmail, $subject, $htmlBody, $headers);
        return $ok ? true : 'mail() returned false — check your server mail configuration.';
    }
}

/* ═══════════════════════════════════════════════════════════════════
   Make sure the log tables exist (safe to run every load)
═══════════════════════════════════════════════════════════════════ */
try {
    $db->query("CREATE TABLE IF NOT EXISTS email_logs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        subject VARCHAR(255) NOT NULL,
        body LONGTEXT NOT NULL,
        mode VARCHAR(20) NOT NULL,
        recipient_count INT NOT NULL DEFAULT 0,
        success_count INT NOT NULL DEFAULT 0,
        fail_count INT NOT NULL DEFAULT 0,
        sent_by VARCHAR(150) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->execute();
} catch (\Throwable $e) {}

try {
    $db->query("CREATE TABLE IF NOT EXISTS email_log_recipients (
        id INT AUTO_INCREMENT PRIMARY KEY,
        log_id INT NOT NULL,
        email VARCHAR(190) NOT NULL,
        name VARCHAR(190) NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'sent',
        error TEXT NULL,
        INDEX (log_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->execute();
} catch (\Throwable $e) {}

/* ═══════════════════════════════════════════════════════════════════
   AJAX HANDLERS — must run and exit before any HTML is emitted
═══════════════════════════════════════════════════════════════════ */
if (isset($_GET['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-cache, no-store, must-revalidate');

    function jsonOut(bool $ok, string $msg = '', array $extra = []): void {
        echo json_encode(array_merge(['success' => $ok, 'message' => $msg], $extra));
        exit;
    }

    $ajaxAction = $_GET['ajax'];
    $sentBy = $_SESSION['user_email'] ?? $_SESSION['user_name'] ?? 'admin';

    /* ── Typeahead search for recipients ───────────────────────────────
       This project keeps payer_name/email directly on cemetery_records
       (no separate accounts table), so we search that instead.        */
    if ($ajaxAction === 'search_recipients') {
        $term = trim($_GET['term'] ?? '');
        $rows = [];
        try {
            if ($term !== '') {
                $db->query("SELECT cr.id AS account_id, cr.email,
                                   COALESCE(NULLIF(TRIM(cr.payer_name), ''), cr.email) AS name,
                                   cr.deceased_name, cr.record_code
                            FROM cemetery_records cr
                            WHERE cr.email IS NOT NULL AND cr.email <> ''
                              AND (cr.payer_name LIKE :t OR cr.email LIKE :t
                                   OR cr.deceased_name LIKE :t OR cr.record_code LIKE :t)
                            ORDER BY cr.record_code DESC LIMIT 25");
                $db->bind(':t', '%' . $term . '%');
            } else {
                $db->query("SELECT cr.id AS account_id, cr.email,
                                   COALESCE(NULLIF(TRIM(cr.payer_name), ''), cr.email) AS name,
                                   cr.deceased_name, cr.record_code
                            FROM cemetery_records cr
                            WHERE cr.email IS NOT NULL AND cr.email <> ''
                            ORDER BY cr.record_code DESC LIMIT 25");
            }
            $rows = $db->resultSet() ?: [];
        } catch (\Throwable $e) {
            jsonOut(false, 'Could not search recipients.');
        }
        jsonOut(true, '', ['recipients' => $rows]);
    }

    /* ── Load send history ─────────────────────────────────────────── */
    if ($ajaxAction === 'history') {
        $rows = [];
        try {
            $db->query("SELECT id, subject, mode, recipient_count, success_count, fail_count, sent_by, created_at
                        FROM email_logs ORDER BY created_at DESC LIMIT 30");
            $rows = $db->resultSet() ?: [];
        } catch (\Throwable $e) {}
        jsonOut(true, '', ['logs' => $rows]);
    }

    /* ── Load recipients for one past send ─────────────────────────── */
    if ($ajaxAction === 'history_detail') {
        $logId = (int)($_GET['log_id'] ?? 0);
        $rows = [];
        try {
            $db->query("SELECT email, name, status, error FROM email_log_recipients WHERE log_id = :id ORDER BY id ASC");
            $db->bind(':id', $logId);
            $rows = $db->resultSet() ?: [];
        } catch (\Throwable $e) {}
        jsonOut(true, '', ['recipients' => $rows]);
    }

    /* ── Send the email ──────────────────────────────────────────────
       mode = manual | recipients | broadcast                         */
    if ($ajaxAction === 'send_email') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonOut(false, 'Method not allowed.');

        $mode         = trim($_POST['mode'] ?? 'manual');
        $subject      = trim($_POST['subject'] ?? '');
        $bodyHtml     = $_POST['body'] ?? '';
        $manualEmails = trim($_POST['manual_emails'] ?? '');
        $recipientIds = json_decode($_POST['recipient_ids'] ?? '[]', true);

        if ($subject === '') jsonOut(false, 'Subject is required.');
        if (trim(strip_tags($bodyHtml)) === '') jsonOut(false, 'Message body cannot be empty.');

        $toList = []; // ['email' => ..., 'name' => ...]

        if ($mode === 'manual') {
            foreach (preg_split('/[,;\n]+/', $manualEmails) as $em) {
                $em = trim($em);
                if ($em !== '' && filter_var($em, FILTER_VALIDATE_EMAIL)) {
                    $toList[$em] = ['email' => $em, 'name' => $em];
                }
            }
        } elseif ($mode === 'recipients') {
            if (is_array($recipientIds) && count($recipientIds)) {
                foreach (array_map('intval', $recipientIds) as $i => $recId) {
                    if ($recId < 1) continue;
                    try {
                        $db->query("SELECT id, email, COALESCE(NULLIF(TRIM(payer_name), ''), email) AS name
                                    FROM cemetery_records WHERE id = :id LIMIT 1");
                        $db->bind(':id', $recId);
                        $acc = $db->single();
                        if ($acc && !empty($acc['email']) && filter_var($acc['email'], FILTER_VALIDATE_EMAIL)) {
                            $toList[$acc['email']] = ['email' => $acc['email'], 'name' => $acc['name'] ?? $acc['email']];
                        }
                    } catch (\Throwable $e) {}
                }
            }
        } elseif ($mode === 'broadcast') {
            try {
                $db->query("SELECT id, email, COALESCE(NULLIF(TRIM(payer_name), ''), email) AS name
                            FROM cemetery_records WHERE email IS NOT NULL AND email <> ''");
                foreach ($db->resultSet() ?: [] as $acc) {
                    if (filter_var($acc['email'], FILTER_VALIDATE_EMAIL)) {
                        $toList[$acc['email']] = ['email' => $acc['email'], 'name' => $acc['name'] ?? $acc['email']];
                    }
                }
            } catch (\Throwable $e) {}
        } else {
            jsonOut(false, 'Invalid send mode.');
        }

        $toList = array_values($toList);
        if (empty($toList)) jsonOut(false, 'No valid recipients found for this send.');

        // Cap a single broadcast so a typo can't blast thousands at once by accident.
        if (count($toList) > 500) jsonOut(false, 'Too many recipients in one send (limit 500). Narrow your selection.');

        $successCount = 0;
        $failCount    = 0;
        $perRecipient = [];

        foreach ($toList as $rcpt) {
            $personalized = str_replace(
                ['{{name}}', '{{email}}'],
                [$rcpt['name'], $rcpt['email']],
                $bodyHtml
            );
            $result = sendOneEmail($rcpt['email'], $rcpt['name'], $subject, $personalized);
            if ($result === true) {
                $successCount++;
                $perRecipient[] = ['email' => $rcpt['email'], 'name' => $rcpt['name'], 'status' => 'sent', 'error' => null];
            } else {
                $failCount++;
                $perRecipient[] = ['email' => $rcpt['email'], 'name' => $rcpt['name'], 'status' => 'failed', 'error' => (string)$result];
            }
        }

        $logId = null;
        try {
            $db->query("INSERT INTO email_logs (subject, body, mode, recipient_count, success_count, fail_count, sent_by, created_at)
                        VALUES (:subject, :body, :mode, :cnt, :sc, :fc, :by, NOW())");
            $db->bind(':subject', $subject);
            $db->bind(':body', $bodyHtml);
            $db->bind(':mode', $mode);
            $db->bind(':cnt', count($toList));
            $db->bind(':sc', $successCount);
            $db->bind(':fc', $failCount);
            $db->bind(':by', $sentBy);
            $db->execute();
            $logId = method_exists($db, 'lastInsertId') ? $db->lastInsertId() : null;
        } catch (\Throwable $e) {}

        if ($logId) {
            foreach ($perRecipient as $pr) {
                try {
                    $db->query("INSERT INTO email_log_recipients (log_id, email, name, status, error)
                                VALUES (:lid, :email, :name, :status, :error)");
                    $db->bind(':lid', $logId);
                    $db->bind(':email', $pr['email']);
                    $db->bind(':name', $pr['name']);
                    $db->bind(':status', $pr['status']);
                    $db->bind(':error', $pr['error']);
                    $db->execute();
                } catch (\Throwable $e) {}
            }
        }

        if ($successCount > 0) {
            jsonOut(true, "Sent to {$successCount} of " . count($toList) . " recipient(s)." .
                ($failCount > 0 ? " {$failCount} failed." : ''), [
                'success_count' => $successCount, 'fail_count' => $failCount, 'total' => count($toList),
            ]);
        } else {
            jsonOut(false, 'All sends failed. Check your mail server configuration.', [
                'success_count' => 0, 'fail_count' => $failCount, 'total' => count($toList),
            ]);
        }
    }

    jsonOut(false, 'Unknown action.');
}

/* ═══════════════════════════════════════════════════════════════════
   PAGE HEADER / SHELL
═══════════════════════════════════════════════════════════════════ */
$pageTitle       = 'Email Notifications';
$pageDescription = 'Compose and send email notifications to clients';

include_once __DIR__ . '/../templates/header.php';
?>

<div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
    <div>
        <h4 class="mb-0 fw-bold">Email Notifications</h4>
        <p class="text-muted mb-0" style="font-size:.82rem;">Compose and send an email to one client, a picked list, or everyone on file.</p>
    </div>
</div>

<div class="row g-4">
    <!-- ══ COMPOSE PANEL ══ -->
    <div class="col-lg-7">
        <div class="card border-0" style="border-radius:16px; box-shadow:0 1px 3px rgba(0,0,0,.06),0 4px 16px rgba(0,0,0,.05);">
            <div class="card-body p-4">

                <ul class="nav nav-pills mb-3" id="enModeTabs">
                    <li class="nav-item">
                        <button type="button" class="nav-link active" data-mode="manual" onclick="enSwitchMode('manual', this)">
                            <i class="bi bi-pencil-square me-1"></i> Type Address(es)
                        </button>
                    </li>
                    <li class="nav-item">
                        <button type="button" class="nav-link" data-mode="recipients" onclick="enSwitchMode('recipients', this)">
                            <i class="bi bi-people-fill me-1"></i> Pick Clients
                        </button>
                    </li>
                    <li class="nav-item">
                        <button type="button" class="nav-link" data-mode="broadcast" onclick="enSwitchMode('broadcast', this)">
                            <i class="bi bi-megaphone-fill me-1"></i> Broadcast to All
                        </button>
                    </li>
                </ul>

                <form id="enForm" onsubmit="return false;">

                    <!-- Manual mode -->
                    <div class="en-mode-panel" data-mode-panel="manual">
                        <label class="form-label fw-semibold">Recipient email(s)</label>
                        <textarea class="form-control" id="enManualEmails" rows="2" placeholder="one@example.com, another@example.com"></textarea>
                        <div class="form-text">Separate multiple addresses with a comma, semicolon, or new line.</div>
                    </div>

                    <!-- Recipients mode -->
                    <div class="en-mode-panel d-none" data-mode-panel="recipients">
                        <label class="form-label fw-semibold">Search clients</label>
                        <input type="text" class="form-control mb-2" id="enSearchInput" placeholder="Search by name, email, deceased name, or record code…">
                        <div id="enSearchResults" class="border rounded-3 p-2 mb-2" style="max-height:180px; overflow-y:auto; display:none;"></div>
                        <div id="enSelectedChips" class="d-flex flex-wrap gap-2"></div>
                    </div>

                    <!-- Broadcast mode -->
                    <div class="en-mode-panel d-none" data-mode-panel="broadcast">
                        <div class="alert alert-warning d-flex align-items-start gap-2 mb-0" style="font-size:.8rem;">
                            <i class="bi bi-exclamation-triangle-fill mt-1"></i>
                            <div>This sends to <strong>every account with an email on file</strong> (max 500 per send). Double-check the message before sending.</div>
                        </div>
                    </div>

                    <hr class="my-3">

                    <label class="form-label fw-semibold">Subject</label>
                    <input type="text" class="form-control mb-3" id="enSubject" placeholder="Subject line">

                    <label class="form-label fw-semibold">Message</label>
                    <textarea class="form-control mb-1" id="enBody" rows="9" placeholder="Write your message here. You can use {{name}} to personalize each email."></textarea>
                    <div class="form-text mb-3">Tip: <code>{{name}}</code> and <code>{{email}}</code> are replaced per recipient.</div>

                    <div class="d-flex justify-content-between align-items-center">
                        <span id="enRecipientCount" class="text-muted" style="font-size:.78rem;"></span>
                        <button type="button" class="btn btn-primary px-4" id="enSendBtn" onclick="enSend()">
                            <i class="bi bi-send-fill me-1"></i> Send Email
                        </button>
                    </div>

                    <div id="enFeedback" class="mt-3"></div>
                </form>
            </div>
        </div>
    </div>

    <!-- ══ HISTORY PANEL ══ -->
    <div class="col-lg-5">
        <div class="card border-0" style="border-radius:16px; box-shadow:0 1px 3px rgba(0,0,0,.06),0 4px 16px rgba(0,0,0,.05);">
            <div class="card-body p-4">
                <div class="d-flex align-items-center justify-content-between mb-3">
                    <h6 class="fw-bold mb-0"><i class="bi bi-clock-history me-1"></i> Send History</h6>
                    <button class="btn btn-sm btn-outline-secondary" onclick="enLoadHistory()"><i class="bi bi-arrow-clockwise"></i></button>
                </div>
                <div id="enHistoryList" style="max-height:520px; overflow-y:auto;">
                    <div class="text-muted text-center py-4" style="font-size:.8rem;">Loading…</div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- History detail modal -->
<div class="modal fade" id="enHistoryModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-scrollable">
        <div class="modal-content" style="border-radius:14px;">
            <div class="modal-header">
                <h6 class="modal-title fw-bold">Recipients</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="enHistoryModalBody"></div>
        </div>
    </div>
</div>

<style>
.en-chip {
    display: inline-flex; align-items: center; gap: 6px;
    background: #f0f9ff; border: 1px solid #bae6fd; color: #0369a1;
    font-size: .74rem; font-weight: 600; padding: 4px 6px 4px 10px;
    border-radius: 20px;
}
.en-chip button {
    border: none; background: none; color: #0369a1; line-height: 1;
    padding: 0 2px; cursor: pointer;
}
.en-search-row {
    padding: 7px 8px; border-radius: 8px; cursor: pointer; font-size: .78rem;
}
.en-search-row:hover { background: #f0f9ff; }
.en-hist-item {
    padding: 10px 10px; border-radius: 10px; border: 1px solid #f1f5f9;
    margin-bottom: 8px; cursor: pointer; transition: background .12s;
}
.en-hist-item:hover { background: #f8faff; }
#enModeTabs .nav-link { font-size: .78rem; font-weight: 600; color: #64748b; border-radius: 8px; }
#enModeTabs .nav-link.active { background: #0ea5e9; color: #fff; }
</style>

<script>
var enMode = 'manual';
var enSelectedRecipients = {}; // id -> {account_id, email, name, deceased_name, record_code}
var enSearchTimer = null;

function enSwitchMode(mode, btn) {
    enMode = mode;
    document.querySelectorAll('#enModeTabs .nav-link').forEach(function (b) { b.classList.remove('active'); });
    if (btn) btn.classList.add('active');
    document.querySelectorAll('.en-mode-panel').forEach(function (p) {
        p.classList.toggle('d-none', p.dataset.modePanel !== mode);
    });
    enUpdateRecipientCount();
}

function esc(s) {
    return String(s ?? '').replace(/[&<>"']/g, function (m) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m];
    });
}

document.getElementById('enSearchInput')?.addEventListener('input', function (e) {
    var term = e.target.value.trim();
    clearTimeout(enSearchTimer);
    enSearchTimer = setTimeout(function () { enSearchRecipients(term); }, 250);
});

function enSearchRecipients(term) {
    fetch('email_notifications.php?ajax=search_recipients&term=' + encodeURIComponent(term) + '&_=' + Date.now(), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
            var box = document.getElementById('enSearchResults');
            var rows = d.recipients || [];
            if (!rows.length) {
                box.style.display = 'block';
                box.innerHTML = '<div class="text-muted text-center py-2" style="font-size:.76rem;">No matches</div>';
                return;
            }
            box.style.display = 'block';
            box.innerHTML = rows.map(function (r) {
                var label = esc(r.name || r.email) + ' — ' + esc(r.email);
                var sub = r.deceased_name ? (esc(r.record_code || '') + ' · ' + esc(r.deceased_name)) : '';
                return '<div class="en-search-row" onclick=\'enPickRecipient(' + JSON.stringify(r).replace(/'/g, "&#39;") + ')\'>' +
                    '<strong>' + label + '</strong>' + (sub ? '<br><span class="text-muted">' + sub + '</span>' : '') +
                    '</div>';
            }).join('');
        }).catch(function () {});
}

function enPickRecipient(r) {
    if (!r.email) return;
    enSelectedRecipients[r.account_id || r.email] = r;
    enRenderChips();
    document.getElementById('enSearchResults').style.display = 'none';
    document.getElementById('enSearchInput').value = '';
}

function enRemoveRecipient(key) {
    delete enSelectedRecipients[key];
    enRenderChips();
}

function enRenderChips() {
    var wrap = document.getElementById('enSelectedChips');
    var keys = Object.keys(enSelectedRecipients);
    wrap.innerHTML = keys.map(function (k) {
        var r = enSelectedRecipients[k];
        return '<span class="en-chip">' + esc(r.name || r.email) +
            '<button type="button" onclick="enRemoveRecipient(\'' + k + '\')"><i class="bi bi-x-lg"></i></button></span>';
    }).join('');
    enUpdateRecipientCount();
}

function enUpdateRecipientCount() {
    var el = document.getElementById('enRecipientCount');
    if (enMode === 'manual') {
        var n = (document.getElementById('enManualEmails').value || '').split(/[,;\n]+/).map(s => s.trim()).filter(Boolean).length;
        el.textContent = n ? (n + ' address(es) entered') : '';
    } else if (enMode === 'recipients') {
        var c = Object.keys(enSelectedRecipients).length;
        el.textContent = c ? (c + ' client(s) selected') : 'No clients selected yet';
    } else {
        el.textContent = 'Sends to every client with an email on file';
    }
}
document.getElementById('enManualEmails')?.addEventListener('input', enUpdateRecipientCount);

function enSend() {
    var subject = document.getElementById('enSubject').value.trim();
    var body = document.getElementById('enBody').value;
    var feedback = document.getElementById('enFeedback');
    var btn = document.getElementById('enSendBtn');

    if (!subject) { enShowFeedback('Please enter a subject.', false); return; }
    if (!body.trim()) { enShowFeedback('Please write a message.', false); return; }

    var recipientIds = [];
    if (enMode === 'recipients') {
        recipientIds = Object.values(enSelectedRecipients).map(function (r) { return r.account_id; }).filter(Boolean);
        if (!recipientIds.length) { enShowFeedback('Pick at least one client.', false); return; }
    }
    if (enMode === 'broadcast') {
        if (!confirm('Send this email to ALL clients with an address on file?')) return;
    }

    var fd = new FormData();
    fd.append('mode', enMode);
    fd.append('subject', subject);
    fd.append('body', body.replace(/\n/g, '<br>'));
    fd.append('manual_emails', document.getElementById('enManualEmails').value || '');
    fd.append('recipient_ids', JSON.stringify(recipientIds));

    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Sending…';

    fetch('email_notifications.php?ajax=send_email', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
            enShowFeedback(d.message, d.success);
            if (d.success) {
                document.getElementById('enSubject').value = '';
                document.getElementById('enBody').value = '';
                document.getElementById('enManualEmails').value = '';
                enSelectedRecipients = {};
                enRenderChips();
                enLoadHistory();
            }
        })
        .catch(function () { enShowFeedback('Network error. Please try again.', false); })
        .finally(function () {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-send-fill me-1"></i> Send Email';
        });
}

function enShowFeedback(msg, ok) {
    var box = document.getElementById('enFeedback');
    box.innerHTML = '<div class="alert ' + (ok ? 'alert-success' : 'alert-danger') + ' mb-0" style="font-size:.8rem;">' + esc(msg) + '</div>';
}

function enLoadHistory() {
    var box = document.getElementById('enHistoryList');
    fetch('email_notifications.php?ajax=history&_=' + Date.now(), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
            var rows = d.logs || [];
            if (!rows.length) {
                box.innerHTML = '<div class="text-muted text-center py-4" style="font-size:.8rem;">No emails sent yet.</div>';
                return;
            }
            box.innerHTML = rows.map(function (r) {
                var badge = r.fail_count > 0
                    ? '<span class="badge bg-warning text-dark">' + r.success_count + '/' + r.recipient_count + ' sent</span>'
                    : '<span class="badge bg-success">' + r.recipient_count + ' sent</span>';
                return '<div class="en-hist-item" onclick="enShowHistoryDetail(' + r.id + ', ' + JSON.stringify(esc(r.subject)) + ')">' +
                    '<div class="d-flex justify-content-between align-items-start gap-2">' +
                        '<strong style="font-size:.82rem;">' + esc(r.subject) + '</strong>' + badge +
                    '</div>' +
                    '<div class="text-muted" style="font-size:.7rem; margin-top:3px;">' +
                        esc(r.mode) + ' · by ' + esc(r.sent_by || 'admin') + ' · ' + esc(r.created_at) +
                    '</div>' +
                '</div>';
            }).join('');
        })
        .catch(function () {
            box.innerHTML = '<div class="text-muted text-center py-4" style="font-size:.8rem;">Could not load history.</div>';
        });
}

function enShowHistoryDetail(logId, subject) {
    var modalBody = document.getElementById('enHistoryModalBody');
    modalBody.innerHTML = '<div class="text-center py-3"><span class="spinner-border spinner-border-sm"></span></div>';
    var modal = new bootstrap.Modal(document.getElementById('enHistoryModal'));
    modal.show();
    fetch('email_notifications.php?ajax=history_detail&log_id=' + logId + '&_=' + Date.now(), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
            var rows = d.recipients || [];
            if (!rows.length) {
                modalBody.innerHTML = '<div class="text-muted text-center py-3">No recipient detail found.</div>';
                return;
            }
            modalBody.innerHTML = '<table class="table table-sm"><thead><tr><th>Email</th><th>Status</th></tr></thead><tbody>' +
                rows.map(function (r) {
                    var statusBadge = r.status === 'sent'
                        ? '<span class="badge bg-success">Sent</span>'
                        : '<span class="badge bg-danger" title="' + esc(r.error || '') + '">Failed</span>';
                    return '<tr><td>' + esc(r.email) + '</td><td>' + statusBadge + '</td></tr>';
                }).join('') + '</tbody></table>';
        });
}

document.addEventListener('DOMContentLoaded', function () {
    enLoadHistory();
    enUpdateRecipientCount();
});
</script>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>