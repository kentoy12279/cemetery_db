<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta http-equiv="X-UA-Compatible" content="IE=edge">
  <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
  <title>Add New Record – Cemetery Records Management System</title>

  <link href="https://cdnjs.cloudflare.com/ajax/libs/startbootstrap-sb-admin-2/4.1.4/css/sb-admin-2.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Nunito:wght@300;400;600;700;800&display=swap" rel="stylesheet">

  <style>
    body { font-family: 'Nunito', sans-serif; }

    /* ── Sidebar ── */
    .sidebar { background: linear-gradient(180deg,#1a2340 0%,#141c34 100%) !important; }
    .sidebar .nav-item .nav-link { color:#9baacf !important; padding:.72rem 1rem; border-radius:6px; margin:2px 8px; transition:all .2s; }
    .sidebar .nav-item .nav-link:hover { color:#fff !important; background:rgba(37,99,235,.3) !important; }
    .sidebar .nav-item.active .nav-link { color:#fff !important; background:rgba(37,99,235,.45) !important; font-weight:700; }
    .sidebar .nav-item .nav-link i { color:#7d94c4; }
    .sidebar .nav-item.active .nav-link i, .sidebar .nav-item .nav-link:hover i { color:#93c5fd; }
    .sidebar-brand { background:#111829 !important; padding:1rem 1.25rem !important; }
    .sidebar-brand .sidebar-brand-icon i { color:#60a5fa !important; font-size:1.4rem; }
    .sidebar-brand .sidebar-brand-text { font-size:.88rem; font-weight:800; color:#fff; line-height:1.2; }
    .sidebar-brand .sidebar-brand-text .sub { display:block; font-size:.68rem; font-weight:400; color:#9baacf; }
    .sidebar-divider { border-top:1px solid #2a3555 !important; margin:.4rem 1rem !important; }
    .sidebar-heading { color:#4b6097 !important; font-size:.62rem !important; font-weight:800 !important; letter-spacing:.13em !important; padding:.45rem 1.5rem .2rem !important; }

    /* ── Topbar ── */
    .topbar { height:60px !important; background:#fff !important; box-shadow:0 2px 8px rgba(0,0,0,.06) !important; }
    .topbar-divider { width:0; border-right:1px solid #e3e6f0; height:2rem; margin:auto .75rem; }
    .date-badge { font-size:.77rem; font-weight:600; color:#4b5563; background:#f1f5f9; border-radius:20px; padding:.28rem .85rem; display:flex; align-items:center; gap:.4rem; }

    /* ── Content ── */
    #content-wrapper { background:#f0f2f8 !important; }
    .container-fluid { padding:1.4rem !important; }
    .card { border:none !important; border-radius:12px !important; box-shadow:0 2px 12px rgba(26,35,64,.07) !important; }
    .card-header { background:#fff !important; border-bottom:1px solid #f1f5f9 !important; padding:.9rem 1.2rem !important; border-radius:12px 12px 0 0 !important; }

    /* ── Form sections ── */
    .form-section { background:#f8fafc; border-radius:10px; padding:1.3rem 1.4rem; margin-bottom:1.2rem; border-left:4px solid #2563eb; }
    .form-section.green { border-left-color:#16a34a; }
    .form-section.purple { border-left-color:#7c3aed; }
    .form-section.orange { border-left-color:#ea580c; }
    .form-section-title { font-size:.82rem; font-weight:800; text-transform:uppercase; letter-spacing:.07em; color:#1a2340; display:flex; align-items:center; gap:.5rem; margin-bottom:1rem; padding-bottom:.65rem; border-bottom:1px solid #e2e8f0; }
    .form-section-title i { font-size:.9rem; }
    .form-section.blue .form-section-title i { color:#2563eb; }
    .form-section.green .form-section-title i { color:#16a34a; }
    .form-section.purple .form-section-title i { color:#7c3aed; }
    .form-section.orange .form-section-title i { color:#ea580c; }

    /* ── Labels & inputs ── */
    .form-label { font-size:.8rem; font-weight:700; color:#374151; margin-bottom:.3rem; }
    .form-control, .form-select { font-size:.83rem; border-radius:8px !important; border:1.5px solid #e2e8f0; padding:.55rem .9rem; transition:border-color .2s,box-shadow .2s; }
    .form-control:focus, .form-select:focus { border-color:#2563eb; box-shadow:0 0 0 3px rgba(37,99,235,.12) !important; }
    .form-control[readonly] { background:#f1f5f9; color:#64748b; }
    .input-group-text { background:#f8fafc; border:1.5px solid #e2e8f0; border-right:none; border-radius:8px 0 0 8px !important; font-size:.83rem; font-weight:700; color:#374151; }
    .input-group .form-control { border-left:none; border-radius:0 8px 8px 0 !important; }
    .required-star { color:#dc2626; margin-left:2px; }
    .form-hint { font-size:.71rem; color:#64748b; margin-top:.25rem; }

    /* ── OR number validation states ── */
    .form-control.is-valid { border-color:#16a34a !important; }
    .form-control.is-invalid { border-color:#dc2626 !important; }
    .valid-feedback { font-size:.71rem; color:#16a34a; margin-top:.2rem; display:block; }
    .invalid-feedback { font-size:.71rem; color:#dc2626; margin-top:.2rem; display:block; }

    /* ── Payment summary preview ── */
    .payment-preview { border-radius:10px; padding:1.1rem 1.3rem; margin-top:1rem; display:none; border:1.5px solid #e2e8f0; transition:border-color .3s, background .3s; }
    .payment-preview.paid    { border-color:#16a34a; background:#f0fdf4; }
    .payment-preview.partial { border-color:#ca8a04; background:#fffbeb; }
    .payment-preview.unpaid  { border-color:#dc2626; background:#fff5f5; }
    .preview-title { font-size:.77rem; font-weight:800; text-transform:uppercase; letter-spacing:.07em; margin-bottom:.7rem; display:flex; align-items:center; gap:.4rem; }
    .preview-title.paid    { color:#15803d; }
    .preview-title.partial { color:#92400e; }
    .preview-title.unpaid  { color:#b91c1c; }
    .preview-row { display:flex; justify-content:space-between; padding:.25rem 0; font-size:.8rem; border-bottom:1px solid rgba(0,0,0,.05); }
    .preview-row:last-child { border-bottom:none; }
    .preview-label { color:#64748b; font-weight:600; }
    .preview-value { font-weight:700; color:#1e293b; }

    /* ── Staff notice ── */
    .staff-notice { background:linear-gradient(135deg,#dbeafe 0%,#eff6ff 100%); border:1px solid #93c5fd; border-radius:10px; padding:.7rem 1rem; font-size:.79rem; color:#1e40af; font-weight:600; display:flex; align-items:center; gap:.6rem; margin-bottom:1.2rem; }

    /* ── Page header ── */
    .page-header { display:flex; align-items:center; justify-content:space-between; margin-bottom:1.2rem; }
    .page-header-title { font-size:1.1rem; font-weight:800; color:#1a2340; margin:0; }
    .page-header-sub { font-size:.78rem; color:#64748b; margin:0; }

    /* ── Buttons ── */
    .btn { font-size:.83rem; font-weight:700; border-radius:8px; padding:.5rem 1.2rem; }
    .btn-primary { background:#2563eb; border-color:#2563eb; }
    .btn-primary:hover { background:#1d4ed8; border-color:#1d4ed8; }
    .btn-success { background:#16a34a; border-color:#16a34a; }
    .btn-success:hover { background:#15803d; border-color:#15803d; }
    .btn-secondary { background:#e2e8f0; border-color:#e2e8f0; color:#374151; }
    .btn-secondary:hover { background:#cbd5e1; color:#1e293b; border-color:#cbd5e1; }

    /* ── OR spinner ── */
    .or-spinner { display:none; width:16px; height:16px; border:2px solid #e2e8f0; border-top-color:#2563eb; border-radius:50%; animation:spin .6s linear infinite; margin-left:.5rem; }
    @keyframes spin { to { transform:rotate(360deg); } }
    .or-checking { display:flex; align-items:center; font-size:.71rem; color:#64748b; margin-top:.2rem; }

    /* ── Alert ── */
    .alert { border-radius:10px; font-size:.82rem; border:none; }
    .alert-danger { background:#fff5f5; color:#b91c1c; border-left:4px solid #dc2626; }
    .alert-success { background:#f0fdf4; color:#15803d; border-left:4px solid #16a34a; }
    .alert-info { background:#eff6ff; color:#1e40af; border-left:4px solid #2563eb; }
  </style>
</head>

<body id="page-top">
<div id="wrapper">

  <!-- ══════ SIDEBAR ══════ -->
  <ul class="navbar-nav sidebar sidebar-dark accordion" id="accordionSidebar">
    <a class="sidebar-brand d-flex align-items-center justify-content-center" href="dashboard.php">
      <div class="sidebar-brand-icon"><i class="fas fa-cross"></i></div>
      <div class="sidebar-brand-text mx-2">Cemetery System<span class="sub">Bayan ng Oton</span></div>
    </a>
    <hr class="sidebar-divider my-0">
    <li class="nav-item"><a class="nav-link" href="dashboard.php"><i class="fas fa-fw fa-tachometer-alt"></i><span>Dashboard</span></a></li>
    <hr class="sidebar-divider">
    <div class="sidebar-heading">Records</div>
    <li class="nav-item active"><a class="nav-link" href="view_records.php"><i class="fas fa-fw fa-folder-open"></i><span>View Records</span></a></li>
    <li class="nav-item active"><a class="nav-link" href="add_record.php"><i class="fas fa-fw fa-plus-circle"></i><span>Add New Record</span></a></li>
    <hr class="sidebar-divider">
    <div class="sidebar-heading">Payments</div>
    <li class="nav-item"><a class="nav-link" href="add_payment.php"><i class="fas fa-fw fa-plus-square"></i><span>Add Payment</span></a></li>
    <li class="nav-item"><a class="nav-link" href="payments_history.php"><i class="fas fa-fw fa-history"></i><span>Payment History</span></a></li>
    <hr class="sidebar-divider">
    <div class="sidebar-heading">Tools</div>
    <li class="nav-item"><a class="nav-link" href="staff_reports.php"><i class="fas fa-fw fa-chart-bar"></i><span>Reports</span></a></li>
    <li class="nav-item"><a class="nav-link" href="staff_reminders.php"><i class="fas fa-fw fa-bell"></i><span>Reminders</span></a></li>
    <hr class="sidebar-divider">
    <div class="sidebar-heading">Account</div>
    <li class="nav-item"><a class="nav-link" href="profile.php"><i class="fas fa-fw fa-user"></i><span>Profile</span></a></li>
    <li class="nav-item"><a class="nav-link" href="logout.php"><i class="fas fa-fw fa-sign-out-alt"></i><span>Logout</span></a></li>
    <hr class="sidebar-divider d-none d-md-block">
  </ul>

  <!-- Content Wrapper -->
  <div id="content-wrapper" class="d-flex flex-column">
    <div id="content">

      <!-- ══════ TOPBAR ══════ -->
      <nav class="navbar navbar-expand topbar mb-0 static-top" style="background:#fff;height:60px;box-shadow:0 2px 8px rgba(0,0,0,.06);">
        <div class="container-fluid px-4">
          <button id="sidebarToggleTop" class="btn btn-link d-md-none rounded-circle mr-3"><i class="fa fa-bars" style="color:#6b7280;"></i></button>
          <span style="font-size:.88rem;font-weight:800;color:#1a2340;">Cemetery Records Management System</span>
          <ul class="navbar-nav ml-auto align-items-center">
            <li class="nav-item d-none d-sm-flex align-items-center mr-2">
              <span class="date-badge"><i class="fas fa-calendar-alt"></i><span id="currentDate"></span></span>
            </li>
            <div class="topbar-divider d-none d-sm-block"></div>
            <li class="nav-item dropdown no-arrow">
              <a class="nav-link dropdown-toggle d-flex align-items-center" href="#" role="button" data-toggle="dropdown" style="color:#374151;">
                <span class="mr-2 d-none d-lg-inline" style="font-size:.82rem;font-weight:700;">Staff Member</span>
                <span class="badge mr-2" style="background:#2563eb;color:#fff;font-size:.65rem;padding:.28em .6em;border-radius:6px;">Staff</span>
                <div style="width:34px;height:34px;border-radius:50%;background:#eff6ff;display:flex;align-items:center;justify-content:center;"><i class="fas fa-user-circle" style="color:#2563eb;font-size:1.25rem;"></i></div>
              </a>
              <div class="dropdown-menu dropdown-menu-right shadow" style="border-radius:10px;border:none;box-shadow:0 8px 30px rgba(0,0,0,.12)!important;min-width:200px;">
                <div style="padding:.7rem 1rem 0;font-size:.7rem;color:#64748b;font-weight:600;">Logged in as:</div>
                <div style="padding:0 1rem .5rem;font-size:.8rem;font-weight:700;color:#1e293b;">staff@lgu.gov.ph</div>
                <div class="dropdown-divider"></div>
                <a class="dropdown-item" href="profile.php" style="font-size:.81rem;"><i class="fas fa-user fa-fw mr-2 text-primary"></i>Profile</a>
                <div class="dropdown-divider"></div>
                <a class="dropdown-item" href="logout.php" style="font-size:.81rem;color:#dc2626;"><i class="fas fa-sign-out-alt fa-fw mr-2"></i>Logout</a>
              </div>
            </li>
          </ul>
        </div>
      </nav>

      <!-- ══════ PAGE CONTENT ══════ -->
      <div class="container-fluid">

        <!-- Staff notice -->
        <div class="staff-notice">
          <i class="fas fa-info-circle"></i>
          <span>You are adding a new burial record. All fields marked with <span style="color:#dc2626;">*</span> are required. Payment information is optional at this stage.</span>
        </div>

        <!-- Page header -->
        <div class="page-header">
          <div>
            <p class="page-header-title"><i class="fas fa-plus-circle text-primary mr-2"></i>Add New Cemetery Record</p>
            <p class="page-header-sub">Create a new burial record with optional initial payment information</p>
          </div>
          <a href="view_records.php" class="btn btn-secondary"><i class="fas fa-arrow-left mr-2"></i>Back to Records</a>
        </div>

        <!-- Alert placeholder -->
        <div id="formAlert" style="display:none;" class="alert alert-danger mb-3">
          <i class="fas fa-exclamation-circle mr-2"></i><span id="formAlertMsg"></span>
        </div>

        <form id="recordForm" action="add_record.php" method="POST" onsubmit="return confirmSubmission()">

          <!-- ── Section 1: Deceased Information ── -->
          <div class="form-section blue">
            <div class="form-section-title" style="color:#1a2340;">
              <i class="fas fa-cross" style="color:#2563eb;"></i> Deceased Information
            </div>
            <div class="row">
              <div class="col-md-6 mb-3">
                <label class="form-label">Name of Deceased <span class="required-star">*</span></label>
                <input type="text" class="form-control" id="deceased_name" name="deceased_name" required
                       placeholder="Full name of the deceased">
              </div>
              <div class="col-md-6 mb-3">
                <label class="form-label">Funeral Date (San o gn lubong) <span class="required-star">*</span></label>
                <input type="date" class="form-control" id="date_of_burial" name="date_of_burial" required>
              </div>
              <div class="col-md-6 mb-3">
                <label class="form-label">Funeral Time</label>
                <input type="time" class="form-control" id="funeral_time" name="funeral_time">
                <div class="form-hint"><i class="fas fa-info-circle mr-1"></i>Optional – enter the scheduled funeral time</div>
              </div>
            </div>
          </div>

          <!-- ── Section 2: Lot Information ── -->
          <div class="form-section green">
            <div class="form-section-title">
              <i class="fas fa-map-marker-alt" style="color:#16a34a;"></i> Lot Information
            </div>
            <div class="row">
              <div class="col-md-6 mb-3">
                <label class="form-label">Lot Number <span class="required-star">*</span></label>
                <input type="text" class="form-control" id="lot_number" name="lot_number" required
                       placeholder="e.g., LOT-042">
              </div>
              <div class="col-md-6 mb-3">
                <label class="form-label">Block Number</label>
                <input type="text" class="form-control" id="block_number" name="block_number"
                       placeholder="e.g., Block A">
              </div>
              <div class="col-12 mb-3">
                <label class="form-label">Address / Location Notes</label>
                <textarea class="form-control" id="address" name="address" rows="2"
                          placeholder="Additional location details..."></textarea>
              </div>
            </div>
          </div>

          <!-- ── Section 3: Payer Information ── -->
          <div class="form-section purple">
            <div class="form-section-title">
              <i class="fas fa-user-tie" style="color:#7c3aed;"></i> Payer / Contact Information
            </div>
            <div class="row">
              <div class="col-md-6 mb-3">
                <label class="form-label">Payer Name <span class="required-star">*</span></label>
                <input type="text" class="form-control" id="payer_name" name="payer_name" required
                       list="payerList" placeholder="Name of the responsible payer">
                <datalist id="payerList">
                  <!-- Populated by autocomplete in production -->
                </datalist>
                <div class="form-hint"><i class="fas fa-info-circle mr-1"></i>Start typing to search existing payer names</div>
              </div>
              <div class="col-md-6 mb-3">
                <label class="form-label">Contact Number</label>
                <input type="text" class="form-control" id="payer_contact" name="payer_contact"
                       placeholder="e.g., 09xx-xxx-xxxx">
              </div>
              <div class="col-md-6 mb-3">
                <label class="form-label">Email Address</label>
                <input type="email" class="form-control" id="payer_email" name="payer_email"
                       placeholder="optional@email.com">
              </div>
            </div>
          </div>

          <!-- ── Section 4: Payment Information ── -->
          <div class="form-section orange">
            <div class="form-section-title">
              <i class="fas fa-receipt" style="color:#ea580c;"></i> Payment Information
              <span style="font-size:.68rem;color:#64748b;font-weight:500;margin-left:.5rem;">(Optional – can be added later)</span>
            </div>
            <div class="row">
              <div class="col-md-6 mb-3">
                <label class="form-label">OR Number</label>
                <div style="position:relative;">
                  <input type="text" class="form-control" id="or_number" name="or_number"
                         placeholder="e.g., OR-202603-00001" autocomplete="off">
                  <div class="or-checking" id="orChecking" style="display:none;">
                    <div class="or-spinner" id="orSpinner" style="display:inline-block;"></div>
                    <span style="margin-left:.4rem;">Checking availability…</span>
                  </div>
                  <div class="valid-feedback" id="orValid" style="display:none;"><i class="fas fa-check-circle mr-1"></i>OR Number is available</div>
                  <div class="invalid-feedback" id="orInvalid" style="display:none;"></div>
                </div>
                <div class="form-hint">Must be unique. System will warn you of duplicates.</div>
              </div>

              <div class="col-md-6 mb-3">
                <label class="form-label">Total Amount to Pay</label>
                <div class="input-group">
                  <span class="input-group-text">₱</span>
                  <input type="number" class="form-control" id="payment_amount" name="payment_amount"
                         step="0.01" min="0" placeholder="0.00" oninput="updatePreview()">
                </div>
                <div class="form-hint">Annual maintenance fee: ₱500.00</div>
              </div>

              <div class="col-md-6 mb-3">
                <label class="form-label">Payment Date</label>
                <input type="date" class="form-control" id="payment_date" name="payment_date"
                       onchange="updateDueDate(); updatePreview();">
              </div>

              <div class="col-md-6 mb-3">
                <label class="form-label">Coverage Year / Valid Until</label>
                <input type="number" class="form-control" id="coverage_year" name="coverage_year"
                       min="2000" max="2100" oninput="updatePreview()">
              </div>

              <div class="col-md-6 mb-3">
                <label class="form-label">Due Date <span style="font-size:.68rem;color:#64748b;">(Auto-calculated)</span></label>
                <input type="text" class="form-control" id="due_date_display" readonly placeholder="Set payment date first">
                <input type="hidden" id="due_date" name="due_date">
                <div class="form-hint">1 year from payment date</div>
              </div>

              <div class="col-md-6 mb-3">
                <label class="form-label">Payment Status</label>
                <select class="form-select" id="payment_status" name="payment_status" onchange="updatePreview()">
                  <option value="unpaid" selected>Unpaid</option>
                  <option value="partial">Partial</option>
                  <option value="paid">Paid</option>
                </select>
                <div class="form-hint"><i class="fas fa-exclamation-triangle mr-1" style="color:#ea580c;"></i>"Paid" status will auto-lock this record</div>
              </div>

              <div class="col-md-6 mb-3">
                <label class="form-label">Last Payment Update</label>
                <input type="text" class="form-control" id="last_payment_update" readonly>
                <div class="form-hint">Auto-generated timestamp</div>
              </div>

              <div class="col-12 mb-3">
                <label class="form-label">Remarks / Notes</label>
                <textarea class="form-control" id="remarks" name="remarks" rows="2"
                          placeholder="Any additional notes about this record or payment…"></textarea>
              </div>
            </div>

            <!-- Payment Preview -->
            <div class="payment-preview" id="paymentPreview">
              <div class="preview-title" id="previewTitle"><i class="fas fa-receipt"></i> Payment Summary Preview</div>
              <div class="preview-row"><span class="preview-label">OR Number</span><span class="preview-value" id="previewOR">—</span></div>
              <div class="preview-row"><span class="preview-label">Amount</span><span class="preview-value" id="previewAmount">—</span></div>
              <div class="preview-row"><span class="preview-label">Payment Date</span><span class="preview-value" id="previewDate">—</span></div>
              <div class="preview-row"><span class="preview-label">Coverage Year</span><span class="preview-value" id="previewYear">—</span></div>
              <div class="preview-row"><span class="preview-label">Status</span><span class="preview-value" id="previewStatus">—</span></div>
            </div>
          </div>

          <!-- Actions -->
          <div class="d-flex justify-content-end" style="gap:.7rem;margin-top:.5rem;">
            <a href="view_records.php" class="btn btn-secondary"><i class="fas fa-times mr-2"></i>Cancel</a>
            <button type="submit" class="btn btn-primary" id="submitBtn">
              <i class="fas fa-save mr-2"></i>Create Record
            </button>
          </div>

        </form>
      </div>
      <!-- ══════ END PAGE CONTENT ══════ -->
    </div>

    <footer class="sticky-footer bg-white">
      <div class="container my-auto">
        <div class="copyright text-center my-auto" style="font-size:.74rem;color:#94a3b8;">
          Cemetery Records &amp; Payment Management System &copy; 2025 &mdash; Municipality of Oton, Iloilo
        </div>
      </div>
    </footer>
  </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/jquery/3.6.0/jquery.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/4.6.2/js/bootstrap.bundle.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/startbootstrap-sb-admin-2/4.1.4/js/sb-admin-2.min.js"></script>

<script>
  // ── Live date ─────────────────────────────────────────
  const months = ['January','February','March','April','May','June','July','August','September','October','November','December'];
  const now = new Date();
  document.getElementById('currentDate').textContent = months[now.getMonth()] + ' ' + now.getDate() + ', ' + now.getFullYear();

  // ── Set default values ────────────────────────────────
  document.getElementById('last_payment_update').value = now.toLocaleDateString('en-US', {year:'numeric',month:'long',day:'numeric',hour:'numeric',minute:'2-digit'});
  document.getElementById('coverage_year').value = now.getFullYear();
  // Default payment date to today
  document.getElementById('payment_date').value = now.toISOString().split('T')[0];
  updateDueDate();

  // ── Due date auto-calculate ───────────────────────────
  function updateDueDate() {
    const paymentDate = document.getElementById('payment_date').value;
    const dueDateDisplay = document.getElementById('due_date_display');
    const dueDateHidden = document.getElementById('due_date');
    if (paymentDate) {
      const due = new Date(paymentDate);
      due.setFullYear(due.getFullYear() + 1);
      dueDateDisplay.value = due.toLocaleDateString('en-US', {year:'numeric',month:'long',day:'numeric'});
      dueDateHidden.value = due.toISOString().split('T')[0];
    }
  }

  // ── Payment preview ───────────────────────────────────
  function updatePreview() {
    const or     = document.getElementById('or_number').value.trim();
    const amount = parseFloat(document.getElementById('payment_amount').value) || 0;
    const date   = document.getElementById('payment_date').value;
    const year   = document.getElementById('coverage_year').value;
    const status = document.getElementById('payment_status').value;
    const preview = document.getElementById('paymentPreview');

    if (!or && amount === 0 && !date) {
      preview.style.display = 'none';
      return;
    }

    // Determine auto-status based on amount
    let displayStatus = status;
    let cls = 'unpaid';
    if (amount >= 500) { displayStatus = 'Paid ✓'; cls = 'paid'; }
    else if (amount > 0) { displayStatus = 'Partial'; cls = 'partial'; }
    else { displayStatus = 'Unpaid'; cls = 'unpaid'; }

    preview.className = 'payment-preview ' + cls;
    preview.style.display = 'block';

    const titleEl = document.getElementById('previewTitle');
    titleEl.className = 'preview-title ' + cls;

    document.getElementById('previewOR').textContent     = or || '(auto-generated)';
    document.getElementById('previewAmount').textContent = amount ? '₱' + amount.toFixed(2) : '—';
    document.getElementById('previewDate').textContent   = date ? new Date(date + 'T00:00:00').toLocaleDateString('en-US',{year:'numeric',month:'long',day:'numeric'}) : '—';
    document.getElementById('previewYear').textContent   = year || '—';
    document.getElementById('previewStatus').textContent = displayStatus;
  }

  // ── OR Number real-time validation ───────────────────
  let orTimer = null;
  document.getElementById('or_number').addEventListener('input', function() {
    const val = this.value.trim();
    const orValid = document.getElementById('orValid');
    const orInvalid = document.getElementById('orInvalid');
    const orChecking = document.getElementById('orChecking');

    orValid.style.display = 'none';
    orInvalid.style.display = 'none';
    orChecking.style.display = 'none';
    this.classList.remove('is-valid','is-invalid');

    if (val.length < 3) { updatePreview(); return; }

    clearTimeout(orTimer);
    orTimer = setTimeout(() => {
      orChecking.style.display = 'flex';
      // Simulate AJAX check (in production: POST to add_record.php?action=validate_or)
      setTimeout(() => {
        orChecking.style.display = 'none';
        // Demo: flag if starts with "TAKEN"
        if (val.toUpperCase().startsWith('TAKEN')) {
          this.classList.add('is-invalid');
          orInvalid.textContent = 'OR Number already exists. Please use a unique OR Number.';
          orInvalid.style.display = 'block';
        } else {
          this.classList.add('is-valid');
          orValid.style.display = 'block';
        }
        updatePreview();
      }, 600);
    }, 500);
  });

  // Also update preview on OR blur
  document.getElementById('or_number').addEventListener('blur', updatePreview);

  // ── Form confirmation ─────────────────────────────────
  function confirmSubmission() {
    const deceased = document.getElementById('deceased_name').value.trim();
    const burial   = document.getElementById('date_of_burial').value;
    const lot      = document.getElementById('lot_number').value.trim();
    const payer    = document.getElementById('payer_name').value.trim();
    const alertEl  = document.getElementById('formAlert');
    const alertMsg = document.getElementById('formAlertMsg');

    if (!deceased || !burial || !lot || !payer) {
      alertMsg.textContent = 'Please fill in all required fields: Deceased Name, Funeral Date, Lot Number, and Payer Name.';
      alertEl.style.display = 'block';
      window.scrollTo({top:0, behavior:'smooth'});
      return false;
    }
    alertEl.style.display = 'none';

    const or     = document.getElementById('or_number').value.trim();
    const amount = document.getElementById('payment_amount').value;
    const date   = document.getElementById('payment_date').value;
    const status = document.getElementById('payment_status').value;

    let msg = 'Are you sure you want to create this record?';
    if (or && amount && date) {
      msg += '\n\nPayment Details:';
      msg += '\n• OR Number: ' + or;
      msg += '\n• Amount: ₱' + parseFloat(amount).toFixed(2);
      msg += '\n• Date: ' + date;
      msg += '\n• Status: ' + status;
      if (status === 'paid') {
        msg += '\n\n⚠ WARNING: Selecting "Paid" will AUTO-LOCK this record!';
      }
    }
    return confirm(msg);
  }
</script>
</body>
</html>