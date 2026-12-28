<?php
// tools/verify_http.php — ตรวจสอบระดับ HTTP จริงผ่านเว็บเซิร์ฟเวอร์ (ไม่ใช่แค่ฟังก์ชัน/DB)
//
// เหตุผลที่มีไฟล์นี้: สคริปต์ verify_* อื่นทั้งหมดตรวจฟังก์ชัน PHP กับสถานะฐานข้อมูล
// ไม่มีตัวไหนยิง request จริงผ่านเว็บเซิร์ฟเวอร์เลย บั๊ก DirectoryIndex ที่ทำให้ URL แบบ
// โฟลเดอร์ใต้ public/ ตอบ 403 จึงหลุดผ่านชุดตรวจสอบทั้งหมดไปจนผู้ใช้เจอเอง
//
// สคริปต์นี้ตรวจสองอย่าง:
//   1) หน้าเว็บที่ควรเข้าถึงได้ ต้องไม่ตอบ 403/404/5xx
//   2) ไฟล์/โฟลเดอร์ที่ .htaccess ควรบล็อก ต้องไม่มีวันตอบ 200 (โดยเฉพาะ .env ที่มีรหัสฐานข้อมูล)
//
// Run: /c/xampp/php/php.exe tools/verify_http.php

$results = [];

function check(string $label, bool $cond): bool {
    global $results;
    echo ($cond ? 'PASS' : 'FAIL') . " - {$label}\n";
    $results[] = $cond;
    return $cond;
}

/**
 * อ่านไฟล์ .env แบบง่าย ๆ (KEY=VALUE ต่อบรรทัด, ข้ามคอมเมนต์ #)
 */
function loadDotEnv(string $path): array {
    $out = [];
    if (!is_file($path)) {
        return $out;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key   = trim($key);
        $value = trim($value);
        // ตัด quote ครอบถ้ามี
        if (strlen($value) >= 2 && (
            ($value[0] === '"' && $value[-1] === '"') ||
            ($value[0] === "'" && $value[-1] === "'")
        )) {
            $value = substr($value, 1, -1);
        }
        $out[$key] = $value;
    }
    return $out;
}

/** URL หน้าตาเป็น URL http/https ที่ใช้งานได้จริง ไม่ใช่ placeholder จาก .env.example */
function looksLikeUsableUrl(string $url): bool {
    if ($url === '') {
        return false;
    }
    if (!preg_match('#^https?://[^\s/]+#i', $url)) {
        return false;
    }
    if (stripos($url, 'example.com') !== false) {
        return false;
    }
    return true;
}

/**
 * ยิง HTTP request ด้วย curl ผ่าน proc_open (ไม่พึ่ง allow_url_fopen)
 * คืนค่า ['connected' => bool, 'status' => int|null, 'body' => string]
 */
function httpRequest(string $url, int $timeoutSec = 5): array {
    $bodyFile = tempnam(sys_get_temp_dir(), 'vh_');
    $connectTimeout = max(1, min(3, $timeoutSec));

    $cmd = sprintf(
        'curl -s -S -k --max-time %d --connect-timeout %d -o %s -w "%%{http_code}" %s',
        $timeoutSec,
        $connectTimeout,
        escapeshellarg($bodyFile),
        escapeshellarg($url)
    );

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $proc = proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($proc)) {
        @unlink($bodyFile);
        return ['connected' => false, 'status' => null, 'body' => ''];
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);
    unset($stderr);

    $status = ctype_digit(trim($stdout)) ? (int)trim($stdout) : null;
    $body   = is_file($bodyFile) ? (string)file_get_contents($bodyFile) : '';
    @unlink($bodyFile);

    if ($exitCode !== 0 || $status === null || $status === 0) {
        return ['connected' => false, 'status' => $status, 'body' => $body];
    }

    return ['connected' => true, 'status' => $status, 'body' => $body];
}

// ---------- 1) หา base URL ----------
$envPath       = __DIR__ . '/../.env';
$env           = loadDotEnv($envPath);
$projectFolder = basename(dirname(__DIR__));
$default       = 'http://localhost/' . rawurlencode($projectFolder);

$cliArg    = isset($argv[1]) ? trim((string)$argv[1]) : '';
$candidate = $env['APP_URL'] ?? '';
$base      = $default;
$source    = "ตรวจจับอัตโนมัติจากโฟลเดอร์โปรเจกต์ ({$default})";

