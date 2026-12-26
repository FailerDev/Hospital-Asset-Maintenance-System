<?php
// public/pm/document/print.php — แสดงผล/พิมพ์เอกสารที่ออกแล้ว (F02 Task 3, แผนสุดท้ายของ F02)
//
// *** ข้อสำคัญของโครงไฟล์นี้: โหลดข้อมูลและตั้ง http_response_code() ทั้งหมดก่อน include header.php เสมอ ***
$pageTitle = 'พิมพ์เอกสาร';
require __DIR__ . '/../../../src/init.php';

requirePermission('document.generate');

require_once __DIR__ . '/../../../src/modules/documents/renderer.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/**
 * สร้าง URL ย้อนกลับไปยังเอกสารต้นทางตาม source_type / source_id (fallback ไปหน้าแรกพัสดุ)
 */
function printSourceBackUrl(?array $doc): array
{
    if ($doc === null) {
        return ['href' => publicUrl('pm/index'), 'label' => 'กลับหน้าแรกพัสดุ'];
    }
    $sourceType = (string)($doc['source_type'] ?? '');
    $sourceId   = (int)($doc['source_id'] ?? 0);
    if ($sourceId > 0) {
        $map = [
            'procurement_request' => ['pm/procurement/request?id=' . $sourceId,   'กลับรายงานขอซื้อขอจ้าง'],
            'committee'           => ['pm/procurement/committee?id=' . $sourceId, 'กลับคำสั่งแต่งตั้งคณะกรรมการ'],
            'tor_document'        => ['pm/procurement/tor?id=' . $sourceId,       'กลับขอบเขตของงาน (TOR)'],
            'contract'            => ['pm/contract/contract?id=' . $sourceId,     'กลับหน้าสัญญา'],
        ];
        if (isset($map[$sourceType])) {
            return ['href' => publicUrl($map[$sourceType][0]), 'label' => $map[$sourceType][1]];
        }
    }
    return ['href' => publicUrl('pm/index'), 'label' => 'กลับหน้าแรกพัสดุ'];
}

// =============================================================================
// โหลดข้อมูล + ตั้ง http_response_code() ทั้งหมดที่นี่ — ก่อน include header.php เสมอ
// =============================================================================
$id        = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$doc       = null;
$forbidden = false;

if ($id > 0) {
    $doc = generatedDocumentGet($id);
    if ($doc !== null && !canAccessDocumentSource((string)$doc['source_type'])) {
        $forbidden = true;
        $doc = null;
        http_response_code(403);
    }
}

if (!$forbidden && $doc === null) {
    http_response_code(404);
}

$verifyQrUrl  = '';
$paperSizeCss = 'A4 portrait';
if ($doc !== null) {
    $verifyPath = publicUrl('pm/document/verify?id=' . (int)$doc['id'] . '&h=' . substr((string)$doc['content_hash'], 0, 16));
    $baseUrl = function_exists('detectBaseUrl') ? detectBaseUrl() : '';
    $origin = '';
    if ($baseUrl !== '') {
        $parsed = parse_url($baseUrl);
        if ($parsed && !empty($parsed['scheme']) && !empty($parsed['host'])) {
            $origin = $parsed['scheme'] . '://' . $parsed['host'] . (!empty($parsed['port']) ? ':' . $parsed['port'] : '');
        }
    }
    $verifyQrUrl = $origin . $verifyPath;
    if (($doc['paper_size'] ?? 'A4') === 'A4-landscape') {
        $paperSizeCss = 'A4 landscape';
    }
}

$backLink = printSourceBackUrl($doc);

include __DIR__ . '/../../../src/header.php';
?>
<link rel="stylesheet" href="assets/css/print.css">
<style>
    @page { size: <?php echo $paperSizeCss; ?>; margin: 12mm; }
    .doc-qr-wrap {
        display: flex;
        flex-direction: column;
        align-items: flex-end;
        gap: .35rem;
        margin-top: 1.5rem;
    }
    .doc-qr-caption {
        font-size: .72rem;
        opacity: .75;
    }
    .doc-meta-bar {
        margin-top: 1.25rem;
        padding-top: .75rem;
        border-top: 1px dashed currentColor;
        font-size: .72rem;
        opacity: .7;
        display: flex;
        flex-wrap: wrap;
        gap: .35rem 1.25rem;
    }
