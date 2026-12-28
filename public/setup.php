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
require_once __DIR__ . '/../src/palette.php';

$connection_error = null;
$pdo              = null;

$default_config = [
    'host'     => env('DB_HOST', '127.0.0.1'),
    'port'     => env('DB_PORT', '3306'),
    'username' => env('DB_USER', ''),
    'password' => env('DB_PASS', ''),
    'dbname'   => env('DB_NAME', ''),
];

$isMissingEnvConfig = empty($default_config['host']) || empty($default_config['username']) || empty($default_config['dbname']);

if ($isMissingEnvConfig) {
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
        $connection_error = "ไม่สามารถเชื่อมต่อฐานข้อมูลด้วยค่าใน .env (ตรวจ DB_HOST / DB_PORT / DB_NAME / DB_USER / DB_PASS)";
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

$currentStepNum = $connection_error ? 1 : ($step === 'schema' ? 2 : 3);
$stepsMeta = [
    1 => 'เชื่อมต่อฐานข้อมูล',
    2 => 'ติดตั้งตาราง',
    3 => 'รหัสผ่าน Admin',
];

$fallbackHosp = function_exists('defaultHospitalName') ? defaultHospitalName() : 'โรงพยาบาลแก่งสนามนาง';
$fallbackDept = function_exists('defaultDepartmentName') ? defaultDepartmentName() : 'กลุ่มงานสุขภาพดิจิทัล';
$sessHosp     = isset($_SESSION['hospital_name']) ? trim((string)$_SESSION['hospital_name']) : '';
$hospitalName = ($sessHosp !== '' && !preg_match('/xxx$/iu', $sessHosp)) ? $sessHosp : $fallbackHosp;
$departmentName = isset($_SESSION['department_name']) && trim((string)$_SESSION['department_name']) !== ''
    ? trim((string)$_SESSION['department_name'])
    : $fallbackDept;

$palettes       = getAvailablePalettes();
$defaultPalette = getDefaultPalette();

$logoFile = __DIR__ . '/assets/img/logo.png';
$logoVer  = file_exists($logoFile) ? (string)filemtime($logoFile) : '1';
$logoUrl  = 'logo.php?v=' . rawurlencode($logoVer);

$assetVer = static function (string $rel): string {
    $p = __DIR__ . '/' . $rel;
    return file_exists($p) ? (string)filemtime($p) : '1';
};

$versionFile = __DIR__ . '/../VERSION';
$appVer      = is_readable($versionFile) ? trim((string)file_get_contents($versionFile)) : '';

$stpEsc = static function ($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
};
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ตั้งค่าระบบเริ่มต้น · <?php echo $stpEsc($hospitalName); ?></title>
    <link rel="icon" type="image/png" href="<?php echo $stpEsc($logoUrl); ?>">
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#14626B">

    <link rel="stylesheet" href="assets/css/fontawesome.min.css?v=<?php echo $assetVer('assets/css/fontawesome.min.css'); ?>">
    <link rel="stylesheet" href="assets/css/tailwind.min.css?v=<?php echo $assetVer('assets/css/tailwind.min.css'); ?>">
    <link rel="stylesheet" href="assets/css/tokens.css?v=<?php echo $assetVer('assets/css/tokens.css'); ?>">
    <link rel="stylesheet" href="assets/css/kit.css?v=<?php echo $assetVer('assets/css/kit.css'); ?>">
    <link rel="stylesheet" href="assets/css/fonts.css?v=<?php echo $assetVer('assets/css/fonts.css'); ?>">
    <script src="assets/js/sweetalert2.min.js?v=<?php echo $assetVer('assets/js/sweetalert2.min.js'); ?>"></script>

    <script>
    (function() {
        try {
            var saved = localStorage.getItem('knhre-theme');
            var sysDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
            if (saved === 'dark' || (!saved && sysDark)) {
                document.documentElement.classList.add('dark');
            }
            var validPalettes = <?php echo json_encode(array_keys($palettes)); ?>;
            var defaultPal = <?php echo json_encode($defaultPalette); ?>;
            var pal = localStorage.getItem('knhre-palette');
            document.documentElement.dataset.palette = (pal && validPalettes.indexOf(pal) !== -1) ? pal : defaultPal;
        } catch (e) {}
    })();
    </script>

    <style>
        .stp-shell {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px 16px;
        }
        .stp-card {
            width: 100%;
            max-width: 940px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 22px;
            box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04), 0 20px 44px -22px rgba(8, 41, 46, 0.12);
            overflow: hidden;
        }
        html.dark .stp-card {
            box-shadow: 0 1px 2px rgba(0, 0, 0, 0.35), 0 24px 52px -22px rgba(0, 0, 0, 0.62);
        }
        .stp-hero {
            padding: 20px 24px;
            background: linear-gradient(135deg, color-mix(in srgb, var(--from) 10%, var(--surface)) 0%, var(--surface) 64%);
            border-bottom: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
        }
        .stp-brand {
            display: flex;
            align-items: center;
            gap: 14px;
            min-width: 0;
        }
        .stp-logo-tile {
            width: 48px;
            height: 48px;
            border-radius: 14px;
            background: var(--surface);
            border: 1px solid var(--border);
            box-shadow: 0 2px 6px rgba(15, 23, 42, 0.05);
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 6px;
            flex-shrink: 0;
        }
        .stp-logo-tile img {
            width: 100%;
            height: 100%;
            object-fit: contain;
        }
        .stp-eyebrow {
            font-size: 10.5px;
            font-weight: 700;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            color: var(--from);
            line-height: 1.2;
        }
        .stp-title {
            margin: 2px 0 0;
            font-size: 1.25rem;
            font-weight: 700;
            color: var(--ink-strong);
            letter-spacing: -0.01em;
            line-height: 1.3;
        }
        .stp-subtitle {
            margin: 2px 0 0;
            font-size: 0.78rem;
            color: var(--ink-subtle);
            line-height: 1.45;
        }
        .stp-hero-right {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .stp-stepper {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px;
            border-radius: 999px;
            background: color-mix(in srgb, var(--sunken) 65%, var(--surface));
            border: 1px solid var(--border);
            flex-wrap: wrap;
        }
        .stp-step-pill {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 5px 11px 5px 6px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 600;
            color: var(--ink-subtle);
            border: 1px solid transparent;
            white-space: nowrap;
            line-height: 1.2;
        }
        .stp-step-num {
            width: 20px;
            height: 20px;
            border-radius: 999px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 11px;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
            background: var(--surface);
            border: 1px solid var(--border);
            color: var(--ink-subtle);
            flex-shrink: 0;
        }
        .stp-step-pill.is-active {
            background: var(--ink-strong);
            color: var(--surface);
            border-color: var(--ink-strong);
        }
        .stp-step-pill.is-active .stp-step-num {
            background: color-mix(in srgb, var(--surface) 18%, transparent);
            border-color: color-mix(in srgb, var(--surface) 28%, transparent);
            color: var(--surface);
        }
        .stp-step-pill.is-done {
            background: var(--ok-soft-bg);
            color: var(--ok-soft-ink);
            border-color: color-mix(in srgb, var(--ok-soft-ink) 22%, var(--border));
        }
        .stp-step-pill.is-done .stp-step-num {
            background: var(--ok-soft-ink);
            border-color: var(--ok-soft-ink);
            color: var(--surface);
            font-size: 10px;
        }
        .stp-ctrl-group {
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .stp-tool-btn {
            width: 34px;
            height: 34px;
            border-radius: 999px;
            border: 1px solid var(--border);
            background: var(--surface);
            color: var(--ink-subtle);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            font-size: 13px;
            transition: border-color 0.15s ease, color 0.15s ease, background-color 0.15s ease;
        }
        .stp-tool-btn:hover {
            color: var(--ink-strong);
            border-color: color-mix(in srgb, var(--from) 40%, var(--border));
            background: var(--sunken);
        }
        #stpThemeToggle .stp-icon-dark.hidden,
        #stpThemeToggle .stp-icon-light.hidden { display: none !important; }

        /* 2-Column Balanced Workspace */
        .stp-grid {
            display: grid;
            grid-template-columns: minmax(0, 7fr) minmax(0, 5fr);
        }
        .stp-col-main {
            padding: 24px;
            border-right: 1px solid var(--border);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            gap: 18px;
            min-width: 0;
        }
        .stp-col-side {
            padding: 24px;
            background: color-mix(in srgb, var(--sunken) 38%, var(--surface));
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            gap: 16px;
            min-width: 0;
        }
        .stp-step-kicker {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            color: var(--from);
        }
        .stp-sec-title {
            margin: 4px 0 0;
            font-size: 1.0625rem;
            font-weight: 700;
            color: var(--ink-strong);
            line-height: 1.4;
        }
        .stp-sec-desc {
            margin: 4px 0 0;
            font-size: 0.825rem;
            color: var(--ink);
            line-height: 1.6;
        }
        .stp-panel {
            background: color-mix(in srgb, var(--sunken) 52%, var(--surface));
            border: 1px solid var(--border);
            border-radius: 16px;
            padding: 16px;
        }
        .stp-alert {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 12px 14px;
            border-radius: 14px;
            font-size: 0.8125rem;
            line-height: 1.55;
            border: 1px solid var(--border);
        }
        .stp-alert i { margin-top: 2px; flex-shrink: 0; }
        .stp-alert-bad {
            background: var(--danger-soft-bg);
            color: var(--danger-soft-ink);
            border-color: color-mix(in srgb, var(--danger-soft-ink) 24%, var(--border));
        }
        .stp-alert-warn {
            background: var(--warn-soft-bg);
            color: var(--warn-soft-ink);
            border-color: color-mix(in srgb, var(--warn-soft-ink) 24%, var(--border));
        }
        .stp-alert-ok {
            background: var(--ok-soft-bg);
            color: var(--ok-soft-ink);
            border-color: color-mix(in srgb, var(--ok-soft-ink) 24%, var(--border));
        }
        .stp-meta-chips {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            margin-top: 12px;
        }
        .stp-chip {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 3px 10px;
            border-radius: 999px;
            background: var(--surface);
            border: 1px solid var(--border);
            font-size: 11.5px;
            color: var(--ink);
            font-variant-numeric: tabular-nums;
            max-width: 100%;
        }
        .stp-chip-key {
            font-size: 10.5px;
            font-weight: 700;
            color: var(--ink-subtle);
            text-transform: uppercase;
        }
        .stp-chip-val {
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-weight: 600;
            color: var(--ink-strong);
            word-break: break-all;
        }
        .stp-guide-list {
            list-style: none;
            margin: 14px 0 0;
            padding: 14px 0 0;
            border-top: 1px solid var(--border);
            display: flex;
            flex-direction: column;
            gap: 9px;
        }
        .stp-guide-item {
            display: flex;
            align-items: flex-start;
            gap: 9px;
            font-size: 0.8rem;
            line-height: 1.55;
            color: var(--ink);
        }
        .stp-guide-idx {
            width: 19px;
            height: 19px;
            border-radius: 999px;
            background: color-mix(in srgb, var(--from) 12%, var(--surface));
            border: 1px solid color-mix(in srgb, var(--from) 24%, var(--border));
            color: var(--from);
            font-size: 10.5px;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            margin-top: 1px;
        }
        .stp-code {
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-size: 11.5px;
            padding: 1px 6px;
            border-radius: 6px;
            background: var(--surface);
            border: 1px solid var(--border);
            color: var(--ink-strong);
            word-break: break-word;
        }
        .stp-actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px;
            padding-top: 4px;
        }
        .stp-btn {
            height: 40px;
            padding: 0 20px;
            border-radius: 999px;
            font-family: inherit;
            font-size: 0.84375rem;
            font-weight: 600;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            cursor: pointer;
            transition: background-color 0.15s ease, border-color 0.15s ease, filter 0.15s ease, transform 0.12s ease;
        }
        .stp-btn:active { transform: translateY(1px); }
        .stp-btn-primary {
            background: var(--ink-strong);
            color: var(--surface);
            border: 1px solid var(--ink-strong);
        }
        .stp-btn-primary:hover {
            filter: brightness(1.12);
        }
        html.dark .stp-btn-primary:hover {
            filter: brightness(0.93);
        }
        .stp-btn-ghost {
            background: var(--surface);
            color: var(--ink-strong);
            border: 1px solid var(--border);
        }
        .stp-btn-ghost:hover {
            background: var(--sunken);
            border-color: color-mix(in srgb, var(--from) 38%, var(--border));
        }

        /* Password eye toggle */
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
        .setup-pw-toggle:hover { color: var(--ink-strong); }

        /* Right Column — Pre-flight Check */
        .stp-side-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            flex-wrap: wrap;
        }
        .stp-side-title {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            font-size: 0.84375rem;
            font-weight: 700;
            color: var(--ink-strong);
        }
        .stp-side-title i { color: var(--from); }
        .stp-check-list {
            display: flex;
            flex-direction: column;
            gap: 8px;
            margin-top: 12px;
        }
        .stp-check-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding: 10px 12px;
            border-radius: 13px;
            background: var(--surface);
            border: 1px solid var(--border);
        }
        .stp-check-left {
            display: flex;
            align-items: flex-start;
            gap: 9px;
            min-width: 0;
            flex: 1;
        }
        .stp-check-ico {
            width: 22px;
            height: 22px;
            border-radius: 999px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 11px;
            flex-shrink: 0;
            margin-top: 1px;
        }
        .stp-check-ico.is-ok {
            background: var(--ok-soft-bg);
            color: var(--ok-soft-ink);
        }
        .stp-check-ico.is-warn {
            background: var(--warn-soft-bg);
            color: var(--warn-soft-ink);
        }
        .stp-check-ico.is-bad {
            background: var(--danger-soft-bg);
            color: var(--danger-soft-ink);
        }
        .stp-check-lbl {
            font-size: 0.78rem;
            font-weight: 600;
            color: var(--ink-strong);
            line-height: 1.35;
        }
        .stp-check-sub {
            font-size: 0.7rem;
            color: var(--ink-subtle);
            line-height: 1.4;
            margin-top: 2px;
        }
        .stp-val-pill {
            display: inline-flex;
            align-items: center;
            padding: 3px 9px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 600;
            font-variant-numeric: tabular-nums;
            border: 1px solid var(--border);
            white-space: nowrap;
            flex-shrink: 0;
        }
        .stp-val-pill.is-ok {
            background: var(--ok-soft-bg);
            color: var(--ok-soft-ink);
            border-color: color-mix(in srgb, var(--ok-soft-ink) 20%, var(--border));
        }
        .stp-val-pill.is-warn {
            background: var(--warn-soft-bg);
            color: var(--warn-soft-ink);
            border-color: color-mix(in srgb, var(--warn-soft-ink) 22%, var(--border));
        }
        .stp-val-pill.is-bad {
            background: var(--danger-soft-bg);
            color: var(--danger-soft-ink);
            border-color: color-mix(in srgb, var(--danger-soft-ink) 22%, var(--border));
        }
        .stp-side-note {
            font-size: 0.72rem;
            color: var(--ink-subtle);
            line-height: 1.55;
            padding: 10px 12px;
            border-radius: 12px;
            border: 1px dashed var(--border);
            background: var(--surface);
        }

        /* Docked Card Footer */
        .stp-foot {
            padding: 12px 24px;
            background: color-mix(in srgb, var(--sunken) 55%, var(--surface));
            border-top: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            flex-wrap: wrap;
            font-size: 0.75rem;
            color: var(--ink-subtle);
        }

        @media (max-width: 859px) {
            .stp-grid {
                grid-template-columns: minmax(0, 1fr);
            }
            .stp-col-main {
                border-right: 0;
                border-bottom: 1px solid var(--border);
            }
        }
        @media (max-width: 600px) {
            .stp-shell { padding: 14px 10px; }
            .stp-hero { padding: 16px; }
            .stp-col-main, .stp-col-side { padding: 18px 16px; }
            .stp-foot { padding: 11px 16px; }
            .stp-title { font-size: 1.125rem; }
            .stp-stepper {
                width: 100%;
                border-radius: 14px;
                justify-content: space-between;
            }
            .stp-step-pill {
                flex: 1 1 auto;
                justify-content: center;
                padding: 5px 7px;
                font-size: 11px;
            }
            .stp-actions .stp-btn {
                flex: 1 1 100%;
            }
            .stp-check-row {
                flex-wrap: wrap;
            }
        }
    </style>
