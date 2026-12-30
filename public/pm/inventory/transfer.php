<?php
// public/pm/inventory/transfer.php — โอนวัสดุระหว่างคลัง (ใบโอนวัสดุ อน.)
// รองรับโอนจากคลังใหญ่ -> คลังย่อยหน้างาน / รพ.สต. เครือข่าย CUP / ระหว่างคลัง
// สืบทอดเลขล็อต (lot_no), วันหมดอายุ (expiry_date), ต้นทุนต่อหน่วย (unit_cost) และ parent_lot_id อัตโนมัติ
$pageTitle = 'โอนวัสดุระหว่างคลัง';
require __DIR__ . '/../../../src/init.php';

requirePermission('inventory.requisition.issue|inventory.requisition.create');

require_once __DIR__ . '/../../../src/modules/inventory/transfers.php';
require_once __DIR__ . '/../../../src/modules/inventory/warehouses.php';
require_once __DIR__ . '/../../../src/modules/inventory/materials.php';
require_once __DIR__ . '/../../../src/modules/inventory/lots.php';
require_once __DIR__ . '/../../../src/modules/shared/doc_number.php';
require_once __DIR__ . '/../../../src/modules/shared/master_data.php';

if (is_file(__DIR__ . '/_warehouse_bar.php')) {
    require_once __DIR__ . '/_warehouse_bar.php';
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function trnStatusMeta(string $status): array
{
    static $map = [
        'draft'     => ['label' => 'ร่างคำขอโอน',        'class' => 'fl-tone-neutral', 'icon' => 'fa-file-pen'],
        'pending'   => ['label' => 'รอยืนยันโอนจ่าย',     'class' => 'fl-tone-warn',    'icon' => 'fa-hourglass-half'],
        'completed' => ['label' => 'โอนเข้าคลังปลายทางแล้ว', 'class' => 'fl-tone-ok',      'icon' => 'fa-circle-check'],
        'cancelled' => ['label' => 'ยกเลิกใบโอน',        'class' => 'fl-tone-bad',     'icon' => 'fa-ban'],
    ];
    return $map[$status] ?? ['label' => $status, 'class' => 'fl-tone-info', 'icon' => 'fa-circle-question'];
}

function trnKindLabel(string $kind): string
{
    static $map = [
        'main' => 'คลังใหญ่',
        'sub'  => 'คลังย่อยหน้างาน',
        'pcu'  => 'คลัง รพ.สต. เครือข่าย',
    ];
    return $map[$kind] ?? $kind;
}

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$id     = isset($_GET['id']) ? (int)$_GET['id'] : (isset($_POST['id']) ? (int)$_POST['id'] : 0);
$today  = date('Y-m-d');

$isGlobalWh            = hasGlobalWarehouseAccess($userId);
$allowedViewWarehouses = userAllowedWarehouses($userId, 'inventory.material.view');
$allowedIssueWarehouses = userAllowedWarehouses($userId, 'inventory.requisition.issue');
$noWarehouseAccess     = !$isGlobalWh && empty($allowedViewWarehouses) && empty($allowedIssueWarehouses);

$activeWhSel = activeWarehouseSelection($userId, true);
if ($activeWhSel === 0) {
    $activeWhSel = null;
}
$allWarehouses = warehouseList(['active_only' => true]);
$warehouseById = [];
foreach ($allWarehouses as $w) {
    $warehouseById[(int)$w['id']] = $w;
}

$defaultFromWh = ($activeWhSel !== null && $activeWhSel > 0)
    ? $activeWhSel
    : (int)defaultWarehouseIdForUser($userId);
if ($defaultFromWh <= 0 && !empty($allowedIssueWarehouses)) {
    $defaultFromWh = (int)$allowedIssueWarehouses[0]['id'];
} elseif ($defaultFromWh <= 0 && !empty($allowedViewWarehouses)) {
    $defaultFromWh = (int)$allowedViewWarehouses[0]['id'];
}

$error = null;
$successMsg = $_SESSION['trn_flash'] ?? null;
unset($_SESSION['trn_flash']);

$postedHeader = [
    'from_warehouse_id' => isset($_GET['from_warehouse_id']) && (int)$_GET['from_warehouse_id'] > 0
        ? (int)$_GET['from_warehouse_id']
        : $defaultFromWh,
    'to_warehouse_id'   => isset($_GET['to_warehouse_id']) ? (int)$_GET['to_warehouse_id'] : 0,
    'transfer_date'     => $today,
    'note'              => '',
];
$postedItems = [];

// ---------------------------------------------------------------------------
// รับ POST (create / complete / cancel) ก่อน include header.php เสมอ (PRG)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken()) {
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
    } elseif ($action === 'create') {
        $fromWhId = (int)($_POST['from_warehouse_id'] ?? 0);
        $toWhId   = (int)($_POST['to_warehouse_id'] ?? 0);
        $trnDate  = trim((string)($_POST['transfer_date'] ?? $today));
        $note     = trim((string)($_POST['note'] ?? ''));
        $submitMode = (string)($_POST['submit_mode'] ?? 'pending');
        $autoComplete = ($submitMode === 'complete_now');

        $postedHeader = [
            'from_warehouse_id' => $fromWhId,
            'to_warehouse_id'   => $toWhId,
            'transfer_date'     => $trnDate,
            'note'              => $note,
        ];

        $rawMatIds  = is_array($_POST['material_id'] ?? null) ? $_POST['material_id'] : [];
        $rawUnitIds = is_array($_POST['input_unit_id'] ?? null) ? $_POST['input_unit_id'] : [];
        $rawQtys    = is_array($_POST['input_qty'] ?? null) ? $_POST['input_qty'] : [];
        $rawNotes   = is_array($_POST['item_note'] ?? null) ? $_POST['item_note'] : [];
        $rowCount   = max(count($rawMatIds), count($rawQtys));

        for ($i = 0; $i < $rowCount; $i++) {
            $mRaw = trim((string)($rawMatIds[$i] ?? ''));
            $qRaw = trim((string)($rawQtys[$i] ?? ''));
            $uRaw = trim((string)($rawUnitIds[$i] ?? ''));
            $nRaw = trim((string)($rawNotes[$i] ?? ''));
            if ($mRaw === '' && $qRaw === '') {
                continue;
            }
            $postedItems[] = [
                'material_id'   => ($mRaw !== '' && (int)$mRaw > 0) ? (int)$mRaw : 0,
                'input_unit_id' => ($uRaw !== '' && (int)$uRaw > 0) ? (int)$uRaw : null,
                'input_qty'     => $qRaw,
                'note'          => $nRaw,
            ];
        }

        try {
            if ($autoComplete) {
                if (!canOnWarehouse('inventory.requisition.issue', $fromWhId, $userId)) {
                    throw new RuntimeException('คุณไม่มีสิทธิ์ตัดจ่ายโอนออกจากคลังต้นทางที่เลือก (สามารถบันทึกเป็นคำขอโอนรอดำเนินการแทนได้)');
                }
            } elseif (!$isGlobalWh) {
                $canTouchFrom = canOnWarehouse('inventory.requisition.issue|inventory.material.view', $fromWhId, $userId);
                $canTouchTo   = canOnWarehouse('inventory.requisition.issue|inventory.material.view', $toWhId, $userId);
                if (!$canTouchFrom && !$canTouchTo) {
                    throw new RuntimeException('คุณไม่มีสิทธิ์สร้างคำขอโอนระหว่างคลังที่ไม่ได้รับมอบหมาย');
                }
            }
            $newId = createStockTransfer(
                [
                    'from_warehouse_id' => $fromWhId,
                    'to_warehouse_id'   => $toWhId,
                    'transfer_date'     => $trnDate,
                    'status'            => 'pending',
                    'note'              => $note,
                ],
                $postedItems,
                $userId,
                $autoComplete
            );
            $_SESSION['trn_flash'] = $autoComplete
                ? 'ดำเนินการโอนจ่ายและรับเข้าคลังปลายทางพร้อมสืบทอดล็อตเรียบร้อยแล้ว'
                : 'บันทึกคำขอโอนวัสดุระหว่างคลังเรียบร้อยแล้ว (รอยืนยันโอนจ่าย)';
            header('Location: ' . publicUrl('pm/inventory/transfer?id=' . $newId));
            exit;
        } catch (PDOException $e) {
            error_log('transfer.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('transfer.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'complete') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            $trnRow = transferGet($id);
            if ($trnRow === null) {
                throw new InvalidArgumentException("ไม่พบใบโอนวัสดุรหัส {$id}");
            }
            if (!canOnWarehouse('inventory.requisition.issue', (int)$trnRow['from_warehouse_id'], $userId)) {
                throw new RuntimeException('คุณไม่มีสิทธิ์ยืนยันการโอนจ่ายออกจากคลังต้นทางของใบโอนนี้');
            }
            $res = completeStockTransfer($id, $userId);
            $_SESSION['trn_flash'] = 'ยืนยันโอนจ่ายและรับเข้าคลังปลายทางเรียบร้อยแล้ว เลขที่เอกสาร ' . ($res['doc_no'] ?? '');
            header('Location: ' . publicUrl('pm/inventory/transfer?id=' . $id));
            exit;
        } catch (PDOException $e) {
            error_log('transfer.php (complete): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('transfer.php (complete): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'cancel') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            $trnRow = transferGet($id);
            if ($trnRow === null) {
                throw new InvalidArgumentException("ไม่พบใบโอนวัสดุรหัส {$id}");
            }
            $isCreator = ($userId !== null && (int)($trnRow['created_by'] ?? 0) === $userId);
            if (!$isCreator && !canOnWarehouse('inventory.requisition.issue', (int)$trnRow['from_warehouse_id'], $userId)) {
                throw new RuntimeException('คุณไม่มีสิทธิ์ยกเลิกใบโอนวัสดุฉบับนี้');
            }
            if (!cancelStockTransfer($id, $userId)) {
                throw new RuntimeException('ไม่สามารถยกเลิกใบโอนนี้ได้ (อาจดำเนินการโอนหรือยกเลิกไปแล้ว)');
            }
            $_SESSION['trn_flash'] = 'ยกเลิกใบโอนวัสดุเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/inventory/transfer?id=' . $id));
            exit;
        } catch (PDOException $e) {
            error_log('transfer.php (cancel): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('transfer.php (cancel): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } else {
        $error = 'คำสั่งไม่ถูกต้อง';
    }
}

