<?php
// public/pm/inventory/materials.php — ทะเบียนวัสดุ Multi-Warehouse (รองรับ Multi-UOM, โปรไฟล์คลังยา/คลัง Lab ISO 15189, จัดการล็อต QC/เปิดขวด และพิมพ์สติกเกอร์ QR)
// กฎเหล็ก: ห้ามมีอักขระ Emoji เด็ดขาด ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM classes (kit.css)

$pageTitle = 'ทะเบียนวัสดุ';
require __DIR__ . '/../../../src/init.php';

requirePermission('inventory.material.view');

require_once __DIR__ . '/_warehouse_bar.php';
require_once __DIR__ . '/../../../src/modules/inventory/materials.php';
require_once __DIR__ . '/../../../src/modules/inventory/lots.php';
require_once __DIR__ . '/../../../src/modules/shared/master_data.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function matFilterQuery(array $f): string
{
    $qs = array_filter([
        'switch_wh'   => isset($f['switch_wh']) && $f['switch_wh'] !== '' ? (string)$f['switch_wh'] : '',
        'category_id' => $f['category_id'] ?? '',
        'ven_class'   => $f['ven_class'] ?? '',
        'status'      => $f['status'] ?? '',
        'low_stock'   => !empty($f['low_stock']) ? '1' : '',
        'search'      => $f['search'] ?? '',
    ], fn($v) => $v !== '');
    return $qs ? ('?' . http_build_query($qs)) : '';
}

$userId                  = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$isGlobalWh              = hasGlobalWarehouseAccess($userId);
$allowedViewWarehouses   = userAllowedWarehouses($userId, 'inventory.material.view');
$allowedManageWarehouses = userAllowedWarehouses($userId, 'inventory.material.manage');
$noWarehouseAccess       = !$isGlobalWh && empty($allowedViewWarehouses);

$selectedWhId = activeWarehouseSelection($userId, true);
if ($noWarehouseAccess) {
    $selectedWhId = null;
} elseif (!$isGlobalWh) {
    if ($selectedWhId === null || $selectedWhId <= 0 || !canOnWarehouse('inventory.material.view', $selectedWhId, $userId)) {
        $selectedWhId = (int)$allowedViewWarehouses[0]['id'];
        setActiveWarehouse($selectedWhId);
    }
}

$canManage = !$noWarehouseAccess && (
    ($selectedWhId !== null && $selectedWhId > 0)
        ? canOnWarehouse('inventory.material.manage', $selectedWhId, $userId)
        : ($isGlobalWh && can('inventory.material.manage'))
);

