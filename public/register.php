<?php
// init.php จัดการ session_set_cookie_params() + session_start() + db connection ให้แล้ว
require_once __DIR__ . '/../src/init.php';

$success = '';
$error = '';
$hospitalName   = $_SESSION['hospital_name'] ?? $GLOBALS['hospitalName'] ?? (function_exists('defaultHospitalName') ? defaultHospitalName() : 'โรงพยาบาลแก่งสนามนาง');
$departmentName = $_SESSION['department_name'] ?? $GLOBALS['departmentName'] ?? 'กลุ่มงานสุขภาพดิจิทัล';

$oldInput = ['username' => '', 'fullname' => '', 'position' => '', 'phone' => '', 'cid' => ''];

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $username      = trim($_POST['username'] ?? '');
    $passwordRaw   = $_POST['password'] ?? '';
    $fullname      = trim($_POST['fullname'] ?? '');
    $position      = trim($_POST['position'] ?? '');
    $department_id = validateDepartmentId($_POST['department_id'] ?? 0);
    $department    = $department_id ? getDepartmentNameById($department_id) : '';
    $phone         = trim($_POST['phone'] ?? '');
    $cidRaw        = trim($_POST['cid'] ?? '');
    $cidDigits     = preg_replace('/\D/', '', $cidRaw);
    $oldInput      = ['username' => $username, 'fullname' => $fullname, 'position' => $position, 'phone' => $phone, 'cid' => $cidRaw];

    // ตรวจเลขบัตรประชาชน 13 หลัก (ถ้ากรอกมา) แล้ว hash SHA-256 ทันที (ไม่เก็บเลขบัตรดิบ)
    $cidError = '';
    $hashCid  = null;
    if ($cidDigits !== '') {
        if (strlen($cidDigits) !== 13) {
            $cidError = "เลขบัตรประชาชนต้องมี 13 หลัก";
        } else {
            $sum = 0;
            for ($i = 0; $i < 12; $i++) {
                $sum += ((int)$cidDigits[$i]) * (13 - $i);
            }
            if (((11 - ($sum % 11)) % 10) !== (int)$cidDigits[12]) {
                $cidError = "เลขบัตรประชาชนไม่ถูกต้อง กรุณาตรวจสอบทั้ง 13 หลัก";
            } else {
                $hashCid = hash('sha256', $cidDigits);
            }
        }
    }

    // Rate-limit registration attempts per session (max 5 attempts / 10 min)
    $now = time();
    $_SESSION['reg_attempts'] = array_values(array_filter($_SESSION['reg_attempts'] ?? [], fn($t) => ($now - (int)$t) < 600));

    if (!verifyCsrfToken()) {
        $error = "Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่";
    } elseif (count($_SESSION['reg_attempts']) >= 5) {
        $error = "ส่งคำขอสมัครสมาชิกบ่อยเกินไป กรุณารอสักครู่แล้วลองใหม่";
    } elseif (strlen($passwordRaw) < 6) {
        $error = "รหัสผ่านต้องมีความยาวอย่างน้อย 6 ตัวอักษร";
    } elseif ($username === '' || $fullname === '' || $position === '' || !$department_id) {
        $error = "กรุณากรอกข้อมูลให้ครบถ้วน (รวมถึงเลือกแผนก)";
    } elseif ($cidError !== '') {
        $error = $cidError;
    } else {
        $_SESSION['reg_attempts'][] = $now;
        try {
            $check_stmt = $pdo->prepare("SELECT id FROM users WHERE username = ?");
            $check_stmt->execute([$username]);

            $cidDup = false;
            if ($hashCid !== null) {
                $cidStmt = $pdo->prepare("SELECT id FROM users WHERE hash_cid = ?");
                $cidStmt->execute([$hashCid]);
                $cidDup = (bool)$cidStmt->fetch();
            }

            if ($check_stmt->fetch()) {
                $error = "ชื่อผู้ใช้นี้มีอยู่ในระบบแล้ว";
            } elseif ($cidDup) {
                $error = "เลขบัตรประชาชนนี้ถูกใช้งานกับบัญชีอื่นแล้ว";
            } else {
                // INSERT ผู้ใช้ + assign บทบาท ต้องสำเร็จหรือล้มเหลวไปด้วยกัน มิฉะนั้นจะเหลือ
                // ผู้ใช้ที่ล็อกอินได้แต่ไม่มีบทบาท (ถูกปฏิเสธทุกหน้า) — เหมือนบั๊กที่การย้าย
                // ระบบนี้ตั้งใจแก้ จึงครอบด้วยธุรกรรมเดียวและ rollback เมื่อ assign ล้มเหลว
                $pdo->beginTransaction();
                $stmt = $pdo->prepare("INSERT INTO users (username, password, fullname, position, department, department_id, phone, hash_cid, status)
                                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending')");
                $stmt->execute([
                    $username,
                    password_hash($passwordRaw, PASSWORD_DEFAULT),
                    $fullname, $position, $department, $department_id, $phone, $hashCid
                ]);
                $newId = (int)$pdo->lastInsertId();
                assignRoleByCode($pdo, $newId, 'staff');
                $pdo->commit();
                $oldInput = ['username' => '', 'fullname' => '', 'position' => '', 'phone' => '', 'cid' => ''];
                $success = "สมัครสมาชิกสำเร็จ! รอการอนุมัติจากผู้ดูแลระบบ";
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("Register error: " . $e->getMessage());
            $error = "เกิดข้อผิดพลาดในการสมัครสมาชิก กรุณาลองใหม่อีกครั้ง";
        }
    }
}

$departments = getActiveDepartments();

$selectedDepartmentId = isset($_POST['department_id']) ? (int)$_POST['department_id'] : 0;
$selectedDepartmentName = '';
if ($selectedDepartmentId) {
    foreach ($departments as $d) {
        if ((int)$d['id'] === $selectedDepartmentId) {
            $selectedDepartmentName = $d['name'];
            break;
        }
    }
}
require_once __DIR__ . '/../src/auth_layout.php';

$footerHtml = '&copy; ' . date('Y') . ' ' . htmlspecialchars($hospitalName, ENT_QUOTES, 'UTF-8')
    . ' · ' . htmlspecialchars($departmentName, ENT_QUOTES, 'UTF-8');

authLayoutStart('สร้างบัญชีใหม่', [
    'subtitle'   => 'กรอกข้อมูลเพื่อสมัครเข้าใช้งานระบบ — รอผู้ดูแลระบบอนุมัติก่อนเริ่มใช้งาน',
    'wide'       => true,
    'footerHtml' => $footerHtml,
]);
?>
            <style>
                #toggleRegPw:hover { color: var(--ink-strong); }
            </style>
            <form method="POST" id="registerForm" class="space-y-4">
                <?php echo csrfField(); ?>

                <?php if ($success): ?>
                <div role="status" aria-live="polite">
                    <?php echo renderFlash('ok', $success); ?>
                </div>
                <?php endif; ?>

                <?php if ($error): ?>
                <div role="alert" aria-live="polite">
                    <?php echo renderFlash('bad', $error); ?>
                </div>
                <?php endif; ?>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div class="fl-field">
                        <label for="reg_username" class="cc-label">ชื่อผู้ใช้ <span class="text-rose-500">*</span></label>
                        <input type="text" name="username" id="reg_username" required autocomplete="username"
                               value="<?php echo htmlspecialchars($oldInput['username'], ENT_QUOTES, 'UTF-8'); ?>"
                               class="cc-input" placeholder="username">
                    </div>

                    <div class="fl-field">
                        <label for="reg_password" class="cc-label">รหัสผ่าน <span class="text-rose-500">*</span></label>
                        <div style="position:relative; width:100%;">
                            <input type="password" name="password" id="reg_password" required minlength="6" autocomplete="new-password"
                                   class="cc-input" style="padding-right: 2.5rem;" placeholder="อย่างน้อย 6 ตัว">
                            <button type="button" id="toggleRegPw" aria-label="แสดงหรือซ่อนรหัสผ่าน" aria-pressed="false"
                                    style="position:absolute; right:8px; top:50%; transform:translateY(-50%); background:transparent; border:0; padding:6px; cursor:pointer;"
                                    class="fl-t-sub transition-colors">
                                <i class="fa-regular fa-eye text-sm"></i>
                            </button>
                        </div>
                        <p class="text-xs fl-t-sub">อย่างน้อย 6 ตัวอักษร</p>
                    </div>

                    <div class="fl-field sm:col-span-2">
                        <label for="reg_fullname" class="cc-label">ชื่อ-สกุล <span class="text-rose-500">*</span></label>
                        <input type="text" name="fullname" id="reg_fullname" required autocomplete="name"
                               value="<?php echo htmlspecialchars($oldInput['fullname'], ENT_QUOTES, 'UTF-8'); ?>"
                               class="cc-input" placeholder="เช่น สมชาย ใจดี">
                    </div>

                    <div class="fl-field">
                        <label for="reg_position" class="cc-label">ตำแหน่ง <span class="text-rose-500">*</span></label>
                        <input type="text" name="position" id="reg_position" required
                               value="<?php echo htmlspecialchars($oldInput['position'], ENT_QUOTES, 'UTF-8'); ?>"
                               class="cc-input" placeholder="เช่น นักวิชาการคอมพิวเตอร์">
                    </div>

                    <div class="fl-field relative">
                        <label for="reg_department_input" class="cc-label">แผนก <span class="text-rose-500">*</span></label>
                        <input type="text" id="reg_department_input" autocomplete="off"
                               role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="reg_department_dropdown"
                               class="cc-input"
                               placeholder="พิมพ์ชื่อแผนกเพื่อค้นหา..."
                               value="<?php echo htmlspecialchars($selectedDepartmentName, ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="department_id" id="reg_department_id"
                               value="<?php echo $selectedDepartmentId ?: ''; ?>">
                        <div id="reg_department_dropdown" role="listbox"
                             class="hidden absolute z-20 mt-1 max-h-56 overflow-y-auto rounded-xl border fl-bd shadow-lg"
                             style="top: 100%; left: 0; right: 0; background: var(--surface);"></div>
                        <p id="reg_department_empty" class="hidden text-xs mt-1" style="color: var(--danger-soft-ink);">ไม่พบแผนกที่ค้นหา</p>
                    </div>

                    <div class="fl-field">
                        <label for="reg_cid" class="cc-label">เลขบัตรประชาชน 13 หลัก</label>
                        <input type="text" name="cid" id="reg_cid" inputmode="numeric" maxlength="17" autocomplete="off"
                               value="<?php echo htmlspecialchars($oldInput['cid'], ENT_QUOTES, 'UTF-8'); ?>"
                               class="cc-input font-mono" placeholder="ไม่บังคับ — เชื่อม Provider ID / ThaiD">
                        <p class="text-xs fl-t-sub">เก็บเฉพาะค่าเข้ารหัส SHA-256</p>
                    </div>

                    <div class="fl-field">
                        <label for="reg_phone" class="cc-label">เบอร์โทรศัพท์</label>
                        <input type="tel" name="phone" id="reg_phone" autocomplete="tel"
                               value="<?php echo htmlspecialchars($oldInput['phone'], ENT_QUOTES, 'UTF-8'); ?>"
                               class="cc-input" placeholder="08x-xxx-xxxx">
                    </div>
                </div>

                <div class="flex flex-col-reverse sm:flex-row gap-2.5 pt-2">
                    <a href="login" class="cc-btn cc-btn-ghost sm:flex-1">
                        <i class="fa-solid fa-arrow-left text-xs"></i>
                        กลับไปหน้าเข้าสู่ระบบ
                    </a>
                    <button type="submit" id="regSubmitBtn" class="cc-btn cc-btn-primary sm:flex-1">
                        <span class="btn-label">สมัครสมาชิก</span>
                        <i class="fa-solid fa-arrow-right text-xs btn-icon"></i>
                    </button>
                </div>
            </form>

    <script>
    (function() {
        const departments = <?php echo json_encode(
            array_map(fn($d) => ['id' => (int)$d['id'], 'name' => $d['name']], $departments),
            JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
        ); ?>;

        const input    = document.getElementById('reg_department_input');
        const hidden   = document.getElementById('reg_department_id');
        const dropdown = document.getElementById('reg_department_dropdown');
        const emptyMsg = document.getElementById('reg_department_empty');
        const form     = document.getElementById('registerForm');
        const submitBtn = document.getElementById('regSubmitBtn');

        const togglePw = document.getElementById('toggleRegPw');
        const pwInput  = document.getElementById('reg_password');
        const pwIcon   = togglePw?.querySelector('i');
        togglePw?.addEventListener('click', () => {
            const isPw = pwInput.type === 'password';
            pwInput.type = isPw ? 'text' : 'password';
            pwIcon.classList.toggle('fa-eye');
            pwIcon.classList.toggle('fa-eye-slash');
            togglePw.setAttribute('aria-pressed', isPw ? 'true' : 'false');
        });

        let filtered = [];
        let activeIndex = -1;

        function setOpen(open) {
            dropdown.classList.toggle('hidden', !open);
            input.setAttribute('aria-expanded', open ? 'true' : 'false');
        }

        function clearInvalid() {
            input.style.borderColor = '';
        }

        function renderList() {
            dropdown.innerHTML = '';
            filtered.forEach((d, i) => {
                const opt = document.createElement('div');
                opt.setAttribute('role', 'option');
                opt.setAttribute('aria-selected', i === activeIndex ? 'true' : 'false');
                opt.textContent = d.name;
                opt.className = 'px-3.5 py-2 text-sm fl-t cursor-pointer transition-colors';
                if (i === activeIndex) opt.style.background = 'var(--sunken)';
                opt.addEventListener('mouseenter', () => { opt.style.background = 'var(--sunken)'; });
                opt.addEventListener('mouseleave', () => { if (i !== activeIndex) opt.style.background = ''; });
                opt.addEventListener('mousedown', function(e) {
                    e.preventDefault();
                    selectDepartment(d);
                });
                dropdown.appendChild(opt);
            });
        }

        function selectDepartment(d) {
            input.value = d.name;
            hidden.value = d.id;
            setOpen(false);
            emptyMsg.classList.add('hidden');
            activeIndex = -1;
            clearInvalid();
        }

        function search(term) {
            const q = term.trim().toLowerCase();
            filtered = q === '' ? departments : departments.filter(d => d.name.toLowerCase().includes(q));
            activeIndex = -1;
            if (filtered.length === 0) {
                setOpen(false);
                emptyMsg.textContent = 'ไม่พบแผนกที่ค้นหา';
                emptyMsg.classList.remove('hidden');
            } else {
                emptyMsg.classList.add('hidden');
                setOpen(true);
                renderList();
            }
        }

        input.addEventListener('input', function() {
            hidden.value = '';
            clearInvalid();
            search(input.value);
        });

        input.addEventListener('focus', function() {
            search(input.value);
        });

        input.addEventListener('keydown', function(e) {
            if (dropdown.classList.contains('hidden')) return;
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                activeIndex = Math.min(activeIndex + 1, filtered.length - 1);
                renderList();
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                activeIndex = Math.max(activeIndex - 1, 0);
                renderList();
            } else if (e.key === 'Enter') {
                if (activeIndex >= 0 && filtered[activeIndex]) {
                    e.preventDefault();
                    selectDepartment(filtered[activeIndex]);
                }
            } else if (e.key === 'Escape') {
                setOpen(false);
            }
        });

        document.addEventListener('click', function(e) {
            if (!input.contains(e.target) && !dropdown.contains(e.target)) {
                setOpen(false);
            }
        });

        form.addEventListener('submit', function(e) {
            if (!hidden.value) {
                e.preventDefault();
                input.style.borderColor = 'var(--danger-bg)';
                emptyMsg.textContent = 'กรุณาเลือกแผนกจากรายการ';
                emptyMsg.classList.remove('hidden');
                input.focus();
                return;
            }
            if (submitBtn) {
                submitBtn.disabled = true;
                const lbl = submitBtn.querySelector('.btn-label');
                const icn = submitBtn.querySelector('.btn-icon');
                if (lbl) lbl.textContent = 'กำลังสมัครสมาชิก...';
                if (icn) icn.className = 'fa-solid fa-circle-notch fa-spin text-xs btn-icon';
            }
        });
    })();
    </script>
<?php authLayoutEnd(); ?>