<?php
$pageTitle = "ความปลอดภัย";
require_once __DIR__ . '/../src/init.php';

// Defense-in-depth: หน้านี้สำหรับ admin เท่านั้น (มี sensitive data เช่น MOPH Alert credentials)
if (!isLoggedIn() || !isAdmin()) {
    http_response_code(403);
    exit('Forbidden');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf_token']) || empty($_SESSION['csrf_token']) ||
        !hash_equals((string)$_SESSION['csrf_token'], (string)$_POST['csrf_token'])) {
        $_SESSION['error'] = "Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่อีกครั้ง";
        header("Location: security"); exit;
    }

    if (isset($_POST['save_security_settings'])) {
        $settingsInput = is_array($_POST['settings'] ?? null) ? $_POST['settings'] : [];
        $rawRoles = $settingsInput['twofa_required_roles'] ?? [];
        if (!is_array($rawRoles)) {
            $rawRoles = [];
        }
        $mophAlertUrl = trim((string)($settingsInput['moph_alert_api_url'] ?? ''));
        if ($mophAlertUrl !== '') {
            $urlCheck = validateSafeExternalHttpsUrl($mophAlertUrl);
            if (!$urlCheck['ok']) {
                $_SESSION['error'] = 'MOPH Alert API URL ไม่ถูกต้องหรือไม่ปลอดภัย (' . $urlCheck['message'] . ')';
                header("Location: security"); exit;
            }
        }
        $validRoleCodes = $pdo->query("SELECT code FROM roles")->fetchAll(PDO::FETCH_COLUMN);
        $roles = array_values(array_intersect($validRoleCodes, $rawRoles));
        $payload = [
            'twofa_enabled'            => isset($settingsInput['twofa_enabled']) ? '1' : '0',
            'twofa_required_roles'     => implode(',', $roles),
            'twofa_totp_issuer'        => trim((string)($settingsInput['twofa_totp_issuer'] ?? '')),
            'twofa_line_setup_message' => trim((string)($settingsInput['twofa_line_setup_message'] ?? '')),
            'moph_alert_api_url'       => $mophAlertUrl,
            'moph_alert_client_key'    => trim((string)($settingsInput['moph_alert_client_key'] ?? '')),
        ];
        $ok = 0;
        foreach ($payload as $k => $v) if (saveSetting($k, $v)) $ok++;

        // เว้นว่างในฟอร์ม secret key แปลว่า "ไม่เปลี่ยน" (ค่าเดิมไม่แสดงกลับมาในฟอร์มด้วยเหตุผลด้านความปลอดภัย)
        $secretInput = trim((string)($settingsInput['moph_alert_secret_key'] ?? ''));
        if ($secretInput !== '') {
            if (saveSetting('moph_alert_secret_key', $secretInput)) $ok++;
        }

        if ($ok > 0) logAudit('save_settings', 'settings', null, 'บันทึกการตั้งค่า 2FA/ความปลอดภัย');
        $_SESSION[$ok > 0 ? 'success' : 'error'] = $ok > 0 ? "บันทึกการตั้งค่าความปลอดภัยเรียบร้อยแล้ว" : "ไม่สามารถบันทึกได้";
        header("Location: security"); exit;
    }
}

include __DIR__ . '/../src/header.php';

$twofa_enabled       = getSetting('twofa_enabled', '0');
$twofa_required      = array_values(array_filter(array_map('trim', explode(',', (string)getSetting('twofa_required_roles', '')))));
$twofa_totp_issuer   = getSetting('twofa_totp_issuer', '');
$twofa_line_message  = getSetting('twofa_line_setup_message', '');
$moph_alert_api_url  = getSetting('moph_alert_api_url', '');
$moph_alert_client   = getSetting('moph_alert_client_key', '');
$moph_alert_has_secret = getSetting('moph_alert_secret_key', '') !== '';
$allRoles = $pdo->query("SELECT code, name_th FROM roles ORDER BY sort_order")->fetchAll(PDO::FETCH_ASSOC);
?>

<style>
.sec-switch {
    position: relative;
    display: inline-flex;
    align-items: center;
    width: 44px;
    height: 24px;
    flex-shrink: 0;
    cursor: pointer;
}
.sec-switch input {
    position: absolute;
    opacity: 0;
    width: 0;
    height: 0;
}
.sec-switch-track {
    position: absolute;
    inset: 0;
    border-radius: 999px;
    background: var(--sunken);
    border: 1px solid var(--border);
    transition: background 0.18s ease, border-color 0.18s ease;
}
.sec-switch-track::after {
    content: '';
    position: absolute;
    top: 2px;
    left: 2px;
    width: 18px;
    height: 18px;
    border-radius: 999px;
    background: var(--surface);
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.22);
    transition: transform 0.18s ease;
}
.sec-switch input:checked + .sec-switch-track {
    background: linear-gradient(135deg, var(--from), var(--to));
    border-color: transparent;
}
.sec-switch input:checked + .sec-switch-track::after {
    transform: translateX(20px);
    background: var(--on-grad);
}
.sec-switch input:focus-visible + .sec-switch-track {
    outline: 2px solid var(--from);
    outline-offset: 2px;
}
.sec-role-chip {
    background: var(--surface);
    transition: background-color 0.15s ease, border-color 0.15s ease;
}
.sec-role-chip:hover {
    background: var(--sunken);
    border-color: var(--card-border);
}
</style>

