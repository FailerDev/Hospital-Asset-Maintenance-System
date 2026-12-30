<?php
// public/avatar.php — Endpoint แสดงรูปโปรไฟล์ผู้ใช้จากฐานข้อมูล (attachment_blobs LONGBLOB)
// รองรับ ETag / 304 Not Modified และตรวจ session การเข้าสู่ระบบก่อนส่งภาพ

require_once __DIR__ . '/../src/env.php';
loadEnv(__DIR__ . '/../.env');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['user_id'])) {
    http_response_code(403);
    exit('Forbidden');
}

$attId = (int)($_GET['id'] ?? 0);
if ($attId <= 0) {
    http_response_code(404);
    exit('Not found');
}

function avatarMatchesIfNoneMatch(string $etag): bool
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

$dbHost = (string)env('DB_HOST', '');
$dbPort = (string)env('DB_PORT', '3306');
$dbName = (string)env('DB_NAME', '');
$dbUser = (string)env('DB_USER', '');
$dbPass = (string)env('DB_PASS', '');

if ($dbHost === '' || $dbName === '' || $dbUser === '') {
    http_response_code(404);
    exit('Not found');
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

    $metaStmt = $pdo->prepare(
        "SELECT id, mime_type, size_bytes, sha256
         FROM attachments
         WHERE id = ? AND entity_type = 'user_avatar' AND deleted_at IS NULL
         LIMIT 1"
    );
    $metaStmt->execute([$attId]);
    $meta = $metaStmt->fetch(PDO::FETCH_ASSOC);

    if (!$meta) {
        http_response_code(404);
        exit('Not found');
    }

    $sha256 = (string)($meta['sha256'] ?? '');
    $etag   = $sha256 !== '' ? ('"' . $sha256 . '"') : '';

    header('Cache-Control: private, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    if ($etag !== '') {
        header('ETag: ' . $etag);
        if (avatarMatchesIfNoneMatch($etag)) {
            http_response_code(304);
            exit;
        }
    }

    $blobStmt = $pdo->prepare("SELECT content FROM attachment_blobs WHERE attachment_id = ? LIMIT 1");
    $blobStmt->execute([(int)$meta['id']]);
    $blobRow = $blobStmt->fetch(PDO::FETCH_ASSOC);

    if (!$blobRow || $blobRow['content'] === null) {
        http_response_code(404);
        exit('Not found');
    }

    $content = is_resource($blobRow['content'])
        ? stream_get_contents($blobRow['content'])
        : (string)$blobRow['content'];

    $allowedMimes = ['image/webp', 'image/jpeg', 'image/png'];
    $mime = in_array((string)($meta['mime_type'] ?? ''), $allowedMimes, true)
        ? (string)$meta['mime_type']
        : 'image/jpeg';

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . strlen($content));
    echo $content;
    exit;
} catch (Throwable $e) {
    error_log('avatar.php error: ' . $e->getMessage());
    http_response_code(404);
    exit('Not found');
}
