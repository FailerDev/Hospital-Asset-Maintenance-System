<?php
// public/pm/inventory/index.php — ศูนย์บัญชาการคลังวัสดุหลายคลัง (Multi-Warehouse Command Hub)
// รองรับการแยกคลังใหญ่ 7 คลัง + คลังย่อย/รพ.สต. เครือข่าย พร้อม KPI มูลค่าล็อตจริง แจ้งเตือนวันหมดอายุ และคิวตรวจ Lot QC (ISO 15189)
// กฎเหล็ก: ห้ามใช้อักขระ Emoji เด็ดขาด ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM classes (kit.css)

$pageTitle = 'หน้าแรกคลังวัสดุ';
require __DIR__ . '/../../../src/init.php';

requirePermission('inventory.material.view');

require_once __DIR__ . '/_warehouse_bar.php';
require_once __DIR__ . '/../../../src/modules/inventory/materials.php';
require_once __DIR__ . '/../../../src/modules/inventory/receiving.php';
require_once __DIR__ . '/../../../src/modules/inventory/lots.php';
require_once __DIR__ . '/../../../src/modules/shared/master_data.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId       = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$selectedWhId = activeWarehouseSelection($userId, true);

// ---------------------------------------------------------------------------
// POST: บันทึกผลการตรวจคุณภาพล็อต (ISO 15189 Lab Lot QC Pass / Hold / Recall)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'lot_qc') {
    $backWh = isset($_POST['back_wh']) && $_POST['back_wh'] !== '' ? (string)$_POST['back_wh'] : ($selectedWhId !== null ? (string)$selectedWhId : 'all');
    $redirectUrl = publicUrl('pm/inventory/index?switch_wh=' . urlencode($backWh) . '&tab=expiry');

    if (!verifyCsrfToken()) {
        $_SESSION['inv_hub_err'] = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
        header('Location: ' . $redirectUrl);
        exit;
    }

    $lotId    = (int)($_POST['lot_id'] ?? 0);
    $decision = trim((string)($_POST['decision'] ?? ''));
    $qcNote   = trim((string)($_POST['qc_note'] ?? ''));

    try {
        $lot = $lotId > 0 ? lotGet($lotId) : null;
        if ($lot === null) {
            throw new InvalidArgumentException('ไม่พบข้อมูลล็อตวัสดุที่ต้องการบันทึกผล QC');
        }
        $lotWhId = (int)($lot['warehouse_id'] ?? 1);
        if (!canOnWarehouse('inventory.receipt.create|inventory.material.manage', $lotWhId, $userId)) {
            throw new RuntimeException('คุณไม่มีสิทธิ์บันทึกผลตรวจ QC สำหรับคลังวัสดุนี้');
        }
        releaseLotQc($lotId, $decision, $qcNote !== '' ? $qcNote : null, $userId);
        $labelMap = [
            'pass'       => 'ปลดล็อกล็อตผ่าน QC พร้อมเบิกจ่ายเรียบร้อยแล้ว',
            'hold'       => 'สั่งระงับการใช้ล็อตชั่วคราว (Hold) เรียบร้อยแล้ว',
            'recall'     => 'บันทึกเรียกคืนล็อต (Recalled) เรียบร้อยแล้ว',
            'quarantine' => 'ย้ายล็อตเข้าสถานะกักกันรอตรวจ QC เรียบร้อยแล้ว',
        ];
        $_SESSION['inv_hub_ok'] = $labelMap[$decision] ?? 'บันทึกสถานะ QC ของล็อตเรียบร้อยแล้ว';
    } catch (PDOException $e) {
        error_log('pm/inventory/index.php (lot_qc): ' . $e->getMessage());
        $_SESSION['inv_hub_err'] = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
    } catch (InvalidArgumentException | RuntimeException $e) {
        $_SESSION['inv_hub_err'] = $e->getMessage();
    } catch (Throwable $e) {
        error_log('pm/inventory/index.php (lot_qc): ' . $e->getMessage());
        $_SESSION['inv_hub_err'] = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
    }

    header('Location: ' . $redirectUrl);
    exit;
}

$flashOk  = $_SESSION['inv_hub_ok'] ?? null;
$flashErr = $_SESSION['inv_hub_err'] ?? null;
unset($_SESSION['inv_hub_ok'], $_SESSION['inv_hub_err']);

$allowedWarehouses = userAllowedWarehouses($userId, 'inventory.material.view');
if (empty($allowedWarehouses)) {
    $allowedWarehouses = warehouseList(['active_only' => true]);
}
$allowedIdsMap = [];
foreach ($allowedWarehouses as $aw) {
    $allowedIdsMap[(int)$aw['id']] = true;
}

// ถ้าผู้ใช้เลือกคลังที่ตนเองไม่มีสิทธิ์ดู ให้ตกกลับไปคลังเริ่มต้นของตน
if ($selectedWhId !== null && !isset($allowedIdsMap[$selectedWhId]) && !hasGlobalWarehouseAccess($userId)) {
    $selectedWhId = defaultWarehouseIdForUser($userId);
    setActiveWarehouse($selectedWhId);
}

$selectedWarehouse = ($selectedWhId !== null && $selectedWhId > 0) ? warehouseGet($selectedWhId) : null;

$hubMetrics          = ['totals' => [], 'by_warehouse' => []];
$queues              = [
    'low_stock'            => [],
    'expiring_lots'        => [],
    'quarantine_lots'      => [],
    'draft_receipts'       => [],
    'recent_receipts'      => [],
    'pending_requisitions' => [],
];
$unpulledInspections = [];
$viewingFy           = null;
$loadError           = null;

try {
    $hubMetrics          = warehouseHubMetrics($selectedWhId);
    $queues              = warehouseActionQueues($selectedWhId, 15);
    $unpulledInspections = unpulledInspectionsForReceiving($selectedWhId);
    $viewingFyId         = viewingFiscalYearId();
    foreach (listFiscalYears() as $fy) {
        if ((int)$fy['id'] === $viewingFyId) {
            $viewingFy = $fy;
            break;
        }
    }
} catch (Throwable $e) {
    error_log('pm/inventory/index.php: ' . $e->getMessage());
    $loadError = 'ไม่สามารถโหลดข้อมูลสรุปคลังวัสดุได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
}

// กรองการ์ดคลังตามคลังที่ผู้ใช้เข้าถึงได้ (และคำนวณ totals ใหม่กรณีดูทุกคลังแต่มีสิทธิ์บางคลัง)
$mainCards = [];
$subCards  = [];
$totals = [
    'sku_count'           => 0,
    'low_stock_count'     => 0,
    'stock_value'         => '0.00',
    'expiring_critical'   => 0,
    'expiring_warn'       => 0,
    'expired_count'       => 0,
    'quarantine_count'    => 0,
    'pending_req_approve' => 0,
    'pending_req_issue'   => 0,
    'draft_receipt_count' => 0,
];

foreach ($hubMetrics['by_warehouse'] ?? [] as $wid => $m) {
    $widInt = (int)$wid;
    if (!hasGlobalWarehouseAccess($userId) && !isset($allowedIdsMap[$widInt])) {
        continue;
    }
    $whRow = $m['warehouse'];
    if (($whRow['warehouse_kind'] ?? 'main') === 'main') {
        $mainCards[$widInt] = $m;
    } else {
        $subCards[$widInt] = $m;
    }

    if ($selectedWhId !== null && $selectedWhId > 0 && $widInt !== $selectedWhId) {
        continue;
    }
    $totals['sku_count']           += (int)$m['sku_count'];
    $totals['low_stock_count']     += (int)$m['low_stock_count'];
    $totals['stock_value']          = bcadd($totals['stock_value'], (string)$m['stock_value'], 2);
    $totals['expiring_critical']   += (int)$m['expiring_critical'];
    $totals['expiring_warn']       += (int)$m['expiring_warn'];
    $totals['expired_count']       += (int)$m['expired_count'];
    $totals['quarantine_count']    += (int)$m['quarantine_count'];
    $totals['pending_req_approve'] += (int)$m['pending_req_approve'];
    $totals['pending_req_issue']   += (int)$m['pending_req_issue'];
    $totals['draft_receipt_count'] += (int)$m['draft_receipt_count'];
}

$expiryTotalAlert = $totals['expired_count'] + $totals['expiring_critical'] + $totals['expiring_warn'] + $totals['quarantine_count'];
$pendingTaskCount = $totals['pending_req_approve'] + $totals['pending_req_issue'] + $totals['draft_receipt_count'] + count($unpulledInspections);