if ($cliArg !== '' && looksLikeUsableUrl($cliArg)) {
    $base   = rtrim($cliArg, '/');
    $source = "อาร์กิวเมนต์ CLI ({$base})";
} elseif (looksLikeUsableUrl($candidate)) {
    $candidate = rtrim($candidate, '/');
    $probe     = httpRequest($candidate . '/', 5);
    if ($probe['connected'] && in_array($probe['status'], [200, 301, 302], true)) {
        $base   = $candidate;
        $source = "APP_URL ใน .env ({$candidate})";
    } else {
        $reason = $probe['connected']
            ? "ตอบกลับ HTTP {$probe['status']} ที่หน้าแรก ซึ่งดูไม่ใช่ path ที่ใช้งานได้จริงในเครื่องนี้"
            : 'เชื่อมต่อไม่ได้เลย';
        echo "หมายเหตุ: APP_URL ใน .env คือ \"{$candidate}\" แต่ {$reason} — จะใช้ URL สำรอง {$default} แทน\n";
    }
}

$base = rtrim($base, '/');
echo "ใช้ base URL: {$base} (ที่มา: {$source})\n";

// ---------- 2) เช็คว่าเว็บเซิร์ฟเวอร์ตอบสนองหรือไม่ ----------
$serverProbe = httpRequest($base . '/', 5);
if (!$serverProbe['connected']) {
    echo "ข้ามการตรวจสอบ: เว็บเซิร์ฟเวอร์ไม่ตอบสนองที่ {$base} (Apache อาจไม่ได้เปิดอยู่)\n";
    exit(0);
}

// ---------- 3) หน้าเว็บที่ต้องเข้าถึงได้ ----------
$mustBeReachable = [
    '/',
    '/public/',
    '/public/index',
    '/public/dashboard',
    '/public/asset_list',
    '/public/repair_list',
    '/public/settings',
    '/public/pm/',
    '/public/pm/index',
    '/public/pm/settings/master',
    '/public/pm/settings/health',
    '/public/pm/settings/fiscal_year',
];

foreach ($mustBeReachable as $path) {
    $res    = httpRequest($base . $path, 5);
    $status = $res['status'];
    $ok     = $res['connected']
        && $status !== 403
        && $status !== 404
        && !($status !== null && $status >= 500);
    check(
        "{$path} เข้าถึงได้ (คาดหวัง 200/301/302, ไม่ใช่ 403/404/5xx, ได้จริง: " .
            ($res['connected'] ? $status : 'เชื่อมต่อไม่ได้') . ')',
        $ok
    );
}

// ---------- 4) เส้นทางที่ต้องถูกบล็อกเสมอ ----------
$mustBeBlocked = [
    '/.env',
    '/.env.example',
    '/src/functions.php',
    '/src/db_config.php',
    '/src/modules/shared/permission.php',
    '/DB/install.sql',
    '/DB/seeds/pm_rbac.sql',
    '/logs/',
    '/tools/verify_all.php',
    '/storage/attachments/',
];

foreach ($mustBeBlocked as $path) {
    $res    = httpRequest($base . $path, 5);
    $status = $res['status'];

    if ($status === 200) {
        check(
            "เข้าถึง {$path} ได้จากเว็บ (HTTP 200) ซึ่งไม่ควรเกิดขึ้น — ไฟล์นี้ควรถูก .htaccess บล็อก",
            false
        );
    } else {
        $ok = $res['connected'] && in_array($status, [403, 404], true);
        check(
            "{$path} ถูกบล็อกอย่างถูกต้อง (คาดหวัง 403/404, ได้จริง: " .
                ($res['connected'] ? $status : 'เชื่อมต่อไม่ได้') . ')',
            $ok
        );
    }

    // ตรวจ /.env เป็นพิเศษ: ต่อให้ status ไม่ใช่ 200 ก็ต้องแน่ใจว่า body ไม่รั่วรหัสฐานข้อมูล
    if ($path === '/.env') {
        $leaked = str_contains($res['body'], 'DB_PASS') || str_contains($res['body'], 'DB_USER');
        check(
            'เข้าถึง /.env ได้จากเว็บ และเนื้อหาที่ตอบกลับมีรหัสฐานข้อมูลรั่วอยู่ (DB_PASS/DB_USER)',
            !$leaked
        );
        if ($leaked) {
            echo "FAIL - อันตราย: /.env รั่วรหัสผ่านฐานข้อมูลออกมาทาง HTTP จริง ไม่ว่าสถานะจะตอบว่าอะไร\n";
            $results[] = false;
        }
    }
}

// ---------- สรุปผล ----------
$failed = count(array_filter($results, fn($ok) => !$ok));
$total  = count($results);
echo "\nสรุป: ผ่าน " . ($total - $failed) . "/{$total} รายการ\n";

exit($failed > 0 ? 1 : 0);
