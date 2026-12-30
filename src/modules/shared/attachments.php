<?php
// src/modules/shared/attachments.php — บริการไฟล์แนบกลางของระบบ KNHRE
//
// ใช้ร่วมกันได้ทุกโมดูลตั้งแต่เฟส 1 เป็นต้นไป (ใบเสนอราคา ใบส่งของ ใบแจ้งหนี้
// คำสั่งแต่งตั้งคณะกรรมการ ฯลฯ) การรับไฟล์จากผู้ใช้เป็นช่องทางโจมตีที่พบบ่อยที่สุด
// ข้อกำหนดด้านความปลอดภัยในไฟล์นี้จึงไม่ใช่ทางเลือก ห้ามข้ามข้อใดข้อหนึ่ง
//
// แนวคิดหลัก:
// - เก็บเนื้อไฟล์เป็น BLOB ในตาราง attachment_blobs (ผูก FK กับ attachments.id)
//   เพื่อให้สำรองข้อมูล/ย้ายเซิร์ฟเวอร์ครบในฐานข้อมูลเดียว และรองรับ disk fallback
//   จาก storage/attachments/ สำหรับไฟล์เก่าที่อัปโหลดก่อนอัปเกรด
// - ชื่อไฟล์เดิมของผู้ใช้ (original_name) ไม่ถูกนำไปประกอบเป็น path เด็ดขาด
//   stored_name สุ่มเป็น 32 hex + นามสกุลทุกครั้ง (UNIQUE NOT NULL)

/** path เต็มของโฟลเดอร์เก็บไฟล์แนบบนดิสก์ (ใช้เป็น fallback สำหรับไฟล์เก่า) */
function attachmentStoragePath(): string
{
    return dirname(__DIR__, 3) . '/storage/attachments';
}

/**
 * map นามสกุลที่อนุญาต → MIME ที่ยอมรับสำหรับนามสกุลนั้น
 *
 * ใช้ตรวจสองชั้น: (1) นามสกุลต้องอยู่ใน map นี้ (2) MIME ที่อ่านได้จริงจากเนื้อไฟล์
 * ด้วย finfo_file() ต้องอยู่ใน list ของนามสกุลนั้น ทั้งสองชั้นต้องผ่านพร้อมกัน
 * ไฟล์ที่ไม่มีนามสกุล หรือนามสกุลไม่อยู่ใน map นี้ ถูกปฏิเสธเสมอ
 */
