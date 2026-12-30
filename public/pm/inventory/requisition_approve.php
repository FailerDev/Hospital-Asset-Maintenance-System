<?php
// public/pm/inventory/requisition_approve.php — หน้าจอรออนุมัติใบเบิกวัสดุ (Multi-Warehouse + ปรับจำนวนอนุมัติได้)
//
// คงหลักการแยก "เห็นคิวในขอบเขต (scopeFilter)" กับ "กดอนุมัติได้ (canDecideRequisition / canApprove)"
// ห้ามกรอง created_by ออกจากรายการรออนุมัติ และห้ามเขียนเงื่อนไข created_by !== userId ซ้ำเอง
$pageTitle = 'อนุมัติใบเบิกวัสดุ';
require __DIR__ . '/../../../src/init.php';

requirePermission('inventory.requisition.approve');

require_once __DIR__ . '/../../../src/modules/inventory/requisitions.php';
require_once __DIR__ . '/../../../src/modules/inventory/warehouses.php';

if (is_file(__DIR__ . '/_warehouse_bar.php')) {
    require_once __DIR__ . '/_warehouse_bar.php';
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId       = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$isGlobalWh   = hasGlobalWarehouseAccess($userId);
$isDeptScope  = (permissionScope('inventory.requisition.approve', $userId) === 'department');
$warehouses   = ($isGlobalWh || $isDeptScope)
    ? warehouseList(['active_only' => true])
    : userAllowedWarehouses($userId, 'inventory.requisition.approve');
$noWarehouseAccess = !$isGlobalWh && !$isDeptScope && empty($warehouses);

$warehouseById = [];
foreach ($warehouses as $w) {
    $warehouseById[(int)$w['id']] = $w;
}

$whFilter = isset($_GET['wh']) ? (($_GET['wh'] === 'all' || $_GET['wh'] === '0') ? 0 : (int)$_GET['wh']) : 0;

$error = null;
$postedApprovedByReq = [];
$postedCommentByReq  = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postId       = (int)($_POST['id'] ?? 0);
    $postDecision = (string)($_POST['decision'] ?? '');
    $commentRaw   = trim((string)($_POST['comment'] ?? ''));
    $comment      = ($commentRaw !== '') ? $commentRaw : null;
    $rawApvQtys   = is_array($_POST['approved_qty'] ?? null) ? $_POST['approved_qty'] : [];

    $postedApprovedByReq[$postId] = $rawApvQtys;
    $postedCommentByReq[$postId]  = $commentRaw;

    if (!verifyCsrfToken()) {
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
    } else {
        try {
            $targetReq = requisitionGet($postId);
            if ($targetReq === null) {
                throw new InvalidArgumentException("ไม่พบใบเบิกรหัส {$postId}");
            }
            $reqWhId = (int)($targetReq['warehouse_id'] ?? 0);
            if (!$isDeptScope && !canOnWarehouse('inventory.requisition.approve', $reqWhId, $userId)) {
                throw new RuntimeException('คุณไม่มีสิทธิ์พิจารณาอนุมัติใบเบิกของคลังวัสดุนี้');
            }

            if ($postDecision === 'reject' && $comment === null) {
                throw new InvalidArgumentException('กรุณาระบุเหตุผลในช่องความเห็นประกอบการพิจารณาเมื่อกดไม่อนุมัติใบเบิก');
            }

            $approvedQtys = null;
            if ($postDecision === 'approve') {
                $approvedQtys = [];
                $isReduced = false;
                foreach ($targetReq['items'] as $it) {
                    $itemId = (int)$it['id'];
                    $reqDec = bcadd((string)$it['qty_requested'], '0', 3);
                    $valStr = isset($rawApvQtys[$itemId]) ? trim((string)$rawApvQtys[$itemId]) : $reqDec;
                    if ($valStr === '' || !preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/', $valStr)) {
                        throw new InvalidArgumentException("จำนวนอนุมัติของวัสดุ \"{$it['material_code']}\" ต้องเป็นตัวเลขที่ถูกต้อง");
                    }
                    $apvDec = bcadd($valStr, '0', 3);
                    if (bccomp($apvDec, '0', 3) < 0) {
                        throw new InvalidArgumentException("จำนวนอนุมัติของวัสดุ \"{$it['material_code']}\" ต้องไม่ติดลบ");
                    }
                    if (bccomp($apvDec, $reqDec, 3) < 0) {
                        $isReduced = true;
                    }
                    $approvedQtys[$itemId] = $apvDec;
                }

                if ($isReduced && $comment === null) {
                    throw new InvalidArgumentException('มีการปรับลดจำนวนอนุมัติต่ำกว่าจำนวนที่ขอเบิก กรุณาระบุเหตุผลในช่องความเห็นประกอบการพิจารณา');
                }
            }

            decideRequisition($postId, $postDecision, $comment, $userId, $approvedQtys);

            $qs = ['done' => $postDecision];
            if ($whFilter > 0) {
                $qs['wh'] = $whFilter;
            }
            header('Location: ' . publicUrl('pm/inventory/requisition_approve?' . http_build_query($qs)));
            exit;
        } catch (PDOException $e) {
            error_log('requisition_approve.php: ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('requisition_approve.php: ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    }
}

$doneDecision = isset($_GET['done']) ? (string)$_GET['done'] : null;
$focusId      = isset($_GET['id']) ? (int)$_GET['id'] : 0;

[$scopeSql, $scopeParams] = scopeFilter('inventory.requisition.approve', 'department_id', 'created_by', $userId);

$loadError = null;
$pendingRows = [];
$countByWh = [];
$totalAllWh = 0;

if (!$noWarehouseAccess) {
    try {
        $allPending = requisitionList([
            'status'       => 'pending',
            'scope_sql'    => $scopeSql,
            'scope_params' => $scopeParams,
        ]);

        if (!$isGlobalWh && !$isDeptScope) {
            $allPending = array_values(array_filter(
                $allPending,
                fn($r) => canOnWarehouse('inventory.requisition.approve', (int)($r['warehouse_id'] ?? 0), $userId)
            ));
        }

        foreach ($allPending as $ap) {
            $wid = (int)($ap['warehouse_id'] ?? 1);
            $countByWh[$wid] = ($countByWh[$wid] ?? 0) + 1;
            $totalAllWh++;
        }

        $filteredList = $whFilter > 0
            ? array_values(array_filter($allPending, fn($r) => (int)($r['warehouse_id'] ?? 1) === $whFilter))
            : $allPending;

        $reqIds = array_map(fn($r) => (int)$r['id'], $filteredList);
        $itemsByReq = requisitionItemsByIds($reqIds);

        foreach ($filteredList as $row) {
            $row['items']       = $itemsByReq[(int)$row['id']] ?? [];
            $row['_can_decide'] = canDecideRequisition($row, $userId)
                && ($isDeptScope || canOnWarehouse('inventory.requisition.approve', (int)($row['warehouse_id'] ?? 0), $userId));
            $pendingRows[]      = $row;
        }
    } catch (PDOException $e) {
        error_log('requisition_approve.php (load list): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดรายการรออนุมัติได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }
}

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .reqa-highlight { box-shadow: 0 0 0 3px color-mix(in srgb, var(--from) 30%, transparent) !important; }
    .reqa-apv-input { width: 7.5rem; height: 34px; font-weight: 600; }
</style>

<div class="pm-th space-y-6">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'คลังวัสดุ', 'href' => publicUrl('pm/inventory/index')],
        ['label' => 'อนุมัติใบเบิกวัสดุ'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <div class="flex items-center gap-2.5 flex-wrap">
                <h2 class="text-xl font-bold fl-t-strong tracking-tight">อนุมัติใบเบิกวัสดุ</h2>
                <span class="fl-status fl-tone-info pm-num">รอพิจารณา <?php echo count($pendingRows); ?> ใบ</span>
            </div>
            <p class="text-sm fl-t-sub mt-0.5">ตรวจสอบยอดคงเหลือในคลังและปรับจำนวนที่อนุมัติรายบรรทัดได้ — หากปรับลดจำนวนหรือไม่อนุมัติต้องระบุเหตุผลประกอบ</p>
        </div>
        <a href="<?php echo h(publicUrl(can('inventory.material.view') ? 'pm/inventory/index' : 'pm/index')); ?>" class="cc-btn cc-btn-ghost">
            <i class="fa-solid fa-arrow-left"></i> กลับ
        </a>
    </div>

    <!-- ============= แถบกรองตามคลังผู้จ่าย ============= -->
    <div class="fl-tabs overflow-x-auto pb-1" role="tablist" aria-label="กรองตามคลังวัสดุ">
        <a href="<?php echo h(publicUrl('pm/inventory/requisition_approve?wh=all')); ?>"
           class="shrink-0 <?php echo $whFilter === 0 ? 'fl-on' : ''; ?>">
            <i class="fa-solid fa-layer-group text-xs"></i>
            <span>ทุกคลัง</span>
            <span class="pm-num text-xs">(<?php echo (int)$totalAllWh; ?>)</span>
        </a>
        <?php foreach ($warehouses as $w):
            $wid = (int)$w['id'];
            $cnt = $countByWh[$wid] ?? 0;
            if ($cnt === 0 && $whFilter !== $wid) { continue; }
        ?>
        <a href="<?php echo h(publicUrl('pm/inventory/requisition_approve?wh=' . $wid)); ?>"
           class="shrink-0 <?php echo $whFilter === $wid ? 'fl-on' : ''; ?>">
            <i class="<?php echo h($w['icon'] ?: 'fa-solid fa-warehouse'); ?> text-xs"></i>
            <span><?php echo h($w['name_th']); ?></span>
            <span class="pm-num text-xs">(<?php echo (int)$cnt; ?>)</span>
        </a>
        <?php endforeach; ?>
    </div>

    <?php if ($doneDecision === 'approve'): ?>
        <?php echo renderFlash('ok', 'บันทึกผลการอนุมัติใบเบิกเรียบร้อยแล้ว'); ?>
    <?php elseif ($doneDecision === 'reject'): ?>
        <?php echo renderFlash('bad', 'บันทึกผลการไม่อนุมัติใบเบิกเรียบร้อยแล้ว'); ?>
    <?php endif; ?>

    <?php if ($error !== null): ?>
        <?php echo renderFlash('bad', $error); ?>
    <?php endif; ?>

    <?php if ($noWarehouseAccess): ?>
    <section class="fl-box">
        <div class="fl-empty">
            <i class="fa-solid fa-warehouse"></i>
            <b>ยังไม่ได้รับมอบสิทธิ์ประจำคลังวัสดุ</b>
            <p>บัญชีของคุณยังไม่ได้รับมอบหมายสิทธิ์อนุมัติประจำคลังวัสดุใด กรุณาติดต่อหัวหน้าพัสดุหรือผู้ดูแลระบบเพื่อกำหนดสิทธิ์ประจำคลัง</p>
        </div>
    </section>
    <?php elseif ($loadError !== null): ?>
        <?php echo renderFlash('bad', $loadError); ?>
    <?php elseif (empty($pendingRows)): ?>
    <section class="fl-box">
        <div class="fl-empty">
            <i class="fa-solid fa-inbox"></i>
            <b>ไม่มีใบเบิกรอพิจารณา</b>
            <p>ไม่มีใบเบิกวัสดุรอพิจารณาในขอบเขตที่เลือกขณะนี้</p>
        </div>
    </section>
    <?php else: ?>

    <div class="space-y-4">
        <?php foreach ($pendingRows as $r):
            $reqId = (int)$r['id'];
            $departmentName = ($r['department_id'] !== null) ? getDepartmentNameById((int)$r['department_id']) : ($r['department_name'] ?? null);
            $whId = (int)($r['warehouse_id'] ?? 1);
            $whObj = $warehouseById[$whId] ?? null;
            $whIcon = $whObj['icon'] ?? 'fa-solid fa-warehouse';
            $whName = $r['warehouse_name'] ?? ($whObj['name_th'] ?? 'คลังพัสดุกลาง');
            $whCode = $r['warehouse_code'] ?? ($whObj['code'] ?? 'WH-GEN');
            $hasAnyShortage = false;
            foreach ($r['items'] as $chkIt) {
                if (bccomp(bcadd((string)$chkIt['wh_qty_on_hand'], '0', 3), bcadd((string)$chkIt['qty_requested'], '0', 3), 3) < 0) {
                    $hasAnyShortage = true;
                    break;
                }
            }
        ?>
        <section id="reqa-row-<?php echo $reqId; ?>" class="fl-box">
            <div class="fl-box-head flex-wrap gap-2">
                <div class="flex flex-wrap items-center gap-3">
                    <div>
                        <p class="text-xs fl-t-sub">ใบเบิกเลขที่</p>
                        <p class="text-lg font-bold fl-t-strong pm-num"><?php echo h($r['doc_no']); ?></p>
                    </div>
                    <span class="fl-status fl-tone-brand">
                        <i class="<?php echo h($whIcon); ?>"></i> <?php echo h($whCode . ' — ' . $whName); ?>
                    </span>
                    <?php if (!empty($r['repair_id'])): ?>
                    <span class="fl-status fl-tone-warn pm-num">
                        <i class="fa-solid fa-screwdriver-wrench"></i> อะไหล่งานซ่อม #R<?php echo str_pad((string)(int)$r['repair_id'], 4, '0', STR_PAD_LEFT); ?>
                    </span>
                    <?php endif; ?>
                </div>
                <div class="flex items-center gap-2">
                    <?php if ($hasAnyShortage): ?>
                    <span class="fl-status fl-tone-warn"><i class="fa-solid fa-triangle-exclamation"></i> มีรายการเกินคงเหลือคลัง</span>
                    <?php else: ?>
                    <span class="fl-status fl-tone-ok"><i class="fa-solid fa-boxes-stacked"></i> คลังมีของครบ</span>
                    <?php endif; ?>
                    <span class="fl-status fl-tone-info">
                        <i class="fa-solid fa-hourglass-half"></i> รอพิจารณา
                    </span>
                </div>
            </div>

            <div class="fl-box-body space-y-4">
                <dl class="fl-details">
                    <div>
                        <dt>วันที่ขอเบิก</dt>
                        <dd><?php echo h(thaiDate($r['requested_date'], false)); ?></dd>
                    </div>
                    <div>
                        <dt>หน่วยงานผู้เบิก</dt>
                        <dd><?php echo h($departmentName ?? '-'); ?></dd>
                    </div>
                    <div>
                        <dt>ผู้ขอเบิก</dt>
                        <dd><?php echo h($r['creator_name'] ?? 'ผู้ใช้ถูกลบแล้ว'); ?></dd>
                    </div>
                    <div>
                        <dt>วัตถุประสงค์</dt>
                        <dd><?php echo h($r['purpose'] ?? '-'); ?></dd>
                    </div>
                </dl>

                <?php if ($r['_can_decide']): ?>
                <form method="POST" action="<?php echo h(publicUrl('pm/inventory/requisition_approve' . ($whFilter > 0 ? '?wh=' . $whFilter : ''))); ?>" class="space-y-4 reqa-decide-form">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="id" value="<?php echo $reqId; ?>">
                    <input type="hidden" name="decision" value="" class="reqa-decision-hidden">

                    <div class="fl-table-wrap rounded-xl border fl-bd">
                        <table class="fl-table min-w-[680px]">
                            <thead>
                                <tr>
                                    <th>รหัส</th>
                                    <th>ชื่อวัสดุ</th>
                                    <th class="fl-num">คงเหลือในคลังนี้</th>
                                    <th class="fl-num">จำนวนที่ขอ</th>
                                    <th class="fl-num">จำนวนที่อนุมัติ</th>
                                    <th>หน่วยนับ</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($r['items'] as $it):
                                    $itemId = (int)$it['id'];
                                    $onHand = bcadd((string)($it['wh_qty_on_hand'] ?? '0'), '0', 3);
                                    $reqQty = bcadd((string)$it['qty_requested'], '0', 3);
                                    $isShort = bccomp($onHand, $reqQty, 3) < 0;
                                    $oldVal = $postedApprovedByReq[$reqId][$itemId] ?? formatQty($reqQty);
                                ?>
                                <tr>
                                    <td class="font-semibold fl-t-strong pm-num"><?php echo h($it['material_code']); ?></td>
                                    <td><?php echo h($it['material_name']); ?></td>
                                    <td class="pm-num-r">
                                        <span class="font-semibold" style="color: <?php echo $isShort ? 'var(--danger-soft-ink)' : 'var(--ok-soft-ink)'; ?>;">
                                            <?php echo h(formatQty($onHand)); ?>
                                        </span>
                                        <?php if ($isShort): ?>
                                        <span class="text-[11px] block" style="color:var(--warn-soft-ink);">ของไม่พอจ่ายทันที</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="pm-num-r font-semibold"><?php echo h(formatQty($reqQty)); ?></td>
                                    <td class="text-right">
                                        <input type="number"
                                               name="approved_qty[<?php echo $itemId; ?>]"
                                               step="0.001"
                                               min="0"
                                               required
                                               value="<?php echo h((string)$oldVal); ?>"
                                               data-requested="<?php echo h((string)(float)$reqQty); ?>"
                                               data-onhand="<?php echo h((string)(float)$onHand); ?>"
                                               class="cc-input pm-num-r reqa-apv-input">
                                    </td>
                                    <td class="fl-t-sub"><?php echo h($it['unit_name'] ?? '-'); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <?php if ($hasAnyShortage): ?>
                    <div class="flex justify-end">
                        <button type="button" class="cc-btn cc-btn-ghost cc-btn-sm reqa-cap-stock-btn">
                            <i class="fa-solid fa-sliders"></i> ปรับยอดอนุมัติไม่ให้เกินคงเหลือในคลังปัจจุบัน
                        </button>
                    </div>
                    <?php endif; ?>

                    <div class="fl-field">
                        <label for="comment-<?php echo $reqId; ?>" class="cc-label">
                            ความเห็นประกอบการพิจารณา <span class="reqa-comment-req-hint fl-t-sub font-normal">(บังคับระบุเมื่อไม่อนุมัติ หรือเมื่อปรับลดจำนวนอนุมัติ)</span>
                        </label>
                        <textarea id="comment-<?php echo $reqId; ?>" name="comment" rows="2" maxlength="500"
                                  placeholder="ระบุเหตุผลกรณีไม่อนุมัติ หรือเหตุผลที่ปรับลดจำนวนอนุมัติ..."
                                  class="cc-textarea reqa-comment-box"><?php echo h($postedCommentByReq[$reqId] ?? ''); ?></textarea>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <button type="submit" name="decision_btn" value="approve" data-decision="approve" class="cc-btn cc-btn-primary reqa-submit-btn">
                            <i class="fa-solid fa-check"></i> ยืนยันอนุมัติ
                        </button>
                        <button type="submit" name="decision_btn" value="reject" data-decision="reject" class="cc-btn cc-btn-danger reqa-submit-btn">
                            <i class="fa-solid fa-xmark"></i> ไม่อนุมัติ
                        </button>
                        <a href="<?php echo h(publicUrl('pm/inventory/requisition_view?id=' . $reqId)); ?>" class="cc-btn cc-btn-ghost">
                            <i class="fa-solid fa-eye"></i> ดูรายละเอียดเต็ม
                        </a>
                    </div>
                </form>
                <?php else: ?>
                <div class="fl-table-wrap rounded-xl border fl-bd">
                    <table class="fl-table min-w-[560px]">
                        <thead>
                            <tr>
                                <th>รหัส</th>
                                <th>ชื่อวัสดุ</th>
                                <th class="fl-num">คงเหลือในคลังนี้</th>
                                <th class="fl-num">จำนวนที่ขอ</th>
                                <th>หน่วยนับ</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($r['items'] as $it):
                                $onHand = bcadd((string)($it['wh_qty_on_hand'] ?? '0'), '0', 3);
                                $reqQty = bcadd((string)$it['qty_requested'], '0', 3);
                                $isShort = bccomp($onHand, $reqQty, 3) < 0;
                            ?>
                            <tr>
                                <td class="font-semibold fl-t-strong pm-num"><?php echo h($it['material_code']); ?></td>
                                <td><?php echo h($it['material_name']); ?></td>
                                <td class="pm-num-r font-semibold" style="color: <?php echo $isShort ? 'var(--danger-soft-ink)' : 'var(--ok-soft-ink)'; ?>;">
                                    <?php echo h(formatQty($onHand)); ?>
                                </td>
                                <td class="pm-num-r font-semibold"><?php echo h(formatQty($reqQty)); ?></td>
                                <td class="fl-t-sub"><?php echo h($it['unit_name'] ?? '-'); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="pt-3 border-t fl-bd">
                    <div class="fl-flash fl-flash-info" style="margin-bottom: 12px;">
                        <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                        <span>ใบเบิกฉบับนี้คุณเป็นผู้สร้างเอง — ห้ามอนุมัติหรือไม่อนุมัติเอกสารที่ตนเองสร้าง กรุณารอผู้มีสิทธิ์คนอื่นดำเนินการ</span>
                    </div>
                    <a href="<?php echo h(publicUrl('pm/inventory/requisition_view?id=' . $reqId)); ?>" class="cc-btn cc-btn-ghost">
                        <i class="fa-solid fa-eye"></i> ดูรายละเอียดเต็ม
                    </a>
                </div>
                <?php endif; ?>
            </div>
        </section>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>

<script>
(function () {
    var focusId = <?php echo json_encode($focusId); ?>;
    if (focusId) {
        var el = document.getElementById('reqa-row-' + focusId);
        if (el) {
            el.classList.add('reqa-highlight');
            el.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    document.querySelectorAll('.reqa-decide-form').forEach(function (form) {
        var clickedDecision = '';

        var capBtn = form.querySelector('.reqa-cap-stock-btn');
        if (capBtn) {
            capBtn.addEventListener('click', function () {
                form.querySelectorAll('.reqa-apv-input').forEach(function (inp) {
                    var req = parseFloat(inp.getAttribute('data-requested')) || 0;
                    var oh  = Math.max(0, parseFloat(inp.getAttribute('data-onhand')) || 0);
                    inp.value = String(Math.round(Math.min(req, oh) * 1000) / 1000);
                });
            });
        }

        form.querySelectorAll('.reqa-submit-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                clickedDecision = btn.getAttribute('data-decision') || btn.value || '';
            });
        });

        form.addEventListener('submit', function (e) {
            if (form.dataset.confirmed === '1') { return; }
            var dec = clickedDecision || (e.submitter && e.submitter.getAttribute('data-decision')) || 'approve';
            var isReject = (dec === 'reject');
            var commentEl = form.querySelector('.reqa-comment-box');
            var commentVal = commentEl ? commentEl.value.trim() : '';

            var hasReduced = false;
            var hasPositive = false;
            form.querySelectorAll('.reqa-apv-input').forEach(function (inp) {
                var req = parseFloat(inp.getAttribute('data-requested')) || 0;
                var val = parseFloat(inp.value);
                if (!isNaN(val)) {
                    if (val > 0) { hasPositive = true; }
                    if (val + 0.0001 < req) { hasReduced = true; }
                }
            });

            if (isReject && commentVal === '') {
                e.preventDefault();
                window.pmAlert('กรุณาระบุเหตุผลในช่องความเห็นประกอบการพิจารณาเมื่อไม่อนุมัติใบเบิก', 'warning').then(function () {
                    if (commentEl) { commentEl.focus(); }
                });
                return;
            }

            if (!isReject && !hasPositive) {
                e.preventDefault();
                window.pmAlert('การอนุมัติใบเบิกต้องมีรายการที่อนุมัติมากกว่า 0 อย่างน้อย 1 รายการ (หากไม่อนุมัติทุกรายการ กรุณากดปุ่มไม่อนุมัติ)', 'warning');
                return;
            }

            if (!isReject && hasReduced && commentVal === '') {
                e.preventDefault();
                window.pmAlert('มีการปรับลดจำนวนอนุมัติต่ำกว่าจำนวนที่ขอเบิก กรุณาระบุเหตุผลในช่องความเห็นประกอบการพิจารณา', 'warning').then(function () {
                    if (commentEl) { commentEl.focus(); }
                });
                return;
            }

            e.preventDefault();
            var label = isReject ? 'ไม่อนุมัติ' : (hasReduced ? 'อนุมัติ (พร้อมปรับลดจำนวนบางรายการ)' : 'อนุมัติ');
            window.pmConfirm(
                'ยืนยันผลการพิจารณา "' + label + '" ใบเบิกนี้? (ดำเนินการแล้วแก้ไขย้อนหลังไม่ได้)',
                {
                    title: 'ยืนยันการพิจารณาใบเบิก',
                    confirmText: isReject ? 'ไม่อนุมัติ' : 'ยืนยันอนุมัติ',
                    danger: isReject
                }
            ).then(function (ok) {
                if (!ok) { return; }
                var hidden = form.querySelector('.reqa-decision-hidden');
                if (hidden) { hidden.value = dec; }
                form.dataset.confirmed = '1';
                form.querySelectorAll('.reqa-submit-btn').forEach(function (btn) {
                    btn.disabled = true;
                    if (btn.getAttribute('data-decision') === dec) {
                        btn.innerHTML = '<i class="fa-solid fa-circle-notch fa-spin"></i> กำลังบันทึก...';
                    }
                });
                form.submit();
            });
        });
    });
})();
</script>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
