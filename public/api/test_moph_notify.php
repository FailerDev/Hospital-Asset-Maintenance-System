<?php
// api/test_moph_notify.php — ทดสอบการเชื่อมต่อ MOPH Notify (admin-only)
require_once __DIR__ . '/../../src/init.php';

header('Content-Type: application/json');

// ปิด error display เพื่อป้องกัน HTML ปนใน JSON response
error_reporting(0);
ini_set('display_errors', 0);

// 1) ต้อง login + เป็น admin
if (!isLoggedIn() || !isAdmin()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Forbidden']);
    exit;
}

// 2) ต้องเป็น POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'Invalid request method'
    ]);
    exit;
}

// 3) ตรวจสอบ CSRF Token (timing-safe)
if (empty($_POST['csrf_token']) || empty($_SESSION['csrf_token']) ||
    !hash_equals((string)$_SESSION['csrf_token'], (string)$_POST['csrf_token'])) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error' => 'Invalid CSRF token'
    ]);
    exit;
}

// รับข้อมูล (หากเว้นว่าง secret ในหน้า settings ให้ใช้ค่าที่บันทึกไว้เดิม)
$clientId = trim((string)($_POST['client_id'] ?? ''));
$secret = trim((string)($_POST['secret'] ?? ''));
if ($secret === '') {
    $secret = trim((string)getSetting('moph_secret', ''));
}
$systemKey = (string)($_POST['system_key'] ?? 'knh');

// ตรวจสอบข้อมูล
if (empty($clientId)) {
    echo json_encode([
        'success' => false, 
        'error' => 'กรุณากรอก Client ID'
    ]);
    exit;
}

if (empty($secret)) {
    echo json_encode([
        'success' => false, 
        'error' => 'กรุณากรอก Secret Key'
    ]);
    exit;
}

// ตรวจสอบความยาวขั้นต่ำ
if (strlen($clientId) < 5) {
    echo json_encode([
        'success' => false, 
        'error' => 'Client ID สั้นเกินไป',
        'details' => 'ต้องมีความยาวอย่างน้อย 5 ตัวอักษร'
    ]);
    exit;
}

if (strlen($secret) < 5) {
    echo json_encode([
        'success' => false, 
        'error' => 'Secret Key สั้นเกินไป',
        'details' => 'ต้องมีความยาวอย่างน้อย 5 ตัวอักษร'
    ]);
    exit;
}

try {
    // ใช้ฟังก์ชัน testMophNotifyConnection จาก functions.php (โหลดผ่าน init.php)
    $result = testMophNotifyConnection($clientId, $secret, $systemKey);
    
    // บันทึก log สำหรับการตรวจสอบ
    $logMessage = "MOPH Notify Test - " . date('Y-m-d H:i:s') . 
                  " | System: {$systemKey}" .
                  " | Client ID: " . substr($clientId, 0, 3) . "***" .
                  " | Result: " . ($result['success'] ? 'SUCCESS' : 'FAILED') .
                  " | IP: " . getClientIp();
    
    error_log($logMessage);
    
    // ส่งผลลัพธ์กลับ
    echo json_encode($result, JSON_UNESCAPED_UNICODE);
    
} catch (Throwable $e) {
    error_log("MOPH Notify Test Exception: " . $e->getMessage());

    echo json_encode([
        'success' => false,
        'error' => 'เกิดข้อผิดพลาด',
        'details' => 'ไม่สามารถดำเนินการทดสอบได้ในขณะนี้'
    ], JSON_UNESCAPED_UNICODE);
}

exit;
?>