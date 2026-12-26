<?php
require_once __DIR__ . '/../src/init.php';

$userId = $_SESSION['pending_2fa']['user_id'] ?? null;
if ($userId === null) {
    header('Location: login');
    exit;
}
$userId = (int)$userId;
$pendingUsername = $_SESSION['pending_2fa']['username'] ?? '';
$clientIp = getClientIp();

$error = '';
$maxAttempts = 5;
$_SESSION['pending_2fa']['fail_count'] = $_SESSION['pending_2fa']['fail_count'] ?? 0;

$ipLockoutCheck = checkIpLockout($clientIp);
$userLockoutCheck = checkUsernameLockout($pendingUsername);
$isLocked = $ipLockoutCheck['locked'] || $userLockoutCheck['locked'];
$lockMinutes = max(
    $ipLockoutCheck['locked'] ? $ipLockoutCheck['lock_minutes'] : 0,
    $userLockoutCheck['locked'] ? $userLockoutCheck['lock_minutes'] : 0
);

if (!$isLocked && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'verify') {
    if (!verifyCsrfToken()) {
        $error = 'คำขอไม่ถูกต้อง กรุณาลองใหม่';
    } elseif ($_SESSION['pending_2fa']['fail_count'] >= $maxAttempts) {
        $error = 'กรอกรหัสผิดครบจำนวนที่กำหนด กรุณาเข้าสู่ระบบใหม่';
        unset($_SESSION['pending_2fa'], $_SESSION['twofa_setup']);
        header('Location: login');
        exit;
    } else {
        $code = trim($_POST['code'] ?? '');
        if (twofaVerifyCode($userId, $code)) {
            $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ? AND status = 'active'");
            $stmt->execute([$userId]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$user) {
                unset($_SESSION['pending_2fa'], $_SESSION['twofa_setup']);
                header('Location: login');
                exit;
            }
            finishLogin($user);
        } else {
            try {
                $logStmt = $pdo->prepare("INSERT INTO login_attempts (ip, username, success, stage) VALUES (?, ?, 0, 'twofa')");
                $logStmt->execute([$clientIp, $pendingUsername]);
            } catch (PDOException $e) {
                error_log("2FA attempt log error: " . $e->getMessage());
            }
            $_SESSION['pending_2fa']['fail_count']++;
            $left = $maxAttempts - $_SESSION['pending_2fa']['fail_count'];
            $ipLockoutCheck = checkIpLockout($clientIp);
            $userLockoutCheck = checkUsernameLockout($pendingUsername);
            $isLocked = $ipLockoutCheck['locked'] || $userLockoutCheck['locked'];
            $lockMinutes = max(
                $ipLockoutCheck['locked'] ? $ipLockoutCheck['lock_minutes'] : 0,
                $userLockoutCheck['locked'] ? $userLockoutCheck['lock_minutes'] : 0
            );
            $error = $isLocked
                ? "พยายามผิดมากเกินไป กรุณารอ {$lockMinutes} นาทีแล้วลองใหม่"
                : ($left > 0 ? "รหัสไม่ถูกต้อง (เหลืออีก {$left} ครั้ง)" : 'กรอกรหัสผิดครบจำนวนที่กำหนด กรุณาเข้าสู่ระบบใหม่');
            if ($left <= 0 && !$isLocked) {
                unset($_SESSION['pending_2fa'], $_SESSION['twofa_setup']);
                header('Location: login');
                exit;
            }
        }
    }
}

