// assets/js/script.js - Custom JavaScript for Computer Management System

class ComputerManagementSystem {
    constructor() {
        this.init();
    }

    init() {
        this.setupEventListeners();
        this.setupKeyboardShortcuts();
        this.setupPrintFunctionality();
        this.setupExportFunctionality();
        this.setupTableEnhancements();
        this.setupFormEnhancements();
    }

    setupEventListeners() {
        // Auto-submit forms when select changes (for filters)
        const autoSubmitSelects = document.querySelectorAll('select[data-auto-submit]');
        autoSubmitSelects.forEach(select => {
            select.addEventListener('change', function() {
                this.form.submit();
            });
        });

        // Confirm before leaving page with unsaved changes
        window.addEventListener('beforeunload', (e) => {
            const forms = document.querySelectorAll('form');
            let hasUnsavedChanges = false;

            forms.forEach(form => {
                if (this.hasFormChanged(form)) {
                    hasUnsavedChanges = true;
                }
            });

            if (hasUnsavedChanges) {
                e.preventDefault();
                e.returnValue = 'คุณมีข้อมูลที่ยังไม่ได้บันทึก ต้องการออกจากหน้านี้จริงหรือไม่?';
            }
        });

        // Enhanced search functionality
        const searchInputs = document.querySelectorAll('input[type="search"], input[name="search"]');
        searchInputs.forEach(input => {
            input.addEventListener('input', this.debounce((e) => {
                this.handleSearch(e.target.value);
            }, 300));
        });

        // Quick actions for table rows — disabled (method ถูก comment ออก)
        // this.setupQuickActions();
    }

    setupKeyboardShortcuts() {
        document.addEventListener('keydown', (e) => {
            // Escape to close open modals (do NOT hijack Ctrl+F / Ctrl+N or clear/submit search forms)
            if (e.key === 'Escape') {
                document.querySelectorAll('[data-modal]:not(.hidden)').forEach(modal => {
                    if (window.ModalA11y) window.ModalA11y.close(modal);
                    else modal.classList.add('hidden');
                });
            }
        });
    }

    setupPrintFunctionality() {
        // Add print styles dynamically
        const printStyle = document.createElement('style');
        printStyle.innerHTML = `
            @media print {
                .no-print, .sidebar, .d-print-none, .btn, .bg-blue-600, nav, header,
                .pagination, .search-box, .filter-section, .action-buttons {
                    display: none !important;
                }
                .main-content {
                    margin-left: 0 !important;
                    width: 100% !important;
                }
                .bg-gray-50, .bg-white {
                    background: white !important;
                }
                .shadow-sm, .shadow-lg {
                    box-shadow: none !important;
                }
                .border {
                    border: 1px solid #ddd !important;
                }
                .text-blue-600, .text-green-600, .text-red-600, .text-yellow-600 {
                    color: black !important;
                }
                table {
                    width: 100% !important;
                    border-collapse: collapse !important;
                    break-inside: avoid;
                }
                thead {
                    display: table-header-group;
                    background: #f5f5f5 !important;
                }
                tr {
                    break-inside: avoid;
                }
                th, td {
                    border: 1px solid #ddd !important;
                    padding: 8px !important;
                }
                .badge, .status-badge {
                    border: 1px solid #333 !important;
                    background: #f5f5f5 !important;
                    color: #333 !important;
                }
            }
        `;
        document.head.appendChild(printStyle);
    }

    setupExportFunctionality() {
        // Opt-in export confirmation via data-confirm-export attribute
        const exportButtons = document.querySelectorAll('a[data-confirm-export]');
        exportButtons.forEach(button => {
            button.addEventListener('click', (e) => {
                e.preventDefault();
                const url = button.getAttribute('href');

                Swal.fire({
                    title: 'ส่งออกข้อมูล',
                    text: 'คุณต้องการส่งออกข้อมูลเป็นไฟล์ Excel หรือไม่?',
                    icon: 'question',
                    showCancelButton: true,
                    confirmButtonText: 'ส่งออก',
                    cancelButtonText: 'ยกเลิก',
                    confirmButtonColor: '#10b981',
                    cancelButtonColor: '#6b7280',
                    customClass: {
                        popup: 'rounded-xl'
                    }
                }).then((result) => {
                    if (result.isConfirmed) {
                        this.exportToExcel(url, button);
                    }
                });
            });
        });
    }