function attachmentAllowedTypes(): array
{
    return [
        'pdf'  => ['application/pdf'],
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'webp' => ['image/webp'],
        'doc'  => ['application/msword'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xls'  => ['application/vnd.ms-excel'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
    ];
}

/** แปลงรหัส error ของ $_FILES เป็นข้อความภาษาไทยที่บอกสาเหตุได้ */
function attachmentUploadErrorMessage(int $errorCode): string
{
    switch ($errorCode) {
        case UPLOAD_ERR_OK:
            return '';
        case UPLOAD_ERR_INI_SIZE:
            return 'ไฟล์มีขนาดเกินที่เซิร์ฟเวอร์กำหนดไว้ (upload_max_filesize)';
        case UPLOAD_ERR_FORM_SIZE:
            return 'ไฟล์มีขนาดเกินที่ฟอร์มกำหนดไว้ (MAX_FILE_SIZE)';
        case UPLOAD_ERR_PARTIAL:
            return 'ไฟล์ถูกอัปโหลดเพียงบางส่วน กรุณาลองใหม่';
        case UPLOAD_ERR_NO_FILE:
            return 'ไม่มีไฟล์ถูกอัปโหลด';
        case UPLOAD_ERR_NO_TMP_DIR:
            return 'เซิร์ฟเวอร์ไม่มีโฟลเดอร์ชั่วคราวสำหรับรับไฟล์';
        case UPLOAD_ERR_CANT_WRITE:
            return 'เซิร์ฟเวอร์เขียนไฟล์ลงดิสก์ไม่สำเร็จ';
        case UPLOAD_ERR_EXTENSION:
            return 'ส่วนขยาย PHP ยกเลิกการอัปโหลดไฟล์นี้';
        default:
            return 'เกิดข้อผิดพลาดที่ไม่ทราบสาเหตุระหว่างอัปโหลด (รหัส ' . $errorCode . ')';
    }
}

/** ขนาดไฟล์สูงสุดที่อนุญาต (byte) — 20 MB */
function attachmentMaxSizeBytes(): int
{
    return 20 * 1024 * 1024;
}

/**
 * ตรวจว่าขนาดเนื้อไฟล์ที่จะเก็บลง attachment_blobs ไม่เกิน max_allowed_packet ของ DB
 * เผื่อ overhead ของโปรโตคอล MySQL/MariaDB ไว้ 64 KB
 *
 * @throws RuntimeException ถ้าขนาดไฟล์เกินขีดจำกัดของฐานข้อมูล
 */
function attachmentCheckMaxAllowedPacket(PDO $pdo, int $byteLength): void
{
    try {
        $maxPacket = (int)$pdo->query('SELECT @@max_allowed_packet')->fetchColumn();
    } catch (Throwable $e) {
        return;
    }
    if ($maxPacket > 0 && $byteLength > ($maxPacket - 65536)) {
        $fileMb  = round($byteLength / (1024 * 1024), 2);
        $limitMb = round(max(0, $maxPacket - 65536) / (1024 * 1024), 2);
        throw new RuntimeException(
            "ขนาดไฟล์ ({$fileMb} MB) เกินขีดจำกัด max_allowed_packet ของฐานข้อมูล ({$limitMb} MB) กรุณาลดขนาดไฟล์หรือเพิ่มค่า max_allowed_packet"
        );
    }
}

/**
 * ปรับขนาดและบีบอัดรูปภาพด้วย GD (image/jpeg, image/png, image/webp)
 *
 * - ถ้ารูปกว้างหรือสูงเกิน $maxDim จะย่อลงโดยคงสัดส่วนเดิมและคง alpha transparency (PNG/WebP)
 * - บีบอัด JPEG quality 82, PNG compression 6, WebP quality 82
 * - ถ้าระบุ $forceOutputMime = 'image/png' จะแปลงผลลัพธ์เป็น PNG เสมอ (ใช้สำหรับโลโก้ระบบ)
 *
 * @return ?array{bytes:string,mime:string,resized:bool} คืน null ถ้าไม่มี GD หรืออ่านรูปไม่ได้
 */
function attachmentOptimizeImage(
    string $tmpPath,
    string $mime,
    int $maxDim = 1600,
    ?string $forceOutputMime = null
): ?array {
    if (!extension_loaded('gd')) {
        return null;
    }

    $src = false;
    if ($mime === 'image/jpeg' && function_exists('imagecreatefromjpeg')) {
        $src = @imagecreatefromjpeg($tmpPath);
    } elseif ($mime === 'image/png' && function_exists('imagecreatefrompng')) {
        $src = @imagecreatefrompng($tmpPath);
    } elseif ($mime === 'image/webp' && function_exists('imagecreatefromwebp')) {
        $src = @imagecreatefromwebp($tmpPath);
    }

    if ($src === false) {
        return null;
    }

    $origW = imagesx($src);
    $origH = imagesy($src);
    if ($origW <= 0 || $origH <= 0) {
        if (is_resource($src)) {
            imagedestroy($src);
        }
        unset($src);
        return null;
    }

    $outMime = $forceOutputMime ?? $mime;
    $target  = $src;
    $resized = false;

    if ($origW > $maxDim || $origH > $maxDim) {
        $ratio = min($maxDim / $origW, $maxDim / $origH);
        $newW  = max(1, (int)round($origW * $ratio));
        $newH  = max(1, (int)round($origH * $ratio));

        $dst = imagecreatetruecolor($newW, $newH);
        if ($dst !== false) {
            if ($outMime === 'image/png' || $outMime === 'image/webp') {
                imagealphablending($dst, false);
                imagesavealpha($dst, true);
                $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
                imagefilledrectangle($dst, 0, 0, $newW, $newH, $transparent);
            }
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $origW, $origH);
            if (is_resource($src)) {
                imagedestroy($src);
            }
            unset($src);
            $target  = $dst;
            $resized = true;
        }
    }

    if ($outMime === 'image/png' || $outMime === 'image/webp') {
        imagealphablending($target, false);
        imagesavealpha($target, true);
    }

    ob_start();
    $ok = false;
    if ($outMime === 'image/jpeg' && function_exists('imagejpeg')) {
        $ok = imagejpeg($target, null, 82);
    } elseif ($outMime === 'image/png' && function_exists('imagepng')) {
        $ok = imagepng($target, null, 6);
    } elseif ($outMime === 'image/webp' && function_exists('imagewebp')) {
        $ok = imagewebp($target, null, 82);
    }
    $bytes = ob_get_clean();

    if (is_resource($target)) {
        imagedestroy($target);
    }
    unset($target);

    if (!$ok || !is_string($bytes) || $bytes === '') {
        return null;
    }

    return [
        'bytes'   => $bytes,
        'mime'    => $outMime,
        'resized' => $resized,
    ];
}