// =============================================================================
// โหลดข้อมูลแสดงผล + ตั้ง http_response_code() ก่อน include header.php เสมอ
// =============================================================================
$loadError     = null;
$transfer      = null;
$forbidden     = false;
$transfersList = [];
$docNoPreview  = null;
$materialsJs   = [];
$whStockMap    = [];
$whLotsMap     = [];
$canCompleteDetail = false;
$canCancelDetail   = false;
$detailFefoPreview = [];

$fltFromWh = isset($_GET['from_wh']) ? (int)$_GET['from_wh'] : 0;
$fltToWh   = isset($_GET['to_wh'])   ? (int)$_GET['to_wh']   : 0;
$fltStatus = isset($_GET['status'])  ? trim((string)$_GET['status']) : '';

if ($id <= 0 && !$noWarehouseAccess) {
    try {
        $docNoPreview = peekDocNo('trn');
    } catch (Throwable $e) {
        error_log('transfer.php (peekDocNo): ' . $e->getMessage());
    }

    try {
        $listFilter = ['limit' => 60];
        if ($fltFromWh > 0) {
            $listFilter['from_warehouse_id'] = $fltFromWh;
        }
        if ($fltToWh > 0) {
            $listFilter['to_warehouse_id'] = $fltToWh;
        }
        if ($fltFromWh <= 0 && $fltToWh <= 0 && $activeWhSel !== null && $activeWhSel > 0) {
            $listFilter['warehouse_id'] = $activeWhSel;
        }
        if (in_array($fltStatus, ['draft', 'pending', 'completed', 'cancelled'], true)) {
            $listFilter['status'] = $fltStatus;
        }
        $transfersList = transferList($listFilter);
        if (!$isGlobalWh) {
            $transfersList = array_values(array_filter($transfersList, function (array $tr) use ($userId): bool {
                $isOwn = ($userId !== null && (int)($tr['created_by'] ?? 0) === $userId);
                return $isOwn
                    || canOnWarehouse('inventory.material.view|inventory.requisition.issue', (int)$tr['from_warehouse_id'], $userId)
                    || canOnWarehouse('inventory.material.view|inventory.requisition.issue', (int)$tr['to_warehouse_id'], $userId);
            }));
        }

        $unitMap = array_column(masterList('units', true), 'name_th', 'id');
        $activeMaterials = materialList(['is_active' => 1]);

        // โหลดยอดคงเหลือรายคลังในคำสั่งเดียว
        $wmStmt = $pdo->query("SELECT warehouse_id, material_id, qty_on_hand FROM `warehouse_materials` WHERE qty_on_hand > 0");
        foreach ($wmStmt->fetchAll(PDO::FETCH_ASSOC) as $wmRow) {
            $wKey = (int)$wmRow['warehouse_id'];
            $mKey = (int)$wmRow['material_id'];
            $whStockMap[$wKey][$mKey] = (float)$wmRow['qty_on_hand'];
        }

        // โหลดหน่วยบรรจุทั้งหมดในคำสั่งเดียว
        $muByMat = [];
        $muStmt = $pdo->query(
            "SELECT mu.material_id, mu.unit_id, mu.conversion_factor, u.name_th AS unit_name
             FROM `material_units` mu
             JOIN `units` u ON u.id = mu.unit_id
             ORDER BY mu.conversion_factor ASC"
        );
        foreach ($muStmt->fetchAll(PDO::FETCH_ASSOC) as $muRow) {
            $muByMat[(int)$muRow['material_id']][] = [
                'unit_id' => (int)$muRow['unit_id'],
                'name'    => (string)$muRow['unit_name'],
                'factor'  => (float)$muRow['conversion_factor'],
            ];
        }

        // โหลดล็อตที่พร้อมโอน (FEFO) ทั้งหมดในคำสั่งเดียวเพื่อแสดงตัวอย่างล็อตสดฝั่ง JS
        $lotStmt = $pdo->prepare(
            "SELECT id, warehouse_id, material_id, lot_no, expiry_date, qty_remaining, unit_cost
             FROM `material_lots`
             WHERE is_available = 1 AND lot_status = 'available'
               AND (COALESCE(in_use_expiry_date, expiry_date) IS NULL OR COALESCE(in_use_expiry_date, expiry_date) >= ?)
             ORDER BY expiry_sort ASC, received_date ASC, id ASC"
        );
        $lotStmt->execute([$today]);
        foreach ($lotStmt->fetchAll(PDO::FETCH_ASSOC) as $lRow) {
            $k = (int)$lRow['warehouse_id'] . '_' . (int)$lRow['material_id'];
            $whLotsMap[$k][] = [
                'id'     => (int)$lRow['id'],
                'lot_no' => (string)($lRow['lot_no'] ?? '-'),
                'exp'    => $lRow['expiry_date'] !== null ? thaiDate($lRow['expiry_date'], false) : '-',
                'qty'    => (float)$lRow['qty_remaining'],
                'cost'   => (float)$lRow['unit_cost'],
            ];
        }

        foreach ($activeMaterials as $m) {
            $mid = (int)$m['id'];
            $baseUnitId = $m['unit_id'] !== null ? (int)$m['unit_id'] : 0;
            $baseUnitName = $baseUnitId > 0 ? ($unitMap[$baseUnitId] ?? 'หน่วย') : 'หน่วย';
            $materialsJs[] = [
                'id'           => $mid,
                'code'         => (string)$m['code'],
                'name'         => (string)$m['name'],
                'generic'      => (string)($m['generic_name'] ?? ''),
                'base_unit_id' => $baseUnitId,
                'base_unit'    => $baseUnitName,
                'packs'        => $muByMat[$mid] ?? [],
            ];
        }
    } catch (PDOException $e) {
        error_log('transfer.php (load list): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดข้อมูลการโอนวัสดุระหว่างคลังได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }
} elseif ($id > 0) {
    try {
        $transfer = transferGet($id);
    } catch (PDOException $e) {
        error_log('transfer.php (load detail): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดใบโอนวัสดุนี้ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }

    if ($loadError === null && $transfer === null) {
        http_response_code(404);
    } elseif ($transfer !== null && !$isGlobalWh) {
        $isOwnTrn = ($userId !== null && (int)($transfer['created_by'] ?? 0) === $userId);
        $canViewTrn = $isOwnTrn
            || canOnWarehouse('inventory.material.view|inventory.requisition.issue', (int)$transfer['from_warehouse_id'], $userId)
            || canOnWarehouse('inventory.material.view|inventory.requisition.issue', (int)$transfer['to_warehouse_id'], $userId);
        if (!$canViewTrn) {
            http_response_code(403);
            $forbidden = true;
            $transfer  = null;
        }
    }

    if ($transfer !== null) {
        $isPending = in_array($transfer['status'], ['pending', 'draft'], true);
        $fromWhId = (int)$transfer['from_warehouse_id'];
        $canCompleteDetail = $isPending && canOnWarehouse('inventory.requisition.issue', $fromWhId, $userId);
        $isCreator = ($userId !== null && (int)($transfer['created_by'] ?? 0) === $userId);
        $canCancelDetail = $isPending && ($isCreator || canOnWarehouse('inventory.requisition.issue', $fromWhId, $userId));

        if ($isPending) {
            foreach ($transfer['items'] as $it) {
                $itemId = (int)$it['id'];
                try {
                    $plan = allocateFefo((int)$it['material_id'], $it['qty'], $fromWhId, (string)$transfer['transfer_date']);
                    $planDetailed = [];
                    foreach ($plan as $pl) {
                        $lRow = lotGet((int)$pl['lot_id']);
                        $planDetailed[] = [
                            'lot_id'      => (int)$pl['lot_id'],
                            'lot_no'      => $lRow['lot_no'] ?? '-',
                            'expiry_date' => $lRow['expiry_date'] ?? null,
                            'qty'         => $pl['qty'],
                            'unit_cost'   => $pl['unit_cost'],
                        ];
                    }
                    $detailFefoPreview[$itemId] = ['ok' => true, 'lots' => $planDetailed, 'error' => null];
                } catch (Throwable $e) {
                    $detailFefoPreview[$itemId] = ['ok' => false, 'lots' => [], 'error' => $e->getMessage()];
                }
            }
        }
    }
}

$displayItems = $postedItems;
if (!$displayItems) {
    $displayItems = [['material_id' => 0, 'input_unit_id' => null, 'input_qty' => '', 'note' => '']];
}

$canIssueAnyWarehouse = false;
foreach ($allWarehouses as $w) {
    if (canOnWarehouse('inventory.requisition.issue', (int)$w['id'], $userId)) {
        $canIssueAnyWarehouse = true;
        break;
    }
}

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .pm-details-summary { cursor: pointer; list-style: none; }
    .pm-details-summary::-webkit-details-marker { display: none; }
    .pm-details-summary::marker { content: ""; }
    .pm-details-chevron { color: var(--ink-subtle); transition: transform .18s ease; margin-left: auto; }
    details[open] > .pm-details-summary .pm-details-chevron { transform: rotate(180deg); }
    .trn-combo-wrap { position: relative; }
    .trn-combo-list {
        position: fixed; z-index: 9999;
        background: var(--surface); border: 1px solid var(--card-border); border-radius: var(--radius-btn);
        box-shadow: var(--shadow-hover); max-height: 18rem; overflow-y: auto;
    }
    .trn-combo-opt {
        display: flex; align-items: center; justify-content: space-between; gap: .75rem;
        padding: .55rem .85rem; cursor: pointer; font-size: .85rem; border-bottom: 1px solid var(--border);
    }
    .trn-combo-opt:last-child { border-bottom: 0; }
    .trn-combo-opt:hover, .trn-combo-opt.is-active { background: var(--sunken); }
    @media print {
        .fl-hdr, .fl-side, .no-print { display: none !important; }
        .fl-content { padding: 0 !important; }
        .fl-box { box-shadow: none !important; }
    }
</style>

<?php if ($id <= 0): ?>
<div class="pm-th space-y-6">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'คลังวัสดุ', 'href' => publicUrl('pm/inventory/index')],
        ['label' => 'โอนวัสดุระหว่างคลัง'],
    ]); ?>

    <?php if (function_exists('renderWarehouseContextBar')): ?>
        <?php echo renderWarehouseContextBar(['allow_all' => true]); ?>
    <?php endif; ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">โอนวัสดุระหว่างคลัง (ใบโอน อน.)</h2>
            <p class="text-sm fl-t-sub mt-0.5">กระจายสต็อกจากคลังใหญ่สู่คลังย่อยห้องจ่ายยา หอผู้ป่วย และ รพ.สต. เครือข่าย — สืบทอดเลขล็อต วันหมดอายุ และต้นทุนจริงอัตโนมัติ</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <?php if ($docNoPreview !== null): ?>
            <span class="fl-status fl-tone-brand">
                <i class="fa-solid fa-hashtag"></i> เลขที่ตัวอย่าง: <span class="pm-num"><?php echo h($docNoPreview); ?></span>
            </span>
            <?php endif; ?>
            <a href="<?php echo h(publicUrl('pm/inventory/index')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกคลังวัสดุ
            </a>
        </div>
    </div>

    <?php if ($successMsg !== null): echo renderFlash('ok', $successMsg); endif; ?>
    <?php if ($error !== null): echo renderFlash('bad', $error); endif; ?>
    <?php if ($loadError !== null): echo renderFlash('bad', $loadError); endif; ?>

    <?php if ($noWarehouseAccess): ?>
    <section class="fl-box">
        <div class="fl-empty">
            <i class="fa-solid fa-warehouse"></i>
            <b>ยังไม่ได้รับมอบสิทธิ์ประจำคลังวัสดุ</b>
            <p>บัญชีของคุณยังไม่ได้รับมอบหมายให้เข้าถึงคลังวัสดุใด กรุณาติดต่อหัวหน้าพัสดุหรือผู้ดูแลระบบเพื่อกำหนดสิทธิ์ประจำคลัง</p>
        </div>
    </section>
    <?php else: ?>
    <!-- ============= ฟอร์มสร้างใบโอนวัสดุระหว่างคลัง ============= -->
    <details id="trnCreateDetails" class="fl-box" <?php echo ($error !== null || isset($_GET['new']) || empty($transfersList)) ? 'open' : ''; ?>>
        <summary class="fl-box-head pm-details-summary">
            <div class="flex items-center gap-3">
                <i class="fa-solid fa-right-left fl-t-brand"></i>
                <div>
                    <h3 class="text-base font-bold fl-t-strong">สร้างใบโอนวัสดุระหว่างคลัง</h3>
                    <p class="text-xs fl-t-sub">เลือกคลังต้นทางและคลังปลายทาง — ระบบจะตัดล็อตแบบ FEFO จากต้นทางและสร้างล็อตลูกพร้อมวันหมดอายุเดิมที่ปลายทาง</p>
                </div>
            </div>
            <i class="fa-solid fa-chevron-down pm-details-chevron" aria-hidden="true"></i>
        </summary>

        <form method="POST" id="trnForm" action="<?php echo h(publicUrl('pm/inventory/transfer')); ?>" class="fl-box-body space-y-5">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="create">
            <input type="hidden" name="submit_mode" id="trnSubmitMode" value="pending">

            <!-- ทางลัดเส้นทางโอนที่ใช้บ่อยในโรงพยาบาล -->
            <div class="flex flex-wrap items-center gap-2 pb-3 border-b fl-bd">
                <span class="text-xs font-semibold fl-t-sub"><i class="fa-solid fa-bolt"></i> เส้นทางโอนด่วน:</span>
                <button type="button" class="cc-btn cc-btn-ghost cc-btn-sm trn-preset-btn" data-from="2" data-to="8">
                    <i class="fa-solid fa-pills"></i> คลังยา <i class="fa-solid fa-arrow-right text-[10px]"></i> ห้องจ่ายยา OPD/ER
                </button>
                <button type="button" class="cc-btn cc-btn-ghost cc-btn-sm trn-preset-btn" data-from="2" data-to="10">
                    <i class="fa-solid fa-house-medical"></i> คลังยา <i class="fa-solid fa-arrow-right text-[10px]"></i> รพ.สต. เครือข่าย CUP
                </button>
                <button type="button" class="cc-btn cc-btn-ghost cc-btn-sm trn-preset-btn" data-from="4" data-to="9">
                    <i class="fa-solid fa-kit-medical"></i> คลังเวชภัณฑ์ฯ <i class="fa-solid fa-arrow-right text-[10px]"></i> คลังย่อยหอผู้ป่วยใน (IPD)
                </button>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-12 gap-4 items-end">
                <div class="md:col-span-5 fl-field">
                    <label for="f_from_wh" class="cc-label">คลังต้นทาง (ผู้โอนจ่าย) <span style="color:var(--danger-bg);">*</span></label>
                    <select id="f_from_wh" name="from_warehouse_id" required class="cc-select">
                        <?php foreach ($allWarehouses as $w): ?>
                        <option value="<?php echo (int)$w['id']; ?>"
                                data-can-issue="<?php echo canOnWarehouse('inventory.requisition.issue', (int)$w['id'], $userId) ? '1' : '0'; ?>"
                                <?php echo (int)$postedHeader['from_warehouse_id'] === (int)$w['id'] ? 'selected' : ''; ?>>
                            <?php echo h('[' . trnKindLabel((string)$w['warehouse_kind']) . '] ' . $w['code'] . ' — ' . $w['name_th']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="md:col-span-2 flex justify-center pb-2">
                    <span class="fl-status fl-tone-brand">
                        <i class="fa-solid fa-arrow-right-long"></i> โอนไปยัง
                    </span>
                </div>

                <div class="md:col-span-5 fl-field">
                    <label for="f_to_wh" class="cc-label">คลังปลายทาง (ผู้รับโอน) <span style="color:var(--danger-bg);">*</span></label>
                    <select id="f_to_wh" name="to_warehouse_id" required class="cc-select">
                        <option value="">— เลือกคลังปลายทาง —</option>
                        <optgroup label="คลังย่อยหน้างาน & รพ.สต. เครือข่าย CUP">
                            <?php foreach ($allWarehouses as $w): if ($w['warehouse_kind'] === 'main') { continue; } ?>
                            <option value="<?php echo (int)$w['id']; ?>" <?php echo (int)$postedHeader['to_warehouse_id'] === (int)$w['id'] ? 'selected' : ''; ?>>
                                <?php echo h('[' . trnKindLabel((string)$w['warehouse_kind']) . '] ' . $w['code'] . ' — ' . $w['name_th']); ?>
                            </option>
                            <?php endforeach; ?>
                        </optgroup>
                        <optgroup label="คลังใหญ่">
                            <?php foreach ($allWarehouses as $w): if ($w['warehouse_kind'] !== 'main') { continue; } ?>
                            <option value="<?php echo (int)$w['id']; ?>" <?php echo (int)$postedHeader['to_warehouse_id'] === (int)$w['id'] ? 'selected' : ''; ?>>
                                <?php echo h('[คลังใหญ่] ' . $w['code'] . ' — ' . $w['name_th']); ?>
                            </option>
                            <?php endforeach; ?>
                        </optgroup>
                    </select>
                </div>

                <div class="md:col-span-4 fl-field">
                    <label for="f_transfer_date" class="cc-label">วันที่โอน <span style="color:var(--danger-bg);">*</span></label>
                    <input type="date" id="f_transfer_date" name="transfer_date" required
                           value="<?php echo h($postedHeader['transfer_date']); ?>" class="cc-input pm-num">
                </div>
                <div class="md:col-span-8 fl-field">
                    <label for="f_note" class="cc-label">หมายเหตุ / รอบการเติมสต็อก</label>
                    <input type="text" id="f_note" name="note" maxlength="500"
                           value="<?php echo h($postedHeader['note']); ?>"
                           placeholder="เช่น เติมสต็อกยาประจำสัปดาห์ ห้องยา OPD หรือ โอนเวชภัณฑ์งวดเดือน..." class="cc-input">
                </div>
            </div>

            <div class="pt-3 border-t fl-bd space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h4 class="text-sm font-bold fl-t-strong flex items-center gap-2">
                            <i class="fa-solid fa-boxes-packing fl-t-brand"></i> รายการวัสดุที่โอน
                        </h4>
                        <p class="text-xs fl-t-sub">แสดงยอดคงเหลือพร้อมโอนจากคลังต้นทางที่เลือก พร้อมตัวอย่างล็อต FEFO ที่จะถูกตัดโอน</p>
                    </div>
                    <button type="button" id="trnAddRowBtn" class="cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-plus"></i> เพิ่มรายการ
                    </button>
                </div>

                <div id="trnItemsContainer" class="space-y-3">
                    <?php foreach ($displayItems as $dIt):
                        $initMatId = (int)($dIt['material_id'] ?? 0);
                        $initLabel = '';
                        foreach ($materialsJs as $mj) {
                            if ($mj['id'] === $initMatId) {
                                $initLabel = $mj['code'] . ' — ' . $mj['name'];
                                break;
                            }
                        }
                    ?>
                    <div class="trn-item-row p-3.5 rounded-xl border fl-bd fl-bg-sunken space-y-2">
                        <div class="grid grid-cols-1 md:grid-cols-12 gap-3 items-start">
                            <div class="md:col-span-5 fl-field">
                                <label class="cc-label">วัสดุในคลังต้นทาง</label>
                                <div class="trn-combo-wrap">
                                    <input type="text" class="cc-input trn-combo-input" autocomplete="off"
                                           placeholder="พิมพ์รหัส / ชื่อวัสดุ / ชื่อสามัญ..."
                                           value="<?php echo h($initLabel); ?>">
                                    <input type="hidden" name="material_id[]" class="trn-mat-id" value="<?php echo $initMatId > 0 ? $initMatId : ''; ?>">
                                    <div class="trn-combo-list" hidden></div>
                                </div>
                            </div>
                            <div class="md:col-span-3 fl-field">
                                <label class="cc-label">หน่วยที่ระบุ</label>
                                <select name="input_unit_id[]" class="cc-select trn-unit-select" data-init-unit="<?php echo h((string)($dIt['input_unit_id'] ?? '')); ?>">
                                    <option value="">หน่วยพื้นฐาน</option>
                                </select>
                            </div>
                            <div class="md:col-span-3 fl-field">
                                <label class="cc-label">จำนวนที่โอน</label>
                                <input type="number" name="input_qty[]" step="0.001" min="0.001" required
                                       value="<?php echo h((string)($dIt['input_qty'] ?? '')); ?>"
                                       class="cc-input pm-num-r trn-qty-input" placeholder="0">
                            </div>
                            <div class="md:col-span-1 flex justify-end md:pt-6">
                                <button type="button" class="cc-btn cc-btn-danger cc-btn-sm trn-remove-btn" onclick="trnRemoveRow(this)" title="ลบแถวนี้">
                                    <i class="fa-solid fa-trash"></i>
                                </button>
                            </div>
                        </div>
                        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 text-xs">
                            <div class="trn-fefo-hint fl-t-sub">เลือกวัสดุและระบุจำนวนเพื่อดูตัวอย่างล็อตที่จะโอน</div>
                            <div class="sm:w-64">
                                <input type="text" name="item_note[]" maxlength="255"
                                       value="<?php echo h((string)($dIt['note'] ?? '')); ?>"
                                       placeholder="หมายเหตุรายการ (ถ้ามี)" class="cc-input" style="height: 30px; font-size: 12px;">
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-3 pt-2">
                <button type="submit" data-mode="pending" class="cc-btn cc-btn-ghost trn-submit-btn">
                    <i class="fa-solid fa-file-circle-plus"></i> บันทึกคำขอโอน (รอยืนยันจ่าย)
                </button>
                <?php if ($canIssueAnyWarehouse): ?>
                <button type="submit" id="trnCompleteNowBtn" data-mode="complete_now" class="cc-btn cc-btn-primary trn-submit-btn">
                    <i class="fa-solid fa-right-left"></i> โอนจ่ายและรับเข้าคลังปลายทางทันที (ออกเลข อน.)
                </button>
                <?php endif; ?>
            </div>
        </form>
    </details>

    <!-- ============= ตัวกรองและตารางรายการใบโอนวัสดุ ============= -->
    <section class="fl-box">
        <div class="fl-box-head flex-wrap gap-3">
            <h3><i class="fa-solid fa-list-check fl-t-brand"></i> รายการใบโอนวัสดุระหว่างคลัง (<?php echo count($transfersList); ?>)</h3>
            <form method="GET" action="<?php echo h(publicUrl('pm/inventory/transfer')); ?>" class="flex flex-wrap items-center gap-2">
                <select name="from_wh" class="cc-select" style="width: auto; min-width: 155px;">
                    <option value="0">ต้นทาง: ทุกคลัง</option>
                    <?php foreach ($allWarehouses as $w): ?>
                    <option value="<?php echo (int)$w['id']; ?>" <?php echo $fltFromWh === (int)$w['id'] ? 'selected' : ''; ?>>
                        ต้นทาง: <?php echo h($w['code']); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <select name="to_wh" class="cc-select" style="width: auto; min-width: 155px;">
                    <option value="0">ปลายทาง: ทุกคลัง</option>
                    <?php foreach ($allWarehouses as $w): ?>
                    <option value="<?php echo (int)$w['id']; ?>" <?php echo $fltToWh === (int)$w['id'] ? 'selected' : ''; ?>>
                        ปลายทาง: <?php echo h($w['code']); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <select name="status" class="cc-select" style="width: auto;">
                    <option value="" <?php echo $fltStatus === '' ? 'selected' : ''; ?>>ทุกสถานะ</option>
                    <option value="pending" <?php echo $fltStatus === 'pending' ? 'selected' : ''; ?>>รอยืนยันโอนจ่าย</option>
                    <option value="completed" <?php echo $fltStatus === 'completed' ? 'selected' : ''; ?>>โอนเข้าปลายทางแล้ว</option>
                    <option value="cancelled" <?php echo $fltStatus === 'cancelled' ? 'selected' : ''; ?>>ยกเลิก</option>
                </select>
                <button type="submit" class="cc-btn cc-btn-primary cc-btn-sm"><i class="fa-solid fa-filter"></i> กรอง</button>
                <?php if ($fltFromWh > 0 || $fltToWh > 0 || $fltStatus !== ''): ?>
                <a href="<?php echo h(publicUrl('pm/inventory/transfer')); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">ล้าง</a>
                <?php endif; ?>
            </form>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[860px]">
                <thead>
                    <tr>
                        <th>เลขที่ใบโอน</th>
                        <th>วันที่โอน</th>
                        <th>คลังต้นทาง <i class="fa-solid fa-arrow-right text-[10px]"></i> คลังปลายทาง</th>
                        <th class="fl-num">จำนวนรายการ</th>
                        <th>ผู้สร้างรายการ</th>
                        <th>สถานะ</th>
                        <th class="text-right">ดำเนินการ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($transfersList)): ?>
                    <tr><td colspan="7">
                        <div class="fl-empty">
                            <i class="fa-solid fa-right-left"></i>
                            <b>ยังไม่มีรายการโอนวัสดุระหว่างคลัง</b>
                            <p>สร้างใบโอนวัสดุจากคลังใหญ่ไปคลังย่อยหรือ รพ.สต. ได้จากฟอร์มด้านบน</p>
                        </div>
                    </td></tr>
                    <?php else: foreach ($transfersList as $tr):
                        $sMeta = trnStatusMeta((string)$tr['status']);
                        $fwIcon = $warehouseById[(int)$tr['from_warehouse_id']]['icon'] ?? 'fa-solid fa-warehouse';
                        $twIcon = $warehouseById[(int)$tr['to_warehouse_id']]['icon'] ?? 'fa-solid fa-warehouse';
                    ?>
                    <tr>
                        <td class="font-semibold fl-t-strong pm-num">
                            <?php echo $tr['doc_no'] !== null ? h($tr['doc_no']) : ('<span class="fl-t-sub">คำขอ #' . (int)$tr['id'] . '</span>'); ?>
                        </td>
                        <td class="pm-num"><?php echo h(thaiDate($tr['transfer_date'], false)); ?></td>
                        <td>
                            <div class="flex flex-wrap items-center gap-1.5 text-sm">
                                <span class="font-semibold fl-t-strong"><i class="<?php echo h($fwIcon); ?> fl-t-brand mr-1"></i><?php echo h($tr['from_warehouse_name']); ?></span>
                                <i class="fa-solid fa-arrow-right-long fl-t-sub text-xs mx-1"></i>
                                <span class="font-semibold fl-t-strong"><i class="<?php echo h($twIcon); ?> fl-t-brand mr-1"></i><?php echo h($tr['to_warehouse_name']); ?></span>
                            </div>
                        </td>
                        <td class="pm-num-r"><?php echo number_format((int)$tr['item_count']); ?></td>
                        <td><?php echo h($tr['creator_name'] ?? '-'); ?></td>
                        <td>
                            <span class="fl-status <?php echo h($sMeta['class']); ?>">
                                <i class="fa-solid <?php echo h($sMeta['icon']); ?>"></i> <?php echo h($sMeta['label']); ?>
                            </span>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <a href="<?php echo h(publicUrl('pm/inventory/transfer?id=' . (int)$tr['id'])); ?>"
                               class="cc-btn <?php echo in_array($tr['status'], ['pending','draft'], true) ? 'cc-btn-primary' : 'cc-btn-ghost'; ?> cc-btn-sm">
                                <i class="fa-solid <?php echo in_array($tr['status'], ['pending','draft'], true) ? 'fa-right-left' : 'fa-eye'; ?>"></i>
                                <?php echo in_array($tr['status'], ['pending','draft'], true) ? 'ตรวจสอบ / โอนจ่าย' : 'ดูรายละเอียด'; ?>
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

<?php if (!$noWarehouseAccess): ?>
<script>
(function () {
    var MATERIALS = <?php echo json_encode($materialsJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    var WH_STOCK  = <?php echo json_encode($whStockMap, JSON_UNESCAPED_UNICODE); ?>;
    var WH_LOTS   = <?php echo json_encode($whLotsMap, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;

    var fromSel = document.getElementById('f_from_wh');
    var toSel   = document.getElementById('f_to_wh');
    var container = document.getElementById('trnItemsContainer');
    var completeNowBtn = document.getElementById('trnCompleteNowBtn');
    var firstRowHtml = container.querySelector('.trn-item-row').outerHTML;
    var openComboInput = null;
    var comboState = new WeakMap();
    var formDirty = false;

    function esc(s) {
        var d = document.createElement('div');
        d.textContent = String(s);
        return d.innerHTML;
    }

    function fmtQty(n) {
        return (Math.round(n * 1000) / 1000).toLocaleString('en-US', { maximumFractionDigits: 3 });
    }

    function currentFromWh() {
        return fromSel ? (parseInt(fromSel.value, 10) || 1) : 1;
    }

    function stockInFrom(matId) {
        var wh = currentFromWh();
        return (WH_STOCK[wh] && WH_STOCK[wh][matId]) ? WH_STOCK[wh][matId] : 0;
    }

    function findMat(matId) {
        var id = parseInt(matId, 10);
        for (var i = 0; i < MATERIALS.length; i++) {
            if (MATERIALS[i].id === id) { return MATERIALS[i]; }
        }
        return null;
    }

    function syncCompleteBtnPermission() {
        if (!completeNowBtn || !fromSel) { return; }
        var opt = fromSel.options[fromSel.selectedIndex];
        var canIss = opt && opt.getAttribute('data-can-issue') === '1';
        completeNowBtn.style.display = canIss ? '' : 'none';
    }

    function populateUnitSelect(row, mat, keepUnitId) {
        var sel = row.querySelector('.trn-unit-select');
        if (!sel) { return; }
        if (!mat) {
            sel.innerHTML = '<option value="">หน่วยพื้นฐาน</option>';
            return;
        }
        var initU = keepUnitId || sel.getAttribute('data-init-unit') || '';
        var html = '<option value="' + mat.base_unit_id + '" data-factor="1">' + esc(mat.base_unit) + ' (1x)</option>';
        (mat.packs || []).forEach(function (p) {
            var selected = (String(p.unit_id) === String(initU)) ? ' selected' : '';
            html += '<option value="' + p.unit_id + '" data-factor="' + p.factor + '"' + selected + '>'
                  + esc(p.name) + ' (x' + fmtQty(p.factor) + ' ' + esc(mat.base_unit) + ')</option>';
        });
        sel.innerHTML = html;
        sel.removeAttribute('data-init-unit');
    }

    function updateRowPreview(row) {
        var hint = row.querySelector('.trn-fefo-hint');
        var matId = parseInt(row.querySelector('.trn-mat-id').value, 10) || 0;
        var mat = findMat(matId);
        if (!hint || !mat) {
            if (hint) { hint.innerHTML = 'เลือกวัสดุและระบุจำนวนเพื่อดูตัวอย่างล็อตที่จะโอน'; }
            return;
        }
        var unitSel = row.querySelector('.trn-unit-select');
        var opt = unitSel && unitSel.options[unitSel.selectedIndex];
        var factor = opt ? (parseFloat(opt.getAttribute('data-factor')) || 1) : 1;
        var rawQty = parseFloat(row.querySelector('.trn-qty-input').value) || 0;
        var baseQty = Math.round(rawQty * factor * 1000) / 1000;
        var avail = stockInFrom(mat.id);
        var lots = WH_LOTS[currentFromWh() + '_' + mat.id] || [];

        if (rawQty <= 0) {
            hint.innerHTML = 'คงเหลือพร้อมโอนในคลังต้นทาง: <strong class="pm-num fl-t-strong">' + esc(fmtQty(avail)) + ' ' + esc(mat.base_unit) + '</strong> (' + lots.length + ' ล็อต)';
            return;
        }

        var rem = baseQty;
        var picks = [];
        for (var i = 0; i < lots.length && rem > 0; i++) {
            var take = Math.min(lots[i].qty, rem);
            if (take > 0) {
                picks.push('Lot ' + esc(lots[i].lot_no) + ' (หมดอายุ ' + esc(lots[i].exp) + '): ' + esc(fmtQty(take)));
                rem = Math.round((rem - take) * 1000) / 1000;
            }
        }

        var baseText = factor !== 1 ? ('รวมโอนจริง <strong class="pm-num">' + esc(fmtQty(baseQty)) + ' ' + esc(mat.base_unit) + '</strong> · ') : '';
        if (rem > 0) {
            hint.innerHTML = '<span style="color:var(--danger-soft-ink);"><i class="fa-solid fa-triangle-exclamation"></i> '
                + baseText + 'คลังต้นทางมีพร้อมโอนเพียง ' + esc(fmtQty(avail)) + ' ' + esc(mat.base_unit) + ' (ขาดอีก ' + esc(fmtQty(rem)) + ')</span>';
        } else {
            hint.innerHTML = '<span style="color:var(--ok-soft-ink);"><i class="fa-solid fa-circle-check"></i> '
                + baseText + 'ตัดโอน FEFO: ' + picks.join(' + ') + '</span>';
        }
    }

    function ensureComboList(input) {
        if (input._comboList) {
            return input._comboList;
        }
        var wrap = input.closest('.trn-combo-wrap');
        var list = wrap ? wrap.querySelector('.trn-combo-list') : null;
        if (!list) {
            list = document.createElement('div');
            list.className = 'trn-combo-list pm-th';
            list.setAttribute('role', 'listbox');
            list.hidden = true;
        } else {
            list.classList.add('pm-th');
            list.setAttribute('role', 'listbox');
        }
        input._comboList = list;
        list._comboInput = input;
        document.body.appendChild(list);

        list.addEventListener('mousedown', function (e) {
            var opt = e.target.closest('.trn-combo-opt');
            if (!opt) { return; }
            e.preventDefault();
            var ownerInput = list._comboInput;
            if (!ownerInput) { return; }
            var mat = findMat(opt.getAttribute('data-id'));
            if (!mat) { return; }
            selectComboMat(ownerInput, mat);
        });

        return list;
    }

    function positionComboList(input) {
        var list = input ? input._comboList : null;
        if (!list || list.hidden) { return; }
        var rect = input.getBoundingClientRect();
        var vw = window.innerWidth || document.documentElement.clientWidth;
        var vh = window.innerHeight || document.documentElement.clientHeight;
        if ((rect.width === 0 && rect.height === 0) || rect.bottom < 0 || rect.top > vh) {
            closeComboList(input);
            return;
        }
        var width = Math.min(Math.max(rect.width, 300), vw - 16);
        var left = Math.max(8, Math.min(rect.left, vw - width - 8));
        var spaceBelow = vh - rect.bottom - 12;
        var spaceAbove = rect.top - 12;

        list.style.position = 'fixed';
        list.style.zIndex = '9999';
        list.style.left = left + 'px';
        list.style.right = 'auto';
        list.style.width = width + 'px';

        if (spaceBelow < 200 && spaceAbove > spaceBelow) {
            list.style.top = 'auto';
            list.style.bottom = (vh - rect.top + 4) + 'px';
            list.style.maxHeight = Math.min(288, Math.max(120, spaceAbove)) + 'px';
        } else {
            list.style.bottom = 'auto';
            list.style.top = (rect.bottom + 4) + 'px';
            list.style.maxHeight = Math.min(288, Math.max(150, spaceBelow)) + 'px';
        }
    }

    function closeComboList(input) {
        if (!input) { return; }
        if (input._comboList) {
            input._comboList.hidden = true;
        }
        if (openComboInput === input) {
            openComboInput = null;
        }
    }

    function dismissAndValidateCombo(input) {
        if (!input || !input.isConnected) { return; }
        closeComboList(input);
        var row = input.closest('.trn-item-row');
        var hid = row ? row.querySelector('.trn-mat-id') : null;
        if (hid && hid.value === '' && input.value.trim() !== '') {
            input.value = '';
        }
    }

    function cleanupRowCombo(row) {
        if (!row) { return; }
        var inp = row.querySelector('.trn-combo-input');
        if (inp && inp._comboList) {
            if (openComboInput === inp) {
                openComboInput = null;
            }
            inp._comboList.remove();
            inp._comboList._comboInput = null;
            inp._comboList = null;
        }
    }

    function selectComboMat(input, mat) {
        var row = input.closest('.trn-item-row');
        if (!row || !mat) { return; }
        input.value = mat.code + ' — ' + mat.name;
        row.querySelector('.trn-mat-id').value = mat.id;
        closeComboList(input);
        populateUnitSelect(row, mat);
        updateRowPreview(row);
        formDirty = true;
    }

    function paintComboSlice(list, slice, activeIdx) {
        if (slice.length === 0) {
            list.innerHTML = '<div class="p-3 text-center text-xs fl-t-sub">ไม่พบวัสดุที่ค้นหา</div>';
            return;
        }
        var html = '';
        slice.forEach(function (m, idx) {
            var st = stockInFrom(m.id);
            var stColor = st > 0 ? 'var(--ok-soft-ink)' : 'var(--danger-soft-ink)';
            var actCls = idx === activeIdx ? ' is-active' : '';
            html += '<div class="trn-combo-opt' + actCls + '" data-id="' + m.id + '" role="option">'
                  + '<div><div class="font-semibold fl-t-strong pm-num">' + esc(m.code) + ' <span class="font-normal pm-th">— ' + esc(m.name) + '</span></div>'
                  + (m.generic ? '<div class="text-xs fl-t-sub">Generic: ' + esc(m.generic) + '</div>' : '')
                  + '</div>'
                  + '<div class="text-xs font-semibold pm-num shrink-0" style="color:' + stColor + ';">พร้อมโอน ' + esc(fmtQty(st)) + ' ' + esc(m.base_unit) + '</div>'
                  + '</div>';
        });
        list.innerHTML = html;
    }

    function renderComboList(input) {
        if (openComboInput && openComboInput !== input) {
            dismissAndValidateCombo(openComboInput);
        }
        var list = ensureComboList(input);
        var q = input.value.trim().toLowerCase();
        var matches = MATERIALS.filter(function (m) {
            if (q === '') { return true; }
            return (m.code + ' ' + m.name + ' ' + m.generic).toLowerCase().indexOf(q) !== -1;
        });
        matches.sort(function (a, b) {
            var sa = stockInFrom(a.id) > 0 ? 1 : 0;
            var sb = stockInFrom(b.id) > 0 ? 1 : 0;
            if (sa !== sb) { return sb - sa; }
            return a.code.localeCompare(b.code);
        });
        var slice = matches.slice(0, 50);
        comboState.set(input, { slice: slice, activeIdx: -1 });
        paintComboSlice(list, slice, -1);
        list.hidden = false;
        openComboInput = input;
        positionComboList(input);
    }

    function syncRemoveBtns() {
        var rows = container.querySelectorAll('.trn-item-row');
        rows.forEach(function (r) {
            var b = r.querySelector('.trn-remove-btn');
            if (b) { b.disabled = rows.length <= 1; }
        });
    }

    window.trnRemoveRow = function (btn) {
        var rows = container.querySelectorAll('.trn-item-row');
        if (rows.length <= 1) { return; }
        var row = btn.closest('.trn-item-row');
        cleanupRowCombo(row);
        row.remove();
        syncRemoveBtns();
    };

    document.getElementById('trnAddRowBtn').addEventListener('click', function () {
        container.insertAdjacentHTML('beforeend', firstRowHtml);
        var rows = container.querySelectorAll('.trn-item-row');
        var last = rows[rows.length - 1];
        last.querySelector('.trn-combo-input').value = '';
        last.querySelector('.trn-mat-id').value = '';
        last.querySelector('.trn-qty-input').value = '';
        last.querySelector('input[name="item_note[]"]').value = '';
        populateUnitSelect(last, null);
        updateRowPreview(last);
        syncRemoveBtns();
    });

    container.addEventListener('focusin', function (e) {
        if (e.target.classList.contains('trn-combo-input')) {
            renderComboList(e.target);
        }
    });

    container.addEventListener('input', function (e) {
        formDirty = true;
        if (e.target.classList.contains('trn-combo-input')) {
            var row = e.target.closest('.trn-item-row');
            row.querySelector('.trn-mat-id').value = '';
            populateUnitSelect(row, null);
            updateRowPreview(row);
            renderComboList(e.target);
        } else if (e.target.classList.contains('trn-qty-input')) {
            updateRowPreview(e.target.closest('.trn-item-row'));
        }
    });

    container.addEventListener('change', function (e) {
        if (e.target.classList.contains('trn-unit-select')) {
            updateRowPreview(e.target.closest('.trn-item-row'));
        }
    });

    container.addEventListener('keydown', function (e) {
        if (!e.target.classList.contains('trn-combo-input')) { return; }
        var input = e.target;
        var list = ensureComboList(input);
        var st = comboState.get(input);
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            if (list.hidden || !st) {
                renderComboList(input);
                st = comboState.get(input);
            }
            if (!st || st.slice.length === 0) { return; }
            st.activeIdx = Math.min(st.activeIdx + 1, st.slice.length - 1);
            paintComboSlice(list, st.slice, st.activeIdx);
            var actEl = list.querySelector('.trn-combo-opt.is-active');
            if (actEl) { actEl.scrollIntoView({ block: 'nearest' }); }
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            if (!st || list.hidden || st.slice.length === 0) { return; }
            st.activeIdx = Math.max(st.activeIdx - 1, 0);
            paintComboSlice(list, st.slice, st.activeIdx);
            var actUp = list.querySelector('.trn-combo-opt.is-active');
            if (actUp) { actUp.scrollIntoView({ block: 'nearest' }); }
        } else if (e.key === 'Enter') {
            if (st && !list.hidden && st.activeIdx >= 0 && st.slice[st.activeIdx]) {
                e.preventDefault();
                selectComboMat(input, st.slice[st.activeIdx]);
            }
        } else if (e.key === 'Escape') {
            closeComboList(input);
        }
    });

    document.addEventListener('mousedown', function (e) {
        if (!openComboInput) { return; }
        var list = openComboInput._comboList;
        if (e.target === openComboInput || openComboInput.contains(e.target)) { return; }
        if (list && (e.target === list || list.contains(e.target))) { return; }
        dismissAndValidateCombo(openComboInput);
    });

    document.addEventListener('focusin', function (e) {
        if (!openComboInput) { return; }
        var list = openComboInput._comboList;
        if (e.target === openComboInput) { return; }
        if (list && (e.target === list || list.contains(e.target))) { return; }
        dismissAndValidateCombo(openComboInput);
    });

    window.addEventListener('scroll', function (e) {
        if (!openComboInput || !openComboInput._comboList) { return; }
        if (e.target === openComboInput._comboList || openComboInput._comboList.contains(e.target)) { return; }
        positionComboList(openComboInput);
    }, true);

    window.addEventListener('resize', function () {
        if (openComboInput) {
            positionComboList(openComboInput);
        }
    });

    var createDetailsEl = document.getElementById('trnCreateDetails');
    if (createDetailsEl) {
        createDetailsEl.addEventListener('toggle', function () {
            if (!createDetailsEl.open && openComboInput) {
                closeComboList(openComboInput);
            }
        });
    }

    if (fromSel) {
        fromSel.addEventListener('change', function () {
            if (openComboInput) { closeComboList(openComboInput); }
            syncCompleteBtnPermission();
            container.querySelectorAll('.trn-item-row').forEach(updateRowPreview);
        });
    }

    document.querySelectorAll('.trn-preset-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var fw = btn.getAttribute('data-from');
            var tw = btn.getAttribute('data-to');
            if (fromSel && fw) { fromSel.value = fw; }
            if (toSel && tw) { toSel.value = tw; }
            syncCompleteBtnPermission();
            container.querySelectorAll('.trn-item-row').forEach(updateRowPreview);
        });
    });

    // Init existing rows
    container.querySelectorAll('.trn-item-row').forEach(function (row) {
        var mid = parseInt(row.querySelector('.trn-mat-id').value, 10) || 0;
        var mat = findMat(mid);
        if (mat) { populateUnitSelect(row, mat); }
        updateRowPreview(row);
    });
    syncRemoveBtns();
    syncCompleteBtnPermission();

    var trnForm = document.getElementById('trnForm');
    var modeInput = document.getElementById('trnSubmitMode');
    document.querySelectorAll('.trn-submit-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            modeInput.value = btn.getAttribute('data-mode') || 'pending';
        });
    });

    window.addEventListener('beforeunload', function (e) {
        if (formDirty) {
            e.preventDefault();
            e.returnValue = '';
        }
    });

    trnForm.addEventListener('submit', function (e) {
        if (fromSel.value && toSel.value && fromSel.value === toSel.value) {
            e.preventDefault();
            window.pmAlert('คลังต้นทางและคลังปลายทางต้องไม่ใช่คลังเดียวกัน', 'warning');
            return;
        }
        var missingMat = false;
        container.querySelectorAll('.trn-item-row').forEach(function (row) {
            var mid = row.querySelector('.trn-mat-id').value;
            var qty = row.querySelector('.trn-qty-input').value.trim();
            if (!mid && qty !== '') { missingMat = true; }
        });
        if (missingMat) {
            e.preventDefault();
            window.pmAlert('กรุณาเลือกวัสดุจากรายการค้นหาให้ครบทุกแถว', 'warning');
            return;
        }

        if (modeInput.value === 'complete_now' && trnForm.dataset.confirmed !== '1') {
            e.preventDefault();
            window.pmConfirm(
                'ยืนยันตัดจ่ายวัสดุแบบ FEFO จากคลังต้นทางและรับเข้าคลังปลายทางพร้อมออกเลขที่ใบโอน (อน.) ทันที?',
                { title: 'ยืนยันการโอนวัสดุระหว่างคลัง', confirmText: 'ยืนยันโอนทันที' }
            ).then(function (ok) {
                if (!ok) { return; }
                formDirty = false;
                trnForm.dataset.confirmed = '1';
                trnForm.submit();
            });
            return;
        }
        formDirty = false;
    });
})();
</script>
<?php endif; ?>

