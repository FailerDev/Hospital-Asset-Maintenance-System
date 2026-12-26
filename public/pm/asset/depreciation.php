<?php
// public/pm/asset/depreciation.php — ค่าเสื่อมราคาครุภัณฑ์ (C01 Task 3)
//
// ไฟล์นี้อยู่ลึกสามชั้นจาก root โปรเจกต์ (public/pm/asset/) จึงต้องนับจำนวน ../ ให้ถูก
// เมื่อ require ไฟล์ฝั่ง src/ — asset -> pm -> public -> root คือสามชั้นพอดี
// (โครงสร้างเดียวกับ public/pm/inventory/ledger.php และ materials.php)
//
// ตรรกะทั้งหมด (คำนวณค่าเสื่อมเส้นตรง, บังคับลำดับปีงบภายในครุภัณฑ์ชิ้นเดียวกัน) อยู่ใน
// src/modules/assets/depreciation.php ไฟล์นี้ทำหน้าที่แสดงผลและรับ input เท่านั้น
// ไม่ควรมีตรรกะสำคัญติดอยู่ที่นี่
//
// *** ข้อสำคัญของโครงไฟล์นี้ (บั๊กที่เกิดซ้ำมาแล้วใน B03): โหลดข้อมูลและตั้ง
// http_response_code() ทั้งหมดก่อน include header.php เท่านั้น — ถ้า include header.php ก่อน
// สถานะ HTTP จะหายไปเงียบ ๆ กลายเป็น 200 เสมอ (PHP เพิกเฉยการเปลี่ยนรหัสสถานะหลัง body เริ่ม
// ถูกส่งออกไปแล้ว) ส่วนด้านล่าง (หลัง include header.php) มีหน้าที่แค่ "แสดงผล" เท่านั้น ***
//
// *** POST (คำนวณค่าเสื่อมปีงบนี้) ใช้ PRG pattern (POST-Redirect-GET) เหมือน ledger.php/count.php
// ทุกประการ — สำเร็จแล้ว redirect กลับมาที่ครุภัณฑ์ชิ้นเดียวกันทันที ไม่ต้อง confirm() ก่อน submit
// เพราะเป็นการเขียนแถวใหม่ (append-only) ไม่ใช่การลบ/แก้ไขข้อมูลเดิม (ต่างจาก ledger.php ที่
// reopen ต้อง confirm เพราะลบตัวเลขที่เคยปิดไปแล้ว) ***
$pageTitle = 'ค่าเสื่อมราคาครุภัณฑ์';
require __DIR__ . '/../../../src/init.php';

// สิทธิ์การ "ดู" — กันซ้ำอีกชั้นนอกเหนือจาก checkPageAccess() ใน src/init.php (อ่านจาก
// page_permissions โดยใช้ currentPageKey() = "pm/asset/depreciation.php" อยู่แล้ว) เหมือน
// ledger.php/materials.php
requirePermission('asset.asset.view');

require_once __DIR__ . '/../../../src/modules/assets/depreciation.php';
require_once __DIR__ . '/../../../src/modules/shared/fiscal_year.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$canRun  = can('asset.depreciation.run');
$userId  = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null; // รูปแบบเดียวกับ ledger.php
$error   = null;
$success = $_SESSION['pm_asset_dep_success'] ?? null;
unset($_SESSION['pm_asset_dep_success']);

$assetId = isset($_GET['asset_id']) ? (int)$_GET['asset_id'] : 0;

