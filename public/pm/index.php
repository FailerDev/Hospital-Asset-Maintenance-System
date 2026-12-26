<?php
// public/pm/index.php — หน้าแรกของระบบพัสดุ (A07 Task 4)
//
// เพจนี้เป็นจุดรวมของสิ่งที่ทำไว้แล้วทั้งหมดในเฟส 0: ปีงบประมาณ, page_permissions,
// nav_items, ข้อมูลหลัก, org_signatories — ทุกตัวเลขบนหน้านี้อ่านจากฐานข้อมูลจริงเสมอ
// ไม่ hardcode เพราะการ์ดที่บอกเลขคงที่ (เช่น "13 ชนิดเอกสาร") จะโกหกทันทีที่มีคนแก้ไข
// ข้อมูลจริงในตาราง แต่การ์ดยังแสดงเลขเดิม
//
// อยู่ลึกหนึ่งชั้นจาก public/ (public/pm/) จึงนับ ../ สองชั้นไปที่ src/ — เหมือน
// public/pm/attachment.php
$pageTitle = 'หน้าแรกระบบพัสดุ';
require __DIR__ . '/../../src/init.php';

// กันซ้ำอีกชั้นนอกเหนือจาก checkPageAccess() ใน src/init.php (ซึ่งอ่านจาก page_permissions
// โดยใช้ currentPageKey() = 'pm/index.php' อยู่แล้ว) — เผื่อมีการเปลี่ยน registration ทีหลัง
requirePermission('core.index.view');

require_once __DIR__ . '/../../src/modules/shared/fiscal_year.php';
require_once __DIR__ . '/../../src/modules/shared/nav.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

// ---------------------------------------------------------------------------
// POST: สลับปีงบประมาณที่ "กำลังดู" — ไม่แตะปีปัจจุบันของระบบ (ดู fiscal_year.php)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'switch_fy') {
    if (!verifyCsrfToken()) {
        $_SESSION['pm_home_error'] = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
    } else {
        $fyId = (int)($_POST['fiscal_year_id'] ?? 0);
        if (!setViewingFiscalYear($fyId)) {
            $_SESSION['pm_home_error'] = 'ไม่พบปีงบประมาณที่เลือก';
        }
    }
    header('Location: ' . publicUrl('pm/index'));
    exit;
}

$errorMsg = $_SESSION['pm_home_error'] ?? null;
unset($_SESSION['pm_home_error']);

// ---------------------------------------------------------------------------
// บริบทปีงบประมาณ — แยก "ปีปัจจุบันของระบบ" ออกจาก "ปีที่ผู้ใช้คนนี้กำลังดู" เสมอ
// ---------------------------------------------------------------------------
$fyList      = listFiscalYears();
$currentFy   = currentFiscalYear();
$currentFyId = currentFiscalYearId();
$viewingFyId = viewingFiscalYearId();
$viewingFy   = null;
foreach ($fyList as $fy) {
    if ((int)$fy['id'] === $viewingFyId) {
        $viewingFy = $fy;
        break;
    }
}
// เตือนเฉพาะเมื่อมีปีปัจจุบันตั้งไว้จริง (currentFyId > 0) และปีที่ดูไม่ตรงกับปีนั้น
$isOtherYear = ($currentFyId > 0 && $viewingFyId !== $currentFyId);

// ---------------------------------------------------------------------------
// การ์ดสรุปสถานะความพร้อมของระบบ — อ่านจากฐานจริงทุกตัวเลข ไม่มีค่าคงที่ปนอยู่เลย
// ---------------------------------------------------------------------------
$docTypeCount     = (int)$pdo->query("SELECT COUNT(*) FROM doc_types")->fetchColumn();
$materialCatCount = (int)$pdo->query("SELECT COUNT(*) FROM material_categories")->fetchColumn();
$unitCount        = (int)$pdo->query("SELECT COUNT(*) FROM units")->fetchColumn();
$fundingCount     = (int)$pdo->query("SELECT COUNT(*) FROM funding_sources")->fetchColumn();
$emptySignatories = (int)$pdo->query(
    "SELECT COUNT(*) FROM org_signatories WHERE fullname IS NULL OR fullname = ''"
)->fetchColumn();