// ---------------------------------------------------------------------------
// AJAX 1: รายละเอียดวัสดุครบ 4 แท็บสำหรับ Modal แก้ไข
// ---------------------------------------------------------------------------
if (isset($_GET['ajax']) && $_GET['ajax'] === 'material_detail') {
    header('Content-Type: application/json; charset=UTF-8');
    $mid  = (int)($_GET['id'] ?? 0);
    $whId = (int)($_GET['warehouse_id'] ?? 0);
    if ($noWarehouseAccess || ($whId > 0 && !canOnWarehouse('inventory.material.view', $whId, $userId))) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'คุณไม่มีสิทธิ์ดูข้อมูลวัสดุในคลังนี้'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    try {
        $mat = $mid > 0 ? materialGet($mid) : null;
        if ($mat === null) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'message' => 'ไม่พบวัสดุ'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $whCfg = ($whId > 0) ? warehouseMaterialGet($whId, $mid) : null;
        $specs = materialSpecsGet($mid);
        $units = materialUnitsList($mid);
        echo json_encode([
            'ok'        => true,
            'material'  => $mat,
            'wh_config' => $whCfg,
            'pack_units'=> $units,
            'specs'     => $specs,
        ], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        error_log('materials.php (ajax material_detail): ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'โหลดข้อมูลวัสดุไม่สำเร็จ'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ---------------------------------------------------------------------------
// AJAX 2: รายการล็อต FEFO + สถานะ QC + วันหมดอายุหลังเปิดขวด (Open-Vial)
// ---------------------------------------------------------------------------
if (isset($_GET['ajax']) && $_GET['ajax'] === 'lots') {
    header('Content-Type: application/json; charset=UTF-8');
    $mid  = (int)($_GET['material_id'] ?? 0);
    $whId = isset($_GET['warehouse_id']) && (int)$_GET['warehouse_id'] > 0 ? (int)$_GET['warehouse_id'] : null;
    if ($noWarehouseAccess || ($whId !== null && !canOnWarehouse('inventory.material.view', $whId, $userId))) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'คุณไม่มีสิทธิ์ดูข้อมูลล็อตในคลังนี้'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    try {
        $mat = $mid > 0 ? materialGet($mid) : null;
        if ($mat === null) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'message' => 'ไม่พบวัสดุ'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $lots  = lotsForMaterial($mid, false, $whId);
        if (!$isGlobalWh) {
            $lots = array_values(array_filter(
                $lots,
                fn($l) => canOnWarehouse('inventory.material.view', (int)($l['warehouse_id'] ?? 0), $userId)
            ));
        }
        $whMap = [];
        foreach (warehouseList() as $w) {
            $whMap[(int)$w['id']] = $w;
        }
        $specs = materialSpecsGet($mid);
        foreach ($lots as &$l) {
            $lwid = (int)($l['warehouse_id'] ?? 1);
            $l['warehouse_name']   = $whMap[$lwid]['name_th'] ?? ('คลัง #' . $lwid);
            $l['warehouse_code']   = $whMap[$lwid]['code'] ?? '';
            $l['expiry_thai']      = !empty($l['expiry_date']) ? thaiDate($l['expiry_date'], false) : '-';
            $l['received_thai']    = !empty($l['received_date']) ? thaiDate($l['received_date'], false) : '-';
            $l['in_use_thai']      = !empty($l['in_use_expiry_date']) ? thaiDate($l['in_use_expiry_date'], false) : null;
            $l['opened_thai']      = !empty($l['opened_at']) ? thaiDate($l['opened_at'], false) : null;
            $l['can_qc']           = canOnWarehouse('inventory.receipt.create|inventory.material.manage', $lwid, $userId);
        }
        unset($l);
        echo json_encode([
            'ok'        => true,
            'material'  => $mat,
            'lab_specs' => $specs['lab'],
            'lots'      => $lots,
        ], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        error_log('materials.php (ajax lots): ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'โหลดข้อมูลล็อตไม่สำเร็จ'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ---------------------------------------------------------------------------
// POST Handlers: create / update / deactivate / lot_qc / open_vial
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $backFilter = [
        'switch_wh'   => (string)($_POST['back_wh'] ?? ($selectedWhId !== null ? (string)$selectedWhId : 'all')),
        'category_id' => (string)($_POST['back_category_id'] ?? ''),
        'ven_class'   => (string)($_POST['back_ven_class'] ?? ''),
        'status'      => (string)($_POST['back_status'] ?? ''),
        'low_stock'   => (string)($_POST['back_low_stock'] ?? ''),
        'search'      => (string)($_POST['back_search'] ?? ''),
    ];
    $redirectUrl = publicUrl('pm/inventory/materials') . matFilterQuery($backFilter);

    if (!verifyCsrfToken()) {
        $_SESSION['mat_error'] = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
        header('Location: ' . $redirectUrl);
        exit;
    }

    $action = (string)($_POST['action'] ?? '');

    try {
        if ($action === 'lot_qc') {
            $lotId    = (int)($_POST['lot_id'] ?? 0);
            $decision = trim((string)($_POST['decision'] ?? 'pass'));
            $qcNote   = trim((string)($_POST['qc_note'] ?? ''));
            $lot      = $lotId > 0 ? lotGet($lotId) : null;
            if ($lot === null) {
                throw new InvalidArgumentException('ไม่พบล็อตวัสดุที่ต้องการบันทึกผล QC');
            }
            if (!canOnWarehouse('inventory.receipt.create|inventory.material.manage', (int)($lot['warehouse_id'] ?? 1), $userId)) {
                throw new RuntimeException('คุณไม่มีสิทธิ์บันทึกผลตรวจ QC ในคลังนี้');
            }
            releaseLotQc($lotId, $decision, $qcNote !== '' ? $qcNote : null, $userId);
            $_SESSION['mat_success'] = 'อัปเดตสถานะตรวจคุณภาพล็อต (Lot QC) เรียบร้อยแล้ว';
            header('Location: ' . $redirectUrl);
            exit;
        }

        if ($action === 'open_vial') {
            $lotId    = (int)($_POST['lot_id'] ?? 0);
            $openDate = trim((string)($_POST['opened_date'] ?? date('Y-m-d')));
            $stabDays = trim((string)($_POST['stability_days'] ?? '')) !== '' ? (int)$_POST['stability_days'] : null;
            $lot      = $lotId > 0 ? lotGet($lotId) : null;
            if ($lot === null) {
                throw new InvalidArgumentException('ไม่พบล็อตน้ำยาที่ต้องการบันทึกเปิดขวด');
            }
            if (!canOnWarehouse('inventory.receipt.create|inventory.requisition.issue|inventory.material.manage', (int)($lot['warehouse_id'] ?? 1), $userId)) {
                throw new RuntimeException('คุณไม่มีสิทธิ์บันทึกเปิดใช้น้ำยาในคลังนี้');
            }
            $res = markLotVialOpened($lotId, $openDate, $stabDays, $userId);
            $_SESSION['mat_success'] = 'บันทึกเปิดขวดน้ำยาเรียบร้อยแล้ว — วันหมดอายุหลังเปิดใช้ (In-Use Expiry): ' . thaiDate($res['in_use_expiry_date'], false);
            header('Location: ' . $redirectUrl);
            exit;
        }

        requirePermission('inventory.material.manage');

        $collectPayload = function (array $post) use ($selectedWhId): array {
            $data = [
                'code'                 => trim((string)($post['code'] ?? '')),
                'barcode'              => trim((string)($post['barcode'] ?? '')),
                'name'                 => trim((string)($post['name'] ?? '')),
                'primary_warehouse_id' => trim((string)($post['primary_warehouse_id'] ?? '')),
                'category_id'          => trim((string)($post['category_id'] ?? '')),
                'unit_id'              => trim((string)($post['unit_id'] ?? '')),
                'ven_class'            => trim((string)($post['ven_class'] ?? '')),
                'storage_temp'         => trim((string)($post['storage_temp'] ?? '')),
                'min_qty'              => trim((string)($post['min_qty'] ?? '0')),
                'max_qty'              => trim((string)($post['max_qty'] ?? '0')),
                'default_price'        => trim((string)($post['default_price'] ?? '0')),
                'location'             => trim((string)($post['location'] ?? '')),
                'note'                 => trim((string)($post['note'] ?? '')),
                'is_active'            => ((int)($post['is_active'] ?? 0)) === 1 ? 1 : 0,
            ];
            if ($selectedWhId !== null && $selectedWhId > 0) {
                $data['warehouse_id'] = $selectedWhId;
            }

            $drug = [
                'generic_name' => trim((string)($post['drug_generic_name'] ?? '')),
                'trade_name'   => trim((string)($post['drug_trade_name'] ?? '')),
                'strength'     => trim((string)($post['drug_strength'] ?? '')),
                'dosage_form'  => trim((string)($post['drug_dosage_form'] ?? '')),
                'ed_type'      => trim((string)($post['drug_ed_type'] ?? '')),
                'drug_account' => trim((string)($post['drug_account'] ?? '')),
                'tmt_code'     => trim((string)($post['drug_tmt_code'] ?? '')),
                'hosxp_icode'  => trim((string)($post['drug_hosxp_icode'] ?? '')),
                'is_high_alert'=> !empty($post['drug_is_high_alert']) ? 1 : 0,
                'is_narcotic'  => !empty($post['drug_is_narcotic']) ? 1 : 0,
            ];
            if (array_filter($drug, fn($v) => $v !== '' && $v !== 0)) {
                $data['drug_specs'] = $drug;
            }

            $lab = [
                'analyzer_model'           => trim((string)($post['lab_analyzer_model'] ?? '')),
                'tests_per_unit'           => trim((string)($post['lab_tests_per_unit'] ?? '')),
                'open_vial_stability_days' => trim((string)($post['lab_open_vial_stability_days'] ?? '')),
                'require_lot_qc'           => !empty($post['lab_require_lot_qc']) ? 1 : 0,
                'storage_note'             => trim((string)($post['lab_storage_note'] ?? '')),
            ];
            if ($lab['analyzer_model'] !== '' || $lab['tests_per_unit'] !== '' || $lab['open_vial_stability_days'] !== '' || $lab['storage_note'] !== '' || !empty($post['lab_specs_touched'])) {
                $data['lab_specs'] = $lab;
            }

            return $data;
        };

        $syncPackUnits = function (int $matId, array $post): void {
            $delIds = is_array($post['deleted_pack_ids'] ?? null) ? $post['deleted_pack_ids'] : [];
            foreach ($delIds as $did) {
                if ((int)$did > 0) {
                    materialUnitDelete((int)$did);
                }
            }
            $uIds    = is_array($post['pack_unit_id'] ?? null)   ? $post['pack_unit_id']   : [];
            $factors = is_array($post['pack_factor'] ?? null)    ? $post['pack_factor']    : [];
            $bcs     = is_array($post['pack_barcode'] ?? null)   ? $post['pack_barcode']   : [];
            $costs   = is_array($post['pack_cost'] ?? null)      ? $post['pack_cost']      : [];
            $defRcvs = is_array($post['pack_def_rcv'] ?? null)   ? $post['pack_def_rcv']   : [];
            $defIsss = is_array($post['pack_def_iss'] ?? null)   ? $post['pack_def_iss']   : [];

            $cnt = max(count($uIds), count($factors));
            for ($i = 0; $i < $cnt; $i++) {
                $uid = (int)($uIds[$i] ?? 0);
                $fac = trim((string)($factors[$i] ?? ''));
                if ($uid <= 0 || $fac === '') {
                    continue;
                }
                materialUnitSave($matId, [
                    'unit_id'            => $uid,
                    'conversion_factor'  => $fac,
                    'barcode'            => trim((string)($bcs[$i] ?? '')),
                    'last_pack_cost'     => trim((string)($costs[$i] ?? '')),
                    'is_default_receive' => !empty($defRcvs[$i]) ? 1 : 0,
                    'is_default_issue'   => !empty($defIsss[$i]) ? 1 : 0,
                ]);
            }
        };

        if ($action === 'create') {
            $payload  = $collectPayload($_POST);
            $targetWh = (int)($payload['primary_warehouse_id'] ?: ($selectedWhId ?? 0));
            if (!$isGlobalWh && ($targetWh <= 0 || !canOnWarehouse('inventory.material.manage', $targetWh, $userId))) {
                throw new RuntimeException('คุณไม่มีสิทธิ์เพิ่มวัสดุในคลังที่เลือก');
            }
            if (!$isGlobalWh && $selectedWhId !== null && $selectedWhId > 0 && !canOnWarehouse('inventory.material.manage', $selectedWhId, $userId)) {
                throw new RuntimeException('คุณไม่มีสิทธิ์จัดการทะเบียนวัสดุในคลังที่กำลังใช้งาน');
            }
            $newId   = materialCreate($payload, $userId);
            $syncPackUnits($newId, $_POST);
            $_SESSION['mat_success'] = 'เพิ่มรายการวัสดุเรียบร้อยแล้ว';
        } elseif ($action === 'update') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) {
                $_SESSION['mat_error'] = 'รหัสอ้างอิงวัสดุไม่ถูกต้อง';
            } else {
                $existingMat = materialGet($id);
                if ($existingMat === null) {
                    $_SESSION['mat_error'] = 'ไม่พบวัสดุที่ต้องการแก้ไข';
                } else {
                    $payload  = $collectPayload($_POST);
                    $curWh    = (int)($selectedWhId ?: ($existingMat['primary_warehouse_id'] ?? 0));
                    $targetWh = (int)($payload['primary_warehouse_id'] ?: $curWh);
                    if (!$isGlobalWh && ($curWh <= 0 || !canOnWarehouse('inventory.material.manage', $curWh, $userId))) {
                        throw new RuntimeException('คุณไม่มีสิทธิ์แก้ไขวัสดุในคลังนี้');
                    }
                    if (!$isGlobalWh && $targetWh > 0 && !canOnWarehouse('inventory.material.manage', $targetWh, $userId)) {
                        throw new RuntimeException('คุณไม่มีสิทธิ์ย้ายคลังหลักไปยังคลังที่เลือก');
                    }
                    if (materialUpdate($id, $payload, $userId)) {
                        // อัปเดต drug_specs / lab_specs แม้ผู้ใช้ล้างค่า
                        if (isset($payload['drug_specs'])) {
                            materialDrugSpecsSave($id, $payload['drug_specs']);
                        }
                        if (isset($payload['lab_specs'])) {
                            materialLabSpecsSave($id, $payload['lab_specs']);
                        }
                        $syncPackUnits($id, $_POST);
                        $_SESSION['mat_success'] = 'บันทึกการแก้ไขวัสดุเรียบร้อยแล้ว';
                    } else {
                        $_SESSION['mat_error'] = 'ไม่พบวัสดุที่ต้องการแก้ไข';
                    }
                }
            }
        } elseif ($action === 'deactivate') {
            $id = (int)($_POST['id'] ?? 0);
            $existingMat = $id > 0 ? materialGet($id) : null;
            $checkWh = $existingMat !== null ? (int)($selectedWhId ?: ($existingMat['primary_warehouse_id'] ?? 0)) : 0;
            if ($id <= 0) {
                $_SESSION['mat_error'] = 'รหัสอ้างอิงไม่ถูกต้อง';
            } elseif (!$isGlobalWh && ($checkWh <= 0 || !canOnWarehouse('inventory.material.manage', $checkWh, $userId))) {
                throw new RuntimeException('คุณไม่มีสิทธิ์จำหน่ายวัสดุออกจากคลังนี้');
            } elseif (materialSoftDelete($id, $userId)) {
                $_SESSION['mat_success'] = 'จำหน่ายวัสดุออกจากทะเบียนใช้งานเรียบร้อยแล้ว';
            } else {
                $_SESSION['mat_error'] = 'ไม่พบวัสดุที่ต้องการจำหน่าย หรือถูกจำหน่ายไปแล้ว';
            }
        } else {
            $_SESSION['mat_error'] = 'คำสั่งไม่ถูกต้อง';
        }
    } catch (PDOException $e) {
        error_log('materials.php: ' . $e->getMessage());
        $_SESSION['mat_error'] = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
    } catch (InvalidArgumentException | RuntimeException $e) {
        $_SESSION['mat_error'] = $e->getMessage();
    } catch (Throwable $e) {
        error_log('materials.php: ' . $e->getMessage());
        $_SESSION['mat_error'] = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
    }

    header('Location: ' . $redirectUrl);
    exit;
}

// ---------------------------------------------------------------------------
// GET: โหลดตัวกรองและรายการวัสดุตามบริบทคลัง
// ---------------------------------------------------------------------------
$allCategories = masterList('material_categories', true);
$categories    = $allCategories;
if ($selectedWhId !== null && $selectedWhId > 0) {
    $wcStmt = $pdo->prepare("SELECT category_id FROM warehouse_categories WHERE warehouse_id = ?");
    $wcStmt->execute([(int)$selectedWhId]);
    $mappedCatIds = array_map('intval', $wcStmt->fetchAll(PDO::FETCH_COLUMN));
    if (!empty($mappedCatIds)) {
        $mappedLookup = array_flip($mappedCatIds);
        $filteredCats = array_values(array_filter($allCategories, fn($c) => isset($mappedLookup[(int)$c['id']])));
        if (!empty($filteredCats)) {
            $categories = $filteredCats;
        }
    }
} elseif (!$isGlobalWh && !empty($allowedViewWarehouses)) {
    $whIds = array_values(array_filter(array_map(fn($w) => (int)($w['id'] ?? 0), $allowedViewWarehouses)));
    if (!empty($whIds)) {
        $in = implode(',', array_fill(0, count($whIds), '?'));
        $wcStmt = $pdo->prepare("SELECT DISTINCT category_id FROM warehouse_categories WHERE warehouse_id IN ({$in})");
        $wcStmt->execute($whIds);
        $mappedCatIds = array_map('intval', $wcStmt->fetchAll(PDO::FETCH_COLUMN));
        if (!empty($mappedCatIds)) {
            $mappedLookup = array_flip($mappedCatIds);
            $filteredCats = array_values(array_filter($allCategories, fn($c) => isset($mappedLookup[(int)$c['id']])));
            if (!empty($filteredCats)) {
                $categories = $filteredCats;
            }
        }
    }
}
$units         = masterList('units', true);
$allWarehouses = warehouseList(['active_only' => true]);
$categoryMap   = array_column($allCategories, 'name_th', 'id');
$unitMap       = array_column($units, 'name_th', 'id');
$whNameMap     = array_column($allWarehouses, 'name_th', 'id');

$filter = [
    'category_id' => (string)($_GET['category_id'] ?? ''),
    'ven_class'   => strtoupper(trim((string)($_GET['ven_class'] ?? ''))),
    'status'      => (string)($_GET['status'] ?? ''),
    'low_stock'   => !empty($_GET['low_stock']),
    'search'      => trim((string)($_GET['search'] ?? '')),
];

$listFilter = [];
if ($selectedWhId !== null && $selectedWhId > 0) {
    $listFilter['warehouse_id'] = $selectedWhId;
}
if ($filter['category_id'] !== '') {
    $listFilter['category_id'] = (int)$filter['category_id'];
}
if (in_array($filter['ven_class'], ['V', 'E', 'N'], true)) {
    $listFilter['ven_class'] = $filter['ven_class'];
}
if ($filter['status'] !== '') {
    $listFilter['is_active'] = ($filter['status'] === '1');
}
if ($filter['low_stock']) {
    $listFilter['low_stock'] = true;
}
if ($filter['search'] !== '') {
    $listFilter['search'] = $filter['search'];
}

$allRows = [];
if (!$noWarehouseAccess) {
    try {
        $allRows = materialList($listFilter);
    } catch (Throwable $e) {
        error_log('materials.php (list): ' . $e->getMessage());
        $_SESSION['mat_error'] = 'ไม่สามารถโหลดข้อมูลทะเบียนวัสดุได้ในขณะนี้';
    }
}

// Pagination ฝั่งเซิร์ฟเวอร์ (50 รายการต่อหน้า)
$perPage    = 50;
$totalRows  = count($allRows);
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$curPage    = isset($_GET['page']) ? max(1, min($totalPages, (int)$_GET['page'])) : 1;
$rows       = array_slice($allRows, ($curPage - 1) * $perPage, $perPage);

$tempLabels = [
    'RT'         => 'อุณหภูมิห้อง (RT)',
    '2_8C'       => 'ตู้เย็น 2-8°C',
    'MINUS_20C'  => 'ตู้แช่แข็ง -20°C',
    'MINUS_80C'  => 'ตู้แช่แข็ง -80°C',
    'CONTROLLED' => 'ห้องควบคุมอุณหภูมิ',
];

$successMsg = $_SESSION['mat_success'] ?? null;
$errorMsg   = $_SESSION['mat_error'] ?? null;
unset($_SESSION['mat_success'], $_SESSION['mat_error']);

$hospitalTitle = $GLOBALS['hospitalName'] ?? 'โรงพยาบาลแก่งสนามนาง';

include __DIR__ . '/../../../src/header.php';
?>
<script src="assets/js/qrcode.min.js?v=<?php echo file_exists(__DIR__ . '/../../assets/js/qrcode.min.js') ? filemtime(__DIR__ . '/../../assets/js/qrcode.min.js') : '1'; ?>"></script>
<style>
    @media print {
        body.printing-qr > *:not(#qrPrintSheet) { display: none !important; }
        #qrPrintSheet { display: block !important; padding: 12px; }
    }
    #qrPrintSheet { display: none; }
</style>

<div class="pm-th space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'คลังวัสดุ', 'href' => publicUrl('pm/inventory/index')],
        ['label' => 'ทะเบียนวัสดุ'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ทะเบียนวัสดุและเวชภัณฑ์</h2>
            <p class="text-sm fl-t-sub mt-0.5">
                บริหารทะเบียนวัสดุแยกตามคลัง หน่วยบรรจุหลายระดับ (Multi-UOM) ข้อมูลจำเพาะคลังยา/คลัง Lab และตรวจสอบล็อตคงเหลือแบบ FEFO
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <?php if ($canManage): ?>
            <button type="button" onclick="matOpenCreate()" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-plus"></i> เพิ่มวัสดุใหม่
            </button>
            <?php endif; ?>
            <a href="<?php echo h(publicUrl('pm/inventory/index')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกคลังวัสดุ
            </a>
        </div>
    </div>

    <?php if ($noWarehouseAccess): ?>
    <section class="fl-box">
        <div class="fl-empty">
            <i class="fa-solid fa-warehouse"></i>
            <b>ยังไม่ได้รับมอบสิทธิ์ประจำคลังวัสดุ</b>
            <p>บัญชีของคุณยังไม่ได้รับมอบหมายให้เข้าถึงคลังวัสดุใด กรุณาติดต่อหัวหน้าพัสดุหรือผู้ดูแลระบบเพื่อกำหนดสิทธิ์ประจำคลัง</p>
        </div>
    </section>
    <?php else: ?>
    <!-- ============= STICKY WAREHOUSE CONTEXT BAR ============= -->
    <?php echo renderWarehouseContextBar([
        'allow_all'       => $isGlobalWh,
        'selected_id'     => $selectedWhId,
        'preserve_params' => [
            'category_id' => $filter['category_id'],
            'ven_class'   => $filter['ven_class'],
            'status'      => $filter['status'],
            'low_stock'   => $filter['low_stock'] ? '1' : '',
            'search'      => $filter['search'],
        ],
    ]); ?>

    <?php if ($successMsg !== null): ?>
        <?php echo renderFlash('ok', $successMsg); ?>
    <?php endif; ?>
    <?php if ($errorMsg !== null): ?>
        <?php echo renderFlash('bad', $errorMsg); ?>
    <?php endif; ?>

    <!-- ============= ตัวกรอง ============= -->
    <section class="fl-box">
        <div class="fl-box-body">
            <form method="GET" action="<?php echo h(publicUrl('pm/inventory/materials')); ?>"
                  class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 items-end">
                <input type="hidden" name="switch_wh" value="<?php echo $selectedWhId !== null ? (int)$selectedWhId : 'all'; ?>">
                <div class="fl-field">
                    <label for="fltCategory" class="cc-label">หมวดวัสดุ</label>
                    <select id="fltCategory" name="category_id" class="cc-select">
                        <option value="">ทุกหมวด</option>
                        <?php foreach ($categories as $c): ?>
                        <option value="<?php echo (int)$c['id']; ?>" <?php echo ($filter['category_id'] === (string)$c['id']) ? 'selected' : ''; ?>>
                            <?php echo h($c['name_th']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="fltVen" class="cc-label">ความสำคัญ (VEN)</label>
                    <select id="fltVen" name="ven_class" class="cc-select">
                        <option value="" <?php echo $filter['ven_class'] === '' ? 'selected' : ''; ?>>ทุกกลุ่ม</option>
                        <option value="V" <?php echo $filter['ven_class'] === 'V' ? 'selected' : ''; ?>>V — Vital (จำเป็นวิกฤต)</option>
                        <option value="E" <?php echo $filter['ven_class'] === 'E' ? 'selected' : ''; ?>>E — Essential (จำเป็น)</option>
                        <option value="N" <?php echo $filter['ven_class'] === 'N' ? 'selected' : ''; ?>>N — Non-Essential (ทั่วไป)</option>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="fltStatus" class="cc-label">สถานะใช้งาน</label>
                    <select id="fltStatus" name="status" class="cc-select">
                        <option value="" <?php echo $filter['status'] === '' ? 'selected' : ''; ?>>ทั้งหมด</option>
                        <option value="1" <?php echo $filter['status'] === '1' ? 'selected' : ''; ?>>เปิดใช้งาน</option>
                        <option value="0" <?php echo $filter['status'] === '0' ? 'selected' : ''; ?>>ระงับชั่วคราว</option>
                    </select>
                </div>
                <div class="fl-field lg:col-span-2">
                    <label for="fltSearch" class="cc-label">ค้นหา (รหัส / บาร์โค้ด / ชื่อวัสดุ / ชื่อสามัญทางยา)</label>
                    <input type="search" id="fltSearch" name="search" maxlength="150"
                           value="<?php echo h($filter['search']); ?>"
                           placeholder="พิมพ์รหัส บาร์โค้ด หรือชื่อ..." class="cc-input">
                </div>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <label class="inline-flex items-center gap-2 text-xs font-semibold fl-t cursor-pointer">
                        <input type="checkbox" name="low_stock" value="1" <?php echo $filter['low_stock'] ? 'checked' : ''; ?> class="w-4 h-4 rounded">
                        <span>เฉพาะใกล้หมด</span>
                    </label>
                    <div class="inline-flex items-center gap-1.5">
                        <button type="submit" class="cc-btn cc-btn-primary"><i class="fa-solid fa-magnifying-glass"></i> กรอง</button>
                        <a href="<?php echo h(publicUrl('pm/inventory/materials?switch_wh=' . ($selectedWhId !== null ? (int)$selectedWhId : 'all'))); ?>" class="cc-btn cc-btn-ghost" title="ล้างตัวกรอง">
                            <i class="fa-solid fa-rotate-left"></i>
                        </a>
                    </div>
                </div>
            </form>
        </div>
    </section>

    <!-- ============= ตารางรายการวัสดุ ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3>
                <i class="fa-solid fa-clipboard-list fl-t-brand"></i>
                รายการวัสดุ (<span class="pm-num"><?php echo number_format($totalRows); ?></span> รายการ)
            </h3>
            <span class="fl-status fl-tone-warn">
                <i class="fa-solid fa-triangle-exclamation"></i> แถบซ้ายสีเหลือง = ต่ำกว่าจุดสั่งซื้อ
            </span>
        </div>

        <div class="fl-table-wrap">
            <table class="fl-table min-w-[980px]">
                <thead>
                    <tr>
                        <th>รหัส / บาร์โค้ด</th>
                        <th>ชื่อวัสดุ / รายละเอียดจำเพาะ</th>
                        <th>คลังหลัก / หมวด</th>
                        <th>ที่เก็บ / อุณหภูมิ</th>
                        <th class="fl-num"><?php echo $selectedWhId !== null ? 'คงเหลือคลังนี้' : 'คงเหลือรวม'; ?></th>
                        <th class="fl-num">จุดสั่งซื้อ</th>
                        <th class="text-center">สถานะ</th>
                        <th class="text-right">จัดการ / ล็อต FEFO</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                    <tr><td colspan="8">
                        <div class="fl-empty">
                            <i class="fa-solid fa-inbox"></i>
                            <b>ไม่พบรายการวัสดุตามเงื่อนไข</b>
                            <p>ลองเปลี่ยนคลังวัสดุหรือล้างตัวกรองเพื่อดูรายการทั้งหมด</p>
                        </div>
                    </td></tr>
                    <?php else: foreach ($rows as $row):
                        $id        = (int)$row['id'];
                        $active    = (int)$row['is_active'] === 1;
                        $onHand    = $selectedWhId !== null ? ($row['wh_qty_on_hand'] ?? '0.000') : $row['qty_on_hand'];
                        $minQty    = $selectedWhId !== null ? ($row['wh_min_qty'] ?? $row['min_qty']) : $row['min_qty'];
                        $binLoc    = $selectedWhId !== null ? ($row['wh_bin_location'] ?? $row['location']) : $row['location'];
                        $isLow     = $selectedWhId !== null ? ((int)($row['wh_is_low_stock'] ?? 0) === 1) : ((int)($row['is_low_stock'] ?? 0) === 1);
                        $borderClr = $isLow ? 'var(--status-warn)' : ($active ? 'var(--status-ok)' : 'var(--border)');
                        $catName   = $row['category_id'] !== null ? ($categoryMap[(int)$row['category_id']] ?? '-') : '-';
                        $unitName  = $row['unit_id'] !== null ? ($unitMap[(int)$row['unit_id']] ?? '-') : '-';
                        $priWhName = !empty($row['primary_warehouse_id']) ? ($whNameMap[(int)$row['primary_warehouse_id']] ?? '-') : '-';
                        $ven       = strtoupper((string)($row['ven_class'] ?? ''));
                        $sTemp     = (string)($row['storage_temp'] ?? '');
                    ?>
                    <tr style="border-left: 3px solid <?php echo $borderClr; ?>;">
                        <td>
                            <span class="font-semibold fl-t-strong pm-num block"><?php echo h($row['code']); ?></span>
                            <?php if (!empty($row['barcode'])): ?>
                                <span class="text-[11px] font-mono fl-t-sub block"><i class="fa-solid fa-barcode"></i> <?php echo h($row['barcode']); ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="font-semibold fl-t-strong"><?php echo h($row['name']); ?></div>
                            <?php if (!empty($row['generic_name']) || !empty($row['strength'])): ?>
                                <div class="text-xs fl-t-sub">
                                    <?php echo h(trim(($row['generic_name'] ?? '') . ' ' . ($row['strength'] ?? '') . ' ' . ($row['dosage_form'] ?? ''))); ?>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($row['analyzer_model']) || !empty($row['tests_per_unit'])): ?>
                                <div class="text-xs fl-t-sub">
                                    <?php if (!empty($row['analyzer_model'])): ?>เครื่องตรวจ: <?php echo h($row['analyzer_model']); ?><?php endif; ?>
                                    <?php if (!empty($row['tests_per_unit'])): ?> · <?php echo (int)$row['tests_per_unit']; ?> Tests/หน่วย<?php endif; ?>
                                </div>
                            <?php endif; ?>
                            <div class="flex flex-wrap items-center gap-1 mt-1">
                                <?php if ($ven !== ''): ?>
                                    <span class="fl-status <?php echo $ven === 'V' ? 'fl-tone-bad' : ($ven === 'E' ? 'fl-tone-warn' : 'fl-tone-neutral'); ?>">VEN: <?php echo h($ven); ?></span>
                                <?php endif; ?>
                                <?php if (!empty($row['ed_type'])): ?>
                                    <span class="fl-status fl-tone-info"><?php echo h($row['ed_type']); ?></span>
                                <?php endif; ?>
                                <?php if ((int)($row['is_high_alert'] ?? 0) === 1): ?>
                                    <span class="fl-status fl-tone-bad"><i class="fa-solid fa-triangle-exclamation"></i> High-Alert</span>
                                <?php endif; ?>
                                <?php if ((int)($row['is_narcotic'] ?? 0) === 1): ?>
                                    <span class="fl-status fl-tone-warn"><i class="fa-solid fa-lock"></i> ยาควบคุม/เสพติด</span>
                                <?php endif; ?>
                                <?php if ((int)($row['require_lot_qc'] ?? 0) === 1 && !empty($row['open_vial_stability_days'])): ?>
                                    <span class="fl-status fl-tone-info"><i class="fa-solid fa-flask-vial"></i> เปิดขวดอยู่ได้ <?php echo (int)$row['open_vial_stability_days']; ?> วัน</span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td class="text-xs">
                            <span class="font-semibold fl-t-strong block"><?php echo h($priWhName); ?></span>
                            <span class="fl-t-sub"><?php echo h($catName); ?></span>
                        </td>
                        <td class="text-xs">
                            <span class="block fl-t"><?php echo !empty($binLoc) ? h($binLoc) : '-'; ?></span>
                            <?php if ($sTemp !== ''): ?>
                                <span class="fl-status <?php echo $sTemp === 'RT' ? 'fl-tone-neutral' : 'fl-tone-info'; ?> mt-1">
                                    <i class="fa-solid fa-temperature-low"></i> <?php echo h($tempLabels[$sTemp] ?? $sTemp); ?>
                                </span>
                            <?php endif; ?>
                        </td>
                        <td class="pm-num-r">
                            <strong class="font-bold fl-t-strong"><?php echo h(formatQty($onHand)); ?></strong>
                            <span class="text-xs fl-t-sub"><?php echo h($unitName); ?></span>
                            <?php if ($selectedWhId !== null && bccomp((string)$row['qty_on_hand'], (string)$onHand, 3) !== 0): ?>
                                <span class="block text-[11px] fl-t-sub">รวมทุกคลัง: <?php echo h(formatQty($row['qty_on_hand'])); ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="pm-num-r fl-t-sub"><?php echo h(formatQty($minQty)); ?></td>
                        <td class="text-center">
                            <div class="inline-flex flex-col items-center gap-1">
                                <?php if ($active): ?>
                                    <span class="fl-status fl-tone-ok"><i class="fa-solid fa-circle-check"></i> ใช้งาน</span>
                                <?php else: ?>
                                    <span class="fl-status fl-tone-neutral"><i class="fa-solid fa-pause"></i> ระงับชั่วคราว</span>
                                <?php endif; ?>
                                <?php if ($isLow): ?>
                                    <span class="fl-status fl-tone-warn"><i class="fa-solid fa-triangle-exclamation"></i> ใกล้หมด</span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <div class="inline-flex items-center gap-1.5">
                                <button type="button" class="cc-btn cc-btn-ghost cc-btn-sm"
                                        onclick="matOpenLotsDrawer(<?php echo $id; ?>, <?php echo h(json_encode($unitName, JSON_UNESCAPED_UNICODE)); ?>)"
                                        title="ดูคิวล็อต FEFO บันทึกผล Lot QC เปิดขวดน้ำยา และพิมพ์สติกเกอร์ QR">
                                    <i class="fa-solid fa-boxes-stacked fl-t-brand"></i> ล็อต / QR
                                </button>
                                <a href="<?php echo h(publicUrl('pm/inventory/ledger?material_id=' . $id . ($selectedWhId ? '&warehouse_id=' . (int)$selectedWhId : ''))); ?>"
                                   class="cc-btn cc-btn-ghost cc-btn-sm" title="ดูบัญชีเดินสะพัด">
                                    <i class="fa-solid fa-book"></i> บัญชี
                                </a>
                                <?php if ($canManage): ?>
                                <button type="button" class="cc-btn cc-btn-ghost cc-btn-sm" onclick="matOpenEdit(<?php echo $id; ?>)" title="แก้ไขข้อมูลวัสดุ">
                                    <i class="fa-solid fa-pen"></i> แก้ไข
                                </button>
                                <form method="POST" class="inline mat-delete-form" data-name="<?php echo h($row['code'] . ' — ' . $row['name']); ?>">
                                    <?php echo csrfField(); ?>
                                    <input type="hidden" name="action" value="deactivate">
                                    <input type="hidden" name="id" value="<?php echo $id; ?>">
                                    <input type="hidden" name="back_wh" value="<?php echo $selectedWhId !== null ? (int)$selectedWhId : 'all'; ?>">
                                    <input type="hidden" name="back_category_id" value="<?php echo h($filter['category_id']); ?>">
                                    <input type="hidden" name="back_ven_class" value="<?php echo h($filter['ven_class']); ?>">
                                    <input type="hidden" name="back_status" value="<?php echo h($filter['status']); ?>">
                                    <input type="hidden" name="back_low_stock" value="<?php echo $filter['low_stock'] ? '1' : ''; ?>">
                                    <input type="hidden" name="back_search" value="<?php echo h($filter['search']); ?>">
                                    <button type="submit" class="cc-btn cc-btn-danger cc-btn-sm" title="จำหน่ายออกจากทะเบียนใช้งาน (ต้องมียอดคงเหลือเป็น 0)">
                                        <i class="fa-solid fa-box-archive"></i>
                                    </button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPages > 1): ?>
        <div class="px-5 py-3 border-t fl-bd fl-bg-sunken flex flex-wrap items-center justify-between gap-2 text-xs">
            <span class="fl-t-sub">หน้า <strong class="pm-num fl-t-strong"><?php echo $curPage; ?></strong> จาก <strong class="pm-num fl-t-strong"><?php echo $totalPages; ?></strong></span>
            <div class="inline-flex items-center gap-1.5">
                <?php
                $basePageFilter = [
                    'switch_wh'   => $selectedWhId !== null ? (string)$selectedWhId : 'all',
                    'category_id' => $filter['category_id'],
                    'ven_class'   => $filter['ven_class'],
                    'status'      => $filter['status'],
                    'low_stock'   => $filter['low_stock'],
                    'search'      => $filter['search'],
                ];
                $prevQs = matFilterQuery($basePageFilter);
                $sep    = $prevQs === '' ? '?' : '&';
                ?>
                <?php if ($curPage > 1): ?>
                    <a href="<?php echo h(publicUrl('pm/inventory/materials') . $prevQs . $sep . 'page=' . ($curPage - 1)); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-chevron-left"></i> ก่อนหน้า
                    </a>
                <?php endif; ?>
                <?php if ($curPage < $totalPages): ?>
                    <a href="<?php echo h(publicUrl('pm/inventory/materials') . $prevQs . $sep . 'page=' . ($curPage + 1)); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                        ถัดไป <i class="fa-solid fa-chevron-right"></i>
                    </a>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</div>

<?php if ($canManage): ?>
<!-- ============= MODAL 1: เพิ่ม / แก้ไขวัสดุครบ 4 แท็บ (ทั่วไป, Multi-UOM, คลังยา, คลัง Lab) ============= -->
<dialog id="matModal" class="fl-modal fl-modal-lg" aria-labelledby="matFormTitle">
    <form method="POST" id="matForm" class="fl-modal-shell">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" id="matAction" value="create">
        <input type="hidden" name="id" id="matId" value="0">
        <input type="hidden" name="back_wh" value="<?php echo $selectedWhId !== null ? (int)$selectedWhId : 'all'; ?>">
        <input type="hidden" name="back_category_id" value="<?php echo h($filter['category_id']); ?>">
        <input type="hidden" name="back_ven_class" value="<?php echo h($filter['ven_class']); ?>">
        <input type="hidden" name="back_status" value="<?php echo h($filter['status']); ?>">
        <input type="hidden" name="back_low_stock" value="<?php echo $filter['low_stock'] ? '1' : ''; ?>">
        <input type="hidden" name="back_search" value="<?php echo h($filter['search']); ?>">
        <div id="matDeletedPacksContainer"></div>

        <div class="fl-modal-head">
            <div class="flex items-center gap-2.5">
                <i id="matFormIcon" class="fa-solid fa-plus fl-t-brand"></i>
                <span id="matFormTitle">เพิ่มวัสดุใหม่</span>
            </div>
            <button type="button" onclick="document.getElementById('matModal').close()" class="fl-iconbtn" style="width:32px;height:32px;" aria-label="ปิด">
                <i class="fa-solid fa-xmark text-sm"></i>
            </button>
        </div>

        <div class="px-5 pt-3 border-b fl-bd fl-bg-sunken">
            <div class="fl-tabs" style="margin-bottom: 10px;">
                <button type="button" class="mat-tab-btn fl-on" data-mtab="general" onclick="matSwitchTab('general')">
                    <i class="fa-solid fa-cube"></i> ข้อมูลทั่วไป &amp; สต็อก
                </button>
                <button type="button" class="mat-tab-btn" data-mtab="uom" onclick="matSwitchTab('uom')">
                    <i class="fa-solid fa-boxes-packing"></i> หน่วยบรรจุ (Multi-UOM)
                </button>
                <button type="button" class="mat-tab-btn" data-mtab="drug" onclick="matSwitchTab('drug')">
                    <i class="fa-solid fa-pills"></i> โปรไฟล์คลังยา
                </button>
                <button type="button" class="mat-tab-btn" data-mtab="lab" onclick="matSwitchTab('lab')">
                    <i class="fa-solid fa-flask-vial"></i> โปรไฟล์คลัง Lab (ISO 15189)
                </button>
            </div>
        </div>

        <div class="fl-modal-body">
            <!-- TAB: GENERAL -->
            <div id="matPanel-general" class="mat-tab-panel grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                <div class="fl-field">
                    <label for="f_code" class="cc-label">รหัสวัสดุ <span class="text-rose-500">*</span></label>
                    <input type="text" id="f_code" name="code" maxlength="40" required class="cc-input font-mono">
                </div>
                <div class="fl-field">
                    <label for="f_barcode" class="cc-label">รหัสบาร์โค้ดหน่วยย่อย (EAN/GTIN)</label>
                    <input type="text" id="f_barcode" name="barcode" maxlength="64" class="cc-input font-mono" placeholder="สแกนหรือพิมพ์บาร์โค้ด...">
                </div>
                <div class="fl-field">
                    <label for="f_primary_warehouse_id" class="cc-label">คลังหลักที่สังกัด</label>
                    <select id="f_primary_warehouse_id" name="primary_warehouse_id" class="cc-select">
                        <?php foreach ($allowedManageWarehouses as $aw): ?>
                        <option value="<?php echo (int)$aw['id']; ?>" <?php echo ($selectedWhId === (int)$aw['id']) ? 'selected' : ''; ?>>
                            <?php echo h($aw['code'] . ' — ' . $aw['name_th']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field sm:col-span-2">
                    <label for="f_name" class="cc-label">ชื่อวัสดุ / เวชภัณฑ์ <span class="text-rose-500">*</span></label>
                    <input type="text" id="f_name" name="name" maxlength="255" required class="cc-input">
                </div>
                <div class="fl-field">
                    <label for="f_category_id" class="cc-label">หมวดวัสดุ</label>
                    <select id="f_category_id" name="category_id" class="cc-select">
                        <option value="">— ไม่ระบุ —</option>
                        <?php foreach ($categories as $c): ?>
                        <option value="<?php echo (int)$c['id']; ?>"><?php echo h($c['name_th']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="f_unit_id" class="cc-label">หน่วยนับย่อย (Base UOM)</label>
                    <select id="f_unit_id" name="unit_id" class="cc-select">
                        <option value="">— ไม่ระบุ —</option>
                        <?php foreach ($units as $u): ?>
                        <option value="<?php echo (int)$u['id']; ?>"><?php echo h($u['name_th']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="f_ven_class" class="cc-label">กลุ่มความสำคัญ (VEN)</label>
                    <select id="f_ven_class" name="ven_class" class="cc-select">
                        <option value="">— ไม่ระบุ —</option>
                        <option value="V">V — Vital (ห้ามขาดคลังเด็ดขาด)</option>
                        <option value="E">E — Essential (สำคัญจำเป็น)</option>
                        <option value="N">N — Non-Essential (ทั่วไป)</option>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="f_storage_temp" class="cc-label">สภาวะอุณหภูมิจัดเก็บ (GSP)</label>
                    <select id="f_storage_temp" name="storage_temp" class="cc-select">
                        <option value="">— ไม่ระบุ —</option>
                        <option value="RT">อุณหภูมิห้องปกติ (RT &lt; 30°C)</option>
                        <option value="CONTROLLED">ห้องปรับอากาศควบคุม (&lt; 25°C)</option>
                        <option value="2_8C">ตู้เย็น Cold-Chain (2-8°C)</option>
                        <option value="MINUS_20C">ตู้แช่แข็ง (-20°C)</option>
                        <option value="MINUS_80C">ตู้แช่แข็งอุณหภูมิต่ำ (-80°C)</option>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="f_min_qty" class="cc-label">จุดสั่งซื้อขั้นต่ำ (Min Qty)</label>
                    <input type="number" id="f_min_qty" name="min_qty" min="0" step="0.001" value="0" class="cc-input pm-num-r">
                </div>
                <div class="fl-field">
                    <label for="f_max_qty" class="cc-label">จำนวนสำรองสูงสุด (Max Qty)</label>
                    <input type="number" id="f_max_qty" name="max_qty" min="0" step="0.001" value="0" class="cc-input pm-num-r">
                </div>
                <div class="fl-field">
                    <label for="f_default_price" class="cc-label">ราคามาตรฐานต่อหน่วยย่อย (บาท)</label>
                    <input type="number" id="f_default_price" name="default_price" min="0" step="0.0001" value="0" class="cc-input pm-num-r">
                </div>
                <div class="fl-field sm:col-span-2">
                    <label for="f_location" class="cc-label">โซน / ชั้นวางที่จัดเก็บ (Bin Location)</label>
                    <input type="text" id="f_location" name="location" maxlength="150" placeholder="เช่น โซน A ชั้น 2 ช่อง 04" class="cc-input">
                </div>
                <div class="flex items-center gap-2 h-[38px]" style="align-self: flex-end;">
                    <input type="hidden" name="is_active" value="0">
                    <input type="checkbox" id="f_is_active" name="is_active" value="1" checked class="w-4 h-4 rounded">
                    <label for="f_is_active" class="text-sm fl-t cursor-pointer">เปิดใช้งานปกติ</label>
                </div>
                <div class="fl-field sm:col-span-2 lg:col-span-3">
                    <label for="f_note" class="cc-label">หมายเหตุ</label>
                    <textarea id="f_note" name="note" rows="2" class="cc-textarea"></textarea>
                </div>
            </div>

            <!-- TAB: MULTI-UOM PACK CONVERSIONS -->
            <div id="matPanel-uom" class="mat-tab-panel hidden space-y-4">
                <div class="fl-flash fl-flash-info" style="margin-bottom:0;">
                    <i class="fa-solid fa-circle-info"></i>
                    <span>กำหนดหน่วยแพ็ค/กล่องสำหรับการรับเข้าหรือโอนจ่าย เช่น <strong>1 กล่อง = 100 เม็ด</strong> เพื่อให้หน้าบันทึกใบรับเข้าคำนวณแตกหน่วยย่อยและหารต้นทุนต่อหน่วยให้อัตโนมัติ</span>
                </div>
                <div class="flex justify-end">
                    <button type="button" onclick="matAddPackRow()" class="cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-plus"></i> เพิ่มหน่วยบรรจุ
                    </button>
                </div>
                <div class="fl-table-wrap rounded-xl border fl-bd">
                    <table class="fl-table min-w-[640px]">
                        <thead>
                            <tr>
                                <th>หน่วยบรรจุ (แพ็ค/กล่อง)</th>
                                <th class="fl-num">จำนวนหน่วยย่อยต่อ 1 แพ็ค</th>
                                <th>บาร์โค้ดข้างกล่อง</th>
                                <th class="fl-num">ราคาต่อแพ็คล่าสุด</th>
                                <th class="text-center">ค่าเริ่มต้นรับเข้า</th>
                                <th class="text-right">ลบ</th>
                            </tr>
                        </thead>
                        <tbody id="matPacksBody"></tbody>
                    </table>
                </div>
            </div>

            <!-- TAB: PHARMACY DRUG SPECS -->
            <div id="matPanel-drug" class="mat-tab-panel hidden grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                <div class="fl-field sm:col-span-2">
                    <label for="f_drug_generic" class="cc-label">ชื่อสามัญทางยา (Generic Name)</label>
                    <input type="text" id="f_drug_generic" name="drug_generic_name" maxlength="255" class="cc-input" placeholder="เช่น Paracetamol, Amoxicillin">
                </div>
                <div class="fl-field">
                    <label for="f_drug_trade" class="cc-label">ชื่อการค้า (Trade Name)</label>
                    <input type="text" id="f_drug_trade" name="drug_trade_name" maxlength="255" class="cc-input">
                </div>
                <div class="fl-field">
                    <label for="f_drug_strength" class="cc-label">ความแรง (Strength)</label>
                    <input type="text" id="f_drug_strength" name="drug_strength" maxlength="100" class="cc-input" placeholder="เช่น 500 mg, 125 mg/5 mL">
                </div>
                <div class="fl-field">
                    <label for="f_drug_form" class="cc-label">รูปแบบยา (Dosage Form)</label>
                    <input type="text" id="f_drug_form" name="drug_dosage_form" maxlength="100" class="cc-input" placeholder="เช่น Tablet, Capsule, Injection">
                </div>
                <div class="fl-field">
                    <label for="f_drug_ed" class="cc-label">บัญชียาหลักแห่งชาติ (ED / NED)</label>
                    <select id="f_drug_ed" name="drug_ed_type" class="cc-select">
                        <option value="">— ไม่ระบุ —</option>
                        <option value="ED">ED — ยาในบัญชียาหลักแห่งชาติ</option>
                        <option value="NED">NED — ยานอกบัญชียาหลักแห่งชาติ</option>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="f_drug_acc" class="cc-label">บัญชี ก / ข / ค / ง / จ</label>
                    <input type="text" id="f_drug_acc" name="drug_account" maxlength="10" class="cc-input" placeholder="เช่น ก, ค, จ(2)">
                </div>
                <div class="fl-field">
                    <label for="f_drug_tmt" class="cc-label">รหัสมาตรฐานยา TMT</label>
                    <input type="text" id="f_drug_tmt" name="drug_tmt_code" maxlength="30" class="cc-input font-mono">
                </div>
                <div class="fl-field">
                    <label for="f_drug_hosxp" class="cc-label">รหัสเชื่อม HOSxP (icode)</label>
                    <input type="text" id="f_drug_hosxp" name="drug_hosxp_icode" maxlength="30" class="cc-input font-mono">
                </div>
                <div class="sm:col-span-3 flex flex-wrap items-center gap-6 pt-2">
                    <label class="inline-flex items-center gap-2 text-sm font-semibold cursor-pointer" style="color: var(--danger-soft-ink);">
                        <input type="checkbox" id="f_drug_had" name="drug_is_high_alert" value="1" class="w-4 h-4 rounded">
                        <span>ยาความเสี่ยงสูง (High-Alert Drug — HAD)</span>
                    </label>
                    <label class="inline-flex items-center gap-2 text-sm font-semibold cursor-pointer" style="color: var(--warn-soft-ink);">
                        <input type="checkbox" id="f_drug_narc" name="drug_is_narcotic" value="1" class="w-4 h-4 rounded">
                        <span>ยาเสพติดให้โทษ / วัตถุออกฤทธิ์ต่อจิตและประสาท</span>
                    </label>
                </div>
            </div>

            <!-- TAB: LAB ISO 15189 SPECS -->
            <div id="matPanel-lab" class="mat-tab-panel hidden grid grid-cols-1 sm:grid-cols-2 gap-4">
                <input type="hidden" name="lab_specs_touched" id="f_lab_touched" value="0">
                <div class="fl-field">
                    <label for="f_lab_analyzer" class="cc-label">เครื่องตรวจวิเคราะห์ที่ใช้ร่วม (Analyzer Model)</label>
                    <input type="text" id="f_lab_analyzer" name="lab_analyzer_model" maxlength="150" class="cc-input" placeholder="เช่น Cobas c311, Sysmex XN-1000">
                </div>
                <div class="fl-field">
                    <label for="f_lab_tests" class="cc-label">จำนวนการตรวจต่อหน่วย (Tests per Kit/Bottle)</label>
                    <input type="number" id="f_lab_tests" name="lab_tests_per_unit" min="0" step="1" class="cc-input pm-num-r" placeholder="เช่น 100">
                </div>
                <div class="fl-field">
                    <label for="f_lab_stab" class="cc-label">ความคงตัวหลังเปิดใช้งาน (Open-Vial Stability — วัน)</label>
                    <input type="number" id="f_lab_stab" name="lab_open_vial_stability_days" min="0" step="1" class="cc-input pm-num-r" placeholder="เช่น 28 หรือ 30 วัน">
                </div>
                <div class="fl-field">
                    <label for="f_lab_note" class="cc-label">ข้อกำหนดการจัดเก็บ / การเตรียมน้ำยา</label>
                    <input type="text" id="f_lab_note" name="lab_storage_note" maxlength="255" class="cc-input" placeholder="เช่น ห้ามเขย่า เก็บพ้นแสง">
                </div>
                <div class="sm:col-span-2 pt-1">
                    <label class="inline-flex items-center gap-2 text-sm font-semibold fl-t-strong cursor-pointer">
                        <input type="checkbox" id="f_lab_qc" name="lab_require_lot_qc" value="1" class="w-4 h-4 rounded">
                        <span>บังคับกักกันล็อตใหม่เพื่อทดสอบ QC (Lot Validation ตามมาตรฐาน ISO 15189) ก่อนปล่อยเข้าสต็อกพร้อมจ่าย</span>
                    </label>
                </div>
            </div>
        </div>

        <div class="fl-modal-foot">
            <button type="button" onclick="document.getElementById('matModal').close()" class="cc-btn cc-btn-ghost">ยกเลิก</button>
            <button type="submit" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-floppy-disk"></i>
                <span id="matSubmitLabel">บันทึกข้อมูลวัสดุ</span>
            </button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<!-- ============= MODAL 2: คิวล็อต FEFO + บันทึก Lot QC + เปิดขวดน้ำยา + พิมพ์สติกเกอร์ QR ============= -->
<dialog id="matLotsModal" class="fl-modal fl-modal-lg" aria-labelledby="matLotsTitle">
    <div class="fl-modal-shell">
        <div class="fl-modal-head">
            <div>
                <span id="matLotsTitle" class="font-bold fl-t-strong">รายการล็อตคงเหลือ (ลำดับ FEFO)</span>
                <p id="matLotsSub" class="text-xs fl-t-sub font-normal mt-0.5"></p>
            </div>
            <div class="flex items-center gap-2">
                <button type="button" id="matPrintMatQrBtn" class="cc-btn cc-btn-ghost cc-btn-sm">
                    <i class="fa-solid fa-qrcode fl-t-brand"></i> พิมพ์ QR รหัสวัสดุ
                </button>
                <button type="button" onclick="document.getElementById('matLotsModal').close()" class="fl-iconbtn" style="width:32px;height:32px;" aria-label="ปิด">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
        </div>
        <div class="fl-modal-body" id="matLotsBody">
            <div class="fl-empty"><i class="fa-solid fa-circle-notch fa-spin"></i><p>กำลังโหลดข้อมูลล็อต...</p></div>
        </div>
        <div class="fl-modal-foot">
            <button type="button" onclick="document.getElementById('matLotsModal').close()" class="cc-btn cc-btn-ghost">ปิดหน้าต่าง</button>
        </div>
    </div>
</dialog>

<!-- ============= MODAL 3: พิมพ์สติกเกอร์ QR Code ประจำวัสดุ/ล็อต ============= -->
<dialog id="matQrModal" class="fl-modal fl-modal-sm" aria-labelledby="matQrTitle">
    <div class="fl-modal-shell">
        <div class="fl-modal-head">
            <span id="matQrTitle"><i class="fa-solid fa-qrcode fl-t-brand"></i> สติกเกอร์ QR Code ประจำคลังวัสดุ</span>
            <button type="button" onclick="document.getElementById('matQrModal').close()" class="fl-iconbtn" style="width:32px;height:32px;" aria-label="ปิด">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <div class="fl-modal-body">
            <div id="matQrCardPreview" class="p-4 rounded-xl border fl-bd text-center space-y-2" style="background:#ffffff;color:#0f172a;">
                <p class="text-xs font-bold"><?php echo h($hospitalTitle); ?></p>
                <div id="matQrCanvas" class="flex justify-center py-1"></div>
                <p id="matQrCodeTxt" class="text-sm font-extrabold font-mono"></p>
                <p id="matQrNameTxt" class="text-xs font-semibold"></p>
                <p id="matQrLotTxt" class="text-[11px] font-mono"></p>
            </div>
        </div>
        <div class="fl-modal-foot">
            <button type="button" onclick="document.getElementById('matQrModal').close()" class="cc-btn cc-btn-ghost">ปิด</button>
            <button type="button" onclick="matPrintQrSticker()" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-print"></i> พิมพ์สติกเกอร์
            </button>
        </div>
    </div>
</dialog>

<div id="qrPrintSheet"></div>

<!-- Hidden POST forms for Lot QC & Open-Vial from Lot Drawer -->
<form method="POST" id="matHiddenQcForm" class="hidden">
    <?php echo csrfField(); ?>
    <input type="hidden" name="action" value="lot_qc">
    <input type="hidden" name="lot_id" id="matHiddenQcLotId" value="0">
    <input type="hidden" name="decision" id="matHiddenQcDecision" value="pass">
    <input type="hidden" name="qc_note" id="matHiddenQcNote" value="">
    <input type="hidden" name="back_wh" value="<?php echo $selectedWhId !== null ? (int)$selectedWhId : 'all'; ?>">
    <input type="hidden" name="back_search" value="<?php echo h($filter['search']); ?>">
</form>

<form method="POST" id="matHiddenOpenVialForm" class="hidden">
    <?php echo csrfField(); ?>
    <input type="hidden" name="action" value="open_vial">
    <input type="hidden" name="lot_id" id="matHiddenVialLotId" value="0">
    <input type="hidden" name="opened_date" id="matHiddenVialDate" value="<?php echo h(date('Y-m-d')); ?>">
    <input type="hidden" name="stability_days" id="matHiddenVialDays" value="">
    <input type="hidden" name="back_wh" value="<?php echo $selectedWhId !== null ? (int)$selectedWhId : 'all'; ?>">
    <input type="hidden" name="back_search" value="<?php echo h($filter['search']); ?>">
</form>

<script>
var MAT_UNITS = <?php echo json_encode(array_map(fn($u) => ['id' => (int)$u['id'], 'name' => (string)$u['name_th']], $units), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
var MAT_AJAX_URL = <?php echo json_encode(publicUrl('pm/inventory/materials'), JSON_UNESCAPED_UNICODE); ?>;
var MAT_SELECTED_WH = <?php echo json_encode($selectedWhId); ?>;

function matEsc(s) {
    var d = document.createElement('div');
    d.textContent = s === null || s === undefined ? '' : String(s);
    return d.innerHTML;
}

function matSwitchTab(key) {
    document.querySelectorAll('.mat-tab-btn').forEach(function (b) {
        b.classList.toggle('fl-on', b.getAttribute('data-mtab') === key);
    });
    document.querySelectorAll('.mat-tab-panel').forEach(function (p) {
        p.classList.toggle('hidden', p.id !== ('matPanel-' + key));
    });
    if (key === 'lab') {
        var lt = document.getElementById('f_lab_touched');
        if (lt) lt.value = '1';
    }
}

function matAddPackRow(row) {
    var tbody = document.getElementById('matPacksBody');
    if (!tbody) return;
    var r = row || { id: 0, unit_id: '', conversion_factor: '', barcode: '', last_pack_cost: '', is_default_receive: 0 };
    var opts = '<option value="">— เลือกหน่วย —</option>' + MAT_UNITS.map(function (u) {
        return '<option value="' + u.id + '"' + (String(u.id) === String(r.unit_id) ? ' selected' : '') + '>' + matEsc(u.name) + '</option>';
    }).join('');

    var tr = document.createElement('tr');
    tr.innerHTML = ''
        + '<td><select name="pack_unit_id[]" class="cc-select">' + opts + '</select></td>'
        + '<td><input type="number" name="pack_factor[]" step="0.0001" min="0.0001" class="cc-input pm-num-r" placeholder="เช่น 100" value="' + matEsc(r.conversion_factor ? parseFloat(r.conversion_factor) : '') + '"></td>'
        + '<td><input type="text" name="pack_barcode[]" maxlength="64" class="cc-input font-mono text-xs" placeholder="บาร์โค้ดกล่อง" value="' + matEsc(r.barcode || '') + '"></td>'
        + '<td><input type="number" name="pack_cost[]" step="0.0001" min="0" class="cc-input pm-num-r" placeholder="0.00" value="' + matEsc(r.last_pack_cost || '') + '"></td>'
        + '<td class="text-center"><input type="checkbox" class="w-4 h-4 rounded" onchange="this.nextElementSibling.value=this.checked?1:0" ' + (parseInt(r.is_default_receive || 0, 10) === 1 ? 'checked' : '') + '><input type="hidden" name="pack_def_rcv[]" value="' + (parseInt(r.is_default_receive || 0, 10) === 1 ? '1' : '0') + '"><input type="hidden" name="pack_def_iss[]" value="0"></td>'
        + '<td class="text-right"><button type="button" class="fl-iconbtn" style="width:30px;height:30px;color:var(--danger-soft-ink);" onclick="matRemovePackRow(this, ' + (parseInt(r.id || 0, 10)) + ')"><i class="fa-solid fa-trash text-xs"></i></button></td>';
    tbody.appendChild(tr);
}

function matRemovePackRow(btn, existingId) {
    if (existingId > 0) {
        var box = document.getElementById('matDeletedPacksContainer');
        var inp = document.createElement('input');
        inp.type = 'hidden';
        inp.name = 'deleted_pack_ids[]';
        inp.value = existingId;
        box.appendChild(inp);
    }
    btn.closest('tr').remove();
}

function matOpenCreate() {
    var form = document.getElementById('matForm');
    if (!form) return;
    form.reset();
    document.getElementById('matAction').value = 'create';
    document.getElementById('matId').value = '0';
    document.getElementById('matFormIcon').className = 'fa-solid fa-plus fl-t-brand';
    document.getElementById('matFormTitle').textContent = 'เพิ่มวัสดุใหม่';
    document.getElementById('matSubmitLabel').textContent = 'เพิ่มวัสดุ';
    document.getElementById('matDeletedPacksContainer').innerHTML = '';
    document.getElementById('matPacksBody').innerHTML = '';
    document.getElementById('f_lab_touched').value = '0';
    if (MAT_SELECTED_WH) {
        document.getElementById('f_primary_warehouse_id').value = String(MAT_SELECTED_WH);
    }
    matAddPackRow();
    matSwitchTab('general');
    document.getElementById('matModal').showModal();
}

function matOpenEdit(matId) {
    var modal = document.getElementById('matModal');
    if (!modal) return;
    fetch(MAT_AJAX_URL + '?ajax=material_detail&id=' + encodeURIComponent(matId) + '&warehouse_id=' + encodeURIComponent(MAT_SELECTED_WH || 0), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (res) {
            if (!res.ok || !res.material) {
                window.pmAlert(res.message || 'ไม่สามารถโหลดข้อมูลวัสดุได้', 'error');
                return;
            }
            var m = res.material;
            var wc = res.wh_config;
            var ds = (res.specs && res.specs.drug) ? res.specs.drug : {};
            var ls = (res.specs && res.specs.lab) ? res.specs.lab : {};

            document.getElementById('matAction').value = 'update';
            document.getElementById('matId').value = m.id;
            document.getElementById('matFormIcon').className = 'fa-solid fa-pen fl-t-brand';
            document.getElementById('matFormTitle').textContent = 'แก้ไขวัสดุ: ' + (m.code || '');
            document.getElementById('matSubmitLabel').textContent = 'บันทึกการแก้ไข';
            document.getElementById('matDeletedPacksContainer').innerHTML = '';

            document.getElementById('f_code').value = m.code || '';
            document.getElementById('f_barcode').value = m.barcode || '';
            document.getElementById('f_name').value = m.name || '';
            document.getElementById('f_primary_warehouse_id').value = m.primary_warehouse_id || '1';
            document.getElementById('f_category_id').value = m.category_id || '';
            document.getElementById('f_unit_id').value = m.unit_id || '';
            document.getElementById('f_ven_class').value = m.ven_class || '';
            document.getElementById('f_storage_temp').value = m.storage_temp || '';
            document.getElementById('f_min_qty').value = wc ? wc.min_qty : (m.min_qty ?? 0);
            document.getElementById('f_max_qty').value = wc ? wc.max_qty : (m.max_qty ?? 0);
            document.getElementById('f_default_price').value = m.default_price ?? 0;
            document.getElementById('f_location').value = (wc && wc.bin_location) ? wc.bin_location : (m.location || '');
            document.getElementById('f_note').value = m.note || '';
            document.getElementById('f_is_active').checked = parseInt(m.is_active, 10) === 1;

            document.getElementById('f_drug_generic').value = ds.generic_name || '';
            document.getElementById('f_drug_trade').value = ds.trade_name || '';
            document.getElementById('f_drug_strength').value = ds.strength || '';
            document.getElementById('f_drug_form').value = ds.dosage_form || '';
            document.getElementById('f_drug_ed').value = ds.ed_type || '';
            document.getElementById('f_drug_acc').value = ds.drug_account || '';
            document.getElementById('f_drug_tmt').value = ds.tmt_code || '';
            document.getElementById('f_drug_hosxp').value = ds.hosxp_icode || '';
            document.getElementById('f_drug_had').checked = parseInt(ds.is_high_alert || 0, 10) === 1;
            document.getElementById('f_drug_narc').checked = parseInt(ds.is_narcotic || 0, 10) === 1;

            document.getElementById('f_lab_analyzer').value = ls.analyzer_model || '';
            document.getElementById('f_lab_tests').value = ls.tests_per_unit || '';
            document.getElementById('f_lab_stab').value = ls.open_vial_stability_days || '';
            document.getElementById('f_lab_note').value = ls.storage_note || '';
            document.getElementById('f_lab_qc').checked = parseInt(ls.require_lot_qc || 0, 10) === 1;
            document.getElementById('f_lab_touched').value = (res.specs && res.specs.lab) ? '1' : '0';

            var pBody = document.getElementById('matPacksBody');
            pBody.innerHTML = '';
            (res.pack_units || []).forEach(function (pu) { matAddPackRow(pu); });
            if ((res.pack_units || []).length === 0) matAddPackRow();

            matSwitchTab('general');
            if (!modal.open) modal.showModal();
        });
}

// ---------------------------------------------------------------------------
// Lot FEFO Drawer, ISO 15189 Lot QC, Open-Vial Stability & QR Sticker
// ---------------------------------------------------------------------------
function matOpenLotsDrawer(matId, unitName) {
    var modal = document.getElementById('matLotsModal');
    var body  = document.getElementById('matLotsBody');
    body.innerHTML = '<div class="fl-empty"><i class="fa-solid fa-circle-notch fa-spin"></i><p>กำลังโหลดข้อมูลล็อต...</p></div>';
    if (!modal.open) modal.showModal();

    fetch(MAT_AJAX_URL + '?ajax=lots&material_id=' + encodeURIComponent(matId) + '&warehouse_id=' + encodeURIComponent(MAT_SELECTED_WH || 0), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (res) {
            if (!res.ok) {
                body.innerHTML = '<div class="fl-empty"><i class="fa-solid fa-circle-exclamation"></i><p>' + matEsc(res.message || 'ผิดพลาด') + '</p></div>';
                return;
            }
            var m = res.material;
            var stabDefault = (res.lab_specs && res.lab_specs.open_vial_stability_days) ? res.lab_specs.open_vial_stability_days : 30;
            document.getElementById('matLotsTitle').textContent = m.code + ' — ' + m.name;
            document.getElementById('matLotsSub').textContent = 'เรียงลำดับจ่ายก่อนตามวันหมดอายุ (FEFO) · หน่วยนับ: ' + (unitName || '-');

            var qrBtn = document.getElementById('matPrintMatQrBtn');
            qrBtn.onclick = function () {
                matShowQrSticker(m.barcode || m.code, m.code, m.name, m.storage_temp ? ('อุณหภูมิ: ' + m.storage_temp) : '');
            };

            var lots = res.lots || [];
            if (lots.length === 0) {
                body.innerHTML = '<div class="fl-empty"><i class="fa-solid fa-box-open"></i><b>ยังไม่มีประวัติล็อตของวัสดุนี้</b><p>เมื่อบันทึกรับวัสดุเข้าคลังหรือรับโอนจากคลังอื่น ล็อตจะแสดงที่นี่</p></div>';
                return;
            }

            var html = '<div class="fl-table-wrap rounded-xl border fl-bd"><table class="fl-table min-w-[780px]">'
                + '<thead><tr>'
                + '<th>คลัง</th><th>เลขล็อต</th><th>วันรับเข้า / วันหมดอายุ</th>'
                + '<th class="fl-num">คงเหลือ / รับเข้า</th><th class="fl-num">ต้นทุน</th><th>สถานะล็อต</th><th class="text-right">ปฏิบัติการ</th>'
                + '</tr></thead><tbody>';

            lots.forEach(function (l) {
                var rem = parseFloat(l.qty_remaining || '0');
                var stBadge = '';
                if (rem <= 0) {
                    stBadge = '<span class="fl-status fl-tone-neutral">จ่ายหมดแล้ว</span>';
                } else if (l.lot_status === 'quarantine') {
                    stBadge = '<span class="fl-status fl-tone-warn"><i class="fa-solid fa-flask-vial"></i> กักกันรอ QC</span>';
                } else if (l.lot_status === 'hold' || l.lot_status === 'recalled') {
                    stBadge = '<span class="fl-status fl-tone-bad"><i class="fa-solid fa-ban"></i> ระงับจ่าย</span>';
                } else {
                    stBadge = '<span class="fl-status fl-tone-ok"><i class="fa-solid fa-circle-check"></i> พร้อมจ่าย FEFO</span>';
                }

                var expInfo = '<span class="block">หมดอายุ: <strong>' + matEsc(l.expiry_thai) + '</strong></span>';
                if (l.in_use_thai) {
                    expInfo += '<span class="block text-[11px] font-semibold" style="color:var(--warn-soft-ink);"><i class="fa-solid fa-vial"></i> หลังเปิดขวดถึง: ' + matEsc(l.in_use_thai) + '</span>';
                }

                var qrPayload = (l.lot_no ? ('(01)' + (m.barcode || m.code) + '(10)' + l.lot_no) : (m.barcode || m.code));
                var actions = '<button type="button" class="cc-btn cc-btn-ghost cc-btn-sm" title="พิมพ์สติกเกอร์ QR ล็อตนี้" '
                    + 'onclick="matShowQrSticker(\'' + matEsc(qrPayload).replace(/'/g, "\\'") + '\',\'' + matEsc(m.code).replace(/'/g, "\\'") + '\',\'' + matEsc(m.name).replace(/'/g, "\\'") + '\',\'LOT: ' + matEsc(l.lot_no || '-').replace(/'/g, "\\'") + ' · EXP: ' + matEsc(l.in_use_thai || l.expiry_thai).replace(/'/g, "\\'") + '\')">'
                    + '<i class="fa-solid fa-qrcode"></i></button>';

                if (rem > 0 && l.can_qc) {
                    if (l.lot_status === 'quarantine' || l.lot_status === 'hold') {
                        actions += ' <button type="button" class="cc-btn cc-btn-primary cc-btn-sm" onclick="matQuickLotQc(' + l.id + ', \'pass\')"><i class="fa-solid fa-check"></i> ผ่าน QC</button>';
                    }
                    if (!l.opened_at) {
                        actions += ' <button type="button" class="cc-btn cc-btn-ghost cc-btn-sm" title="บันทึกวันที่เปิดขวดใช้งาน (Open-Vial Stability)" onclick="matQuickOpenVial(' + l.id + ', ' + stabDefault + ')"><i class="fa-solid fa-vial"></i> เปิดขวด</button>';
                    }
                }

                html += '<tr style="' + (rem <= 0 ? 'opacity:0.58;' : '') + '">'
                    + '<td><span class="fl-status fl-tone-brand">' + matEsc(l.warehouse_name) + '</span></td>'
                    + '<td class="font-mono text-xs font-semibold fl-t-strong">' + matEsc(l.lot_no || '-') + '</td>'
                    + '<td class="text-xs"><span class="fl-t-sub">รับ: ' + matEsc(l.received_thai) + '</span>' + expInfo + '</td>'
                    + '<td class="pm-num-r"><strong class="fl-t-strong">' + parseFloat(l.qty_remaining).toLocaleString('th-TH') + '</strong> <span class="text-xs fl-t-sub">/ ' + parseFloat(l.qty_received).toLocaleString('th-TH') + '</span></td>'
                    + '<td class="pm-num-r text-xs">' + parseFloat(l.unit_cost).toFixed(4) + '</td>'
                    + '<td>' + stBadge + '</td>'
                    + '<td class="text-right whitespace-nowrap">' + actions + '</td>'
                    + '</tr>';
            });
            html += '</tbody></table></div>';
            body.innerHTML = html;
        });
}

function matQuickLotQc(lotId, decision) {
    window.pmConfirm('ยืนยันปลดล็อกล็อตนี้ผ่านการตรวจรับรองคุณภาพ (Pass Lot QC) เพื่อเปิดให้เบิกจ่ายตาม FEFO?', {
        title: 'ยืนยันผลตรวจ Lot QC',
        confirmText: 'ยืนยันผ่าน QC'
    }).then(function (ok) {
        if (!ok) return;
        document.getElementById('matHiddenQcLotId').value = lotId;
        document.getElementById('matHiddenQcDecision').value = decision;
        document.getElementById('matHiddenQcForm').submit();
    });
}

function matQuickOpenVial(lotId, defaultDays) {
    window.pmConfirm('บันทึกเปิดขวดน้ำยาล็อตนี้วันนี้ (ระบบจะคำนวณวันหมดอายุหลังเปิดขวด ' + defaultDays + ' วัน ตามค่าความคงตัว ISO 15189)?', {
        title: 'บันทึกเปิดขวดน้ำยา (Open-Vial Stability)',
        confirmText: 'บันทึกเปิดขวด'
    }).then(function (ok) {
        if (!ok) return;
        document.getElementById('matHiddenVialLotId').value = lotId;
        document.getElementById('matHiddenVialDays').value = defaultDays;
        document.getElementById('matHiddenOpenVialForm').submit();
    });
}

function matShowQrSticker(payload, codeTxt, nameTxt, lotTxt) {
    var modal = document.getElementById('matQrModal');
    var canvasWrap = document.getElementById('matQrCanvas');
    canvasWrap.innerHTML = '';
    document.getElementById('matQrCodeTxt').textContent = codeTxt || '';
    document.getElementById('matQrNameTxt').textContent = nameTxt || '';
    document.getElementById('matQrLotTxt').textContent = lotTxt || '';

    if (typeof QRCode !== 'undefined') {
        new QRCode(canvasWrap, {
            text: String(payload || codeTxt),
            width: 132,
            height: 132,
            correctLevel: QRCode.CorrectLevel.M
        });
    } else {
        canvasWrap.textContent = payload;
    }
    if (!modal.open) modal.showModal();
}

function matPrintQrSticker() {
    var sheet = document.getElementById('qrPrintSheet');
    var card  = document.getElementById('matQrCardPreview');
    if (!sheet || !card) return;
    sheet.innerHTML = '<div style="width:260px;border:1px solid #000;padding:12px;text-align:center;font-family:sans-serif;">' + card.innerHTML + '</div>';
    document.body.classList.add('printing-qr');
    window.print();
    setTimeout(function () {
        document.body.classList.remove('printing-qr');
        sheet.innerHTML = '';
    }, 400);
}

document.querySelectorAll('.mat-delete-form').forEach(function (form) {
    form.addEventListener('submit', function (e) {
        if (form.dataset.confirmed === '1') return;
        e.preventDefault();
        var itemName = form.getAttribute('data-name') || 'วัสดุนี้';
        window.pmConfirm(
            'ยืนยันจำหน่าย "' + itemName + '" ออกจากทะเบียนใช้งาน? (ต้องไม่มียอดคงเหลือและไม่มีใบเบิกค้างอยู่ ข้อมูลประวัติในบัญชียังคงตรวจสอบย้อนหลังได้)',
            { title: 'ยืนยันจำหน่ายวัสดุออกจากทะเบียน', confirmText: 'ยืนยันจำหน่าย', danger: true }
        ).then(function (ok) {
            if (ok) { form.dataset.confirmed = '1'; form.submit(); }
        });
    });
});
</script>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
