        </main>
    </div>

    <?php
    // =========================================================================
    // Mobile Curved-Notch Bottom Navigation Bar + Floating Center (+) FAB
    // =========================================================================
    $__mobCurPage = isset($current_page) ? (string)$current_page : basename((string)($_SERVER['PHP_SELF'] ?? ''), '.php');
    $__mobIsMgr   = (function_exists('canManageRepairs') && canManageRepairs()) || (function_exists('can') && can('repair.repair.manage'));
    $__mobRepHref = $__mobIsMgr ? 'repair_list' : 'my_repairs';
    $__mobRepAct  = in_array($__mobCurPage, ['repair_list', 'my_repairs', 'repair', 'dashboard', 'repair_cost_report', 'pm_schedule', 'repair_locations'], true);
    $__mobHomeAct = ($__mobCurPage === 'index' && (!isset($__depth) || (int)$__depth === 0));
    $__mobProfAct = ($__mobCurPage === 'profile');
    $__mobAvUrl   = function_exists('userAvatarUrl')
        ? userAvatarUrl(function_exists('currentSessionAvatarPath') ? currentSessionAvatarPath() : ($_SESSION['avatar_path'] ?? ''))
        : '';
    $__mobCanReq  = function_exists('can') && (can('inventory.requisition.create') || can('inventory.material.view'));
    $__mobCanAst  = function_exists('can') && (can('asset.asset.create') || can('asset.asset.manage'));
    ?>
    <div id="flMobFabBackdrop" class="fl-mob-fab-backdrop no-print" aria-hidden="true"></div>
    <div id="flMobFabSheet" class="fl-mob-fab-sheet no-print" role="dialog" aria-label="ทางลัดสร้างรายการใหม่" aria-hidden="true">
        <div class="fl-mob-fab-sheet-title">ทางลัดดำเนินการด่วน</div>
        <div class="fl-mob-fab-grid">
            <a href="repair" class="fl-mob-fab-action">
                <span class="fl-mob-fab-action-ic"><i class="fa-solid fa-screwdriver-wrench"></i></span>
                <span>แจ้งซ่อมใหม่</span>
            </a>
            <a href="asset_list" class="fl-mob-fab-action">
                <span class="fl-mob-fab-action-ic"><i class="fa-solid fa-qrcode"></i></span>
                <span>ทะเบียนครุภัณฑ์</span>
            </a>
            <?php if ($__mobCanReq): ?>
            <a href="pm/inventory/requisition" class="fl-mob-fab-action">
                <span class="fl-mob-fab-action-ic"><i class="fa-solid fa-cart-flatbed"></i></span>
                <span>ขอเบิกวัสดุ</span>
            </a>
            <?php endif; ?>
            <?php if ($__mobCanAst): ?>
            <a href="asset_form" class="fl-mob-fab-action">
                <span class="fl-mob-fab-action-ic"><i class="fa-solid fa-circle-plus"></i></span>
                <span>เพิ่มครุภัณฑ์</span>
            </a>
            <?php endif; ?>
        </div>
    </div>

    <nav class="fl-mob-dock no-print" aria-label="เมนูหลักมือถือ">
        <div class="fl-mob-dock-bg" aria-hidden="true">
            <div class="fl-mob-dock-wing fl-mob-dock-wing-l"></div>
            <div class="fl-mob-dock-notch">
                <svg viewBox="0 0 104 68" preserveAspectRatio="none" focusable="false">
                    <path d="M0,0 C18,0 20,38 52,38 C84,38 86,0 104,0 L104,68 L0,68 Z" fill="var(--surface)"></path>
                    <path d="M0,0.5 C18,0.5 20,38.5 52,38.5 C84,38.5 86,0.5 104,0.5" fill="none" stroke="var(--border)" stroke-width="1"></path>
                </svg>
                <div class="fl-mob-dock-notch-fill"></div>
            </div>
            <div class="fl-mob-dock-wing fl-mob-dock-wing-r"></div>
        </div>

        <div class="fl-mob-dock-bar">
            <a href="index" class="fl-mob-dock-item<?php echo $__mobHomeAct ? ' is-active' : ''; ?>">
                <i class="fa-solid fa-house"></i>
                <span>หน้าหลัก</span>
            </a>
            <a href="<?php echo htmlspecialchars($__mobRepHref, ENT_QUOTES, 'UTF-8'); ?>" class="fl-mob-dock-item<?php echo $__mobRepAct ? ' is-active' : ''; ?>">
                <i class="fa-solid fa-screwdriver-wrench"></i>
                <span>งานซ่อม</span>
            </a>
            <div class="fl-mob-fab-wrap">
                <button type="button" id="flMobFabBtn" class="fl-mob-fab" aria-label="สร้างรายการใหม่" aria-expanded="false" aria-controls="flMobFabSheet">
                    <i class="fa-solid fa-plus"></i>
                </button>
            </div>
            <button type="button" id="flMobMenuTrigger" class="fl-mob-dock-item" aria-label="เปิดเมนูทั้งหมด">
                <i class="fa-solid fa-bars"></i>
                <span>เมนู</span>
            </button>
            <a href="profile" class="fl-mob-dock-item<?php echo $__mobProfAct ? ' is-active' : ''; ?>">
                <?php if ($__mobAvUrl !== ''): ?>
                <img src="<?php echo htmlspecialchars($__mobAvUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="" class="fl-mob-dock-avatar">
                <?php else: ?>
                <i class="fa-regular fa-circle-user"></i>
                <?php endif; ?>
                <span>โปรไฟล์</span>
            </a>
        </div>
    </nav>

    <script>
        (function () {
            const fabBtn   = document.getElementById('flMobFabBtn');
            const fabSheet = document.getElementById('flMobFabSheet');
            const backdrop = document.getElementById('flMobFabBackdrop');
            const menuBtn  = document.getElementById('flMobMenuTrigger');

            function setFabOpen(open) {
                if (!fabBtn || !fabSheet || !backdrop) return;
                fabBtn.classList.toggle('is-open', open);
                fabBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
                fabSheet.classList.toggle('is-open', open);
                fabSheet.setAttribute('aria-hidden', open ? 'false' : 'true');
                backdrop.classList.toggle('is-open', open);
                backdrop.setAttribute('aria-hidden', open ? 'false' : 'true');
            }

            if (fabBtn) {
                fabBtn.addEventListener('click', function () {
                    setFabOpen(!fabBtn.classList.contains('is-open'));
                });
            }
            if (backdrop) {
                backdrop.addEventListener('click', function () { setFabOpen(false); });
            }
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && fabBtn && fabBtn.classList.contains('is-open')) {
                    setFabOpen(false);
                }
            });
            if (menuBtn) {
                menuBtn.addEventListener('click', function () {
                    setFabOpen(false);
                    const sbToggle = document.getElementById('sidebarToggle');
                    if (sbToggle) {
                        sbToggle.click();
                    } else {
                        const sb = document.getElementById('appSidebar');
                        const sbBack = document.getElementById('sidebarBackdrop');
                        if (sb) sb.classList.toggle('open');
                        if (sbBack) sbBack.classList.toggle('hidden');
                    }
                });
            }
        })();
    </script>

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
