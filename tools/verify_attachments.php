<?php
// tools/verify_attachments.php — ตรวจโมดูลไฟล์แนบ (src/modules/shared/attachments.php)
// Run: /c/xampp/php/php.exe tools/verify_attachments.php
//
// ครอบคลุม:
// - การเก็บไฟล์แนบเป็น BLOB ในตาราง attachment_blobs (ไม่เขียนลง storage/attachments/)
// - การย่อขนาดและบีบอัดรูปภาพอัตโนมัติ (GD: >1600px -> <=1600px, คง alpha transparency)
// - Disk fallback ใน getAttachmentContent() สำหรับไฟล์เก่าที่ยังอยู่บนดิสก์
// - Logo helpers (saveSystemLogo, getSystemLogoMeta, resetSystemLogo)
// - ความปลอดภัย (MIME mismatch, ไม่มีนามสกุล, ขนาดเกิน 20 MB, path traversal, upload error, is_uploaded_file)
// - สิทธิ์การดาวน์โหลด (canDownloadAttachment)

session_start();
require_once __DIR__ . '/../src/env.php';
loadEnv(__DIR__ . '/../.env');
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/shared/permission.php';
require_once __DIR__ . '/../src/modules/shared/attachments.php';

class VerifyCheckFailed extends RuntimeException {}

$anyFail = false;

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

$testTag = 'a05test_' . bin2hex(random_bytes(4));
$tmpDir  = sys_get_temp_dir() . '/knhre_attach_test_' . bin2hex(random_bytes(4));
if (!is_dir($tmpDir) && !mkdir($tmpDir, 0777, true)) {
    echo "FAIL - สร้างโฟลเดอร์ทดสอบชั่วคราวไม่สำเร็จ\n";
    exit(1);
}

$createdUserIds       = [];
$createdAttachmentIds = [];
$createdFilesOnDisk   = [];
$savedActiveLogoIds   = [];

/** สร้างไฟล์ทดสอบในโฟลเดอร์ชั่วคราว คืน path เต็ม */
function makeTestFile(string $tmpDir, string $filename, string $content): string {
    $path = $tmpDir . '/' . bin2hex(random_bytes(6)) . '_marker';
    file_put_contents($path, $content);
    return $path;
}

$validPdfContent = "%PDF-1.4\n1 0 obj<< /Type /Catalog /Pages 2 0 R >>endobj\n"
    . "2 0 obj<< /Type /Pages /Kids [3 0 R] /Count 1 >>endobj\n"
    . "3 0 obj<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] >>endobj\n"
    . "trailer<< /Size 4 /Root 1 0 R >>\n%%EOF";

