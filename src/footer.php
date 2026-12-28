        </main>
    </div>

    <script>
        // Global SweetAlert2 defaults — matched to FL-CLAIM Design System
        if (typeof Swal !== 'undefined') {
            const swalDefaults = {
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'cc-btn cc-btn-primary',
                    cancelButton: 'cc-btn cc-btn-ghost mr-2',
                },
                buttonsStyling: false,
            };
            const _origFire = Swal.fire.bind(Swal);
            Swal.fire = (...args) => {
                const opts = (typeof args[0] === 'string' || typeof args[0] === 'number')
                    ? { title: String(args[0]), text: args[1] !== undefined ? String(args[1]) : undefined, icon: args[2] }
                    : (args[0] || {});
                const merged = Object.assign({}, swalDefaults, opts);
                merged.customClass = Object.assign({}, swalDefaults.customClass, opts.customClass || {});
                return _origFire(merged);
            };
        }

        function showAlert(icon, title, text, confirmButtonText = 'ตกลง') {
            return Swal.fire({ icon, title, text, confirmButtonText });
        }

        /**
         * Global Alert Helper (แทน window.alert)
         * @param {string} message
         * @param {'info'|'success'|'warning'|'error'} [type='info']
         * @param {string} [title='']
         */
        window.pmAlert = function(message, type = 'info', title = '') {
            if (typeof Swal === 'undefined') {
                window.alert(message);
                return Promise.resolve();
            }
            const defaultTitles = {
                success: 'สำเร็จ',
                warning: 'แจ้งเตือน',
                error: 'เกิดข้อผิดพลาด',
                info: 'ข้อมูล',
            };
            return Swal.fire({
                icon: type,
                title: title || defaultTitles[type] || 'แจ้งเตือน',
                text: message,
                confirmButtonText: 'ตกลง',
            });
        };

        /**
         * Global Confirm Helper (แทน window.confirm) — คืน Promise<boolean>
         * @param {string} message
         * @param {{ title?: string, confirmText?: string, cancelText?: string, danger?: boolean, icon?: string }} [opts]
         */
        window.pmConfirm = function(message, opts = {}) {
            if (typeof Swal === 'undefined') {
                return Promise.resolve(window.confirm(message));
            }
            const isDanger = !!opts.danger;
            return Swal.fire({
                icon: opts.icon || (isDanger ? 'warning' : 'question'),
                title: opts.title || (isDanger ? 'ยืนยันการดำเนินการ' : 'ยืนยัน'),
                text: message,
                showCancelButton: true,
                confirmButtonText: opts.confirmText || (isDanger ? 'ยืนยัน' : 'ตกลง'),
                cancelButtonText: opts.cancelText || 'ยกเลิก',
                customClass: {
                    confirmButton: isDanger ? 'cc-btn cc-btn-danger' : 'cc-btn cc-btn-primary',
                    cancelButton: 'cc-btn cc-btn-ghost mr-2',
                },
            }).then((r) => !!r.isConfirmed);
        };

        function confirmDelete(message, callback) {
            window.pmConfirm(message || 'คุณแน่ใจว่าต้องการลบข้อมูลนี้?', {
                title: 'ยืนยันการลบ',
                confirmText: 'ลบข้อมูล',
                danger: true,
            }).then((ok) => {
                if (ok && typeof callback === 'function') callback();
            });
        }

        function setLoading(button, isLoading) {
            if (!button) return;
            if (isLoading) {
                button.dataset.originalHtml = button.innerHTML;
                button.disabled = true;
                button.innerHTML = '<i class="fa-solid fa-circle-notch fa-spin mr-2"></i>กำลังประมวลผล...';
                button.classList.add('opacity-60', 'cursor-not-allowed');
            } else {
                button.disabled = false;
                if (button.dataset.originalHtml) button.innerHTML = button.dataset.originalHtml;
                button.classList.remove('opacity-60', 'cursor-not-allowed');
            }
        }

        document.addEventListener('DOMContentLoaded', function() {
            // Real-time clock
            function updateClock() {
                const now = new Date();
                const time = now.toLocaleTimeString('th-TH', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
                const date = now.toLocaleDateString('th-TH', { day: '2-digit', month: 'short', year: 'numeric' });
                const el = document.getElementById('realTimeClock');
                if (el) el.textContent = `${date} · ${time}`;
            }
            setInterval(updateClock, 1000);
            updateClock();

            // Scroll to top button (hidden when printing)
            const scrollBtn = document.createElement('button');
            scrollBtn.id = 'scrollBtn';
            scrollBtn.type = 'button';
            scrollBtn.innerHTML = '<i class="fa-solid fa-arrow-up text-sm"></i>';
            scrollBtn.className = 'fl-grad fixed bottom-6 right-6 w-10 h-10 rounded-full shadow-card-hover transition-all opacity-0 pointer-events-none translate-y-2 z-50 flex items-center justify-center no-print print:hidden';
            scrollBtn.setAttribute('title', 'กลับขึ้นบน');
            scrollBtn.setAttribute('aria-label', 'กลับขึ้นบน');
            scrollBtn.addEventListener('click', () => {
                const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                window.scrollTo({ top: 0, behavior: reduce ? 'auto' : 'smooth' });
            });
            document.body.appendChild(scrollBtn);
            window.addEventListener('scroll', () => {
                if (window.pageYOffset > 300) {
                    scrollBtn.classList.remove('opacity-0', 'pointer-events-none', 'translate-y-2');
                    scrollBtn.classList.add('opacity-100');
                } else {
                    scrollBtn.classList.add('opacity-0', 'pointer-events-none', 'translate-y-2');
                    scrollBtn.classList.remove('opacity-100');
                }
            });

            // Keyboard: Cmd/Ctrl + K — focus search if exists
            document.addEventListener('keydown', function(e) {
                if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
                    const search = document.querySelector('input[type="search"], input[name="search"], input[name="q"]');
                    if (search) { e.preventDefault(); search.focus(); }
                }
                if (e.key === 'Escape') {
                    document.querySelectorAll('.modal-open:not(.hidden)').forEach(m => m.classList.add('hidden'));
                }
            });

            // Auto-resize textareas
            document.querySelectorAll('textarea').forEach(t => {
                const resize = () => { t.style.height = 'auto'; t.style.height = (t.scrollHeight) + 'px'; };
                t.addEventListener('input', resize);
                resize();
            });
        });

        // Utilities
        window.utils = {
            formatNumber: (n) => new Intl.NumberFormat('th-TH').format(n),
            formatDate: (d) => new Date(d).toLocaleDateString('th-TH', { day:'2-digit', month:'2-digit', year:'numeric' }),
            formatDateTime: (d) => new Date(d).toLocaleDateString('th-TH', { day:'2-digit', month:'2-digit', year:'numeric', hour:'2-digit', minute:'2-digit' }),
            debounce: (fn, wait) => { let t; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), wait); }; },
            copy: (text) => navigator.clipboard.writeText(text)
                .then(() => showAlert('success', 'คัดลอกแล้ว', 'คัดลอกข้อมูลไปยังคลิปบอร์ดแล้ว'))
                .catch(() => showAlert('error', 'ผิดพลาด', 'ไม่สามารถคัดลอกข้อมูลได้')),
        };
    </script>

    <?php
    $thaiDatePath   = __DIR__ . '/../public/assets/js/fl_thai_date.js';
    $thaiDateVer    = file_exists($thaiDatePath) ? filemtime($thaiDatePath) : '1';
    $filePickerPath = __DIR__ . '/../public/assets/js/fl_file_picker.js';
    $filePickerVer  = file_exists($filePickerPath) ? filemtime($filePickerPath) : '1';
    $respTablePath  = __DIR__ . '/../public/assets/js/fl_responsive_tables.js';
    $respTableVer   = file_exists($respTablePath) ? filemtime($respTablePath) : '1';
    $scriptPath     = __DIR__ . '/../public/assets/js/script.js';
    $scriptVer      = file_exists($scriptPath) ? filemtime($scriptPath) : '1';
    $swPath         = __DIR__ . '/../public/sw.js';
    $swVer          = file_exists($swPath) ? filemtime($swPath) : '1';
    ?>
    <script src="assets/js/fl_thai_date.js?v=<?php echo $thaiDateVer; ?>"></script>
    <script src="assets/js/fl_file_picker.js?v=<?php echo $filePickerVer; ?>"></script>
    <script src="assets/js/fl_responsive_tables.js?v=<?php echo $respTableVer; ?>"></script>
    <script src="assets/js/script.js?v=<?php echo $scriptVer; ?>" onerror="this.remove()"></script>

    <!-- PWA: Service Worker + Install Prompt -->
    <script>
    (function() {
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', () => {
                navigator.serviceWorker.register('sw.js?v=<?php echo $swVer; ?>')
                    .catch((err) => console.warn('SW registration failed:', err));
            });
        }

        let deferredPrompt = null;
        const installBtn = document.getElementById('pwaInstallBtn');

        window.addEventListener('beforeinstallprompt', (e) => {
            e.preventDefault();
            deferredPrompt = e;
            if (installBtn) installBtn.style.display = 'inline-flex';
        });

        installBtn?.addEventListener('click', async () => {
            if (!deferredPrompt) return;
            if (installBtn) installBtn.style.display = 'none';
            deferredPrompt.prompt();
            await deferredPrompt.userChoice;
            deferredPrompt = null;
        });

        window.addEventListener('appinstalled', () => {
            if (installBtn) installBtn.style.display = 'none';
            deferredPrompt = null;
        });
    })();
    </script>
</body>
</html>
