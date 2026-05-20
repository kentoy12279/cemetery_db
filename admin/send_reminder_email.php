<?php
/**
 * Send Reminder Email — AJAX Endpoint
 * Cemetery Records & Payment Management System
 *
 * Called by: admin/reminders.php → sendReminderEmail()
 * Method:    POST (JSON body)
 * Returns:   JSON { success: bool, message: string }
 *
 * Place this file at:  /cemetery_system/admin/send_reminder_email.php
 */

// ── Bootstrap ─────────────────────────────────────────────────────────────────
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/functions.php';

// ── Helpers ───────────────────────────────────────────────────────────────────
function jsonOut(bool $success, string $message, array $extra = []): void
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array_merge(['success' => $success, 'message' => $message], $extra));
    exit;
}

// ── Auth guard ────────────────────────────────────────────────────────────────
requireAdmin();

// ── Only accept POST ──────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonOut(false, 'Method not allowed.');
}

// ── Decode JSON body ──────────────────────────────────────────────────────────
$raw  = file_get_contents('php://input');
$data = json_decode($raw, true);

if (!is_array($data)) {
    jsonOut(false, 'Invalid request payload.');
}

// ── Extract & sanitize fields ─────────────────────────────────────────────────
$recordId  = isset($data['record_id'])  ? (int)$data['record_id']          : 0;
$emailTo   = isset($data['email_to'])   ? trim($data['email_to'])           : '';
$subject   = isset($data['subject'])    ? sanitize($data['subject'])        : '';
$noticeTxt = isset($data['message'])    ? $data['message']                  : ''; // keep HTML entities
$payer     = isset($data['payer'])      ? sanitize($data['payer'])          : 'Valued Client';
$deceased  = isset($data['deceased'])   ? sanitize($data['deceased'])       : '';
$urgency   = isset($data['urgency'])    ? sanitize($data['urgency'])        : '';
$totalBal  = isset($data['total_bal'])  ? sanitize((string)$data['total_bal']) : '0.00';
$dueDate   = isset($data['due_date'])   ? sanitize((string)$data['due_date'])  : '';
$penalty   = isset($data['penalty'])    ? sanitize((string)$data['penalty'])   : '';

// ── Validate ──────────────────────────────────────────────────────────────────
if ($recordId <= 0) {
    jsonOut(false, 'Invalid record ID.');
}

if (empty($emailTo) || !filter_var($emailTo, FILTER_VALIDATE_EMAIL)) {
    jsonOut(false, 'A valid email address is required.');
}

if (empty($subject)) {
    $subject = "Payment Reminder — Cemetery Records System";
}

// ── Verify record exists in DB ────────────────────────────────────────────────
global $db;
$db->query("SELECT id, payer_name, deceased_name, email FROM cemetery_records WHERE id = :id AND is_locked = 0 LIMIT 1");
$db->bind(':id', $recordId);
$record = $db->single();

if (!$record) {
    jsonOut(false, 'Record not found or is locked.');
}

// ── Build urgency badge (human-readable) ──────────────────────────────────────
$urgencyMap = [
    'pullout'      => ['label' => 'FOR PULL-OUT',     'color' => '#6b7280', 'bg' => '#f3f4f6'],
    'overdue'      => ['label' => 'OVERDUE',           'color' => '#dc2626', 'bg' => '#fef2f2'],
    'due_critical' => ['label' => 'DUE VERY SOON',    'color' => '#ea580c', 'bg' => '#fff7ed'],
    'due_soon'     => ['label' => 'DUE SOON',          'color' => '#d97706', 'bg' => '#fffbeb'],
    'niche_unpaid' => ['label' => 'NICHE BALANCE DUE', 'color' => '#1d4ed8', 'bg' => '#eff6ff'],
    'exhume_unpaid'=> ['label' => 'EXHUME FEE DUE',   'color' => '#7c3aed', 'bg' => '#f5f3ff'],
];
$urg       = $urgencyMap[$urgency] ?? ['label' => strtoupper($urgency), 'color' => '#374151', 'bg' => '#f9fafb'];
$urgLabel  = $urg['label'];
$urgColor  = $urg['color'];
$urgBg     = $urg['bg'];

