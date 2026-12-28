<?php
// init.php จัดการ session_set_cookie_params() + session_start() + db connection ให้แล้ว
require_once __DIR__ . '/../src/init.php';
if (!function_exists('getSystemLogoMeta')) {
    require_once __DIR__ . '/../src/modules/shared/attachments.php';
}
$logoMeta = function_exists('getSystemLogoMeta') ? getSystemLogoMeta() : null;
$logoFile = __DIR__ . '/assets/img/logo.png';
$logoVer  = !empty($logoMeta['sha256'])
    ? substr((string)$logoMeta['sha256'], 0, 12)
    : (file_exists($logoFile) ? (string)filemtime($logoFile) : '0');
$logoUrl  = 'logo.php?v=' . rawurlencode($logoVer);

// ใช้ค่าจาก session หรือ global variables
$hospitalName = $_SESSION['hospital_name'] ?? $GLOBALS['hospitalName'] ?? (function_exists('defaultHospitalName') ? defaultHospitalName() : 'โรงพยาบาลแก่งสนามนาง');
$departmentName = $_SESSION['department_name'] ?? $GLOBALS['departmentName'] ?? 'กลุ่มงานสุขภาพดิจิทัล';
$systemName = $_SESSION['system_name'] ?? $GLOBALS['systemName'] ?? 'H-AMS';

$error = '';
$oauthError = '';
$oauthInfo  = '';
if (!empty($_SESSION['oauth_error'])) {
    $oauthError = (string) $_SESSION['oauth_error'];
    unset($_SESSION['oauth_error']);
}
if (!empty($_SESSION['oauth_info'])) {
    $oauthInfo = (string) $_SESSION['oauth_info'];
    unset($_SESSION['oauth_info']);
}

$oauthProviderEnabled = function_exists('getSetting') && getSetting('oauth_provider_enabled', '0') === '1';
$oauthThaidEnabled    = function_exists('getSetting') && getSetting('oauth_thaid_enabled', '0') === '1';
$hasOauthProviders    = $oauthProviderEnabled || $oauthThaidEnabled;