    setupTableEnhancements() {
        // Sortable tables (opt-in via data-sortable)
        this.makeTablesSortable();
    }

    setupFormEnhancements() {
        // Auto-resize textareas
        const textareas = document.querySelectorAll('textarea');
        textareas.forEach(textarea => {
            textarea.addEventListener('input', function() {
                this.style.height = 'auto';
                this.style.height = (this.scrollHeight) + 'px';
            });

            // Trigger initial resize
            setTimeout(() => {
                textarea.style.height = 'auto';
                textarea.style.height = (textarea.scrollHeight) + 'px';
            }, 100);
        });

        // Enhanced file inputs
        const fileInputs = document.querySelectorAll('input[type="file"]');
        fileInputs.forEach(input => {
            input.addEventListener('change', function() {
                const fileName = this.files[0]?.name || 'ไม่ได้เลือกไฟล์';
                const label = this.nextElementSibling?.querySelector('.file-name') ||
                            this.parentNode.querySelector('.file-name');
                if (label) {
                    label.textContent = fileName;
                }
            });
        });

        // Form validation enhancements
        const forms = document.querySelectorAll('form');
        forms.forEach(form => {
            form.addEventListener('submit', (e) => {
                if (!this.validateForm(form)) {
                    e.preventDefault();
                    this.showFormErrors(form);
                }
            });
        });
    }

    // setupQuickActions() {
    //     // Add quick action buttons to table
    //     const tables = document.querySelectorAll('table');
    //     tables.forEach(table => {
    //         const thead = table.querySelector('thead tr');
    //         if (thead && !thead.querySelector('.quick-actions')) {
    //             const actionsTh = document.createElement('th');
    //             actionsTh.className = 'px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider quick-actions';
    //             actionsTh.textContent = 'การดำเนินการด่วน';
    //             thead.appendChild(actionsTh);
    //         }

    //         const tbodyRows = table.querySelectorAll('tbody tr');
    //         tbodyRows.forEach(row => {
    //             if (!row.querySelector('.quick-actions')) {
    //                 const actionsTd = document.createElement('td');
    //                 actionsTd.className = 'px-6 py-4 whitespace-nowrap text-sm font-medium quick-actions';
                    
    //                 const quickBtn = document.createElement('button');
    //                 quickBtn.className = 'inline-flex items-center px-2 py-1 bg-gray-100 text-gray-700 rounded hover:bg-gray-200 transition-colors';
    //                 quickBtn.innerHTML = '<i class="fas fa-bolt text-xs"></i>';
    //                 quickBtn.title = 'การดำเนินการด่วน (คลิกขวา)';
                    
    //                 actionsTd.appendChild(quickBtn);
    //                 row.appendChild(actionsTd);

    //                 // Right-click context menu
    //                 this.setupContextMenu(row, quickBtn);
    //             }
    //         });
    //     });
    // }

    // setupContextMenu(row, button) {
    //     row.addEventListener('contextmenu', (e) => {
    //         e.preventDefault();
    //         this.showContextMenu(e, row);
    //     });

    //     button.addEventListener('click', (e) => {
    //         e.preventDefault();
    //         this.showContextMenu(e, row);
    //     });
    // }

    // showContextMenu(e, row) {
    //     // Remove existing context menu
    //     const existingMenu = document.querySelector('.context-menu');
    //     if (existingMenu) {
    //         existingMenu.remove();
    //     }

    //     const menu = document.createElement('div');
    //     menu.className = 'context-menu fixed bg-white shadow-lg rounded-lg border border-gray-200 z-50 py-1';
    //     menu.style.left = e.pageX + 'px';
    //     menu.style.top = e.pageY + 'px';

    //     const actions = [
    //         { icon: 'fa-edit', text: 'แก้ไข', action: () => this.editRow(row) },
    //         { icon: 'fa-tools', text: 'ส่งซ่อม', action: () => this.repairRow(row) },
    //         { icon: 'fa-copy', text: 'คัดลอกเลข ครุภัณฑ์', action: () => this.copySerialNumber(row) },
    //         { icon: 'fa-eye', text: 'ดูรายละเอียด', action: () => this.viewDetails(row) }
    //     ];

