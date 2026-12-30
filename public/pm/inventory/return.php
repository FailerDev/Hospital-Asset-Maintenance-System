<?php
// public/pm/inventory/return.php — หน้าจอคืนวัสดุกลับเข้าคลัง (รองรับค้นหาด่วน แยกคลัง และระบุสภาพวัสดุที่คืน)
//
// โหลดข้อมูลและตั้ง http_response_code() ทั้งหมดก่อน include header.php เสมอ
$pageTitle = 'คืนวัสดุ';
require __DIR__ . '/../../../src/init.php';

requirePermission('inventory.receipt.create');

require_once __DIR__ . '/../../../src/modules/inventory/requisitions.php';
require_once __DIR__ . '/../../../src/modules/inventory/returns.php';
require_once __DIR__ . '/../../../src/modules/inventory/warehouses.php';

if (is_file(__DIR__ . '/_warehouse_bar.php')) {
    require_once __DIR__ . '/_warehouse_bar.php';
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$id     = isset($_GET['id']) ? (int)$_GET['id'] : (isset($_POST['id']) ? (int)$_POST['id'] : 0);

$isGlobalWh        = hasGlobalWarehouseAccess($userId);
$allowedWarehouses = userAllowedWarehouses($userId, 'inventory.receipt.create');
$noWarehouseAccess = !$isGlobalWh && empty($allowedWarehouses);

$warehouses = warehouseList(['active_only' => true]);
$warehouseById = [];
foreach ($warehouses as $w) {
    $warehouseById[(int)$w['id']] = $w;
}

$whFilter   = isset($_GET['wh']) ? (($_GET['wh'] === 'all' || $_GET['wh'] === '0') ? 0 : (int)$_GET['wh']) : 0;
if ($whFilter > 0 && !canOnWarehouse('inventory.receipt.create', $whFilter, $userId)) {
    $whFilter = 0;
}
$deptFilter = isset($_GET['dept']) ? (int)$_GET['dept'] : 0;
$qSearch    = isset($_GET['q']) ? trim((string)$_GET['q']) : '';

$error       = null;
$postedQtys  = [];
$postedConds = [];

// ---------------------------------------------------------------------------
// รับ POST บันทึกคืนวัสดุจริง พร้อมสภาพวัสดุที่คืน (good / quarantine / damaged)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawQtyPost  = is_array($_POST['qty'] ?? null) ? $_POST['qty'] : [];
    $rawCondPost = is_array($_POST['return_condition'] ?? null) ? $_POST['return_condition'] : [];
    foreach ($rawQtyPost as $k => $v) {
        $postedQtys[(int)$k] = trim((string)$v);
    }
    foreach ($rawCondPost as $k => $v) {
        $postedConds[(int)$k] = trim((string)$v);
    }

    if (!verifyCsrfToken()) {
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
    } else {
        try {
            if ($id <= 0) {
                throw new InvalidArgumentException('ไม่พบรหัสใบเบิกที่ต้องการคืนวัสดุ');
            }
            $targetReq = requisitionGet($id);
            if ($targetReq === null) {
                throw new InvalidArgumentException("ไม่พบใบเบิกรหัส {$id}");
            }
            $reqWhId = (int)($targetReq['warehouse_id'] ?? 1);
            if (!_reqMatchesScope('inventory.receipt.create', $targetReq, $userId)
                || !canOnWarehouse('inventory.receipt.create', $reqWhId, $userId)) {
                throw new RuntimeException('คุณไม่มีสิทธิ์รับคืนวัสดุสำหรับใบเบิกหรือคลังวัสดุฉบับนี้');
            }
            if (!in_array($targetReq['status'], ['issued', 'partially_issued'], true)) {
                throw new RuntimeException('คืนวัสดุได้เฉพาะใบเบิกที่มีการจ่ายวัสดุออกไปแล้วเท่านั้น');
            }

            $allowedIssueIds = [];
            foreach ($targetReq['items'] as $tItem) {
                foreach ($tItem['issues'] as $tIss) {
                    $allowedIssueIds[(int)$tIss['id']] = true;
                }
            }

            $items = [];
            foreach ($postedQtys as $issueId => $val) {
                if ($val === '') {
                    continue;
                }
                if (!preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/', $val)) {
                    throw new InvalidArgumentException("จำนวนที่คืนของรายการจ่าย #{$issueId} ไม่ใช่ตัวเลขที่ถูกต้อง (\"{$val}\")");
                }
                $cmp = bccomp($val, '0', 3);
                if ($cmp < 0) {
                    throw new InvalidArgumentException("จำนวนที่คืนของรายการจ่าย #{$issueId} ต้องไม่ติดลบ");
                }
                if ($cmp === 0) {
                    continue;
                }
                if (!isset($allowedIssueIds[$issueId])) {
                    throw new InvalidArgumentException("รายการจ่าย #{$issueId} ไม่ได้เป็นของใบเบิกฉบับนี้");
                }
                $cond = $postedConds[$issueId] ?? 'good';
                if (!in_array($cond, ['good', 'quarantine', 'damaged'], true)) {
                    $cond = 'good';
                }
                $items[] = [
                    'requisition_issue_id' => $issueId,
                    'qty'                  => $val,
                    'return_condition'     => $cond,
                ];
            }

            $returnId = returnStock(
                [
                    'warehouse_id' => $reqWhId,
                    'return_date'  => $_POST['return_date'] ?? '',
                    'note'         => $_POST['note'] ?? null,
                ],
                $items,
                $userId
            );

            header('Location: ' . publicUrl('pm/inventory/return_view?id=' . $returnId));
            exit;
        } catch (PDOException $e) {
            error_log('return.php: ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('return.php: ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    }
}

// =============================================================================
// โหลดข้อมูล + ตั้ง http_response_code() ทั้งหมดก่อน include header.php เสมอ
// =============================================================================
$queueRows      = [];
$recentReturns  = [];
$departments    = [];
$loadError      = null;
$requisition    = null;
$forbidden      = false;
$notIssued      = false;
$returnLines    = [];
$hasReturnable  = false;
$departmentName = null;

if ($id <= 0 && !$noWarehouseAccess) {
    [$scopeSql, $scopeParams] = scopeFilter('inventory.receipt.create', 'department_id', 'created_by', $userId);
    try {
        $departments = getActiveDepartments();

        $listFilter = [
            'status'       => ['issued', 'partially_issued'],
            'scope_sql'    => $scopeSql,
            'scope_params' => $scopeParams,
        ];
        if ($whFilter > 0) {
            $listFilter['warehouse_id'] = $whFilter;
        }
        $rawList = requisitionList($listFilter);

        // โหลดชื่อวัสดุและเลขล็อตของใบเบิกที่จ่ายแล้วเพื่อให้ค้นหาตามชื่อวัสดุ/ล็อตได้ทันที
        $matLotSearchByReq = [];
        if ($qSearch !== '' && !empty($rawList)) {
            $rIds = array_map(fn($r) => (int)$r['id'], $rawList);
            $ph = implode(',', array_fill(0, count($rIds), '?'));
            $sStmt = $pdo->prepare(
                "SELECT ri.requisition_id, m.code, m.name, ml.lot_no
                 FROM `requisition_items` ri
                 JOIN `materials` m ON m.id = ri.material_id
                 LEFT JOIN `requisition_issues` rqi ON rqi.requisition_item_id = ri.id
                 LEFT JOIN `material_lots` ml ON ml.id = rqi.lot_id
                 WHERE ri.requisition_id IN ({$ph})"
            );
            $sStmt->execute($rIds);
            foreach ($sStmt->fetchAll(PDO::FETCH_ASSOC) as $sr) {
                $rid = (int)$sr['requisition_id'];
                $matLotSearchByReq[$rid] = ($matLotSearchByReq[$rid] ?? '') . ' ' . $sr['code'] . ' ' . $sr['name'] . ' ' . ($sr['lot_no'] ?? '');
            }
        }

        $qLower = mb_strtolower($qSearch, 'UTF-8');
        foreach ($rawList as $r) {
            $rWhId = (int)($r['warehouse_id'] ?? 1);
            if (!canOnWarehouse('inventory.receipt.create', $rWhId, $userId)) {
                continue;
            }
            if ($deptFilter > 0 && (int)($r['department_id'] ?? 0) !== $deptFilter) {
                continue;
            }
            if ($qLower !== '') {
                $rid = (int)$r['id'];
                $hay = mb_strtolower(
                    ($r['doc_no'] ?? '') . ' '
                    . ($r['department_name'] ?? '') . ' '
                    . ($r['creator_name'] ?? '') . ' '
                    . ($r['purpose'] ?? '') . ' '
                    . ($matLotSearchByReq[$rid] ?? ''),
                    'UTF-8'
                );
                if (mb_strpos($hay, $qLower) === false) {
                    continue;
                }
            }
            $queueRows[] = $r;
        }

        $retFilter = ['limit' => 25];
        if ($whFilter > 0) {
            $retFilter['warehouse_id'] = $whFilter;
        }
        $recentReturns = returnList($retFilter);
        if (!$isGlobalWh) {
            $recentReturns = array_values(array_filter(
                $recentReturns,
                fn($ret) => canOnWarehouse('inventory.receipt.create', (int)($ret['warehouse_id'] ?? 0), $userId)
            ));
        }
    } catch (PDOException $e) {
        error_log('return.php (load queue): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดรายการใบเบิกที่จ่ายแล้วได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }
} elseif ($id > 0) {
    $requisition = requisitionGet($id);

    if ($requisition === null) {
        http_response_code(404);
    } else {
        $reqWhId = (int)($requisition['warehouse_id'] ?? 1);
        if (!canOnWarehouse('inventory.receipt.create', $reqWhId, $userId)
            || !_reqMatchesScope('inventory.receipt.create', $requisition, $userId)) {
            http_response_code(403);
            $forbidden = true;
        } elseif (!in_array($requisition['status'], ['issued', 'partially_issued'], true)) {
            $notIssued = true;
        }
    }

    if ($requisition !== null && !$forbidden && !$notIssued) {
        try {
            foreach ($requisition['items'] as $item) {
                foreach ($item['issues'] as $issue) {
                    $issuedQty  = (string)$issue['qty'];
                    $returnable = returnableQty((int)$issue['id']);
                    $returnLines[] = [
                        'issue_id'         => (int)$issue['id'],
                        'material_code'    => $item['material_code'],
                        'material_name'    => $item['material_name'],
                        'unit_name'        => $item['unit_name'],
                        'lot_no'           => $issue['lot_no'] ?? '-',
                        'expiry_date'      => $issue['expiry_date'] ?? null,
                        'issued_qty'       => $issuedQty,
                        'already_returned' => bcsub($issuedQty, $returnable, 3),
                        'returnable_qty'   => $returnable,
                    ];
                    if (bccomp($returnable, '0', 3) > 0) {
                        $hasReturnable = true;
                    }
                }
            }
        } catch (PDOException $e) {
            error_log('return.php (load returnable): ' . $e->getMessage());
            $loadError = 'ไม่สามารถคำนวณยอดที่คืนได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
            $returnLines = [];
        }
    }

    if ($requisition !== null && $requisition['department_id'] !== null) {
        $departmentName = getDepartmentNameById((int)$requisition['department_id']);
    }
}

$rtnStatusTh = [
    'pending'          => 'รอพิจารณา',
    'approved'         => 'อนุมัติแล้ว',
    'partially_issued' => 'จ่ายบางส่วนแล้ว',
    'rejected'         => 'ไม่อนุมัติ',
    'issued'           => 'จ่ายของครบแล้ว',
];

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .rtn-input-invalid { border-color: var(--danger-bg) !important; box-shadow: 0 0 0 3px color-mix(in srgb, var(--danger-bg) 16%, transparent) !important; }
</style>

<?php if ($id <= 0): ?>
<!-- =====================================================================
     โหมดที่ 1: ค้นหาและเลือกใบเบิกที่จ่ายวัสดุไปแล้วเพื่อรับคืนเข้าคลัง
     ===================================================================== -->
<div class="pm-th space-y-6">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'คลังวัสดุ', 'href' => publicUrl('pm/inventory/index')],
        ['label' => 'คืนวัสดุ'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">คืนวัสดุกลับเข้าคลัง</h2>
            <p class="text-sm fl-t-sub mt-0.5">ค้นหาใบเบิกที่จ่ายวัสดุออกไปแล้ว และระบุสภาพวัสดุที่รับคืน (สมบูรณ์เข้าล็อตเดิม / กักกันรอตรวจ QC / ชำรุดรอจำหน่าย)</p>
        </div>
        <a href="<?php echo h(publicUrl(can('inventory.material.view') ? 'pm/inventory/index' : 'pm/index')); ?>" class="cc-btn cc-btn-ghost">
            <i class="fa-solid fa-arrow-left"></i> กลับ
        </a>
    </div>

    <?php if ($noWarehouseAccess): ?>
    <section class="fl-box">
        <div class="fl-empty">
            <i class="fa-solid fa-warehouse"></i>
            <b>ยังไม่ได้รับมอบสิทธิ์ประจำคลังวัสดุ</b>
            <p>บัญชีของคุณยังไม่ได้รับมอบหมายสิทธิ์รับคืนวัสดุประจำคลังใด กรุณาติดต่อหัวหน้าพัสดุหรือผู้ดูแลระบบเพื่อกำหนดสิทธิ์ประจำคลัง</p>
        </div>
    </section>
    <?php else: ?>
    <!-- ============= แถบค้นหาและตัวกรองด่วน ============= -->
    <section class="fl-box">
        <div class="fl-box-body">
            <form method="GET" action="<?php echo h(publicUrl('pm/inventory/return')); ?>" class="grid grid-cols-1 sm:grid-cols-12 gap-3 items-end">
                <div class="sm:col-span-3 fl-field">
                    <label for="rtnFltWh" class="cc-label">คลังวัสดุ</label>
                    <select id="rtnFltWh" name="wh" class="cc-select">
                        <option value="0">ทุกคลังที่มีสิทธิ์รับคืน</option>
                        <?php foreach ($allowedWarehouses as $w): ?>
                        <option value="<?php echo (int)$w['id']; ?>" <?php echo $whFilter === (int)$w['id'] ? 'selected' : ''; ?>>
                            <?php echo h($w['code'] . ' — ' . $w['name_th']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="sm:col-span-3 fl-field">
                    <label for="rtnFltDept" class="cc-label">หน่วยงานผู้เบิก</label>
                    <select id="rtnFltDept" name="dept" class="cc-select">
                        <option value="0">ทุกหน่วยงาน</option>
                        <?php foreach ($departments as $d): ?>
                        <option value="<?php echo (int)$d['id']; ?>" <?php echo $deptFilter === (int)$d['id'] ? 'selected' : ''; ?>>
                            <?php echo h($d['name']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="sm:col-span-4 fl-field">
                    <label for="rtnFltQ" class="cc-label">ค้นหาเลขที่ใบเบิก / วัสดุ / เลขล็อต / ผู้เบิก</label>
                    <input type="search" id="rtnFltQ" name="q" value="<?php echo h($qSearch); ?>"
                           placeholder="พิมพ์เลขที่ บว. / ชื่อวัสดุ / เลขล็อต..." class="cc-input">
                </div>
                <div class="sm:col-span-2 flex items-center gap-2">
                    <button type="submit" class="cc-btn cc-btn-primary flex-1">
                        <i class="fa-solid fa-magnifying-glass"></i> ค้นหา
                    </button>
                    <?php if ($whFilter > 0 || $deptFilter > 0 || $qSearch !== ''): ?>
                    <a href="<?php echo h(publicUrl('pm/inventory/return')); ?>" class="cc-btn cc-btn-ghost" title="ล้างตัวกรอง">
                        <i class="fa-solid fa-rotate-left"></i>
                    </a>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </section>

    <?php if ($loadError !== null): ?>
        <?php echo renderFlash('bad', $loadError); ?>
    <?php elseif (empty($queueRows)): ?>
    <section class="fl-box">
        <div class="fl-empty">
            <i class="fa-solid fa-inbox"></i>
            <b>ไม่พบใบเบิกที่จ่ายวัสดุแล้วตามเงื่อนไข</b>
            <p>ลองล้างตัวกรองหรือค้นหาด้วยคำอื่น</p>
        </div>
    </section>
    <?php else: ?>
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-file-export fl-t-brand"></i> ใบเบิกที่จ่ายแล้ว (<?php echo count($queueRows); ?>)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[780px]">
                <thead>
                    <tr>
                        <th>เลขที่ใบเบิก</th>
                        <th>คลังวัสดุ</th>
                        <th>วันที่ขอเบิก</th>
                        <th>หน่วยงาน / ผู้เบิก</th>
                        <th>วัตถุประสงค์</th>
                        <th class="text-right">ดำเนินการ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($queueRows as $r):
                        $deptName = ($r['department_id'] !== null) ? getDepartmentNameById((int)$r['department_id']) : ($r['department_name'] ?? null);
                        $whObj = $warehouseById[(int)($r['warehouse_id'] ?? 1)] ?? null;
                    ?>
                    <tr>
                        <td class="font-semibold fl-t-strong pm-num">
                            <?php echo h($r['doc_no']); ?>
                            <?php if ($r['status'] === 'partially_issued'): ?>
                                <span class="fl-status fl-tone-warn text-[11px] ml-1">จ่ายบางส่วน</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="text-xs font-semibold fl-t-strong">
                                <i class="<?php echo h($whObj['icon'] ?? 'fa-solid fa-warehouse'); ?> fl-t-brand mr-1"></i>
                                <?php echo h($r['warehouse_name'] ?? 'คลังพัสดุกลาง'); ?>
                            </span>
                        </td>
                        <td><?php echo h(thaiDate($r['requested_date'], false)); ?></td>
                        <td>
                            <div><?php echo h($deptName ?? '-'); ?></div>
                            <div class="text-xs fl-t-sub"><?php echo h($r['creator_name'] ?? '-'); ?></div>
                        </td>
                        <td><?php echo h(mb_strimwidth((string)($r['purpose'] ?? '-'), 0, 55, '...')); ?></td>
                        <td class="text-right whitespace-nowrap">
                            <a href="<?php echo h(publicUrl('pm/inventory/return?id=' . (int)$r['id'])); ?>" class="cc-btn cc-btn-primary cc-btn-sm">
                                <i class="fa-solid fa-rotate-left"></i> รับคืนวัสดุ
                            </a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

    <!-- ============= ประวัติใบคืนวัสดุล่าสุด ============= -->
    <?php if ($loadError === null): ?>
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-clock-rotate-left fl-t-brand"></i> ใบคืนวัสดุล่าสุด (<?php echo count($recentReturns); ?>)</h3>
        </div>
        <?php if (empty($recentReturns)): ?>
        <div class="fl-empty">
            <i class="fa-solid fa-inbox"></i>
            <p>ยังไม่มีใบคืนวัสดุในปีงบประมาณที่กำลังดูอยู่</p>
        </div>
        <?php else: ?>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[740px]">
                <thead>
                    <tr>
                        <th>เลขที่ใบคืน</th>
                        <th>คลังที่รับคืน</th>
                        <th>วันที่คืน</th>
                        <th class="fl-num">จำนวนรายการ</th>
                        <th>ผู้รับคืน / หมายเหตุ</th>
                        <th class="text-right">รายละเอียด</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recentReturns as $ret): ?>
                    <tr>
                        <td class="font-semibold fl-t-strong pm-num"><?php echo h($ret['doc_no']); ?></td>
                        <td class="text-xs font-semibold"><?php echo h($ret['warehouse_name'] ?? 'คลังพัสดุกลาง'); ?></td>
                        <td><?php echo h(thaiDate($ret['return_date'], false)); ?></td>
                        <td class="pm-num-r"><?php echo number_format((int)$ret['item_count']); ?></td>
                        <td>
                            <div class="text-xs font-medium fl-t-strong"><?php echo h($ret['creator_name'] ?? '-'); ?></div>
                            <div class="text-xs fl-t-sub"><?php echo h($ret['note'] ?? '-'); ?></div>
                        </td>
                        <td class="text-right">
                            <a href="<?php echo h(publicUrl('pm/inventory/return_view?id=' . (int)$ret['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                                <i class="fa-solid fa-eye"></i> ดูใบคืน
                            </a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>
    <?php endif; ?>
</div>

<?php else: ?>
<!-- =====================================================================
     โหมดที่ 2: หน้าคืนวัสดุของใบเบิกฉบับเดียว + เลือกสภาพการรับคืนรายบรรทัด
     ===================================================================== -->
<div class="pm-th space-y-6">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'คลังวัสดุ', 'href' => publicUrl('pm/inventory/index')],
        ['label' => 'คืนวัสดุ', 'href' => publicUrl('pm/inventory/return')],
        ['label' => $requisition !== null ? $requisition['doc_no'] : 'คืนวัสดุตามใบเบิก'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">คืนวัสดุตามใบเบิก</h2>
            <p class="text-sm fl-t-sub mt-0.5">ระบุจำนวนที่คืนและสภาพวัสดุ — หากเลือก &ldquo;กักกันรอตรวจ QC&rdquo; หรือ &ldquo;ชำรุด&rdquo; ระบบจะแยกออกจากคิว FEFO ปกติอัตโนมัติ</p>
        </div>
        <a href="<?php echo h(publicUrl('pm/inventory/return')); ?>" class="cc-btn cc-btn-ghost">
            <i class="fa-solid fa-arrow-left"></i> กลับรายการใบเบิก
        </a>
    </div>

    <?php if ($forbidden): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-lock"></i>
                <b>ไม่มีสิทธิ์ดำเนินการ</b>
                <p>คุณไม่มีสิทธิ์รับคืนวัสดุตามใบเบิกหรือคลังวัสดุฉบับนี้</p>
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
    <?php elseif ($notIssued): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-triangle-exclamation"></i>
                <b>ไม่สามารถคืนวัสดุได้</b>
                <p>ใบเบิกฉบับนี้มีสถานะ &ldquo;<?php echo h($rtnStatusTh[$requisition['status']] ?? $requisition['status']); ?>&rdquo; ยังไม่มีรายการจ่ายออกให้รับคืน</p>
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
    <?php if ($loadError !== null): echo renderFlash('bad', $loadError); endif; ?>

    <!-- ============= หัวเอกสาร ============= -->
    <section class="fl-box">
        <div class="fl-box-head flex-wrap gap-2">
            <div>
                <p class="text-xs fl-t-sub">ใบเบิกวัสดุต้นทางเลขที่</p>
                <p class="text-2xl font-bold fl-t-strong pm-num"><?php echo h($requisition['doc_no']); ?></p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <span class="fl-status fl-tone-brand">
                    <i class="<?php echo h($whObj['icon'] ?? 'fa-solid fa-warehouse'); ?>"></i> คืนเข้า: <?php echo h($whLabel); ?>
                </span>
                <span class="fl-status fl-tone-ok" style="--tile: var(--status-issued-bg); --tone: var(--status-issued);">
                    <i class="fa-solid fa-truck-ramp-box"></i> <?php echo h($rtnStatusTh[$requisition['status']] ?? $requisition['status']); ?>
                </span>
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

    <?php if (!$hasReturnable): ?>
    <section class="fl-box">
        <div class="fl-empty">
            <i class="fa-solid fa-circle-check"></i>
            <b>คืนครบทุกรายการแล้ว</b>
            <p>ทุกรายการของใบเบิกนี้ถูกคืนครบแล้ว ไม่มีจำนวนเหลือให้คืนเพิ่ม</p>
        </div>
    </section>
    <?php else: ?>

    <!-- ============= ฟอร์มคืนวัสดุ ============= -->
    <form method="POST" id="rtnForm" action="<?php echo h(publicUrl('pm/inventory/return')); ?>" class="space-y-6">
        <?php echo csrfField(); ?>
        <input type="hidden" name="id" value="<?php echo (int)$requisition['id']; ?>">

        <section class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-rotate-left fl-t-brand"></i> รายการที่จ่ายไป (<?php echo count($returnLines); ?>)</h3>
                <button type="button" id="rtnFillAllBtn" class="cc-btn cc-btn-ghost cc-btn-sm">
                    <i class="fa-solid fa-fill-drip"></i> คืนทั้งหมดที่เหลือ
                </button>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[980px]">
                    <thead>
                        <tr>
                            <th>รหัส</th>
                            <th>ชื่อวัสดุ</th>
                            <th>เลขล็อตเดิม</th>
                            <th class="fl-num">จำนวนที่จ่าย</th>
                            <th class="fl-num">คืนไปแล้ว</th>
                            <th class="fl-num">คืนได้อีก</th>
                            <th>สภาพวัสดุที่รับคืน</th>
                            <th class="fl-num">จำนวนที่จะคืน</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($returnLines as $line):
                            $issId = (int)$line['issue_id'];
                            $canReturnLine = bccomp($line['returnable_qty'], '0', 3) > 0;
                            $selCond = $postedConds[$issId] ?? 'good';
                        ?>
                        <tr>
                            <td class="font-semibold fl-t-strong pm-num"><?php echo h($line['material_code']); ?></td>
                            <td>
                                <?php echo h($line['material_name']); ?>
                                <span class="text-xs fl-t-sub block"><?php echo h($line['unit_name'] ?? '-'); ?></span>
                            </td>
                            <td class="fl-t-sub pm-num">
                                <?php echo h($line['lot_no']); ?>
                                <span class="text-xs fl-t-sub block pm-th">หมดอายุ <?php echo !empty($line['expiry_date']) ? h(thaiDate($line['expiry_date'], false)) : '-'; ?></span>
                            </td>
                            <td class="pm-num-r"><?php echo h(formatQty($line['issued_qty'])); ?></td>
                            <td class="pm-num-r fl-t-sub"><?php echo h(formatQty($line['already_returned'])); ?></td>
                            <td class="pm-num-r font-semibold fl-t-strong"><?php echo h(formatQty($line['returnable_qty'])); ?></td>
                            <td>
                                <?php if ($canReturnLine): ?>
                                <select name="return_condition[<?php echo $issId; ?>]" class="cc-select" style="min-width: 210px;">
                                    <option value="good" <?php echo $selCond === 'good' ? 'selected' : ''; ?>>สภาพสมบูรณ์ (คืนล็อตเดิมพร้อมจ่าย)</option>
                                    <option value="quarantine" <?php echo $selCond === 'quarantine' ? 'selected' : ''; ?>>กักกันรอตรวจ QC / Cold-chain</option>
                                    <option value="damaged" <?php echo $selCond === 'damaged' ? 'selected' : ''; ?>>ชำรุด / เสื่อมสภาพ (รอจำหน่าย)</option>
                                </select>
                                <?php else: ?>
                                <span class="fl-t-sub">-</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-right">
                                <?php if ($canReturnLine): ?>
                                <div class="inline-flex flex-col items-end">
                                    <input
                                        type="number"
                                        class="cc-input pm-num-r rtn-qty-input"
                                        style="width: 8.5rem;"
                                        name="qty[<?php echo $issId; ?>]"
                                        min="0"
                                        max="<?php echo h($line['returnable_qty']); ?>"
                                        step="0.001"
                                        placeholder="0"
                                        value="<?php echo h($postedQtys[$issId] ?? ''); ?>"
                                        data-max="<?php echo h($line['returnable_qty']); ?>"
                                    >
                                    <span class="rtn-line-err text-xs mt-1 hidden" style="color: var(--danger-soft-ink);">เกินยอดที่คืนได้ (สูงสุด <?php echo h(formatQty($line['returnable_qty'])); ?>)</span>
                                </div>
                                <?php else: ?>
                                <span class="fl-status fl-tone-neutral">คืนครบแล้ว</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="fl-box">
            <div class="fl-box-body grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div class="fl-field">
                    <label class="cc-label" for="rtnReturnDate">วันที่รับคืน</label>
                    <input type="date" id="rtnReturnDate" name="return_date" class="cc-input pm-num"
                           value="<?php echo h($_POST['return_date'] ?? date('Y-m-d')); ?>" required>
                </div>
                <div class="fl-field sm:col-span-2">
                    <label class="cc-label" for="rtnNote">หมายเหตุการรับคืน (เช่น อุณหภูมิขณะส่งคืนยา/น้ำยา หรือสาเหตุการคืน)</label>
                    <input type="text" id="rtnNote" name="note" class="cc-input"
                           value="<?php echo h($_POST['note'] ?? ''); ?>" maxlength="500"
                           placeholder="ระบุหมายเหตุ (ถ้ามี)">
                </div>
            </div>
        </section>

        <div class="flex items-center gap-3">
            <button type="submit" id="rtnSubmitBtn" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-rotate-left"></i>
                <span id="rtnSubmitLabel">บันทึกใบคืนวัสดุ</span>
            </button>
            <a href="<?php echo h(publicUrl('pm/inventory/requisition_view?id=' . (int)$requisition['id'])); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-xmark"></i> ยกเลิก
            </a>
        </div>
    </form>

    <?php endif; ?>
    <?php endif; ?>
</div>
<script>
function rtnValidateInput(input) {
    var max = parseFloat(input.getAttribute('data-max'));
    var val = parseFloat(input.value);
    var invalid = !isNaN(val) && !isNaN(max) && val > max;
    input.classList.toggle('rtn-input-invalid', invalid);
    var err = input.parentElement ? input.parentElement.querySelector('.rtn-line-err') : null;
    if (err) { err.classList.toggle('hidden', !invalid); }
    return !invalid;
}

document.querySelectorAll('.rtn-qty-input').forEach(function (input) {
    input.addEventListener('input', function () { rtnValidateInput(input); });
});

var rtnFillAllBtn = document.getElementById('rtnFillAllBtn');
if (rtnFillAllBtn) {
    rtnFillAllBtn.addEventListener('click', function () {
        document.querySelectorAll('.rtn-qty-input').forEach(function (input) {
            input.value = input.getAttribute('data-max') || '';
            rtnValidateInput(input);
        });
    });
}

var rtnForm = document.getElementById('rtnForm');
if (rtnForm) {
    rtnForm.addEventListener('submit', function (e) {
        if (rtnForm.dataset.confirmed === '1') { return; }
        var firstBad = null;
        document.querySelectorAll('.rtn-qty-input').forEach(function (input) {
            if (!rtnValidateInput(input) && !firstBad) { firstBad = input; }
        });
        if (firstBad) {
            e.preventDefault();
            firstBad.focus();
            window.pmAlert('มีรายการที่กรอกจำนวนคืนเกินยอดที่คืนได้ กรุณาตรวจสอบช่องที่เน้นสีแดง', 'warning');
            return;
        }
        e.preventDefault();
        window.pmConfirm(
            'ยืนยันบันทึกคืนวัสดุกลับเข้าคลังตามสภาพที่ระบุ? เมื่อบันทึกแล้วจะไม่สามารถแก้ไขย้อนหลังได้',
            { title: 'ยืนยันการคืนวัสดุ', confirmText: 'บันทึกคืนวัสดุ' }
        ).then(function (ok) {
            if (!ok) { return; }
            rtnForm.dataset.confirmed = '1';
            var btn = document.getElementById('rtnSubmitBtn');
            var label = document.getElementById('rtnSubmitLabel');
            btn.disabled = true;
            label.textContent = 'กำลังบันทึก...';
            rtnForm.submit();
        });
    });
}
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
