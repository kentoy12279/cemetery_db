<?php
/**
 * Staff User Guide
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';
require_once __DIR__ . '/../config/constants.php';

requireStaff();

$pageTitle = 'Staff User Guide';
?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<style>
.user-guide-hero {
    background: linear-gradient(135deg, #047857 0%, #10b981 50%, #6ee7b7 100%);
    border-radius: 20px;
    padding: 2rem;
    color: #fff;
    margin-bottom: 1.75rem;
}
.user-guide-hero h1 {
    font-size: 2rem;
    margin-bottom: 0.5rem;
}
.user-guide-card {
    border-radius: 18px;
    border: 1px solid #e2e8f0;
    box-shadow: 0 12px 34px rgba(15, 23, 42, 0.08);
    margin-bottom: 1.5rem;
}
.user-guide-card .card-body {
    padding: 1.6rem;
}
.user-guide-card h3 {
    margin-top: 0;
    margin-bottom: 0.8rem;
    font-weight: 700;
}
.user-guide-card ul {
    padding-left: 1.25rem;
}
.user-guide-card li {
    margin-bottom: 0.65rem;
}
.user-guide-note {
    background: #ecfdf5;
    border-left: 4px solid #10b981;
    padding: 1rem 1.1rem;
    border-radius: 12px;
    margin-top: 0.75rem;
}
</style>

<div class="container-fluid px-4">
    <div class="user-guide-hero">
        <h1>Staff Panel User Guide</h1>
        <p style="max-width: 760px; font-size: 1rem; opacity: .92;">
            This guide helps staff members use the Staff panel, monitor records, manage payment history, and follow the standard cemetery workflow.
        </p>
    </div>

    <div class="row g-4">
        <div class="col-xl-8">
            <div class="card user-guide-card">
                <div class="card-body">
                    <h3>Staff Core Workflow</h3>
                    <ul>
                        <li><strong>Dashboard</strong> shows current monitoring statuses, recent payments, and record performance.</li>
                        <li><strong>Records</strong> lets you view and search cemetery records, send reminders, and see record details.</li>
                        <li><strong>Payments History</strong> displays payment confirmation, due dates, and allows printing receipts.</li>
                        <li><strong>Columbarium Transfer</strong> provides visibility into transfer queue items and pending cases you may need to review.</li>
                        <li><strong>Reminders</strong> are used to notify clients about upcoming, overdue, or delinquent payment situations.</li>
                    </ul>
                </div>
            </div>

            <div class="card user-guide-card">
                <div class="card-body">
                    <h3>Staff Actions & Permissions</h3>
                    <ul>
                        <li>Staff can send payment reminders and manage records, but <strong>cannot</strong> approve staff accounts or modify audit logs.</li>
                        <li>Staff cannot directly flag records as delinquent or restore archived records from the transfer queue.</li>
                        <li>Use the <strong>Profile</strong> page to update your account details and the <strong>Change Password</strong> page when required.</li>
                        <li>Monitor payments and collections carefully; timely reminders reduce escalation to delinquent status.</li>
                    </ul>
                </div>
            </div>

            <div class="card user-guide-card">
                <div class="card-body">
                    <h3>Staff Best Practices</h3>
                    <ul>
                        <li>Review the records list each day to identify cases that require reminders or status follow-up.</li>
                        <li>When a payment is pending, confirm details and let admins know if additional verification is needed.</li>
                        <li>Refer to the Key Features section on this page when you need a quick reminder of your available actions.</li>
                        <li>Contact an administrator for access issues or if you need a task that is outside the staff role.</li>
                    </ul>
                </div>
            </div>
        </div>

        <div class="col-xl-4">
            <div class="card user-guide-card">
                <div class="card-body">
                    <h3>Quick Staff Links</h3>
                    <ul>
                        <li><strong>Dashboard</strong> &gt; Overview and alerts</li>
                        <li><strong>Records</strong> &gt; Search, view, and manage record details</li>
                        <li><strong>Payments History</strong> &gt; Track payment confirmations</li>
                        <li><strong>Columbarium Transfer</strong> &gt; Review transfer queue status</li>
                        <li><strong>Reminders</strong> &gt; Send client notices for payments</li>
                    </ul>
                </div>
            </div>

            <div class="card user-guide-card">
                <div class="card-body user-guide-note">
                    <strong>Note:</strong> This page is tailored for the Staff folder flow. The User Guide button in the top bar will always bring you back here while working in the staff panel.
                </div>
            </div>
        </div>
    </div>
</div>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>