/**
 * รับไฟล์แนบจาก $_FILES['x'] ตรวจสอบทุกชั้น แล้วบันทึกลงฐานข้อมูล (attachments + attachment_blobs)
 *
 * @param string $entityType ชนิดของเอกสารที่แนบไฟล์ เช่น 'procurement_request'
 * @param int    $entityId   id ของเอกสารนั้น
 * @param array  $file       แถวเดียวจาก $_FILES (มี name, type, tmp_name, error, size)
 * @param ?int   $userId     ผู้อัปโหลด — null เมื่อไม่ทราบ (เช่น สคริปต์ระบบ)
 * @param bool   $skipUploadedFileCheck ข้าม is_uploaded_file() — **ใช้เฉพาะสคริปต์ทดสอบเท่านั้น**
 *               ค่าเริ่มต้นคือ false (ตรวจเสมอ) พารามิเตอร์นี้ไม่มีทางถูกตั้งจาก request ของผู้ใช้
 *               เพราะหน้าเว็บทุกหน้าเรียก attachFile() โดยไม่ส่งพารามิเตอร์นี้เลย
 *
 * @return int id ของแถวที่สร้างในตาราง attachments
 * @throws RuntimeException เมื่อไฟล์ถูกปฏิเสธไม่ว่าด้วยเหตุผลใด
 */
