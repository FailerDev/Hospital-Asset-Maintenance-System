<?php
// src/db_config.php — Database Configuration (อ่านจาก .env)

// ถ้ายังไม่ได้โหลด env (กรณีถูก require ตรงๆ ไม่ผ่าน init.php)
if (!function_exists('env')) {
    require_once __DIR__ . '/env.php';
    loadEnv(__DIR__ . '/../.env');
}

/**
 * แสดงหน้าแจ้งเตือนเมื่อเชื่อมต่อฐานข้อมูลไม่ได้ — exit หลังแสดง
 *
 * @param string $reason เหตุผลย่อ ("missing-env" | "connect-failed")
 * @param string $detail ข้อความ error เต็ม (จะแสดงเฉพาะเมื่อ APP_DEBUG=true)
 */
function showDatabaseError(string $reason = 'connect-failed', string $detail = ''): void
{
    if (!headers_sent()) {
        http_response_code(503);
        header('Retry-After: 60');
        header('Content-Type: text/html; charset=UTF-8');
    }

    $isDebug = function_exists('env') && env('APP_DEBUG', false) === true;

    $titles = [
        'missing-env'    => 'ยังไม่ได้ตั้งค่าฐานข้อมูล',
        'connect-failed' => 'เชื่อมต่อฐานข้อมูลไม่ได้',
    ];
    $title = $titles[$reason] ?? 'เกิดข้อผิดพลาดกับฐานข้อมูล';

    $messages = [
        'missing-env'    => 'ระบบยังไม่พบไฟล์ <code>.env</code> หรือยังไม่ได้กรอกค่า <code>DB_HOST</code>, <code>DB_NAME</code>, <code>DB_USER</code>, <code>DB_PASS</code>',
        'connect-failed' => 'ระบบไม่สามารถติดต่อกับเซิร์ฟเวอร์ฐานข้อมูลได้ในขณะนี้',
    ];
    $message = $messages[$reason] ?? 'เกิดข้อผิดพลาดที่ไม่ทราบสาเหตุ';

    $tipsHtml = $reason === 'missing-env'
        ? '<li>คัดลอกไฟล์ <code class="px-1.5 py-0.5 bg-slate-100 rounded text-xs">.env.example</code> เป็น <code class="px-1.5 py-0.5 bg-slate-100 rounded text-xs">.env</code></li>
           <li>กรอกค่า <code>DB_HOST</code>, <code>DB_NAME</code>, <code>DB_USER</code>, <code>DB_PASS</code></li>
           <li>ตั้งสิทธิ์ไฟล์: <code>chmod 640 .env</code></li>'
        : '<li>ตรวจค่าใน <code class="px-1.5 py-0.5 bg-slate-100 rounded text-xs">.env</code> ว่า host/port/user/password ถูกต้อง</li>
           <li>ตรวจว่า MySQL/MariaDB service ทำงานอยู่: <code>systemctl status mariadb</code></li>
           <li>ตรวจ firewall / network ว่าเข้าถึง DB host ได้</li>
           <li>ดู log เพิ่มเติม: <code>tail /var/log/apache2/error.log</code></li>';

    $detailBlock = ($isDebug && $detail !== '')
        ? '<div class="mt-6 p-4 bg-slate-900 text-slate-200 rounded-lg overflow-x-auto"><p class="text-xs text-slate-400 mb-1">Debug detail (APP_DEBUG=true):</p><pre class="text-xs font-mono whitespace-pre-wrap break-all">' . htmlspecialchars($detail, ENT_QUOTES, 'UTF-8') . '</pre></div>'
        : '';

    $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $pubPos = strpos($scriptName, '/public/');
    $pubBase = $pubPos !== false ? substr($scriptName, 0, $pubPos) . '/public/' : '/';
    $twHref = htmlspecialchars($pubBase . 'assets/css/tailwind.min.css', ENT_QUOTES, 'UTF-8');
    $fontsHref = htmlspecialchars($pubBase . 'assets/css/fonts.css', ENT_QUOTES, 'UTF-8');
    $setupHref = htmlspecialchars($pubBase . 'setup', ENT_QUOTES, 'UTF-8');

    echo '<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>' . htmlspecialchars($title) . ' · KNHRE</title>
<link rel="stylesheet" href="' . $twHref . '">
<link rel="stylesheet" href="' . $fontsHref . '">
<style>body{font-family:"IBM Plex Sans Thai",system-ui,sans-serif}</style>
</head>
<body class="min-h-screen bg-slate-50 flex items-center justify-center px-4 py-8">
<div class="max-w-xl w-full bg-white rounded-2xl shadow-lg border border-slate-200/80 overflow-hidden">
    <div class="px-6 py-5 bg-gradient-to-r from-rose-500 to-pink-600 text-white">
        <div class="flex items-center gap-3">
            <div class="w-12 h-12 rounded-xl bg-white/20 flex items-center justify-center">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-7 h-7" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M20 13V6a2 2 0 00-2-2H6a2 2 0 00-2 2v7m16 0v5a2 2 0 01-2 2H6a2 2 0 01-2-2v-5m16 0H4m4-7h.01M8 13h.01"/></svg>
            </div>
            <div>
                <p class="text-xs uppercase tracking-wider text-white/70">Database Error</p>
                <h1 class="text-xl font-semibold">' . htmlspecialchars($title) . '</h1>
            </div>
        </div>
    </div>

    <div class="p-6">
        <p class="text-slate-700 leading-relaxed">' . $message . '</p>

        <div class="mt-5 p-4 bg-amber-50 border border-amber-200/80 rounded-lg">
            <p class="text-sm font-medium text-amber-900 mb-2">วิธีตรวจสอบ:</p>
            <ul class="text-sm text-amber-800 space-y-1 list-disc list-inside">
                ' . $tipsHtml . '
            </ul>
        </div>

        ' . $detailBlock . '

        <div class="mt-6 flex items-center gap-3">
            <button onclick="location.reload()" class="inline-flex items-center gap-2 px-4 py-2 bg-slate-900 hover:bg-slate-800 text-white text-sm font-medium rounded-lg transition-colors">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                ลองใหม่
            </button>
            <a href="' . $setupHref . '" class="inline-flex items-center gap-2 px-4 py-2 bg-white border border-slate-200 hover:bg-slate-50 text-slate-700 text-sm font-medium rounded-lg transition-colors">
                ไปหน้าติดตั้ง
            </a>
        </div>
    </div>

    <div class="px-6 py-3 bg-slate-50 border-t border-slate-200/80 text-xs text-slate-500">
        ระบบ KNHRE · โรงพยาบาลxxx · กลุ่มงานสุขภาพดิจิทัล
    </div>
</div>
</body>
</html>';
    exit;
}

