<?php
// public/pm/asset/count_view.php — ดูผลตรวจนับครุภัณฑ์ที่ปิดรอบแล้ว + สะพานส่งต่อใบโอนย้าย (อค.) และใบแจ้งซ่อม/จำหน่ายอัตโนมัติ
// กฎเหล็ก: ห้ามใช้อักขระ Emoji เด็ดขาด ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM classes (kit.css)

$pageTitle = 'ผลตรวจนับครุภัณฑ์';
require __DIR__ . '/../../../src/init.php';

requirePermission('asset.asset.view');

require_once __DIR__ . '/../../../src/modules/assets/counts.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$foundStatusLabels = [
    'found'     => 'พบตรงตามทะเบียน',
    'moved'     => 'พบแต่ย้ายที่ตั้ง',
    'not_found' => 'ไม่พบ',
    'damaged'   => 'พบแต่ชำรุด',
];

$id      = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$success = $_SESSION['pm_asset_count_view_success'] ?? null;
unset($_SESSION['pm_asset_count_view_success']);
$canCountManage = can('asset.count.manage');
$canAssetManage = can('asset.asset.manage');
$canRepair      = can('repair.repair.create');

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

$deptNameMap = [];
if ($count !== null) {
    try {
        $deptNameMap = $pdo->query("SELECT id, name FROM `departments`")->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (PDOException $e) {
        error_log('count_view.php (load departments): ' . $e->getMessage());
    }
}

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
            <p class="text-sm fl-t-sub mt-0.5">เทียบทะเบียนกับสถานภาพที่ตรวจพบจริง พร้อมปุ่มส่งต่อใบโอนย้ายที่ตั้ง (อค.) และเปิดใบแจ้งซ่อมได้ทันที</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <?php if ($count !== null && $count['status'] === 'finalized' && $summaryByStatus['moved'] > 0 && $canAssetManage): ?>
            <a href="<?php echo h(publicUrl('pm/asset/transfer?from_count_id=' . (int)$count['id'])); ?>" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-people-carry-box"></i> สร้างใบโอนย้ายจากรายการย้ายที่ตั้ง (<?php echo (int)$summaryByStatus['moved']; ?> ชิ้น)
            </a>
            <?php endif; ?>
            <a href="<?php echo h(publicUrl('pm/asset/count')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับไปรายการตรวจนับ
            </a>
            <?php if ($count !== null && $count['status'] === 'finalized'): ?>
            <button type="button" onclick="window.print()" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-print"></i> พิมพ์รายงาน
            </button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($success !== null): ?>
    <div class="no-print"><?php echo renderFlash('ok', $success); ?></div>
    <?php endif; ?>

    <?php if ($loadError !== null): ?>
        <section class="fl-box"><div class="fl-empty"><i class="fa-solid fa-circle-exclamation"></i><p><?php echo h($loadError); ?></p></div></section>
    <?php elseif ($count === null): ?>
        <section class="fl-box"><div class="fl-empty"><i class="fa-solid fa-file-circle-question"></i><b>ไม่พบรอบตรวจนับตามรหัสที่ระบุ</b></div></section>
    <?php elseif ($count['status'] !== 'finalized'): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-triangle-exclamation"></i>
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
        <section class="fl-box">
            <div class="fl-box-head">
                <div>
                    <p class="text-xs fl-t-sub">เลขที่เอกสารตรวจนับ</p>
                    <p class="text-xl font-bold fl-t-strong pm-num"><?php echo h($count['doc_no']); ?></p>
                </div>
                <span class="fl-status fl-tone-ok"><i class="fa-solid fa-lock"></i> ปิดรอบแล้ว</span>
            </div>
            <div class="fl-box-body">
                <dl class="fl-details">
                    <div><dt>วันที่ตรวจนับ</dt><dd class="pm-num"><?php echo h(thaiDate($count['count_date'], false)); ?></dd></div>
                    <div><dt>ปิดรอบเมื่อ</dt><dd class="pm-num"><?php echo h(thaiDate($count['finalized_at'], true)); ?></dd></div>
                    <div><dt>หมายเหตุ</dt><dd><?php echo h($count['note'] ?? '-'); ?></dd></div>
                    <div><dt>จำนวนครุภัณฑ์ทั้งหมด</dt><dd class="pm-num"><?php echo count($count['items']); ?> ชิ้น</dd></div>
                </dl>
            </div>
        </section>

        <div class="fl-kpis">
            <div class="fl-kpi fl-tone-ok">
                <div class="fl-tile"><i class="fa-solid fa-circle-check"></i></div>
                <div class="fl-kpi-body"><small>พบตรงตามทะเบียน</small><b class="pm-num"><?php echo (int)$summaryByStatus['found']; ?></b></div>
            </div>
            <div class="fl-kpi fl-tone-warn">
                <div class="fl-tile"><i class="fa-solid fa-truck-fast"></i></div>
                <div class="fl-kpi-body"><small>พบแต่ย้ายที่ตั้ง</small><b class="pm-num"><?php echo (int)$summaryByStatus['moved']; ?></b></div>
            </div>
            <div class="fl-kpi fl-tone-bad">
                <div class="fl-tile"><i class="fa-solid fa-triangle-exclamation"></i></div>
                <div class="fl-kpi-body"><small>ไม่พบ</small><b class="pm-num"><?php echo (int)$summaryByStatus['not_found']; ?></b></div>
            </div>
            <div class="fl-kpi fl-tone-bad">
                <div class="fl-tile"><i class="fa-solid fa-screwdriver-wrench"></i></div>
                <div class="fl-kpi-body"><small>พบแต่ชำรุด</small><b class="pm-num"><?php echo (int)$summaryByStatus['damaged']; ?></b></div>
            </div>
        </div>

        <section class="fl-box">
            <div class="fl-box-head flex-wrap gap-2">
                <h3><i class="fa-solid fa-table-list fl-t-brand"></i> รายการครุภัณฑ์ที่ตรวจนับ (<?php echo count($count['items']); ?>)</h3>
                <div class="fl-tabs no-print" id="acvStatusTabs" style="margin-bottom:0;">
                    <button type="button" class="fl-on" data-filter="">ทั้งหมด</button>
                    <button type="button" data-filter="found">พบตรงตามทะเบียน</button>
                    <button type="button" data-filter="moved">ย้ายที่ตั้ง</button>
                    <button type="button" data-filter="not_found">ไม่พบ</button>
                    <button type="button" data-filter="damaged">ชำรุด</button>
                </div>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[1040px]">
                    <thead>
                        <tr>
                            <th>เลขครุภัณฑ์</th>
                            <th>ชื่อครุภัณฑ์</th>
                            <th>ที่ตั้ง / หน่วยงานตามทะเบียน</th>
                            <th>ที่ตั้งจริงที่พบ / หมายเหตุ</th>
                            <th>สถานภาพที่พบ</th>
                            <th class="text-right no-print">ดำเนินการต่อยอด</th>
                        </tr>
                    </thead>
                    <tbody id="acvRows">
                        <?php if (empty($count['items'])): ?>
                        <tr><td colspan="6" class="text-center fl-t-sub py-10">ไม่มีรายการในรอบตรวจนับนี้</td></tr>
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
                                default:
                                    $rowClass = ''; $badgeClass = 'fl-tone-ok';
                                    $badgeIcon = 'fa-circle-check'; $badgeText = $foundStatusLabels['found'];
                                    break;
                            }
                            $deptName = ($item['expected_department_id'] !== null)
                                ? ($deptNameMap[$item['expected_department_id']] ?? ('#' . (int)$item['expected_department_id']))
                                : '-';
                        ?>
                        <tr class="<?php echo h($rowClass); ?>" data-status="<?php echo h($item['found_status']); ?>">
                            <td class="font-semibold fl-t-strong pm-num">
                                <a href="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . (int)$item['asset_id'])); ?>" class="fl-t-brand hover:underline">
                                    <?php echo h($item['asset_code'] ?: ('#' . (int)$item['asset_id'])); ?>
                                </a>
                            </td>
                            <td><?php echo h($item['asset_name']); ?></td>
                            <td class="text-xs">
                                <div class="font-semibold"><?php echo h($deptName); ?></div>
                                <div class="fl-t-sub"><?php echo h($item['expected_location'] ?? '-'); ?> (<?php echo h($item['expected_responsible_person'] ?? '-'); ?>)</div>
                            </td>
                            <td class="text-xs">
                                <?php if (!empty($item['actual_location'])): ?><div>ที่พบจริง: <strong><?php echo h($item['actual_location']); ?></strong></div><?php endif; ?>
                                <?php if (!empty($item['note'])): ?><div class="fl-t-sub"><?php echo h($item['note']); ?></div><?php endif; ?>
                                <?php if (empty($item['actual_location']) && empty($item['note'])): ?>-<?php endif; ?>
                            </td>
                            <td>
                                <span class="fl-status <?php echo h($badgeClass); ?>">
                                    <i class="fa-solid <?php echo h($badgeIcon); ?>"></i> <?php echo h($badgeText); ?>
                                </span>
                            </td>
                            <td class="text-right whitespace-nowrap no-print">
                                <?php if ($item['found_status'] === 'moved' && $canAssetManage): ?>
                                    <a href="<?php echo h(publicUrl('pm/asset/transfer?ids=' . (int)$item['asset_id'] . '&from_count_id=' . (int)$count['id'])); ?>" class="cc-btn cc-btn-primary cc-btn-sm">
                                        <i class="fa-solid fa-people-carry-box"></i> โอนย้ายที่ตั้ง
                                    </a>
                                <?php elseif ($item['found_status'] === 'damaged'): ?>
                                    <?php if ($canRepair): ?>
                                    <a href="<?php echo h(publicUrl('repair?asset_id=' . (int)$item['asset_id'])); ?>" class="cc-btn cc-btn-primary cc-btn-sm">
                                        <i class="fa-solid fa-screwdriver-wrench"></i> เปิดใบแจ้งซ่อม
                                    </a>
                                    <?php endif; ?>
                                    <?php if ($canAssetManage): ?>
                                    <a href="<?php echo h(publicUrl('pm/asset/disposal?preselect=' . (int)$item['asset_id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                                        ขอจำหน่าย
                                    </a>
                                    <?php endif; ?>
                                <?php elseif ($item['found_status'] === 'not_found' && $canAssetManage): ?>
                                    <a href="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . (int)$item['asset_id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                                        ตรวจสมุดพก
                                    </a>
                                <?php else: ?>
                                    <span class="text-xs fl-t-sub">-</span>
                                <?php endif; ?>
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
