<?php
// =============================================================================
// โหลด .env ก่อนเป็นอย่างแรก (อยู่ที่ root ของโปรเจ็ค ระดับเดียวกับ src/)
// =============================================================================
require_once __DIR__ . '/env.php';
loadEnv(__DIR__ . '/../.env');

// =============================================================================
// Error display — ตาม APP_DEBUG
// =============================================================================
if (env('APP_DEBUG', false) === true) {
    ini_set('display_errors', '1');
    ini_set('display_startup_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    error_reporting(E_ALL & ~E_NOTICE & ~E_DEPRECATED);
}
ini_set('log_errors', '1');

// =============================================================================
// Session bootstrap — ต้องอยู่ก่อน session_start() เท่านั้น
// =============================================================================
if (session_status() === PHP_SESSION_NONE) {
    // ตรวจสอบว่ารันบน HTTPS หรือไม่ (รองรับ reverse-proxy ที่ส่ง X-Forwarded-Proto)
    $isHttps = (
        (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') == 443)
        || (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
    );

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_name(env('SESSION_NAME', 'KNHRE_SESS'));
    session_start();
}

// Include ไฟล์ฟังก์ชันต่างๆ ตามลำดับที่ถูกต้อง
require_once __DIR__ . '/db_config.php';  // โหลดการเชื่อมต่อ database ก่อน
require_once __DIR__ . '/modules/shared/permission.php';
require_once __DIR__ . '/functions.php';  // โหลดฟังก์ชันต่างๆ
require_once __DIR__ . '/totp.php';       // TOTP helpers — ใช้โดยฟังก์ชัน 2FA ใน functions.php
require_once __DIR__ . '/csrf.php';       // โหลด CSRF protection

// ตรวจสอบว่ามีการเชื่อมต่อ database แล้วหรือยัง
if (!isset($pdo)) {
    // ถ้ายังไม่มี connection ให้ลองโหลด db_config อีกครั้ง
    require_once __DIR__ . '/db_config.php';
}

// ฟังก์ชันตรวจสอบการล็อกอิน
function isLoggedIn() {
    return isset($_SESSION['user_id']) && !empty($_SESSION['user_id']);
}

// ฟังก์ชันตรวจสอบสิทธิ์ — คงชื่อและลายเซ็นเดิมไว้ เพื่อให้โค้ดเก่าเรียกใช้ได้ต่อโดยไม่ต้องแก้
// ไส้ในเปลี่ยนไปอ่านจากตาราง permissions / roles / role_permissions แทน array ที่ hardcode
// ตรรกะจริงอยู่ใน src/modules/shared/permission.php

function hasPermission($permission) {
    // ชื่อสิทธิ์แบบเก่าถูกแปลงเป็นชื่อใหม่ เพื่อให้โค้ดที่เรียก hasPermission('asset_manage')
    // ยังทำงานได้โดยไม่ต้องไล่แก้ทุกหน้า
    static $legacyMap = [
        'asset_manage'    => 'asset.asset.manage',
        'user_manage'     => 'system.user.manage',
        'repair_manage'   => 'repair.repair.manage',
        'report_view'     => 'report.dashboard.view',
        'settings_manage' => 'system.settings.manage',
        'repair_create'   => 'repair.repair.create',
        'repair_view_own' => 'repair.repair.view_own',
        'index_access'    => 'core.index.view',
        'repair_access'   => 'repair.repair.create',
        'all_pages'       => 'system.settings.manage',
    ];
    $code = $legacyMap[$permission] ?? $permission;
    return can($code);
}

// ผู้ดูแลระบบ — นิยามใหม่คือผู้ที่ตั้งค่าระบบและจัดการผู้ใช้ได้
function isAdmin() {
    return can('system.settings.manage') && can('system.user.manage');
}

// ผู้จัดการข้อมูล — นิยามใหม่คือผู้ที่จัดการงานซ่อมได้ แต่ไม่ใช่ผู้ดูแลระบบ
// เงื่อนไข !isAdmin() คงพฤติกรรมเดิมไว้ ซึ่งสองบทบาทนี้แยกจากกันเสมอ
function isEditor() {
    return !isAdmin() && can('repair.repair.manage');
}

// จัดการงานซ่อมได้หรือไม่ (แยกชัดเจนจากสิทธิ์จัดการทะเบียนครุภัณฑ์)
function canManageRepairs(): bool {
    return can('repair.repair.manage');
}

// จัดการทะเบียนครุภัณฑ์ได้หรือไม่ (แยกชัดเจนจากสิทธิ์จัดการงานซ่อม)
function canManageAssets(): bool {
    return can('asset.asset.manage');
}

// จัดการครุภัณฑ์หรืองานซ่อมได้หรือไม่ (คงไว้เพื่อความเข้ากันได้ย้อนหลัง)
function canManage() {
    return can('repair.repair.manage') || can('asset.asset.manage');
}

// ยามระดับหน้า — อ่านจากตาราง page_permissions
// ค่าเริ่มต้นคือปฏิเสธ: หน้าที่ยังไม่ได้ลงทะเบียนจะเข้าไม่ได้
// เพื่อไม่ให้หน้าใหม่หลุดออกไปโดยไม่มีการป้องกันเพราะลืมลงทะเบียน
function checkPageAccess($page) {
    $rule = pageRequiredPermission($page);

    if ($rule['is_public']) {
        return true;
    }
    if (!$rule['known']) {
        error_log("checkPageAccess: หน้า '{$page}' ยังไม่ได้ลงทะเบียนใน page_permissions — ปฏิเสธการเข้าถึง");
        return false;
    }
    if ($rule['permission'] === null) {
        return false;
    }
    return can($rule['permission']);
}

// ตรวจสอบและตั้งค่า session ที่จำเป็น
if (isset($_SESSION['user_id']) && isset($pdo)) {
    // ตรวจสอบว่ามี session ที่จำเป็นครบหรือไม่
    if (!isset($_SESSION['position']) || !isset($_SESSION['department'])) {
        // ถ้าไม่มี ให้ดึงข้อมูลจาก database อีกครั้ง
        try {
            $stmt = $pdo->prepare("SELECT position, department, phone FROM users WHERE id = ?");
            $stmt->execute([$_SESSION['user_id']]);
            $user_data = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($user_data) {
                $_SESSION['position'] = $user_data['position'];
                $_SESSION['department'] = $user_data['department'];
                $_SESSION['phone'] = $user_data['phone'];
            }
        } catch (PDOException $e) {
            error_log("Session refresh error: " . $e->getMessage());
        }
    }
}

// กำหนดค่าจาก settings
$hospitalName = 'โรงพยาบาลxxx';
$departmentName = 'กลุ่มงานสุขภาพดิจิทัล';
$systemName = 'H-AMS';

// ใช้ฟังก์ชัน getSetting ถ้ามี
if (function_exists('getSetting')) {
    $hospitalName = getSetting('hospital_name', 'โรงพยาบาลxxx');
    $departmentName = getSetting('department_name', 'กลุ่มงานสุขภาพดิจิทัล');
    $systemName = getSetting('system_name', 'H-AMS');
} else {
    // ถ้ายังไม่มีฟังก์ชัน getSetting ให้ใช้ค่า default
    error_log("getSetting function not available, using default values");
}

// เก็บค่าใน session เพื่อใช้งานในไฟล์อื่น
$_SESSION['hospital_name'] = $hospitalName;
$_SESSION['department_name'] = $departmentName;
$_SESSION['system_name'] = $systemName;

// กำหนดค่าจาก settings เป็น global variables
$GLOBALS['hospitalName'] = $hospitalName;
$GLOBALS['departmentName'] = $departmentName;
$GLOBALS['systemName'] = $systemName;

// ตรวจสอบสิทธิ์การเข้าถึงหน้า (ยกเว้น login และ register)
$current_page = basename($_SERVER['PHP_SELF']);

// =============================================================================
// Maintenance mode — admin ผ่านได้, ผู้ใช้ทั่วไปจะเห็นข้อความ
// =============================================================================
$maintenanceAllowed = [
    'login.php', 'logout.php', 'twofa_setup.php', 'twofa_verify.php',
    'auth_provider.php', 'auth_provider_callback.php', 'auth_thaid.php', 'auth_thaid_callback.php',
];
if (
    function_exists('getSetting')
    && getSetting('maintenance_mode', '0') === '1'
    && !in_array($current_page, $maintenanceAllowed, true)
    && !isAdmin()
) {
    http_response_code(503);
    header('Retry-After: 1800');
    $msg = htmlspecialchars(getSetting('maintenance_message', 'ระบบกำลังปิดปรับปรุง กรุณากลับมาใหม่ภายหลัง'), ENT_QUOTES, 'UTF-8');
    $twHref = htmlspecialchars(publicUrl('assets/css/tailwind.min.css'), ENT_QUOTES, 'UTF-8');
    $faHref = htmlspecialchars(publicUrl('assets/css/fontawesome.min.css'), ENT_QUOTES, 'UTF-8');
    $logoutHref = htmlspecialchars(publicUrl('logout'), ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html lang="th"><head><meta charset="UTF-8"><title>ปิดปรับปรุงระบบ</title>'
       . '<link rel="stylesheet" href="' . $twHref . '">'
       . '<link rel="stylesheet" href="' . $faHref . '"></head>'
       . '<body class="min-h-screen flex items-center justify-center bg-slate-50">'
       . '<div class="text-center max-w-md px-6">'
       . '<div class="w-16 h-16 mx-auto rounded-full bg-amber-100 flex items-center justify-center mb-4">'
       . '<i class="fa-solid fa-screwdriver-wrench text-2xl text-amber-700" aria-hidden="true"></i></div>'
       . '<h1 class="text-2xl font-semibold text-slate-900">ระบบกำลังปิดปรับปรุง</h1>'
       . '<p class="mt-3 text-slate-600">' . $msg . '</p>'
       . '<a href="' . $logoutHref . '" class="mt-6 inline-block text-sm text-slate-500 hover:text-slate-700">ออกจากระบบ</a>'
       . '</div></body></html>';
    exit;
}

// key สำหรับตรวจสิทธิ์ — เป็น path เทียบกับ public/ แยกจาก $current_page ที่ header.php
// ยังใช้ basename ล้วน ๆ สำหรับไฮไลต์เมนู (ดู currentPageKey() ใน permission.php)
$current_page_key = currentPageKey();
$is_api_route = str_starts_with($current_page_key, 'api/');

if (!in_array($current_page, ['login.php', 'register.php', 'auth_provider.php', 'auth_provider_callback.php', 'auth_thaid.php', 'auth_thaid_callback.php'], true) && isset($_SESSION['user_id'])) {
    if (!checkPageAccess($current_page_key)) {
        if ($is_api_route) {
            http_response_code(403);
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['success' => false, 'message' => 'คุณไม่มีสิทธิ์เข้าถึง API นี้', 'error' => 'Forbidden'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $_SESSION['error'] = "คุณไม่มีสิทธิ์เข้าถึงหน้านี้";
        header("Location: " . publicUrl('index'));
        exit;
    }
}

// Redirect ถ้ายังไม่ login — เก็บ URL ที่ user ตั้งใจไปไว้ใน session เพื่อ resume หลัง login
$preLoginPages = [
    'login.php', 'register.php', 'twofa_setup.php', 'twofa_verify.php',
    'auth_provider.php', 'auth_provider_callback.php', 'auth_thaid.php', 'auth_thaid_callback.php',
];
if (!isLoggedIn() && !in_array(basename($_SERVER['PHP_SELF']), $preLoginPages, true)) {
    if ($is_api_route) {
        http_response_code(401);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['success' => false, 'message' => 'กรุณาเข้าสู่ระบบก่อน', 'error' => 'Unauthorized'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        // เก็บเฉพาะ GET request — POST ใส่ใน session แล้ว replay ลำบาก
        $reqUri = $_SERVER['REQUEST_URI'] ?? '';
        // กรอง: ต้องเป็น relative path เท่านั้น (กัน open-redirect)
        if (preg_match('#^/[^/\\\\]#', $reqUri) && strpos($reqUri, "\n") === false) {
            $_SESSION['intended_url'] = $reqUri;
        }
    }
    header("Location: " . publicUrl('login'));
    exit;
}
?>