// ---------------------------------------------------------------------------
// ลิงก์ไปยังหน้าที่เปิดใช้งานแล้ว — อ่านจาก navTree() เท่านั้น ไม่ hardcode รายการหน้า
// navTree() กรอง is_active และสิทธิ์ให้แล้ว จึงเหลือแค่ดึงเฉพาะโหนดที่มี url (ไม่ใช่กลุ่ม)
// ---------------------------------------------------------------------------
function pmFlattenLinks(array $nodes): array
{
    $out = [];
    foreach ($nodes as $node) {
        if ($node['url'] !== null) {
            $out[] = $node;
        }
        if (!empty($node['children'])) {
            $out = array_merge($out, pmFlattenLinks($node['children']));
        }
    }
    return $out;
}
$enabledLinks = pmFlattenLinks(navTree());

$moduleLabels = [
    'core'        => 'ระบบพัสดุ',
    'inventory'   => 'คลังวัสดุ',
    'asset'       => 'ครุภัณฑ์',
    'procurement' => 'จัดซื้อจัดจ้าง',
    'contract'    => 'สัญญาและตรวจรับ',
    'document'    => 'เอกสารและรายงาน',
    'report'      => 'รายงาน',
    'settings'    => 'ตั้งค่าระบบพัสดุ',
];

