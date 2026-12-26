<?php
// public/pm/asset/detail.php — รายละเอียดครุภัณฑ์: แก้ไขข้อมูลค่าเสื่อม/แหล่งเงิน + ต้นทุนซ่อมสะสม (C04 Task 2)
//
// ไฟล์นี้อยู่ลึกสามชั้นจาก root โปรเจกต์ (public/pm/asset/) จึงต้องนับจำนวน ../ ให้ถูก
// เมื่อ require ไฟล์ฝั่ง src/ — asset -> pm -> public -> root คือสามชั้นพอดี
// (โครงสร้างเดียวกับ public/pm/asset/depreciation.php และ public/pm/asset/count.php)
//
// ตรรกะทั้งหมด (ตรวจ id หมวด/แหล่งเงินมีอยู่จริง, บล็อกแก้ไขครุภัณฑ์ที่จำหน่ายแล้ว, สรุปต้นทุน
// ซ่อมสะสมนับเฉพาะงานที่ status='ซ่อมเสร็จ') อยู่ใน updateAssetExtendedInfo()/assetRepairCostSummary()/
// assetGetFull() ที่ src/modules/assets/detail.php และ assetBookValue()/assetDepreciationHistory()
// ที่ src/modules/assets/depreciation.php (C01) — ไฟล์นี้ทำหน้าที่แสดงผลและรับ input เท่านั้น
//
// *** ต้องมี $_GET['asset_id'] เสมอ — ไม่มี asset_id (หรือ <= 0) จะ redirect ไป asset_list.php ***
// เดิมไฟล์นี้มีโหมดเลือกครุภัณฑ์ของตัวเอง (ตารางครุภัณฑ์ทั้งหมด) ซึ่งซ้ำกับ asset_list.php ที่เป็น
// ทะเบียนครุภัณฑ์หลักของระบบอยู่แล้ว — เอาออกแล้ว ให้ asset_list.php เป็นจุดเข้าเดียวแทน (มีไอคอน
// "รายละเอียดครุภัณฑ์" ต่อแถวลิงก์มาที่นี่พร้อม asset_id) เหลือแค่โหมดแสดงรายละเอียดครุภัณฑ์ชิ้นเดียว —
// ข้อมูลพื้นฐาน + ฟอร์มแก้ไขข้อมูลเพิ่มเติม (เฉพาะผู้มีสิทธิ์ asset.asset.manage และยังไม่จำหน่าย) +
// book value/ประวัติค่าเสื่อม + ต้นทุนซ่อมสะสม
//
// *** ข้อสำคัญของโครงไฟล์นี้ (บั๊กที่เกิดซ้ำมาแล้วใน B03): โหลดข้อมูลและตั้ง http_response_code()
// ทั้งหมดก่อน include header.php เท่านั้น — ถ้า include header.php ก่อนคำนวณ 404 ของโหมดที่ 2
// PHP จะส่ง HTTP 200 ออกไปให้ browser แล้วก่อนที่ http_response_code() จะถูกเรียก (เพิกเฉยการเปลี่ยน
// รหัสสถานะเงียบ ๆ หลัง body เริ่มถูกส่งออกไปแล้ว) ส่วนด้านล่าง (หลัง include header.php) มีหน้าที่
// แค่ "แสดงผล" จากตัวแปรที่คำนวณไว้แล้วเท่านั้น ***
$pageTitle = 'รายละเอียดครุภัณฑ์';
require __DIR__ . '/../../../src/init.php';

// สิทธิ์การ "ดู" — กันซ้ำอีกชั้นนอกเหนือจาก checkPageAccess() ใน src/init.php (อ่านจาก
// page_permissions โดยใช้ currentPageKey() = "pm/asset/detail.php" อยู่แล้ว) เหมือน
// depreciation.php/count.php
requirePermission('asset.asset.view');

require_once __DIR__ . '/../../../src/modules/assets/detail.php';
require_once __DIR__ . '/../../../src/modules/assets/depreciation.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