// สร้างตาราง login_attempts หากยังไม่มี (เช็คครั้งเดียว ไม่กระทบ performance)
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        ip VARCHAR(45) NOT NULL,
        username VARCHAR(255) DEFAULT NULL,
        success TINYINT(1) NOT NULL DEFAULT 0,
        attempted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `stage` enum('password','twofa') NOT NULL DEFAULT 'password',
        INDEX idx_ip_time (ip, attempted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (PDOException $e) {
    error_log("login_attempts table init failed: " . $e->getMessage());
}

// ลบ log เก่าเกิน 30 วันแบบสุ่ม (1% ของการเรียก) — กันตารางโตไม่จำกัด โดยไม่ต้องพึ่ง cron job
if (mt_rand(1, 100) === 1) {
    try {
        $pdo->exec("DELETE FROM login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 30 DAY)");
    } catch (PDOException $e) {
        error_log("login_attempts cleanup failed: " . $e->getMessage());
    }
}

$client_ip = getClientIp();

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    // CSRF check
    if (!verifyCsrfToken()) {
        $error = "Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่";
    }

    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    // ตรวจสอบ rate limit (ทั้ง IP และ username) ก่อนเช็ค password
    $locked = !empty($error);
    if (!$locked) {
        $lockoutCheck = checkIpLockout($client_ip);
        $userLockoutCheck = ($username !== '') ? checkUsernameLockout($username, 'password') : ['locked' => false, 'lock_minutes' => 0];
        if ($lockoutCheck['locked'] || $userLockoutCheck['locked']) {
            $locked = true;
            $waitMin = max($lockoutCheck['locked'] ? $lockoutCheck['lock_minutes'] : 0, $userLockoutCheck['locked'] ? $userLockoutCheck['lock_minutes'] : 0);
            $error = "พยายาม login ผิดมากเกินไป กรุณารอ {$waitMin} นาทีแล้วลองใหม่";
        }
    }

    if (!$locked) {
        try {
            $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ? AND status = 'active'");
            $stmt->execute([$username]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            $loginOk = $user && password_verify($password, $user['password']);

            // บันทึกความพยายาม login (ทั้งสำเร็จและล้มเหลว)
            try {
                $logStmt = $pdo->prepare("INSERT INTO login_attempts (ip, username, success) VALUES (?, ?, ?)");
                $logStmt->execute([$client_ip, $username, $loginOk ? 1 : 0]);
            } catch (PDOException $e) {
                error_log("Login attempt log error: " . $e->getMessage());
            }

            if ($loginOk) {
                if (twofaRequiredFor($user)) {
                    session_regenerate_id(true);
                    $_SESSION['pending_2fa'] = ['user_id' => (int)$user['id'], 'username' => $user['username']];
                    unset($_SESSION['twofa_setup']); // clear any stale enrollment left by a different user on this browser

                    $twofaStatusNow = twofaStatus((int)$user['id']);
                    header("Location: " . ($twofaStatusNow['confirmed'] ? 'twofa_verify' : 'twofa_setup'));
                    exit;
                }

                finishLogin($user);
                // finishLogin() redirects and exits — nothing reachable after this line
            } else {
                logAudit('login_failed', 'session', null, 'login ล้มเหลว username=' . $username);
                $error = "ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง";
            }
        } catch (PDOException $e) {
            error_log("Login error: " . $e->getMessage());
            $error = "เกิดข้อผิดพลาดในการเข้าสู่ระบบ กรุณาลองใหม่อีกครั้ง";
        }
    }
}
require_once __DIR__ . '/../src/auth_layout.php';

$footerHtml = '&copy; ' . date('Y') . ' ' . htmlspecialchars($hospitalName, ENT_QUOTES, 'UTF-8')
    . ' · ' . htmlspecialchars($departmentName, ENT_QUOTES, 'UTF-8');

authLayoutStart('เข้าสู่ระบบ', [
    'subtitle'   => 'Hospital Asset & Maintenance System',
    'subtitle2'  => 'ระบบบริหารครุภัณฑ์และแจ้งซ่อม',
    'wide'       => true,
    'footerHtml' => $footerHtml,
]);
?>
            <style>
                #togglePw:hover { color: var(--ink-strong); }
            </style>
            <form method="POST" id="loginForm" class="space-y-4">
                <?php echo csrfField(); ?>

                <?php if ($error): ?>
                <div role="alert" aria-live="polite">
                    <?php echo renderFlash('bad', $error); ?>
                </div>
                <?php endif; ?>

                <?php if ($oauthError): ?>
                <div role="alert" aria-live="polite">
                    <?php echo renderFlash('bad', $oauthError); ?>
                </div>
                <?php endif; ?>

                <?php if ($oauthInfo): ?>
                <div role="status" aria-live="polite">
                    <?php echo renderFlash('info', $oauthInfo); ?>
                </div>
                <?php endif; ?>

                <div class="fl-field">
                    <label for="login_username" class="cc-label">ชื่อผู้ใช้</label>
                    <div style="position:relative; width:100%;">
                        <i class="fa-regular fa-user fl-t-sub text-sm pointer-events-none" style="position:absolute; left:14px; top:50%; transform:translateY(-50%);" aria-hidden="true"></i>
                        <input type="text" name="username" id="login_username" required autocomplete="username"
                               class="cc-input" style="padding-left: 2.5rem;"
                               placeholder="username">
                    </div>
                </div>

                <div class="fl-field">
                    <label for="login_password" class="cc-label">รหัสผ่าน</label>
                    <div style="position:relative; width:100%;">
                        <i class="fa-solid fa-lock fl-t-sub text-sm pointer-events-none" style="position:absolute; left:14px; top:50%; transform:translateY(-50%);" aria-hidden="true"></i>
                        <input type="password" name="password" id="login_password" required autocomplete="current-password"
                               class="cc-input" style="padding-left: 2.5rem; padding-right: 2.5rem;"
                               placeholder="••••••••">
                        <button type="button" id="togglePw" aria-label="แสดงหรือซ่อนรหัสผ่าน" aria-pressed="false"
                                style="position:absolute; right:8px; top:50%; transform:translateY(-50%); background:transparent; border:0; padding:6px; cursor:pointer;"
                                class="fl-t-sub transition-colors">
                            <i class="fa-regular fa-eye text-sm"></i>
                        </button>
                    </div>
                </div>

                <button type="submit" id="loginSubmitBtn" class="cc-btn cc-btn-primary w-full">
                    <span class="btn-label">เข้าสู่ระบบ</span>
                    <i class="fa-solid fa-arrow-right text-xs btn-icon"></i>
                </button>
            </form>

            <?php if ($hasOauthProviders): ?>
            <style>
                .oauth-btn {
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    gap: 0.625rem;
                    width: 100%;
                    padding: 0.65rem 1rem;
                    border-radius: 0.75rem;
                    font-size: 0.875rem;
                    font-weight: 600;
                    text-decoration: none;
                    border: 1.5px solid var(--border);
                    background: var(--surface);
                    color: var(--ink-strong);
                    transition: transform 0.12s ease, border-color 0.15s ease, background-color 0.15s ease, box-shadow 0.15s ease;
                }
                .oauth-btn:hover {
                    border-color: var(--from);
                    background: var(--sunken);
                    box-shadow: 0 2px 8px rgba(0, 0, 0, 0.06);
                    transform: translateY(-1px);
                }
                .oauth-btn:active {
                    transform: translateY(0);
                }
                .oauth-btn-icon {
                    width: 1.375rem;
                    height: 1.375rem;
                    object-fit: contain;
                    flex-shrink: 0;
                }
            </style>

            <div class="relative my-5">
                <div class="absolute inset-0 flex items-center"><div class="w-full border-t fl-bd"></div></div>
                <div class="relative flex justify-center">
                    <span class="px-3 text-xs fl-t-sub" style="background: var(--surface);">หรือเข้าสู่ระบบด้วย</span>
                </div>
            </div>

            <div class="space-y-3">
                <?php if ($oauthProviderEnabled): ?>
                <a href="auth_provider" class="oauth-btn">
                    <img src="assets/img/provider-id.svg" alt="Provider ID" class="oauth-btn-icon">
                    <span>เข้าสู่ระบบด้วย Provider ID</span>
                </a>
                <?php endif; ?>

                <?php if ($oauthThaidEnabled): ?>
                <a href="auth_thaid" class="oauth-btn">
                    <img src="assets/img/thaid.svg" alt="ThaiD" class="oauth-btn-icon">
                    <span>เข้าสู่ระบบด้วย ThaiD</span>
                </a>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <div class="relative my-5">
                <div class="absolute inset-0 flex items-center"><div class="w-full border-t fl-bd"></div></div>
                <div class="relative flex justify-center">
                    <span class="px-3 text-xs fl-t-sub" style="background: var(--surface);">ยังไม่มีบัญชี?</span>
                </div>
            </div>

            <a href="register" class="cc-btn cc-btn-ghost w-full">
                <i class="fa-solid fa-user-plus text-xs"></i>
                สมัครสมาชิก
            </a>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const u = document.querySelector('input[name="username"]');
            if (u && !u.value) u.focus();

            const togglePw = document.getElementById('togglePw');
            const pwInput = document.querySelector('input[name="password"]');
            const pwIcon  = togglePw?.querySelector('i');
            togglePw?.addEventListener('click', () => {
                const isPw = pwInput.type === 'password';
                pwInput.type = isPw ? 'text' : 'password';
                pwIcon.classList.toggle('fa-eye');
                pwIcon.classList.toggle('fa-eye-slash');
                togglePw.setAttribute('aria-pressed', isPw ? 'true' : 'false');
            });

            const form = document.getElementById('loginForm');
            const btn  = document.getElementById('loginSubmitBtn');
            form?.addEventListener('submit', () => {
                if (!btn) return;
                btn.disabled = true;
                const lbl = btn.querySelector('.btn-label');
                const icn = btn.querySelector('.btn-icon');
                if (lbl) lbl.textContent = 'กำลังเข้าสู่ระบบ...';
                if (icn) icn.className = 'fa-solid fa-circle-notch fa-spin text-xs btn-icon';
            });
        });
    </script>
<?php authLayoutEnd(); ?>