<div class="space-y-6 max-w-5xl mx-auto">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าหลัก', 'href' => 'index'],
        ['label' => 'ความปลอดภัย'],
    ]); ?>

    <div>
        <h2 class="text-xl font-bold fl-t-strong tracking-tight">ความปลอดภัย</h2>
        <p class="text-sm fl-t-sub mt-0.5">ยืนยันตัวตนสองชั้น (2FA) — TOTP Authenticator และ LINE OTP ผ่าน MOPH Alert API</p>
    </div>

    <?php if (isset($_SESSION['success'])): ?>
        <?php echo renderFlash('ok', (string)$_SESSION['success']); unset($_SESSION['success']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['error'])): ?>
        <?php echo renderFlash('bad', (string)$_SESSION['error']); unset($_SESSION['error']); ?>
    <?php endif; ?>

    <form method="POST" class="space-y-6">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateCsrfToken(), ENT_QUOTES, 'UTF-8'); ?>">

        <section class="fl-box">
            <div class="fl-box-head">
                <div class="flex items-center gap-3">
                    <div class="fl-tile fl-tone-brand" style="width:36px;height:36px;font-size:14px;">
                        <i class="fa-solid fa-shield-halved"></i>
                    </div>
                    <div>
                        <h3>ยืนยันตัวตนสองชั้น (2FA)</h3>
                        <p class="text-xs fl-t-sub">TOTP Authenticator และ LINE OTP (ผ่าน MOPH Alert API)</p>
                    </div>
                </div>
                <label class="sec-switch" title="เปิดหรือปิดระบบ 2FA">
                    <input type="checkbox" name="settings[twofa_enabled]" value="1" aria-label="เปิดใช้งานการยืนยันตัวตนสองชั้น (2FA)" <?php echo $twofa_enabled === '1' ? 'checked' : ''; ?>>
                    <span class="sec-switch-track"></span>
                </label>
            </div>
            <div class="fl-box-body grid grid-cols-1 md:grid-cols-2 gap-4">
                <div class="md:col-span-2 fl-field">
                    <span class="cc-label">บังคับ 2FA สำหรับบทบาท</span>
                    <div class="flex flex-wrap gap-3 pt-2">
                        <?php foreach ($allRoles as $r): ?>
                        <label class="sec-role-chip inline-flex items-center gap-2 text-sm fl-t px-3 py-1.5 rounded-lg border fl-bd cursor-pointer">
                            <input type="checkbox" name="settings[twofa_required_roles][]" value="<?php echo htmlspecialchars($r['code'], ENT_QUOTES, 'UTF-8'); ?>"
                                   <?php echo in_array($r['code'], $twofa_required, true) ? 'checked' : ''; ?>
                                   class="rounded">
                            <?php echo htmlspecialchars($r['name_th'], ENT_QUOTES, 'UTF-8'); ?>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <p class="text-xs fl-t-sub mt-1">กำหนดรายบุคคลเพิ่มเติม (บังคับ/ยกเว้น) ได้ที่หน้า "จัดการผู้ใช้"</p>
                </div>
                <div class="fl-field">
                    <label for="sec_totp_issuer" class="cc-label">ชื่อ Issuer สำหรับแอป Authenticator</label>
                    <input type="text" id="sec_totp_issuer" name="settings[twofa_totp_issuer]" value="<?php echo htmlspecialchars($twofa_totp_issuer, ENT_QUOTES, 'UTF-8'); ?>" placeholder="ค่าเริ่มต้น: ชื่อโรงพยาบาล" class="cc-input">
                </div>
                <div class="md:col-span-2 fl-field">
                    <label for="sec_line_msg" class="cc-label">ข้อความอธิบายหน้ากรอก CID (LINE OTP)</label>
                    <textarea id="sec_line_msg" name="settings[twofa_line_setup_message]" rows="2" class="cc-textarea"><?php echo htmlspecialchars($twofa_line_message, ENT_QUOTES, 'UTF-8'); ?></textarea>
                </div>
                <div class="fl-field">
                    <label for="sec_moph_client" class="cc-label">MOPH Alert API — Client Key</label>
                    <input type="text" id="sec_moph_client" name="settings[moph_alert_client_key]" value="<?php echo htmlspecialchars($moph_alert_client, ENT_QUOTES, 'UTF-8'); ?>" class="cc-input font-mono">
                </div>
                <div class="fl-field">
                    <label for="sec_moph_secret" class="cc-label">MOPH Alert API — Secret Key</label>
                    <input type="password" id="sec_moph_secret" name="settings[moph_alert_secret_key]"
                           placeholder="<?php echo $moph_alert_has_secret ? 'ตั้งค่าไว้แล้ว — เว้นว่างไว้เพื่อไม่เปลี่ยน' : ''; ?>"
                           class="cc-input font-mono">
                </div>
                <div class="md:col-span-2 fl-field">
                    <label for="sec_moph_url" class="cc-label">MOPH Alert API — URL</label>
                    <input type="text" id="sec_moph_url" name="settings[moph_alert_api_url]" value="<?php echo htmlspecialchars($moph_alert_api_url, ENT_QUOTES, 'UTF-8'); ?>" placeholder="https://..." class="cc-input font-mono">
                    <p class="text-xs fl-t-sub mt-1">MOPH Alert API เป็นคนละบริการกับ MOPH Line Notify (ตั้งค่าได้ในหน้า "ตั้งค่าระบบ") — ใช้สำหรับส่ง OTP ไปยัง CID รายบุคคลเพื่อ 2FA เท่านั้น</p>
                </div>
                <div class="md:col-span-2 flex flex-wrap justify-end gap-2 pt-2">
                    <button type="submit" name="save_security_settings" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-floppy-disk text-xs"></i> บันทึกการตั้งค่าความปลอดภัย
                    </button>
                </div>
            </div>
        </section>
    </form>
</div>

<?php include __DIR__ . '/../src/footer.php'; ?>