// ข้อกำหนดที่ 2 (ดูคอมเมนต์หัวไฟล์ของ depreciation.php/count.php): การซ่อนฟอร์มแก้ไขด้วย
// $canEdit ในฝั่งแสดงผลไม่ใช่การป้องกัน — ผู้ที่รู้ URL ของฟอร์มนี้ยังยิงตรงมาได้เสมอ POST handler
// ด้านล่างจึงเรียก requirePermission('asset.asset.manage') ของตัวเองแยกต่างหากอีกชั้นเสมอ
$canEdit = can('asset.asset.manage');
$userId  = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$error   = null;
$success = $_SESSION['pm_asset_detail_success'] ?? null;
unset($_SESSION['pm_asset_detail_success']);

$assetId = isset($_GET['asset_id']) ? (int)$_GET['asset_id'] : 0;

// ป้ายไทยของสถานะงานซ่อม (repairs.status ENUM 6 ค่า — ดูบริบทของแผน)
$repairStatusLabels = [
    'รอดำเนินการ'   => ['label' => 'รอดำเนินการ',   'class' => 'fl-tone-neutral', 'icon' => 'fa-circle-question'],
    'รับงานแล้ว'    => ['label' => 'รับงานแล้ว',    'class' => 'fl-tone-info',    'icon' => 'fa-hand'],
    'กำลังซ่อม'     => ['label' => 'กำลังซ่อม',     'class' => 'fl-tone-warn',    'icon' => 'fa-screwdriver-wrench'],
    'รออะไหล่'      => ['label' => 'รออะไหล่',      'class' => 'fl-tone-warn',    'icon' => 'fa-clock'],
    'ส่งต่อภายนอก'  => ['label' => 'ส่งต่อภายนอก',  'class' => 'fl-tone-warn',    'icon' => 'fa-truck-fast'],
    'ซ่อมเสร็จ'      => ['label' => 'ซ่อมเสร็จ',      'class' => 'fl-tone-ok',      'icon' => 'fa-circle-check'],
];

// ---------------------------------------------------------------------------
// ประมวลผล POST (แก้ไขข้อมูลเพิ่มเติม) — ก่อนโหลดรายละเอียดด้านล่างเสมอ
// ฟอร์มส่ง action ไปที่ detail.php?asset_id=<ชิ้นเดิม> (ดูส่วนแสดงผลด้านล่าง) จึงมั่นใจได้ว่า
// $assetId ที่คำนวณไว้ข้างบนตรงกับ asset_id ที่ฟอร์มส่งมาเสมอหลัง redirect กลับ
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken()) { // อ่านจาก $_POST เองภายใน ไม่รับพารามิเตอร์ (ดู depreciation.php/count.php)
        http_response_code(400);
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาโหลดหน้าใหม่แล้วลองอีกครั้ง';
        $assetId = (int)($_POST['asset_id'] ?? $assetId);
    } elseif ($action === 'update') {
        // ข้อกำหนดที่ 2 อีกครั้ง: การซ่อนฟอร์มด้วย $canEdit ในฝั่งแสดงผลไม่ใช่การป้องกัน —
        // requirePermission() นี้จึงต้องอยู่ในเส้นทางประมวลผล POST เองโดยตรง (เหมือน
        // depreciation.php เรียก requirePermission('asset.depreciation.run') ซ้ำอีกชั้น)
        requirePermission('asset.asset.manage');

        $postAssetId = (int)($_POST['asset_id'] ?? 0);

        try {
            updateAssetExtendedInfo($postAssetId, [
                'category_id'         => $_POST['category_id'] ?? null,
                'funding_source_id'   => $_POST['funding_source_id'] ?? null,
                'life_years'          => $_POST['life_years'] ?? 0,
                'salvage_value'       => $_POST['salvage_value'] ?? '0',
                'depreciation_method' => 'straight_line', // ค่าเดียวที่รองรับในเฟสนี้ (ดูบริบทของแผน)
                'acquisition_type'    => $_POST['acquisition_type'] ?? null,
                'brand'               => $_POST['brand'] ?? null,
                'model'               => $_POST['model'] ?? null,
                'serial_number'       => $_POST['serial_number'] ?? null,
                'warranty_expiry'     => $_POST['warranty_expiry'] ?? null,
            ], $userId);

            // สำเร็จ — PRG pattern กันการส่งฟอร์มซ้ำตอนรีเฟรชหน้า (เหมือน depreciation.php/count.php)
            $_SESSION['pm_asset_detail_success'] = 'บันทึกข้อมูลเพิ่มเติมของครุภัณฑ์เรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/asset/detail?asset_id=' . $postAssetId));
            exit;
        } catch (PDOException $e) {
            // ข้อกำหนดที่สำคัญที่สุด: PDOException สืบทอดจาก RuntimeException — ต้องดักก่อน
            // catch (InvalidArgumentException | RuntimeException) ด้านล่างเสมอ ไม่งั้นข้อความ
            // SQL ดิบจะหลุดไปแสดงผู้ใช้ผ่าน branch ถัดไปแทน — ห้ามสลับลำดับ catch เด็ดขาด
            error_log('detail.php (update): ' . $e->getMessage());
            http_response_code(500);
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
            $assetId = $postAssetId; // ยังอยู่หน้าครุภัณฑ์ชิ้นเดิมแม้บันทึกไม่สำเร็จ
        } catch (InvalidArgumentException | RuntimeException $e) {
            // ข้อความจาก updateAssetExtendedInfo() เป็นภาษาไทยที่อ่านเข้าใจได้อยู่แล้ว แสดงตรง ๆ ได้เลย
            http_response_code(400);
            $error = $e->getMessage();
            $assetId = $postAssetId;
        }
    } else {
        http_response_code(400);
        $error = 'คำสั่งไม่ถูกต้อง';
    }
}

