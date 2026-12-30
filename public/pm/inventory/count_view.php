<?php
// public/pm/inventory/count_view.php — ดูผลตรวจนับสต็อกที่ปิดรอบแล้ว (แสดงคลัง คณะกรรมการ Blind Count ชั้นวาง และสาเหตุผลต่าง)
$pageTitle = 'ผลตรวจนับสต็อก';
require __DIR__ . '/../../../src/init.php';

requirePermission('inventory.material.view');

require_once __DIR__ . '/../../../src/modules/inventory/stock_counts.php';
require_once __DIR__ . '/../../../src/modules/inventory/warehouses.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$loadError = null;
$count     = null;
$forbidden = false;

if ($id > 0) {
    try {
        $count = stockCountGet($id);
        if ($count !== null) {
            $docWhId = (int)($count['warehouse_id'] ?? 0);
            if (!canOnWarehouse('inventory.material.view', $docWhId, $userId)) {
                http_response_code(403);
                $forbidden = true;
                $count = null;
            }
        }
    } catch (PDOException $e) {
        error_log('count_view.php: ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดรอบตรวจนับนี้ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }
}

if ($loadError === null && !$forbidden && $count === null) {
    http_response_code(404);
}

$summaryShortage = 0;
$summarySurplus  = 0;
$summaryExact    = 0;
if ($count !== null) {
    foreach ($count['items'] as $item) {
        if ($item['qty_diff'] === null) {
            continue;
        }
        $diffCmp = bccomp(bcadd((string)$item['qty_diff'], '0', 3), '0', 3);
        if ($diffCmp < 0) {
            $summaryShortage++;
        } elseif ($diffCmp > 0) {
            $summarySurplus++;
        } else {
            $summaryExact++;
        }
    }
}

$whMeta = ($count !== null && !empty($count['warehouse_id'])) ? warehouseGet((int)$count['warehouse_id']) : null;

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .cntv-row-danger { background: color-mix(in srgb, var(--danger-soft-bg) 55%, transparent); }
    .cntv-row-warn   { background: color-mix(in srgb, var(--warn-soft-bg) 55%, transparent); }
    .cntv-row-danger .fl-status,
    .cntv-row-warn .fl-status { border: 1px solid color-mix(in srgb, var(--tone) 38%, transparent); }
    @media print {
        .fl-hdr, .fl-side, .no-print { display: none !important; }
        .fl-content { padding: 0 !important; }
        .fl-box { box-shadow: none !important; }
    }
</style>

<div class="pm-th space-y-6">
    <div class="no-print">
        <?php echo renderBreadcrumb([
            ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
            ['label' => 'คลังวัสดุ', 'href' => publicUrl('pm/inventory/index')],
            ['label' => 'ผลตรวจนับสต็อก'],
        ]); ?>
    </div>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 no-print">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ผลตรวจนับสต็อก</h2>
            <p class="text-sm fl-t-sub mt-0.5">รายงานเปรียบเทียบยอดระบบกับยอดนับจริงต่อล็อต พร้อมคณะกรรมการและสาเหตุผลต่าง</p>
        </div>
        <div class="flex items-center gap-2">
            <?php if (can('inventory.material.manage')): ?>
            <a href="<?php echo h(publicUrl('pm/inventory/count')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับหน้าตรวจนับสต็อก
            </a>
            <?php else: ?>
            <a href="<?php echo h(publicUrl('pm/inventory/index')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกคลังวัสดุ
            </a>
            <?php endif; ?>
            <?php if ($count !== null): ?>
            <button type="button" onclick="window.print()" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-print"></i> พิมพ์รายงาน
            </button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($forbidden): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-lock"></i>
                <b>ไม่มีสิทธิ์ดูเอกสาร</b>
                <p>คุณไม่มีสิทธิ์เข้าถึงผลตรวจนับสต็อกของคลังวัสดุนี้</p>
            </div>
        </section>
    <?php elseif ($loadError !== null): ?>
        <section class="fl-box">
            <div class="fl-empty"><i class="fa-solid fa-circle-exclamation"></i><p><?php echo h($loadError); ?></p></div>
        </section>
    <?php elseif ($count === null): ?>
        <section class="fl-box">
            <div class="fl-empty"><i class="fa-solid fa-file-circle-question"></i><p>ไม่พบรอบตรวจนับตามรหัสที่ระบุ หรืออาจถูกลบไปแล้ว</p></div>
        </section>
    <?php elseif ($count['status'] !== 'finalized'): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-triangle-exclamation"></i>
                <b>รอบตรวจนับยังไม่ปิดรอบ</b>
                <p>รอบตรวจนับนี้ยังเป็นสถานะร่าง — หน้านี้แสดงเฉพาะรอบที่ปิดแล้วเท่านั้น</p>
                <?php if (canOnWarehouse('inventory.material.manage', (int)($count['warehouse_id'] ?? 0), $userId)): ?>
                <a href="<?php echo h(publicUrl('pm/inventory/count?count_id=' . (int)$count['id'])); ?>" class="cc-btn cc-btn-primary mt-2">
                    <i class="fa-solid fa-pen"></i> ไปกรอกผลนับต่อ
                </a>
                <?php endif; ?>
            </div>
        </section>
    <?php else:
        $whLabel = ($count['warehouse_code'] ?? ($whMeta['code'] ?? 'WH-GEN'))
            . ' — ' . ($count['warehouse_name'] ?? ($whMeta['name_th'] ?? 'คลังพัสดุกลาง'));
    ?>

        <!-- ============= หัวเอกสาร ============= -->
        <section class="fl-box">
            <div class="fl-box-head flex-wrap gap-2">
                <div>
                    <p class="text-xs fl-t-sub">เลขที่เอกสารตรวจนับ</p>
                    <p class="text-2xl font-bold fl-t-strong pm-num"><?php echo h($count['doc_no']); ?></p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="fl-status fl-tone-brand">
                        <i class="<?php echo h($whMeta['icon'] ?? 'fa-solid fa-warehouse'); ?>"></i> <?php echo h($whLabel); ?>
                    </span>
                    <?php if ((int)($count['is_blind_count'] ?? 0) === 1): ?>
                    <span class="fl-status fl-tone-info">
                        <i class="fa-solid fa-eye-slash"></i> นับแบบปิดยอดระบบ (Blind Count)
                    </span>
                    <?php endif; ?>
                    <span class="fl-status fl-tone-ok">
                        <i class="fa-solid fa-lock"></i> ปิดรอบแล้ว
                    </span>
                </div>
            </div>
            <div class="fl-box-body">
                <dl class="fl-details">
                    <div>
                        <dt>คลังวัสดุ</dt>
                        <dd class="font-semibold fl-t-strong"><?php echo h($whLabel); ?></dd>
                    </div>
                    <div>
                        <dt>โซน / ชั้นวางที่กรอง</dt>
                        <dd><?php echo !empty($count['location_filter']) ? h($count['location_filter']) : 'ทุกโซนที่เลือก'; ?></dd>
                    </div>
                    <div>
                        <dt>วันที่ตรวจนับ</dt>
                        <dd><?php echo h(thaiDate($count['count_date'], false)); ?></dd>
                    </div>
                    <div>
                        <dt>ปิดรอบเมื่อ / ผู้เริ่มรอบ</dt>
                        <dd><?php echo !empty($count['finalized_at']) ? h(thaiDate($count['finalized_at'], true)) : '-'; ?> (<?php echo h($count['creator_name'] ?? '-'); ?>)</dd>
                    </div>
                    <div>
                        <dt>คำสั่งคณะกรรมการตรวจนับ</dt>
                        <dd>
                            <?php if (!empty($count['committee_id']) && !empty($count['committee_doc_no'])): ?>
                                <a href="<?php echo h(publicUrl('pm/procurement/committee?id=' . (int)$count['committee_id'])); ?>" class="fl-t-brand font-semibold hover:underline">
                                    <?php echo h($count['committee_doc_no'] . ' — ' . ($count['committee_type'] ?? '')); ?>
                                </a>
                            <?php else: ?>
                                ไม่ได้ผูกคำสั่งคณะกรรมการ
                            <?php endif; ?>
                        </dd>
                    </div>
                    <div>
                        <dt>หมายเหตุ</dt>
                        <dd><?php echo h($count['note'] ?? '-'); ?></dd>
                    </div>
                </dl>
            </div>
        </section>

        <!-- ============= สรุปยอดขาด/เกิน/ตรง ============= -->
        <div class="fl-kpis">
            <div class="fl-kpi fl-tone-bad">
                <div class="fl-tile"><i class="fa-solid fa-triangle-exclamation"></i></div>
                <div class="fl-kpi-body">
                    <small>ล็อตที่ขาด</small>
                    <b class="pm-num"><?php echo number_format($summaryShortage); ?></b>
                    <em>ล็อต</em>
                </div>
            </div>
            <div class="fl-kpi fl-tone-warn">
                <div class="fl-tile"><i class="fa-solid fa-circle-plus"></i></div>
                <div class="fl-kpi-body">
                    <small>ล็อตที่เกิน</small>
                    <b class="pm-num"><?php echo number_format($summarySurplus); ?></b>
                    <em>ล็อต</em>
                </div>
            </div>
            <div class="fl-kpi fl-tone-ok">
                <div class="fl-tile"><i class="fa-solid fa-circle-check"></i></div>
                <div class="fl-kpi-body">
                    <small>ล็อตที่ตรงกับระบบ</small>
                    <b class="pm-num"><?php echo number_format($summaryExact); ?></b>
                    <em>ล็อต</em>
                </div>
            </div>
        </div>

        <!-- ============= ตารางเปรียบเทียบต่อล็อต ============= -->
        <section class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-clipboard-check fl-t-brand"></i> รายการล็อตที่ตรวจนับ (<?php echo count($count['items']); ?>)</h3>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table" style="min-width: 1020px;">
                    <thead>
                        <tr>
                            <th>ชั้นวาง</th>
                            <th>รหัส</th>
                            <th>ชื่อวัสดุ</th>
                            <th>หน่วยนับ</th>
                            <th>เลขล็อต</th>
                            <th class="fl-num">ยอดระบบ</th>
                            <th class="fl-num">ยอดนับจริง</th>
                            <th class="fl-num">ผลต่าง</th>
                            <th>สถานะ</th>
                            <th>สาเหตุผลต่าง</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($count['items'])): ?>
                        <tr><td colspan="10">
                            <div class="fl-empty"><i class="fa-solid fa-inbox"></i><p>ไม่มีรายการในรอบตรวจนับนี้</p></div>
                        </td></tr>
                        <?php else: foreach ($count['items'] as $item):
                            $diffStr = $item['qty_diff'] !== null ? bcadd((string)$item['qty_diff'], '0', 3) : '0.000';
                            $diffCmp = bccomp($diffStr, '0', 3);
                            $unitName = $item['unit_name'] ?? '-';
                            if ($diffCmp < 0) {
                                $rowClass   = 'cntv-row-danger';
                                $badgeClass = 'fl-tone-bad';
                                $badgeIcon  = 'fa-triangle-exclamation';
                                $badgeText  = 'ขาด';
                            } elseif ($diffCmp > 0) {
                                $rowClass   = 'cntv-row-warn';
                                $badgeClass = 'fl-tone-warn';
                                $badgeIcon  = 'fa-circle-plus';
                                $badgeText  = 'เกิน';
                            } else {
                                $rowClass   = '';
                                $badgeClass = 'fl-tone-ok';
                                $badgeIcon  = 'fa-circle-check';
                                $badgeText  = 'ตรงกับระบบ';
                            }
                        ?>
                        <tr class="<?php echo h($rowClass); ?>">
                            <td class="text-xs fl-t-sub"><?php echo !empty($item['bin_location']) ? h($item['bin_location']) : '-'; ?></td>
                            <td class="font-semibold fl-t-strong pm-num"><?php echo h($item['material_code']); ?></td>
                            <td><?php echo h($item['material_name']); ?></td>
                            <td class="fl-t-sub"><?php echo h($unitName); ?></td>
                            <td class="fl-t-sub pm-num">
                                <?php echo h($item['lot_no'] ?? '-'); ?>
                                <span class="text-xs fl-t-sub block pm-th">หมดอายุ <?php echo !empty($item['expiry_date']) ? h(thaiDate($item['expiry_date'], false)) : '-'; ?></span>
                            </td>
                            <td class="pm-num-r"><?php echo h(formatQty($item['qty_system'])); ?></td>
                            <td class="pm-num-r"><?php echo h(formatQty($item['qty_actual'])); ?></td>
                            <td class="pm-num-r font-bold">
                                <?php echo ($diffCmp > 0 ? '+' : '') . h(formatQty($diffStr)); ?>
                            </td>
                            <td>
                                <span class="fl-status <?php echo h($badgeClass); ?>">
                                    <i class="fa-solid <?php echo h($badgeIcon); ?>"></i> <?php echo h($badgeText); ?>
                                </span>
                            </td>
                            <td class="text-xs"><?php echo !empty($item['variance_reason']) ? h($item['variance_reason']) : '-'; ?></td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

    <?php endif; ?>
</div>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
