# TODO — Reach 100% (a,b,c,d: Mobile, Performance, Security, Feature)

## Phase 0 — Identify exact blockers
- [ ] 0.1 Confirm security bypass in `index.php` (hidden admin access by GET).
- [ ] 0.2 Confirm credential constant `ADMIN_ACCESS_KEY` usage in `config/constants.php`.

## Phase 1 — Security hardening (highest priority)
- [ ] 1.1 Remove/disable hidden admin GET bypass in `index.php`.
- [ ] 1.2 Remove/disable `ADMIN_ACCESS_KEY` constant or make it non-credential.
- [ ] 1.3 Ensure hotkey flow requires an authenticated session only.

## Phase 2 — CSRF enforcement for all mutating endpoints
- [ ] 2.1 Add `csrfTokenField()` to all POST forms.
- [ ] 2.2 Add `validateCsrfToken()` at top of all POST handlers:
  - admin: add_payment, add_records, edit_record, unlock_record, archive_record, send_reminder_email
  - staff: add_record, add_payment, send_reminder_email, archive_record
  - ajax: contact_support_ajax
  - auth: *_create_account, *_register, *_verify_otp, *_login, logout

## Phase 3 — Performance upgrades
- [ ] 3.1 Find N+1 query hot spots in `config/functions.php` (notably history calculations).
- [ ] 3.2 Refactor heavy list endpoints to reduce per-row queries.

## Phase 4 — Mobile responsiveness fixes
- [ ] 4.1 Fix tables with hard min-width causing horizontal scroll:
  - admin/payments_history.php
  - admin/records.php
  - admin/reminders.php
  - staff/reminders.php
- [ ] 4.2 Review shared layout CSS in `templates/header.php` for overflow constraints.

## Phase 5 — Final verification
- [ ] 5.1 Mobile checks: 375px, 768px, 1440px (no horizontal scroll).
- [ ] 5.2 Security checks: CSRF blocks POST without token; hidden bypass removed.
- [ ] 5.3 Performance checks: list pages load faster on large datasets.

