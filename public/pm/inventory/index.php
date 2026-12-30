<?php
// =============================================================================
// public/pm/inventory/index.php — ศูนย์บัญชาการคลังวัสดุหลายคลัง (Executive Bento Workspace)
// รองรับการแยกคลังใหญ่ 7 คลัง + คลังย่อย/รพ.สต. เครือข่าย พร้อม KPI มูลค่าล็อตจริง
// กราฟเปรียบเทียบสถานะรายคลัง แจ้งเตือนวันหมดอายุ FEFO และคิวตรวจ Lot QC (ISO 15189)
// กฎเหล็ก: 0 Unicode Emojis & 0 Unicode Arrows — ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM Tokens
// =============================================================================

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

/**
 * ย่อตัวเลขมูลค่าสำหรับป้าย KPI ขนาดใหญ่ให้ไม่ล้นกรอบ แต่คง title มูลค่าเต็มไว้เสมอ
 */
function formatCompactBaht(float $amount): string
{
    $abs = abs($amount);
    if ($abs >= 1000000000) {
        return number_format($amount / 1000000000, 2) . 'B';
    }
    if ($abs >= 1000000) {
        return number_format($amount / 1000000, 2) . 'M';
    }
    if ($abs >= 100000) {
        return number_format($amount, 0);
    }
    return number_format($amount, 2);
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
$isGlobalWhUser    = hasGlobalWarehouseAccess($userId);

// Strict RBAC routing for non-global users:
// - Exactly 1 allowed warehouse -> redirect straight into its dedicated workspace
// - 0 allowed warehouses -> render clean empty/no-access state without querying or leaking any warehouse data
if (!$isGlobalWhUser) {
    if (count($allowedWarehouses) === 1) {
        header('Location: ' . publicUrl('pm/inventory/warehouse.php?id=' . (int)$allowedWarehouses[0]['id']));
        exit;
    }
    if (count($allowedWarehouses) === 0) {
        include __DIR__ . '/../../../src/header.php';
        ?>
        <div class="pm-th max-w-2xl mx-auto py-8">
            <section class="fl-box" style="border-radius: 20px; border-left: 4px solid var(--warn-soft-ink);">
                <div class="fl-box-body py-10 px-6 text-center space-y-4">
                    <div class="fl-tile fl-tone-warn mx-auto" style="width: 56px; height: 56px; font-size: 22px;">
                        <i class="fa-solid fa-warehouse" aria-hidden="true"></i>
                    </div>
                    <div class="space-y-1.5">
                        <h1 class="text-lg font-bold fl-t-strong">ยังไม่ได้รับมอบสิทธิ์เข้าถึงคลังวัสดุใด ๆ</h1>
                        <p class="text-sm fl-t-sub max-w-md mx-auto">
                            ยังไม่ได้รับมอบสิทธิ์เข้าถึงคลังวัสดุใด ๆ กรุณาติดต่อผู้ดูแลระบบหรือหัวหน้าพัสดุ
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center justify-center gap-2 pt-2">
                        <?php if (can('inventory.requisition.create')): ?>
                            <a href="<?php echo h(publicUrl('pm/inventory/requisition.php')); ?>" class="cc-btn cc-btn-primary">
                                <i class="fa-solid fa-file-export"></i> สร้างใบขอเบิกวัสดุ
                            </a>
                        <?php endif; ?>
                        <a href="<?php echo h(publicUrl('pm/index.php')); ?>" class="cc-btn cc-btn-ghost">
                            <i class="fa-solid fa-house"></i> กลับหน้าหลักระบบพัสดุ
                        </a>
                    </div>
                </div>
            </section>
        </div>
        <?php
        include __DIR__ . '/../../../src/footer.php';
        exit;
    }
}

$allowedIdsMap = [];
foreach ($allowedWarehouses as $aw) {
    $allowedIdsMap[(int)$aw['id']] = true;
}

// ถ้าผู้ใช้เลือกคลังที่ตนเองไม่มีสิทธิ์ดู ให้ตกกลับไปคลังเริ่มต้นของตน
if ($selectedWhId !== null && !isset($allowedIdsMap[$selectedWhId]) && !$isGlobalWhUser) {
    $selectedWhId = defaultWarehouseIdForUser($userId);
    setActiveWarehouse($selectedWhId);
}

$selectedWarehouse = ($selectedWhId !== null && $selectedWhId > 0) ? warehouseGet($selectedWhId) : null;

// โหลด metrics ระดับทุกคลังที่เข้าถึงได้ครั้งเดียว เพื่อแสดงทำเนียบคลัง + กราฟเปรียบเทียบครบทุกคลัง
// และคำนวณยอดรวมเฉพาะคลังที่เลือก ($selectedWhId) หรือรวมทุกคลังตามบริบท
$allHubMetrics       = ['totals' => [], 'by_warehouse' => []];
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
    $allHubMetrics       = warehouseHubMetrics(null);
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

// กรองรายการคลังตามสิทธิ์เข้าถึง และคำนวณ totals ตามขอบเขตที่กำลังดูอยู่ ($selectedWhId หรือทั้งหมด)
$mainCards = [];
$subCards  = [];
$whBentoJs = [];
$alertWhCount = 0;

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

$shortWhNameMap = [
    'WH-GEN'      => 'พัสดุกลาง',
    'WH-DRUG'     => 'คลังยา',
    'WH-LAB'      => 'คลัง Lab',
    'WH-MED'      => 'เวชภัณฑ์',
    'WH-DENT'     => 'ทันตกรรม',
    'WH-IT'       => 'คอมฯ/IT',
    'WH-MAINT'    => 'คลังช่าง',
    'SUB-OPD-DRUG'=> 'ห้องยา OPD',
    'SUB-IPD'     => 'คลังย่อย IPD',
    'SUB-ER'      => 'คลังย่อย ER',
    'SUB-PCU'     => 'รพ.สต.',
    'SUB-PCU-01'  => 'รพ.สต.',
];

foreach ($allHubMetrics['by_warehouse'] ?? [] as $wid => $m) {
    $widInt = (int)$wid;
    if (!hasGlobalWarehouseAccess($userId) && !isset($allowedIdsMap[$widInt])) {
        continue;
    }
    $whRow  = $m['warehouse'];
    $isMain = (($whRow['warehouse_kind'] ?? 'main') === 'main');
    if ($isMain) {
        $mainCards[$widInt] = $m;
    } else {
        $subCards[$widInt] = $m;
    }

    $skuCnt   = (int)$m['sku_count'];
    $lowCnt   = (int)$m['low_stock_count'];
    $expCnt   = (int)$m['expired_count'] + (int)$m['expiring_critical'] + (int)$m['expiring_warn'];
    $quarCnt  = (int)$m['quarantine_count'];
    $taskCnt  = (int)$m['pending_req_approve'] + (int)$m['pending_req_issue'] + (int)$m['draft_receipt_count'];
    $alertSum = $lowCnt + $expCnt + $quarCnt + $taskCnt;
    if ($alertSum > 0) {
        $alertWhCount++;
    }

    $normalSku = max(0, $skuCnt - $lowCnt);
    $healthPct = $skuCnt > 0 ? round(($normalSku / $skuCnt) * 100, 1) : 100.0;

    $codeStr  = (string)($whRow['code'] ?? ('WH-' . $widInt));
    $nameStr  = (string)($whRow['name_th'] ?? $codeStr);
    $shortLbl = $shortWhNameMap[$codeStr] ?? mb_substr(preg_replace('/^(คลัง|ห้อง)/u', '', $nameStr) ?: $nameStr, 0, 10);
    $rawIcon  = trim((string)($whRow['icon'] ?? 'fa-solid fa-warehouse'));
    if (strpos($rawIcon, 'fa-') === false) {
        $rawIcon = 'fa-solid fa-warehouse';
    } elseif (strpos($rawIcon, 'fa-solid') === false && strpos($rawIcon, 'fa-regular') === false && strpos($rawIcon, 'fa-brands') === false) {
        $rawIcon = 'fa-solid ' . $rawIcon;
    }

    $whBentoJs[] = [
        'id'           => $widInt,
        'code'         => $codeStr,
        'name'         => $nameStr,
        'short_label'  => $shortLbl,
        'kind'         => $isMain ? 'main' : 'sub',
        'kind_label'   => whKindLabel($whRow['warehouse_kind'] ?? 'main'),
        'profile_label'=> whProfileLabel($whRow['profile_type'] ?? 'general'),
        'dept_name'    => (string)($whRow['department_name'] ?? ''),
        'icon'         => $rawIcon,
        'sku_count'    => $skuCnt,
        'stock_value'  => round((float)$m['stock_value'], 2),
        'low_stock'    => $lowCnt,
        'expiry_alert' => $expCnt,
        'quarantine'   => $quarCnt,
        'task_count'   => $taskCnt,
        'alert_count'  => $alertSum,
        'health_pct'   => $healthPct,
        'is_selected'  => ($selectedWhId !== null && $selectedWhId === $widInt),
    ];

    if ($selectedWhId !== null && $selectedWhId > 0 && $widInt !== $selectedWhId) {
        continue;
    }
    $totals['sku_count']           += $skuCnt;
    $totals['low_stock_count']     += $lowCnt;
    $totals['stock_value']          = bcadd($totals['stock_value'], (string)$m['stock_value'], 2);
    $totals['expiring_critical']   += (int)$m['expiring_critical'];
    $totals['expiring_warn']       += (int)$m['expiring_warn'];
    $totals['expired_count']       += (int)$m['expired_count'];
    $totals['quarantine_count']    += $quarCnt;
    $totals['pending_req_approve'] += (int)$m['pending_req_approve'];
    $totals['pending_req_issue']   += (int)$m['pending_req_issue'];
    $totals['draft_receipt_count'] += (int)$m['draft_receipt_count'];
}

$expiryTotalAlert = $totals['expired_count'] + $totals['expiring_critical'] + $totals['expiring_warn'] + $totals['quarantine_count'];
$pendingTaskCount = $totals['pending_req_approve'] + $totals['pending_req_issue'] + $totals['draft_receipt_count'] + count($unpulledInspections);
$totalWhCount     = count($whBentoJs);
$mainWhCount      = count($mainCards);
$subWhCount       = count($subCards);

$initialTab = isset($_GET['tab']) ? (string)$_GET['tab'] : '';
if (!in_array($initialTab, ['tasks', 'low', 'expiry', 'recent'], true)) {
    $initialTab = $pendingTaskCount > 0 ? 'tasks' : ($expiryTotalAlert > 0 ? 'expiry' : ($totals['low_stock_count'] > 0 ? 'low' : 'recent'));
}
$whParamSuffix = ($selectedWhId !== null && $selectedWhId > 0) ? ('?warehouse_id=' . (int)$selectedWhId) : '';

$canReceiveCreate = can('inventory.receipt.create') && ($selectedWhId === null || canOnWarehouse('inventory.receipt.create', $selectedWhId, $userId));
$canReqCreate     = can('inventory.requisition.create');
$canReqApprove    = can('inventory.requisition.approve');
$canReqIssue      = can('inventory.requisition.issue');
$canTransfer      = can('inventory.requisition.issue|inventory.requisition.create');
$canMatManage     = can('inventory.material.manage');
$canAutoPr        = can('procurement.request.create') || $canMatManage;

$stockValueFloat  = (float)$totals['stock_value'];
$stockValueFull   = number_format($stockValueFloat, 2);
$stockValueHero   = formatCompactBaht($stockValueFloat);

include __DIR__ . '/../../../src/header.php';
?>
<style>
/* ===== Executive Bento Workspace (Synced with dashboard.php via FL-CLAIM Semantic Tokens) ===== */
.inv-exec-bento {
    --fl-accent: var(--from);
    --fl-accent-2: var(--to);
    --fl-surface: var(--surface);
    --fl-sunken: var(--sunken);
    --fl-border: var(--border);
    --fl-text: var(--ink-strong);
    --fl-text-body: var(--ink);
    --fl-text-sub: var(--ink-subtle);

    border-radius: 22px;
    border: 1px solid var(--fl-border);
    background: var(--fl-surface);
    box-shadow: var(--shadow-card);
    overflow: hidden;
}

.inv-ne-arrow {
    display: inline-block;
    transform: rotate(-45deg);
    font-size: 11px;
    transition: transform 0.18s ease;
}

/* Top Bar Context Controls */
.inv-top-controls {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: flex-end;
    gap: 8px;
    min-width: 0;
    max-width: 100%;
}

.inv-pill-select,
.inv-pill-link {
    height: 34px;
    border-radius: 999px;
    border: 1px solid var(--border);
    background: color-mix(in srgb, var(--sunken) 52%, var(--surface));
    color: var(--ink-strong);
    font-size: 12px;
    font-weight: 500;
    font-family: inherit;
    transition: border-color 0.15s ease, background-color 0.15s ease;
    max-width: 100%;
    min-width: 0;
}
.inv-pill-select {
    padding: 0 28px 0 13px;
    cursor: pointer;
    outline: none;
}
.inv-pill-select:hover,
.inv-pill-select:focus,
.inv-pill-link:hover {
    border-color: color-mix(in srgb, var(--from) 48%, var(--border));
    background: color-mix(in srgb, var(--from) 10%, var(--surface));
}
.inv-pill-link {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 0 13px;
    text-decoration: none;
    white-space: nowrap;
}

/* 1) Top 4-Card KPI Bento Strip */
.inv-kpi-strip {
    display: grid;
    grid-template-columns: 1fr;
    border-bottom: 1px solid var(--fl-border);
}
@media (min-width: 600px) {
    .inv-kpi-strip { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (min-width: 1120px) {
    .inv-kpi-strip { grid-template-columns: repeat(4, minmax(0, 1fr)); }
}

.inv-kpi-cell {
    position: relative;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: 24px;
    min-height: 146px;
    padding: 22px 24px;
    background: var(--fl-surface);
    color: var(--fl-text);
    text-decoration: none;
    text-align: left;
    font-family: inherit;
    border: 0;
    border-bottom: 1px solid var(--fl-border);
    cursor: pointer;
    transition: background-color 0.18s ease;
    min-width: 0;
}
.inv-kpi-cell:last-child { border-bottom: 0; }
@media (max-width: 480px) {
    .inv-kpi-cell { padding: 18px 16px; min-height: 132px; }
}
@media (min-width: 600px) and (max-width: 1119px) {
    .inv-kpi-cell:nth-child(odd) { border-right: 1px solid var(--fl-border); }
    .inv-kpi-cell:nth-child(n+3) { border-bottom: 0; }
}
@media (min-width: 1120px) {
    .inv-kpi-cell {
        border-bottom: 0;
        border-right: 1px solid var(--fl-border);
    }
    .inv-kpi-cell:last-child { border-right: 0; }
}
.inv-kpi-cell:hover:not(.is-hero) {
    background: color-mix(in srgb, var(--fl-sunken) 46%, var(--fl-surface));
}
.inv-kpi-cell:hover .inv-ne-arrow {
    transform: rotate(-45deg) translate(1.5px, -1.5px);
}

/* Hero Card 1 — Soft Ambient Theme-Accent Glow */
.inv-kpi-cell.is-hero {
    background:
        radial-gradient(125% 115% at 96% 100%, color-mix(in srgb, var(--fl-accent) 26%, transparent) 0%, color-mix(in srgb, var(--fl-accent-2) 12%, transparent) 48%, transparent 80%),
        linear-gradient(145deg, var(--fl-surface) 14%, color-mix(in srgb, var(--t-brand) 78%, var(--fl-surface)) 100%);
}
.dark .inv-kpi-cell.is-hero {
    background:
        radial-gradient(130% 120% at 96% 100%, color-mix(in srgb, var(--fl-accent) 46%, transparent) 0%, color-mix(in srgb, var(--fl-accent-2) 22%, transparent) 50%, transparent 82%),
        linear-gradient(148deg, var(--fl-surface) 10%, color-mix(in srgb, var(--fl-accent) 25%, var(--fl-surface)) 100%);
}

.inv-kpi-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}
.inv-kpi-title {
    font-size: 13px;
    font-weight: 500;
    color: var(--fl-text-body);
    letter-spacing: -0.005em;
}
.inv-kpi-cell.is-hero .inv-kpi-title {
    color: var(--fl-text);
    font-weight: 600;
}

.inv-arrow-circle {
    width: 34px;
    height: 34px;
    border-radius: 999px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    border: 1px solid var(--fl-border);
    background: color-mix(in srgb, var(--fl-sunken) 52%, var(--fl-surface));
    color: var(--fl-text);
    transition: background-color 0.16s ease, border-color 0.16s ease, transform 0.16s ease;
}
.inv-kpi-cell:hover .inv-arrow-circle:not(.is-solid) {
    border-color: color-mix(in srgb, var(--fl-accent) 45%, var(--fl-border));
    background: color-mix(in srgb, var(--fl-accent) 12%, var(--fl-surface));
}
.inv-arrow-circle.is-solid {
    background: var(--fl-text);
    border-color: var(--fl-text);
    color: var(--fl-surface);
    box-shadow: 0 6px 16px -6px rgba(0, 0, 0, 0.28);
}

.inv-kpi-metric {
    display: flex;
    align-items: baseline;
    flex-wrap: wrap;
    gap: 8px 10px;
    min-width: 0;
}
.inv-kpi-num {
    font-size: clamp(30px, 2.7vw, 42px);
    font-weight: 600;
    line-height: 1;
    letter-spacing: -0.035em;
    color: var(--fl-text);
}
.inv-kpi-sub {
    font-size: 12px;
    font-weight: 500;
    color: var(--fl-text-sub);
    line-height: 1.35;
}
.inv-kpi-cell.is-hero .inv-kpi-sub {
    color: var(--fl-text-body);
}

/* 2) Main 2-Column Executive Workspace (Left 6 / Right 6) */
.inv-main-workspace {
    display: grid;
    grid-template-columns: 1fr;
}
@media (min-width: 1024px) {
    .inv-main-workspace {
        grid-template-columns: repeat(12, minmax(0, 1fr));
    }
    .inv-left-col {
        grid-column: span 6 / span 6;
        border-right: 1px solid var(--fl-border);
    }
    .inv-right-col {
        grid-column: span 6 / span 6;
    }
}
@media (max-width: 1023px) {
    .inv-left-col {
        border-bottom: 1px solid var(--fl-border);
    }
}

.inv-panel-pad {
    padding: 22px 24px;
    min-width: 0;
}
@media (max-width: 480px) {
    .inv-panel-pad { padding: 18px 16px; }
}

.inv-panel-hdr {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    flex-wrap: wrap;
}
.inv-panel-title {
    margin: 0;
    font-size: 17px;
    font-weight: 600;
    color: var(--fl-text);
    letter-spacing: -0.01em;
}

/* Segmented Filter Pills with Circular Count Badges */
.inv-status-pills {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 7px;
    margin-top: 16px;
}
.inv-filter-pill {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    height: 34px;
    padding: 0 5px 0 13px;
    border-radius: 999px;
    border: 1px solid var(--fl-border);
    background: transparent;
    color: var(--fl-text-body);
    font-size: 12.5px;
    font-weight: 500;
    font-family: inherit;
    cursor: pointer;
    transition: all 0.16s ease;
    user-select: none;
}
.inv-filter-pill:hover:not(.is-active) {
    border-color: color-mix(in srgb, var(--fl-accent) 42%, var(--fl-border));
    background: color-mix(in srgb, var(--fl-sunken) 60%, transparent);
    color: var(--fl-text);
}
.inv-filter-badge {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 24px;
    height: 24px;
    padding: 0 6px;
    border-radius: 999px;
    background: color-mix(in srgb, var(--fl-accent) 14%, var(--fl-sunken));
    color: var(--fl-text);
    font-size: 11px;
    font-weight: 700;
    line-height: 1;
    transition: all 0.16s ease;
}
.dark .inv-filter-badge {
    background: var(--fl-text);
    color: var(--page);
}
.inv-filter-pill.is-active {
    background: var(--fl-text);
    border-color: var(--fl-text);
    color: var(--fl-surface);
    font-weight: 600;
    box-shadow: 0 6px 16px -8px rgba(0, 0, 0, 0.32);
}
.inv-filter-pill.is-active .inv-filter-badge {
    background: var(--fl-surface);
    color: var(--fl-text);
}
.dark .inv-filter-pill.is-active .inv-filter-badge {
    background: var(--page);
    color: var(--fl-text);
}

/* Minimalist Interactive 10-Warehouse Directory */
.inv-wh-head {
    display: grid;
    grid-template-columns: minmax(0, 1.85fr) 86px 78px 94px;
    align-items: center;
    gap: 10px;
    padding: 16px 12px 10px;
    border-bottom: 1px solid color-mix(in srgb, var(--fl-border) 75%, transparent);
    font-size: 11.5px;
    font-weight: 500;
    color: var(--fl-text-sub);
}
.inv-wh-rows {
    max-height: 452px;
    overflow-y: auto;
    padding-top: 4px;
}
.inv-wh-row {
    display: grid;
    grid-template-columns: minmax(0, 1.85fr) 86px 78px 94px;
    align-items: center;
    gap: 10px;
    padding: 10px 12px;
    margin: 2px 0;
    border-radius: 13px;
    border: 1px solid transparent;
    border-bottom-color: color-mix(in srgb, var(--fl-border) 52%, transparent);
    color: var(--fl-text);
    text-decoration: none;
    transition: background 0.16s ease, border-color 0.16s ease, box-shadow 0.16s ease;
    min-width: 0;
}
.inv-wh-row:last-child {
    border-bottom-color: transparent;
}
.inv-wh-row:hover,
.inv-wh-row.is-active {
    background: linear-gradient(90deg,
        color-mix(in srgb, var(--fl-accent) 7%, var(--fl-surface)) 0%,
        color-mix(in srgb, var(--fl-accent) 20%, var(--fl-surface)) 54%,
        color-mix(in srgb, var(--fl-accent) 11%, var(--fl-surface)) 100%);
    border-color: color-mix(in srgb, var(--fl-accent) 30%, transparent);
    box-shadow: 0 8px 20px -12px color-mix(in srgb, var(--fl-accent) 42%, transparent);
}
.dark .inv-wh-row:hover,
.dark .inv-wh-row.is-active {
    background: linear-gradient(90deg,
        color-mix(in srgb, var(--fl-accent) 10%, var(--fl-surface)) 0%,
        color-mix(in srgb, var(--fl-accent) 28%, var(--fl-surface)) 55%,
        color-mix(in srgb, var(--fl-accent) 16%, var(--fl-surface)) 100%);
    border-color: color-mix(in srgb, var(--fl-accent) 36%, transparent);
}

.inv-wh-icon {
    width: 32px;
    height: 32px;
    border-radius: 9px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    font-size: 12.5px;
    background: color-mix(in srgb, var(--fl-accent) 11%, var(--fl-sunken));
    color: var(--heading, var(--fl-accent));
    border: 1px solid color-mix(in srgb, var(--fl-accent) 18%, transparent);
}
.inv-wh-row.is-active .inv-wh-icon,
.inv-wh-row:hover .inv-wh-icon {
    background: color-mix(in srgb, var(--fl-accent) 22%, var(--fl-surface));
    border-color: color-mix(in srgb, var(--fl-accent) 38%, transparent);
}

.inv-slim-track {
    width: 34px;
    height: 4px;
    border-radius: 999px;
    background: color-mix(in srgb, var(--fl-border) 88%, transparent);
    overflow: hidden;
    flex-shrink: 0;
}
.inv-slim-fill {
    height: 100%;
    border-radius: 999px;
    background: var(--fl-accent);
}

.inv-state-pill {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    height: 26px;
    padding: 0 9px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 600;
    white-space: nowrap;
}
.inv-state-pill.is-soft {
    background: color-mix(in srgb, var(--fl-accent) 20%, var(--fl-surface));
    color: var(--fl-text);
    border: 1px solid color-mix(in srgb, var(--fl-accent) 34%, transparent);
}
.dark .inv-state-pill.is-soft {
    background: color-mix(in srgb, var(--fl-accent) 34%, var(--fl-surface));
    color: var(--fl-text);
    border-color: color-mix(in srgb, var(--fl-accent) 48%, transparent);
}
.inv-state-pill.is-quiet {
    background: color-mix(in srgb, var(--fl-sunken) 78%, var(--fl-surface));
    color: var(--fl-text-body);
    border: 1px solid var(--fl-border);
}

@media (max-width: 639px) {
    .inv-wh-head,
    .inv-wh-row {
        grid-template-columns: minmax(0, 1.65fr) 72px 84px;
        gap: 6px;
        padding-left: 8px;
        padding-right: 8px;
    }
    .inv-col-ready { display: none; }
}

/* Right Top Panel — Ambient Vertical Column Chart */
.inv-chart-surface {
    padding: 22px 24px 18px;
    border-bottom: 1px solid var(--fl-border);
    background:
        radial-gradient(95% 92% at 68% 100%, color-mix(in srgb, var(--fl-accent) 22%, transparent) 0%, color-mix(in srgb, var(--fl-accent-2) 10%, transparent) 54%, transparent 84%),
        linear-gradient(180deg, var(--fl-surface) 0%, color-mix(in srgb, var(--t-brand) 52%, var(--fl-surface)) 100%);
    min-width: 0;
}
.dark .inv-chart-surface {
    background:
        radial-gradient(96% 94% at 68% 100%, color-mix(in srgb, var(--fl-accent) 40%, transparent) 0%, color-mix(in srgb, var(--fl-accent-2) 18%, transparent) 55%, transparent 85%),
        linear-gradient(180deg, var(--fl-surface) 0%, color-mix(in srgb, var(--fl-accent) 19%, var(--fl-surface)) 100%);
}
@media (max-width: 480px) {
    .inv-chart-surface { padding: 18px 16px 16px; }
}

.inv-chart-stage {
    position: relative;
    width: 100%;
    height: 268px;
}
.inv-chart-empty-overlay {
    position: absolute;
    inset: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 8px;
    text-align: center;
    padding: 16px;
    border-radius: 16px;
    border: 1px dashed color-mix(in srgb, var(--fl-accent) 32%, var(--fl-border));
    background: color-mix(in srgb, var(--fl-surface) 84%, transparent);
    backdrop-filter: blur(3px);
}
.inv-chart-empty-overlay.hidden {
    display: none;
}

/* Right Bottom Panel — 2x2 Minimalist Operations Grid */
.inv-ops-surface {
    padding: 20px 24px 22px;
    background: var(--fl-surface);
    min-width: 0;
}
@media (max-width: 480px) {
    .inv-ops-surface { padding: 18px 16px 20px; }
}
.inv-ops-grid {
    display: grid;
    grid-template-columns: 1fr;
    gap: 4px 24px;
    margin-top: 12px;
}
@media (min-width: 600px) {
    .inv-ops-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
.inv-ops-item {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px 6px;
    border-bottom: 1px solid color-mix(in srgb, var(--fl-border) 68%, transparent);
    color: var(--fl-text);
    text-decoration: none;
    transition: background-color 0.15s ease, border-color 0.15s ease;
    border-radius: 10px 10px 0 0;
    min-width: 0;
}
a.inv-ops-item:hover {
    background: color-mix(in srgb, var(--fl-sunken) 48%, transparent);
}
a.inv-ops-item:hover .inv-ne-arrow {
    transform: rotate(-45deg) translate(1.5px, -1.5px);
}
.inv-ops-avatar {
    width: 38px;
    height: 38px;
    border-radius: 999px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    background: color-mix(in srgb, var(--fl-accent) 13%, var(--fl-sunken));
    border: 1px solid color-mix(in srgb, var(--fl-accent) 22%, var(--fl-border));
    color: var(--heading, var(--fl-accent));
    font-size: 13px;
}

/* Secondary Quick Strip */
.inv-quick-strip {
    display: grid;
    grid-template-columns: 1fr;
    gap: 10px;
}
@media (min-width: 640px) {
    .inv-quick-strip { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (min-width: 1024px) {
    .inv-quick-strip { grid-template-columns: repeat(4, minmax(0, 1fr)); }
}
.inv-quick-card {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 13px 15px;
    border-radius: 16px;
    border: 1px solid var(--border);
    background: var(--surface);
    color: var(--ink-strong);
    text-decoration: none;
    transition: border-color 0.16s ease, background-color 0.16s ease, transform 0.16s ease;
    min-width: 0;
}
.inv-quick-card:hover {
    border-color: color-mix(in srgb, var(--from) 45%, var(--border));
    background: color-mix(in srgb, var(--sunken) 45%, var(--surface));
}
.inv-quick-card:hover .inv-ne-arrow {
    transform: rotate(-45deg) translate(1.5px, -1.5px);
}
</style>

<div class="pm-th space-y-6 max-w-7xl mx-auto">
    <!-- ============= TOP BAR: Breadcrumb + Responsive Multi-Warehouse Switcher ============= -->
    <div class="flex flex-wrap items-center justify-between gap-2.5">
        <div class="flex flex-wrap items-center gap-2 min-w-0">
            <?php
            $crumbs = [
                ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
                ['label' => 'คลังวัสดุ'],
            ];
            if ($selectedWarehouse !== null) {
                $crumbs = [
                    ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
                    ['label' => 'คลังวัสดุ', 'href' => publicUrl('pm/inventory/index?switch_wh=all')],
                    ['label' => (string)$selectedWarehouse['name_th']],
                ];
            }
            echo renderBreadcrumb($crumbs);
            ?>
            <?php if ($viewingFy !== null): ?>
                <span class="fl-status fl-tone-brand pm-num">ปีงบ <?php echo h((string)$viewingFy['year_be']); ?></span>
            <?php endif; ?>
        </div>

        <div class="inv-top-controls">
            <?php if ($selectedWarehouse !== null): ?>
                <a href="<?php echo h(publicUrl('pm/inventory/index?switch_wh=all')); ?>" class="inv-pill-link" title="สลับกลับไปดูภาพรวมทุกคลังวัสดุ">
                    <i class="fa-solid fa-layer-group text-[11px]"></i>
                    <span>รวมทุกคลัง (<?php echo $totalWhCount; ?>)</span>
                </a>
            <?php endif; ?>

            <form method="GET" action="<?php echo h(publicUrl('pm/inventory/index')); ?>" class="flex items-center gap-2 min-w-0" style="max-width: 100%;">
                <label for="hubWhPicker" class="sr-only">เลือกมุมมองคลังวัสดุ</label>
                <select id="hubWhPicker" name="switch_wh" onchange="this.form.submit()" class="inv-pill-select">
                    <option value="all" <?php echo $selectedWhId === null ? 'selected' : ''; ?>>
                        มุมมอง: ทุกคลังวัสดุ (<?php echo $totalWhCount; ?> คลัง)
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

            <?php if ($canMatManage): ?>
                <a href="<?php echo h(publicUrl('pm/inventory/warehouses')); ?>" class="inv-pill-link" title="ตั้งค่าคลังวัสดุและสิทธิ์ประจำคลัง">
                    <i class="fa-solid fa-sliders text-[11px]"></i>
                    <span class="hidden sm:inline">ตั้งค่าคลัง</span>
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($selectedWarehouse !== null): ?>
    <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 rounded-2xl border fl-bd fl-bg-sunken text-xs">
        <div class="flex flex-wrap items-center gap-2 min-w-0">
            <span class="font-semibold fl-t-strong">
                <i class="<?php echo h($selectedWarehouse['icon'] ?: 'fa-solid fa-warehouse'); ?> fl-t-brand mr-1"></i>
                กำลังเจาะลึก: <?php echo h($selectedWarehouse['code'] . ' — ' . $selectedWarehouse['name_th']); ?>
            </span>
            <span class="fl-t-sub">· โปรไฟล์ <?php echo h(whProfileLabel($selectedWarehouse['profile_type'])); ?></span>
            <?php if (!empty($selectedWarehouse['department_name'])): ?>
                <span class="fl-t-sub">· <?php echo h($selectedWarehouse['department_name']); ?></span>
            <?php endif; ?>
        </div>
        <div class="flex flex-wrap items-center gap-1.5">
            <a href="<?php echo h(publicUrl('pm/inventory/warehouse.php?id=' . (int)$selectedWarehouse['id'])); ?>" class="cc-btn cc-btn-primary cc-btn-sm">
                <i class="fa-solid fa-door-open"></i> เปิดพื้นที่ทำงานคลังนี้
            </a>
            <?php if ((int)$selectedWarehouse['require_lot_no'] === 1): ?>
                <span class="fl-status fl-tone-info"><i class="fa-solid fa-barcode"></i> บังคับเลขล็อต</span>
            <?php endif; ?>
            <?php if ((int)$selectedWarehouse['require_expiry_date'] === 1): ?>
                <span class="fl-status fl-tone-warn"><i class="fa-solid fa-clock"></i> บังคับวันหมดอายุ FEFO</span>
            <?php endif; ?>
            <?php if ((int)$selectedWarehouse['default_quarantine_on_receive'] === 1): ?>
                <span class="fl-status fl-tone-bad"><i class="fa-solid fa-flask-vial"></i> กักกันรอ Lot QC (ISO 15189)</span>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($flashOk !== null): ?>
        <?php echo renderFlash('ok', $flashOk); ?>
    <?php endif; ?>
    <?php if ($flashErr !== null): ?>
        <?php echo renderFlash('bad', $flashErr); ?>
    <?php endif; ?>
    <?php if ($loadError !== null): ?>
        <?php echo renderFlash('bad', $loadError); ?>
    <?php endif; ?>

    <!-- ============= SECTION 1: EXECUTIVE MULTI-WAREHOUSE BENTO WORKSPACE ============= -->
    <?php
    $matUrl     = publicUrl('pm/inventory/materials' . ($selectedWhId ? '?switch_wh=' . (int)$selectedWhId : ''));
    $lowMatUrl  = publicUrl('pm/inventory/materials?low_stock=1' . ($selectedWhId ? '&switch_wh=' . (int)$selectedWhId : ''));
    $scopeLabel = $selectedWarehouse !== null
        ? ('คลังนี้ · ' . number_format($totals['sku_count']) . ' รายการ')
        : ('บาท · ' . number_format($totals['sku_count']) . ' รายการรวม ' . $totalWhCount . ' คลัง');
    if ($selectedWarehouse !== null) {
        $scopeLabel = 'บาท · ' . number_format($totals['sku_count']) . ' รายการในคลังนี้';
    }
    ?>
    <section class="inv-exec-bento" aria-label="ศูนย์บัญชาการคลังวัสดุหลายคลัง">
        <!-- Top 4-Card Executive KPI Strip -->
        <div class="inv-kpi-strip">
            <!-- Card 1 (Hero): มูลค่าคงคลังตามล็อตจริง -->
            <a href="<?php echo h($matUrl); ?>" class="inv-kpi-cell is-hero" title="มูลค่าคงคลังตามล็อตจริง <?php echo h($stockValueFull); ?> บาท">
                <div class="inv-kpi-top">
                    <span class="inv-kpi-title">มูลค่าคงคลังตามล็อตจริง</span>
                    <span class="inv-arrow-circle is-solid" aria-hidden="true">
                        <i class="fa-solid fa-arrow-right inv-ne-arrow"></i>
                    </span>
                </div>
                <div class="inv-kpi-metric">
                    <strong class="inv-kpi-num pm-num"><?php echo h($stockValueHero); ?></strong>
                    <span class="inv-kpi-sub pm-num"><?php echo h($scopeLabel); ?></span>
                </div>
            </a>

            <!-- Card 2: ต่ำกว่าจุดสั่งซื้อ -->
            <a href="<?php echo h($lowMatUrl); ?>" class="inv-kpi-cell">
                <div class="inv-kpi-top">
                    <span class="inv-kpi-title">ต่ำกว่าจุดสั่งซื้อ (Min)</span>
                    <span class="inv-arrow-circle" aria-hidden="true">
                        <i class="fa-solid fa-arrow-right inv-ne-arrow"></i>
                    </span>
                </div>
                <div class="inv-kpi-metric">
                    <strong class="inv-kpi-num pm-num"><?php echo number_format($totals['low_stock_count']); ?></strong>
                    <span class="inv-kpi-sub pm-num">
                        <?php echo $totals['low_stock_count'] > 0
                            ? 'รายการต้องเติมสต็อก / Auto-PR'
                            : 'สต็อกอยู่ในเกณฑ์ปกติ'; ?>
                    </span>
                </div>
            </a>

            <!-- Card 3: ใกล้หมดอายุ FEFO / รอตรวจ QC -->
            <button type="button" onclick="hubSwitchTab('expiry', true)" class="inv-kpi-cell">
                <div class="inv-kpi-top">
                    <span class="inv-kpi-title">ใกล้หมดอายุ FEFO / รอ QC</span>
                    <span class="inv-arrow-circle" aria-hidden="true">
                        <i class="fa-solid fa-arrow-right inv-ne-arrow"></i>
                    </span>
                </div>
                <div class="inv-kpi-metric">
                    <strong class="inv-kpi-num pm-num"><?php echo number_format($expiryTotalAlert); ?></strong>
                    <span class="inv-kpi-sub pm-num">
                        หมดอายุ <?php echo (int)$totals['expired_count']; ?> · วิกฤต <?php echo (int)$totals['expiring_critical']; ?> · QC <?php echo (int)$totals['quarantine_count']; ?>
                    </span>
                </div>
            </button>

            <!-- Card 4: คิวเบิกจ่าย & รับเข้าคลังรอดำเนินการ -->
            <button type="button" onclick="hubSwitchTab('tasks', true)" class="inv-kpi-cell">
                <div class="inv-kpi-top">
                    <span class="inv-kpi-title">คิวเบิกจ่าย &amp; รับเข้ารอดำเนินการ</span>
                    <span class="inv-arrow-circle" aria-hidden="true">
                        <i class="fa-solid fa-arrow-right inv-ne-arrow"></i>
                    </span>
                </div>
                <div class="inv-kpi-metric">
                    <strong class="inv-kpi-num pm-num"><?php echo number_format($pendingTaskCount); ?></strong>
                    <span class="inv-kpi-sub pm-num">
                        อนุมัติ <?php echo (int)$totals['pending_req_approve']; ?> · จ่าย <?php echo (int)$totals['pending_req_issue']; ?> · รอรับ <?php echo (int)($totals['draft_receipt_count'] + count($unpulledInspections)); ?>
                    </span>
                </div>
            </button>
        </div>

        <!-- Main 2-Column Executive Workspace (Left 6 / Right 6) -->
        <div class="inv-main-workspace">
            <!-- Left Column: Interactive 10-Warehouse Directory & Filter Pills -->
            <div class="inv-left-col inv-panel-pad">
                <div class="inv-panel-hdr">
                    <h2 class="inv-panel-title">ทำเนียบคลังวัสดุแยกตามหน่วยคลัง</h2>
                    <?php if (!empty($whBentoJs)): ?>
                    <div>
                        <label for="hubWhSort" class="sr-only">เรียงลำดับคลังวัสดุ</label>
                        <select id="hubWhSort" class="inv-pill-select">
                            <option value="value_desc">เรียงตามมูลค่าสูงสุด</option>
                            <option value="sku_desc">เรียงตามจำนวนรายการ</option>
                            <option value="alert_desc">แจ้งเตือน / งานค้างสูงสุด</option>
                        </select>
                    </div>
                    <?php endif; ?>
                </div>

                <?php if (empty($whBentoJs)): ?>
                <div class="fl-empty py-12 text-center">
                    <i class="fa-solid fa-warehouse text-2xl fl-t-sub mb-2 block"></i>
                    <p class="text-sm fl-t-sub">ยังไม่มีคลังวัสดุที่คุณได้รับสิทธิ์เข้าถึง</p>
                </div>
                <?php else: ?>
                <div class="inv-status-pills" id="hubKindPills" role="tablist" aria-label="กรองตามประเภทคลังวัสดุ">
                    <button type="button" class="inv-filter-pill is-active" data-kind-key="all" role="tab" aria-selected="true">
                        <span>ทั้งหมด</span>
                        <span class="inv-filter-badge pm-num"><?php echo number_format($totalWhCount); ?></span>
                    </button>
                    <button type="button" class="inv-filter-pill" data-kind-key="main" role="tab" aria-selected="false">
                        <span>คลังใหญ่</span>
                        <span class="inv-filter-badge pm-num"><?php echo number_format($mainWhCount); ?></span>
                    </button>
                    <button type="button" class="inv-filter-pill" data-kind-key="sub" role="tab" aria-selected="false">
                        <span>คลังย่อย / รพ.สต.</span>
                        <span class="inv-filter-badge pm-num"><?php echo number_format($subWhCount); ?></span>
                    </button>
                    <button type="button" class="inv-filter-pill" data-kind-key="alerts" role="tab" aria-selected="false">
                        <span>ต้องดูแล</span>
                        <span class="inv-filter-badge pm-num"><?php echo number_format($alertWhCount); ?></span>
                    </button>
                </div>

                <div class="inv-wh-head">
                    <span>คลังวัสดุ</span>
                    <span class="inv-col-ready">ความพร้อม</span>
                    <span class="text-right" id="hubColValueLabel">มูลค่า (บ.)</span>
                    <span class="text-right">สถานะคลัง</span>
                </div>
                <div id="hubWhRows" class="inv-wh-rows scroll-clean"></div>
                <?php endif; ?>
            </div>

            <!-- Right Column: Single-Accent Vertical Bar Chart + 2x2 Warehouse Operations Grid -->
            <div class="inv-right-col flex flex-col justify-between">
                <!-- Right Top: Single-Accent Vertical Gradient Column Chart -->
                <div class="inv-chart-surface">
                    <div class="inv-panel-hdr mb-2">
                        <div class="min-w-0">
                            <h2 class="inv-panel-title">กราฟสถานะคงคลังรายหน่วยคลัง</h2>
                            <p class="text-xs fl-t-sub mt-0.5 pm-num truncate" id="hubChartCaption">
                                เปรียบเทียบ <?php echo number_format($totalWhCount); ?> คลัง · มูลค่ารวม <?php echo h($stockValueFull); ?> บาท
                            </p>
                        </div>
                        <?php if (!empty($whBentoJs)): ?>
                        <div>
                            <label for="hubChartMetric" class="sr-only">ตัวชี้วัดบนกราฟคลังวัสดุ</label>
                            <select id="hubChartMetric" class="inv-pill-select">
                                <option value="stock_value">มูลค่าคงคลัง (บาท)</option>
                                <option value="sku_count">จำนวนรายการ (SKU)</option>
                                <option value="health_pct">% สต็อกพร้อมจ่าย</option>
                                <option value="alert_count">แจ้งเตือน &amp; งานค้าง</option>
                            </select>
                        </div>
                        <?php endif; ?>
                    </div>

                    <?php if (empty($whBentoJs)): ?>
                    <div class="py-12 text-center text-sm fl-t-sub">ไม่มีข้อมูลคลังวัสดุสำหรับแสดงกราฟ</div>
                    <?php else: ?>
                    <div class="inv-chart-stage">
                        <canvas id="hubWarehouseChart" aria-label="กราฟแท่งแนวตั้งเปรียบเทียบสถานะรายคลังวัสดุ" role="img"></canvas>
                        <div id="hubChartEmptyOverlay" class="inv-chart-empty-overlay hidden">
                            <span class="inv-ops-avatar" aria-hidden="true">
                                <i class="fa-solid fa-chart-column"></i>
                            </span>
                            <p class="text-sm font-semibold fl-t-strong" id="hubChartEmptyTitle">ยังไม่มีค่าในมุมมองตัวชี้วัดนี้</p>
                            <p class="text-xs fl-t-sub max-w-xs" id="hubChartEmptySub">คลังวัสดุในกลุ่มที่เลือกมียอดตัวชี้วัดนี้เป็น 0 สามารถสลับดูจำนวนรายการวัสดุหรือ % ความพร้อมสต็อกได้ทันที</p>
                            <button type="button" id="hubChartFallbackBtn" class="inv-pill-link mt-1" style="cursor: pointer;">
                                <i class="fa-solid fa-arrows-rotate text-[11px]"></i>
                                <span>สลับดู % สต็อกพร้อมจ่าย</span>
                            </button>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Right Bottom: 2x2 Minimalist Warehouse Operations & Alerts Grid -->
                <div class="inv-ops-surface">
                    <div class="inv-panel-hdr">
                        <h3 class="inv-panel-title">ปฏิบัติการคลังด่วน &amp; ควบคุมล็อต</h3>
                        <a href="<?php echo h($matUrl); ?>" class="inv-pill-link">
                            <span>ทะเบียนวัสดุ &amp; ล็อต</span>
                            <i class="fa-solid fa-arrow-right inv-ne-arrow" aria-hidden="true"></i>
                        </a>
                    </div>

                    <?php
                    $rcvHref = $canReceiveCreate
                        ? publicUrl('pm/inventory/receive' . $whParamSuffix)
                        : publicUrl('pm/inventory/materials' . ($selectedWhId ? '?switch_wh=' . (int)$selectedWhId : ''));

                    if ($canReqIssue && $totals['pending_req_issue'] > 0) {
                        $flowHref = publicUrl('pm/inventory/requisition_issue' . $whParamSuffix);
                    } elseif ($canReqApprove && $totals['pending_req_approve'] > 0) {
                        $flowHref = publicUrl('pm/inventory/requisition_approve' . $whParamSuffix);
                    } elseif ($canTransfer) {
                        $flowHref = publicUrl('pm/inventory/transfer' . ($selectedWhId ? '?from_warehouse_id=' . (int)$selectedWhId : ''));
                    } elseif ($canReqCreate) {
                        $flowHref = publicUrl('pm/inventory/requisition' . $whParamSuffix);
                    } else {
                        $flowHref = null;
                    }

                    $closureTab = ($totals['low_stock_count'] === 0 && $expiryTotalAlert > 0) ? 'dispose' : 'autopr';
                    $closureHref = ($canAutoPr || $canMatManage)
                        ? publicUrl('pm/inventory/disposal?tab=' . $closureTab . ($selectedWhId ? '&warehouse_id=' . (int)$selectedWhId : ''))
                        : $lowMatUrl;

                    $auditHref = $canMatManage
                        ? publicUrl('pm/inventory/count' . $whParamSuffix)
                        : publicUrl('pm/inventory/ledger' . $whParamSuffix);

                    $opsTiles = [
                        [
                            'icon'  => 'fa-solid fa-truck-ramp-box',
                            'title' => 'รับวัสดุเข้าคลัง & แปลงแพ็ค',
                            'sub'   => 'รอรับจากตรวจรับ ' . count($unpulledInspections) . ' · ร่างค้าง ' . (int)$totals['draft_receipt_count'] . ' ใบ',
                            'href'  => $rcvHref,
                        ],
                        [
                            'icon'  => 'fa-solid fa-right-left',
                            'title' => 'เบิกจ่าย FEFO & โอนระหว่างคลัง',
                            'sub'   => 'รออนุมัติ ' . (int)$totals['pending_req_approve'] . ' · รอจ่าย FEFO ' . (int)$totals['pending_req_issue'] . ' ใบ',
                            'href'  => $flowHref,
                        ],
                        [
                            'icon'  => 'fa-solid fa-wand-magic-sparkles',
                            'title' => 'Auto-PR (จจ.) & ตัดจำหน่าย (จว.)',
                            'sub'   => 'ใกล้หมด ' . (int)$totals['low_stock_count'] . ' · เตือนหมดอายุ/QC ' . (int)$expiryTotalAlert,
                            'href'  => $closureHref,
                        ],
                        [
                            'icon'  => 'fa-solid fa-clipboard-check',
                            'title' => $canMatManage ? 'ตรวจนับสต็อก & บัญชีรายเดือน' : 'บัญชีวัสดุรายเดือน & สรุปงวด',
                            'sub'   => 'Blind Count รายคลัง · สมุดคุมมูลค่าล็อต',
                            'href'  => $auditHref,
                        ],
                    ];
                    ?>
                    <div class="inv-ops-grid">
                        <?php foreach ($opsTiles as $tile):
                            $tTag  = $tile['href'] !== null ? 'a' : 'div';
                            $tAttr = $tile['href'] !== null ? (' href="' . h($tile['href']) . '"') : '';
                        ?>
                        <<?php echo $tTag . $tAttr; ?> class="inv-ops-item">
                            <span class="inv-ops-avatar" aria-hidden="true">
                                <i class="<?php echo h($tile['icon']); ?>"></i>
                            </span>
                            <div class="flex-1 min-w-0">
                                <p class="text-xs font-semibold fl-t-strong truncate"><?php echo h($tile['title']); ?></p>
                                <p class="text-xs fl-t-sub truncate pm-num mt-0.5"><?php echo h($tile['sub']); ?></p>
                            </div>
                            <i class="fa-solid fa-arrow-right inv-ne-arrow fl-t-sub flex-shrink-0" aria-hidden="true"></i>
                        </<?php echo $tTag; ?>>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- ============= SECTION 2: SECONDARY WORKFLOW SHORTCUTS ============= -->
    <section aria-label="ทางลัดงานคลังวัสดุเพิ่มเติม">
        <div class="inv-quick-strip">
            <?php if ($canReqCreate): ?>
            <a href="<?php echo h(publicUrl('pm/inventory/requisition' . $whParamSuffix)); ?>" class="inv-quick-card">
                <span class="inv-ops-avatar"><i class="fa-solid fa-file-export"></i></span>
                <div class="flex-1 min-w-0">
                    <p class="text-xs font-semibold fl-t-strong truncate">สร้างใบขอเบิกวัสดุ</p>
                    <p class="text-[11px] fl-t-sub truncate">เบิกวัสดุจากคลังใหญ่เข้าแผนก</p>
                </div>
                <i class="fa-solid fa-arrow-right inv-ne-arrow fl-t-sub" aria-hidden="true"></i>
            </a>
            <?php endif; ?>

            <?php if ($canTransfer): ?>
            <a href="<?php echo h(publicUrl('pm/inventory/transfer' . ($selectedWhId ? '?from_warehouse_id=' . (int)$selectedWhId : ''))); ?>" class="inv-quick-card">
                <span class="inv-ops-avatar"><i class="fa-solid fa-truck-fast"></i></span>
                <div class="flex-1 min-w-0">
                    <p class="text-xs font-semibold fl-t-strong truncate">โอนเติมคลังย่อย &amp; รพ.สต.</p>
                    <p class="text-[11px] fl-t-sub truncate">โอนย้ายแบบสืบทอดล็อตและวันหมดอายุ</p>
                </div>
                <i class="fa-solid fa-arrow-right inv-ne-arrow fl-t-sub" aria-hidden="true"></i>
            </a>
            <?php endif; ?>

            <?php if ($canReceiveCreate): ?>
            <a href="<?php echo h(publicUrl('pm/inventory/return' . $whParamSuffix)); ?>" class="inv-quick-card">
                <span class="inv-ops-avatar"><i class="fa-solid fa-rotate-left"></i></span>
                <div class="flex-1 min-w-0">
                    <p class="text-xs font-semibold fl-t-strong truncate">คืนวัสดุ &amp; ยืม-คืนเวชภัณฑ์ CUP</p>
                    <p class="text-[11px] fl-t-sub truncate">รับคืนเข้าล็อตเดิมหรือแยกกักกัน QC</p>
                </div>
                <i class="fa-solid fa-arrow-right inv-ne-arrow fl-t-sub" aria-hidden="true"></i>
            </a>
            <?php endif; ?>

            <a href="<?php echo h(publicUrl('pm/inventory/ledger' . $whParamSuffix)); ?>" class="inv-quick-card">
                <span class="inv-ops-avatar"><i class="fa-solid fa-book"></i></span>
                <div class="flex-1 min-w-0">
                    <p class="text-xs font-semibold fl-t-strong truncate">สมุดบัญชีวัสดุ &amp; ปิดงวด</p>
                    <p class="text-[11px] fl-t-sub truncate">รายงานรับ-จ่าย-คงเหลือ ส่งออก CSV</p>
                </div>
                <i class="fa-solid fa-arrow-right inv-ne-arrow fl-t-sub" aria-hidden="true"></i>
            </a>
        </div>
    </section>

    <!-- ============= SECTION 3: ACTION WORKSPACE TABS (งานค้าง / ใกล้หมด / ใกล้หมดอายุ & Lot QC / รับเข้าล่าสุด) ============= -->
    <section class="fl-box" id="hubWorkspaceSection" style="border-radius: 20px; overflow: hidden;">
        <div class="fl-box-head">
            <div class="fl-tabs" style="margin-bottom: 0;" role="tablist">
                <button type="button" class="hub-tab-btn <?php echo $initialTab === 'tasks' ? 'fl-on' : ''; ?>" data-tab="tasks" onclick="hubSwitchTab('tasks', false)">
                    <i class="fa-solid fa-inbox"></i>
                    งานรอดำเนินการ (<span class="pm-num"><?php echo number_format($pendingTaskCount); ?></span>)
                </button>
                <button type="button" class="hub-tab-btn <?php echo $initialTab === 'low' ? 'fl-on' : ''; ?>" data-tab="low" onclick="hubSwitchTab('low', false)">
                    <i class="fa-solid fa-triangle-exclamation"></i>
                    วัสดุใกล้หมด (<span class="pm-num"><?php echo number_format($totals['low_stock_count']); ?></span>)
                </button>
                <button type="button" class="hub-tab-btn <?php echo $initialTab === 'expiry' ? 'fl-on' : ''; ?>" data-tab="expiry" onclick="hubSwitchTab('expiry', false)">
                    <i class="fa-solid fa-flask-vial"></i>
                    ใกล้หมดอายุ &amp; กักกันรอ QC (<span class="pm-num"><?php echo number_format($expiryTotalAlert); ?></span>)
                </button>
                <button type="button" class="hub-tab-btn <?php echo $initialTab === 'recent' ? 'fl-on' : ''; ?>" data-tab="recent" onclick="hubSwitchTab('recent', false)">
                    <i class="fa-solid fa-truck-ramp-box"></i>
                    ใบรับเข้าล่าสุด (<span class="pm-num"><?php echo count($queues['recent_receipts']); ?></span>)
                </button>
            </div>
        </div>

        <!-- TAB 1: งานรอดำเนินการ -->
        <div id="hubTab-tasks" class="hub-tab-panel <?php echo $initialTab === 'tasks' ? '' : 'hidden'; ?>">
            <?php if (empty($unpulledInspections) && empty($queues['draft_receipts']) && empty($queues['pending_requisitions'])): ?>
                <div class="fl-empty">
                    <i class="fa-solid fa-circle-check"></i>
                    <b>ไม่มีงานค้างในขณะนี้</b>
                    <p>ใบตรวจรับ ใบร่างรับเข้า และใบเบิกในขอบเขตคลังที่เลือกได้รับการดำเนินการครบถ้วนแล้ว</p>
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

        <!-- TAB 2: วัสดุใกล้หมด (เรียงตามความสำคัญ VEN V / E / N) -->
        <div id="hubTab-low" class="hub-tab-panel <?php echo $initialTab === 'low' ? '' : 'hidden'; ?>">
            <?php if (empty($queues['low_stock'])): ?>
                <div class="fl-empty">
                    <i class="fa-solid fa-circle-check"></i>
                    <b>ไม่มีวัสดุต่ำกว่าจุดสั่งซื้อ</b>
                    <p>รายการวัสดุที่เปิดใช้งานทั้งหมดมียอดคงเหลือสูงกว่าเกณฑ์ขั้นต่ำของคลัง</p>
                </div>
            <?php else: ?>
                <div class="px-5 py-3 border-b fl-bd flex flex-wrap items-center justify-between gap-2 fl-bg-sunken">
                    <span class="text-xs fl-t-sub">เรียงลำดับความสำคัญตามกลุ่ม VEN (Vital / Essential / Non-Essential) และยอดคงเหลือต่ำสุด</span>
                    <div class="flex flex-wrap items-center gap-2">
                        <?php if ($canAutoPr): ?>
                        <a href="<?php echo h(publicUrl('pm/inventory/disposal?tab=autopr' . ($selectedWhId ? '&warehouse_id=' . (int)$selectedWhId : ''))); ?>" class="cc-btn cc-btn-primary cc-btn-sm">
                            <i class="fa-solid fa-wand-magic-sparkles"></i> สร้างร่างใบขอซื้ออัตโนมัติ (Auto-PR จจ.)
                        </a>
                        <?php endif; ?>
                        <?php if (can('procurement.request.create')): ?>
                        <a href="<?php echo h(publicUrl('pm/procurement/request')); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                            <i class="fa-solid fa-file-circle-plus"></i> สร้างรายงานขอซื้อเอง
                        </a>
                        <?php endif; ?>
                        <a href="<?php echo h($lowMatUrl); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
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
                            <?php if ($canMatManage): ?>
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

    <p class="text-xs fl-t-sub text-center pt-3 border-t fl-bd pm-num">
        ศูนย์บัญชาการคลังวัสดุหลายคลัง · ข้อมูล ณ <?php echo h(thaiDate(date('Y-m-d H:i:s'), true)); ?>
    </p>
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

<?php
$chartJsAbs = __DIR__ . '/../../assets/js/chart.umd.min.js';
$chartJsVer = file_exists($chartJsAbs) ? (string)filemtime($chartJsAbs) : '1';
?>
<script src="<?php echo h(publicUrl('assets/js/chart.umd.min.js') . '?v=' . $chartJsVer); ?>"></script>
<script>
function hubSwitchTab(tabKey, doScroll) {
    document.querySelectorAll('.hub-tab-btn').forEach(function (btn) {
        btn.classList.toggle('fl-on', btn.getAttribute('data-tab') === tabKey);
    });
    document.querySelectorAll('.hub-tab-panel').forEach(function (panel) {
        panel.classList.toggle('hidden', panel.id !== ('hubTab-' + tabKey));
    });
    if (doScroll) {
        var sec = document.getElementById('hubWorkspaceSection');
        if (sec) {
            sec.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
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
    var rawWarehouses = <?php echo json_encode($whBentoJs, JSON_UNESCAPED_UNICODE); ?>;
    var baseHubUrl    = <?php echo json_encode(publicUrl('pm/inventory/index'), JSON_UNESCAPED_UNICODE); ?>;
    var baseWhUrl     = <?php echo json_encode(publicUrl('pm/inventory/warehouse.php'), JSON_UNESCAPED_UNICODE); ?>;
    var selectedWhId  = <?php echo $selectedWhId !== null ? (int)$selectedWhId : 'null'; ?>;
    if (!rawWarehouses.length) return;

    // ตั้งตัวชี้วัดเริ่มต้น: ถ้ามูลค่ารวมเป็น 0 ให้เริ่มที่จำนวนรายการวัสดุ (หรือ % สต็อกพร้อมจ่าย) เพื่อไม่ให้กราฟเริ่มต้นว่างเปล่า
    var totalStockValAll = rawWarehouses.reduce(function (s, w) { return s + Number(w.stock_value || 0); }, 0);
    var totalSkuAll      = rawWarehouses.reduce(function (s, w) { return s + Number(w.sku_count || 0); }, 0);
    var activeMetric     = totalStockValAll > 0 ? 'stock_value' : (totalSkuAll > 0 ? 'sku_count' : 'health_pct');

    var metricSelInit = document.getElementById('hubChartMetric');
    if (metricSelInit) {
        metricSelInit.value = activeMetric;
    }

    var activeKindKey = 'all';
    var activeSortKey = 'value_desc';
    var activeWhId    = selectedWhId || 0;
    var visibleItems  = rawWarehouses.slice();
    var whChart       = null;

    function escHtml(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function fmtCompactMoney(v) {
        var n = Number(v || 0);
        if (n >= 1000000) return (n / 1000000).toFixed(2) + 'M';
        if (n >= 10000) return Math.round(n).toLocaleString();
        return n.toLocaleString(undefined, { minimumFractionDigits: n % 1 === 0 ? 0 : 2, maximumFractionDigits: 2 });
    }

    function parseRgbTuple(colorStr) {
        var s = String(colorStr || '').trim();
        var hex6 = s.match(/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i);
        if (hex6) {
            return [parseInt(hex6[1], 16), parseInt(hex6[2], 16), parseInt(hex6[3], 16)];
        }
        var hex3 = s.match(/^#([0-9a-f])([0-9a-f])([0-9a-f])$/i);
        if (hex3) {
            return [parseInt(hex3[1] + hex3[1], 16), parseInt(hex3[2] + hex3[2], 16), parseInt(hex3[3] + hex3[3], 16)];
        }
        var rgbm = s.match(/rgba?\(\s*(\d+)[\s,]+(\d+)[\s,]+(\d+)/i);
        if (rgbm) {
            return [parseInt(rgbm[1], 10), parseInt(rgbm[2], 10), parseInt(rgbm[3], 10)];
        }
        return [20, 98, 107];
    }

    function toRgba(rgb, alpha) {
        return 'rgba(' + rgb[0] + ', ' + rgb[1] + ', ' + rgb[2] + ', ' + alpha + ')';
    }

    function readThemeTokens() {
        var isDark = document.documentElement.classList.contains('dark');
        var cs = getComputedStyle(document.documentElement);
        var accent  = (cs.getPropertyValue('--from')       || (isDark ? '#7EC4C8' : '#14626B')).trim();
        var accent2 = (cs.getPropertyValue('--to')         || (isDark ? '#88BBAE' : '#2B6E63')).trim();
        var strong  = (cs.getPropertyValue('--ink-strong') || (isDark ? '#F2FAFA' : '#08292E')).trim();
        var subtle  = (cs.getPropertyValue('--ink-subtle') || (isDark ? '#82A7AB' : '#5D7B82')).trim();
        var border  = (cs.getPropertyValue('--border')     || (isDark ? '#21464F' : '#D5E6E8')).trim();
        var surface = (cs.getPropertyValue('--surface')    || (isDark ? '#0E2227' : '#FFFFFF')).trim();
        return {
            isDark:     isDark,
            accent:     accent,
            accent2:    accent2,
            accentRgb:  parseRgbTuple(accent),
            accent2Rgb: parseRgbTuple(accent2),
            borderRgb:  parseRgbTuple(border),
            inkStrong:  strong,
            inkSubtle:  subtle,
            surface:    surface
        };
    }

    function getMetricValue(item) {
        if (activeMetric === 'sku_count') return Number(item.sku_count || 0);
        if (activeMetric === 'health_pct') return Number(item.health_pct || 0);
        if (activeMetric === 'alert_count') return Number(item.alert_count || 0);
        return Number(item.stock_value || 0);
    }

    function formatCalloutText(val) {
        if (activeMetric === 'sku_count') return Number(val).toLocaleString() + ' รายการ';
        if (activeMetric === 'health_pct') return Number(val).toFixed(1) + '% พร้อมจ่าย';
        if (activeMetric === 'alert_count') return Number(val).toLocaleString() + ' แจ้งเตือน';
        return fmtCompactMoney(val) + ' บาท';
    }

    function pickPeakWhId() {
        if (!visibleItems.length) return 0;
        if (selectedWhId && visibleItems.some(function (w) { return w.id === selectedWhId; })) {
            return selectedWhId;
        }
        var best = visibleItems[0];
        var bestVal = getMetricValue(best);
        for (var i = 1; i < visibleItems.length; i++) {
            var v = getMetricValue(visibleItems[i]);
            if (v > bestVal) {
                bestVal = v;
                best = visibleItems[i];
            }
        }
        return best.id;
    }

    function filterAndSortItems() {
        visibleItems = rawWarehouses.filter(function (w) {
            if (activeKindKey === 'main') return w.kind === 'main';
            if (activeKindKey === 'sub') return w.kind === 'sub';
            if (activeKindKey === 'alerts') return w.alert_count > 0;
            return true;
        });

        visibleItems.sort(function (a, b) {
            if (activeSortKey === 'sku_desc') {
                if (b.sku_count !== a.sku_count) return b.sku_count - a.sku_count;
                return b.stock_value - a.stock_value;
            }
            if (activeSortKey === 'alert_desc') {
                if (b.alert_count !== a.alert_count) return b.alert_count - a.alert_count;
                return b.stock_value - a.stock_value;
            }
            if (b.stock_value !== a.stock_value) return b.stock_value - a.stock_value;
            return b.sku_count - a.sku_count;
        });

        if (!activeWhId || !visibleItems.some(function (x) { return x.id === activeWhId; })) {
            activeWhId = pickPeakWhId();
        }
    }

    function buildWarehouseUrl(item) {
        return baseWhUrl + '?id=' + encodeURIComponent(item.id);
    }

    function describeWhStatus(item) {
        if (selectedWhId && selectedWhId === item.id) {
            return { text: 'กำลังดูคลังนี้', cls: 'is-soft' };
        }
        if (item.alert_count === 0) {
            return { text: 'ปกติ · ' + item.sku_count + ' SKU', cls: 'is-soft' };
        }
        return { text: 'เตือน/งาน ' + item.alert_count, cls: 'is-quiet' };
    }

    function renderWarehouseRows() {
        var wrap = document.getElementById('hubWhRows');
        if (!wrap) return;
        var colLbl = document.getElementById('hubColValueLabel');
        if (colLbl) {
            colLbl.textContent = activeMetric === 'sku_count' ? 'รายการ' : (activeMetric === 'alert_count' ? 'แจ้งเตือน' : 'มูลค่า (บ.)');
        }

        if (!visibleItems.length) {
            wrap.innerHTML = '<div class="py-10 text-center text-xs fl-t-sub">ไม่พบคลังวัสดุในตัวกรองที่เลือก</div>';
            return;
        }

        wrap.innerHTML = visibleItems.map(function (item) {
            var hPct  = Math.round(item.health_pct);
            var badge = describeWhStatus(item);
            var isAct = (item.id === activeWhId);
            var colValText = activeMetric === 'sku_count'
                ? item.sku_count.toLocaleString()
                : (activeMetric === 'alert_count' ? item.alert_count.toLocaleString() : fmtCompactMoney(item.stock_value));

            return '<a href="' + escHtml(buildWarehouseUrl(item)) + '" class="inv-wh-row' + (isAct ? ' is-active' : '') + '" data-wh-id="' + item.id + '" title="' + escHtml(item.code + ' — ' + item.name + ' (' + item.profile_label + ')') + '">'
                + '<div class="flex items-center gap-2.5 min-w-0">'
                +   '<span class="inv-wh-icon" aria-hidden="true"><i class="' + escHtml(item.icon) + '"></i></span>'
                +   '<div class="min-w-0">'
                +     '<div class="text-xs font-semibold fl-t-strong truncate">' + escHtml(item.name) + '</div>'
                +     '<div class="text-[11px] fl-t-sub truncate pm-num">' + escHtml(item.code) + ' · ' + escHtml(item.profile_label) + '</div>'
                +   '</div>'
                + '</div>'
                + '<div class="inv-col-ready flex items-center gap-2 pm-num">'
                +   '<span class="inv-slim-track" aria-hidden="true"><span class="inv-slim-fill" style="display:block;width:' + Math.max(4, Math.min(100, hPct)) + '%"></span></span>'
                +   '<span class="text-xs fl-t-sub">' + hPct + '%</span>'
                + '</div>'
                + '<div class="text-right text-xs font-bold fl-t-strong pm-num">' + escHtml(colValText) + '</div>'
                + '<div class="text-right"><span class="inv-state-pill ' + badge.cls + ' pm-num">' + escHtml(badge.text) + '</span></div>'
                + '</a>';
        }).join('');

        wrap.querySelectorAll('.inv-wh-row').forEach(function (row) {
            row.addEventListener('mouseenter', function () {
                var wid = parseInt(row.getAttribute('data-wh-id') || '0', 10);
                setActiveWarehouseRow(wid);
            });
        });
    }

    function syncRowHighlightOnly() {
        var wrap = document.getElementById('hubWhRows');
        if (!wrap) return;
        wrap.querySelectorAll('.inv-wh-row').forEach(function (row) {
            var wid = parseInt(row.getAttribute('data-wh-id') || '0', 10);
            row.classList.toggle('is-active', wid === activeWhId);
        });
    }

    function setActiveWarehouseRow(wid) {
        if (!wid || wid === activeWhId) return;
        activeWhId = wid;
        syncRowHighlightOnly();
        if (whChart) {
            whChart.update('none');
        }
    }

    function updateChartCaption() {
        var cap = document.getElementById('hubChartCaption');
        if (!cap) return;
        var countWh = visibleItems.length;
        if (activeMetric === 'sku_count') {
            var sumSku = visibleItems.reduce(function (s, x) { return s + x.sku_count; }, 0);
            cap.textContent = 'จำนวนรายการวัสดุแยกตามคลัง (' + countWh + ' คลัง) · รวม ' + sumSku.toLocaleString() + ' รายการ';
        } else if (activeMetric === 'health_pct') {
            var avgH = countWh > 0 ? (visibleItems.reduce(function (s, x) { return s + x.health_pct; }, 0) / countWh) : 100;
            cap.textContent = 'อัตราความพร้อมสต็อกเหนือจุดสั่งซื้อ · เฉลี่ย ' + avgH.toFixed(1) + '%';
        } else if (activeMetric === 'alert_count') {
            var sumAlert = visibleItems.reduce(function (s, x) { return s + x.alert_count; }, 0);
            cap.textContent = 'รายการเฝ้าระวังและงานค้างรวม ' + sumAlert.toLocaleString() + ' รายการ';
        } else {
            var sumVal = visibleItems.reduce(function (s, x) { return s + x.stock_value; }, 0);
            cap.textContent = 'มูลค่าล็อตคงเหลือจริง (' + countWh + ' คลัง) · รวม ' + sumVal.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' บาท';
        }
    }

    // Floating Pill Callout Badge above Active/Peak Bar (synced with dashboard.php)
    var floatingCalloutPlugin = {
        id: 'hubFloatingCallout',
        afterDatasetsDraw: function (chart) {
            if (!visibleItems.length) return;
            var sumValues = visibleItems.reduce(function (s, x) { return s + getMetricValue(x); }, 0);
            if (sumValues <= 0) return;

            var idx = visibleItems.findIndex(function (x) { return x.id === activeWhId; });
            if (idx < 0) idx = 0;
            var meta = chart.getDatasetMeta(0);
            if (!meta || !meta.data || !meta.data[idx]) return;

            var bar  = meta.data[idx];
            var item = visibleItems[idx];
            if (!item) return;

            var text = formatCalloutText(getMetricValue(item));
            var tk   = readThemeTokens();
            var ctx  = chart.ctx;
            var area = chart.chartArea;
            ctx.save();

            ctx.font = '600 11.5px "IBM Plex Sans Thai", "Inter", system-ui, sans-serif';
            var textW  = ctx.measureText(text).width;
            var padX   = 12;
            var pillW  = Math.ceil(textW + padX * 2);
            var pillH  = 26;
            var radius = 13;
            var triH   = 5;

            var tipX       = bar.x;
            var pillBottom = Math.max(area.top + pillH + 2, bar.y - 9);
            var pillTop    = pillBottom - pillH;
            var halfW      = pillW / 2;
            var centerX    = Math.max(area.left + halfW + 2, Math.min(area.right - halfW - 2, tipX));
            var leftX      = centerX - halfW;

            var pillBg  = tk.isDark ? '#FFFFFF' : tk.inkStrong;
            var pillInk = tk.isDark ? '#071417' : '#FFFFFF';

            ctx.shadowColor = tk.isDark ? 'rgba(0, 0, 0, 0.36)' : 'rgba(8, 41, 46, 0.22)';
            ctx.shadowBlur = 12;
            ctx.shadowOffsetY = 4;
            ctx.fillStyle = pillBg;

            ctx.beginPath();
            ctx.moveTo(leftX + radius, pillTop);
            ctx.lineTo(leftX + pillW - radius, pillTop);
            ctx.quadraticCurveTo(leftX + pillW, pillTop, leftX + pillW, pillTop + radius);
            ctx.lineTo(leftX + pillW, pillBottom - radius);
            ctx.quadraticCurveTo(leftX + pillW, pillBottom, leftX + pillW - radius, pillBottom);

            var triCenter = Math.max(leftX + radius + 5, Math.min(leftX + pillW - radius - 5, tipX));
            ctx.lineTo(triCenter + 5, pillBottom);
            ctx.lineTo(tipX, pillBottom + triH);
            ctx.lineTo(triCenter - 5, pillBottom);

            ctx.lineTo(leftX + radius, pillBottom);
            ctx.quadraticCurveTo(leftX, pillBottom, leftX, pillBottom - radius);
            ctx.lineTo(leftX, pillTop + radius);
            ctx.quadraticCurveTo(leftX, pillTop, leftX + radius, pillTop);
            ctx.closePath();
            ctx.fill();

            ctx.shadowColor = 'transparent';
            ctx.shadowBlur = 0;
            ctx.shadowOffsetY = 0;
            ctx.fillStyle = pillInk;
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillText(text, centerX, pillTop + (pillH / 2) + 0.5);
            ctx.restore();
        }
    };

    function makeBarFill(context) {
        var chart    = context.chart;
        var area     = chart.chartArea;
        var tk       = readThemeTokens();
        var item     = visibleItems[context.dataIndex];
        var isActive = item && item.id === activeWhId;

        if (!area) {
            return isActive ? (tk.isDark ? '#FFFFFF' : tk.accent) : toRgba(tk.accentRgb, 0.36);
        }

        var grad = chart.ctx.createLinearGradient(0, area.top, 0, area.bottom);
        if (isActive) {
            if (tk.isDark) {
                grad.addColorStop(0, '#FFFFFF');
                grad.addColorStop(1, 'rgba(255, 255, 255, 0.90)');
            } else {
                grad.addColorStop(0, tk.accent);
                grad.addColorStop(1, toRgba(tk.accent2Rgb, 0.88));
            }
            return grad;
        }

        if (tk.isDark) {
            grad.addColorStop(0, toRgba(tk.accentRgb, 0.54));
            grad.addColorStop(1, toRgba(tk.accentRgb, 0.16));
        } else {
            grad.addColorStop(0, toRgba(tk.accentRgb, 0.42));
            grad.addColorStop(1, toRgba(tk.accentRgb, 0.13));
        }
        return grad;
    }

    function syncEmptyOverlay(values) {
        var overlay = document.getElementById('hubChartEmptyOverlay');
        var canvas  = document.getElementById('hubWarehouseChart');
        if (!overlay || !canvas) return false;
        var sum = values.reduce(function (s, v) { return s + Number(v || 0); }, 0);
        var isEmpty = (!visibleItems.length || sum <= 0);
        overlay.classList.toggle('hidden', !isEmpty);
        canvas.style.visibility = isEmpty ? 'hidden' : 'visible';
        return isEmpty;
    }

    function buildOrUpdateChart() {
        var canvas = document.getElementById('hubWarehouseChart');
        if (!canvas || typeof Chart === 'undefined') return;
        var tk     = readThemeTokens();
        var labels = visibleItems.map(function (x) { return x.short_label; });
        var values = visibleItems.map(getMetricValue);

        updateChartCaption();
        syncEmptyOverlay(values);

        if (whChart) {
            whChart.data.labels = labels;
            whChart.data.datasets[0].data = values;
            whChart.data.datasets[0].backgroundColor = makeBarFill;
            whChart.options.scales.x.ticks.color = tk.inkSubtle;
            whChart.options.scales.y.ticks.color = tk.inkSubtle;
            whChart.options.scales.y.grid.color = toRgba(tk.borderRgb, tk.isDark ? 0.36 : 0.55);
            whChart.options.scales.y.max = activeMetric === 'health_pct' ? 100 : undefined;
            whChart.options.plugins.tooltip.backgroundColor = tk.isDark ? 'rgba(7, 20, 23, 0.95)' : 'rgba(8, 41, 46, 0.95)';
            whChart.update();
            return;
        }

        whChart = new Chart(canvas, {
            type: 'bar',
            plugins: [floatingCalloutPlugin],
            data: {
                labels: labels,
                datasets: [{
                    data: values,
                    backgroundColor: makeBarFill,
                    borderRadius: { topLeft: 8, topRight: 8, bottomLeft: 2, bottomRight: 2 },
                    borderSkipped: false,
                    barPercentage: 0.68,
                    categoryPercentage: 0.80,
                    maxBarThickness: 32
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                layout: {
                    padding: { top: 40, right: 6, left: 2, bottom: 0 }
                },
                interaction: { mode: 'index', intersect: false },
                onHover: function (evt, elements) {
                    if (evt && evt.native && evt.native.target) {
                        evt.native.target.style.cursor = elements.length ? 'pointer' : 'default';
                    }
                    if (elements.length) {
                        var hit = visibleItems[elements[0].index];
                        if (hit) setActiveWarehouseRow(hit.id);
                    }
                },
                onClick: function (evt, elements) {
                    if (!elements.length) return;
                    var item = visibleItems[elements[0].index];
                    if (item) {
                        window.location.href = buildWarehouseUrl(item);
                    }
                },
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: tk.isDark ? 'rgba(7, 20, 23, 0.95)' : 'rgba(8, 41, 46, 0.95)',
                        titleColor: '#F8FAFC',
                        bodyColor: '#E2E8F0',
                        footerColor: '#9ED6C8',
                        padding: 11,
                        cornerRadius: 11,
                        displayColors: false,
                        callbacks: {
                            title: function (ctx) {
                                var it = visibleItems[ctx[0].dataIndex];
                                return it ? (it.code + ' — ' + it.name) : ctx[0].label;
                            },
                            label: function (ctx) {
                                var it = visibleItems[ctx.dataIndex];
                                if (!it) return '';
                                return [
                                    'มูลค่าคงคลัง: ' + it.stock_value.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' บาท',
                                    'รายการวัสดุ: ' + it.sku_count.toLocaleString() + ' รายการ (พร้อมจ่าย ' + it.health_pct + '%)',
                                    'ใกล้หมด ' + it.low_stock + ' · ใกล้หมดอายุ ' + it.expiry_alert + ' · รอ QC ' + it.quarantine + ' · งานค้าง ' + it.task_count
                                ];
                            },
                            footer: function (ctx) {
                                var it = visibleItems[ctx[0].dataIndex];
                                if (!it) return '';
                                return 'คลิกแท่งกราฟเพื่อเข้าพื้นที่ทำงานคลังนี้';
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        grid: { display: false },
                        border: { display: false },
                        ticks: {
                            color: tk.inkSubtle,
                            autoSkip: false,
                            maxRotation: 30,
                            minRotation: 0,
                            font: { size: 11, weight: '500' }
                        }
                    },
                    y: {
                        beginAtZero: true,
                        max: activeMetric === 'health_pct' ? 100 : undefined,
                        border: { display: false },
                        ticks: {
                            color: tk.inkSubtle,
                            precision: 0,
                            maxTicksLimit: 6,
                            font: { size: 11 },
                            callback: function (val) {
                                if (activeMetric === 'health_pct') return val + '%';
                                if (activeMetric === 'stock_value') return fmtCompactMoney(val);
                                return val;
                            }
                        },
                        grid: {
                            color: toRgba(tk.borderRgb, tk.isDark ? 0.36 : 0.55),
                            drawTicks: false
                        }
                    }
                }
            }
        });
    }

    function refreshAll(resetPeak) {
        filterAndSortItems();
        if (resetPeak) {
            activeWhId = pickPeakWhId();
        }
        renderWarehouseRows();
        buildOrUpdateChart();
    }

    refreshAll(true);

    document.querySelectorAll('#hubKindPills .inv-filter-pill').forEach(function (pill) {
        pill.addEventListener('click', function () {
            activeKindKey = pill.getAttribute('data-kind-key') || 'all';
            document.querySelectorAll('#hubKindPills .inv-filter-pill').forEach(function (p) {
                var on = (p === pill);
                p.classList.toggle('is-active', on);
                p.setAttribute('aria-selected', on ? 'true' : 'false');
            });
            refreshAll(true);
        });
    });

    var sortSel = document.getElementById('hubWhSort');
    if (sortSel) {
        sortSel.addEventListener('change', function () {
            activeSortKey = sortSel.value || 'value_desc';
            refreshAll(true);
        });
    }

    var metricSel = document.getElementById('hubChartMetric');
    if (metricSel) {
        metricSel.addEventListener('change', function () {
            activeMetric = metricSel.value || 'stock_value';
            refreshAll(true);
        });
    }

    var fallbackBtn = document.getElementById('hubChartFallbackBtn');
    if (fallbackBtn) {
        fallbackBtn.addEventListener('click', function () {
            activeKindKey = 'all';
            document.querySelectorAll('#hubKindPills .inv-filter-pill').forEach(function (p) {
                var on = (p.getAttribute('data-kind-key') === 'all');
                p.classList.toggle('is-active', on);
                p.setAttribute('aria-selected', on ? 'true' : 'false');
            });
            activeMetric = totalSkuAll > 0 ? 'sku_count' : 'health_pct';
            if (metricSel) metricSel.value = activeMetric;
            refreshAll(true);
        });
    }

    if (typeof MutationObserver !== 'undefined') {
        var themeObs = new MutationObserver(function () {
            buildOrUpdateChart();
        });
        themeObs.observe(document.documentElement, { attributes: true, attributeFilter: ['class', 'data-palette'] });
    }
})();
</script>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