$initialTab = isset($_GET['tab']) ? (string)$_GET['tab'] : '';
if (!in_array($initialTab, ['tasks', 'low', 'expiry', 'recent'], true)) {
    $initialTab = $pendingTaskCount > 0 ? 'tasks' : ($expiryTotalAlert > 0 ? 'expiry' : ($totals['low_stock_count'] > 0 ? 'low' : 'recent'));
}
$initialKindView = ($selectedWarehouse !== null && ($selectedWarehouse['warehouse_kind'] ?? 'main') !== 'main') ? 'sub' : 'main';
$whParamSuffix   = ($selectedWhId !== null && $selectedWhId > 0) ? ('?warehouse_id=' . (int)$selectedWhId) : '';

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .wh-card {
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        gap: 14px;
        padding: 18px;
        border-radius: var(--radius-card);
        border: 1.5px solid var(--card-border);
        background: var(--surface);
        box-shadow: var(--shadow-card);
        transition: transform 0.18s ease, box-shadow 0.18s ease, border-color 0.18s ease;
    }
    .wh-card:hover {
        transform: translateY(-2px);
        box-shadow: var(--shadow-hover);
    }
    .wh-card.is-selected {
        border-color: var(--from);
        box-shadow: 0 0 0 3px color-mix(in srgb, var(--from) 18%, transparent), var(--shadow-card);
    }
    .wh-card-metrics {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 10px;
        padding: 10px 12px;
        border-radius: 12px;
        background: var(--sunken);
        border: 1px solid var(--border);
    }
</style>

