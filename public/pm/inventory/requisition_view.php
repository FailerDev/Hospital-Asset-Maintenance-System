<?php
// public/pm/inventory/requisition_view.php — ดูใบเบิกวัสดุหนึ่งฉบับ (รองรับ Multi-Warehouse + งานซ่อม + จ่ายบางส่วน)
$pageTitle = 'ใบเบิกวัสดุ';
require __DIR__ . '/../../../src/init.php';

requirePermission('core.index.view');

require_once __DIR__ . '/../../../src/modules/inventory/requisitions.php';
require_once __DIR__ . '/../../../src/modules/inventory/warehouses.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function reqvStatusMeta(string $status): array
{
    static $map = [
        'pending'          => ['label' => 'รอพิจารณา',       'class' => 'fl-tone-info', 'style' => '', 'icon' => 'fa-hourglass-half'],
        'approved'         => ['label' => 'อนุมัติแล้ว',      'class' => 'fl-tone-ok',   'style' => '', 'icon' => 'fa-circle-check'],
        'partially_issued' => ['label' => 'จ่ายบางส่วนแล้ว',  'class' => 'fl-tone-warn', 'style' => '', 'icon' => 'fa-boxes-packing'],
        'rejected'         => ['label' => 'ไม่อนุมัติ',       'class' => 'fl-tone-bad',  'style' => '', 'icon' => 'fa-circle-xmark'],
        'issued'           => ['label' => 'จ่ายของครบแล้ว',   'class' => 'fl-tone-ok',   'style' => '--tile: var(--status-issued-bg); --tone: var(--status-issued);', 'icon' => 'fa-truck-ramp-box'],
    ];
    return $map[$status] ?? ['label' => $status, 'class' => 'fl-tone-info', 'style' => '', 'icon' => 'fa-circle-question'];
}

function reqvDecisionMeta(string $decision): array
{
    return $decision === 'approve'
        ? ['label' => 'อนุมัติ',    'class' => 'fl-tone-ok',  'icon' => 'fa-circle-check']
        : ['label' => 'ไม่อนุมัติ', 'class' => 'fl-tone-bad', 'icon' => 'fa-circle-xmark'];
}

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$id     = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$requisition = ($id > 0) ? requisitionGet($id) : null;

$forbidden = false;
if ($requisition === null) {
    http_response_code(404);
} else {
    $reqWhId = (int)($requisition['warehouse_id'] ?? 0);
    $isOwner = ($userId !== null && $userId > 0 && (int)($requisition['created_by'] ?? 0) === $userId);
    $isDeptHeadAllowed = false;
    if (!$isOwner && $requisition['department_id'] !== null) {
        foreach (['inventory.requisition.approve', 'inventory.requisition.issue', 'inventory.material.view'] as $deptPerm) {
            [$sSql, $sParams] = scopeFilter($deptPerm, 'department_id', 'created_by', $userId);
            if ($sSql === 'department_id = ?' && (int)$requisition['department_id'] === (int)$sParams[0]) {
                $isDeptHeadAllowed = true;
                break;
            }
        }
    }
    $isWhAllowed = $reqWhId > 0 && canOnWarehouse('inventory.material.view|inventory.requisition.issue|inventory.requisition.approve', $reqWhId, $userId);
    if (!$isOwner && !$isDeptHeadAllowed && !$isWhAllowed) {
        http_response_code(403);
        $forbidden = true;
        error_log("requisition_view.php: user_id={$userId} ไม่มีสิทธิ์ดูใบเบิก id={$id}");
        $requisition = null;
    }
}

$departmentName = null;
if ($requisition !== null && $requisition['department_id'] !== null) {
    $departmentName = getDepartmentNameById((int)$requisition['department_id']);
}

