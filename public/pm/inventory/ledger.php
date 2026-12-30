<?php
// public/pm/inventory/ledger.php — บัญชีวัสดุรายเดือน + ปิดงวด (รองรับแยกคลัง, แถบ 12 เดือนตามปีงบประมาณ พ.ศ., มุมมองมูลค่าบาท, ส่งออก CSV และลิงก์ทะลุเอกสารต้นฉบับ)
//
// โหลดข้อมูลและตั้ง http_response_code() / ส่งออก CSV ทั้งหมดก่อน include header.php เสมอ
$pageTitle = 'บัญชีวัสดุรายเดือน';
require __DIR__ . '/../../../src/init.php';

requirePermission('inventory.material.view');

require_once __DIR__ . '/../../../src/modules/inventory/monthly_summary.php';
require_once __DIR__ . '/../../../src/modules/inventory/warehouses.php';
require_once __DIR__ . '/../../../src/modules/inventory/materials.php';
require_once __DIR__ . '/../../../src/modules/inventory/ledger.php';
require_once __DIR__ . '/../../../src/modules/inventory/lots.php';
require_once __DIR__ . '/../../../src/modules/shared/master_data.php';
require_once __DIR__ . '/../../../src/modules/shared/fiscal_year.php';

if (is_file(__DIR__ . '/_warehouse_bar.php')) {
    require_once __DIR__ . '/_warehouse_bar.php';
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function ldgValidPeriodFormat(string $periodYm): bool
{
    return (bool)preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $periodYm);
}

function ldgPrevPeriodYm(string $periodYm): string
{
    $d = DateTime::createFromFormat('Y-m-d', $periodYm . '-01');
    $d->modify('-1 month');
    return $d->format('Y-m');
}

function ldgThaiMonthFull(string $periodYm): string
{
    static $months = [
        '01' => 'มกราคม', '02' => 'กุมภาพันธ์', '03' => 'มีนาคม', '04' => 'เมษายน',
        '05' => 'พฤษภาคม', '06' => 'มิถุนายน', '07' => 'กรกฎาคม', '08' => 'สิงหาคม',
        '09' => 'กันยายน', '10' => 'ตุลาคม', '11' => 'พฤศจิกายน', '12' => 'ธันวาคม',
    ];
    if (!preg_match('/^(\d{4})-(\d{2})$/', $periodYm, $m)) {
        return $periodYm;
    }
    return ($months[$m[2]] ?? $m[2]) . ' ' . ((int)$m[1] + 543);
}

function ldgFiscalYearMonths(int $yearBe): array
{
    static $shortMonths = [
        10 => 'ต.ค.', 11 => 'พ.ย.', 12 => 'ธ.ค.',
        1  => 'ม.ค.', 2  => 'ก.พ.', 3  => 'มี.ค.',
        4  => 'เม.ย.', 5  => 'พ.ค.', 6  => 'มิ.ย.',
        7  => 'ก.ค.', 8  => 'ส.ค.', 9  => 'ก.ย.',
    ];
    $adEndYear   = $yearBe - 543;
    $adStartYear = $adEndYear - 1;
    $list = [];
    foreach ([10, 11, 12, 1, 2, 3, 4, 5, 6, 7, 8, 9] as $m) {
        $adY = ($m >= 10) ? $adStartYear : $adEndYear;
        $ym  = sprintf('%04d-%02d', $adY, $m);
        $be2 = substr((string)($adY + 543), -2);
        $list[] = [
            'ym'    => $ym,
            'label' => $shortMonths[$m] . ' ' . $be2,
        ];
    }
    return $list;
}

function ldgRefDocUrl(string $refType, int $refId): ?string
{
    if ($refId <= 0) {
        return null;
    }
    switch ($refType) {
        case 'stock_receipt':
            return publicUrl('pm/inventory/receive_view?id=' . $refId);
        case 'requisition':
            return publicUrl('pm/inventory/requisition_view?id=' . $refId);
        case 'stock_return':
            return publicUrl('pm/inventory/return_view?id=' . $refId);
        case 'stock_count':
            return publicUrl('pm/inventory/count_view?id=' . $refId);
        case 'stock_transfer':
            return publicUrl('pm/inventory/transfer?id=' . $refId);
        default:
            return null;
    }
}

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;

$isGlobalWh        = hasGlobalWarehouseAccess($userId);
$warehouses        = userAllowedWarehouses($userId, 'inventory.material.view');
$noWarehouseAccess = !$isGlobalWh && empty($warehouses);
$warehouseById = [];
foreach ($warehouses as $w) {
    $warehouseById[(int)$w['id']] = $w;
}

$warehouseId = 0;
if (!$noWarehouseAccess) {
    $reqWhId = isset($_GET['warehouse_id']) && (int)$_GET['warehouse_id'] > 0
        ? (int)$_GET['warehouse_id']
        : (isset($_POST['warehouse_id']) && (int)$_POST['warehouse_id'] > 0
            ? (int)$_POST['warehouse_id']
            : (int)(activeWarehouseId($userId) ?? 0));
    if ($reqWhId > 0 && isset($warehouseById[$reqWhId])) {
        $warehouseId = $reqWhId;
    } elseif (!empty($warehouses)) {
        $warehouseId = (int)$warehouses[0]['id'];
    }
    if ($warehouseId > 0) {
        setActiveWarehouse($warehouseId);
    }
}

$canClose = !$noWarehouseAccess && $warehouseId > 0 && canOnWarehouse('inventory.period.close', $warehouseId, $userId);