<div class="pm-th space-y-6">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'คลังวัสดุ'],
    ]); ?>

    <!-- ============= HERO BANNER + MULTI-WAREHOUSE CONTEXT SWITCHER ============= -->
    <div class="fl-banner fl-hero">
        <div class="min-w-0">
            <span class="fl-eyebrow">
                <i class="<?php echo h($selectedWarehouse !== null ? ($selectedWarehouse['icon'] ?: 'fa-solid fa-warehouse') : 'fa-solid fa-boxes-stacked'); ?>"></i>
                <?php echo $selectedWarehouse !== null ? h(whKindLabel($selectedWarehouse['warehouse_kind']) . ' · ' . $selectedWarehouse['code']) : 'ศูนย์บัญชาการคลังพัสดุหลายคลัง (Multi-Warehouse Hub)'; ?>
            </span>
            <h1 class="mt-2 mb-1">
                <?php echo $selectedWarehouse !== null ? h($selectedWarehouse['name_th']) : 'หน้าแรกคลังวัสดุ (ภาพรวมทุกคลัง)'; ?>
            </h1>
            <p>
                <?php if ($selectedWarehouse !== null): ?>
                    โปรไฟล์ <?php echo h(whProfileLabel($selectedWarehouse['profile_type'])); ?>
                    <?php if (!empty($selectedWarehouse['department_name'])): ?>
                        · หน่วยงานรับผิดชอบ: <?php echo h($selectedWarehouse['department_name']); ?>
                    <?php endif; ?>
                <?php else: ?>
                    บริหารแยกคลังพัสดุกลาง คลังยา คลัง Lab คลังเวชภัณฑ์ คลังทันตกรรม คลังคอมพิวเตอร์ คลังช่าง และคลังย่อยอย่างครบวงจร
                <?php endif; ?>
            </p>
            <div class="fl-hero-chips">
                <?php if ($viewingFy !== null): ?>
                <span class="fl-hero-chip">
                    <i class="fa-solid fa-calendar-check"></i>
                    ปีงบประมาณ <span class="pm-num"><?php echo h((string)$viewingFy['year_be']); ?></span>
                </span>
                <?php endif; ?>
                <?php if ($selectedWarehouse !== null): ?>
                    <?php if ((int)$selectedWarehouse['require_lot_no'] === 1): ?>
                        <span class="fl-hero-chip"><i class="fa-solid fa-barcode"></i> บังคับเลขล็อต</span>
                    <?php endif; ?>
                    <?php if ((int)$selectedWarehouse['require_expiry_date'] === 1): ?>
                        <span class="fl-hero-chip"><i class="fa-solid fa-clock"></i> บังคับวันหมดอายุ / FEFO</span>
                    <?php endif; ?>
                    <?php if ((int)$selectedWarehouse['default_quarantine_on_receive'] === 1): ?>
                        <span class="fl-hero-chip"><i class="fa-solid fa-flask-vial"></i> กักกันรอตรวจ Lot QC (ISO 15189)</span>
                    <?php endif; ?>
                <?php else: ?>
                    <span class="fl-hero-chip">
                        <i class="fa-solid fa-warehouse"></i>
                        คลังใหญ่ <span class="pm-num"><?php echo count($mainCards); ?></span> · คลังย่อย/รพ.สต. <span class="pm-num"><?php echo count($subCards); ?></span>
                    </span>
                <?php endif; ?>
            </div>
        </div>

        <div class="flex flex-col items-stretch sm:items-end gap-3 min-w-0 max-w-full">
            <form method="GET" action="<?php echo h(publicUrl('pm/inventory/index')); ?>" class="flex flex-wrap items-center gap-2 min-w-0 max-w-full w-full sm:w-auto">
                <label for="hubWhPicker" class="text-xs font-semibold shrink-0" style="color: var(--banner-ink);">มุมมองคลัง:</label>
                <select id="hubWhPicker" name="switch_wh" onchange="this.form.submit()" class="cc-select" style="flex: 1 1 190px; width: auto; min-width: 0; max-width: 100%;">
                    <option value="all" <?php echo $selectedWhId === null ? 'selected' : ''; ?>>
                        ทุกคลังวัสดุ (ภาพรวม <?php echo count($mainCards) + count($subCards); ?> คลัง)
                    </option>
                    <?php if (!empty($mainCards)): ?>
                    <optgroup label="คลังใหญ่ (Main Warehouses)">
                        <?php foreach ($mainCards as $wid => $mc): $mw = $mc['warehouse']; ?>
                        <option value="<?php echo (int)$wid; ?>" <?php echo ($selectedWhId === (int)$wid) ? 'selected' : ''; ?>>
                            <?php echo h($mw['code'] . ' — ' . $mw['name_th']); ?>
                        </option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php endif; ?>
                    <?php if (!empty($subCards)): ?>
                    <optgroup label="คลังย่อย / รพ.สต. เครือข่าย">
                        <?php foreach ($subCards as $wid => $sc): $sw = $sc['warehouse']; ?>
                        <option value="<?php echo (int)$wid; ?>" <?php echo ($selectedWhId === (int)$wid) ? 'selected' : ''; ?>>
                            <?php echo h($sw['code'] . ' — ' . $sw['name_th']); ?>
                        </option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php endif; ?>
                </select>
            </form>

            <div class="fl-hero-actions">
                <?php if (can('inventory.receipt.create') && ($selectedWhId === null || canOnWarehouse('inventory.receipt.create', $selectedWhId, $userId))): ?>
                <a href="<?php echo h(publicUrl('pm/inventory/receive' . $whParamSuffix)); ?>" class="fl-hero-btn fl-solid">
                    <i class="fa-solid fa-truck-ramp-box"></i> บันทึกใบรับเข้า
                </a>
                <?php endif; ?>
                <?php if (can('inventory.requisition.create')): ?>
                <a href="<?php echo h(publicUrl('pm/inventory/requisition' . $whParamSuffix)); ?>" class="fl-hero-btn">
                    <i class="fa-solid fa-file-export"></i> ขอเบิกวัสดุ
                </a>
                <?php endif; ?>
                <?php if (can('inventory.requisition.issue|inventory.requisition.create')): ?>
                <a href="<?php echo h(publicUrl('pm/inventory/transfer' . ($selectedWhId ? '?from_warehouse_id=' . (int)$selectedWhId : ''))); ?>" class="fl-hero-btn">
                    <i class="fa-solid fa-right-left"></i> โอนระหว่างคลัง
                </a>
                <?php endif; ?>
                <?php if (can('inventory.material.manage')): ?>
                <a href="<?php echo h(publicUrl('pm/inventory/warehouses')); ?>" class="fl-hero-btn">
                    <i class="fa-solid fa-warehouse"></i> ตั้งค่าคลังวัสดุ
                </a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if ($flashOk !== null): ?>
        <?php echo renderFlash('ok', $flashOk); ?>
    <?php endif; ?>
    <?php if ($flashErr !== null): ?>
        <?php echo renderFlash('bad', $flashErr); ?>
    <?php endif; ?>
    <?php if ($loadError !== null): ?>
        <?php echo renderFlash('bad', $loadError); ?>
    <?php endif; ?>

    <!-- ============= 5 KPI CARDS (มูลค่าคงคลังคำนวณจากต้นทุนล็อตจริง) ============= -->
    <div class="fl-kpis">
        <a href="<?php echo h(publicUrl('pm/inventory/materials' . ($selectedWhId ? '?switch_wh=' . (int)$selectedWhId : ''))); ?>" class="fl-kpi fl-tone-brand">
            <div class="fl-tile"><i class="fa-solid fa-clipboard-list"></i></div>
            <div class="fl-kpi-body">
                <small>รายการวัสดุในคลัง</small>
                <b class="pm-num"><?php echo number_format($totals['sku_count']); ?></b>
                <em><?php echo $selectedWarehouse !== null ? h($selectedWarehouse['name_th']) : 'รายการที่เปิดใช้งานรวม'; ?></em>
            </div>
        </a>

        <div class="fl-kpi fl-tone-info">
            <div class="fl-tile"><i class="fa-solid fa-sack-dollar"></i></div>
            <div class="fl-kpi-body">
                <small>มูลค่าคงคลังจริงตามล็อต</small>
                <b class="pm-num"><?php echo number_format((float)$totals['stock_value'], 2); ?></b>
                <em>บาท (คำนวณจากล็อตคงเหลือจริง)</em>
            </div>
        </div>

        <a href="<?php echo h(publicUrl('pm/inventory/materials?low_stock=1' . ($selectedWhId ? '&switch_wh=' . (int)$selectedWhId : ''))); ?>"
           class="fl-kpi <?php echo $totals['low_stock_count'] > 0 ? 'fl-tone-warn' : 'fl-tone-ok'; ?>">
            <div class="fl-tile"><i class="fa-solid fa-triangle-exclamation"></i></div>
            <div class="fl-kpi-body">
                <small>ต่ำกว่าจุดสั่งซื้อ</small>
                <b class="pm-num"><?php echo number_format($totals['low_stock_count']); ?></b>
                <em><?php echo $totals['low_stock_count'] > 0 ? 'รายการต้องจัดซื้อเติมสต็อก' : 'สต็อกอยู่ในเกณฑ์ปกติ'; ?></em>
            </div>
        </a>

        <button type="button" onclick="hubSwitchTab('expiry')"
                class="fl-kpi text-left <?php echo ($totals['expired_count'] > 0 || $totals['expiring_critical'] > 0 || $totals['quarantine_count'] > 0) ? 'fl-tone-bad' : ($totals['expiring_warn'] > 0 ? 'fl-tone-warn' : 'fl-tone-ok'); ?>">
            <div class="fl-tile"><i class="fa-solid fa-hourglass-half"></i></div>
            <div class="fl-kpi-body">
                <small>ใกล้หมดอายุ / รอตรวจ QC</small>
                <b class="pm-num"><?php echo number_format($expiryTotalAlert); ?></b>
                <em>
                    หมดอายุ <?php echo (int)$totals['expired_count']; ?>
                    · วิกฤต <?php echo (int)$totals['expiring_critical']; ?>
                    · กักกัน QC <?php echo (int)$totals['quarantine_count']; ?>
                </em>
            </div>
        </button>

        <button type="button" onclick="hubSwitchTab('tasks')"
                class="fl-kpi text-left <?php echo $pendingTaskCount > 0 ? 'fl-tone-warn' : 'fl-tone-ok'; ?>">
            <div class="fl-tile"><i class="fa-solid fa-inbox"></i></div>
            <div class="fl-kpi-body">
                <small>คิวงานรอดำเนินการ</small>
                <b class="pm-num"><?php echo number_format($pendingTaskCount); ?></b>
                <em>
                    อนุมัติ <?php echo (int)$totals['pending_req_approve']; ?>
                    · จ่าย <?php echo (int)$totals['pending_req_issue']; ?>
                    · ร่าง/ตรวจรับ <?php echo (int)($totals['draft_receipt_count'] + count($unpulledInspections)); ?>
                </em>
            </div>
        </button>
    </div>

    <!-- ============= VISUAL WAREHOUSE CARDS (คลังใหญ่ 7 คลัง vs คลังย่อย/รพ.สต.) ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <div class="flex flex-wrap items-center gap-3">
                <h3><i class="fa-solid fa-warehouse fl-t-brand"></i> แยกตามคลังวัสดุ</h3>
                <div class="fl-segmented" role="tablist" aria-label="ประเภทคลังวัสดุ">
                    <button type="button" id="hubKindMainBtn" class="<?php echo $initialKindView === 'main' ? 'fl-on' : ''; ?>" onclick="hubSwitchKind('main')">
                        <i class="fa-solid fa-building-shield"></i>
                        คลังใหญ่ (<span class="pm-num"><?php echo count($mainCards); ?></span>)
                    </button>
                    <button type="button" id="hubKindSubBtn" class="<?php echo $initialKindView === 'sub' ? 'fl-on' : ''; ?>" onclick="hubSwitchKind('sub')">
                        <i class="fa-solid fa-house-medical"></i>
                        คลังย่อย &amp; รพ.สต. เครือข่าย (<span class="pm-num"><?php echo count($subCards); ?></span>)
                    </button>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2 w-full sm:w-auto">
                <?php if ($selectedWhId !== null): ?>
                <a href="<?php echo h(publicUrl('pm/inventory/index?switch_wh=all')); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                    <i class="fa-solid fa-layer-group"></i> แสดงรวมทุกคลัง
                </a>
                <?php endif; ?>
                <input type="search" id="hubWhSearch" class="cc-input" style="height: 34px; width: 220px;" placeholder="ค้นหาชื่อหรือรหัสคลัง...">
            </div>
        </div>

        <div class="fl-box-body">
            <?php
            $renderCardGroup = function (array $cards, string $groupKey, bool $visible) use ($selectedWhId, $userId): void {
                ?>
                <div id="hubCardGroup-<?php echo h($groupKey); ?>" class="<?php echo $visible ? '' : 'hidden'; ?>">
                    <?php if (empty($cards)): ?>
                        <div class="fl-empty">
                            <i class="fa-solid fa-warehouse"></i>
                            <b>ยังไม่มีคลังในกลุ่มนี้</b>
                            <p>ผู้ดูแลระบบสามารถเพิ่มคลังใหญ่หรือคลังย่อยเพิ่มเติมได้ที่หน้าตั้งค่าคลังวัสดุ</p>
                        </div>
                    <?php else: ?>
                        <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
                            <?php foreach ($cards as $wid => $m):
                                $w        = $m['warehouse'];
                                $isSel    = ($selectedWhId === (int)$wid);
                                $toneCls  = whToneClass($w['theme_tone'] ?? 'brand');
                                $expCount = (int)$m['expired_count'] + (int)$m['expiring_critical'] + (int)$m['expiring_warn'];
                                $taskCnt  = (int)$m['pending_req_approve'] + (int)$m['pending_req_issue'] + (int)$m['draft_receipt_count'];
                                $isMain   = (($w['warehouse_kind'] ?? 'main') === 'main');
                            ?>
                            <article class="wh-card <?php echo $isSel ? 'is-selected' : ''; ?>"
                                     data-wh-search="<?php echo h(mb_strtolower($w['code'] . ' ' . $w['name_th'] . ' ' . ($w['department_name'] ?? ''), 'UTF-8')); ?>">
                                <div class="space-y-3">
                                    <div class="flex items-start justify-between gap-2">
                                        <div class="flex items-center gap-3 min-w-0">
                                            <div class="fl-tile <?php echo h($toneCls); ?>">
                                                <i class="<?php echo h($w['icon'] ?: 'fa-solid fa-warehouse'); ?>"></i>
                                            </div>
                                            <div class="min-w-0">
                                                <div class="flex items-center gap-1.5 flex-wrap">
                                                    <span class="text-xs font-bold font-mono fl-t-sub pm-num"><?php echo h($w['code']); ?></span>
                                                    <span class="fl-status <?php echo h($toneCls); ?>"><?php echo h(whProfileLabel($w['profile_type'])); ?></span>
                                                </div>
                                                <h4 class="text-base font-bold fl-t-strong truncate mt-0.5" title="<?php echo h($w['name_th']); ?>">
                                                    <?php echo h($w['name_th']); ?>
                                                </h4>
                                                <p class="text-xs fl-t-sub truncate">
                                                    <?php if (!$isMain && !empty($w['parent_warehouse_name'])): ?>
                                                        เบิก/โอนจาก: <?php echo h($w['parent_warehouse_name']); ?>
                                                    <?php elseif (!empty($w['department_name'])): ?>
                                                        ดูแลโดย: <?php echo h($w['department_name']); ?>
                                                    <?php else: ?>
                                                        <?php echo h(whKindLabel($w['warehouse_kind'])); ?>
                                                    <?php endif; ?>
                                                </p>
                                            </div>
                                        </div>
                                        <?php if ($isSel): ?>
                                            <span class="fl-status fl-tone-ok"><i class="fa-solid fa-circle-check"></i> กำลังดู</span>
                                        <?php endif; ?>
                                    </div>

                                    <div class="wh-card-metrics">
                                        <div>
                                            <span class="text-[11px] font-semibold fl-t-sub block">รายการวัสดุ</span>
                                            <strong class="text-base font-bold fl-t-strong pm-num"><?php echo number_format((int)$m['sku_count']); ?></strong>
                                            <span class="text-[11px] fl-t-sub">รายการ</span>
                                        </div>
                                        <div class="text-right">
                                            <span class="text-[11px] font-semibold fl-t-sub block">มูลค่าคงคลังจริง</span>
                                            <strong class="text-base font-bold fl-t-strong pm-num"><?php echo number_format((float)$m['stock_value'], 2); ?></strong>
                                            <span class="text-[11px] fl-t-sub">บาท</span>
                                        </div>
                                    </div>

                                    <div class="flex flex-wrap items-center gap-1.5 min-h-[26px]">
                                        <?php if ((int)$m['low_stock_count'] > 0): ?>
                                            <span class="fl-status fl-tone-warn">
                                                <i class="fa-solid fa-triangle-exclamation"></i> ใกล้หมด <span class="pm-num"><?php echo (int)$m['low_stock_count']; ?></span>
                                            </span>
                                        <?php endif; ?>
                                        <?php if ($expCount > 0): ?>
                                            <span class="fl-status <?php echo ((int)$m['expired_count'] + (int)$m['expiring_critical']) > 0 ? 'fl-tone-bad' : 'fl-tone-warn'; ?>">
                                                <i class="fa-solid fa-hourglass-end"></i> ใกล้หมดอายุ <span class="pm-num"><?php echo $expCount; ?></span>
                                            </span>
                                        <?php endif; ?>
                                        <?php if ((int)$m['quarantine_count'] > 0): ?>
                                            <span class="fl-status fl-tone-bad">
                                                <i class="fa-solid fa-flask-vial"></i> รอตรวจ QC <span class="pm-num"><?php echo (int)$m['quarantine_count']; ?></span>
                                            </span>
                                        <?php endif; ?>
                                        <?php if ($taskCnt > 0): ?>
                                            <span class="fl-status fl-tone-info">
                                                <i class="fa-solid fa-inbox"></i> งานค้าง <span class="pm-num"><?php echo $taskCnt; ?></span>
                                            </span>
                                        <?php endif; ?>
                                        <?php if ((int)$m['low_stock_count'] === 0 && $expCount === 0 && (int)$m['quarantine_count'] === 0 && $taskCnt === 0): ?>
                                            <span class="fl-status fl-tone-ok">
                                                <i class="fa-solid fa-circle-check"></i> สถานะคลังปกติ
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <div class="pt-3 border-t fl-bd flex flex-wrap items-center justify-between gap-2">
                                    <a href="<?php echo h(publicUrl('pm/inventory/index?switch_wh=' . (int)$wid)); ?>"
                                       class="cc-btn <?php echo $isSel ? 'cc-btn-ghost' : 'cc-btn-primary'; ?> cc-btn-sm">
                                        <i class="fa-solid fa-magnifying-glass-chart"></i>
                                        <?php echo $isSel ? 'ดูเฉพาะคลังนี้อยู่' : 'เจาะลึกคลังนี้'; ?>
                                    </a>
                                    <div class="inline-flex flex-wrap items-center gap-1.5">
                                        <a href="<?php echo h(publicUrl('pm/inventory/materials?switch_wh=' . (int)$wid)); ?>"
                                           class="cc-btn cc-btn-ghost cc-btn-sm" title="ดูทะเบียนวัสดุของคลังนี้">
                                            <i class="fa-solid fa-clipboard-list"></i> ทะเบียน
                                        </a>
                                        <?php if ($isMain && canOnWarehouse('inventory.receipt.create', (int)$wid, $userId)): ?>
                                            <a href="<?php echo h(publicUrl('pm/inventory/receive?warehouse_id=' . (int)$wid)); ?>"
                                               class="cc-btn cc-btn-ghost cc-btn-sm" title="รับวัสดุเข้าคลังนี้">
                                                <i class="fa-solid fa-plus"></i> รับเข้า
                                            </a>
                                        <?php elseif (!$isMain && can('inventory.requisition.issue|inventory.requisition.create')): ?>
                                            <a href="<?php echo h(publicUrl('pm/inventory/transfer?to_warehouse_id=' . (int)$wid . (!empty($w['parent_warehouse_id']) ? '&from_warehouse_id=' . (int)$w['parent_warehouse_id'] : ''))); ?>"
                                               class="cc-btn cc-btn-ghost cc-btn-sm" title="โอนเติมสต็อกเข้าคลังย่อยนี้">
                                                <i class="fa-solid fa-right-left"></i> โอนเติม
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </article>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
                <?php
            };

            $renderCardGroup($mainCards, 'main', $initialKindView === 'main');
            $renderCardGroup($subCards, 'sub', $initialKindView === 'sub');
            ?>
        </div>
    </section>

    <!-- ============= ACTION WORKSPACE TABS (งานค้าง / ใกล้หมด / ใกล้หมดอายุ & Lot QC / รับเข้าล่าสุด) ============= -->
    <section class="fl-box" id="hubWorkspaceSection">
        <div class="fl-box-head">
            <div class="fl-tabs" style="margin-bottom: 0;" role="tablist">
                <button type="button" class="hub-tab-btn <?php echo $initialTab === 'tasks' ? 'fl-on' : ''; ?>" data-tab="tasks" onclick="hubSwitchTab('tasks')">
                    <i class="fa-solid fa-inbox"></i>
                    งานรอดำเนินการ (<span class="pm-num"><?php echo number_format($pendingTaskCount); ?></span>)
                </button>
                <button type="button" class="hub-tab-btn <?php echo $initialTab === 'low' ? 'fl-on' : ''; ?>" data-tab="low" onclick="hubSwitchTab('low')">
                    <i class="fa-solid fa-triangle-exclamation"></i>
                    วัสดุใกล้หมด (<span class="pm-num"><?php echo number_format($totals['low_stock_count']); ?></span>)
                </button>
                <button type="button" class="hub-tab-btn <?php echo $initialTab === 'expiry' ? 'fl-on' : ''; ?>" data-tab="expiry" onclick="hubSwitchTab('expiry')">
                    <i class="fa-solid fa-flask-vial"></i>
                    ใกล้หมดอายุ &amp; กักกันรอ QC (<span class="pm-num"><?php echo number_format($expiryTotalAlert); ?></span>)
                </button>
                <button type="button" class="hub-tab-btn <?php echo $initialTab === 'recent' ? 'fl-on' : ''; ?>" data-tab="recent" onclick="hubSwitchTab('recent')">
                    <i class="fa-solid fa-truck-ramp-box"></i>
                    ใบรับเข้าล่าสุด (<span class="pm-num"><?php echo count($queues['recent_receipts']); ?></span>)
                </button>
            </div>
        </div>

        <!-- TAB 1: งานรอดำเนินการ (ใบตรวจรับรอดึงรับเข้า + ร่างใบรับเข้า + ใบเบิกรออนุมัติ/รอจ่าย) -->
        <div id="hubTab-tasks" class="hub-tab-panel <?php echo $initialTab === 'tasks' ? '' : 'hidden'; ?>">
            <?php if (empty($unpulledInspections) && empty($queues['draft_receipts']) && empty($queues['pending_requisitions'])): ?>
                <div class="fl-empty">
                    <i class="fa-solid fa-circle-check"></i>
                    <b>ไม่มีงานค้างในขณะนี้</b>
                    <p>ใบตรวจรับ ใบร่างรับเข้า และใบเบิกในขอบเขตที่เลือกได้รับการดำเนินการครบถ้วนแล้ว</p>
                </div>
            <?php else: ?>
                <div class="fl-box-body space-y-6">
                    <?php if (!empty($unpulledInspections)): ?>
                    <div>
                        <h4 class="text-sm font-bold fl-t-strong mb-2 flex items-center gap-2">
                            <i class="fa-solid fa-file-import fl-t-brand"></i>
                            ใบตรวจรับพัสดุที่รอรับเข้าคลังและระบุเลขล็อต/วันหมดอายุ (<?php echo count($unpulledInspections); ?>)
                        </h4>
                        <div class="fl-table-wrap rounded-xl border fl-bd">
                            <table class="fl-table min-w-[680px]">
                                <thead>
                                    <tr>
                                        <th>เลขที่ตรวจรับ / สัญญา</th>
                                        <th>วันที่ตรวจรับ</th>
                                        <th>ผู้ขาย</th>
                                        <th class="fl-num">รายการวัสดุ</th>
                                        <th class="text-right">ดำเนินการ</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($unpulledInspections as $ui): ?>
                                    <tr>
                                        <td class="font-semibold fl-t-strong pm-num">
                                            <?php echo h($ui['doc_no'] ?: ('ใบตรวจรับ #' . (int)$ui['id'])); ?>
                                            <?php if (!empty($ui['contract_doc_no'])): ?>
                                                <span class="text-xs fl-t-sub block">สัญญา: <?php echo h($ui['contract_doc_no']); ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?php echo h(thaiDate($ui['inspection_date'], false)); ?></td>
                                        <td><?php echo h($ui['vendor_name'] ?? '-'); ?></td>
                                        <td class="pm-num-r font-semibold"><?php echo (int)$ui['material_item_count']; ?> รายการ</td>
                                        <td class="text-right">
                                            <?php if (can('inventory.receipt.create')): ?>
                                            <a href="<?php echo h(publicUrl('pm/inventory/receive?inspection_id=' . (int)$ui['id'] . ($selectedWhId ? '&warehouse_id=' . (int)$selectedWhId : ''))); ?>"
                                               class="cc-btn cc-btn-primary cc-btn-sm">
                                                <i class="fa-solid fa-download"></i> ดึงเข้าใบรับคลัง
                                            </a>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($queues['draft_receipts'])): ?>
                    <div>
                        <h4 class="text-sm font-bold fl-t-strong mb-2 flex items-center gap-2">
                            <i class="fa-solid fa-file-pen" style="color: var(--warn-soft-ink);"></i>
                            ร่างใบรับเข้าคลังที่บันทึกค้างไว้ — ยังไม่ตัดเข้าสต็อก (<?php echo count($queues['draft_receipts']); ?>)
                        </h4>
                        <div class="fl-table-wrap rounded-xl border fl-bd">
                            <table class="fl-table min-w-[680px]">
                                <thead>
                                    <tr>
                                        <th>รหัสร่าง</th>
                                        <th>คลังปลายทาง</th>
                                        <th>วันที่รับ</th>
                                        <th>ผู้ขาย / แหล่งที่มา</th>
                                        <th class="fl-num">จำนวนรายการ</th>
                                        <th class="fl-num">มูลค่ารวม</th>
                                        <th class="text-right">ดำเนินการ</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($queues['draft_receipts'] as $dr): ?>
                                    <tr>
                                        <td class="font-semibold fl-t-strong pm-num">ร่าง #<?php echo (int)$dr['id']; ?></td>
                                        <td><span class="fl-status fl-tone-brand"><?php echo h($dr['warehouse_name']); ?></span></td>
                                        <td><?php echo h(thaiDate($dr['receipt_date'], false)); ?></td>
                                        <td><?php echo h($dr['vendor_name'] ?? ($dr['source'] ?? '-')); ?></td>
                                        <td class="pm-num-r"><?php echo (int)$dr['item_count']; ?></td>
                                        <td class="pm-num-r font-semibold"><?php echo number_format((float)$dr['total_amount'], 2); ?></td>
                                        <td class="text-right">
                                            <?php if (canOnWarehouse('inventory.receipt.create', (int)$dr['warehouse_id'], $userId)): ?>
                                            <a href="<?php echo h(publicUrl('pm/inventory/receive?draft_id=' . (int)$dr['id'])); ?>" class="cc-btn cc-btn-primary cc-btn-sm">
                                                <i class="fa-solid fa-pen-to-square"></i> แก้ไข / ยืนยันรับเข้า
                                            </a>
                                            <?php else: ?>
                                            <a href="<?php echo h(publicUrl('pm/inventory/receive_view?id=' . (int)$dr['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                                                <i class="fa-solid fa-eye"></i> ดูร่าง
                                            </a>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($queues['pending_requisitions'])): ?>
                    <div>
                        <h4 class="text-sm font-bold fl-t-strong mb-2 flex items-center gap-2">
                            <i class="fa-solid fa-dolly fl-t-brand"></i>
                            ใบเบิกวัสดุรออนุมัติ / รอจ่ายของแบบ FEFO (<?php echo count($queues['pending_requisitions']); ?>)
                        </h4>
                        <div class="fl-table-wrap rounded-xl border fl-bd">
                            <table class="fl-table min-w-[720px]">
                                <thead>
                                    <tr>
                                        <th>เลขที่ใบเบิก</th>
                                        <th>เบิกจากคลัง</th>
                                        <th>วันที่ขอเบิก</th>
                                        <th>หน่วยงานผู้ขอ</th>
                                        <th class="fl-num">รายการ</th>
                                        <th>สถานะ</th>
                                        <th class="text-right">ดำเนินการ</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($queues['pending_requisitions'] as $pr):
                                        $st = (string)$pr['status'];
                                        $isWaitApprove = ($st === 'pending');
                                    ?>
                                    <tr>
                                        <td class="font-semibold fl-t-strong pm-num"><?php echo h($pr['doc_no']); ?></td>
                                        <td><span class="fl-status fl-tone-brand"><?php echo h($pr['warehouse_name']); ?></span></td>
                                        <td><?php echo h(thaiDate($pr['requested_date'], false)); ?></td>
                                        <td>
                                            <?php echo h($pr['department_name'] ?? '-'); ?>
                                            <span class="text-xs fl-t-sub block"><?php echo h($pr['creator_name'] ?? ''); ?></span>
                                        </td>
                                        <td class="pm-num-r"><?php echo (int)$pr['item_count']; ?></td>
                                        <td>
                                            <?php if ($isWaitApprove): ?>
                                                <span class="fl-status fl-tone-info"><i class="fa-solid fa-hourglass-half"></i> รออนุมัติ</span>
                                            <?php elseif ($st === 'partially_issued'): ?>
                                                <span class="fl-status fl-tone-warn"><i class="fa-solid fa-boxes-packing"></i> จ่ายบางส่วนแล้ว</span>
                                            <?php else: ?>
                                                <span class="fl-status fl-tone-ok"><i class="fa-solid fa-circle-check"></i> อนุมัติแล้ว รอจ่าย</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-right whitespace-nowrap">
                                            <?php if ($isWaitApprove && canOnWarehouse('inventory.requisition.approve', (int)$pr['warehouse_id'], $userId)): ?>
                                                <a href="<?php echo h(publicUrl('pm/inventory/requisition_approve?id=' . (int)$pr['id'])); ?>" class="cc-btn cc-btn-primary cc-btn-sm">
                                                    <i class="fa-solid fa-stamp"></i> พิจารณาอนุมัติ
                                                </a>
                                            <?php elseif (!$isWaitApprove && canOnWarehouse('inventory.requisition.issue', (int)$pr['warehouse_id'], $userId)): ?>
                                                <a href="<?php echo h(publicUrl('pm/inventory/requisition_issue?id=' . (int)$pr['id'])); ?>" class="cc-btn cc-btn-primary cc-btn-sm">
                                                    <i class="fa-solid fa-truck-ramp-box"></i> จ่ายของ FEFO
                                                </a>
                                            <?php else: ?>
                                                <a href="<?php echo h(publicUrl('pm/inventory/requisition_view?id=' . (int)$pr['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                                                    <i class="fa-solid fa-eye"></i> ดูใบเบิก
                                                </a>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- TAB 2: วัสดุใกล้หมด (เรียงตามความสำคัญ VEN V -> E -> N) -->
        <div id="hubTab-low" class="hub-tab-panel <?php echo $initialTab === 'low' ? '' : 'hidden'; ?>">
            <?php if (empty($queues['low_stock'])): ?>
                <div class="fl-empty">
                    <i class="fa-solid fa-circle-check"></i>
                    <b>ไม่มีวัสดุต่ำกว่าจุดสั่งซื้อ</b>
                    <p>รายการวัสดุที่เปิดใช้งานทั้งหมดมียอดคงเหลือสูงกว่าเกณฑ์ขั้นต่ำของคลัง</p>
                </div>
            <?php else: ?>
                <div class="px-5 py-3 border-b fl-bd flex flex-wrap items-center justify-between gap-2 fl-bg-sunken">
                    <span class="text-xs fl-t-sub">เรียงลำดับความสำคัญตามกลุ่ม VEN (Vital -> Essential -> Non-Essential) และยอดคงเหลือต่ำสุด</span>
                    <div class="flex flex-wrap items-center gap-2">
                        <?php if (can('procurement.request.create') || can('inventory.material.manage')): ?>
                        <a href="<?php echo h(publicUrl('pm/inventory/disposal?tab=autopr' . ($selectedWhId ? '&warehouse_id=' . (int)$selectedWhId : ''))); ?>" class="cc-btn cc-btn-primary cc-btn-sm">
                            <i class="fa-solid fa-wand-magic-sparkles"></i> สร้างร่างใบขอซื้ออัตโนมัติ (Auto-PR จจ.)
                        </a>
                        <?php endif; ?>
                        <?php if (can('procurement.request.create')): ?>
                        <a href="<?php echo h(publicUrl('pm/procurement/request')); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                            <i class="fa-solid fa-file-circle-plus"></i> สร้างรายงานขอซื้อเอง
                        </a>
                        <?php endif; ?>
                        <a href="<?php echo h(publicUrl('pm/inventory/materials?low_stock=1' . ($selectedWhId ? '&switch_wh=' . (int)$selectedWhId : ''))); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                            ดูทั้งหมด (<?php echo number_format($totals['low_stock_count']); ?>) <i class="fa-solid fa-arrow-right"></i>
                        </a>
                    </div>
                </div>
                <div class="fl-table-wrap">
                    <table class="fl-table min-w-[740px]">
                        <thead>
                            <tr>
                                <th>คลังวัสดุ</th>
                                <th>รหัส</th>
                                <th>ชื่อวัสดุ</th>
                                <th class="text-center">VEN</th>
                                <th class="fl-num">คงเหลือในคลัง</th>
                                <th class="fl-num">จุดสั่งซื้อ (Min)</th>
                                <th>หน่วยนับ</th>
                                <th class="text-right">ดำเนินการ</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($queues['low_stock'] as $ls):
                                $ven = strtoupper((string)($ls['ven_class'] ?? ''));
                                $venTone = $ven === 'V' ? 'fl-tone-bad' : ($ven === 'E' ? 'fl-tone-warn' : 'fl-tone-neutral');
                            ?>
                            <tr style="border-left: 3px solid var(--status-warn);">
                                <td><span class="fl-status fl-tone-brand"><?php echo h($ls['warehouse_name']); ?></span></td>
                                <td class="font-semibold fl-t-strong pm-num">
                                    <a href="<?php echo h(publicUrl('pm/inventory/materials?switch_wh=' . (int)$ls['warehouse_id'] . '&search=' . urlencode((string)$ls['code']))); ?>" class="fl-t-brand hover:underline">
                                        <?php echo h($ls['code']); ?>
                                    </a>
                                </td>
                                <td><?php echo h($ls['name']); ?></td>
                                <td class="text-center">
                                    <?php if ($ven !== ''): ?>
                                        <span class="fl-status <?php echo h($venTone); ?>"><?php echo h($ven); ?></span>
                                    <?php else: ?>
                                        <span class="text-xs fl-t-sub">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="pm-num-r font-bold" style="color: var(--danger-soft-ink);"><?php echo h(formatQty($ls['qty_on_hand'])); ?></td>
                                <td class="pm-num-r fl-t-sub"><?php echo h(formatQty($ls['min_qty'])); ?></td>
                                <td class="fl-t-sub"><?php echo h($ls['unit_name'] ?? '-'); ?></td>
                                <td class="text-right">
                                    <?php if (canOnWarehouse('inventory.receipt.create', (int)$ls['warehouse_id'], $userId)): ?>
                                    <a href="<?php echo h(publicUrl('pm/inventory/receive?warehouse_id=' . (int)$ls['warehouse_id'] . '&material_id=' . (int)$ls['material_id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                                        <i class="fa-solid fa-truck-ramp-box"></i> รับเข้า
                                    </a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <!-- TAB 3: ล็อตใกล้หมดอายุ & ล็อตกักกันรอผล QC (ISO 15189 Lab Lot Quarantine) -->
        <div id="hubTab-expiry" class="hub-tab-panel <?php echo $initialTab === 'expiry' ? '' : 'hidden'; ?>">
            <?php if (empty($queues['quarantine_lots']) && empty($queues['expiring_lots'])): ?>
                <div class="fl-empty">
                    <i class="fa-solid fa-shield-heart"></i>
                    <b>ไม่พบล็อตใกล้หมดอายุหรือล็อตกักกันรอตรวจ QC</b>
                    <p>ล็อตวัสดุคงเหลือทั้งหมดมีอายุคงเหลืออยู่ในเกณฑ์ปลอดภัยและพร้อมจ่ายตามลำดับ FEFO</p>
                </div>
            <?php else: ?>
                <div class="fl-box-body space-y-6">
                    <?php if (!empty($queues['quarantine_lots'])): ?>
                    <div>
                        <h4 class="text-sm font-bold fl-t-strong mb-2 flex items-center gap-2">
                            <i class="fa-solid fa-flask-vial" style="color: var(--danger-soft-ink);"></i>
                            ล็อตกักกันรอตรวจรับรองคุณภาพก่อนเปิดใช้ (ISO 15189 Lot QC Quarantine / Hold) — <?php echo count($queues['quarantine_lots']); ?> ล็อต
                        </h4>
                        <div class="fl-table-wrap rounded-xl border fl-bd">
                            <table class="fl-table min-w-[780px]">
                                <thead>
                                    <tr>
                                        <th>คลังวัสดุ</th>
                                        <th>รหัส / ชื่อวัสดุ</th>
                                        <th>เลขล็อต</th>
                                        <th>วันหมดอายุ</th>
                                        <th class="fl-num">คงเหลือในล็อต</th>
                                        <th>สถานะ QC</th>
                                        <th class="text-right">บันทึกผลตรวจ QC</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($queues['quarantine_lots'] as $ql):
                                        $canQc = canOnWarehouse('inventory.receipt.create|inventory.material.manage', (int)$ql['warehouse_id'], $userId);
                                    ?>
                                    <tr>
                                        <td><span class="fl-status fl-tone-info"><?php echo h($ql['warehouse_name']); ?></span></td>
                                        <td>
                                            <span class="font-semibold fl-t-strong pm-num"><?php echo h($ql['material_code']); ?></span>
                                            <span class="block text-xs fl-t-sub"><?php echo h($ql['material_name']); ?></span>
                                        </td>
                                        <td class="font-mono text-xs font-semibold fl-t-strong"><?php echo h($ql['lot_no'] ?? '-'); ?></td>
                                        <td><?php echo !empty($ql['expiry_date']) ? h(thaiDate($ql['expiry_date'], false)) : '-'; ?></td>
                                        <td class="pm-num-r font-semibold"><?php echo h(formatQty($ql['qty_remaining'])) . ' ' . h($ql['unit_name'] ?? ''); ?></td>
                                        <td>
                                            <?php if ($ql['lot_status'] === 'hold'): ?>
                                                <span class="fl-status fl-tone-bad"><i class="fa-solid fa-ban"></i> ระงับชั่วคราว (Hold)</span>
                                            <?php else: ?>
                                                <span class="fl-status fl-tone-warn"><i class="fa-solid fa-flask"></i> กักกันรอตรวจ QC</span>
                                            <?php endif; ?>
                                            <?php if (!empty($ql['qc_note'])): ?>
                                                <span class="block text-[11px] fl-t-sub mt-0.5"><?php echo h($ql['qc_note']); ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-right whitespace-nowrap">
                                            <?php if ($canQc): ?>
                                                <button type="button"
                                                        class="cc-btn cc-btn-primary cc-btn-sm"
                                                        data-lot-id="<?php echo (int)$ql['id']; ?>"
                                                        data-mat="<?php echo h($ql['material_code'] . ' — ' . $ql['material_name']); ?>"
                                                        data-lot="<?php echo h($ql['lot_no'] ?? ('#' . (int)$ql['id'])); ?>"
                                                        onclick="hubOpenQcModal(this, 'pass')">
                                                    <i class="fa-solid fa-check"></i> ผ่าน QC พร้อมจ่าย
                                                </button>
                                                <button type="button"
                                                        class="cc-btn cc-btn-ghost cc-btn-sm"
                                                        data-lot-id="<?php echo (int)$ql['id']; ?>"
                                                        data-mat="<?php echo h($ql['material_code'] . ' — ' . $ql['material_name']); ?>"
                                                        data-lot="<?php echo h($ql['lot_no'] ?? ('#' . (int)$ql['id'])); ?>"
                                                        onclick="hubOpenQcModal(this, 'hold')">
                                                    <i class="fa-solid fa-pause"></i> ระงับ Hold
                                                </button>
                                            <?php else: ?>
                                                <span class="text-xs fl-t-sub">รอผู้รับผิดชอบคลังตรวจ</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($queues['expiring_lots'])): ?>
                    <div>
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
                        <h4 class="text-sm font-bold fl-t-strong flex items-center gap-2">
                            <i class="fa-solid fa-calendar-xmark" style="color: var(--warn-soft-ink);"></i>
                            ล็อตหมดอายุ / ใกล้หมดอายุตามเกณฑ์เตือนของแต่ละคลัง (<?php echo count($queues['expiring_lots']); ?> ล็อต)
                        </h4>
                        <?php if (can('inventory.material.manage')): ?>
                        <a href="<?php echo h(publicUrl('pm/inventory/disposal?tab=dispose' . ($selectedWhId ? '&warehouse_id=' . (int)$selectedWhId : ''))); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                            <i class="fa-solid fa-trash-can-arrow-up"></i> ขอตัดจำหน่ายวัสดุเสื่อมสภาพ (จว.)
                        </a>
                        <?php endif; ?>
                    </div>
                        <div class="fl-table-wrap rounded-xl border fl-bd">
                            <table class="fl-table min-w-[760px]">
                                <thead>
                                    <tr>
                                        <th>คลังวัสดุ</th>
                                        <th>รหัส / ชื่อวัสดุ</th>
                                        <th>เลขล็อต</th>
                                        <th>วันหมดอายุ (รวมหลังเปิดขวด)</th>
                                        <th class="fl-num">คงเหลือ</th>
                                        <th>ระดับแจ้งเตือน</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($queues['expiring_lots'] as $el):
                                        $daysLeft = (int)$el['days_left'];
                                        $critDays = (int)($el['expiry_warn_days_critical'] ?? 30);
                                        if ($daysLeft < 0) {
                                            $expTone  = 'fl-tone-bad';
                                            $expLabel = 'หมดอายุแล้ว ' . abs($daysLeft) . ' วัน';
                                        } elseif ($daysLeft <= $critDays) {
                                            $expTone  = 'fl-tone-bad';
                                            $expLabel = 'วิกฤต เหลือ ' . $daysLeft . ' วัน';
                                        } else {
                                            $expTone  = 'fl-tone-warn';
                                            $expLabel = 'เฝ้าระวัง เหลือ ' . $daysLeft . ' วัน';
                                        }
                                    ?>
                                    <tr>
                                        <td><span class="fl-status fl-tone-brand"><?php echo h($el['warehouse_name']); ?></span></td>
                                        <td>
                                            <a href="<?php echo h(publicUrl('pm/inventory/materials?switch_wh=' . (int)$el['warehouse_id'] . '&search=' . urlencode((string)$el['material_code']))); ?>"
                                               class="font-semibold fl-t-brand hover:underline pm-num">
                                                <?php echo h($el['material_code']); ?>
                                            </a>
                                            <span class="block text-xs fl-t-sub"><?php echo h($el['material_name']); ?></span>
                                        </td>
                                        <td class="font-mono text-xs"><?php echo h($el['lot_no'] ?? '-'); ?></td>
                                        <td>
                                            <?php echo h(thaiDate($el['effective_expiry'], false)); ?>
                                            <?php if (!empty($el['in_use_expiry_date'])): ?>
                                                <span class="block text-[11px] fl-t-sub">อายุหลังเปิดขวด (In-use)</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="pm-num-r font-semibold"><?php echo h(formatQty($el['qty_remaining'])) . ' ' . h($el['unit_name'] ?? ''); ?></td>
                                        <td>
                                            <span class="fl-status <?php echo h($expTone); ?>">
                                                <i class="fa-solid fa-clock"></i> <?php echo h($expLabel); ?>
                                            </span>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- TAB 4: ใบรับเข้าล่าสุด -->
        <div id="hubTab-recent" class="hub-tab-panel <?php echo $initialTab === 'recent' ? '' : 'hidden'; ?>">
            <?php if (empty($queues['recent_receipts'])): ?>
                <div class="fl-empty">
                    <i class="fa-solid fa-inbox"></i>
                    <b>ยังไม่มีใบรับวัสดุเข้าคลัง</b>
                    <p>ยังไม่มีใบรับวัสดุที่โพสต์เข้าคลังในปีงบประมาณและขอบเขตคลังที่กำลังดูอยู่</p>
                </div>
            <?php else: ?>
                <div class="fl-table-wrap">
                    <table class="fl-table min-w-[680px]">
                        <thead>
                            <tr>
                                <th>เลขที่เอกสาร</th>
                                <th>คลังที่รับเข้า</th>
                                <th>วันที่รับ</th>
                                <th>ผู้ขาย / แหล่งที่มา</th>
                                <th class="fl-num">มูลค่าสุทธิ (บาท)</th>
                                <th class="text-right">รายละเอียด</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($queues['recent_receipts'] as $r): ?>
                            <tr>
                                <td class="font-semibold fl-t-strong pm-num"><?php echo h($r['doc_no']); ?></td>
                                <td><span class="fl-status fl-tone-brand"><?php echo h($r['warehouse_name']); ?></span></td>
                                <td><?php echo h(thaiDate($r['receipt_date'], false)); ?></td>
                                <td><?php echo h($r['vendor_name'] ?? ($r['source'] ?? '-')); ?></td>
                                <td class="pm-num-r font-semibold"><?php echo number_format((float)($r['total_amount'] ?? 0), 2); ?></td>
                                <td class="text-right">
                                    <a href="<?php echo h(publicUrl('pm/inventory/receive_view?id=' . (int)$r['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                                        ดูรายละเอียด <i class="fa-solid fa-arrow-right"></i>
                                    </a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- ============= ทางลัดงานคลังวัสดุครบวงจร ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-compass fl-t-brand"></i> ทางลัดงานคลังวัสดุครบวงจร</h3>
        </div>
        <div class="fl-box-body">
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                <a href="<?php echo h(publicUrl('pm/inventory/materials' . ($selectedWhId ? '?switch_wh=' . (int)$selectedWhId : ''))); ?>" class="fl-kpi fl-tone-brand">
                    <span class="fl-tile"><i class="fa-solid fa-clipboard-list"></i></span>
                    <span class="fl-kpi-body">
                        <span class="text-sm font-bold fl-t-strong">ทะเบียนวัสดุ &amp; ล็อต</span>
                        <em>จัดการวัสดุ หน่วยบรรจุ โปรไฟล์ยา/Lab และพิมพ์ QR</em>
                    </span>
                </a>
                <?php if (can('inventory.receipt.create')): ?>
                <a href="<?php echo h(publicUrl('pm/inventory/receive' . $whParamSuffix)); ?>" class="fl-kpi fl-tone-ok">
                    <span class="fl-tile"><i class="fa-solid fa-truck-ramp-box"></i></span>
                    <span class="fl-kpi-body">
                        <span class="text-sm font-bold fl-t-strong">บันทึกใบรับเข้าคลัง</span>
                        <em>รับของ แปลงหน่วยแพ็ค ดึงใบตรวจรับ และบันทึกร่าง</em>
                    </span>
                </a>
                <?php endif; ?>
                <?php if (can('inventory.requisition.issue|inventory.requisition.create')): ?>
                <a href="<?php echo h(publicUrl('pm/inventory/transfer' . ($selectedWhId ? '?from_warehouse_id=' . (int)$selectedWhId : ''))); ?>" class="fl-kpi fl-tone-info">
                    <span class="fl-tile"><i class="fa-solid fa-right-left"></i></span>
                    <span class="fl-kpi-body">
                        <span class="text-sm font-bold fl-t-strong">โอนวัสดุระหว่างคลัง</span>
                        <em>โอนคลังใหญ่ไปคลังย่อย / รพ.สต. เครือข่ายแบบคงล็อต FEFO</em>
                    </span>
                </a>
                <?php endif; ?>
                <?php if (can('inventory.requisition.create')): ?>
                <a href="<?php echo h(publicUrl('pm/inventory/requisition' . $whParamSuffix)); ?>" class="fl-kpi fl-tone-info">
                    <span class="fl-tile"><i class="fa-solid fa-file-export"></i></span>
                    <span class="fl-kpi-body">
                        <span class="text-sm font-bold fl-t-strong">ขอเบิกวัสดุ</span>
                        <em>เลือกคลังปลายทาง สร้างใบเบิก และติดตามสถานะ</em>
                    </span>
                </a>
                <?php endif; ?>
                <?php if (can('inventory.requisition.approve')): ?>
                <a href="<?php echo h(publicUrl('pm/inventory/requisition_approve' . $whParamSuffix)); ?>" class="fl-kpi fl-tone-warn">
                    <span class="fl-tile"><i class="fa-solid fa-stamp"></i></span>
                    <span class="fl-kpi-body">
                        <span class="text-sm font-bold fl-t-strong">อนุมัติใบเบิกวัสดุ</span>
                        <em>เทียบยอดคงเหลือคลังและปรับจำนวนอนุมัติรายบรรทัด</em>
                    </span>
                </a>
                <?php endif; ?>
                <?php if (can('inventory.requisition.issue')): ?>
                <a href="<?php echo h(publicUrl('pm/inventory/requisition_issue' . $whParamSuffix)); ?>" class="fl-kpi fl-tone-ok">
                    <span class="fl-tile"><i class="fa-solid fa-dolly"></i></span>
                    <span class="fl-kpi-body">
                        <span class="text-sm font-bold fl-t-strong">จ่ายวัสดุตามใบเบิก</span>
                        <em>ตัดจ่ายแบบ FEFO พิมพ์ใบจัดของ และรองรับจ่ายบางส่วน</em>
                    </span>
                </a>
                <?php endif; ?>
                <?php if (can('inventory.receipt.create')): ?>
                <a href="<?php echo h(publicUrl('pm/inventory/return' . $whParamSuffix)); ?>" class="fl-kpi fl-tone-info">
                    <span class="fl-tile"><i class="fa-solid fa-rotate-left"></i></span>
                    <span class="fl-kpi-body">
                        <span class="text-sm font-bold fl-t-strong">คืนวัสดุเข้าคลัง</span>
                        <em>คัดแยกสภาพของดีเข้าล็อตเดิม หรือแยกกักกันรอตรวจ</em>
                    </span>
                </a>
                <?php endif; ?>
                <?php if (can('inventory.material.manage')): ?>
                <a href="<?php echo h(publicUrl('pm/inventory/count' . $whParamSuffix)); ?>" class="fl-kpi fl-tone-warn">
                    <span class="fl-tile"><i class="fa-solid fa-clipboard-check"></i></span>
                    <span class="fl-kpi-body">
                        <span class="text-sm font-bold fl-t-strong">ตรวจนับสต็อก</span>
                        <em>ตรวจนับรายคลัง โหมดปิดยอดระบบ (Blind Count) และสแกนกล้อง</em>
                    </span>
                </a>
                <?php endif; ?>
                <a href="<?php echo h(publicUrl('pm/inventory/ledger' . $whParamSuffix)); ?>" class="fl-kpi fl-tone-brand">
                    <span class="fl-tile"><i class="fa-solid fa-book"></i></span>
                    <span class="fl-kpi-body">
                        <span class="text-sm font-bold fl-t-strong">บัญชีวัสดุรายเดือน</span>
                        <em>สรุปยอดและมูลค่ารายคลัง ส่งออก CSV และปิดงวดบัญชี</em>
                    </span>
                </a>
            </div>
        </div>
    </section>
