<?php
// public/pm/document/verify.php — ตรวจสอบเอกสารด้วย QR (F03 Task 2, แผนสุดท้ายของระบบแม่แบบเอกสาร)
//
// ปลายทางจาก QR โค้ดมุมล่างของเอกสารที่พิมพ์แล้ว (print.php ของ F02) — ไม่มี nav_items ชี้มา,
// is_public=1 ใน page_permissions (ล็อกอินอย่างเดียวพอ ไม่ต้องมีสิทธิ์เฉพาะ) เพราะจุดประสงค์คือให้
// ผู้ใช้ที่ล็อกอินคนไหนก็ได้ตรวจสอบความถูกต้องของเอกสารกระดาษที่ถืออยู่ได้ ตามสเปกหัวข้อ 11.4
$pageTitle = 'ตรวจสอบเอกสาร';
require __DIR__ . '/../../../src/init.php';

require_once __DIR__ . '/../../../src/modules/documents/renderer.php';
require_once __DIR__ . '/../../../src/modules/shared/approval.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/**
 * ป้ายชื่อ source_type ภาษาไทยสำหรับแสดงผล — รายการปิดตายตัว (มีแค่ 4 ประเภทตามที่ระบบรองรับ)
 */
function verifySourceTypeLabel(string $sourceType): string
{
    $labels = [
        'procurement_request' => 'รายงานขอซื้อขอจ้าง',
        'committee'           => 'คำสั่งแต่งตั้งคณะกรรมการ',
        'tor_document'        => 'ขอบเขตของงาน (TOR)',
        'contract'            => 'สัญญา',
    ];

    return $labels[$sourceType] ?? $sourceType;
}

// =============================================================================
// โหลดข้อมูล + ตั้ง http_response_code() ทั้งหมดที่นี่ — ก่อน include header.php เสมอ
// =============================================================================
$id        = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$hashToken = trim((string)($_GET['h'] ?? ''));
$doc       = null;

if ($id > 0) {
    $candidate = generatedDocumentGet($id);
    if ($candidate !== null) {
        $expectedToken = substr((string)$candidate['content_hash'], 0, 16);
        $hasValidToken = ($hashToken !== '' && hash_equals($expectedToken, $hashToken));
        // ป้องกัน sequential ID enumeration: ผู้ใช้ทั่วไปต้องสแกน QR ที่มีรหัสตรวจสอบ h ตรงกันเท่านั้น
        // (ผู้มีสิทธิ์ document.generate ยังตรวจสอบได้ทั้งแบบมีและไม่มี h)
        if ($hasValidToken || can('document.generate')) {
            $doc = $candidate;
        }
    }
}

if ($doc === null) {
    http_response_code(404);
}

$sourceDocNo = null;
$approvals   = [];
$hashMatches = false;

if ($doc !== null) {
    $sourceDocNo = sourceRecordDocNo((string)$doc['source_type'], (int)$doc['source_id']);
    $approvals   = approvalTrail((string)$doc['source_type'], (int)$doc['source_id']);
    $hashMatches = hash_equals((string)$doc['content_hash'], hash('sha256', (string)$doc['body_html']));
}

include __DIR__ . '/../../../src/header.php';
?>

