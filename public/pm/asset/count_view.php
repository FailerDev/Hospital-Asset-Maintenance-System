<?php
// public/pm/asset/count_view.php — ดูผลตรวจนับครุภัณฑ์ที่ปิดรอบ (finalized) แล้ว (C02 Task 3)
//
// ไฟล์นี้อยู่ลึกสามชั้นจาก root โปรเจกต์ (public/pm/asset/) จึงต้องนับจำนวน ../ ให้ถูก
// เมื่อ require ไฟล์ฝั่ง src/ — asset -> pm -> public -> root คือสามชั้นพอดี
// (โครงสร้างเดียวกับ public/pm/inventory/count_view.php ของ B04 — หน้าแสดงผลอย่างเดียว
// ไม่มีฟอร์มแก้ไข รอบที่ปิดแล้วแก้ไม่ได้อีก)
//
// *** ไม่มีฟอร์มแก้ไขในหน้านี้ *** รอบที่ finalized แล้วห้ามแก้ (recordAssetCountResult() ปฏิเสธเอง
// อยู่แล้วถ้ารอบไม่ใช่ draft) หน้านี้จึงแค่อ่านและแสดงผล — รอบที่ยัง draft ให้ไปกรอกที่ count.php
//
// *** ย้ำอีกครั้ง (ดูคอมเมนต์หัวไฟล์ src/modules/assets/counts.php): ตารางเปรียบเทียบด้านล่างคือ
// รายงานสถานภาพ (audit finding) เท่านั้น ไม่มีการปรับยอด/แก้ทะเบียนครุภัณฑ์จริงใด ๆ จากผลตรวจนับนี้
$pageTitle = 'ผลตรวจนับครุภัณฑ์';
require __DIR__ . '/../../../src/init.php';

// สิทธิ์ระดับหน้า — กันซ้ำอีกชั้นนอกเหนือจาก checkPageAccess() ใน src/init.php (ซึ่งอ่านจาก
// page_permissions โดยใช้ currentPageKey() = "pm/asset/count_view.php" อยู่แล้ว)
requirePermission('asset.asset.view');

require_once __DIR__ . '/../../../src/modules/assets/counts.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

// ป้ายไทยของ found_status — เหมือนกับที่ใช้ในตัวเลือกของ count.php
$foundStatusLabels = [
    'found'     => 'พบตรงตามทะเบียน',
    'moved'     => 'พบแต่ย้ายที่ตั้ง',
    'not_found' => 'ไม่พบ',
    'damaged'   => 'พบแต่ชำรุด',
];

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$success = $_SESSION['pm_asset_count_view_success'] ?? null;
unset($_SESSION['pm_asset_count_view_success']);
$canCountManage = can('asset.count.manage');

// =============================================================================
// โหลดข้อมูล + ตั้ง http_response_code() ทั้งหมดที่นี่ — ก่อน include header.php เสมอ (เหมือน
// count_view.php ของ B04 ทุกประการ — ดูคอมเมนต์หัวไฟล์นั้นว่าทำไมลำดับนี้สำคัญที่สุด)
// =============================================================================
$loadError = null;
$count     = null;