$twofaStatusForVerify = twofaStatus($userId);
$lineSendMessage = '';
if (!$isLocked && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_line_otp') {
    if (!verifyCsrfToken()) {
        $lineSendMessage = 'คำขอไม่ถูกต้อง กรุณาลองใหม่';
    } else {
        $lastSent = (int)($_SESSION['pending_2fa']['line_last_sent'] ?? 0);
        $waitSec = 60 - (time() - $lastSent);
        if ($waitSec > 0) {
            $lineSendMessage = "กรุณารอ {$waitSec} วินาทีก่อนส่งรหัสใหม่อีกครั้ง";
        } else {
            $result = twofaSendLineLoginOtp($userId);
            if ($result['success']) {
                $_SESSION['pending_2fa']['line_last_sent'] = time();
            }
            $lineSendMessage = $result['success']
                ? 'ส่งรหัสไปยัง LINE แล้ว กรุณาตรวจสอบและกรอกรหัสด้านล่าง'
                : ('ส่งไม่สำเร็จ: ' . ($result['message'] ?? '') . ' — ใช้รหัสจากแอป Authenticator หรือรหัสสำรองแทนได้');
        }
    }
}

if (isset($_GET['cancel'])) {
    unset($_SESSION['pending_2fa'], $_SESSION['twofa_setup']);
    header('Location: login');
    exit;
}

$csrfToken = generateCsrfToken();
require_once __DIR__ . '/../src/auth_layout.php';

$isLineMethod = ($twofaStatusForVerify['method'] ?? '') === 'line';
$verifySubtitle = $isLineMethod
    ? 'บัญชี "' . $pendingUsername . '" เปิดใช้ LINE OTP — กดส่งรหัสหรือกรอกรหัสสำรอง'
    : 'บัญชี "' . $pendingUsername . '" เปิดใช้ 2FA — กรอกรหัส 6 หลักจากแอป Authenticator หรือรหัสสำรอง';

authLayoutStart('ยืนยันตัวตน', [
    'subtitle'   => $verifySubtitle,
    'icon'       => 'fa-solid fa-shield-halved',
    'wide'       => false,
    'footerHtml' => '<a href="?cancel=1" class="hover:underline"><i class="fa-solid fa-arrow-left mr-1"></i>ยกเลิก กลับไปหน้าเข้าสู่ระบบ</a>',
]);
?>
        <?php if ($error): ?>
        <div role="alert" aria-live="polite">
            <?php echo renderFlash('bad', $error); ?>
        </div>
        <?php endif; ?>

        <?php if ($isLocked): ?>
            <a href="?cancel=1" class="cc-btn cc-btn-ghost w-full">กลับไปหน้าเข้าสู่ระบบ</a>
        <?php else: ?>
            <?php if ($isLineMethod): ?>
                <?php if ($lineSendMessage): ?>
                <div role="status" aria-live="polite">
                    <?php echo renderFlash('info', $lineSendMessage); ?>
                </div>
                <?php endif; ?>
                <form method="POST" class="mb-4">
                    <input type="hidden" name="action" value="send_line_otp">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                    <button type="submit" class="cc-btn cc-btn-ghost w-full">
                        <i class="fa-brands fa-line text-sm"></i> ส่งรหัสยืนยันทางระบบหมอพร้อม
                    </button>
                </form>
            <?php endif; ?>
            <form method="POST" id="twofaVerifyForm" class="space-y-4">
                <input type="hidden" name="action" value="verify">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                <div class="fl-field">
                    <label for="verify_code" class="cc-label">รหัส 6 หลัก หรือรหัสสำรอง</label>
                    <input type="text" id="verify_code" name="code" maxlength="10" autocomplete="one-time-code" required autofocus
                           placeholder="000000"
                           class="cc-input text-center font-mono tracking-widest">
                </div>
                <button type="submit" id="verifySubmitBtn" class="cc-btn cc-btn-primary w-full">
                    <span class="btn-label">ยืนยัน</span>
                </button>
                <a href="?cancel=1" class="cc-btn cc-btn-ghost w-full">ยกเลิก กลับไปหน้าเข้าสู่ระบบ</a>
            </form>
            <script>
            document.getElementById('twofaVerifyForm')?.addEventListener('submit', function() {
                const btn = document.getElementById('verifySubmitBtn');
                if (btn) {
                    btn.disabled = true;
                    const lbl = btn.querySelector('.btn-label');
                    if (lbl) lbl.textContent = 'กำลังตรวจสอบ...';
                }
            });
            </script>
        <?php endif; ?>
<?php authLayoutEnd(); ?>
