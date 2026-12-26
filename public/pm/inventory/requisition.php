<?php
// public/pm/inventory/requisition.php — ฟอร์มขอเบิกวัสดุแบบแยกคลังผู้จ่าย + เชื่อมเบิกอะไหล่งานซ่อม
//
// *** ข้อสำคัญที่สุดของไฟล์นี้: department_id ต้องมาจาก $_SESSION เท่านั้น ***
// ห้ามอ่านจาก $_POST หรือ $_GET เด็ดขาด เพื่อป้องกันช่องโหว่ข้ามขอบเขตหน่วยงานใน scopeFilter()
$pageTitle = 'ขอเบิกวัสดุ';
require __DIR__ . '/../../../src/init.php';

requirePermission('inventory.requisition.create');

require_once __DIR__ . '/../../../src/modules/inventory/requisitions.php';
require_once __DIR__ . '/../../../src/modules/inventory/warehouses.php';
require_once __DIR__ . '/../../../src/modules/inventory/materials.php';
require_once __DIR__ . '/../../../src/modules/shared/doc_number.php';
require_once __DIR__ . '/../../../src/modules/shared/master_data.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function reqStatusMeta(string $status): array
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

function reqRenderItemRow(array $materials, $materialId = '', $qty = ''): void
{
    $selectedLabel = '';
    if ($materialId !== '') {
        foreach ($materials as $m) {
            if ((string)$m['id'] === (string)$materialId) {
                $selectedLabel = $m['code'] . ' — ' . $m['name'];
                break;
            }
        }
    }
    ?>
    <div class="req-item-row grid grid-cols-1 md:grid-cols-12 gap-3 items-start border-b fl-bd pb-4 mb-4">
        <div class="md:col-span-8 fl-field">
            <label class="cc-label">วัสดุ</label>
            <div class="req-combo-wrap">
                <input type="text" class="cc-input req-combo-input" role="combobox" aria-expanded="false" aria-autocomplete="list"
                       autocomplete="off" placeholder="พิมพ์รหัส ชื่อวัสดุ หรือชื่อสามัญทางยาเพื่อค้นหา..."
                       value="<?php echo h($selectedLabel); ?>">
                <input type="hidden" name="material_id[]" class="req-combo-value" value="<?php echo h((string)$materialId); ?>">
                <div class="req-combo-list" role="listbox" hidden></div>
                <p class="req-combo-err text-xs mt-1 hidden" style="color: var(--danger-soft-ink);">กรุณาเลือกวัสดุจากรายการค้นหา</p>
                <div class="req-dup-warn text-xs mt-1.5 hidden flex items-center gap-2 flex-wrap" style="color: var(--warn-soft-ink);">
                    <span><i class="fa-solid fa-triangle-exclamation"></i> เลือกวัสดุซ้ำกับแถวอื่นในใบเบิกนี้</span>
                    <button type="button" class="cc-btn cc-btn-ghost cc-btn-sm req-merge-dup-btn" style="height:24px; padding:0 8px; font-size:11px;">
                        <i class="fa-solid fa-object-group"></i> รวมจำนวนเข้าแถวแรก
                    </button>
                </div>
            </div>
        </div>
        <div class="md:col-span-3 fl-field">
            <label class="cc-label">จำนวนที่ขอเบิก <span class="req-unit-hint fl-t-sub font-normal"></span></label>
            <input type="number" name="qty[]" step="0.001" min="0.001" required value="<?php echo h((string)$qty); ?>" class="cc-input pm-num-r req-qty-input">
            <p class="req-stock-warn text-xs mt-1 hidden" style="color: var(--warn-soft-ink);"></p>
        </div>
        <div class="md:col-span-1 flex justify-end req-remove-cell">
            <button type="button" class="cc-btn cc-btn-danger cc-btn-sm req-btn-remove" style="width: 38px; height: 38px; padding: 0;" onclick="reqRemoveRow(this)" title="ลบแถวนี้">
                <i class="fa-solid fa-trash"></i>
            </button>
        </div>
    </div>
    <?php
}

$userId       = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
// *** department_id มาจาก session เท่านั้น ***
$departmentId = isset($_SESSION['department_id']) && $_SESSION['department_id'] !== null && $_SESSION['department_id'] !== ''
    ? (int)$_SESSION['department_id']
    : null;
$today = date('Y-m-d');

$warehouses = warehouseList(['active_only' => true]);
$warehouseById = [];
foreach ($warehouses as $w) {
    $warehouseById[(int)$w['id']] = $w;
}

// ตรวจสอบการเชื่อมใบแจ้งซ่อม (?repair_id= หรือ POST repair_id)
$repairId = isset($_POST['repair_id']) && $_POST['repair_id'] !== ''
    ? (int)$_POST['repair_id']
    : (isset($_GET['repair_id']) ? (int)$_GET['repair_id'] : 0);
$repairInfo = null;
if ($repairId > 0) {
    try {
        $repStmt = $pdo->prepare(
            "SELECT r.*, a.category AS asset_cat
             FROM `repairs` r
             LEFT JOIN `assets` a ON a.id = r.asset_id
             WHERE r.id = ? LIMIT 1"
        );
        $repStmt->execute([$repairId]);
        $repairInfo = $repStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($repairInfo === null) {
            $repairId = 0;
        }
    } catch (PDOException $e) {
        $repairInfo = null;
        $repairId = 0;
    }
}

// กำหนดคลังเริ่มต้นที่จะเบิก
$defaultSupplyWhId = 1;
if (isset($_GET['warehouse_id']) && isset($warehouseById[(int)$_GET['warehouse_id']])) {
    $defaultSupplyWhId = (int)$_GET['warehouse_id'];
} elseif ($repairInfo !== null) {
    // ถ้าครุภัณฑ์เป็นหมวดคอมพิวเตอร์และมีคลังคอมพิวเตอร์ (id=6) ให้ชี้ไปคลังคอมพิวเตอร์ มิฉะนั้นชี้ไปคลังช่างและซ่อมบำรุง (id=7)
    $isItRepair = (($repairInfo['asset_cat'] ?? '') === 'computer') && isset($warehouseById[6]);
    $defaultSupplyWhId = $isItRepair ? 6 : (isset($warehouseById[7]) ? 7 : 1);
} else {
    $actSel = activeWarehouseSelection($userId, false);
    if ($actSel !== null && isset($warehouseById[$actSel])) {
        $defaultSupplyWhId = $actSel;
    }
}