function attachFile(
    string $entityType,
    int $entityId,
    array $file,
    ?int $userId = null,
    bool $skipUploadedFileCheck = false
): int {
    global $pdo;

    // ---- ข้อ 3: ตรวจ $file['error'] ต้องเป็น UPLOAD_ERR_OK เท่านั้น ----
    $errorCode = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errorCode !== UPLOAD_ERR_OK) {
        throw new RuntimeException(attachmentUploadErrorMessage($errorCode));
    }

    $tmpPath = (string)($file['tmp_name'] ?? '');
    if ($tmpPath === '') {
        throw new RuntimeException('ไม่พบไฟล์ที่อัปโหลด');
    }

    // ---- ข้อ 5: ตรวจว่าไฟล์มาจากการอัปโหลดจริง ก่อนแตะไฟล์ใด ๆ ----
    if (!$skipUploadedFileCheck && !is_uploaded_file($tmpPath)) {
        throw new RuntimeException('ไฟล์นี้ไม่ได้มาจากการอัปโหลดจริง');
    }

    // ---- ข้อ 4: จำกัดขนาด 20 MB ต่อไฟล์ ตรวจจากขนาดจริงบนดิสก์ ----
    $actualSize = @filesize($tmpPath);
    if ($actualSize === false) {
        throw new RuntimeException('อ่านขนาดไฟล์ไม่ได้');
    }
    if ($actualSize <= 0) {
        throw new RuntimeException('ไฟล์ว่างเปล่า');
    }
    if ($actualSize > attachmentMaxSizeBytes()) {
        throw new RuntimeException('ไฟล์มีขนาดเกิน 20 MB');
    }

    // ---- ข้อ 1: ชนิดไฟล์ที่อนุญาต — ตรวจจากนามสกุลของชื่อไฟล์เดิมก่อน ----
    $originalName = (string)($file['name'] ?? '');
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $allowedTypes = attachmentAllowedTypes();
    if ($ext === '' || !isset($allowedTypes[$ext])) {
        throw new RuntimeException('ชนิดไฟล์นี้ไม่ได้รับอนุญาต (' . ($ext !== '' ? '.' . $ext : 'ไม่มีนามสกุล') . ')');
    }

    // ---- ข้อ 2: ตรวจ MIME จากเนื้อไฟล์จริงด้วย finfo_file() ห้ามเชื่อ $file['type'] ----
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    if ($finfo === false) {
        throw new RuntimeException('เปิดตัวตรวจ MIME ไม่สำเร็จ');
    }
    $realMime = finfo_file($finfo, $tmpPath);
    unset($finfo);
    if ($realMime === false) {
        throw new RuntimeException('อ่านชนิดไฟล์จริงไม่สำเร็จ');
    }
    if (!in_array($realMime, $allowedTypes[$ext], true)) {
        throw new RuntimeException("ชนิดไฟล์จริง ({$realMime}) ไม่ตรงกับนามสกุล .{$ext} ที่แจ้งไว้");
    }

    // ---- อ่านเนื้อไฟล์และบีบอัดรูปภาพอัตโนมัติ (ถ้าเป็นรูปภาพและ GD พร้อม) ----
    $content = @file_get_contents($tmpPath);
    if ($content === false) {
        throw new RuntimeException('อ่านเนื้อไฟล์ไม่สำเร็จ');
    }
    $finalMime = $realMime;

    if (in_array($realMime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        $optimized = attachmentOptimizeImage($tmpPath, $realMime, 1600, null);
        if ($optimized !== null) {
            if ($optimized['resized'] || strlen($optimized['bytes']) < strlen($content)) {
                $content   = $optimized['bytes'];
                $finalMime = $optimized['mime'];
            }
        }
    }

    // ---- ข้อ 7: คำนวณ size_bytes และ sha256 จากเนื้อไฟล์สุดท้ายที่จะเก็บ ----
    $finalSize = strlen($content);
    $sha256    = hash('sha256', $content);

    // ---- ตรวจ max_allowed_packet ก่อนเขียน BLOB ลงฐานข้อมูล ----
    attachmentCheckMaxAllowedPacket($pdo, $finalSize);

    // ---- ข้อ 6: ชื่อไฟล์ที่เก็บจริงสุ่มขึ้นใหม่เสมอ (UNIQUE NOT NULL ในตาราง attachments) ----
    $storedName = bin2hex(random_bytes(16)) . '.' . $ext;

    // ---- ข้อ 9: บันทึกลง attachments + attachment_blobs ภายใน transaction ----
    $startedTx = !$pdo->inTransaction();
    if ($startedTx) {
        $pdo->beginTransaction();
    }
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO attachments
                (entity_type, entity_id, original_name, stored_name, mime_type, size_bytes, sha256, uploaded_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $entityType,
            $entityId,
            $originalName,
            $storedName,
            $finalMime,
            $finalSize,
            $sha256,
            $userId,
        ]);
        $attachmentId = (int)$pdo->lastInsertId();

        $blobStmt = $pdo->prepare(
            "INSERT INTO attachment_blobs (attachment_id, content) VALUES (?, ?)"
        );
        $blobStmt->bindValue(1, $attachmentId, PDO::PARAM_INT);
        $blobStmt->bindValue(2, $content, PDO::PARAM_LOB);
        $blobStmt->execute();

        if ($startedTx) {
            $pdo->commit();
        }
        return $attachmentId;
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw new RuntimeException('บันทึกข้อมูลไฟล์แนบลงฐานข้อมูลไม่สำเร็จ: ' . $e->getMessage(), 0, $e);
    }
}

