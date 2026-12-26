<?php
// public/api/test_connection.php - ทดสอบการเชื่อมต่อฐานข้อมูล (อ่านจาก .env)
header('Content-Type: application/json');

require_once __DIR__ . '/../../src/env.php';
loadEnv(__DIR__ . '/../../.env');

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

$cfg = [
    'host'     => env('DB_HOST', '127.0.0.1'),
    'port'     => env('DB_PORT', '3306'),
    'username' => env('DB_USER', ''),
    'password' => env('DB_PASS', ''),
    'dbname'   => env('DB_NAME', ''),
];

if (empty($cfg['host']) || empty($cfg['username']) || empty($cfg['dbname'])) {
    echo json_encode(['success' => false, 'message' => 'ยังไม่ได้สร้าง .env (คัดลอกจาก .env.example แล้วกรอกค่า DB)']);
    exit;
}

// ตรวจว่าระบบ setup เสร็จแล้วหรือยัง — ถ้าเสร็จแล้วต้องเป็น admin
// เชื่อมต่อ $pdo (global) ที่นี่ก่อน เพราะ can() อ่านสิทธิ์จากตารางผ่าน global $pdo
$setup_done = false;
try {
    $pdo = new PDO(
        "mysql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['dbname']};charset=utf8mb4",
        $cfg['username'], $cfg['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $setup_done = (bool)$pdo->query("SHOW TABLES LIKE 'settings'")->fetch();
} catch (PDOException $e) {
    $setup_done = false;
}

// อนุญาตเฉพาะ:
// 1) admin ที่ login แล้ว (สำหรับ debug หลัง setup)
// 2) ระยะ setup เริ่มต้น (ยังไม่มีตาราง settings)
$is_admin = !empty($_SESSION['user_id']) && can('system.settings.manage');

if ($setup_done && !$is_admin) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Forbidden']);
    exit;
}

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
    $pdo->query("SELECT 1");
    echo json_encode(['success' => true, 'message' => 'การเชื่อมต่อฐานข้อมูลสำเร็จ']);
} catch (PDOException $e) {
    error_log("test_connection failed: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'การเชื่อมต่อฐานข้อมูลล้มเหลว']);
}