$currentYm = date('Y-m');
$periodYm = isset($_GET['period']) ? (string)$_GET['period'] : '';
if (!ldgValidPeriodFormat($periodYm)) {
    $periodYm = (new DateTime('first day of last month'))->format('Y-m');
}
$drillMaterialId = isset($_GET['material_id']) ? (int)$_GET['material_id'] : 0;
$viewMode        = (isset($_GET['view']) && $_GET['view'] === 'value') ? 'value' : 'qty';
$exportCsv       = (isset($_GET['export']) && $_GET['export'] === 'csv');

$error = null;

// ---------------------------------------------------------------------------
// ประมวลผล POST (ปิดงวด / เปิดงวดคืน ของคลังที่เลือก)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        http_response_code(400);
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาโหลดหน้าใหม่แล้วลองอีกครั้ง';
    } else {
        requirePermission('inventory.period.close');

        $action       = (string)($_POST['action'] ?? '');
        $targetPeriod = (string)($_POST['period_ym'] ?? '');
        $postWhId     = (int)($_POST['warehouse_id'] ?? $warehouseId);

        try {
            if (!canOnWarehouse('inventory.period.close', $postWhId, $userId)) {
                throw new RuntimeException('คุณไม่มีสิทธิ์ปิดหรือเปิดงวดบัญชีวัสดุของคลังนี้');
            }
            if ($action === 'close') {
                $result = closeMonthlyPeriod($targetPeriod, $userId, $postWhId);
                header('Location: ' . publicUrl('pm/inventory/ledger?' . http_build_query([
                    'warehouse_id' => $postWhId,
                    'period'       => $result['period_ym'],
                    'view'         => $viewMode,
                ])));
                exit;
            } elseif ($action === 'reopen') {
                reopenMonthlyPeriod($targetPeriod, $postWhId);
                header('Location: ' . publicUrl('pm/inventory/ledger?' . http_build_query([
                    'warehouse_id' => $postWhId,
                    'period'       => $targetPeriod,
                    'view'         => $viewMode,
                ])));
                exit;
            } else {
                http_response_code(400);
                $error = 'คำสั่งไม่ถูกต้อง';
            }
        } catch (PDOException $e) {
            error_log('ledger.php (' . $action . '): ' . $e->getMessage());
            http_response_code(500);
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            http_response_code(400);
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('ledger.php (' . $action . '): ' . $e->getMessage());
            http_response_code(500);
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    }
}

// =============================================================================
// โหลดข้อมูลแสดงผล + ส่งออก CSV (ถ้าขอ) ก่อน include header.php เสมอ
// =============================================================================
$closed        = false;
$latest        = null;
$closedPeriods = [];
$summaryData   = ['rows' => [], 'total_received_value' => '0.00', 'total_issued_value' => '0.00'];
$rows          = [];
$closedAt      = null;
$closedByName  = null;
$loadError     = null;
$drillMaterial = null;
$drillEntries  = [];
$drillLotMap   = [];

$viewingFyBe = fiscalYearFromDate($periodYm . '-15');
$fyMonthsStrip = ldgFiscalYearMonths($viewingFyBe);

