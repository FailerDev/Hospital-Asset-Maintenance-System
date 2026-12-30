<?php
// public/pm/inventory/return_view.php — ดูใบคืนวัสดุหนึ่งฉบับ (แสดงคลังที่รับคืน และสภาพวัสดุรายบรรทัด)
$pageTitle = 'ใบคืนวัสดุ';
require __DIR__ . '/../../../src/init.php';

requirePermission('inventory.material.view');

require_once __DIR__ . '/../../../src/modules/inventory/returns.php';
require_once __DIR__ . '/../../../src/modules/inventory/warehouses.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function rtnvConditionMeta(?string $cond): array
{
    static $map = [
        'good'       => ['label' => 'สภาพสมบูรณ์ (เข้าล็อตเดิม)', 'class' => 'fl-tone-ok',   'icon' => 'fa-circle-check'],
        'quarantine' => ['label' => 'กักกันรอตรวจ QC',           'class' => 'fl-tone-warn', 'icon' => 'fa-flask-vial'],
        'damaged'    => ['label' => 'ชำรุด / รอจำหน่าย',         'class' => 'fl-tone-bad',  'icon' => 'fa-triangle-exclamation'],
    ];
    $key = ($cond !== null && $cond !== '') ? $cond : 'good';
    return $map[$key] ?? ['label' => $key, 'class' => 'fl-tone-neutral', 'icon' => 'fa-circle-question'];
}

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$loadError  = null;
$return     = null;
$forbidden  = false;
$reqDocMap  = [];
$returnLotMap = [];