/**
 * อ่าน config ฐานข้อมูลจาก .env เท่านั้น (.env เป็น single source of truth)
 *
 * NOTE: เคยมี override จาก settings table — ถูกลบออกเพราะทำให้เกิด bug
 * (ค่าใน settings table ผิดจะทำให้ระบบ connect ไม่ได้แม้ .env ถูก)
 */
function getDatabaseConfig(): array
{
    $base = [
        'host'     => env('DB_HOST', '127.0.0.1'),
        'port'     => env('DB_PORT', '3306'),
        'username' => env('DB_USER', ''),
        'password' => env('DB_PASS', ''),
        'dbname'   => env('DB_NAME', ''),
    ];

    if (empty($base['host']) || empty($base['username']) || empty($base['dbname'])) {
        return [];
    }
    return $base;
}

function connectToDatabase(): ?PDO
{
    $current_page     = basename($_SERVER['PHP_SELF'] ?? '');
    $is_settings_page = ($current_page === 'settings.php');
    $is_setup_page    = ($current_page === 'setup.php');

    $config = getDatabaseConfig();

    if (empty($config) || empty($config['host'])) {
        // settings/setup ต้องการเข้าได้แม้ DB ยังไม่พร้อม → throw ให้ caller จัดการ
        if ($is_settings_page || $is_setup_page) {
            throw new Exception(".env ยังไม่ได้ตั้งค่า DB credentials");
        }
        showDatabaseError('missing-env');
    }

    try {
        $pdo = new PDO(
            "mysql:host={$config['host']};port={$config['port']};dbname={$config['dbname']};charset=utf8mb4",
            $config['username'],
            $config['password'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 5,
            ]
        );

        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
        return $pdo;
    } catch (PDOException $e) {
        error_log("DB connection error: " . $e->getMessage());
        if ($is_settings_page || $is_setup_page) {
            throw new Exception("การเชื่อมต่อฐานข้อมูลล้มเหลว: " . $e->getMessage());
        }
        showDatabaseError('connect-failed', $e->getMessage());
    }
    return null;
}

try {
    $pdo = connectToDatabase();
} catch (Exception $e) {
    // เกิดที่หน้า settings/setup เท่านั้น — caller มี handler ของตัวเอง
    $current_page = basename($_SERVER['PHP_SELF'] ?? '');
    if ($current_page !== 'settings.php' && $current_page !== 'setup.php') {
        showDatabaseError('connect-failed', $e->getMessage());
    }
}
