<?php
// test_telegram.php
require_once __DIR__ . '/../../src/init.php';

// ปิด error reporting เพื่อป้องกัน HTML ใน response
error_reporting(0);
ini_set('display_errors', 0);

header('Content-Type: application/json');

if (!isLoggedIn() || !isAdmin()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Forbidden']);
    exit;
}

// ต้องเป็น POST เท่านั้น
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

// ตรวจสอบ CSRF token (timing-safe)
if (empty($_POST['csrf_token']) || empty($_SESSION['csrf_token']) ||
    !hash_equals((string)$_SESSION['csrf_token'], (string)$_POST['csrf_token'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Token ความปลอดภัยไม่ถูกต้อง']);
    exit;
}

try {
    // ตรวจสอบการตั้งค่า Telegram
    $botToken = getSetting('telegram_bot_token');
    $chatId = getSetting('telegram_chat_id');
    $enableTelegram = getSetting('enable_telegram');
    
    if ($enableTelegram !== '1' || empty($botToken) || empty($chatId)) {
        echo json_encode([
            'success' => false, 
            'message' => 'Telegram ยังไม่ได้ตั้งค่าหรือไม่ได้เปิดใช้งาน'
        ]);
        exit;
    }
    
    // สร้างข้อความทดสอบ
    $message = "[แจ้งเตือน] ทดสอบการแจ้งเตือนจากระบบจัดการครุภัณฑ์\n\n";
    $message .= "เวลาทดสอบ: " . date('d/m/Y H:i:s') . "\n\n";
    $message .= "[OK] การตั้งค่า Telegram ทำงานปกติ";
    
    // ส่งผ่าน Telegram API
    $url = "https://api.telegram.org/bot{$botToken}/sendMessage";
    
    $data = [
        'chat_id' => $chatId,
        'text' => $message,
        'parse_mode' => 'HTML'
    ];
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    
    $result = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    
    if ($curlError) {
        error_log("Telegram test cURL error: " . $curlError);
        echo json_encode([
            'success' => false, 
            'message' => 'ไม่สามารถเชื่อมต่อ Telegram API ได้ กรุณาตรวจสอบเครือข่าย'
        ]);
    } elseif ($httpCode !== 200) {
        error_log("Telegram test HTTP error: {$httpCode}");
        echo json_encode([
            'success' => false, 
            'message' => 'Telegram API ตอบกลับผิดพลาด (HTTP ' . $httpCode . ')'
        ]);
    } else {
        echo json_encode([
            'success' => true, 
            'message' => 'ส่งข้อความทดสอบ Telegram เรียบร้อยแล้ว'
        ]);
    }
    
} catch (Throwable $e) {
    error_log("Telegram test exception: " . $e->getMessage());
    echo json_encode([
        'success' => false, 
        'message' => 'เกิดข้อผิดพลาดในการทดสอบ Telegram กรุณาลองใหม่'
    ]);
}
?>