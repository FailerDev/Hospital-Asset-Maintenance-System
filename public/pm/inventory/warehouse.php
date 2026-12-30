<?php
// =============================================================================
// public/pm/inventory/warehouse.php — พื้นที่ทำงานคลังวัสดุรายคลัง (Dedicated Per-Warehouse Workspace)
// แสดงข้อมูล KPI, กติกาเฉพาะคลัง, สิทธิ์ปฏิบัติการของผู้ใช้บนคลังนี้, ทางลัดปฏิบัติการ และคิวงานประจำคลัง
// กฎเหล็ก: 0 Unicode Emojis & 0 Unicode Arrows — ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM Tokens
// =============================================================================

$pageTitle = 'พื้นที่ทำงานคลังวัสดุ';
require __DIR__ . '/../../../src/init.php';

requirePermission('inventory.material.view');

require_once __DIR__ . '/_warehouse_bar.php';
require_once __DIR__ . '/../../../src/modules/inventory/materials.php';
require_once __DIR__ . '/../../../src/modules/inventory/receiving.php';
require_once __DIR__ . '/../../../src/modules/inventory/lots.php';
require_once __DIR__ . '/../../../src/modules/shared/master_data.php';

function whPageEsc(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function whPageCompactBaht(float $amount): string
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

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;

// 1) Resolve target warehouse from ?id=, ?wh=, ?code=, or defaultWarehouseIdForUser()
$whId      = 0;
$warehouse = null;

if (isset($_GET['id']) && ctype_digit(trim((string)$_GET['id']))) {
    $whId = (int)trim((string)$_GET['id']);
} elseif (isset($_GET['wh']) && ctype_digit(trim((string)$_GET['wh']))) {
    $whId = (int)trim((string)$_GET['wh']);
} elseif (isset($_GET['code']) && trim((string)$_GET['code']) !== '') {
    $byCode = warehouseGetByCode(trim((string)$_GET['code']));
    if ($byCode !== null) {
        $whId      = (int)$byCode['id'];
        $warehouse = $byCode;
    }
} else {
    $whId = defaultWarehouseIdForUser($userId);
}

if ($warehouse === null && $whId > 0) {
    $warehouse = warehouseGet($whId);
}

$canAccessHub = function_exists('canAccessWarehouseHub')
    ? canAccessWarehouseHub($userId)
    : (hasGlobalWarehouseAccess($userId) || count(userAllowedWarehouses($userId, 'inventory.material.view')) > 1);

// 2) Strict Authorization Guard — 403 without leaking any warehouse data
$isValidActiveWh = ($warehouse !== null && (int)($warehouse['is_active'] ?? 0) === 1 && $whId > 0);
$isAuthorizedWh  = ($isValidActiveWh && canOnWarehouse('inventory.material.view', $whId, $userId));

if (!$isAuthorizedWh) {
    http_response_code(403);
    $pageTitle = 'ไม่มีสิทธิ์เข้าถึงคลังวัสดุ';
    $fallbackWhId = defaultWarehouseIdForUser($userId);
    include __DIR__ . '/../../../src/header.php';
    ?>
    <div class="pm-th max-w-2xl mx-auto py-8">
        <section class="fl-box" style="border-radius: 20px;">
            <div class="fl-box-body text-center space-y-4" style="padding: 40px 24px;">
                <div class="fl-tile fl-tone-bad mx-auto" style="width: 56px; height: 56px; font-size: 22px;">
                    <i class="fa-solid fa-lock" aria-hidden="true"></i>
                </div>
                <div class="space-y-1.5">
                    <h1 class="text-lg font-bold fl-t-strong">ไม่มีสิทธิ์เข้าถึงพื้นที่คลังวัสดุนี้</h1>
                    <p class="text-sm fl-t-sub max-w-md mx-auto">
                        คุณไม่ได้รับมอบสิทธิ์ในการเข้าถึงคลังวัสดุที่ระบุ หรือไม่พบคลังวัสดุที่เปิดใช้งานอยู่ในระบบ
                        กรุณาติดต่อผู้ดูแลระบบหรือหัวหน้าพัสดุเพื่อตรวจสอบสิทธิ์ประจำคลัง
                    </p>
                </div>
                <div class="flex flex-wrap items-center justify-center gap-2 pt-2">
                    <?php if ($canAccessHub): ?>
                        <a href="<?php echo whPageEsc(publicUrl('pm/inventory/index.php')); ?>" class="cc-btn cc-btn-primary">
                            <i class="fa-solid fa-layer-group"></i> กลับศูนย์บัญชาการคลังวัสดุ
                        </a>
                    <?php elseif ($fallbackWhId > 0 && canOnWarehouse('inventory.material.view', $fallbackWhId, $userId)): ?>
                        <a href="<?php echo whPageEsc(publicUrl('pm/inventory/warehouse.php?id=' . $fallbackWhId)); ?>" class="cc-btn cc-btn-primary">
                            <i class="fa-solid fa-warehouse"></i> ไปยังคลังวัสดุของฉัน
                        </a>
                    <?php endif; ?>
                    <a href="<?php echo whPageEsc(publicUrl('pm/index.php')); ?>" class="cc-btn cc-btn-ghost">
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

// 3) Lock active warehouse context in session
setActiveWarehouse($whId);
$pageTitle = (string)$warehouse['name_th'] . ' — คลังวัสดุ';

// 4) POST Handler: Inline Lot QC (ISO 15189) scoped strictly to $whId
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'lot_qc') {
    $redirectUrl = publicUrl('pm/inventory/warehouse.php?id=' . $whId . '&tab=expiry');

    if (!verifyCsrfToken()) {
        $_SESSION['inv_wh_err'] = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
        header('Location: ' . $redirectUrl);
        exit;
    }

    $lotId    = (int)($_POST['lot_id'] ?? 0);
    $decision = trim((string)($_POST['decision'] ?? ''));
    $qcNote   = trim((string)($_POST['qc_note'] ?? ''));

    try {
        if (!canOnWarehouse('inventory.receipt.create|inventory.material.manage', $whId, $userId)) {
            throw new RuntimeException('คุณไม่มีสิทธิ์บันทึกผลตรวจ QC สำหรับคลังวัสดุนี้');
        }
        $lot = $lotId > 0 ? lotGet($lotId) : null;
        if ($lot === null || (int)($lot['warehouse_id'] ?? 0) !== $whId) {
            throw new InvalidArgumentException('ไม่พบข้อมูลล็อตวัสดุในคลังนี้');
        }
        releaseLotQc($lotId, $decision, $qcNote !== '' ? $qcNote : null, $userId);
        $labelMap = [
            'pass'       => 'ปลดล็อกล็อตผ่าน QC พร้อมเบิกจ่ายเรียบร้อยแล้ว',
            'hold'       => 'สั่งระงับการใช้ล็อตชั่วคราว (Hold) เรียบร้อยแล้ว',
            'recall'     => 'บันทึกเรียกคืนล็อต (Recalled) เรียบร้อยแล้ว',
            'quarantine' => 'ย้ายล็อตเข้าสถานะกักกันรอตรวจ QC เรียบร้อยแล้ว',
        ];
        $_SESSION['inv_wh_ok'] = $labelMap[$decision] ?? 'บันทึกสถานะ QC ของล็อตเรียบร้อยแล้ว';
    } catch (PDOException $e) {
        error_log('pm/inventory/warehouse.php (lot_qc): ' . $e->getMessage());
        $_SESSION['inv_wh_err'] = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
    } catch (InvalidArgumentException | RuntimeException $e) {
        $_SESSION['inv_wh_err'] = $e->getMessage();
    } catch (Throwable $e) {
        error_log('pm/inventory/warehouse.php (lot_qc): ' . $e->getMessage());
        $_SESSION['inv_wh_err'] = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
    }

    header('Location: ' . $redirectUrl);
    exit;
}

$flashOk  = $_SESSION['inv_wh_ok'] ?? null;
$flashErr = $_SESSION['inv_wh_err'] ?? null;
unset($_SESSION['inv_wh_ok'], $_SESSION['inv_wh_err']);

// 5) Compute user RBAC badges for THIS warehouse
$isGlobalAccess = hasGlobalWarehouseAccess($userId);
$userGrants     = userWarehouseGrants($userId);
$whGrant        = $userGrants[$whId] ?? null;

$canViewMat   = canOnWarehouse('inventory.material.view', $whId, $userId);
$canReceive   = canOnWarehouse('inventory.receipt.create', $whId, $userId);
$canIssue     = canOnWarehouse('inventory.requisition.issue', $whId, $userId);
$canApprove   = canOnWarehouse('inventory.requisition.approve', $whId, $userId);
$canTransfer  = canOnWarehouse('inventory.requisition.issue|inventory.requisition.create', $whId, $userId);
$canManage    = canOnWarehouse('inventory.material.manage', $whId, $userId);
$canClosePer  = canOnWarehouse('inventory.period.close', $whId, $userId);
$canQcLot     = canOnWarehouse('inventory.receipt.create|inventory.material.manage', $whId, $userId);
$canAutoPr    = can('procurement.request.create') || $canManage;

if ($isGlobalAccess) {
    $rbacRoleLabel = 'ดูแลทุกคลัง (Global)';
    $rbacRoleTone  = 'fl-tone-brand';
    $rbacRoleIcon  = 'fa-solid fa-crown';
} else {
    $level = (string)($whGrant['access_level'] ?? 'viewer');
    $levelMeta = [
        'manager'  => ['label' => 'ผู้จัดการคลัง (Manager)',       'tone' => 'fl-tone-brand',   'icon' => 'fa-solid fa-user-shield'],
        'approver' => ['label' => 'ผู้อนุมัติประจำคลัง (Approver)', 'tone' => 'fl-tone-info',    'icon' => 'fa-solid fa-stamp'],
        'operator' => ['label' => 'เจ้าหน้าที่คลัง (Operator)',     'tone' => 'fl-tone-ok',      'icon' => 'fa-solid fa-user-gear'],
        'viewer'   => ['label' => 'ผู้ดูข้อมูลคลัง (Viewer)',       'tone' => 'fl-tone-neutral', 'icon' => 'fa-solid fa-eye'],
    ];
    $m = $levelMeta[$level] ?? $levelMeta['viewer'];
    $rbacRoleLabel = $m['label'];
    $rbacRoleTone  = $m['tone'];
    $rbacRoleIcon  = $m['icon'];
}

$activePermBadges = [];
if ($canReceive)  $activePermBadges[] = ['label' => 'รับเข้า',   'icon' => 'fa-solid fa-truck-ramp-box'];
if ($canIssue)    $activePermBadges[] = ['label' => 'จ่ายออก',   'icon' => 'fa-solid fa-dolly'];
if ($canApprove)  $activePermBadges[] = ['label' => 'อนุมัติ',   'icon' => 'fa-solid fa-stamp'];
if ($canManage)   $activePermBadges[] = ['label' => 'ตรวจนับ',   'icon' => 'fa-solid fa-clipboard-check'];
if ($canClosePer) $activePermBadges[] = ['label' => 'ปิดงวด',    'icon' => 'fa-solid fa-lock'];

$allowedWarehouses = userAllowedWarehouses($userId, 'inventory.material.view');

// 6) Load warehouse-scoped KPIs and action queues
$totals = [
    'sku_count'            => 0,
    'low_stock_count'      => 0,
    'stock_value'          => '0.00',
    'expiring_critical'    => 0,
    'expiring_warn'        => 0,
    'expired_count'        => 0,
    'quarantine_count'     => 0,
    'pending_req_approve'  => 0,
    'pending_req_issue'    => 0,
    'draft_receipt_count'  => 0,
    'pending_transfer_in'  => 0,
    'pending_transfer_out' => 0,
];
$queues = [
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
    $hubMetrics          = warehouseHubMetrics($whId);
    $totals              = $hubMetrics['totals'] ?? $totals;
    $queues              = warehouseActionQueues($whId, 15);
    $unpulledInspections = unpulledInspectionsForReceiving($whId);
    $viewingFyId         = viewingFiscalYearId();
    foreach (listFiscalYears() as $fy) {
        if ((int)$fy['id'] === $viewingFyId) {
            $viewingFy = $fy;
            break;
        }
    }
} catch (Throwable $e) {
    error_log('pm/inventory/warehouse.php: ' . $e->getMessage());
    $loadError = 'ไม่สามารถโหลดข้อมูลสรุปประจำคลังได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
}

$expiryTotalAlert = (int)$totals['expired_count'] + (int)$totals['expiring_critical'] + (int)$totals['expiring_warn'] + (int)$totals['quarantine_count'];
$pendingTaskCount = (int)$totals['pending_req_approve'] + (int)$totals['pending_req_issue'] + (int)$totals['draft_receipt_count'] + count($unpulledInspections);

$initialTab = isset($_GET['tab']) ? (string)$_GET['tab'] : '';
if (!in_array($initialTab, ['tasks', 'low', 'expiry', 'recent'], true)) {
    $initialTab = $pendingTaskCount > 0 ? 'tasks' : ($expiryTotalAlert > 0 ? 'expiry' : ((int)$totals['low_stock_count'] > 0 ? 'low' : 'recent'));
}

$stockValueFloat = (float)$totals['stock_value'];
$stockValueFull  = number_format($stockValueFloat, 2);
$stockValueHero  = whPageCompactBaht($stockValueFloat);

$rawIcon = trim((string)($warehouse['icon'] ?? 'fa-solid fa-warehouse'));
if (strpos($rawIcon, 'fa-') === false) {
    $rawIcon = 'fa-solid fa-warehouse';
} elseif (strpos($rawIcon, 'fa-solid') === false && strpos($rawIcon, 'fa-regular') === false && strpos($rawIcon, 'fa-brands') === false) {
    $rawIcon = 'fa-solid ' . $rawIcon;
}
$toneCls = whToneClass($warehouse['theme_tone'] ?? 'brand');

include __DIR__ . '/../../../src/header.php';
?>
<style>
.wh-ws-bento {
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
.wh-ne-arrow {
    display: inline-block;
    transform: rotate(-45deg);
    font-size: 11px;
    transition: transform 0.18s ease;
}
.wh-pill-select,
.wh-pill-link {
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
.wh-pill-select {
    padding: 0 28px 0 13px;
    cursor: pointer;
    outline: none;
}
.wh-pill-link {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 0 13px;
    text-decoration: none;
    white-space: nowrap;
}
.wh-pill-select:hover,
.wh-pill-select:focus,
.wh-pill-link:hover {
    border-color: color-mix(in srgb, var(--from) 48%, var(--border));
    background: color-mix(in srgb, var(--from) 10%, var(--surface));
}
.wh-kpi-strip {
    display: grid;
    grid-template-columns: 1fr;
}
@media (min-width: 600px) {
    .wh-kpi-strip { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (min-width: 1120px) {
    .wh-kpi-strip { grid-template-columns: repeat(4, minmax(0, 1fr)); }
}
.wh-kpi-cell {
    position: relative;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: 22px;
    min-height: 142px;
    padding: 20px 22px;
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
.wh-kpi-cell:last-child { border-bottom: 0; }
@media (min-width: 600px) and (max-width: 1119px) {
    .wh-kpi-cell:nth-child(odd) { border-right: 1px solid var(--fl-border); }
    .wh-kpi-cell:nth-child(n+3) { border-bottom: 0; }
}
@media (min-width: 1120px) {
    .wh-kpi-cell {
        border-bottom: 0;
        border-right: 1px solid var(--fl-border);
    }
    .wh-kpi-cell:last-child { border-right: 0; }
}
.wh-kpi-cell:hover:not(.is-hero) {
    background: color-mix(in srgb, var(--fl-sunken) 46%, var(--fl-surface));
}
.wh-kpi-cell:hover .wh-ne-arrow {
    transform: rotate(-45deg) translate(1.5px, -1.5px);
}
.wh-kpi-cell.is-hero {
    background:
        radial-gradient(125% 115% at 96% 100%, color-mix(in srgb, var(--fl-accent) 26%, transparent) 0%, color-mix(in srgb, var(--fl-accent-2) 12%, transparent) 48%, transparent 80%),
        linear-gradient(145deg, var(--fl-surface) 14%, color-mix(in srgb, var(--t-brand) 78%, var(--fl-surface)) 100%);
}
.dark .wh-kpi-cell.is-hero {
    background:
        radial-gradient(130% 120% at 96% 100%, color-mix(in srgb, var(--fl-accent) 46%, transparent) 0%, color-mix(in srgb, var(--fl-accent-2) 22%, transparent) 50%, transparent 82%),
        linear-gradient(148deg, var(--fl-surface) 10%, color-mix(in srgb, var(--fl-accent) 25%, var(--fl-surface)) 100%);
}
.wh-kpi-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}
.wh-kpi-title {
    font-size: 13px;
    font-weight: 500;
    color: var(--fl-text-body);
}
.wh-kpi-cell.is-hero .wh-kpi-title {
    color: var(--fl-text);
    font-weight: 600;
}
.wh-arrow-circle {
    width: 32px;
    height: 32px;
    border-radius: 999px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    border: 1px solid var(--fl-border);
    background: color-mix(in srgb, var(--fl-sunken) 52%, var(--fl-surface));
    color: var(--fl-text);
}
.wh-arrow-circle.is-solid {
    background: var(--fl-text);
    border-color: var(--fl-text);
    color: var(--fl-surface);
}
.wh-kpi-metric {
    display: flex;
    align-items: baseline;
    flex-wrap: wrap;
    gap: 6px 10px;
}
.wh-kpi-num {
    font-size: clamp(28px, 2.5vw, 38px);
    font-weight: 600;
    line-height: 1;
    letter-spacing: -0.03em;
    color: var(--fl-text);
}
.wh-kpi-sub {
    font-size: 12px;
    font-weight: 500;
    color: var(--fl-text-sub);
}
.wh-banner-card {
    border-radius: 20px;
    border: 1px solid var(--border);
    background:
        radial-gradient(90% 130% at 100% 0%, color-mix(in srgb, var(--from) 10%, transparent) 0%, transparent 62%),
        var(--surface);
    box-shadow: var(--shadow-card);
    overflow: hidden;
}
.dark .wh-banner-card {
    background:
        radial-gradient(90% 130% at 100% 0%, color-mix(in srgb, var(--from) 22%, transparent) 0%, transparent 64%),
        var(--surface);
}
.wh-banner-inner {
    padding: 20px 24px;
    display: flex;
    flex-direction: column;
    gap: 16px;
}
@media (max-width: 480px) {
    .wh-banner-inner { padding: 16px; }
}
@media (min-width: 1024px) {
    .wh-banner-inner {
        flex-direction: row;
        align-items: flex-start;
        justify-content: space-between;
        gap: 24px;
    }
}
.wh-banner-rbac {
    display: flex;
    flex-direction: column;
    gap: 8px;
    flex-shrink: 0;
    padding-top: 12px;
    border-top: 1px solid var(--border);
}
.wh-banner-rbac-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
}
@media (min-width: 1024px) {
    .wh-banner-rbac {
        align-items: flex-end;
        text-align: right;
        padding-top: 0;
        border-top: 0;
    }
    .wh-banner-rbac-row {
        justify-content: flex-end;
    }
}
.wh-action-grid {
    display: grid;
    grid-template-columns: 1fr;
    gap: 10px;
}
@media (min-width: 640px) {
    .wh-action-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (min-width: 1024px) {
    .wh-action-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}
.wh-action-card {
    display: flex;
    align-items: center;
    gap: 11px;
    padding: 12px 14px;
    border-radius: 15px;
    border: 1px solid var(--border);
    background: var(--surface);
    color: var(--ink-strong);
    text-decoration: none;
    transition: border-color 0.16s ease, background-color 0.16s ease;
    min-width: 0;
}
.wh-action-card:hover {
    border-color: color-mix(in srgb, var(--from) 48%, var(--border));
    background: color-mix(in srgb, var(--sunken) 50%, var(--surface));
}
.wh-action-card:hover .wh-ne-arrow {
    transform: rotate(-45deg) translate(1.5px, -1.5px);
}
.wh-action-icon {
    width: 36px;
    height: 36px;
    border-radius: 10px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    background: color-mix(in srgb, var(--from) 13%, var(--sunken));
    border: 1px solid color-mix(in srgb, var(--from) 22%, var(--border));
    color: var(--heading, var(--from));
    font-size: 13px;
}
</style>

<div class="pm-th space-y-6 max-w-7xl mx-auto">
    <!-- ============= TOP BAR: Breadcrumb + Warehouse Switcher + Hub Back Link ============= -->
    <div class="flex flex-wrap items-center justify-between gap-2.5">
        <div class="flex flex-wrap items-center gap-2 min-w-0">
            <?php
            $crumbs = [
                ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index.php')],
            ];
            if ($canAccessHub) {
                $crumbs[] = ['label' => 'คลังวัสดุ', 'href' => publicUrl('pm/inventory/index.php')];
            }
            $crumbs[] = ['label' => (string)$warehouse['name_th']];
            echo renderBreadcrumb($crumbs);
            ?>
            <?php if ($viewingFy !== null): ?>
                <span class="fl-status fl-tone-brand pm-num">ปีงบ <?php echo whPageEsc((string)$viewingFy['year_be']); ?></span>
            <?php endif; ?>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <?php if ($canAccessHub): ?>
                <a href="<?php echo whPageEsc(publicUrl('pm/inventory/index.php')); ?>" class="wh-pill-link" title="กลับไปยังศูนย์บัญชาการคลังวัสดุรวม">
                    <i class="fa-solid fa-arrow-left text-[11px]"></i>
                    <span>ศูนย์บัญชาการคลัง</span>
                </a>
            <?php endif; ?>

            <?php if (count($allowedWarehouses) > 1): ?>
                <form method="GET" action="<?php echo whPageEsc(publicUrl('pm/inventory/warehouse.php')); ?>" class="flex items-center">
                    <label for="wsWhPicker" class="sr-only">สลับไปยังคลังวัสดุอื่น</label>
                    <select id="wsWhPicker" name="id" onchange="this.form.submit()" class="wh-pill-select">
                        <?php foreach ($allowedWarehouses as $aw): ?>
                            <option value="<?php echo (int)$aw['id']; ?>" <?php echo ((int)$aw['id'] === $whId) ? 'selected' : ''; ?>>
                                <?php echo whPageEsc($aw['code'] . ' — ' . $aw['name_th']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            <?php endif; ?>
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

    <!-- ============= A) HEADER BANNER: Warehouse Identity, Rules & User RBAC Badges ============= -->
    <?php
    $whRuleBadges = [];
    if ((int)($warehouse['require_lot_no'] ?? 0) === 1) {
        $whRuleBadges[] = ['tone' => 'fl-tone-info', 'icon' => 'fa-solid fa-barcode', 'label' => 'บังคับเลขล็อต'];
    }
    if ((int)($warehouse['require_expiry_date'] ?? 0) === 1) {
        $whRuleBadges[] = ['tone' => 'fl-tone-warn', 'icon' => 'fa-solid fa-calendar-check', 'label' => 'บังคับวันหมดอายุ FEFO'];
    }
    if ((int)($warehouse['default_quarantine_on_receive'] ?? 0) === 1) {
        $whRuleBadges[] = ['tone' => 'fl-tone-bad', 'icon' => 'fa-solid fa-flask-vial', 'label' => 'กักกันรอ Lot QC (ISO 15189)'];
    }
    if ((int)($warehouse['block_expired_issue'] ?? 0) === 1) {
        $whRuleBadges[] = ['tone' => 'fl-tone-ok', 'icon' => 'fa-solid fa-shield-halved', 'label' => 'บล็อกจ่ายของหมดอายุ'];
    }
    ?>
    <section class="wh-banner-card">
        <div class="wh-banner-inner">
            <div class="flex items-start gap-4 min-w-0">
                <div class="fl-tile <?php echo whPageEsc($toneCls); ?>" style="width: 52px; height: 52px; font-size: 20px; flex-shrink: 0;">
                    <i class="<?php echo whPageEsc($rawIcon); ?>" aria-hidden="true"></i>
                </div>
                <div class="min-w-0 space-y-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <h1 class="text-xl font-bold fl-t-strong m-0"><?php echo whPageEsc($warehouse['name_th']); ?></h1>
                        <span class="fl-status <?php echo whPageEsc($toneCls); ?> pm-num"><?php echo whPageEsc($warehouse['code']); ?></span>
                        <span class="fl-status fl-tone-neutral"><?php echo whPageEsc(whKindLabel($warehouse['warehouse_kind'] ?? 'main')); ?></span>
                        <span class="fl-status fl-tone-info"><?php echo whPageEsc(whProfileLabel($warehouse['profile_type'] ?? 'general')); ?></span>
                    </div>

                    <?php if (!empty($warehouse['department_name']) || !empty($warehouse['parent_warehouse_name'])): ?>
                    <p class="text-xs fl-t-sub m-0">
                        <?php if (!empty($warehouse['department_name'])): ?>
                            <i class="fa-solid fa-building mr-1"></i>หน่วยงานดูแล: <strong class="fl-t"><?php echo whPageEsc($warehouse['department_name']); ?></strong>
                        <?php endif; ?>
                        <?php if (!empty($warehouse['parent_warehouse_name'])): ?>
                            <?php if (!empty($warehouse['department_name'])): ?> · <?php endif; ?>
                            <i class="fa-solid fa-diagram-project mr-1"></i>คลังแม่: <strong class="fl-t"><?php echo whPageEsc($warehouse['parent_warehouse_name']); ?></strong>
                        <?php endif; ?>
                    </p>
                    <?php endif; ?>

                    <div class="flex flex-wrap items-center gap-1.5">
                        <?php if (!empty($whRuleBadges)): ?>
                            <?php foreach ($whRuleBadges as $rb): ?>
                                <span class="fl-status <?php echo whPageEsc($rb['tone']); ?>">
                                    <i class="<?php echo whPageEsc($rb['icon']); ?>"></i> <?php echo whPageEsc($rb['label']); ?>
                                </span>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <span class="fl-status fl-tone-neutral">
                                <i class="fa-solid fa-sliders"></i> เกณฑ์มาตรฐานทั่วไป
                            </span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Logged-in User's RBAC Badges for THIS Warehouse -->
            <div class="wh-banner-rbac">
                <div class="wh-banner-rbac-row">
                    <span class="text-xs fl-t-sub">สิทธิ์ของคุณในคลังนี้:</span>
                    <span class="fl-status <?php echo whPageEsc($rbacRoleTone); ?>">
                        <i class="<?php echo whPageEsc($rbacRoleIcon); ?>"></i>
                        <?php echo whPageEsc($rbacRoleLabel); ?>
                    </span>
                </div>
                <div class="wh-banner-rbac-row">
                    <?php if (!empty($activePermBadges)): ?>
                        <?php foreach ($activePermBadges as $pb): ?>
                            <span class="fl-status fl-tone-ok" style="font-size: 11px;">
                                <i class="<?php echo whPageEsc($pb['icon']); ?>"></i>
                                <?php echo whPageEsc($pb['label']); ?>
                            </span>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <span class="fl-status fl-tone-neutral" style="font-size: 11px;">
                            <i class="fa-solid fa-eye"></i> อ่านข้อมูลอย่างเดียว
                        </span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </section>

    <!-- ============= B) QUICK ACTION BAR (Gated Strictly by canOnWarehouse) ============= -->
    <section aria-label="เมนูปฏิบัติการประจำคลังวัสดุ">
        <div class="wh-action-grid">
            <?php if ($canViewMat): ?>
            <a href="<?php echo whPageEsc(publicUrl('pm/inventory/materials.php?wh=' . $whId)); ?>" class="wh-action-card">
                <span class="wh-action-icon"><i class="fa-solid fa-boxes-stacked"></i></span>
                <div class="flex-1 min-w-0">
                    <p class="text-xs font-semibold fl-t-strong truncate">ทะเบียนวัสดุ</p>
                    <p class="text-[11px] fl-t-sub truncate">สต็อก &amp; ล็อตในคลังนี้</p>
                </div>
                <i class="fa-solid fa-arrow-right wh-ne-arrow fl-t-sub" aria-hidden="true"></i>
            </a>
            <?php endif; ?>

            <?php if ($canReceive): ?>
            <a href="<?php echo whPageEsc(publicUrl('pm/inventory/receive.php?wh=' . $whId)); ?>" class="wh-action-card">
                <span class="wh-action-icon"><i class="fa-solid fa-truck-ramp-box"></i></span>
                <div class="flex-1 min-w-0">
                    <p class="text-xs font-semibold fl-t-strong truncate">รับเข้าคลัง</p>
                    <p class="text-[11px] fl-t-sub truncate">รับพัสดุ/ล็อตใหม่เข้าคลัง</p>
                </div>
                <i class="fa-solid fa-arrow-right wh-ne-arrow fl-t-sub" aria-hidden="true"></i>
            </a>
            <?php endif; ?>

            <?php if ($canIssue): ?>
            <a href="<?php echo whPageEsc(publicUrl('pm/inventory/requisition_issue.php?wh=' . $whId)); ?>" class="wh-action-card">
                <span class="wh-action-icon"><i class="fa-solid fa-dolly"></i></span>
                <div class="flex-1 min-w-0">
                    <p class="text-xs font-semibold fl-t-strong truncate">จ่ายของตามใบเบิก</p>
                    <p class="text-[11px] fl-t-sub truncate">ตัดจ่ายตามลำดับ FEFO</p>
                </div>
                <i class="fa-solid fa-arrow-right wh-ne-arrow fl-t-sub" aria-hidden="true"></i>
            </a>
            <?php endif; ?>

            <?php if ($canTransfer): ?>
            <a href="<?php echo whPageEsc(publicUrl('pm/inventory/transfer.php?wh=' . $whId)); ?>" class="wh-action-card">
                <span class="wh-action-icon"><i class="fa-solid fa-right-left"></i></span>
                <div class="flex-1 min-w-0">
                    <p class="text-xs font-semibold fl-t-strong truncate">โอนวัสดุ</p>
                    <p class="text-[11px] fl-t-sub truncate">โอนย้ายระหว่างคลัง/รพ.สต.</p>
                </div>
                <i class="fa-solid fa-arrow-right wh-ne-arrow fl-t-sub" aria-hidden="true"></i>
            </a>
            <?php endif; ?>

            <?php if ($canReceive): ?>
            <a href="<?php echo whPageEsc(publicUrl('pm/inventory/return.php?wh=' . $whId)); ?>" class="wh-action-card">
                <span class="wh-action-icon"><i class="fa-solid fa-rotate-left"></i></span>
                <div class="flex-1 min-w-0">
                    <p class="text-xs font-semibold fl-t-strong truncate">คืนวัสดุ</p>
                    <p class="text-[11px] fl-t-sub truncate">รับคืนเข้าคลัง / ยืม-คืน CUP</p>
                </div>
                <i class="fa-solid fa-arrow-right wh-ne-arrow fl-t-sub" aria-hidden="true"></i>
            </a>
            <?php endif; ?>

            <?php if ($canManage): ?>
            <a href="<?php echo whPageEsc(publicUrl('pm/inventory/count.php?wh=' . $whId)); ?>" class="wh-action-card">
                <span class="wh-action-icon"><i class="fa-solid fa-clipboard-check"></i></span>
                <div class="flex-1 min-w-0">
                    <p class="text-xs font-semibold fl-t-strong truncate">ตรวจนับสต็อก</p>
                    <p class="text-[11px] fl-t-sub truncate">Blind Count &amp; ปรับยอด</p>
                </div>
                <i class="fa-solid fa-arrow-right wh-ne-arrow fl-t-sub" aria-hidden="true"></i>
            </a>
            <?php endif; ?>

            <?php if ($canViewMat): ?>
            <a href="<?php echo whPageEsc(publicUrl('pm/inventory/ledger.php?wh=' . $whId)); ?>" class="wh-action-card">
                <span class="wh-action-icon"><i class="fa-solid fa-book"></i></span>
                <div class="flex-1 min-w-0">
                    <p class="text-xs font-semibold fl-t-strong truncate">บัญชีวัสดุ</p>
                    <p class="text-[11px] fl-t-sub truncate">สมุดคุมรับ-จ่าย &amp; ปิดงวด</p>
                </div>
                <i class="fa-solid fa-arrow-right wh-ne-arrow fl-t-sub" aria-hidden="true"></i>
            </a>
            <?php endif; ?>

            <?php if ($canManage): ?>
            <a href="<?php echo whPageEsc(publicUrl('pm/inventory/disposal.php?wh=' . $whId)); ?>" class="wh-action-card">
                <span class="wh-action-icon"><i class="fa-solid fa-trash-can-arrow-up"></i></span>
                <div class="flex-1 min-w-0">
                    <p class="text-xs font-semibold fl-t-strong truncate">ตัดจำหน่าย</p>
                    <p class="text-[11px] fl-t-sub truncate">Auto-PR (จจ.) &amp; ตัดจำหน่าย (จว.)</p>
                </div>
                <i class="fa-solid fa-arrow-right wh-ne-arrow fl-t-sub" aria-hidden="true"></i>
            </a>
            <?php endif; ?>

            <?php if ($canManage): ?>
            <a href="<?php echo whPageEsc(publicUrl('pm/inventory/warehouses.php?manage_wh=' . $whId)); ?>" class="wh-action-card">
                <span class="wh-action-icon"><i class="fa-solid fa-sliders"></i></span>
                <div class="flex-1 min-w-0">
                    <p class="text-xs font-semibold fl-t-strong truncate">ตั้งค่าคลังนี้</p>
                    <p class="text-[11px] fl-t-sub truncate">กติกาคลัง &amp; สิทธิ์เจ้าหน้าที่</p>
                </div>
                <i class="fa-solid fa-arrow-right wh-ne-arrow fl-t-sub" aria-hidden="true"></i>
            </a>
            <?php endif; ?>
        </div>
    </section>

    <!-- ============= C) KPI CARDS SCOPED TO THIS WAREHOUSE ============= -->
    <section class="wh-ws-bento" aria-label="ตัวชี้วัดหลักประจำคลังวัสดุ">
        <div class="wh-kpi-strip">
            <a href="<?php echo whPageEsc(publicUrl('pm/inventory/materials.php?wh=' . $whId)); ?>" class="wh-kpi-cell is-hero" title="มูลค่าคงคลังตามล็อตจริง <?php echo whPageEsc($stockValueFull); ?> บาท">
                <div class="wh-kpi-top">
                    <span class="wh-kpi-title">มูลค่าคงคลังตามล็อตจริง</span>
                    <span class="wh-arrow-circle is-solid" aria-hidden="true">
                        <i class="fa-solid fa-arrow-right wh-ne-arrow"></i>
                    </span>
                </div>
                <div class="wh-kpi-metric">
                    <strong class="wh-kpi-num pm-num"><?php echo whPageEsc($stockValueHero); ?></strong>
                    <span class="wh-kpi-sub pm-num">บาท · <?php echo number_format((int)$totals['sku_count']); ?> รายการ</span>
                </div>
            </a>

            <a href="<?php echo whPageEsc(publicUrl('pm/inventory/materials.php?wh=' . $whId . '&low_stock=1')); ?>" class="wh-kpi-cell">
                <div class="wh-kpi-top">
                    <span class="wh-kpi-title">ต่ำกว่าจุดสั่งซื้อ (Min)</span>
                    <span class="wh-arrow-circle" aria-hidden="true">
                        <i class="fa-solid fa-arrow-right wh-ne-arrow"></i>
                    </span>
                </div>
                <div class="wh-kpi-metric">
                    <strong class="wh-kpi-num pm-num"><?php echo number_format((int)$totals['low_stock_count']); ?></strong>
                    <span class="wh-kpi-sub pm-num">
                        <?php echo (int)$totals['low_stock_count'] > 0 ? 'รายการต้องเติมสต็อก' : 'สต็อกอยู่ในเกณฑ์ปกติ'; ?>
                    </span>
                </div>
            </a>

            <button type="button" onclick="whSwitchTab('expiry', true)" class="wh-kpi-cell">
                <div class="wh-kpi-top">
                    <span class="wh-kpi-title">ใกล้หมดอายุ FEFO / รอ QC</span>
                    <span class="wh-arrow-circle" aria-hidden="true">
                        <i class="fa-solid fa-arrow-right wh-ne-arrow"></i>
                    </span>
                </div>
                <div class="wh-kpi-metric">
                    <strong class="wh-kpi-num pm-num"><?php echo number_format($expiryTotalAlert); ?></strong>
                    <span class="wh-kpi-sub pm-num">
                        หมดอายุ <?php echo (int)$totals['expired_count']; ?> · วิกฤต <?php echo (int)$totals['expiring_critical']; ?> · QC <?php echo (int)$totals['quarantine_count']; ?>
                    </span>
                </div>
            </button>

            <button type="button" onclick="whSwitchTab('tasks', true)" class="wh-kpi-cell">
                <div class="wh-kpi-top">
                    <span class="wh-kpi-title">คิวงานรอดำเนินการในคลัง</span>
                    <span class="wh-arrow-circle" aria-hidden="true">
                        <i class="fa-solid fa-arrow-right wh-ne-arrow"></i>
                    </span>
                </div>
                <div class="wh-kpi-metric">
                    <strong class="wh-kpi-num pm-num"><?php echo number_format($pendingTaskCount); ?></strong>
                    <span class="wh-kpi-sub pm-num">
                        อนุมัติ <?php echo (int)$totals['pending_req_approve']; ?> · จ่าย <?php echo (int)$totals['pending_req_issue']; ?> · รอรับ <?php echo (int)($totals['draft_receipt_count'] + count($unpulledInspections)); ?>
                    </span>
                </div>
            </button>
        </div>
    </section>

    <!-- ============= D) ACTION QUEUES SCOPED TO THIS WAREHOUSE ============= -->
    <section class="fl-box" id="whQueuesSection" style="border-radius: 20px; overflow: hidden;">
        <div class="fl-box-head">
            <div class="fl-tabs" style="margin-bottom: 0;" role="tablist">
                <button type="button" class="wh-tab-btn <?php echo $initialTab === 'tasks' ? 'fl-on' : ''; ?>" data-tab="tasks" onclick="whSwitchTab('tasks', false)">
                    <i class="fa-solid fa-inbox"></i>
                    คิวงานรอดำเนินการ (<span class="pm-num"><?php echo number_format($pendingTaskCount); ?></span>)
                </button>
                <button type="button" class="wh-tab-btn <?php echo $initialTab === 'low' ? 'fl-on' : ''; ?>" data-tab="low" onclick="whSwitchTab('low', false)">
                    <i class="fa-solid fa-triangle-exclamation"></i>
                    วัสดุใกล้หมด (<span class="pm-num"><?php echo number_format((int)$totals['low_stock_count']); ?></span>)
                </button>
                <button type="button" class="wh-tab-btn <?php echo $initialTab === 'expiry' ? 'fl-on' : ''; ?>" data-tab="expiry" onclick="whSwitchTab('expiry', false)">
                    <i class="fa-solid fa-flask-vial"></i>
                    ใกล้หมดอายุ &amp; กักกันรอ QC (<span class="pm-num"><?php echo number_format($expiryTotalAlert); ?></span>)
                </button>
                <button type="button" class="wh-tab-btn <?php echo $initialTab === 'recent' ? 'fl-on' : ''; ?>" data-tab="recent" onclick="whSwitchTab('recent', false)">
                    <i class="fa-solid fa-clock-rotate-left"></i>
                    ความเคลื่อนไหวล่าสุด (<span class="pm-num"><?php echo count($queues['recent_receipts']); ?></span>)
                </button>
            </div>
        </div>

        <!-- TAB 1: คิวงานรอดำเนินการ -->
        <div id="whTab-tasks" class="wh-tab-panel <?php echo $initialTab === 'tasks' ? '' : 'hidden'; ?>">
            <?php if (empty($unpulledInspections) && empty($queues['draft_receipts']) && empty($queues['pending_requisitions'])): ?>
                <div class="fl-empty">
                    <i class="fa-solid fa-circle-check"></i>
                    <b>ไม่มีงานค้างในคลังนี้</b>
                    <p>ใบตรวจรับ ใบร่างรับเข้า และใบเบิกวัสดุของคลังนี้ได้รับการดำเนินการครบถ้วนแล้ว</p>
                </div>
            <?php else: ?>
                <div class="fl-box-body space-y-6">
                    <?php if (!empty($unpulledInspections)): ?>
                    <div>
                        <h3 class="text-sm font-bold fl-t-strong mb-2 flex items-center gap-2">
                            <i class="fa-solid fa-file-import fl-t-brand"></i>
                            ใบตรวจรับพัสดุที่รอรับเข้าคลังนี้ (<?php echo count($unpulledInspections); ?>)
                        </h3>
                        <div class="fl-table-wrap rounded-xl border fl-bd">
                            <table class="fl-table min-w-[640px]">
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
                                            <?php echo whPageEsc($ui['doc_no'] ?: ('ใบตรวจรับ #' . (int)$ui['id'])); ?>
                                            <?php if (!empty($ui['contract_doc_no'])): ?>
                                                <span class="text-xs fl-t-sub block">สัญญา: <?php echo whPageEsc($ui['contract_doc_no']); ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?php echo whPageEsc(thaiDate($ui['inspection_date'], false)); ?></td>
                                        <td><?php echo whPageEsc($ui['vendor_name'] ?? '-'); ?></td>
                                        <td class="pm-num-r font-semibold"><?php echo (int)$ui['material_item_count']; ?> รายการ</td>
                                        <td class="text-right">
                                            <?php if ($canReceive): ?>
                                            <a href="<?php echo whPageEsc(publicUrl('pm/inventory/receive.php?inspection_id=' . (int)$ui['id'] . '&wh=' . $whId)); ?>" class="cc-btn cc-btn-primary cc-btn-sm">
                                                <i class="fa-solid fa-download"></i> ดึงเข้าใบรับคลัง
                                            </a>
                                            <?php else: ?>
                                            <span class="text-xs fl-t-sub">ไม่มีสิทธิ์รับเข้า</span>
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
                        <h3 class="text-sm font-bold fl-t-strong mb-2 flex items-center gap-2">
                            <i class="fa-solid fa-file-pen" style="color: var(--warn-soft-ink);"></i>
                            ร่างใบรับเข้าคลังที่บันทึกค้างไว้ (<?php echo count($queues['draft_receipts']); ?>)
                        </h3>
                        <div class="fl-table-wrap rounded-xl border fl-bd">
                            <table class="fl-table min-w-[640px]">
                                <thead>
                                    <tr>
                                        <th>รหัสร่าง</th>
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
                                        <td><?php echo whPageEsc(thaiDate($dr['receipt_date'], false)); ?></td>
                                        <td><?php echo whPageEsc($dr['vendor_name'] ?? ($dr['source'] ?? '-')); ?></td>
                                        <td class="pm-num-r"><?php echo (int)$dr['item_count']; ?></td>
                                        <td class="pm-num-r font-semibold"><?php echo number_format((float)$dr['total_amount'], 2); ?></td>
                                        <td class="text-right">
                                            <?php if ($canReceive): ?>
                                            <a href="<?php echo whPageEsc(publicUrl('pm/inventory/receive.php?draft_id=' . (int)$dr['id'] . '&wh=' . $whId)); ?>" class="cc-btn cc-btn-primary cc-btn-sm">
                                                <i class="fa-solid fa-pen-to-square"></i> แก้ไข / ยืนยันรับเข้า
                                            </a>
                                            <?php else: ?>
                                            <a href="<?php echo whPageEsc(publicUrl('pm/inventory/receive_view.php?id=' . (int)$dr['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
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
                        <h3 class="text-sm font-bold fl-t-strong mb-2 flex items-center gap-2">
                            <i class="fa-solid fa-dolly fl-t-brand"></i>
                            ใบเบิกวัสดุรออนุมัติ / รอจ่ายของแบบ FEFO (<?php echo count($queues['pending_requisitions']); ?>)
                        </h3>
                        <div class="fl-table-wrap rounded-xl border fl-bd">
                            <table class="fl-table min-w-[680px]">
                                <thead>
                                    <tr>
                                        <th>เลขที่ใบเบิก</th>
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
                                        <td class="font-semibold fl-t-strong pm-num"><?php echo whPageEsc($pr['doc_no']); ?></td>
                                        <td><?php echo whPageEsc(thaiDate($pr['requested_date'], false)); ?></td>
                                        <td>
                                            <?php echo whPageEsc($pr['department_name'] ?? '-'); ?>
                                            <span class="text-xs fl-t-sub block"><?php echo whPageEsc($pr['creator_name'] ?? ''); ?></span>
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
                                            <?php if ($isWaitApprove && $canApprove): ?>
                                                <a href="<?php echo whPageEsc(publicUrl('pm/inventory/requisition_approve.php?id=' . (int)$pr['id'])); ?>" class="cc-btn cc-btn-primary cc-btn-sm">
                                                    <i class="fa-solid fa-stamp"></i> พิจารณาอนุมัติ
                                                </a>
                                            <?php elseif (!$isWaitApprove && $canIssue): ?>
                                                <a href="<?php echo whPageEsc(publicUrl('pm/inventory/requisition_issue.php?id=' . (int)$pr['id'] . '&wh=' . $whId)); ?>" class="cc-btn cc-btn-primary cc-btn-sm">
                                                    <i class="fa-solid fa-truck-ramp-box"></i> จ่ายของ FEFO
                                                </a>
                                            <?php else: ?>
                                                <a href="<?php echo whPageEsc(publicUrl('pm/inventory/requisition_view.php?id=' . (int)$pr['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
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

        <!-- TAB 2: วัสดุใกล้หมด -->
        <div id="whTab-low" class="wh-tab-panel <?php echo $initialTab === 'low' ? '' : 'hidden'; ?>">
            <?php if (empty($queues['low_stock'])): ?>
                <div class="fl-empty">
                    <i class="fa-solid fa-circle-check"></i>
                    <b>ไม่มีวัสดุต่ำกว่าจุดสั่งซื้อในคลังนี้</b>
                    <p>รายการวัสดุทั้งหมดในคลังนี้มียอดคงเหลือสูงกว่าเกณฑ์ขั้นต่ำ</p>
                </div>
            <?php else: ?>
                <div class="px-5 py-3 border-b fl-bd flex flex-wrap items-center justify-between gap-2 fl-bg-sunken">
                    <span class="text-xs fl-t-sub">เรียงตามความสำคัญ VEN (Vital / Essential / Non-Essential) และยอดคงเหลือต่ำสุด</span>
                    <div class="flex flex-wrap items-center gap-2">
                        <?php if ($canAutoPr): ?>
                        <a href="<?php echo whPageEsc(publicUrl('pm/inventory/disposal.php?tab=autopr&wh=' . $whId)); ?>" class="cc-btn cc-btn-primary cc-btn-sm">
                            <i class="fa-solid fa-wand-magic-sparkles"></i> สร้างร่างใบขอซื้ออัตโนมัติ (Auto-PR)
                        </a>
                        <?php endif; ?>
                        <a href="<?php echo whPageEsc(publicUrl('pm/inventory/materials.php?wh=' . $whId . '&low_stock=1')); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                            ดูทั้งหมด (<?php echo number_format((int)$totals['low_stock_count']); ?>) <i class="fa-solid fa-arrow-right"></i>
                        </a>
                    </div>
                </div>
                <div class="fl-table-wrap">
                    <table class="fl-table min-w-[680px]">
                        <thead>
                            <tr>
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
                                <td class="font-semibold fl-t-strong pm-num">
                                    <a href="<?php echo whPageEsc(publicUrl('pm/inventory/materials.php?wh=' . $whId . '&search=' . urlencode((string)$ls['code']))); ?>" class="fl-t-brand hover:underline">
                                        <?php echo whPageEsc($ls['code']); ?>
                                    </a>
                                </td>
                                <td><?php echo whPageEsc($ls['name']); ?></td>
                                <td class="text-center">
                                    <?php if ($ven !== ''): ?>
                                        <span class="fl-status <?php echo whPageEsc($venTone); ?>"><?php echo whPageEsc($ven); ?></span>
                                    <?php else: ?>
                                        <span class="text-xs fl-t-sub">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="pm-num-r font-bold" style="color: var(--danger-soft-ink);"><?php echo whPageEsc(formatQty($ls['qty_on_hand'])); ?></td>
                                <td class="pm-num-r fl-t-sub"><?php echo whPageEsc(formatQty($ls['min_qty'])); ?></td>
                                <td class="fl-t-sub"><?php echo whPageEsc($ls['unit_name'] ?? '-'); ?></td>
                                <td class="text-right">
                                    <?php if ($canReceive): ?>
                                    <a href="<?php echo whPageEsc(publicUrl('pm/inventory/receive.php?wh=' . $whId . '&material_id=' . (int)$ls['material_id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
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

        <!-- TAB 3: ล็อตใกล้หมดอายุ & กักกันรอตรวจ QC -->
        <div id="whTab-expiry" class="wh-tab-panel <?php echo $initialTab === 'expiry' ? '' : 'hidden'; ?>">
            <?php if (empty($queues['quarantine_lots']) && empty($queues['expiring_lots'])): ?>
                <div class="fl-empty">
                    <i class="fa-solid fa-shield-heart"></i>
                    <b>ไม่พบล็อตใกล้หมดอายุหรือล็อตกักกันรอตรวจ QC</b>
                    <p>ล็อตคงเหลือทั้งหมดในคลังนี้อยู่ในเกณฑ์ปลอดภัยและพร้อมจ่ายตามลำดับ FEFO</p>
                </div>
            <?php else: ?>
                <div class="fl-box-body space-y-6">
                    <?php if (!empty($queues['quarantine_lots'])): ?>
                    <div>
                        <h3 class="text-sm font-bold fl-t-strong mb-2 flex items-center gap-2">
                            <i class="fa-solid fa-flask-vial" style="color: var(--danger-soft-ink);"></i>
                            ล็อตกักกันรอตรวจรับรองคุณภาพ (ISO 15189 Lot QC Quarantine / Hold) — <?php echo count($queues['quarantine_lots']); ?> ล็อต
                        </h3>
                        <div class="fl-table-wrap rounded-xl border fl-bd">
                            <table class="fl-table min-w-[740px]">
                                <thead>
                                    <tr>
                                        <th>รหัส / ชื่อวัสดุ</th>
                                        <th>เลขล็อต</th>
                                        <th>วันหมดอายุ</th>
                                        <th class="fl-num">คงเหลือในล็อต</th>
                                        <th>สถานะ QC</th>
                                        <th class="text-right">บันทึกผลตรวจ QC</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($queues['quarantine_lots'] as $ql): ?>
                                    <tr>
                                        <td>
                                            <span class="font-semibold fl-t-strong pm-num"><?php echo whPageEsc($ql['material_code']); ?></span>
                                            <span class="block text-xs fl-t-sub"><?php echo whPageEsc($ql['material_name']); ?></span>
                                        </td>
                                        <td class="font-mono text-xs font-semibold fl-t-strong"><?php echo whPageEsc($ql['lot_no'] ?? '-'); ?></td>
                                        <td><?php echo !empty($ql['expiry_date']) ? whPageEsc(thaiDate($ql['expiry_date'], false)) : '-'; ?></td>
                                        <td class="pm-num-r font-semibold"><?php echo whPageEsc(formatQty($ql['qty_remaining'])) . ' ' . whPageEsc($ql['unit_name'] ?? ''); ?></td>
                                        <td>
                                            <?php if ($ql['lot_status'] === 'hold'): ?>
                                                <span class="fl-status fl-tone-bad"><i class="fa-solid fa-ban"></i> ระงับชั่วคราว (Hold)</span>
                                            <?php else: ?>
                                                <span class="fl-status fl-tone-warn"><i class="fa-solid fa-flask"></i> กักกันรอตรวจ QC</span>
                                            <?php endif; ?>
                                            <?php if (!empty($ql['qc_note'])): ?>
                                                <span class="block text-[11px] fl-t-sub mt-0.5"><?php echo whPageEsc($ql['qc_note']); ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-right whitespace-nowrap">
                                            <?php if ($canQcLot): ?>
                                                <button type="button"
                                                        class="cc-btn cc-btn-primary cc-btn-sm"
                                                        data-lot-id="<?php echo (int)$ql['id']; ?>"
                                                        data-mat="<?php echo whPageEsc($ql['material_code'] . ' — ' . $ql['material_name']); ?>"
                                                        data-lot="<?php echo whPageEsc($ql['lot_no'] ?? ('#' . (int)$ql['id'])); ?>"
                                                        onclick="whOpenQcModal(this, 'pass')">
                                                    <i class="fa-solid fa-check"></i> ผ่าน QC พร้อมจ่าย
                                                </button>
                                                <button type="button"
                                                        class="cc-btn cc-btn-ghost cc-btn-sm"
                                                        data-lot-id="<?php echo (int)$ql['id']; ?>"
                                                        data-mat="<?php echo whPageEsc($ql['material_code'] . ' — ' . $ql['material_name']); ?>"
                                                        data-lot="<?php echo whPageEsc($ql['lot_no'] ?? ('#' . (int)$ql['id'])); ?>"
                                                        onclick="whOpenQcModal(this, 'hold')">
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
                            <h3 class="text-sm font-bold fl-t-strong flex items-center gap-2">
                                <i class="fa-solid fa-calendar-xmark" style="color: var(--warn-soft-ink);"></i>
                                ล็อตหมดอายุ / ใกล้หมดอายุตามเกณฑ์ของคลังนี้ (<?php echo count($queues['expiring_lots']); ?> ล็อต)
                            </h3>
                            <?php if ($canManage): ?>
                            <a href="<?php echo whPageEsc(publicUrl('pm/inventory/disposal.php?tab=dispose&wh=' . $whId)); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                                <i class="fa-solid fa-trash-can-arrow-up"></i> ขอตัดจำหน่ายวัสดุเสื่อมสภาพ (จว.)
                            </a>
                            <?php endif; ?>
                        </div>
                        <div class="fl-table-wrap rounded-xl border fl-bd">
                            <table class="fl-table min-w-[680px]">
                                <thead>
                                    <tr>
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
                                        <td>
                                            <a href="<?php echo whPageEsc(publicUrl('pm/inventory/materials.php?wh=' . $whId . '&search=' . urlencode((string)$el['material_code']))); ?>"
                                               class="font-semibold fl-t-brand hover:underline pm-num">
                                                <?php echo whPageEsc($el['material_code']); ?>
                                            </a>
                                            <span class="block text-xs fl-t-sub"><?php echo whPageEsc($el['material_name']); ?></span>
                                        </td>
                                        <td class="font-mono text-xs"><?php echo whPageEsc($el['lot_no'] ?? '-'); ?></td>
                                        <td>
                                            <?php echo whPageEsc(thaiDate($el['effective_expiry'], false)); ?>
                                            <?php if (!empty($el['in_use_expiry_date'])): ?>
                                                <span class="block text-[11px] fl-t-sub">อายุหลังเปิดขวด (In-use)</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="pm-num-r font-semibold"><?php echo whPageEsc(formatQty($el['qty_remaining'])) . ' ' . whPageEsc($el['unit_name'] ?? ''); ?></td>
                                        <td>
                                            <span class="fl-status <?php echo whPageEsc($expTone); ?>">
                                                <i class="fa-solid fa-clock"></i> <?php echo whPageEsc($expLabel); ?>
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

        <!-- TAB 4: ความเคลื่อนไหว / ใบรับเข้าล่าสุด -->
        <div id="whTab-recent" class="wh-tab-panel <?php echo $initialTab === 'recent' ? '' : 'hidden'; ?>">
            <?php if (empty($queues['recent_receipts'])): ?>
                <div class="fl-empty">
                    <i class="fa-solid fa-inbox"></i>
                    <b>ยังไม่มีใบรับวัสดุเข้าคลังนี้</b>
                    <p>ยังไม่มีใบรับวัสดุที่โพสต์เข้าคลังนี้ในปีงบประมาณที่กำลังดูอยู่</p>
                </div>
            <?php else: ?>
                <div class="fl-table-wrap">
                    <table class="fl-table min-w-[640px]">
                        <thead>
                            <tr>
                                <th>เลขที่เอกสาร</th>
                                <th>วันที่รับ</th>
                                <th>ผู้ขาย / แหล่งที่มา</th>
                                <th class="fl-num">มูลค่าสุทธิ (บาท)</th>
                                <th class="text-right">รายละเอียด</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($queues['recent_receipts'] as $r): ?>
                            <tr>
                                <td class="font-semibold fl-t-strong pm-num"><?php echo whPageEsc($r['doc_no']); ?></td>
                                <td><?php echo whPageEsc(thaiDate($r['receipt_date'], false)); ?></td>
                                <td><?php echo whPageEsc($r['vendor_name'] ?? ($r['source'] ?? '-')); ?></td>
                                <td class="pm-num-r font-semibold"><?php echo number_format((float)($r['total_amount'] ?? 0), 2); ?></td>
                                <td class="text-right">
                                    <a href="<?php echo whPageEsc(publicUrl('pm/inventory/receive_view.php?id=' . (int)$r['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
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
        พื้นที่ทำงานคลังวัสดุ: <?php echo whPageEsc($warehouse['code'] . ' — ' . $warehouse['name_th']); ?> · ข้อมูล ณ <?php echo whPageEsc(thaiDate(date('Y-m-d H:i:s'), true)); ?>
    </p>
</div>

<?php if ($canQcLot): ?>
<!-- ============= MODAL บันทึกผลตรวจคุณภาพล็อต (ISO 15189 Lot QC) ============= -->
<dialog id="whQcModal" class="fl-modal fl-modal-sm" aria-labelledby="whQcModalTitle">
    <form method="POST" action="<?php echo whPageEsc(publicUrl('pm/inventory/warehouse.php?id=' . $whId)); ?>" class="fl-modal-shell">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" value="lot_qc">
        <input type="hidden" name="lot_id" id="whQcLotId" value="0">

        <div class="fl-modal-head">
            <span id="whQcModalTitle"><i class="fa-solid fa-flask-vial fl-t-brand"></i> บันทึกผลตรวจรับรองคุณภาพล็อต (Lot QC)</span>
            <button type="button" onclick="document.getElementById('whQcModal').close()" class="fl-iconbtn" style="width:32px;height:32px;" aria-label="ปิดหน้าต่าง">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <div class="fl-modal-body space-y-4">
            <div class="p-3 rounded-xl fl-bg-sunken border fl-bd text-sm">
                <p class="font-semibold fl-t-strong" id="whQcMatLabel">-</p>
                <p class="text-xs fl-t-sub mt-0.5">เลขล็อต: <strong class="font-mono fl-t-strong" id="whQcLotLabel">-</strong></p>
            </div>
            <div class="fl-field">
                <label for="whQcDecision" class="cc-label">ผลการพิจารณา QC</label>
                <select id="whQcDecision" name="decision" class="cc-select" required>
                    <option value="pass">ผ่านการตรวจคุณภาพ (Pass — เปิดให้เบิกจ่ายตาม FEFO)</option>
                    <option value="hold">ระงับการใช้ชั่วคราว (Hold — รอตรวจสอบซ้ำ)</option>
                    <option value="recall">เรียกคืน/ไม่ผ่านเกณฑ์ (Recalled — ห้ามจ่ายถาวร)</option>
                </select>
            </div>
            <div class="fl-field">
                <label for="whQcNote" class="cc-label">บันทึกผล Control / เลขที่ใบรับรอง COA (ถ้ามี)</label>
                <input type="text" id="whQcNote" name="qc_note" maxlength="255" class="cc-input" placeholder="เช่น QC Control Level 1-2 ผ่านตามเกณฑ์ ISO 15189">
            </div>
        </div>
        <div class="fl-modal-foot">
            <button type="button" onclick="document.getElementById('whQcModal').close()" class="cc-btn cc-btn-ghost">ยกเลิก</button>
            <button type="submit" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-floppy-disk"></i> บันทึกผล QC
            </button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<script>
function whSwitchTab(tabKey, doScroll) {
    document.querySelectorAll('.wh-tab-btn').forEach(function (btn) {
        btn.classList.toggle('fl-on', btn.getAttribute('data-tab') === tabKey);
    });
    document.querySelectorAll('.wh-tab-panel').forEach(function (panel) {
        panel.classList.toggle('hidden', panel.id !== ('whTab-' + tabKey));
    });
    if (doScroll) {
        var sec = document.getElementById('whQueuesSection');
        if (sec) {
            sec.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }
}

function whOpenQcModal(btn, defaultDecision) {
    var modal = document.getElementById('whQcModal');
    if (!modal) return;
    document.getElementById('whQcLotId').value = btn.getAttribute('data-lot-id') || '0';
    document.getElementById('whQcMatLabel').textContent = btn.getAttribute('data-mat') || '-';
    document.getElementById('whQcLotLabel').textContent = btn.getAttribute('data-lot') || '-';
    document.getElementById('whQcDecision').value = defaultDecision || 'pass';
    document.getElementById('whQcNote').value = '';
    if (!modal.open) modal.showModal();
}
</script>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