if ($id > 0) {
    try {
        $return = returnGet($id);
        if ($return !== null) {
            $docWhId = (int)($return['warehouse_id'] ?? 0);
            if (!canOnWarehouse('inventory.material.view', $docWhId, $userId)) {
                http_response_code(403);
                $forbidden = true;
                $return = null;
            }
        }
        if ($return !== null && !empty($return['items'])) {
            $reqIds = array_values(array_unique(array_filter(array_map(fn($it) => (int)($it['requisition_id'] ?? 0), $return['items']))));
            if ($reqIds) {
                $ph = implode(',', array_fill(0, count($reqIds), '?'));
                $rStmt = $pdo->prepare("SELECT id, doc_no FROM `requisitions` WHERE id IN ({$ph})");
                $rStmt->execute($reqIds);
                foreach ($rStmt->fetchAll(PDO::FETCH_ASSOC) as $rr) {
                    $reqDocMap[(int)$rr['id']] = (string)$rr['doc_no'];
                }
            }

            $rLotIds = array_values(array_unique(array_filter(array_map(fn($it) => (int)($it['return_lot_id'] ?? 0), $return['items']))));
            if ($rLotIds) {
                $ph2 = implode(',', array_fill(0, count($rLotIds), '?'));
                $lStmt = $pdo->prepare("SELECT id, lot_no, lot_status FROM `material_lots` WHERE id IN ({$ph2})");
                $lStmt->execute($rLotIds);
                foreach ($lStmt->fetchAll(PDO::FETCH_ASSOC) as $lr) {
                    $returnLotMap[(int)$lr['id']] = $lr;
                }
            }
        }
    } catch (PDOException $e) {
        error_log('return_view.php: ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดใบคืนวัสดุนี้ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }
}

if ($loadError === null && !$forbidden && $return === null) {
    http_response_code(404);
}

$whMeta = ($return !== null && !empty($return['warehouse_id'])) ? warehouseGet((int)$return['warehouse_id']) : null;

include __DIR__ . '/../../../src/header.php';
?>
<style>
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
            ['label' => 'ใบคืนวัสดุ'],
        ]); ?>
    </div>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 no-print">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ใบคืนวัสดุ</h2>
            <p class="text-sm fl-t-sub mt-0.5">รายละเอียดใบคืนวัสดุ คลังที่รับคืน สภาพวัสดุ และใบเบิกต้นทาง</p>
        </div>
        <div class="flex items-center gap-2">
            <?php if (can('inventory.receipt.create')): ?>
            <a href="<?php echo h(publicUrl('pm/inventory/return')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับหน้าคืนวัสดุ
            </a>
            <?php else: ?>
            <a href="<?php echo h(publicUrl('pm/inventory/index')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกคลังวัสดุ
            </a>
            <?php endif; ?>
            <?php if ($return !== null): ?>
            <button type="button" onclick="window.print()" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-print"></i> พิมพ์
            </button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($forbidden): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-lock"></i>
                <b>ไม่มีสิทธิ์ดูเอกสาร</b>
                <p>คุณไม่มีสิทธิ์เข้าถึงใบคืนวัสดุของคลังวัสดุนี้</p>
            </div>
        </section>
    <?php elseif ($loadError !== null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-circle-exclamation"></i>
                <b>โหลดข้อมูลไม่สำเร็จ</b>
                <p><?php echo h($loadError); ?></p>
            </div>
        </section>
    <?php elseif ($return === null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-file-circle-question"></i>
                <b>ไม่พบใบคืนวัสดุ</b>
                <p>ไม่พบใบคืนวัสดุตามรหัสที่ระบุ หรืออาจถูกลบไปแล้ว</p>
            </div>
        </section>
    <?php else:
        $whLabel = ($return['warehouse_code'] ?? ($whMeta['code'] ?? 'WH-GEN'))
            . ' — ' . ($return['warehouse_name'] ?? ($whMeta['name_th'] ?? 'คลังพัสดุกลาง'));
    ?>

        <!-- ============= หัวเอกสาร ============= -->
        <section class="fl-box">
            <div class="fl-box-head flex-wrap gap-2">
                <div>
                    <p class="text-xs fl-t-sub">ใบคืนวัสดุเลขที่</p>
                    <p class="text-2xl font-bold fl-t-strong pm-num"><?php echo h($return['doc_no']); ?></p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="fl-status fl-tone-brand">
                        <i class="<?php echo h($whMeta['icon'] ?? 'fa-solid fa-warehouse'); ?>"></i> <?php echo h($whLabel); ?>
                    </span>
                    <span class="fl-status fl-tone-ok">
                        <i class="fa-solid fa-rotate-left"></i> บันทึกคืนแล้ว
                    </span>
                </div>
            </div>
            <div class="fl-box-body">
                <dl class="fl-details">
                    <div>
                        <dt>วันที่คืน</dt>
                        <dd><?php echo h(thaiDate($return['return_date'], false)); ?></dd>
                    </div>
                    <div>
                        <dt>คลังที่รับคืน</dt>
                        <dd class="font-semibold fl-t-strong"><?php echo h($whLabel); ?></dd>
                    </div>
                    <div>
                        <dt>ผู้รับคืน / บันทึกเมื่อ</dt>
                        <dd><?php echo h($return['creator_name'] ?? '-'); ?> · <?php echo h(thaiDate($return['created_at'], true)); ?></dd>
                    </div>
                    <div>
                        <dt>หมายเหตุ</dt>
                        <dd><?php echo h($return['note'] ?? '-'); ?></dd>
                    </div>
                </dl>
            </div>
        </section>

        <!-- ============= รายการที่คืน ============= -->
        <section class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-boxes-stacked fl-t-brand"></i> รายการที่คืน (<?php echo count($return['items']); ?>)</h3>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[900px]">
                    <thead>
                        <tr>
                            <th>รหัส</th>
                            <th>ชื่อวัสดุ</th>
                            <th>เลขล็อตที่เข้าคืน</th>
                            <th>วันหมดอายุ</th>
                            <th>สภาพวัสดุที่รับคืน</th>
                            <th class="fl-num">จำนวนที่คืน</th>
                            <th>ใบเบิกต้นทาง</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($return['items'])): ?>
                        <tr><td colspan="7">
                            <div class="fl-empty"><i class="fa-solid fa-inbox"></i><p>ไม่มีรายการในใบคืนนี้</p></div>
                        </td></tr>
                        <?php else: foreach ($return['items'] as $it):
                            $cMeta = rtnvConditionMeta($it['return_condition'] ?? 'good');
                            $retLotId = (int)($it['return_lot_id'] ?? 0);
                            $destLotInfo = ($retLotId > 0 && isset($returnLotMap[$retLotId])) ? $returnLotMap[$retLotId] : null;
                            $displayLotNo = $destLotInfo !== null ? ($destLotInfo['lot_no'] ?? $it['lot_no']) : ($it['lot_no'] ?? '-');
                            $reqId = (int)$it['requisition_id'];
                            $reqDocNo = $reqDocMap[$reqId] ?? ('ใบเบิก #' . $reqId);
                        ?>
                        <tr>
                            <td class="font-semibold fl-t-strong pm-num"><?php echo h($it['material_code']); ?></td>
                            <td><?php echo h($it['material_name']); ?></td>
                            <td class="pm-num">
                                <span class="font-medium fl-t-strong"><?php echo h($displayLotNo ?: '-'); ?></span>
                                <?php if ($retLotId > 0 && $retLotId !== (int)$it['lot_id']): ?>
                                    <span class="text-xs fl-t-sub block pm-th">(แยกล็อตจาก <?php echo h($it['lot_no'] ?? ('#' . (int)$it['lot_id'])); ?>)</span>
                                <?php endif; ?>
                            </td>
                            <td class="fl-t-sub"><?php echo !empty($it['expiry_date']) ? h(thaiDate($it['expiry_date'], false)) : '-'; ?></td>
                            <td>
                                <span class="fl-status <?php echo h($cMeta['class']); ?>">
                                    <i class="fa-solid <?php echo h($cMeta['icon']); ?>"></i> <?php echo h($cMeta['label']); ?>
                                </span>
                            </td>
                            <td class="pm-num-r font-semibold"><?php echo h(formatQty($it['qty'])); ?><?php echo !empty($it['unit_name']) ? ' ' . h($it['unit_name']) : ''; ?></td>
                            <td>
                                <a href="<?php echo h(publicUrl('pm/inventory/requisition_view?id=' . $reqId)); ?>" class="fl-t-brand font-semibold hover:underline pm-num">
                                    <?php echo h($reqDocNo); ?>
                                    <i class="fa-solid fa-arrow-up-right-from-square text-xs ml-1 no-print"></i>
                                </a>
                            </td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

    <?php endif; ?>
</div>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
