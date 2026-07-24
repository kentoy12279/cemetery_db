<?php
/**
 * Admin User Guide
 * Cemetery Records and Payment Management System
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';
require_once __DIR__ . '/../config/constants.php';

requireAdmin();

$pageTitle = 'Admin User Guide';
?>
<?php include __DIR__ . '/../templates/header.php'; ?>

<style>
.user-guide-hero {
    background: linear-gradient(135deg, #1d4ed8 0%, #2563eb 50%, #818cf8 100%);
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
    background: #e0f2fe;
    border-left: 4px solid #0284c7;
    padding: 1rem 1.1rem;
    border-radius: 12px;
    margin-top: 0.75rem;
}
</style>

<div class="container-fluid px-4">
    <div class="user-guide-hero">
        <h1>Admin Panel User Guide</h1>
        <p style="max-width: 760px; font-size: 1rem; opacity: .92;">
            Use this guide to navigate the Admin panel, manage cemetery records, verify payments, coordinate staff access,
            and keep the system aligned with LGU workflows and policies.
        </p>
    </div>

    <div class="row g-4">
        <div class="col-xl-8">
            <div class="card user-guide-card">
                <div class="card-body">
                    <h3>Admin Core Workflow</h3>
                    <ul>
                        <li><strong>Dashboard</strong> shows active collection metrics, pending payments, revenue charts, and upcoming deadlines.</li>
                        <li><strong>Records</strong> lets you add, edit, view, archive, and track client burials, payment status, and delinquent workflow.</li>
                        <li><strong>Verify Payments</strong> is where you confirm pending receipt uploads or payment entries before marking them as paid.</li>
                        <li><strong>Payments History</strong> gives complete audit access to confirmed and pending payments, including print receipt controls.</li>
                        <li><strong>Columbarium Transfer</strong> manages delinquent records ready for transfer review and archives the appropriate cases.</li>
                    </ul>
                </div>
            </div>

            <div class="card user-guide-card">
                <div class="card-body">
                    <h3>Administration & System Tools</h3>
                    <ul>
                        <li><strong>Staff Management</strong> lets you approve, activate, and maintain staff accounts and roles.</li>
                        <li><strong>Email Notifications</strong> and <strong>Reminders</strong> allow you to send automated communication for payments, renewals, and status updates.</li>
                        <li><strong>Analytics</strong> surfaces trends, yearly collection summaries, and performance reports for monitoring.</li>
                        <li><strong>Audit Logs</strong> tracks important activity so you can review who made changes and when.</li>
                        <li><strong>Backup</strong> is the place to create or download a copy of your system data in case recovery is needed.</li>
                        <li><strong>Settings</strong> keeps your system preferences, email sender options, and security defaults in one place.</li>
                    </ul>
                </div>
            </div>

            <div class="card user-guide-card">
                <div class="card-body">
                    <h3>Key Admin Features</h3>
                    <ul>
                        <li><strong>Role-Based Access:</strong> Admins have full control over both record operations and staff account management.</li>
                        <li><strong>LGU Workflow:</strong> The system tracks niche and annual payment deadlines, status changes, overdue warnings, and delinquent transfers.</li>
                        <li><strong>Audit-Friendly Review:</strong> Use the audit logs and notifications together to ensure the correct approvals and paperwork are captured.</li>
                        <li><strong>Data Management:</strong> Export records, backup data, and maintain archive history from the admin system pages.</li>
                        <li><strong>Help Button:</strong> The User Guide button in the top bar always takes you back to this page for quick reference.</li>
                    </ul>
                </div>
            </div>
        </div>

        <div class="col-xl-4">
            <div class="card user-guide-card">
                <div class="card-body">
                    <h3>Quick Admin Links</h3>
                    <ul>
                        <li><strong>Dashboard</strong> &gt; Overview and monitoring</li>
                        <li><strong>Records</strong> &gt; Add / view client records</li>
                        <li><strong>Verify Payments</strong> &gt; Confirm pending payments</li>
                        <li><strong>Staff Management</strong> &gt; Approve staff accounts</li>
                        <li><strong>Columbarium Transfer</strong> &gt; Manage delinquent transfers</li>
                    </ul>
                </div>
            </div>

            <div class="card user-guide-card">
                <div class="card-body">
                    <h3>Admin Best Practices</h3>
                    <ul>
                        <li>Verify pending payments promptly to keep records up to date.</li>
                        <li>Use the reminders page before payment deadlines to reduce delinquent cases.</li>
                        <li>Review staff access and activity through the audit logs every quarter.</li>
                        <li>Keep backups current after major system updates or monthly reporting.</li>
                    </ul>
                </div>
            </div>

            <div class="card user-guide-card">
                <div class="card-body user-guide-note">
                    <strong>Note:</strong> If you need a quick walkthrough, use the same User Guide button on any admin page.
                    The information here is specific to the Admin folder flow and reflects the pages available under the admin panel.
                </div>
            </div>
        </div>
    </div>
</div>

<?php include_once __DIR__ . '/../templates/footer.php'; ?>