if (!$noWarehouseAccess && $warehouseId > 0) {
    try {
        $closed      = isPeriodClosed($periodYm, $warehouseId);
        $latest      = latestClosedPeriod($warehouseId);
        $summaryData = monthlySummaryWithValue($periodYm, $closed, $warehouseId);
        $rows        = $summaryData['rows'] ?? [];

        $cpStmt = $pdo->prepare("SELECT DISTINCT period_ym FROM `stock_monthly_summary` WHERE warehouse_id = ?");
        $cpStmt->execute([$warehouseId]);
        foreach ($cpStmt->fetchAll(PDO::FETCH_COLUMN) as $cpYm) {
            $closedPeriods[(string)$cpYm] = true;
        }

        if ($drillMaterialId > 0) {
            $drillMaterial = materialGet($drillMaterialId);
            if ($drillMaterial !== null) {
                [$pStart, $pEnd] = periodBounds($periodYm);
                $drillEntries = ledgerForMaterial($drillMaterialId, [
                    'warehouse_id' => $warehouseId,
                    'date_from'    => $pStart,
                    'date_to'      => $pEnd,
                ]);
                $lotIds = array_values(array_unique(array_filter(array_map(fn($e) => (int)($e['lot_id'] ?? 0), $drillEntries))));
                if ($lotIds) {
                    $ph = implode(',', array_fill(0, count($lotIds), '?'));
                    $lStmt = $pdo->prepare("SELECT id, lot_no, expiry_date FROM `material_lots` WHERE id IN ({$ph})");
                    $lStmt->execute($lotIds);
                    foreach ($lStmt->fetchAll(PDO::FETCH_ASSOC) as $lr) {
                        $drillLotMap[(int)$lr['id']] = $lr;
                    }
                }
            }
        }

        if ($closed && !empty($rows)) {
            $closedAt = $rows[0]['closed_at'] ?? null;
            $closedByUserId = isset($rows[0]['closed_by']) && $rows[0]['closed_by'] !== null ? (int)$rows[0]['closed_by'] : null;
            if ($closedByUserId !== null) {
                $stmt = $pdo->prepare("SELECT fullname FROM `users` WHERE id = ?");
                $stmt->execute([$closedByUserId]);
                $fullname = $stmt->fetchColumn();
                $closedByName = ($fullname !== false) ? (string)$fullname : null;
            }
        }
    } catch (PDOException $e) {
        error_log('ledger.php (load): ' . $e->getMessage());
        http_response_code(500);
        $loadError = 'ไม่สามารถโหลดข้อมูลบัญชีวัสดุรายเดือนได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }
} elseif ($exportCsv) {
    http_response_code(403);
    exit('Forbidden');
}

// คำนวณผลรวมท้ายตาราง
$totals = [
    'opening_qty'    => '0.000',
    'opening_value'  => '0.00',
    'received_qty'   => '0.000',
    'received_value' => '0.00',
    'issued_qty'     => '0.000',
    'issued_value'   => '0.00',
    'adjusted_qty'   => '0.000',
    'adjusted_value' => '0.00',
    'closing_qty'    => '0.000',
    'closing_value'  => '0.00',
];
foreach ($rows as $r) {
    $totals['opening_qty']    = bcadd($totals['opening_qty'], bcadd((string)($r['opening_qty'] ?? '0'), '0', 3), 3);
    $totals['opening_value']  = bcadd($totals['opening_value'], bcadd((string)($r['opening_value'] ?? '0'), '0', 2), 2);
    $totals['received_qty']   = bcadd($totals['received_qty'], bcadd((string)($r['received_qty'] ?? '0'), '0', 3), 3);
    $totals['received_value'] = bcadd($totals['received_value'], bcadd((string)($r['received_value'] ?? '0'), '0', 2), 2);
    $totals['issued_qty']     = bcadd($totals['issued_qty'], bcadd((string)($r['issued_qty'] ?? '0'), '0', 3), 3);
    $totals['issued_value']   = bcadd($totals['issued_value'], bcadd((string)($r['issued_value'] ?? '0'), '0', 2), 2);
    $totals['adjusted_qty']   = bcadd($totals['adjusted_qty'], bcadd((string)($r['adjusted_qty'] ?? '0'), '0', 3), 3);
    $totals['adjusted_value'] = bcadd($totals['adjusted_value'], bcadd((string)($r['adjusted_value'] ?? '0'), '0', 2), 2);
    $totals['closing_qty']    = bcadd($totals['closing_qty'], bcadd((string)($r['closing_qty'] ?? '0'), '0', 3), 3);
    $totals['closing_value']  = bcadd($totals['closing_value'], bcadd((string)($r['closing_value'] ?? '0'), '0', 2), 2);
}

$activeWhObj   = $warehouseById[$warehouseId] ?? ['code' => 'WH-GEN', 'name_th' => 'คลังพัสดุกลาง', 'icon' => 'fa-solid fa-warehouse'];
$periodThLabel = ldgThaiMonthFull($periodYm);

// ---------------------------------------------------------------------------
// ส่งออก CSV / Excel (?export=csv)
// ---------------------------------------------------------------------------
if ($exportCsv && !$noWarehouseAccess && $warehouseId > 0 && $loadError === null) {
    $safeCell = function ($v): string {
        if (function_exists('csvSafeCell')) {
            return csvSafeCell($v);
        }
        $s = (string)($v ?? '');
        if ($s !== '' && preg_match('/^[=+\-@\t\r]/', $s)) {
            return "'" . $s;
        }
        return $s;
    };
    $safeRow = fn(array $arr): array => array_map($safeCell, $arr);

    $fname = 'stock_ledger_' . ($activeWhObj['code'] ?? 'WH') . '_' . $periodYm . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $safeRow(['บัญชีวัสดุรายเดือน — ' . ($activeWhObj['code'] . ' ' . $activeWhObj['name_th'])]));
    fputcsv($out, $safeRow(['งวดเดือน', $periodThLabel . ' (' . $periodYm . ')', 'สถานะงวด', $closed ? 'ปิดงวดแล้ว' : 'ยังไม่ปิดงวด (ยอดคำนวณสด)']));
    fputcsv($out, []);
    fputcsv($out, $safeRow([
        'รหัสวัสดุ', 'ชื่อวัสดุ', 'หน่วยนับ',
        'ยกมา (จำนวน)', 'ยกมา (มูลค่า)',
        'รับเข้า (จำนวน)', 'รับเข้า (มูลค่า)',
        'เบิกจ่าย (จำนวน)', 'เบิกจ่าย (มูลค่า)',
        'ปรับปรุง/โอน (จำนวน)', 'ปรับปรุง/โอน (มูลค่า)',
        'คงเหลือ (จำนวน)', 'คงเหลือ (มูลค่า)',
    ]));
    foreach ($rows as $row) {
        fputcsv($out, $safeRow([
            $row['material_code'] ?? '',
            $row['material_name'] ?? '',
            $row['unit_name'] ?? '-',
            formatQty($row['opening_qty'] ?? '0'),
            number_format((float)($row['opening_value'] ?? 0), 2, '.', ''),
            formatQty($row['received_qty'] ?? '0'),
            number_format((float)($row['received_value'] ?? 0), 2, '.', ''),
            formatQty($row['issued_qty'] ?? '0'),
            number_format((float)($row['issued_value'] ?? 0), 2, '.', ''),
            formatQty($row['adjusted_qty'] ?? '0'),
            number_format((float)($row['adjusted_value'] ?? 0), 2, '.', ''),
            formatQty($row['closing_qty'] ?? '0'),
            number_format((float)($row['closing_value'] ?? 0), 2, '.', ''),
        ]));
    }
    fputcsv($out, $safeRow([
        'รวมทั้งหมด', count($rows) . ' รายการ', '',
        formatQty($totals['opening_qty']),
        number_format((float)$totals['opening_value'], 2, '.', ''),
        formatQty($totals['received_qty']),
        number_format((float)$totals['received_value'], 2, '.', ''),
        formatQty($totals['issued_qty']),
        number_format((float)$totals['issued_value'], 2, '.', ''),
        formatQty($totals['adjusted_qty']),
        number_format((float)$totals['adjusted_value'], 2, '.', ''),
        formatQty($totals['closing_qty']),
        number_format((float)$totals['closing_value'], 2, '.', ''),
    ]));
    fclose($out);
    exit;
}