$warehouseMeta = null;
$linkedRepair  = null;
if ($requisition !== null) {
    $whId = (int)($requisition['warehouse_id'] ?? 1);
    $warehouseMeta = warehouseGet($whId);

    if (!empty($requisition['repair_id'])) {
        try {
            $rStmt = $pdo->prepare("SELECT id, model, serial_number, status, created_at FROM `repairs` WHERE id = ? LIMIT 1");
            $rStmt->execute([(int)$requisition['repair_id']]);
            $linkedRepair = $rStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (PDOException $e) {
            $linkedRepair = null;
        }
    }
}

$allIssues = [];
if ($requisition !== null) {
    foreach ($requisition['items'] as $item) {
        foreach ($item['issues'] as $issue) {
            $allIssues[] = array_merge($issue, [
                'material_code' => $item['material_code'],
                'material_name' => $item['material_name'],
                'unit_name'     => $item['unit_name'],
            ]);
        }
    }
}

$canDecide = false;
$canIssue  = false;
$canReturn = false;
if ($requisition !== null) {
    $reqWhIdForBtn = (int)($requisition['warehouse_id'] ?? 0);
    $canDecide = ($requisition['status'] === 'pending')
        && canDecideRequisition($requisition, $userId)
        && (permissionScope('inventory.requisition.approve', $userId) === 'department'
            || canOnWarehouse('inventory.requisition.approve', $reqWhIdForBtn, $userId));
    $canIssue = in_array($requisition['status'], ['approved', 'partially_issued'], true)
        && canIssueRequisition($requisition, $userId);
    $canReturn = in_array($requisition['status'], ['issued', 'partially_issued'], true)
        && !empty($allIssues)
        && canOnWarehouse('inventory.receipt.create', $reqWhIdForBtn, $userId);
}

if (can('inventory.requisition.create', $userId)) {
    $backUrl = publicUrl('pm/inventory/requisition');
} elseif (can('inventory.requisition.issue', $userId)) {
    $backUrl = publicUrl('pm/inventory/requisition_issue');
} elseif (can('inventory.requisition.approve', $userId)) {
    $backUrl = publicUrl('pm/inventory/requisition_approve');
} elseif (can('inventory.material.view', $userId)) {
    $backUrl = publicUrl('pm/inventory/index');
} else {
    $backUrl = publicUrl('pm/index');
}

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
            ['label' => 'ใบเบิกวัสดุ'],
        ]); ?>
    </div>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 no-print">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ใบเบิกวัสดุ</h2>
            <p class="text-sm fl-t-sub mt-0.5">รายละเอียดใบเบิก คลังผู้จ่าย ร่องรอยการอนุมัติ และรายการล็อตที่จ่ายจริง</p>
        </div>
        <div class="flex items-center gap-2">
            <a href="<?php echo h($backUrl); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับ
            </a>
            <?php if ($requisition !== null): ?>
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
                <p>คุณไม่มีสิทธิ์ดูใบเบิกฉบับนี้</p>
            </div>
        </section>
    <?php elseif ($requisition === null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-file-circle-question"></i>
                <b>ไม่พบใบเบิก</b>
                <p>ไม่พบใบเบิกตามรหัสที่ระบุ หรืออาจถูกลบไปแล้ว</p>
            </div>
        </section>
    <?php else:
        $meta = reqvStatusMeta($requisition['status']);
        $whIcon = $warehouseMeta['icon'] ?? 'fa-solid fa-warehouse';
        $whLabel = ($requisition['warehouse_code'] ?? ($warehouseMeta['code'] ?? 'WH-GEN'))
            . ' — ' . ($requisition['warehouse_name'] ?? ($warehouseMeta['name_th'] ?? 'คลังพัสดุกลาง'));
    ?>

        <!-- ============= หัวเอกสาร ============= -->
        <section class="fl-box">
            <div class="fl-box-head flex-wrap gap-2">
                <div>
                    <p class="text-xs fl-t-sub">ใบเบิกวัสดุเลขที่</p>
                    <p class="text-2xl font-bold fl-t-strong pm-num"><?php echo h($requisition['doc_no']); ?></p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="fl-status fl-tone-brand">
                        <i class="<?php echo h($whIcon); ?>"></i> <?php echo h($whLabel); ?>
                    </span>
                    <span class="fl-status <?php echo h($meta['class']); ?>"<?php echo $meta['style'] !== '' ? ' style="' . h($meta['style']) . '"' : ''; ?>>
                        <i class="fa-solid <?php echo h($meta['icon']); ?>"></i> <?php echo h($meta['label']); ?>
                    </span>
                </div>
            </div>
            <div class="fl-box-body space-y-4">
                <dl class="fl-details">
                    <div>
                        <dt>วันที่ขอเบิก</dt>
                        <dd><?php echo h(thaiDate($requisition['requested_date'], false)); ?></dd>
                    </div>
                    <div>
                        <dt>คลังผู้จ่ายวัสดุ</dt>
                        <dd class="font-semibold fl-t-strong"><?php echo h($whLabel); ?></dd>
                    </div>
                    <div>
                        <dt>หน่วยงานผู้เบิก</dt>
                        <dd><?php echo h($departmentName ?? '-'); ?></dd>
                    </div>
                    <div>
                        <dt>ผู้ขอเบิก</dt>
                        <dd><?php echo h($requisition['creator_name'] ?? 'ผู้ใช้ถูกลบแล้ว'); ?></dd>
                    </div>
                    <?php if (!empty($requisition['repair_id'])):
                        $repCode = 'R' . str_pad((string)(int)$requisition['repair_id'], 4, '0', STR_PAD_LEFT);
                        $repDate = $linkedRepair !== null ? date('Y-m-d', strtotime((string)$linkedRepair['created_at'])) : date('Y-m-d');
                        $repHref = can('repair.repair.manage', $userId)
                            ? publicUrl('repair_list?' . http_build_query(['q' => (string)$requisition['repair_id'], 'start_date' => $repDate, 'end_date' => $repDate]))
                            : publicUrl('my_repairs');
                    ?>
                    <div>
                        <dt>อ้างอิงใบแจ้งซ่อม</dt>
                        <dd>
                            <a href="<?php echo h($repHref); ?>" class="fl-t-brand font-semibold hover:underline">
                                <i class="fa-solid fa-screwdriver-wrench text-xs mr-1"></i>
                                <span class="pm-num">#<?php echo h($repCode); ?></span>
                                <?php if ($linkedRepair !== null): ?>
                                    — <?php echo h($linkedRepair['model']); ?> (<?php echo h($linkedRepair['status']); ?>)
                                <?php endif; ?>
                            </a>
                        </dd>
                    </div>
                    <?php endif; ?>
                    <div>
                        <dt>วัตถุประสงค์</dt>
                        <dd><?php echo h($requisition['purpose'] ?? '-'); ?></dd>
                    </div>
                </dl>

                <?php if ($canDecide || $canIssue || $canReturn): ?>
                <div class="pt-4 border-t fl-bd flex flex-wrap items-center gap-2 no-print">
                    <?php if ($canDecide): ?>
                    <a href="<?php echo h(publicUrl('pm/inventory/requisition_approve?id=' . (int)$requisition['id'] . '&decision=approve')); ?>" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-check"></i> พิจารณาอนุมัติ
                    </a>
                    <?php endif; ?>
                    <?php if ($canIssue): ?>
                    <a href="<?php echo h(publicUrl('pm/inventory/requisition_issue?id=' . (int)$requisition['id'])); ?>" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-truck-ramp-box"></i> <?php echo $requisition['status'] === 'partially_issued' ? 'จ่ายของส่วนที่เหลือ' : 'จ่ายของ'; ?>
                    </a>
                    <?php endif; ?>
                    <?php if ($canReturn): ?>
                    <a href="<?php echo h(publicUrl('pm/inventory/return?id=' . (int)$requisition['id'])); ?>" class="cc-btn cc-btn-ghost">
                        <i class="fa-solid fa-rotate-left"></i> คืนวัสดุ
                    </a>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
        </section>

        <!-- ============= รายการวัสดุที่ขอเบิก ============= -->
        <section class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-boxes-stacked fl-t-brand"></i> รายการที่ขอเบิก (<?php echo count($requisition['items']); ?>)</h3>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[780px]">
                    <thead>
                        <tr>
                            <th>รหัส</th>
                            <th>ชื่อวัสดุ</th>
                            <th>ที่เก็บในคลัง</th>
                            <th class="fl-num">จำนวนที่ขอ</th>
                            <th class="fl-num">จำนวนที่อนุมัติ</th>
                            <th class="fl-num">จ่ายแล้ว</th>
                            <th class="fl-num">ค้างจ่าย</th>
                            <th>หน่วยนับ</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($requisition['items'])): ?>
                        <tr><td colspan="8">
                            <div class="fl-empty"><i class="fa-solid fa-inbox"></i><p>ไม่มีรายการในใบเบิกนี้</p></div>
                        </td></tr>
                        <?php else: foreach ($requisition['items'] as $it):
                            $apvDec = $it['qty_approved'] !== null ? bcadd((string)$it['qty_approved'], '0', 3) : null;
                            $issDec = bcadd((string)$it['qty_issued'], '0', 3);
                            $remDec = $apvDec !== null ? bcsub($apvDec, $issDec, 3) : null;
                            if ($remDec !== null && bccomp($remDec, '0', 3) < 0) {
                                $remDec = '0.000';
                            }
                        ?>
                        <tr>
                            <td class="font-semibold fl-t-strong pm-num"><?php echo h($it['material_code']); ?></td>
                            <td><?php echo h($it['material_name']); ?></td>
                            <td class="fl-t-sub text-xs"><?php echo h($it['wh_bin_location'] ?? '-'); ?></td>
                            <td class="pm-num-r"><?php echo h(formatQty($it['qty_requested'])); ?></td>
                            <td class="pm-num-r"><?php echo $apvDec !== null ? h(formatQty($apvDec)) : '-'; ?></td>
                            <td class="pm-num-r font-semibold fl-t-strong"><?php echo h(formatQty($issDec)); ?></td>
                            <td class="pm-num-r <?php echo ($remDec !== null && bccomp($remDec, '0', 3) > 0) ? 'font-semibold' : 'fl-t-sub'; ?>"
                                <?php echo ($remDec !== null && bccomp($remDec, '0', 3) > 0) ? 'style="color:var(--warn-soft-ink);"' : ''; ?>>
                                <?php echo $remDec !== null ? h(formatQty($remDec)) : '-'; ?>
                            </td>
                            <td class="fl-t-sub"><?php echo h($it['unit_name'] ?? '-'); ?></td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- ============= ร่องรอยการอนุมัติ ============= -->
        <section class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-stamp fl-t-brand"></i> ร่องรอยการอนุมัติ (<?php echo count($requisition['approvals']); ?>)</h3>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[640px]">
                    <thead>
                        <tr>
                            <th>ขั้นที่</th>
                            <th>ผู้ตัดสินใจ</th>
                            <th>ผลการตัดสินใจ</th>
                            <th>หมายเหตุ</th>
                            <th>วันที่/เวลา</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($requisition['approvals'])): ?>
                        <tr><td colspan="5">
                            <div class="fl-empty"><i class="fa-solid fa-hourglass-half"></i><p>ยังไม่มีการพิจารณาใบเบิกนี้</p></div>
                        </td></tr>
                        <?php else: foreach ($requisition['approvals'] as $a): $dmeta = reqvDecisionMeta($a['decision']); ?>
                        <tr>
                            <td class="pm-num font-semibold fl-t-strong"><?php echo (int)$a['step_no']; ?></td>
                            <td><?php echo h($a['approver_name']); ?></td>
                            <td>
                                <span class="fl-status <?php echo h($dmeta['class']); ?>">
                                    <i class="fa-solid <?php echo h($dmeta['icon']); ?>"></i> <?php echo h($dmeta['label']); ?>
                                </span>
                            </td>
                            <td><?php echo h($a['comment'] ?? '-'); ?></td>
                            <td class="fl-t-sub"><?php echo h(thaiDate($a['decided_at'], true)); ?></td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- ============= รายการที่จ่ายจริง ============= -->
        <?php if (!empty($allIssues) || in_array($requisition['status'], ['issued', 'partially_issued', 'approved'], true)): ?>
        <section class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-truck-ramp-box fl-t-brand"></i> รายการล็อตที่จ่ายจริง (<?php echo count($allIssues); ?>)</h3>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[820px]">
                    <thead>
                        <tr>
                            <th>รหัส</th>
                            <th>ชื่อวัสดุ</th>
                            <th>เลขล็อต</th>
                            <th>วันหมดอายุ</th>
                            <th class="fl-num">จำนวนที่จ่าย</th>
                            <th>หน่วยนับ</th>
                            <th class="fl-num">ราคาต่อหน่วย</th>
                            <th>หมายเหตุการเลือกล็อต</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($allIssues)): ?>
                        <tr><td colspan="8">
                            <div class="fl-empty"><i class="fa-solid fa-inbox"></i><p>ยังไม่มีการจ่ายของสำหรับใบเบิกนี้</p></div>
                        </td></tr>
                        <?php else: foreach ($allIssues as $iss): ?>
                        <tr>
                            <td class="font-semibold fl-t-strong pm-num"><?php echo h($iss['material_code']); ?></td>
                            <td><?php echo h($iss['material_name']); ?></td>
                            <td class="fl-t-sub pm-num"><?php echo h($iss['lot_no'] ?? '-'); ?></td>
                            <td class="fl-t-sub"><?php echo !empty($iss['expiry_date']) ? h(thaiDate($iss['expiry_date'], false)) : '-'; ?></td>
                            <td class="pm-num-r font-semibold"><?php echo h(formatQty($iss['qty'])); ?></td>
                            <td class="fl-t-sub"><?php echo h($iss['unit_name'] ?? '-'); ?></td>
                            <td class="pm-num-r"><?php echo number_format((float)$iss['unit_cost'], 4); ?></td>
                            <td class="text-xs">
                                <?php if (!empty($iss['fefo_override_reason'])): ?>
                                    <span class="fl-status fl-tone-warn"><i class="fa-solid fa-hand-pointer"></i> เลือกล็อตเอง: <?php echo h($iss['fefo_override_reason']); ?></span>
                                <?php else: ?>
                                    <span class="fl-t-sub">ตามลำดับ FEFO</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>

    <?php endif; ?>
</div>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