// ---------------------------------------------------------------------------
// ประมวลผล POST (คำนวณค่าเสื่อมปีงบนี้) — ก่อนโหลดรายละเอียดด้านล่างเสมอ
// ฟอร์มส่ง action ไปที่ depreciation.php?asset_id=<ชิ้นเดิม> (ดูส่วนแสดงผลด้านล่าง) จึงมั่นใจ
// ได้ว่า $assetId ที่คำนวณไว้ข้างบนตรงกับ asset_id ที่ฟอร์มส่งมาเสมอหลัง redirect กลับ
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) { // อ่านจาก $_POST เองภายใน ไม่รับพารามิเตอร์ (ดู ledger.php)
        http_response_code(400);
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาโหลดหน้าใหม่แล้วลองอีกครั้ง';
    } else {
        // ข้อกำหนดที่ 2: การซ่อนฟอร์มด้วย $canRun ในฝั่งแสดงผลไม่ใช่การป้องกัน — ผู้ที่รู้ URL
        // ของฟอร์มนี้ยังยิงตรงมาได้เสมอ requirePermission() นี้จึงต้องอยู่ในเส้นทางประมวลผล
        // POST เองโดยตรง (เหมือน ledger.php/materials.php) — requirePermission() เองจะ redirect
        // ออกไปหน้าแรกทันทีถ้าไม่มีสิทธิ์ (ไม่ผ่านมาถึงบรรทัดถัดไป)
        requirePermission('asset.depreciation.run');

        $postAssetId = (int)($_POST['asset_id'] ?? 0);
        $postFyId    = (int)($_POST['fiscal_year_id'] ?? 0);

        try {
            $depRes = calculateAssetDepreciation($postAssetId, $postFyId, $userId);
            // สำเร็จ — PRG pattern กันการส่งฟอร์มซ้ำตอนรีเฟรชหน้า (เหมือน ledger.php ทุกประการ)
            $_SESSION['pm_asset_dep_success'] = 'คำนวณค่าเสื่อมราคาเรียบร้อยแล้ว (ค่าเสื่อมปีนี้ '
                . number_format((float)$depRes['depreciation_amount'], 2) . ' บาท · มูลค่าคงเหลือ '
                . number_format((float)$depRes['closing_book_value'], 2) . ' บาท)';
            header('Location: ' . publicUrl('pm/asset/depreciation?asset_id=' . $postAssetId));
            exit;
        } catch (PDOException $e) {
            // ข้อกำหนดที่สำคัญที่สุด: PDOException สืบทอดจาก RuntimeException — ต้องดักก่อน
            // catch (InvalidArgumentException | RuntimeException) ด้านล่างเสมอ ไม่งั้นข้อความ
            // SQL ดิบจะหลุดไปแสดงผู้ใช้ผ่าน branch ถัดไปแทน — ห้ามสลับลำดับ catch เด็ดขาด
            error_log('depreciation.php: ' . $e->getMessage());
            http_response_code(500);
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
            $assetId = $postAssetId; // ยังอยู่หน้าครุภัณฑ์ชิ้นเดิมแม้คำนวณไม่สำเร็จ
        } catch (InvalidArgumentException | RuntimeException $e) {
            // ข้อความจาก calculateAssetDepreciation() เป็นภาษาไทยที่อ่านเข้าใจได้อยู่แล้ว แสดงตรง ๆ ได้เลย
            http_response_code(400);
            $error = $e->getMessage();
            $assetId = $postAssetId;
        }
    }
}

// =============================================================================
// โหลดข้อมูลแสดงผล + ตั้ง http_response_code() ทั้งหมดที่นี่ — ก่อน include header.php เสมอ
// =============================================================================
$loadError    = null;
$assetOptions = [];
$asset        = null;
$history      = [];
$bookValue    = null;
$fiscalYears  = [];