$periodEnded         = false;
$isNextToClose       = false;
$canShowCloseButton  = false;
$canShowReopenButton = false;
if ($loadError === null) {
    [, $periodEnd] = periodBounds($periodYm);
    $periodEnded   = date('Y-m-d') > $periodEnd;
    $isNextToClose = ($latest === null) ? true : ($periodYm === nextPeriodYm($latest));

    $canShowCloseButton  = $canClose && !$closed && $periodEnded && $isNextToClose;
    $canShowReopenButton = $canClose && $closed && $latest === $periodYm;
}

$ldgUrl = function (array $overrides = []) use ($warehouseId, $periodYm, $viewMode, $drillMaterialId): string {
    $params = array_merge([
        'warehouse_id' => $warehouseId,
        'period'       => $periodYm,
        'view'         => $viewMode,
        'material_id'  => $drillMaterialId > 0 ? $drillMaterialId : null,
    ], $overrides);
    $params = array_filter($params, fn($v) => $v !== null && $v !== '' && $v !== 0);
    return publicUrl('pm/inventory/ledger' . ($params ? ('?' . http_build_query($params)) : ''));
};

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .is-disabled { opacity: .42; pointer-events: none; }
    .ldg-fy-strip {
        display: grid;
        grid-template-columns: repeat(6, minmax(0, 1fr));
        gap: .4rem;
    }
    @media (min-width: 1024px) {
        .ldg-fy-strip { grid-template-columns: repeat(12, minmax(0, 1fr)); }
    }
    .ldg-fy-pill {
        display: flex; align-items: center; justify-content: center; gap: .3rem;
        padding: .45rem .35rem; border-radius: var(--radius-btn);
        border: 1px solid var(--border); background: var(--surface);
        font-size: .78rem; font-weight: 600; color: var(--ink);
        text-decoration: none; transition: all .14s ease; white-space: nowrap;
    }
    .ldg-fy-pill:hover { background: var(--sunken); border-color: var(--card-border); }
    .ldg-fy-pill.is-active {
        background: var(--from); border-color: var(--from); color: #fff;
    }
    .ldg-fy-pill.is-closed:not(.is-active) {
        background: color-mix(in srgb, var(--ok-soft-bg) 55%, var(--surface));
        color: var(--ok-soft-ink);
    }
    .ldg-val-col { display: <?php echo $viewMode === 'value' ? 'table-cell' : 'none'; ?>; }
    table.show-value-cols .ldg-val-col { display: table-cell !important; }
    table.hide-value-cols .ldg-val-col { display: none !important; }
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
            ['label' => 'บัญชีวัสดุรายเดือน'],
        ]); ?>
    </div>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 no-print">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">บัญชีวัสดุรายเดือนและปิดงวดบัญชี</h2>
            <p class="text-sm fl-t-sub mt-0.5">
                คลัง: <strong class="fl-t-strong"><?php echo h($activeWhObj['code'] . ' — ' . $activeWhObj['name_th']); ?></strong>
                · งวดเดือน <strong class="fl-t-strong"><?php echo h($periodThLabel); ?></strong>
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <?php if (!$noWarehouseAccess): ?>
            <a href="<?php echo h($ldgUrl(['export' => 'csv', 'material_id' => null])); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-file-csv"></i> ส่งออก Excel / CSV
            </a>
            <button type="button" onclick="window.print()" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-print"></i> พิมพ์รายงาน
            </button>
            <?php endif; ?>
            <a href="<?php echo h(publicUrl('pm/inventory/index')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกคลังวัสดุ
            </a>
        </div>
    </div>

    <?php if ($error !== null): echo renderFlash('bad', $error); endif; ?>

    <?php if ($noWarehouseAccess): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-warehouse"></i>
                <b>ยังไม่ได้รับมอบสิทธิ์ประจำคลังวัสดุ</b>
                <p>บัญชีของคุณยังไม่ได้รับมอบหมายให้เข้าถึงคลังวัสดุใด กรุณาติดต่อหัวหน้าพัสดุหรือผู้ดูแลระบบเพื่อกำหนดสิทธิ์ประจำคลัง</p>
            </div>
        </section>
    <?php elseif ($loadError !== null): ?>
        <?php echo renderFlash('bad', $loadError); ?>
    <?php else: ?>

    <!-- ============= เลือกคลังวัสดุ + แถบ 12 เดือนตามปีงบประมาณไทย พ.ศ. ============= -->
    <section class="fl-box no-print">
        <div class="fl-box-body space-y-4">
            <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3">
                <form method="GET" action="<?php echo h(publicUrl('pm/inventory/ledger')); ?>" class="flex flex-wrap items-center gap-2">
                    <input type="hidden" name="period" value="<?php echo h($periodYm); ?>">
                    <input type="hidden" name="view" id="ldgFormViewInput" value="<?php echo h($viewMode); ?>">
                    <label for="ldgWhSelect" class="text-xs font-bold fl-t-sub"><i class="fa-solid fa-warehouse mr-1"></i>คลังวัสดุ:</label>
                    <select id="ldgWhSelect" name="warehouse_id" class="cc-select" style="width: auto; min-width: 240px;" onchange="this.form.submit()">
                        <?php foreach ($warehouses as $w): ?>
                        <option value="<?php echo (int)$w['id']; ?>" <?php echo $warehouseId === (int)$w['id'] ? 'selected' : ''; ?>>
                            <?php echo h($w['code'] . ' — ' . $w['name_th']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </form>

                <div class="flex flex-wrap items-center gap-2">
                    <?php
                        $prevFyStartYm = sprintf('%04d-10', ($viewingFyBe - 1) - 543 - 1);
                        $nextFyStartYm = sprintf('%04d-10', ($viewingFyBe + 1) - 543 - 1);
                        $canNextFy = ($nextFyStartYm <= $currentYm);
                    ?>
                    <a href="<?php echo h($ldgUrl(['period' => $prevFyStartYm, 'material_id' => null])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-chevron-left text-xs"></i> ปีงบ <?php echo (int)($viewingFyBe - 1); ?>
                    </a>
                    <span class="fl-status fl-tone-brand pm-num">ปีงบประมาณ พ.ศ. <?php echo (int)$viewingFyBe; ?></span>
                    <a href="<?php echo $canNextFy ? h($ldgUrl(['period' => $nextFyStartYm, 'material_id' => null])) : '#'; ?>"
                       class="cc-btn cc-btn-ghost cc-btn-sm <?php echo $canNextFy ? '' : 'is-disabled'; ?>">
                        ปีงบ <?php echo (int)($viewingFyBe + 1); ?> <i class="fa-solid fa-chevron-right text-xs"></i>
                    </a>
                </div>
            </div>

            <div class="ldg-fy-strip" role="navigation" aria-label="เลือกเดือนในปีงบประมาณ พ.ศ. <?php echo (int)$viewingFyBe; ?>">
                <?php foreach ($fyMonthsStrip as $mSlot):
                    $mYm = $mSlot['ym'];
                    $isFuture = ($mYm > $currentYm);
                    $isAct    = ($mYm === $periodYm);
                    $isCls    = isset($closedPeriods[$mYm]);
                    $clsNames = 'ldg-fy-pill pm-num'
                        . ($isAct ? ' is-active' : '')
                        . ($isCls ? ' is-closed' : '')
                        . ($isFuture ? ' is-disabled' : '');
                ?>
                <a href="<?php echo $isFuture ? '#' : h($ldgUrl(['period' => $mYm])); ?>" class="<?php echo h($clsNames); ?>">
                    <?php if ($isCls): ?>
                    <i class="fa-solid fa-lock text-[10px]" title="ปิดงวดแล้ว"></i>
                    <?php endif; ?>
                    <span><?php echo h($mSlot['label']); ?></span>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <!-- ============= สถานะงวด + ปุ่มปิด/เปิดงวดคืนประจำคลังนี้ ============= -->
    <section class="fl-box">
        <div class="fl-box-body flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div class="flex flex-col sm:flex-row sm:items-center gap-3 flex-wrap">
                <span class="text-lg font-bold fl-t-strong">
                    <i class="<?php echo h($activeWhObj['icon'] ?? 'fa-solid fa-warehouse'); ?> fl-t-brand mr-1"></i>
                    <?php echo h($periodThLabel); ?>
                </span>
                <?php if ($closed): ?>
                <span class="fl-status fl-tone-ok">
                    <i class="fa-solid fa-lock"></i> ปิดงวดแล้ว
                    <?php if ($closedAt !== null): ?>
                        เมื่อ <?php echo h(thaiDate($closedAt, true)); ?>
                    <?php endif; ?>
                    <?php if ($closedByName !== null): ?>
                        โดย <?php echo h($closedByName); ?>
                    <?php endif; ?>
                </span>
                <?php else: ?>
                <span class="fl-status fl-tone-warn">
                    <i class="fa-solid fa-bolt"></i> ยอดคำนวณสด — ยังไม่ปิดงวดของคลังนี้
                </span>
                <?php endif; ?>
                <?php if ($latest !== null): ?>
                <span class="text-xs fl-t-sub">งวดล่าสุดที่ปิดของคลังนี้: <strong class="pm-num fl-t-strong"><?php echo h(ldgThaiMonthFull($latest)); ?></strong></span>
                <?php endif; ?>
            </div>

            <?php if ($canShowCloseButton): ?>
            <form method="POST" id="ldgCloseForm" class="no-print"
                  action="<?php echo h($ldgUrl()); ?>"
                  data-confirm-title="ยืนยันปิดงวดบัญชีประจำคลัง"
                  data-confirm-msg="ยืนยันปิดงวด <?php echo h($periodThLabel); ?> ของคลัง <?php echo h($activeWhObj['name_th']); ?>? ปิดแล้วห้ามลงรายการย้อนหลังเข้าเดือนนี้จนกว่าจะเปิดงวดคืน"
                  data-confirm-btn="ปิดงวดคลังนี้">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="close">
                <input type="hidden" name="warehouse_id" value="<?php echo (int)$warehouseId; ?>">
                <input type="hidden" name="period_ym" value="<?php echo h($periodYm); ?>">
                <button type="submit" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-lock"></i> ปิดงวดคลังนี้
                </button>
            </form>
            <?php elseif ($canShowReopenButton): ?>
            <form method="POST" id="ldgReopenForm" class="no-print"
                  action="<?php echo h($ldgUrl()); ?>"
                  data-confirm-title="ยืนยันเปิดงวดกลับคืน"
                  data-confirm-msg="ยืนยันเปิดงวด <?php echo h($periodThLabel); ?> ของคลัง <?php echo h($activeWhObj['name_th']); ?> กลับคืน? ตัวเลขสรุปที่บันทึกไว้จะถูกลบเพื่อคำนวณใหม่เมื่อปิดงวดอีกครั้ง"
                  data-confirm-btn="เปิดงวดกลับคืน"
                  data-danger="1">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="reopen">
                <input type="hidden" name="warehouse_id" value="<?php echo (int)$warehouseId; ?>">
                <input type="hidden" name="period_ym" value="<?php echo h($periodYm); ?>">
                <button type="submit" class="cc-btn cc-btn-danger">
                    <i class="fa-solid fa-lock-open"></i> เปิดงวดนี้กลับคืน
                </button>
            </form>
            <?php elseif ($canClose && !$closed && !$periodEnded): ?>
            <span class="text-xs fl-t-sub no-print"><i class="fa-solid fa-circle-info"></i> ปิดงวดยังไม่ได้เพราะเดือนนี้ยังไม่สิ้นสุด</span>
            <?php elseif ($canClose && !$closed && !$isNextToClose): ?>
            <span class="text-xs fl-t-sub no-print"><i class="fa-solid fa-circle-info"></i> ต้องปิดงวดก่อนหน้าของคลังนี้เรียงตามลำดับเดือนก่อน</span>
            <?php endif; ?>
        </div>
    </section>

    <!-- ============= ตารางสรุปยอดรายวัสดุของงวดนี้ + สวิตช์มุมมองมูลค่าบาท ============= -->
    <section class="fl-box">
        <div class="fl-box-head flex-wrap gap-3">
            <div>
                <h3><i class="fa-solid fa-book fl-t-brand"></i> สรุปความเคลื่อนไหววัสดุ — <?php echo h($activeWhObj['name_th']); ?> (<?php echo count($rows); ?> รายการ)</h3>
                <p class="text-xs fl-t-sub mt-0.5 no-print">คลิกรหัสวัสดุเพื่อเปิดตารางเดินสะพัด (Stock Card) และคลิกเลขที่เอกสารเพื่อเปิดเอกสารต้นทาง</p>
            </div>
            <div class="flex flex-wrap items-center gap-2 no-print">
                <div class="fl-segmented" id="ldgViewToggle" role="group" aria-label="สลับมุมมองจำนวนและมูลค่า">
                    <button type="button" data-view="qty" class="<?php echo $viewMode === 'qty' ? 'fl-on' : ''; ?>">จำนวนหน่วย</button>
                    <button type="button" data-view="value" class="<?php echo $viewMode === 'value' ? 'fl-on' : ''; ?>">จำนวน + มูลค่า (บาท)</button>
                </div>
                <?php if (!empty($rows)): ?>
                <input type="search" id="ldgSearchInput" class="cc-input" style="width: 14rem;" placeholder="ค้นหารหัสหรือชื่อวัสดุ...">
                <?php endif; ?>
            </div>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[960px] <?php echo $viewMode === 'value' ? 'show-value-cols' : 'hide-value-cols'; ?>" id="ldgSummaryTable">
                <thead>
                    <tr>
                        <th>รหัส</th>
                        <th>ชื่อวัสดุ</th>
                        <th>หน่วย</th>
                        <th class="fl-num">ยกมา</th>
                        <th class="fl-num ldg-val-col">มูลค่ายกมา</th>
                        <th class="fl-num">รับเข้า</th>
                        <th class="fl-num ldg-val-col">มูลค่ารับ</th>
                        <th class="fl-num">เบิกจ่าย</th>
                        <th class="fl-num ldg-val-col">มูลค่าจ่าย</th>
                        <th class="fl-num">ปรับปรุง/โอน</th>
                        <th class="fl-num ldg-val-col">มูลค่าปรับ/โอน</th>
                        <th class="fl-num">คงเหลือ</th>
                        <th class="fl-num ldg-val-col">มูลค่าคงเหลือ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                    <tr><td colspan="13">
                        <div class="fl-empty">
                            <i class="fa-solid fa-inbox"></i>
                            <b>ไม่มีรายการเคลื่อนไหว</b>
                            <p>ไม่มีวัสดุที่มีความเคลื่อนไหวหรือยอดคงเหลือยกมาในคลังและงวดนี้</p>
                        </div>
                    </td></tr>
                    <?php else: foreach ($rows as $row):
                        $code     = (string)($row['material_code'] ?: ('#' . (int)$row['material_id']));
                        $name     = (string)($row['material_name'] ?: '(ไม่พบข้อมูลวัสดุ)');
                        $unit     = (string)($row['unit_name'] ?: '-');
                        $adjusted = (float)$row['adjusted_qty'];
                        $adjColor = $adjusted < 0 ? 'var(--danger-soft-ink)' : ($adjusted > 0 ? 'var(--warn-soft-ink)' : 'var(--ink)');
                    ?>
                    <tr data-search="<?php echo h(mb_strtolower($code . ' ' . $name, 'UTF-8')); ?>">
                        <td class="font-semibold fl-t-strong pm-num">
                            <a href="<?php echo h($ldgUrl(['material_id' => (int)$row['material_id']])); ?>#ldgDrillSection"
                               class="fl-t-brand hover:underline inline-flex items-center gap-1" title="ดูบัญชีเดินสะพัดของวัสดุนี้">
                                <?php echo h($code); ?>
                                <i class="fa-solid fa-magnifying-glass-chart text-[11px] no-print" style="opacity: 0.7;"></i>
                            </a>
                        </td>
                        <td><?php echo h($name); ?></td>
                        <td class="fl-t-sub"><?php echo h($unit); ?></td>
                        <td class="pm-num-r"><?php echo h(formatQty($row['opening_qty'])); ?></td>
                        <td class="pm-num-r ldg-val-col fl-t-sub"><?php echo number_format((float)($row['opening_value'] ?? 0), 2); ?></td>
                        <td class="pm-num-r"><?php echo h(formatQty($row['received_qty'])); ?></td>
                        <td class="pm-num-r ldg-val-col fl-t-sub"><?php echo number_format((float)($row['received_value'] ?? 0), 2); ?></td>
                        <td class="pm-num-r"><?php echo h(formatQty($row['issued_qty'])); ?></td>
                        <td class="pm-num-r ldg-val-col fl-t-sub"><?php echo number_format((float)($row['issued_value'] ?? 0), 2); ?></td>
                        <td class="pm-num-r font-semibold" style="color: <?php echo $adjColor; ?>;">
                            <?php echo ($adjusted > 0 ? '+' : '') . h(formatQty($adjusted)); ?>
                        </td>
                        <td class="pm-num-r ldg-val-col fl-t-sub"><?php echo number_format((float)($row['adjusted_value'] ?? 0), 2); ?></td>
                        <td class="pm-num-r font-bold fl-t-strong"><?php echo h(formatQty($row['closing_qty'])); ?></td>
                        <td class="pm-num-r ldg-val-col font-bold fl-t-strong"><?php echo number_format((float)($row['closing_value'] ?? 0), 2); ?></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
                <?php if (!empty($rows)): ?>
                <tfoot>
                    <tr class="font-semibold fl-t-strong" style="background: var(--sunken); border-top: 2px solid var(--border);">
                        <td colspan="3">รวมทั้งสิ้น (<?php echo count($rows); ?> รายการ)</td>
                        <td class="pm-num-r"><?php echo h(formatQty($totals['opening_qty'])); ?></td>
                        <td class="pm-num-r ldg-val-col"><?php echo number_format((float)$totals['opening_value'], 2); ?></td>
                        <td class="pm-num-r"><?php echo h(formatQty($totals['received_qty'])); ?></td>
                        <td class="pm-num-r ldg-val-col"><?php echo number_format((float)$totals['received_value'], 2); ?></td>
                        <td class="pm-num-r"><?php echo h(formatQty($totals['issued_qty'])); ?></td>
                        <td class="pm-num-r ldg-val-col"><?php echo number_format((float)$totals['issued_value'], 2); ?></td>
                        <td class="pm-num-r"><?php echo h(formatQty($totals['adjusted_qty'])); ?></td>
                        <td class="pm-num-r ldg-val-col"><?php echo number_format((float)$totals['adjusted_value'], 2); ?></td>
                        <td class="pm-num-r"><?php echo h(formatQty($totals['closing_qty'])); ?></td>
                        <td class="pm-num-r ldg-val-col"><?php echo number_format((float)$totals['closing_value'], 2); ?></td>
                    </tr>
                </tfoot>
                <?php endif; ?>
            </table>
        </div>
    </section>

    <!-- ============= รายการเดินสะพัดรายครั้งของวัสดุที่เลือก (Drill-down Stock Card) ============= -->
    <?php if ($drillMaterial !== null):
        $txnTypeLabels = [
            'receive'      => ['label' => 'รับเข้าคลัง',     'tone' => 'fl-tone-ok'],
            'issue'        => ['label' => 'เบิกจ่าย',        'tone' => 'fl-tone-info'],
            'return'       => ['label' => 'รับคืนวัสดุ',      'tone' => 'fl-tone-ok'],
            'adjust'       => ['label' => 'ปรับยอดตรวจนับ',  'tone' => 'fl-tone-warn'],
            'dispose'      => ['label' => 'ตัดจำหน่าย',      'tone' => 'fl-tone-bad'],
            'count'        => ['label' => 'ตรวจนับ',         'tone' => 'fl-tone-neutral'],
            'transfer_out' => ['label' => 'โอนออกระหว่างคลัง', 'tone' => 'fl-tone-warn'],
            'transfer_in'  => ['label' => 'รับโอนระหว่างคลัง', 'tone' => 'fl-tone-brand'],
        ];
    ?>
    <section id="ldgDrillSection" class="fl-box">
        <div class="fl-box-head">
            <div>
                <h3>
                    <i class="fa-solid fa-list-ul fl-t-brand"></i>
                    บัญชีเดินสะพัด (Stock Card): <span class="pm-num"><?php echo h($drillMaterial['code']); ?></span> — <?php echo h($drillMaterial['name']); ?>
                </h3>
                <p class="text-xs fl-t-sub mt-0.5">
                    คลัง <?php echo h($activeWhObj['name_th']); ?> · งวด <?php echo h($periodThLabel); ?> (<?php echo count($drillEntries); ?> รายการเคลื่อนไหว)
                </p>
            </div>
            <a href="<?php echo h($ldgUrl(['material_id' => null])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm no-print">
                <i class="fa-solid fa-xmark"></i> ปิดรายละเอียด
            </a>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[920px]">
                <thead>
                    <tr>
                        <th>วันที่</th>
                        <th>ประเภทรายการ</th>
                        <th>เลขที่เอกสาร</th>
                        <th>เลขล็อต (Lot)</th>
                        <th class="fl-num">เปลี่ยนแปลง</th>
                        <th class="fl-num">คงเหลือในคลังนี้</th>
                        <th class="fl-num">ต้นทุน/หน่วย</th>
                        <th>หมายเหตุ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($drillEntries)): ?>
                    <tr><td colspan="8">
                        <div class="fl-empty"><i class="fa-solid fa-inbox"></i><p>ไม่มีรายการเคลื่อนไหวของวัสดุนี้ในคลังและงวดที่เลือก</p></div>
                    </td></tr>
                    <?php else: foreach ($drillEntries as $de):
                        $chgCmp = bccomp(bcadd((string)$de['qty_change'], '0', 3), '0', 3);
                        $tMeta  = $txnTypeLabels[$de['txn_type']] ?? ['label' => $de['txn_type'], 'tone' => 'fl-tone-neutral'];
                        $docUrl = ldgRefDocUrl((string)($de['ref_type'] ?? ''), (int)($de['ref_id'] ?? 0));
                        $lotObj = !empty($de['lot_id']) ? ($drillLotMap[(int)$de['lot_id']] ?? null) : null;
                        $whBal  = $de['wh_balance_after'] ?? $de['balance_after'];
                    ?>
                    <tr>
                        <td class="pm-num"><?php echo h(thaiDate($de['txn_date'], false)); ?></td>
                        <td><span class="fl-status <?php echo h($tMeta['tone']); ?>"><?php echo h($tMeta['label']); ?></span></td>
                        <td class="font-semibold fl-t-strong pm-num">
                            <?php if ($docUrl !== null): ?>
                            <a href="<?php echo h($docUrl); ?>" class="fl-t-brand hover:underline inline-flex items-center gap-1">
                                <?php echo h($de['doc_no'] ?: ($de['ref_type'] . ' #' . (int)$de['ref_id'])); ?>
                                <i class="fa-solid fa-arrow-up-right-from-square text-[10px] no-print"></i>
                            </a>
                            <?php else: ?>
                            <?php echo h($de['doc_no'] ?? '-'); ?>
                            <?php endif; ?>
                        </td>
                        <td class="pm-num text-xs fl-t-sub">
                            <?php echo $lotObj !== null ? h($lotObj['lot_no'] ?: ('LOT#' . (int)$de['lot_id'])) : (!empty($de['lot_id']) ? ('LOT#' . (int)$de['lot_id']) : '-'); ?>
                        </td>
                        <td class="pm-num-r font-bold" style="color: <?php echo $chgCmp < 0 ? 'var(--danger-soft-ink)' : 'var(--ok-soft-ink)'; ?>;">
                            <?php echo ($chgCmp > 0 ? '+' : '') . h(formatQty($de['qty_change'])); ?>
                        </td>
                        <td class="pm-num-r font-semibold"><?php echo h(formatQty($whBal)); ?></td>
                        <td class="pm-num-r fl-t-sub"><?php echo number_format((float)$de['unit_cost'], 4); ?></td>
                        <td class="fl-t-sub text-xs"><?php echo h($de['note'] ?? '-'); ?></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

    <?php endif; ?>