if ($id > 0) {
    try {
        $count = assetCountGet($id);
    } catch (PDOException $e) {
        error_log('count_view.php: ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดรอบตรวจนับนี้ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }
}

if ($loadError === null && $count === null) {
    http_response_code(404);
}

// ชื่อหน่วยงานสำหรับแสดงผลคอลัมน์ expected_department_id — เป็นแค่ map สำหรับแสดงผลเท่านั้น
// ไม่ใช่ตรรกะสำคัญ (เหมือน fyYearBeMap ของ depreciation.php) ไม่ query ถ้าไม่มีรอบให้แสดง
$deptNameMap = [];
if ($count !== null) {
    try {
        $deptNameMap = $pdo->query("SELECT id, name FROM `departments`")->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (PDOException $e) {
        error_log('count_view.php (load departments): ' . $e->getMessage());
    }
}

// สรุปจำนวนต่อสถานะ ไว้แสดงเป็นแดชบอร์ดย่อด้านบนตาราง — คำนวณจากข้อมูลที่ assetCountGet()
// โหลดมาให้แล้วเท่านั้น ไม่ query ซ้ำ
$summaryByStatus = ['found' => 0, 'moved' => 0, 'not_found' => 0, 'damaged' => 0];
if ($count !== null) {
    foreach ($count['items'] as $item) {
        if (isset($summaryByStatus[$item['found_status']])) {
            $summaryByStatus[$item['found_status']]++;
        }
    }
}

include __DIR__ . '/../../../src/header.php';
?>
<link rel="stylesheet" href="assets/css/print.css">
<style>
    .acv-row-danger { background: var(--danger-soft-bg); }
    .acv-row-warn   { background: var(--warn-soft-bg); }
</style>

<div class="space-y-5 pm-th">
    <div class="no-print">
        <?php echo renderBreadcrumb([
            ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
            ['label' => 'ตรวจนับครุภัณฑ์ประจำปี', 'href' => publicUrl('pm/asset/count')],
            ['label' => ($count !== null && !empty($count['doc_no'])) ? $count['doc_no'] : 'ผลตรวจนับ'],
        ]); ?>
    </div>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 no-print">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ผลตรวจนับครุภัณฑ์ประจำปี</h2>
            <p class="text-sm fl-t-sub mt-0.5">เทียบทะเบียนกับสถานภาพที่ตรวจพบจริงต่อชิ้น ของรอบที่ปิดแล้ว</p>
        </div>
        <div class="flex items-center gap-2">
            <a href="<?php echo h(publicUrl('pm/asset/count')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับไปรายการตรวจนับ
            </a>
            <?php if ($count !== null && $count['status'] === 'finalized'): ?>
            <button type="button" onclick="window.print()" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-print"></i> พิมพ์
            </button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($success !== null): ?>
    <div class="no-print">
        <?php echo renderFlash('ok', $success); ?>
    </div>
    <?php endif; ?>

    <?php if ($loadError !== null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-circle-exclamation text-rose-500"></i>
                <p><?php echo h($loadError); ?></p>
            </div>
        </section>
    <?php elseif ($count === null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-file-circle-question"></i>
                <b>ไม่พบรอบตรวจนับตามรหัสที่ระบุ</b>
                <p>รอบนี้อาจถูกลบไปแล้วหรือรหัสไม่ถูกต้อง</p>
            </div>
        </section>
    <?php elseif ($count['status'] !== 'finalized'): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-triangle-exclamation text-amber-500"></i>
                <b>รอบตรวจนับนี้ยังเป็นสถานะร่าง</b>
                <p>หน้านี้แสดงเฉพาะรอบที่ปิดแล้วเท่านั้น</p>
                <?php if ($canCountManage): ?>
                <a href="<?php echo h(publicUrl('pm/asset/count?count_id=' . (int)$count['id'])); ?>" class="cc-btn cc-btn-primary mt-2">
                    <i class="fa-solid fa-pen"></i> ไปกรอกผลนับต่อ
                </a>
                <?php endif; ?>
            </div>
        </section>
    <?php else: ?>

        <!-- ============= หัวเอกสาร ============= -->
        <section class="fl-box">
            <div class="fl-box-head">
                <div>
                    <p class="text-xs fl-t-sub">เลขที่เอกสารตรวจนับ</p>
                    <p class="text-xl font-bold fl-t-strong pm-num"><?php echo h($count['doc_no']); ?></p>
                </div>
                <span class="fl-status fl-tone-ok">
                    <i class="fa-solid fa-lock"></i> ปิดรอบแล้ว
                </span>
            </div>
            <div class="fl-box-body">
                <dl class="fl-details">
                    <div>
                        <dt>วันที่ตรวจนับ</dt>
                        <dd class="pm-num"><?php echo h(thaiDate($count['count_date'], false)); ?></dd>
                    </div>
                    <div>
                        <dt>ปิดรอบเมื่อ</dt>
                        <dd class="pm-num"><?php echo h(thaiDate($count['finalized_at'], true)); ?></dd>
                    </div>
                    <div>
                        <dt>หมายเหตุ</dt>
                        <dd><?php echo h($count['note'] ?? '-'); ?></dd>
                    </div>
                    <div>
                        <dt>จำนวนครุภัณฑ์ทั้งหมด</dt>
                        <dd class="pm-num"><?php echo count($count['items']); ?> ชิ้น</dd>
                    </div>
                </dl>
            </div>
        </section>

        <!-- ============= สรุปจำนวนต่อสถานะ ============= -->
        <div class="fl-kpis">
            <div class="fl-kpi fl-tone-ok">
                <div class="fl-tile"><i class="fa-solid fa-circle-check"></i></div>
                <div class="fl-kpi-body">
                    <small>พบตรงตามทะเบียน</small>
                    <b><?php echo (int)$summaryByStatus['found']; ?></b>
                </div>
            </div>
            <div class="fl-kpi fl-tone-warn">
                <div class="fl-tile"><i class="fa-solid fa-truck-fast"></i></div>
                <div class="fl-kpi-body">
                    <small>พบแต่ย้ายที่ตั้ง</small>
                    <b><?php echo (int)$summaryByStatus['moved']; ?></b>
                </div>
            </div>
            <div class="fl-kpi fl-tone-bad">
                <div class="fl-tile"><i class="fa-solid fa-triangle-exclamation"></i></div>
                <div class="fl-kpi-body">
                    <small>ไม่พบ</small>
                    <b><?php echo (int)$summaryByStatus['not_found']; ?></b>
                </div>
            </div>
            <div class="fl-kpi fl-tone-bad">
                <div class="fl-tile"><i class="fa-solid fa-screwdriver-wrench"></i></div>
                <div class="fl-kpi-body">
                    <small>พบแต่ชำรุด</small>
                    <b><?php echo (int)$summaryByStatus['damaged']; ?></b>
                </div>
            </div>
        </div>

        <!-- ============= ตารางเปรียบเทียบต่อชิ้น ============= -->
        <section class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-table-list fl-t-brand"></i> รายการครุภัณฑ์ที่ตรวจนับ (<?php echo count($count['items']); ?>)</h3>
                <div class="fl-tabs no-print" id="acvStatusTabs" style="margin-bottom: 0;">
                    <button type="button" class="fl-on" data-filter="">ทั้งหมด</button>
                    <button type="button" data-filter="found">พบตรงตามทะเบียน</button>
                    <button type="button" data-filter="moved">ย้ายที่ตั้ง</button>
                    <button type="button" data-filter="not_found">ไม่พบ</button>
                    <button type="button" data-filter="damaged">ชำรุด</button>
                </div>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[1000px]">
                    <thead>
                        <tr>
                            <th>เลขครุภัณฑ์</th>
                            <th>ชื่อครุภัณฑ์</th>
                            <th>ที่ตั้งตามทะเบียน</th>
                            <th>หน่วยงานตามทะเบียน</th>
                            <th>ผู้รับผิดชอบตามทะเบียน</th>
                            <th>ที่ตั้งจริงที่พบ</th>
                            <th>หมายเหตุ</th>
                            <th>สถานภาพที่พบ</th>
                        </tr>
                    </thead>
                    <tbody id="acvRows">
                        <?php if (empty($count['items'])): ?>
                        <tr><td colspan="8" class="text-center fl-t-sub py-10">ไม่มีรายการในรอบตรวจนับนี้</td></tr>
                        <?php else: foreach ($count['items'] as $item):
                            switch ($item['found_status']) {
                                case 'not_found':
                                    $rowClass = 'acv-row-danger'; $badgeClass = 'fl-tone-bad';
                                    $badgeIcon = 'fa-triangle-exclamation'; $badgeText = $foundStatusLabels['not_found'];
                                    break;
                                case 'moved':
                                    $rowClass = 'acv-row-warn'; $badgeClass = 'fl-tone-warn';
                                    $badgeIcon = 'fa-truck-fast'; $badgeText = $foundStatusLabels['moved'];
                                    break;
                                case 'damaged':
                                    $rowClass = 'acv-row-danger'; $badgeClass = 'fl-tone-bad';
                                    $badgeIcon = 'fa-screwdriver-wrench'; $badgeText = $foundStatusLabels['damaged'];
                                    break;
                                case 'found':
                                default:
                                    $rowClass = ''; $badgeClass = 'fl-tone-ok';
                                    $badgeIcon = 'fa-circle-check'; $badgeText = $foundStatusLabels['found'] ?? 'พบตรงตามทะเบียน';
                                    break;
                            }
                            $deptName = ($item['expected_department_id'] !== null)
                                ? ($deptNameMap[$item['expected_department_id']] ?? ('รหัสหน่วยงาน #' . (int)$item['expected_department_id']))
                                : '-';
                        ?>
                        <tr class="<?php echo h($rowClass); ?>" data-status="<?php echo h($item['found_status']); ?>">
                            <td class="font-semibold fl-t-strong pm-num"><?php echo h($item['asset_code']); ?></td>
                            <td><?php echo h($item['asset_name']); ?></td>
                            <td><?php echo h($item['expected_location'] ?? '-'); ?></td>
                            <td><?php echo h($deptName); ?></td>
                            <td><?php echo h($item['expected_responsible_person'] ?? '-'); ?></td>
                            <td><?php echo h($item['actual_location'] ?? '-'); ?></td>
                            <td><?php echo h($item['note'] ?? '-'); ?></td>
                            <td>
                                <span class="fl-status <?php echo h($badgeClass); ?>">
                                    <i class="fa-solid <?php echo h($badgeIcon); ?>"></i> <?php echo h($badgeText); ?>
                                </span>
                            </td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <script>
        (function () {
            var tabs = document.querySelectorAll('#acvStatusTabs button');
            tabs.forEach(function (btn) {
                btn.addEventListener('click', function () {
                    tabs.forEach(function (b) { b.classList.remove('fl-on'); });
                    btn.classList.add('fl-on');
                    var f = btn.getAttribute('data-filter') || '';
                    document.querySelectorAll('#acvRows tr[data-status]').forEach(function (tr) {
                        tr.style.display = (f === '' || tr.getAttribute('data-status') === f) ? '' : 'none';
                    });
                });
            });
        })();
        </script>

    <?php endif; ?>
</div>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