</style>

<div class="space-y-4">
    <div class="no-print">
        <?php echo renderBreadcrumb([
            ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
            ['label' => 'พิมพ์เอกสาร'],
        ]); ?>
    </div>

    <?php if ($forbidden): ?>
    <section class="fl-box max-w-xl mx-auto">
        <div class="fl-box-body">
            <div class="fl-empty">
                <i class="fa-solid fa-lock text-3xl mb-3" style="color: var(--danger-soft-ink);"></i>
                <p class="font-semibold fl-t-strong pm-th">คุณไม่มีสิทธิ์เข้าถึงเอกสารฉบับนี้</p>
                <div class="mt-5">
                    <a href="<?php echo h(publicUrl('pm/index')); ?>" class="cc-btn cc-btn-ghost">
                        <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกพัสดุ
                    </a>
                </div>
            </div>
        </div>
    </section>
    <?php elseif ($doc === null): ?>
    <section class="fl-box max-w-xl mx-auto">
        <div class="fl-box-body">
            <div class="fl-empty">
                <i class="fa-solid fa-file-circle-question text-3xl mb-3 fl-t-sub"></i>
                <p class="font-semibold fl-t-strong pm-th">ไม่พบเอกสารที่ออกแล้วฉบับนี้ หรือถูกลบไปแล้ว</p>
                <div class="mt-5">
                    <a href="<?php echo h(publicUrl('pm/index')); ?>" class="cc-btn cc-btn-ghost">
                        <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกพัสดุ
                    </a>
                </div>
            </div>
        </div>
    </section>
    <?php else: ?>

    <!-- ============= แถบเครื่องมือ — ซ่อนตอนพิมพ์ ============= -->
    <div class="print-toolbar no-print rounded-xl border fl-bd">
        <div class="flex items-center gap-2 text-sm fl-t-strong font-medium pm-th">
            <i class="fa-solid fa-file-lines fl-t-brand"></i>
            <span><?php echo h((string)($doc['template_name'] ?? '-')); ?></span>
        </div>
        <div class="flex items-center gap-2">
            <a href="<?php echo h($backLink['href']); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                <i class="fa-solid fa-arrow-left"></i> <?php echo h($backLink['label']); ?>
            </a>
            <button type="button" onclick="window.print()" class="cc-btn cc-btn-primary cc-btn-sm">
                <i class="fa-solid fa-print"></i> พิมพ์เอกสาร
            </button>
        </div>
    </div>

    <!-- ============= เนื้อหาเอกสารที่ render แล้ว (snapshot ตายตัว — sanitize defense-in-depth) ============= -->
    <div class="print-page">
        <?php echo sanitizeTemplateHtml((string)$doc['body_html']); ?>

        <!-- QR โค้ด — อยู่นอก .no-print เสมอ เพราะต้องสแกนจากกระดาษที่พิมพ์แล้วได้จริง -->
        <div class="doc-qr-wrap print-avoid-break">
            <div id="tplQrCode"></div>
            <span class="doc-qr-caption">สแกนเพื่อตรวจสอบความถูกต้องของเอกสาร</span>
        </div>

        <!-- แถบ metadata ท้ายเอกสาร -->
        <div class="doc-meta-bar print-avoid-break">
            <span>แม่แบบ: <?php echo h((string)($doc['template_name'] ?? '-')) . ' (เวอร์ชัน ' . (int)$doc['template_version'] . ')'; ?></span>
            <span>ผู้พิมพ์: <?php echo h((string)($doc['generated_by_name'] ?? 'ไม่ทราบผู้พิมพ์')); ?></span>
            <span>วันเวลาที่พิมพ์: <?php echo h(thaiDate($doc['generated_at'])); ?></span>
            <span>รหัสอ้างอิง: <?php echo h(mb_substr((string)$doc['content_hash'], 0, 12) . '...'); ?></span>
        </div>
    </div>

    <script src="assets/js/qrcode/qrcode.min.js"></script>
    <script>
        new QRCode(document.getElementById('tplQrCode'), {
            text: <?php echo json_encode($verifyQrUrl, JSON_UNESCAPED_SLASHES); ?>,
            width: 96,
            height: 96
        });
    </script>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/../../../src/footer.php'; ?>
