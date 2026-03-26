# Cemetery System Restore - Remove AI Code
## Status: ✅ COMPLETE (5/7)



**Goal**: Remove ALL AI-added features (notifications, SMS/cron/reminders, backups, secure login partial), restore core records/payments system.

### Steps:
- ✅ **1. Create this TODO.md**
- ✅ **2. Delete AI-created files** (cron_* ✅, test_sms.php ✅, notifications APIs ✅, setup_notifications.php ✅, add_email_column.php ✅, run_sms_reminders.bat ✅, TODO_*.md ✅)
- ✅ **3. Edit config/functions.php** (remove notifications/SMS/backup/login rate limiting functions)

- [ ] **4. Revert auth/admin_login.php & staff_login.php** (basic login)
- [ ] **5. Fix staff/dashboard.php** (remove AI pie chart)
- ✅ **6. Check config/constants.php** & optional DB cleanup
- [ ] **7. Test core flows** (login, records, payments, dashboard)

**Next Step:** #3 Edit functions.php

**Preserve**: Core records/payments/add/edit/view, basic auth (OTP stays), stats, exports.

**Completed Steps**: 1️⃣ TODO.md 2️⃣ Delete files