try {
    // จำแถว system_logo ที่ active อยู่เดิม (ถ้ามี) เพื่อคืนสภาพใน finally
    $savedActiveLogoIds = $pdo->query(
        "SELECT id FROM attachments WHERE entity_type = 'system_logo' AND deleted_at IS NULL"
    )->fetchAll(PDO::FETCH_COLUMN);

    // ---- ผู้ใช้ทดสอบ ----
    $insUser = $pdo->prepare(
        "INSERT INTO users (username, password, fullname, position, department, status)
         VALUES (?, '-', ?, 'ทดสอบ', 'ทดสอบ', 'active')"
    );

    $insUser->execute([$testTag . '_uploader', 'ผู้อัปโหลดทดสอบ']);
    $uploaderId = (int)$pdo->lastInsertId();
    $createdUserIds[] = $uploaderId;

    $insUser->execute([$testTag . '_other', 'ผู้ใช้อื่นทดสอบ']);
    $otherUserId = (int)$pdo->lastInsertId();
    $createdUserIds[] = $otherUserId;

    $insUser->execute([$testTag . '_admin', 'ผู้ดูแลระบบทดสอบ']);
    $adminUserId = (int)$pdo->lastInsertId();
    $createdUserIds[] = $adminUserId;

    $adminRoleId = $pdo->query("SELECT id FROM roles WHERE code = 'admin'")->fetchColumn();
    check("พบ role 'admin' ในตาราง roles (จำเป็นสำหรับเทสต์สิทธิ์)", $adminRoleId !== false);
    $pdo->prepare("INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)")
        ->execute([$adminUserId, (int)$adminRoleId]);

    $entityTypeA = 'test_entity';
    $entityIdA   = 900001;
    $entityIdB   = 900002;

    $listStorageFiles = function (): array {
        $dir = attachmentStoragePath();
        if (!is_dir($dir)) {
            return [];
        }
        $files = scandir($dir);
        return array_values(array_diff($files, ['.', '..', '.gitkeep', '.htaccess']));
    };
    $countAttachmentRows = function () use ($pdo): int {
        return (int)$pdo->query("SELECT COUNT(*) FROM attachments")->fetchColumn();
    };
    $hasBlobRow = function (int $id) use ($pdo): bool {
        $st = $pdo->prepare("SELECT 1 FROM attachment_blobs WHERE attachment_id = ?");
        $st->execute([$id]);
        return $st->fetchColumn() !== false;
    };

    // =========================================================================
    // กรณีที่ต้องผ่าน — BLOB storage
    // =========================================================================

    // ---- 1. แนบ PDF ขนาดเล็กสำเร็จและเก็บลง attachment_blobs (ไม่เขียนลงดิสก์) ----
    $filesBefore1 = $listStorageFiles();
    $pdfPath = makeTestFile($tmpDir, 'a', $validPdfContent);
    $fileArr = [
        'name'     => 'ใบเสนอราคา.pdf',
        'type'     => 'application/pdf',
        'tmp_name' => $pdfPath,
        'error'    => UPLOAD_ERR_OK,
        'size'     => strlen($validPdfContent),
    ];
    $id1 = attachFile($entityTypeA, $entityIdA, $fileArr, $uploaderId, true);
    check("1. แนบ PDF ขนาดเล็กสำเร็จ ได้ id กลับมา", $id1 > 0);
    $createdAttachmentIds[] = $id1;

    $row1 = getAttachment($id1);
    check("1. แถวไฟล์แนบมีอยู่จริงในฐานข้อมูล", $row1 !== null);
    check("1. มีแถวเนื้อไฟล์ในตาราง attachment_blobs", $hasBlobRow($id1));
    check("1. ไม่มีการเขียนไฟล์ลง storage/attachments/", $listStorageFiles() === $filesBefore1);
    $content1 = getAttachmentContent($id1);
    check("1. getAttachmentContent(id1) คืนเนื้อ PDF ตรงทุก byte", $content1 === $validPdfContent);

    // ---- 2. stored_name ไม่เหมือน original_name และเป็น 32 hex ตามด้วยนามสกุล ----
    check("2. stored_name ต่างจาก original_name", $row1['stored_name'] !== $row1['original_name']);
    check(
        "2. stored_name ตรงรูปแบบ 32 hex + .pdf",
        preg_match('/^[0-9a-f]{32}\.pdf$/', $row1['stored_name']) === 1
    );

    // ---- 3. sha256 และ size_bytes ตรงกับเนื้อไฟล์จริงใน BLOB ----
    check("3. sha256 ในฐานตรงกับ hash จริงของเนื้อไฟล์", $row1['sha256'] === hash('sha256', $validPdfContent));
    check("3. size_bytes ในฐานตรงกับขนาดเนื้อไฟล์", (int)$row1['size_bytes'] === strlen($validPdfContent));

    // ---- 4. listAttachments คืนเฉพาะของ entity ที่ถาม ----
    $pdfPathB = makeTestFile($tmpDir, 'b', $validPdfContent);
    $fileArrB = [
        'name' => 'อีกไฟล์.pdf', 'type' => 'application/pdf',
        'tmp_name' => $pdfPathB, 'error' => UPLOAD_ERR_OK, 'size' => strlen($validPdfContent),
    ];
    $idB = attachFile($entityTypeA, $entityIdB, $fileArrB, $uploaderId, true);
    $createdAttachmentIds[] = $idB;

    $listA = listAttachments($entityTypeA, $entityIdA);
    $listB = listAttachments($entityTypeA, $entityIdB);
    $idsInListA = array_column($listA, 'id');
    $idsInListB = array_column($listB, 'id');
    check("4. listAttachments(entityIdA) มีเฉพาะไฟล์ของ entityIdA", in_array($id1, $idsInListA, true) && !in_array($idB, $idsInListA, true));
    check("4. listAttachments(entityIdB) มีเฉพาะไฟล์ของ entityIdB", in_array($idB, $idsInListB, true) && !in_array($id1, $idsInListB, true));

    // ---- 5. removeAttachment ทำให้ listAttachments ไม่คืนแถวนั้น แต่ BLOB ยังอยู่ ----
    $removed = removeAttachment($id1, $uploaderId);
    check("5. removeAttachment(id1) คืน true", $removed === true);
    $listAAfterRemove = listAttachments($entityTypeA, $entityIdA);
    check("5. listAttachments ไม่คืนแถวที่ถูกลบแล้ว", !in_array($id1, array_column($listAAfterRemove, 'id'), true));
    check("5. BLOB ใน attachment_blobs ยังอยู่หลัง soft delete", $hasBlobRow($id1));
    $row1AfterRemove = getAttachment($id1);
    check("5. deleted_at ถูกตั้งค่าแล้ว", !empty($row1AfterRemove['deleted_at']));

    // =========================================================================
    // กรณีที่ต้องถูกปฏิเสธ — ความปลอดภัย
    // =========================================================================

    // ---- 6. ไฟล์ .php ที่ตั้งชื่อเป็น .pdf ถูกปฏิเสธ ----
    $countBefore6 = $countAttachmentRows();
    $filesBefore6 = $listStorageFiles();
    $phpAsPdfPath = makeTestFile($tmpDir, 'c', "<?php echo 'malicious'; system(\$_GET['cmd'] ?? 'id'); ?>");
    $fileArr6 = [
        'name' => 'แอบซ่อน.pdf', 'type' => 'application/pdf',
        'tmp_name' => $phpAsPdfPath, 'error' => UPLOAD_ERR_OK, 'size' => filesize($phpAsPdfPath),
    ];
    $threw6 = false; $msg6 = '';
    try {
        attachFile($entityTypeA, $entityIdA, $fileArr6, $uploaderId, true);
    } catch (RuntimeException $e) {
        $threw6 = true; $msg6 = $e->getMessage();
    }
    check("6. ไฟล์ .php ที่ตั้งชื่อเป็น .pdf ถูกปฏิเสธ (โยน RuntimeException)", $threw6 === true);
    echo "     ข้อความ: {$msg6}\n";
    check("6. ข้อความปฏิเสธพูดถึงความไม่ตรงของชนิดไฟล์จริง", stripos($msg6, 'ไม่ตรง') !== false);
    check("6. ไม่มีแถวใหม่ในตาราง attachments หลังถูกปฏิเสธ", $countAttachmentRows() === $countBefore6);
    check("6. ไม่มีไฟล์ใหม่ใน storage/attachments/ หลังถูกปฏิเสธ", $listStorageFiles() === $filesBefore6);

    // ---- 7. ไฟล์ที่ไม่มีนามสกุลถูกปฏิเสธ ----
    $countBefore7 = $countAttachmentRows();
    $noExtPath = makeTestFile($tmpDir, 'd', $validPdfContent);
    $fileArr7 = [
        'name' => 'ไม่มีนามสกุล', 'type' => 'application/pdf',
        'tmp_name' => $noExtPath, 'error' => UPLOAD_ERR_OK, 'size' => filesize($noExtPath),
    ];
    $threw7 = false;
    try {
        attachFile($entityTypeA, $entityIdA, $fileArr7, $uploaderId, true);
    } catch (RuntimeException $e) {
        $threw7 = true;
    }
    check("7. ไฟล์ที่ไม่มีนามสกุลถูกปฏิเสธ", $threw7 === true);
    check("7. ไม่มีแถวใหม่หลังถูกปฏิเสธ", $countAttachmentRows() === $countBefore7);

    // ---- 8. ไฟล์ขนาดเกิน 20 MB ถูกปฏิเสธ ----
    $countBefore8 = $countAttachmentRows();
    $bigPath = $tmpDir . '/' . bin2hex(random_bytes(6)) . '_big.pdf';
    $fh = fopen($bigPath, 'wb');
    fwrite($fh, "%PDF-1.4\n");
    fseek($fh, 21 * 1024 * 1024 - 1);
    fwrite($fh, "\0");
    fclose($fh);
    $realBigSize = filesize($bigPath);
    check("8. ไฟล์ทดสอบมีขนาดจริงเกิน 20 MB บนดิสก์", $realBigSize > attachmentMaxSizeBytes());
    $fileArr8 = [
        'name' => 'ใหญ่เกิน.pdf', 'type' => 'application/pdf',
        'tmp_name' => $bigPath, 'error' => UPLOAD_ERR_OK, 'size' => 100,
    ];
    $threw8 = false;
    try {
        attachFile($entityTypeA, $entityIdA, $fileArr8, $uploaderId, true);
    } catch (RuntimeException $e) {
        $threw8 = true;
    }
    check("8. ไฟล์ขนาดเกิน 20 MB ถูกปฏิเสธแม้ \$file['size'] ที่ส่งมาจะเล็ก", $threw8 === true);
    check("8. ไม่มีแถวใหม่หลังถูกปฏิเสธ", $countAttachmentRows() === $countBefore8);
    @unlink($bigPath);

    // ---- 9. ชื่อไฟล์ที่มี ../ ไม่ทำให้ไฟล์ถูกเขียนออกนอกโฟลเดอร์ ----
    $filesBefore9 = $listStorageFiles();
    $projectRoot = dirname(__DIR__);
    $outsideMarkers = [
        $projectRoot . '/evil.pdf',
        $projectRoot . '/src/evil.pdf',
        dirname(attachmentStoragePath()) . '/evil.pdf',
        dirname(attachmentStoragePath(), 2) . '/evil.pdf',
    ];
    foreach ($outsideMarkers as $m) {
        check("9. (ก่อนทดสอบ) ยังไม่มีไฟล์แปลกปลอมที่ {$m}", !is_file($m));
    }
    $traversalPath = makeTestFile($tmpDir, 'e', $validPdfContent);
    $fileArr9 = [
        'name' => '../../../../evil.pdf', 'type' => 'application/pdf',
        'tmp_name' => $traversalPath, 'error' => UPLOAD_ERR_OK, 'size' => strlen($validPdfContent),
    ];
    $id9 = attachFile($entityTypeA, $entityIdA, $fileArr9, $uploaderId, true);
    check("9. ไฟล์ที่ original_name มี ../ แนบลง BLOB สำเร็จอย่างปลอดภัย", $id9 > 0);
    $createdAttachmentIds[] = $id9;
    $row9 = getAttachment($id9);
    check("9. original_name เก็บค่าดิบไว้เพื่อแสดงผลเท่านั้น", $row9['original_name'] === '../../../../evil.pdf');
    check("9. stored_name เป็น 32 hex + นามสกุล ไม่เกี่ยวกับ original_name เลย", preg_match('/^[0-9a-f]{32}\.pdf$/', $row9['stored_name']) === 1);
    check("9. ไม่มีไฟล์ถูกเขียนลง storage/attachments/", $listStorageFiles() === $filesBefore9);
    foreach ($outsideMarkers as $m) {
        check("9. ไม่มีไฟล์ถูกเขียนออกนอกโฟลเดอร์ที่ {$m}", !is_file($m));
    }

    // ---- 10. $file['error'] ที่ไม่ใช่ UPLOAD_ERR_OK ถูกปฏิเสธ ----
    $countBefore10 = $countAttachmentRows();
    $fileArr10 = [
        'name' => 'ok.pdf', 'type' => 'application/pdf',
        'tmp_name' => '', 'error' => UPLOAD_ERR_FORM_SIZE, 'size' => 0,
    ];
    $threw10 = false; $msg10 = '';
    try {
        attachFile($entityTypeA, $entityIdA, $fileArr10, $uploaderId, true);
    } catch (RuntimeException $e) {
        $threw10 = true; $msg10 = $e->getMessage();
    }
    check("10. \$file['error'] = UPLOAD_ERR_FORM_SIZE ถูกปฏิเสธ", $threw10 === true);
    check("10. ข้อความปฏิเสธไม่ว่างเปล่า", trim($msg10) !== '');
    check("10. ไม่มีแถวใหม่หลังถูกปฏิเสธ", $countAttachmentRows() === $countBefore10);

    // ---- 11. ค่าเริ่มต้นของ $skipUploadedFileCheck ต้องตรวจ is_uploaded_file() เสมอ ----
    $countBeforeDefault = $countAttachmentRows();
    $defaultCheckPath = makeTestFile($tmpDir, 'f', $validPdfContent);
    $fileArrDefault = [
        'name' => 'default_check.pdf', 'type' => 'application/pdf',
        'tmp_name' => $defaultCheckPath, 'error' => UPLOAD_ERR_OK, 'size' => strlen($validPdfContent),
    ];
    $threwDefault = false;
    try {
        attachFile($entityTypeA, $entityIdA, $fileArrDefault, $uploaderId);
    } catch (RuntimeException $e) {
        $threwDefault = true;
    }
    check("11. ไม่ส่ง \$skipUploadedFileCheck → is_uploaded_file() ปฏิเสธไฟล์ที่ไม่ได้มาจาก HTTP upload", $threwDefault === true);
    check("11. ไม่มีแถวใหม่หลังถูกปฏิเสธ", $countAttachmentRows() === $countBeforeDefault);

    // =========================================================================
    // 12. การย่อขนาดและบีบอัดรูปภาพอัตโนมัติ (GD)
    // =========================================================================
    if (extension_loaded('gd')) {
        $bigPngPath = $tmpDir . '/large_2400x1800.png';
        $im = imagecreatetruecolor(2400, 1800);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        $trans = imagecolorallocatealpha($im, 0, 0, 0, 127);
        imagefilledrectangle($im, 0, 0, 2400, 1800, $trans);
        $blue = imagecolorallocatealpha($im, 30, 100, 220, 20);
        imagefilledrectangle($im, 200, 200, 2200, 1600, $blue);
        imagepng($im, $bigPngPath, 0);
        if (is_resource($im)) { imagedestroy($im); }
        unset($im);

        $imgId = attachFile($entityTypeA, $entityIdA, [
            'name'     => 'photo_large.png',
            'type'     => 'image/png',
            'tmp_name' => $bigPngPath,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($bigPngPath),
        ], $uploaderId, true);
        $createdAttachmentIds[] = $imgId;

        $imgRow   = getAttachment($imgId);
        $imgBytes = getAttachmentContent($imgId);
        check("12. อัปโหลดรูป PNG 2400x1800 ลง BLOB สำเร็จ", $imgBytes !== null && strlen($imgBytes) > 0);
        $dims = @getimagesizefromstring($imgBytes);
        check("12. รูปถูกย่อลงเหลือ 1600x1200 (คงสัดส่วน 4:3)", $dims !== false && $dims[0] === 1600 && $dims[1] === 1200);
        check("12. size_bytes ตรงกับขนาดรูปหลังบีบอัด", (int)$imgRow['size_bytes'] === strlen($imgBytes));
        check("12. sha256 ตรงกับ hash ของรูปหลังบีบอัด", $imgRow['sha256'] === hash('sha256', $imgBytes));
    } else {
        echo "SKIP - 12. ไม่มี GD extension ในสภาพแวดล้อมนี้\n";
    }

    // =========================================================================
    // 13. Disk fallback สำหรับไฟล์เก่า (มีแถวใน attachments + ไฟล์บนดิสก์ แต่ไม่มีแถวใน attachment_blobs)
    // =========================================================================
    if (is_dir(attachmentStoragePath())) {
        $legacyBytes      = "%PDF-1.4\n% legacy disk fallback test\n%%EOF";
        $legacyStoredName = bin2hex(random_bytes(16)) . '.pdf';
        $legacyDiskPath   = attachmentStoragePath() . '/' . $legacyStoredName;
        file_put_contents($legacyDiskPath, $legacyBytes);
        $createdFilesOnDisk[] = $legacyDiskPath;

        $legacyStmt = $pdo->prepare(
            "INSERT INTO attachments
                (entity_type, entity_id, original_name, stored_name, mime_type, size_bytes, sha256, uploaded_by)
             VALUES (?, ?, 'legacy.pdf', ?, 'application/pdf', ?, ?, ?)"
        );
        $legacyStmt->execute([
            $entityTypeA,
            $entityIdA,
            $legacyStoredName,
            strlen($legacyBytes),
            hash('sha256', $legacyBytes),
            $uploaderId,
        ]);
        $legacyId = (int)$pdo->lastInsertId();
        $createdAttachmentIds[] = $legacyId;

        check("13. (เตรียมการ) แถว legacy ไม่มีใน attachment_blobs", !$hasBlobRow($legacyId));
        check("13. getAttachmentContent(legacyId) fallback อ่านจากดิสก์ได้ตรงทุก byte", getAttachmentContent($legacyId) === $legacyBytes);
    }

    // =========================================================================
    // 14. Logo helpers: saveSystemLogo(), getSystemLogoMeta(), resetSystemLogo()
    // =========================================================================
    if (extension_loaded('gd')) {
        $logoSrc1 = $tmpDir . '/logo_800x600.jpg';
        $lim1 = imagecreatetruecolor(800, 600);
        $red  = imagecolorallocate($lim1, 200, 40, 40);
        imagefilledrectangle($lim1, 0, 0, 800, 600, $red);
        imagejpeg($lim1, $logoSrc1, 90);
        if (is_resource($lim1)) { imagedestroy($lim1); }
        unset($lim1);

        $logoId1 = saveSystemLogo([
            'name'     => 'hospital_logo.jpg',
            'type'     => 'image/jpeg',
            'tmp_name' => $logoSrc1,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($logoSrc1),
        ], $adminUserId, true);
        $createdAttachmentIds[] = $logoId1;

        $meta1 = getSystemLogoMeta();
        check("14. saveSystemLogo() สร้างแถวและ getSystemLogoMeta() คืน id ที่ถูกต้อง", $meta1 !== null && (int)$meta1['id'] === $logoId1);
        check("14. โลโก้ถูกแปลงเป็น image/png", $meta1['mime_type'] === 'image/png');
        $logoBytes1 = getAttachmentContent($logoId1);
        $logoDims1  = $logoBytes1 !== null ? @getimagesizefromstring($logoBytes1) : false;
        check("14. โลโก้ 800x600 ถูกย่อเป็น 512x384", $logoDims1 !== false && $logoDims1[0] === 512 && $logoDims1[1] === 384);
        check("14. sha256 ใน getSystemLogoMeta() ตรงกับเนื้อไฟล์โลโก้", $meta1['sha256'] === hash('sha256', $logoBytes1));

        // อัปโหลดโลโก้อันที่ 2 → อันแรกต้องถูก soft-delete
        $logoSrc2 = $tmpDir . '/logo_200x200.png';
        $lim2 = imagecreatetruecolor(200, 200);
        $green = imagecolorallocate($lim2, 20, 160, 80);
        imagefilledrectangle($lim2, 0, 0, 200, 200, $green);
        imagepng($lim2, $logoSrc2, 6);
        if (is_resource($lim2)) { imagedestroy($lim2); }
        unset($lim2);

        $logoId2 = saveSystemLogo([
            'name'     => 'hospital_logo_v2.png',
            'type'     => 'image/png',
            'tmp_name' => $logoSrc2,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($logoSrc2),
        ], $adminUserId, true);
        $createdAttachmentIds[] = $logoId2;

        $meta2 = getSystemLogoMeta();
        $oldLogoRow = getAttachment($logoId1);
        check("14. อัปโหลดโลโก้ใหม่ → getSystemLogoMeta() ชี้ไปที่อันใหม่", $meta2 !== null && (int)$meta2['id'] === $logoId2);
        check("14. โลโก้เดิมถูก soft-delete อัตโนมัติ", !empty($oldLogoRow['deleted_at']));

        // resetSystemLogo()
        resetSystemLogo();
        check("14. resetSystemLogo() ทำให้ getSystemLogoMeta() คืน null", getSystemLogoMeta() === null);
    } else {
        echo "SKIP - 14. ไม่มี GD extension สำหรับสร้างรูปโลโก้ทดสอบ\n";
    }

    // =========================================================================
    // 15. canDownloadAttachment() ทดสอบตรรกะสิทธิ์
    // =========================================================================
    $row9Fresh = getAttachment($id9);
    check("สิทธิ์ 1. ผู้อัปโหลดเอง ผ่านการตรวจสิทธิ์", canDownloadAttachment($row9Fresh, $uploaderId) === true);
    check("สิทธิ์ 2. ผู้ใช้อื่นที่ไม่มี system.settings.manage ไม่ผ่าน", canDownloadAttachment($row9Fresh, $otherUserId) === false);
    check("สิทธิ์ 3. ผู้ใช้ที่มี system.settings.manage ผ่าน", canDownloadAttachment($row9Fresh, $adminUserId) === true);

    removeAttachment($id9, $uploaderId);
    $row9Deleted = getAttachment($id9);
    check("สิทธิ์ 4. (เตรียมการ) แถวถูก soft delete แล้วจริง", !empty($row9Deleted['deleted_at']));
    check("สิทธิ์ 4. ไฟล์ที่ถูก soft delete แล้ว ไม่ผ่านแม้เป็นผู้อัปโหลดเอง", canDownloadAttachment($row9Deleted, $uploaderId) === false);

    echo "ALL PASS\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
    echo "หยุดที่: {$e->getMessage()}\n";
} finally {
    foreach ($createdFilesOnDisk as $f) {
        if (is_file($f)) { @unlink($f); }
    }
    if (is_dir($tmpDir)) {
        foreach (glob($tmpDir . '/*') as $f) { @unlink($f); }
        @rmdir($tmpDir);
    }
    if ($createdAttachmentIds) {
        $in = implode(',', array_fill(0, count($createdAttachmentIds), '?'));
        $pdo->prepare("DELETE FROM attachments WHERE id IN ({$in})")->execute($createdAttachmentIds);
    }
    if ($savedActiveLogoIds) {
        $in = implode(',', array_fill(0, count($savedActiveLogoIds), '?'));
        $pdo->prepare("UPDATE attachments SET deleted_at = NULL WHERE id IN ({$in})")->execute($savedActiveLogoIds);
    }
    if ($createdUserIds) {
        $in = implode(',', array_fill(0, count($createdUserIds), '?'));
        $pdo->prepare("DELETE FROM user_roles WHERE user_id IN ({$in})")->execute($createdUserIds);
        $pdo->prepare("DELETE FROM users WHERE id IN ({$in})")->execute($createdUserIds);
    }
}

exit(!empty($anyFail) ? 1 : 0);