</head>
<body class="fl-page antialiased">
    <main class="stp-shell">
        <div class="stp-card">
            <!-- Executive Bento Header Bar -->
            <header class="stp-hero">
                <div class="stp-brand">
                    <div class="stp-logo-tile">
                        <img src="<?php echo $stpEsc($logoUrl); ?>" alt="Logo">
                    </div>
                    <div class="min-w-0">
                        <div class="stp-eyebrow">SYSTEM SETUP WIZARD</div>
                        <h1 class="stp-title">ตั้งค่าระบบเริ่มต้น</h1>
                        <p class="stp-subtitle"><?php echo $stpEsc($hospitalName); ?> &middot; ระบบบริหารครุภัณฑ์ งานซ่อมบำรุง พัสดุ และคลังวัสดุ</p>
                    </div>
                </div>

                <div class="stp-hero-right">
                    <nav class="stp-stepper" aria-label="ขั้นตอนการติดตั้งระบบ">
                        <?php foreach ($stepsMeta as $num => $label):
                            $isDone = $num < $currentStepNum;
                            $isCur  = $num === $currentStepNum;
                            $pillCls = $isDone ? 'is-done' : ($isCur ? 'is-active' : '');
                        ?>
                        <div class="stp-step-pill <?php echo $pillCls; ?>"<?php echo $isCur ? ' aria-current="step"' : ''; ?>>
                            <span class="stp-step-num">
                                <?php if ($isDone): ?>
                                <i class="fa-solid fa-check"></i>
                                <?php else: ?>
                                <?php echo (int)$num; ?>
                                <?php endif; ?>
                            </span>
                            <span><?php echo $stpEsc($label); ?></span>
                        </div>
                        <?php endforeach; ?>
                    </nav>

                    <div class="stp-ctrl-group no-print">
                        <button id="stpPaletteToggle" type="button" class="stp-tool-btn" title="สลับโทนสีระบบ" aria-label="สลับโทนสีระบบ">
                            <i class="fa-solid fa-palette"></i>
                        </button>
                        <button id="stpThemeToggle" type="button" class="stp-tool-btn" title="สลับโหมดสว่างและมืด" aria-label="สลับโหมดสว่างและมืด">
                            <i class="fa-solid fa-moon stp-icon-dark"></i>
                            <i class="fa-solid fa-sun stp-icon-light hidden"></i>
                        </button>
                    </div>
                </div>
            </header>

            <!-- 2-Column Balanced Workspace -->
            <div class="stp-grid">
                <!-- Left Column: Active Step Workspace -->
                <section class="stp-col-main">
                    <div class="space-y-4">
                        <?php if ($flashError && $step !== null): ?>
                        <div role="alert" aria-live="polite" class="stp-alert stp-alert-bad">
                            <i class="fa-solid fa-circle-exclamation"></i>
                            <span><?php echo $stpEsc($flashError); ?></span>
                        </div>
                        <?php endif; ?>

                        <?php if ($connection_error): ?>
                        <div>
                            <span class="stp-step-kicker"><i class="fa-solid fa-database"></i> ขั้นตอนที่ 1 จาก 3 &middot; การเชื่อมต่อฐานข้อมูล</span>
                            <h2 class="stp-sec-title">ตั้งค่าและตรวจสอบการเชื่อมต่อฐานข้อมูล</h2>
                            <p class="stp-sec-desc">ระบบอ่านค่าเชื่อมต่อจากไฟล์ <code class="stp-code">.env</code> ที่โฟลเดอร์หลักของโปรเจกต์ กรุณาตรวจสอบค่าเชื่อมต่อให้ตรงกับเซิร์ฟเวอร์ฐานข้อมูล</p>
                        </div>

                        <div class="stp-panel">
                            <div class="stp-alert <?php echo $isMissingEnvConfig ? 'stp-alert-warn' : 'stp-alert-bad'; ?>">
                                <i class="fa-solid <?php echo $isMissingEnvConfig ? 'fa-triangle-exclamation' : 'fa-plug-circle-xmark'; ?>"></i>
                                <div>
                                    <div class="font-bold"><?php echo $isMissingEnvConfig ? 'ยังไม่ได้กำหนดค่าเชื่อมต่อในไฟล์ .env' : 'ไม่สามารถเชื่อมต่อฐานข้อมูลได้ในขณะนี้'; ?></div>
                                    <div class="text-xs mt-0.5" style="opacity: 0.92;"><?php echo $stpEsc($connection_error); ?></div>
                                </div>
                            </div>

                            <?php if (!$isMissingEnvConfig): ?>
                            <div class="stp-meta-chips" aria-label="ค่าเชื่อมต่อปัจจุบันจาก .env">
                                <span class="stp-chip"><span class="stp-chip-key">HOST</span><span class="stp-chip-val"><?php echo $stpEsc($default_config['host'] . ':' . $default_config['port']); ?></span></span>
                                <span class="stp-chip"><span class="stp-chip-key">DB</span><span class="stp-chip-val"><?php echo $stpEsc($default_config['dbname']); ?></span></span>
                                <span class="stp-chip"><span class="stp-chip-key">USER</span><span class="stp-chip-val"><?php echo $stpEsc($default_config['username']); ?></span></span>
                            </div>
                            <?php endif; ?>

                            <ol class="stp-guide-list">
                                <li class="stp-guide-item">
                                    <span class="stp-guide-idx">1</span>
                                    <span>ตรวจสอบไฟล์ <code class="stp-code">.env</code> ที่ root ของโปรเจกต์ (หากยังไม่มี ให้คัดลอกจาก <code class="stp-code">.env.example</code>)</span>
                                </li>
                                <li class="stp-guide-item">
                                    <span class="stp-guide-idx">2</span>
                                    <span>กำหนดค่า <code class="stp-code">DB_HOST</code>, <code class="stp-code">DB_PORT</code>, <code class="stp-code">DB_NAME</code>, <code class="stp-code">DB_USER</code> และ <code class="stp-code">DB_PASS</code> ให้ตรงกับฐานข้อมูลที่สร้างไว้</span>
                                </li>
                                <li class="stp-guide-item">
                                    <span class="stp-guide-idx">3</span>
                                    <span>ตรวจสอบว่าบริการ MySQL / MariaDB ทำงานอยู่ (<strong>XAMPP:</strong> กด Start MySQL &middot; <strong>Linux:</strong> <code class="stp-code">systemctl status mariadb</code>)</span>
                                </li>
                            </ol>
                        </div>

                        <?php elseif ($step === 'schema'): ?>
                        <div>
                            <span class="stp-step-kicker"><i class="fa-solid fa-layer-group"></i> ขั้นตอนที่ 2 จาก 3 &middot; โครงสร้างฐานข้อมูล</span>
                            <h2 class="stp-sec-title">พร้อมติดตั้งตารางและข้อมูลเริ่มต้น</h2>
                            <p class="stp-sec-desc">เชื่อมต่อฐานข้อมูลสำเร็จแล้ว แต่ยังไม่พบตารางระบบ กดปุ่มติดตั้งด้านล่างเพื่อสร้างตารางและข้อมูลตั้งต้นทั้งหมดอัตโนมัติ</p>
                        </div>

                        <div class="stp-panel space-y-3">
                            <div class="stp-alert stp-alert-ok">
                                <i class="fa-solid fa-circle-check"></i>
                                <div>
                                    <div class="font-bold">เชื่อมต่อฐานข้อมูลสำเร็จ</div>
                                    <div class="text-xs mt-0.5">พร้อมติดตั้งโครงสร้างตารางจาก <code class="stp-code">DB/install.sql</code> ลงในฐานข้อมูลด้านล่าง</div>
                                </div>
                            </div>

                            <div class="stp-meta-chips">
                                <span class="stp-chip"><span class="stp-chip-key">HOST</span><span class="stp-chip-val"><?php echo $stpEsc($default_config['host'] . ':' . $default_config['port']); ?></span></span>
                                <span class="stp-chip"><span class="stp-chip-key">TARGET DB</span><span class="stp-chip-val"><?php echo $stpEsc($default_config['dbname']); ?></span></span>
                            </div>

                            <ol class="stp-guide-list">
                                <li class="stp-guide-item">
                                    <span class="stp-guide-idx">1</span>
                                    <span>สร้างตารางระบบครุภัณฑ์ งานซ่อม พัสดุ สัญญา และคลังวัสดุครบทุกโมดูล</span>
                                </li>
                                <li class="stp-guide-item">
                                    <span class="stp-guide-idx">2</span>
                                    <span>ตั้งค่าสิทธิ์การใช้งาน (RBAC), โครงสร้างเมนู, คลังวัสดุมาตรฐาน และกฎการแจ้งเตือนเริ่มต้น</span>
                                </li>
                                <li class="stp-guide-item">
                                    <span class="stp-guide-idx">3</span>
                                    <span>สร้างบัญชีผู้ดูแลระบบเริ่มต้น (<code class="stp-code">admin</code>) เพื่อตั้งรหัสผ่านในขั้นตอนถัดไป</span>
                                </li>
                            </ol>
                        </div>

                        <?php if ($installResult !== null): ?>
                        <div class="stp-panel space-y-2">
                            <div class="flex items-center justify-between gap-2 flex-wrap">
                                <h3 class="text-xs font-bold fl-t-strong">ผลการติดตั้งครั้งล่าสุด</h3>
                                <span class="text-xs fl-t-sub pm-num">
                                    สำเร็จ <?php echo count($installResult['applied']); ?> คำสั่ง &middot; ล้มเหลว <?php echo count($installResult['errors']); ?> คำสั่ง
                                </span>
                            </div>
                            <?php if (!empty($installResult['errors'])): ?>
                            <div class="stp-alert stp-alert-bad flex-col items-start max-h-48 overflow-y-auto">
                                <?php foreach ($installResult['errors'] as $err): ?>
                                <p class="text-xs font-mono break-all"><?php echo $stpEsc($err); ?></p>
                                <?php endforeach; ?>
                            </div>
                            <p class="text-xs fl-t-sub">
                                แก้ปัญหาข้างต้นแล้วกดติดตั้งฐานข้อมูลอีกครั้งได้ทันที — <code class="stp-code">DB/install.sql</code> รองรับการรันซ้ำอย่างปลอดภัย
                            </p>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>

                        <?php elseif ($step === 'admin_password'): ?>
                        <div>
                            <span class="stp-step-kicker"><i class="fa-solid fa-shield-halved"></i> ขั้นตอนที่ 3 จาก 3 &middot; ความปลอดภัยผู้ดูแลระบบ</span>
                            <h2 class="stp-sec-title">ตั้งรหัสผ่านใหม่สำหรับบัญชี Admin</h2>
                            <p class="stp-sec-desc">ติดตั้งตารางและข้อมูลเริ่มต้นครบถ้วนแล้ว กรุณากำหนดรหัสผ่านใหม่ให้บัญชีผู้ดูแลระบบก่อนเข้าใช้งานครั้งแรก</p>
                        </div>

                        <div class="stp-alert stp-alert-ok">
                            <i class="fa-solid fa-circle-check"></i>
                            <div>
                                <div class="font-bold">ติดตั้งโครงสร้างฐานข้อมูลสำเร็จแล้ว</div>
                                <div class="text-xs mt-0.5">บัญชีผู้ใช้ <code class="stp-code">admin</code> พร้อมสำหรับการตั้งรหัสผ่านใหม่ (อย่างน้อย 6 ตัวอักษร)</div>
                            </div>
                        </div>

                        <form method="POST" id="adminPwForm" class="stp-panel space-y-4">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="action" value="set_admin_password">
                            <div class="fl-field">
                                <label for="setup_pw" class="cc-label">รหัสผ่านใหม่สำหรับ admin</label>
                                <div style="position:relative; width:100%;">
                                    <input type="password" id="setup_pw" name="password" required minlength="6" autocomplete="new-password"
                                           class="cc-input" style="padding-right: 2.5rem;" placeholder="อย่างน้อย 6 ตัวอักษร">
                                    <button type="button" class="toggle-pw-btn setup-pw-toggle" data-target="setup_pw" aria-label="แสดงหรือซ่อนรหัสผ่าน">
                                        <i class="fa-regular fa-eye text-sm"></i>
                                    </button>
                                </div>
                            </div>
                            <div class="fl-field">
                                <label for="setup_pw_confirm" class="cc-label">ยืนยันรหัสผ่านใหม่อีกครั้ง</label>
                                <div style="position:relative; width:100%;">
                                    <input type="password" id="setup_pw_confirm" name="password_confirm" required minlength="6" autocomplete="new-password"
                                           class="cc-input" style="padding-right: 2.5rem;" placeholder="กรอกรหัสผ่านให้ตรงกันอีกครั้ง">
                                    <button type="button" class="toggle-pw-btn setup-pw-toggle" data-target="setup_pw_confirm" aria-label="แสดงหรือซ่อนรหัสผ่าน">
                                        <i class="fa-regular fa-eye text-sm"></i>
                                    </button>
                                </div>
                            </div>
                        </form>
                        <?php endif; ?>
                    </div>

                    <!-- Step Action Bar -->
                    <div>
                        <?php if ($connection_error): ?>
                        <div class="stp-actions">
                            <button type="button" onclick="location.reload()" class="stp-btn stp-btn-primary">
                                <i class="fa-solid fa-rotate-right text-xs"></i>
                                <span>ทดสอบการเชื่อมต่ออีกครั้ง</span>
                            </button>
                            <a href="index" class="stp-btn stp-btn-ghost">
                                <i class="fa-solid fa-house text-xs"></i>
                                <span>กลับหน้าหลัก</span>
                            </a>
                        </div>
                        <?php elseif ($step === 'schema'): ?>
                        <form method="POST" id="installSchemaForm" class="stp-actions">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="action" value="install">
                            <button type="submit" class="stp-btn stp-btn-primary">
                                <i class="fa-solid fa-database text-xs"></i>
                                <span>ติดตั้งฐานข้อมูลเริ่มต้น</span>
                            </button>
                            <button type="button" onclick="location.reload()" class="stp-btn stp-btn-ghost">
                                <i class="fa-solid fa-rotate-right text-xs"></i>
                                <span>ตรวจสอบสถานะใหม่</span>
                            </button>
                        </form>
                        <?php elseif ($step === 'admin_password'): ?>
                        <div class="stp-actions">
                            <button type="submit" form="adminPwForm" class="stp-btn stp-btn-primary">
                                <i class="fa-solid fa-key text-xs"></i>
                                <span>ตั้งรหัสผ่านและเข้าสู่ระบบ</span>
                            </button>
                        </div>
                        <?php endif; ?>
                    </div>
                </section>

                <!-- Right Column: Pre-flight Environment Check -->
                <aside class="stp-col-side" aria-label="ตรวจสอบความพร้อมของเซิร์ฟเวอร์">
                    <div>
                        <div class="stp-side-head">
                            <div class="stp-side-title">
                                <i class="fa-solid fa-server"></i>
                                <span>ตรวจสอบความพร้อมเซิร์ฟเวอร์</span>
                            </div>
                            <?php if ($envErrorCount > 0): ?>
                            <span class="stp-val-pill is-bad">ข้อผิดพลาด <?php echo (int)$envErrorCount; ?> รายการ</span>
                            <?php elseif ($envWarnCount > 0): ?>
                            <span class="stp-val-pill is-warn">คำเตือน <?php echo (int)$envWarnCount; ?> รายการ</span>
                            <?php else: ?>
                            <span class="stp-val-pill is-ok">พร้อมใช้งาน</span>
                            <?php endif; ?>
                        </div>
                        <p class="text-xs fl-t-sub mt-1">Pre-flight Environment Check</p>

                        <div class="stp-check-list">
                            <?php foreach ($envChecks as $chk):
                                $st = (string)($chk['status'] ?? 'ok');
                                $stCls = $st === 'ok' ? 'is-ok' : ($st === 'warn' ? 'is-warn' : 'is-bad');
                                $icon  = $st === 'ok' ? 'fa-check' : ($st === 'warn' ? 'fa-exclamation' : 'fa-xmark');
                            ?>
                            <div class="stp-check-row">
                                <div class="stp-check-left">
                                    <span class="stp-check-ico <?php echo $stCls; ?>" aria-hidden="true">
                                        <i class="fa-solid <?php echo $icon; ?>"></i>
                                    </span>
                                    <div class="min-w-0">
                                        <div class="stp-check-lbl"><?php echo $stpEsc($chk['label']); ?></div>
                                        <div class="stp-check-sub"><?php echo $stpEsc($chk['detail']); ?></div>
                                    </div>
                                </div>
                                <span class="stp-val-pill <?php echo $stCls; ?>" title="ความต้องการ: <?php echo $stpEsc($chk['required']); ?>">
                                    <?php echo $stpEsc($chk['current']); ?>
                                </span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="stp-side-note">
                        <strong class="fl-t-strong">หมายเหตุสำหรับผู้ดูแลระบบ:</strong>
                        สถานะทั้งหมดประเมินจากสภาพแวดล้อมและฐานข้อมูลจริงทุกครั้งที่เปิดหน้านี้ โดยไม่ใช้ไฟล์ล็อกแยก เมื่อตั้งค่าครบทั้ง 3 ขั้นตอนแล้ว ระบบจะนำเข้าสู่หน้าใช้งานหลักโดยอัตโนมัติ
                    </div>
                </aside>
            </div>

            <!-- Docked Executive Bento Footer -->
            <footer class="stp-foot">
                <span>ระบบ KNHRE &middot; <?php echo $stpEsc($hospitalName); ?> &middot; <?php echo $stpEsc($departmentName); ?></span>
                <span>
                    <i class="fa-solid fa-headset mr-1"></i>หากพบปัญหาในการตั้งค่า กรุณาติดต่อ<?php echo $stpEsc($departmentName); ?><?php echo $appVer !== '' ? (' &middot; v' . $stpEsc($appVer)) : ''; ?>
                </span>
            </footer>
        </div>
    </main>

    <script>
    (function() {
        var html = document.documentElement;
        var themeBtn = document.getElementById('stpThemeToggle');
        var palBtn = document.getElementById('stpPaletteToggle');
        var iDark = document.querySelector('.stp-icon-dark');
        var iLight = document.querySelector('.stp-icon-light');

        function syncThemeIcon() {
            var isDark = html.classList.contains('dark');
            if (iDark) iDark.classList.toggle('hidden', isDark);
            if (iLight) iLight.classList.toggle('hidden', !isDark);
        }
        syncThemeIcon();

        if (themeBtn) {
            themeBtn.addEventListener('click', function() {
                var isDark = html.classList.toggle('dark');
                try { localStorage.setItem('knhre-theme', isDark ? 'dark' : 'light'); } catch (e) {}
                syncThemeIcon();
            });
        }

        var paletteKeys = <?php echo json_encode(array_keys($palettes)); ?>;
        var defaultPal = <?php echo json_encode($defaultPalette); ?>;
        if (palBtn) {
            palBtn.addEventListener('click', function() {
                var cur = html.dataset.palette || defaultPal;
                var idx = paletteKeys.indexOf(cur);
                var next = paletteKeys[(idx + 1) % paletteKeys.length] || defaultPal;
                html.dataset.palette = next;
                try { localStorage.setItem('knhre-palette', next); } catch (e) {}
            });
        }

        var schemaForm = document.getElementById('installSchemaForm');
        if (schemaForm) {
            schemaForm.addEventListener('submit', function(e) {
                if (typeof Swal === 'undefined') return;
                e.preventDefault();
                Swal.fire({
                    icon: 'warning',
                    title: 'ยืนยันการติดตั้งฐานข้อมูล?',
                    text: 'ระบบจะสร้างตารางและข้อมูลเริ่มต้นทั้งหมดตาม DB/install.sql (ใช้กับฐานข้อมูลเปล่าสำหรับการติดตั้งครั้งแรก)',
                    showCancelButton: true,
                    confirmButtonText: 'ติดตั้งเลย',
                    cancelButtonText: 'ยกเลิก'
                }).then(function(r) {
                    if (r.isConfirmed) schemaForm.submit();
                });
            });
        }

        Array.prototype.forEach.call(document.querySelectorAll('.toggle-pw-btn'), function(btn) {
            btn.addEventListener('click', function() {
                var input = document.getElementById(btn.getAttribute('data-target'));
                var icon = btn.querySelector('i');
                if (!input || !icon) return;
                var isPw = input.type === 'password';
                input.type = isPw ? 'text' : 'password';
                icon.classList.toggle('fa-eye');
                icon.classList.toggle('fa-eye-slash');
            });
        });
    })();
    </script>
</body>
</html>