// ── Format due-date for display ───────────────────────────────────────────────
$dueDateDisplay = '';
if (!empty($dueDate) && $dueDate !== 'null') {
    $ts = strtotime($dueDate);
    if ($ts) {
        $dueDateDisplay = date('F j, Y', $ts);
    }
}

// ── Format penalty & total ────────────────────────────────────────────────────
$penaltyDisplay = (!empty($penalty) && $penalty !== '0' && $penalty !== 'null')
    ? '₱' . number_format(floatval($penalty), 2)
    : '';

$totalDisplay = '₱' . number_format(floatval(preg_replace('/[^0-9.]/', '', $totalBal)), 2);

// ── Compose the HTML email body ───────────────────────────────────────────────
$siteName    = defined('SITE_NAME') ? SITE_NAME : 'Cemetery Records Management System';
$siteEmail   = defined('SITE_EMAIL') ? SITE_EMAIL : '';
$currentDate = date('F j, Y');

$penaltyRow = $penaltyDisplay
    ? "<tr>
         <td style='padding:6px 0;color:#c2410c;font-size:.85rem;'>⚠ Late Penalty (25%)</td>
         <td style='padding:6px 0;text-align:right;font-weight:700;color:#c2410c;font-size:.85rem;'>+{$penaltyDisplay}</td>
       </tr>"
    : '';

$dueDateRow = $dueDateDisplay
    ? "<tr>
         <td colspan='2' style='padding:4px 0;font-size:.75rem;color:#dc2626;font-weight:600;'>
           ⚠ Payment deadline: {$dueDateDisplay}
         </td>
       </tr>"
    : '';

