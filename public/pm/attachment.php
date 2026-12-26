<?php
// public/pm/attachment.php — หน้าดาวน์โหลดไฟล์แนบ
//
// ไฟล์แนบเก็บเป็น BLOB ในตาราง attachment_blobs (พร้อม disk fallback จาก storage/attachments/)
// หน้านี้เป็นทางเข้าถึงเดียวที่ต้องผ่านการตรวจสิทธิ์ก่อนส่งไฟล์ทุกครั้ง
//
// ชื่อไฟล์นี้ลงทะเบียนใน page_permissions เป็น "attachment.php" (ไม่ใช่ "pm/attachment.php")
// เพราะ checkPageAccess() ใน src/init.php ใช้ basename($_SERVER['PHP_SELF']) เทียบชื่อหน้า

require_once __DIR__ . '/../../src/init.php';
require_once __DIR__ . '/../../src/modules/shared/attachments.php';

if (!isLoggedIn()) {
    header('Location: ' . publicUrl('login'));
    exit;
}

// รับ id ทาง GET แปลงเป็น int เสมอ — ไม่มีทางที่ค่าดิบจาก request จะไปถึงส่วนประกอบ path ไฟล์
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    http_response_code(400);
    exit('Invalid attachment id');
}

$attachment = getAttachment($id);
if ($attachment === null) {
    http_response_code(404);
    error_log("attachment.php: ไม่พบไฟล์แนบ id={$id} (user_id=" . ($_SESSION['user_id'] ?? '-') . ")");
    exit('Not found');
}

// ---- ตรวจสิทธิ์ต่อไฟล์ ----
if (!canDownloadAttachment($attachment, (int)$_SESSION['user_id'])) {
    http_response_code(403);
    error_log("attachment.php: user_id=" . $_SESSION['user_id'] . " ไม่มีสิทธิ์ดาวน์โหลดไฟล์แนบ id={$id}");
    exit('Forbidden');
}

// ---- ETag / 304 Not Modified (ตรวจก่อนโหลด BLOB จาก attachment_blobs) ----
$sha256 = (string)($attachment['sha256'] ?? '');
$etag   = $sha256 !== '' ? ('"' . $sha256 . '"') : '';

header('Cache-Control: private, max-age=86400');
if ($etag !== '') {
    header('ETag: ' . $etag);
    $ifNoneMatch = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
    if ($ifNoneMatch !== '') {
        $candidates = array_map('trim', explode(',', $ifNoneMatch));
        foreach ($candidates as $cand) {
            if ($cand === '*' || $cand === $etag || $cand === ('W/' . $etag)) {
                http_response_code(304);
                exit;
            }
        }
    }
}

// ---- โหลดเนื้อไฟล์จาก DB (attachment_blobs) ก่อน แล้วค่อย fallback ไปดิสก์ ----
$content = getAttachmentContent($id);
if ($content === null) {
    http_response_code(404);
    error_log("attachment.php: ไม่พบเนื้อไฟล์ทั้งใน DB และดิสก์ id={$id} stored_name={$attachment['stored_name']}");
    exit('Not found');
}

$actualSize = strlen($content);

logAudit('attachment_download', $attachment['entity_type'], $attachment['entity_id'],
    "ดาวน์โหลดไฟล์แนบ id={$id} original_name={$attachment['original_name']}");

// ---- ส่ง header ที่ปลอดภัย แล้วส่งเนื้อไฟล์ทันที ห้ามมี output อื่นปนก่อน/หลัง ----
while (ob_get_level() > 0) {
    ob_end_clean();
}

// ชื่อไฟล์เดิมอาจมีอักขระไทย/พิเศษ — escape สำหรับ Content-Disposition ตาม RFC 6266
$rawName     = str_replace(["\r", "\n", '"'], '', (string)$attachment['original_name']);
$asciiName   = preg_replace('/[^\x20-\x7E]/', '_', $rawName);
$asciiName   = ($asciiName === '' || $asciiName === null) ? ('attachment_' . $id) : $asciiName;
$encodedName = rawurlencode($rawName);

header('Content-Type: ' . $attachment['mime_type']);
header('Content-Disposition: attachment; filename="' . $asciiName . '"; filename*=UTF-8\'\'' . $encodedName);
header('X-Content-Type-Options: nosniff');
header('Content-Length: ' . $actualSize);

echo $content;
exit;