// =============================================================================
// โหลดข้อมูลแสดงผล + ตั้ง http_response_code() ทั้งหมดที่นี่ — ก่อน include header.php เสมอ
// =============================================================================
$loadError       = null;
$asset           = null;
$bookValue       = null;
$history         = [];
$repairSummary   = null;
$categoryOptions = [];
$fundingOptions  = [];

// ไม่มี asset_id: เดิมหน้านี้มีตารางเลือกครุภัณฑ์ของตัวเอง ซึ่งซ้ำกับ asset_list.php (ซึ่งเป็น
// ทะเบียนครุภัณฑ์หลักของระบบอยู่แล้ว) — พาไปที่นั่นแทน ผู้ใช้กดไอคอน "รายละเอียดครุภัณฑ์" จากแถว
// ในหน้านั้นเพื่อเข้าโหมดที่ 2 ด้านล่างนี้แทนการเลือกจากตารางในไฟล์นี้เอง
if ($assetId <= 0) {
    header('Location: ' . publicUrl('asset_list'));
    exit;
}

try {
    $asset = assetGetFull($assetId);

    if ($asset === null) {
        http_response_code(404);
    } else {
        $bookValue       = assetBookValue($assetId);
        $history         = assetDepreciationHistory($assetId);
        $repairSummary   = assetRepairCostSummary($assetId);
        $categoryOptions = masterList('asset_categories', true);
        $fundingOptions  = masterList('funding_sources', true);
    }
} catch (PDOException $e) {
    error_log('detail.php (load): ' . $e->getMessage());
    http_response_code(500);
    $loadError = 'ไม่สามารถโหลดข้อมูลครุภัณฑ์ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
}

include __DIR__ . '/../../../src/header.php';
?>