$materials = materialList(['is_active' => true]);
$unitMap   = array_column(masterList('units', true), 'name_th', 'id');

// โหลดยอดคงเหลือรายคลังในคำสั่งเดียวเพื่อให้ JS แสดงคงเหลือสดตามคลังที่เลือก
$whStockMap = [];
try {
    $wmStmt = $pdo->query("SELECT warehouse_id, material_id, qty_on_hand, is_low_stock FROM `warehouse_materials`");
    foreach ($wmStmt->fetchAll(PDO::FETCH_ASSOC) as $wm) {
        $wid = (int)$wm['warehouse_id'];
        $mid = (int)$wm['material_id'];
        $whStockMap[$wid][$mid] = [
            'qty' => (float)$wm['qty_on_hand'],
            'low' => (int)$wm['is_low_stock'] === 1,
        ];
    }
} catch (PDOException $e) {
    $whStockMap = [];
}

$whCategoryMap = [];
foreach ($warehouses as $w) {
    $whCategoryMap[(int)$w['id']] = $w['category_ids'] ?? [];
}

$materialsForJs = array_map(function (array $m) use ($unitMap): array {
    return [
        'id'        => (int)$m['id'],
        'code'      => (string)$m['code'],
        'name'      => (string)$m['name'],
        'generic'   => (string)($m['generic_name'] ?? ''),
        'catId'     => $m['category_id'] !== null ? (int)$m['category_id'] : 0,
        'primaryWh' => $m['primary_warehouse_id'] !== null ? (int)$m['primary_warehouse_id'] : 0,
        'unit'      => $unitMap[(int)($m['unit_id'] ?? 0)] ?? '-',
        'totalQty'  => (float)$m['qty_on_hand'],
        'highAlert' => (int)($m['is_high_alert'] ?? 0) === 1,
    ];
}, $materials);

$docNoPreview = null;
try {
    $docNoPreview = peekDocNo('req');
} catch (Throwable $e) {
    error_log('requisition.php (peekDocNo): ' . $e->getMessage());
}

$defaultPurpose = '';
if ($repairInfo !== null) {
    $repCode = 'R' . str_pad((string)(int)$repairInfo['id'], 4, '0', STR_PAD_LEFT);
    $defaultPurpose = mb_substr("เบิกอะไหล่งานซ่อม #{$repCode}: " . ($repairInfo['model'] ?? '') . ' (' . ($repairInfo['problem_description'] ?? '') . ')', 0, 500);
}

$header = [
    'warehouse_id'   => $defaultSupplyWhId,
    'requested_date' => $today,
    'purpose'        => $defaultPurpose,
];
$items = [];
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedWhId = (int)($_POST['warehouse_id'] ?? 1);
    if (!isset($warehouseById[$postedWhId])) {
        $postedWhId = 1;
    }
    $header = [
        'warehouse_id'   => $postedWhId,
        'requested_date' => trim((string)($_POST['requested_date'] ?? '')),
        'purpose'        => trim((string)($_POST['purpose'] ?? '')),
    ];

    $rawMaterialIds = is_array($_POST['material_id'] ?? null) ? $_POST['material_id'] : [];
    $rawQty         = is_array($_POST['qty'] ?? null)         ? $_POST['qty']         : [];
    $rowCount = max(count($rawMaterialIds), count($rawQty));

    for ($i = 0; $i < $rowCount; $i++) {
        $materialIdRaw = trim((string)($rawMaterialIds[$i] ?? ''));
        $qtyRaw        = trim((string)($rawQty[$i] ?? ''));

        if ($materialIdRaw === '' && $qtyRaw === '') {
            continue;
        }

        $items[] = [
            'material_id' => ($materialIdRaw !== '' && (int)$materialIdRaw > 0) ? (int)$materialIdRaw : '',
            'qty'         => $qtyRaw,
        ];
    }

    if (!verifyCsrfToken()) {
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
    } else {
        try {
            $createHeader = array_merge($header, [
                'department_id' => $departmentId,
                'repair_id'     => $repairId > 0 ? $repairId : null,
            ]);
            $requisitionId = createRequisition($createHeader, $items, $userId);
            header('Location: ' . publicUrl('pm/inventory/requisition_view?id=' . $requisitionId));
            exit;
        } catch (PDOException $e) {
            error_log('requisition.php: ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('requisition.php: ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    }
}

$displayItems = $items;
if (!$displayItems) {
    $displayItems = [['material_id' => '', 'qty' => '']];
}

ob_start();
reqRenderItemRow($materials);
$reqRowTemplateHtml = ob_get_clean();

[$myScopeSql, $myScopeParams] = scopeFilter('inventory.requisition.create', 'department_id', 'created_by', $userId);
$isAllScope = ($myScopeSql === '1=1');
$myRequisitions = requisitionList([
    'scope_sql'    => $myScopeSql,
    'scope_params' => $myScopeParams,
]);

// เตรียมแม่แบบคัดลอกจากใบเบิกครั้งก่อนของแผนก/ตนเอง (สูงสุด 10 ใบล่าสุด)
$prevTemplatesJs = [];
$recentForCopy = array_slice($myRequisitions, 0, 10);
if (!empty($recentForCopy)) {
    $copyIds = array_map(fn($r) => (int)$r['id'], $recentForCopy);
    $copyItemsMap = requisitionItemsByIds($copyIds);
    foreach ($recentForCopy as $rc) {
        $rid = (int)$rc['id'];
        $rcItems = $copyItemsMap[$rid] ?? [];
        if (empty($rcItems)) {
            continue;
        }
        $mapped = [];
        foreach ($rcItems as $rci) {
            $mapped[] = [
                'material_id' => (int)$rci['material_id'],
                'code'        => (string)$rci['material_code'],
                'name'        => (string)$rci['material_name'],
                'qty'         => (float)$rci['qty_requested'],
            ];
        }
        $prevTemplatesJs[] = [
            'id'           => $rid,
            'doc_no'       => (string)$rc['doc_no'],
            'warehouse_id' => (int)($rc['warehouse_id'] ?? 1),
            'wh_name'      => (string)($rc['warehouse_name'] ?? 'คลังพัสดุกลาง'),
            'purpose'      => (string)($rc['purpose'] ?? ''),
            'date_th'      => thaiDate($rc['requested_date'], false),
            'items'        => $mapped,
        ];
    }
}

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .req-wh-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(195px, 1fr));
        gap: .65rem;
    }
    .req-wh-card {
        display: flex; align-items: flex-start; gap: .65rem;
        padding: .75rem .85rem; border-radius: var(--radius-card);
        border: 1.5px solid var(--border); background: var(--surface);
        cursor: pointer; text-align: left; transition: border-color .15s ease, background-color .15s ease, box-shadow .15s ease;
    }
    .req-wh-card:hover { border-color: var(--card-border); background: var(--sunken); }
    .req-wh-card.is-selected {
        border-color: var(--from);
        background: color-mix(in srgb, var(--from) 8%, var(--surface));
        box-shadow: 0 0 0 2px color-mix(in srgb, var(--from) 20%, transparent);
    }
    .req-combo-wrap { position: relative; }
    .req-combo-input.req-combo-invalid { border-color: var(--danger-bg); }
    .req-combo-list {
        position: fixed; z-index: 9999;
        background: var(--surface); border: 1px solid var(--card-border); border-radius: var(--radius-btn);
        box-shadow: var(--shadow-hover);
        max-height: 18rem; overflow-y: auto;
    }
    .req-combo-option {
        display: flex; align-items: center; justify-content: space-between; gap: .75rem;
        padding: .6rem .9rem; min-height: 44px; cursor: pointer; font-size: .875rem;
        border-bottom: 1px solid var(--border);
    }
    .req-combo-option:last-child { border-bottom: 0; }
    .req-combo-option:hover, .req-combo-option.req-combo-active { background: var(--sunken); }
    .req-combo-main { min-width: 0; }
    .req-combo-code { font-weight: 600; color: var(--ink-strong); }
    .req-combo-name { color: var(--ink-subtle); font-size: .8125rem; }
    .req-combo-stock { font-size: .75rem; font-weight: 600; white-space: nowrap; color: var(--ok-soft-ink); flex-shrink: 0; }
    .req-combo-stock.req-combo-low { color: var(--danger-soft-ink); }
    .req-combo-empty { padding: 1rem; text-align: center; color: var(--ink-subtle); font-size: .8125rem; }
    @media (min-width: 768px) { .req-remove-cell { padding-top: 23px; } }