    //     actions.forEach(action => {
    //         const item = document.createElement('button');
    //         item.className = 'w-full text-left px-4 py-2 hover:bg-gray-100 transition-colors flex items-center';
    //         item.innerHTML = `<i class="fas ${action.icon} mr-2 text-gray-600"></i>${action.text}`;
    //         item.addEventListener('click', action.action);
    //         menu.appendChild(item);
    //     });

    //     // Close menu when clicking outside
    //     setTimeout(() => {
    //         const closeMenu = (e) => {
    //             if (!menu.contains(e.target)) {
    //                 menu.remove();
    //                 document.removeEventListener('click', closeMenu);
    //             }
    //         };
    //         document.addEventListener('click', closeMenu);
    //     }, 100);
    // }

    // Utility methods
    debounce(func, wait) {
        let timeout;
        return function executedFunction(...args) {
            const later = () => {
                clearTimeout(timeout);
                func(...args);
            };
            clearTimeout(timeout);
            timeout = setTimeout(later, wait);
        };
    }

    hasFormChanged(form) {
        const originalData = form.getAttribute('data-original-data');
        if (!originalData) return false;

        const currentData = new FormData(form);
        const currentDataString = JSON.stringify(Object.fromEntries(currentData));
        
        return originalData !== currentDataString;
    }

    markFormAsPristine(form) {
        const formData = new FormData(form);
        form.setAttribute('data-original-data', JSON.stringify(Object.fromEntries(formData)));
    }

    handleSearch(query) {
        const tables = document.querySelectorAll('table');
        
        tables.forEach(table => {
            const rows = table.querySelectorAll('tbody tr');
            let hasVisibleRows = false;

            rows.forEach(row => {
                const text = row.textContent.toLowerCase();
                if (text.includes(query.toLowerCase())) {
                    row.style.display = '';
                    hasVisibleRows = true;
                } else {
                    row.style.display = 'none';
                }
            });

            // Show/hide no results message
            const noResultsRow = table.querySelector('.no-results');
            if (noResultsRow) {
                noResultsRow.style.display = hasVisibleRows ? 'none' : '';
            }
        });
    }

    // Action methods
    editRow(row) {
        const editButton = row.querySelector('a[href*="edit"], button[onclick*="edit"]');
        if (editButton) editButton.click();
    }

    repairRow(row) {
        const repairButton = row.querySelector('a[href*="repair"], button[onclick*="repair"]');
        if (repairButton) {
            repairButton.click();
        } else {
            // Fallback: redirect to repair page with asset ID
            const assetId = row.dataset.id || this.extractIdFromRow(row);
            if (assetId) {
                window.location.href = `repair.php?asset_id=${assetId}`;
            }
        }
    }

    copySerialNumber(row) {
        const serialElement = row.querySelector('[class*="font-mono"], .serial-number');
        if (serialElement) {
            const serialNumber = serialElement.textContent.trim();
            navigator.clipboard.writeText(serialNumber).then(() => {
                this.showNotification(`คัดลอกเลข ครุภัณฑ์ "${serialNumber}" เรียบร้อยแล้ว`, 'success');
            });
        }
    }

    viewDetails(row) {
        // Implement detail view modal
        const computerId = row.dataset.id || this.extractIdFromRow(row);
        if (computerId) {
            this.showComputerDetails(computerId);
        }
    }

    extractIdFromRow(row) {
        const link = row.querySelector('a[href*="id="]');
        if (link) {
            const match = link.href.match(/id=(\d+)/);
            return match ? match[1] : null;
        }
        return null;
    }

    showComputerDetails(computerId) {
        // You can implement an AJAX call here to fetch computer details
        this.showNotification('กำลังโหลดรายละเอียด...', 'info');
        // Example: fetch(`/api/computers/${computerId}`).then(...)
    }

    makeTablesSortable() {
        const tables = document.querySelectorAll('table[data-sortable]');
        tables.forEach(table => {
            const headers = table.querySelectorAll('thead th');
            headers.forEach((header, index) => {
                if (!header.classList.contains('no-sort')) {
                    header.style.cursor = 'pointer';
                    header.addEventListener('click', () => {
                        this.sortTable(table, index);
                    });
                }
            });
        });
    }