try {
    // รายการครุภัณฑ์ที่ life_years > 0 เท่านั้น (ที่ life_years = 0 ไม่มีอะไรให้คิด ไม่ต้องแสดง
    // ในลิสต์เลือกเลย — calculateAssetDepreciation() เองก็ปฏิเสธด้วย InvalidArgumentException อยู่แล้ว)
    $assetListStmt = $pdo->prepare(
        "SELECT id, asset_code, name FROM assets WHERE life_years > 0 AND deleted_at IS NULL ORDER BY asset_code"
    );
    $assetListStmt->execute();
    $assetOptions = $assetListStmt->fetchAll(PDO::FETCH_ASSOC);

    if ($assetId > 0) {
        $assetStmt = $pdo->prepare(
            "SELECT id, asset_code, name, price, life_years, salvage_value, received_date, status
             FROM assets WHERE id = ? AND deleted_at IS NULL"
        );
        $assetStmt->execute([$assetId]);
        $asset = $assetStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($asset !== null) {
            $history   = assetDepreciationHistory($assetId);
            $bookValue = assetBookValue($assetId);
        } else {
            http_response_code(404);
        }
    }

    $fiscalYears = listFiscalYears();
} catch (PDOException $e) {
    error_log('depreciation.php (load): ' . $e->getMessage());
    http_response_code(500);
    $loadError = 'ไม่สามารถโหลดข้อมูลค่าเสื่อมราคาได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
}

// ปีงบล่าสุดที่คิดค่าเสื่อมไปแล้วของครุภัณฑ์ชิ้นนี้ — ใช้บอกผู้ใช้ว่าเลือกปีงบไหนต่อได้บ้าง
// (module เองเป็นผู้บังคับกฎลำดับจริง ส่วนนี้แค่ช่วยแสดงผล ไม่ใช่การป้องกัน)
$latestFyId = null;
if (!empty($history)) {
    $latestFyId = (int)$history[count($history) - 1]['fiscal_year_id'];
}

// map fiscal_years.id -> year_be (พ.ศ.) สำหรับแสดงผล — asset_depreciation.fiscal_year_id เป็น
// FK ไปยัง fiscal_years.id เท่านั้น ไม่ใช่ปี พ.ศ. ตรง ๆ (ดู Global Constraint เรื่อง
// fiscalYearFromDate() ที่ต้องแยกให้ชัดระหว่างปี พ.ศ. กับ fiscal_years.id เสมอ)
$fyYearBeMap = array_column($fiscalYears, 'year_be', 'id');
$calculatedFyIds = [];
foreach ($history as $hRow) {
    $calculatedFyIds[(int)$hRow['fiscal_year_id']] = true;
}

include __DIR__ . '/../../../src/header.php';
?>