</div>

<!-- ============= MODAL บันทึกผลตรวจคุณภาพล็อต (ISO 15189 Lot QC) ============= -->
<dialog id="hubQcModal" class="fl-modal fl-modal-sm" aria-labelledby="hubQcModalTitle">
    <form method="POST" action="<?php echo h(publicUrl('pm/inventory/index')); ?>" class="fl-modal-shell">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" value="lot_qc">
        <input type="hidden" name="back_wh" value="<?php echo $selectedWhId !== null ? (int)$selectedWhId : 'all'; ?>">
        <input type="hidden" name="lot_id" id="hubQcLotId" value="0">

        <div class="fl-modal-head">
            <span id="hubQcModalTitle"><i class="fa-solid fa-flask-vial fl-t-brand"></i> บันทึกผลตรวจรับรองคุณภาพล็อต (Lot QC)</span>
            <button type="button" onclick="document.getElementById('hubQcModal').close()" class="fl-iconbtn" style="width:32px;height:32px;" aria-label="ปิดหน้าต่าง">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <div class="fl-modal-body space-y-4">
            <div class="p-3 rounded-xl fl-bg-sunken border fl-bd text-sm">
                <p class="font-semibold fl-t-strong" id="hubQcMatLabel">-</p>
                <p class="text-xs fl-t-sub mt-0.5">เลขล็อต: <strong class="font-mono fl-t-strong" id="hubQcLotLabel">-</strong></p>
            </div>
            <div class="fl-field">
                <label for="hubQcDecision" class="cc-label">ผลการพิจารณา QC</label>
                <select id="hubQcDecision" name="decision" class="cc-select" required>
                    <option value="pass">ผ่านการตรวจคุณภาพ (Pass — เปิดให้เบิกจ่ายตาม FEFO)</option>
                    <option value="hold">ระงับการใช้ชั่วคราว (Hold — รอตรวจสอบซ้ำ)</option>
                    <option value="recall">เรียกคืน/ไม่ผ่านเกณฑ์ (Recalled — ห้ามจ่ายถาวร)</option>
                </select>
            </div>
            <div class="fl-field">
                <label for="hubQcNote" class="cc-label">บันทึกผล Control / เลขที่ใบรับรอง COA (ถ้ามี)</label>
                <input type="text" id="hubQcNote" name="qc_note" maxlength="255" class="cc-input" placeholder="เช่น QC Control Level 1-2 ผ่านตามเกณฑ์ ISO 15189">
            </div>
        </div>
        <div class="fl-modal-foot">
            <button type="button" onclick="document.getElementById('hubQcModal').close()" class="cc-btn cc-btn-ghost">ยกเลิก</button>
            <button type="submit" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-floppy-disk"></i> บันทึกผล QC
            </button>
        </div>
    </form>
