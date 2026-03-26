<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta http-equiv="X-UA-Compatible" content="IE=edge">
  <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
  <title>Add Payment – Cemetery Records Management System</title>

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
    .card-header.bg-primary { background:linear-gradient(135deg,#2563eb,#1d4ed8) !important; border-bottom:none !important; }
    .card-header.bg-success { background:linear-gradient(135deg,#16a34a,#15803d) !important; border-bottom:none !important; }

    /* ── Page header ── */
    .page-header { display:flex; align-items:center; justify-content:space-between; margin-bottom:1.2rem; }
    .page-header-title { font-size:1.1rem; font-weight:800; color:#1a2340; margin:0; }
    .page-header-sub { font-size:.78rem; color:#64748b; margin:0; }

    /* ── Record info card ── */
    .record-info-card { background:linear-gradient(135deg,#f8fafc 0%,#f1f5f9 100%); border-radius:12px; padding:1.2rem 1.4rem; margin-bottom:1.2rem; border:1.5px solid #e2e8f0; }
    .record-info-card .card-label { font-size:.68rem; font-weight:800; text-transform:uppercase; letter-spacing:.08em; color:#2563eb; margin-bottom:.7rem; display:flex; align-items:center; gap:.4rem; }
    .info-row { display:flex; justify-content:space-between; padding:.3rem 0; border-bottom:1px solid #f1f5f9; font-size:.82rem; }
    .info-row:last-child { border-bottom:none; }
    .info-label { color:#64748b; font-weight:600; }
    .info-value { font-weight:700; color:#1e293b; }
    .info-value.balance-has { color:#dc2626; }
    .info-value.balance-zero { color:#16a34a; }

    /* ── Status pill ── */
    .status-pill { display:inline-flex; align-items:center; gap:.3rem; padding:.2rem .7rem; border-radius:20px; font-size:.72rem; font-weight:700; }
    .status-pill.paid    { background:#dcfce7; color:#15803d; }
    .status-pill.partial { background:#fef3c7; color:#92400e; }
    .status-pill.unpaid  { background:#fee2e2; color:#b91c1c; }

    /* ── Form ── */
    .form-label { font-size:.8rem; font-weight:700; color:#374151; margin-bottom:.3rem; }
    .form-control, .form-select { font-size:.83rem; border-radius:8px !important; border:1.5px solid #e2e8f0; padding:.55rem .9rem; transition:border-color .2s,box-shadow .2s; }
    .form-control:focus, .form-select:focus { border-color:#2563eb; box-shadow:0 0 0 3px rgba(37,99,235,.12) !important; }
    .input-group-text { background:#f8fafc; border:1.5px solid #e2e8f0; border-right:none; border-radius:8px 0 0 8px !important; font-size:.83rem; font-weight:700; color:#374151; }
    .input-group .form-control { border-left:none; border-radius:0 8px 8px 0 !important; }
    .form-hint { font-size:.71rem; color:#64748b; margin-top:.25rem; }

    /* ── Calculation preview ── */
    .calc-card { border-radius:12px; overflow:hidden; margin-bottom:1.2rem; box-shadow:0 2px 12px rgba(26,35,64,.07); }
    .calc-card .calc-header { background:linear-gradient(135deg,#2563eb,#1d4ed8); color:#fff; padding:.85rem 1.2rem; font-size:.82rem; font-weight:800; display:flex; align-items:center; gap:.5rem; }
    .calc-card .calc-body { background:#fff; padding:1.2rem; }
    .calc-col { text-align:center; padding:.8rem; border-right:1px solid #f1f5f9; }
    .calc-col:last-child { border-right:none; }
    .calc-col-label { font-size:.68rem; font-weight:700; text-transform:uppercase; letter-spacing:.07em; color:#64748b; margin-bottom:.35rem; }
    .calc-col-value { font-size:1.3rem; font-weight:800; }
    .calc-col-value.green  { color:#16a34a; }
    .calc-col-value.blue   { color:#2563eb; }
    .calc-col-value.cyan   { color:#0891b2; }
    .calc-col-value.orange { color:#ea580c; }
    .calc-divider { border-top:1px solid #f1f5f9; margin:.8rem 0; }

    /* ── Status preview box ── */
    .status-preview { border-radius:10px; padding:1rem 1.2rem; text-align:center; background:#f8fafc; border:1.5px solid #e2e8f0; transition:all .3s; }
    .status-preview.paid    { background:#f0fdf4; border-color:#16a34a; }
    .status-preview.partial { background:#fffbeb; border-color:#ca8a04; }
    .status-preview.unpaid  { background:#fff5f5; border-color:#dc2626; }
    .status-preview-label { font-size:.68rem; font-weight:700; text-transform:uppercase; letter-spacing:.08em; color:#64748b; margin-bottom:.4rem; }
    .status-preview-value { font-size:1.15rem; font-weight:800; }
    .status-preview-value.paid    { color:#16a34a; }
    .status-preview-value.partial { color:#ca8a04; }
    .status-preview-value.unpaid  { color:#dc2626; }
    .status-preview-sub { font-size:.74rem; color:#64748b; margin-top:.3rem; }

    /* ── Locked warning ── */
    .locked-banner { background:#fff5f5; border:1.5px solid #fca5a5; border-radius:10px; padding:1rem 1.2rem; display:flex; align-items:center; gap:.8rem; color:#b91c1c; font-size:.83rem; font-weight:700; }
    .locked-banner i { font-size:1.4rem; flex-shrink:0; }

    /* ── Alerts ── */
    .alert { border-radius:10px; font-size:.82rem; border:none; }
    .alert-danger  { background:#fff5f5; color:#b91c1c; border-left:4px solid #dc2626; }
    .alert-success { background:#f0fdf4; color:#15803d; border-left:4px solid #16a34a; }
    .alert-info    { background:#eff6ff; color:#1e40af; border-left:4px solid #2563eb; }
    .alert-warning { background:#fffbeb; color:#92400e; border-left:4px solid #ca8a04; }

    /* ── Staff notice ── */
    .staff-notice { background:linear-gradient(135deg,#dbeafe 0%,#eff6ff 100%); border:1px solid #93c5fd; border-radius:10px; padding:.7rem 1rem; font-size:.79rem; color:#1e40af; font-weight:600; display:flex; align-items:center; gap:.6rem; margin-bottom:1.2rem; }

    /* ── Buttons ── */
    .btn { font-size:.83rem; font-weight:700; border-radius:8px; padding:.5rem 1.2rem; }
    .btn-primary { background:#2563eb; border-color:#2563eb; }
    .btn-primary:hover { background:#1d4ed8; border-color:#1d4ed8; }
    .btn-success { background:#16a34a; border-color:#16a34a; }
    .btn-success:hover { background:#15803d; border-color:#15803d; }
    .btn-secondary { background:#e2e8f0; border-color:#e2e8f0; color:#374151; }
    .btn-secondary:hover { background:#cbd5e1; color:#1e293b; border-color:#cbd5e1; }
    .btn-lg { padding:.7rem 1.8rem; font-size:.9rem; }

    /* ── Search ── */
    .search-dropdown { position:absolute; top:100%; left:0; right:0; z-index:100; background:#fff; border-radius:0 0 10px 10px; box-shadow:0 8px 24px rgba(0,0,0,.12); border:1.5px solid #e2e8f0; border-top:none; max-height:240px; overflow-y:auto; display:none; }
    .search-item { padding:.65rem 1rem; font-size:.82rem; cursor:pointer; border-bottom:1px solid #f8fafc; transition:background .15s; }
    .search-item:last-child { border-bottom:none; }
    .search-item:hover { background:#eff6ff; }
    .search-item-name { font-weight:700; color:#1e293b; }
    .search-item-meta { font-size:.73rem; color:#64748b; margin-top:1px; }
    .search-wrapper { position:relative; }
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
    <li class="nav-item"><a class="nav-link" href="view_records.php"><i class="fas fa-fw fa-folder-open"></i><span>View Records</span></a></li>
    <li class="nav-item"><a class="nav-link" href="add_record.php"><i class="fas fa-fw fa-plus-circle"></i><span>Add New Record</span></a></li>
    <hr class="sidebar-divider">
    <div class="sidebar-heading">Payments</div>
    <li class="nav-item active"><a class="nav-link" href="add_payment.php"><i class="fas fa-fw fa-plus-square"></i><span>Add Payment</span></a></li>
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
          <span>Search for a client record below, verify their balance, then enter the payment details. Payments on locked or fully-paid records cannot be processed.</span>
        </div>

        <!-- Page header -->
        <div class="page-header">
          <div>
            <p class="page-header-title"><i class="fas fa-money-bill-wave text-success mr-2"></i>Add Payment</p>
            <p class="page-header-sub">Add a new payment for an existing cemetery record</p>
          </div>
          <a href="payments_history.php" class="btn btn-secondary"><i class="fas fa-arrow-left mr-2"></i>Back to History</a>
        </div>

        <!-- ── Step 1: Record Search ── -->
        <div class="card mb-3">
          <div class="card-header d-flex align-items-center" style="gap:.5rem;">
            <span style="background:#2563eb;color:#fff;width:22px;height:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:.72rem;font-weight:800;flex-shrink:0;">1</span>
            <span style="font-size:.82rem;font-weight:800;color:#1a2340;text-transform:uppercase;letter-spacing:.06em;">Find Client Record</span>
          </div>
          <div class="card-body">
            <div class="row align-items-end">
              <div class="col-md-8 mb-3 mb-md-0">
                <label class="form-label">Search by Name, Record Code, or Lot Number</label>
                <div class="search-wrapper">
                  <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-search" style="color:#64748b;"></i></span>
                    <input type="text" class="form-control" id="searchInput"
                           placeholder="e.g., Maria Santos, OTN-2025-001, LOT-042"
                           oninput="handleSearch(this.value)" autocomplete="off">
                  </div>
                  <div class="search-dropdown" id="searchDropdown">
                    <!-- Results injected here -->
                  </div>
                </div>
              </div>
              <div class="col-md-4">
                <label class="form-label d-block">&nbsp;</label>
                <div style="font-size:.78rem;color:#64748b;"><i class="fas fa-info-circle mr-1 text-primary"></i>Select a record from the search results to auto-fill the form below.</div>
              </div>
            </div>
          </div>
        </div>

        <!-- ── Record Info Card (shown after selection) ── -->
        <div id="recordInfoSection" style="display:block;">
          <div class="record-info-card">
            <div class="card-label"><i class="fas fa-info-circle"></i> Selected Record Information</div>
            <div class="row">
              <div class="col-md-6">
                <div class="info-row">
                  <span class="info-label">Record Code</span>
                  <span class="info-value" id="infoCode">OTN-2025-0042</span>
                </div>
                <div class="info-row">
                  <span class="info-label">Deceased Name</span>
                  <span class="info-value" id="infoDeceased">Juan dela Cruz</span>
                </div>
                <div class="info-row">
                  <span class="info-label">Payer / Client</span>
                  <span class="info-value" id="infoPayer">Maria dela Cruz</span>
                </div>
                <div class="info-row">
                  <span class="info-label">Lot Number</span>
                  <span class="info-value" id="infoLot">LOT-042</span>
                </div>
              </div>
              <div class="col-md-6">
                <div class="info-row">
                  <span class="info-label">Total Amount Due</span>
                  <span class="info-value" id="infoTotalDue">₱500.00</span>
                </div>
                <div class="info-row">
                  <span class="info-label">Total Already Paid</span>
                  <span class="info-value" id="infoTotalPaid" style="color:#16a34a;">₱0.00</span>
                </div>
                <div class="info-row">
                  <span class="info-label">Remaining Balance</span>
                  <span class="info-value balance-has" id="infoBalance">₱500.00</span>
                </div>
                <div class="info-row">
                  <span class="info-label">Payment Status</span>
                  <span id="infoStatus"><span class="status-pill unpaid"><i class="fas fa-times-circle"></i> Unpaid</span></span>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- ── Locked record warning (show if locked) ── -->
        <div id="lockedBanner" style="display:none;" class="mb-3">
          <div class="locked-banner">
            <i class="fas fa-lock"></i>
            <div>
              <div>This record is locked and cannot accept new payments.</div>
              <div style="font-size:.76rem;font-weight:500;margin-top:.2rem;">Contact your administrator to unlock this record before processing a payment.</div>
            </div>
          </div>
        </div>

        <!-- ── Payment Form ── -->
        <form id="addPaymentForm" action="add_payment.php" method="POST" onsubmit="return confirmPayment()">
          <input type="hidden" name="record_id" id="hiddenRecordId" value="42">

          <div class="card mb-3">
            <div class="card-header d-flex align-items-center" style="gap:.5rem;">
              <span style="background:#16a34a;color:#fff;width:22px;height:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:.72rem;font-weight:800;flex-shrink:0;">2</span>
              <span style="font-size:.82rem;font-weight:800;color:#1a2340;text-transform:uppercase;letter-spacing:.06em;">Enter Payment Details</span>
            </div>
            <div class="card-body">

              <div class="row">

                <!-- Amount -->
                <div class="col-md-6 mb-3">
                  <label class="form-label"><i class="fas fa-peso-sign mr-1 text-success"></i>Payment Amount <span style="color:#dc2626;">*</span></label>
                  <div class="input-group">
                    <span class="input-group-text">₱</span>
                    <input type="number" class="form-control" id="amount" name="amount"
                           step="0.01" min="0.01" placeholder="0.00" required oninput="recalculate()">
                  </div>
                  <div class="form-hint">Remaining balance: <strong id="hintBalance">₱500.00</strong></div>
                </div>

                <!-- Payment Date -->
                <div class="col-md-6 mb-3">
                  <label class="form-label"><i class="fas fa-calendar-check mr-1 text-primary"></i>Payment Date <span style="color:#dc2626;">*</span></label>
                  <input type="date" class="form-control" id="date_paid" name="date_paid" required>
                </div>

                <!-- OR Number -->
                <div class="col-md-6 mb-3">
                  <label class="form-label"><i class="fas fa-receipt mr-1" style="color:#7c3aed;"></i>OR Number</label>
                  <input type="text" class="form-control" id="or_number" name="or_number"
                         placeholder="Auto-generated if left blank">
                  <div class="form-hint">Leave blank to auto-generate</div>
                </div>

                <!-- Coverage Year -->
                <div class="col-md-6 mb-3">
                  <label class="form-label"><i class="fas fa-calendar-range mr-1" style="color:#ea580c;"></i>Coverage Year / Valid Until <span style="color:#dc2626;">*</span></label>
                  <input type="number" class="form-control" id="coverage_year" name="coverage_year"
                         min="2000" max="2100" required oninput="recalculate()">
                </div>

                <!-- Payment Status -->
                <div class="col-md-6 mb-3">
                  <label class="form-label"><i class="fas fa-check-circle mr-1 text-success"></i>Payment Status</label>
                  <select class="form-select" id="payment_status" name="payment_status" onchange="recalculate()">
                    <option value="auto" selected>Auto-Calculate</option>
                    <option value="paid">Paid</option>
                    <option value="partial">Partial</option>
                    <option value="unpaid">Unpaid</option>
                  </select>
                  <div class="form-hint">Status auto-calculated from amount. Override if needed.</div>
                </div>

                <!-- Remarks -->
                <div class="col-md-6 mb-3">
                  <label class="form-label"><i class="fas fa-comment-alt mr-1" style="color:#64748b;"></i>Remarks / Notes</label>
                  <textarea class="form-control" id="remarks" name="remarks" rows="2"
                            placeholder="Optional notes about this payment…"></textarea>
                </div>

              </div>
            </div>
          </div>

          <!-- ── Step 3: Calculation Preview ── -->
          <div class="calc-card mb-3">
            <div class="calc-header">
              <i class="fas fa-calculator"></i> Payment Calculation Preview
            </div>
            <div class="calc-body">
              <div class="row no-gutters">
                <div class="col-md-3 calc-col">
                  <div class="calc-col-label">Current Total Paid</div>
                  <div class="calc-col-value green" id="calcCurrentPaid">₱0.00</div>
                </div>
                <div class="col-md-3 calc-col">
                  <div class="calc-col-label">+ New Payment</div>
                  <div class="calc-col-value blue" id="calcNewPayment">₱0.00</div>
                </div>
                <div class="col-md-3 calc-col">
                  <div class="calc-col-label">= New Total Paid</div>
                  <div class="calc-col-value cyan" id="calcNewTotal">₱0.00</div>
                </div>
                <div class="col-md-3 calc-col">
                  <div class="calc-col-label">New Balance</div>
                  <div class="calc-col-value orange" id="calcNewBalance">₱500.00</div>
                </div>
              </div>

              <div class="calc-divider"></div>

              <!-- Status result -->
              <div id="statusPreview" class="status-preview">
                <div class="status-preview-label">Projected Payment Status</div>
                <div class="status-preview-value" id="statusPreviewValue" style="color:#64748b;">
                  <i class="fas fa-calculator mr-2"></i>Enter amount above
                </div>
                <div class="status-preview-sub" id="statusPreviewSub">New total and balance will appear here</div>
              </div>

              <!-- Paid warning -->
              <div id="paidWarning" class="alert alert-warning mt-3 mb-0" style="display:none;">
                <i class="fas fa-lock mr-2"></i>
                <strong>Auto-Lock Notice:</strong> This payment will mark the record as <strong>Fully Paid</strong> and automatically lock it. No further payments can be added after this.
              </div>
            </div>
          </div>

          <!-- ── Actions ── -->
          <div class="d-flex justify-content-end" style="gap:.7rem;">
            <a href="payments_history.php" class="btn btn-secondary"><i class="fas fa-times mr-2"></i>Cancel</a>
            <button type="submit" class="btn btn-success btn-lg" id="submitBtn">
              <i class="fas fa-check-circle mr-2"></i>Submit Payment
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
  // ── Live date ──────────────────────────────────────────
  const months = ['January','February','March','April','May','June','July','August','September','October','November','December'];
  const now = new Date();
  document.getElementById('currentDate').textContent = months[now.getMonth()] + ' ' + now.getDate() + ', ' + now.getFullYear();
  document.getElementById('date_paid').value = now.toISOString().split('T')[0];
  document.getElementById('coverage_year').value = now.getFullYear();

  // ── Demo records dataset (replace with AJAX search in production) ──
  const demoRecords = [
    { id:42,  code:'OTN-2025-0042', deceased:'Juan dela Cruz',    payer:'Maria dela Cruz',    lot:'LOT-042', totalDue:500,   totalPaid:0,    status:'unpaid',  locked:false },
    { id:17,  code:'OTN-2025-0017', deceased:'Lola Reyes',        payer:'Roberto Reyes',       lot:'LOT-017', totalDue:2500,  totalPaid:1250, status:'partial', locked:false },
    { id:89,  code:'OTN-2025-0089', deceased:'Pedro Mendoza',     payer:'Carla Mendoza',       lot:'LOT-089', totalDue:500,   totalPaid:0,    status:'unpaid',  locked:false },
    { id:113, code:'OTN-2025-0113', deceased:'Jose Cruz',         payer:'Ana Cruz',            lot:'LOT-113', totalDue:750,   totalPaid:250,  status:'partial', locked:false },
    { id:201, code:'OTN-2025-0201', deceased:'Natividad Gomez',   payer:'Sophia Gomez',        lot:'LOT-201', totalDue:500,   totalPaid:500,  status:'paid',    locked:true  },
    { id:56,  code:'OTN-2025-0056', deceased:'Nena Lim',          payer:'Felix Lim',           lot:'LOT-056', totalDue:500,   totalPaid:0,    status:'unpaid',  locked:false },
    { id:88,  code:'OTN-2025-0088', deceased:'Ernesto Bautista',  payer:'Liza Bautista',       lot:'LOT-088', totalDue:2500,  totalPaid:2500, status:'paid',    locked:true  },
  ];

  let selectedRecord = demoRecords[0]; // default for demo

  // ── Search ──────────────────────────────────────────────
  function handleSearch(q) {
    const dropdown = document.getElementById('searchDropdown');
    q = q.trim().toLowerCase();
    if (q.length < 2) { dropdown.style.display = 'none'; return; }

    const matches = demoRecords.filter(r =>
      r.deceased.toLowerCase().includes(q) ||
      r.payer.toLowerCase().includes(q) ||
      r.code.toLowerCase().includes(q) ||
      r.lot.toLowerCase().includes(q)
    );

    if (!matches.length) {
      dropdown.innerHTML = '<div class="search-item" style="color:#64748b;cursor:default;"><i class="fas fa-search mr-2"></i>No records found</div>';
      dropdown.style.display = 'block';
      return;
    }

    dropdown.innerHTML = matches.map(r => `
      <div class="search-item" onclick="selectRecord(${r.id})">
        <div class="search-item-name">${r.deceased} &nbsp;<span style="color:#64748b;font-weight:500;">(${r.code})</span></div>
        <div class="search-item-meta"><i class="fas fa-user mr-1"></i>${r.payer} &nbsp;&middot;&nbsp; <i class="fas fa-map-marker-alt mr-1"></i>${r.lot} &nbsp;&middot;&nbsp; Balance: <strong>₱${(r.totalDue - r.totalPaid).toFixed(2)}</strong></div>
      </div>`).join('');
    dropdown.style.display = 'block';
  }

  // Close dropdown on outside click
  document.addEventListener('click', function(e) {
    if (!e.target.closest('.search-wrapper')) {
      document.getElementById('searchDropdown').style.display = 'none';
    }
  });

  function selectRecord(id) {
    selectedRecord = demoRecords.find(r => r.id === id);
    document.getElementById('searchDropdown').style.display = 'none';
    document.getElementById('searchInput').value = selectedRecord.deceased + ' – ' + selectedRecord.code;
    populateRecordInfo(selectedRecord);
    recalculate();
  }

  function populateRecordInfo(r) {
    const balance = r.totalDue - r.totalPaid;
    document.getElementById('infoCode').textContent     = r.code;
    document.getElementById('infoDeceased').textContent = r.deceased;
    document.getElementById('infoPayer').textContent    = r.payer;
    document.getElementById('infoLot').textContent      = r.lot;
    document.getElementById('infoTotalDue').textContent = '₱' + r.totalDue.toFixed(2);
    document.getElementById('infoTotalPaid').textContent= '₱' + r.totalPaid.toFixed(2);
    document.getElementById('infoBalance').textContent  = '₱' + balance.toFixed(2);
    document.getElementById('hintBalance').textContent  = '₱' + balance.toFixed(2);
    document.getElementById('hiddenRecordId').value = r.id;

    // Status pill
    const statusEl = document.getElementById('infoStatus');
    const pillMap = {
      paid:    '<span class="status-pill paid"><i class="fas fa-check-circle"></i> Paid</span>',
      partial: '<span class="status-pill partial"><i class="fas fa-adjust"></i> Partial</span>',
      unpaid:  '<span class="status-pill unpaid"><i class="fas fa-times-circle"></i> Unpaid</span>'
    };
    statusEl.innerHTML = pillMap[r.status] || pillMap.unpaid;

    // Locked warning
    document.getElementById('lockedBanner').style.display = r.locked ? 'block' : 'none';
    document.getElementById('submitBtn').disabled = r.locked || r.status === 'paid';

    // Calc initial state
    document.getElementById('calcCurrentPaid').textContent = '₱' + r.totalPaid.toFixed(2);
    document.getElementById('calcNewBalance').textContent  = '₱' + balance.toFixed(2);
  }

  // ── Recalculate preview ──────────────────────────────────
  function recalculate() {
    const amount       = parseFloat(document.getElementById('amount').value) || 0;
    const currentPaid  = selectedRecord ? selectedRecord.totalPaid : 0;
    const totalDue     = selectedRecord ? selectedRecord.totalDue  : 500;
    const newTotal     = currentPaid + amount;
    const newBalance   = Math.max(0, totalDue - newTotal);
    const statusSelect = document.getElementById('payment_status');

    document.getElementById('calcCurrentPaid').textContent = '₱' + currentPaid.toFixed(2);
    document.getElementById('calcNewPayment').textContent  = '₱' + amount.toFixed(2);
    document.getElementById('calcNewTotal').textContent    = '₱' + newTotal.toFixed(2);
    document.getElementById('calcNewBalance').textContent  = '₱' + newBalance.toFixed(2);

    let statusClass = 'unpaid', statusText = 'Unpaid', statusIcon = 'times-circle';
    if (newTotal >= totalDue && amount > 0) {
      statusClass = 'paid'; statusText = 'Paid ✓'; statusIcon = 'check-circle';
    } else if (newTotal > 0) {
      statusClass = 'partial'; statusText = 'Partial Payment'; statusIcon = 'adjust';
    }

    const preview = document.getElementById('statusPreview');
    preview.className = 'status-preview ' + statusClass;
    document.getElementById('statusPreviewValue').className = 'status-preview-value ' + statusClass;
    document.getElementById('statusPreviewValue').innerHTML = `<i class="fas fa-${statusIcon} mr-2"></i>${statusText}`;
    document.getElementById('statusPreviewSub').textContent = `New Total Paid: ₱${newTotal.toFixed(2)}   |   New Balance: ₱${newBalance.toFixed(2)}`;

    // Paid warning
    document.getElementById('paidWarning').style.display = (statusClass === 'paid') ? 'block' : 'none';

    // Auto-select status dropdown
    if (statusSelect.value === 'auto') {
      statusSelect.value = statusClass === 'paid' ? 'paid' : (statusClass === 'partial' ? 'partial' : 'unpaid');
    }
  }

  // ── Form confirm ──────────────────────────────────────────
  function confirmPayment() {
    const amount = parseFloat(document.getElementById('amount').value) || 0;
    const date   = document.getElementById('date_paid').value;

    if (!amount || !date) {
      alert('Please enter both a payment amount and payment date.');
      return false;
    }
    if (!selectedRecord) {
      alert('Please select a client record first.');
      return false;
    }
    if (selectedRecord.locked) {
      alert('This record is locked. Payment cannot be processed.');
      return false;
    }

    const status = document.getElementById('payment_status').value;
    const or     = document.getElementById('or_number').value || '(auto-generated)';
    let msg = `Confirm payment submission?\n\nClient: ${selectedRecord.payer}\nRecord: ${selectedRecord.code}\nLot: ${selectedRecord.lot}\nAmount: ₱${amount.toFixed(2)}\nOR Number: ${or}\nStatus: ${status}`;
    if (status === 'paid' || (document.getElementById('calcNewBalance').textContent === '₱0.00')) {
      msg += '\n\n⚠ This will LOCK the record as fully paid!';
    }
    return confirm(msg);
  }

  // ── Initialize with demo record ───────────────────────────
  populateRecordInfo(selectedRecord);
</script>
</body>
</html>