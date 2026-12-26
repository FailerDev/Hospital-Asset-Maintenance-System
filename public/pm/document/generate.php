<?php
// public/pm/document/generate.php — endpoint กลางสำหรับออกเอกสารจากแม่แบบ (F02 Task 3, แผน
// สุดท้ายของ F02)
//
// ไฟล์นี้อยู่ลึกสามชั้นจาก root โปรเจกต์ (public/pm/document/) จึงต้องนับจำนวน ../ ให้ถูก
// เมื่อ require ไฟล์ฝั่ง src/ — document -> pm -> public -> root คือสามชั้นพอดี (เหมือน
// public/pm/document/form.php ของ F01 Task 4)
//
// *** ไม่มี nav_items ชี้มาไฟล์นี้ (ปลายทางจากปุ่ม "พิมพ์เอกสาร" ในหน้าจอต้นทาง 4 หน้าเท่านั้น
// ไม่ใช่เมนูที่ผู้ใช้เปิดตรง ๆ) — แต่ยังต้องมีแถวใน page_permissions (document.generate) มิฉะนั้น
// checkPageAccess() ใน src/init.php จะปฏิเสธการเข้าถึงทันที ***
//
// *** รับเฉพาะ POST เท่านั้น — ไม่มีโหมดแสดงผล GET ของตัวเอง (ปุ่มพิมพ์ในหน้าจอต้นทางยิง POST
// ตรงมาที่นี่ สำเร็จแล้ว redirect ต่อไปที่ print.php?id=N เสมอ — PRG pattern) ***
$pageTitle = 'ออกเอกสาร';
require __DIR__ . '/../../../src/init.php';

requirePermission('document.generate');

require_once __DIR__ . '/../../../src/modules/documents/renderer.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/**
 * การ์ดข้อความ error พร้อมปุ่ม "กลับไปหน้าเดิม" — ใช้ซ้ำได้ทุกจุดที่ไฟล์นี้ต้องจบด้วย error
 * $backHref ต้องผ่านการตรวจสอบมาก่อนแล้วเสมอ (ดูหมายเหตุเรื่อง open redirect ด้านล่าง)
 */
function renderGenerateError(string $title, string $message, string $backHref): void
{
    include __DIR__ . '/../../../src/header.php';
    ?>
    <div class="space-y-5 max-w-2xl mx-auto">
        <?php echo renderBreadcrumb([
            ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
            ['label' => 'ออกเอกสาร'],
        ]); ?>

        <section class="fl-box">
            <div class="fl-box-body">
                <div class="fl-empty">
                    <i class="fa-solid fa-circle-exclamation text-3xl mb-3" style="color: var(--danger-soft-ink);"></i>
                    <p class="font-semibold fl-t-strong text-base pm-th"><?php echo h($title); ?></p>
                    <p class="text-sm fl-t-sub mt-1 pm-th"><?php echo h($message); ?></p>
                    <div class="mt-5">
                        <a href="<?php echo h($backHref); ?>" class="cc-btn cc-btn-ghost">
                            <i class="fa-solid fa-arrow-left"></i> กลับไปหน้าเดิม
                        </a>
                    </div>
                </div>
            </div>
        </section>
    </div>
    <?php
    include __DIR__ . '/../../../src/footer.php';
}

// -----------------------------------------------------------------------------------------------
// return_url: ใช้เป็น href ของปุ่ม "กลับไปหน้าเดิม" ในหน้า error ที่ render เองเท่านั้น — ห้ามใช้
// เป็นปลายทาง header('Location:') อัตโนมัติเด็ดขาด (กัน open redirect)
// -----------------------------------------------------------------------------------------------
$returnUrlRaw = (string)($_POST['return_url'] ?? '');
$homePrefix   = publicUrl('');
$isSafeReturn = (strpos($returnUrlRaw, $homePrefix) === 0)
    && !str_starts_with($returnUrlRaw, '//')
    && strpos($returnUrlRaw, '\\') === false
    && strpos($returnUrlRaw, "\n") === false
    && strpos($returnUrlRaw, "\r") === false;
$returnUrl    = $isSafeReturn ? $returnUrlRaw : publicUrl('pm/index');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    renderGenerateError('วิธีการร้องขอไม่ถูกต้อง', 'หน้านี้รองรับเฉพาะการส่งข้อมูลแบบ POST เท่านั้น', $returnUrl);
    exit;
}

if (!verifyCsrfToken()) {
    http_response_code(400);
    renderGenerateError('ไม่สามารถออกเอกสารได้', 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง', $returnUrl);
    exit;
}

$templateCode = trim((string)($_POST['template_code'] ?? ''));
$sourceType   = trim((string)($_POST['source_type'] ?? ''));
$sourceId     = (int)($_POST['source_id'] ?? 0);
$userId       = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;

if (!canAccessDocumentSource($sourceType, $userId)) {
    http_response_code(403);
    renderGenerateError('ไม่มีสิทธิ์ออกเอกสารประเภทนี้', 'คุณไม่มีสิทธิ์เข้าถึงข้อมูลต้นทางของเอกสารประเภทนี้', $returnUrl);
    exit;
}

$error = null;
$newId = null;

try {
    $newId = generateDocument($templateCode, $sourceType, $sourceId, $userId);
} catch (PDOException $e) {
    error_log('generate.php: ' . $e->getMessage());
    $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
} catch (InvalidArgumentException | RuntimeException $e) {
    $error = $e->getMessage();
} catch (Throwable $e) {
    error_log('generate.php: ' . $e->getMessage());
    $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
}

if ($error === null && $newId !== null) {
    header('Location: ' . publicUrl('pm/document/print?id=' . $newId));
    exit;
}

http_response_code(422);
renderGenerateError('ออกเอกสารไม่สำเร็จ', (string)$error, $returnUrl);
