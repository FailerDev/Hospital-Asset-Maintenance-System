<?php
// public/logo.php — Endpoint แสดงโลโก้ระบบ (อ่านจาก attachment_blobs พร้อม fallback ไป assets/img/logo.png)
//
// ออกแบบให้เบาและไม่ต้อง login เพื่อให้หน้า login, setup และทุกหน้าในระบบแสดงโลโก้ได้ทันที
// แม้ในกรณีที่ยังไม่ได้ตั้งค่า .env หรือฐานข้อมูลยังไม่พร้อม ก็จะ fallback ไปไฟล์เริ่มต้นโดยไม่ error

require_once __DIR__ . '/../src/env.php';
loadEnv(__DIR__ . '/../.env');

/** ตรวจว่า HTTP_IF_NONE_MATCH ตรงกับ $etag หรือไม่ */
function logoMatchesIfNoneMatch(string $etag): bool
{
    $header = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
    if ($header === '') {
        return false;
    }
    foreach (explode(',', $header) as $part) {
        $cand = trim($part);
        if ($cand === '*' || $cand === $etag || $cand === ('W/' . $etag)) {
            return true;
        }
    }
    return false;
}

/** ส่งไฟล์โลโก้เริ่มต้นจาก public/assets/img/logo.png พร้อม ETag */
function serveFallbackLogo(): void
{
    $fallbackPath = __DIR__ . '/assets/img/logo.png';
    if (!is_file($fallbackPath)) {
        http_response_code(404);
        exit('Logo not found');
    }

    $hash = @hash_file('sha256', $fallbackPath);
    $etag = $hash !== false ? ('"' . $hash . '"') : ('"' . md5((string)filemtime($fallbackPath) . ':' . (string)filesize($fallbackPath)) . '"');

    header('Cache-Control: public, max-age=3600');
    header('X-Content-Type-Options: nosniff');
    header('ETag: ' . $etag);

    if (logoMatchesIfNoneMatch($etag)) {
        http_response_code(304);
        exit;
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $size = filesize($fallbackPath);
    header('Content-Type: image/png');
    if ($size !== false) {
        header('Content-Length: ' . $size);
    }
    readfile($fallbackPath);
    exit;
}

// เชื่อมต่อ DB แบบปลอดภัย (ไม่ใช้ showDatabaseError เพื่อไม่ให้คืน HTML 503 แทนรูปภาพตอนติดตั้ง/DB ล่ม)
$dbHost = (string)env('DB_HOST', '');
$dbPort = (string)env('DB_PORT', '3306');
$dbName = (string)env('DB_NAME', '');
$dbUser = (string)env('DB_USER', '');
$dbPass = (string)env('DB_PASS', '');

if ($dbHost === '' || $dbName === '' || $dbUser === '') {
    serveFallbackLogo();
}

try {
    $pdo = new PDO(
        "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4",
        $dbUser,
        $dbPass,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 2,
        ]
    );

    $metaStmt = $pdo->query(
        "SELECT id, mime_type, size_bytes, sha256
         FROM attachments
         WHERE entity_type = 'system_logo' AND deleted_at IS NULL
         ORDER BY id DESC
         LIMIT 1"
    );
    $meta = $metaStmt ? $metaStmt->fetch(PDO::FETCH_ASSOC) : false;

    if (!$meta) {
        serveFallbackLogo();
    }

    $sha256 = (string)($meta['sha256'] ?? '');
    $etag   = $sha256 !== '' ? ('"' . $sha256 . '"') : '';

    header('Cache-Control: public, max-age=3600');
    header('X-Content-Type-Options: nosniff');
    if ($etag !== '') {
        header('ETag: ' . $etag);
        if (logoMatchesIfNoneMatch($etag)) {
            http_response_code(304);
            exit;
        }
    }

    $blobStmt = $pdo->prepare("SELECT content FROM attachment_blobs WHERE attachment_id = ?");
    $blobStmt->execute([(int)$meta['id']]);
    $blobRow = $blobStmt->fetch(PDO::FETCH_ASSOC);

    if (!$blobRow || $blobRow['content'] === null) {
        serveFallbackLogo();
    }

    $content = is_resource($blobRow['content'])
        ? stream_get_contents($blobRow['content'])
        : (string)$blobRow['content'];

    if (!is_string($content) || $content === '') {
        serveFallbackLogo();
    }

    $mime = (string)($meta['mime_type'] ?? 'image/png');
    if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
        $mime = 'image/png';
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . strlen($content));
    echo $content;
    exit;
} catch (Throwable $e) {
    serveFallbackLogo();
}
