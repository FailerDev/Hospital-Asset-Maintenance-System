<?php
// src/init.php already require_once's src/totp.php (Task 5), so totpProvisioningUri()
// and the totp*() functions called indirectly via functions.php are available here.
require_once __DIR__ . '/../src/init.php';

$userId = $_SESSION['pending_2fa']['user_id'] ?? null;
if ($userId === null) {
    header('Location: login');
    exit;
}
$userId = (int)$userId;
$pendingUsername = $_SESSION['pending_2fa']['username'] ?? '';

// ถ้ายืนยันแล้วจริงใน DB แต่ session นี้ไม่ได้เพิ่งผ่านขั้นตอนยืนยันจริง — ไปหน้า verify แทน
$twofaStatusNow = twofaStatus($userId);
$justConfirmed = ($_SESSION['pending_2fa']['setup_just_confirmed'] ?? null) === $userId;
if ($twofaStatusNow['confirmed'] && !$justConfirmed) {
    header('Location: twofa_verify');
    exit;
}

if (isset($_GET['cancel'])) {
    unset($_SESSION['pending_2fa'], $_SESSION['twofa_setup']);
    header('Location: login');
    exit;
}
if (isset($_GET['switch'])) {
    unset($_SESSION['twofa_setup']);
    header('Location: twofa_setup');
    exit;
}

$lineAvailable = twofaLineAvailable();
$error = '';
$recoveryCodes = null;
$lineSendMessage = '';