</style>

<div class="pm-th space-y-6">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'คลังวัสดุ', 'href' => publicUrl('pm/inventory/index')],
        ['label' => 'ขอเบิกวัสดุ'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ขอเบิกวัสดุ</h2>
            <p class="text-sm fl-t-sub mt-0.5">เลือกคลังที่ต้องการเบิก ค้นหาวัสดุพร้อมดูยอดคงเหลือสดของคลังนั้น และส่งคำขออนุมัติ</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <?php if ($docNoPreview !== null): ?>
            <span class="fl-status fl-tone-info">
                <i class="fa-solid fa-hashtag"></i>
                เลขที่เอกสาร (ตัวอย่าง): <span class="pm-num"><?php echo h($docNoPreview); ?></span>
            </span>
            <?php endif; ?>
            <a href="<?php echo h(publicUrl(can('inventory.material.view') ? 'pm/inventory/index' : 'pm/index')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับ
            </a>
        </div>
    </div>

    <?php if ($repairInfo !== null):
        $repCode = 'R' . str_pad((string)(int)$repairInfo['id'], 4, '0', STR_PAD_LEFT);
    ?>
    <!-- ============= แบนเนอร์เบิกอะไหล่เชื่อมใบแจ้งซ่อม ============= -->
    <section class="fl-box" style="border-left: 4px solid var(--from);">
        <div class="fl-box-body flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div class="flex items-start gap-3">
                <div class="fl-tile fl-toned fl-tone-brand shrink-0">
                    <i class="fa-solid fa-screwdriver-wrench"></i>
                </div>
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="text-sm font-bold fl-t-strong">เบิกอะไหล่สำหรับใบแจ้งซ่อม <span class="pm-num">#<?php echo h($repCode); ?></span></span>
                        <span class="fl-status fl-tone-warn"><?php echo h($repairInfo['status']); ?></span>
                    </div>
                    <p class="text-sm fl-t mt-0.5">
                        ครุภัณฑ์: <strong><?php echo h($repairInfo['model']); ?></strong>
                        <?php if (!empty($repairInfo['serial_number'])): ?>
                            <span class="pm-num fl-t-sub">(<?php echo h($repairInfo['serial_number']); ?>)</span>
                        <?php endif; ?>
                        · อาการ: <?php echo h(mb_strimwidth((string)$repairInfo['problem_description'], 0, 90, '...')); ?>
                    </p>
                    <p class="text-xs fl-t-sub mt-0.5">เมื่อคลังจ่ายอะไหล่แล้ว ระบบจะคำนวณต้นทุนอะไหล่จริงสะสมเข้าใบซ่อมและประวัติครุภัณฑ์โดยอัตโนมัติ</p>
                </div>
            </div>
            <div class="flex items-center gap-2 shrink-0">
                <?php if (isset($warehouseById[7])): ?>
                <button type="button" class="cc-btn cc-btn-ghost cc-btn-sm" onclick="reqSelectWarehouse(7)">
                    <i class="fa-solid fa-screwdriver-wrench"></i> คลังช่าง
                </button>
                <?php endif; ?>
                <?php if (isset($warehouseById[6])): ?>
                <button type="button" class="cc-btn cc-btn-ghost cc-btn-sm" onclick="reqSelectWarehouse(6)">
                    <i class="fa-solid fa-computer"></i> คลังคอมฯ
                </button>
                <?php endif; ?>
                <a href="<?php echo h(publicUrl('pm/inventory/requisition')); ?>" class="cc-btn cc-btn-ghost cc-btn-sm" title="ยกเลิกการผูกใบซ่อม">
                    <i class="fa-solid fa-link-slash"></i>
                </a>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($error !== null): ?>
        <?php echo renderFlash('bad', $error); ?>
    <?php endif; ?>

    <form method="POST" id="reqForm" action="<?php echo h(publicUrl('pm/inventory/requisition')); ?>" class="space-y-6">
        <?php echo csrfField(); ?>
        <input type="hidden" name="warehouse_id" id="f_warehouse_id" value="<?php echo (int)$header['warehouse_id']; ?>">
        <?php if ($repairId > 0): ?>
        <input type="hidden" name="repair_id" value="<?php echo (int)$repairId; ?>">
        <?php endif; ?>

        <!-- ============= ขั้นที่ 1: เลือกคลังผู้จ่ายวัสดุ ============= -->
        <section class="fl-box">
            <div class="fl-box-head flex-wrap gap-2">
                <div>
                    <h3><i class="fa-solid fa-warehouse fl-t-brand"></i> ขั้นที่ 1: เลือกคลังที่ต้องการเบิกวัสดุ</h3>
                    <p class="text-xs fl-t-sub mt-0.5">การเลือกคลังจะกรองรายการวัสดุและแสดงยอดคงเหลือเฉพาะของคลังนั้น</p>
                </div>
                <label class="text-xs fl-t flex items-center gap-1.5 cursor-pointer">
                    <input type="checkbox" id="reqShowAllCatalog" class="w-4 h-4 rounded border fl-bd">
                    แสดงวัสดุข้ามหมวดทั้งหมด
                </label>
            </div>
            <div class="fl-box-body">
                <div class="req-wh-grid" id="reqWarehouseCards" role="radiogroup" aria-label="เลือกคลังที่ต้องการเบิก">
                    <?php foreach ($warehouses as $w):
                        $wid = (int)$w['id'];
                        $isSel = ($wid === (int)$header['warehouse_id']);
                        $kindLabel = $w['warehouse_kind'] === 'main' ? 'คลังใหญ่' : ($w['warehouse_kind'] === 'pcu' ? 'รพ.สต.' : 'คลังย่อย');
                    ?>
                    <button type="button"
                            class="req-wh-card <?php echo $isSel ? 'is-selected' : ''; ?>"
                            data-wh-id="<?php echo $wid; ?>"
                            role="radio"
                            aria-checked="<?php echo $isSel ? 'true' : 'false'; ?>">
                        <div class="fl-tile fl-toned fl-tone-<?php echo h($w['theme_tone'] ?: 'brand'); ?> shrink-0" style="width:36px; height:36px; font-size:14px;">
                            <i class="<?php echo h($w['icon'] ?: 'fa-solid fa-warehouse'); ?>"></i>
                        </div>
                        <div class="min-w-0 flex-1">
                            <div class="flex items-center justify-between gap-1">
                                <span class="text-xs font-bold fl-t-brand pm-num"><?php echo h($w['code']); ?></span>
                                <span class="text-[11px] fl-t-sub"><?php echo h($kindLabel); ?></span>
                            </div>
                            <div class="text-sm font-semibold fl-t-strong truncate mt-0.5"><?php echo h($w['name_th']); ?></div>
                        </div>
                    </button>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>

        <!-- ============= ขั้นที่ 2: ข้อมูลหัวเอกสาร + คัดลอกใบเบิกเดิม ============= -->
        <section class="fl-box">
            <div class="fl-box-head flex-wrap gap-2">
                <h3><i class="fa-solid fa-file-lines fl-t-brand"></i> ขั้นที่ 2: ข้อมูลหัวเอกสาร</h3>
                <?php if (!empty($prevTemplatesJs)): ?>
                <div class="flex items-center gap-2 flex-wrap">
                    <select id="reqCopyPrevSelect" class="cc-select" style="width: auto; max-width: 310px; height: 34px; font-size: 12.5px;">
                        <option value="">— คัดลอกรายการจากใบเบิกครั้งก่อน —</option>
                        <?php foreach ($prevTemplatesJs as $idx => $pt): ?>
                        <option value="<?php echo (int)$idx; ?>">
                            <?php echo h($pt['doc_no'] . ' (' . $pt['wh_name'] . ' · ' . count($pt['items']) . ' รายการ)'); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="button" id="reqCopyPrevBtn" class="cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-copy"></i> ดึงรายการ
                    </button>
                </div>
                <?php endif; ?>
            </div>
            <div class="fl-box-body grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div class="fl-field">
                    <label for="f_requested_date" class="cc-label">วันที่ขอเบิก</label>
                    <input type="date" id="f_requested_date" name="requested_date" required
                           value="<?php echo h($header['requested_date']); ?>" class="cc-input pm-num">
                </div>
                <div class="fl-field sm:col-span-2">
                    <label for="f_purpose" class="cc-label">วัตถุประสงค์การใช้งาน</label>
                    <input type="text" id="f_purpose" name="purpose" maxlength="500"
                           value="<?php echo h($header['purpose']); ?>" class="cc-input"
                           placeholder="เช่น ใช้ประจำหอผู้ป่วยใน / เบิกใช้อะไหล่ซ่อมบำรุง">
                </div>
            </div>
        </section>

        <!-- ============= ขั้นที่ 3: รายการวัสดุที่ขอเบิก ============= -->
        <section class="fl-box">
            <div class="fl-box-head">
                <div>
                    <h3>
                        <i class="fa-solid fa-boxes-packing fl-t-brand"></i>
                        ขั้นที่ 3: รายการวัสดุที่ขอเบิกจาก <span id="reqActiveWhLabel" class="fl-t-brand"><?php echo h($warehouseById[(int)$header['warehouse_id']]['name_th'] ?? 'คลังวัสดุ'); ?></span>
                    </h3>
                    <p class="text-xs fl-t-sub mt-0.5">หากขอเบิกเกินยอดคงเหลือในคลัง ระบบยังอนุญาตให้ส่งใบเบิกได้ เพื่อรอคลังเติมของก่อนจ่ายจริง</p>
                </div>
                <button type="button" id="reqAddRowBtn" class="cc-btn cc-btn-ghost cc-btn-sm">
                    <i class="fa-solid fa-plus"></i> เพิ่มรายการ
                </button>
            </div>
            <div class="fl-box-body" id="reqItemsContainer">
                <?php foreach ($displayItems as $it): ?>
                    <?php reqRenderItemRow($materials, $it['material_id'], $it['qty']); ?>
                <?php endforeach; ?>
            </div>
        </section>

        <div class="flex items-center gap-3">
            <button type="submit" id="reqSubmitBtn" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-floppy-disk"></i>
                <span id="reqSubmitLabel">บันทึกใบเบิก</span>
            </button>
            <a href="<?php echo h(publicUrl(can('inventory.material.view') ? 'pm/inventory/index' : 'pm/index')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-xmark"></i> ยกเลิก
            </a>
        </div>
    </form>

    <!-- ============= รายการใบเบิก ============= -->
    <section class="fl-box">
        <div class="fl-box-head flex-wrap gap-2">
            <h3>
                <i class="fa-solid fa-clock-rotate-left fl-t-brand"></i>
                <?php echo $isAllScope ? 'รายการใบเบิกทั้งหมด' : 'ใบเบิกของฉัน'; ?> (<?php echo count($myRequisitions); ?>)
            </h3>
            <?php if (!empty($myRequisitions)): ?>
            <div class="fl-tabs" id="reqStatusTabs" style="margin-bottom: 0;">
                <button type="button" class="fl-on" data-status="">ทั้งหมด</button>
                <button type="button" data-status="pending">รอพิจารณา</button>
                <button type="button" data-status="approved">อนุมัติแล้ว</button>
                <button type="button" data-status="partially_issued">จ่ายบางส่วน</button>
                <button type="button" data-status="issued">จ่ายครบแล้ว</button>
                <button type="button" data-status="rejected">ไม่อนุมัติ</button>
            </div>
            <?php endif; ?>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[760px]" id="reqListTable">
                <thead>
                    <tr>
                        <th>เลขที่เอกสาร</th>
                        <th>คลังที่จ่าย</th>
                        <th>วันที่ขอเบิก</th>
                        <?php if ($isAllScope): ?>
                        <th>ผู้ขอเบิก / หน่วยงาน</th>
                        <?php endif; ?>
                        <th>วัตถุประสงค์</th>
                        <th>สถานะ</th>
                        <th class="text-right">รายละเอียด</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($myRequisitions)): ?>
                    <tr><td colspan="<?php echo $isAllScope ? 7 : 6; ?>">
                        <div class="fl-empty">
                            <i class="fa-solid fa-inbox"></i>
                            <b>ยังไม่มีใบเบิกที่สร้างไว้</b>
                            <p>สร้างใบขอเบิกใหม่จากแบบฟอร์มด้านบน</p>
                        </div>
                    </td></tr>
                    <?php else: foreach ($myRequisitions as $r):
                        $meta = reqStatusMeta($r['status']);
                        $reqDeptName = ($isAllScope && $r['department_id'] !== null) ? getDepartmentNameById((int)$r['department_id']) : null;
                    ?>
                    <tr data-status="<?php echo h($r['status']); ?>">
                        <td class="font-semibold fl-t-strong pm-num">
                            <?php echo h($r['doc_no']); ?>
                            <?php if (!empty($r['repair_id'])): ?>
                            <span class="fl-status fl-tone-brand text-[11px] ml-1" title="ผูกใบแจ้งซ่อม">
                                <i class="fa-solid fa-screwdriver-wrench"></i> #R<?php echo str_pad((string)(int)$r['repair_id'], 4, '0', STR_PAD_LEFT); ?>
                            </span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="text-xs font-semibold fl-t-strong"><?php echo h($r['warehouse_name'] ?? 'คลังพัสดุกลาง'); ?></span>
                        </td>
                        <td><?php echo h(thaiDate($r['requested_date'], false)); ?></td>
                        <?php if ($isAllScope): ?>
                        <td>
                            <?php echo h($r['creator_name'] ?? '-'); ?>
                            <?php if ($reqDeptName !== null): ?>
                            <span class="text-xs fl-t-sub block"><?php echo h($reqDeptName); ?></span>
                            <?php endif; ?>
                        </td>
                        <?php endif; ?>
                        <td><?php echo h(mb_strimwidth((string)($r['purpose'] ?? '-'), 0, 60, '...')); ?></td>
                        <td>
                            <span class="fl-status <?php echo h($meta['class']); ?>"<?php echo $meta['style'] !== '' ? ' style="' . h($meta['style']) . '"' : ''; ?>>
                                <i class="fa-solid <?php echo h($meta['icon']); ?>"></i> <?php echo h($meta['label']); ?>
                            </span>
                        </td>
                        <td class="text-right">
                            <a href="<?php echo h(publicUrl('pm/inventory/requisition_view?id=' . (int)$r['id'])); ?>"
                               class="cc-btn cc-btn-ghost cc-btn-sm">
                                <i class="fa-solid fa-eye"></i> ดู
                            </a>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<script>