<div class="max-w-2xl mx-auto space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ตรวจสอบเอกสาร'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div class="flex items-center gap-3">
            <span class="w-10 h-10 rounded-xl inline-flex items-center justify-center shrink-0" style="background: var(--t-brand); color: var(--k-brand);">
                <i class="fa-solid fa-shield-halved text-lg"></i>
            </span>
            <div>
                <h2 class="text-xl font-semibold fl-t-strong tracking-tight">ตรวจสอบความถูกต้องของเอกสาร</h2>
                <p class="text-sm fl-t-sub mt-0.5 pm-th">ยืนยันความแท้จริงและตรวจสอบรหัสอ้างอิง (SHA-256) ของเอกสารที่ออกโดยระบบ</p>
            </div>
        </div>
        <a href="<?php echo h(publicUrl('pm/index')); ?>" class="cc-btn cc-btn-ghost shrink-0">
            <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกพัสดุ
        </a>
    </div>

    <?php if ($doc === null): ?>
    <section class="fl-box">
        <div class="fl-box-body">
            <div class="fl-empty">
                <i class="fa-solid fa-file-circle-question text-3xl mb-3 fl-t-sub"></i>
                <p class="font-semibold fl-t-strong pm-th">ไม่พบเอกสารที่ต้องการตรวจสอบ</p>
                <p class="text-sm fl-t-sub mt-1 pm-th">ไม่พบข้อมูลเอกสารในระบบ หรือรหัสตรวจสอบอ้างอิงไม่ถูกต้อง</p>
                <div class="mt-5">
                    <a href="<?php echo h(publicUrl('pm/index')); ?>" class="cc-btn cc-btn-ghost">
                        <i class="fa-solid fa-house"></i> กลับหน้าแรกพัสดุ
                    </a>
                </div>
            </div>
        </div>
    </section>
    <?php else: ?>

    <!-- แถบสถานะผลการตรวจสอบด้านบนสุด -->
    <?php if ($hashMatches): ?>
        <?php echo renderFlash('ok', 'เอกสารฉบับนี้ถูกต้อง — เนื้อหาตรงกับรหัสตรวจสอบ (SHA-256) ที่บันทึกไว้ในระบบ'); ?>
    <?php else: ?>
        <?php echo renderFlash('bad', 'คำเตือน: เอกสารฉบับนี้ไม่ตรงกับรหัสตรวจสอบ (SHA-256) ที่บันทึกไว้ในระบบ'); ?>
    <?php endif; ?>

    <!-- ข้อมูลเอกสาร -->
    <section class="fl-box">
        <div class="fl-box-head flex items-center justify-between gap-3">
            <h3 class="text-base font-semibold fl-t-strong">ข้อมูลเอกสารที่ตรวจสอบ</h3>
            <?php if ($hashMatches): ?>
                <span class="fl-status fl-tone-ok"><i class="fa-solid fa-circle-check"></i> ตรงกับที่บันทึกไว้</span>
            <?php else: ?>
                <span class="fl-status fl-tone-bad"><i class="fa-solid fa-triangle-exclamation"></i> ไม่ตรงกับที่บันทึกไว้</span>
            <?php endif; ?>
        </div>
        <div class="fl-box-body">
            <dl class="fl-details">
                <dt>ประเภทเอกสาร</dt>
                <dd class="pm-th"><?php echo h(verifySourceTypeLabel((string)$doc['source_type'])); ?></dd>

                <dt>เลขที่เอกสาร</dt>
                <dd class="pm-num"><?php echo h($sourceDocNo ?? '-'); ?></dd>

                <dt>แม่แบบที่ใช้พิมพ์</dt>
                <dd class="pm-th"><?php echo h((string)($doc['template_name'] ?? '-')) . ' (เวอร์ชัน ' . (int)$doc['template_version'] . ')'; ?></dd>

                <dt>พิมพ์โดย</dt>
                <dd class="pm-th"><?php echo h((string)($doc['generated_by_name'] ?? 'ไม่ทราบผู้พิมพ์')); ?></dd>

                <dt>วันเวลาที่พิมพ์</dt>
                <dd class="pm-num"><?php echo h(thaiDate($doc['generated_at'])); ?></dd>

                <dt>รหัสตรวจสอบ (SHA-256)</dt>
                <dd class="font-mono text-xs break-all"><?php echo h((string)$doc['content_hash']); ?></dd>
            </dl>
        </div>
    </section>

    <!-- ประวัติการอนุมัติ -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3 class="text-base font-semibold fl-t-strong">ประวัติการอนุมัติ</h3>
        </div>
        <div class="fl-box-body">
            <?php if (empty($approvals)): ?>
            <p class="text-sm fl-t-sub pm-th">
                <?php echo $doc['source_type'] === 'procurement_request'
                    ? 'ยังไม่มีการพิจารณาอนุมัติสำหรับรายงานขอซื้อขอจ้างฉบับนี้'
                    : 'เอกสารประเภทนี้ไม่มีขั้นตอนอนุมัติแยกในระบบ'; ?>
            </p>
            <?php else: ?>
            <ul class="divide-y" style="border-color: var(--border);">
                <?php foreach ($approvals as $a):
                    $isApprove = ($a['decision'] === 'approve');
                ?>
                <li class="py-2.5 flex flex-wrap items-center justify-between gap-2 text-sm">
                    <div class="flex items-center gap-2 pm-th">
                        <span class="fl-status <?php echo $isApprove ? 'fl-tone-ok' : 'fl-tone-bad'; ?>">
                            <i class="fa-solid <?php echo $isApprove ? 'fa-circle-check' : 'fa-circle-xmark'; ?>"></i>
                            <?php echo $isApprove ? 'อนุมัติ' : 'ไม่อนุมัติ'; ?>
                        </span>
                        <span class="fl-t-strong font-medium">โดย <?php echo h((string)$a['approver_name']); ?></span>
                    </div>
                    <span class="text-xs fl-t-sub pm-num"><?php echo h(thaiDate($a['decided_at'])); ?></span>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </div>
    </section>

    <?php endif; ?>
</div>
<?php include __DIR__ . '/../../../src/footer.php'; ?>
