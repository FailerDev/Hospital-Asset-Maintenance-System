<?php
// public/api/test_connection.php - ทดสอบการเชื่อมต่อฐานข้อมูล (อ่านจาก .env)
header('Content-Type: application/json');

$envPath   = __DIR__ . '/../../.env';
$envExists = is_file($envPath);

require_once __DIR__ . '/../../src/env.php';
if ($envExists) {
    loadEnv($envPath);
}

// ต้องตั้ง session_name ให้ตรงกับ src/init.php ก่อน session_start() มิฉะนั้นจะไม่เห็น session ของ admin ที่ล็อกอินไว้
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

// เฉพาะฟังก์ชันสิทธิ์ (can() ฯลฯ) — ไม่ require src/init.php เพราะมี checkPageAccess()/redirect
// ที่จะพังปลายทาง JSON ของ endpoint นี้ (หน้านี้ไม่ได้ลงทะเบียนใน page_permissions)
require_once __DIR__ . '/../../src/modules/shared/permission.php';

// กรณีติดตั้งใหม่ (ยังไม่มีไฟล์ .env) ให้แจ้งวิธีสร้าง .env ได้ตามปกติ
if (!$envExists) {
    echo json_encode(['success' => false, 'message' => 'ยังไม่ได้สร้าง .env (คัดลอกจาก .env.example แล้วกรอกค่า DB)']);
    exit;
}

$cfg = [
    'host'     => env('DB_HOST', '127.0.0.1'),
    'port'     => env('DB_PORT', '3306'),
    'username' => env('DB_USER', ''),
    'password' => env('DB_PASS', ''),
    'dbname'   => env('DB_NAME', ''),
];

$isSessionAdmin = !empty($_SESSION['user_id']) && (($_SESSION['role'] ?? '') === 'admin');

if (empty($cfg['host']) || empty($cfg['username']) || empty($cfg['dbname'])) {
    if (!$isSessionAdmin) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Forbidden']);
        exit;
    }
    echo json_encode(['success' => false, 'message' => 'ค่าการเชื่อมต่อฐานข้อมูลใน .env ไม่ครบถ้วน']);
    exit;
}

// Fail-closed: เมื่อมี .env แล้ว ให้ถือว่าระบบตั้งค่าเสร็จแล้ว ($setup_done = true) เสมอ
// หากเชื่อมต่อฐานข้อมูลไม่ได้ ห้ามเปิดเผยสถานะ DB ล่มแก่ผู้ที่ไม่ได้เป็น admin
$setup_done = true;
$dbConnected = false;
try {
    $pdo = new PDO(
        "mysql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['dbname']};charset=utf8mb4",
        $cfg['username'],
        $cfg['password'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    $dbConnected = true;
    $setup_done  = (bool)$pdo->query("SHOW TABLES LIKE 'settings'")->fetch();
} catch (PDOException $e) {
    error_log("test_connection failed: " . $e->getMessage());
    $setup_done  = true;
    $dbConnected = false;
}

// ตรวจสิทธิ์ admin: เมื่อ DB เชื่อมต่อได้ให้ตรวจตาม isAdmin() (system.settings.manage + system.user.manage)
// เมื่อ DB ล่มให้ใช้สิทธิ์ admin จาก session ที่ผ่านการยืนยันตัวตนแล้วเท่านั้น
$is_admin = $dbConnected
    ? (!empty($_SESSION['user_id']) && can('system.settings.manage') && can('system.user.manage'))
    : $isSessionAdmin;

if ($setup_done && !$is_admin) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Forbidden']);
    exit;
}

if (!$dbConnected) {
    echo json_encode(['success' => false, 'message' => 'การเชื่อมต่อฐานข้อมูลล้มเหลว']);
    exit;
}

try {
    $pdo->query("SELECT 1");
    echo json_encode(['success' => true, 'message' => 'การเชื่อมต่อฐานข้อมูลสำเร็จ']);
} catch (PDOException $e) {
    error_log("test_connection failed: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'การเชื่อมต่อฐานข้อมูลล้มเหลว']);
}