var REQ_ROW_TEMPLATE   = <?php echo json_encode($reqRowTemplateHtml, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
var REQ_MATERIALS      = <?php echo json_encode($materialsForJs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
var REQ_WH_STOCK       = <?php echo json_encode($whStockMap, JSON_UNESCAPED_UNICODE); ?>;
var REQ_WH_CATS        = <?php echo json_encode($whCategoryMap, JSON_UNESCAPED_UNICODE); ?>;
var REQ_PREV_TEMPLATES = <?php echo json_encode($prevTemplatesJs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>;
var reqComboState      = new WeakMap();
var reqOpenInput       = null;
var reqFormDirty       = false;

function reqEsc(s) {
    var d = document.createElement('div');
    d.textContent = String(s);
    return d.innerHTML;
}

function reqFormatQty(n) {
    return (Math.round(n * 1000) / 1000).toString();
}

function reqCurrentWhId() {
    var el = document.getElementById('f_warehouse_id');
    return el ? (parseInt(el.value, 10) || 1) : 1;
}

function reqGetWhStock(matId) {
    var whId = reqCurrentWhId();
    if (REQ_WH_STOCK[whId] && REQ_WH_STOCK[whId][matId]) {
        return REQ_WH_STOCK[whId][matId];
    }
    return { qty: 0, low: false };
}

function reqMaterialBelongsToWh(m, whId) {
    var showAll = document.getElementById('reqShowAllCatalog');
    if (showAll && showAll.checked) { return true; }
    if (REQ_WH_STOCK[whId] && REQ_WH_STOCK[whId][m.id] !== undefined) { return true; }
    if (m.primaryWh === whId) { return true; }
    var cats = REQ_WH_CATS[whId] || [];
    if (cats.length === 0) { return true; }
    return cats.indexOf(m.catId) !== -1;
}

window.reqSelectWarehouse = function (whId) {
    var hidden = document.getElementById('f_warehouse_id');
    if (!hidden) { return; }
    hidden.value = String(whId);
    document.querySelectorAll('#reqWarehouseCards .req-wh-card').forEach(function (card) {
        var isMatch = parseInt(card.getAttribute('data-wh-id'), 10) === parseInt(whId, 10);
        card.classList.toggle('is-selected', isMatch);
        card.setAttribute('aria-checked', isMatch ? 'true' : 'false');
        if (isMatch) {
            var nameEl = card.querySelector('.text-sm');
            var lbl = document.getElementById('reqActiveWhLabel');
            if (nameEl && lbl) { lbl.textContent = nameEl.textContent; }
        }
    });
    if (reqOpenInput) {
        reqComboClose(reqOpenInput);
    }
    reqRefreshAllRowWarnings();
};

document.querySelectorAll('#reqWarehouseCards .req-wh-card').forEach(function (card) {
    card.addEventListener('click', function () {
        reqFormDirty = true;
        reqSelectWarehouse(parseInt(card.getAttribute('data-wh-id'), 10));
    });
});

function reqSyncRemoveButtons() {
    var rows = document.querySelectorAll('#reqItemsContainer .req-item-row');
    var onlyOne = rows.length <= 1;
    rows.forEach(function (row) {
        var btn = row.querySelector('.req-btn-remove');
        if (btn) { btn.disabled = onlyOne; }
    });
}

function reqComboFilter(query) {
    var whId = reqCurrentWhId();
    var q = query.trim().toLowerCase();
    var pool = REQ_MATERIALS.filter(function (m) {
        return reqMaterialBelongsToWh(m, whId);
    });
    if (pool.length === 0) {
        pool = REQ_MATERIALS;
    }
    if (q === '') { return pool; }
    return pool.filter(function (m) {
        return (m.code + ' ' + m.name + ' ' + m.generic).toLowerCase().indexOf(q) !== -1;
    });
}

function reqEnsureComboList(input) {
    if (input._comboList) {
        return input._comboList;
    }
    var wrap = input.closest('.req-combo-wrap');
    var listEl = wrap ? wrap.querySelector('.req-combo-list') : null;
    if (!listEl) {
        listEl = document.createElement('div');
        listEl.className = 'req-combo-list pm-th';
        listEl.setAttribute('role', 'listbox');
        listEl.hidden = true;
    } else {
        listEl.classList.add('pm-th');
    }
    input._comboList = listEl;
    listEl._comboInput = input;
    document.body.appendChild(listEl);

    listEl.addEventListener('mousedown', function (e) {
        var opt = e.target.closest('.req-combo-option');
        if (!opt) { return; }
        e.preventDefault();
        var ownerInput = listEl._comboInput;
        if (!ownerInput) { return; }
        var id = parseInt(opt.getAttribute('data-id'), 10);
        var material = REQ_MATERIALS.find(function (m) { return m.id === id; });
        if (material) { reqComboSelect(ownerInput, material); }
    });

    return listEl;
}

function reqPositionComboList(input) {
    var listEl = input ? input._comboList : null;
    if (!listEl || listEl.hidden) { return; }
    var rect = input.getBoundingClientRect();
    var vw = window.innerWidth || document.documentElement.clientWidth;
    var vh = window.innerHeight || document.documentElement.clientHeight;
    if ((rect.width === 0 && rect.height === 0) || rect.bottom < 0 || rect.top > vh) {
        reqComboClose(input);
        return;
    }
    var width = Math.min(Math.max(rect.width, 300), vw - 16);
    var left = Math.max(8, Math.min(rect.left, vw - width - 8));
    var spaceBelow = vh - rect.bottom - 12;
    var spaceAbove = rect.top - 12;

    listEl.style.position = 'fixed';
    listEl.style.zIndex = '9999';
    listEl.style.left = left + 'px';
    listEl.style.right = 'auto';
    listEl.style.width = width + 'px';

    if (spaceBelow < 200 && spaceAbove > spaceBelow) {
        listEl.style.top = 'auto';
        listEl.style.bottom = (vh - rect.top + 4) + 'px';
        listEl.style.maxHeight = Math.min(288, Math.max(120, spaceAbove)) + 'px';
    } else {
        listEl.style.bottom = 'auto';
        listEl.style.top = (rect.bottom + 4) + 'px';
        listEl.style.maxHeight = Math.min(288, Math.max(150, spaceBelow)) + 'px';
    }
}

function reqCleanupRow(row) {
    if (!row) { return; }
    var input = row.querySelector('.req-combo-input');
    if (input && input._comboList) {
        if (reqOpenInput === input) {
            reqOpenInput = null;
        }
        input._comboList.remove();
        input._comboList._comboInput = null;
        input._comboList = null;
    }
}

function reqCleanupAllRows(containerEl) {
    if (!containerEl) { return; }
    containerEl.querySelectorAll('.req-item-row').forEach(reqCleanupRow);
}

function reqComboGetEls(input) {
    var wrap = input.closest('.req-combo-wrap');
    var row  = input.closest('.req-item-row');
    return {
        row: row,
        input: input,
        hidden: wrap.querySelector('.req-combo-value'),
        list: reqEnsureComboList(input),
        err: wrap.querySelector('.req-combo-err'),
        dupWarn: wrap.querySelector('.req-dup-warn'),
        unitHint: row ? row.querySelector('.req-unit-hint') : null,
        qtyInput: row ? row.querySelector('.req-qty-input') : null,
        stockWarn: row ? row.querySelector('.req-stock-warn') : null,
    };
}

function reqRefreshAllRowWarnings() {
    var seenFirstRow = {};
    var rows = document.querySelectorAll('#reqItemsContainer .req-item-row');
    rows.forEach(function (row) {
        var input = row.querySelector('.req-combo-input');
        var els = reqComboGetEls(input);
        var mid = parseInt(els.hidden.value, 10) || 0;
        var mat = mid > 0 ? REQ_MATERIALS.find(function (m) { return m.id === mid; }) : null;

        if (els.unitHint) {
            els.unitHint.textContent = mat ? ('(' + mat.unit + ')') : '';
        }

        // Duplicate check
        if (mid > 0) {
            if (seenFirstRow[mid]) {
                if (els.dupWarn) { els.dupWarn.classList.remove('hidden'); }
            } else {
                seenFirstRow[mid] = row;
                if (els.dupWarn) { els.dupWarn.classList.add('hidden'); }
            }
        } else if (els.dupWarn) {
            els.dupWarn.classList.add('hidden');
        }

        // Stock warning check (non-blocking)
        if (els.stockWarn && els.qtyInput) {
            var qVal = parseFloat(els.qtyInput.value);
            if (mat && !isNaN(qVal) && qVal > 0) {
                var st = reqGetWhStock(mid);
                if (qVal > st.qty) {
                    els.stockWarn.innerHTML = '<i class="fa-solid fa-circle-exclamation"></i> เกินคงเหลือคลังนี้ (มี ' + reqEsc(reqFormatQty(st.qty)) + ' ' + reqEsc(mat.unit) + ')';
                    els.stockWarn.classList.remove('hidden');
                } else {
                    els.stockWarn.classList.add('hidden');
                }
            } else {
                els.stockWarn.classList.add('hidden');
            }
        }
    });
}

function reqComboRenderList(listEl, items, activeIndex) {
    if (items.length === 0) {
        listEl.innerHTML = '<div class="req-combo-empty">ไม่พบวัสดุที่ตรงกับคำค้นหาในคลังนี้ (ติ๊ก "แสดงวัสดุข้ามหมวดทั้งหมด" ด้านบนเพื่อค้นหาทั้งโรงพยาบาล)</div>';
        return;
    }
    var html = '';
    items.slice(0, 60).forEach(function (m, idx) {
        var st = reqGetWhStock(m.id);
        var stockCls = (st.qty <= 0 || st.low) ? 'req-combo-stock req-combo-low' : 'req-combo-stock';
        var activeCls = idx === activeIndex ? ' req-combo-active' : '';
        var hadBadge = m.highAlert ? ' <span class="fl-status fl-tone-bad text-[10px]">HAD</span>' : '';
        html += '<div class="req-combo-option' + activeCls + '" data-id="' + m.id + '" role="option">'
            + '<div class="req-combo-main">'
                + '<div class="req-combo-code pm-num">' + reqEsc(m.code) + hadBadge + '</div>'
                + '<div class="req-combo-name">' + reqEsc(m.name) + (m.generic ? ' (' + reqEsc(m.generic) + ')' : '') + '</div>'
            + '</div>'
            + '<div class="' + stockCls + ' pm-num">คงเหลือ ' + reqEsc(reqFormatQty(st.qty)) + ' ' + reqEsc(m.unit) + '</div>'
        + '</div>';
    });
    listEl.innerHTML = html;
}

function reqComboScrollActive(listEl) {
    var active = listEl.querySelector('.req-combo-active');
    if (active) { active.scrollIntoView({ block: 'nearest' }); }
}

function reqComboOpen(input) {
    if (reqOpenInput && reqOpenInput !== input) {
        reqComboDismissAndValidate(reqOpenInput);
    }
    var els = reqComboGetEls(input);
    var items = reqComboFilter(input.value);
    reqComboState.set(input, { items: items.slice(0, 60), activeIndex: -1 });
    reqComboRenderList(els.list, items, -1);
    els.list.hidden = false;
    input.setAttribute('aria-expanded', 'true');
    reqOpenInput = input;
    reqPositionComboList(input);
}

function reqComboClose(input) {
    if (!input) { return; }
    var listEl = input._comboList || (input.closest('.req-combo-wrap') && input.closest('.req-combo-wrap').querySelector('.req-combo-list'));
    if (listEl) {
        listEl.hidden = true;
    }
    input.setAttribute('aria-expanded', 'false');
    if (reqOpenInput === input) {
        reqOpenInput = null;
    }
}

function reqComboDismissAndValidate(input) {
    if (!input || !input.isConnected) { return; }
    reqComboClose(input);
    var wrap = input.closest('.req-combo-wrap');
    var hidden = wrap ? wrap.querySelector('.req-combo-value') : null;
    if (hidden && hidden.value === '' && input.value.trim() !== '') {
        input.value = '';
    }
}

function reqComboSelect(input, material) {
    var els = reqComboGetEls(input);
    input.value = material.code + ' — ' + material.name;
    els.hidden.value = material.id;
    input.classList.remove('req-combo-invalid');
    if (els.err) { els.err.classList.add('hidden'); }
    reqComboClose(input);
    reqFormDirty = true;
    reqRefreshAllRowWarnings();
}

var reqItemsContainer = document.getElementById('reqItemsContainer');

reqItemsContainer.addEventListener('input', function (e) {
    reqFormDirty = true;
    if (e.target.classList.contains('req-qty-input')) {
        reqRefreshAllRowWarnings();
        return;
    }
    if (!e.target.classList.contains('req-combo-input')) { return; }
    var input = e.target;
    var els = reqComboGetEls(input);
    els.hidden.value = '';
    input.classList.remove('req-combo-invalid');
    if (els.err) { els.err.classList.add('hidden'); }
    reqRefreshAllRowWarnings();
    reqComboOpen(input);
});

reqItemsContainer.addEventListener('focusin', function (e) {
    if (!e.target.classList.contains('req-combo-input')) { return; }
    reqComboOpen(e.target);
});

reqItemsContainer.addEventListener('keydown', function (e) {
    if (!e.target.classList.contains('req-combo-input')) { return; }
    var input = e.target;
    var els = reqComboGetEls(input);

    if (e.key === 'ArrowDown') {
        e.preventDefault();
        if (els.list.hidden) { reqComboOpen(input); }
        var state = reqComboState.get(input);
        state.activeIndex = Math.min(state.activeIndex + 1, state.items.length - 1);
        reqComboRenderList(els.list, state.items, state.activeIndex);
        reqComboScrollActive(els.list);
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        var stateUp = reqComboState.get(input);
        if (!stateUp) { return; }
        stateUp.activeIndex = Math.max(stateUp.activeIndex - 1, 0);
        reqComboRenderList(els.list, stateUp.items, stateUp.activeIndex);
        reqComboScrollActive(els.list);
    } else if (e.key === 'Enter') {
        var stateEnter = reqComboState.get(input);
        if (stateEnter && !els.list.hidden && stateEnter.activeIndex >= 0) {
            e.preventDefault();
            reqComboSelect(input, stateEnter.items[stateEnter.activeIndex]);
        }
    } else if (e.key === 'Escape') {
        reqComboClose(input);
    }
});

reqItemsContainer.addEventListener('click', function (e) {
    var mergeBtn = e.target.closest('.req-merge-dup-btn');
    if (!mergeBtn) { return; }
    var dupRow = mergeBtn.closest('.req-item-row');
    var mid = dupRow.querySelector('.req-combo-value').value;
    if (!mid) { return; }
    var allRows = Array.from(reqItemsContainer.querySelectorAll('.req-item-row'));
    var firstRow = allRows.find(function (r) {
        return r !== dupRow && r.querySelector('.req-combo-value').value === mid;
    });
    if (firstRow) {
        var q1 = parseFloat(firstRow.querySelector('.req-qty-input').value) || 0;
        var q2 = parseFloat(dupRow.querySelector('.req-qty-input').value) || 0;
        firstRow.querySelector('.req-qty-input').value = reqFormatQty(q1 + q2);
        if (allRows.length > 1) {
            reqCleanupRow(dupRow);
            dupRow.remove();
        } else {
            dupRow.querySelector('.req-combo-input').value = '';
            dupRow.querySelector('.req-combo-value').value = '';
            dupRow.querySelector('.req-qty-input').value = '';
        }
        reqSyncRemoveButtons();
        reqRefreshAllRowWarnings();
    }
});

document.addEventListener('mousedown', function (e) {
    if (!reqOpenInput) { return; }
    var listEl = reqOpenInput._comboList;
    if (e.target === reqOpenInput || reqOpenInput.contains(e.target)) { return; }
    if (listEl && (e.target === listEl || listEl.contains(e.target))) { return; }
    reqComboDismissAndValidate(reqOpenInput);
});

document.addEventListener('focusin', function (e) {
    if (!reqOpenInput) { return; }
    var listEl = reqOpenInput._comboList;
    if (e.target === reqOpenInput) { return; }
    if (listEl && (e.target === listEl || listEl.contains(e.target))) { return; }
    reqComboDismissAndValidate(reqOpenInput);
});

window.addEventListener('scroll', function (e) {
    if (!reqOpenInput || !reqOpenInput._comboList) { return; }
    if (e.target === reqOpenInput._comboList || reqOpenInput._comboList.contains(e.target)) { return; }
    reqPositionComboList(reqOpenInput);
}, true);

window.addEventListener('resize', function () {
    if (reqOpenInput) {
        reqPositionComboList(reqOpenInput);
    }
});

function reqRemoveRow(btn) {
    var rows = reqItemsContainer.querySelectorAll('.req-item-row');
    if (rows.length <= 1) { return; }
    var row = btn.closest('.req-item-row');
    reqCleanupRow(row);
    row.remove();
    reqSyncRemoveButtons();
    reqRefreshAllRowWarnings();
}

document.getElementById('reqAddRowBtn').addEventListener('click', function () {
    reqItemsContainer.insertAdjacentHTML('beforeend', REQ_ROW_TEMPLATE);
    reqSyncRemoveButtons();
});

// คัดลอกจากใบเบิกครั้งก่อน
var copyBtn = document.getElementById('reqCopyPrevBtn');
if (copyBtn) {
    copyBtn.addEventListener('click', function () {
        var sel = document.getElementById('reqCopyPrevSelect');
        if (!sel || sel.value === '') {
            window.pmAlert('กรุณาเลือกใบเบิกครั้งก่อนที่ต้องการคัดลอกรายการ', 'info');
            return;
        }
        var tpl = REQ_PREV_TEMPLATES[parseInt(sel.value, 10)];
        if (!tpl || !tpl.items || tpl.items.length === 0) { return; }
        reqSelectWarehouse(tpl.warehouse_id);
        var purpEl = document.getElementById('f_purpose');
        if (purpEl && purpEl.value.trim() === '' && tpl.purpose) {
            purpEl.value = tpl.purpose;
        }
        reqCleanupAllRows(reqItemsContainer);
        reqItemsContainer.innerHTML = '';
        tpl.items.forEach(function (it) {
            reqItemsContainer.insertAdjacentHTML('beforeend', REQ_ROW_TEMPLATE);
            var rows = reqItemsContainer.querySelectorAll('.req-item-row');
            var last = rows[rows.length - 1];
            last.querySelector('.req-combo-input').value = it.code + ' — ' + it.name;
            last.querySelector('.req-combo-value').value = String(it.material_id);
            last.querySelector('.req-qty-input').value = reqFormatQty(it.qty);
        });
        reqFormDirty = true;
        reqSyncRemoveButtons();
        reqRefreshAllRowWarnings();
    });
}

document.getElementById('f_purpose').addEventListener('input', function () { reqFormDirty = true; });
document.getElementById('f_requested_date').addEventListener('change', function () { reqFormDirty = true; });

window.addEventListener('beforeunload', function (e) {
    if (reqFormDirty) {
        e.preventDefault();
        e.returnValue = '';
    }
});

reqSyncRemoveButtons();
reqRefreshAllRowWarnings();

// แท็บกรองสถานะในตารางใบเบิกของฉัน
document.querySelectorAll('#reqStatusTabs button').forEach(function (btn) {
    btn.addEventListener('click', function () {
        document.querySelectorAll('#reqStatusTabs button').forEach(function (b) { b.classList.remove('fl-on'); });
        btn.classList.add('fl-on');
        var status = btn.getAttribute('data-status') || '';
        document.querySelectorAll('#reqListTable tbody tr[data-status]').forEach(function (tr) {
            tr.style.display = (status === '' || tr.getAttribute('data-status') === status) ? '' : 'none';
        });
    });
});

document.getElementById('reqForm').addEventListener('submit', function (e) {
    var invalidInput = null;
    reqItemsContainer.querySelectorAll('.req-item-row').forEach(function (row) {
        var hidden = row.querySelector('.req-combo-value');
        var qty = row.querySelector('input[name="qty[]"]');
        if ((!hidden.value || hidden.value === '0') && qty.value.trim() !== '' && !invalidInput) {
            invalidInput = row.querySelector('.req-combo-input');
        }
    });
    if (invalidInput) {
        e.preventDefault();
        var els = reqComboGetEls(invalidInput);
        invalidInput.classList.add('req-combo-invalid');
        if (els.err) { els.err.classList.remove('hidden'); }
        invalidInput.focus();
        invalidInput.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'center' });
        return;
    }

    reqFormDirty = false;
    var btn = document.getElementById('reqSubmitBtn');
    var label = document.getElementById('reqSubmitLabel');
    btn.disabled = true;
    label.textContent = 'กำลังบันทึก...';
});
</script>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