<?php else: ?>
<!-- =====================================================================
     โหมดที่ 2: รายละเอียดใบโอนวัสดุระหว่างคลัง + ยืนยันโอน / ดูสายพันธุ์ล็อต
     ===================================================================== -->
<div class="pm-th space-y-6">
    <div class="no-print">
        <?php echo renderBreadcrumb([
            ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
            ['label' => 'คลังวัสดุ', 'href' => publicUrl('pm/inventory/index')],
            ['label' => 'โอนวัสดุระหว่างคลัง', 'href' => publicUrl('pm/inventory/transfer')],
            ['label' => $transfer !== null ? ($transfer['doc_no'] ?? ('คำขอโอน #' . (int)$transfer['id'])) : 'รายละเอียดใบโอน'],
        ]); ?>
    </div>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 no-print">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายละเอียดใบโอนวัสดุระหว่างคลัง</h2>
            <p class="text-sm fl-t-sub mt-0.5">ตรวจสอบรายการโอนและร่องรอยการสืบทอดล็อต (Lot Lineage) ระหว่างคลังต้นทางกับคลังปลายทาง</p>
        </div>
        <div class="flex items-center gap-2">
            <a href="<?php echo h(publicUrl('pm/inventory/transfer')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับรายการใบโอน
            </a>
            <?php if ($transfer !== null): ?>
            <button type="button" onclick="window.print()" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-print"></i> พิมพ์ใบโอน
            </button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($successMsg !== null): echo renderFlash('ok', $successMsg); endif; ?>
    <?php if ($error !== null): echo renderFlash('bad', $error); endif; ?>

    <?php if ($forbidden): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-lock"></i>
                <b>ไม่มีสิทธิ์ดูเอกสาร</b>
                <p>คุณไม่มีสิทธิ์เข้าถึงใบโอนวัสดุระหว่างคลังฉบับนี้</p>
            </div>
        </section>
    <?php elseif ($loadError !== null): ?>
        <section class="fl-box"><div class="fl-empty"><i class="fa-solid fa-circle-exclamation"></i><p><?php echo h($loadError); ?></p></div></section>
    <?php elseif ($transfer === null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-file-circle-question"></i>
                <b>ไม่พบใบโอนวัสดุ</b>
                <p>ไม่พบใบโอนวัสดุตามรหัสที่ระบุ</p>
            </div>
        </section>
    <?php else:
        $sMeta = trnStatusMeta((string)$transfer['status']);
        $fwIcon = $warehouseById[(int)$transfer['from_warehouse_id']]['icon'] ?? 'fa-solid fa-warehouse';
        $twIcon = $warehouseById[(int)$transfer['to_warehouse_id']]['icon'] ?? 'fa-solid fa-warehouse';
        $hasShortage = false;
        foreach ($detailFefoPreview as $pv) {
            if (!$pv['ok']) { $hasShortage = true; break; }
        }
    ?>
        <!-- หัวใบโอน -->
        <section class="fl-box">
            <div class="fl-box-head">
                <div>
                    <p class="text-xs fl-t-sub">เลขที่ใบโอนวัสดุระหว่างคลัง</p>
                    <p class="text-2xl font-bold fl-t-strong pm-num">
                        <?php echo $transfer['doc_no'] !== null ? h($transfer['doc_no']) : ('คำขอโอน #' . (int)$transfer['id'] . ' (ยังไม่ออกเลข อน.)'); ?>
                    </p>
                </div>
                <span class="fl-status <?php echo h($sMeta['class']); ?>">
                    <i class="fa-solid <?php echo h($sMeta['icon']); ?>"></i> <?php echo h($sMeta['label']); ?>
                </span>
            </div>
            <div class="fl-box-body space-y-4">
                <div class="grid grid-cols-1 md:grid-cols-11 gap-3 items-center p-4 rounded-xl border fl-bd fl-bg-sunken">
                    <div class="md:col-span-5 flex items-center gap-3">
                        <div class="fl-tile fl-toned fl-tone-brand"><i class="<?php echo h($fwIcon); ?>"></i></div>
                        <div>
                            <div class="text-xs fl-t-sub">คลังต้นทาง (จ่ายออก)</div>
                            <div class="font-bold fl-t-strong"><?php echo h($transfer['from_warehouse_code'] . ' — ' . $transfer['from_warehouse_name']); ?></div>
                        </div>
                    </div>
                    <div class="md:col-span-1 text-center">
                        <i class="fa-solid fa-arrow-right-long fl-t-brand text-lg"></i>
                    </div>
                    <div class="md:col-span-5 flex items-center gap-3">
                        <div class="fl-tile fl-toned fl-tone-ok"><i class="<?php echo h($twIcon); ?>"></i></div>
                        <div>
                            <div class="text-xs fl-t-sub">คลังปลายทาง (รับเข้า)</div>
                            <div class="font-bold fl-t-strong"><?php echo h($transfer['to_warehouse_code'] . ' — ' . $transfer['to_warehouse_name']); ?></div>
                        </div>
                    </div>
                </div>

                <dl class="fl-details">
                    <div>
                        <dt>วันที่โอน</dt>
                        <dd class="pm-num"><?php echo h(thaiDate($transfer['transfer_date'], false)); ?></dd>
                    </div>
                    <div>
                        <dt>ผู้สร้างรายการ</dt>
                        <dd><?php echo h($transfer['creator_name'] ?? '-'); ?></dd>
                    </div>
                    <?php if ($transfer['status'] === 'completed'): ?>
                    <div>
                        <dt>ผู้ยืนยันโอนสำเร็จ</dt>
                        <dd><?php echo h($transfer['completer_name'] ?? '-'); ?> (<?php echo h(thaiDate($transfer['completed_at'], true)); ?>)</dd>
                    </div>
                    <?php endif; ?>
                    <div>
                        <dt>หมายเหตุ</dt>
                        <dd><?php echo h($transfer['note'] ?? '-'); ?></dd>
                    </div>
                </dl>

                <?php if ($canCompleteDetail || $canCancelDetail): ?>
                <div class="pt-4 border-t fl-bd flex flex-wrap items-center gap-3 no-print">
                    <?php if ($canCompleteDetail): ?>
                    <form method="POST" id="trnCompleteForm" action="<?php echo h(publicUrl('pm/inventory/transfer?id=' . (int)$transfer['id'])); ?>">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="complete">
                        <input type="hidden" name="id" value="<?php echo (int)$transfer['id']; ?>">
                        <button type="submit" class="cc-btn cc-btn-primary" <?php echo $hasShortage ? 'disabled title="คลังต้นทางมีของไม่พอโอน"' : ''; ?>>
                            <i class="fa-solid fa-circle-check"></i> ยืนยันโอนจ่าย-รับเข้าคลังปลายทาง (ออกเลข อน.)
                        </button>
                    </form>
                    <?php endif; ?>

                    <?php if ($canCancelDetail): ?>
                    <form method="POST" id="trnCancelForm" action="<?php echo h(publicUrl('pm/inventory/transfer?id=' . (int)$transfer['id'])); ?>">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="cancel">
                        <input type="hidden" name="id" value="<?php echo (int)$transfer['id']; ?>">
                        <button type="submit" class="cc-btn cc-btn-danger">
                            <i class="fa-solid fa-ban"></i> ยกเลิกคำขอโอน
                        </button>
                    </form>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
        </section>

        <?php if ($hasShortage && in_array($transfer['status'], ['pending','draft'], true)): ?>
            <?php echo renderFlash('warn', 'มีรายการที่ยอดพร้อมจ่ายแบบ FEFO ในคลังต้นทางไม่เพียงพอในขณะนี้ กรุณารับของเข้าคลังต้นทางหรือปลดกักกัน QC ก่อนยืนยันโอน'); ?>
        <?php endif; ?>

        <!-- รายการวัสดุที่โอน -->
        <section class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-boxes-stacked fl-t-brand"></i> รายการวัสดุในใบโอน (<?php echo count($transfer['items']); ?>)</h3>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[780px]">
                    <thead>
                        <tr>
                            <th>รหัส</th>
                            <th>ชื่อวัสดุ</th>
                            <th class="fl-num">จำนวนตามหน่วยที่ขอ</th>
                            <th class="fl-num">จำนวนโอนฐาน</th>
                            <th class="fl-num">โอนสำเร็จแล้ว</th>
                            <th>หมายเหตุ / ความพร้อมล็อต</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($transfer['items'] as $it):
                            $pv = $detailFefoPreview[(int)$it['id']] ?? null;
                        ?>
                        <tr>
                            <td class="font-semibold fl-t-strong pm-num"><?php echo h($it['material_code']); ?></td>
                            <td><?php echo h($it['material_name']); ?></td>
                            <td class="pm-num-r">
                                <?php echo h(formatQty($it['input_qty'])); ?> <?php echo h($it['input_unit_name'] ?? $it['base_unit_name'] ?? ''); ?>
                                <?php if (bccomp((string)$it['conversion_factor'], '1.0000', 4) !== 0): ?>
                                    <span class="text-xs fl-t-sub block">(x<?php echo h(formatQty($it['conversion_factor'])); ?>)</span>
                                <?php endif; ?>
                            </td>
                            <td class="pm-num-r font-semibold"><?php echo h(formatQty($it['qty'])); ?> <?php echo h($it['base_unit_name'] ?? ''); ?></td>
                            <td class="pm-num-r font-bold fl-t-strong"><?php echo h(formatQty($it['qty_transferred'])); ?> <?php echo h($it['base_unit_name'] ?? ''); ?></td>
                            <td>
                                <?php if (!empty($it['note'])): ?>
                                    <div class="text-xs fl-t mb-1"><?php echo h($it['note']); ?></div>
                                <?php endif; ?>
                                <?php if ($pv !== null): ?>
                                    <?php if ($pv['ok']): ?>
                                        <div class="text-xs" style="color:var(--ok-soft-ink);">
                                            <i class="fa-solid fa-circle-check"></i> พร้อมโอน FEFO:
                                            <?php foreach ($pv['lots'] as $pl): ?>
                                                <span class="pm-num">[Lot <?php echo h($pl['lot_no']); ?>: <?php echo h(formatQty($pl['qty'])); ?>]</span>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php else: ?>
                                        <div class="text-xs" style="color:var(--danger-soft-ink);">
                                            <i class="fa-solid fa-triangle-exclamation"></i> <?php echo h($pv['error']); ?>
                                        </div>
                                    <?php endif; ?>
                                <?php elseif ($transfer['status'] === 'completed'): ?>
                                    <span class="fl-status fl-tone-ok"><i class="fa-solid fa-check"></i> โอนครบแล้ว (<?php echo count($it['lots']); ?> ล็อต)</span>
                                <?php else: ?>
                                    <span class="fl-t-sub">-</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- ตารางสายพันธุ์ล็อตที่สืบทอด (Lot Lineage) -->
        <?php if ($transfer['status'] === 'completed'):
            $allTransferredLots = [];
            $totalTransferValue = '0.00';
            foreach ($transfer['items'] as $it) {
                foreach ($it['lots'] as $lt) {
                    $lineVal = bcmul((string)$lt['qty'], (string)$lt['unit_cost'], 2);
                    $totalTransferValue = bcadd($totalTransferValue, $lineVal, 2);
                    $allTransferredLots[] = array_merge($lt, [
                        'material_code'  => $it['material_code'],
                        'material_name'  => $it['material_name'],
                        'base_unit_name' => $it['base_unit_name'],
                        'line_value'     => $lineVal,
                    ]);
                }
            }
        ?>
        <section class="fl-box">
            <div class="fl-box-head">
                <div>
                    <h3><i class="fa-solid fa-code-branch fl-t-brand"></i> ร่องรอยการสืบทอดล็อตต้นทางสู่คลังปลายทาง (Lot Lineage)</h3>
                    <p class="text-xs fl-t-sub mt-0.5">ล็อตในคลังปลายทางสืบทอดเลขล็อต วันหมดอายุ และต้นทุนต่อหน่วยเดิมทุกประการเพื่อควบคุม FEFO ต่อเนื่อง</p>
                </div>
                <span class="fl-status fl-tone-info pm-num">มูลค่าโอนรวม <?php echo number_format((float)$totalTransferValue, 2); ?> บาท</span>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[820px]">
                    <thead>
                        <tr>
                            <th>รหัสวัสดุ</th>
                            <th>ชื่อวัสดุ</th>
                            <th>ล็อตต้นทาง <i class="fa-solid fa-arrow-right text-[10px]"></i> ล็อตปลายทาง</th>
                            <th>เลขล็อต (Lot No.)</th>
                            <th>วันหมดอายุที่สืบทอด</th>
                            <th class="fl-num">จำนวนที่โอน</th>
                            <th class="fl-num">ต้นทุน/หน่วย</th>
                            <th class="fl-num">มูลค่ารวม</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($allTransferredLots as $tl): ?>
                        <tr>
                            <td class="font-semibold fl-t-strong pm-num"><?php echo h($tl['material_code']); ?></td>
                            <td><?php echo h($tl['material_name']); ?></td>
                            <td class="pm-num text-xs">
                                <span class="fl-status fl-tone-neutral">#<?php echo (int)$tl['source_lot_id']; ?></span>
                                <i class="fa-solid fa-arrow-right mx-1 fl-t-sub"></i>
                                <span class="fl-status fl-tone-ok">#<?php echo (int)$tl['dest_lot_id']; ?></span>
                            </td>
                            <td class="pm-num font-medium"><?php echo h($tl['lot_no'] ?? '-'); ?></td>
                            <td class="pm-num"><?php echo !empty($tl['expiry_date']) ? h(thaiDate($tl['expiry_date'], false)) : '-'; ?></td>
                            <td class="pm-num-r font-semibold"><?php echo h(formatQty($tl['qty'])); ?> <?php echo h($tl['base_unit_name'] ?? ''); ?></td>
                            <td class="pm-num-r"><?php echo number_format((float)$tl['unit_cost'], 4); ?></td>
                            <td class="pm-num-r font-semibold fl-t-strong"><?php echo number_format((float)$tl['line_value'], 2); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>
    <?php endif; ?>
</div>
<script>
(function () {
    var compForm = document.getElementById('trnCompleteForm');
    if (compForm) {
        compForm.addEventListener('submit', function (e) {
            if (compForm.dataset.confirmed === '1') { return; }
            e.preventDefault();
            window.pmConfirm(
                'ยืนยันโอนจ่ายวัสดุแบบ FEFO ออกจากคลังต้นทางและรับเข้าคลังปลายทาง? ระบบจะออกเลขที่ใบโอน (อน.) ทันที',
                { title: 'ยืนยันโอนวัสดุระหว่างคลัง', confirmText: 'ยืนยันโอนจ่าย' }
            ).then(function (ok) {
                if (!ok) { return; }
                compForm.dataset.confirmed = '1';
                compForm.submit();
            });
        });
    }
    var canForm = document.getElementById('trnCancelForm');
    if (canForm) {
        canForm.addEventListener('submit', function (e) {
            if (canForm.dataset.confirmed === '1') { return; }
            e.preventDefault();
            window.pmConfirm(
                'ยืนยันยกเลิกคำขอโอนวัสดุฉบับนี้?',
                { title: 'ยืนยันการยกเลิก', confirmText: 'ยกเลิกคำขอโอน', danger: true }
            ).then(function (ok) {
                if (!ok) { return; }
                canForm.dataset.confirmed = '1';
                canForm.submit();
            });
        });
    }
})();
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