    sortTable(table, columnIndex) {
        const tbody = table.querySelector('tbody');
        if (!tbody) return;
        const rows = Array.from(tbody.querySelectorAll('tr')).filter(r => r.cells && r.cells.length > columnIndex);
        if (rows.length <= 1) return;
        const isNumeric = this.isColumnNumeric(table, columnIndex);

        rows.sort((a, b) => {
            const aValue = (a.cells[columnIndex]?.textContent || '').trim();
            const bValue = (b.cells[columnIndex]?.textContent || '').trim();

            if (isNumeric) {
                return (parseFloat(aValue) || 0) - (parseFloat(bValue) || 0);
            } else {
                return aValue.localeCompare(bValue, 'th');
            }
        });

        rows.forEach(row => tbody.appendChild(row));
    }

    isColumnNumeric(table, columnIndex) {
        const sampleCell = table.querySelector(`tbody tr td:nth-child(${columnIndex + 1})`);
        if (sampleCell) {
            const text = sampleCell.textContent.trim();
            return !isNaN(text) && !isNaN(parseFloat(text));
        }
        return false;
    }

    validateForm(form) {
        let isValid = true;
        const requiredFields = form.querySelectorAll('[required]');
        
        requiredFields.forEach(field => {
            if (!field.value.trim()) {
                isValid = false;
                field.classList.add('border-red-500');
            } else {
                field.classList.remove('border-red-500');
            }
        });

        return isValid;
    }

    showFormErrors(form) {
        this.showNotification('กรุณากรอกข้อมูลในช่องที่กำหนดให้ครบถ้วน', 'error');
        
        // Scroll to first error
        const firstError = form.querySelector('.border-red-500');
        if (firstError) {
            firstError.scrollIntoView({ behavior: 'smooth', block: 'center' });
            firstError.focus();
        }
    }

    // Public methods
    showLoading(selector, message = 'กำลังประมวลผล...') {
        const element = document.querySelector(selector);
        if (element) {
            const originalHTML = element.innerHTML;
            element.setAttribute('data-original-html', originalHTML);
            element.innerHTML = `<i class="fas fa-spinner fa-spin mr-2"></i>${message}`;
            element.disabled = true;
            element.classList.add('opacity-50', 'cursor-not-allowed');
        }
    }

    hideLoading(selector) {
        const element = document.querySelector(selector);
        if (element && element.getAttribute('data-original-html')) {
            element.innerHTML = element.getAttribute('data-original-html');
            element.disabled = false;
            element.classList.remove('opacity-50', 'cursor-not-allowed');
        }
    }

    showNotification(message, type = 'info', duration = 5000) {
        const notification = document.createElement('div');
        notification.className = `fixed top-4 right-4 p-4 rounded-lg shadow-lg z-50 transform translate-x-full transition-transform duration-300 ${
            type === 'success' ? 'bg-green-500 text-white' :
            type === 'error' ? 'bg-red-500 text-white' :
            type === 'warning' ? 'bg-yellow-500 text-white' :
            'bg-blue-500 text-white'
        }`;

        const wrap = document.createElement('div');
        wrap.className = 'flex items-center';
        const icon = document.createElement('i');
        icon.className = `fas fa-${
            type === 'success' ? 'check-circle' :
            type === 'error' ? 'exclamation-circle' :
            type === 'warning' ? 'exclamation-triangle' :
            'info-circle'
        } mr-2`;
        const span = document.createElement('span');
        span.textContent = String(message ?? '');
        wrap.appendChild(icon);
        wrap.appendChild(span);
        notification.appendChild(wrap);

        document.body.appendChild(notification);

        // Animate in
        setTimeout(() => {
            notification.classList.remove('translate-x-full');
        }, 100);

        // Auto remove
        setTimeout(() => {
            notification.classList.add('translate-x-full');
            setTimeout(() => {
                if (notification.parentNode) {
                    notification.parentNode.removeChild(notification);
                }
            }, 300);
        }, duration);
    }

    printPage() {
        window.print();
    }

    exportToExcel(url, el) {
        if (el) {
            el.dataset.originalHtml = el.innerHTML;
            el.innerHTML = '<i class="fas fa-spinner fa-spin mr-2"></i>กำลังเตรียมไฟล์...';
            el.classList.add('opacity-50', 'pointer-events-none');
        }
        setTimeout(() => {
            window.location.href = url;
            if (el && el.dataset.originalHtml) {
                el.innerHTML = el.dataset.originalHtml;
                el.classList.remove('opacity-50', 'pointer-events-none');
            }
        }, 500);
    }
}