include __DIR__ . '/../../src/header.php';
?>
<div class="pm-th space-y-6">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรก', 'href' => publicUrl('index')],
        ['label' => 'ระบบพัสดุ'],
    ]); ?>

    <!-- ============= ส่วนหัว: ชื่อระบบ + ปีงบประมาณปัจจุบัน + ตัวสลับปีที่ดู ============= -->
    <div class="fl-banner fl-hero">
        <div>
            <span class="fl-eyebrow">
                <i class="fa-solid fa-boxes-stacked"></i>
                <?php echo h($GLOBALS['hospitalName'] ?? ''); ?> · <?php echo h($GLOBALS['departmentName'] ?? ''); ?>
            </span>
            <h2 class="mt-2 mb-1 text-2xl font-bold tracking-tight" style="color: var(--banner-ink);">ระบบพัสดุ</h2>
            <p>ศูนย์รวมการจัดการคลังวัสดุ ครุภัณฑ์ จัดซื้อจัดจ้าง สัญญา และรายงาน</p>
            <div class="fl-hero-chips">
                <span class="fl-hero-chip">
                    <i class="fa-solid fa-calendar-check"></i>
                    ปีงบประมาณปัจจุบัน:
                    <span class="pm-num">
                        <?php echo $currentFy !== null ? h((string)$currentFy['year_be']) : 'ยังไม่ได้ตั้งค่า'; ?>
                    </span>
                </span>
            </div>
        </div>

        <form method="POST" class="flex flex-wrap items-center gap-2" onsubmit="var s=this.querySelector('select'); if(s) s.classList.add('opacity-70');">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="switch_fy">
            <label for="pmFyPicker" class="text-xs font-semibold" style="color: var(--banner-ink);">กำลังดูปีงบประมาณ</label>
            <select name="fiscal_year_id" id="pmFyPicker" onchange="this.form.submit()" class="cc-select" style="width: auto; min-width: 160px;">
                <?php foreach ($fyList as $fy): ?>
                <option value="<?php echo (int)$fy['id']; ?>" <?php echo ((int)$fy['id'] === $viewingFyId) ? 'selected' : ''; ?>>
                    ปีงบ <?php echo h((string)$fy['year_be']); ?><?php echo ((int)$fy['is_current'] === 1) ? ' (ปัจจุบัน)' : ''; ?>
                </option>
                <?php endforeach; ?>
            </select>
            <noscript><button type="submit" class="fl-hero-btn fl-solid">เปลี่ยน</button></noscript>
        </form>
    </div>

    <!-- ============= แถบเตือน: กำลังดูปีอื่นที่ไม่ใช่ปีปัจจุบันของระบบ ============= -->
    <?php if ($isOtherYear): ?>
    <div class="fl-flash fl-flash-warn" role="alert">
        <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
        <div>
            <p class="font-semibold">
                กำลังดูข้อมูลปีงบประมาณ <span class="pm-num"><?php echo $viewingFy !== null ? h((string)$viewingFy['year_be']) : '-'; ?></span>
                ซึ่งไม่ใช่ปีปัจจุบันของระบบ
                (<span class="pm-num"><?php echo h((string)$currentFy['year_be']); ?></span>)
            </p>
            <p class="text-sm mt-0.5">ข้อมูลที่บันทึกใหม่ในระหว่างนี้จะยังคงอ้างอิงปีงบประมาณปัจจุบันของระบบตามปกติ
                หน้านี้เพียงเปลี่ยนมุมมองการแสดงผลของคุณเท่านั้น</p>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($errorMsg !== null): ?>
        <?php echo renderFlash('bad', $errorMsg); ?>
    <?php endif; ?>

    <!-- ============= การ์ดสรุปสถานะความพร้อมของระบบ (อ่านจากฐานจริง) ============= -->
    <div>
        <h3 class="text-base font-bold fl-t-strong mb-3">สถานะความพร้อมของระบบ</h3>
        <div class="fl-kpis">
            <div class="fl-kpi fl-tone-brand">
                <div class="fl-tile"><i class="fa-solid fa-file-shield"></i></div>
                <div class="fl-kpi-body">
                    <small>ชนิดเอกสารที่ตั้งค่าแล้ว</small>
                    <b class="pm-num"><?php echo number_format($docTypeCount); ?></b>
                    <em>ชนิดเอกสาร</em>
                </div>
            </div>
            <div class="fl-kpi fl-tone-info">
                <div class="fl-tile"><i class="fa-solid fa-boxes-stacked"></i></div>
                <div class="fl-kpi-body">
                    <small>หมวดวัสดุ</small>
                    <b class="pm-num"><?php echo number_format($materialCatCount); ?></b>
                    <em>หมวดหมู่</em>
                </div>
            </div>
            <div class="fl-kpi fl-tone-ok">
                <div class="fl-tile"><i class="fa-solid fa-ruler"></i></div>
                <div class="fl-kpi-body">
                    <small>หน่วยนับ / แหล่งเงิน</small>
                    <b class="pm-num"><?php echo number_format($unitCount); ?></b>
                    <em>หน่วยนับ (<span class="pm-num"><?php echo number_format($fundingCount); ?></span> แหล่งเงิน)</em>
                </div>
            </div>
            <?php if ($emptySignatories > 0 && can('system.settings.manage')): ?>
            <a href="<?php echo h(publicUrl('pm/settings/master?set=org_signatories')); ?>" class="fl-kpi fl-tone-warn">
                <div class="fl-tile"><i class="fa-solid fa-signature"></i></div>
                <div class="fl-kpi-body">
                    <small>ผู้ลงนามที่ยังไม่ได้กรอกชื่อ</small>
                    <b class="pm-num"><?php echo number_format($emptySignatories); ?></b>
                    <em class="fl-t-brand font-semibold">ไปกรอกข้อมูลผู้ลงนาม <i class="fa-solid fa-arrow-right text-[10px]"></i></em>
                </div>
            </a>
            <?php else: ?>
            <div class="fl-kpi <?php echo $emptySignatories > 0 ? 'fl-tone-warn' : 'fl-tone-ok'; ?>">
                <div class="fl-tile"><i class="fa-solid fa-signature"></i></div>
                <div class="fl-kpi-body">
                    <small>ผู้ลงนามที่ยังไม่ได้กรอกชื่อ</small>
                    <b class="pm-num"><?php echo number_format($emptySignatories); ?></b>
                    <em><?php echo $emptySignatories > 0 ? 'รอกรอกข้อมูล' : 'ครบถ้วนแล้ว'; ?></em>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- ============= ลิงก์ไปยังหน้าที่เปิดใช้งานแล้ว (จาก navTree() เท่านั้น) ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-grid-2 fl-t-brand"></i> หน้าที่ใช้งานได้ตอนนี้</h3>
            <span class="fl-status fl-tone-neutral pm-num"><?php echo count($enabledLinks); ?> หน้า</span>
        </div>
        <div class="fl-box-body">
            <?php if (empty($enabledLinks)): ?>
            <div class="fl-empty">
                <i class="fa-solid fa-circle-info"></i>
                <b>ยังไม่มีหน้าที่เข้าถึงได้</b>
                <p>ยังไม่มีหน้าใดในระบบพัสดุที่คุณมีสิทธิ์เข้าถึงในขณะนี้</p>
            </div>
            <?php else: ?>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                <?php foreach ($enabledLinks as $link):
                    $modKey = (string)$link['module'];
                    $modTh  = $moduleLabels[$modKey] ?? $modKey;
                ?>
                <a href="<?php echo h((string)$link['url']); ?>" class="fl-kpi fl-tone-brand">
                    <span class="fl-tile"><i class="<?php echo h((string)$link['icon']); ?>"></i></span>
                    <span class="fl-kpi-body">
                        <span class="text-sm font-bold fl-t-strong truncate"><?php echo h((string)$link['label_th']); ?></span>
                        <em><?php echo h($modTh); ?></em>
                    </span>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </section>

</div>

<?php include __DIR__ . '/../../src/footer.php'; ?>