<div class="space-y-5 pm-th">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ทะเบียนครุภัณฑ์', 'href' => publicUrl('asset_list')],
        ['label' => $asset !== null ? ($asset['asset_code'] ?: 'รายละเอียดครุภัณฑ์') : 'รายละเอียดครุภัณฑ์'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายละเอียดครุภัณฑ์</h2>
            <p class="text-sm fl-t-sub mt-0.5">ข้อมูลพื้นฐาน แก้ไขข้อมูลค่าเสื่อม/แหล่งเงิน มูลค่าตามบัญชี และต้นทุนซ่อมสะสมของครุภัณฑ์แต่ละชิ้น</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <?php if ($asset !== null && $asset['status'] !== 'จำหน่าย' && $asset['status'] !== 'ส่งซ่อม' && $canEdit): ?>
            <a href="<?php echo h(publicUrl('pm/asset/disposal?preselect=' . (int)$asset['id'])); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-box-archive"></i> ยื่นขอจำหน่าย
            </a>
            <?php endif; ?>
            <a href="<?php echo h(publicUrl('asset_list')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับไปทะเบียนครุภัณฑ์
            </a>
        </div>
    </div>

    <?php if ($success !== null): ?>
        <?php echo renderFlash('ok', $success); ?>
    <?php endif; ?>

    <?php if ($error !== null): ?>
        <?php echo renderFlash('bad', $error); ?>
    <?php endif; ?>

    <?php if ($loadError !== null): ?>
        <?php echo renderFlash('bad', $loadError); ?>

    <?php elseif ($asset === null): ?>
    <section class="fl-box">
        <div class="fl-empty">
            <i class="fa-solid fa-file-circle-question"></i>
            <b>ไม่พบครุภัณฑ์ชิ้นนี้ หรือถูกลบไปแล้ว</b>
            <a href="<?php echo h(publicUrl('asset_list')); ?>" class="cc-btn cc-btn-ghost mt-2">
                <i class="fa-solid fa-arrow-left"></i> กลับไปทะเบียนครุภัณฑ์
            </a>
        </div>
    </section>

    <?php else: ?>
    <!-- ============= 1. ข้อมูลพื้นฐาน (อ่านอย่างเดียว) ============= -->
    <?php
        $assetTitle = (!empty($asset['asset_code']) ? ($asset['asset_code'] . ' — ') : '') . $asset['name'];
        $legacyCatMeta = assetCategoryMeta($asset['category'] ?? '');
        $fv = function (string $key, $default = '') use ($asset, $error) {
            if ($error !== null && $_SERVER['REQUEST_METHOD'] === 'POST' && array_key_exists($key, $_POST)) {
                return $_POST[$key];
            }
            return $asset[$key] ?? $default;
        };
        $statusClass = 'fl-tone-ok';
        if ($asset['status'] === 'ชำรุด' || $asset['status'] === 'จำหน่าย') { $statusClass = 'fl-tone-bad'; }
        elseif ($asset['status'] === 'ส่งซ่อม') { $statusClass = 'fl-tone-warn'; }
    ?>
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-box fl-t-brand"></i> <?php echo h($assetTitle); ?></h3>
            <span class="fl-status <?php echo $statusClass; ?>"><?php echo h($asset['status']); ?></span>
        </div>
        <div class="fl-box-body">
            <dl class="fl-details">
                <div>
                    <dt>หมวด (ระบบแจ้งซ่อมเดิม)</dt>
                    <dd><?php echo h($legacyCatMeta['label']); ?></dd>
                </div>
                <div>
                    <dt>ที่ตั้ง</dt>
                    <dd><?php echo h($asset['location'] ?? '-'); ?></dd>
                </div>
                <div>
                    <dt>หน่วยงาน</dt>
                    <dd><?php echo h($asset['department_name'] ?? '-'); ?></dd>
                </div>
                <div>
                    <dt>ราคาซื้อ</dt>
                    <dd class="pm-num"><?php echo number_format((float)$asset['price'], 2); ?> บาท</dd>
                </div>
                <div>
                    <dt>วันที่รับเข้า</dt>
                    <dd class="pm-num"><?php echo h(thaiDate($asset['received_date'], false)); ?></dd>
                </div>
                <div>
                    <dt>หมวดครุภัณฑ์</dt>
                    <dd><?php echo h($asset['category_name'] ?? '— ยังไม่กำหนด —'); ?></dd>
                </div>
                <div>
                    <dt>แหล่งเงิน</dt>
                    <dd><?php echo h($asset['funding_source_name'] ?? '— ยังไม่กำหนด —'); ?></dd>
                </div>
                <div>
                    <dt>ยี่ห้อ / รุ่น / เลขเครื่อง</dt>
                    <dd>
                        <?php echo h(trim(($asset['brand'] ?? '') . ' ' . ($asset['model'] ?? '')) ?: '-'); ?>
                        <?php if (!empty($asset['serial_number'])): ?>
                            <span class="fl-t-sub">(S/N <?php echo h($asset['serial_number']); ?>)</span>
                        <?php endif; ?>
                    </dd>
                </div>
            </dl>
        </div>
    </section>

    <!-- ============= 2. ฟอร์มแก้ไขข้อมูลเพิ่มเติม ============= -->
    <?php if ($asset['status'] === 'จำหน่าย'): ?>
        <?php echo renderFlash('info', 'ครุภัณฑ์ชิ้นนี้จำหน่ายไปแล้ว แก้ไขข้อมูลค่าเสื่อม/แหล่งเงินเพิ่มไม่ได้อีก'); ?>
    <?php elseif ($canEdit): ?>
    <section class="fl-box">
        <div class="fl-box-head">
            <div>
                <h3><i class="fa-solid fa-pen-to-square fl-t-brand"></i> แก้ไขข้อมูลเพิ่มเติม</h3>
                <p class="text-xs fl-t-sub mt-0.5">คอลัมน์เหล่านี้ไม่กระทบข้อมูลเดิมของระบบแจ้งซ่อม (ชื่อ/ที่ตั้ง/ผู้รับผิดชอบยังแก้ที่หน้าทะเบียนครุภัณฑ์เดิม)</p>
            </div>
        </div>
        <div class="fl-box-body">
            <form method="POST" action="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . $assetId)); ?>" id="adetEditForm">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="asset_id" value="<?php echo (int)$assetId; ?>">

                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                    <div class="fl-field">
                        <label class="cc-label" for="adetCategoryId">หมวดครุภัณฑ์</label>
                        <select id="adetCategoryId" name="category_id" class="cc-select">
                            <option value="">— ไม่ระบุ —</option>
                            <?php foreach ($categoryOptions as $opt): ?>
                            <option value="<?php echo (int)$opt['id']; ?>" <?php echo ((int)$fv('category_id', 0) === (int)$opt['id']) ? 'selected' : ''; ?>>
                                <?php echo h($opt['name_th']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="adetFundingSourceId">แหล่งเงิน</label>
                        <select id="adetFundingSourceId" name="funding_source_id" class="cc-select">
                            <option value="">— ไม่ระบุ —</option>
                            <?php foreach ($fundingOptions as $opt): ?>
                            <option value="<?php echo (int)$opt['id']; ?>" <?php echo ((int)$fv('funding_source_id', 0) === (int)$opt['id']) ? 'selected' : ''; ?>>
                                <?php echo h($opt['name_th']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="adetLifeYears">อายุใช้งาน (ปี)</label>
                        <input type="number" id="adetLifeYears" name="life_years" min="0" max="100" step="1" class="cc-input pm-num"
                               value="<?php echo h((string)$fv('life_years', 0)); ?>">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="adetSalvageValue">ราคาซาก (บาท)</label>
                        <input type="number" id="adetSalvageValue" name="salvage_value" min="0" step="0.01" class="cc-input pm-num"
                               value="<?php echo h((string)$fv('salvage_value', '0.00')); ?>">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label">วิธีคิดค่าเสื่อม</label>
                        <input type="text" value="วิธีเส้นตรง" disabled class="cc-input">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="adetAcquisitionType">ลักษณะการได้มา</label>
                        <input type="text" id="adetAcquisitionType" name="acquisition_type" maxlength="30" class="cc-input"
                               value="<?php echo h((string)$fv('acquisition_type', '')); ?>">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="adetBrand">ยี่ห้อ</label>
                        <input type="text" id="adetBrand" name="brand" maxlength="100" class="cc-input"
                               value="<?php echo h((string)$fv('brand', '')); ?>">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="adetModel">รุ่น</label>
                        <input type="text" id="adetModel" name="model" maxlength="100" class="cc-input"
                               value="<?php echo h((string)$fv('model', '')); ?>">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="adetSerialNumber">เลขเครื่อง (Serial Number)</label>
                        <input type="text" id="adetSerialNumber" name="serial_number" maxlength="100" class="cc-input"
                               value="<?php echo h((string)$fv('serial_number', '')); ?>">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="adetWarrantyExpiry">วันหมดประกัน</label>
                        <input type="date" id="adetWarrantyExpiry" name="warranty_expiry" class="cc-input pm-num"
                               value="<?php echo h((string)$fv('warranty_expiry', '')); ?>">
                    </div>
                </div>

                <div class="flex items-center gap-3 mt-5">
                    <button type="submit" id="adetSaveBtn" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-floppy-disk"></i>
                        <span id="adetSaveLabel">บันทึกข้อมูลเพิ่มเติม</span>
                    </button>
                </div>
            </form>
        </div>
    </section>
    <?php endif; ?>

    <!-- ============= 3. มูลค่าทางบัญชีปัจจุบัน + ประวัติค่าเสื่อม ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <div>
                <h3><i class="fa-solid fa-chart-line fl-t-brand"></i> มูลค่าทางบัญชีและค่าเสื่อมราคา</h3>
                <p class="text-xs fl-t-sub mt-0.5">ประวัติค่าเสื่อมราคา (<?php echo count($history); ?> ปีงบ)</p>
            </div>
            <div class="flex flex-wrap items-center gap-4">
                <div class="text-left sm:text-right">
                    <div class="text-xs fl-t-sub">มูลค่าตามบัญชีปัจจุบัน (Book Value)</div>
                    <div class="text-lg font-bold fl-t-brand pm-num"><?php echo number_format((float)$bookValue, 2); ?> บาท</div>
                </div>
                <a href="<?php echo h(publicUrl('pm/asset/depreciation?asset_id=' . $assetId)); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                    <i class="fa-solid fa-calculator"></i> คิดค่าเสื่อมเพิ่ม
                </a>
            </div>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[720px]">
                <thead>
                    <tr>
                        <th>ปีงบประมาณ</th>
                        <th class="fl-num">มูลค่าต้นปี</th>
                        <th class="fl-num">ค่าเสื่อมปีนี้</th>
                        <th class="fl-num">มูลค่าปลายปี</th>
                        <th>คำนวณเมื่อ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($history)): ?>
                    <tr><td colspan="5" class="text-center fl-t-sub py-10">
                        ยังไม่เคยคำนวณค่าเสื่อมราคาของครุภัณฑ์ชิ้นนี้
                    </td></tr>
                    <?php else: foreach ($history as $row): ?>
                    <tr>
                        <td class="font-semibold fl-t-strong pm-num"><?php echo !empty($row['year_be']) ? ('พ.ศ. ' . (int)$row['year_be']) : ('#' . (int)$row['fiscal_year_id']); ?></td>
                        <td class="pm-num-r"><?php echo number_format((float)$row['opening_book_value'], 2); ?></td>
                        <td class="pm-num-r"><?php echo number_format((float)$row['depreciation_amount'], 2); ?></td>
                        <td class="pm-num-r font-semibold fl-t-strong"><?php echo number_format((float)$row['closing_book_value'], 2); ?></td>
                        <td class="pm-num fl-t-sub"><?php echo h(thaiDate($row['calculated_at'], true)); ?></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- ============= 4. สรุปต้นทุนซ่อมสะสม ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <div>
                <h3><i class="fa-solid fa-screwdriver-wrench fl-t-brand"></i> ต้นทุนซ่อมและอะไหล่เบิกคลังสะสม</h3>
                <p class="text-xs fl-t-sub mt-0.5">แสดงทั้งต้นทุนอะไหล่ที่ตัดจ่ายจริงจากคลังช่าง/คอมพิวเตอร์ และค่าซ่อมประมาณการ (สำหรับตัดสินใจซ่อมต่อหรือขอจำหน่าย)</p>
            </div>
        </div>
        <div class="fl-box-body">
            <div class="fl-kpis" style="margin-bottom: 0;">
                <div class="fl-kpi fl-tone-brand">
                    <div class="fl-tile"><i class="fa-solid fa-boxes-packing"></i></div>
                    <div class="fl-kpi-body">
                        <small>ต้นทุนอะไหล่เบิกคลังจริงสะสม</small>
                        <b class="pm-num"><?php echo number_format((float)($repairSummary['actual_parts_cost'] ?? 0), 2); ?></b>
                        <em>บาท (จากล็อตที่ตัดจ่ายจริง)</em>
                    </div>
                </div>
                <div class="fl-kpi fl-tone-info">
                    <div class="fl-tile"><i class="fa-solid fa-baht-sign"></i></div>
                    <div class="fl-kpi-body">
                        <small>ค่าซ่อมประมาณการ (งานที่เสร็จแล้ว)</small>
                        <b class="pm-num"><?php echo number_format((float)$repairSummary['completed_total_cost'], 2); ?></b>
                        <em>บาท</em>
                    </div>
                </div>
                <div class="fl-kpi fl-tone-ok">
                    <div class="fl-tile"><i class="fa-solid fa-circle-check"></i></div>
                    <div class="fl-kpi-body">
                        <small>จำนวนงานที่ซ่อมเสร็จแล้ว</small>
                        <b class="pm-num"><?php echo (int)$repairSummary['completed_count']; ?></b>
                        <em>งาน</em>
                    </div>
                </div>
                <div class="fl-kpi fl-tone-warn">
                    <div class="fl-tile"><i class="fa-solid fa-clock"></i></div>
                    <div class="fl-kpi-body">
                        <small>จำนวนงานที่ยังไม่เสร็จ</small>
                        <b class="pm-num"><?php echo (int)$repairSummary['pending_count']; ?></b>
                        <em>งาน</em>
                    </div>
                </div>
            </div>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[820px]">
                <thead>
                    <tr>
                        <th>รหัสงานซ่อม</th>
                        <th>อาการ/ปัญหา</th>
                        <th>สถานะ</th>
                        <th class="fl-num">ต้นทุนอะไหล่คลังจริง</th>
                        <th class="fl-num">ค่าใช้จ่ายประมาณการ</th>
                        <th>แจ้งเมื่อ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($repairSummary['repairs'])): ?>
                    <tr><td colspan="6" class="text-center fl-t-sub py-10">
                        ยังไม่มีประวัติงานซ่อมของครุภัณฑ์ชิ้นนี้
                    </td></tr>
                    <?php else: foreach ($repairSummary['repairs'] as $r):
                        $badge = $repairStatusLabels[$r['status']] ?? ['label' => $r['status'], 'class' => 'fl-tone-neutral', 'icon' => 'fa-circle'];
                        $rowPartsCost = (float)($r['actual_parts_cost'] ?? 0);
                    ?>
                    <tr>
                        <td class="font-semibold fl-t-strong pm-num">#R<?php echo str_pad((string)(int)$r['id'], 4, '0', STR_PAD_LEFT); ?></td>
                        <td><?php echo h(mb_strimwidth((string)$r['problem_description'], 0, 80, '...')); ?></td>
                        <td>
                            <span class="fl-status <?php echo $badge['class']; ?>"><i class="fa-solid <?php echo $badge['icon']; ?>"></i> <?php echo h($badge['label']); ?></span>
                        </td>
                        <td class="pm-num-r <?php echo $rowPartsCost > 0 ? 'font-semibold fl-t-brand' : 'fl-t-sub'; ?>">
                            <?php echo $rowPartsCost > 0 ? number_format($rowPartsCost, 2) : '-'; ?>
                        </td>
                        <td class="pm-num-r"><?php echo ($r['estimated_cost'] !== null && $r['estimated_cost'] !== '') ? number_format((float)$r['estimated_cost'], 2) : '-'; ?></td>
                        <td class="pm-num fl-t-sub"><?php echo h(thaiDate($r['created_at'], true)); ?></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <?php endif; ?>
</div>
<script>
var adetEditForm = document.getElementById('adetEditForm');
if (adetEditForm) {
    adetEditForm.addEventListener('submit', function () {
        var btn = document.getElementById('adetSaveBtn');
        var label = document.getElementById('adetSaveLabel');
        btn.disabled = true;
        label.textContent = 'กำลังบันทึก...';
    });
}
</script>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