/**
 * อ่านเนื้อไฟล์แนบเป็น binary string — อ่านจาก attachment_blobs ก่อน
 * ถ้าไม่พบใน DB จะ fallback ไปอ่านจาก storage/attachments/<stored_name> บนดิสก์
 * (รองรับไฟล์เก่าที่อัปโหลดก่อนเปลี่ยนมาเก็บเป็น BLOB)
 */
function getAttachmentContent(int $id): ?string
{
    global $pdo;

    if (!$pdo) {
        return null;
    }

    try {
        $stmt = $pdo->prepare("SELECT content FROM attachment_blobs WHERE attachment_id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row !== false && $row['content'] !== null) {
            if (is_resource($row['content'])) {
                $data = stream_get_contents($row['content']);
                return $data !== false ? $data : null;
            }
            return (string)$row['content'];
        }
    } catch (Throwable $e) {
        error_log("getAttachmentContent: DB blob read failed for id={$id}: " . $e->getMessage());
    }

    // Fallback: อ่านจากดิสก์สำหรับไฟล์เก่าที่ยังไม่ได้ย้ายเข้า DB
    $attachment = getAttachment($id);
    if ($attachment === null) {
        return null;
    }
    $storedName = (string)($attachment['stored_name'] ?? '');
    $safeName   = basename($storedName);
    if ($safeName === '' || $safeName !== $storedName) {
        return null;
    }
    $filePath = attachmentStoragePath() . '/' . $safeName;
    if (!is_file($filePath)) {
        return null;
    }
    $diskBytes = @file_get_contents($filePath);
    return $diskBytes !== false ? $diskBytes : null;
}

/**
 * บันทึกโลโก้ระบบลง attachments + attachment_blobs (entity_type = 'system_logo', entity_id = 1)
 * - ตรวจนามสกุล PNG/JPG/WEBP, ขนาด <= 2 MB, getimagesize และ MIME จริง
 * - ถ้ามี GD จะย่อให้ไม่เกิน 512px และแปลงเป็น PNG โดยคง alpha transparency
 * - soft-delete โลโก้ active เดิมแล้วบันทึกแถวใหม่ใน transaction เดียว
 *
 * @throws RuntimeException เมื่อไฟล์ไม่ผ่านการตรวจสอบหรือบันทึกไม่สำเร็จ
 */
