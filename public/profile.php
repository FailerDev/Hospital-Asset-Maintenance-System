<?php
$pageTitle = "โปรไฟล์ของฉัน";
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/init.php';

$success = '';
$error = '';

$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

$twofaError = '';
$twofaRecoveryCodes = null;
$twofaLineSendMessage = '';
$twofaPendingSetup = ($_SESSION['twofa_setup']['user_id'] ?? null) === (int)$_SESSION['user_id'] ? $_SESSION['twofa_setup'] : null;
$twofaPendingMethod = !empty($twofaPendingSetup['line_cid'] ?? null) ? 'line' : (isset($twofaPendingSetup['secret']) ? 'totp' : null);

$isTwofaForcedByPolicy = function (int $uid, array $status): bool {
    if (($status['force'] ?? 'default') === 'require') {
        return true;
    }
    if (getSetting('twofa_enabled', '0') === '1' && ($status['force'] ?? 'default') !== 'exempt') {
        $reqRoles = array_values(array_filter(array_map('trim', explode(',', (string)getSetting('twofa_required_roles', '')))));
        if ($reqRoles && array_intersect($reqRoles, userRoleCodes($uid))) {
            return true;
        }
    }
    return false;
};

if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['action'] ?? 'update_profile') === '2fa_start_totp') {
    if (!verifyCsrfToken()) { $twofaError = "Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่"; }
    else { twofaSetupTotp((int)$_SESSION['user_id']); $twofaPendingSetup = $_SESSION['twofa_setup']; $twofaPendingMethod = 'totp'; }
}
if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['action'] ?? '') === '2fa_start_line') {
    if (!verifyCsrfToken()) { $twofaError = "Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่"; }
    else {
        $cid = trim((string)($_POST['line_cid'] ?? ''));
        $lastSent = (int)($_SESSION['twofa_setup']['last_line_send'] ?? 0);
        if ($cid === '') { $twofaError = 'กรุณากรอกหมายเลข CID'; }
        elseif ($lastSent > 0 && (time() - $lastSent) < 60) {
            $wait = 60 - (time() - $lastSent);
            $twofaError = "กรุณารออีก {$wait} วินาทีก่อนส่งรหัสยืนยันอีกครั้ง";
        } else {
            $result = twofaSetupLine((int)$_SESSION['user_id'], $cid);
            if ($result['success']) {
                $_SESSION['twofa_setup']['last_line_send'] = time();
                $twofaPendingSetup = $_SESSION['twofa_setup'];
                $twofaPendingMethod = 'line';
                $twofaLineSendMessage = 'ส่งรหัสยืนยันไปยัง LINE แล้ว';
            } else {
                $twofaError = 'ส่งไม่สำเร็จ: ' . ($result['message'] ?? '');
            }
        }
    }
}
if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['action'] ?? '') === '2fa_cancel_setup') {
    if (!verifyCsrfToken()) { $twofaError = "Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่"; }
    else {
        unset($_SESSION['twofa_setup']);
        $twofaPendingSetup = null;
        $twofaPendingMethod = null;
    }
}
if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['action'] ?? '') === '2fa_confirm_totp') {
    if (!verifyCsrfToken()) { $twofaError = "Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่"; }
    else {
        $attempts = (int)($_SESSION['twofa_setup']['attempts'] ?? 0);
        if ($attempts >= 5) {
            unset($_SESSION['twofa_setup']);
            $twofaPendingSetup = null;
            $twofaPendingMethod = null;
            $twofaError = 'กรอกรหัสผิดเกินจำนวนครั้งที่กำหนด กรุณาเริ่มตั้งค่า 2FA ใหม่อีกครั้ง';
        } else {
            $result = twofaConfirmTotp((int)$_SESSION['user_id'], trim((string)($_POST['code'] ?? '')));
            if ($result['ok']) {
                $twofaRecoveryCodes = $result['recovery_codes'];
                $twofaPendingSetup = null;
                $twofaPendingMethod = null;
                logAudit('twofa_enable', 'user', (int)$_SESSION['user_id'], 'เปิดใช้ 2FA (TOTP)');
            } else {
                if (isset($_SESSION['twofa_setup'])) {
                    $_SESSION['twofa_setup']['attempts'] = $attempts + 1;
                }
                $twofaError = 'รหัสยืนยัน 6 หลักไม่ถูกต้อง';
            }
        }
    }
}
if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['action'] ?? '') === '2fa_confirm_line') {
    if (!verifyCsrfToken()) { $twofaError = "Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่"; }
    else {
        $attempts = (int)($_SESSION['twofa_setup']['attempts'] ?? 0);
        if ($attempts >= 5) {
            unset($_SESSION['twofa_setup']);
            $twofaPendingSetup = null;
            $twofaPendingMethod = null;
            $twofaError = 'กรอกรหัสผิดเกินจำนวนครั้งที่กำหนด กรุณาขอรหัสยืนยันใหม่อีกครั้ง';
        } else {
            $result = twofaConfirmLine((int)$_SESSION['user_id'], trim((string)($_POST['line_code'] ?? '')));
            if ($result['ok']) {
                $twofaRecoveryCodes = $result['recovery_codes'];
                $twofaPendingSetup = null;
                $twofaPendingMethod = null;
                logAudit('twofa_enable', 'user', (int)$_SESSION['user_id'], 'เปิดใช้ 2FA (LINE)');
            } else {
                if (isset($_SESSION['twofa_setup'])) {
                    $_SESSION['twofa_setup']['attempts'] = $attempts + 1;
                }
                $twofaError = 'รหัสยืนยันไม่ถูกต้องหรือหมดอายุ';
            }
        }
    }
}
if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['action'] ?? '') === '2fa_disable') {
    if (!verifyCsrfToken()) { $twofaError = "Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่"; }
    else {
        $currentStatus = twofaStatus((int)$_SESSION['user_id']);
        $confirmPwd = (string)($_POST['confirm_2fa_password'] ?? '');
        if ($isTwofaForcedByPolicy((int)$_SESSION['user_id'], $currentStatus)) {
            $twofaError = 'นโยบายระบบหรือบทบาทของคุณบังคับให้ต้องเปิดใช้ 2FA — ปิดเองไม่ได้';
        } elseif ($confirmPwd === '' || !password_verify($confirmPwd, $user['password'])) {
            $twofaError = 'รหัสผ่านปัจจุบันไม่ถูกต้อง ไม่สามารถปิดใช้งาน 2FA ได้';
        } else {
            twofaDisable((int)$_SESSION['user_id']);
            logAudit('twofa_disable', 'user', (int)$_SESSION['user_id'], 'ปิดใช้ 2FA');
        }
    }
}
if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['action'] ?? '') === '2fa_regenerate_codes') {
    if (!verifyCsrfToken()) { $twofaError = "Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่"; }
    else {
        $confirmPwd = (string)($_POST['confirm_2fa_password'] ?? '');
        if ($confirmPwd === '' || !password_verify($confirmPwd, $user['password'])) {
            $twofaError = 'รหัสผ่านปัจจุบันไม่ถูกต้อง ไม่สามารถสร้างรหัสสำรองใหม่ได้';
        } else {
            $twofaRecoveryCodes = twofaRegenerateRecoveryCodes((int)$_SESSION['user_id']);
            logAudit('twofa_regen_codes', 'user', (int)$_SESSION['user_id'], 'สร้างรหัสสำรองใหม่');
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['action'] ?? '') === 'upload_avatar') {
    if (!verifyCsrfToken()) {
        $error = "Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่";
    } else {
        try {
            $newAvatar = saveUserAvatar((int)$_SESSION['user_id'], $_FILES['avatar'] ?? [], $user['avatar_path'] ?? null);
            $pdo->prepare("UPDATE users SET avatar_path = ? WHERE id = ?")->execute([$newAvatar, (int)$_SESSION['user_id']]);
            $_SESSION['avatar_path'] = $newAvatar;
            $user['avatar_path']     = $newAvatar;
            logAudit('update_avatar', 'user', (int)$_SESSION['user_id'], 'อัปโหลดรูปโปรไฟล์');
            $success = "อัปโหลดรูปโปรไฟล์เรียบร้อยแล้ว";
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log("Avatar upload error: " . $e->getMessage());
            $error = "ไม่สามารถอัปโหลดรูปโปรไฟล์ได้ กรุณาลองใหม่";
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['action'] ?? '') === 'remove_avatar') {
    if (!verifyCsrfToken()) {
        $error = "Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่";
    } else {
        deleteUserAvatar($user['avatar_path'] ?? null, (int)$_SESSION['user_id']);
        $pdo->prepare("UPDATE users SET avatar_path = NULL WHERE id = ?")->execute([(int)$_SESSION['user_id']]);
        $_SESSION['avatar_path'] = '';
        $user['avatar_path']     = null;
        logAudit('remove_avatar', 'user', (int)$_SESSION['user_id'], 'ลบรูปโปรไฟล์');
        $success = "ลบรูปโปรไฟล์เรียบร้อยแล้ว";
    }
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['action'] ?? 'update_profile') === 'update_profile') {
    if (!verifyCsrfToken()) {
        $error = "Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่";
    } else {
        $fullname         = trim((string)($_POST['fullname'] ?? ''));
        $current_password = (string)($_POST['current_password'] ?? '');
        $new_password     = (string)($_POST['new_password'] ?? '');
        $confirm_password = (string)($_POST['confirm_password'] ?? '');
        $position         = trim((string)($_POST['position'] ?? ''));
        $department_id    = validateDepartmentId($_POST['department_id'] ?? 0);
        $phone            = trim((string)($_POST['phone'] ?? ''));

        if (!$department_id) {
            $error = "กรุณาเลือกแผนกให้ถูกต้อง";
        } else {
            $department = getDepartmentNameById($department_id);

            try {
                if (!password_verify($current_password, $user['password'])) {
                    $error = "รหัสผ่านปัจจุบันไม่ถูกต้อง";
                } else {
                    $passwordChanged = false;

                    if (!empty($new_password)) {
                        if ($new_password !== $confirm_password) {
                            $error = "รหัสผ่านใหม่ไม่ตรงกัน";
                        } elseif (strlen($new_password) < 6) {
                            $error = "รหัสผ่านใหม่ต้องมีความยาวอย่างน้อย 6 ตัวอักษร";
                        } else {
                            $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
                            $stmt = $pdo->prepare("UPDATE users SET fullname = ?, password = ?, position = ?, department = ?, department_id = ?, phone = ? WHERE id = ?");
                            $stmt->execute([$fullname, $hashed_password, $position, $department, $department_id, $phone, $_SESSION['user_id']]);
                            $passwordChanged = true;
                        }
                    } else {
                        $stmt = $pdo->prepare("UPDATE users SET fullname = ?, position = ?, department = ?, department_id = ?, phone = ? WHERE id = ?");
                        $stmt->execute([$fullname, $position, $department, $department_id, $phone, $_SESSION['user_id']]);
                    }

                    if (empty($error)) {
                        $_SESSION['fullname']      = $fullname;
                        $_SESSION['position']      = $position;
                        $_SESSION['department']    = $department;
                        $_SESSION['department_id'] = $department_id;
                        $_SESSION['phone']         = $phone;

                        if ($passwordChanged) {
                            session_regenerate_id(true);
                        }

                        $success = "อัปเดตข้อมูลเรียบร้อยแล้ว";

                        $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
                        $stmt->execute([$_SESSION['user_id']]);
                        $user = $stmt->fetch(PDO::FETCH_ASSOC);
                    }
                }
            } catch (PDOException $e) {
                error_log("Profile update error: " . $e->getMessage());
                $error = "เกิดข้อผิดพลาดในการบันทึกข้อมูล กรุณาลองใหม่อีกครั้ง";
            }
        }
    }
}

$twofaStatus = twofaStatus((int)$_SESSION['user_id']);
$twofaForced = $isTwofaForcedByPolicy((int)$_SESSION['user_id'], $twofaStatus);
$departments = getActiveDepartments();

include __DIR__ . '/../src/header.php';
?>

<div class="space-y-6 max-w-5xl mx-auto">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าหลัก', 'href' => 'index'],
        ['label' => 'โปรไฟล์ของฉัน'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">โปรไฟล์ของฉัน</h2>
            <p class="text-sm fl-t-sub mt-0.5">จัดการข้อมูลส่วนตัว รหัสผ่าน และการยืนยันตัวตนสองชั้น</p>
        </div>
    </div>

    <?php if ($success): ?>
        <?php echo renderFlash('ok', $success); ?>
    <?php endif; ?>

    <?php if ($error): ?>
        <?php echo renderFlash('bad', $error); ?>
    <?php endif; ?>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div class="lg:col-span-1 fl-box p-6 h-fit">
            <?php $myAvatarUrl = userAvatarUrl($user['avatar_path'] ?? null); ?>
            <div class="flex flex-col items-center text-center">
                <div class="w-20 h-20 rounded-2xl overflow-hidden fl-grad flex items-center justify-center text-2xl font-bold shadow-card border fl-bd">
                    <?php if ($myAvatarUrl !== ''): ?>
                    <img src="<?php echo htmlspecialchars($myAvatarUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="" class="w-full h-full object-cover">
                    <?php else: ?>
                    <?php echo htmlspecialchars(mb_substr($user['fullname'] ?? '?', 0, 1, 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?>
                    <?php endif; ?>
                </div>
                <div class="mt-3 flex flex-wrap items-center justify-center gap-1.5">
                    <form method="POST" enctype="multipart/form-data" id="profileAvatarForm" class="inline-flex">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="upload_avatar">
                        <label for="profileAvatarInput" class="cc-btn cc-btn-ghost cc-btn-sm cursor-pointer">
                            <i class="fa-solid fa-camera text-[10px]"></i> เปลี่ยนรูปโปรไฟล์
                        </label>
                        <input type="file" name="avatar" id="profileAvatarInput" accept="image/jpeg,image/png,image/webp" data-fl-file-skip="1" class="hidden" onchange="if(this.files&&this.files[0])this.form.submit();">
                    </form>
                    <?php if ($myAvatarUrl !== ''): ?>
                    <form method="POST" class="inline-flex" onsubmit="return confirm('ต้องการลบรูปโปรไฟล์นี้ใช่หรือไม่?');">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="remove_avatar">
                        <button type="submit" class="cc-btn cc-btn-ghost cc-btn-sm" style="color:var(--bad-ink);">
                            <i class="fa-solid fa-trash-can text-[10px]"></i> ลบรูป
                        </button>
                    </form>
                    <?php endif; ?>
                </div>
                <p class="text-[11px] fl-t-sub mt-1">JPG, PNG, WEBP ไม่เกิน 3 MB</p>
                <h3 class="mt-3 text-lg font-bold fl-t-strong"><?php echo htmlspecialchars($user['fullname'], ENT_QUOTES, 'UTF-8'); ?></h3>
                <p class="text-sm fl-t-sub">@<?php echo htmlspecialchars($user['username'], ENT_QUOTES, 'UTF-8'); ?></p>

                <div class="mt-4 flex flex-wrap justify-center gap-1.5">
                    <?php
                    $roleStyle = [
                        'admin'          => ['fl-tone-brand',   'fa-shield-halved'],
                        'supply_head'    => ['fl-tone-brand',   'fa-user-tie'],
                        'dept_head'      => ['fl-tone-brand',   'fa-user-tie'],
                        'approver'       => ['fl-tone-brand',   'fa-stamp'],
                        'inspector'      => ['fl-tone-brand',   'fa-clipboard-check'],
                        'supply_officer' => ['fl-tone-info',    'fa-boxes-stacked'],
                        'store_officer'  => ['fl-tone-info',    'fa-warehouse'],
                        'technician'     => ['fl-tone-info',    'fa-screwdriver-wrench'],
                        'staff'          => ['fl-tone-neutral', 'fa-user'],
                    ];
                    $roleNames = $pdo->query("SELECT code, name_th FROM roles")->fetchAll(PDO::FETCH_KEY_PAIR);
                    $myRoleCodes = userRoleCodes((int)$user['id']);
                    if (!$myRoleCodes) {
                        $myRoleCodes = ['staff'];
                    }
                    ?>
                    <?php foreach ($myRoleCodes as $rc):
                        $style = $roleStyle[$rc] ?? ['fl-tone-neutral', 'fa-user'];
                        $label = $roleNames[$rc] ?? $rc;
                    ?>
                    <span class="fl-status <?php echo $style[0]; ?>">
                        <i class="fa-solid <?php echo $style[1]; ?> text-[10px]"></i> <?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?>
                    </span>
                    <?php endforeach; ?>

                    <?php
                    $sm = ['active' => ['fl-tone-ok', 'ใช้งาน'], 'pending' => ['fl-tone-warn', 'รออนุมัติ'], 'inactive' => ['fl-tone-neutral', 'ปิดใช้งาน']][$user['status']] ?? ['fl-tone-neutral', $user['status']];
                    ?>
                    <span class="fl-status <?php echo $sm[0]; ?>">
                        <?php echo htmlspecialchars($sm[1], ENT_QUOTES, 'UTF-8'); ?>
                    </span>
                </div>
            </div>

            <hr class="my-5 fl-bd">

            <dl class="space-y-3 text-sm">
                <div class="flex items-center justify-between gap-2">
                    <dt class="fl-t-sub">ตำแหน่ง</dt>
                    <dd class="fl-t-strong font-medium text-right"><?php echo htmlspecialchars($user['position'] ?: '—', ENT_QUOTES, 'UTF-8'); ?></dd>
                </div>
                <div class="flex items-center justify-between gap-2">
                    <dt class="fl-t-sub">แผนก</dt>
                    <dd class="fl-t-strong font-medium text-right"><?php echo htmlspecialchars($user['department'] ?: '—', ENT_QUOTES, 'UTF-8'); ?></dd>
                </div>
                <div class="flex items-center justify-between gap-2">
                    <dt class="fl-t-sub">เบอร์โทร</dt>
                    <dd class="fl-t-strong font-mono text-right"><?php echo htmlspecialchars($user['phone'] ?: '—', ENT_QUOTES, 'UTF-8'); ?></dd>
                </div>
                <div class="flex items-center justify-between gap-2">
                    <dt class="fl-t-sub">สมัครเมื่อ</dt>
                    <dd class="fl-t-strong text-right pm-num"><?php echo htmlspecialchars(thaiDate($user['created_at'], false), ENT_QUOTES, 'UTF-8'); ?></dd>
                </div>
            </dl>
        </div>

        <div class="lg:col-span-2 space-y-6">
            <form method="POST" id="profileForm" class="space-y-6">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="update_profile">

                <div class="fl-box">
                    <div class="fl-box-head">
                        <h3><i class="fa-solid fa-user fl-t-brand text-sm"></i> ข้อมูลส่วนตัว</h3>
                    </div>
                    <div class="fl-box-body grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div class="fl-field">
                            <label for="pf_username" class="cc-label">ชื่อผู้ใช้</label>
                            <input type="text" id="pf_username" value="<?php echo htmlspecialchars((string)($user['username'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" disabled class="cc-input">
                        </div>

                        <div class="fl-field">
                            <label for="pf_fullname" class="cc-label">ชื่อ-สกุล <span class="text-rose-500">*</span></label>
                            <input type="text" id="pf_fullname" name="fullname" required value="<?php echo htmlspecialchars((string)($user['fullname'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" class="cc-input">
                        </div>

                        <div class="fl-field">
                            <label for="pf_position" class="cc-label">ตำแหน่ง <span class="text-rose-500">*</span></label>
                            <input type="text" id="pf_position" name="position" required value="<?php echo htmlspecialchars((string)($user['position'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" class="cc-input">
                        </div>

                        <div class="fl-field">
                            <label for="pf_dept" class="cc-label">แผนก <span class="text-rose-500">*</span></label>
                            <select id="pf_dept" name="department_id" required class="cc-select">
                                <option value="">เลือกแผนก</option>
                                <?php foreach ($departments as $d): ?>
                                <option value="<?php echo (int)$d['id']; ?>" <?php echo (int)($user['department_id'] ?? 0) === (int)$d['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($d['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="fl-field sm:col-span-2">
                            <label for="pf_phone" class="cc-label">เบอร์โทรศัพท์</label>
                            <input type="tel" id="pf_phone" name="phone" value="<?php echo htmlspecialchars((string)($user['phone'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                   class="cc-input" placeholder="08x-xxx-xxxx">
                        </div>
                    </div>
                </div>

                <div class="fl-box">
                    <div class="fl-box-head">
                        <div>
                            <h3><i class="fa-solid fa-key fl-t-brand text-sm"></i> ยืนยันตัวตน / เปลี่ยนรหัสผ่าน</h3>
                            <p class="text-xs fl-t-sub mt-0.5">ต้องกรอกรหัสผ่านปัจจุบันเพื่อยืนยันการบันทึก · เว้นว่างรหัสผ่านใหม่หากไม่ต้องการเปลี่ยน</p>
                        </div>
                    </div>
                    <div class="fl-box-body grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div class="fl-field sm:col-span-2">
                            <label for="pf_cur_pw" class="cc-label">รหัสผ่านปัจจุบัน <span class="text-rose-500">*</span></label>
                            <input type="password" id="pf_cur_pw" name="current_password" required autocomplete="current-password"
                                   class="cc-input" placeholder="••••••••">
                        </div>

                        <div class="fl-field">
                            <label for="pf_new_pw" class="cc-label">รหัสผ่านใหม่</label>
                            <input type="password" id="pf_new_pw" name="new_password" minlength="6" autocomplete="new-password"
                                   class="cc-input" placeholder="อย่างน้อย 6 ตัว">
                            <p class="text-xs fl-t-sub">อย่างน้อย 6 ตัวอักษร</p>
                        </div>

                        <div class="fl-field">
                            <label for="pf_confirm_pw" class="cc-label">ยืนยันรหัสผ่านใหม่</label>
                            <input type="password" id="pf_confirm_pw" name="confirm_password" autocomplete="new-password"
                                   class="cc-input" placeholder="••••••••">
                        </div>
                    </div>
                </div>

                <div class="flex items-center justify-end gap-2">
                    <a href="index" class="cc-btn cc-btn-ghost">ยกเลิก</a>
                    <button type="submit" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-check text-xs"></i>
                        บันทึกการเปลี่ยนแปลง
                    </button>
                </div>
            </form>

            <div class="fl-box">
                <div class="fl-box-head">
                    <div>
                        <h3><i class="fa-solid fa-shield-halved fl-t-brand text-sm"></i> ยืนยันตัวตนสองชั้น (2FA)</h3>
                        <p class="text-xs fl-t-sub mt-0.5">เพิ่มความปลอดภัยให้บัญชีด้วยรหัสยืนยันชั้นที่สอง</p>
                    </div>
                </div>
                <div class="fl-box-body">
                    <?php if ($twofaError): ?>
                        <?php echo renderFlash('bad', $twofaError); ?>
                    <?php endif; ?>

                    <?php if ($twofaRecoveryCodes !== null): ?>
                        <p class="text-sm fl-t mb-3">บันทึกรหัสสำรอง 10 ชุดนี้ไว้ในที่ปลอดภัย (แสดงครั้งเดียวเท่านั้น):</p>
                        <div class="fl-toned fl-tone-warn rounded-xl p-4 font-mono text-sm grid grid-cols-2 gap-1.5">
                            <?php foreach ($twofaRecoveryCodes as $rc): ?><code class="font-semibold"><?php echo htmlspecialchars($rc, ENT_QUOTES, 'UTF-8'); ?></code><?php endforeach; ?>
                        </div>

                    <?php elseif ($twofaPendingMethod === 'totp'): ?>
                        <div class="flex justify-center mb-3">
                            <div class="bg-white p-3 rounded-xl border fl-bd inline-block">
                                <div id="twofa_qrcode"></div>
                            </div>
                        </div>
                        <div class="rounded-lg fl-bg-sunken border fl-bd px-3 py-2 text-center font-mono text-xs tracking-widest mb-4 break-all fl-t-strong"><?php echo htmlspecialchars($twofaPendingSetup['secret'], ENT_QUOTES, 'UTF-8'); ?></div>
                        <form method="POST" class="flex flex-col sm:flex-row gap-2">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="action" value="2fa_confirm_totp">
                            <label for="pf_totp_code" class="sr-only">รหัส 6 หลัก</label>
                            <input type="text" id="pf_totp_code" name="code" maxlength="6" pattern="\d{6}" inputmode="numeric" autocomplete="one-time-code" required placeholder="รหัส 6 หลัก"
                                   class="cc-input flex-1 text-center font-mono tracking-widest">
                            <button type="submit" class="cc-btn cc-btn-primary">ยืนยัน</button>
                        </form>
                        <form method="POST" class="mt-2">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="action" value="2fa_cancel_setup">
                            <button type="submit" class="text-xs fl-t-sub hover:underline">ยกเลิกการตั้งค่า</button>
                        </form>
                        <script src="assets/js/qrcode.min.js"></script>
                        <script>
                            new QRCode(document.getElementById("twofa_qrcode"), {
                                text: <?php echo json_encode(totpProvisioningUri($twofaPendingSetup['secret'], $_SESSION['username'], getSetting('twofa_totp_issuer', '') ?: getSetting('hospital_name', 'KNHRE')), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
                                width: 180, height: 180
                            });
                        </script>

                    <?php elseif ($twofaPendingMethod === 'line'): ?>
                        <?php if ($twofaLineSendMessage): ?><?php echo renderFlash('info', $twofaLineSendMessage); ?><?php endif; ?>
                        <form method="POST" class="flex flex-col sm:flex-row gap-2">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="action" value="2fa_confirm_line">
                            <label for="pf_line_code" class="sr-only">รหัสยืนยันจาก LINE</label>
                            <input type="text" id="pf_line_code" name="line_code" maxlength="6" pattern="\d{6}" inputmode="numeric" autocomplete="one-time-code" required placeholder="รหัสยืนยันจาก LINE"
                                   class="cc-input flex-1 text-center font-mono tracking-widest">
                            <button type="submit" class="cc-btn cc-btn-primary">ยืนยัน</button>
                        </form>
                        <form method="POST" class="mt-2">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="action" value="2fa_cancel_setup">
                            <button type="submit" class="text-xs fl-t-sub hover:underline">ยกเลิกการตั้งค่า</button>
                        </form>

                    <?php elseif ($twofaStatus['confirmed']): ?>
                        <div class="space-y-3">
                            <p class="text-sm font-medium" style="color: var(--ok-soft-ink);">
                                <i class="fa-solid fa-circle-check mr-1"></i>
                                เปิดใช้งานด้วย <strong><?php echo $twofaStatus['method'] === 'totp' ? 'TOTP Authenticator' : 'LINE OTP'; ?></strong>
                            </p>
                            <form method="POST" id="twofaManageForm" class="flex flex-col sm:flex-row sm:items-center gap-2">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="action" id="twofaManageAction" value="2fa_regenerate_codes">
                                <label for="confirm_2fa_password" class="sr-only">รหัสผ่านปัจจุบันเพื่อยืนยัน</label>
                                <input type="password" id="confirm_2fa_password" name="confirm_2fa_password" required autocomplete="current-password"
                                       placeholder="กรอกรหัสผ่านปัจจุบันเพื่อยืนยัน"
                                       class="cc-input flex-1">
                                <div class="flex gap-2">
                                    <button type="submit" onclick="document.getElementById('twofaManageAction').value='2fa_regenerate_codes';"
                                            class="cc-btn cc-btn-ghost cc-btn-sm">สร้างรหัสสำรองใหม่</button>
                                    <?php if (!$twofaForced): ?>
                                    <button type="button" id="disableTwofaBtn" class="cc-btn cc-btn-danger cc-btn-sm">ปิดใช้งาน</button>
                                    <?php endif; ?>
                                </div>
                            </form>
                            <?php if ($twofaForced): ?>
                            <p class="text-xs fl-t-sub">นโยบายระบบหรือบทบาทของคุณบังคับใช้ 2FA จึงไม่สามารถปิดใช้งานเองได้</p>
                            <?php endif; ?>
                        </div>

                    <?php else: ?>
                        <div class="flex flex-col sm:flex-row gap-3">
                            <form method="POST" class="flex-1">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="action" value="2fa_start_totp">
                                <button type="submit" class="cc-btn cc-btn-primary w-full"><i class="fa-solid fa-qrcode text-xs"></i> ตั้งค่าด้วย TOTP Authenticator</button>
                            </form>
                            <?php if (twofaLineAvailable()): ?>
                            <form method="POST" class="flex-1 flex gap-2">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="action" value="2fa_start_line">
                                <label for="pf_line_cid" class="sr-only">หมายเลข CID</label>
                                <input type="text" id="pf_line_cid" name="line_cid" required placeholder="หมายเลข CID" class="cc-input flex-1">
                                <button type="submit" class="cc-btn cc-btn-ghost whitespace-nowrap"><i class="fa-brands fa-line text-sm"></i> LINE OTP</button>
                            </form>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const form = document.getElementById('profileForm');
    if (form) {
        form.addEventListener('submit', function(e) {
            const cur = form.querySelector('input[name="current_password"]').value;
            const np  = form.querySelector('input[name="new_password"]').value;
            const cp  = form.querySelector('input[name="confirm_password"]').value;

            if (!cur.trim()) {
                e.preventDefault();
                pmAlert('ต้องกรอกรหัสผ่านปัจจุบันเพื่อยืนยันตัวตน', 'warning', 'กรุณากรอกรหัสผ่านปัจจุบัน');
                return;
            }
            if (np && np !== cp) {
                e.preventDefault();
                pmAlert('รหัสผ่านใหม่และยืนยันรหัสผ่านไม่ตรงกัน', 'error', 'รหัสผ่านไม่ตรงกัน');
                return;
            }
            if (np && np.length < 6) {
                e.preventDefault();
                pmAlert('รหัสผ่านใหม่ต้องมีความยาวอย่างน้อย 6 ตัวอักษร', 'warning', 'รหัสผ่านสั้นเกินไป');
                return;
            }
        });
    }

    const disableBtn = document.getElementById('disableTwofaBtn');
    const manageForm = document.getElementById('twofaManageForm');
    if (disableBtn && manageForm) {
        disableBtn.addEventListener('click', async function() {
            const pwdInput = document.getElementById('confirm_2fa_password');
            if (!pwdInput || !pwdInput.value.trim()) {
                pmAlert('กรุณากรอกรหัสผ่านปัจจุบันเพื่อยืนยันการปิดใช้งาน 2FA', 'warning', 'กรุณากรอกรหัสผ่าน');
                pwdInput?.focus();
                return;
            }
            const ok = await pmConfirm('ต้องการปิดใช้งานการยืนยันตัวตนสองชั้น (2FA) ใช่หรือไม่?', {
                title: 'ปิดใช้งาน 2FA',
                confirmText: 'ปิดใช้งาน',
                danger: true
            });
            if (ok) {
                document.getElementById('twofaManageAction').value = '2fa_disable';
                manageForm.submit();
            }
        });
    }
});
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