$pending = ($_SESSION['twofa_setup']['user_id'] ?? null) === $userId ? $_SESSION['twofa_setup'] : null;
$pendingMethod = !empty($pending['line_cid'] ?? null) ? 'line' : (isset($pending['secret']) ? 'totp' : null);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'start_totp') {
    if (!verifyCsrfToken()) {
        $error = 'คำขอไม่ถูกต้อง กรุณาลองใหม่';
    } else {
        twofaSetupTotp($userId);
        $pending = $_SESSION['twofa_setup'];
        $pendingMethod = 'totp';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'start_line') {
    if (!verifyCsrfToken()) {
        $error = 'คำขอไม่ถูกต้อง กรุณาลองใหม่';
    } else {
        $lastSent = (int)($_SESSION['pending_2fa']['line_last_sent'] ?? 0);
        $waitSec = 60 - (time() - $lastSent);
        if ($waitSec > 0) {
            $error = "กรุณารอ {$waitSec} วินาทีก่อนส่งรหัสยืนยันอีกครั้ง";
        } else {
            $cid = trim($_POST['line_cid'] ?? '');
            if ($cid === '') {
                $error = 'กรุณากรอกหมายเลข CID';
            } else {
                $result = twofaSetupLine($userId, $cid);
                if ($result['success']) {
                    $_SESSION['pending_2fa']['line_last_sent'] = time();
                    $_SESSION['pending_2fa']['setup_fail_count'] = 0;
                    $pending = $_SESSION['twofa_setup'];
                    $pendingMethod = 'line';
                    $lineSendMessage = 'ส่งรหัสยืนยันไปยัง LINE แล้ว กรุณากรอกรหัสด้านล่าง';
                } else {
                    $error = 'ส่งไม่สำเร็จ: ' . ($result['message'] ?? '') . ' — ลองใหม่หรือเลือกตั้งค่าด้วย TOTP Authenticator แทน';
                }
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'confirm_totp') {
    if (!verifyCsrfToken()) {
        $error = 'คำขอไม่ถูกต้อง กรุณาลองใหม่';
    } else {
        $fails = (int)($_SESSION['pending_2fa']['setup_fail_count'] ?? 0);
        if ($fails >= 5) {
            unset($_SESSION['twofa_setup'], $_SESSION['pending_2fa']['setup_fail_count']);
            $pending = null; $pendingMethod = null;
            $error = 'กรอกรหัสผิดเกินจำนวนที่กำหนด กรุณาเริ่มตั้งค่าใหม่';
        } else {
            $result = twofaConfirmTotp($userId, trim($_POST['code'] ?? ''));
            if ($result['ok']) {
                $recoveryCodes = $result['recovery_codes'];
                $_SESSION['pending_2fa']['setup_just_confirmed'] = $userId;
                unset($_SESSION['pending_2fa']['setup_fail_count']);
            } else {
                $_SESSION['pending_2fa']['setup_fail_count'] = $fails + 1;
                $left = max(0, 5 - ($fails + 1));
                $error = "รหัสยืนยัน 6 หลักไม่ถูกต้อง (เหลืออีก {$left} ครั้ง)";
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'confirm_line') {
    if (!verifyCsrfToken()) {
        $error = 'คำขอไม่ถูกต้อง กรุณาลองใหม่';
    } else {
        $fails = (int)($_SESSION['pending_2fa']['setup_fail_count'] ?? 0);
        if ($fails >= 5) {
            unset($_SESSION['twofa_setup'], $_SESSION['pending_2fa']['setup_fail_count']);
            $pending = null; $pendingMethod = null;
            $error = 'กรอกรหัสผิดเกินจำนวนที่กำหนด กรุณาขอส่งรหัสใหม่';
        } else {
            $result = twofaConfirmLine($userId, trim($_POST['line_code'] ?? ''));
            if ($result['ok']) {
                $recoveryCodes = $result['recovery_codes'];
                $_SESSION['pending_2fa']['setup_just_confirmed'] = $userId;
                unset($_SESSION['pending_2fa']['setup_fail_count']);
            } else {
                $_SESSION['pending_2fa']['setup_fail_count'] = $fails + 1;
                $left = max(0, 5 - ($fails + 1));
                $error = "รหัสยืนยันไม่ถูกต้องหรือหมดอายุ (เหลืออีก {$left} ครั้ง)";
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'finish') {
    if (!verifyCsrfToken() || ($_SESSION['pending_2fa']['setup_just_confirmed'] ?? null) !== $userId) {
        header('Location: login');
        exit;
    }
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ? AND status = 'active'");
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        unset($_SESSION['pending_2fa'], $_SESSION['twofa_setup']);
        header('Location: login');
        exit;
    }
    finishLogin($user);
}

$issuer = getSetting('twofa_totp_issuer', '') ?: getSetting('hospital_name', 'KNHRE');
$provisioningUri = ($pendingMethod === 'totp' && !empty($pending['secret']))
    ? totpProvisioningUri($pending['secret'], $pendingUsername, (string)$issuer)
    : null;
$csrfToken = generateCsrfToken();
require_once __DIR__ . '/../src/auth_layout.php';

$setupTitle = 'ตั้งค่ายืนยันตัวตนสองชั้น';
$setupIcon  = 'fa-solid fa-shield-halved';
if ($recoveryCodes !== null) {
    $setupTitle = 'ตั้งค่า 2FA สำเร็จ';
    $setupIcon  = 'fa-solid fa-circle-check';
} elseif ($pendingMethod === 'totp') {
    $setupTitle = 'ตั้งค่าด้วย TOTP Authenticator';
    $setupIcon  = 'fa-solid fa-qrcode';
} elseif ($pendingMethod === 'line') {
    $setupTitle = 'ตั้งค่าด้วย LINE OTP';
    $setupIcon  = 'fa-brands fa-line';
}

authLayoutStart($setupTitle, [
    'subtitle'   => 'บัญชี "' . $pendingUsername . '" ต้องเปิดใช้ 2FA ก่อนเข้าใช้งานระบบ',
    'icon'       => $setupIcon,
    'wide'       => true,
    'footerHtml' => '<a href="?cancel=1" class="hover:underline"><i class="fa-solid fa-xmark mr-1"></i>ยกเลิก กลับไปหน้าเข้าสู่ระบบ</a>',
]);
?>
        <?php if ($recoveryCodes !== null): ?>
            <p class="text-sm fl-t-sub mb-4">บันทึกรหัสสำรอง 10 ชุดนี้ไว้ในที่ปลอดภัย — ใช้แทนการยืนยัน 2FA ได้กรณีเข้าโทรศัพท์/แอปไม่ได้ (แสดงครั้งเดียวเท่านั้น)</p>
            <div class="fl-toned fl-tone-warn rounded-xl p-4 mb-4">
                <div id="recoveryCodesGrid" class="font-mono text-sm grid grid-cols-2 gap-1.5">
                    <?php foreach ($recoveryCodes as $rc): ?>
                        <code class="font-semibold"><?php echo htmlspecialchars($rc, ENT_QUOTES, 'UTF-8'); ?></code>
                    <?php endforeach; ?>
                </div>
                <button type="button" id="copyRecoveryBtn" class="cc-btn cc-btn-ghost cc-btn-sm mt-3 w-full">
                    <i class="fa-regular fa-copy text-xs"></i> คัดลอกรหัสสำรองทั้งหมด
                </button>
            </div>
            <form method="POST">
                <input type="hidden" name="action" value="finish">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                <button type="submit" class="cc-btn cc-btn-primary w-full">
                    <i class="fa-solid fa-check text-xs"></i> ฉันบันทึกรหัสสำรองแล้ว เข้าสู่ระบบ
                </button>
            </form>
            <script>
            document.getElementById('copyRecoveryBtn')?.addEventListener('click', function() {
                const codes = <?php echo json_encode(implode("\n", $recoveryCodes), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
                navigator.clipboard?.writeText(codes).then(() => {
                    this.innerHTML = '<i class="fa-solid fa-check text-xs"></i> คัดลอกแล้ว';
                });
            });
            </script>

        <?php elseif ($pendingMethod === 'totp'): ?>
            <p class="text-sm fl-t-sub mb-4 text-center">สแกน QR ด้านล่างด้วยแอป Authenticator (Google / Microsoft Authenticator)</p>
            <div class="flex justify-center mt-4 mb-4">
                <div class="bg-white p-3 rounded-xl border fl-bd inline-block">
                    <div id="qrcode"></div>
                </div>
            </div>
            <div class="flex items-center gap-2 mb-4">
                <div class="flex-1 rounded-lg fl-bg-sunken border fl-bd px-3 py-2 text-center font-mono text-xs tracking-widest fl-t-strong break-all"><?php echo htmlspecialchars($pending['secret'], ENT_QUOTES, 'UTF-8'); ?></div>
                <button type="button" id="copySecretBtn" class="cc-btn cc-btn-ghost cc-btn-sm" title="คัดลอกรหัสลับ" aria-label="คัดลอกรหัสลับ">
                    <i class="fa-regular fa-copy text-xs"></i>
                </button>
            </div>
            <?php if ($error): ?><div role="alert" aria-live="polite"><?php echo renderFlash('bad', $error); ?></div><?php endif; ?>
            <form method="POST" class="space-y-3">
                <input type="hidden" name="action" value="confirm_totp">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                <div class="fl-field">
                    <label for="totp_code" class="cc-label">รหัสยืนยัน 6 หลัก</label>
                    <input type="text" id="totp_code" name="code" maxlength="6" pattern="\d{6}" inputmode="numeric" autocomplete="one-time-code" required autofocus placeholder="000000"
                           class="cc-input text-center font-mono tracking-widest">
                </div>
                <button type="submit" class="cc-btn cc-btn-primary w-full">ยืนยัน</button>
            </form>
            <?php if ($lineAvailable): ?><a href="?switch=1" class="block text-center text-xs fl-t-sub hover:underline mt-4">เลือกตั้งค่าด้วย LINE OTP แทน</a><?php endif; ?>
            <script src="assets/js/qrcode.min.js"></script>
            <script>
                new QRCode(document.getElementById("qrcode"), { text: <?php echo json_encode($provisioningUri, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>, width: 180, height: 180 });
                document.getElementById('copySecretBtn')?.addEventListener('click', function() {
                    navigator.clipboard?.writeText(<?php echo json_encode((string)$pending['secret'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>).then(() => {
                        this.innerHTML = '<i class="fa-solid fa-check text-xs"></i>';
                    });
                });
            </script>

        <?php elseif ($pendingMethod === 'line'): ?>
            <?php if ($lineSendMessage): ?><div role="status" aria-live="polite"><?php echo renderFlash('info', $lineSendMessage); ?></div><?php endif; ?>
            <?php if ($error): ?><div role="alert" aria-live="polite"><?php echo renderFlash('bad', $error); ?></div><?php endif; ?>
            <form method="POST" class="space-y-3">
                <input type="hidden" name="action" value="confirm_line">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                <div class="fl-field">
                    <label for="line_otp_code" class="cc-label">รหัสยืนยันจาก LINE (6 หลัก)</label>
                    <input type="text" id="line_otp_code" name="line_code" maxlength="6" pattern="\d{6}" inputmode="numeric" autocomplete="one-time-code" required autofocus placeholder="000000"
                           class="cc-input text-center font-mono tracking-widest">
                </div>
                <button type="submit" class="cc-btn cc-btn-primary w-full">ยืนยัน</button>
            </form>
            <a href="?switch=1" class="block text-center text-xs fl-t-sub hover:underline mt-4">เลือกตั้งค่าด้วย TOTP Authenticator แทน</a>

        <?php else: ?>
            <p class="text-sm fl-t-sub mb-4">เลือกวิธีที่ต้องการใช้ยืนยันตัวตนสองชั้น</p>
            <?php if ($error): ?><div role="alert" aria-live="polite"><?php echo renderFlash('bad', $error); ?></div><?php endif; ?>
            <style>
            .twofa-choice-btn {
                background: var(--surface);
                transition: background-color 0.15s ease, border-color 0.15s ease;
            }
            .twofa-choice-btn:hover {
                background: var(--sunken);
                border-color: var(--card-border);
            }
            </style>
            <div class="space-y-3">
                <form method="POST">
                    <input type="hidden" name="action" value="start_totp">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                    <button type="submit" class="twofa-choice-btn w-full flex items-center gap-3 p-4 rounded-xl border fl-bd text-left cursor-pointer">
                        <div class="fl-tile fl-tone-brand"><i class="fa-solid fa-qrcode"></i></div>
                        <span class="min-w-0">
                            <strong class="block text-sm fl-t-strong">TOTP Authenticator</strong>
                            <small class="text-xs fl-t-sub">สแกน QR ด้วยแอป Google Authenticator, Microsoft Authenticator ฯลฯ</small>
                        </span>
                    </button>
                </form>
                <?php if ($lineAvailable): ?>
                <form method="POST" class="p-4 rounded-xl border fl-bd space-y-3" style="background: var(--surface);">
                    <input type="hidden" name="action" value="start_line">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="flex items-center gap-3">
                        <div class="fl-tile fl-tone-ok"><i class="fa-brands fa-line"></i></div>
                        <div>
                            <strong class="block text-sm fl-t-strong">LINE OTP (หมอพร้อม)</strong>
                            <p class="text-xs fl-t-sub"><?php echo htmlspecialchars(getSetting('twofa_line_setup_message', ''), ENT_QUOTES, 'UTF-8'); ?></p>
                        </div>
                    </div>
                    <div class="fl-field">
                        <label for="setup_line_cid" class="cc-label">หมายเลข CID</label>
                        <input type="text" id="setup_line_cid" name="line_cid" required placeholder="กรอกหมายเลข CID" class="cc-input">
                    </div>
                    <button type="submit" class="cc-btn cc-btn-ghost w-full">
                        <i class="fa-brands fa-line text-xs"></i> ส่งรหัสยืนยัน
                    </button>
                </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
<?php authLayoutEnd(); ?>