</div>

<script>
(function () {
    // สลับมุมมอง จำนวนหน่วย vs จำนวน + มูลค่า (บาท) แบบทันที
    var toggleWrap = document.getElementById('ldgViewToggle');
    var sumTable   = document.getElementById('ldgSummaryTable');
    var formViewIn = document.getElementById('ldgFormViewInput');
    if (toggleWrap && sumTable) {
        toggleWrap.querySelectorAll('button[data-view]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var mode = btn.getAttribute('data-view');
                toggleWrap.querySelectorAll('button[data-view]').forEach(function (b) {
                    b.classList.toggle('fl-on', b === btn);
                });
                var showVal = (mode === 'value');
                sumTable.classList.toggle('show-value-cols', showVal);
                sumTable.classList.toggle('hide-value-cols', !showVal);
                if (formViewIn) { formViewIn.value = mode; }
                try {
                    var u = new URL(window.location.href);
                    u.searchParams.set('view', mode);
                    window.history.replaceState({}, '', u.toString());
                } catch (e) {}
            });
        });
    }

    var ldgSearch = document.getElementById('ldgSearchInput');
    if (ldgSearch) {
        ldgSearch.addEventListener('input', function () {
            var q = ldgSearch.value.trim().toLowerCase();
            document.querySelectorAll('#ldgSummaryTable tbody tr[data-search]').forEach(function (tr) {
                tr.style.display = (q === '' || tr.getAttribute('data-search').indexOf(q) !== -1) ? '' : 'none';
            });
        });
    }

    var drillEl = document.getElementById('ldgDrillSection');
    if (drillEl) {
        drillEl.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
    }

    ['ldgCloseForm', 'ldgReopenForm'].forEach(function (id) {
        var form = document.getElementById(id);
        if (!form) { return; }
        form.addEventListener('submit', function (e) {
            if (form.dataset.confirmed === '1') { return; }
            e.preventDefault();
            window.pmConfirm(form.getAttribute('data-confirm-msg') || 'ยืนยันการดำเนินการ?', {
                title: form.getAttribute('data-confirm-title') || 'ยืนยัน',
                confirmText: form.getAttribute('data-confirm-btn') || 'ยืนยัน',
                danger: form.getAttribute('data-danger') === '1'
            }).then(function (ok) {
                if (!ok) { return; }
                form.dataset.confirmed = '1';
                var btn = form.querySelector('button[type=submit]');
                if (btn) {
                    btn.disabled = true;
                    btn.innerHTML = '<i class="fa-solid fa-circle-notch fa-spin"></i> กำลังดำเนินการ...';
                }
                form.submit();
            });
        });
    });
})();
</script>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