<div class="space-y-5 pm-th">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ค่าเสื่อมราคาครุภัณฑ์'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ค่าเสื่อมราคาครุภัณฑ์</h2>
            <p class="text-sm fl-t-sub mt-0.5">คำนวณและดูประวัติค่าเสื่อมราคาแบบเส้นตรงรายปีงบประมาณของครุภัณฑ์แต่ละชิ้น</p>
        </div>
        <div class="flex items-center gap-2">
            <?php if ($asset !== null): ?>
            <a href="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . (int)$asset['id'])); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-circle-info"></i> ดูรายละเอียดครุภัณฑ์
            </a>
            <?php endif; ?>
            <a href="<?php echo h(publicUrl('pm/index')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกพัสดุ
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
    <?php else: ?>

    <!-- ============= เลือกครุภัณฑ์ — GET ธรรมดา ไม่แก้ข้อมูลใด ๆ จึงไม่ต้องมี CSRF token ============= -->
    <style>
        .dep-filter-form { display: grid; grid-template-columns: 1fr; gap: 12px; align-items: end; }
        @media (min-width: 640px) { .dep-filter-form { grid-template-columns: 4fr 6fr 2fr; } }
    </style>
    <section class="fl-box">
        <div class="fl-box-body">
            <form method="GET" action="<?php echo h(publicUrl('pm/asset/depreciation')); ?>" class="dep-filter-form">
                <div class="fl-field">
                    <label class="cc-label" for="depAssetSearch">กรองรายชื่อครุภัณฑ์</label>
                    <input type="text" id="depAssetSearch" class="cc-input" placeholder="พิมพ์รหัสหรือชื่อครุภัณฑ์...">
                </div>
                <div class="fl-field">
                    <label class="cc-label" for="depAssetId">ครุภัณฑ์ (เฉพาะที่ตั้งอายุใช้งานไว้)</label>
                    <select id="depAssetId" name="asset_id" class="cc-select">
                        <option value="0">— เลือกครุภัณฑ์ —</option>
                        <?php foreach ($assetOptions as $opt):
                            $optLabel = (!empty($opt['asset_code']) ? ($opt['asset_code'] . ' — ') : '') . $opt['name'];
                        ?>
                        <option value="<?php echo (int)$opt['id']; ?>" <?php echo ($assetId === (int)$opt['id']) ? 'selected' : ''; ?>>
                            <?php echo h($optLabel); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <button type="submit" class="cc-btn cc-btn-primary w-full"><i class="fa-solid fa-magnifying-glass"></i> ดูข้อมูล</button>
                </div>
            </form>
        </div>
    </section>

    <script>
    (function () {
        var search = document.getElementById('depAssetSearch');
        var sel = document.getElementById('depAssetId');
        if (!search || !sel) return;
        var allOpts = Array.from(sel.options).map(function (o) {
            return { value: o.value, text: o.text, selected: o.selected };
        });
        search.addEventListener('input', function () {
            var q = search.value.trim().toLowerCase();
            var cur = sel.value;
            sel.innerHTML = '';
            allOpts.forEach(function (o) {
                if (o.value === '0' || q === '' || o.text.toLowerCase().indexOf(q) !== -1 || o.value === cur) {
                    var opt = document.createElement('option');
                    opt.value = o.value;
                    opt.textContent = o.text;
                    if (o.value === cur) opt.selected = true;
                    sel.appendChild(opt);
                }
            });
        });
    })();
    </script>

    <?php if ($assetId > 0 && $asset === null): ?>
        <?php echo renderFlash('warn', 'ไม่พบครุภัณฑ์ชิ้นนี้ หรือถูกลบไปแล้ว'); ?>
    <?php elseif ($asset !== null): ?>

    <!-- ============= ข้อมูลครุภัณฑ์ + book value ปัจจุบัน ============= -->
    <?php $assetHeaderTitle = (!empty($asset['asset_code']) ? ($asset['asset_code'] . ' — ') : '') . $asset['name']; ?>
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-box fl-t-brand"></i> <?php echo h($assetHeaderTitle); ?></h3>
            <div class="text-left sm:text-right">
                <div class="text-xs fl-t-sub">มูลค่าตามบัญชีปัจจุบัน (Book Value)</div>
                <div class="text-xl font-bold fl-t-brand pm-num"><?php echo number_format((float)$bookValue, 2); ?> บาท</div>
            </div>
        </div>
        <div class="fl-box-body">
            <dl class="fl-details">
                <div>
                    <dt>ราคาซื้อ</dt>
                    <dd class="pm-num"><?php echo number_format((float)$asset['price'], 2); ?> บาท</dd>
                </div>
                <div>
                    <dt>อายุใช้งาน</dt>
                    <dd class="pm-num"><?php echo (int)$asset['life_years']; ?> ปี</dd>
                </div>
                <div>
                    <dt>ราคาซาก</dt>
                    <dd class="pm-num"><?php echo number_format((float)$asset['salvage_value'], 2); ?> บาท</dd>
                </div>
                <div>
                    <dt>วันที่รับเข้า</dt>
                    <dd class="pm-num"><?php echo h(thaiDate($asset['received_date'], false)); ?></dd>
                </div>
            </dl>
        </div>
    </section>

    <?php if ($asset['status'] === 'จำหน่าย'): ?>
        <?php echo renderFlash('info', 'ครุภัณฑ์ชิ้นนี้จำหน่ายไปแล้ว ไม่สามารถคำนวณค่าเสื่อมราคาเพิ่มเติมได้'); ?>
    <?php elseif ($canRun): ?>
    <!-- ============= ฟอร์มคำนวณค่าเสื่อมปีงบนี้ ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-calculator fl-t-brand"></i> คำนวณค่าเสื่อมปีงบนี้</h3>
        </div>
        <div class="fl-box-body">
            <p class="text-xs fl-t-sub mb-4">
                ต้องคิดค่าเสื่อมเรียงตามลำดับปีงบของครุภัณฑ์ชิ้นนี้เท่านั้น (ปีงบที่รับเข้าก่อนเสมอ จากนั้นเรียงติดกันทีละปี)
                <?php if ($latestFyId !== null): ?>
                    — ปีงบล่าสุดที่คิดแล้วคือ พ.ศ. <strong class="pm-num fl-t-strong"><?php echo h((string)($fyYearBeMap[$latestFyId] ?? '?')); ?></strong>
                <?php endif; ?>
            </p>
            <form method="POST" id="depRunForm" action="<?php echo h(publicUrl('pm/asset/depreciation?asset_id=' . $assetId)); ?>" class="flex flex-col sm:flex-row sm:items-end gap-4">
                <?php echo csrfField(); ?>
                <input type="hidden" name="asset_id" value="<?php echo (int)$assetId; ?>">
                <div class="flex-1 sm:max-w-xs fl-field">
                    <label class="cc-label" for="depFyId">ปีงบประมาณ <span class="text-rose-500">*</span></label>
                    <select id="depFyId" name="fiscal_year_id" required class="cc-select">
                        <option value="">— เลือกปีงบ —</option>
                        <?php foreach ($fiscalYears as $fy):
                            $fyIdInt = (int)$fy['id'];
                            $alreadyDone = isset($calculatedFyIds[$fyIdInt]);
                        ?>
                        <option value="<?php echo $fyIdInt; ?>" <?php echo $alreadyDone ? 'disabled' : ''; ?>>
                            พ.ศ. <?php echo (int)$fy['year_be']; ?><?php echo $alreadyDone ? ' (คำนวณแล้ว)' : ''; ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <button type="submit" id="depRunBtn" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-calculator"></i> <span id="depRunLabel">คำนวณค่าเสื่อมปีงบนี้</span>
                    </button>
                </div>
            </form>
        </div>
    </section>
    <script>
    (function () {
        var f = document.getElementById('depRunForm');
        if (!f) return;
        f.addEventListener('submit', function (e) {
            e.preventDefault();
            pmConfirm('ยืนยันคำนวณและบันทึกค่าเสื่อมราคาสำหรับปีงบประมาณที่เลือก? (บันทึกแล้วไม่สามารถแก้ไขย้อนหลังได้)', {
                title: 'ยืนยันการคำนวณค่าเสื่อมราคา',
                confirmText: 'คำนวณและบันทึก'
            }).then(function (ok) {
                if (!ok) return;
                var btn = document.getElementById('depRunBtn');
                var label = document.getElementById('depRunLabel');
                btn.disabled = true;
                label.textContent = 'กำลังคำนวณ...';
                f.submit();
            });
        });
    })();
    </script>
    <?php endif; ?>

    <!-- ============= ตารางประวัติค่าเสื่อมราคาทุกปีงบ ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-clock-rotate-left fl-t-brand"></i> ประวัติค่าเสื่อมราคา (<?php echo count($history); ?> ปีงบ)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[760px]">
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
                    <?php else: foreach ($history as $row):
                        $rowYearBe = $fyYearBeMap[(int)$row['fiscal_year_id']] ?? null;
                    ?>
                    <tr>
                        <td class="font-semibold fl-t-strong pm-num">
                            <?php echo $rowYearBe !== null ? ('พ.ศ. ' . h((string)$rowYearBe)) : ('รหัสปีงบ #' . (int)$row['fiscal_year_id']); ?>
                        </td>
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

    <?php endif; // $asset !== null ?>

    <?php if ($assetId === 0): ?>
        <?php echo renderFlash('info', 'เลือกครุภัณฑ์จากรายการด้านบนเพื่อดูมูลค่าตามบัญชีปัจจุบันและประวัติค่าเสื่อมราคา'); ?>
    <?php endif; ?>

    <?php endif; // $loadError === null ?>
</div>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
