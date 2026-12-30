<?php
// public/pm/inventory/count.php — เริ่มรอบตรวจนับสต็อก + กรอกผลนับ (รองรับแยกคลัง, กรองชั้นวาง, คณะกรรมการ, Blind Count, สแกนบาร์โค้ด และเหตุผลผลต่าง)
//
// โหลดข้อมูลและตั้ง http_response_code() ทั้งหมดก่อน include header.php เสมอ
$pageTitle = 'ตรวจนับสต็อก';
require __DIR__ . '/../../../src/init.php';

requirePermission('inventory.material.manage');

require_once __DIR__ . '/../../../src/modules/inventory/stock_counts.php';
require_once __DIR__ . '/../../../src/modules/inventory/warehouses.php';
require_once __DIR__ . '/../../../src/modules/inventory/materials.php';
require_once __DIR__ . '/../../../src/modules/inventory/lots.php';
require_once __DIR__ . '/../../../src/modules/procurement/committees.php';
require_once __DIR__ . '/../../../src/modules/shared/master_data.php';

if (is_file(__DIR__ . '/_warehouse_bar.php')) {
    require_once __DIR__ . '/_warehouse_bar.php';
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId  = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$countId = isset($_GET['count_id']) ? (int)$_GET['count_id'] : 0;

$isGlobalWh        = hasGlobalWarehouseAccess($userId);
$allowedWarehouses = userAllowedWarehouses($userId, 'inventory.material.manage');
$noWarehouseAccess = !$isGlobalWh && empty($allowedWarehouses);

$warehouseById = [];
foreach (warehouseList(['active_only' => true]) as $w) {
    $warehouseById[(int)$w['id']] = $w;
}

$defaultWhId = 0;
if (!$noWarehouseAccess) {
    $candWh = (int)(activeWarehouseId($userId) ?? 0);
    if ($candWh > 0 && canOnWarehouse('inventory.material.manage', $candWh, $userId)) {
        $defaultWhId = $candWh;
    } elseif (!empty($allowedWarehouses)) {
        $defaultWhId = (int)$allowedWarehouses[0]['id'];
    }
}

$error      = null;
$successMsg = $_SESSION['cnt_success'] ?? null;
unset($_SESSION['cnt_success']);

// ---------------------------------------------------------------------------
// รับ POST (start / save_results / finalize) ก่อน include header.php เสมอ
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken()) {
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
        if ($action !== 'start') {
            $countId = (int)($_POST['count_id'] ?? 0);
        }
    } elseif ($action === 'start') {
        try {
            $targetWhId = (int)($_POST['warehouse_id'] ?? $defaultWhId);
            if (!canOnWarehouse('inventory.material.manage', $targetWhId, $userId)) {
                throw new RuntimeException('คุณไม่มีสิทธิ์เริ่มรอบตรวจนับสต็อกในคลังวัสดุที่เลือก');
            }

            $autoSelect = !empty($_POST['auto_select_lots']);
            $rawLotIds  = is_array($_POST['lot_ids'] ?? null) ? $_POST['lot_ids'] : [];
            $lotIds     = $autoSelect ? [] : array_values(array_unique(array_filter(array_map('intval', $rawLotIds), fn($v) => $v > 0)));

            $header = [
                'warehouse_id'     => $targetWhId,
                'count_date'       => $_POST['count_date'] ?? '',
                'location_filter'  => $_POST['location_filter'] ?? null,
                'committee_id'     => !empty($_POST['committee_id']) ? (int)$_POST['committee_id'] : null,
                'is_blind_count'   => !empty($_POST['is_blind_count']) ? 1 : 0,
                'auto_select_lots' => $autoSelect,
                'note'             => $_POST['note'] ?? null,
            ];
            $newCountId = startStockCount($header, $lotIds, $userId);

            header('Location: ' . publicUrl('pm/inventory/count?count_id=' . $newCountId));
            exit;
        } catch (PDOException $e) {
            error_log('count.php (start): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('count.php (start): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'save_results') {
        $countId    = (int)($_POST['count_id'] ?? 0);
        $rawQty     = $_POST['qty_actual'] ?? [];
        $rawReasons = $_POST['variance_reason'] ?? [];
        $savedCount = 0;
        $rowErrors  = [];

        $chkCnt = stockCountGet($countId);
        if ($chkCnt === null) {
            $error = 'ไม่พบรอบตรวจนับที่ระบุ';
        } elseif (!canOnWarehouse('inventory.material.manage', (int)($chkCnt['warehouse_id'] ?? 1), $userId)) {
            $error = 'คุณไม่มีสิทธิ์บันทึกผลตรวจนับในคลังวัสดุนี้';
        } else {
            if (is_array($rawQty)) {
                foreach ($rawQty as $itemId => $rawVal) {
                    $val = trim((string)$rawVal);
                    if ($val === '') {
                        continue;
                    }
                    $reasonVal = is_array($rawReasons) && array_key_exists($itemId, $rawReasons)
                        ? (string)$rawReasons[$itemId]
                        : null;
                    try {
                        recordCountResult($countId, (int)$itemId, $val, $reasonVal);
                        $savedCount++;
                    } catch (PDOException $e) {
                        error_log('count.php (save_results item=' . $itemId . '): ' . $e->getMessage());
                        $rowErrors[] = "แถวรหัส {$itemId}: เกิดข้อผิดพลาดที่ไม่คาดคิด";
                    } catch (InvalidArgumentException | RuntimeException $e) {
                        $rowErrors[] = "แถวรหัส {$itemId}: " . $e->getMessage();
                    } catch (Throwable $e) {
                        error_log('count.php (save_results item=' . $itemId . '): ' . $e->getMessage());
                        $rowErrors[] = "แถวรหัส {$itemId}: เกิดข้อผิดพลาดที่ไม่คาดคิด";
                    }
                }
            }

            if ($rowErrors) {
                $error = "บันทึกผลนับสำเร็จ {$savedCount} แถว แต่มีข้อผิดพลาด " . count($rowErrors) . " แถว: "
                    . implode(' / ', $rowErrors);
            } else {
                $_SESSION['cnt_success'] = "บันทึกผลตรวจนับเรียบร้อยแล้ว ({$savedCount} รายการ)";
                header('Location: ' . publicUrl('pm/inventory/count?count_id=' . $countId));
                exit;
            }
        }
    } elseif ($action === 'finalize') {
        $countId = (int)($_POST['count_id'] ?? 0);
        try {
            $chkCnt = stockCountGet($countId);
            if ($chkCnt === null) {
                throw new InvalidArgumentException("ไม่พบรอบตรวจนับรหัส {$countId}");
            }
            if (!canOnWarehouse('inventory.material.manage', (int)($chkCnt['warehouse_id'] ?? 1), $userId)) {
                throw new RuntimeException('คุณไม่มีสิทธิ์ปิดรอบตรวจนับของคลังวัสดุนี้');
            }
            finalizeStockCount($countId, $userId);

            header('Location: ' . publicUrl('pm/inventory/count_view?id=' . $countId));
            exit;
        } catch (PDOException $e) {
            error_log('count.php (finalize): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('count.php (finalize): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } else {
        $error = 'คำสั่งไม่ถูกต้อง';
    }
}

// =============================================================================
// โหลดข้อมูล + ตั้ง http_response_code() ทั้งหมดก่อน include header.php เสมอ
// =============================================================================
$count            = null;
$forbidden        = false;
$loadError        = null;
$categories       = [];
$committees       = [];
$existingCounts   = [];
$candidateLots    = [];
$filterApplied    = false;

$selectedWhId     = isset($_GET['warehouse_id']) && (int)$_GET['warehouse_id'] > 0
    ? (int)$_GET['warehouse_id'] : $defaultWhId;
if ($selectedWhId > 0 && !canOnWarehouse('inventory.material.manage', $selectedWhId, $userId)) {
    $selectedWhId = $defaultWhId;
}
$filterCategoryId = isset($_GET['category_id']) ? trim((string)$_GET['category_id']) : '';
$filterLocation   = isset($_GET['location_filter']) ? trim((string)$_GET['location_filter']) : '';
$filterSearch     = isset($_GET['search']) ? trim((string)$_GET['search']) : '';
$includeZero      = !empty($_GET['include_zero']);

if ($countId <= 0 && !$noWarehouseAccess) {
    try {
        $categories     = masterList('material_categories', true);
        $committees     = committeeList(['status' => 'active']);
        $existingCounts = stockCountList([
            'warehouse_id' => isset($_GET['warehouse_id']) && (int)$_GET['warehouse_id'] > 0 && canOnWarehouse('inventory.material.manage', (int)$_GET['warehouse_id'], $userId)
                ? (int)$_GET['warehouse_id'] : null,
            'limit'        => 35,
        ]);
        if (!$isGlobalWh) {
            $existingCounts = array_values(array_filter(
                $existingCounts,
                fn($ec) => canOnWarehouse('inventory.material.manage', (int)($ec['warehouse_id'] ?? 0), $userId)
            ));
        }
    } catch (PDOException $e) {
        error_log('count.php (load master): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดข้อมูลตั้งต้นของระบบตรวจนับได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }

    $filterApplied = isset($_GET['find_lots']) || $filterCategoryId !== '' || $filterLocation !== '' || $filterSearch !== '';

    if ($filterApplied && $loadError === null) {
        try {
            $sql = "SELECT ml.id AS lot_id, ml.lot_no, ml.expiry_date, ml.qty_remaining,
                           m.code AS material_code, m.name AS material_name,
                           u.name_th AS unit_name,
                           COALESCE(wm.bin_location, m.location, '') AS bin_location
                    FROM `material_lots` ml
                    JOIN `materials` m ON m.id = ml.material_id
                    LEFT JOIN `units` u ON u.id = m.unit_id
                    LEFT JOIN `warehouse_materials` wm ON wm.warehouse_id = ml.warehouse_id AND wm.material_id = ml.material_id
                    WHERE ml.warehouse_id = ? AND m.deleted_at IS NULL AND m.is_active = 1";
            $vals = [$selectedWhId];

            if (!$includeZero) {
                $sql .= " AND ml.qty_remaining > 0";
            }
            if ($filterCategoryId !== '') {
                $sql .= " AND m.category_id = ?";
                $vals[] = (int)$filterCategoryId;
            }
            if ($filterLocation !== '') {
                $sql .= " AND COALESCE(wm.bin_location, m.location, '') LIKE ?";
                $vals[] = '%' . $filterLocation . '%';
            }
            if ($filterSearch !== '') {
                $sql .= " AND (m.code LIKE ? OR m.name LIKE ? OR ml.lot_no LIKE ?)";
                $lk = '%' . $filterSearch . '%';
                array_push($vals, $lk, $lk, $lk);
            }
            $sql .= " ORDER BY COALESCE(wm.bin_location, m.location, ''), m.code ASC, ml.expiry_sort ASC, ml.id ASC LIMIT 400";
            $cStmt = $pdo->prepare($sql);
            $cStmt->execute($vals);
            $candidateLots = $cStmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('count.php (load candidate lots): ' . $e->getMessage());
            $loadError = 'ไม่สามารถโหลดรายการล็อตได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
            $candidateLots = [];
        }
    }
} elseif ($countId > 0) {
    try {
        $count = stockCountGet($countId);
    } catch (PDOException $e) {
        error_log('count.php (load count): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดรอบตรวจนับนี้ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }

    if ($loadError === null && $count === null) {
        http_response_code(404);
    } elseif ($count !== null && !canOnWarehouse('inventory.material.manage', (int)($count['warehouse_id'] ?? 1), $userId)) {
        http_response_code(403);
        $forbidden = true;
    }
}

$countedProgress = 0;
$totalLotsCount  = ($count !== null) ? count($count['items']) : 0;
$isBlindCount    = ($count !== null && (int)($count['is_blind_count'] ?? 0) === 1);
$canSupervisorReveal = hasGlobalWarehouseAccess($userId);

if ($count !== null) {
    foreach ($count['items'] as $ci) {
        if ($ci['qty_actual'] !== null) {
            $countedProgress++;
        }
    }
}

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .cnt-scan-match {
        background: color-mix(in srgb, var(--ok-soft-bg) 55%, transparent);
    }
    .cnt-blind-col {
        display: <?php echo ($isBlindCount) ? 'none' : 'table-cell'; ?>;
    }
    table.is-supervisor-revealed .cnt-blind-col {
        display: table-cell !important;
    }
</style>

<?php if ($countId <= 0): ?>
<!-- =====================================================================
     โหมดที่ 1: เริ่มรอบตรวจนับใหม่ (แยกคลัง + โซนชั้นวาง + คณะกรรมการ + Blind Count)
     ===================================================================== -->
<div class="pm-th space-y-6">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'คลังวัสดุ', 'href' => publicUrl('pm/inventory/index')],
        ['label' => 'ตรวจนับสต็อก'],
    ]); ?>

    <?php if (function_exists('renderWarehouseContextBar')): ?>
        <?php echo renderWarehouseContextBar(['allow_all' => true]); ?>
    <?php endif; ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ตรวจนับสต็อกวัสดุคงคลัง</h2>
            <p class="text-sm fl-t-sub mt-0.5">แยกตรวจนับรายคลังและโซนที่เก็บ รองรับผูกคณะกรรมการตรวจนับพัสดุประจำปี และโหมดปิดยอดระบบ (Blind Count)</p>
        </div>
        <a href="<?php echo h(publicUrl('pm/inventory/index')); ?>" class="cc-btn cc-btn-ghost">
            <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกคลังวัสดุ
        </a>
    </div>

    <?php if ($successMsg !== null): echo renderFlash('ok', $successMsg); endif; ?>
    <?php if ($error !== null): echo renderFlash('bad', $error); endif; ?>
    <?php if ($loadError !== null): echo renderFlash('bad', $loadError); endif; ?>

    <?php if ($noWarehouseAccess): ?>
    <section class="fl-box">
        <div class="fl-empty">
            <i class="fa-solid fa-warehouse"></i>
            <b>ยังไม่ได้รับมอบสิทธิ์ประจำคลังวัสดุ</b>
            <p>บัญชีของคุณยังไม่ได้รับมอบหมายสิทธิ์ตรวจนับสต็อกประจำคลังใด กรุณาติดต่อหัวหน้าพัสดุหรือผู้ดูแลระบบเพื่อกำหนดสิทธิ์ประจำคลัง</p>
        </div>
    </section>
    <?php else: ?>
    <!-- ============= รายการรอบตรวจนับที่มีอยู่ ============= -->
    <?php if ($loadError === null && !empty($existingCounts)): ?>
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-clipboard-check fl-t-brand"></i> รอบตรวจนับสต็อกล่าสุด (<?php echo count($existingCounts); ?>)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[780px]">
                <thead>
                    <tr>
                        <th>รอบ / เลขที่เอกสาร</th>
                        <th>คลังวัสดุ</th>
                        <th>วันที่ตรวจนับ</th>
                        <th>รูปแบบ</th>
                        <th>สถานะ</th>
                        <th class="fl-num">ความคืบหน้า</th>
                        <th class="text-right">ดำเนินการ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($existingCounts as $ec):
                        $isDraft = ($ec['status'] === 'draft');
                        $ecWhId = (int)($ec['warehouse_id'] ?? 1);
                        $canManageRow = canOnWarehouse('inventory.material.manage', $ecWhId, $userId);
                    ?>
                    <tr>
                        <td class="font-semibold fl-t-strong pm-num">
                            <?php echo $ec['doc_no'] ? h($ec['doc_no']) : ('#' . (int)$ec['id']); ?>
                        </td>
                        <td>
                            <span class="text-xs font-semibold fl-t-strong"><?php echo h($ec['warehouse_name'] ?? 'คลังพัสดุกลาง'); ?></span>
                            <?php if (!empty($ec['location_filter'])): ?>
                                <span class="text-xs fl-t-sub block">โซน: <?php echo h($ec['location_filter']); ?></span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo h(thaiDate($ec['count_date'], false)); ?></td>
                        <td>
                            <?php if ((int)($ec['is_blind_count'] ?? 0) === 1): ?>
                                <span class="fl-status fl-tone-info"><i class="fa-solid fa-eye-slash"></i> Blind Count</span>
                            <?php else: ?>
                                <span class="text-xs fl-t-sub">ปกติ</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($isDraft): ?>
                            <span class="fl-status fl-tone-warn"><i class="fa-solid fa-pen"></i> ร่าง</span>
                            <?php else: ?>
                            <span class="fl-status fl-tone-ok"><i class="fa-solid fa-lock"></i> ปิดรอบแล้ว</span>
                            <?php endif; ?>
                        </td>
                        <td class="pm-num-r font-semibold"><?php echo (int)$ec['counted_lots']; ?> / <?php echo (int)$ec['total_lots']; ?></td>
                        <td class="text-right whitespace-nowrap">
                            <?php if ($isDraft && $canManageRow): ?>
                            <a href="<?php echo h(publicUrl('pm/inventory/count?count_id=' . (int)$ec['id'])); ?>" class="cc-btn cc-btn-primary cc-btn-sm">
                                <i class="fa-solid fa-pen"></i> กรอกผลต่อ
                            </a>
                            <?php elseif (!$isDraft): ?>
                            <a href="<?php echo h(publicUrl('pm/inventory/count_view?id=' . (int)$ec['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                                <i class="fa-solid fa-eye"></i> ดูผลตรวจนับ
                            </a>
                            <?php else: ?>
                            <span class="text-xs fl-t-sub">นอกขอบเขตคลัง</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

    <!-- ============= ขั้นที่ 1: เลือกคลังและกรองล็อตที่จะตรวจนับ ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-filter fl-t-brand"></i> เลือกคลังและเงื่อนไขค้นหาล็อตเพื่อเริ่มรอบตรวจนับใหม่</h3>
        </div>
        <div class="fl-box-body">
            <form method="GET" action="<?php echo h(publicUrl('pm/inventory/count')); ?>" class="grid grid-cols-1 sm:grid-cols-12 gap-3 items-end">
                <input type="hidden" name="find_lots" value="1">
                <div class="sm:col-span-3 fl-field">
                    <label class="cc-label" for="cntWh">คลังวัสดุ <span style="color:var(--danger-bg);">*</span></label>
                    <select id="cntWh" name="warehouse_id" class="cc-select" required>
                        <?php foreach ($allowedWarehouses as $w): ?>
                        <option value="<?php echo (int)$w['id']; ?>" <?php echo $selectedWhId === (int)$w['id'] ? 'selected' : ''; ?>>
                            <?php echo h($w['code'] . ' — ' . $w['name_th']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="sm:col-span-3 fl-field">
                    <label class="cc-label" for="cntCategory">หมวดวัสดุ</label>
                    <select id="cntCategory" name="category_id" class="cc-select">
                        <option value="">-- ทุกหมวดในคลังนี้ --</option>
                        <?php foreach ($categories as $cat): ?>
                        <option value="<?php echo (int)$cat['id']; ?>" <?php echo ((string)$cat['id'] === $filterCategoryId) ? 'selected' : ''; ?>>
                            <?php echo h($cat['name_th']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="sm:col-span-2 fl-field">
                    <label class="cc-label" for="cntLoc">โซน / ชั้นวาง</label>
                    <input type="text" id="cntLoc" name="location_filter" class="cc-input"
                           value="<?php echo h($filterLocation); ?>" placeholder="เช่น ชั้น A1, ตู้เย็น">
                </div>
                <div class="sm:col-span-2 fl-field">
                    <label class="cc-label" for="cntSearch">รหัส / ชื่อ / เลขล็อต</label>
                    <input type="text" id="cntSearch" name="search" class="cc-input"
                           value="<?php echo h($filterSearch); ?>" placeholder="พิมพ์คำค้น...">
                </div>
                <div class="sm:col-span-2 flex items-center gap-2">
                    <button type="submit" class="cc-btn cc-btn-primary flex-1">
                        <i class="fa-solid fa-magnifying-glass"></i> ดึงล็อต
                    </button>
                    <?php if ($filterApplied): ?>
                    <a href="<?php echo h(publicUrl('pm/inventory/count')); ?>" class="cc-btn cc-btn-ghost" title="ล้างตัวกรอง">
                        <i class="fa-solid fa-rotate-left"></i>
                    </a>
                    <?php endif; ?>
                </div>
                <div class="sm:col-span-12">
                    <label class="text-xs fl-t inline-flex items-center gap-2 cursor-pointer">
                        <input type="checkbox" name="include_zero" value="1" <?php echo $includeZero ? 'checked' : ''; ?> class="w-4 h-4 rounded border fl-bd">
                        รวมล็อตที่ยอดคงเหลือในระบบเป็น 0
                    </label>
                </div>
            </form>
        </div>
    </section>

    <?php if (!$filterApplied): ?>
    <section class="fl-box">
        <div class="fl-empty">
            <i class="fa-solid fa-warehouse"></i>
            <b>เลือกคลังและกด &ldquo;ดึงล็อต&rdquo; เพื่อเริ่มรอบตรวจนับ</b>
            <p>สามารถดึงเฉพาะโซนชั้นวาง เฉพาะหมวด หรือดึงทุกล็อตที่มีของเหลือในคลังนั้นได้ทันที</p>
        </div>
    </section>
    <?php elseif ($loadError === null && empty($candidateLots)): ?>
    <section class="fl-box">
        <div class="fl-empty">
            <i class="fa-solid fa-inbox"></i>
            <b>ไม่พบล็อตตามเงื่อนไขในคลังที่เลือก</b>
            <p>คลังนี้อาจยังไม่มีล็อตคงเหลือในหมวดหรือโซนที่ระบุ</p>
        </div>
    </section>
    <?php elseif ($loadError === null): ?>
    <!-- ============= ฟอร์มตั้งค่าและเริ่มรอบตรวจนับใหม่ ============= -->
    <form method="POST" id="cntStartForm" action="<?php echo h(publicUrl('pm/inventory/count')); ?>" class="space-y-6">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" value="start">
        <input type="hidden" name="warehouse_id" value="<?php echo (int)$selectedWhId; ?>">
        <input type="hidden" name="location_filter" value="<?php echo h($filterLocation); ?>">

        <section class="fl-box">
            <div class="fl-box-head">
                <h3>
                    <i class="fa-solid fa-boxes-stacked fl-t-brand"></i>
                    ล็อตใน <?php echo h($warehouseById[$selectedWhId]['name_th'] ?? 'คลัง'); ?> ที่พบ (<?php echo count($candidateLots); ?> ล็อต)
                </h3>
                <label class="text-sm fl-t flex items-center gap-2 cursor-pointer font-semibold">
                    <input type="checkbox" id="cntSelectAll" checked class="w-4 h-4 rounded border fl-bd"> เลือกทั้งหมด
                </label>
            </div>
            <div class="fl-table-wrap" style="max-height: 24rem; overflow-y: auto;">
                <table class="fl-table min-w-[780px]">
                    <thead>
                        <tr>
                            <th>เลือก</th>
                            <th>ชั้นวาง / โซน</th>
                            <th>รหัส</th>
                            <th>ชื่อวัสดุ</th>
                            <th>เลขล็อต</th>
                            <th>วันหมดอายุ</th>
                            <th class="fl-num">ยอดคงเหลือระบบ</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($candidateLots as $cl): ?>
                        <tr>
                            <td>
                                <input type="checkbox" checked class="cnt-lot-checkbox w-4 h-4 rounded border fl-bd" name="lot_ids[]" value="<?php echo (int)$cl['lot_id']; ?>">
                            </td>
                            <td class="text-xs fl-t-sub"><?php echo $cl['bin_location'] !== '' ? h($cl['bin_location']) : '-'; ?></td>
                            <td class="font-semibold fl-t-strong pm-num"><?php echo h($cl['material_code']); ?></td>
                            <td><?php echo h($cl['material_name']); ?></td>
                            <td class="fl-t-sub pm-num"><?php echo h($cl['lot_no'] ?? '-'); ?></td>
                            <td class="fl-t-sub"><?php echo !empty($cl['expiry_date']) ? h(thaiDate($cl['expiry_date'], false)) : '-'; ?></td>
                            <td class="pm-num-r font-semibold"><?php echo h(formatQty($cl['qty_remaining'])); ?> <?php echo h($cl['unit_name'] ?? ''); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-sliders fl-t-brand"></i> ตั้งค่ารอบตรวจนับและคณะกรรมการ</h3>
            </div>
            <div class="fl-box-body grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                <div class="fl-field">
                    <label class="cc-label" for="cntCountDate">วันที่ตรวจนับ <span style="color:var(--danger-bg);">*</span></label>
                    <input type="date" id="cntCountDate" name="count_date" class="cc-input pm-num"
                           value="<?php echo h(date('Y-m-d')); ?>" required>
                </div>
                <div class="fl-field lg:col-span-2">
                    <label class="cc-label" for="cntCommittee">คำสั่งคณะกรรมการตรวจนับพัสดุ (ตามระเบียบฯ ข้อ 213 — ถ้ามี)</label>
                    <select id="cntCommittee" name="committee_id" class="cc-select">
                        <option value="">— ไม่ผูกคณะกรรมการ (ตรวจนับภายในคลังประจำรอบ) —</option>
                        <?php foreach ($committees as $cm): ?>
                        <option value="<?php echo (int)$cm['id']; ?>">
                            <?php echo h($cm['doc_no'] . ' — ' . $cm['committee_type'] . ' (' . mb_strimwidth((string)$cm['purpose'], 0, 45, '...') . ')'); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field sm:col-span-2 lg:col-span-3">
                    <label class="p-3.5 rounded-xl border fl-bd fl-bg-sunken flex items-start gap-3 cursor-pointer">
                        <input type="checkbox" name="is_blind_count" value="1" class="w-4 h-4 mt-1 rounded border fl-bd">
                        <div>
                            <div class="text-sm font-bold fl-t-strong"><i class="fa-solid fa-eye-slash fl-t-brand mr-1"></i> โหมดนับแบบปิดยอดระบบ (Blind Count Mode — แนะนำสำหรับการตรวจนับมาตรฐาน)</div>
                            <p class="text-xs fl-t-sub mt-0.5">ซ่อนยอดคงเหลือในระบบและซ่อนปุ่มลัด &ldquo;กรอกเท่ากับยอดระบบ&rdquo; ระหว่างเดินนับ เพื่อให้ผู้ตรวจนับกรอกตัวเลขจากการนับของจริงบนชั้นวางเท่านั้น</p>
                        </div>
                    </label>
                </div>
                <div class="fl-field sm:col-span-2 lg:col-span-3">
                    <label class="cc-label" for="cntNote">หมายเหตุรอบตรวจนับ (ถ้ามี)</label>
                    <input type="text" id="cntNote" name="note" class="cc-input" maxlength="500"
                           placeholder="เช่น ตรวจนับประจำปีงบประมาณ 2569 หรือ ตรวจนับยาควบคุมพิเศษประจำเดือน">
                </div>
            </div>
        </section>

        <div class="flex items-center gap-3">
            <button type="submit" id="cntStartBtn" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-clipboard-check"></i>
                <span id="cntStartLabel">เริ่มรอบตรวจนับสต็อก</span>
            </button>
        </div>
    </form>
    <?php endif; ?>
    <?php endif; ?>
</div>
<script>
var cntSelectAll = document.getElementById('cntSelectAll');
if (cntSelectAll) {
    cntSelectAll.addEventListener('change', function () {
        document.querySelectorAll('.cnt-lot-checkbox').forEach(function (cb) { cb.checked = cntSelectAll.checked; });
    });
}

var cntStartForm = document.getElementById('cntStartForm');
if (cntStartForm) {
    cntStartForm.addEventListener('submit', function (e) {
        var checked = document.querySelectorAll('.cnt-lot-checkbox:checked').length;
        if (checked === 0) {
            e.preventDefault();
            window.pmAlert('กรุณาเลือกอย่างน้อยหนึ่งล็อตก่อนเริ่มรอบตรวจนับ', 'warning');
            return;
        }
        var btn = document.getElementById('cntStartBtn');
        var label = document.getElementById('cntStartLabel');
        btn.disabled = true;
        label.textContent = 'กำลังเริ่มรอบ...';
    });
}
</script>

<?php else: ?>
<!-- =====================================================================
     โหมดที่ 2: กรอกผลนับของรอบเดียว (Blind Count + สแกนบาร์โค้ด + เหตุผลผลต่าง)
     ===================================================================== -->
<div class="pm-th space-y-6">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'คลังวัสดุ', 'href' => publicUrl('pm/inventory/index')],
        ['label' => 'ตรวจนับสต็อก', 'href' => publicUrl('pm/inventory/count')],
        ['label' => 'รอบ #' . (int)$countId],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">กรอกผลตรวจนับสต็อก</h2>
            <p class="text-sm fl-t-sub mt-0.5">สแกนบาร์โค้ดหรือค้นหาเพื่อกระโดดไปยังล็อตบนชั้นวาง พร้อมบันทึกยอดนับจริงและสาเหตุผลต่าง</p>
        </div>
        <a href="<?php echo h(publicUrl('pm/inventory/count')); ?>" class="cc-btn cc-btn-ghost">
            <i class="fa-solid fa-arrow-left"></i> กลับรายการรอบตรวจนับ
        </a>
    </div>

    <?php if ($forbidden): ?>
        <section class="fl-box">
            <div class="fl-empty"><i class="fa-solid fa-lock"></i><b>ไม่มีสิทธิ์ดำเนินการ</b><p>คุณไม่มีสิทธิ์จัดการรอบตรวจนับของคลังวัสดุนี้</p></div>
        </section>
    <?php elseif ($loadError !== null): ?>
        <section class="fl-box">
            <div class="fl-empty"><i class="fa-solid fa-circle-exclamation"></i><p><?php echo h($loadError); ?></p></div>
        </section>
    <?php elseif ($count === null): ?>
        <section class="fl-box">
            <div class="fl-empty"><i class="fa-solid fa-file-circle-question"></i><p>ไม่พบรอบตรวจนับตามรหัสที่ระบุ</p></div>
        </section>
    <?php elseif ($count['status'] === 'finalized'): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-lock"></i>
                <b>รอบตรวจนับนี้ปิดไปแล้ว</b>
                <p>เลขที่เอกสาร <?php echo h($count['doc_no']); ?> — แก้ไขผลนับเพิ่มไม่ได้</p>
                <a href="<?php echo h(publicUrl('pm/inventory/count_view?id=' . (int)$count['id'])); ?>" class="cc-btn cc-btn-primary mt-2">
                    <i class="fa-solid fa-eye"></i> ดูผลตรวจนับรอบนี้
                </a>
            </div>
        </section>
    <?php else:
        $whObj = $warehouseById[(int)($count['warehouse_id'] ?? 1)] ?? null;
        $whLabel = ($count['warehouse_code'] ?? 'WH-GEN') . ' — ' . ($count['warehouse_name'] ?? 'คลังพัสดุกลาง');
    ?>

    <?php if ($successMsg !== null): echo renderFlash('ok', $successMsg); endif; ?>
    <?php if ($error !== null): echo renderFlash('bad', $error); endif; ?>

    <!-- ============= หัวรอบ ============= -->
    <section class="fl-box">
        <div class="fl-box-head flex-wrap gap-2">
            <div>
                <p class="text-xs fl-t-sub">รอบตรวจนับรหัส</p>
                <p class="text-2xl font-bold fl-t-strong pm-num">#<?php echo (int)$count['id']; ?></p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <span class="fl-status fl-tone-brand">
                    <i class="<?php echo h($whObj['icon'] ?? 'fa-solid fa-warehouse'); ?>"></i> <?php echo h($whLabel); ?>
                </span>
                <?php if ($isBlindCount): ?>
                <span class="fl-status fl-tone-info">
                    <i class="fa-solid fa-eye-slash"></i> โหมดปิดยอดระบบ (Blind Count)
                </span>
                <?php endif; ?>
                <span class="fl-status fl-tone-info pm-num" id="cntProgressPill">
                    <i class="fa-solid fa-list-check"></i> กรอกแล้ว <span id="cntProgressNum"><?php echo $countedProgress; ?></span> / <?php echo $totalLotsCount; ?> ล็อต
                </span>
                <span class="fl-status fl-tone-warn">
                    <i class="fa-solid fa-pen"></i> ร่าง
                </span>
            </div>
        </div>
        <div class="fl-box-body">
            <dl class="fl-details">
                <div>
                    <dt>วันที่ตรวจนับ</dt>
                    <dd><?php echo h(thaiDate($count['count_date'], false)); ?></dd>
                </div>
                <div>
                    <dt>โซน / ชั้นวางที่กรอง</dt>
                    <dd><?php echo !empty($count['location_filter']) ? h($count['location_filter']) : 'ทุกโซนที่เลือก'; ?></dd>
                </div>
                <div>
                    <dt>คณะกรรมการตรวจนับ</dt>
                    <dd><?php echo !empty($count['committee_doc_no']) ? h($count['committee_doc_no'] . ' — ' . ($count['committee_type'] ?? '')) : 'ไม่ระบุ'; ?></dd>
                </div>
                <div>
                    <dt>หมายเหตุ</dt>
                    <dd><?php echo h($count['note'] ?? '-'); ?></dd>
                </div>
            </dl>
        </div>
    </section>

    <!-- ============= แถบค้นหาด่วน / สแกนบาร์โค้ดด้วยกล้องหรือ USB ============= -->
    <section class="fl-box">
        <div class="fl-box-body space-y-3">
            <div class="flex flex-col sm:flex-row sm:items-center gap-3">
                <div class="flex-1">
                    <input type="search" id="cntQuickLookup" class="cc-input" autocomplete="off"
                           placeholder="สแกนบาร์โค้ด หรือพิมพ์รหัสวัสดุ / ชื่อวัสดุ / เลขล็อต / ชั้นวาง เพื่อค้นหาและโฟกัสช่องกรอกทันที...">
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" id="cntCamBtn" class="cc-btn cc-btn-ghost">
                        <i class="fa-solid fa-camera"></i> สแกนบาร์โค้ดด้วยกล้อง
                    </button>
                    <?php if ($isBlindCount && $canSupervisorReveal): ?>
                    <button type="button" id="cntSupervisorRevealBtn" class="cc-btn cc-btn-ghost" title="เฉพาะหัวหน้าพัสดุ/ผู้ดูแลระบบเพื่อตรวจสอบผลต่างก่อนปิดรอบ">
                        <i class="fa-solid fa-eye"></i> เปิดดูเทียบยอดระบบ (หัวหน้าคลัง)
                    </button>
                    <?php endif; ?>
                </div>
            </div>
            <div id="cntCamReader" class="hidden rounded-xl overflow-hidden border fl-bd mx-auto" style="max-width: 380px;"></div>
        </div>
    </section>

    <!-- ============= ฟอร์มกรอกผลนับ ============= -->
    <form method="POST" id="cntSaveForm" action="<?php echo h(publicUrl('pm/inventory/count')); ?>" class="space-y-6">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" value="save_results">
        <input type="hidden" name="count_id" value="<?php echo (int)$count['id']; ?>">

        <datalist id="cntVarianceSuggestions">
            <option value="ชำรุดแตกหักระหว่างจัดเก็บ">
            <option value="หมดอายุรอส่งคณะกรรมการตัดจำหน่าย">
            <option value="หยิบจ่ายสลับล็อตกัน">
            <option value="คลาดเคลื่อนจากหน่วยนับย่อย/หน่วยบรรจุ">
            <option value="เบิกจ่ายฉุกเฉินนอกเวลารอตัดใบเบิก">
        </datalist>

        <section class="fl-box">
            <div class="fl-box-head flex-wrap gap-2">
                <h3><i class="fa-solid fa-boxes-stacked fl-t-brand"></i> รายการล็อตที่ต้องนับ (<?php echo $totalLotsCount; ?>)</h3>
                <?php if (!$isBlindCount): ?>
                <button type="button" id="cntFillSystemBtn" class="cc-btn cc-btn-ghost cc-btn-sm">
                    <i class="fa-solid fa-equals"></i> กรอกเท่ากับยอดระบบ (เฉพาะช่องว่าง)
                </button>
                <?php endif; ?>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[960px]" id="cntItemsTable">
                    <thead>
                        <tr>
                            <th>ชั้นวาง</th>
                            <th>รหัส</th>
                            <th>ชื่อวัสดุ</th>
                            <th>เลขล็อต / วันหมดอายุ</th>
                            <th class="fl-num cnt-blind-col">ยอดระบบ</th>
                            <th class="fl-num">ยอดนับจริง</th>
                            <th>สถานะ</th>
                            <th>สาเหตุผลต่าง / หมายเหตุล็อต</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($count['items'] as $item):
                            $itemId = (int)$item['id'];
                            $notYetEntered = $item['qty_actual'] === null;
                            $unitName = $item['unit_name'] ?? '-';
                            $searchTokens = mb_strtolower(
                                ($item['bin_location'] ?? '') . ' '
                                . ($item['material_code'] ?? '') . ' '
                                . ($item['material_name'] ?? '') . ' '
                                . ($item['material_barcode'] ?? '') . ' '
                                . ($item['lot_no'] ?? ''),
                                'UTF-8'
                            );
                        ?>
                        <tr class="cnt-item-row"
                            data-search="<?php echo h($searchTokens); ?>"
                            data-code="<?php echo h(mb_strtolower((string)$item['material_code'], 'UTF-8')); ?>"
                            data-barcode="<?php echo h(mb_strtolower((string)($item['material_barcode'] ?? ''), 'UTF-8')); ?>"
                            data-lot="<?php echo h(mb_strtolower((string)($item['lot_no'] ?? ''), 'UTF-8')); ?>">
                            <td class="text-xs fl-t-sub"><?php echo !empty($item['bin_location']) ? h($item['bin_location']) : '-'; ?></td>
                            <td class="font-semibold fl-t-strong pm-num"><?php echo h($item['material_code']); ?></td>
                            <td>
                                <?php echo h($item['material_name']); ?>
                                <span class="text-xs fl-t-sub block">หน่วย: <?php echo h($unitName); ?></span>
                            </td>
                            <td class="fl-t-sub pm-num">
                                <?php echo h($item['lot_no'] ?? '-'); ?>
                                <span class="text-xs fl-t-sub block pm-th">หมดอายุ <?php echo !empty($item['expiry_date']) ? h(thaiDate($item['expiry_date'], false)) : '-'; ?></span>
                            </td>
                            <td class="pm-num-r font-semibold cnt-blind-col"><?php echo h(formatQty($item['qty_system'])); ?></td>
                            <td class="text-right">
                                <input
                                    type="number"
                                    class="cc-input pm-num-r cnt-qty-input"
                                    style="width: 8.5rem;"
                                    name="qty_actual[<?php echo $itemId; ?>]"
                                    min="0"
                                    step="0.001"
                                    placeholder="0"
                                    value="<?php echo $item['qty_actual'] !== null ? h((string)$item['qty_actual']) : ''; ?>"
                                    data-system="<?php echo h((string)$item['qty_system']); ?>"
                                >
                            </td>
                            <td>
                                <span class="cnt-diff-badge fl-status <?php echo $notYetEntered ? 'fl-tone-neutral' : 'fl-tone-ok'; ?>">
                                    <?php if ($notYetEntered): ?>
                                    <i class="fa-solid fa-circle-question"></i> ยังไม่กรอก
                                    <?php endif; ?>
                                </span>
                            </td>
                            <td>
                                <input type="text"
                                       name="variance_reason[<?php echo $itemId; ?>]"
                                       maxlength="255"
                                       list="cntVarianceSuggestions"
                                       value="<?php echo h((string)($item['variance_reason'] ?? '')); ?>"
                                       placeholder="ระบุสาเหตุกรณีขาด/เกิน..."
                                       class="cc-input"
                                       style="min-width: 190px; height: 34px; font-size: 12.5px;">
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <div class="fl-flash fl-flash-info" role="status">
            <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
            <span>
                บันทึกผลนับค้างไว้เป็นระยะได้ตลอดเวลา — <strong>ต้องกรอกและกดบันทึกให้ครบทุกล็อตก่อนจึงจะกดปิดรอบตรวจนับด้านล่างได้</strong>
            </span>
        </div>

        <div class="flex items-center gap-3">
            <button type="submit" id="cntSaveBtn" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-floppy-disk"></i>
                <span id="cntSaveLabel">บันทึกผลนับ</span>
            </button>
        </div>
    </form>

    <!-- ============= ฟอร์มปิดรอบ ============= -->
    <section class="fl-box">
        <div class="fl-box-body flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div>
                <p class="text-sm font-bold fl-t-strong">ปิดรอบตรวจนับและปรับยอดบัญชีวัสดุ</p>
                <p class="text-xs fl-t-sub mt-1">
                    ปิดรอบแล้วแก้ไขผลนับเพิ่มไม่ได้อีก ระบบจะออกเลขที่เอกสาร (ตว.) และโพสต์ปรับยอดคงคลังพร้อมสาเหตุผลต่างเข้าบัญชีเดินสะพัดทันที
                </p>
            </div>
            <form method="POST" id="cntCloseForm" action="<?php echo h(publicUrl('pm/inventory/count')); ?>">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="finalize">
                <input type="hidden" name="count_id" value="<?php echo (int)$count['id']; ?>">
                <button type="submit" id="cntCloseBtn" class="cc-btn cc-btn-danger">
                    <i class="fa-solid fa-lock"></i>
                    <span id="cntCloseLabel">ปิดรอบตรวจนับ</span>
                </button>
            </form>
        </div>
    </section>

    <?php endif; ?>
</div>

<script src="<?php echo h(publicUrl('assets/js/html5-qrcode.min.js')); ?>"></script>
<script>
(function () {
    var IS_BLIND = <?php echo $isBlindCount ? 'true' : 'false'; ?>;
    var supervisorRevealed = false;
    var tableEl = document.getElementById('cntItemsTable');

    function cntFormatNum(n) {
        return (Math.round(n * 1000) / 1000).toString();
    }

    function cntRefreshRow(input) {
        var tr = input.closest('tr');
        var badge = tr ? tr.querySelector('.cnt-diff-badge') : null;
        if (!badge) { return; }
        var raw = input.value.trim();
        if (raw === '') {
            badge.className = 'cnt-diff-badge fl-status fl-tone-neutral';
            badge.innerHTML = '<i class="fa-solid fa-circle-question"></i> ยังไม่กรอก';
            return;
        }
        var actual = parseFloat(raw);
        if (isNaN(actual)) { return; }

        if (IS_BLIND && !supervisorRevealed) {
            badge.className = 'cnt-diff-badge fl-status fl-tone-info';
            badge.innerHTML = '<i class="fa-solid fa-check"></i> กรอกแล้ว';
            return;
        }

        var sys = parseFloat(input.getAttribute('data-system'));
        if (isNaN(sys)) { return; }
        var diff = Math.round((actual - sys) * 1000) / 1000;
        if (diff === 0) {
            badge.className = 'cnt-diff-badge fl-status fl-tone-ok';
            badge.innerHTML = '<i class="fa-solid fa-circle-check"></i> ตรงกับระบบ';
        } else if (diff < 0) {
            badge.className = 'cnt-diff-badge fl-status fl-tone-bad';
            badge.innerHTML = '<i class="fa-solid fa-triangle-exclamation"></i> ขาด ' + cntFormatNum(Math.abs(diff));
        } else {
            badge.className = 'cnt-diff-badge fl-status fl-tone-warn';
            badge.innerHTML = '<i class="fa-solid fa-circle-plus"></i> เกิน +' + cntFormatNum(diff);
        }
    }

    function cntRefreshProgress() {
        var numEl = document.getElementById('cntProgressNum');
        if (!numEl) { return; }
        var filled = 0;
        document.querySelectorAll('.cnt-qty-input').forEach(function (inp) {
            if (inp.value.trim() !== '') { filled++; }
        });
        numEl.textContent = String(filled);
    }

    document.querySelectorAll('.cnt-qty-input').forEach(function (inp) {
        cntRefreshRow(inp);
        inp.addEventListener('input', function () {
            cntRefreshRow(inp);
            cntRefreshProgress();
        });
    });

    var revealBtn = document.getElementById('cntSupervisorRevealBtn');
    if (revealBtn && tableEl) {
        revealBtn.addEventListener('click', function () {
            supervisorRevealed = !supervisorRevealed;
            tableEl.classList.toggle('is-supervisor-revealed', supervisorRevealed);
            revealBtn.innerHTML = supervisorRevealed
                ? '<i class="fa-solid fa-eye-slash"></i> ซ่อนยอดระบบกลับคืน'
                : '<i class="fa-solid fa-eye"></i> เปิดดูเทียบยอดระบบ (หัวหน้าคลัง)';
            document.querySelectorAll('.cnt-qty-input').forEach(cntRefreshRow);
        });
    }

    var fillBtn = document.getElementById('cntFillSystemBtn');
    if (fillBtn) {
        fillBtn.addEventListener('click', function () {
            document.querySelectorAll('.cnt-qty-input').forEach(function (inp) {
                if (inp.value.trim() === '') {
                    inp.value = cntFormatNum(parseFloat(inp.getAttribute('data-system') || '0'));
                    cntRefreshRow(inp);
                }
            });
            cntRefreshProgress();
        });
    }

    // ค้นหาด่วน & สแกนบาร์โค้ดกระโดดไปแถวล็อตทันที
    var lookupInp = document.getElementById('cntQuickLookup');
    function applyQuickFilter(jumpExact) {
        if (!lookupInp) { return; }
        var q = lookupInp.value.trim().toLowerCase();
        var exactRow = null;
        var firstVisible = null;

        document.querySelectorAll('#cntItemsTable tbody tr.cnt-item-row').forEach(function (tr) {
            tr.classList.remove('cnt-scan-match');
            var hay = tr.getAttribute('data-search') || '';
            var vis = (q === '' || hay.indexOf(q) !== -1);
            tr.style.display = vis ? '' : 'none';
            if (vis && !firstVisible) { firstVisible = tr; }
            if (q !== '' && (tr.getAttribute('data-code') === q || tr.getAttribute('data-barcode') === q || tr.getAttribute('data-lot') === q)) {
                exactRow = tr;
            }
        });

        if (jumpExact && (exactRow || firstVisible)) {
            var target = exactRow || firstVisible;
            target.classList.add('cnt-scan-match');
            var qInp = target.querySelector('.cnt-qty-input');
            if (qInp) {
                qInp.focus();
                qInp.select();
            }
        }
    }

    if (lookupInp) {
        lookupInp.addEventListener('input', function () { applyQuickFilter(false); });
        lookupInp.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                applyQuickFilter(true);
            }
        });
    }

    var camBtn = document.getElementById('cntCamBtn');
    var camDiv = document.getElementById('cntCamReader');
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
            qrScanner = new Html5Qrcode('cntCamReader');
            qrScanner.start(
                { facingMode: 'environment' },
                { fps: 10, qrbox: { width: 250, height: 140 } },
                function (decodedText) {
                    if (lookupInp) {
                        lookupInp.value = decodedText;
                        applyQuickFilter(true);
                    }
                },
                function () {}
            ).catch(function () {
                qrScanner = null;
                camDiv.classList.add('hidden');
                window.pmAlert('ไม่สามารถเปิดกล้องได้ กรุณาตรวจสอบสิทธิ์กล้องหรือใช้เครื่องยิงบาร์โค้ด USB', 'warning');
            });
        });
    }

    var saveForm = document.getElementById('cntSaveForm');
    if (saveForm) {
        saveForm.addEventListener('submit', function () {
            var btn = document.getElementById('cntSaveBtn');
            var label = document.getElementById('cntSaveLabel');
            btn.disabled = true;
            label.textContent = 'กำลังบันทึก...';
        });
    }

    var closeForm = document.getElementById('cntCloseForm');
    if (closeForm) {
        closeForm.addEventListener('submit', function (e) {
            if (closeForm.dataset.confirmed === '1') { return; }
            e.preventDefault();
            window.pmConfirm(
                'ยืนยันปิดรอบตรวจนับสต็อกนี้? ระบบจะปรับยอดคงคลังตามผลต่างที่บันทึกไว้และออกเลขที่เอกสาร (ตว.) ทันที ไม่สามารถแก้ไขย้อนหลังได้ (กรุณากด "บันทึกผลนับ" ให้เรียบร้อยก่อนปิดรอบ)',
                { title: 'ยืนยันปิดรอบตรวจนับสต็อก', confirmText: 'ยืนยันปิดรอบ', danger: true }
            ).then(function (ok) {
                if (!ok) { return; }
                closeForm.dataset.confirmed = '1';
                var btn = document.getElementById('cntCloseBtn');
                var label = document.getElementById('cntCloseLabel');
                btn.disabled = true;
                label.textContent = 'กำลังปิดรอบ...';
                closeForm.submit();
            });
        });
    }
})();
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