$emailBody = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>{$subject}</title>
</head>
<body style="margin:0;padding:0;background:#f0f4f8;font-family:'Segoe UI',Arial,sans-serif;">

  <table width="100%" cellpadding="0" cellspacing="0" style="background:#f0f4f8;padding:32px 0;">
    <tr>
      <td align="center">
        <table width="600" cellpadding="0" cellspacing="0"
               style="background:#ffffff;border-radius:16px;overflow:hidden;
                      box-shadow:0 4px 24px rgba(13,27,42,.12);max-width:600px;width:100%;">

          <!-- Header -->
          <tr>
            <td style="background:linear-gradient(135deg,#0d1b2a 0%,#1b3a6e 50%,#0d2d4a 100%);
                        padding:32px 36px;text-align:center;">
              <div style="font-size:1.5rem;font-weight:800;color:#ffffff;letter-spacing:.03em;">
                ⚰ {$siteName}
              </div>
              <div style="margin-top:6px;font-size:.78rem;color:#93c5fd;letter-spacing:.1em;
                           text-transform:uppercase;">
                Official Payment Reminder Notice
              </div>
            </td>
          </tr>

          <!-- Urgency badge -->
          <tr>
            <td style="padding:0 36px;">
              <div style="margin-top:-1px;padding:10px 24px;text-align:center;
                           background:{$urgBg};border-bottom:3px solid {$urgColor};">
                <span style="font-size:.78rem;font-weight:800;letter-spacing:.12em;
                              color:{$urgColor};text-transform:uppercase;">
                  {$urgLabel}
                </span>
              </div>
            </td>
          </tr>

          <!-- Body -->
          <tr>
            <td style="padding:28px 36px;">

              <!-- Greeting -->
              <p style="font-size:1rem;color:#1c2536;font-weight:600;margin:0 0 8px;">
                Dear {$payer},
              </p>
              <p style="font-size:.88rem;color:#475569;line-height:1.7;margin:0 0 20px;">
                This is an official payment reminder from the <strong>LGU Cemetery Office</strong>.
                Please review the details below and settle your outstanding balance at your earliest convenience.
              </p>

              <!-- Record summary -->
              <table width="100%" cellpadding="0" cellspacing="0"
                     style="background:#f8fafc;border-radius:10px;padding:16px 20px;
                             margin-bottom:20px;border-left:4px solid {$urgColor};">
                <tr>
                  <td style="font-size:.7rem;font-weight:700;text-transform:uppercase;
                               letter-spacing:.08em;color:#64748b;padding-bottom:10px;"
                      colspan="2">
                    Record Details
                  </td>
                </tr>
                <tr>
                  <td style="padding:4px 0;color:#64748b;font-size:.82rem;width:45%;">Payer</td>
                  <td style="padding:4px 0;font-weight:700;color:#1c2536;font-size:.82rem;">{$payer}</td>
                </tr>
                <tr>
                  <td style="padding:4px 0;color:#64748b;font-size:.82rem;">Deceased</td>
                  <td style="padding:4px 0;font-weight:600;color:#1c2536;font-size:.82rem;">{$deceased}</td>
                </tr>
                <tr>
                  <td style="padding:4px 0;color:#64748b;font-size:.82rem;">Reminder Type</td>
                  <td style="padding:4px 0;font-weight:700;color:{$urgColor};font-size:.82rem;">{$urgLabel}</td>
                </tr>
              </table>

              <!-- Balance breakdown -->
              <table width="100%" cellpadding="0" cellspacing="0"
                     style="border:1.5px solid #e2e8f0;border-radius:10px;padding:16px 20px;
                             margin-bottom:20px;">
                <tr>
                  <td style="font-size:.7rem;font-weight:700;text-transform:uppercase;
                               letter-spacing:.08em;color:#64748b;padding-bottom:10px;"
                      colspan="2">
                    Outstanding Balance
                  </td>
                </tr>
                {$penaltyRow}
                <tr style="border-top:2px solid #dc2626;">
                  <td style="padding:10px 0 4px;font-weight:800;color:#1c2536;font-size:.95rem;">
                    TOTAL AMOUNT DUE
                  </td>
                  <td style="padding:10px 0 4px;text-align:right;font-weight:800;
                               color:#dc2626;font-size:1.05rem;">
                    {$totalDisplay}
                  </td>
                </tr>
                {$dueDateRow}
              </table>

              <!-- Official notice message -->
              <div style="background:#fff3cd;border-left:4px solid #d97706;border-radius:0 10px 10px 0;
                           padding:14px 18px;margin-bottom:24px;">
                <div style="font-size:.68rem;font-weight:700;text-transform:uppercase;
                              letter-spacing:.08em;color:#92400e;margin-bottom:6px;">
                  📋 Official Notice
                </div>
                <div style="font-size:.8rem;color:#78350f;line-height:1.65;">
                  {$noticeTxt}
                </div>
              </div>

              <!-- CTA -->
              <p style="font-size:.85rem;color:#475569;line-height:1.7;margin:0 0 24px;">
                Please visit the <strong>LGU Cemetery Office</strong> or contact us to settle your 
                account. Bring this notice when making payment.
              </p>

            </td>
          </tr>

          <!-- Footer -->
          <tr>
            <td style="background:#f8fafc;border-top:1px solid #e2e8f0;
                        padding:20px 36px;text-align:center;">
              <div style="font-size:.7rem;color:#94a3b8;line-height:1.8;">
                This is an automated official notice from the<br>
                <strong style="color:#1c2536;">{$siteName}</strong><br>
                {$currentDate} &nbsp;·&nbsp; Do not reply to this email.<br>
                {$siteEmail}
              </div>
            </td>
          </tr>

        </table>
      </td>
    </tr>
  </table>

</body>
</html>
HTML;

// ── Send the email ────────────────────────────────────────────────────────────
$sent = sendEmail($emailTo, $subject, $emailBody, true);

if ($sent) {
    // ── Log the reminder in audit_logs if the table exists ───────────────────
    try {
        $adminId   = $_SESSION['user_id'] ?? 0;
        $adminName = $_SESSION['name']    ?? 'System';
        $logMsg    = "Payment reminder email sent to {$emailTo} for record ID {$recordId} ({$deceased}). Type: {$urgLabel}.";

        $db->query("INSERT INTO audit_logs (user_id, user_name, action, details, created_at)
                    VALUES (:uid, :uname, 'SEND_REMINDER', :details, NOW())");
        $db->bind(':uid',     $adminId);
        $db->bind(':uname',   $adminName);
        $db->bind(':details', $logMsg);
        $db->execute();
    } catch (\Throwable $e) {
        // Audit log failure is non-fatal — silently continue
        error_log('Audit log insert failed: ' . $e->getMessage());
    }

    jsonOut(true, "Reminder email successfully sent to {$emailTo}.");
} else {
    jsonOut(false, 'Failed to send email. Please check SMTP settings in constants.php or server logs.');
}