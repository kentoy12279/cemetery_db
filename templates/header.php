<?php // This file is meant to be included ?>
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
   CEMETERY RECORDS MANAGEMENT SYSTEM — FULL UI REDESIGN v2.0
═══════════════════════════════════════════════════════════════ */
*, *::before, *::after { box-sizing: border-box; }

:root {
    --sidebar-bg: #0f172a;
    --sidebar-width: 248px;
    --sidebar-hover: rgba(255,255,255,.07);
    --sidebar-active: rgba(99,102,241,.18);
    --sidebar-active-border: #6366f1;
    --sidebar-text: rgba(255,255,255,.62);
    --sidebar-text-active: #fff;
    --sidebar-heading: rgba(255,255,255,.28);
    --topbar-height: 64px;
    --topbar-bg: #fff;
    --topbar-border: #e8ecf0;
    --body-bg: #f0f2f8;
    --accent: #6366f1;
    --accent2: #8b5cf6;
    --font-main: 'Inter', 'Plus Jakarta Sans', sans-serif;
    --radius-card: 16px;
    --shadow-card: 0 1px 3px rgba(0,0,0,.06), 0 4px 16px rgba(0,0,0,.05);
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

/* ── Sidebar ── */
#appSidebar {
    width: var(--sidebar-width);
    min-width: var(--sidebar-width);
    background: var(--sidebar-bg);
    display: flex;
    flex-direction: column;
    height: 100vh;
    overflow-y: auto;
    overflow-x: hidden;
    position: fixed;
    left: 0; top: 0;
    z-index: 1000;
    scrollbar-width: thin;
    scrollbar-color: rgba(255,255,255,.08) transparent;
    transition: transform .28s cubic-bezier(.4,0,.2,1);
}
#appSidebar::-webkit-scrollbar { width: 3px; }
#appSidebar::-webkit-scrollbar-thumb { background: rgba(255,255,255,.08); border-radius: 2px; }

