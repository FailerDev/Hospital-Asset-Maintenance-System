<?php
// public/pm/inventory/requisition_issue.php — หน้าจอจ่ายของตามใบเบิก (Multi-Warehouse + Partial Issue + Picking List + FEFO Lot Override + Barcode Verify)
//
// โหลดข้อมูลและตั้ง http_response_code() ทั้งหมดก่อน include header.php เสมอ
$pageTitle = 'จ่ายของตามใบเบิก';
require __DIR__ . '/../../../src/init.php';

requirePermission('inventory.requisition.issue');

require_once __DIR__ . '/../../../src/modules/inventory/requisitions.php';
require_once __DIR__ . '/../../../src/modules/inventory/warehouses.php';
require_once __DIR__ . '/../../../src/modules/inventory/lots.php';
require_once __DIR__ . '/../../../src/modules/inventory/materials.php';

if (is_file(__DIR__ . '/_warehouse_bar.php')) {
    require_once __DIR__ . '/_warehouse_bar.php';
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$id     = isset($_GET['id']) ? (int)$_GET['id'] : (isset($_POST['id']) ? (int)$_POST['id'] : 0);
$today  = date('Y-m-d');

$isGlobalWh        = hasGlobalWarehouseAccess($userId);
$allowedWarehouses = userAllowedWarehouses($userId, 'inventory.requisition.issue');
$noWarehouseAccess = !$isGlobalWh && empty($allowedWarehouses);
$warehouseById = [];
foreach (warehouseList(['active_only' => true]) as $w) {
    $warehouseById[(int)$w['id']] = $w;
}

$whFilter = isset($_GET['wh']) ? (($_GET['wh'] === 'all' || $_GET['wh'] === '0') ? 0 : (int)$_GET['wh']) : 0;

$error = null;

// ---------------------------------------------------------------------------
// รับ POST ยืนยันจ่ายของจริง (รองรับทั้งจ่ายครบ จ่ายบางส่วน และ Manual FEFO Override)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
    } else {
        try {
            $targetReq = $id > 0 ? requisitionGet($id) : null;
            if ($targetReq === null) {
                throw new InvalidArgumentException("ไม่พบใบเบิกรหัส {$id}");
            }
            $reqWhId = (int)($targetReq['warehouse_id'] ?? 0);
            if (!canIssueRequisition($targetReq, $userId) || !canOnWarehouse('inventory.requisition.issue', $reqWhId, $userId)) {
                throw new RuntimeException('คุณไม่มีสิทธิ์จ่ายวัสดุตามใบเบิกหรือคลังวัสดุนี้');
            }

            $rawIssueQty = is_array($_POST['issue_qty'] ?? null) ? $_POST['issue_qty'] : [];
            $rawMode     = is_array($_POST['lot_mode'] ?? null) ? $_POST['lot_mode'] : [];
            $rawLotQtys  = is_array($_POST['lot_qty'] ?? null) ? $_POST['lot_qty'] : [];
            $rawReasons  = is_array($_POST['fefo_override_reason'] ?? null) ? $_POST['fefo_override_reason'] : [];

            $issueOptions = [];
            if (!empty($rawIssueQty)) {
                $itemsOpt = [];
                foreach ($rawIssueQty as $itemIdKey => $qVal) {
                    $itemId = (int)$itemIdKey;
                    $qStr = trim((string)$qVal);
                    if ($itemId <= 0 || $qStr === '') {
                        continue;
                    }
                    $optRow = ['qty' => $qStr];
                    $mode = (string)($rawMode[$itemId] ?? 'fefo');
                    if ($mode === 'manual') {
                        $lotsArr = [];
                        $perLots = is_array($rawLotQtys[$itemId] ?? null) ? $rawLotQtys[$itemId] : [];
                        foreach ($perLots as $lidKey => $lQtyRaw) {
                            $lQtyStr = trim((string)$lQtyRaw);
                            if ((int)$lidKey > 0 && $lQtyStr !== '' && is_numeric($lQtyStr) && (float)$lQtyStr > 0) {
                                $lotsArr[] = [
                                    'lot_id' => (int)$lidKey,
                                    'qty'    => $lQtyStr,
                                ];
                            }
                        }
                        $optRow['lots'] = $lotsArr;
                        $optRow['fefo_override_reason'] = trim((string)($rawReasons[$itemId] ?? ''));
                    }
                    $itemsOpt[$itemId] = $optRow;
                }
                $issueOptions['items'] = $itemsOpt;
            }

            issueRequisition($id, $userId, $issueOptions);

            header('Location: ' . publicUrl('pm/inventory/requisition_view?id=' . $id));
            exit;
        } catch (PDOException $e) {
            error_log('requisition_issue.php: ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('requisition_issue.php: ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    }
}

// =============================================================================
// โหลดข้อมูล + ตั้ง http_response_code() ทั้งหมดก่อน include header.php เสมอ
// =============================================================================
$queueRows      = [];
$countByWh      = [];
$totalAllWh     = 0;
$loadError      = null;
$requisition    = null;
$forbidden      = false;
$notApproved    = false;
$previewByItem  = [];
$pickingList    = [];
$anyCanIssue    = false;
$departmentName = null;
$scanLookupJs   = [];

if ($id <= 0) {
    [$scopeSql, $scopeParams] = scopeFilter('inventory.requisition.issue', 'department_id', 'created_by', $userId);
    try {
        $rawQueue = requisitionList([
            'status'       => 'awaiting_issue',
            'scope_sql'    => $scopeSql,
            'scope_params' => $scopeParams,
        ]);

        // กรองเฉพาะคลังที่ผู้ใช้มีสิทธิ์จ่ายของจริง
        $permittedQueue = [];
        foreach ($rawQueue as $rq) {
            if (!canIssueRequisition($rq, $userId)) {
                continue;
            }
            $wid = (int)($rq['warehouse_id'] ?? 1);
            $countByWh[$wid] = ($countByWh[$wid] ?? 0) + 1;
            $totalAllWh++;
            if ($whFilter > 0 && $wid !== $whFilter) {
                continue;
            }
            $permittedQueue[] = $rq;
        }

        $qIds = array_map(fn($r) => (int)$r['id'], $permittedQueue);
        $qItemsMap = requisitionItemsByIds($qIds);

        foreach ($permittedQueue as $rq) {
            $rid = (int)$rq['id'];
            $its = $qItemsMap[$rid] ?? [];
            $remLines = 0;
            $fullReadyLines = 0;
            $someStockLines = 0;

            foreach ($its as $it) {
                $apv = bcadd((string)($it['qty_approved'] ?? '0'), '0', 3);
                $iss = bcadd((string)($it['qty_issued'] ?? '0'), '0', 3);
                $rem = bcsub($apv, $iss, 3);
                if (bccomp($rem, '0', 3) <= 0) {
                    continue;
                }
                $remLines++;
                $oh = bcadd((string)($it['wh_qty_on_hand'] ?? '0'), '0', 3);
                if (bccomp($oh, $rem, 3) >= 0) {
                    $fullReadyLines++;
                    $someStockLines++;
                } elseif (bccomp($oh, '0', 3) > 0) {
                    $someStockLines++;
                }
            }

            if ($remLines > 0 && $fullReadyLines === $remLines) {
                $rq['_readiness'] = ['key' => 'full', 'label' => 'พร้อมจ่ายครบ', 'class' => 'fl-tone-ok', 'icon' => 'fa-circle-check'];
            } elseif ($someStockLines > 0) {
                $rq['_readiness'] = ['key' => 'partial', 'label' => 'จ่ายบางส่วนได้', 'class' => 'fl-tone-warn', 'icon' => 'fa-boxes-packing'];
            } else {
                $rq['_readiness'] = ['key' => 'empty', 'label' => 'ของหมดคลัง', 'class' => 'fl-tone-bad', 'icon' => 'fa-circle-xmark'];
            }
            $rq['_item_count'] = count($its);
            $queueRows[] = $rq;
        }
    } catch (PDOException $e) {
        error_log('requisition_issue.php (load queue): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดรายการรอจ่ายได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }
} else {
    $requisition = requisitionGet($id);

    if ($requisition === null) {
        http_response_code(404);
    } elseif (!canIssueRequisition($requisition, $userId)) {
        http_response_code(403);
        $forbidden = true;
    } elseif (!in_array($requisition['status'], ['approved', 'partially_issued'], true)) {
        $notApproved = true;
    }

    if ($requisition !== null && !$forbidden && !$notApproved) {
        $whId = (int)($requisition['warehouse_id'] ?? 1);
        $simLotsByMat = [];
        $rawAllLotsByMat = [];

        foreach ($requisition['items'] as $item) {
            $itemId = (int)$item['id'];
            $matId  = (int)$item['material_id'];
            $apvDec = bcadd((string)($item['qty_approved'] ?? '0'), '0', 3);
            $issDec = bcadd((string)($item['qty_issued'] ?? '0'), '0', 3);
            $remDec = bcsub($apvDec, $issDec, 3);
            if (bccomp($remDec, '0', 3) < 0) {
                $remDec = '0.000';
            }

            $matFull = materialGet($matId);
            $barcode = $matFull['barcode'] ?? '';

            if (!isset($rawAllLotsByMat[$matId])) {
                $availLots = lotsForMaterial($matId, true, $whId, $today);
                $rawAllLotsByMat[$matId] = $availLots;
                $simLotsByMat[$matId]    = $availLots;
            }

            $scanTokens = array_values(array_filter([
                strtolower((string)$item['material_code']),
                strtolower((string)$barcode),
            ]));
            foreach ($rawAllLotsByMat[$matId] as $al) {
                if (!empty($al['lot_no'])) {
                    $scanTokens[] = strtolower((string)$al['lot_no']);
                }
            }
            $scanLookupJs[] = [
                'item_id' => $itemId,
                'code'    => (string)$item['material_code'],
                'name'    => (string)$item['material_name'],
                'tokens'  => array_values(array_unique($scanTokens)),
            ];

            if (bccomp($remDec, '0', 3) <= 0) {
                $previewByItem[$itemId] = [
                    'done'           => true,
                    'remaining_qty'  => '0.000',
                    'suggested_qty'  => '0.000',
                    'max_avail_qty'  => '0.000',
                    'ok_full'        => true,
                    'fefo_lots'      => [],
                    'available_lots' => [],
                    'shortage'       => null,
                ];
                continue;
            }

            $totalSimAvail = '0.000';
            foreach ($simLotsByMat[$matId] as $sl) {
                $totalSimAvail = bcadd($totalSimAvail, bcadd((string)$sl['qty_remaining'], '0', 3), 3);
            }

            $canTakeNow = (bccomp($totalSimAvail, $remDec, 3) < 0) ? $totalSimAvail : $remDec;
            if (bccomp($canTakeNow, '0', 3) > 0) {
                $anyCanIssue = true;
            }

            $needForSim = $canTakeNow;
            $lotsInfo = [];
            foreach ($simLotsByMat[$matId] as &$simLot) {
                if (bccomp($needForSim, '0', 3) <= 0) {
                    break;
                }
                $lotQty = bcadd((string)$simLot['qty_remaining'], '0', 3);
                if (bccomp($lotQty, '0', 3) <= 0) {
                    continue;
                }
                $take = (bccomp($lotQty, $needForSim, 3) < 0) ? $lotQty : $needForSim;
                $lotsInfo[] = [
                    'lot_id'      => (int)$simLot['id'],
                    'lot_no'      => $simLot['lot_no'] ?? ('LOT#' . (int)$simLot['id']),
                    'expiry_date' => $simLot['expiry_date'] ?? null,
                    'qty'         => $take,
                    'unit_cost'   => bcadd((string)$simLot['unit_cost'], '0', 4),
                ];
                $simLot['qty_remaining'] = bcsub($lotQty, $take, 3);
                $needForSim = bcsub($needForSim, $take, 3);
            }
            unset($simLot);

            $okFull = (bccomp($canTakeNow, $remDec, 3) === 0);
            $shortMsg = !$okFull
                ? "ค้างจ่าย " . formatQty($remDec) . " แต่คลังนี้มีพร้อมจ่ายแบบ FEFO " . formatQty($totalSimAvail) . " (สามารถจ่ายบางส่วนเท่าที่มีของก่อนได้)"
                : null;

            $previewByItem[$itemId] = [
                'done'           => false,
                'remaining_qty'  => $remDec,
                'suggested_qty'  => $canTakeNow,
                'max_avail_qty'  => $totalSimAvail,
                'ok_full'        => $okFull,
                'fefo_lots'      => $lotsInfo,
                'available_lots' => $rawAllLotsByMat[$matId],
                'shortage'       => $shortMsg,
            ];

            $pickingList[] = [
                'bin_location'  => trim((string)($item['wh_bin_location'] ?? '')) !== '' ? (string)$item['wh_bin_location'] : 'ไม่ระบุชั้นวาง',
                'material_code' => $item['material_code'],
                'material_name' => $item['material_name'],
                'unit_name'     => $item['unit_name'] ?? '-',
                'remaining_qty' => $remDec,
                'pick_qty'      => $canTakeNow,
                'fefo_lots'     => $lotsInfo,
            ];
        }

        // เรียงใบจัดของ (Picking List) ตามตำแหน่งชั้นวางในคลัง เพื่อให้เดินหยิบของรอบเดียวไม่ต้องเดินย้อน
        usort($pickingList, function (array $a, array $b): int {
            $cmp = strcmp($a['bin_location'], $b['bin_location']);
            return $cmp !== 0 ? $cmp : strcmp($a['material_code'], $b['material_code']);
        });
    }

    if ($requisition !== null && $requisition['department_id'] !== null) {
        $departmentName = getDepartmentNameById((int)$requisition['department_id']);
    }
}

$reqiStatusTh = [
    'pending'          => 'รอพิจารณา',
    'approved'         => 'อนุมัติแล้ว',
    'partially_issued' => 'จ่ายบางส่วนแล้ว',
    'rejected'         => 'ไม่อนุมัติ',
    'issued'           => 'จ่ายของครบแล้ว',
];

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .reqi-verified-row {
        background: color-mix(in srgb, var(--ok-soft-bg) 55%, transparent);
        border-radius: var(--radius-card);
        padding-left: .75rem;
        padding-right: .75rem;
    }
    @media print {
        .fl-hdr, .fl-side, .no-print { display: none !important; }
        .fl-content { padding: 0 !important; }
        .fl-box { box-shadow: none !important; }
        #reqiPickingDetails { display: block !important; }
    }
</style>

<?php if ($id <= 0): ?>
<!-- =====================================================================
     โหมดที่ 1: คิวใบเบิกรอจ่าย (แยกตามคลัง + ป้ายความพร้อมจ่าย)
     ===================================================================== -->
<div class="pm-th space-y-6">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'คลังวัสดุ', 'href' => publicUrl('pm/inventory/index')],
        ['label' => 'จ่ายของตามใบเบิก'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <div class="flex items-center gap-2.5 flex-wrap">
                <h2 class="text-xl font-bold fl-t-strong tracking-tight">จ่ายของตามใบเบิก</h2>
                <span class="fl-status fl-tone-ok pm-num">รอจ่าย <?php echo count($queueRows); ?> ใบ</span>
            </div>
            <p class="text-sm fl-t-sub mt-0.5">รายการใบเบิกที่อนุมัติแล้วและใบเบิกค้างจ่ายบางส่วนในคลังที่คุณรับผิดชอบ</p>
        </div>
        <a href="<?php echo h(publicUrl(can('inventory.material.view') ? 'pm/inventory/index' : 'pm/index')); ?>" class="cc-btn cc-btn-ghost">
            <i class="fa-solid fa-arrow-left"></i> กลับ
        </a>
    </div>

    <div class="fl-tabs overflow-x-auto pb-1" role="tablist" aria-label="กรองตามคลังวัสดุ">
        <a href="<?php echo h(publicUrl('pm/inventory/requisition_issue?wh=all')); ?>"
           class="shrink-0 <?php echo $whFilter === 0 ? 'fl-on' : ''; ?>">
            <i class="fa-solid fa-layer-group text-xs"></i>
            <span>ทุกคลังที่ดูแล</span>
            <span class="pm-num text-xs">(<?php echo (int)$totalAllWh; ?>)</span>
        </a>
        <?php foreach ($allowedWarehouses as $w):
            $wid = (int)$w['id'];
            $cnt = $countByWh[$wid] ?? 0;
            if ($cnt === 0 && $whFilter !== $wid) { continue; }
        ?>
        <a href="<?php echo h(publicUrl('pm/inventory/requisition_issue?wh=' . $wid)); ?>"
           class="shrink-0 <?php echo $whFilter === $wid ? 'fl-on' : ''; ?>">
            <i class="<?php echo h($w['icon'] ?: 'fa-solid fa-warehouse'); ?> text-xs"></i>
            <span><?php echo h($w['name_th']); ?></span>
            <span class="pm-num text-xs">(<?php echo (int)$cnt; ?>)</span>
        </a>
        <?php endforeach; ?>
    </div>

    <?php if ($error !== null): echo renderFlash('bad', $error); endif; ?>

    <?php if ($noWarehouseAccess): ?>
    <section class="fl-box">
        <div class="fl-empty">
            <i class="fa-solid fa-warehouse"></i>
            <b>ยังไม่ได้รับมอบสิทธิ์ประจำคลังวัสดุ</b>
            <p>บัญชีของคุณยังไม่ได้รับมอบหมายสิทธิ์จ่ายวัสดุประจำคลังใด กรุณาติดต่อหัวหน้าพัสดุหรือผู้ดูแลระบบเพื่อกำหนดสิทธิ์ประจำคลัง</p>
        </div>
    </section>
    <?php elseif ($loadError !== null): ?>
        <?php echo renderFlash('bad', $loadError); ?>
    <?php elseif (empty($queueRows)): ?>
    <section class="fl-box">
        <div class="fl-empty">
            <i class="fa-solid fa-inbox"></i>
            <b>ไม่มีใบเบิกรอจ่าย</b>
            <p>ไม่มีใบเบิกวัสดุที่อนุมัติแล้วหรือค้างจ่ายในคลังที่เลือกขณะนี้</p>
        </div>
    </section>
    <?php else: ?>
    <section class="fl-box">
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[820px]">
                <thead>
                    <tr>
                        <th>เลขที่เอกสาร</th>
                        <th>คลังผู้จ่าย</th>
                        <th>วันที่ขอเบิก</th>
                        <th>หน่วยงาน</th>
                        <th>วัตถุประสงค์</th>
                        <th>ความพร้อมสต็อก</th>
                        <th class="text-right">ดำเนินการ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($queueRows as $r):
                        $deptName = ($r['department_id'] !== null) ? getDepartmentNameById((int)$r['department_id']) : ($r['department_name'] ?? null);
                        $rd = $r['_readiness'];
                        $whObj = $warehouseById[(int)($r['warehouse_id'] ?? 1)] ?? null;
                    ?>
                    <tr>
                        <td class="font-semibold fl-t-strong pm-num">
                            <?php echo h($r['doc_no']); ?>
                            <?php if ($r['status'] === 'partially_issued'): ?>
                                <span class="fl-status fl-tone-warn text-[11px] ml-1">ค้างจ่ายบางส่วน</span>
                            <?php endif; ?>
                            <?php if (!empty($r['repair_id'])): ?>
                                <span class="fl-status fl-tone-brand text-[11px] ml-1"><i class="fa-solid fa-screwdriver-wrench"></i> #R<?php echo str_pad((string)(int)$r['repair_id'], 4, '0', STR_PAD_LEFT); ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="text-xs font-semibold fl-t-strong">
                                <i class="<?php echo h($whObj['icon'] ?? 'fa-solid fa-warehouse'); ?> fl-t-brand mr-1"></i>
                                <?php echo h($r['warehouse_name'] ?? 'คลังพัสดุกลาง'); ?>
                            </span>
                        </td>
                        <td><?php echo h(thaiDate($r['requested_date'], false)); ?></td>
                        <td><?php echo h($deptName ?? '-'); ?></td>
                        <td><?php echo h(mb_strimwidth((string)($r['purpose'] ?? '-'), 0, 55, '...')); ?></td>
                        <td>
                            <span class="fl-status <?php echo h($rd['class']); ?>">
                                <i class="fa-solid <?php echo h($rd['icon']); ?>"></i> <?php echo h($rd['label']); ?>
                            </span>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <div class="inline-flex items-center gap-2">
                                <a href="<?php echo h(publicUrl('pm/inventory/requisition_issue?id=' . (int)$r['id'])); ?>" class="cc-btn cc-btn-primary cc-btn-sm">
                                    <i class="fa-solid fa-truck-ramp-box"></i> จัดของ / จ่ายวัสดุ
                                </a>
                                <a href="<?php echo h(publicUrl('pm/inventory/requisition_view?id=' . (int)$r['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                                    <i class="fa-solid fa-eye"></i>
                                </a>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>
</div>

<?php else: ?>
<!-- =====================================================================
     โหมดที่ 2: หน้าจัดของ (Picking List) + เลือกล็อต FEFO/Manual + จ่ายครบหรือบางส่วน
     ===================================================================== -->
<div class="pm-th space-y-6">
    <div class="no-print">
        <?php echo renderBreadcrumb([
            ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
            ['label' => 'คลังวัสดุ', 'href' => publicUrl('pm/inventory/index')],
            ['label' => 'จ่ายของตามใบเบิก', 'href' => publicUrl('pm/inventory/requisition_issue')],
            ['label' => $requisition !== null ? $requisition['doc_no'] : 'ยืนยันจ่ายของ'],
        ]); ?>
    </div>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 no-print">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">จัดของและจ่ายวัสดุตามใบเบิก</h2>
            <p class="text-sm fl-t-sub mt-0.5">รองรับพิมพ์ใบจัดของตามชั้นวาง สแกนบาร์โค้ดตรวจหยิบ จ่ายบางส่วน (Partial Issue) และเลือกล็อตเองพร้อมบันทึกเหตุผล</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <?php if ($requisition !== null && !$forbidden && !$notApproved): ?>
            <button type="button" onclick="document.getElementById('reqiPickingDetails').open = true; window.print();" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-print"></i> พิมพ์ใบจัดของ (Picking List)
            </button>
            <?php endif; ?>
            <a href="<?php echo h(publicUrl('pm/inventory/requisition_issue')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับคิวรอจ่าย
            </a>
        </div>
    </div>

    <?php if ($forbidden): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-lock"></i>
                <b>ไม่มีสิทธิ์ดำเนินการ</b>
                <p>คุณไม่มีสิทธิ์จ่ายวัสดุตามใบเบิกฉบับนี้ หรืออยู่นอกคลังที่คุณรับผิดชอบ</p>
            </div>
        </section>
    <?php elseif ($requisition === null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-file-circle-question"></i>
                <b>ไม่พบใบเบิก</b>
                <p>ไม่พบใบเบิกตามรหัสที่ระบุ</p>
            </div>
        </section>
    <?php elseif ($notApproved): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-triangle-exclamation"></i>
                <b>ไม่สามารถจ่ายของเพิ่มได้</b>
                <p>ใบเบิกฉบับนี้มีสถานะ &ldquo;<?php echo h($reqiStatusTh[$requisition['status']] ?? $requisition['status']); ?>&rdquo; อยู่ในขณะนี้</p>
                <a href="<?php echo h(publicUrl('pm/inventory/requisition_view?id=' . (int)$requisition['id'])); ?>" class="cc-btn cc-btn-ghost mt-2">
                    <i class="fa-solid fa-eye"></i> ดูรายละเอียดใบเบิกนี้
                </a>
            </div>
        </section>
    <?php else:
        $whObj = $warehouseById[(int)($requisition['warehouse_id'] ?? 1)] ?? null;
        $whLabel = ($requisition['warehouse_code'] ?? 'WH-GEN') . ' — ' . ($requisition['warehouse_name'] ?? 'คลังพัสดุกลาง');
    ?>

    <?php if ($error !== null): echo renderFlash('bad', $error); endif; ?>

    <!-- ============= หัวเอกสาร ============= -->
    <section class="fl-box">
        <div class="fl-box-head flex-wrap gap-2">
            <div>
                <p class="text-xs fl-t-sub">ใบเบิกวัสดุเลขที่</p>
                <p class="text-2xl font-bold fl-t-strong pm-num"><?php echo h($requisition['doc_no']); ?></p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <span class="fl-status fl-tone-brand">
                    <i class="<?php echo h($whObj['icon'] ?? 'fa-solid fa-warehouse'); ?>"></i> <?php echo h($whLabel); ?>
                </span>
                <?php if ($requisition['status'] === 'partially_issued'): ?>
                <span class="fl-status fl-tone-warn"><i class="fa-solid fa-boxes-packing"></i> จ่ายบางส่วนแล้ว — รอจ่ายส่วนที่เหลือ</span>
                <?php else: ?>
                <span class="fl-status fl-tone-ok"><i class="fa-solid fa-circle-check"></i> อนุมัติแล้ว — รอจ่าย</span>
                <?php endif; ?>
            </div>
        </div>
        <div class="fl-box-body">
            <dl class="fl-details">
                <div>
                    <dt>วันที่ขอเบิก</dt>
                    <dd><?php echo h(thaiDate($requisition['requested_date'], false)); ?></dd>
                </div>
                <div>
                    <dt>หน่วยงานผู้เบิก</dt>
                    <dd><?php echo h($departmentName ?? '-'); ?></dd>
                </div>
                <div>
                    <dt>ผู้ขอเบิก</dt>
                    <dd><?php echo h($requisition['creator_name'] ?? '-'); ?></dd>
                </div>
                <div>
                    <dt>วัตถุประสงค์</dt>
                    <dd><?php echo h($requisition['purpose'] ?? '-'); ?></dd>
                </div>
            </dl>
        </div>
    </section>

    <!-- ============= ใบจัดของตามชั้นวาง (Printable Shelf Picking List) ============= -->
    <details id="reqiPickingDetails" class="fl-box">
        <summary class="fl-box-head cursor-pointer">
            <div class="flex items-center gap-2">
                <i class="fa-solid fa-map-location-dot fl-t-brand"></i>
                <h3 class="text-base font-bold fl-t-strong">ใบจัดของเรียงตามชั้นวางในคลัง (Shelf Picking List — <?php echo count($pickingList); ?> รายการ)</h3>
            </div>
            <span class="text-xs fl-t-sub no-print">คลิกเพื่อเปิดดู / พิมพ์ใบเดินหยิบของ</span>
        </summary>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[700px]">
                <thead>
                    <tr>
                        <th>ชั้นวาง / ที่เก็บ</th>
                        <th>รหัสวัสดุ</th>
                        <th>ชื่อวัสดุ</th>
                        <th>ล็อตแนะนำ (FEFO)</th>
                        <th class="fl-num">ค้างจ่าย</th>
                        <th class="fl-num">หยิบได้ตอนนี้</th>
                        <th class="text-center">เช็คหยิบ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pickingList as $pk): ?>
                    <tr>
                        <td class="font-semibold fl-t-strong"><i class="fa-solid fa-location-dot fl-t-brand mr-1"></i><?php echo h($pk['bin_location']); ?></td>
                        <td class="pm-num font-semibold"><?php echo h($pk['material_code']); ?></td>
                        <td><?php echo h($pk['material_name']); ?></td>
                        <td class="text-xs pm-num">
                            <?php if (empty($pk['fefo_lots'])): ?>
                                <span style="color:var(--danger-soft-ink);">ไม่มีล็อตพร้อมจ่าย</span>
                            <?php else: foreach ($pk['fefo_lots'] as $fl): ?>
                                <div>Lot <?php echo h($fl['lot_no']); ?> (<?php echo !empty($fl['expiry_date']) ? h(thaiDate($fl['expiry_date'], false)) : 'ไม่ระบุวันหมดอายุ'; ?>): <strong><?php echo h(formatQty($fl['qty'])); ?></strong></div>
                            <?php endforeach; endif; ?>
                        </td>
                        <td class="pm-num-r"><?php echo h(formatQty($pk['remaining_qty'])); ?> <?php echo h($pk['unit_name']); ?></td>
                        <td class="pm-num-r font-bold fl-t-strong"><?php echo h(formatQty($pk['pick_qty'])); ?> <?php echo h($pk['unit_name']); ?></td>
                        <td class="text-center"><input type="checkbox" class="w-4 h-4 rounded border fl-bd"></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </details>

    <!-- ============= แถบสแกนบาร์โค้ดตรวจของก่อนจ่าย (USB / กล้องมือถือ) ============= -->
    <section class="fl-box no-print">
        <div class="fl-box-body space-y-3">
            <div class="flex flex-col sm:flex-row sm:items-center gap-3">
                <div class="flex-1 relative">
                    <input type="text" id="reqiScanInput" class="cc-input" autocomplete="off"
                           placeholder="ยิงเครื่องสแกนบาร์โค้ด หรือพิมพ์รหัสวัสดุ / เลขล็อต แล้วกด Enter เพื่อตรวจสอบรายการหยิบ...">
                </div>
                <div class="flex items-center gap-2">
                    <button type="button" id="reqiScanCheckBtn" class="cc-btn cc-btn-ghost">
                        <i class="fa-solid fa-barcode"></i> ตรวจรหัส
                    </button>
                    <button type="button" id="reqiCamToggleBtn" class="cc-btn cc-btn-ghost">
                        <i class="fa-solid fa-camera"></i> สแกนด้วยกล้อง
                    </button>
                </div>
            </div>
            <div id="reqiScanFeedback" class="text-xs hidden"></div>
            <div id="reqiCamReader" class="hidden rounded-xl overflow-hidden border fl-bd mx-auto" style="max-width: 380px;"></div>
        </div>
    </section>

    <!-- ============= ฟอร์มจ่ายวัสดุจริง (รองรับ Partial Issue & FEFO Lot Override) ============= -->
    <form method="POST" id="reqiForm" action="<?php echo h(publicUrl('pm/inventory/requisition_issue?id=' . (int)$requisition['id'])); ?>" class="space-y-6 no-print">
        <?php echo csrfField(); ?>
        <input type="hidden" name="id" value="<?php echo (int)$requisition['id']; ?>">

        <section class="fl-box">
            <div class="fl-box-head flex-wrap gap-2">
                <div>
                    <h3><i class="fa-solid fa-dolly fl-t-brand"></i> รายการจ่ายวัสดุออกจากคลัง (<?php echo count($requisition['items']); ?>)</h3>
                    <p class="text-xs fl-t-sub mt-0.5">ใส่ 0 ในรายการที่ยังไม่มีของเพื่อจ่ายเฉพาะรายการที่มีของก่อน (ใบเบิกจะบันทึกสถานะ &ldquo;จ่ายบางส่วนแล้ว&rdquo;)</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" id="reqiFillAvailableBtn" class="cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-wand-magic-sparkles"></i> จ่ายเฉพาะที่มีของพร้อมจ่าย
                    </button>
                    <button type="button" id="reqiFillFullBtn" class="cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-check-double"></i> เติมเต็มยอดค้างจ่ายทุกแถว
                    </button>
                </div>
            </div>

            <div class="fl-box-body divide-y fl-bd">
                <?php foreach ($requisition['items'] as $item):
                    $itemId = (int)$item['id'];
                    $prev = $previewByItem[$itemId];
                    $unitName = $item['unit_name'] ?? '-';
                ?>
                <div class="py-4 space-y-3 reqi-item-block" id="reqi-item-<?php echo $itemId; ?>" data-item-id="<?php echo $itemId; ?>">
                    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-3">
                        <div class="space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-bold fl-t-strong pm-num"><?php echo h($item['material_code']); ?></span>
                                <span class="font-semibold fl-t-strong">— <?php echo h($item['material_name']); ?></span>
                                <?php if (!empty($item['wh_bin_location'])): ?>
                                <span class="fl-status fl-tone-neutral text-xs"><i class="fa-solid fa-location-dot"></i> <?php echo h($item['wh_bin_location']); ?></span>
                                <?php endif; ?>
                                <span class="reqi-verify-pill fl-status fl-tone-ok text-xs hidden"><i class="fa-solid fa-check"></i> สแกนตรงรายการแล้ว</span>
                            </div>
                            <div class="text-xs fl-t-sub flex flex-wrap items-center gap-3">
                                <span>อนุมัติ: <strong class="pm-num fl-t-strong"><?php echo h(formatQty($item['qty_approved'])); ?></strong> <?php echo h($unitName); ?></span>
                                <span>จ่ายแล้ว: <strong class="pm-num"><?php echo h(formatQty($item['qty_issued'])); ?></strong></span>
                                <span>ค้างจ่ายรอบนี้: <strong class="pm-num fl-t-brand"><?php echo h(formatQty($prev['remaining_qty'])); ?></strong> <?php echo h($unitName); ?></span>
                                <span>พร้อมจ่ายในคลัง: <strong class="pm-num"><?php echo h(formatQty($prev['max_avail_qty'])); ?></strong> <?php echo h($unitName); ?></span>
                            </div>
                        </div>

                        <?php if ($prev['done']): ?>
                        <span class="fl-status fl-tone-ok"><i class="fa-solid fa-circle-check"></i> จ่ายครบแล้ว</span>
                        <?php else: ?>
                        <div class="flex flex-wrap items-center gap-3">
                            <div class="flex items-center gap-2">
                                <label class="text-xs font-semibold fl-t-sub" for="issue_qty_<?php echo $itemId; ?>">จำนวนที่จ่ายรอบนี้:</label>
                                <input type="number"
                                       id="issue_qty_<?php echo $itemId; ?>"
                                       name="issue_qty[<?php echo $itemId; ?>]"
                                       step="0.001"
                                       min="0"
                                       max="<?php echo h($prev['remaining_qty']); ?>"
                                       value="<?php echo h(formatQty($prev['suggested_qty'])); ?>"
                                       data-remaining="<?php echo h((string)(float)$prev['remaining_qty']); ?>"
                                       data-avail="<?php echo h((string)(float)$prev['max_avail_qty']); ?>"
                                       class="cc-input pm-num-r reqi-qty-input"
                                       style="width: 8rem; font-weight: 700;">
                                <span class="text-xs fl-t-sub"><?php echo h($unitName); ?></span>
                            </div>
                            <?php if (!empty($prev['available_lots'])): ?>
                            <input type="hidden" name="lot_mode[<?php echo $itemId; ?>]" value="fefo" class="reqi-lot-mode">
                            <button type="button" class="cc-btn cc-btn-ghost cc-btn-sm reqi-toggle-manual-btn">
                                <i class="fa-solid fa-sliders"></i> เลือกล็อตเอง
                            </button>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </div>

                    <?php if (!$prev['done']): ?>
                        <?php if ($prev['shortage'] !== null): ?>
                        <p class="text-xs font-medium" style="color: var(--warn-soft-ink);">
                            <i class="fa-solid fa-triangle-exclamation"></i> <?php echo h($prev['shortage']); ?>
                        </p>
                        <?php endif; ?>

                        <!-- มุมมองแผน FEFO อัตโนมัติ -->
                        <div class="reqi-fefo-box">
                            <?php if (!empty($prev['fefo_lots'])): ?>
                            <div class="fl-table-wrap rounded-xl border fl-bd">
                                <table class="fl-table min-w-[480px]">
                                    <thead>
                                        <tr>
                                            <th>ล็อตที่จะตัดอัตโนมัติ (FEFO)</th>
                                            <th>วันหมดอายุ</th>
                                            <th class="fl-num">จำนวนตัดตัวอย่าง</th>
                                            <th class="fl-num">ต้นทุน/หน่วย</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($prev['fefo_lots'] as $lp): ?>
                                        <tr>
                                            <td class="font-medium fl-t-strong pm-num"><?php echo h($lp['lot_no']); ?></td>
                                            <td class="fl-t-sub"><?php echo !empty($lp['expiry_date']) ? h(thaiDate($lp['expiry_date'], false)) : '-'; ?></td>
                                            <td class="pm-num-r font-semibold"><?php echo h(formatQty($lp['qty'])); ?> <?php echo h($unitName); ?></td>
                                            <td class="pm-num-r fl-t-sub"><?php echo number_format((float)$lp['unit_cost'], 4); ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php endif; ?>
                        </div>

                        <!-- มุมมองเลือกล็อตเอง (Audited Manual Lot Override) -->
                        <?php if (!empty($prev['available_lots'])): ?>
                        <div class="reqi-manual-box hidden p-3.5 rounded-xl border fl-bd fl-bg-sunken space-y-3">
                            <div class="flex items-center justify-between gap-2 flex-wrap">
                                <span class="text-xs font-bold fl-t-strong"><i class="fa-solid fa-hand-pointer fl-t-brand mr-1"></i> โหมดระบุล็อตเอง (FEFO Override — บันทึกประวัติตรวจสอบ)</span>
                                <span class="text-xs fl-t-sub">ผลรวมล็อตที่ระบุ: <strong class="pm-num reqi-manual-sum">0</strong> <?php echo h($unitName); ?></span>
                            </div>
                            <div class="fl-table-wrap rounded-lg border fl-bd" style="background: var(--surface);">
                                <table class="fl-table min-w-[540px]">
                                    <thead>
                                        <tr>
                                            <th>เลขล็อต</th>
                                            <th>วันหมดอายุ</th>
                                            <th class="fl-num">คงเหลือพร้อมจ่าย</th>
                                            <th class="fl-num">ระบุจำนวนตัดล็อตนี้</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($prev['available_lots'] as $al):
                                            $alId = (int)$al['id'];
                                            $alRem = bcadd((string)$al['qty_remaining'], '0', 3);
                                        ?>
                                        <tr>
                                            <td class="pm-num font-semibold"><?php echo h($al['lot_no'] ?: ('LOT#' . $alId)); ?></td>
                                            <td class="pm-num text-xs"><?php echo !empty($al['expiry_date']) ? h(thaiDate($al['expiry_date'], false)) : '-'; ?></td>
                                            <td class="pm-num-r"><?php echo h(formatQty($alRem)); ?></td>
                                            <td class="text-right">
                                                <input type="number"
                                                       name="lot_qty[<?php echo $itemId; ?>][<?php echo $alId; ?>]"
                                                       step="0.001" min="0" max="<?php echo h($alRem); ?>"
                                                       placeholder="0"
                                                       class="cc-input pm-num-r reqi-manual-lot-input"
                                                       style="width: 7.5rem; height: 32px;">
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div class="fl-field">
                                <label class="cc-label">เหตุผลที่เลือกล็อตเองแทนลำดับ FEFO <span style="color:var(--danger-bg);">*</span></label>
                                <input type="text" name="fefo_override_reason[<?php echo $itemId; ?>]" maxlength="255"
                                       placeholder="เช่น หยิบกล่องเต็มตามขนาดบรรจุ / แพทย์ระบุล็อตต่อเนื่องสำหรับเครื่องตรวจ..."
                                       class="cc-input reqi-override-reason">
                            </div>
                        </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </section>

        <div class="flex flex-wrap items-center gap-3">
            <button type="submit" id="reqiSubmitBtn" class="cc-btn cc-btn-primary" <?php echo !$anyCanIssue ? 'disabled title="ไม่มีรายการใดมีของพร้อมจ่ายในคลัง"' : ''; ?>>
                <i class="fa-solid fa-truck-ramp-box"></i>
                <span id="reqiSubmitLabel"><?php echo !$anyCanIssue ? 'ไม่มีของพร้อมจ่ายในคลัง' : 'ยืนยันตัดจ่ายวัสดุ'; ?></span>
            </button>
            <a href="<?php echo h(publicUrl('pm/inventory/requisition_view?id=' . (int)$requisition['id'])); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-xmark"></i> ยกเลิก
            </a>
        </div>
    </form>

    <?php endif; ?>
</div>

<script src="<?php echo h(publicUrl('assets/js/html5-qrcode.min.js')); ?>"></script>
<script>
(function () {
    var SCAN_LOOKUP = <?php echo json_encode($scanLookupJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;

    function fmtQty(n) {
        return String(Math.round(n * 1000) / 1000);
    }

    var fillAvailBtn = document.getElementById('reqiFillAvailableBtn');
    if (fillAvailBtn) {
        fillAvailBtn.addEventListener('click', function () {
            document.querySelectorAll('.reqi-qty-input').forEach(function (inp) {
                var rem = parseFloat(inp.getAttribute('data-remaining')) || 0;
                var av  = parseFloat(inp.getAttribute('data-avail')) || 0;
                inp.value = fmtQty(Math.min(rem, av));
            });
        });
    }

    var fillFullBtn = document.getElementById('reqiFillFullBtn');
    if (fillFullBtn) {
        fillFullBtn.addEventListener('click', function () {
            document.querySelectorAll('.reqi-qty-input').forEach(function (inp) {
                var rem = parseFloat(inp.getAttribute('data-remaining')) || 0;
                inp.value = fmtQty(rem);
            });
        });
    }

    // สลับโหมด FEFO vs เลือกล็อตเอง (Manual Override)
    document.querySelectorAll('.reqi-item-block').forEach(function (block) {
        var toggleBtn = block.querySelector('.reqi-toggle-manual-btn');
        var modeInp   = block.querySelector('.reqi-lot-mode');
        var fefoBox   = block.querySelector('.reqi-fefo-box');
        var manualBox = block.querySelector('.reqi-manual-box');
        var mainQty   = block.querySelector('.reqi-qty-input');
        var sumLabel  = block.querySelector('.reqi-manual-sum');

        if (!toggleBtn || !modeInp || !manualBox) { return; }

        function recalcManualSum() {
            var sum = 0;
            block.querySelectorAll('.reqi-manual-lot-input').forEach(function (li) {
                var v = parseFloat(li.value);
                if (!isNaN(v) && v > 0) { sum += v; }
            });
            sum = Math.round(sum * 1000) / 1000;
            if (sumLabel) { sumLabel.textContent = fmtQty(sum); }
            if (modeInp.value === 'manual' && mainQty) {
                mainQty.value = fmtQty(sum);
            }
        }

        block.querySelectorAll('.reqi-manual-lot-input').forEach(function (li) {
            li.addEventListener('input', recalcManualSum);
        });

        toggleBtn.addEventListener('click', function () {
            var nextManual = (modeInp.value !== 'manual');
            modeInp.value = nextManual ? 'manual' : 'fefo';
            manualBox.classList.toggle('hidden', !nextManual);
            if (fefoBox) { fefoBox.classList.toggle('hidden', nextManual); }
            if (mainQty) { mainQty.readOnly = nextManual; }
            toggleBtn.innerHTML = nextManual
                ? '<i class="fa-solid fa-rotate-left"></i> กลับใช้ FEFO อัตโนมัติ'
                : '<i class="fa-solid fa-sliders"></i> เลือกล็อตเอง';
            if (nextManual) { recalcManualSum(); }
        });
    });

    // Barcode / Lot Verification
    var scanInp = document.getElementById('reqiScanInput');
    var scanFb  = document.getElementById('reqiScanFeedback');

    function handleScanCode(rawCode) {
        var code = String(rawCode || '').trim().toLowerCase();
        if (!code || !scanFb) { return; }
        var matched = SCAN_LOOKUP.find(function (row) {
            return row.tokens.indexOf(code) !== -1;
        });
        scanFb.classList.remove('hidden');
        if (matched) {
            scanFb.style.color = 'var(--ok-soft-ink)';
            scanFb.innerHTML = '<i class="fa-solid fa-circle-check"></i> พบในใบเบิกนี้: <strong>' + matched.code + ' — ' + matched.name + '</strong>';
            var blk = document.getElementById('reqi-item-' + matched.item_id);
            if (blk) {
                blk.classList.add('reqi-verified-row');
                var pill = blk.querySelector('.reqi-verify-pill');
                if (pill) { pill.classList.remove('hidden'); }
                blk.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        } else {
            scanFb.style.color = 'var(--danger-soft-ink)';
            scanFb.innerHTML = '<i class="fa-solid fa-circle-xmark"></i> รหัส "' + rawCode.replace(/[<>&"]/g, '') + '" ไม่ตรงกับรายการวัสดุหรือล็อตใดในใบเบิกนี้';
        }
    }

    if (scanInp) {
        scanInp.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                handleScanCode(scanInp.value);
                scanInp.select();
            }
        });
    }
    var scanBtn = document.getElementById('reqiScanCheckBtn');
    if (scanBtn && scanInp) {
        scanBtn.addEventListener('click', function () { handleScanCode(scanInp.value); });
    }

    var camBtn = document.getElementById('reqiCamToggleBtn');
    var camDiv = document.getElementById('reqiCamReader');
    var qrScanner = null;
    if (camBtn && camDiv) {
        camBtn.addEventListener('click', function () {
            if (typeof Html5Qrcode === 'undefined') {
                window.pmAlert('ไม่พบไลบรารีสแกนกล้องในเบราว์เซอร์นี้', 'warning');
                return;
            }
            if (qrScanner) {
                qrScanner.stop().catch(function () {}).finally(function () {
                    qrScanner = null;
                    camDiv.classList.add('hidden');
                });
                return;
            }
            camDiv.classList.remove('hidden');
            qrScanner = new Html5Qrcode('reqiCamReader');
            qrScanner.start(
                { facingMode: 'environment' },
                { fps: 10, qrbox: { width: 250, height: 140 } },
                function (decodedText) {
                    if (scanInp) { scanInp.value = decodedText; }
                    handleScanCode(decodedText);
                },
                function () {}
            ).catch(function () {
                qrScanner = null;
                camDiv.classList.add('hidden');
                window.pmAlert('ไม่สามารถเปิดกล้องได้ กรุณาอนุญาตสิทธิ์กล้องหรือใช้เครื่องยิงบาร์โค้ด USB', 'warning');
            });
        });
    }

    var reqiForm = document.getElementById('reqiForm');
    if (reqiForm) {
        reqiForm.addEventListener('submit', function (e) {
            if (reqiForm.dataset.confirmed === '1') { return; }

            var anyPositive = false;
            var isPartial = false;
            var missingOverrideReason = null;

            document.querySelectorAll('.reqi-item-block').forEach(function (blk) {
                var inp = blk.querySelector('.reqi-qty-input');
                if (!inp) { return; }
                var rem = parseFloat(inp.getAttribute('data-remaining')) || 0;
                var val = parseFloat(inp.value) || 0;
                if (val > 0) { anyPositive = true; }
                if (val + 0.0001 < rem) { isPartial = true; }

                var modeInp = blk.querySelector('.reqi-lot-mode');
                if (modeInp && modeInp.value === 'manual' && val > 0) {
                    var rInp = blk.querySelector('.reqi-override-reason');
                    if (rInp && rInp.value.trim() === '' && !missingOverrideReason) {
                        missingOverrideReason = rInp;
                    }
                }
            });

            if (!anyPositive) {
                e.preventDefault();
                window.pmAlert('กรุณาระบุจำนวนที่จะจ่ายมากกว่า 0 อย่างน้อย 1 รายการ', 'warning');
                return;
            }
            if (missingOverrideReason) {
                e.preventDefault();
                window.pmAlert('กรุณาระบุเหตุผลที่เลือกล็อตเองแทนลำดับ FEFO ให้ครบถ้วน', 'warning').then(function () {
                    missingOverrideReason.focus();
                });
                return;
            }

            e.preventDefault();
            var msg = isPartial
                ? 'ยืนยันตัดจ่ายวัสดุแบบ "จ่ายบางส่วน (Partial Issue)" ตามจำนวนที่ระบุ? รายการที่เหลือจะยังคงค้างจ่ายเพื่อจ่ายต่อในรอบถัดไป'
                : 'ยืนยันตัดจ่ายวัสดุครบทุกรายการตามใบเบิกนี้? เมื่อจ่ายแล้วจะไม่สามารถแก้ไขย้อนหลังได้';
            window.pmConfirm(msg, { title: 'ยืนยันการตัดจ่ายวัสดุ', confirmText: 'ยืนยันจ่ายของ' }).then(function (ok) {
                if (!ok) { return; }
                reqiForm.dataset.confirmed = '1';
                var btn = document.getElementById('reqiSubmitBtn');
                var label = document.getElementById('reqiSubmitLabel');
                btn.disabled = true;
                label.textContent = 'กำลังจ่ายของ...';
                reqiForm.submit();
            });
        });
    }
})();
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