function saveSystemLogo(array $file, ?int $userId = null, bool $skipUploadedFileCheck = false): int
{
    global $pdo;

    $errorCode = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errorCode !== UPLOAD_ERR_OK) {
        if ($errorCode === UPLOAD_ERR_NO_FILE) {
            throw new RuntimeException('กรุณาเลือกไฟล์โลโก้ก่อนกดอัปโหลด');
        }
        throw new RuntimeException(attachmentUploadErrorMessage($errorCode));
    }

    $tmpPath = (string)($file['tmp_name'] ?? '');
    if ($tmpPath === '') {
        throw new RuntimeException('ไม่พบไฟล์ที่อัปโหลด');
    }
    if (!$skipUploadedFileCheck && !is_uploaded_file($tmpPath)) {
        throw new RuntimeException('ไฟล์นี้ไม่ได้มาจากการอัปโหลดจริง');
    }

    $originalName = (string)($file['name'] ?? 'logo.png');
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $allowedLogoTypes = [
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
    ];
    if ($ext === '' || !isset($allowedLogoTypes[$ext])) {
        throw new RuntimeException('รองรับเฉพาะไฟล์ PNG, JPG, WEBP เท่านั้น');
    }

    $actualSize = @filesize($tmpPath);
    if ($actualSize === false || $actualSize <= 0) {
        throw new RuntimeException('อ่านขนาดไฟล์ไม่สำเร็จหรือไฟล์ว่างเปล่า');
    }
    if ($actualSize > 2 * 1024 * 1024) {
        throw new RuntimeException('ขนาดไฟล์ไม่ควรเกิน 2 MB');
    }

    $imgInfo = @getimagesize($tmpPath);
    if ($imgInfo === false) {
        throw new RuntimeException('ไฟล์ไม่ใช่รูปภาพที่ถูกต้อง');
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $realMime = ($finfo !== false) ? finfo_file($finfo, $tmpPath) : ($imgInfo['mime'] ?? false);
    unset($finfo);
    if ($realMime === false || $realMime !== $allowedLogoTypes[$ext]) {
        throw new RuntimeException('ชนิดไฟล์รูปภาพไม่ตรงกับนามสกุลที่อัปโหลด');
    }

    $finalMime = $realMime;
    $finalExt  = $ext;
    $content   = null;

    if (extension_loaded('gd')) {
        $optimized = attachmentOptimizeImage($tmpPath, $realMime, 512, 'image/png');
        if ($optimized === null) {
            throw new RuntimeException('ไม่สามารถประมวลผลรูปภาพโลโก้ได้');
        }
        $content   = $optimized['bytes'];
        $finalMime = 'image/png';
        $finalExt  = 'png';
    } else {
        $content = @file_get_contents($tmpPath);
        if ($content === false || $content === '') {
            throw new RuntimeException('อ่านเนื้อไฟล์โลโก้ไม่สำเร็จ');
        }
    }

    $finalSize = strlen($content);
    $sha256    = hash('sha256', $content);

    attachmentCheckMaxAllowedPacket($pdo, $finalSize);

    $storedName = bin2hex(random_bytes(16)) . '.' . $finalExt;

    $startedTx = !$pdo->inTransaction();
    if ($startedTx) {
        $pdo->beginTransaction();
    }
    try {
        $pdo->exec("UPDATE attachments SET deleted_at = NOW() WHERE entity_type = 'system_logo' AND deleted_at IS NULL");

        $stmt = $pdo->prepare(
            "INSERT INTO attachments
                (entity_type, entity_id, original_name, stored_name, mime_type, size_bytes, sha256, uploaded_by)
             VALUES ('system_logo', 1, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $originalName,
            $storedName,
            $finalMime,
            $finalSize,
            $sha256,
            $userId,
        ]);
        $attachmentId = (int)$pdo->lastInsertId();

        $blobStmt = $pdo->prepare(
            "INSERT INTO attachment_blobs (attachment_id, content) VALUES (?, ?)"
        );
        $blobStmt->bindValue(1, $attachmentId, PDO::PARAM_INT);
        $blobStmt->bindValue(2, $content, PDO::PARAM_LOB);
        $blobStmt->execute();

        if ($startedTx) {
            $pdo->commit();
        }
        return $attachmentId;
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw new RuntimeException('บันทึกโลโก้ลงฐานข้อมูลไม่สำเร็จ: ' . $e->getMessage(), 0, $e);
    }
}

/** คืนค่าโลโก้เริ่มต้นโดย soft-delete แถว system_logo ที่ยังใช้งานอยู่ทั้งหมด */
function resetSystemLogo(): void
{
    global $pdo;

    $pdo->exec("UPDATE attachments SET deleted_at = NOW() WHERE entity_type = 'system_logo' AND deleted_at IS NULL");
}

/**
 * อ่าน metadata ของโลโก้ระบบล่าสุดที่ยังไม่ถูกลบ (ไม่โหลด BLOB)
 *
 * @return ?array{id:int|string,mime_type:string,size_bytes:int|string,sha256:string}
 */