.sb-brand {
    display: flex; align-items: center; gap: 11px;
    padding: 20px 18px 18px;
    border-bottom: 1px solid rgba(255,255,255,.07);
    text-decoration: none; flex-shrink: 0;
}
.sb-brand-logo-wrap {
    width: 40px; height: 40px; border-radius: 11px;
    background: linear-gradient(135deg, rgba(99,102,241,.35), rgba(139,92,246,.25));
    border: 1px solid rgba(99,102,241,.4);
    display: flex; align-items: center; justify-content: center;
    flex-shrink: 0; overflow: hidden; padding: 2px;
}
.sb-brand-logo { width: 34px; height: 34px; object-fit: contain; border-radius: 8px; }
.sb-brand-text { line-height: 1.25; }
.sb-brand-name { font-size: .83rem; font-weight: 800; color: #fff; display: block; letter-spacing: -.01em; }
.sb-brand-sub  { font-size: .67rem; color: rgba(255,255,255,.38); display: block; letter-spacing: .02em; }

.sb-nav { padding: 10px 0 20px; flex: 1; }
.sb-section-label {
    font-size: .62rem; font-weight: 700; text-transform: uppercase;
    letter-spacing: .09em; color: var(--sidebar-heading);
    padding: 16px 18px 5px; pointer-events: none;
}
.sb-link {
    display: flex; align-items: center; gap: 10px;
    padding: 9px 18px 9px 15px; font-size: .8rem; font-weight: 500;
    color: var(--sidebar-text); text-decoration: none;
    border-left: 3px solid transparent;
    transition: background .15s, color .15s, border-color .15s;
    position: relative; white-space: nowrap;
}
.sb-link:hover { background: var(--sidebar-hover); color: rgba(255,255,255,.9); }
.sb-link.active { background: var(--sidebar-active); color: var(--sidebar-text-active); border-left-color: var(--sidebar-active-border); font-weight: 600; }
.sb-link i { font-size: .95rem; width: 19px; text-align: center; flex-shrink: 0; opacity: .75; }
.sb-link.active i { opacity: 1; color: #a5b4fc; }
.sb-link:hover i { opacity: 1; }
.sb-badge { margin-left: auto; background: #ef4444; color: #fff; font-size: .58rem; font-weight: 800; border-radius: 20px; padding: 2px 7px; line-height: 1.3; flex-shrink: 0; }

.sb-footer { padding: 14px 18px 18px; border-top: 1px solid rgba(255,255,255,.06); flex-shrink: 0; }
.sb-footer-label { font-size: .73rem; font-weight: 700; color: rgba(255,255,255,.6); margin: 0 0 2px; }
.sb-footer-sub   { font-size: .67rem; color: rgba(255,255,255,.3); margin: 0 0 10px; }
.sb-help-btn {
    display: flex; align-items: center; justify-content: center; gap: 6px;
    font-size: .76rem; font-weight: 600; color: rgba(255,255,255,.55);
    text-decoration: none; background: rgba(255,255,255,.07);
    border: 1px solid rgba(255,255,255,.1); border-radius: 9px;
    padding: 7px 14px; transition: background .15s, color .15s;
}
.sb-help-btn:hover { background: rgba(255,255,255,.12); color: #fff; }

/* ── Main ── */
#appMain { margin-left: var(--sidebar-width); flex: 1; display: flex; flex-direction: column; height: 100vh; overflow: hidden; min-width: 0; }

/* ── Top Bar ── */
#appTopbar {
    height: var(--topbar-height); background: var(--topbar-bg);
    border-bottom: 1px solid var(--topbar-border);
    display: flex; align-items: center; padding: 0 22px; gap: 12px;
    flex-shrink: 0; position: sticky; top: 0; z-index: 900;
    box-shadow: 0 1px 0 #e8ecf0;
}

.topbar-search { flex: 1; max-width: 440px; position: relative; }
.topbar-search input {
    width: 100%; padding: 9px 50px 9px 38px;
    border: 1.5px solid #e2e8f0; border-radius: 11px;
    background: #f8fafc; font-size: .81rem; color: #1e293b;
    outline: none; font-family: var(--font-main);
    transition: border-color .15s, box-shadow .15s, background .15s;
}
.topbar-search input::placeholder { color: #94a3b8; }
.topbar-search input:focus { border-color: var(--accent); box-shadow: 0 0 0 3px rgba(99,102,241,.12); background: #fff; }
.topbar-search .search-icon { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: #94a3b8; font-size: .85rem; pointer-events: none; }
.topbar-search .search-kbd { position: absolute; right: 11px; top: 50%; transform: translateY(-50%); font-size: .61rem; color: #94a3b8; background: #e9edf2; border-radius: 5px; padding: 2px 6px; font-family: monospace; border: 1px solid #d1d9e0; white-space: nowrap; }
.topbar-spacer { flex: 1; }
.topbar-date { font-size: .77rem; color: #64748b; display: flex; align-items: center; gap: 5px; white-space: nowrap; font-weight: 500; }
.topbar-date i { color: #94a3b8; font-size: .85rem; }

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

.tb-profile-btn {
    display: flex; align-items: center; gap: 9px;
    padding: 5px 11px 5px 5px; border: 1.5px solid #e8ecf0;
    border-radius: 11px; background: #fff; cursor: pointer;
    transition: background .15s, border-color .15s, box-shadow .15s;
    text-decoration: none; outline: none;
}
.tb-profile-btn:hover { background: #f8fafc; border-color: #c7d2fe; box-shadow: 0 2px 8px rgba(99,102,241,.1); }
.tb-avatar {
    width: 32px; height: 32px; border-radius: 50%;
    background: linear-gradient(135deg, #6366f1, #8b5cf6);
    color: #fff; font-size: .72rem; font-weight: 800;
    display: flex; align-items: center; justify-content: center; flex-shrink: 0;
}
.tb-profile-name { font-size: .78rem; font-weight: 600; color: #1e293b; max-width: 150px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; display: block; line-height: 1.3; }
.tb-profile-role { font-size: .65rem; color: #94a3b8; line-height: 1; display: block; }
.tb-chevron { font-size: .68rem; color: #94a3b8; flex-shrink: 0; }

/* ══════════════════════════════════════════════════════════════
   LIVE NOTIFICATION BELL — full embedded styles
══════════════════════════════════════════════════════════════ */
.nb-dropdown-menu {
    width: 360px !important;
    border-radius: 16px !important;
    border: 1px solid #e2e8f0 !important;
    box-shadow: 0 8px 32px rgba(0,0,0,.14) !important;
    padding: 0 !important;
    overflow: hidden;
    right: 0 !important; left: auto !important;
    margin-top: 8px !important;
    background: #fff !important;
}

/* Panel header */
.nb-panel-head {
    display: flex; align-items: center; justify-content: space-between;
    padding: 13px 16px 10px;
    border-bottom: 1px solid #f1f5f9;
    background: linear-gradient(135deg, #0f172a 0%, #1e1b4b 60%, #312e81 100%);
}
.nb-panel-title {
    display: flex; align-items: center; gap: 8px;
    font-size: .82rem; font-weight: 700; color: #fff;
}
.nb-panel-title i { color: #a5b4fc; font-size: .9rem; }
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

/* Tab bar */
.nb-tabs {
    display: flex; gap: 0;
    border-bottom: 1px solid #f1f5f9;
    background: #f8fafc;
    padding: 0 12px;
}
.nb-tab {
    padding: 8px 12px; font-size: .7rem; font-weight: 600;
    color: #64748b; border-bottom: 2px solid transparent;
    cursor: pointer; transition: color .15s, border-color .15s;
    white-space: nowrap; background: none; border-top: none; border-left: none; border-right: none;
    font-family: var(--font-main);
}
.nb-tab:hover { color: #6366f1; }
.nb-tab.active { color: #6366f1; border-bottom-color: #6366f1; }
.nb-tab .nb-tab-count {
    display: inline-flex; align-items: center; justify-content: center;
    width: 16px; height: 16px; border-radius: 50%;
    font-size: .58rem; font-weight: 800; margin-left: 4px;
}
.tc-all     { background: #e0e7ff; color: #4338ca; }
.tc-urgent  { background: #fee2e2; color: #991b1b; }
.tc-payment { background: #fef3c7; color: #92400e; }
.tc-system  { background: #dcfce7; color: #166534; }

/* List scroll */
.nb-list-wrap {
    max-height: 320px; overflow-y: auto;
    scrollbar-width: thin; scrollbar-color: #e2e8f0 transparent;
}
.nb-list-wrap::-webkit-scrollbar { width: 3px; }
.nb-list-wrap::-webkit-scrollbar-thumb { background: #e2e8f0; border-radius: 2px; }

/* Individual item */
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
.nb-item.nb-unread { background: #fafbff; border-left: 3px solid #6366f1; }
.nb-item.nb-unread:hover { background: #f0f4ff; }

/* Colored icon */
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
.nb-ic-dark   { background: #1e293b; color: #a5b4fc; }
.nb-ic-gray   { background: #f1f5f9; color: #64748b; }

/* Item body */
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
.nb-badge-pullout         { background: #1e293b; color: #a5b4fc; }
.nb-badge-overdue         { background: #fee2e2; color: #991b1b; }
.nb-badge-due_soon        { background: #fef3c7; color: #92400e; }
.nb-badge-exhume          { background: #fff1f2; color: #be123c; }
.nb-badge-staff_approval  { background: #dbeafe; color: #1d4ed8; }
.nb-badge-delinquent      { background: #fee2e2; color: #991b1b; }
.nb-badge-new_record      { background: #dcfce7; color: #166534; }
.nb-badge-default         { background: #f1f5f9; color: #64748b; }

.nb-code-chip {
    font-family: 'Courier New', monospace; font-size: .65rem;
    background: #f0f4ff; color: #6366f1; padding: 1px 6px;
    border-radius: 4px; font-weight: 700; flex-shrink: 0;
}
.nb-item-msg  { font-size: .71rem; color: #64748b; line-height: 1.4; margin-top: 2px; word-break: break-word; }
.nb-item-time { font-size: .63rem; color: #94a3b8; margin-top: 3px; display: flex; align-items: center; gap: 3px; }
.nb-unread-dot { width: 7px; height: 7px; background: #6366f1; border-radius: 50%; flex-shrink: 0; margin-top: 5px; }

/* Loading / empty states */
.nb-loading {
    display: flex; align-items: center; justify-content: center; gap: 10px;
    padding: 28px 16px; font-size: .78rem; color: #94a3b8;
}
.nb-spinner {
    width: 18px; height: 18px; border: 2px solid #e2e8f0;
    border-top-color: #6366f1; border-radius: 50%;
    animation: nbspin .7s linear infinite; flex-shrink: 0;
}
.nb-empty {
    padding: 32px 16px; text-align: center; color: #94a3b8;
}
.nb-empty i { font-size: 2rem; opacity: .18; display: block; margin-bottom: 8px; }
.nb-empty p { font-size: .78rem; margin: 0; line-height: 1.6; }

/* Panel footer */
.nb-panel-footer {
    padding: 10px 14px; text-align: center;
    border-top: 1px solid #f1f5f9; background: #f8fafc;
    display: flex; align-items: center; justify-content: space-between;
}
.nb-see-all {
    display: inline-flex; align-items: center; gap: 5px;
    font-size: .72rem; font-weight: 600; color: #6366f1;
    text-decoration: none; background: none;
    border: 1px solid #c7d2fe; border-radius: 8px; padding: 5px 14px;
    transition: background .13s; font-family: var(--font-main); cursor: pointer;
}
.nb-see-all:hover { background: #f0f4ff; color: #4f46e5; text-decoration: none; }
.nb-timestamp { font-size: .62rem; color: #94a3b8; }

/* Live pulse indicator */
.nb-live-dot {
    width: 6px; height: 6px; border-radius: 50%;
    background: #10b981; display: inline-block;
    animation: nbblink 2s infinite; margin-right: 4px;
}
@keyframes nbblink { 0%,100%{opacity:1} 50%{opacity:.2} }

/* ── Profile Dropdown ── */
.profile-dd-menu {
    width: 250px !important; border-radius: 15px !important;
    box-shadow: 0 10px 40px rgba(0,0,0,.15) !important;
    border: 1px solid #e2e8f0 !important; padding: 0 !important;
    overflow: hidden; right: 0 !important; left: auto !important; margin-top: 8px !important;
}
.profile-dd-header {
    background: linear-gradient(145deg, #1e1b4b 0%, #312e81 45%, #4338ca 100%);
    padding: 1.1rem 1.2rem; text-align: center;
}
.profile-dd-avatar {
    width: 54px; height: 54px; background: rgba(255,255,255,.18);
    border-radius: 50%; display: flex; align-items: center; justify-content: center;
    font-size: 1.3rem; font-weight: 900; color: #fff;
    margin: 0 auto .65rem; border: 2px solid rgba(255,255,255,.3);
    box-shadow: 0 4px 14px rgba(0,0,0,.25);
}
.profile-dd-name  { color: #fff; font-weight: 700; font-size: .88rem; margin: 0; }
.profile-dd-email { color: rgba(255,255,255,.6); font-size: .7rem; margin: 2px 0 0; }
.profile-dd-role  {
    background: rgba(255,255,255,.16); color: rgba(255,255,255,.9);
    border-radius: 10px; padding: 2px 11px; font-size: .62rem;
    font-weight: 700; text-transform: uppercase; letter-spacing: .06em;
    display: inline-block; margin-top: 7px; border: 1px solid rgba(255,255,255,.2);
}
.profile-dd-item {
    padding: .6rem 1.1rem; font-size: .81rem; color: #374151;
    display: flex; align-items: center; gap: .7rem;
    text-decoration: none; transition: background .15s, color .15s;
    border-bottom: 1px solid #f1f5f9; font-weight: 500;
}
.profile-dd-item:hover { background: #f5f7ff; color: #4f46e5; }
.profile-dd-item i { width: 18px; text-align: center; font-size: .88rem; color: #94a3b8; }
.profile-dd-item:hover i { color: #6366f1; }
.profile-dd-item.danger { color: #dc2626; border-bottom: none; }
.profile-dd-item.danger i { color: #fca5a5; }
.profile-dd-item.danger:hover { background: #fff5f5; color: #991b1b; }

/* ── Hotkey kbd chips in profile dropdown ── */
.profile-dd-hotkey {
    margin-left: auto;
    display: flex; align-items: center; gap: 3px; flex-shrink: 0;
}
.profile-dd-hotkey kbd {
    display: inline-flex; align-items: center; justify-content: center;
    font-family: 'Inter', monospace; font-size: .6rem; font-weight: 700;
    color: #6366f1; background: #eef0ff;
    border: 1px solid #c7d2fe; border-bottom-width: 2px;
    border-radius: 5px; padding: 1px 6px; line-height: 1.5;
    box-shadow: 0 1px 0 #a5b4fc;
    transition: background .15s, color .15s;
}
.profile-dd-item:hover .profile-dd-hotkey kbd {
    background: #e0e7ff; color: #4338ca; border-color: #a5b4fc;
}

/* ── Hotkey settings divider ── */
.profile-dd-divider {
    border: none; border-top: 1px solid #f1f5f9; margin: 0;
}
.profile-dd-section-label {
    padding: .35rem 1.1rem .2rem;
    font-size: .6rem; font-weight: 700;
    text-transform: uppercase; letter-spacing: .08em;
    color: #94a3b8; pointer-events: none;
}

/* ── Page Content ── */
#appContent { flex: 1; overflow-y: auto; overflow-x: hidden; background: var(--body-bg); padding: 0; }
#appContent main { padding: 24px 26px; min-height: calc(100vh - var(--topbar-height)); }

/* ── Global Overrides ── */
.text-muted { color: #64748b !important; }
h1,h2,h3,h4,h5,h6 { color: #1e293b; }
.form-control, .form-select,
.form-control:focus, .form-select:focus { color: #1e293b !important; background-color: #fff !important; }
.form-label, label.form-label { color: #1e293b !important; }
table td, table th { color: #1e293b; }
table a { color: #4f46e5; }
.badge.bg-info    { color: #000 !important; }
.badge.bg-warning { color: #000 !important; }
.badge.bg-light   { color: #000 !important; }

#appContent::-webkit-scrollbar { width: 5px; }
#appContent::-webkit-scrollbar-track { background: transparent; }
#appContent::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 3px; }

@media (max-width: 991px) {
    #appSidebar { transform: translateX(-100%); }
    #appSidebar.open { transform: translateX(0); box-shadow: 4px 0 32px rgba(0,0,0,.25); }
    #appMain { margin-left: 0; }
}
@media (max-width: 767px) {
    .topbar-search { max-width: 200px; }
    .topbar-date { display: none; }
    #appContent main { padding: 14px 16px; }
    .tb-profile-info { display: none; }
    .tb-chevron { display: none; }
}

/* ── Contact Support Modal ── */
#contactSupportModal .modal-content {
    border-radius: 18px;
    border: none;
    box-shadow: 0 16px 48px rgba(0,0,0,.18);
    overflow: hidden;
}
#contactSupportModal .modal-header {
    background: linear-gradient(135deg, #0f172a 0%, #1e1b4b 60%, #312e81 100%);
    border-bottom: none;
    padding: 1.3rem 1.6rem 1.1rem;
}
#contactSupportModal .modal-header .modal-title {
    color: #fff; font-weight: 800; font-size: 1rem;
    display: flex; align-items: center; gap: .5rem;
}
#contactSupportModal .modal-header .modal-title i { color: #a5b4fc; }
#contactSupportModal .modal-header .btn-close { filter: invert(1) brightness(2); opacity: .7; }
#contactSupportModal .modal-header .btn-close:hover { opacity: 1; }
#contactSupportModal .modal-body { padding: 1.5rem 1.6rem; }
#contactSupportModal .cs-label {
    font-size: .82rem; font-weight: 600; color: #374151; margin-bottom: .3rem;
}
#contactSupportModal .cs-input {
    border-radius: 9px; border: 1.5px solid #e2e8f0; font-size: .86rem;
    color: #1e293b; padding: .55rem .85rem; width: 100%;
    transition: border-color .15s, box-shadow .15s; background: #fff;
    font-family: var(--font-main);
}
#contactSupportModal .cs-input:focus {
    outline: none; border-color: #6366f1;
    box-shadow: 0 0 0 3px rgba(99,102,241,.13);
}
#contactSupportModal textarea.cs-input { resize: vertical; min-height: 110px; }
#contactSupportModal select.cs-input { appearance: auto; }
#contactSupportModal .cs-footer { border-top: 1px solid #f1f5f9; padding: 1rem 1.6rem 1.3rem; display: flex; justify-content: flex-end; gap: .6rem; }
#contactSupportModal .cs-btn-cancel {
    padding: .5rem 1.2rem; border-radius: 9px; border: 1.5px solid #e2e8f0;
    background: #fff; color: #64748b; font-weight: 600; font-size: .84rem;
    cursor: pointer; font-family: var(--font-main); transition: background .15s;
}
#contactSupportModal .cs-btn-cancel:hover { background: #f8fafc; }
#contactSupportModal .cs-btn-send {
    padding: .5rem 1.4rem; border-radius: 9px; border: none;
    background: linear-gradient(135deg, #6366f1, #8b5cf6); color: #fff;
    font-weight: 700; font-size: .84rem; cursor: pointer;
    font-family: var(--font-main); transition: opacity .15s;
    display: flex; align-items: center; gap: .4rem;
}
#contactSupportModal .cs-btn-send:hover { opacity: .88; }
#contactSupportModal .cs-btn-send:disabled { opacity: .55; cursor: not-allowed; }
#contactSupportModal .cs-alert {
    border-radius: 9px; padding: .65rem 1rem; font-size: .82rem;
    margin-bottom: 1rem; display: none;
}
#contactSupportModal .cs-alert.success { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; }
#contactSupportModal .cs-alert.danger  { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
#contactSupportModal .cs-spinner {
    display: inline-block; width: 14px; height: 14px;
    border: 2px solid rgba(255,255,255,.4); border-top-color: #fff;
    border-radius: 50%; animation: cs-spin .6s linear infinite;
}
@keyframes cs-spin { to { transform: rotate(360deg); } }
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

// ── Resolve the contact support AJAX endpoint (works for both admin & staff) ──
// Uses a shared endpoint at the project root so both panels can POST to it
$_csAjaxUrl = '../ajax/contact_support_ajax.php';

// ── Load hotkeys from DB for display in dropdown & for JS engine ──────
$_hotkeys = [];
if (function_exists('isAdmin') && isAdmin()) {
    try {
        global $db;
        $db->query("SELECT * FROM system_hotkeys WHERE is_active = 1 ORDER BY id ASC");
        $_hotkeys = $db->resultSet() ?: [];
    } catch (\Throwable $_hkEx) {
        $_hotkeys = [];
    }
}

// Helper: build kbd chips from a hotkey row
function _hkChips(array $hk): string {
    $parts = [];
    if (!empty($hk['ctrl']))     $parts[] = 'Ctrl';
    if (!empty($hk['shift']))    $parts[] = 'Shift';
    if (!empty($hk['alt']))      $parts[] = 'Alt';
    if (!empty($hk['key_char'])) $parts[] = strtoupper($hk['key_char']);
    if (!$parts) return '';
    return implode('', array_map(fn($p) => "<kbd>{$p}</kbd>", $parts));
}

// Index hotkeys by function_key for quick lookup
$_hkMap = [];
foreach ($_hotkeys as $_hk) {
    $_hkMap[$_hk['function_key']] = $_hk;
}
?>

<div id="appShell">

    <!-- ══ SIDEBAR ══════════════════════════════════════════════════════ -->
    <nav id="appSidebar">
        <a href="<?php echo (function_exists('isAdmin') && isAdmin()) ? '../admin/dashboard.php' : '../staff/dashboard.php'; ?>" class="sb-brand">
            <div class="sb-brand-logo-wrap">
                <img src="../assets/oton.png" alt="Oton Logo" class="sb-brand-logo"
                     onerror="this.style.display='none';this.parentElement.innerHTML='<i class=\'bi bi-building\' style=\'color:#a5b4fc;font-size:1.2rem;\'></i>';">
            </div>
            <div class="sb-brand-text">
                <span class="sb-brand-name">Cemetery System</span>
                <span class="sb-brand-sub">Bayan ng Oton</span>
            </div>
        </a>

        <div class="sb-nav">
            <?php
            $self = $_SERVER['PHP_SELF'] ?? '';
            function sbActive($needle, $self) {
                return strpos($self, $needle) !== false ? ' active' : '';
            }
            ?>

            <?php if (function_exists('isAdmin') && isAdmin()): ?>

            <a class="sb-link<?php echo sbActive('dashboard', $self); ?>" href="../admin/dashboard.php">
                <i class="bi bi-grid-1x2-fill"></i> Dashboard
            </a>
            <a class="sb-link<?php echo (sbActive('records', $self) && !sbActive('verify', $self) && !sbActive('add_', $self) ? ' active' : ''); ?>" href="../admin/records.php">
                <i class="bi bi-folder2-open"></i> Records
            </a>
            <a class="sb-link<?php echo sbActive('verify_payments', $self); ?>" href="../admin/verify_payments.php">
                <i class="bi bi-patch-check"></i> Verify Payments
                <?php if (!empty($stats['pending_payments']) && $stats['pending_payments'] > 0): ?>
                <span class="sb-badge"><?php echo $stats['pending_payments']; ?></span>
                <?php endif; ?>
            </a>
            <a class="sb-link<?php echo sbActive('payments_history', $self); ?>" href="../admin/payments_history.php">
                <i class="bi bi-clock-history"></i> Payments History
            </a>
            <a class="sb-link<?php echo sbActive('staff_approval', $self); ?>" href="../admin/staff_approval.php">
                <i class="bi bi-person-check"></i> Staff Approval
                <?php if (!empty($stats['pending_staff']) && $stats['pending_staff'] > 0): ?>
                <span class="sb-badge"><?php echo $stats['pending_staff']; ?></span>
                <?php endif; ?>
            </a>

            <div class="sb-section-label">Analytics</div>
            <a class="sb-link<?php echo sbActive('reports', $self); ?>" href="../admin/reports.php">
                <i class="bi bi-bar-chart-line"></i> Reports
            </a>
            <a class="sb-link<?php echo sbActive('analytics', $self); ?>" href="../admin/analytics.php">
                <i class="bi bi-pie-chart"></i> Analytics
            </a>

            <div class="sb-section-label">System</div>
            <a class="sb-link<?php echo sbActive('archive', $self); ?>" href="../admin/archive_record.php">
                <i class="bi bi-archive"></i> Archive Records
            </a>
            <a class="sb-link<?php echo sbActive('audit', $self); ?>" href="../admin/audit_logs.php">
                <i class="bi bi-journal-text"></i> Audit Logs
            </a>
            <a class="sb-link<?php echo sbActive('backup', $self); ?>" href="../admin/backup.php">
                <i class="bi bi-cloud-arrow-down"></i> Backup
            </a>
            <a class="sb-link<?php echo sbActive('reminders', $self); ?>" href="../admin/reminders.php">
                <i class="bi bi-bell"></i> Reminders
            </a>
            <a class="sb-link<?php echo sbActive('settings', $self); ?>" href="../admin/settings.php">
                <i class="bi bi-gear"></i> Settings
            </a>

            <?php elseif (function_exists('isStaff') && isStaff()): ?>

            <!-- ══ STAFF SIDEBAR ══ -->
            <a class="sb-link<?php echo sbActive('dashboard', $self); ?>" href="../staff/dashboard.php">
                <i class="bi bi-grid-1x2-fill"></i> Dashboard
            </a>

            <a class="sb-link<?php echo (sbActive('records', $self) && !sbActive('add_record', $self) && !sbActive('archive', $self) ? ' active' : ''); ?>" href="../staff/records.php">
                <i class="bi bi-folder2-open"></i> Records
            </a>

            <a class="sb-link<?php echo sbActive('payments_history', $self); ?>" href="../staff/payments_history.php">
                <i class="bi bi-clock-history"></i> Payments History
            </a>

            <div class="sb-section-label">Analytics</div>
            <a class="sb-link<?php echo sbActive('reports', $self); ?>" href="../staff/reports.php">
                <i class="bi bi-bar-chart-line"></i> Reports
            </a>
            <a class="sb-link<?php echo sbActive('analytics', $self); ?>" href="../staff/analytics.php">
                <i class="bi bi-pie-chart"></i> Analytics
            </a>

            <div class="sb-section-label">System</div>
            <a class="sb-link<?php echo sbActive('archive', $self); ?>" href="../staff/archive_record.php">
                <i class="bi bi-archive"></i> Archive Records
            </a>
            <a class="sb-link<?php echo sbActive('reminders', $self); ?>" href="../staff/reminders.php">
                <i class="bi bi-bell"></i> Reminders
            </a>

            <?php endif; ?>
        </div>

        <div class="sb-footer">
            <p class="sb-footer-label">Need Help?</p>
            <p class="sb-footer-sub">Contact system administrator</p>
            <a href="#" class="sb-help-btn" data-bs-toggle="modal" data-bs-target="#contactSupportModal"><i class="bi bi-headset"></i> Contact Support</a>
        </div>
    </nav>

    <!-- ══ CONTACT SUPPORT MODAL ════════════════════════════════════════ -->
    <div class="modal fade" id="contactSupportModal" tabindex="-1" aria-labelledby="contactSupportModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered" style="max-width:480px;">
            <div class="modal-content">
                <div class="modal-header">
                    <span class="modal-title" id="contactSupportModalLabel">
                        <i class="bi bi-headset"></i> Contact Support
                    </span>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="cs-alert success" id="csSupportSuccess">
                        <i class="bi bi-check-circle-fill me-1"></i>
                        <span id="csSupportSuccessMsg">Your message has been sent successfully.</span>
                    </div>
                    <div class="cs-alert danger" id="csSupportError">
                        <i class="bi bi-exclamation-triangle-fill me-1"></i>
                        <span id="csSupportErrorMsg">Something went wrong. Please try again.</span>
                    </div>

                    <div class="mb-3">
                        <p class="cs-label">From</p>
                        <input type="text" class="cs-input" id="csSenderName"
                            value="<?php echo htmlspecialchars($_tbName . ' (' . $_tbEmail . ')'); ?>" readonly
                            style="background:#f8fafc; color:#64748b;">
                    </div>

                    <div class="mb-3">
                        <label class="cs-label" for="csCategorySelect">Category</label>
                        <select class="cs-input" id="csCategorySelect">
                            <option value="general">General Inquiry</option>
                            <option value="bug">Bug / System Error</option>
                            <option value="access">Access / Login Issue</option>
                            <option value="payment">Payment Issue</option>
                            <option value="record">Record / Data Issue</option>
                            <option value="other">Other</option>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="cs-label" for="csSubjectInput">Subject</label>
                        <input type="text" class="cs-input" id="csSubjectInput"
                            placeholder="Brief description of the issue…" maxlength="120">
                    </div>

                    <div class="mb-1">
                        <label class="cs-label" for="csMessageInput">Message</label>
                        <textarea class="cs-input" id="csMessageInput"
                            placeholder="Describe your concern in detail…" maxlength="2000"></textarea>
                    </div>
                </div>
                <div class="cs-footer">
                    <button type="button" class="cs-btn-cancel" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="cs-btn-send" id="csSendBtn" onclick="csSubmitSupport()">
                        <i class="bi bi-send-fill"></i> Send Message
                    </button>
                </div>
            </div>
        </div>
    </div>
    <!-- ══ /CONTACT SUPPORT MODAL ════════════════════════════════════════ -->

    <!-- ══ MAIN AREA ════════════════════════════════════════════════════ -->
    <div id="appMain">

        <header id="appTopbar">

            <button class="tb-icon-btn border-0" id="sidebarToggle" style="display:none;" aria-label="Toggle sidebar">
                <i class="bi bi-list" style="font-size:1.25rem;"></i>
            </button>

            <div class="topbar-search">
                <i class="bi bi-search search-icon"></i>
                <input type="text" placeholder="Search records, clients, payments..." id="globalSearch" autocomplete="off">
                <span class="search-kbd">Ctrl + K</span>
            </div>

            <div class="topbar-spacer"></div>

            <div class="topbar-date">
                <i class="bi bi-calendar3"></i>
                <?php echo date('M j, Y'); ?>
            </div>

            <!-- ══════════════════════════════════════════════════════════
                 LIVE NOTIFICATION BELL
            ══════════════════════════════════════════════════════════ -->
            <div class="dropdown" id="notifDropdown">
                <button class="tb-icon-btn" id="notifBtn"
                        data-bs-toggle="dropdown" data-bs-auto-close="outside"
                        aria-expanded="false" aria-label="Notifications">
                    <i class="bi bi-bell"></i>
                    <span class="tb-notif-badge" id="notifBadge" style="display:none;">0</span>
                </button>

                <div class="dropdown-menu nb-dropdown-menu" id="notifDropdownMenu">

                    <!-- Header -->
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

                    <!-- Tabs -->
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
                    </div>

                    <!-- Notification List -->
                    <div class="nb-list-wrap" id="notifList">
                        <div class="nb-loading">
                            <span class="nb-spinner"></span> Loading…
                        </div>
                    </div>

                   <!-- Panel footer -->
<div class="nb-panel-footer" style="justify-content: space-between; align-items: center;">
    <span class="nb-timestamp" id="nbTimestamp">
        <span class="nb-live-dot"></span> Live
    </span>
    <span style="font-size:.68rem; color:#94a3b8;" id="nbLastUpdated">Updating every 30s</span>
</div>

                </div>
            </div>
            <!-- ══ /NOTIFICATION BELL ═════════════════════════════════ -->

            <!-- ══ Profile Dropdown ══════════════════════════════════════ -->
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

                    <!-- Avatar header -->
                    <div class="profile-dd-header">
                        <div class="profile-dd-avatar"><?php echo htmlspecialchars($_tbInitials); ?></div>
                        <p class="profile-dd-name"><?php echo htmlspecialchars($_tbName); ?></p>
                        <p class="profile-dd-email"><?php echo htmlspecialchars($_tbEmail); ?></p>
                        <span class="profile-dd-role"><?php echo $_tbRole; ?></span>
                    </div>

                    <!-- My Profile -->
                    <a href="<?php echo (function_exists('isAdmin') && isAdmin()) ? '../admin/profile.php' : '../staff/profile.php'; ?>" class="profile-dd-item">
                        <i class="bi bi-person-circle"></i> My Profile
                    </a>

                    <?php if (function_exists('isAdmin') && isAdmin()): ?>
                    <!-- Change Password with hotkey -->
                    <a href="../admin/change_password.php" class="profile-dd-item" id="changePasswordLink">
                        <i class="bi bi-shield-lock"></i> Change Password
                        <?php if (isset($_hkMap['change_password'])): ?>
                        <span class="profile-dd-hotkey"><?= _hkChips($_hkMap['change_password']) ?></span>
                        <?php else: ?>
                        <span class="profile-dd-hotkey"><kbd>Ctrl</kbd><kbd>Shift</kbd><kbd>W</kbd></span>
                        <?php endif; ?>
                    </a>

                    <!-- System Settings -->
                    <a href="../admin/settings.php" class="profile-dd-item">
                        <i class="bi bi-gear"></i> System Settings
                        <?php if (isset($_hkMap['open_settings'])): ?>
                        <span class="profile-dd-hotkey"><?= _hkChips($_hkMap['open_settings']) ?></span>
                        <?php endif; ?>
                    </a>

                    <!-- Audit Logs -->
                    <a href="../admin/audit_logs.php" class="profile-dd-item">
                        <i class="bi bi-journal-text"></i> Audit Logs
                    </a>

                    <!-- ── HOTKEY SETTINGS — NEW ITEM ── -->
                    <hr class="profile-dd-divider">
                    <div class="profile-dd-section-label">Keyboard Shortcuts</div>
                    <a href="../admin/hotkey_settings.php" class="profile-dd-item" id="hotkeySettingsLink">
                        <i class="bi bi-keyboard"></i> Hotkey Settings
                        <?php if (isset($_hkMap['open_hotkeys'])): ?>
                        <span class="profile-dd-hotkey"><?= _hkChips($_hkMap['open_hotkeys']) ?></span>
                        <?php else: ?>
                        <span class="profile-dd-hotkey"><kbd>Ctrl</kbd><kbd>Shift</kbd><kbd>H</kbd></span>
                        <?php endif; ?>
                    </a>
                    <!-- ── /HOTKEY SETTINGS ── -->

                    <?php else: ?>
                    <a href="../staff/change_password.php" class="profile-dd-item">
                        <i class="bi bi-shield-lock"></i> Change Password
                    </a>
                    <?php endif; ?>

                    <!-- Logout -->
                    <a href="../auth/logout.php" class="profile-dd-item danger"
                       onclick="return confirm('Are you sure you want to logout?')">
                        <i class="bi bi-box-arrow-right"></i> Logout
                        <?php if (isset($_hkMap['logout'])): ?>
                        <span class="profile-dd-hotkey"><?= _hkChips($_hkMap['logout']) ?></span>
                        <?php endif; ?>
                    </a>
                </div>
            </div>
            <!-- ══ /Profile Dropdown ══════════════════════════════════════ -->

        </header>

        <div id="appContent">
            <main>
                <div class="container-fluid px-0">

<?php else: ?>
<!-- Auth pages: no sidebar/topbar -->
<?php endif; ?>

<!-- ══════════════════════════════════════════════════════════════════════
     LIVE NOTIFICATION SYSTEM
══════════════════════════════════════════════════════════════════════ -->
<?php
if (isset($_GET['ajax']) && in_array($_GET['ajax'], [
    'nb_get', 'nb_count', 'nb_mark_read', 'nb_mark_all_read'
])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-cache, no-store, must-revalidate');

    if (!function_exists('isLoggedIn') || !isLoggedIn()) {
        echo json_encode(['error' => 'unauthenticated', 'notifications' => [], 'count' => 0]);
        exit;
    }

    /** @var object $db */
    global $db;
    $uid     = getCurrentUserId();
    $isAdm   = function_exists('isAdmin') && isAdmin();
    $ajaxAct = $_GET['ajax'];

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
        try {
            $db->query("UPDATE notifications SET is_read=1, read_at=NOW() WHERE user_id=:uid AND is_read=0");
            $db->bind(':uid', $uid);
            $db->execute();
        } catch (\Exception $e) {}
        echo json_encode(['success' => true]);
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

            if ($isAdm) {
                try {
                    $db->query("SELECT p.id, p.amount, p.or_number, p.created_at, p.particulars, cr.deceased_name, cr.record_code FROM payments p JOIN cemetery_records cr ON p.record_id=cr.id WHERE p.status='pending' ORDER BY p.created_at DESC LIMIT 15");
                    foreach ($db->resultSet() ?: [] as $r) {
                        $items[] = ['id'=>'pay_'.$r['id'],'type'=>'pending_payment','priority'=>1,'title'=>'Payment Awaiting Verification','message'=>htmlspecialchars($r['deceased_name']).' — ₱'.number_format(floatval($r['amount']),2).' ('.htmlspecialchars($r['particulars'] ?? '').')','code'=>$r['record_code'],'time_ago'=>_nbTimeAgo($r['created_at']),'raw_time'=>$r['created_at'],'is_read'=>false,'url'=>'verify_payments.php','icon'=>'bi-hourglass-split','color'=>'nb-ic-amber','badge'=>'Verify','tab'=>'payment'];
                    }
                } catch (\Exception $e) {}
            }

            if ($isAdm) {
                try {
                    $db->query("SELECT cr.id, cr.deceased_name, cr.record_code, cr.burial_date, MAX(p.date_paid) AS last_paid, COALESCE(cr.total_due,0)+COALESCE(cr.maintenance_due,0)+COALESCE(cr.exhume_due,0) AS total_due, COALESCE(SUM(CASE WHEN p.status='confirmed' THEN p.amount ELSE 0 END),0) AS total_paid_s FROM cemetery_records cr LEFT JOIN payments p ON cr.id=p.record_id GROUP BY cr.id,cr.deceased_name,cr.record_code,cr.burial_date,cr.total_due,cr.maintenance_due,cr.exhume_due HAVING ((MAX(p.date_paid) IS NULL AND cr.burial_date IS NOT NULL AND cr.burial_date <= DATE_SUB(CURDATE(),INTERVAL 5 YEAR)) OR (MAX(p.date_paid) IS NOT NULL AND MAX(p.date_paid) <= DATE_SUB(CURDATE(),INTERVAL 5 YEAR))) AND (COALESCE(cr.total_due,0)+COALESCE(cr.maintenance_due,0)+COALESCE(cr.exhume_due,0)) > 0 ORDER BY cr.burial_date ASC LIMIT 10");
                    foreach ($db->resultSet() ?: [] as $r) {
                        $bal=$r['total_due']-$r['total_paid_s']; $anchor=$r['last_paid']??$r['burial_date']??null; $yrs=$anchor?(int)(new DateTime())->diff(new DateTime($anchor))->y:'5+';
                        $items[]=['id'=>'po_'.$r['id'],'type'=>'pullout','priority'=>2,'title'=>'⚫ Pull-Out Alert','message'=>htmlspecialchars($r['deceased_name']).' — Unpaid '.$yrs.' yrs · Bal ₱'.number_format(max(0,$bal),2),'code'=>$r['record_code'],'time_ago'=>$anchor?_nbTimeAgo($anchor):'Long overdue','raw_time'=>$anchor??date('Y-m-d'),'is_read'=>false,'url'=>'payments_history.php?status=FOR_PULLOUT','icon'=>'bi-x-octagon-fill','color'=>'nb-ic-dark','badge'=>'Pull-Out','tab'=>'urgent'];
                    }
                } catch (\Exception $e) {}
            }

            if ($isAdm) {
                try {
                    $db->query("SELECT cr.id, cr.deceased_name, cr.record_code, cr.burial_date, cr.maintenance_due, COALESCE(SUM(CASE WHEN p.status='confirmed' AND p.particulars='Maintenance Fee' THEN p.amount ELSE 0 END),0) AS maint_paid FROM cemetery_records cr LEFT JOIN payments p ON cr.id=p.record_id WHERE cr.maintenance_due > 0 AND cr.burial_date IS NOT NULL AND DATE_ADD(cr.burial_date, INTERVAL 1 YEAR) < CURDATE() GROUP BY cr.id,cr.deceased_name,cr.record_code,cr.burial_date,cr.maintenance_due HAVING COALESCE(SUM(CASE WHEN p.status='confirmed' AND p.particulars='Maintenance Fee' THEN p.amount ELSE 0 END),0) < cr.maintenance_due ORDER BY cr.burial_date ASC LIMIT 10");
                    foreach ($db->resultSet() ?: [] as $r) {
                        $dueDate=date('M j, Y',strtotime($r['burial_date'].' +1 year')); $bal=max(0,floatval($r['maintenance_due'])-floatval($r['maint_paid'])); $penalty=round($bal*0.25,2);
                        $items[]=['id'=>'ov_'.$r['id'],'type'=>'overdue','priority'=>3,'title'=>'🔴 Maintenance Overdue','message'=>htmlspecialchars($r['deceased_name']).' — ₱'.number_format($bal,2).' + ₱'.number_format($penalty,2).' penalty','code'=>$r['record_code'],'time_ago'=>'Due was '.$dueDate,'raw_time'=>date('Y-m-d',strtotime($r['burial_date'].' +1 year')),'is_read'=>false,'url'=>'payments_history.php?status=Overdue','icon'=>'bi-exclamation-triangle-fill','color'=>'nb-ic-red','badge'=>'Overdue','tab'=>'urgent'];
                    }
                } catch (\Exception $e) {}
            }

            if ($isAdm) {
                try {
                    $db->query("SELECT cr.id, cr.deceased_name, cr.record_code, cr.burial_date, cr.maintenance_due, COALESCE(SUM(CASE WHEN p.status='confirmed' AND p.particulars='Maintenance Fee' THEN p.amount ELSE 0 END),0) AS maint_paid FROM cemetery_records cr LEFT JOIN payments p ON cr.id=p.record_id WHERE cr.maintenance_due > 0 AND cr.burial_date IS NOT NULL AND DATE_ADD(cr.burial_date, INTERVAL 1 YEAR) >= CURDATE() AND DATE_ADD(cr.burial_date, INTERVAL 1 YEAR) <= DATE_ADD(CURDATE(), INTERVAL 7 DAY) GROUP BY cr.id,cr.deceased_name,cr.record_code,cr.burial_date,cr.maintenance_due HAVING COALESCE(SUM(CASE WHEN p.status='confirmed' AND p.particulars='Maintenance Fee' THEN p.amount ELSE 0 END),0) < cr.maintenance_due ORDER BY cr.burial_date ASC LIMIT 10");
                    foreach ($db->resultSet() ?: [] as $r) {
                        $dueDate=date('Y-m-d',strtotime($r['burial_date'].' +1 year')); $daysLeft=(int)(new DateTime())->diff(new DateTime($dueDate))->days; $bal=max(0,floatval($r['maintenance_due'])-floatval($r['maint_paid']));
                        $items[]=['id'=>'ds_'.$r['id'],'type'=>'due_soon','priority'=>4,'title'=>'🟡 Payment Due Soon','message'=>htmlspecialchars($r['deceased_name']).' — ₱'.number_format($bal,2).' due in '.$daysLeft.' day'.($daysLeft!==1?'s':''),'code'=>$r['record_code'],'time_ago'=>'In '.$daysLeft.' day'.($daysLeft!==1?'s':''),'raw_time'=>$dueDate,'is_read'=>false,'url'=>'payments_history.php?status=Due','icon'=>'bi-calendar-event','color'=>'nb-ic-amber','badge'=>'Due Soon','tab'=>'payment'];
                    }
                } catch (\Exception $e) {}
            }

            if ($isAdm) {
                try {
                    $db->query("SELECT cr.id, cr.deceased_name, cr.record_code, cr.burial_date, cr.exhume_due, COALESCE(SUM(CASE WHEN p.status IN ('confirmed','paid','approved','verified') AND (p.particulars LIKE '%Exhume%') THEN p.amount ELSE 0 END),0) AS exhume_paid FROM cemetery_records cr LEFT JOIN payments p ON cr.id=p.record_id WHERE cr.exhume_due > 0 OR (cr.burial_date IS NOT NULL AND cr.burial_date <= DATE_SUB(CURDATE(), INTERVAL 5 YEAR)) GROUP BY cr.id,cr.deceased_name,cr.record_code,cr.burial_date,cr.exhume_due HAVING NOT (cr.exhume_due > 0 AND exhume_paid >= cr.exhume_due) ORDER BY cr.burial_date ASC LIMIT 8");
                    foreach ($db->resultSet() ?: [] as $r) {
                        $bal=max(0,floatval($r['exhume_due'])-floatval($r['exhume_paid']??0));
                        $items[]=['id'=>'ex_'.$r['id'],'type'=>'exhume','priority'=>5,'title'=>'⚰ Exhume Notice','message'=>htmlspecialchars($r['deceased_name']).($bal>0?' — Fee ₱'.number_format($bal,2).' unpaid':' — Lease expired'),'code'=>$r['record_code'],'time_ago'=>!empty($r['burial_date'])?'Buried: '.date('M j, Y',strtotime($r['burial_date'])):'—','raw_time'=>$r['burial_date']??date('Y-m-d'),'is_read'=>false,'url'=>'payments_history.php?status=Exhum','icon'=>'bi-exclamation-octagon-fill','color'=>'nb-ic-rose','badge'=>'Exhume','tab'=>'urgent'];
                    }
                } catch (\Exception $e) {}
            }

            if ($isAdm) {
                try {
                    $db->query("SELECT id,name,email,created_at FROM users WHERE role='staff' AND (status='pending' OR status='inactive') ORDER BY created_at DESC LIMIT 5");
                    foreach ($db->resultSet() ?: [] as $r) {
                        $items[]=['id'=>'staff_'.$r['id'],'type'=>'staff_approval','priority'=>6,'title'=>'👤 Staff Approval Needed','message'=>htmlspecialchars($r['name']??$r['email']).' is awaiting approval','code'=>null,'time_ago'=>_nbTimeAgo($r['created_at']),'raw_time'=>$r['created_at'],'is_read'=>false,'url'=>'staff_approval.php','icon'=>'bi-person-check-fill','color'=>'nb-ic-blue','badge'=>'Approve','tab'=>'system'];
                    }
                } catch (\Exception $e) {}
            }

            if ($isAdm) {
                try {
                    $db->query("SELECT id,deceased_name,record_code,updated_at FROM cemetery_records WHERE status='Delinquent' AND is_locked=0 ORDER BY updated_at DESC LIMIT 5");
                    foreach ($db->resultSet() ?: [] as $r) {
                        $items[]=['id'=>'del_'.$r['id'],'type'=>'delinquent','priority'=>7,'title'=>'Delinquent Record','message'=>htmlspecialchars($r['deceased_name']).' — Marked delinquent','code'=>$r['record_code'],'time_ago'=>_nbTimeAgo($r['updated_at']??date('Y-m-d')),'raw_time'=>$r['updated_at']??date('Y-m-d'),'is_read'=>false,'url'=>'records.php','icon'=>'bi-flag-fill','color'=>'nb-ic-red','badge'=>'Delinquent','tab'=>'urgent'];
                    }
                } catch (\Exception $e) {}
            }

            try {
                $db->query("SELECT id,deceased_name,record_code,created_at FROM cemetery_records WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) ORDER BY created_at DESC LIMIT 5");
                foreach ($db->resultSet() ?: [] as $r) {
                    $items[]=['id'=>'new_'.$r['id'],'type'=>'new_record','priority'=>8,'title'=>'New Record Added','message'=>htmlspecialchars($r['deceased_name']).' — Record created','code'=>$r['record_code'],'time_ago'=>_nbTimeAgo($r['created_at']),'raw_time'=>$r['created_at'],'is_read'=>false,'url'=>'records.php','icon'=>'bi-folder-plus','color'=>'nb-ic-green','badge'=>'New','tab'=>'system'];
                }
            } catch (\Exception $e) {}

            try {
                $db->query("SELECT p.id, p.amount, p.or_number, p.created_at, p.particulars, cr.deceased_name, cr.record_code FROM payments p JOIN cemetery_records cr ON p.record_id=cr.id WHERE p.status IN ('confirmed','paid') AND p.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) ORDER BY p.created_at DESC LIMIT 5");
                foreach ($db->resultSet() ?: [] as $r) {
                    $items[]=['id'=>'cpay_'.$r['id'],'type'=>'new_record','priority'=>9,'title'=>'✅ Payment Confirmed','message'=>htmlspecialchars($r['deceased_name']).' — ₱'.number_format(floatval($r['amount']),2).' '.htmlspecialchars($r['particulars']??''),'code'=>$r['record_code'],'time_ago'=>_nbTimeAgo($r['created_at']),'raw_time'=>$r['created_at'],'is_read'=>false,'url'=>'payments_history.php','icon'=>'bi-check-circle-fill','color'=>'nb-ic-green','badge'=>'Confirmed','tab'=>'payment'];
                }
            } catch (\Exception $e) {}

            try {
                $db->query("SELECT id,title,message,type,is_read,created_at FROM notifications WHERE user_id=:uid ORDER BY is_read ASC, created_at DESC LIMIT 10");
                $db->bind(':uid', $uid);
                $iconMap=['payment'=>['bi-cash-coin','nb-ic-amber'],'success'=>['bi-check-circle-fill','nb-ic-green'],'warning'=>['bi-exclamation-triangle','nb-ic-amber'],'danger'=>['bi-x-circle-fill','nb-ic-red'],'info'=>['bi-info-circle-fill','nb-ic-blue'],'pullout'=>['bi-x-octagon-fill','nb-ic-dark'],'staff'=>['bi-person-check-fill','nb-ic-blue'],'reminder'=>['bi-bell-fill','nb-ic-purple']];
                foreach ($db->resultSet() ?: [] as $r) {
                    $t=$r['type']??'info'; [$ico,$col]=$iconMap[$t]??['bi-bell','nb-ic-gray'];
                    $items[]=['id'=>(int)$r['id'],'type'=>$t,'priority'=>10,'title'=>htmlspecialchars($r['title']??'Notification'),'message'=>htmlspecialchars($r['message']??''),'code'=>null,'time_ago'=>_nbTimeAgo($r['created_at']),'raw_time'=>$r['created_at'],'is_read'=>(bool)(int)$r['is_read'],'url'=>'#','icon'=>$ico,'color'=>$col,'badge'=>ucfirst($t),'tab'=>'system'];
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
        $count = 0;
        if ($isAdm) {
            try { $db->query("SELECT COUNT(*) AS c FROM payments WHERE status='pending'"); $count += (int)($db->single()['c']??0); } catch(\Exception $e){}
            try { $db->query("SELECT COUNT(*) AS c FROM users WHERE role='staff' AND (status='pending' OR status='inactive')"); $count += (int)($db->single()['c']??0); } catch(\Exception $e){}
            try { $db->query("SELECT COUNT(*) AS c FROM cemetery_records cr LEFT JOIN (SELECT record_id,MAX(date_paid) AS lp FROM payments WHERE status='confirmed' GROUP BY record_id) lp ON cr.id=lp.record_id WHERE ((lp.lp IS NULL AND cr.burial_date IS NOT NULL AND cr.burial_date<=DATE_SUB(CURDATE(),INTERVAL 5 YEAR)) OR (lp.lp IS NOT NULL AND lp.lp<=DATE_SUB(CURDATE(),INTERVAL 5 YEAR))) AND (COALESCE(cr.total_due,0)+COALESCE(cr.maintenance_due,0)+COALESCE(cr.exhume_due,0))>0"); $count += (int)($db->single()['c']??0); } catch(\Exception $e){}
            try { $db->query("SELECT COUNT(*) AS c FROM cemetery_records cr LEFT JOIN (SELECT record_id,SUM(amount) AS pd FROM payments WHERE particulars='Maintenance Fee' AND status='confirmed' GROUP BY record_id) mp ON cr.id=mp.record_id WHERE cr.maintenance_due>0 AND COALESCE(mp.pd,0)<cr.maintenance_due AND cr.burial_date IS NOT NULL AND DATE_ADD(cr.burial_date,INTERVAL 1 YEAR)<CURDATE()"); $count += (int)($db->single()['c']??0); } catch(\Exception $e){}
        }
        try { $db->query("SELECT COUNT(*) AS c FROM notifications WHERE user_id=:uid AND is_read=0"); $db->bind(':uid',$uid); $count += (int)($db->single()['c']??0); } catch(\Exception $e){}
        try { $db->query("SELECT COUNT(*) AS c FROM cemetery_records WHERE created_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR)"); $count += (int)($db->single()['c']??0); } catch(\Exception $e){}
        echo json_encode(['count' => $count]);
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

<!-- Inject AJAX URL + CS AJAX URL + dynamic hotkeys JSON into JS -->
<script>
var NB_AJAX_URL = <?php echo json_encode($_nbAjaxUrl ?? '../admin/dashboard.php'); ?>;
var CS_AJAX_URL = <?php echo json_encode($_csAjaxUrl ?? '../includes/contact_support_ajax.php'); ?>;

/* ── Dynamic Hotkeys: loaded from DB, applied system-wide ── */
var SYSTEM_HOTKEYS = <?php echo json_encode($_hotkeys ?: []); ?>;
</script>

<script>
/* ══════════════════════════════════════════════════════════════════════
   LIVE NOTIFICATION BELL — Client-side engine (unchanged from original)
══════════════════════════════════════════════════════════════════════ */
var liveNotif = (function () {
    'use strict';

    var AJAX_URL   = (typeof NB_AJAX_URL !== 'undefined') ? NB_AJAX_URL : '../admin/dashboard.php';
    var POLL_MS    = 30000;
    var REFRESH_MS = 60000;
    var SS_KEY     = 'nb_dismissed_ids';

    function getDismissed() { try{return JSON.parse(sessionStorage.getItem(SS_KEY)||'{}')}catch(e){return{}} }
    function saveDismissed(obj){try{sessionStorage.setItem(SS_KEY,JSON.stringify(obj))}catch(e){}}
    function dismissAll(items){var obj=getDismissed();items.forEach(function(n){obj[String(n.id)]=1});saveDismissed(obj)}
    function dismissOne(id){var obj=getDismissed();obj[String(id)]=1;saveDismissed(obj)}
    function isDismissed(id){return !!getDismissed()[String(id)]}

    var COLORS={pending_payment:'nb-ic-amber',pullout:'nb-ic-dark',overdue:'nb-ic-red',due_soon:'nb-ic-amber',exhume:'nb-ic-rose',staff_approval:'nb-ic-blue',delinquent:'nb-ic-red',new_record:'nb-ic-green',payment:'nb-ic-amber',success:'nb-ic-green',warning:'nb-ic-amber',danger:'nb-ic-red',info:'nb-ic-blue',reminder:'nb-ic-purple',default:'nb-ic-gray'};
    var ICONS={pending_payment:'bi-hourglass-split',pullout:'bi-x-octagon-fill',overdue:'bi-exclamation-triangle-fill',due_soon:'bi-calendar-event',exhume:'bi-exclamation-octagon-fill',staff_approval:'bi-person-check-fill',delinquent:'bi-flag-fill',new_record:'bi-folder-plus',payment:'bi-cash-coin',success:'bi-check-circle-fill',warning:'bi-exclamation-triangle',danger:'bi-x-circle-fill',info:'bi-info-circle-fill',reminder:'bi-bell-fill',default:'bi-bell'};

    function esc(s){return String(s).replace(/[&<>"']/g,function(m){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]})}
    function el(id){return document.getElementById(id)}
    function ajaxUrl(action,extra){var base=AJAX_URL.split('?')[0];var params='ajax='+encodeURIComponent(action)+'&_='+Date.now();if(extra)params+='&'+extra;return base+'?'+params}
    function setBadge(n){_unread=Math.max(0,parseInt(n)||0);var badge=el('notifBadge');var pill=el('nbCountPill');if(badge){badge.style.display=_unread>0?'flex':'none';badge.textContent=_unread>99?'99+':_unread}if(pill){pill.textContent=_unread+' new';pill.style.background=_unread>0?'rgba(255,255,255,.2)':'rgba(255,255,255,.1)'}}
    function countUndismissed(items){return items.filter(function(n){return !n.is_read&&!isDismissed(n.id)}).length}
    function updateTabCounts(items){var tabs={all:0,urgent:0,payment:0,system:0};items.forEach(function(n){tabs.all++;if(n.tab&&tabs[n.tab]!==undefined)tabs[n.tab]++});['all','urgent','payment','system'].forEach(function(t){var e=el('nbTab'+t.charAt(0).toUpperCase()+t.slice(1));if(e)e.textContent=tabs[t]})}
    function render(items){var list=el('notifList');if(!list)return;if(!items||!items.length){list.innerHTML='<div class="nb-empty"><i class="bi bi-bell-slash"></i><p>All caught up!<br><small>No notifications in this category</small></p></div>';return}list.innerHTML=items.map(buildItem).join('')}
    function buildItem(n){var type=n.type||'default';var color=COLORS[type]||COLORS['default'];var icon=ICONS[type]||ICONS['default'];var unrd=!n.is_read&&!isDismissed(n.id);var idStr=esc(String(n.id));var url=esc(n.url||'#');var badge=n.badge?'<span class="nb-item-badge nb-badge-'+esc(type)+'">'+esc(n.badge)+'</span>':'';var code=n.code?'<span class="nb-code-chip">'+esc(n.code)+'</span> ':'';return'<div class="nb-item'+(unrd?' nb-unread':'')+'" data-id="'+idStr+'" data-url="'+url+'" onclick="liveNotif.onItemClick(this)"><div class="nb-icon-circle '+color+'"><i class="bi '+icon+'"></i></div><div class="nb-item-body"><div class="nb-item-top"><span class="nb-item-title">'+esc(n.title||'Notification')+'</span>'+badge+'</div><div class="nb-item-msg">'+code+esc(n.message||'')+'</div><div class="nb-item-time"><i class="bi bi-clock" style="font-size:.58rem;opacity:.45;"></i> '+esc(n.time_ago||'')+'</div></div>'+(unrd?'<div class="nb-unread-dot"></div>':'')+' </div>'}
    function setLoading(){var list=el('notifList');if(list)list.innerHTML='<div class="nb-loading"><span class="nb-spinner"></span>Loading…</div>'}
    function setRefreshSpinning(on){var btn=el('nbRefreshBtn');if(btn)btn.classList.toggle('spinning',on)}

    var _all=[], _filtered=[], _tab='all', _unread=0, _pollTimer=null, _rfTimer=null, _open=false, _loaded=false;

    function pollCount(){if(_loaded&&_all.length){setBadge(countUndismissed(_all));return}fetch(ajaxUrl('nb_count'),{credentials:'same-origin'}).then(function(r){return r.json()}).then(function(d){setBadge(d.count||0)}).catch(function(){})}

    function reload(force){if(!force&&_loaded&&_all.length){applyTab(_tab);return}setLoading();setRefreshSpinning(true);fetch(ajaxUrl('nb_get'),{credentials:'same-origin'}).then(function(r){return r.json()}).then(function(d){_all=d.notifications||[];_loaded=true;setBadge(countUndismissed(_all));updateTabCounts(_all);applyTab(_tab);var ts=el('nbTimestamp');if(ts&&d.timestamp)ts.innerHTML='<span class="nb-live-dot"></span> '+esc(d.timestamp);var lu=el('nbLastUpdated');if(lu){var now=new Date();lu.textContent='Updated '+now.toLocaleTimeString([],{hour:'2-digit',minute:'2-digit'})}setRefreshSpinning(false)}).catch(function(){setRefreshSpinning(false);var list=el('notifList');if(list)list.innerHTML='<div class="nb-empty"><i class="bi bi-wifi-off"></i><p>Could not load<br><small>Check connection</small></p></div>'})}

    function applyTab(tab){_tab=tab;_filtered=(tab==='all')?_all:_all.filter(function(n){return n.tab===tab});render(_filtered)}
    function switchTab(tab,btn){_tab=tab;document.querySelectorAll('.nb-tab').forEach(function(t){t.classList.remove('active')});if(btn)btn.classList.add('active');applyTab(tab)}

    function onItemClick(itemEl){var id=itemEl.dataset.id;var url=itemEl.dataset.url;if(itemEl.classList.contains('nb-unread')){itemEl.classList.remove('nb-unread');itemEl.style.borderLeft='none';var dot=itemEl.querySelector('.nb-unread-dot');if(dot)dot.remove();_all.forEach(function(n){if(String(n.id)===String(id))n.is_read=true});dismissOne(id);if(/^\d+$/.test(String(id))){fetch(ajaxUrl('nb_mark_read','id='+encodeURIComponent(id)),{credentials:'same-origin'}).catch(function(){})}setBadge(countUndismissed(_all))}if(url&&url!=='#'){setTimeout(function(){window.location.href=url},120)}}

    function markAllRead(){document.querySelectorAll('#notifList .nb-item.nb-unread').forEach(function(item){item.classList.remove('nb-unread');item.style.borderLeft='none';var dot=item.querySelector('.nb-unread-dot');if(dot)dot.remove()});_all.forEach(function(n){n.is_read=true});fetch(ajaxUrl('nb_mark_all_read'),{credentials:'same-origin'}).catch(function(){});setTimeout(function(){fetch(ajaxUrl('nb_count'),{credentials:'same-origin'}).then(function(r){return r.json()}).then(function(d){setBadge(d.count||0)}).catch(function(){setBadge(0)})},400);_loaded=false}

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
   Reads SYSTEM_HOTKEYS (JSON-injected from DB) and registers each
   active combination as a keydown listener.
   Falls back to legacy hard-coded shortcuts if the table is empty.
   Only fires for authenticated admin sessions (PHP already guards the
   page; JS adds an extra layer by reading the injected data).
══════════════════════════════════════════════════════════════════════ */
(function () {
    'use strict';

    /* ── Resolve admin base path so navigation URLs work from any page ── */
    var _script = window.location.pathname;
    var _adminBase = '';
    if (_script.indexOf('/admin/') !== -1) {
        _adminBase = _script.substring(0, _script.indexOf('/admin/') + 7);
    } else if (_script.indexOf('/staff/') !== -1) {
        _adminBase = _script.substring(0, _script.indexOf('/staff/') + 7);
    }

    /* ── Special function keys (handled in JS, not via URL navigation) ── */
    var SPECIAL_ACTIONS = {
        'search_records': function () {
            var inp = document.getElementById('globalSearch');
            if (inp) { inp.focus(); inp.select(); }
        },
        'lock_screen': function () {
            // Optional: show a lock overlay or redirect to a lock page
            if (typeof window._lockScreen === 'function') {
                window._lockScreen();
            }
        }
    };

    /* ── Load hotkeys function (also called after AJAX save) ── */
    window.loadHotkeys = function () {
        // Remove any previously registered dynamic listener
        if (window._hkListener) {
            document.removeEventListener('keydown', window._hkListener);
        }

        var hotkeys = (typeof SYSTEM_HOTKEYS !== 'undefined' && SYSTEM_HOTKEYS.length)
            ? SYSTEM_HOTKEYS
            : [];

        /* Build a lookup map: combo-string → hotkey row */
        var hkMap = {};
        hotkeys.forEach(function (hk) {
            if (!hk.is_active || !hk.key_char) return;
            var combo = [
                hk.ctrl  ? 'ctrl'  : '',
                hk.shift ? 'shift' : '',
                hk.alt   ? 'alt'   : '',
                hk.key_char.toLowerCase()
            ].filter(Boolean).join('_');
            hkMap[combo] = hk;
        });

        window._hkListener = function (e) {
            /* Skip when typing inside inputs / textareas */
            var tag = (e.target || {}).tagName || '';
            if (['INPUT','TEXTAREA','SELECT'].indexOf(tag) !== -1) return;

            var combo = [
                e.ctrlKey  ? 'ctrl'  : '',
                e.shiftKey ? 'shift' : '',
                e.altKey   ? 'alt'   : '',
                e.key.toLowerCase()
            ].filter(Boolean).join('_');

            var hk = hkMap[combo];
            if (!hk) return;

            e.preventDefault();
            e.stopPropagation();

            var fk = hk.function_key || '';

            /* Special in-page actions */
            if (SPECIAL_ACTIONS[fk]) {
                SPECIAL_ACTIONS[fk]();
                return;
            }

            /* Navigation */
            var url = hk.url || '';
            if (!url) return;

            /* Absolute or already-rooted URL */
            if (url.indexOf('http') === 0 || url.indexOf('/') === 0) {
                window.location.href = url;
                return;
            }

            /* Relative URL — resolve from admin base */
            window.location.href = _adminBase + url;
        };

        document.addEventListener('keydown', window._hkListener);
    };

    /* ── Boot on DOM ready ── */
    document.addEventListener('DOMContentLoaded', function () {
        window.loadHotkeys();
    });

    /* ── Legacy hard-coded shims (kept for backward compatibility) ── */

    /* Ctrl+K → focus search (always active regardless of DB) */
    document.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && !e.shiftKey && !e.altKey &&
            (e.key === 'k' || e.key === 'K')) {
            var inp = document.getElementById('globalSearch');
            if (inp) { e.preventDefault(); inp.focus(); inp.select(); }
        }
    });

    /* Ctrl+Shift+P → change password (admin only, legacy) */
    document.addEventListener('keydown', function (e) {
        var modKey = e.ctrlKey || e.metaKey;
        if (modKey && e.shiftKey && (e.key === 'P' || e.key === 'p')) {
            var link = document.getElementById('changePasswordLink');
            if (link) { e.preventDefault(); window.location.href = link.href; }
        }
    });

    /* Ctrl+Shift+H → hotkey settings (admin only, legacy fallback) */
    document.addEventListener('keydown', function (e) {
        var modKey = e.ctrlKey || e.metaKey;
        if (modKey && e.shiftKey && (e.key === 'H' || e.key === 'h')) {
            var link = document.getElementById('hotkeySettingsLink');
            if (link) { e.preventDefault(); window.location.href = link.href; }
        }
    });

})(); /* ── end IIFE ── */

/* ══════════════════════════════════════════════════════════════════════
   CONTACT SUPPORT MODAL
   FIX: Uses CS_AJAX_URL (PHP-injected, resolves correctly for both
        admin and staff panels) instead of manually constructing the
        path in JS — which was broken for the staff panel.
══════════════════════════════════════════════════════════════════════ */
function csSubmitSupport() {
    var subject  = (document.getElementById('csSubjectInput')   || {}).value || '';
    var message  = (document.getElementById('csMessageInput')   || {}).value || '';
    var category = (document.getElementById('csCategorySelect') || {}).value || 'general';
    var sender   = (document.getElementById('csSenderName')     || {}).value || '';

    var errEl  = document.getElementById('csSupportError');
    var errMsg = document.getElementById('csSupportErrorMsg');
    var sucEl  = document.getElementById('csSupportSuccess');
    var sucMsg = document.getElementById('csSupportSuccessMsg');
    var btn    = document.getElementById('csSendBtn');

    // Hide previous alerts
    if (errEl) errEl.style.display = 'none';
    if (sucEl) sucEl.style.display = 'none';

    // Basic validation
    if (!subject.trim()) {
        if (errMsg) errMsg.textContent = 'Please enter a subject.';
        if (errEl)  errEl.style.display = 'block';
        var si = document.getElementById('csSubjectInput');
        if (si) si.focus();
        return;
    }
    if (!message.trim()) {
        if (errMsg) errMsg.textContent = 'Please enter your message.';
        if (errEl)  errEl.style.display = 'block';
        var mi = document.getElementById('csMessageInput');
        if (mi) mi.focus();
        return;
    }

    // Loading state
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<span class="cs-spinner"></span> Sending…';
    }

    // ── FIX: Use the PHP-resolved URL injected as CS_AJAX_URL ──────────
    // This is set in PHP above and resolves correctly from both
    // /admin/ and /staff/ pages to ../includes/contact_support_ajax.php
    var ajaxUrl = (typeof CS_AJAX_URL !== 'undefined' && CS_AJAX_URL)
        ? CS_AJAX_URL
        : '../includes/contact_support_ajax.php';

    var formData = new FormData();
    formData.append('section',         'contact_support');
    formData.append('cs_subject',      subject.trim());
    formData.append('cs_message',      message.trim());
    formData.append('cs_category',     category);
    formData.append('cs_sender_label', sender);

    fetch(ajaxUrl, {
        method:      'POST',
        body:        formData,
        credentials: 'same-origin'
    })
    .then(function(r) { return r.json(); })
    .then(function(d) {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-send-fill"></i> Send Message';
        }
        if (d && d.success) {
            if (sucMsg) sucMsg.textContent = d.message || 'Your message has been sent successfully.';
            if (sucEl)  sucEl.style.display = 'block';
            // Reset fields
            var sf = document.getElementById('csSubjectInput');
            var mf = document.getElementById('csMessageInput');
            var cf = document.getElementById('csCategorySelect');
            if (sf) sf.value = '';
            if (mf) mf.value = '';
            if (cf) cf.value = 'general';
            // Auto-close after 2.8 s
            setTimeout(function() {
                var modalEl = document.getElementById('contactSupportModal');
                if (modalEl) {
                    var modal = bootstrap.Modal.getInstance(modalEl);
                    if (modal) modal.hide();
                }
                if (sucEl) sucEl.style.display = 'none';
            }, 2800);
        } else {
            if (errMsg) errMsg.textContent = (d && d.message) ? d.message : 'Failed to send. Please try again.';
            if (errEl)  errEl.style.display = 'block';
        }
    })
    .catch(function() {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-send-fill"></i> Send Message';
        }
        if (errMsg) errMsg.textContent = 'Network error. Please check your connection.';
        if (errEl)  errEl.style.display = 'block';
    });
}

// Reset modal state each time it is opened
document.addEventListener('DOMContentLoaded', function() {
    var csModal = document.getElementById('contactSupportModal');
    if (csModal) {
        csModal.addEventListener('show.bs.modal', function() {
            var errEl = document.getElementById('csSupportError');
            var sucEl = document.getElementById('csSupportSuccess');
            var btn   = document.getElementById('csSendBtn');
            if (errEl) errEl.style.display = 'none';
            if (sucEl) sucEl.style.display = 'none';
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = '<i class="bi bi-send-fill"></i> Send Message';
            }
        });
    }
});

</script>