</dialog>

<script>
function hubSwitchKind(kind) {
    var mainGrp = document.getElementById('hubCardGroup-main');
    var subGrp  = document.getElementById('hubCardGroup-sub');
    var mainBtn = document.getElementById('hubKindMainBtn');
    var subBtn  = document.getElementById('hubKindSubBtn');
    if (mainGrp) mainGrp.classList.toggle('hidden', kind !== 'main');
    if (subGrp)  subGrp.classList.toggle('hidden', kind !== 'sub');
    if (mainBtn) mainBtn.classList.toggle('fl-on', kind === 'main');
    if (subBtn)  subBtn.classList.toggle('fl-on', kind === 'sub');
}

function hubSwitchTab(tabKey) {
    document.querySelectorAll('.hub-tab-btn').forEach(function (btn) {
        btn.classList.toggle('fl-on', btn.getAttribute('data-tab') === tabKey);
    });
    document.querySelectorAll('.hub-tab-panel').forEach(function (panel) {
        panel.classList.toggle('hidden', panel.id !== ('hubTab-' + tabKey));
    });
    var sec = document.getElementById('hubWorkspaceSection');
    if (sec && window.event && window.event.currentTarget && window.event.currentTarget.classList.contains('fl-kpi')) {
        sec.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
}

function hubOpenQcModal(btn, defaultDecision) {
    var modal = document.getElementById('hubQcModal');
    if (!modal) return;
    document.getElementById('hubQcLotId').value = btn.getAttribute('data-lot-id') || '0';
    document.getElementById('hubQcMatLabel').textContent = btn.getAttribute('data-mat') || '-';
    document.getElementById('hubQcLotLabel').textContent = btn.getAttribute('data-lot') || '-';
    document.getElementById('hubQcDecision').value = defaultDecision || 'pass';
    document.getElementById('hubQcNote').value = '';
    if (!modal.open) modal.showModal();
}

(function () {
    var searchEl = document.getElementById('hubWhSearch');
    if (!searchEl) return;
    searchEl.addEventListener('input', function () {
        var q = searchEl.value.trim().toLowerCase();
        document.querySelectorAll('.wh-card[data-wh-search]').forEach(function (card) {
            var match = (q === '') || (card.getAttribute('data-wh-search').indexOf(q) !== -1);
            card.style.display = match ? '' : 'none';
        });
    });
})();
</script>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