// Initialize the system when DOM is loaded
document.addEventListener('DOMContentLoaded', function() {
    window.cms = new ComputerManagementSystem();
    
    // Add any additional initialization code here
    console.log('ระบบจัดการครุภัณฑ์คอมพิวเตอร์พร้อมใช้งาน');
});

// Utility functions for global use — merge into window.utils (preserve footer.php's window.utils.copy)
window.utils = Object.assign(window.utils || {}, {
    formatNumber: function(num) {
        return new Intl.NumberFormat('th-TH').format(num);
    },

    formatDate: function(dateString) {
        const date = new Date(dateString);
        return date.toLocaleDateString('th-TH', {
            year: 'numeric',
            month: '2-digit',
            day: '2-digit'
        });
    },

    formatDateTime: function(dateString) {
        const date = new Date(dateString);
        return date.toLocaleDateString('th-TH', {
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit'
        });
    },

    debounce: function(func, wait) {
        let timeout;
        return function executedFunction(...args) {
            const later = () => {
                clearTimeout(timeout);
                func(...args);
            };
            clearTimeout(timeout);
            timeout = setTimeout(later, wait);
        };
    },

    copyToClipboard: function(text) {
        navigator.clipboard.writeText(text).then(() => {
            if (window.cms) {
                window.cms.showNotification('คัดลอกข้อมูลไปยังคลิปบอร์ดแล้ว', 'success');
            }
        }).catch(() => {
            if (window.cms) {
                window.cms.showNotification('ไม่สามารถคัดลอกข้อมูลได้', 'error');
            }
        });
    }
});

// Make CMS global for easy access
window.ComputerManagementSystem = ComputerManagementSystem;

// =============================================================================
// Accessible modal helper — focus trap, focus restore, scroll lock.
// Pages toggle a modal's `hidden` class; route open/close through this so
// keyboard and screen-reader users get correct dialog behavior.
//   ModalA11y.open(idOrEl[, focusTargetEl]);  ModalA11y.close(idOrEl);
// Modals must carry role="dialog" aria-modal="true" and a data-modal attribute.
// =============================================================================
window.ModalA11y = (function () {
    const FOCUSABLE = 'a[href],button:not([disabled]),input:not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])';
    const stack = [];
    let openCount = 0;

    function el(m) { return typeof m === 'string' ? document.getElementById(m) : m; }
    function visibleFocusables(modal) {
        return Array.from(modal.querySelectorAll(FOCUSABLE))
            .filter(n => n.offsetWidth || n.offsetHeight || n.getClientRects().length);
    }

    function open(modal, focusTarget) {
        modal = el(modal);
        if (!modal || !modal.classList.contains('hidden')) return;
        const lastFocused = document.activeElement;
        modal.classList.remove('hidden');
        modal.setAttribute('aria-hidden', 'false');
        openCount++;
        document.documentElement.style.overflow = 'hidden'; // scroll lock

        const trap = function (e) {
            if (e.key !== 'Tab') return;
            const f = visibleFocusables(modal);
            if (!f.length) { e.preventDefault(); modal.focus(); return; }
            const first = f[0], last = f[f.length - 1];
            const inside = modal.contains(document.activeElement);
            if (e.shiftKey && (document.activeElement === first || !inside)) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && (document.activeElement === last || !inside)) { e.preventDefault(); first.focus(); }
        };
        modal.addEventListener('keydown', trap);
        stack.push({ modal, lastFocused, trap });

        // Move focus into the dialog (provided target, else first field, else the dialog).
        const f = visibleFocusables(modal);
        setTimeout(() => {
            if (focusTarget && focusTarget.focus) focusTarget.focus();
            else if (f[0]) f[0].focus();
            else modal.focus();
        }, 0);
    }

    function close(modal) {
        modal = el(modal);
        if (!modal || modal.classList.contains('hidden')) return;
        modal.classList.add('hidden');
        modal.setAttribute('aria-hidden', 'true');
        const i = stack.findIndex(s => s.modal === modal);
        let lastFocused = null;
        if (i >= 0) {
            modal.removeEventListener('keydown', stack[i].trap);
            lastFocused = stack[i].lastFocused;
            stack.splice(i, 1);
            openCount = Math.max(0, openCount - 1);
        }
        if (openCount === 0) document.documentElement.style.overflow = '';
        if (lastFocused && lastFocused.focus) setTimeout(() => lastFocused.focus(), 0);
    }

    return { open, close };
})();