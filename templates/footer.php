<?php // This file is meant to be included ?>
<?php if (!isset($authPage) || !$authPage): ?>
                </div>
                <!-- End Container Fluid -->
            </main>
            
            <!-- Footer -->
            <footer class="app-footer dashboard-footer">
                <div class="container-fluid px-4">
                    <div class="row align-items-center">
                        <div class="col-md-6 text-center text-md-start">
                            <p class="mb-0">&copy; <?php echo date('Y'); ?> Cemetery Records Management System</p>
                        </div>
                        <div class="col-md-6 text-center text-md-end">
                            <small class="text-muted">Developed and Maintained by LGU: Bayan ng Oton, Iloilo</small>
                        </div>
                    </div>
                </div>
            </footer>
        </div>
        <!-- End Layout Sidenav Content -->
    </div>
    <!-- End Layout Sidenav -->
    <?php endif; ?>
    
    <!-- Bootstrap 5 JS Bundle -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
    
    <!-- Font Awesome -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/js/all.min.js"></script>
    
    <!-- Chart.js -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    
    <!-- SweetAlert2 for Confirmation Dialogs -->
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11.10.5/dist/sweetalert2.all.min.js"></script>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11.10.5/dist/sweetalert2.min.css">
    
    <!-- Sidebar Toggle Script -->
    <script>
        // Sidebar toggle functionality
        document.addEventListener('DOMContentLoaded', function() {
            const sidebarToggle = document.getElementById('sidebarToggle');
            const sidenav = document.getElementById('layoutSidenav_nav');
            
            if (sidebarToggle && sidenav) {
                sidebarToggle.addEventListener('click', function() {
                    sidenav.classList.toggle('show');
                });
                
                // Close sidebar when clicking outside on mobile
                document.addEventListener('click', function(e) {
                    if (window.innerWidth < 992) {
                        if (!sidenav.contains(e.target) && !sidebarToggle.contains(e.target)) {
                            sidenav.classList.remove('show');
                        }
                    }
                });
            }
        });
        
        // ========================================
        // NOTIFICATION BELL FUNCTIONS
        // ========================================
        
        // Bootstrap 5 dropdown event handlers
        document.addEventListener('DOMContentLoaded', function() {
            const notificationBell = document.getElementById('notificationBell');
            const notificationDropdown = document.getElementById('notificationDropdown');
            
            if (notificationBell && notificationDropdown) {
                // When dropdown is shown, load notifications
                notificationBell.addEventListener('show.bs.dropdown', function() {
                    console.log('Notification dropdown opening...');
                    loadNotifications();
                });
                
                // When dropdown is hidden
                notificationBell.addEventListener('hide.bs.dropdown', function() {
                    console.log('Notification dropdown closing...');
                });
            }
        });
        
        // Toggle notification dropdown - for compatibility with existing code
        function toggleNotificationDropdown(event) {
            if (event) {
                event.preventDefault();
                event.stopPropagation();
            }
            
            const bell = document.getElementById('notificationBell');
            if (bell) {
                // Trigger Bootstrap dropdown toggle
                bell.click();
            }
        }
        
        // Close notification dropdown
        function closeNotificationDropdown() {
            const bell = document.getElementById('notificationBell');
            if (bell) {
                // Use Bootstrap's dropdown hide method
                const dropdownInstance = bootstrap.Dropdown.getOrCreateInstance(bell);
                if (dropdownInstance) {
                    dropdownInstance.hide();
                }
            }
        }
        
        // Separate function for loading notifications
        function loadNotifications() {
            const notificationList = document.getElementById('notificationList');
            
            // Show loading state
            notificationList.innerHTML = `
                <div class="notification-loading">
                    <div class="notification-spinner"></div>
                    <p class="text-muted mb-0">Loading notifications...</p>
                </div>
            `;
            
            // Fetch notifications from API
            fetch('../api/get_notifications.php?limit=10')
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        updateNotificationUI(data.notifications, data.unread_count);
                    } else {
                        notificationList.innerHTML = `
                            <div class="notification-empty">
                                <div class="notification-empty-icon">
                                    <i class="fas fa-exclamation-circle"></i>
                                </div>
                                <p class="notification-empty-text">Error loading notifications</p>
                            </div>
                        `;
                    }
                })
                .catch(error => {
                    console.error('Error loading notifications:', error);
                    notificationList.innerHTML = `
                        <div class="notification-empty">
                            <div class="notification-empty-icon">
                                <i class="fas fa-exclamation-circle"></i>
                            </div>
                            <p class="notification-empty-text">Error loading notifications</p>
                        </div>
                    `;
                });
        }
        
        // Update notification UI
        function updateNotificationUI(notifications, unreadCount) {
            const notificationList = document.getElementById('notificationList');
            const badge = document.getElementById('notificationBadge');
            
            // Update badge count
            if (badge) {
                if (unreadCount > 0) {
                    badge.textContent = unreadCount > 99 ? '99+' : unreadCount;
                    badge.classList.remove('hidden');
                } else {
                    badge.classList.add('hidden');
                }
            }
            
            // Update notification list
            if (notifications && notifications.length > 0) {
                let html = '<ul class="notification-list">';
                
                notifications.forEach(function(notif) {
                    const iconClass = getNotificationIconClass(notif.type);
                    const iconColorClass = getNotificationIconColorClass(notif.type);
                    
                    html += `
                        <li class="notification-item ${notif.is_read ? '' : 'unread'}" 
                            onclick="handleNotificationClick(${notif.id}, '${notif.link ? notif.link.replace(/'/g, "\\'") : ''}')">
                            <div class="notification-icon ${iconColorClass}">
                                <i class="fas ${iconClass}"></i>
                            </div>
                            <div class="notification-content">
                                <div class="notification-title">${escapeHtml(notif.title)}</div>
                                <div class="notification-message">${escapeHtml(notif.message)}</div>
                                <div class="notification-time">${notif.time_ago}</div>
                            </div>
                        </li>
                    `;
                });
                
                html += '</ul>';
                notificationList.innerHTML = html;
            } else {
                notificationList.innerHTML = `
                    <div class="notification-empty">
                        <div class="notification-empty-icon">
                            <i class="fas fa-bell-slash"></i>
                        </div>
                        <p class="notification-empty-text">No notifications yet</p>
                    </div>
                `;
            }
        }
        
        // Get notification icon class based on type
        function getNotificationIconClass(type) {
            switch(type) {
                case 'payment_overdue':
                    return 'fa-exclamation-triangle';
                case 'payment_due':
                    return 'fa-clock';
                case 'staff_pending':
                    return 'fa-user-clock';
                case 'payment_confirmed':
                    return 'fa-check-circle';
                default:
                    return 'fa-bell';
            }
        }
        
        // Get notification icon color class based on type
        function getNotificationIconColorClass(type) {
            switch(type) {
                case 'payment_overdue':
                    return 'payment-overdue';
                case 'payment_due':
                    return 'payment-due';
                case 'staff_pending':
                    return 'staff-pending';
                case 'payment_confirmed':
                    return 'payment-confirmed';
                default:
                    return 'default';
            }
        }
        
        // Handle notification click
        function handleNotificationClick(notificationId, link) {
            // Close the dropdown first
            closeNotificationDropdown();
            
            // Mark as read via API
            fetch('../api/mark_notification_read.php?id=' + notificationId)
                .then(response => response.json())
                .then(data => {
                    console.log('Notification marked as read:', data);
                })
                .catch(error => console.error('Error marking notification as read:', error));
            
            // If there's a valid link, navigate to it
            if (link && link !== '' && link !== 'null' && link !== 'undefined') {
                // Use a small delay to allow dropdown to close before navigation
                setTimeout(function() {
                    // Check if link is absolute or relative
                    if (link.startsWith('http://') || link.startsWith('https://')) {
                        window.location.href = link;
                    } else {
                        // For relative links, navigate directly
                        window.location.href = link;
                    }
                }, 100);
            }
        }
        
        // Mark single notification as read (for compatibility)
        function markNotificationRead(notificationId) {
            fetch('../api/mark_notification_read.php?id=' + notificationId)
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        loadNotifications();
                    }
                })
                .catch(error => console.error('Error marking notification as read:', error));
        }
        
        // Mark all notifications as read
        function markAllNotificationsRead(event) {
            if (event) {
                event.preventDefault();
                event.stopPropagation();
            }
            
            fetch('../api/mark_all_notifications_read.php')
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        loadNotifications();
                    }
                })
                .catch(error => console.error('Error marking all notifications as read:', error));
        }
        
        // Escape HTML to prevent XSS
        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }
        
        // Close dropdown when clicking outside
        document.addEventListener('click', function(event) {
            const dropdown = document.getElementById('notificationDropdown');
            const bell = document.getElementById('notificationBell');
            
            if (dropdown && bell && !dropdown.contains(event.target) && !bell.contains(event.target)) {
                closeNotificationDropdown();
            }
        });
        
        // Prevent dropdown close when clicking inside dropdown
        document.getElementById('notificationDropdown')?.addEventListener('click', function(event) {
            event.stopPropagation();
        });
        
        // ========================================
        // CONFIRMATION DIALOG FUNCTIONS
        // ========================================
        
        // Main confirmation function using SweetAlert2
        function confirmAction(options) {
            return new Promise((resolve, reject) => {
                const defaultOptions = {
                    title: 'Are you sure?',
                    text: 'Are you sure you want to proceed?',
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonText: 'Yes, proceed',
                    cancelButtonText: 'Cancel',
                    confirmButtonColor: '#3085d6',
                    cancelButtonColor: '#d33',
                    reverseButtons: false
                };
                
                const mergedOptions = { ...defaultOptions, ...options };
                
                Swal.fire(mergedOptions).then((result) => {
                    if (result.isConfirmed) {
                        resolve(true);
                    } else if (result.isDismissed) {
                        resolve(false);
                    } else {
                        reject(result);
                    }
                });
            });
        }
        
        // Generic confirmation for buttons/links
        async function confirmActionMessage(event, message = 'Are you sure you want to proceed?', title = 'Confirm Action') {
            event.preventDefault();
            
            const result = await confirmAction({
                title: title,
                text: message,
                icon: 'warning'
            });
            
            if (result) {
                // Check if it's a form submission
                const target = event.target;
                if (target.tagName === 'FORM') {
                    target.submit();
                } else if (target.tagName === 'A') {
                    window.location.href = target.href;
                } else if (target.form) {
                    target.form.submit();
                }
            }
            
            return result;
        }
        
        // Confirmation with custom callback
        async function confirmWithCallback(event, message, callback, title = 'Confirm Action') {
            event.preventDefault();
            
            const result = await confirmAction({
                title: title,
                text: message,
                icon: 'warning'
            });
            
            if (result && typeof callback === 'function') {
                callback();
            }
            
            return result;
        }
        
        // Pre-defined confirmation types
        async function confirmDelete(event, itemName = 'this item') {
            return await confirmAction({
                title: 'Delete Confirmation',
                text: `Are you sure you want to delete ${itemName}? This action cannot be undone.`,
                icon: 'error',
                confirmButtonColor: '#d33'
            });
        }
        
        async function confirmSave(event) {
            return await confirmAction({
                title: 'Save Changes',
                text: 'Are you sure you want to save these changes?',
                icon: 'question'
            });
        }
        
        async function confirmUpdate(event) {
            return await confirmAction({
                title: 'Update Confirmation',
                text: 'Are you sure you want to update this record?',
                icon: 'question'
            });
        }
        
        async function confirmApprove(event) {
            return await confirmAction({
                title: 'Approve Confirmation',
                text: 'Are you sure you want to approve this item?',
                icon: 'info'
            });
        }
        
        async function confirmLogout(event) {
            return await confirmAction({
                title: 'Logout Confirmation',
                text: 'Are you sure you want to logout?',
                icon: 'warning'
            });
        }
        
        async function confirmImport(event) {
            return await confirmAction({
                title: 'Import Records',
                text: 'Are you sure you want to import these records? This may add new data to the system.',
                icon: 'info'
            });
        }
        
        async function confirmBackup(event, action = 'create') {
            const messages = {
                'create': 'Are you sure you want to create a backup?',
                'restore': 'Are you sure you want to restore the database? All current data will be replaced!'
            };
            
            return await confirmAction({
                title: action === 'restore' ? 'Restore Database' : 'Create Backup',
                text: messages[action] || 'Are you sure you want to proceed?',
                icon: action === 'restore' ? 'error' : 'info',
                confirmButtonColor: action === 'restore' ? '#d33' : '#3085d6'
            });
        }
        
        // Auto-initialize confirmation for elements with data attributes
        document.addEventListener('DOMContentLoaded', function() {
            // Handle elements with data-confirm attribute
            document.querySelectorAll('[data-confirm]').forEach(function(element) {
                element.addEventListener('click', function(e) {
                    const message = this.getAttribute('data-confirm') || 'Are you sure you want to proceed?';
                    const title = this.getAttribute('data-confirm-title') || 'Confirm Action';
                    
                    confirmActionMessage(e, message, title);
                });
            });
            
            // Handle delete forms with data-delete attribute
            document.querySelectorAll('[data-delete]').forEach(function(element) {
                element.addEventListener('click', function(e) {
                    const itemName = this.getAttribute('data-delete') || 'this item';
                    
                    e.preventDefault();
                    
                    confirmDelete(e, itemName).then(function(confirmed) {
                        if (confirmed) {
                            const form = element.closest('form');
                            if (form) {
                                form.submit();
                            }
                        }
                    });
                });
            });

            // ============================================================
            // FIX: .confirm-save handler — now properly submits the form
            // after the user confirms in SweetAlert2.
            // Previously it called confirmSave(e) and ignored the result.
            // ============================================================
            document.querySelectorAll('.confirm-save').forEach(function(element) {
                element.addEventListener('click', function(e) {
                    e.preventDefault(); // prevent immediate submit

                    const btn = this;

                    // Run HTML5 validation if button is inside a form
                    const form = btn.closest('form') || btn.form || null;
                    if (form && !form.checkValidity()) {
                        form.classList.add('was-validated');
                        const firstInvalid = form.querySelector(':invalid');
                        if (firstInvalid) {
                            firstInvalid.scrollIntoView({ behavior: 'smooth', block: 'center' });
                            firstInvalid.focus();
                        }
                        return;
                    }

                    // Show SweetAlert2 then submit on confirm
                    confirmSave(e).then(function(confirmed) {
                        if (confirmed) {
                            if (form) {
                                form.submit();
                            } else if (btn.tagName === 'A') {
                                window.location.href = btn.href;
                            }
                        }
                    });
                });
            });
            
            // Handle confirm-delete class
            document.querySelectorAll('.confirm-delete').forEach(function(element) {
                element.addEventListener('click', function(e) {
                    const itemName = element.getAttribute('data-item') || 'this item';
                    confirmDelete(e, itemName).then(function(confirmed) {
                        if (confirmed) {
                            const form = element.closest('form');
                            if (form) {
                                form.submit();
                            } else if (element.type === 'submit') {
                                element.click();
                            }
                        }
                    });
                });
            });
            
            // Handle confirm-logout class
            document.querySelectorAll('.confirm-logout').forEach(function(element) {
                element.addEventListener('click', function(e) {
                    confirmLogout(e).then(function(confirmed) {
                        if (confirmed) {
                            window.location.href = element.href || element.getAttribute('action');
                        }
                    });
                });
            });
            
            // Handle confirm-approve class
            document.querySelectorAll('.confirm-approve').forEach(function(element) {
                element.addEventListener('click', function(e) {
                    confirmApprove(e).then(function(confirmed) {
                        if (confirmed) {
                            const form = element.closest('form');
                            if (form) {
                                form.submit();
                            }
                        }
                    });
                });
            });
            
            // Handle confirm-backup class
            document.querySelectorAll('.confirm-backup').forEach(function(element) {
                element.addEventListener('click', function(e) {
                    const action = this.getAttribute('data-action') || 'create';
                    confirmBackup(e, action).then(function(confirmed) {
                        if (confirmed) {
                            const form = element.closest('form');
                            if (form) {
                                form.submit();
                            }
                        }
                    });
                });
            });
            
            // Handle confirm-import class
            document.querySelectorAll('.confirm-import').forEach(function(element) {
                element.addEventListener('click', function(e) {
                    confirmImportAction(e);
                });
            });
        });
        
        // Custom confirmImport function for the import button in backup page
        async function confirmImportAction(event) {
            event.preventDefault();
            
            const result = await confirmAction({
                title: 'Import Records',
                text: 'Are you sure you want to import these records? This may add new data to the system.',
                icon: 'info'
            });
            
            if (result) {
                // Trigger the actual import
                const fileInput = document.getElementById('import_file');
                if (!fileInput || !fileInput.files[0]) {
                    showMessage('Please select a file first.', 'warning');
                    return;
                }
                
                const formData = new FormData();
                formData.append('action', 'import');
                formData.append('import_file', fileInput.files[0]);
                
                // Show loading
                const btn = document.getElementById('importBtn');
                if (btn) {
                    const originalText = btn.innerHTML;
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Importing...';
                    btn.disabled = true;
                    
                    fetch('../api/import_records.php', {
                        method: 'POST',
                        body: formData
                    })
                    .then(response => response.json())
                    .then(data => {
                        btn.innerHTML = originalText;
                        btn.disabled = false;
                        
                        if (data.success) {
                            let message = '<strong>Records successfully imported!</strong><br>';
                            message += 'Imported: ' + data.imported + ' records<br>';
                            message += 'Skipped: ' + data.skipped + ' records';
                            
                            if (data.duplicates > 0) {
                                message += '<br>Duplicates found: ' + data.duplicates;
                            }
                            
                            showMessage(message, 'success');
                            
                            // Reset form
                            document.getElementById('importForm').reset();
                            document.getElementById('previewSection').style.display = 'none';
                            document.getElementById('duplicateWarnings').style.display = 'none';
                            btn.disabled = true;
                            window.previewData = null;
                            window.previewHeaders = null;
                        } else {
                            showMessage(data.error, 'danger');
                        }
                    })
                    .catch(error => {
                        btn.innerHTML = originalText;
                        btn.disabled = false;
                        showMessage('Error importing file: ' + error.message, 'danger');
                    });
                }
            }
        }
        
        // Global variables for import functionality
        window.previewData = null;
        window.previewHeaders = null;
        
        // Show message function for import operations
        function showMessage(message, type) {
            const messageDiv = document.getElementById('importMessage');
            if (messageDiv) {
                messageDiv.innerHTML = '<div class="alert alert-' + type + ' alert-dismissible fade show" role="alert">' +
                    message +
                    '<button type="button" class="btn-close" data-bs-dismiss="alert"></button>' +
                    '</div>';
            }
        }
    
</body>
</html>