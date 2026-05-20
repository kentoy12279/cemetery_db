/**
 * admin_hotkey.js — Secure Admin Hotkey Navigation Engine
 * Cemetery Records and Payment Management System
 *
 * Place this file at:  assets/js/admin_hotkey.js
 * Include on EVERY page (admin, auth, index) with a single <script> tag:
 *   <script src="[relative-path]/assets/js/admin_hotkey.js"></script>
 *
 * Behaviour:
 *  • Loads the admin's saved hotkey from the server (hotkey_check.php).
 *  • On keypress match:
 *      - If admin session active  → redirect to /admin/dashboard.php
 *      - If session timed out     → redirect to /auth/admin_login.php?reason=timeout
 *      - If not logged in         → redirect to /auth/admin_login.php
 *  • NEVER bypasses authentication — every press re-validates server-side.
 *  • Inactivity timeout is enforced in hotkey_check.php (20 min).
 */

(function () {
    'use strict';

    // ── Resolve paths relative to the current page location ──────────────────
    // Works from: root (index.php), auth/, admin/, staff/
    const depth = (function () {
        const p = window.location.pathname;
        const parts = p.split('/').filter(Boolean);
        // Find how deep we are by looking for known folder names
        const knownDirs = ['auth', 'admin', 'staff'];
        for (let i = parts.length - 1; i >= 0; i--) {
            if (knownDirs.includes(parts[i])) return 1; // one level deep
        }
        return 0; // root level
    })();

    const base        = depth === 0 ? '' : '../';
    const CHECK_URL   = base + 'auth/hotkey_check.php';
    const DASH_URL    = base + 'admin/dashboard.php';
    const LOGIN_URL   = base + 'auth/admin_login.php';

    // ── State ────────────────────────────────────────────────────────────────
    let parsedHotkey = { ctrl: false, alt: false, shift: false, key: 'a' };
    let isReady      = false;

    // ── Parse "ctrl+shift+a" → object ───────────────────────────────────────
    function parseHotkey(str) {
        const parts = (str || 'ctrl+shift+a').toLowerCase().split('+');
        const hk    = { ctrl: false, alt: false, shift: false, key: null };
        parts.forEach(function (p) {
            if (p === 'ctrl')       hk.ctrl  = true;
            else if (p === 'alt')   hk.alt   = true;
            else if (p === 'shift') hk.shift = true;
            else                    hk.key   = p;
        });
        return hk;
    }

    // ── Match KeyboardEvent against stored hotkey ────────────────────────────
    function matchesHotkey(e) {
        if (!!parsedHotkey.ctrl  !== e.ctrlKey)  return false;
        if (!!parsedHotkey.alt   !== e.altKey)   return false;
        if (!!parsedHotkey.shift !== e.shiftKey) return false;
        return e.key.toLowerCase() === parsedHotkey.key;
    }

    // ── Fetch session state + hotkey from server ─────────────────────────────
    function loadState(callback) {
        var xhr = new XMLHttpRequest();
        xhr.open('GET', CHECK_URL + '?_=' + Date.now(), true);
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4) return;
            try {
                var data = JSON.parse(xhr.responseText);
                parsedHotkey = parseHotkey(data.hotkey || 'ctrl+shift+a');
                isReady = true;
                if (callback) callback(data);
            } catch (err) {
                parsedHotkey = parseHotkey('ctrl+shift+a');
                isReady = true;
                if (callback) callback({ loggedIn: false, role: null });
            }
        };
        xhr.send();
    }

    // ── Toast notification (no external dependencies) ────────────────────────
    function showToast(msg, type) {
        var old = document.getElementById('_adm_hk_toast');
        if (old) old.parentNode.removeChild(old);

        var gold   = 'rgba(250,204,21,';
        var red    = 'rgba(239,68,68,';
        var isInfo = type === 'info';
        var color  = isInfo ? gold : red;

        var t = document.createElement('div');
        t.id = '_adm_hk_toast';
        t.style.cssText = [
            'position:fixed;top:1.25rem;right:1.25rem;z-index:99999',
            'background:' + (isInfo ? 'linear-gradient(135deg,' + gold + '0.14),rgba(234,179,8,0.09))' : 'linear-gradient(135deg,' + red + '0.16),rgba(185,28,28,0.1))'),
            'border:1px solid ' + color + '0.4)',
            'border-radius:12px;padding:.8rem 1.2rem',
            'color:' + (isInfo ? '#facc15' : '#fca5a5'),
            'font-size:.85rem;font-family:Inter,system-ui,sans-serif;font-weight:500',
            'box-shadow:0 8px 28px rgba(0,0,0,.55)',
            'display:flex;align-items:center;gap:.55rem',
            'backdrop-filter:blur(12px)',
            'animation:_hkIn .22s ease both',
        ].join(';');

        // Inject keyframe once
        if (!document.getElementById('_hk_style')) {
            var s = document.createElement('style');
            s.id = '_hk_style';
            s.textContent = '@keyframes _hkIn{from{opacity:0;transform:translateY(-8px)}to{opacity:1;transform:translateY(0)}}';
            document.head.appendChild(s);
        }

        var icon = document.createElement('i');
        icon.className = isInfo ? 'fas fa-bolt' : 'fas fa-lock';
        icon.style.fontSize = '.85rem';

        var text = document.createElement('span');
        text.innerHTML = msg;

        t.appendChild(icon);
        t.appendChild(text);
        document.body.appendChild(t);
        setTimeout(function () { if (t.parentNode) t.parentNode.removeChild(t); }, 2800);
    }

    // ── Keydown handler ──────────────────────────────────────────────────────
    document.addEventListener('keydown', function (e) {
        if (!isReady)             return;
        if (!matchesHotkey(e))    return;

        e.preventDefault();

        // Re-validate session on every press (security: session may have expired)
        loadState(function (state) {
            if (state.loggedIn && state.role === 'admin') {
                showToast('Opening Admin Dashboard&hellip;', 'info');
                setTimeout(function () { window.location.href = DASH_URL; }, 280);
            } else if (state.reason === 'timeout') {
                showToast('Session expired &mdash; redirecting to login&hellip;', 'error');
                setTimeout(function () { window.location.href = LOGIN_URL + '?reason=timeout'; }, 600);
            } else {
                showToast('Not logged in &mdash; redirecting to Admin Login&hellip;', 'error');
                setTimeout(function () { window.location.href = LOGIN_URL; }, 420);
            }
        });
    }, false);

    // ── Public reload hook (called by hotkey settings page after save) ────────
    window.AdminHotkey = {
        reload: function () {
            isReady = false;
            loadState(function () {});
        }
    };

    // ── Pre-load hotkey on page ready (non-blocking) ─────────────────────────
    loadState(function () {});

})();