function getSystemLogoMeta(): ?array
{
    global $pdo;

    if (!isset($pdo) || !$pdo) {
        return null;
    }

    try {
        $stmt = $pdo->query(
            "SELECT id, mime_type, size_bytes, sha256
             FROM attachments
             WHERE entity_type = 'system_logo' AND deleted_at IS NULL
             ORDER BY id DESC
             LIMIT 1"
        );
        $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/** รายการไฟล์แนบ (ที่ยังไม่ถูกลบ) ของ entity หนึ่ง เรียงใหม่สุดก่อน */
function listAttachments(string $entityType, int $entityId): array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT * FROM attachments
         WHERE entity_type = ? AND entity_id = ? AND deleted_at IS NULL
         ORDER BY created_at DESC, id DESC"
    );
    $stmt->execute([$entityType, $entityId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** แถวไฟล์แนบตาม id หรือ null ถ้าไม่พบ (รวมแถวที่ถูก soft delete แล้ว) */
function getAttachment(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare("SELECT * FROM attachments WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * soft delete ไฟล์แนบ — ตั้ง deleted_at เท่านั้น ไม่ลบไฟล์จริงทันที
 *
 * เอกสารพัสดุอาจถูกอ้างอิงในการตรวจสอบย้อนหลัง (สตง./ว.804) การลบไฟล์จริงเป็นงาน
 * ของสคริปต์เก็บกวาดที่ผู้ดูแลระบบสั่งเองในภายหลัง ไม่ใช่ผลข้างเคียงอัตโนมัติของฟังก์ชันนี้
 *
 * @return bool true ถ้ามีแถวถูกอัปเดตจริง (แถวมีอยู่และยังไม่เคยถูกลบมาก่อน)
 */
function removeAttachment(int $id, ?int $userId = null): bool
{
    global $pdo;

    $stmt = $pdo->prepare(
        "UPDATE attachments SET deleted_at = NOW() WHERE id = ? AND deleted_at IS NULL"
    );
    $stmt->execute([$id]);
    return $stmt->rowCount() > 0;
}

/**
 * ผู้ใช้คนนี้ดาวน์โหลดไฟล์แนบแถวนี้ได้หรือไม่
 *
 * ตรวจสิทธิ์ตาม entity_type จริงของไฟล์แนบ พร้อมตรวจความเป็นเจ้าของ/สิทธิ์ประจำคลังเพื่อป้องกัน IDOR
 * (repair ตรวจ user_id ของใบแจ้งซ่อม, stock_* ตรวจ canOnWarehouse() บน warehouse_id ของเอกสาร,
 * asset_loan จำกัดเฉพาะผู้จัดการครุภัณฑ์) — ผู้อัปโหลดเองและผู้ดูแลระบบตั้งค่าดาวน์โหลดได้เสมอ
 * ไฟล์ที่ถูก soft delete แล้วจะถูกปฏิเสธเสมอไม่ว่าจะเป็นใครก็ตาม
 */
function canDownloadAttachment(array $attachment, ?int $userId = null): bool
{
    global $pdo;

    $userId = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0);
    if ($userId <= 0) {
        return false;
    }

    // ไฟล์ที่ถูก soft delete แล้วดาวน์โหลดไม่ได้ ไม่ว่าจะเป็นใครก็ตาม
    if (!empty($attachment['deleted_at'])) {
        return false;
    }

    // ผู้อัปโหลดเองหรือผู้ดูแลระบบตั้งค่าดาวน์โหลดได้เสมอ
    $uploadedBy = $attachment['uploaded_by'] ?? null;
    if ($uploadedBy !== null && (int)$uploadedBy === $userId) {
        return true;
    }
    if (can('system.settings.manage', $userId)) {
        return true;
    }

    $entityType = (string)($attachment['entity_type'] ?? '');
    $entityId   = (int)($attachment['entity_id'] ?? 0);

    // 1. งานซ่อม (repair): ผู้จัดการงานซ่อมดูได้ทุกใบ ส่วนผู้ใช้ทั่วไปดูได้เฉพาะใบแจ้งซ่อมของตนเองเท่านั้น
    if ($entityType === 'repair') {
        if (can('repair.repair.manage', $userId)) {
            return true;
        }
        if ($entityId <= 0 || !isset($pdo) || !($pdo instanceof PDO)) {
            return false;
        }
        try {
            $stmt = $pdo->prepare("SELECT user_id FROM `repairs` WHERE id = ? LIMIT 1");
            $stmt->execute([$entityId]);
            $ownerId = $stmt->fetchColumn();
            return $ownerId !== false && $ownerId !== null && (int)$ownerId === $userId;
        } catch (PDOException $e) {
            error_log('canDownloadAttachment(repair) failed: ' . $e->getMessage());
            return false;
        }
    }

    // 2. เอกสารคลังวัสดุ (stock_*): บังคับตรวจ canOnWarehouse('inventory.material.view', warehouse_id)
    static $stockWarehouseTables = [
        'stock_receipt'  => 'stock_receipts',
        'stock_disposal' => 'stock_disposals',
        'stock_loan'     => 'stock_loans',
        'stock_count'    => 'stock_counts',
        'stock_return'   => 'stock_returns',
    ];
    if (isset($stockWarehouseTables[$entityType])) {
        if ($entityId <= 0 || !isset($pdo) || !($pdo instanceof PDO)) {
            return false;
        }
        $table = $stockWarehouseTables[$entityType];
        try {
            $stmt = $pdo->prepare("SELECT warehouse_id FROM `{$table}` WHERE id = ? LIMIT 1");
            $stmt->execute([$entityId]);
            $whId = $stmt->fetchColumn();
            if ($whId === false || $whId === null || (int)$whId <= 0) {
                return false;
            }
            return canOnWarehouse('inventory.material.view', (int)$whId, $userId);
        } catch (PDOException $e) {
            error_log("canDownloadAttachment({$entityType}) failed: " . $e->getMessage());
            return false;
        }
    }
    if ($entityType === 'stock_transfer') {
        if ($entityId <= 0 || !isset($pdo) || !($pdo instanceof PDO)) {
            return false;
        }
        try {
            $stmt = $pdo->prepare("SELECT from_warehouse_id, to_warehouse_id FROM `stock_transfers` WHERE id = ? LIMIT 1");
            $stmt->execute([$entityId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                return false;
            }
            $fromWh = (int)($row['from_warehouse_id'] ?? 0);
            $toWh   = (int)($row['to_warehouse_id'] ?? 0);
            return ($fromWh > 0 && canOnWarehouse('inventory.material.view', $fromWh, $userId))
                || ($toWh > 0 && canOnWarehouse('inventory.material.view', $toWh, $userId));
        } catch (PDOException $e) {
            error_log('canDownloadAttachment(stock_transfer) failed: ' . $e->getMessage());
            return false;
        }
    }

    // 3. ตรวจสิทธิ์ตาม entity_type อื่น ๆ
    static $entityPermMap = [
        'audit_checklist_result' => 'report.audit.view|report.audit.manage',
        'procurement_request'    => 'procurement.request.create|procurement.request.approve|procurement.plan.view',
        'contract'               => 'contract.contract.view|contract.contract.manage|contract.inspection.perform|contract.guarantee.manage|contract.disbursement.submit',
        'inspection'             => 'contract.inspection.perform|contract.contract.view|contract.contract.manage',
        'org_signatories'        => 'system.settings.manage|document.generate|document.template.manage',
        'pm_log'                 => 'repair.repair.manage|asset.asset.view|asset.asset.manage',
        'asset'                  => 'asset.asset.view|asset.asset.manage|repair.repair.create',
        'asset_calibration'      => 'asset.asset.view|asset.asset.manage|repair.repair.manage',
        'asset_disposal'         => 'asset.asset.view|asset.asset.manage|asset.disposal.approve',
        'asset_count'            => 'asset.asset.view|asset.count.manage',
        'asset_transfer'         => 'asset.asset.view|asset.asset.manage',
        'asset_loan'             => 'asset.asset.manage',
        'service_contract'       => 'asset.asset.view|asset.asset.manage|contract.contract.manage|repair.repair.manage',
        'vehicle_trip'           => 'asset.asset.view|asset.asset.manage|repair.repair.create|repair.repair.manage',
    ];

    if (isset($entityPermMap[$entityType])) {
        return can($entityPermMap[$entityType], $userId);
    }

    return false;
}
