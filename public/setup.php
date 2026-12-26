<?php
// setup.php - หน้า setup เริ่มต้น (ตรวจสอบ .env + DB connectivity + ติดตั้ง schema/seed +
// ตั้งรหัสผ่าน admin) — สถานะทั้งหมดอ่านจาก DB จริงทุกครั้ง ไม่มีไฟล์ lock แยก
require_once __DIR__ . '/../src/env.php';
loadEnv(__DIR__ . '/../.env');

if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
               || (($_SERVER['SERVER_PORT'] ?? null) == 443);
    session_name(env('SESSION_NAME', 'KNHRE_SESS'));
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

require_once __DIR__ . '/../src/csrf.php';
require_once __DIR__ . '/../src/installer.php';

$connection_error = null;
$pdo              = null;

$default_config = [
    'host'     => env('DB_HOST', '127.0.0.1'),
    'port'     => env('DB_PORT', '3306'),
    'username' => env('DB_USER', ''),
    'password' => env('DB_PASS', ''),
    'dbname'   => env('DB_NAME', ''),
];

if (empty($default_config['host']) || empty($default_config['username']) || empty($default_config['dbname'])) {
    $connection_error = "ยังไม่ได้สร้างไฟล์ .env (คัดลอกจาก .env.example แล้วกรอกค่า DB_HOST, DB_NAME, DB_USER, DB_PASS)";
} else {
    try {
        $pdo = new PDO(
            "mysql:host={$default_config['host']};port={$default_config['port']};dbname={$default_config['dbname']};charset=utf8mb4",
            $default_config['username'],
            $default_config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    } catch (PDOException $e) {
        error_log("Setup connection check failed: " . $e->getMessage());
        $connection_error = "ไม่สามารถเชื่อมต่อฐานข้อมูลด้วยค่าใน .env (ตรวจ DB_HOST/DB_USER/DB_PASS/DB_NAME)";
    }
}

// ---------------------------------------------------------------------------
// State machine — ประเมินสถานะจาก DB จริงทุกครั้งที่โหลดหน้า (ไม่มี session flag/lock file)
// $step: null (ไม่มีอะไรต้องทำ -> redirect ไป login) | 'schema' | 'admin_password'
// ---------------------------------------------------------------------------
$step          = null;
$installResult = null;
$flashError    = null;

if ($connection_error === null) {
    if (installerNeedsSchema($pdo)) {
        $step = 'schema';
    } elseif (installerNeedsAdminPassword($pdo)) {
        $step = 'admin_password';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $step !== null) {
    $action = $_POST['action'] ?? '';

    if (!verifyCsrfToken()) {
        $flashError = 'CSRF token ไม่ถูกต้อง กรุณาโหลดหน้านี้ใหม่แล้วลองอีกครั้ง';
    } elseif ($action === 'install' && $step === 'schema') {
        $installResult = installerRunSchema($pdo);
        if (empty($installResult['errors']) && !installerNeedsSchema($pdo)) {
            $step = installerNeedsAdminPassword($pdo) ? 'admin_password' : null;
        }
    } elseif ($action === 'set_admin_password' && $step === 'admin_password') {
        $password = (string)($_POST['password'] ?? '');
        $confirm  = (string)($_POST['password_confirm'] ?? '');
        if (strlen($password) < 6) {
            $flashError = 'รหัสผ่านใหม่ต้องมีความยาวอย่างน้อย 6 ตัวอักษร';
        } elseif ($password !== $confirm) {
            $flashError = 'รหัสผ่านทั้งสองช่องไม่ตรงกัน';
        } elseif (installerSetAdminPassword($pdo, $password)) {
            $step = null;
        } else {
            // เปลี่ยนไปแล้วจากแท็บ/คำขอก่อนหน้า (กดซ้ำ) — โหลดหน้าใหม่จะเห็นว่าเสร็จแล้วเอง
            $flashError = 'รหัสผ่านนี้ถูกเปลี่ยนไปแล้วก่อนหน้านี้ กรุณาโหลดหน้านี้ใหม่';
        }
    }
}

// ถ้าไม่มีอะไรต้องทำแล้ว (ผ่านทั้ง schema และ admin_password หรือไม่เคยต้องทำเลย) -> ไป login
if ($step === null && $connection_error === null) {
    header("Location: index");
    exit;
}

$envChecks      = installerCheckEnvironment($pdo);
$envErrorCount  = 0;
$envWarnCount   = 0;
foreach ($envChecks as $chk) {
    if ($chk['status'] === 'error') {
        $envErrorCount++;
    } elseif ($chk['status'] === 'warn') {
        $envWarnCount++;
    }
}
require_once __DIR__ . '/../src/auth_layout.php';

$currentStepNum = $connection_error ? 1 : ($step === 'schema' ? 2 : 3);
$stepsMeta = [
    1 => 'เชื่อมต่อฐานข้อมูล',
    2 => 'ติดตั้งตาราง',
    3 => 'รหัสผ่าน Admin',
];

authLayoutStart('ตั้งค่าระบบเริ่มต้น', [
    'subtitle'   => 'H-AMS — ระบบบริหารครุภัณฑ์และแจ้งซ่อมสำหรับโรงพยาบาล',
    'wide'       => true,
    'footerHtml' => '<i class="fa-solid fa-headset mr-1"></i> หากพบปัญหาในการตั้งค่า กรุณาติดต่อกลุ่มงานสุขภาพดิจิทัล',
]);
?>
                <!-- Stepper -->
                <div class="grid grid-cols-3 gap-2 mb-5">
                    <?php foreach ($stepsMeta as $num => $label):
                        $isDone = $num < $currentStepNum;
                        $isCur  = $num === $currentStepNum;
                        $tone   = $isDone ? 'fl-tone-ok' : ($isCur ? 'fl-tone-brand' : 'fl-tone-neutral');
                    ?>
                    <div class="fl-toned <?php echo $tone; ?> rounded-xl px-2.5 py-2 text-center">
                        <div class="text-xs font-bold"><?php echo $isDone ? '<i class="fa-solid fa-check"></i>' : $num; ?></div>
                        <div class="text-[11px] font-medium truncate mt-0.5"><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <?php if ($flashError && $step !== null): ?>
                <div role="alert" aria-live="polite" class="fl-flash fl-flash-bad">
                    <i class="fa-solid fa-circle-exclamation"></i>
                    <span><?php echo htmlspecialchars($flashError, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
                <?php endif; ?>

                <?php if ($connection_error): ?>
                <div class="fl-toned fl-tone-warn rounded-xl p-4 mb-4">
                    <div class="flex items-start gap-3">
                        <i class="fa-solid fa-screwdriver-wrench text-lg mt-0.5"></i>
                        <div>
                            <h2 class="text-sm font-bold">ต้องการการตั้งค่าเริ่มต้น</h2>
                            <p class="text-xs mt-1">ระบบตรวจพบว่ายังไม่ได้ตั้งค่าฐานข้อมูล กรุณาตั้งค่าไฟล์ <code class="font-mono">.env</code> ก่อนเริ่มใช้งาน</p>
                        </div>
                    </div>
                </div>

                <div class="rounded-xl fl-bg-sunken border fl-bd p-4 mb-5 space-y-3">
                    <h3 class="text-sm font-semibold fl-t-strong flex items-center gap-2">
                        <i class="fa-solid fa-database fl-t-brand"></i>
                        สถานะการเชื่อมต่อฐานข้อมูล
                    </h3>

                    <div class="fl-flash fl-flash-bad" style="margin-bottom:0;">
                        <i class="fa-solid fa-circle-xmark"></i>
                        <div>
                            <p class="font-semibold">ไม่สามารถเชื่อมต่อฐานข้อมูลได้</p>
                            <p class="text-xs mt-0.5"><?php echo htmlspecialchars($connection_error, ENT_QUOTES, 'UTF-8'); ?></p>
                        </div>
                    </div>

                    <p class="text-xs fl-t-sub leading-relaxed">
                        ค่าเชื่อมต่อถูกตั้งไว้ในไฟล์ <code class="font-mono px-1.5 py-0.5 rounded border fl-bd" style="background: var(--surface);">.env</code> (ที่ root ของโปรเจกต์)
                        แก้ไฟล์นั้นโดยตรงแล้วกดทดสอบการเชื่อมต่ออีกครั้ง
                    </p>
                </div>

                <button type="button" onclick="location.reload()" class="cc-btn cc-btn-primary w-full">
                    <i class="fa-solid fa-plug text-xs"></i>
                    ทดสอบการเชื่อมต่ออีกครั้ง
                </button>

                <?php elseif ($step === 'schema'): ?>
                <div class="fl-toned fl-tone-info rounded-xl p-4 mb-5">
                    <div class="flex items-start gap-3">
                        <i class="fa-solid fa-database text-lg mt-0.5"></i>
                        <div>
                            <h2 class="text-sm font-bold">พร้อมติดตั้งฐานข้อมูล</h2>
                            <p class="text-xs mt-1 leading-relaxed">
                                เชื่อมต่อฐานข้อมูลสำเร็จแล้ว แต่ยังไม่มีตาราง — กดปุ่มด้านล่างเพื่อสร้างตารางและข้อมูลเริ่มต้นทั้งหมด (แผนก, บัญชี admin, สิทธิ์การใช้งาน, เมนู ฯลฯ)
                            </p>
                        </div>
                    </div>
                </div>

                <?php if ($installResult !== null): ?>
                <div class="rounded-xl fl-bg-sunken border fl-bd p-4 mb-5">
                    <h3 class="text-sm font-semibold fl-t-strong mb-1">ผลการติดตั้งครั้งล่าสุด</h3>
                    <p class="text-xs fl-t-sub mb-3">
                        สำเร็จ <?php echo count($installResult['applied']); ?> คำสั่ง ·
                        ล้มเหลว <?php echo count($installResult['errors']); ?> คำสั่ง
                    </p>
                    <?php if (!empty($installResult['errors'])): ?>
                    <div class="fl-toned fl-tone-bad rounded-lg p-3 space-y-1 max-h-60 overflow-y-auto">
                        <?php foreach ($installResult['errors'] as $err): ?>
                        <p class="text-xs font-mono break-all"><?php echo htmlspecialchars($err, ENT_QUOTES, 'UTF-8'); ?></p>
                        <?php endforeach; ?>
                    </div>
                    <p class="text-xs fl-t-sub mt-3">
                        แก้ปัญหาข้างต้นแล้วกด "ติดตั้งฐานข้อมูล" อีกครั้งได้เลย — install.sql ลบตารางเดิมทิ้งก่อนสร้างใหม่ทุกครั้ง จึงรันซ้ำได้ปลอดภัยเสมอ
                    </p>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <form method="POST" id="installSchemaForm">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="install">
                    <button type="submit" class="cc-btn cc-btn-primary w-full">
                        <i class="fa-solid fa-database text-xs"></i>
                        ติดตั้งฐานข้อมูล
                    </button>
                </form>
                <script>
                document.getElementById('installSchemaForm')?.addEventListener('submit', function(e) {
                    e.preventDefault();
                    const form = this;
                    Swal.fire({
                        icon: 'warning',
                        title: 'ยืนยันการติดตั้งฐานข้อมูล?',
                        text: 'จะสร้างตารางและข้อมูลเริ่มต้นทั้งหมดตาม DB/install.sql — ใช้กับฐานข้อมูลเปล่าเท่านั้น',
                        showCancelButton: true,
                        confirmButtonText: 'ติดตั้งเลย',
                        cancelButtonText: 'ยกเลิก'
                    }).then((r) => { if (r.isConfirmed) form.submit(); });
                });
                </script>

                <?php elseif ($step === 'admin_password'): ?>
                <div class="fl-toned fl-tone-ok rounded-xl p-4 mb-5">
                    <div class="flex items-start gap-3">
                        <i class="fa-solid fa-circle-check text-lg mt-0.5"></i>
                        <div>
                            <h2 class="text-sm font-bold">ติดตั้งฐานข้อมูลสำเร็จแล้ว</h2>
                            <p class="text-xs mt-1">
                                ขั้นตอนสุดท้าย — ตั้งรหัสผ่านใหม่ให้บัญชี <code class="font-mono font-semibold">admin</code> แทนรหัสผ่านเริ่มต้น
                            </p>
                        </div>
                    </div>
                </div>

                <style>
                .setup-pw-toggle {
                    position: absolute;
                    right: 8px;
                    top: 50%;
                    transform: translateY(-50%);
                    background: transparent;
                    border: 0;
                    padding: 6px;
                    cursor: pointer;
                    color: var(--ink-subtle);
                    transition: color 0.15s ease;
                }
                .setup-pw-toggle:hover {
                    color: var(--ink-strong);
                }
                </style>
                <form method="POST" class="space-y-4">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="set_admin_password">
                    <div class="fl-field">
                        <label for="setup_pw" class="cc-label">รหัสผ่านใหม่</label>
                        <div style="position:relative; width:100%;">
                            <input type="password" id="setup_pw" name="password" required minlength="6" autocomplete="new-password"
                                   class="cc-input" style="padding-right: 2.5rem;" placeholder="อย่างน้อย 6 ตัวอักษร">
                            <button type="button" class="toggle-pw-btn setup-pw-toggle" data-target="setup_pw" aria-label="แสดงหรือซ่อนรหัสผ่าน">
                                <i class="fa-regular fa-eye text-sm"></i>
                            </button>
                        </div>
                    </div>
                    <div class="fl-field">
                        <label for="setup_pw_confirm" class="cc-label">ยืนยันรหัสผ่านใหม่</label>
                        <div style="position:relative; width:100%;">
                            <input type="password" id="setup_pw_confirm" name="password_confirm" required minlength="6" autocomplete="new-password"
                                   class="cc-input" style="padding-right: 2.5rem;" placeholder="กรอกรหัสผ่านอีกครั้ง">
                            <button type="button" class="toggle-pw-btn setup-pw-toggle" data-target="setup_pw_confirm" aria-label="แสดงหรือซ่อนรหัสผ่าน">
                                <i class="fa-regular fa-eye text-sm"></i>
                            </button>
                        </div>
                    </div>
                    <button type="submit" class="cc-btn cc-btn-primary w-full">
                        <i class="fa-solid fa-key text-xs"></i>
                        ตั้งรหัสผ่านและเข้าสู่ระบบ
                    </button>
                </form>
                <script>
                document.querySelectorAll('.toggle-pw-btn').forEach((btn) => {
                    btn.addEventListener('click', () => {
                        const input = document.getElementById(btn.dataset.target);
                        const icon = btn.querySelector('i');
                        if (!input || !icon) return;
                        const isPw = input.type === 'password';
                        input.type = isPw ? 'text' : 'password';
                        icon.classList.toggle('fa-eye');
                        icon.classList.toggle('fa-eye-slash');
                    });
                });
                </script>
                <?php endif; ?>

                <!-- Pre-flight Check -->
                <div class="mt-6 rounded-xl fl-bg-sunken border fl-bd p-4">
                    <div class="flex items-center justify-between gap-2 mb-3 flex-wrap">
                        <div class="text-xs font-bold fl-t-strong flex items-center gap-2">
                            <i class="fa-solid fa-server fl-t-brand"></i>
                            <span>ตรวจสอบความพร้อมของเซิร์ฟเวอร์ (Pre-flight Check)</span>
                        </div>
                        <?php if ($envErrorCount > 0): ?>
                        <span class="fl-status fl-tone-bad">พบข้อผิดพลาด <?php echo $envErrorCount; ?> รายการ</span>
                        <?php elseif ($envWarnCount > 0): ?>
                        <span class="fl-status fl-tone-warn">คำเตือน <?php echo $envWarnCount; ?> รายการ</span>
                        <?php else: ?>
                        <span class="fl-status fl-tone-ok">พร้อมใช้งาน</span>
                        <?php endif; ?>
                    </div>
                    <div class="space-y-2">
                        <?php foreach ($envChecks as $chk):
                            $st = $chk['status'];
                            $tone = $st === 'ok' ? 'fl-tone-ok' : ($st === 'warn' ? 'fl-tone-warn' : 'fl-tone-bad');
                            $icon = $st === 'ok' ? 'fa-circle-check' : ($st === 'warn' ? 'fa-triangle-exclamation' : 'fa-circle-xmark');
                        ?>
                        <div class="flex items-start justify-between gap-3 p-2.5 rounded-lg border fl-bd" style="background: var(--surface);">
                            <div class="flex items-start gap-2 min-w-0">
                                <i class="fa-solid <?php echo $icon; ?> mt-0.5 text-xs <?php echo $tone; ?>" style="color: var(--tone);"></i>
                                <div class="min-w-0">
                                    <div class="text-xs font-semibold fl-t-strong leading-relaxed"><?php echo htmlspecialchars($chk['label'], ENT_QUOTES, 'UTF-8'); ?></div>
                                    <div class="text-[11px] fl-t-sub mt-0.5 leading-relaxed"><?php echo htmlspecialchars($chk['detail'], ENT_QUOTES, 'UTF-8'); ?></div>
                                </div>
                            </div>
                            <span class="fl-status <?php echo $tone; ?> font-mono text-[11px]" title="ต้องการ: <?php echo htmlspecialchars($chk['required'], ENT_QUOTES, 'UTF-8'); ?>">
                                <?php echo htmlspecialchars($chk['current'], ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
<?php authLayoutEnd(); ?>
